<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Screen;

use Phlix\Console\Screen\KeyHelpScreen;
use Phlix\Console\Ui\KeyReference;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SugarCraft\Core\I18n\T;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Util\Ansi;

/**
 * Direct tests for the '?' overlay [finding console-screens-028, S-screens-026].
 *
 * Two legs, per the finding's cure:
 *
 * 1. GOLDEN — KeyHelpScreen must actually render the key reference: every
 *    category section title, in table order, plus every body line of
 *    {@see KeyReference::lines()}, and paging must reach the last section
 *    without a blank pane. Before this file the screen had no suite at all
 *    (only an AppTest instanceof and the KeyReferenceTest data test), so a
 *    screen that stopped drawing its own table would have stayed green.
 *
 * 2. BINDING-SOURCE CROSS-CHECK — every key the overlay renders must be
 *    gated somewhere in the shipped binding source: the hand-written rune
 *    gates under src/ (the -064 class of sites), with the three chords the
 *    runtime itself owns spelled out explicitly (Ctrl-C / Ctrl-K ride the
 *    App.php ctrl arms, Ctrl-Z the sugar-core SIGTSTP arm, and the 0–9
 *    percent-seek digits ride PlayerScreen's forward-to-inner-player arm).
 *    A key deleted from the gates while the overlay still advertises it
 *    reddens this test — the drift -028 called "silent" is now catchable.
 *    NOTE (phase-4 ordering): if S-screens-062 adopts the vendored
 *    sugar-core KeyBindings registry, this evidence map is the contract
 *    that switches to consulting the registry instead of scanning gates.
 */
final class KeyHelpScreenTest extends TestCase
{
    /**
     * The en golden of the category sections, in table order. A rename,
     * retitle or reorder of a section is a visible contract change to the
     * '?' overlay and must land here on purpose.
     */
    private const SECTION_TITLES = [
        '  Navigation',
        '  Search and commands',
        '  Player',
        '  Media detail',
        '  Watching & ratings',
        '  Lists and playlists',
        '  Photos viewer',
        '  Cast',
        '  Music & audiobooks',
        '  Servers',
        '  Settings screen',
        '  Recommendations',
        '  Favorites',
        '  Watch history',
        '  Device sessions',
    ];

    /**
     * Named chords → the literal their handler must contain in the src/
     * gate scan. The arrows ride KeyType, Shift rides the KeyMsg flag the
     * cast/fast-seek arms read.
     */
    private const NAMED_KEY_EVIDENCE = [
        'Esc' => 'KeyType::Escape',
        'Enter' => 'KeyType::Enter',
        'Tab' => 'KeyType::Tab',
        'Space' => 'KeyType::Space',
        'PgUp' => 'KeyType::PageUp',
        'PgDn' => 'KeyType::PageDown',
        'Home' => 'KeyType::Home',
        'End' => 'KeyType::End',
        'Shift' => '$msg->shift',
        '↑' => 'KeyType::Up',
        '↓' => 'KeyType::Down',
        '←' => 'KeyType::Left',
        '→' => 'KeyType::Right',
    ];

    protected function setUp(): void
    {
        T::reset();
    }

    public function testGoldenRendersEveryCategorySectionInOrder(): void
    {
        $view = $this->tallView();

        self::assertStringContainsString('Keyboard shortcuts', $view, 'the overlay lost its title chrome');
        self::assertStringContainsString('Esc  back', $view, 'the overlay lost its hint line');
        self::assertSame(
            self::SECTION_TITLES,
            array_values(array_filter(
                $this->bodyLines($view),
                static fn (string $line): bool => preg_match('/^ {2}\S/u', $line) === 1,
            )),
            'the rendered category sections drifted from the golden (order is part of the contract: '
                . 'the overlay walks the client top-to-bottom like the manual does)',
        );
    }

    public function testGoldenRendersEveryReferenceLine(): void
    {
        $view = $this->tallView();

        foreach (KeyReference::lines() as $line) {
            self::assertStringContainsString(
                $line,
                $view,
                'KeyHelpScreen does not render a KeyReference line — the screen and its own table drifted [-028]',
            );
        }
    }

    public function testEveryRenderedKeyExistsInTheBindingSource(): void
    {
        $src = self::bindingSource();
        $missing = [];
        $unmapped = [];
        $checked = 0;

        foreach ($this->renderedKeys($this->tallView()) as $keyColumn) {
            foreach (self::chordsOf($keyColumn) as $chord) {
                $checked++;
                if (isset(self::NAMED_KEY_EVIDENCE[$chord])) {
                    if (!str_contains($src, self::NAMED_KEY_EVIDENCE[$chord])) {
                        $missing[] = $chord;
                    }

                    continue;
                }
                if ($chord === 'Ctrl-C' || $chord === 'Ctrl-K') {
                    $rune = $chord === 'Ctrl-C' ? 'c' : 'k';
                    // Evidence must be a POSITIVE ctrl arm: an anchored
                    // `&& $msg->ctrl` after the rune gate. The unanchored
                    // gap let a negated guard (`&& !$msg->ctrl`, e.g.
                    // SearchScreen's plain-c arm) stand in as proof, so a
                    // deleted chord handler could drift silently [-064].
                    if (preg_match("/rune === '$rune'[^\n]*&&\\s*\\\$msg->ctrl/", $src) !== 1) {
                        $missing[] = $chord;
                    }

                    continue;
                }
                if ($chord === 'Ctrl-Z') {
                    // The suspend chord is the runtime's, not a rune gate:
                    // sugar-core arms SIGTSTP to SuspendMsg (Program.php).
                    if (!str_contains(self::sugarCoreProgram(), 'SIGTSTP')) {
                        $missing[] = $chord;
                    }

                    continue;
                }
                if ($chord === 'A–Z') {
                    // The letter rail accepts any letter via ctype_alpha in
                    // the rail-jump arm (LibraryScreen), not one gate per row.
                    if (!str_contains($src, 'ctype_alpha')) {
                        $missing[] = $chord;
                    }

                    continue;
                }
                if ($chord === '0–9') {
                    // Percent seek rides the inner player: PlayerScreen
                    // forwards unhandled keys through forwardToInner().
                    if (!str_contains($src, 'forwardToInner')) {
                        $missing[] = $chord;
                    }

                    continue;
                }
                if (preg_match('/^.$/u', $chord) === 1) {
                    if (preg_match("/rune === '" . preg_quote($chord, '/') . "'/", $src) !== 1) {
                        $missing[] = $chord;
                    }

                    continue;
                }
                $unmapped[] = $chord;
            }
        }

        self::assertGreaterThan(40, $checked, 'the cross-check found almost no chords to check — parsing broke');
        self::assertSame(
            [],
            array_values(array_unique($missing)),
            'the ? overlay advertises keys nothing binds — the hand-gate drift class [-064] '
                . 'caught at the screen [-028]',
        );
        self::assertSame(
            [],
            array_values(array_unique($unmapped)),
            'a rendered chord has no binding-evidence rule here — add the explicit evidence (see the class docblock), '
                . 'never let the overlay advertise a chord the cross-check cannot verify',
        );
    }

    public function testPagingReachesTheLastSectionWithoutABlankPane(): void
    {
        $screen = new KeyHelpScreen(120, 24);
        $first = $this->bodyLines(Ansi::strip($screen->view()));

        self::assertContains('  Navigation', $first);
        self::assertNotContains(
            '  Device sessions',
            $first,
            'a 24-row first page shows the whole table — slicing broke',
        );

        // More PageDowns than the table has pages: the offset must clamp at
        // the last page, not scroll past the end into a blank pane.
        for ($i = 0; $i < 10; $i++) {
            [$screen] = $screen->update(new KeyMsg(KeyType::PageDown));
        }
        $last = $this->bodyLines(Ansi::strip($screen->view()));
        self::assertContains('  Device sessions', $last, 'paging never reaches the final section');

        [$screen] = $screen->update(new KeyMsg(KeyType::PageDown));
        self::assertSame(
            $last,
            $this->bodyLines(Ansi::strip($screen->view())),
            'the offset overscrolled past the last page',
        );
    }

    /** The whole table inside one window: every line of lines() rendered. */
    private function tallView(): string
    {
        $rows = count(KeyReference::lines()) + 16;

        return Ansi::strip((new KeyHelpScreen(120, $rows))->view());
    }

    /**
     * The framed body lines (panel-interior lines, right-trimmed) of a
     * stripped view: titles carry their 2-space indent, rows their 4.
     *
     * @return list<string>
     */
    private function bodyLines(string $view): array
    {
        $out = [];
        foreach (explode("\n", $view) as $line) {
            if (preg_match('/^││(.*)││$/u', $line, $m) === 1) {
                $out[] = rtrim($m[1]);
            }
        }

        return $out;
    }

    /**
     * The key column of every rendered row line — the chords exactly as the
     * overlay paints them, not re-read from the data source.
     *
     * @return list<string>
     */
    private function renderedKeys(string $view): array
    {
        $keys = [];
        foreach ($this->bodyLines($view) as $line) {
            if (preg_match('/^ {4}(\S(?:.*?\S)?)\s{2,}\S/u', $line, $m) === 1) {
                $keys[] = $m[1];
            }
        }

        self::assertNotEmpty($keys, 'the overlay rendered no key rows at all');

        return $keys;
    }

    /**
     * Split a rendered key column into individual chords: "a / b" and
     * "a or b" list several chords; an arrow run ("↑↓←→", "←→") stands for
     * each arrow it draws.
     *
     * @return list<string>
     */
    private static function chordsOf(string $keys): array
    {
        $out = [];
        foreach (preg_split('~ / | or ~', $keys) ?: [] as $chord) {
            if ($chord !== '' && preg_match('~^[↑↓←→]+$~u', $chord) === 1) {
                foreach (preg_split('//u', $chord, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $one) {
                    $out[] = $one;
                }

                continue;
            }
            $out[] = $chord;
        }

        return $out;
    }

    /** The shipped hand-gate binding source: every PHP file under src/. */
    private static function bindingSource(): string
    {
        $root = dirname(__DIR__, 2) . '/src';
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS),
        );
        $src = '';
        foreach ($files as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $src .= (string) file_get_contents($file->getPathname());
            }
        }

        self::assertNotEmpty($src, 'no src/ binding source to cross-check against');

        return $src;
    }

    /** The vendored runtime that owns the Ctrl-Z (SIGTSTP) arm. */
    private static function sugarCoreProgram(): string
    {
        $path = dirname(__DIR__, 2) . '/vendor/sugarcraft/sugar-core/src/Program.php';
        $body = file_get_contents($path);
        self::assertIsString($body, 'sugar-core Program.php missing — the Ctrl-Z binding source vanished');

        return $body;
    }
}
