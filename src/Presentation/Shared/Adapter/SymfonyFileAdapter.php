<?php

declare(strict_types=1);

namespace App\Presentation\Shared\Adapter;

use App\Application\Shared\Port\FileInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;

final readonly class SymfonyFileAdapter implements FileInterface
{
    public function __construct(
        private UploadedFile $file,
    ) {
    }

    public function getPathname(): string
    {
        return $this->file->getPathname();
    }

    public function getMimeType(): string
    {
        $mimeType = $this->file->getMimeType();

        return $mimeType ?? '';
    }

    public function getSize(): int
    {
        $size = $this->file->getSize();

        return is_int($size) ? $size : 0;
    }

    public function isValid(): bool
    {
        return $this->file->isValid();
    }
}
