<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Unit\Adapter\Storage;

use App\Infrastructure\Adapter\Storage\BoundedS3ClientFactory;
use AsyncAws\S3\S3Client;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Éprouvé sur le **vrai** `S3Client` : seul le transport HTTP est simulé.
 */
final class BoundedS3ClientFactoryTest extends TestCase
{
    private const array CONFIGURATION = [
        'region' => 'eu-west-3',
        'endpoint' => 'http://s3:9090',
        'pathStyleEndpoint' => 'true',
        'accessKeyId' => 'k',
        'accessKeySecret' => 's',
    ];

    /**
     * Sans borne, un S3 qui ne répond plus bloquait le processus php-fpm de l'administrateur
     * jusqu'aux 300 s de `default_socket_timeout`, à chaque tentative.
     */
    public function testEveryRequestIsBoundedInTime(): void
    {
        $maxDurations = [];
        $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$maxDurations): MockResponse {
            $maxDurations[] = $options['max_duration'];

            return new MockResponse('');
        });

        $this->putThrough($client);

        self::assertSame([30.0], $maxDurations);
    }

    /**
     * Les nouvelles tentatives d'AsyncAws, que l'autowiring de son client HTTP lui retirerait : une
     * erreur réseau passagère ne fait plus échouer le dépôt au premier essai.
     */
    public function testATransientNetworkErrorIsRetried(): void
    {
        $requests = 0;
        $client = new MockHttpClient(static function () use (&$requests): MockResponse {
            return 1 === ++$requests
                ? new MockResponse('', ['error' => 'Could not resolve host: s3'])
                : new MockResponse('');
        });

        $this->putThrough($client);

        self::assertSame(2, $requests);
    }

    private function putThrough(MockHttpClient $client): void
    {
        $s3 = (new BoundedS3ClientFactory($client, new NullLogger()))->create(self::CONFIGURATION);
        self::assertInstanceOf(S3Client::class, $s3);

        $s3->putObject(['Bucket' => 'shop-product-images', 'Key' => 'k.jpg', 'Body' => 'x'])->resolve();
    }
}
