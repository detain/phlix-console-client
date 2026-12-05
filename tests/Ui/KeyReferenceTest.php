<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Ui;

use Phlix\Console\Ui\KeyReference;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The drift guard [findings 003, phlix-console-once-006]: the '?' overlay and
 * the manual's Keybindings chapter are cross-checked IN BOTH DIRECTIONS —
 * every chord the reference carries must be in the manual
 * ({@see testEveryChordIsDocumentedInTheShippedKeybindingsSection}) and every
 * chord the manual's tables name must be in the reference
 * ({@see testEveryChordInTheManualTablesIsInTheReference}). The window stops
 * at Administration keys by design: admin screens advertise their own keys in
 * their hint lines, and the exemption is stated in the manual's `?` row and
 * the KeyReference class docblock, so it cannot rot silently either.
 */
final class KeyReferenceTest extends TestCase
{
    /** Named chords longer than one cell character (word keys + combos). */
    private const NAMED_CHORDS = ['PgUp', 'PgDn', 'Home', 'End', 'Enter', 'Esc', 'Tab', 'Space', 'Shift', 'Ctrl-C', 'Ctrl-K', 'Ctrl-Z', 'A–Z', '0–9', '↑↓←→'];

    public function testEveryChordIsDocumentedInTheShippedKeybindingsSection(): void
    {
        $section = self::keybindingsWindow();

        foreach (KeyReference::sections() as $s) {
            foreach ($s['rows'] as [$keys]) {
                // Split "a / b", "a or b" into individual chords; arrow runs
                // ("↑↓←→", "←→") stand for each arrow and expand per-char; each
                // chord must appear in backticks.
                foreach (preg_split('~ / | or ~', $keys) ?: [] as $chord) {
                    foreach (self::expandRun($chord) as $one) {
                        self::assertStringContainsString('`' . $one, $section, "chord '$one' missing from docs/clients/console.md Keybindings");
                    }
                }
            }
        }
    }

    /**
     * [finding 003] The other direction: the overlay must carry the FULL
     * chapter (up to Administration keys), not a subset. Backticked cells in
     * the manual's tables that name a chord — single characters, the word
     * keys, ranges and the Enter glyph — must all resolve into the reference;
     * prose cells (endpoint verbs, `delete`, `fg`, multi-word spans) are not
     * chords and the accept-rule excludes them mechanically.
     */
    public function testEveryChordInTheManualTablesIsInTheReference(): void
    {
        $reference = self::referenceChords();

        $missing = [];
        foreach (self::manualChords() as $chord) {
            if (!in_array($chord, $reference, true)) {
                $missing[] = $chord;
            }
        }

        self::assertSame(
            [],
            array_values(array_unique($missing)),
            'the manual names chords the ? overlay does not carry — the drift the one-directional guard let through (phlix-console-once-003).',
        );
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

    /**
     * [S-playback-42 / phlix-console-playback-037] The picker/overlay keys
     * that actually ship behind PlayerScreen's transport (s skip, o start-over,
     * v quality, w For You, y SyncPlay modal, z sleep timer) must each carry
     * their Player row with the exact en label — the roster was complete on
     * disk but unasserted, which is what let it drift silently before.
     */
    public function testPlayerBlockListsThePickerAndOverlayKeys(): void
    {
        \SugarCraft\Core\I18n\T::reset();
        $rows = null;
        foreach (KeyReference::sections() as $section) {
            if ($section['title'] === 'Player') {
                $rows = $section['rows'];
            }
        }
        self::assertNotNull($rows, 'the player has no section in the key reference');

        $byChord = [];
        foreach ($rows as [$keys, $label]) {
            $byChord[$keys] = $label;
        }

        self::assertSame('Skip intro / credits', $byChord['s'] ?? null);
        self::assertSame('Start over', $byChord['o'] ?? null);
        self::assertSame('Quality selector (transcoded only)', $byChord['v'] ?? null);
        self::assertSame('"For You" recommendations', $byChord['w'] ?? null);
        self::assertSame('SyncPlay modal (watch group)', $byChord['y'] ?? null);
        self::assertSame('Sleep-timer picker', $byChord['z'] ?? null);
    }

    /**
     * [S-playback-42 / phlix-console-playback-037] The one-way binding guard:
     * every single-character rune PlayerScreen's dispatcher compares against
     * must have a Player-section row covering it (case-insensitively — the
     * roster names one row per shift/plain family, e.g. 'a / S / C' and
     * 'q or Esc'). A future key bound without a row reddens this test.
     */
    public function testEveryKeyThePlayerBindsHasARosterRow(): void
    {
        \SugarCraft\Core\I18n\T::reset();

        $src = (string) file_get_contents(__DIR__ . '/../../src/Screen/PlayerScreen.php');
        $start = strpos($src, 'private function handleKey(KeyMsg $msg): array');
        $end = $start === false ? false : strpos($src, 'return $this->forwardToInner($msg);', $start);
        if ($start === false || $end === false) {
            throw new RuntimeException(
                'the PlayerScreen key dispatcher or its fallthrough terminator moved — re-anchor the scanner',
            );
        }

        preg_match_all("/->rune === '(.)'/u", substr($src, $start, $end - $start), $matches);
        $bound = array_values(array_unique($matches[1]));
        self::assertGreaterThanOrEqual(
            15,
            count($bound),
            'the dispatcher scanner found almost no rune bindings — it is broken, not clean',
        );

        $rows = null;
        foreach (KeyReference::sections() as $section) {
            if ($section['title'] === 'Player') {
                $rows = $section['rows'];
            }
        }
        self::assertNotNull($rows, 'the player has no section in the key reference');

        $covered = [];
        foreach ($rows as [$keys]) {
            foreach (preg_split('~ / | or ~', $keys) ?: [] as $chord) {
                if (strlen($chord) === 1 && ctype_alpha($chord)) {
                    $covered[] = strtolower($chord);
                }
            }
        }

        foreach ($bound as $rune) {
            self::assertContains(
                strtolower($rune),
                $covered,
                "PlayerScreen binds '$rune' but the ? overlay carries no Player row for it (playback-037 drift).",
            );
        }
    }

    /** The Keybindings chapter, stopping at the exempted Administration subsection. */
    private static function keybindingsWindow(): string
    {
        $doc = (string) file_get_contents(__DIR__ . '/../../docs/clients/console.md');
        $start = strpos($doc, '### Keybindings');
        $end = strpos($doc, '#### Administration keys');
        if ($start === false || $end === false) {
            throw new RuntimeException('the Keybindings chapter or its Administration-keys terminator moved — re-anchor the window');
        }

        return substr($doc, $start, $end - $start);
    }

    /**
     * Every chord the reference can answer with: raw cells, their ' / ' and
     * ' or ' parts, and the individual arrows of any arrow run.
     *
     * @return list<string>
     */
    private static function referenceChords(): array
    {
        $set = [];
        foreach (KeyReference::sections() as $section) {
            foreach ($section['rows'] as [$keys]) {
                $set[] = $keys;
                foreach (preg_split('~ / | or ~', $keys) ?: [] as $part) {
                    foreach (self::expandRun($part) as $one) {
                        $set[] = $one;
                    }
                }
            }
        }

        return array_values(array_unique($set));
    }

    /**
     * The chords the manual's tables name: backticked cells that are a single
     * character, a named word key, or the Enter glyph (same chord, different
     * rendering, on the two playlist screens).
     *
     * @return list<string>
     */
    private static function manualChords(): array
    {
        if (!preg_match_all('/`([^`]+)`/u', self::keybindingsWindow(), $matches)) {
            throw new RuntimeException('the Keybindings window names no backticked cells — scanner is broken');
        }

        $chords = [];
        foreach ($matches[1] as $cell) {
            if ($cell === '⏎') {
                $chords[] = 'Enter';
                continue;
            }
            if (mb_strlen($cell) === 1) {
                // Star-picker digits ride the player's percentage range row.
                $chords[] = ctype_digit($cell) ? '0–9' : $cell;
                continue;
            }
            if (in_array($cell, self::NAMED_CHORDS, true)) {
                foreach (self::expandRun($cell) as $one) {
                    $chords[] = $one;
                }
            }
        }

        return $chords;
    }

    /**
     * An arrow run ('↑↓←→', '←→') is a stand for each arrow it shows; every
     * other cell is its own chord.
     *
     * @return list<string>
     */
    private static function expandRun(string $cell): array
    {
        return preg_match('/^[↑↓←→]+$/u', $cell) === 1
            ? mb_str_split($cell)
            : [$cell];
    }
}
