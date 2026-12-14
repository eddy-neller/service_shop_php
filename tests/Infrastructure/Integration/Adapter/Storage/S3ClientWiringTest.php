<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Integration\Adapter\Storage;

use AsyncAws\S3\S3Client;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Le `S3Client` du **conteneur** dépose avec des requêtes bornées, en style de chemin.
 *
 * Les tests unitaires de `BoundedS3ClientFactory` l'instancient à la main : aucun ne verrait la
 * fabrique retirée de `services.yaml`. Le client retrouverait alors les 300 s de
 * `default_socket_timeout` par tentative, sans aucune erreur. Le style de chemin, lui, est ce qui
 * rend l'émulateur de dev joignable : en style d'hôte virtuel, le client viserait
 * `<bucket>.s3`, qu'aucun DNS Docker ne résout.
 *
 * Seul `http_client` est remplacé : le client est celui de `services.yaml`, joint par l'alias
 * `test.s3_client` — sans autre usage en test, le conteneur l'aurait retiré.
 */
final class S3ClientWiringTest extends KernelTestCase
{
    public function testTheContainerStoresWithBoundedPathStyleRequests(): void
    {
        $requests = [];
        self::getContainer()->set('http_client', new MockHttpClient(static function (string $method, string $url, array $options) use (&$requests): MockResponse {
            $requests[] = ['url' => $url, 'max_duration' => $options['max_duration']];

            return new MockResponse('');
        }));

        $s3 = self::getContainer()->get('test.s3_client');
        self::assertInstanceOf(S3Client::class, $s3);
        $s3->putObject(['Bucket' => 'shop-product-images', 'Key' => 'k.jpg', 'Body' => 'x'])->resolve();

        self::assertSame([['url' => 'http://s3:9090/shop-product-images/k.jpg', 'max_duration' => 30.0]], $requests);
    }
}
