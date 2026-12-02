<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Ui;

use Phlix\Console\Ui\ListWindow;
use Phlix\Console\Ui\Table;
use PHPUnit\Framework\TestCase;
use SugarCraft\Core\Util\Ansi;

/**
 * The windowed row feed (S-shell-17 / phlix-console-shell-020): Table builds
 * only the [$offset, $offset + viewport) slice per frame, so a long dataset
 * costs viewport-sized Row-object garbage per tick instead of dataset-sized.
 *
 * The witness is the counted seam {@see Table::rowsMaterialized()} — never
 * wall-clock. TableTest keeps owning WHAT the frames look like (its byte-exact
 * header pin and windowing tests are the identity proof that slicing the feed
 * changed nothing observable); this class pins HOW MUCH reaches the library.
 * Each pin is two-sided: an upper bound catches a stripped window (5k built),
 * the exact equality catches an over-eager slice (e.g. always 1 row).
 */
final class TableWindowMaterializationTest extends TestCase
{
    private const COLUMNS = [
        ['title' => 'Name', 'width' => 0],                    // flex
        ['title' => 'Qty', 'width' => 5, 'align' => 'right'],
    ];

    private const BIG = 5000;
    private const VIEWPORT = 12;

    /** @return list<list<string>> $n rows: ["item K", "K"] */
    private static function rows(int $n): array
    {
        $rows = [];
        for ($i = 0; $i < $n; $i++) {
            $rows[] = ['item ' . $i, (string) $i];
        }

        return $rows;
    }

    /** @param list<string> $rawLines lines as rendered, ANSI intact */
    private static function highlightLine(array $rawLines): string
    {
        $hits = array_values(array_filter($rawLines, static fn (string $line): bool => self::hasReverse($line)));
        self::assertCount(1, $hits, 'exactly one row carries the selection highlight');

        return (string) $hits[0];
    }

    private static function hasReverse(string $line): bool
    {
        return preg_match('/\e\[(?:[0-9;]*;)?7(?:;[0-9;]*)?m/', $line) === 1;
    }

    public function testFiveThousandRowFeedStaysInsideTheWindow(): void
    {
        $out = Table::render(self::COLUMNS, self::rows(self::BIG), 2500, 60, self::VIEWPORT);

        // The step's acceptance bound, stated absolutely: no dataset-sized feed.
        self::assertLessThanOrEqual(self::VIEWPORT, Table::rowsMaterialized(), 'window-sized feed');
        self::assertGreaterThan(0, Table::rowsMaterialized(), 'the window is not vacuous');
        // Middle of a 5000-row list in a 12-row window shows a full window.
        self::assertSame(self::VIEWPORT, Table::rowsMaterialized());

        $lines = explode("\n", $out);
        self::assertMatchesRegularExpression('/item 2500\b/', Ansi::strip(self::highlightLine($lines)));
    }

    /**
     * Every selection posture the app can present — top, centred, bottom,
     * stale-beyond-end, negative — feeds exactly min(viewport, count - offset)
     * rows and still highlights the row the un-windowed path would have.
     */
    public function testMaterializationTracksTheWindowAcrossASelectionSweep(): void
    {
        $rows = self::rows(self::BIG);
        foreach ([0, 1, 5, 6, 11, 12, 100, 2500, 4987, 4988, 4998, 4999, 5000, 6000, -1, -50] as $selected) {
            $out = Table::render(self::COLUMNS, $rows, $selected, 60, self::VIEWPORT);
            $offset = ListWindow::offset(self::BIG, $selected, self::VIEWPORT);

            self::assertSame(
                min(self::VIEWPORT, self::BIG - $offset),
                Table::rowsMaterialized(),
                "window-sized feed at selected {$selected}"
            );

            // The highlight lands on the clamped selection, inside the window.
            $effective = max(0, min($selected, self::BIG - 1));
            $lines = explode("\n", $out);
            $highlight = Ansi::strip(self::highlightLine($lines));
            self::assertMatchesRegularExpression('/item ' . $effective . '\b/', $highlight);
        }
    }

    public function testDatasetSmallerThanTheWindowFeedsInFull(): void
    {
        Table::render(self::COLUMNS, self::rows(3), 1, 60, self::VIEWPORT);

        // count <= viewport: no rows are withheld — the pin's other arm, so a
        // slice that dropped a visible row on short lists would redden here.
        self::assertSame(3, Table::rowsMaterialized());
    }

    public function testEmptyDatasetFeedsNoRowsAndRendersQuietly(): void
    {
        $out = Table::render(self::COLUMNS, [], 0, 60, self::VIEWPORT);

        self::assertSame(0, Table::rowsMaterialized());
        self::assertStringContainsString('Name', Ansi::strip($out), 'the header survives an empty window');
        self::assertFalse(self::hasReverse($out), 'nothing is highlighted with nothing to highlight');
    }
}
