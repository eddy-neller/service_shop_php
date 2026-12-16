<?php

declare(strict_types=1);

namespace App\Tests\Environment;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * La taille d'un envoi est bornée trois fois, et l'ordre des bornes décide du message que lit le client.
 *
 * ```text
 * Kong (aucune limite) → nginx client_max_body_size → PHP post_max_size / upload_max_filesize → validateur (app.*.max_size)
 * ```
 *
 * - au-delà de nginx : 413 en problem+json (`conf.d/default.conf`), rien n'est transmis ;
 * - entre la borne métier et nginx : le validateur répond 422 avec la borne exacte ;
 * - si PHP était plus bas que nginx, il viderait la requête : le client lirait « fichier absent ».
 *
 * Les tests d'API passent par le noyau, sans nginx ni php-fpm : seul ce test voit la chaîne.
 */
final class UploadLimitsTest extends TestCase
{
    /** Enveloppe multipart (bornes, en-têtes, autres champs) autour du fichier : large. */
    private const int MULTIPART_MARGIN = 64 * 1024;

    /** Au-delà de la plus grosse borne métier, une limite de transport ne sert plus à rien. */
    private const int MAX_HEADROOM = 2 * 1024 * 1024;

    private string $projectDir;

    protected function setUp(): void
    {
        $this->projectDir = dirname(__DIR__, 2);
    }

    public function testPhpKeepsEveryRequestNginxLetsThrough(): void
    {
        $nginx = $this->nginxLimit();

        $this->assertGreaterThanOrEqual(
            $nginx,
            $this->phpIni('post_max_size'),
            'post_max_size is below client_max_body_size: PHP would empty a request nginx accepted, and the client would read "no file".',
        );
        $this->assertGreaterThanOrEqual(
            $this->phpIni('post_max_size'),
            $this->phpIni('upload_max_filesize'),
            'upload_max_filesize is below post_max_size: a file within the body limit would arrive as a failed upload.',
        );
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function provideProductBound(): iterable
    {
        $parameters = (string) file_get_contents(dirname(__DIR__, 2) . '/config/services/parameters.yaml');
        preg_match_all('/^\s*(app\.[a-z_.]+\.max_size):\s*(\d+)\s*$/m', $parameters, $matches, PREG_SET_ORDER);

        foreach ($matches as [, $name, $bytes]) {
            yield $name => [$name, (int) $bytes];
        }
    }

    #[DataProvider('provideProductBound')]
    public function testAFileOneByteOverTheBoundReachesTheValidator(string $name, int $bytes): void
    {
        $this->assertGreaterThan(
            $bytes + self::MULTIPART_MARGIN,
            $this->nginxLimit(),
            sprintf("client_max_body_size leaves no room above %s: a file just over it would get a 413 instead of the validator's message.", $name),
        );
    }

    public function testTheBodyLimitFollowsTheLargestUpload(): void
    {
        $bounds = array_column(iterator_to_array(self::provideProductBound()), 1);
        $this->assertNotSame([], $bounds, 'No app.*.max_size in parameters.yaml.');

        $this->assertLessThanOrEqual(
            max($bounds) + self::MAX_HEADROOM,
            $this->nginxLimit(),
            'client_max_body_size is far above the largest upload: lower it, and post_max_size with it.',
        );
    }

    public function testTheRefusalIsAProblemJsonThatStatesTheLimit(): void
    {
        $server = $this->read('docker/nginx/conf.d/default.conf');

        $this->assertMatchesRegularExpression('/^\s*error_page 413 @payload_too_large;/m', $server);
        $this->assertMatchesRegularExpression(
            '/location @payload_too_large \{\s*default_type application\/problem\+json;\s*return 413 \'(\{.*\})\';/s',
            $server,
        );

        preg_match("/return 413 '(\\{.*\\})';/", $server, $body);
        $problem = json_decode($body[1] ?? '', true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($problem);
        $this->assertSame(413, $problem['status'] ?? null);
        $this->assertStringContainsString(
            sprintf('%d MiB', intdiv($this->nginxLimit(), 1024 * 1024)),
            (string) ($problem['detail'] ?? ''),
            'The 413 message names another limit than client_max_body_size.',
        );
    }

    private function nginxLimit(): int
    {
        $config = $this->read('docker/nginx/nginx.conf');
        $this->assertSame(1, preg_match_all('/^\s*client_max_body_size\s+(\S+);/m', $config, $matches));

        return $this->bytes($matches[1][0]);
    }

    private function phpIni(string $key): int
    {
        $ini = $this->read('docker/app/php-fpm/php.ini');
        $this->assertSame(1, preg_match_all('/^\s*' . preg_quote($key, '/') . '\s*=\s*(\S+)/m', $ini, $matches), $key);

        return $this->bytes($matches[1][0]);
    }

    /** nginx et PHP lisent `k` et `M` en puissances de 1024. */
    private function bytes(string $size): int
    {
        if (1 !== preg_match('/^(\d+)([kKmMgG]?)$/', $size, $parts)) {
            throw new RuntimeException(sprintf('Unreadable size "%s".', $size));
        }

        return (int) $parts[1] * match (strtolower($parts[2])) {
            'k' => 1024,
            'm' => 1024 ** 2,
            'g' => 1024 ** 3,
            default => 1,
        };
    }

    private function read(string $path): string
    {
        $contents = file_get_contents($this->projectDir . '/' . $path);
        $this->assertIsString($contents, $path);

        return $contents;
    }
}
