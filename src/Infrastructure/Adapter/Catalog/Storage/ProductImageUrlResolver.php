<?php

declare(strict_types=1);

namespace App\Infrastructure\Adapter\Catalog\Storage;

use App\Application\Catalog\Port\ProductImageUrlResolverInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class ProductImageUrlResolver implements ProductImageUrlResolverInterface
{
    public function __construct(
        #[Autowire(param: 'app.product_image.public_url')]
        private string $publicUrl,
    ) {
    }

    public function resolve(?string $imageName): ?string
    {
        if (null === $imageName || '' === $imageName) {
            return null;
        }

        return rtrim($this->publicUrl, '/') . '/' . ltrim($imageName, '/');
    }
}
