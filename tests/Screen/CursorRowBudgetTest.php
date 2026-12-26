<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Screen;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\Dto\MediaItem;
use Phlix\Console\Msg\CollectionsLoadedMsg;
use Phlix\Console\Msg\PlaylistDetailLoadedMsg;
use Phlix\Console\Msg\PlaylistsLoadedMsg;
use Phlix\Console\Msg\RecommendationsLoadedMsg;
use Phlix\Console\Screen\CollectionsScreen;
use Phlix\Console\Screen\PlaylistDetailScreen;
use Phlix\Console\Screen\PlaylistsScreen;
use Phlix\Console\Screen\RecommendationsScreen;
use Phlix\Console\Tests\Api\FakeTransport;
use Phlix\Console\Ui\Truncate;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Width;

/**
 * [console-screens-006 / S-screens-006] the four ▶-cursor list screens cut the
 * row's title to the panel interior MINUS the cursor prefix, so the composed
 * row never overruns the cols-4 content leaf.
 *
 * The Chrome content panel interior is cols-4 cells (the same arithmetic the
 * LoginScreen.php:55-66 input-width docblock bills its '> ' prompt against).
 * These lists compose '▶ '/'  ' OUTSIDE the title cut, so a cols-4 budgeted
 * title writes cols-2 cells into a cols-4 interior: the bordered leaf
 * word-wraps the overflow, the cursor and the name land on TWO physical rows,
 * and the row the selection sits on loses its tail — exactly the row the user
 * is navigating. Probed at cols=60 pre-cure: line '▶' alone, line 'ccc…' below.
 *
 * The budget is therefore cols-6 for a bare '▶ ' prefix, and cols-8 for the
 * recommendation card, which leads its own '★ ' beside the cursor. The cut
 * stays on the vendor {@see Width} — panel rows clip with the same scorer
 * (LabelBudgetWideGlyphTest / S-screens-058 law); the DisplayCells reservation
 * is full-terminal-width lines only, so the finding's alternate "slice by
 * DisplayCells after composition" arm is the forbidden one here and the
 * "budget the title at cols-6" arm is the one taken.
 */
final class CursorRowBudgetTest extends TestCase
{
    /** 90 cells: over the interior at every probed width, ASCII so both scorers agree. */
    private const LONG_NAME = 'abcdefghijklmnopqrstuvwxyz';

    private function api(): ApiClient
    {
        return new ApiClient('https://srv', new FakeTransport());
    }

    private function longName(): string
    {
        return str_repeat(self::LONG_NAME, 4); // 104 cells
    }

    private function renderItem(object $screen, MediaItem $item): string
    {
        return (string) (new ReflectionMethod($screen, 'renderItem'))->invoke($screen, $item);
    }

    // ---- Collections ------------------------------------------------------

    public function testCollectionsTitleIsBudgetedForTheCursorPrefix(): void
    {
        $screen = new CollectionsScreen($this->api(), 60, 24);
        $item = MediaItem::fromArray(['id' => 'c1', 'name' => $this->longName(), 'type' => 'collection']);

        self::assertSame(
            Width::truncate($this->longName(), 54),
            $this->renderItem($screen, $item),
            'the title pays cols-6: the interior is cols-4 and the row composes a 2-cell cursor outside this cut',
        );
    }

    public function testCollectionsCursorRowSurvivesTheFrameUnwrapped(): void
    {
        $screen = new CollectionsScreen($this->api(), 60, 24);
        [$screen] = $screen->update(new CollectionsLoadedMsg([
            MediaItem::fromArray(['id' => 'c1', 'name' => $this->longName(), 'type' => 'collection']),
            MediaItem::fromArray(['id' => 'c2', 'name' => 'Tail', 'type' => 'collection']),
        ]));

        $this->assertCursorRowCarriesItsName(60, $screen->view(), Width::truncate($this->longName(), 54));
    }

    // ---- Playlists ----------------------------------------------------------

    public function testPlaylistsTitleIsBudgetedForTheCursorPrefix(): void
    {
        $screen = new PlaylistsScreen($this->api(), 60, 24);
        $item = MediaItem::fromArray(['id' => 'p1', 'name' => $this->longName(), 'type' => 'playlist']);

        self::assertSame(
            Width::truncate($this->longName(), 54),
            $this->renderItem($screen, $item),
            'the title pays cols-6: the interior is cols-4 and the row composes a 2-cell cursor outside this cut',
        );
    }

    public function testPlaylistsCursorRowSurvivesTheFrameUnwrapped(): void
    {
        $screen = new PlaylistsScreen($this->api(), 60, 24);
        [$screen] = $screen->update(new PlaylistsLoadedMsg([
            MediaItem::fromArray(['id' => 'p1', 'name' => $this->longName(), 'type' => 'playlist']),
            MediaItem::fromArray(['id' => 'p2', 'name' => 'Tail', 'type' => 'playlist']),
        ]));

        $this->assertCursorRowCarriesItsName(60, $screen->view(), Width::truncate($this->longName(), 54));
    }

    // ---- Playlist detail ----------------------------------------------------

    public function testPlaylistDetailTitleIsBudgetedForTheCursorPrefix(): void
    {
        $screen = new PlaylistDetailScreen($this->api(), 'pl1', 'Road Trip', 60, 24);
        $item = MediaItem::fromArray(['id' => 'm1', 'name' => $this->longName(), 'type' => 'movie']);

        self::assertSame(
            Width::truncate($this->longName(), 54),
            $this->renderItem($screen, $item),
            'the title pays cols-6: the interior is cols-4 and the row composes a 2-cell cursor outside this cut',
        );
    }

    public function testPlaylistDetailCursorRowSurvivesTheFrameUnwrapped(): void
    {
        $screen = new PlaylistDetailScreen($this->api(), 'pl1', 'Road Trip', 60, 24);
        [$screen] = $screen->update(new PlaylistDetailLoadedMsg([
            MediaItem::fromArray(['id' => 'm1', 'name' => $this->longName(), 'type' => 'movie']),
            MediaItem::fromArray(['id' => 'm2', 'name' => 'Tail', 'type' => 'movie']),
        ]));

        $this->assertCursorRowCarriesItsName(60, $screen->view(), Width::truncate($this->longName(), 54));
    }

    // ---- Recommendations ----------------------------------------------------

    /**
     * The card row pays for TWO prefixes: the list's '▶ ' and the card's own
     * '★ ', so its title budget is cols-8 (under the min(50) cap at wide
     * terminals). cols=40 is where the old cols-4 budget actually wrapped:
     * '▶ ★ ' + 36 title cells = 40 composed into a 36-cell interior.
     */
    public function testRecommendationCursorRowSurvivesTheFrameUnwrapped(): void
    {
        foreach ([60, 40] as $cols) {
            $screen = new RecommendationsScreen($this->api(), $cols, 24);
            $title = $this->longName();
            [$screen] = $screen->update(new RecommendationsLoadedMsg([
                ['id' => 'r1', 'title' => $title, 'year' => 2024, 'score' => 0.95],
                ['id' => 'r2', 'title' => 'Tail', 'year' => 2023, 'score' => 0.5],
            ]));

            $kept = Truncate::withEllipsis($title, min(50, $cols - 8));
            $cursorLine = $this->cursorLine($cols, $screen->view());

            self::assertStringContainsString(
                '▶ ★ ' . $kept,
                $cursorLine,
                "cols={$cols}: the cursor and the kept title must ride ONE physical row",
            );
        }
    }

    // ---- shared frame law ---------------------------------------------------

    /**
     * The composed cursor row: one physical line carrying BOTH the ▶ and the
     * full kept name (pre-cure the leaf wrapped and the ▶ sat alone), and no
     * frame line wider than the terminal.
     */
    private function assertCursorRowCarriesItsName(int $cols, string $view, string $keptName): void
    {
        $lines = explode("\n", Ansi::strip($view));

        $cursorLine = $this->cursorLine($cols, $view);
        self::assertStringContainsString(
            '▶ ' . $keptName,
            $cursorLine,
            'the cursor and the kept name must ride ONE physical row — a wrapped leaf strands the ▶ alone',
        );

        foreach ($lines as $index => $line) {
            self::assertLessThanOrEqual(
                $cols,
                Width::string($line),
                "frame line {$index} is " . Width::string($line) . " cells on a {$cols}-cell terminal: '{$line}'"
            );
        }
    }

    private function cursorLine(int $cols, string $view): string
    {
        foreach (explode("\n", Ansi::strip($view)) as $line) {
            if (str_contains($line, '▶')) {
                return $line;
            }
        }

        self::fail("no frame line carries the ▶ cursor on a {$cols}-cell terminal");
    }
}
