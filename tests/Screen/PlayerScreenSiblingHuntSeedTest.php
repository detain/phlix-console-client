<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Screen;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\Dto\MediaItem;
use Phlix\Console\Media\SiblingsHuntSeed;
use Phlix\Console\Msg\PlayNextMsg;
use Phlix\Console\Msg\SiblingsLoadedMsg;
use Phlix\Console\Screen\PlayerScreen;
use Phlix\Console\Tests\Api\FakeTransport;
use Phlix\Console\Tests\Support\FakeDecoder;
use PHPUnit\Framework\TestCase;
use SugarCraft\Core\AsyncCmd;
use SugarCraft\Core\BatchMsg;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Video\Decode\RgbFrame;
use SugarCraft\Video\Player;
use Phlix\Console\Tests\Support\PromiseHarness;

/**
 * [S-playback-022, finding console-playback-028] The up-next sibling hunt
 * seeds from the leaving player's season-paging position instead of walking
 * from offset 0 on every advance.
 *
 * A 1,000-episode season is the acceptance shape: the walk to episode 501
 * costs 6 page requests (five misses + the resolving page), so an advance
 * that re-walks from zero pays the whole climb again per episode. The seeded
 * hunt opens on the page the neighbour's slot falls on and verifies the
 * episode id there — at most two page requests (the seeded page plus one
 * probe for whichever neighbour slot that page cannot see) — and a seed that
 * does not hold drops back to the full walk from zero.
 *
 * The request-count pins below were MEASURED red first: with the pre-step
 * shape (walk from zero) the ep501 hunt costs 6 season pages and the ep600
 * hunt 7; every seeded pin here is 2.
 */
final class PlayerScreenSiblingHuntSeedTest extends TestCase
{
    use PromiseHarness;

    private const STREAM = 'https://srv/media/x/stream?exp=1&sig=abc';

    private const SEASON_SIZE = 1000;

    // ---- the seed maths -------------------------------------------------

    public function testTheSeedOpensOnThePageTheNeighbourSlotFallsOn(): void
    {
        // ep501 resolved on page 500 at index 1; its successor (ep502) is on
        // the same page, so the forward seed is page 500.
        $forward = SiblingsHuntSeed::fromWindow('s0', 500, 1, 1);
        self::assertSame(500, $forward->startOffset, 'a mid-page successor seeds the same page');
        self::assertSame('s0', $forward->parentId);

        // The predecessor of an episode that OPENS a page (index 0) sits on
        // the page before — the seed must step back, not clamp to the page.
        $back = SiblingsHuntSeed::fromWindow('s0', 500, 0, -1);
        self::assertSame(400, $back->startOffset, 'a page-opening predecessor seeds the previous page');

        // A page-ending episode (index 99) advances onto the NEXT page.
        $edge = SiblingsHuntSeed::fromWindow('s0', 500, 99, 1);
        self::assertSame(600, $edge->startOffset, 'a page-ending successor seeds the next page');

        // Never below zero.
        $start = SiblingsHuntSeed::fromWindow('s0', 0, 0, -1);
        self::assertSame(0, $start->startOffset, 'a season-start step back clamps to page 0');
    }

    public function testTheSeedIsSameSeasonOnly(): void
    {
        $seed = SiblingsHuntSeed::fromWindow('s0', 500, 1, 1);
        self::assertTrue($seed->sameSeason('s0'), 'the seed holds for its own season');
        self::assertFalse($seed->sameSeason('other-season'), 'a seed from another season never applies');
    }

    // ---- the hunt honours the seed --------------------------------------

    public function testASeededHuntOpensOnTheSeedPageNotAtZero(): void
    {
        // The leaving ep501 (page 500, index 0) seeds ep502's hunt with the
        // page its slot falls on — page 500 — and ep502 resolves there with
        // both neighbours visible on the page: one season request, no probe.
        $transport = $this->openTransport('ep502');
        $this->queuePage($transport, $this->seasonRows(), 500);
        $screen = $this->episodeScreen('ep502', $transport, SiblingsHuntSeed::fromWindow('s0', 500, 0, 1));

        $msgs = $this->runBatch($screen->init());
        $window = $this->siblingWindow($msgs);

        self::assertSame('ep502', $window->mediaId, 'the seeded hunt resolves its own episode');
        self::assertSame(500, $window->pageOffset, 'the window states the page it resolved on');
        self::assertSame(1, $window->pageIndex);
        self::assertSame(1, $window->currentIndex);
        self::assertCount(3, $window->siblings, 'prev/current/next all from the seeded page');
        self::assertSame('ep501', $window->siblings[0]->id);
        self::assertSame('ep503', $window->siblings[2]->id);

        // 3 open requests (markers, resume, tracks) + exactly 1 season page.
        self::assertSame(4, $transport->requestCount(), 'a mid-page seeded hunt costs one season page, never a walk');
        self::assertStringContainsString('offset=500', $transport->requestAt(3)['url'], 'the hunt opens on the seeded page');
    }

    public function testASeededHuntProbesOnePageForANeighbourThePageCannotSee(): void
    {
        // ep501 OPENS the seeded page: its predecessor is the last episode of
        // the page before, which the walk started past. The hunt pays exactly
        // one backward probe for it — the two-request ceiling the acceptance
        // names (measured red at 6 walk pages without the seed).
        $transport = $this->openTransport('ep501');
        $rows = $this->seasonRows();
        $this->queuePage($transport, $rows, 500);
        $this->queuePage($transport, $rows, 400);
        $screen = $this->episodeScreen('ep501', $transport, SiblingsHuntSeed::fromWindow('s0', 400, 99, 1));

        $msgs = $this->runBatch($screen->init());
        $window = $this->siblingWindow($msgs);

        self::assertSame('ep501', $window->mediaId);
        self::assertCount(3, $window->siblings, 'the backward probe supplies the predecessor');
        self::assertSame('ep500', $window->siblings[0]->id);
        self::assertSame('ep502', $window->siblings[2]->id);

        // 3 open + seeded page + backward probe = 5: two season requests.
        self::assertSame(5, $transport->requestCount(), 'a page-opening seeded hunt costs at most two season pages');
        self::assertStringContainsString('offset=500', $transport->requestAt(3)['url'], 'the seeded page first');
        self::assertStringContainsString('offset=400', $transport->requestAt(4)['url'], 'then one probe behind it');
    }

    public function testASeededHuntThatMissesFallsBackToTheFullWalk(): void
    {
        // The season reordered under the memo: ep501 moved to the season head
        // (swapped with ep1), so the seeded page 500 misses. The hunt drops
        // the seed and walks from zero — the pre-step shape, not a give-up.
        $rows = $this->seasonRows();
        $tmp = $rows[500];
        $rows[500] = $rows[0];
        $rows[0] = $tmp;
        $transport = $this->openTransport('ep501');
        $this->queuePage($transport, $rows, 500); // the seeded page — ep1-headed now, a miss
        $this->queuePage($transport, $rows, 0);   // the fallback walk's first page — ep501 leads it
        $screen = $this->episodeScreen('ep501', $transport, SiblingsHuntSeed::fromWindow('s0', 400, 99, 1));

        $msgs = $this->runBatch($screen->init());
        $window = $this->siblingWindow($msgs);

        self::assertSame('ep501', $window->mediaId, 'the fallback walk still locates the episode');
        self::assertSame(0, $window->pageOffset, 'the located window states the page the walk landed on');
        self::assertSame(0, $window->currentIndex);

        // 3 open + 1 seeded miss + 1 walk page (ep501 now first) = 5.
        self::assertSame(5, $transport->requestCount(), 'a stale seed costs the seeded page, then the walk from zero');
        self::assertStringContainsString('offset=500', $transport->requestAt(3)['url'], 'the seeded page is tried first');
        self::assertStringContainsString('offset=0&', $transport->requestAt(4)['url'], 'then the walk restarts at zero');
    }

    public function testTheSeedRidesExactlyOneHunt(): void
    {
        // A seeded screen whose FIRST hunt lands stores the position; a
        // later re-hunt (the fresh init of a rebuilt screen) starts from zero
        // again — the memo never replays. Built directly: the constructor
        // consumes the seed even when the season rejects it as foreign.
        $transport = $this->openTransport('ep501');
        $this->queueWalk($transport, $this->seasonRows());
        $screen = $this->episodeScreen('ep501', $transport, SiblingsHuntSeed::fromWindow('other-season', 500, 0, 1));

        $msgs = $this->runBatch($screen->init());
        $window = $this->siblingWindow($msgs);

        // Foreign season: the seed is rejected and the hunt walks from zero —
        // 3 open + 6 walk pages = 9 (measured pre-step shape).
        self::assertSame('ep501', $window->mediaId);
        self::assertSame(9, $transport->requestCount(), 'a foreign-season seed never shortcuts the walk');
        self::assertStringContainsString('offset=0&', $transport->requestAt(3)['url'], 'the hunt opens at zero');

        self::assertNull(self::prop($screen, 'siblingHuntSeed'), 'the seed is consumed by the hunt it seeded');
    }

    // ---- the window carries the coordinates; the advance mints the seed --

    public function testTheSiblingWindowCarriesItsSeasonPagingPosition(): void
    {
        // ep137 on a 250-episode season: page 0 misses, page 100 resolves it
        // at index 36 — the window must state where it resolved.
        $transport = $this->openTransport('ep137');
        $this->queueWalk($transport, $this->seasonRows(250));
        $screen = $this->episodeScreen('ep137', $transport);

        $msgs = $this->runBatch($screen->init());
        $window = $this->siblingWindow($msgs);

        self::assertSame(100, $window->pageOffset);
        self::assertSame(36, $window->pageIndex);
    }

    public function testAnUnlocatedWindowClearsThePagingPosition(): void
    {
        $screen = $this->episodeScreen('ep1', $this->openTransport('ep1'));

        [$next] = $screen->update(new SiblingsLoadedMsg('ep1', [], -1));

        self::assertNull(self::prop($next, 'siblingPageOffset'), 'an unlocated season seeds nothing');
        self::assertSame(-1, self::prop($next, 'siblingIndexOnPage'));
    }

    public function testAnAdvanceMintsTheSeedFromTheLocatedWindow(): void
    {
        // The leaving player holds a window resolved at page 0 index 1 (ep2
        // of a short season); advancing FORWARD stamps the PlayNextMsg with a
        // seed for ep3's slot, stepping BACK with one for ep1's. Each leg
        // rides its own ready player: the forward advance tears its instance
        // down, and the central tornDown guard [S-playback-023] now drops any
        // further input on the dying screen — exactly the orphan window this
        // step closes.
        $transport = $this->openTransport('ep2');
        $this->queuePage($transport, $this->seasonRows(3), 0);
        $screen = $this->ready($this->episodeScreen('ep2', $transport));

        [, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'n'));
        $advance = $this->firstOfType($this->runBatch($cmd), PlayNextMsg::class);
        self::assertInstanceOf(PlayNextMsg::class, $advance);
        self::assertSame('ep3', $advance->item->id);
        self::assertInstanceOf(SiblingsHuntSeed::class, $advance->seed, 'the advance hands the next hunt a seed');
        self::assertSame('s0', $advance->seed->parentId);
        self::assertSame(0, $advance->seed->startOffset, 'ep3 sits on the page the window resolved on');

        $backTransport = $this->openTransport('ep2');
        $this->queuePage($backTransport, $this->seasonRows(3), 0);
        $backScreen = $this->ready($this->episodeScreen('ep2', $backTransport));

        [, $cmd] = $backScreen->update(new KeyMsg(KeyType::Char, 'p'));
        $back = $this->firstOfType($this->runBatch($cmd), PlayNextMsg::class);
        self::assertInstanceOf(PlayNextMsg::class, $back);
        self::assertSame('ep1', $back->item->id);
        self::assertSame(0, $back->seed?->startOffset, 'the step back seeds ep1\'s page');
    }

    public function testAnAdvanceWithoutALocatedWindowCarriesNoSeed(): void
    {
        // A movie player has no window at all: the advance (n/p never fires
        // there in practice, so drive the law through a located-never window)
        // must hand a null seed and the fresh hunt walks from zero.
        $screen = $this->episodeScreen('ep1', $this->openTransport('ep1'));
        [$screen] = $screen->update(new SiblingsLoadedMsg('ep1', [], -1));

        self::assertNull(self::prop($screen, 'siblingPageOffset'), 'precondition: nothing located');
        // nextItem() is null with an empty window, so 'n' is a no-op — no
        // advance, no seed, no walk. The keymap arm guards it.
        [, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'n'));
        self::assertNull($cmd, 'an unlocated window cannot advance');
    }

    // ---- the acceptance shape: a 1,000-episode binge --------------------

    public function testA1000EpisodeBingeCostsTwoSeasonPagesPerAdvance(): void
    {
        // Episode 501's first hunt (no seed yet) walks: 6 season pages,
        // measured red at this number before the step. Every advance after
        // it seeds from the previous window: a mid-page re-hunt costs 1
        // season page, a page-edge re-hunt costs 2 (seeded page + one
        // neighbour probe) — never another walk.
        $rows = $this->seasonRows();
        $transport = $this->openTransport('ep501');
        // Queue exactly the six pages the ep501 walk consumes (FakeTransport
        // is FIFO: unconsumed responses would shift the advance legs below).
        foreach ([0, 100, 200, 300, 400, 500] as $offset) {
            $this->queuePage($transport, $rows, $offset);
        }
        $screen = $this->ready($this->episodeScreen('ep501', $transport));

        $openWalk = $transport->requestCount();
        self::assertSame(9, $openWalk, 'measured red: the unseeded ep501 hunt walks 6 season pages (3 open + 6)');
        self::assertSame(500, self::prop($screen, 'siblingPageOffset'), 'the walk recorded where it resolved');

        $advanceRequests = $this->advanceAndRehunt($screen, $transport, $rows, 'ep502', null, [500]);
        self::assertSame(4, $advanceRequests, 'a mid-page advance re-hunt: 3 open + 1 seeded page');

        $advanceRequests = $this->advanceAndRehunt($screen, $transport, $rows, 'ep600', SiblingsHuntSeed::fromWindow('s0', 500, 98, 1), [500, 600]);
        self::assertSame(5, $advanceRequests, 'a page-edge advance: seeded page + one neighbour probe = the 2-page ceiling');
    }

    /**
     * The scripted binge leg: an advance hands the seed, the next player's
     * init spends it. The transport is scripted for exactly that leg (three
     * open requests plus the season pages in request order), and the return
     * is the leg's request delta.
     *
     * @param list<int> $pageOffsets the season pages the leg will request, in order
     */
    private function advanceAndRehunt(PlayerScreen $screen, FakeTransport $transport, array $rows, string $nextId, ?SiblingsHuntSeed $forcedSeed, array $pageOffsets): int
    {
        $seed = $forcedSeed ?? SiblingsHuntSeed::fromWindow(
            's0',
            self::prop($screen, 'siblingPageOffset'),
            self::prop($screen, 'siblingIndexOnPage'),
            1,
        );

        $this->scriptOpen($transport, $nextId);
        foreach ($pageOffsets as $offset) {
            $this->queuePage($transport, $rows, $offset);
        }

        $before = $transport->requestCount();
        $fresh = $this->ready($this->episodeScreen($nextId, $transport, $seed));
        self::assertSame($nextId, self::prop($fresh, 'item')->id);

        return $transport->requestCount() - $before;
    }

    // ---- helpers --------------------------------------------------------

    /** @return list<array<string, mixed>> */
    private function seasonRows(int $count = self::SEASON_SIZE): array
    {
        $rows = [];
        for ($n = 1; $n <= $count; $n++) {
            $rows[] = [
                'id' => 'ep' . $n,
                'name' => 'Episode ' . $n,
                'type' => 'episode',
                'parent_id' => 's0',
                'season_number' => 1,
                'episode_number' => $n,
                'stream_url' => self::STREAM,
            ];
        }

        return $rows;
    }

    /**
     * The three requests every player open makes (markers, resume, tracks).
     */
    private function scriptOpen(FakeTransport $transport, string $currentId): void
    {
        $transport
            ->json(200, ['item_id' => $currentId, 'intro_marker' => null, 'outro_marker' => null, 'chapters' => [], 'skip_button_spec' => null])
            ->json(200, ['items' => []])
            ->json(200, ['playback_info' => ['audio_tracks' => [], 'subtitle_tracks' => []]]);
    }

    /** @param list<array<string, mixed>> $rows */
    private function queuePage(FakeTransport $transport, array $rows, int $offset): void
    {
        $transport->json(200, ['items' => array_slice($rows, $offset, 100), 'total' => count($rows)]);
    }

    /** Queue the season's pages in walk-from-zero order. */
    private function queueWalk(FakeTransport $transport, array $rows): void
    {
        for ($offset = 0; $offset < count($rows); $offset += 100) {
            $this->queuePage($transport, $rows, $offset);
        }
    }

    /** The three open requests, queued on a fresh transport. */
    private function openTransport(string $currentId): FakeTransport
    {
        $transport = new FakeTransport();
        $this->scriptOpen($transport, $currentId);

        return $transport;
    }

    private function episodeScreen(string $id, FakeTransport $transport, ?SiblingsHuntSeed $seed = null): PlayerScreen
    {
        $api = new ApiClient('https://srv', $transport);
        $decoder = new FakeDecoder($this->frames());
        $factory = static fn (string $u, int $c, int $r): Player => Player::fromDecoder(
            $decoder,
            fps: 24.0,
            totalFrames: 2400,
            cellsW: $c,
            cellsH: $r,
            videoPath: '/fake',
            paused: true,
        );

        return new PlayerScreen(
            MediaItem::fromArray([
                'id' => $id,
                'name' => 'Episode',
                'type' => 'episode',
                'parent_id' => 's0',
                'season_number' => 1,
                'episode_number' => 1,
                'stream_url' => self::STREAM,
            ]),
            'https://srv',
            $api,
            $factory,
            new \Phlix\Console\Api\SyncPlay\SyncPlayService($api),
            cols: 80,
            rows: 24,
            siblingHuntSeed: $seed,
        );
    }

    /** Init → feed every resolved Msg → the ready screen. */
    private function ready(PlayerScreen $screen): PlayerScreen
    {
        $cur = $screen;
        foreach ($this->runBatch($screen->init()) as $msg) {
            [$cur] = $cur->update($msg);
        }

        return $cur;
    }

    /** @param list<Msg> $msgs */
    private function siblingWindow(array $msgs): SiblingsLoadedMsg
    {
        foreach ($msgs as $msg) {
            if ($msg instanceof SiblingsLoadedMsg) {
                return $msg;
            }
        }

        self::fail('the init batch resolved no sibling window');
    }

    /** @return list<RgbFrame> */
    private function frames(int $count = 60): array
    {
        $frames = [];
        for ($i = 0; $i < $count; $i++) {
            $frames[] = new RgbFrame(str_repeat("\x20\x30\x40", 64), 8, 8);
        }

        return $frames;
    }

    /** @return list<Msg> */
    private function runBatch(?\Closure $cmd): array
    {
        if ($cmd === null) {
            return [];
        }

        $result = $cmd();
        $children = $result instanceof BatchMsg ? $result->cmds : [$cmd];

        $msgs = [];
        foreach ($children as $child) {
            $msg = $this->runCmd($child);
            if ($msg !== null) {
                $msgs[] = $msg;
            }
        }

        return $msgs;
    }

    private function runCmd(\Closure $cmd): ?Msg
    {
        $result = $cmd();
        if ($result instanceof AsyncCmd) {
            $msg = $this->hAwait($result->promise);
            if ($msg instanceof \Throwable) {
                throw $msg;
            }

            return $msg;
        }

        return $result instanceof Msg ? $result : null;
    }

    /** @param list<Msg> $msgs */
    private function firstOfType(array $msgs, string $class): ?Msg
    {
        foreach ($msgs as $msg) {
            if ($msg instanceof $class) {
                return $msg;
            }
        }

        return null;
    }

    /** @return mixed */
    private static function prop(PlayerScreen $screen, string $name): mixed
    {
        return (new \ReflectionProperty(PlayerScreen::class, $name))->getValue($screen);
    }
}
