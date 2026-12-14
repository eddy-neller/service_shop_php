<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Double\Storage;

use App\Application\Catalog\Port\ProductImageStorageInterface;
use App\Application\Shared\Port\FileInterface;

/**
 * Dépôt d'images en mémoire pour l'environnement de test.
 *
 * Les suites d'API ne doivent dépendre d'aucun S3 : la CI n'en a pas, et un conteneur de plus à
 * démarrer pour une suite fonctionnelle serait une dépendance de plus à tenir. Le nom rendu suit la
 * forme de celui de l'adaptateur S3, pour que les URL d'image restent réalistes.
 */
final class InMemoryProductImageStorage implements ProductImageStorageInterface
{
    /** @var array<string, true> */
    private array $stored = [];

    public function store(FileInterface $file): string
    {
        $fileName = bin2hex(random_bytes(16)) . '.jpg';
        $this->stored[$fileName] = true;

        return $fileName;
    }

    public function remove(string $fileName): void
    {
        unset($this->stored[$fileName]);
    }
}
