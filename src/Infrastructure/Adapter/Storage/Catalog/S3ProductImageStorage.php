<?php

declare(strict_types=1);

namespace App\Infrastructure\Adapter\Storage\Catalog;

use App\Application\Catalog\Port\ProductImageStorageInterface;
use App\Application\Shared\Port\FileInterface;
use AsyncAws\Core\Exception\Exception as AwsException;
use AsyncAws\S3\S3Client;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Dépose les images de produit dans le bucket S3 du service.
 *
 * Sur le disque, l'image n'existait que dans le conteneur `app` qui l'avait reçue : `nginx`, qui
 * sert les statiques depuis sa propre copie du code, répondait 404 hors du bind mount de dev
 * (`ARCHITECTURE.md`, blocage n°1). Le bucket est commun à toutes les instances.
 *
 * Le nom est aléatoire et l'extension est dérivée du MIME contrôlé par le validateur : aucun nom
 * fourni par le client n'atteint le bucket. Un nom n'appartient qu'à une image, jamais réécrite :
 * elle peut donc être mise en cache sans limite par un CDN ou un navigateur.
 */
final readonly class S3ProductImageStorage implements ProductImageStorageInterface
{
    private const string FILE_NAME_PATTERN = '/^[a-z0-9]{32}\.(?:jpg|png|webp)$/D';

    private const string CACHE_CONTROL = 'public, max-age=31536000, immutable';

    private const array CONTENT_TYPES = [
        'jpg' => 'image/jpeg',
        'png' => 'image/png',
        'webp' => 'image/webp',
    ];

    public function __construct(
        private S3Client $s3Client,
        private string $bucket,
        private LoggerInterface $logger,
    ) {
    }

    public function store(FileInterface $file): string
    {
        $fileName = $this->generateFileName($file);
        $this->upload($fileName, $file->getPathname());

        return $fileName;
    }

    /**
     * Dépose un fichier local sous un nom déjà choisi. Public pour les fixtures de dev, qui
     * donnent à chaque produit un nom stable pour ne pas accumuler d'objets à chaque rechargement.
     */
    public function upload(string $fileName, string $pathname): void
    {
        $contentType = $this->contentTypeFor($fileName);

        $body = is_readable($pathname) ? fopen($pathname, 'r') : false;
        if (false === $body) {
            throw new RuntimeException('Unable to read product image before storing it.');
        }

        try {
            $this->s3Client->putObject([
                'Bucket' => $this->bucket,
                'Key' => $fileName,
                'Body' => $body,
                'ContentType' => $contentType,
                'CacheControl' => self::CACHE_CONTROL,
            ])->resolve();
        } catch (AwsException $exception) {
            throw new RuntimeException('Unable to store product image.', previous: $exception);
        } finally {
            fclose($body);
        }
    }

    /**
     * Appelée après le commit : un échec ne doit pas faire échouer la commande déjà validée. Il
     * laisse un objet orphelin dans le bucket, journalisé, que rien ne référence plus.
     */
    public function remove(string $fileName): void
    {
        if (1 !== preg_match(self::FILE_NAME_PATTERN, $fileName)) {
            $this->logger->warning('Unable to delete product image with an invalid file name.', [
                'image' => $fileName,
            ]);

            return;
        }

        try {
            $this->s3Client->deleteObject([
                'Bucket' => $this->bucket,
                'Key' => $fileName,
            ])->resolve();
        } catch (AwsException $exception) {
            $this->logger->warning('Unable to delete product image object.', [
                'image' => $fileName,
                'exception' => $exception,
            ]);
        }
    }

    private function generateFileName(FileInterface $file): string
    {
        $extension = match ($file->getMimeType()) {
            'image/jpeg', 'image/pjpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            default => throw new RuntimeException(sprintf('Unsupported product image MIME type "%s".', $file->getMimeType())),
        };

        return bin2hex(random_bytes(16)) . '.' . $extension;
    }

    private function contentTypeFor(string $fileName): string
    {
        if (1 !== preg_match(self::FILE_NAME_PATTERN, $fileName)) {
            throw new RuntimeException('Invalid product image file name.');
        }

        return self::CONTENT_TYPES[pathinfo($fileName, PATHINFO_EXTENSION)];
    }
}
