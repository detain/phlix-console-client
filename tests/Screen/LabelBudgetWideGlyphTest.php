<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Screen;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\Dto\MediaItem;
use Phlix\Console\Api\Dto\RecentlyWatchedItem;
use Phlix\Console\I18n\Lang;
use Phlix\Console\Msg\CollectionsLoadedMsg;
use Phlix\Console\Msg\CreateLibrariesLoadedMsg;
use Phlix\Console\Msg\FavoritesLoadedMsg;
use Phlix\Console\Msg\PlaylistsLoadedMsg;
use Phlix\Console\Msg\WatchHistoryLoadedMsg;
use Phlix\Console\Screen\CollectionsScreen;
use Phlix\Console\Screen\FavoritesScreen;
use Phlix\Console\Screen\PlaylistsScreen;
use Phlix\Console\Screen\WatchHistoryScreen;
use Phlix\Console\Store\FavoritesStore;
use Phlix\Console\Tests\Api\FakeTransport;
use Phlix\Console\Ui\DisplayCells;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Util\Width;

/**
 * [review console-screens-060 / S-screens-058] behavior half of the
 * label-budget standardisation: the Favorites/Collections/Playlists/
 * WatchHistory windowing call sites and the two create-flow picker lines now
 * bill their label budget in {@see DisplayCells} instead of the vendor
 * {@see Width}.
 *
 * The observable delta is exactly the CU-054 reservation: U+23F8 ⏸ and U+25B6
 * ▶ score 1 cell under the vendor but 2 on an emoji-aware terminal, so a
 * Width-budgeted name could bill up to twice its budget in real columns.
 * Under the cell budget those names cut earlier and the row never over-spends.
 * Narrow labels (ASCII, CJK) are unaffected — the vendor already scores them
 * right — and that is pinned here too: the fix must not re-flow what already
 * fit.
 */
final class LabelBudgetWideGlyphTest extends TestCase
{
    /** 2 ASCII + 30 ⏸: 32 vendor cells but 62 display cells. */
    private const WIDE_GLYPH = "\u{23F8}";

    private static function wideName(): string
    {
        return 'ab' . str_repeat(self::WIDE_GLYPH, 30);
    }

    private function renderItem(object $screen, string $method, object $item): string
    {
        return (string) (new ReflectionMethod($screen, $method))->invoke($screen, $item);
    }

    private function favorites(int $cols): FavoritesScreen
    {
        $store = new FavoritesStore(new ApiClient('https://srv', new FakeTransport()));
        [$screen] = (new FavoritesScreen($store, $cols, 24))->update(new FavoritesLoadedMsg([]));

        return $screen;
    }

    public function testFavoritesRowBillsItsLabelBudgetInCells(): void
    {
        $screen = $this->favorites(40); // budget: cols-30 = 10
        $item = MediaItem::fromArray(['id' => 'f1', 'name' => self::wideName(), 'type' => 'movie']);
        $row = $this->renderItem($screen, 'renderItem', $item);
        $name = explode('  ♥  ', $row)[0];

        self::assertNotSame(self::wideName(), $name, 'the name is over budget and must be cut');
        self::assertLessThanOrEqual(
            10,
            DisplayCells::string($name),
            'the cut name bills at most 10 CELLS — Width::truncate kept 8 surviving ⏸ at 18 cells (red-on-parent)',
        );
        self::assertNotSame('', $name, 'the cut keeps the prefix, not an empty cell');
    }

    public function testWatchHistoryRowBillsItsLabelBudgetInCells(): void
    {
        $screen = new WatchHistoryScreen(new ApiClient('https://srv', new FakeTransport()), 40, 24);
        [$screen] = $screen->update(new WatchHistoryLoadedMsg([
            RecentlyWatchedItem::fromArray([
                'media_item_id' => 'm1',
                'name' => self::wideName(),
                'progress' => 0.5,
                'playback_status' => 'watching',
                'updated_at' => time(),
            ]),
        ]));

        $row = $this->renderItem($screen, 'renderItem', $screen->items()[0]);
        $name = explode('  ', $row)[0];

        self::assertLessThanOrEqual(10, DisplayCells::string($name), 'cols-30 billed in cells, not vendor columns');
        self::assertNotSame('', $name);
    }

    public function testCollectionsRowBillsItsLabelBudgetInCells(): void
    {
        $screen = new CollectionsScreen(new ApiClient('https://srv', new FakeTransport()), 14, 24); // budget: cols-4
        $item = MediaItem::fromArray(['id' => 'c1', 'name' => self::wideName(), 'type' => 'collection']);
        $row = $this->renderItem($screen, 'renderItem', $item);

        self::assertLessThanOrEqual(10, DisplayCells::string($row), 'cols-4 billed in cells, not vendor columns');
        self::assertNotSame('', $row);
    }

    public function testPlaylistsRowBillsItsLabelBudgetInCells(): void
    {
        $screen = new PlaylistsScreen(new ApiClient('https://srv', new FakeTransport()), 14, 24); // budget: cols-4
        $item = MediaItem::fromArray(['id' => 'p1', 'name' => self::wideName(), 'type' => 'playlist']);
        $row = $this->renderItem($screen, 'renderItem', $item);

        self::assertLessThanOrEqual(10, DisplayCells::string($row), 'cols-4 billed in cells, not vendor columns');
        self::assertNotSame('', $row);
    }

    /**
     * The picker lines (the second Collections/Playlists call site): arm the
     * create flow, feed the libraries directly, read the selected-library
     * line out of the rendered frame.
     *
     * @param 'playlists'|'collections' $kind
     */
    private function pickerNameLine(string $kind, string $libraryName): string
    {
        $api = new ApiClient('https://srv', new FakeTransport());
        $screen = $kind === 'collections'
            ? new CollectionsScreen($api, 80, 24)
            : new PlaylistsScreen($api, 80, 24);
        $loaded = $kind === 'collections'
            ? new CollectionsLoadedMsg(
                [MediaItem::fromArray(['id' => 'c1', 'name' => 'Alpha', 'type' => 'collection'])],
            )
            : new PlaylistsLoadedMsg(
                [MediaItem::fromArray(['id' => 'p1', 'name' => 'Alpha', 'type' => 'playlist'])],
            );
        [$screen] = $screen->update($loaded);

        [$arm] = $screen->update(new KeyMsg(KeyType::Char, 'n'));
        [$picker] = $arm->update(new CreateLibrariesLoadedMsg([['id' => 'L1', 'name' => $libraryName]]));

        foreach (explode("\n", $picker->view()) as $line) {
            if (!str_contains($line, "\u{23F8}")) {
                continue;
            }
            $pos = strpos($line, '▶ ');
            self::assertIsInt($pos, 'the selected-library line carries the ▶ cursor');

            return rtrim(str_replace('│', '', substr($line, $pos + 2)));
        }

        self::fail('the picker never rendered the library line');
    }

    public function testCollectionsPickerLineBillsItsLabelBudgetInCells(): void
    {
        $name = $this->pickerNameLine('collections', str_repeat("\u{23F8}", 60)); // 60 vendor, 120 cells

        self::assertLessThanOrEqual(
            74, // max(8, cols-6) at cols=80
            DisplayCells::string($name),
            'the picker name bills cells — Width::truncate kept all 60 ⏸ at 120 cells (red-on-parent)',
        );
        self::assertNotSame('', $name, 'the picker keeps a visible name');
    }

    public function testPlaylistsPickerLineBillsItsLabelBudgetInCells(): void
    {
        $name = $this->pickerNameLine('playlists', str_repeat("\u{23F8}", 60));

        self::assertLessThanOrEqual(74, DisplayCells::string($name), 'the picker name bills cells, not vendor columns');
        self::assertNotSame('', $name);
    }

    public function testNarrowLabelsAreByteIdenticalUnderTheCellBudget(): void
    {
        // The law must not re-flow what already fit: with no reserved glyph in
        // the name, DisplayCells == the vendor scorer, so every windowing site
        // cuts exactly where it cut before. ASCII and CJK cover both halves.
        $ascii = str_repeat('x', 50);
        $cjk = str_repeat('花', 20); // 20 codepoints, 40 cells — the vendor scores it right already

        $favorites = $this->favorites(40); // budget: cols-30 = 10
        foreach ([$ascii, $cjk] as $name) {
            $item = MediaItem::fromArray(['id' => 'f1', 'name' => $name, 'type' => 'movie']);
            $row = $this->renderItem($favorites, 'renderItem', $item);
            self::assertSame(
                Width::truncate($name, 10),
                explode('  ♥  ', $row)[0],
                'the name half of the row is the exact bytes the vendor cut produced',
            );
        }

        $collections = new CollectionsScreen( // budget: cols-4 = 10
            new ApiClient('https://srv', new FakeTransport()),
            14,
            24,
        );
        foreach ([$ascii, $cjk] as $name) {
            $item = MediaItem::fromArray(['id' => 'c1', 'name' => $name, 'type' => 'collection']);
            $row = $this->renderItem($collections, 'renderItem', $item);
            self::assertSame(Width::truncate($name, 10), $row, 'narrow names cut identically at the same budget');
        }

        $unnamed = MediaItem::fromArray(['id' => 'c1', 'name' => '', 'type' => 'collection']);
        $fallback = $this->renderItem($collections, 'renderItem', $unnamed);
        self::assertSame(
            Width::truncate(Lang::t('collections.unnamed'), 10),
            $fallback,
            'the unnamed fallback is billed the same way',
        );
    }
}
