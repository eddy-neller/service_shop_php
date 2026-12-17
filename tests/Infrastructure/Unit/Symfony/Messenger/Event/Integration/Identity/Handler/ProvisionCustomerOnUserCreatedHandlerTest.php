<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Unit\Symfony\Messenger\Event\Integration\Identity\Handler;

use App\Application\Customer\UseCase\Command\ProvisionCustomerForAccount\ProvisionCustomerForAccountCommand;
use App\Application\Shared\CQRS\Command\CommandBusInterface;
use App\Application\Shared\CQRS\Command\CommandInterface;
use App\Infrastructure\Symfony\Messenger\Event\Inbox\ProcessedEventLedgerInterface;
use App\Infrastructure\Symfony\Messenger\Event\Inbox\ProcessedEventSource;
use App\Infrastructure\Symfony\Messenger\Event\Integration\Identity\Handler\ProvisionCustomerOnUserCreatedHandler;
use App\Infrastructure\Symfony\Messenger\Event\Integration\Identity\Message\UserCreatedByAdminIntegrationEvent;
use App\Infrastructure\Symfony\Messenger\Event\Integration\Identity\Message\UserIntegrationEvent;
use App\Infrastructure\Symfony\Messenger\Event\Integration\Identity\Message\UserRegisteredIntegrationEvent;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ProvisionCustomerOnUserCreatedHandlerTest extends TestCase
{
    private const string EVENT_ID = '018f3a40-0000-7000-8000-000000000001';

    private const string ACCOUNT_ID = '550e8400-e29b-41d4-a716-446655440011';

    private CommandBusInterface&MockObject $commandBus;

    private ProcessedEventLedgerInterface&MockObject $ledger;

    private ProvisionCustomerOnUserCreatedHandler $handler;

    protected function setUp(): void
    {
        $this->commandBus = $this->createMock(CommandBusInterface::class);
        $this->ledger = $this->createMock(ProcessedEventLedgerInterface::class);

        $this->handler = new ProvisionCustomerOnUserCreatedHandler($this->commandBus, $this->ledger);
    }

    /**
     * Les deux types du contrat declenchent la meme commande : le shop a besoin du meme client,
     * qu'un visiteur s'inscrive ou qu'un administrateur cree le compte.
     */
    #[DataProvider('creationEvents')]
    public function testItTranslatesTheEventIntoAProvisioningCommand(string $method, UserIntegrationEvent $event): void
    {
        $this->theLedgerRunsTheEffect();
        $this->expectTheCommandToBeDispatched();

        $this->handler->{$method}($event);
    }

    /**
     * @return iterable<string, array{string, UserIntegrationEvent}>
     */
    public static function creationEvents(): iterable
    {
        yield 'inscription' => ['onUserRegistered', new UserRegisteredIntegrationEvent(
            self::EVENT_ID,
            self::ACCOUNT_ID,
            new DateTimeImmutable('2026-09-15 12:00:00'),
        )];

        yield 'creation admin' => ['onUserCreatedByAdmin', new UserCreatedByAdminIntegrationEvent(
            self::EVENT_ID,
            self::ACCOUNT_ID,
            new DateTimeImmutable('2026-09-15 12:00:00'),
        )];
    }

    /** Livraison au-moins-une-fois : un evenement deja traite ne doit rien declencher. */
    public function testItSkipsAnEventItHasAlreadyProcessed(): void
    {
        // `once()` n'execute pas l'effet : c'est ce que fait l'inbox sur un evenement deja traite.
        $this->ledger->expects($this->once())->method('once')
            ->with(self::EVENT_ID, ProvisionCustomerOnUserCreatedHandler::class, ProcessedEventSource::Bus);
        $this->commandBus->expects($this->never())->method('dispatch');

        $this->handler->onUserRegistered($this->anEvent());
    }

    /** L'echec doit atteindre `once()`, qui ne marque alors rien : le message sera rejoue. */
    public function testItLetsACommandFailureThrough(): void
    {
        $this->theLedgerRunsTheEffect();
        $this->commandBus->expects($this->once())->method('dispatch')
            ->willThrowException(new RuntimeException('mongodb indisponible'));

        $this->expectException(RuntimeException::class);

        $this->handler->onUserRegistered($this->anEvent());
    }

    /** L'inbox laisse passer l'evenement : elle execute l'effet qu'on lui confie. */
    private function theLedgerRunsTheEffect(): void
    {
        $this->ledger->expects($this->once())->method('once')
            ->with(self::EVENT_ID, ProvisionCustomerOnUserCreatedHandler::class, ProcessedEventSource::Bus)
            ->willReturnCallback(static function (string $eventId, string $handler, ProcessedEventSource $source, callable $effect): void {
                $effect();
            });
    }

    private function expectTheCommandToBeDispatched(): void
    {
        $this->commandBus->expects($this->once())->method('dispatch')
            ->willReturnCallback(function (CommandInterface $command): null {
                self::assertInstanceOf(ProvisionCustomerForAccountCommand::class, $command);
                self::assertSame(self::ACCOUNT_ID, $command->userAccountId);

                return null;
            });
    }

    private function anEvent(): UserRegisteredIntegrationEvent
    {
        return new UserRegisteredIntegrationEvent(
            self::EVENT_ID,
            self::ACCOUNT_ID,
            new DateTimeImmutable('2026-09-15 12:00:00'),
        );
    }
}
