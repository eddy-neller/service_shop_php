<?php

declare(strict_types=1);

namespace App\Infrastructure\Adapter\Storage\Catalog;

use App\Application\Catalog\Port\ProductImageValidatorInterface;
use App\Application\Shared\Port\FileInterface;
use App\Domain\Catalog\Exception\InvalidProductImageException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class NativeProductImageValidator implements ProductImageValidatorInterface
{
    /** @var array<string, string> */
    private const array MIME_TYPE_ALIASES = [
        'image/jpeg' => 'image/jpeg',
        'image/pjpeg' => 'image/jpeg',
        'image/png' => 'image/png',
        'image/webp' => 'image/webp',
    ];

    public function __construct(
        #[Autowire(param: 'app.product_image.max_size')]
        private int $maxSize,
        #[Autowire(param: 'app.product_image.min_dimension')]
        private int $minDimension,
        #[Autowire(param: 'app.product_image.max_dimension')]
        private int $maxDimension,
    ) {
    }

    public function validate(FileInterface $file): void
    {
        if (!$file->isValid() || $file->getSize() <= 0) {
            throw InvalidProductImageException::missing();
        }

        $declaredMimeType = $file->getMimeType();
        $declaredImageMime = self::MIME_TYPE_ALIASES[$declaredMimeType] ?? null;
        if (null === $declaredImageMime) {
            throw InvalidProductImageException::invalidMimeType($declaredMimeType);
        }

        if ($file->getSize() > $this->maxSize) {
            throw InvalidProductImageException::tooLarge($this->maxSize);
        }

        $dimensions = getimagesize($file->getPathname());
        if (false === $dimensions) {
            throw InvalidProductImageException::unreadable();
        }

        $contentMimeType = $dimensions['mime'];
        $normalizedContentMimeType = self::MIME_TYPE_ALIASES[$contentMimeType] ?? null;
        if (null === $normalizedContentMimeType || $normalizedContentMimeType !== $declaredImageMime) {
            throw InvalidProductImageException::invalidMimeType($declaredMimeType);
        }

        $width = $dimensions[0];
        $height = $dimensions[1];
        if (
            $width < $this->minDimension
            || $height < $this->minDimension
            || $width > $this->maxDimension
            || $height > $this->maxDimension
        ) {
            throw InvalidProductImageException::invalidDimensions($this->minDimension, $this->maxDimension);
        }
    }
}
