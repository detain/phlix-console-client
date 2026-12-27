<?php

/**
 * [phlix-console-shell-032] windowRange() walked every viewport with
 * array_sum(array_slice($widths, ...)) — O(n²) over the facet strip, per
 * repaint. It is now a prefix-sum O(n) walk. This is the seat's equality
 * fixture: the legacy implementation is re-spelled verbatim here and the
 * two must answer the SAME [from, to) range for every cursor/budget the
 * renderer can reach, including wide-glyph chips (the widths go through
 * Width::string, so the sums are display cells, not codepoints).
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Ui;

use Phlix\Console\Ui\FilterBar;
use Phlix\Console\Ui\ListWindow;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use SugarCraft\Core\Util\Width;

final class FilterBarWindowEquivalenceTest extends TestCase
{
    /** Active-focus constant: GENRE, mirrored from the private control ids. */
    private const GENRE = 3;

    /**
     * The pre-S-shell-032 implementation, copied verbatim — the fixture's
     * reference half. Do not "optimise" this: its whole job is to be the
     * slow old answer the new one must match.
     *
     * @param list<string> $availableGenres
     *
     * @return array{0:int, 1:int}
     */
    private static function legacyWindowRange(array $availableGenres, int $genreCursor, int $budget): array
    {
        $count = count($availableGenres);
        $cursor = max(0, min($genreCursor, $count - 1));

        $widths = [];
        foreach ($availableGenres as $index => $genre) {
            $widths[$index] = Width::string('[' . $genre . ']');
        }

        $best = [$cursor, $cursor + 1];

        for ($viewport = 1; $viewport <= $count; $viewport++) {
            $offset = ListWindow::offset($count, $cursor, $viewport);
            $last = min($count, $offset + $viewport);
            $needed = array_sum(array_slice($widths, $offset, $last - $offset)) + ($last - $offset - 1);

            if ($needed <= $budget) {
                $best = [$offset, $last];
            }
        }

        return $best;
    }

    /**
     * @param list<string> $availableGenres
     *
     * @return array{0:int, 1:int}
     */
    private static function currentWindowRange(array $availableGenres, int $genreCursor, int $budget): array
    {
        $bar = new FilterBar(
            search: 'x',
            active: self::GENRE,
            availableGenres: $availableGenres,
            genreCursor: $genreCursor,
        );

        $method = new ReflectionMethod(FilterBar::class, 'windowRange');
        $method->setAccessible(true);

        /** @var array{0:int, 1:int} $range */
        $range = $method->invoke($bar, $budget);

        return $range;
    }

    /** @return iterable<string, array{list<string>, int, int}> */
    public static function windowFixtureProvider(): iterable
    {
        $genres = static fn (int $n): array => array_map(static fn (int $i): string => "g$i", range(1, $n));
        $wide = ['ab', '日本語のジャンル', 'cd', 'émoji 🎬', 'wide-genre-name', 'g6', 'g7', 'g8'];

        $budgets = [0, 1, 4, 10, 23, 40, 60, 80, 120, 500];

        foreach ([1, 2, 5, 12, 30] as $count) {
            foreach ($budgets as $budget) {
                yield "plain-{$count}-b{$budget}" => [$genres($count), intdiv($count, 2), $budget];
            }
        }

        // Every cursor position on a mid-size strip — the ListWindow offset
        // law clamps differently at the edges.
        foreach (range(0, 11) as $cursor) {
            foreach ([0, 7, 19, 55, 500] as $budget) {
                yield "cursor-{$cursor}-b{$budget}" => [$genres(12), $cursor, $budget];
            }
        }

        // Wide-glyph chips: display-cell sums, not codepoints.
        foreach ($budgets as $budget) {
            foreach ([0, 1, 5, 3, 7] as $cursor) {
                yield "wide-{$cursor}-b{$budget}" => [$wide, $cursor, $budget];
            }
        }
    }

    #[DataProvider('windowFixtureProvider')]
    public function testThePrefixSumWalkEqualsTheLegacyScan(array $genres, int $cursor, int $budget): void
    {
        self::assertSame(
            self::legacyWindowRange($genres, $cursor, $budget),
            self::currentWindowRange($genres, $cursor, $budget),
            sprintf(
                'windowRange must agree with the old implementation for count=%d cursor=%d budget=%d',
                count($genres),
                $cursor,
                $budget,
            ),
        );
    }
}
