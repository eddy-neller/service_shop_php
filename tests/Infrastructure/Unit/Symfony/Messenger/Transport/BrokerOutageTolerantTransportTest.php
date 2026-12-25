<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Unit\Symfony\Messenger\Transport;

use AMQPConnectionException;
use AMQPException;
use AMQPQueueException;
use App\Infrastructure\Symfony\Messenger\Transport\BrokerOutageTolerantTransport;
use Generator;
use LogicException;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\Logger;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Messenger\Bridge\Amqp\Transport\AmqpTransport;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\MessageDecodingFailedException;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\Transport\TransportInterface;
use Throwable;

final class BrokerOutageTolerantTransportTest extends TestCase
{
    private const string START = '2026-12-11 00:00:00';

    /** Le transport reellement decore en production : il porte les capacites a conserver. */
    private AmqpTransport&Stub $inner;

    private MockClock $clock;

    private TestHandler $logs;

    private Logger $logger;

    private BrokerOutageTolerantTransport $transport;

    protected function setUp(): void
    {
        $this->inner = $this->createStub(AmqpTransport::class);
        $this->clock = new MockClock(self::START);
        $this->logs = new TestHandler();
        $this->logger = new Logger('test', [$this->logs]);

        $this->transport = new BrokerOutageTolerantTransport($this->inner, $this->clock, $this->logger);
    }

    /**
     * Le broker injoignable, sous les formes relevees en arretant RabbitMQ : le consommateur attend
     * au lieu de mourir. C'est ce qui l'empeche de finir `FATAL` sous Supervisor apres quatre minutes
     * de panne, et de rester arrete jusqu'a une relance a la main.
     */
    #[DataProvider('unreachableBroker')]
    public function testItWaitsInsteadOfDyingWhenTheBrokerIsUnreachable(TransportException $failure): void
    {
        $this->inner->method('get')->willReturnCallback(fn (): Generator => $this->throwing($failure));

        self::assertSame([], $this->transport->get());
        self::assertSame(1, $this->secondsWaited());
        self::assertTrue($this->logs->hasWarningThatContains('Message broker unreachable'));
    }

    /**
     * @return iterable<string, array{TransportException}>
     */
    public static function unreachableBroker(): iterable
    {
        yield 'conteneur arrete : connexion impossible' => [self::receiverFailure(new AMQPException(
            'Could not connect to the AMQP server. Please verify the provided DSN.',
            0,
            new AMQPConnectionException('Socket error: could not connect to host.'),
        ))];
        yield 'connexion coupee en pleine lecture' => [self::receiverFailure(new AMQPConnectionException('Library error: a socket error occurred'))];
    }

    /**
     * **Le piege du generateur.** `AmqpReceiver::get()` ne fait rien a l'appel : l'erreur survient
     * quand on itere. Les cas ci-dessus le reproduisent deja ; celui-ci verifie qu'une reception
     * reussie, elle aussi differee, rend bien ses messages.
     */
    public function testItReturnsTheMessagesOfADeferredReception(): void
    {
        $envelope = new Envelope(new stdClass());
        $this->inner->method('get')->willReturnCallback(static fn (): Generator => yield $envelope);

        self::assertSame([$envelope], $this->transport->get());
    }

    /**
     * `--queues` passe par `getFromQueues()`, et non par `get()` : il doit etre protege de meme.
     */
    public function testItProtectsTheReceptionFromNamedQueuesToo(): void
    {
        $this->inner->method('getFromQueues')->willReturnCallback(fn (): Generator => $this->throwing($this->brokerDown()));

        self::assertSame([], $this->transport->getFromQueues(['messages']));
        self::assertSame(1, $this->secondsWaited());
    }

    /**
     * L'attente double a chaque echec, et plafonne a 30 s : le retour du broker est vu en 30 s au
     * plus, sans le marteler pendant une longue panne.
     */
    public function testItWaitsLongerAtEachFailureUpToThirtySeconds(): void
    {
        $this->inner->method('get')->willReturnCallback(fn (): Generator => $this->throwing($this->brokerDown()));

        $waits = [];
        for ($attempt = 0; $attempt < 7; ++$attempt) {
            $before = $this->secondsWaited();
            $this->transport->get();
            $waits[] = $this->secondsWaited() - $before;
        }

        self::assertSame([1, 2, 4, 8, 16, 30, 30], $waits);
    }

    /**
     * Au retour du broker, les messages sont rendus, le retour est journalise, et l'attente repart
     * de 1 s : une panne suivante ne commence pas au plafond.
     */
    public function testItResumesAndStartsOverOnceTheBrokerIsBack(): void
    {
        $down = $this->brokerDown();
        $envelope = new Envelope(new stdClass());
        $this->inner->method('get')->willReturnCallback(function () use ($down, $envelope): Generator {
            static $calls = 0;

            return match ($calls++) {
                0, 1, 3 => $this->throwing($down),
                default => (static fn (): Generator => yield $envelope)(),
            };
        });

        $this->transport->get();
        $this->transport->get();
        self::assertSame([$envelope], $this->transport->get());
        self::assertTrue($this->logs->hasRecordThatPasses(
            static fn (LogRecord $record): bool => str_contains($record->message, 'Message broker reachable again') && 2 === $record->context['attempts'],
            Level::Info,
        ));

        $before = $this->secondsWaited();
        $this->transport->get();
        self::assertSame(1, $this->secondsWaited() - $before);
    }

    /**
     * Le temoin des precedents : une erreur qui n'est **pas** une indisponibilite remonte, sans
     * attendre. Une file absente ou un corps illisible ne se resoudront pas en attendant : le
     * processus doit mourir bruyamment, pas attendre en silence.
     */
    #[DataProvider('permanentFailure')]
    public function testItLetsAnyOtherFailureThrough(Throwable $failure): void
    {
        $this->inner->method('get')->willReturnCallback(fn (): Generator => $this->throwing($failure));

        try {
            $this->transport->get();
            self::fail('Une erreur qui n est pas une indisponibilite doit remonter.');
        } catch (Throwable $e) {
            self::assertSame($failure, $e);
        }

        self::assertSame(0, $this->secondsWaited());
    }

    /**
     * @return iterable<string, array{Throwable}>
     */
    public static function permanentFailure(): iterable
    {
        yield 'file absente' => [self::receiverFailure(new AMQPQueueException("Server channel error: 404, message: NOT_FOUND - no queue 'messages'"))];
        yield 'corps illisible' => [new MessageDecodingFailedException('Could not decode message.')];
    }

    /**
     * Messenger active chaque capacite par `instanceof` sur le transport : en oublier une la ferait
     * disparaitre sans erreur. `send()` est le chemin par lequel l'API mettra un message en file.
     */
    public function testItKeepsEveryCapabilityOfTheDecoratedTransport(): void
    {
        $envelope = new Envelope(new stdClass());
        $inner = $this->createMock(AmqpTransport::class);
        $transport = new BrokerOutageTolerantTransport($inner, $this->clock, $this->logger);

        $inner->expects($this->once())->method('ack')->with($envelope);
        $inner->expects($this->once())->method('reject')->with($envelope);
        $inner->expects($this->once())->method('send')->with($envelope)->willReturn($envelope);
        $inner->expects($this->once())->method('setup');
        $inner->expects($this->once())->method('close');
        $inner->expects($this->once())->method('getMessageCount')->willReturn(3);

        $transport->ack($envelope);
        $transport->reject($envelope);
        self::assertSame($envelope, $transport->send($envelope));
        $transport->setup();
        $transport->close();
        self::assertSame(3, $transport->getMessageCount());
    }

    /**
     * Un transport decore qui ne sait ni compter ses messages ni lire une file nommee : le
     * decorateur le dit au lieu de rendre un faux zero ou une liste vide, qui feraient croire a une
     * file vide. La commande echoue alors avec le nom du transport en cause.
     */
    public function testItRefusesACapabilityTheDecoratedTransportLacks(): void
    {
        $transport = new BrokerOutageTolerantTransport($this->createStub(TransportInterface::class), $this->clock, $this->logger);

        try {
            $transport->getMessageCount();
            self::fail('getMessageCount() should refuse a transport that cannot count.');
        } catch (LogicException $exception) {
            self::assertStringContainsString('cannot count its messages', $exception->getMessage());
        }

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('cannot receive from named queues');

        $transport->getFromQueues(['messages']);
    }

    private function secondsWaited(): int
    {
        return $this->clock->now()->getTimestamp() - (new MockClock(self::START))->now()->getTimestamp();
    }

    private function brokerDown(): TransportException
    {
        return self::receiverFailure(new AMQPException(
            'Could not connect to the AMQP server. Please verify the provided DSN.',
            0,
            new AMQPConnectionException('Socket error: could not connect to host.'),
        ));
    }

    /** Ce que `AmqpReceiver` leve pour toute erreur AMQP. */
    private static function receiverFailure(AMQPException $cause): TransportException
    {
        return new TransportException($cause->getMessage(), 0, $cause);
    }

    /**
     * Un generateur qui echoue **a l'iteration**, comme `AmqpReceiver::get()`. `yield from []` en
     * fait un generateur sans `yield` mort apres le `throw`, que Rector retirerait.
     *
     * @return Generator<int, Envelope>
     */
    private function throwing(Throwable $failure): Generator
    {
        yield from [];

        throw $failure;
    }
}
