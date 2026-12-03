<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Ui;

use Phlix\Console\Ui\KeyReference;
use PHPUnit\Framework\TestCase;

final class KeyReferenceTest extends TestCase
{
    public function testEveryChordIsDocumentedInTheShippedKeybindingsSection(): void
    {
        $doc = (string) file_get_contents(__DIR__ . '/../../docs/clients/console.md');
        $start = strpos($doc, '### Keybindings');
        $end = strpos($doc, '#### Administration keys');
        self::assertNotFalse($start);
        self::assertNotFalse($end);
        $section = substr($doc, $start, $end - $start);

        foreach (KeyReference::sections() as $s) {
            foreach ($s['rows'] as [$keys]) {
                // Split "a / b", "a or b" into individual chords; each must appear in backticks.
                foreach (preg_split('~ / | or ~', $keys) ?: [] as $chord) {
                    self::assertStringContainsString('`' . $chord, $section, "chord '$chord' missing from docs/clients/console.md Keybindings");
                }
            }
        }
    }

    public function testLinesRenderEveryRow(): void
    {
        $lines = implode("\n", KeyReference::lines());
        self::assertStringContainsString('Command palette', $lines);
        self::assertStringContainsString('?', $lines);
    }

    /** The overlay's title and hint ride the catalog, not literals [CON-S16]. */
    public function testKeyHelpTitleAndHintAreLocalized(): void
    {
        \SugarCraft\Core\I18n\T::reset();
        \SugarCraft\Core\I18n\T::setLocale('de');
        try {
            $view = \SugarCraft\Core\Util\Ansi::strip((new \Phlix\Console\Screen\KeyHelpScreen(100, 30))->view());
            self::assertStringContainsString('Tastenkürzel', $view);
            self::assertStringContainsString('zurück', $view);
            self::assertStringNotContainsString('Keyboard shortcuts', $view);
        } finally {
            \SugarCraft\Core\I18n\T::reset();
        }
    }

    /**
     * [S-console-once-14d] The playlist flow the S-console-once-14 series
     * shipped (n create / d delete on the list screens, a add / r remove on
     * detail and membership) surfaces in the overlay. Labels ride the catalog
     * — en byte-exact, de proves resolution, same discipline as CON-S16 and
     * finding 006 above.
     */
    public function testPlaylistFlowRowsAreInTheReference(): void
    {
        \SugarCraft\Core\I18n\T::reset();
        $rows = null;
        foreach (KeyReference::sections() as $section) {
            if ($section['title'] === 'Lists and playlists') {
                $rows = $section['rows'];
            }
        }
        self::assertNotNull($rows, 'the playlist flow has no section in the key reference');
        self::assertSame(['n', 'd', 'a', 'r'], array_column($rows, 0));
        $labels = array_column($rows, 1);
        self::assertContains('Create a playlist', $labels);
        self::assertContains('Delete a list (type delete to confirm)', $labels);
        self::assertContains('Add a title to a playlist', $labels);
        self::assertContains('Remove a title from a playlist', $labels);

        \SugarCraft\Core\I18n\T::setLocale('de');
        try {
            $de = implode("\n", KeyReference::lines());
            self::assertStringContainsString('Listen und Wiedergabelisten', $de);
            self::assertStringContainsString('Wiedergabeliste erstellen', $de);
            self::assertStringNotContainsString('Lists and playlists', $de);
        } finally {
            \SugarCraft\Core\I18n\T::reset();
        }
    }

    /**
     * The table's section titles and row labels ride the catalog
     * [S-shell-18, finding 006]: byte-identical through en (zero-golden law),
     * translated through de. The de 'Wiedergabe' (player) / 'Befehlspalette'
     * terms also prove the labels resolve from the catalog, not from literals.
     */
    public function testSectionTitlesAndRowLabelsAreLocalized(): void
    {
        \SugarCraft\Core\I18n\T::reset();
        $en = implode("\n", KeyReference::lines());
        self::assertStringContainsString('Navigation', $en);
        self::assertStringContainsString('Command palette', $en);
        self::assertStringContainsString('Close the player', $en);

        \SugarCraft\Core\I18n\T::setLocale('de');
        try {
            $de = implode("\n", KeyReference::lines());
            self::assertStringContainsString('Befehlspalette', $de);
            self::assertStringContainsString('Wiedergabe / Pause', $de);
            self::assertStringContainsString('Player schließen', $de);
            self::assertStringNotContainsString('Command palette', $de);
            self::assertStringNotContainsString('Play / pause', $de);
        } finally {
            \SugarCraft\Core\I18n\T::reset();
        }
    }
}
