<?php

declare(strict_types=1);

namespace App\Infrastructure\Adapter\Storage;

use AsyncAws\Core\HttpClient\AwsRetryStrategy;
use AsyncAws\S3\S3Client;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpClient\RetryableHttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Construit le client S3 avec des requêtes **bornées dans le temps** et les nouvelles tentatives
 * d'AsyncAws.
 *
 * ## La borne
 *
 * Le dépôt d'une image se fait pendant la requête HTTP de l'administrateur. Sans borne, seul le
 * `default_socket_timeout` de PHP (300 s) arrêterait un appel à un S3 qui ne répond plus : le
 * processus php-fpm resterait bloqué cinq minutes, et quelques administrateurs suffiraient à
 * épuiser le pool. Avec `max_duration`, curl abandonne la requête, qui devient une
 * `NetworkException` : le dépôt échoue vite, et le produit garde son image précédente.
 *
 * ## Les nouvelles tentatives
 *
 * AsyncAws n'enveloppe son client dans un `RetryableHttpClient` que si on ne lui en fournit aucun.
 * L'autowiring lui passerait le `http_client` de Symfony, et les 3 nouvelles tentatives sur une
 * erreur réseau, une 5xx ou un throttling disparaîtraient sans bruit. Elles sont reconstruites ici à
 * l'identique (`AwsRetryStrategy` par défaut). La borne vaut pour l'appel **entier**, tentatives
 * comprises : `RetryableHttpClient` la décompte depuis la première requête.
 */
final readonly class BoundedS3ClientFactory
{
    /** Une image fait au plus 10 Mio : 30 s ne coupent qu'une connexion morte, pas un envoi lent. */
    public const int MAX_REQUEST_SECONDS = 30;

    private const int MAX_RETRIES = 3;

    public function __construct(
        private HttpClientInterface $httpClient,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @param array<string, string> $configuration
     */
    public function create(array $configuration): S3Client
    {
        return new S3Client($configuration, null, new RetryableHttpClient(
            $this->httpClient->withOptions(['max_duration' => self::MAX_REQUEST_SECONDS]),
            new AwsRetryStrategy(),
            self::MAX_RETRIES,
            $this->logger,
        ), $this->logger);
    }
}
