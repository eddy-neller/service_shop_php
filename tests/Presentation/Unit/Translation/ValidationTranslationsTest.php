<?php

declare(strict_types=1);

namespace App\Tests\Presentation\Unit\Translation;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SimpleXMLElement;
use SplFileInfo;
use Symfony\Component\Translation\Loader\XliffFileLoader;

/**
 * Garde-fou : chaque message de contrainte écrit dans `src/Presentation` (`message:`,
 * `minMessage:`, `maxMessage:`…) a sa traduction française dans `validators.fr.xlf`, et chaque
 * traduction propre au service (`id="shop.…"`) sert encore. Sans elle, la violation resterait
 * en anglais pour un client en français, sans qu'aucun test ne le voie.
 */
final class ValidationTranslationsTest extends TestCase
{
    private const string SOURCES = __DIR__ . '/../../../../src/Presentation';

    private const string TRANSLATIONS = __DIR__ . '/../../../../translations/validators.fr.xlf';

    private const string OWN_PREFIX = 'shop.';

    public function testEveryConstraintMessageHasAFrenchTranslation(): void
    {
        $translations = new XliffFileLoader()->load(self::TRANSLATIONS, 'fr', 'validators')->all('validators');
        $missing = array_diff($this->messages(), array_keys($translations));

        self::assertSame([], array_values($missing), "Missing in translations/validators.fr.xlf:\n  - " . implode("\n  - ", $missing));
    }

    public function testEveryOwnTranslationIsStillUsed(): void
    {
        $stale = array_diff(array_keys($this->ownTranslations()), $this->messages());

        self::assertSame([], array_values($stale), "Unused in translations/validators.fr.xlf:\n  - " . implode("\n  - ", $stale));
    }

    public function testAnOwnTranslationKeepsTheValuesOfItsMessage(): void
    {
        $mismatches = [];

        foreach ($this->ownTranslations() as $message => $translation) {
            if ($this->placeholders($message) !== $this->placeholders($translation)) {
                $mismatches[] = $message;
            }
        }

        self::assertSame([], $mismatches);
    }

    /**
     * @return list<string>
     */
    private function messages(): array
    {
        $messages = [];

        /** @var SplFileInfo $file */
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::SOURCES)) as $file) {
            if ('php' !== $file->getExtension()) {
                continue;
            }

            preg_match_all("#\\b[a-zA-Z]*[mM]essage:\\s*'((?:[^'\\\\]|\\\\.)*)'#", (string) file_get_contents($file->getPathname()), $matches);

            foreach ($matches[1] as $literal) {
                $messages[] = strtr($literal, ["\\'" => "'", '\\\\' => '\\']);
            }
        }

        return array_values(array_unique($messages));
    }

    /**
     * @return array<string, string> message => traduction
     */
    private function ownTranslations(): array
    {
        $xliff = new SimpleXMLElement((string) file_get_contents(self::TRANSLATIONS));
        $xliff->registerXPathNamespace('x', 'urn:oasis:names:tc:xliff:document:1.2');

        $translations = [];

        foreach ($xliff->xpath('//x:trans-unit') ?: [] as $unit) {
            if (str_starts_with((string) $unit['id'], self::OWN_PREFIX)) {
                $translations[(string) $unit->source] = (string) $unit->target;
            }
        }

        return $translations;
    }

    /**
     * @return list<string>
     */
    private function placeholders(string $text): array
    {
        preg_match_all('#\\{\\{ \\w+ \\}\\}#', $text, $matches);
        $placeholders = $matches[0];
        sort($placeholders);

        return $placeholders;
    }
}
