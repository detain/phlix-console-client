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
 * [review console-screens-060 / S-screens-058, r1 cure] the six windowing/
 * picker sites are panel-interior rows and stay on the vendor {@see Width}.
 *
 * The r1 review convicted the first cure for converting exactly the two
 * things the DisplayCells docblock (src/Ui/DisplayCells.php:43-46) exempts —
 * table cells (`renderItem` in Favorites/Collections/Playlists/WatchHistory)
 * and the cursor-prefixed picker line inside a panel. The panel clips with
 * the SAME vendor scorer the app budgeted with (sugar-panels
 * SugarPanels.php:2118-2121 `strWidth()` -> `Width::string`; the placement
 * test at :1342-1345 is in the same unit), so a Width-budgeted label cannot
 * overrun the clip; billing the ⏸/▶ reservation here buys nothing and costs
 * a needless one-cell early cut on names carrying those glyphs. The
 * reservation belongs only to lines that ride the FULL terminal width
 * (NowPlayingBar, PlayerScreen's status/up-next lines — the CU-054
 * register).
 *
 * These pins therefore convict a re-conversion: each site must cut exactly
 * where `Width::truncate` cuts — red if `DisplayCells::truncate` ever lands
 * back on a panel row, because the reservation would shorten the kept name.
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

    public function testFavoritesRowStaysOnTheVendorScorerThePanelClipUses(): void
    {
        $screen = $this->favorites(40); // budget: cols-30 = 10
        $item = MediaItem::fromArray(['id' => 'f1', 'name' => self::wideName(), 'type' => 'movie']);
        $row = $this->renderItem($screen, 'renderItem', $item);
        $name = explode('  ♥  ', $row)[0];

        // Width keeps 'ab' + 8 ⏸ = exactly the 10-column budget the panel clip
        // scores; DisplayCells would cut 1 glyph (2 cells) earlier.
        self::assertSame(
            Width::truncate(self::wideName(), 10),
            $name,
            'the panel row bills the vendor Width — the same scorer SugarPanels clips with; '
            . 'DisplayCells here over-trims a cell early (r1 major)',
        );
        self::assertGreaterThan(
            10,
            DisplayCells::string($name),
            "the kept name carrying ⏸ may exceed the cell budget — the reservation is not this row's law",
        );
    }

    public function testWatchHistoryRowStaysOnTheVendorScorer(): void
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

        self::assertSame(Width::truncate(self::wideName(), 10), $name, 'cols-30 billed in vendor columns, as the panel clips');
        self::assertNotSame('', $name);
    }

    public function testCollectionsRowStaysOnTheVendorScorer(): void
    {
        $screen = new CollectionsScreen(new ApiClient('https://srv', new FakeTransport()), 14, 24); // budget: cols-6 (interior minus the '▶ ' cursor)
        $item = MediaItem::fromArray(['id' => 'c1', 'name' => self::wideName(), 'type' => 'collection']);
        $row = $this->renderItem($screen, 'renderItem', $item);

        self::assertSame(Width::truncate(self::wideName(), 8), $row, 'cols-6 billed in vendor columns, as the panel clips');
        self::assertNotSame('', $row);
    }

    public function testPlaylistsRowStaysOnTheVendorScorer(): void
    {
        $screen = new PlaylistsScreen(new ApiClient('https://srv', new FakeTransport()), 14, 24); // budget: cols-6 (interior minus the '▶ ' cursor)
        $item = MediaItem::fromArray(['id' => 'p1', 'name' => self::wideName(), 'type' => 'playlist']);
        $row = $this->renderItem($screen, 'renderItem', $item);

        self::assertSame(Width::truncate(self::wideName(), 8), $row, 'cols-6 billed in vendor columns, as the panel clips');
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

            // '▶ ' is 4 BYTES (3 for U+25B6, 1 for the space): the r1 test cut
            // at $pos + 2, stranding a partial glyph that its threshold
            // assertions never noticed. These pins compare exact bytes, so the
            // cut skips the full cursor.
            return rtrim(str_replace('│', '', substr($line, $pos + 4)));
        }

        self::fail('the picker never rendered the library line');
    }

    public function testCollectionsPickerLineStaysOnTheVendorScorer(): void
    {
        $name = $this->pickerNameLine('collections', str_repeat("\u{23F8}", 60)); // 60 vendor cells, budget max(8, cols-6)=74

        // The picker panel clips at 74 VENDOR columns; 60 ⏸ fit inside, so the
        // name survives whole. DisplayCells would cut it to 37 glyphs — the
        // r1-major over-trim, convicted red here.
        self::assertSame(str_repeat("\u{23F8}", 60), $name, 'the picker name bills vendor columns, as the panel clips');
    }

    public function testPlaylistsPickerLineStaysOnTheVendorScorer(): void
    {
        $name = $this->pickerNameLine('playlists', str_repeat("\u{23F8}", 60));

        self::assertSame(str_repeat("\u{23F8}", 60), $name, 'the picker name bills vendor columns, as the panel clips');
    }

    public function testNarrowLabelsAreByteIdenticalUnderEitherScorer(): void
    {
        // With no reserved glyph in the name, DisplayCells == the vendor
        // scorer, so these sites cut identically either way: the revert must
        // not re-flow anything the conversion had not visibly changed.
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

        $collections = new CollectionsScreen( // budget: cols-6 = 8
            new ApiClient('https://srv', new FakeTransport()),
            14,
            24,
        );
        foreach ([$ascii, $cjk] as $name) {
            $item = MediaItem::fromArray(['id' => 'c1', 'name' => $name, 'type' => 'collection']);
            $row = $this->renderItem($collections, 'renderItem', $item);
            self::assertSame(Width::truncate($name, 8), $row, 'narrow names cut identically at the same budget');
        }

        $unnamed = MediaItem::fromArray(['id' => 'c1', 'name' => '', 'type' => 'collection']);
        $fallback = $this->renderItem($collections, 'renderItem', $unnamed);
        self::assertSame(
            Width::truncate(Lang::t('collections.unnamed'), 8),
            $fallback,
            'the unnamed fallback is billed the same way',
        );
    }
}
