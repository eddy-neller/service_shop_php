<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Mongo\Catalog;

use MongoDB\BSON\Regex;

/**
 * Recherche d'un texte n'importe ou dans un titre, sans casse ni accents obligatoires : « etui »
 * trouve « Étui », et l'inverse.
 *
 * Une collation MongoDB saurait ignorer les accents, mais `$regex` ne la lit pas. Chaque lettre qui
 * peut porter un accent devient donc une classe de caracteres : `e` s'ecrit `[eèéêë]`.
 */
final readonly class TitleSearch
{
    private const array ACCENTED_LETTERS = [
        'a' => 'àáâãäå',
        'c' => 'ç',
        'e' => 'èéêë',
        'i' => 'ìíîï',
        'n' => 'ñ',
        'o' => 'òóôõö',
        'u' => 'ùúûü',
        'y' => 'ýÿ',
    ];

    /**
     * @return Regex|null `null` quand il n'y a rien a chercher
     */
    public static function fromRaw(mixed $search): ?Regex
    {
        if (!is_string($search) || '' === trim($search)) {
            return null;
        }

        $text = mb_strtolower(trim($search));
        $classes = [];
        foreach (self::ACCENTED_LETTERS as $letter => $accented) {
            $text = str_replace(mb_str_split($accented), $letter, $text);
            $classes[$letter] = '[' . $letter . $accented . ']';
        }

        // Echapper d'abord : une saisie utilisateur ne doit jamais devenir un motif.
        return new Regex(strtr(preg_quote($text, '/'), $classes), 'i');
    }
}
