<?php

declare(strict_types=1);

namespace App\Application\Shared\ReadModel;

final readonly class Pagination
{
    private const int DEFAULT_PAGE = 1;

    private const int DEFAULT_ITEMS_PER_PAGE = 30;

    /**
     * Au-dela, la reponse ne sort plus : `Cache-Tags` liste l'IRI de chaque element servi (~80 octets
     * chacun), et nginx, Varnish et Kong bornent la taille des en-tetes qu'ils acceptent. Leurs limites
     * sont dimensionnees pour ce plafond : `docs/varnish_cache.md`, « La taille de `Cache-Tags` ».
     * Le relever impose de les relever aussi.
     */
    private const int MAX_ITEMS_PER_PAGE = 100;

    private function __construct(
        public int $page,
        public int $itemsPerPage,
    ) {
    }

    public static function fromRaw(mixed $page, mixed $itemsPerPage): self
    {
        $pageValue = filter_var($page, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $itemsValue = filter_var($itemsPerPage, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return new self(
            page: false === $pageValue ? self::DEFAULT_PAGE : (int) $pageValue,
            itemsPerPage: false === $itemsValue ? self::DEFAULT_ITEMS_PER_PAGE : min((int) $itemsValue, self::MAX_ITEMS_PER_PAGE),
        );
    }

    public static function fromValues(int $page, int $itemsPerPage): self
    {
        $normalizedPage = $page > 0 ? $page : self::DEFAULT_PAGE;
        $normalizedItemsPerPage = $itemsPerPage > 0 ? min($itemsPerPage, self::MAX_ITEMS_PER_PAGE) : self::DEFAULT_ITEMS_PER_PAGE;

        return new self(
            page: $normalizedPage,
            itemsPerPage: $normalizedItemsPerPage,
        );
    }
}
