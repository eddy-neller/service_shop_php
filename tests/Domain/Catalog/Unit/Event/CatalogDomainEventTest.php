<?php

declare(strict_types=1);

namespace App\Tests\Domain\Catalog\Unit\Event;

use App\Domain\Catalog\Event\Category\CategoryCreatedEvent;
use App\Domain\Catalog\Event\Category\CategoryDeletedEvent;
use App\Domain\Catalog\Event\Category\CategoryDescriptionUpdatedEvent;
use App\Domain\Catalog\Event\Category\CategoryMovedEvent;
use App\Domain\Catalog\Event\Category\CategoryRenamedEvent;
use App\Domain\Catalog\Event\CategoryDomainEventInterface;
use App\Domain\Catalog\Event\Product\ProductCreatedEvent;
use App\Domain\Catalog\Event\Product\ProductDeletedEvent;
use App\Domain\Catalog\Event\Product\ProductDescriptionUpdatedEvent;
use App\Domain\Catalog\Event\Product\ProductImageUpdatedEvent;
use App\Domain\Catalog\Event\Product\ProductMovedEvent;
use App\Domain\Catalog\Event\Product\ProductRenamedEvent;
use App\Domain\Catalog\Event\Product\ProductRepricedEvent;
use App\Domain\Catalog\Event\ProductDomainEventInterface;
use App\Domain\Catalog\ValueObject\CategoryId;
use App\Domain\Catalog\ValueObject\ProductId;
use App\Domain\SharedKernel\ValueObject\Money;
use Closure;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Le contrat commun des evenements du catalogue : chacun designe l'agregat qui l'a emis par son
 * identifiant, porte l'instant du fait et garde son nom — l'outbox et les tags de cache HTTP
 * s'appuient sur ces proprietes.
 *
 * Les evenements sont construits dans le test, pas dans le fournisseur : PHPUnit ne mesure pas
 * la couverture pendant un `#[DataProvider]` (docs/coverage.md).
 */
final class CatalogDomainEventTest extends TestCase
{
    private const string CATEGORY_ID = '550e8400-e29b-41d4-a716-446655440001';

    private const string PREVIOUS_CATEGORY_ID = '550e8400-e29b-41d4-a716-446655440002';

    private const string PRODUCT_ID = '550e8400-e29b-41d4-a716-446655440003';

    /**
     * @param Closure(CategoryId, DateTimeImmutable): CategoryDomainEventInterface $factory
     */
    #[DataProvider('categoryEvents')]
    public function testCategoryEventDescribesTheFactOfItsCategory(Closure $factory, string $expectedName): void
    {
        $categoryId = CategoryId::fromString(self::CATEGORY_ID);
        $occurredOn = new DateTimeImmutable('2026-12-15 10:00:00');

        $event = $factory($categoryId, $occurredOn);

        $this->assertSame($categoryId, $event->getCategoryId());
        $this->assertSame(self::CATEGORY_ID, $event->aggregateId());
        $this->assertSame($occurredOn, $event->occurredOn());
        $this->assertSame($expectedName, $event->eventName());
        $this->assertNotSame('', $event->eventId());
    }

    /**
     * @return iterable<string, array{Closure(CategoryId, DateTimeImmutable): CategoryDomainEventInterface, string}>
     */
    public static function categoryEvents(): iterable
    {
        yield 'created' => [static fn (CategoryId $id, DateTimeImmutable $at): CategoryDomainEventInterface => new CategoryCreatedEvent($id, $at), 'shop.catalog.category.created'];
        yield 'deleted' => [static fn (CategoryId $id, DateTimeImmutable $at): CategoryDomainEventInterface => new CategoryDeletedEvent($id, $at), 'shop.catalog.category.deleted'];
        yield 'description updated' => [static fn (CategoryId $id, DateTimeImmutable $at): CategoryDomainEventInterface => new CategoryDescriptionUpdatedEvent($id, $at), 'shop.catalog.category.description_updated'];
        yield 'moved' => [static fn (CategoryId $id, DateTimeImmutable $at): CategoryDomainEventInterface => new CategoryMovedEvent($id, null, $at), 'shop.catalog.category.moved'];
        yield 'renamed' => [static fn (CategoryId $id, DateTimeImmutable $at): CategoryDomainEventInterface => new CategoryRenamedEvent($id, $at), 'shop.catalog.category.renamed'];
    }

    public function testMovedCategoryCarriesItsNewParent(): void
    {
        $parentId = CategoryId::fromString(self::PREVIOUS_CATEGORY_ID);

        $moved = new CategoryMovedEvent(CategoryId::fromString(self::CATEGORY_ID), $parentId, new DateTimeImmutable());
        $movedToRoot = new CategoryMovedEvent(CategoryId::fromString(self::CATEGORY_ID), null, new DateTimeImmutable());

        $this->assertSame($parentId, $moved->getParentId());
        $this->assertNull($movedToRoot->getParentId());
    }

    /**
     * @param Closure(ProductId, CategoryId, DateTimeImmutable): ProductDomainEventInterface $factory
     */
    #[DataProvider('productEvents')]
    public function testProductEventDescribesTheFactOfItsProduct(Closure $factory, string $expectedName): void
    {
        $productId = ProductId::fromString(self::PRODUCT_ID);
        $categoryId = CategoryId::fromString(self::CATEGORY_ID);
        $occurredOn = new DateTimeImmutable('2026-12-15 10:00:00');

        $event = $factory($productId, $categoryId, $occurredOn);

        $this->assertSame($productId, $event->getProductId());
        $this->assertSame($categoryId, $event->getCategoryId());
        $this->assertSame(self::PRODUCT_ID, $event->aggregateId());
        $this->assertSame($occurredOn, $event->occurredOn());
        $this->assertSame($expectedName, $event->eventName());
        $this->assertNotSame('', $event->eventId());
    }

    /**
     * @return iterable<string, array{Closure(ProductId, CategoryId, DateTimeImmutable): ProductDomainEventInterface, string}>
     */
    public static function productEvents(): iterable
    {
        $previousCategoryId = CategoryId::fromString(self::PREVIOUS_CATEGORY_ID);

        yield 'created' => [static fn (ProductId $id, CategoryId $category, DateTimeImmutable $at): ProductDomainEventInterface => new ProductCreatedEvent($id, $category, $at), 'shop.catalog.product.created'];
        yield 'deleted' => [static fn (ProductId $id, CategoryId $category, DateTimeImmutable $at): ProductDomainEventInterface => new ProductDeletedEvent($id, $category, $at), 'shop.catalog.product.deleted'];
        yield 'description updated' => [static fn (ProductId $id, CategoryId $category, DateTimeImmutable $at): ProductDomainEventInterface => new ProductDescriptionUpdatedEvent($id, $category, $at), 'shop.catalog.product.description_updated'];
        yield 'image updated' => [static fn (ProductId $id, CategoryId $category, DateTimeImmutable $at): ProductDomainEventInterface => new ProductImageUpdatedEvent($id, $category, $at), 'shop.catalog.product.image_updated'];
        yield 'moved' => [static fn (ProductId $id, CategoryId $category, DateTimeImmutable $at): ProductDomainEventInterface => new ProductMovedEvent($id, $category, $previousCategoryId, $at), 'shop.catalog.product.moved'];
        yield 'renamed' => [static fn (ProductId $id, CategoryId $category, DateTimeImmutable $at): ProductDomainEventInterface => new ProductRenamedEvent($id, $category, $at), 'shop.catalog.product.renamed'];
        yield 'repriced' => [static fn (ProductId $id, CategoryId $category, DateTimeImmutable $at): ProductDomainEventInterface => new ProductRepricedEvent($id, $category, Money::fromInt(1999), $at), 'shop.catalog.product.repriced'];
    }

    public function testMovedProductRemembersItsPreviousCategory(): void
    {
        $previousCategoryId = CategoryId::fromString(self::PREVIOUS_CATEGORY_ID);

        $event = new ProductMovedEvent(
            ProductId::fromString(self::PRODUCT_ID),
            CategoryId::fromString(self::CATEGORY_ID),
            $previousCategoryId,
            new DateTimeImmutable(),
        );

        $this->assertSame($previousCategoryId, $event->getPreviousCategoryId());
    }

    public function testRepricedProductCarriesItsNewPrice(): void
    {
        $price = Money::fromInt(1999);

        $event = new ProductRepricedEvent(
            ProductId::fromString(self::PRODUCT_ID),
            CategoryId::fromString(self::CATEGORY_ID),
            $price,
            new DateTimeImmutable(),
        );

        $this->assertSame($price, $event->getPrice());
    }
}
