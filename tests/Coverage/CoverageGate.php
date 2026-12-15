<?php

declare(strict_types=1);

namespace App\Tests\Coverage;

use DOMDocument;
use DOMElement;
use RuntimeException;

/**
 * Garde-fou de couverture : **toute ligne exécutable de `src/` est couverte**, sauf celles que
 * `coverage-baseline.json` tolère encore, fichier par fichier.
 *
 * La baseline est une dette, pas une exception : elle ne peut que baisser. Un fichier qui n'y
 * figure pas doit être couvert à 100 % — c'est ce qui oblige tout fichier nouveau à l'être. Un
 * fichier qui y figure ne peut pas perdre de couverture. Et une entrée plus large que la réalité
 * est une erreur aussi : sans cela, la marge laissée par un test ajouté servirait à cacher la
 * ligne non testée du commit suivant.
 *
 * Les exceptions **définitives** ne vont pas dans la baseline : un dossier entier s'exclut dans le
 * `<source>` de `phpunit.dist.xml`, une ligne ou une méthode par `@codeCoverageIgnore`, avec la
 * raison à côté. Lancé par `bin/coverage-check`, voir `docs/coverage.md`.
 */
final readonly class CoverageGate
{
    public function __construct(
        private string $projectDir,
    ) {
    }

    /**
     * Lignes exécutables non couvertes, par fichier relatif au projet. Un fichier entièrement
     * couvert y figure avec une liste vide : c'est ce qui distingue « couvert » de « jamais mesuré ».
     *
     * @return array<string, list<int>>
     */
    public function uncoveredLines(string $cloverXml): array
    {
        $document = new DOMDocument();

        if ('' === trim($cloverXml) || !@$document->loadXML($cloverXml)) {
            throw new RuntimeException('Rapport Clover illisible.');
        }

        $uncovered = [];

        foreach ($document->getElementsByTagName('file') as $file) {
            $lines = [];

            foreach ($file->getElementsByTagName('line') as $line) {
                if ('stmt' === $line->getAttribute('type') && '0' === $line->getAttribute('count')) {
                    $lines[] = (int) $line->getAttribute('num');
                }
            }

            $uncovered[$this->relativePath($file)] = $lines;
        }

        if ([] === $uncovered) {
            throw new RuntimeException('Le rapport Clover ne mesure aucun fichier : pilote de couverture absent ?');
        }

        ksort($uncovered);

        return $uncovered;
    }

    /**
     * @param array<string, list<int>> $uncovered
     * @param array<string, int>       $baseline
     *
     * @return list<string> une ligne par écart, vide si la couverture est conforme
     */
    public function violations(array $uncovered, array $baseline): array
    {
        $violations = [];

        foreach ($uncovered as $path => $lines) {
            $allowed = $baseline[$path] ?? 0;
            $count = count($lines);

            if ($count > $allowed) {
                $violations[] = sprintf(
                    '%s : %d ligne(s) non couverte(s), %d tolérée(s) — lignes %s',
                    $path,
                    $count,
                    $allowed,
                    implode(', ', $lines),
                );
            } elseif ($count < $allowed) {
                $violations[] = sprintf(
                    '%s : %d ligne(s) non couverte(s), la baseline en tolère encore %d — la baisser (make coverage-baseline)',
                    $path,
                    $count,
                    $allowed,
                );
            }
        }

        foreach (array_diff_key($baseline, $uncovered) as $path => $allowed) {
            $violations[] = sprintf('%s : figure dans la baseline mais n\'est plus mesuré — retirer l\'entrée (make coverage-baseline)', $path);
        }

        return $violations;
    }

    /**
     * La baseline qui décrit exactement la couverture mesurée.
     *
     * @param array<string, list<int>> $uncovered
     *
     * @return array<string, int>
     */
    public function baselineFor(array $uncovered): array
    {
        $baseline = array_map(count(...), array_filter($uncovered, static fn (array $lines): bool => [] !== $lines));
        ksort($baseline);

        return $baseline;
    }

    /**
     * Couverture des lignes par couche (`src/Domain`, `src/Application`…), puis au total.
     *
     * @param array<string, list<int>> $uncovered
     * @param array<string, int>       $statements nombre de lignes exécutables par fichier
     *
     * @return array<string, float>
     */
    public function coverageByLayer(array $uncovered, array $statements): array
    {
        $totals = [];

        foreach ($statements as $path => $count) {
            $layer = implode('/', array_slice(explode('/', $path), 0, 2));

            foreach ([$layer, 'total'] as $key) {
                $totals[$key] ??= [0, 0];
                $totals[$key][0] += $count;
                $totals[$key][1] += $count - count($uncovered[$path] ?? []);
            }
        }

        ksort($totals);

        return array_map(
            static fn (array $total): float => 0 === $total[0] ? 100.0 : round(100 * $total[1] / $total[0], 1),
            $totals,
        );
    }

    /**
     * @return array<string, int>
     */
    public function statements(string $cloverXml): array
    {
        $document = new DOMDocument();
        $document->loadXML($cloverXml);

        $statements = [];

        foreach ($document->getElementsByTagName('file') as $file) {
            $metrics = $file->getElementsByTagName('metrics')->item(0);
            $statements[$this->relativePath($file)] = $metrics instanceof DOMElement ? (int) $metrics->getAttribute('statements') : 0;
        }

        return $statements;
    }

    private function relativePath(DOMElement $file): string
    {
        $name = $file->getAttribute('name');
        $prefix = rtrim($this->projectDir, '/') . '/';

        return str_starts_with($name, $prefix) ? substr($name, strlen($prefix)) : $name;
    }
}
