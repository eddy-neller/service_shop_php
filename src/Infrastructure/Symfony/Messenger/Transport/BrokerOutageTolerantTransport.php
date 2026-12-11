<?php

declare(strict_types=1);

namespace App\Infrastructure\Symfony\Messenger\Transport;

use AMQPConnectionException;
use LogicException;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\Attribute\AutowireDecorated;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\Transport\CloseableTransportInterface;
use Symfony\Component\Messenger\Transport\Receiver\MessageCountAwareInterface;
use Symfony\Component\Messenger\Transport\Receiver\QueueReceiverInterface;
use Symfony\Component\Messenger\Transport\SetupableTransportInterface;
use Symfony\Component\Messenger\Transport\TransportInterface;
use Throwable;

/**
 * Garde le consommateur du transport `async` en vie quand RabbitMQ est injoignable.
 *
 * `Worker::run()` appelle `$receiver->get()` **sans le protéger** : un broker arrêté faisait donc
 * mourir `messenger:consume async` à chaque essai (« Could not connect to the AMQP server »).
 * Supervisor le relançait, mais une commande qui meurt avant `startsecs` compte comme un démarrage
 * raté : au bout de `startretries`, soit environ quatre minutes de panne, il la passait `FATAL`, et
 * seul un `supervisorctl start` à la main la remettait en route. Mesuré par le check d'autonomie du
 * 2026-12-11. Aucun message n'est encore routé vers `async` : sans ce décorateur, le premier qui le
 * serait hériterait d'un consommateur qui ne survit pas à une panne du broker.
 *
 * Ce décorateur reconnaît l'indisponibilité, journalise, **attend** — 1 s, doublé à chaque échec,
 * plafonné à 30 s — puis rend « aucun message ». Le worker reste en vie et reprend la file dès le
 * retour du broker. C'est le motif de `DatabaseOutageTolerantTransport`, pour une autre dépendance.
 *
 * ## Ce qui compte comme « injoignable »
 *
 * Une `TransportException` dont la chaîne de causes contient une `AMQPConnectionException` : connexion
 * impossible (le transport Symfony l'enveloppe dans une `AMQPException` « Could not connect… »), ou
 * connexion coupée en pleine lecture, que le récepteur a déjà tenté une fois de rouvrir.
 *
 * **Tout le reste remonte tel quel** : une file ou un exchange absents, une erreur de canal, un corps
 * illisible (`MessageDecodingFailedException`) ne se résoudront pas en attendant, et le processus
 * doit mourir bruyamment.
 *
 * Une limite connue : RabbitMQ refuse des identifiants faux par une `AMQPConnectionException`
 * (`ACCESS_REFUSED`). Une configuration fausse fait donc attendre ce consommateur au lieu de le tuer.
 * Elle ne passe pas inaperçue pour autant : chaque essai journalise un avertissement.
 *
 * ## Le récepteur AMQP est un générateur
 *
 * `AmqpReceiver::get()` contient un `yield from` : l'appeler ne fait **rien**, la lecture a lieu quand
 * le worker itère le résultat. Un `try/catch` autour du seul appel n'attraperait aucune erreur. D'où
 * `iterator_to_array()` : la lecture a lieu ici, dans le `try`. Le récepteur ne rend qu'une enveloppe
 * par file et par appel, la matérialiser ne coûte rien.
 *
 * ## Le retour du broker n'a pas besoin d'autre preuve
 *
 * La lecture AMQP est synchrone (`basic.get`) : un `get()` qui rend la main sans lever a réellement
 * interrogé le broker. Rien n'est non plus à jeter après l'échec : avant chaque lecture, la
 * `Connection` Symfony abandonne un canal déconnecté (`clearWhenDisconnected()`), et le suivant
 * rouvre la connexion.
 *
 * ## Il reprend toutes les capacités du transport
 *
 * `AmqpTransport` est aussi `QueueReceiver` (`--queues`), `Setupable`, `Closeable` et
 * `MessageCountAware`. Messenger active chacune de ces fonctions par `instanceof` sur le transport :
 * un décorateur qui en oublierait une la ferait disparaître **sans erreur**. Chacune délègue donc au
 * transport décoré, et `getFromQueues()` est protégé comme `get()`.
 */
#[AsDecorator(decorates: 'messenger.transport.async')]
final class BrokerOutageTolerantTransport implements TransportInterface, QueueReceiverInterface, SetupableTransportInterface, CloseableTransportInterface, MessageCountAwareInterface
{
    private const int MAX_WAIT_SECONDS = 30;

    private int $failedAttempts = 0;

    public function __construct(
        #[AutowireDecorated]
        private readonly TransportInterface $inner,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function get(): iterable
    {
        return $this->receive(fn (): iterable => $this->inner->get());
    }

    public function getFromQueues(array $queueNames): iterable
    {
        return $this->receive(fn (): iterable => $this->queueReceiver()->getFromQueues($queueNames));
    }

    public function ack(Envelope $envelope): void
    {
        $this->inner->ack($envelope);
    }

    public function reject(Envelope $envelope): void
    {
        $this->inner->reject($envelope);
    }

    public function send(Envelope $envelope): Envelope
    {
        return $this->inner->send($envelope);
    }

    public function setup(): void
    {
        if ($this->inner instanceof SetupableTransportInterface) {
            $this->inner->setup();
        }
    }

    public function close(): void
    {
        if ($this->inner instanceof CloseableTransportInterface) {
            $this->inner->close();
        }
    }

    public function getMessageCount(): int
    {
        if (!$this->inner instanceof MessageCountAwareInterface) {
            throw new LogicException(sprintf('The decorated transport %s cannot count its messages.', $this->inner::class));
        }

        return $this->inner->getMessageCount();
    }

    /**
     * @param callable(): iterable<Envelope> $reception
     *
     * @return list<Envelope>
     */
    private function receive(callable $reception): array
    {
        try {
            $envelopes = iterator_to_array($reception(), false);
        } catch (TransportException $exception) {
            if (!$this->isUnavailability($exception)) {
                throw $exception;
            }

            $this->waitBeforeNextAttempt($exception);

            return [];
        }

        $this->noteTheBrokerIsBack();

        return $envelopes;
    }

    private function queueReceiver(): QueueReceiverInterface
    {
        if (!$this->inner instanceof QueueReceiverInterface) {
            throw new LogicException(sprintf('The decorated transport %s cannot receive from named queues.', $this->inner::class));
        }

        return $this->inner;
    }

    private function noteTheBrokerIsBack(): void
    {
        if (0 === $this->failedAttempts) {
            return;
        }

        $this->logger->info('Message broker reachable again after {attempts} failed attempts.', [
            'attempts' => $this->failedAttempts,
        ]);
        $this->failedAttempts = 0;
    }

    private function waitBeforeNextAttempt(TransportException $exception): void
    {
        ++$this->failedAttempts;
        $seconds = min(2 ** ($this->failedAttempts - 1), self::MAX_WAIT_SECONDS);

        $this->logger->warning('Message broker unreachable, the consumer waits {seconds} s before attempt {attempt}.', [
            'seconds' => $seconds,
            'attempt' => $this->failedAttempts + 1,
            'exception' => $exception,
        ]);

        $this->clock->sleep($seconds);
    }

    private function isUnavailability(TransportException $exception): bool
    {
        for ($cause = $exception->getPrevious(); $cause instanceof Throwable; $cause = $cause->getPrevious()) {
            if ($cause instanceof AMQPConnectionException) {
                return true;
            }
        }

        return false;
    }
}
