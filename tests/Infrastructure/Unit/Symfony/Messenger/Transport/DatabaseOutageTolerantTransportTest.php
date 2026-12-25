<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Unit\Symfony\Messenger\Transport;

use App\Infrastructure\Symfony\Messenger\Transport\DatabaseOutageTolerantTransport;
use LogicException;
use MongoDB\Driver\Exception\AuthenticationException;
use MongoDB\Driver\Exception\ConnectionException;
use MongoDB\Driver\Exception\ConnectionTimeoutException;
use MongoDB\Driver\Exception\ServerException;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\Logger;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\TransportInterface;
use Throwable;

final class DatabaseOutageTolerantTransportTest extends TestCase
{
    private const string START = '2026-12-11 00:00:00';

    /** Les capacites de `MongoOutboxTransport`, final, donc simule par ses interfaces. */
    private OutboxTransportCapabilities&Stub $inner;

    private MockClock $clock;

    private TestHandler $logs;

    private Logger $logger;

    private DatabaseOutageTolerantTransport $transport;

    protected function setUp(): void
    {
        $this->inner = $this->createStub(OutboxTransportCapabilities::class);
        $this->clock = new MockClock(self::START);
        $this->logs = new TestHandler();
        $this->logger = new Logger('test', [$this->logs]);

        $this->transport = new DatabaseOutageTolerantTransport($this->inner, $this->clock, $this->logger);
    }

    /**
     * La base injoignable, sous les formes relevees en arretant MongoDB et celles d'un replica set
     * qui redemarre : le consommateur attend au lieu de mourir. C'est ce qui l'empeche de finir
     * `FATAL` sous Supervisor apres quatre minutes de panne.
     */
    #[DataProvider('unreachableDatabase')]
    public function testItWaitsInsteadOfDyingWhenTheDatabaseIsUnreachable(Throwable $failure): void
    {
        $this->inner->method('get')->willThrowException($failure);

        self::assertSame([], $this->transport->get());
        self::assertSame(1, $this->secondsWaited());
        self::assertTrue($this->logs->hasWarningThatContains('Outbox database unreachable'));
    }

    /**
     * @return iterable<string, array{Throwable}>
     */
    public static function unreachableDatabase(): iterable
    {
        yield 'conteneur arrete : aucun serveur joignable' => [new ConnectionTimeoutException("No suitable servers found (`serverSelectionTryOnce` set): [Failed to resolve 'mongodb']")];
        yield 'socket coupee en pleine commande' => [new ConnectionException('Failed to send "findAndModify" command with database "service_shop": Failed to read 4 bytes: socket error or timeout')];
        yield 'serveur qui s arrete' => [new ServerException('interrupted at shutdown', 11600)];
        yield 'primaire pas encore elu' => [new ServerException('not primary and secondaryOk=false', 13435)];
    }

    /**
     * L'attente double a chaque echec, et plafonne a 30 s : le retour de la base est vu en 30 s au
     * plus, sans la marteler pendant une longue panne.
     */
    public function testItWaitsLongerAtEachFailureUpToThirtySeconds(): void
    {
        $this->inner->method('get')->willThrowException(new ConnectionTimeoutException('No suitable servers found'));

        $waits = [];
        for ($attempt = 0; $attempt < 7; ++$attempt) {
            $before = $this->secondsWaited();
            $this->transport->get();
            $waits[] = $this->secondsWaited() - $before;
        }

        self::assertSame([1, 2, 4, 8, 16, 30, 30], $waits);
    }

    /**
     * Au retour de la base, les messages sont rendus, le retour est journalise, et l'attente repart
     * de 1 s : une panne suivante ne commence pas au plafond. Un `get()` qui rend la main suffit
     * comme preuve : la reservation est synchrone.
     */
    public function testItResumesAndStartsOverOnceTheDatabaseIsBack(): void
    {
        $down = new ConnectionTimeoutException('No suitable servers found');
        $envelope = new Envelope(new stdClass());
        $this->inner->method('get')->willReturnCallback(static function () use ($down, $envelope): array {
            static $calls = 0;

            return match ($calls++) {
                0, 1, 3 => throw $down,
                default => [$envelope],
            };
        });

        $this->transport->get();
        $this->transport->get();
        self::assertSame([$envelope], $this->transport->get());
        self::assertTrue($this->logs->hasRecordThatPasses(
            static fn (LogRecord $record): bool => str_contains($record->message, 'Outbox database reachable again') && 2 === $record->context['attempts'],
            Level::Info,
        ));

        $before = $this->secondsWaited();
        $this->transport->get();
        self::assertSame(1, $this->secondsWaited() - $before);
    }

    /**
     * Le temoin des precedents : une erreur qui n'est **pas** une indisponibilite remonte, sans
     * attendre. Des identifiants refuses — pourtant une `ConnectionException` pour le pilote — ou un
     * code serveur permanent ne se resoudront pas en attendant : le processus doit mourir
     * bruyamment, pas attendre en silence.
     */
    #[DataProvider('permanentFailure')]
    public function testItLetsAnyOtherDatabaseFailureThrough(Throwable $failure): void
    {
        $this->inner->method('get')->willThrowException($failure);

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
        yield 'identifiants refuses' => [new AuthenticationException('Authentication failed.')];
        yield 'droits insuffisants' => [new ServerException('not authorized on service_shop', 13)];
    }

    /**
     * Messenger active chaque capacite par `instanceof` sur le transport : en oublier une la ferait
     * disparaitre sans erreur (`messenger:stats` cesserait de lister la file).
     */
    public function testItKeepsEveryCapabilityOfTheDecoratedTransport(): void
    {
        $envelope = new Envelope(new stdClass());
        $inner = $this->createMock(OutboxTransportCapabilities::class);
        $transport = new DatabaseOutageTolerantTransport($inner, $this->clock, $this->logger);

        $inner->expects($this->once())->method('ack')->with($envelope);
        $inner->expects($this->once())->method('reject')->with($envelope);
        $inner->expects($this->once())->method('send')->with($envelope)->willReturn($envelope);
        $inner->expects($this->once())->method('getMessageCount')->willReturn(3);
        $inner->expects($this->once())->method('all')->with(10)->willReturn([$envelope]);
        $inner->expects($this->once())->method('find')->with('42')->willReturn($envelope);

        $transport->ack($envelope);
        $transport->reject($envelope);
        self::assertSame($envelope, $transport->send($envelope));
        self::assertSame(3, $transport->getMessageCount());
        self::assertSame([$envelope], $transport->all(10));
        self::assertSame($envelope, $transport->find('42'));
    }

    /**
     * Un transport decore qui ne sait ni compter ses messages ni les lister : le
     * decorateur le dit au lieu de rendre un faux zero ou une liste vide, qui feraient croire a une
     * file vide. La commande echoue alors avec le nom du transport en cause.
     */
    public function testItRefusesACapabilityTheDecoratedTransportLacks(): void
    {
        $transport = new DatabaseOutageTolerantTransport($this->createStub(TransportInterface::class), $this->clock, $this->logger);

        try {
            $transport->getMessageCount();
            self::fail('getMessageCount() should refuse a transport that cannot count.');
        } catch (LogicException $exception) {
            self::assertStringContainsString('cannot count its messages', $exception->getMessage());
        }

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('cannot list its messages');

        $transport->find('42');
    }

    private function secondsWaited(): int
    {
        return $this->clock->now()->getTimestamp() - (new MockClock(self::START))->now()->getTimestamp();
    }
}
