<?php

declare(strict_types=1);

namespace App\Tests\Domain\Customer\Unit\Event;

use App\Domain\Customer\Event\Address\AddressAddedEvent;
use App\Domain\Customer\Event\Address\AddressRemovedEvent;
use App\Domain\Customer\Event\Address\AddressUpdatedEvent;
use App\Domain\Customer\Event\Address\DefaultAddressChangedEvent;
use App\Domain\Customer\Event\AddressDomainEventInterface;
use App\Domain\Customer\Event\Customer\CustomerActivatedEvent;
use App\Domain\Customer\Event\Customer\CustomerCreatedEvent;
use App\Domain\Customer\Event\Customer\CustomerDisabledEvent;
use App\Domain\Customer\Event\CustomerDomainEventInterface;
use App\Domain\Customer\ValueObject\AddressId;
use App\Domain\Customer\ValueObject\CustomerId;
use App\Domain\Customer\ValueObject\UserAccountId;
use Closure;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Le contrat commun des evenements du client : chacun designe le client qui l'a emis, et le
 * compte d'identite qui le possede quand il en a un — un client provisionne sans compte n'en
 * porte aucun.
 *
 * Les evenements sont construits dans le test, pas dans le fournisseur : PHPUnit ne mesure pas
 * la couverture pendant un `#[DataProvider]` (docs/coverage.md).
 */
final class CustomerDomainEventTest extends TestCase
{
    private const string CUSTOMER_ID = '550e8400-e29b-41d4-a716-446655440011';

    private const string USER_ACCOUNT_ID = '550e8400-e29b-41d4-a716-446655440012';

    private const string ADDRESS_ID = '550e8400-e29b-41d4-a716-446655440013';

    /**
     * @param Closure(CustomerId, ?UserAccountId, DateTimeImmutable): CustomerDomainEventInterface $factory
     */
    #[DataProvider('customerEvents')]
    public function testCustomerEventDescribesTheFactOfItsCustomer(Closure $factory, string $expectedName): void
    {
        foreach ([UserAccountId::fromString(self::USER_ACCOUNT_ID), null] as $userAccountId) {
            $customerId = CustomerId::fromString(self::CUSTOMER_ID);
            $occurredOn = new DateTimeImmutable('2026-12-15 10:00:00');

            $event = $factory($customerId, $userAccountId, $occurredOn);

            $this->assertSame($customerId, $event->getCustomerId());
            $this->assertSame($userAccountId, $event->getUserAccountId());
            $this->assertSame(self::CUSTOMER_ID, $event->aggregateId());
            $this->assertSame($occurredOn, $event->occurredOn());
            $this->assertSame($expectedName, $event->eventName());
            $this->assertNotSame('', $event->eventId());
        }
    }

    /**
     * @return iterable<string, array{Closure(CustomerId, ?UserAccountId, DateTimeImmutable): CustomerDomainEventInterface, string}>
     */
    public static function customerEvents(): iterable
    {
        yield 'activated' => [static fn (CustomerId $id, ?UserAccountId $account, DateTimeImmutable $at): CustomerDomainEventInterface => new CustomerActivatedEvent($id, $account, $at), 'shop.customer.customer.activated'];
        yield 'created' => [static fn (CustomerId $id, ?UserAccountId $account, DateTimeImmutable $at): CustomerDomainEventInterface => new CustomerCreatedEvent($id, $account, $at), 'shop.customer.customer.created'];
        yield 'disabled' => [static fn (CustomerId $id, ?UserAccountId $account, DateTimeImmutable $at): CustomerDomainEventInterface => new CustomerDisabledEvent($id, $account, $at), 'shop.customer.customer.disabled'];
    }

    /**
     * @param Closure(CustomerId, ?UserAccountId, AddressId, DateTimeImmutable): AddressDomainEventInterface $factory
     */
    #[DataProvider('addressEvents')]
    public function testAddressEventDescribesTheFactOfItsCustomer(Closure $factory, string $expectedName): void
    {
        $customerId = CustomerId::fromString(self::CUSTOMER_ID);
        $userAccountId = UserAccountId::fromString(self::USER_ACCOUNT_ID);
        $addressId = AddressId::fromString(self::ADDRESS_ID);
        $occurredOn = new DateTimeImmutable('2026-12-15 10:00:00');

        $event = $factory($customerId, $userAccountId, $addressId, $occurredOn);

        $this->assertSame($customerId, $event->getCustomerId());
        $this->assertSame($userAccountId, $event->getUserAccountId());
        $this->assertSame($addressId, $event->getAddressId());
        $this->assertSame(self::CUSTOMER_ID, $event->aggregateId(), "L'agregat d'une adresse est son client.");
        $this->assertSame($occurredOn, $event->occurredOn());
        $this->assertSame($expectedName, $event->eventName());
        $this->assertNotSame('', $event->eventId());
    }

    /**
     * @return iterable<string, array{Closure(CustomerId, ?UserAccountId, AddressId, DateTimeImmutable): AddressDomainEventInterface, string}>
     */
    public static function addressEvents(): iterable
    {
        yield 'added' => [static fn (CustomerId $id, ?UserAccountId $account, AddressId $address, DateTimeImmutable $at): AddressDomainEventInterface => new AddressAddedEvent($id, $account, $address, $at), 'shop.customer.address.added'];
        yield 'removed' => [static fn (CustomerId $id, ?UserAccountId $account, AddressId $address, DateTimeImmutable $at): AddressDomainEventInterface => new AddressRemovedEvent($id, $account, $address, $at), 'shop.customer.address.removed'];
        yield 'updated' => [static fn (CustomerId $id, ?UserAccountId $account, AddressId $address, DateTimeImmutable $at): AddressDomainEventInterface => new AddressUpdatedEvent($id, $account, $address, $at), 'shop.customer.address.updated'];
        yield 'default changed' => [static fn (CustomerId $id, ?UserAccountId $account, AddressId $address, DateTimeImmutable $at): AddressDomainEventInterface => new DefaultAddressChangedEvent($id, $account, $address, $at), 'shop.customer.address.defaulted'];
    }
}
