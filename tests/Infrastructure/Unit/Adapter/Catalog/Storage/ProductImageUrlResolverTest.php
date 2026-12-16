<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Unit\Adapter\Catalog\Storage;

use App\Infrastructure\Adapter\Catalog\Storage\ProductImageUrlResolver;
use PHPUnit\Framework\TestCase;

final class ProductImageUrlResolverTest extends TestCase
{
    public function testResolveReturnsNullWhenImageNameIsMissing(): void
    {
        $resolver = new ProductImageUrlResolver('/uploads/images/catalog/product');

        $this->assertNull($resolver->resolve(null));
        $this->assertNull($resolver->resolve(''));
    }

    public function testResolveBuildsUrlFromConfiguredBaseUrl(): void
    {
        $resolver = new ProductImageUrlResolver('/products/');

        $this->assertSame('/products/product.webp', $resolver->resolve('/product.webp'));
    }
}
