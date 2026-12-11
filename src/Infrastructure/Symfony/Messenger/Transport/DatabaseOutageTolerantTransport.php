<?php

declare(strict_types=1);

namespace App\Infrastructure\Symfony\Messenger\Transport;

use LogicException;
use MongoDB\Driver\Exception\AuthenticationException;
use MongoDB\Driver\Exception\ConnectionException;
use MongoDB\Driver\Exception\Exception as MongoDriverException;
use MongoDB\Driver\Exception\ServerException;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\Attribute\AutowireDecorated;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\Receiver\ListableReceiverInterface;
use Symfony\Component\Messenger\Transport\Receiver\MessageCountAwareInterface;
use Symfony\Component\Messenger\Transport\TransportInterface;

/**
 * Garde le consommateur de l'outbox `domain_events` en vie quand MongoDB est injoignable.
 *
 * `Worker::run()` appelle `$receiver->get()` **sans le protéger** : une base arrêtée faisait donc
 * mourir `messenger:consume domain_events` à chaque essai — la réservation d'un message est un
 * `findOneAndUpdate`, et le pilote lève aussitôt « No suitable servers found ». Supervisor relançait
 * la commande, mais une commande qui meurt avant `startsecs` compte comme un démarrage raté : au bout
 * de `startretries`, soit environ quatre minutes de panne, il la passait `FATAL`, et seul un
 * `supervisorctl start` à la main la remettait en route.
 *
 * Ce décorateur reconnaît l'indisponibilité, journalise, **attend** — 1 s, doublé à chaque échec,
 * plafonné à 30 s — puis rend « aucun message ». Le worker reste en vie et reprend l'outbox dès le
 * retour de la base, quel que soit le gestionnaire de processus : Supervisor aujourd'hui, Kubernetes
 * demain, où la même panne aurait produit un `CrashLoopBackOff`. C'est le même motif que
 * `BusOutageTolerantTransport`, pour une autre dépendance.
 *
 * ## Ce qui compte comme « injoignable »
 *
 * `MongoOutboxTransport` laisse passer les exceptions du pilote telles quelles ; elles sont examinées
 * ici :
 *
 * - une `ConnectionException` : aucun serveur joignable (`ConnectionTimeoutException`, levée tout de
 *   suite puisque PHP tente la sélection une seule fois), ou socket coupée en pleine commande ;
 * - une `ServerException` portant un des codes que la spécification des écritures rejouables tient
 *   pour transitoires : serveur qui s'arrête, primaire qui change ou n'est pas encore élu — le replica
 *   set `rs0` n'a pas de primaire pendant les secondes qui suivent son redémarrage.
 *
 * **Tout le reste remonte tel quel**, et d'abord l'`AuthenticationException`, pourtant sous-classe de
 * `ConnectionException` : des identifiants faux ne se corrigeront pas en attendant, et le processus
 * doit mourir bruyamment.
 *
 * ## Le retour de la base n'a pas besoin d'autre preuve
 *
 * La réservation est synchrone : un `get()` qui rend la main sans lever a réellement interrogé la
 * base. Rien n'est non plus à jeter après l'échec : le pilote rouvre ses connexions de lui-même.
 *
 * ## Il reprend toutes les capacités du transport
 *
 * `MongoOutboxTransport` est aussi `MessageCountAware` et `Listable`. Messenger active chacune de ces
 * fonctions par `instanceof` sur le transport : un décorateur qui en oublierait une la ferait
 * disparaître **sans erreur** (`messenger:stats` cesserait de lister la file). Chacune délègue donc
 * au transport décoré.
 */
#[AsDecorator(decorates: 'messenger.transport.domain_events')]
final class DatabaseOutageTolerantTransport implements TransportInterface, MessageCountAwareInterface, ListableReceiverInterface
{
    private const int MAX_WAIT_SECONDS = 30;

    /**
     * Codes serveur transitoires : HostUnreachable, HostNotFound, NetworkTimeout, ShutdownInProgress,
     * PrimarySteppedDown, SocketException, NotWritablePrimary, InterruptedAtShutdown,
     * InterruptedDueToReplStateChange, NotPrimaryNoSecondaryOk, NotPrimaryOrSecondary.
     */
    private const array TRANSIENT_SERVER_CODES = [6, 7, 89, 91, 189, 9001, 10107, 11600, 11602, 13435, 13436];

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
        try {
            $envelopes = iterator_to_array($this->inner->get(), false);
        } catch (MongoDriverException $exception) {
            if (!$this->isUnavailability($exception)) {
                throw $exception;
            }

            $this->waitBeforeNextAttempt($exception);

            return [];
        }

        $this->noteTheDatabaseIsBack();

        return $envelopes;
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

    public function getMessageCount(): int
    {
        if (!$this->inner instanceof MessageCountAwareInterface) {
            throw new LogicException(sprintf('The decorated transport %s cannot count its messages.', $this->inner::class));
        }

        return $this->inner->getMessageCount();
    }

    public function all(?int $limit = null): iterable
    {
        return $this->listable()->all($limit);
    }

    public function find(mixed $id): ?Envelope
    {
        return $this->listable()->find($id);
    }

    private function listable(): ListableReceiverInterface
    {
        if (!$this->inner instanceof ListableReceiverInterface) {
            throw new LogicException(sprintf('The decorated transport %s cannot list its messages.', $this->inner::class));
        }

        return $this->inner;
    }

    private function noteTheDatabaseIsBack(): void
    {
        if (0 === $this->failedAttempts) {
            return;
        }

        $this->logger->info('Outbox database reachable again after {attempts} failed attempts.', [
            'attempts' => $this->failedAttempts,
        ]);
        $this->failedAttempts = 0;
    }

    private function waitBeforeNextAttempt(MongoDriverException $exception): void
    {
        ++$this->failedAttempts;
        $seconds = min(2 ** ($this->failedAttempts - 1), self::MAX_WAIT_SECONDS);

        $this->logger->warning('Outbox database unreachable, the consumer waits {seconds} s before attempt {attempt}.', [
            'seconds' => $seconds,
            'attempt' => $this->failedAttempts + 1,
            'exception' => $exception,
        ]);

        $this->clock->sleep($seconds);
    }

    private function isUnavailability(MongoDriverException $exception): bool
    {
        if ($exception instanceof AuthenticationException) {
            return false;
        }

        if ($exception instanceof ConnectionException) {
            return true;
        }

        return $exception instanceof ServerException
            && in_array($exception->getCode(), self::TRANSIENT_SERVER_CODES, true);
    }
}
