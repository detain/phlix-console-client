<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Screen;

use Phlix\Console\Api\Dto\MediaItem;
use Phlix\Console\Api\Dto\RecentlyWatchedItem;
use Phlix\Console\Msg\CollectionsLoadedMsg;
use Phlix\Console\Msg\FavoritesLoadedMsg;
use Phlix\Console\Msg\PlaylistsLoadedMsg;
use Phlix\Console\Msg\RecommendationsLoadedMsg;
use Phlix\Console\Msg\WatchHistoryLoadedMsg;
use Phlix\Console\Screen\CollectionsScreen;
use Phlix\Console\Screen\FavoritesScreen;
use Phlix\Console\Screen\PlaylistsScreen;
use Phlix\Console\Screen\RecommendationsScreen;
use Phlix\Console\Screen\WatchHistoryScreen;
use Phlix\Console\Ui\Chrome;
use Phlix\Console\Ui\ListWindow;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use PHPUnit\Framework\TestCase;

/**
 * CU-047 [review console__uxdesign Major]: the five ▶-cursor lists rendered
 * EVERY item and let the content leaf clip the tail — once the selection
 * passed the viewport it walked into clipped rows: Down did nothing visible
 * and the rest of the list was unreachable. These tests drive each screen
 * through a 40-item page on a 24-row terminal (16 body rows) and demand the
 * cursor line ALWAYS carries the selected row — the list must window itself.
 */
final class ListCursorViewportTest extends TestCase
{
    private const ITEM_COUNT = 40;

    public function testFavoritesCursorNeverWalksIntoClippedRows(): void
    {
        $screen = new FavoritesScreen(new \Phlix\Console\Store\FavoritesStore($this->api()), 80, 24);
        [$screen] = $screen->update(new FavoritesLoadedMsg($this->mediaItems()));

        for ($i = 0; $i < self::ITEM_COUNT; $i++) {
            $view = $screen->withSelectedIndex($i)->view();
            $this->assertCursorCarries($view, $this->itemName($i), 'Favorites');
        }
    }

    public function testWatchHistoryCursorNeverWalksIntoClippedRows(): void
    {
        $screen = new WatchHistoryScreen($this->api(), 80, 24);
        [$screen] = $screen->update(new WatchHistoryLoadedMsg($this->historyItems()));

        for ($i = 0; $i < self::ITEM_COUNT; $i++) {
            $view = $screen->withSelectedIndex($i)->view();
            $this->assertCursorCarries($view, $this->itemName($i), 'Watch history');
        }
    }

    public function testCollectionsCursorNeverWalksIntoClippedRows(): void
    {
        $screen = new CollectionsScreen($this->api(), 80, 24);
        [$screen] = $screen->update(new CollectionsLoadedMsg($this->mediaItems()));

        for ($i = 0; $i < self::ITEM_COUNT; $i++) {
            $view = $screen->withSelectedIndex($i)->view();
            $this->assertCursorCarries($view, $this->itemName($i), 'Collections');
        }
    }

    public function testPlaylistsCursorNeverWalksIntoClippedRows(): void
    {
        $screen = new PlaylistsScreen($this->api(), 80, 24);
        [$screen] = $screen->update(new PlaylistsLoadedMsg($this->mediaItems()));

        for ($i = 0; $i < self::ITEM_COUNT; $i++) {
            $view = $screen->withSelectedIndex($i)->view();
            $this->assertCursorCarries($view, $this->itemName($i), 'Playlists');
        }
    }

    public function testRecommendationsCursorNeverWalksIntoClippedRows(): void
    {
        $screen = new RecommendationsScreen($this->api(), 80, 24);
        [$screen] = $screen->update(new RecommendationsLoadedMsg($this->recommendationRows()));

        for ($i = 0; $i < self::ITEM_COUNT; $i++) {
            $view = $screen->withSelectedIndex($i)->view();
            $this->assertCursorCarries($view, $this->itemName($i), 'Recommendations');
        }
    }

    /**
     * The delete-prompt branch spends 4 of the 16 body rows (blank, blank+
     * prompt, cancel hint) — the window must shrink with it, or the cursor
     * hides behind the panel bottom exactly when the user is navigating to
     * confirm.
     */
    public function testCollectionsCursorStaysVisibleBesideTheDeletePrompt(): void
    {
        $screen = new CollectionsScreen($this->api(), 80, 24);
        [$screen] = $screen->update(new CollectionsLoadedMsg($this->mediaItems()));
        [$screen] = $screen->withSelectedIndex(30)->update(new KeyMsg(KeyType::Char, 'd'));

        $view = $screen->view();
        $this->assertStringContainsString('⚠', $view, 'the prompt branch renders');
        for ($i = 0; $i < self::ITEM_COUNT; $i++) {
            $this->assertCursorCarries($screen->withSelectedIndex($i)->view(), $this->itemName($i), 'Collections delete prompt');
        }
    }

    public function testPlaylistsCursorStaysVisibleBesideTheDeletePrompt(): void
    {
        $screen = new PlaylistsScreen($this->api(), 80, 24);
        [$screen] = $screen->update(new PlaylistsLoadedMsg($this->mediaItems()));
        [$screen] = $screen->withSelectedIndex(30)->update(new KeyMsg(KeyType::Char, 'd'));

        $view = $screen->view();
        $this->assertStringContainsString('⚠', $view, 'the prompt branch renders');
        for ($i = 0; $i < self::ITEM_COUNT; $i++) {
            $this->assertCursorCarries($screen->withSelectedIndex($i)->view(), $this->itemName($i), 'Playlists delete prompt');
        }
    }

    /**
     * [S-screens-42, phlix-console-screens-068] offset() parity. The audit
     * found ZERO hand-listed centering math left on the five screens — every
     * window goes through the trait (FavoritesScreen.php:186,
     * WatchHistoryScreen.php:188, CollectionsScreen.php:289 + :303,
     * PlaylistsScreen.php:297 + :311, RecommendationsScreen.php:222) — so the
     * residual drift risk is the trait path diverging from the shared helper.
     * Cursor visibility alone does NOT pin the centring law: a top-aligned
     * window also keeps ▶ on screen. Walk every selection of every branch and
     * demand the rendered window is EXACTLY the one ListWindow::offset
     * prescribes for the screen's declared body budget (Chrome::bodyHeight(24)
     * = 16 lines: the "\n\n" lead costs 2, the delete-prompt branch costs 4,
     * recommendation cards spend 2 lines per item). A re-forked formula, a
     * drifted budget, or an off-by-one slice reddens here.
     */
    public function testRenderedWindowsMatchTheSharedOffsetLaw(): void
    {
        $body = Chrome::bodyHeight(24);
        self::assertSame(16, $body, 'layout premise: a 24-row terminal exposes 16 body rows');

        $favorites = new FavoritesScreen(new \Phlix\Console\Store\FavoritesStore($this->api()), 80, 24);
        [$favorites] = $favorites->update(new FavoritesLoadedMsg($this->mediaItems()));

        $history = new WatchHistoryScreen($this->api(), 80, 24);
        [$history] = $history->update(new WatchHistoryLoadedMsg($this->historyItems()));

        $collections = new CollectionsScreen($this->api(), 80, 24);
        [$collections] = $collections->update(new CollectionsLoadedMsg($this->mediaItems()));

        $playlists = new PlaylistsScreen($this->api(), 80, 24);
        [$playlists] = $playlists->update(new PlaylistsLoadedMsg($this->mediaItems()));

        $recommendations = new RecommendationsScreen($this->api(), 80, 24);
        [$recommendations] = $recommendations->update(new RecommendationsLoadedMsg($this->recommendationRows()));

        [$collectionsPrompt] = $collections->withSelectedIndex(30)->update(new KeyMsg(KeyType::Char, 'd'));
        [$playlistsPrompt] = $playlists->withSelectedIndex(30)->update(new KeyMsg(KeyType::Char, 'd'));
        self::assertStringContainsString('⚠', $collectionsPrompt->view(), 'the Collections delete branch is armed');
        self::assertStringContainsString('⚠', $playlistsPrompt->view(), 'the Playlists delete branch is armed');

        $this->assertWindowAcrossSelections($favorites, intdiv($body - 2, 1), 'Favorites');
        $this->assertWindowAcrossSelections($history, intdiv($body - 2, 1), 'Watch history');
        $this->assertWindowAcrossSelections($collections, intdiv($body - 2, 1), 'Collections');
        $this->assertWindowAcrossSelections($playlists, intdiv($body - 2, 1), 'Playlists');
        $this->assertWindowAcrossSelections($recommendations, intdiv($body - 2, 2), 'Recommendations');
        $this->assertWindowAcrossSelections($collectionsPrompt, intdiv($body - 4, 1), 'Collections delete prompt');
        $this->assertWindowAcrossSelections($playlistsPrompt, intdiv($body - 4, 1), 'Playlists delete prompt');
    }

    /**
     * Sweep every selection and demand the rendered item order equals the
     * window ListWindow::offset prescribes for the given viewport.
     *
     * @param FavoritesScreen|WatchHistoryScreen|CollectionsScreen|PlaylistsScreen|RecommendationsScreen $screen
     */
    private function assertWindowAcrossSelections(
        FavoritesScreen|WatchHistoryScreen|CollectionsScreen|PlaylistsScreen|RecommendationsScreen $screen,
        int $viewport,
        string $label,
    ): void {
        $all = range(0, self::ITEM_COUNT - 1);

        for ($selected = 0; $selected < self::ITEM_COUNT; $selected++) {
            $expected = array_slice($all, ListWindow::offset(self::ITEM_COUNT, $selected, $viewport), $viewport);

            self::assertSame(
                $expected,
                $this->renderedItemOrder($screen->withSelectedIndex($selected)->view()),
                "{$label}: selection {$selected} rendered a window the shared offset law does not prescribe"
            );
        }
    }

    /**
     * Index of every item whose rendered line appears in the view, in render
     * order. Item names are zero-padded, so no needle matches another row.
     * The delete prompt quotes the pending item's name ("DELETE collection
     * 'Item 31'?") without a cursor prefix — it is not a list row, so its
     * ⚠ line is skipped; the Esc hint carries no name.
     *
     * @return list<int>
     */
    private function renderedItemOrder(string $view): array
    {
        $order = [];
        foreach (explode("\n", $view) as $line) {
            if (str_contains($line, '⚠')) {
                continue;
            }
            for ($i = 0; $i < self::ITEM_COUNT; $i++) {
                if (str_contains($line, $this->itemName($i))) {
                    $order[] = $i;
                    break;
                }
            }
        }

        return $order;
    }

    // ---- builders -------------------------------------------------------

    private function api(): \Phlix\Console\Api\ApiClient
    {
        return new \Phlix\Console\Api\ApiClient('https://srv', new \Phlix\Console\Tests\Api\FakeTransport());
    }

    /** Zero-padded two-digit names: no needle is a substring of another. */
    private function itemName(int $i): string
    {
        return sprintf('Item %02d', $i + 1);
    }

    /** @return list<MediaItem> */
    private function mediaItems(): array
    {
        $items = [];
        for ($i = 0; $i < self::ITEM_COUNT; $i++) {
            $items[] = MediaItem::fromArray(['id' => 'm' . $i, 'name' => $this->itemName($i), 'type' => 'movie']);
        }

        return $items;
    }

    /** @return list<RecentlyWatchedItem> */
    private function historyItems(): array
    {
        $items = [];
        for ($i = 0; $i < self::ITEM_COUNT; $i++) {
            $items[] = new RecentlyWatchedItem(
                id: 'w' . $i,
                mediaItemId: 'm' . $i,
                name: $this->itemName($i),
                type: 'movie',
                positionTicks: 0,
                durationTicks: 1,
                playbackStatus: 'watching',
                progressPercent: 0.0,
                updatedAt: '2026-01-01T00:00:00+00:00',
            );
        }

        return $items;
    }

    /** @return list<array<string, mixed>> */
    private function recommendationRows(): array
    {
        $rows = [];
        for ($i = 0; $i < self::ITEM_COUNT; $i++) {
            $rows[] = ['id' => 'r' . $i, 'title' => $this->itemName($i), 'year' => 2026, 'score' => 0.5];
        }

        return $rows;
    }

    /**
     * The wiring law: every screen the review named windows through the
     * shared trait/helper — a peel of any single site (or a hand-rolled
     * window formula) reddens here. Table's own scrollY must delegate too,
     * or the two window families drift.
     *
     * [S-screens-032] the trait call now carries the screen's row renderer:
     * the seam owns the window AND the cursor prefix, so a screen that
     * re-derives either one is off the law.
     */
    public function testEveryNamedListScreenWindowsThroughTheSharedHelper(): void
    {
        $root = dirname(__DIR__, 2) . '/src/';

        foreach (['FavoritesScreen', 'WatchHistoryScreen', 'CollectionsScreen', 'PlaylistsScreen', 'RecommendationsScreen'] as $screen) {
            $source = (string) file_get_contents($root . 'Screen/' . $screen . '.php');
            self::assertStringContainsString('use WindowedList;', $source, "{$screen} dropped the windowing trait");
            self::assertStringContainsString('$this->listWindow($this->items', $source, "{$screen} lost its window call");
            self::assertStringNotContainsString(
                '[$visible, $offset] = $this->listWindow(',
                $source,
                "{$screen} unpacks a window tuple again — the seam paints the rows now",
            );
        }

        $seam = (string) file_get_contents($root . 'Screen/WindowedList.php');
        self::assertStringContainsString('CursorList::paint(', $seam, 'the trait no longer routes through the cursor-list seam');

        // [step S-screens-022] the rail's window moved onto the metadata seam.
        $detail = (string) file_get_contents($root . 'Screen/Detail/DetailMetadata.php');
        self::assertStringContainsString('ListWindow::offset(', $detail, 'the More-Like-This section lost its window');

        $table = (string) file_get_contents($root . 'Ui/Table.php');
        self::assertStringContainsString('ListWindow::offset($count, $selected, $viewport)', $table, 'Table re-forked the window math');
    }

    private function assertCursorCarries(string $view, string $needle, string $screenLabel): void
    {
        $visible = false;
        foreach (explode("\n", $view) as $line) {
            if (str_contains($line, '▶') && str_contains($line, $needle)) {
                $visible = true;
                break;
            }
        }

        self::assertTrue(
            $visible,
            "{$screenLabel}: no rendered line carries the ▶ cursor and '{$needle}' — the selection walked into clipped rows"
        );
    }
}
