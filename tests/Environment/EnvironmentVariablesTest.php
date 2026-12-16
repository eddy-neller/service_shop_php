<?php

declare(strict_types=1);

namespace App\Tests\Environment;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Ce qui va dans l'environnement, et ce qui va dans `config/services/parameters.yaml`.
 *
 * **L'environnement** porte ce qui change d'un déploiement à l'autre : hôtes, ports, DSN, URL,
 * identifiants, secrets. **Les paramètres** portent les règles du produit, identiques partout :
 * bornes, durées de vie, nombre d'essais. Une règle lue dans l'environnement peut différer entre la
 * production, la CI et un poste, sans qu'aucun test ne le voie.
 *
 * Le test lit les fichiers, sans noyau : `.env.dist` est le modèle **complet** du `.env` local
 * (AGENTS.md), et la CI, qui n'a pas de `.env`, charge `.env.dist` à sa place.
 */
final class EnvironmentVariablesTest extends TestCase
{
    /**
     * Un nom qui annonce une règle du produit. Une variable qui en porte un a sa place dans
     * `parameters.yaml` ; une exception se déclare dans `PRODUCT_RULE_EXCEPTIONS`, avec sa raison.
     */
    private const string PRODUCT_RULE_PATTERN = '/(?:^|_)(?:MAX|MIN|LIMIT|ATTEMPTS|TTL|SIZE|DIMENSIONS?)(?:_|$)/';

    /** @var array<string, string> variable => pourquoi elle reste dans l'environnement */
    private const array PRODUCT_RULE_EXCEPTIONS = [];

    /** @var array<string, string> variable => qui la lit, hors de `config/` */
    private const array READ_OUTSIDE_THE_CONFIGURATION = [
        'APP_DEBUG' => 'le runtime Symfony, en test (.env.test)',
        'APP_ENV' => 'le runtime Symfony (public/index.php, bin/console)',
        'APP_SHARE_DIR' => 'Kernel::getShareDir()',
        'AWS_ACCESS_KEY_ID' => "AsyncAws, par sa chaîne d'identifiants (bus SNS et S3)",
        'AWS_SECRET_ACCESS_KEY' => "AsyncAws, par sa chaîne d'identifiants (bus SNS et S3)",
        'KERNEL_CLASS' => 'KernelTestCase, en test',
        'XDEBUG_MODE' => "l'extension Xdebug",
    ];

    /** @var array<string, string> variable => qui la fournit, sans qu'elle soit déclarée ici */
    private const array SET_BY_TOOLING = [];

    private static string $projectDir;

    public static function setUpBeforeClass(): void
    {
        self::$projectDir = dirname(__DIR__, 2);
    }

    public function testEveryVariableTheConfigurationReadsIsDeclared(): void
    {
        $undeclared = array_diff(
            $this->variablesReadByTheConfiguration(),
            $this->declaredVariables(),
            array_keys($this->setByTooling()),
        );

        $this->assertSame([], array_values($undeclared), 'Lues par config/ mais absentes de .env.dist (et de .env.test) : la CI, qui charge .env.dist, ne les aurait pas.');
    }

    public function testEveryDeclaredVariableIsRead(): void
    {
        $readByConfiguration = $this->variablesReadByTheConfiguration();
        $envValues = $this->envValues();
        $otherFiles = $this->otherFiles();

        $unread = array_filter(
            $this->declaredVariables(),
            static fn (string $name): bool => !in_array($name, $readByConfiguration, true)
                && !array_key_exists($name, self::READ_OUTSIDE_THE_CONFIGURATION)
                && !str_contains($envValues, '${' . $name . '}')
                && 1 !== preg_match('/\b' . $name . '\b/', $otherFiles),
        );

        $this->assertSame([], array_values($unread), 'Déclarées dans .env.dist ou .env.test, mais lues nulle part : à retirer, ou à ajouter à READ_OUTSIDE_THE_CONFIGURATION avec la raison.');
    }

    public function testNoProductRuleLivesInTheEnvironment(): void
    {
        $productRules = array_filter(
            $this->declaredVariables(),
            static fn (string $name): bool => 1 === preg_match(self::PRODUCT_RULE_PATTERN, $name)
                && !array_key_exists($name, self::productRuleExceptions()),
        );

        $this->assertSame([], array_values($productRules), "Une règle du produit (borne, durée de vie, nombre d'essais) est la même partout : sa valeur va dans config/services/parameters.yaml, pas dans l'environnement.");
    }

    public function testEveryExceptionStillApplies(): void
    {
        $declared = $this->declaredVariables();
        $stale = [
            ...array_diff(array_keys(self::READ_OUTSIDE_THE_CONFIGURATION), $declared),
            ...array_diff(array_keys(self::productRuleExceptions()), $declared),
            ...array_diff(array_keys($this->setByTooling()), $this->variablesReadByTheConfiguration()),
        ];

        $this->assertSame([], array_values($stale), "Une exception qui ne s'applique plus se retire : sinon elle couvrirait en silence la prochaine variable de ce nom.");
    }

    public function testTheLocalEnvHasExactlyTheVariablesOfTheModel(): void
    {
        $local = self::$projectDir . '/.env';
        if (!is_file($local)) {
            $this->markTestSkipped('Pas de .env : la CI charge .env.dist.');
        }

        $model = $this->keys(self::$projectDir . '/.env.dist');
        $actual = $this->keys($local);

        $this->assertSame(
            ['missing' => [], 'obsolete' => []],
            ['missing' => array_values(array_diff($model, $actual)), 'obsolete' => array_values(array_diff($actual, $model))],
            'Le .env local doit avoir les clés de .env.dist, ni plus ni moins : ajouter les manquantes, retirer les obsolètes.',
        );
    }

    /**
     * Lues par une méthode typée : vide, la constante ferait conclure à PHPStan que le test ne
     * trouve jamais d'exception.
     *
     * @return array<string, string>
     */
    private static function productRuleExceptions(): array
    {
        return self::PRODUCT_RULE_EXCEPTIONS;
    }

    /**
     * @return array<string, string>
     */
    private function setByTooling(): array
    {
        return self::SET_BY_TOOLING;
    }

    /**
     * @return list<string>
     */
    private function declaredVariables(): array
    {
        return array_values(array_unique([
            ...$this->keys(self::$projectDir . '/.env.dist'),
            ...$this->keys(self::$projectDir . '/.env.test'),
        ]));
    }

    /**
     * @return list<string>
     */
    private function keys(string $path): array
    {
        if (!is_file($path)) {
            return [];
        }

        preg_match_all('/^\s*(?:export\s+)?([A-Z][A-Z0-9_]*)=/m', (string) file_get_contents($path), $matches);

        return array_values(array_unique($matches[1]));
    }

    /**
     * `%env(int:JWT_TTL)%` donne `JWT_TTL` : le nom est le dernier segment, après les processeurs.
     *
     * @return list<string>
     */
    private function variablesReadByTheConfiguration(): array
    {
        $names = [];
        foreach ($this->files(self::$projectDir . '/config') as $file) {
            // La référence générée par Symfony décrit toutes les options possibles, pas la configuration.
            if ('reference.php' === $file->getFilename()) {
                continue;
            }

            preg_match_all('/%env\(([^)%]+)\)%/', (string) file_get_contents($file->getPathname()), $matches);
            foreach ($matches[1] as $expression) {
                $segments = explode(':', $expression);
                $names[] = end($segments);
            }
        }

        return array_values(array_unique($names));
    }

    /**
     * Les valeurs des `.env`, où une variable en lit une autre par `${VAR}`. Ni les clés, qui
     * déclarent, ni les commentaires, qui ne lisent rien.
     */
    private function envValues(): string
    {
        $values = '';
        foreach (['/.env.dist', '/.env.test'] as $file) {
            $path = self::$projectDir . $file;
            if (!is_file($path)) {
                continue;
            }

            preg_match_all('/^\s*(?:export\s+)?[A-Z][A-Z0-9_]*=(.*)$/m', (string) file_get_contents($path), $matches);
            $values .= implode("\n", $matches[1]) . "\n";
        }

        return $values;
    }

    /**
     * Les autres lecteurs, hors de `config/` : les fichiers Compose, le Makefile, la CI et les
     * fichiers de `docker/`.
     */
    private function otherFiles(): string
    {
        $paths = [
            self::$projectDir . '/Makefile',
            self::$projectDir . '/.gitlab-ci.yml',
            ...(glob(self::$projectDir . '/docker-compose*.y*ml') ?: []),
        ];
        foreach ($this->files(self::$projectDir . '/docker') as $file) {
            $paths[] = $file->getPathname();
        }

        $contents = '';
        foreach ($paths as $path) {
            if (is_file($path)) {
                $contents .= file_get_contents($path) . "\n";
            }
        }

        return $contents;
    }

    /**
     * @return iterable<SplFileInfo>
     */
    private function files(string $directory): iterable
    {
        if (!is_dir($directory)) {
            return [];
        }

        /** @var iterable<SplFileInfo> $files */
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, RecursiveDirectoryIterator::SKIP_DOTS));

        return $files;
    }
}
