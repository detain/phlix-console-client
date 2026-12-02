<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Ui;

use Phlix\Console\Ui\FilterBar;
use PHPUnit\Framework\TestCase;
use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Width;

/**
 * [phlix-console-shell-013] render() emitted every available genre as a
 * bracket chip with no width budget, so a record box with a dozen genres
 * pushed the bar — and the line the terminal wrapped — off any narrow
 * screen. render() now takes the terminal width and windows the chip strip
 * around the cursor through the same ListWindow offset law the menus use;
 * the legacy zero-arg call keeps drawing every chip (unbounded callers).
 */
final class FilterBarChipWindowTest extends TestCase
{
    /** Active-focus constant: GENRE, mirrored from the private control ids. */
    private const GENRE = 3;

    /**
     * @return list<string>
     */
    private static function genres(int $count): array
    {
        return array_map(static fn (int $i): string => "g$i", range(1, $count));
    }

    /**
     * @param list<string> $available
     */
    private static function bar(array $available, int $cursor = 0): FilterBar
    {
        return new FilterBar(search: 'x', active: self::GENRE, availableGenres: $available, genreCursor: $cursor);
    }

    public function testChipRowFitsTheTerminalWithMargin(): void
    {
        $plain = Ansi::strip(self::bar(self::genres(12))->render(60));

        self::assertLessThanOrEqual(58, Width::string($plain), 'a 60-col screen may not be overrun by the chip strip');
        self::assertStringContainsString('[g1]', $plain, 'the cursor-side chips stay visible');
        self::assertStringNotContainsString('[g12]', $plain, 'chips past the budget scroll out instead of overflowing');
    }

    public function testChipWindowFollowsTheCursorToTheEndOfTheStrip(): void
    {
        $plain = Ansi::strip(self::bar(self::genres(30), 29)->render(60));

        self::assertLessThanOrEqual(58, Width::string($plain));
        self::assertStringContainsString('[g30]', $plain, 'the chip under the cursor must always be drawn');
        self::assertStringNotContainsString('[g12]', $plain, 'the window slides, the strip does not grow');
    }

    public function testAnUnbudgetablePrefixDrawsNoChips(): void
    {
        $bar = (new FilterBar(active: self::GENRE))->withGenres(self::genres(12));

        $plain = Ansi::strip($bar->render(60));

        self::assertStringNotContainsString('[g1]', $plain, 'when even the fixed labels eat the screen, chips yield');
        self::assertStringContainsString('Genres:', $plain, 'the label itself stays so the bar is never a blank');
    }

    public function testASingleChipWiderThanTheBudgetTruncates(): void
    {
        $bar = new FilterBar(
            search: 'xx',
            active: self::GENRE,
            availableGenres: ['ab', 'cd', 'wide-genre-name'],
            genreCursor: 2,
        );

        $plain = Ansi::strip($bar->render(60));

        self::assertLessThanOrEqual(58, Width::string($plain));
        self::assertStringNotContainsString(
            '[wide-genre-name]',
            $plain,
            'the oversized cursor chip must not blow the budget',
        );
        self::assertStringContainsString('Genres:', $plain);
    }

    public function testLegacyUnboundedCallerStillGetsEveryChip(): void
    {
        $plain = Ansi::strip(self::bar(self::genres(12))->render());

        foreach (self::genres(12) as $genre) {
            self::assertStringContainsString(
                "[$genre]",
                $plain,
                'a width-less caller keeps drawing every chip (explicit opt-out, not the app path)',
            );
        }
    }

    /**
     * Ceiling pins alone cannot tell a widest-fit window from the degenerate
     * lone-chip fallback — both are "within budget". These growth pins demand
     * the strip EXPANDS into the budget it was given.
     */
    public function testTheWindowGrowsIntoTheBudgetBesideTheCursor(): void
    {
        $plain = Ansi::strip(self::bar(self::genres(12))->render(60));

        self::assertStringContainsString('[g2]', $plain, 'the budget pays for the cursor chip plus its neighbour');
    }

    public function testTheWindowCentersOnAMidStripCursor(): void
    {
        $plain = Ansi::strip(self::bar(self::genres(12), 6)->render(80));

        self::assertStringContainsString('[g7]', $plain, 'the cursor chip anchors the window');
        self::assertStringContainsString('[g5]', $plain, 'lower neighbours enter the window');
        self::assertStringContainsString('[g9]', $plain, 'upper neighbours enter the window');
        self::assertStringNotContainsString('[g10]', $plain, 'but only as far as the budget reaches');
    }
}
