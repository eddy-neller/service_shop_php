<?php

declare(strict_types=1);

namespace App\Tests\Domain\Ordering\Unit\Event;

use App\Domain\Catalog\ValueObject\ProductId;
use App\Domain\Customer\ValueObject\CustomerId;
use App\Domain\Ordering\Event\Cart\CartClearedEvent;
use App\Domain\Ordering\Event\Cart\CartCreatedEvent;
use App\Domain\Ordering\Event\Cart\CartLineAddedEvent;
use App\Domain\Ordering\Event\Cart\CartLineQuantityChangedEvent;
use App\Domain\Ordering\Event\Cart\CartLineRemovedEvent;
use App\Domain\Ordering\Event\CartLineDomainEventInterface;
use App\Domain\Ordering\Event\OrderingDomainEventInterface;
use App\Domain\Ordering\ValueObject\CartId;
use Closure;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Le contrat commun des evenements du panier : chacun designe le panier qui l'a emis et son
 * proprietaire, et ceux d'une ligne, le produit concerne.
 *
 * Les evenements sont construits dans le test, pas dans le fournisseur : PHPUnit ne mesure pas
 * la couverture pendant un `#[DataProvider]` (docs/coverage.md).
 */
final class OrderingDomainEventTest extends TestCase
{
    private const string CART_ID = '550e8400-e29b-41d4-a716-446655440021';

    private const string OWNER_ID = '550e8400-e29b-41d4-a716-446655440022';

    private const string PRODUCT_ID = '550e8400-e29b-41d4-a716-446655440023';

    /**
     * @param Closure(CartId, CustomerId, DateTimeImmutable): OrderingDomainEventInterface $factory
     */
    #[DataProvider('cartEvents')]
    public function testCartEventDescribesTheFactOfItsCart(Closure $factory, string $expectedName): void
    {
        $cartId = CartId::fromString(self::CART_ID);
        $ownerId = CustomerId::fromString(self::OWNER_ID);
        $occurredOn = new DateTimeImmutable('2026-12-15 10:00:00');

        $event = $factory($cartId, $ownerId, $occurredOn);

        $this->assertSame($cartId, $event->getCartId());
        $this->assertSame($ownerId, $event->getOwnerId());
        $this->assertSame(self::CART_ID, $event->aggregateId());
        $this->assertSame($occurredOn, $event->occurredOn());
        $this->assertSame($expectedName, $event->eventName());
        $this->assertNotSame('', $event->eventId());
    }

    /**
     * @return iterable<string, array{Closure(CartId, CustomerId, DateTimeImmutable): OrderingDomainEventInterface, string}>
     */
    public static function cartEvents(): iterable
    {
        $productId = ProductId::fromString(self::PRODUCT_ID);

        yield 'cleared' => [static fn (CartId $id, CustomerId $owner, DateTimeImmutable $at): OrderingDomainEventInterface => new CartClearedEvent($id, $owner, $at), 'shop.ordering.cart.cleared'];
        yield 'created' => [static fn (CartId $id, CustomerId $owner, DateTimeImmutable $at): OrderingDomainEventInterface => new CartCreatedEvent($id, $owner, $at), 'shop.ordering.cart.created'];
        yield 'line added' => [static fn (CartId $id, CustomerId $owner, DateTimeImmutable $at): OrderingDomainEventInterface => new CartLineAddedEvent($id, $owner, $productId, $at), 'shop.ordering.cart.line_added'];
        yield 'line quantity changed' => [static fn (CartId $id, CustomerId $owner, DateTimeImmutable $at): OrderingDomainEventInterface => new CartLineQuantityChangedEvent($id, $owner, $productId, $at), 'shop.ordering.cart.line_quantity_changed'];
        yield 'line removed' => [static fn (CartId $id, CustomerId $owner, DateTimeImmutable $at): OrderingDomainEventInterface => new CartLineRemovedEvent($id, $owner, $productId, $at), 'shop.ordering.cart.line_removed'];
    }

    /**
     * @param Closure(ProductId): CartLineDomainEventInterface $factory
     */
    #[DataProvider('lineEvents')]
    public function testLineEventNamesItsProduct(Closure $factory): void
    {
        $productId = ProductId::fromString(self::PRODUCT_ID);

        $this->assertSame($productId, $factory($productId)->getProductId());
    }

    /**
     * @return iterable<string, array{Closure(ProductId): CartLineDomainEventInterface}>
     */
    public static function lineEvents(): iterable
    {
        $cartId = CartId::fromString(self::CART_ID);
        $ownerId = CustomerId::fromString(self::OWNER_ID);
        $at = new DateTimeImmutable('2026-12-15 10:00:00');

        yield 'line added' => [static fn (ProductId $product): CartLineDomainEventInterface => new CartLineAddedEvent($cartId, $ownerId, $product, $at)];
        yield 'line quantity changed' => [static fn (ProductId $product): CartLineDomainEventInterface => new CartLineQuantityChangedEvent($cartId, $ownerId, $product, $at)];
        yield 'line removed' => [static fn (ProductId $product): CartLineDomainEventInterface => new CartLineRemovedEvent($cartId, $ownerId, $product, $at)];
    }
}
