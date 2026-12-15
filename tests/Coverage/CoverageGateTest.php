<?php

declare(strict_types=1);

namespace App\Tests\Coverage;

use PHPUnit\Framework\TestCase;
use RuntimeException;

final class CoverageGateTest extends TestCase
{
    private const string PROJECT_DIR = '/var/www';

    private CoverageGate $gate;

    protected function setUp(): void
    {
        $this->gate = new CoverageGate(self::PROJECT_DIR);
    }

    public function testUncoveredLinesListsOnlyStatementsNeverRun(): void
    {
        $uncovered = $this->gate->uncoveredLines($this->clover([
            'src/Domain/B.php' => ['stmt' => [10 => 1, 11 => 0], 'method' => [9 => 0]],
            'src/Domain/A.php' => ['stmt' => [5 => 3]],
        ]));

        $this->assertSame(['src/Domain/A.php' => [], 'src/Domain/B.php' => [11]], $uncovered);
    }

    public function testAnEmptyReportIsRejectedRatherThanReadAsFullyCovered(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('pilote de couverture absent');

        $this->gate->uncoveredLines($this->clover([]));
    }

    public function testAnUnreadableReportIsRejected(): void
    {
        $this->expectException(RuntimeException::class);

        $this->gate->uncoveredLines('');
    }

    public function testAFileOutsideTheBaselineMustBeFullyCovered(): void
    {
        $violations = $this->gate->violations(['src/New.php' => [12]], []);

        $this->assertSame(['src/New.php : 1 ligne(s) non couverte(s), 0 tolérée(s) — lignes 12'], $violations);
    }

    public function testAFileOfTheBaselineCannotLoseCoverage(): void
    {
        $violations = $this->gate->violations(['src/Old.php' => [3, 4, 5]], ['src/Old.php' => 2]);

        $this->assertCount(1, $violations);
        $this->assertStringContainsString('3 ligne(s) non couverte(s), 2 tolérée(s)', $violations[0]);
    }

    /** La marge laissée par un test ajouté ne doit pas cacher la ligne non testée du commit suivant. */
    public function testABaselineWiderThanTheMeasureIsAViolation(): void
    {
        $violations = $this->gate->violations(['src/Old.php' => [3]], ['src/Old.php' => 2]);

        $this->assertCount(1, $violations);
        $this->assertStringContainsString('la baisser', $violations[0]);
    }

    public function testABaselineEntryForAFileNoLongerMeasuredIsAViolation(): void
    {
        $violations = $this->gate->violations([], ['src/Gone.php' => 1]);

        $this->assertCount(1, $violations);
        $this->assertStringContainsString('src/Gone.php', $violations[0]);
    }

    public function testMatchingCoverageHasNoViolation(): void
    {
        $this->assertSame([], $this->gate->violations(['src/Old.php' => [3, 4], 'src/New.php' => []], ['src/Old.php' => 2]));
    }

    public function testBaselineKeepsOnlyIncompleteFiles(): void
    {
        $this->assertSame(
            ['src/A.php' => 1, 'src/C.php' => 2],
            $this->gate->baselineFor(['src/C.php' => [1, 2], 'src/B.php' => [], 'src/A.php' => [7]]),
        );
    }

    public function testCoverageIsComputedByLayerAndInTotal(): void
    {
        $clover = $this->clover([
            'src/Domain/A.php' => ['stmt' => [1 => 1, 2 => 1, 3 => 1, 4 => 0]],
            'src/Infrastructure/B.php' => ['stmt' => [1 => 0, 2 => 0, 3 => 1, 4 => 1]],
            'src/Kernel.php' => [],
        ]);

        $coverage = $this->gate->coverageByLayer($this->gate->uncoveredLines($clover), $this->gate->statements($clover));

        $this->assertSame(['src/Domain' => 75.0, 'src/Infrastructure' => 50.0, 'src/Kernel.php' => 100.0, 'total' => 62.5], $coverage);
    }

    /**
     * @param array<string, array<string, array<int, int>>> $files chemin => type de ligne => [numéro => passages]
     */
    private function clover(array $files): string
    {
        $xml = '<?xml version="1.0"?><coverage><project>';

        foreach ($files as $path => $lines) {
            $xml .= sprintf('<file name="%s/%s">', self::PROJECT_DIR, $path);
            $statements = 0;

            foreach ($lines as $type => $counts) {
                foreach ($counts as $num => $count) {
                    $xml .= sprintf('<line num="%d" type="%s" count="%d"/>', $num, $type, $count);
                    $statements += 'stmt' === $type ? 1 : 0;
                }
            }

            $xml .= sprintf('<metrics statements="%d"/></file>', $statements);
        }

        return $xml . '</project></coverage>';
    }
}
