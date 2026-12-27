<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Screen;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\Dto\MediaItem;
use Phlix\Console\Api\Dto\SubtitleSearchCandidate;
use Phlix\Console\Media\PosterLoader;
use Phlix\Console\Msg\DetailLoadedMsg;
use Phlix\Console\Msg\PlaylistAddChoicesLoadedMsg;
use Phlix\Console\Msg\PlaylistChoicesLoadedMsg;
use Phlix\Console\Msg\PlaylistDetailLoadedMsg;
use Phlix\Console\Msg\SubtitleSearchLoadedMsg;
use Phlix\Console\Screen\DetailScreen;
use Phlix\Console\Screen\PlaylistDetailScreen;
use Phlix\Console\Store\FavoritesStore;
use Phlix\Console\Store\MediaStore;
use Phlix\Console\Tests\Api\FakeTransport;
use Phlix\Console\Tests\Support\PromiseHarness;
use Phlix\Console\Ui\Chrome;
use Phlix\Console\Ui\ListWindow;
use PHPUnit\Framework\TestCase;
use SugarCraft\Core\AsyncCmd;
use SugarCraft\Core\BatchMsg;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Width;
use SugarCraft\Image\Mosaic;

/**
 * [S-screens-024 / phlix-console-client__screens-026] the three candidate
 * pickers — DetailScreen's subtitle ('u') and add-to-playlist ('a') pickers
 * and PlaylistDetailScreen's add picker — budget their rows to the panel
 * MINUS the composed prefixes, and window the candidate run around the
 * cursor instead of rendering every row and letting the leaf clip the tail.
 *
 * Two laws, both taken from the list screens and never applied to the
 * pickers before this step:
 *
 * 1. Budget (S-screens-006 law). Each picker row composes a "  " body
 *    indent AND a 2-cell '▶ '/'  ' cursor OUTSIDE the label cut, against
 *    the cols-4 Chrome content interior — so the label gets cols-8. The old
 *    cols-4/cols-6 budgets composed cols-2/cols-0 overflow into the bordered
 *    leaf, which word-wrapped exactly the row the user is navigating.
 *    Probed at cols=60: the cursor row must ride ONE physical line and no
 *    frame line may exceed 60 cells (border-integrity golden, the same
 *    assertion shape CursorRowBudgetTest pins for the bare lists).
 *
 * 2. Windowing (ListWindow idiom, CU-047). A candidate list longer than the
 *    panel must show only the visible rows, centred on the selection, so the
 *    cursor never walks into clipped rows. The viewport is the body height
 *    less the picker's own lead (blank lead + title + blank = 4 rows).
 */
final class PickerFrameBudgetTest extends TestCase
{
    use PromiseHarness;

    /** Candidates per long-list probe: comfortably past the 12-row panel viewport at rows=24. */
    private const LIST_COUNT = 40;

    // ---- 1. budget: cols-8 label, border integrity at cols=60 ------------

    public function testSubtitlePickerCursorRowSurvivesTheFrameUnwrapped(): void
    {
        $picker = $this->subtitlePicker([
            new SubtitleSearchCandidate('opensubtitles', 'd1', 'en', $this->longName(), 'srt', null, false),
        ]);

        $this->assertCursorRowCarriesItsName(60, $picker->view(), Width::truncate($this->longName(), 52));
    }

    public function testPlaylistPickerCursorRowSurvivesTheFrameUnwrapped(): void
    {
        $detail = $this->loadedDetail();
        [$picker] = $detail->update(new PlaylistChoicesLoadedMsg([
            ['id' => 'p1', 'name' => $this->longName()],
        ]));

        $this->assertCursorRowCarriesItsName(60, $picker->view(), Width::truncate($this->longName(), 52));
    }

    public function testAddPickerCursorRowSurvivesTheFrameUnwrapped(): void
    {
        $membership = $this->loadedMembership();
        [$picker] = $membership->update(new PlaylistAddChoicesLoadedMsg([
            MediaItem::fromArray(['id' => 'm9', 'name' => $this->longName(), 'type' => 'movie']),
        ]));

        $this->assertCursorRowCarriesItsName(60, $picker->view(), Width::truncate($this->longName(), 52));
    }

    // ---- 2. windowing: only visible rows, cursor-following scroll ---------

    public function testSubtitlePickerWindowsAroundTheCursor(): void
    {
        $picker = $this->subtitlePicker($this->candidateRows());
        $seen = [];

        for ($selected = 0; $selected < self::LIST_COUNT; $selected++) {
            $this->assertWindowAtSelection($picker, $selected, $seen);
            [$picker] = $picker->update(new KeyMsg(KeyType::Down));
        }

        // The sweep walked the whole list: every candidate rode a window at
        // some point, so the run scrolled rather than clipping the tail.
        self::assertCount(self::LIST_COUNT, $seen, 'the cursor never reached every candidate');
    }

    public function testPlaylistPickerWindowsAroundTheCursor(): void
    {
        $detail = $this->loadedDetail();
        [$picker] = $detail->update(new PlaylistChoicesLoadedMsg($this->playlistRows()));
        $seen = [];

        for ($selected = 0; $selected < self::LIST_COUNT; $selected++) {
            $this->assertWindowAtSelection($picker, $selected, $seen);
            [$picker] = $picker->update(new KeyMsg(KeyType::Down));
        }

        self::assertCount(self::LIST_COUNT, $seen, 'the cursor never reached every candidate');
    }

    public function testAddPickerWindowsAroundTheCursor(): void
    {
        $membership = $this->loadedMembership();
        [$picker] = $membership->update(new PlaylistAddChoicesLoadedMsg($this->mediaRows()));
        $seen = [];

        for ($selected = 0; $selected < self::LIST_COUNT; $selected++) {
            $this->assertWindowAtSelection($picker, $selected, $seen);
            [$picker] = $picker->update(new KeyMsg(KeyType::Down));
        }

        self::assertCount(self::LIST_COUNT, $seen, 'the cursor never reached every candidate');
    }

    // ---- wiring law: the pickers go through the shared helper --------------

    /**
     * The single-source law ListCursorViewportTest enforces for the bare
     * lists: a picker that re-forks its own centering math drifts silently.
     * [step S-screens-022] The three windowed runs (similar rail + two
     * pickers) moved onto the DetailScreen seams — the rail to
     * Detail/DetailMetadata.php, the pickers to Detail/DetailPickers.php —
     * so the count is taken across the three files the frame composes.
     * PlaylistDetailScreen windows its members list and its add picker.
     */
    public function testPickersWindowThroughTheSharedHelper(): void
    {
        $root = dirname(__DIR__, 2) . '/src/Screen/';

        $detail = (string) file_get_contents($root . 'DetailScreen.php')
            . (string) file_get_contents($root . 'Detail/DetailMetadata.php')
            . (string) file_get_contents($root . 'Detail/DetailPickers.php');
        self::assertSame(
            3,
            substr_count($detail, 'ListWindow::offset('),
            'the detail seams must window the similar rail AND both picker frames through ListWindow',
        );

        $playlistDetail = (string) file_get_contents($root . 'PlaylistDetailScreen.php');
        self::assertStringContainsString('use WindowedList;', $playlistDetail, 'the members list dropped the windowing trait');
        self::assertSame(
            1,
            substr_count($playlistDetail, 'ListWindow::offset('),
            'the add picker must window through the shared helper (the members list rides the trait)',
        );
    }

    // ---- shared assertions -------------------------------------------------

    /**
     * The composed cursor row: one physical line carrying BOTH the ▶ and the
     * full kept label, and no frame line wider than the terminal — the same
     * border-integrity shape CursorRowBudgetTest pins.
     */
    private function assertCursorRowCarriesItsName(int $cols, string $view, string $keptName): void
    {
        $lines = explode("\n", Ansi::strip($view));

        $cursorLine = null;
        foreach ($lines as $line) {
            if (str_contains($line, '▶')) {
                $cursorLine = $line;
                break;
            }
        }
        self::assertNotNull($cursorLine, "no frame line carries the ▶ cursor on a {$cols}-cell terminal");
        self::assertStringContainsString(
            '▶ ' . $keptName,
            $cursorLine,
            'the cursor and the kept label must ride ONE physical row — a wrapped leaf strands the ▶ alone',
        );

        foreach ($lines as $index => $line) {
            self::assertLessThanOrEqual(
                $cols,
                Width::string($line),
                "frame line {$index} is " . Width::string($line) . " cells on a {$cols}-cell terminal: '{$line}'"
            );
        }
    }

    /**
     * At $selected the rendered window must be EXACTLY the slice
     * ListWindow::offset prescribes, and the ▶ line must carry the selected
     * row's name.
     *
     * @param array<int, true> $seen indices that have appeared in a window
     */
    private function assertWindowAtSelection(DetailScreen|PlaylistDetailScreen $picker, int $selected, array &$seen): void
    {
        $view = Ansi::strip($picker->view());

        $offset = ListWindow::offset(self::LIST_COUNT, $selected, self::viewport());
        $expected = [];
        for ($i = $offset; $i < min($offset + self::viewport(), self::LIST_COUNT); $i++) {
            $expected[] = $i;
        }

        $rendered = $this->renderedItemOrder($view);
        self::assertSame(
            $expected,
            $rendered,
            'selection ' . $selected . ' rendered a window the shared offset law does not prescribe'
        );

        $cursorLine = null;
        foreach (explode("\n", $view) as $line) {
            if (str_contains($line, '▶')) {
                $cursorLine = $line;
                break;
            }
        }
        self::assertNotNull($cursorLine, 'selection ' . $selected . ': the cursor walked into clipped rows');
        self::assertStringContainsString($this->itemName($selected), (string) $cursorLine, 'selection ' . $selected . ': the ▶ line does not carry the selected row');

        foreach ($rendered as $index) {
            $seen[$index] = true;
        }
    }

    /**
     * Index of every candidate whose line appears in the view, in render
     * order. Names are zero-padded, so no needle matches another row.
     *
     * @return list<int>
     */
    private function renderedItemOrder(string $view): array
    {
        $order = [];
        foreach (explode("\n", $view) as $line) {
            for ($i = 0; $i < self::LIST_COUNT; $i++) {
                if (str_contains($line, $this->itemName($i))) {
                    $order[] = $i;
                    break;
                }
            }
        }

        return $order;
    }

    /** Body rows a picker may draw its candidate run into at rows=24. */
    private static function viewport(): int
    {
        return max(1, Chrome::bodyHeight(24) - 4);
    }

    /** Zero-padded two-digit names: no needle is a substring of another. */
    private function itemName(int $i): string
    {
        return sprintf('Cand %02d', $i + 1);
    }

    /** 90-cell alphabet repeated: over the cols-8 budget at cols=60, ASCII so both scorers agree. */
    private function longName(): string
    {
        return str_repeat('abcdefghijklmnopqrstuvwxyz', 4); // 104 cells
    }

    /** @return list<SubtitleSearchCandidate> */
    private function candidateRows(): array
    {
        $rows = [];
        for ($i = 0; $i < self::LIST_COUNT; $i++) {
            $rows[] = new SubtitleSearchCandidate('opensubtitles', 'd' . $i, 'en', $this->itemName($i), 'srt', null, false);
        }

        return $rows;
    }

    /** @return list<array{id: string, name: string}> */
    private function playlistRows(): array
    {
        $rows = [];
        for ($i = 0; $i < self::LIST_COUNT; $i++) {
            $rows[] = ['id' => 'p' . $i, 'name' => $this->itemName($i)];
        }

        return $rows;
    }

    /** @return list<MediaItem> */
    private function mediaRows(): array
    {
        $rows = [];
        for ($i = 0; $i < self::LIST_COUNT; $i++) {
            $rows[] = MediaItem::fromArray(['id' => 'm' . $i, 'name' => $this->itemName($i), 'type' => 'movie']);
        }

        return $rows;
    }

    // ---- harness (mirrors DetailScreenSubtitlePickerTest) -------------------

    /** @param list<SubtitleSearchCandidate> $candidates */
    private function subtitlePicker(array $candidates): DetailScreen
    {
        $detail = $this->loadedDetail();
        [$picker] = $detail->update(new SubtitleSearchLoadedMsg('m1', $candidates));

        return $picker;
    }

    private function loadedDetail(): DetailScreen
    {
        $transport = (new FakeTransport())->json(200, ['item' => [
            'id' => 'm1',
            'name' => 'The Matrix',
            'type' => 'movie',
            'year' => 1999,
            'overview' => 'A hacker discovers the shocking truth about his reality.',
            'stream_url' => 'https://srv/media/m1/stream?sig=x',
        ]]);
        $api = new ApiClient('https://srv', $transport);
        $screen = new DetailScreen(
            'm1',
            'The Matrix',
            new MediaStore($api),
            new FavoritesStore($api),
            new PosterLoader(Mosaic::halfBlock()),
            $api->baseUrl(),
            cols: 60,
            rows: 24,
        );

        $msg = $this->runBatch($screen->init())[0];
        self::assertInstanceOf(DetailLoadedMsg::class, $msg);

        return $screen->update($msg)[0];
    }

    private function loadedMembership(): PlaylistDetailScreen
    {
        $transport = (new FakeTransport())->json(200, ['items' => []]);
        $screen = new PlaylistDetailScreen(new ApiClient('https://srv', $transport), 'p1', 'Road Trip', 60, 24);
        [$loaded] = $screen->update(new PlaylistDetailLoadedMsg([]));
        self::assertFalse($loaded->isLoading());

        return $loaded;
    }

    /** @return list<Msg> */
    private function runBatch(?\Closure $cmd): array
    {
        if ($cmd === null) {
            return [];
        }

        $result = $cmd();

        if ($result instanceof BatchMsg) {
            $msgs = [];
            foreach ($result->cmds as $child) {
                $msg = $this->runCmd($child);
                if ($msg !== null) {
                    $msgs[] = $msg;
                }
            }

            return $msgs;
        }

        if ($result instanceof AsyncCmd) {
            $msg = $this->hAwait($result->promise);
            if ($msg instanceof \Throwable) {
                throw $msg;
            }

            return $msg instanceof Msg ? [$msg] : [];
        }

        return $result instanceof Msg ? [$result] : [];
    }

    private function runCmd(\Closure $cmd): ?Msg
    {
        $result = $cmd();
        if ($result instanceof BatchMsg) {
            foreach ($result->cmds as $child) {
                $msg = $this->runCmd($child);
                if ($msg !== null) {
                    return $msg;
                }
            }

            return null;
        }
        if ($result instanceof AsyncCmd) {
            $msg = $this->hAwait($result->promise);
            if ($msg instanceof \Throwable) {
                throw $msg;
            }

            return $msg;
        }

        return $result instanceof Msg ? $result : null;
    }
}
