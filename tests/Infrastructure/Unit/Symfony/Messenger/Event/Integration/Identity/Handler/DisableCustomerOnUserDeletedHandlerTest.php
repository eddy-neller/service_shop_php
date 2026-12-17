<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Unit\Symfony\Messenger\Event\Integration\Identity\Handler;

use App\Application\Customer\UseCase\Command\DisableCustomerForAccount\DisableCustomerForAccountCommand;
use App\Application\Shared\CQRS\Command\CommandBusInterface;
use App\Application\Shared\CQRS\Command\CommandInterface;
use App\Infrastructure\Symfony\Messenger\Event\Inbox\ProcessedEventLedgerInterface;
use App\Infrastructure\Symfony\Messenger\Event\Inbox\ProcessedEventSource;
use App\Infrastructure\Symfony\Messenger\Event\Integration\Identity\Handler\DisableCustomerOnUserDeletedHandler;
use App\Infrastructure\Symfony\Messenger\Event\Integration\Identity\Message\UserDeletedIntegrationEvent;
use DateTimeImmutable;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class DisableCustomerOnUserDeletedHandlerTest extends TestCase
{
    private const string EVENT_ID = '018f3a40-0000-7000-8000-000000000002';

    private const string ACCOUNT_ID = '550e8400-e29b-41d4-a716-446655440011';

    private CommandBusInterface&MockObject $commandBus;

    private ProcessedEventLedgerInterface&MockObject $ledger;

    private DisableCustomerOnUserDeletedHandler $handler;

    protected function setUp(): void
    {
        $this->commandBus = $this->createMock(CommandBusInterface::class);
        $this->ledger = $this->createMock(ProcessedEventLedgerInterface::class);

        $this->handler = new DisableCustomerOnUserDeletedHandler($this->commandBus, $this->ledger);
    }

    public function testItTranslatesTheEventIntoADisablingCommand(): void
    {
        $this->theLedgerRunsTheEffect();
        $this->expectTheCommandToBeDispatched();

        ($this->handler)($this->anEvent());
    }

    public function testItSkipsAnEventItHasAlreadyProcessed(): void
    {
        // `once()` n'execute pas l'effet : c'est ce que fait l'inbox sur un evenement deja traite.
        $this->ledger->expects($this->once())->method('once')
            ->with(self::EVENT_ID, DisableCustomerOnUserDeletedHandler::class, ProcessedEventSource::Bus);
        $this->commandBus->expects($this->never())->method('dispatch');

        ($this->handler)($this->anEvent());
    }

    public function testItLetsACommandFailureThrough(): void
    {
        $this->theLedgerRunsTheEffect();
        $this->commandBus->expects($this->once())->method('dispatch')
            ->willThrowException(new RuntimeException('mongodb indisponible'));

        $this->expectException(RuntimeException::class);

        ($this->handler)($this->anEvent());
    }

    /** L'inbox laisse passer l'evenement : elle execute l'effet qu'on lui confie. */
    private function theLedgerRunsTheEffect(): void
    {
        $this->ledger->expects($this->once())->method('once')
            ->with(self::EVENT_ID, DisableCustomerOnUserDeletedHandler::class, ProcessedEventSource::Bus)
            ->willReturnCallback(static function (string $eventId, string $handler, ProcessedEventSource $source, callable $effect): void {
                $effect();
            });
    }

    private function expectTheCommandToBeDispatched(): void
    {
        $this->commandBus->expects($this->once())->method('dispatch')
            ->willReturnCallback(function (CommandInterface $command): null {
                self::assertInstanceOf(DisableCustomerForAccountCommand::class, $command);
                self::assertSame(self::ACCOUNT_ID, $command->userAccountId);

                return null;
            });
    }

    private function anEvent(): UserDeletedIntegrationEvent
    {
        return new UserDeletedIntegrationEvent(
            self::EVENT_ID,
            self::ACCOUNT_ID,
            new DateTimeImmutable('2026-09-15 12:00:00'),
        );
    }
}
