<?php

declare(strict_types=1);

namespace App\Tests\Application\Unit\Shared\ReadModel;

use App\Application\Shared\ReadModel\Pagination;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Le plafond n'est pas une preference d'affichage : au-dela, `Cache-Tags` depasse les tampons
 * d'en-tetes de nginx, de Varnish et de Kong, et la collection repond 502.
 */
final class PaginationTest extends TestCase
{
    /**
     * @return iterable<string, array{mixed, mixed, int, int}>
     */
    public static function rawValues(): iterable
    {
        yield 'valeurs valides' => ['3', '15', 3, 15];
        yield 'valeurs absentes' => [null, null, 1, 30];
        yield 'zero et negatif' => ['0', '-5', 1, 30];
        yield 'non numeriques' => ['abc', '1.5', 1, 30];
        yield 'au plafond' => ['1', '100', 1, 100];
        yield 'au-dela du plafond' => ['1', '101', 1, 100];
        yield 'tres au-dela du plafond' => ['1', '1000', 1, 100];
    }

    #[DataProvider('rawValues')]
    public function testFromRawNormalizesAndCapsItemsPerPage(mixed $page, mixed $itemsPerPage, int $expectedPage, int $expectedItemsPerPage): void
    {
        $pagination = Pagination::fromRaw($page, $itemsPerPage);

        $this->assertSame($expectedPage, $pagination->page);
        $this->assertSame($expectedItemsPerPage, $pagination->itemsPerPage);
    }

    /**
     * @return iterable<string, array{int, int, int, int}>
     */
    public static function intValues(): iterable
    {
        yield 'valeurs valides' => [2, 50, 2, 50];
        yield 'zero' => [0, 0, 1, 30];
        yield 'au-dela du plafond' => [1, 500, 1, 100];
    }

    #[DataProvider('intValues')]
    public function testFromValuesNormalizesAndCapsItemsPerPage(int $page, int $itemsPerPage, int $expectedPage, int $expectedItemsPerPage): void
    {
        $pagination = Pagination::fromValues($page, $itemsPerPage);

        $this->assertSame($expectedPage, $pagination->page);
        $this->assertSame($expectedItemsPerPage, $pagination->itemsPerPage);
    }
}
