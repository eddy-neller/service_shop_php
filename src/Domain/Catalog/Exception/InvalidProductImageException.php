<?php

declare(strict_types=1);

namespace App\Domain\Catalog\Exception;

use App\Domain\SharedKernel\Exception\InvalidArgumentInterface;

final class InvalidProductImageException extends CatalogDomainException implements InvalidArgumentInterface
{
    public static function missing(): self
    {
        return new self('No product image file provided.');
    }

    public static function invalidMimeType(string $mimeType): self
    {
        return new self('Invalid product image file type: %mimeType%.', parameters: ['%mimeType%' => $mimeType]);
    }

    public static function tooLarge(int $maxSize): self
    {
        return new self('Product image file exceeds the maximum allowed size (%maxSize% bytes).', parameters: ['%maxSize%' => $maxSize]);
    }

    public static function unreadable(): self
    {
        return new self('Product image file is not a readable image.');
    }

    public static function invalidDimensions(int $minDimension, int $maxDimension): self
    {
        return new self(
            'Product image dimensions must be between %minDimension% and %maxDimension% pixels.',
            parameters: ['%minDimension%' => $minDimension, '%maxDimension%' => $maxDimension],
        );
    }
}
