<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Screen;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\Hub\HubClient;
use Phlix\Console\Config\TokenBundle;
use Phlix\Console\Msg\NavigateBackMsg;
use Phlix\Console\Msg\SharedWithMeActionDoneMsg;
use Phlix\Console\Msg\SharedWithMeFailedMsg;
use Phlix\Console\Msg\SharedWithMeLoadedMsg;
use Phlix\Console\Msg\ShowToastMsg;
use Phlix\Console\Screen\SharedWithMeScreen;
use Phlix\Console\Tests\Api\FakeTransport;
use Phlix\Console\Tests\Support\RunCountingLoopSpy;
use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use React\EventLoop\StreamSelectLoop;
use React\Promise\PromiseInterface;
use SugarCraft\Core\AsyncCmd;
use SugarCraft\Core\BatchMsg;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Util\Width;
use SugarCraft\Core\Msg\WindowSizeMsg;

/**
 * M-CONSOLE-36 contract for SharedWithMeScreen: hub work rides the OUTER
 * event loop as AsyncCmd messages. The screen must never re-enter
 * `Loop::run()`/`Loop::stop()` itself — Program::scheduleCmd() invokes these
 * closures inside the already-running global loop, and the shared
 * StreamSelectLoop has no re-entry guard (the nested drain's stop() kills
 * the app pump).
 *
 * CU-005 [review console__uxdesign C1] added the frame/render laws the first
 * cut never had (it shipped view() returning '') and moved every fixture onto
 * the hub's ACTUAL wire shapes: the list is the federation incoming-offers
 * resource the accept/reject verbs answer (`{incoming_offers: [...]}` rows
 * keyed by `id`), not the fabricated `{shares: [...]}` envelope the old parse
 * read forever-empty.
 */
final class SharedWithMeScreenTest extends TestCase
{
    /** @return list<array<string, mixed>> federation incoming-offer rows (hub FederationController::getIncomingOffers shape) */
    private function sharesPayload(): array
    {
        return [
            ['id' => 'share-1', 'peer_id' => 'hub-alpha', 'library_name' => 'Movies', 'permission' => 'read', 'status' => 'pending'],
            ['id' => 'share-2', 'peer_id' => 'hub-beta', 'library_name' => 'Music', 'permission' => 'read', 'status' => 'pending'],
        ];
    }

    /** @param list<array<string, mixed>> $offers */
    private function offersEnvelope(array $offers): array
    {
        return ['incoming_offers' => $offers];
    }

    private function screenWith(FakeTransport $transport): SharedWithMeScreen
    {
        $api = new ApiClient('https://srv', $transport);
        $api->setToken(new TokenBundle('access-1', 'refresh-1', 'Bearer', time() + 3600));

        return new SharedWithMeScreen(new HubClient($api));
    }

    /** Drive init → the loaded Msg, then apply it. */
    private function loaded(FakeTransport $transport): SharedWithMeScreen
    {
        $screen = $this->screenWith($transport);
        $msg = $this->runCmd($screen->init());
        self::assertInstanceOf(SharedWithMeLoadedMsg::class, $msg);

        return $screen->update($msg)[0];
    }

    // ---- init / loading --------------------------------------------------

    public function testInitReturnsAnAsyncCmdRidingTheOuterLoop(): void
    {
        $transport = (new FakeTransport())->json(200, $this->offersEnvelope($this->sharesPayload()));
        $screen = $this->screenWith($transport);

        $outcome = ($screen->init())();

        self::assertInstanceOf(AsyncCmd::class, $outcome, 'init must yield an AsyncCmd, not a drained value');

        $msg = $this->await($outcome->promise);
        self::assertInstanceOf(SharedWithMeLoadedMsg::class, $msg);
        self::assertSame($this->sharesPayload(), $msg->shares);
        self::assertSame('GET', $transport->lastRequest()['method']);
        // The list rides the SAME resource family as the accept/reject verbs
        // [review console__uxdesign C1] — not the fabricated /me/shares rail.
        self::assertStringContainsString('/api/v1/me/federation/library-shares/incoming', $transport->lastRequest()['url']);
    }

    public function testUpdateRoutesPayloadMsgsBackIntoTheModel(): void
    {
        // CU-005 clone-mutate law [review console__srphp M1]: payloads land on
        // a NEW model; the old in-place mutation (assertSame) is the bug.
        $screen = $this->screenWith((new FakeTransport())->json(200, $this->offersEnvelope([])));

        [$next, $cmd] = $screen->update(new SharedWithMeLoadedMsg($this->sharesPayload()));
        self::assertNotSame($screen, $next, 'the screen is immutable: a payload lands on a clone');
        self::assertNull($cmd);
        self::assertFalse($next->isLoading());
        self::assertNull($next->error());
        self::assertSame($this->sharesPayload(), $next->items());

        [$afterFailed, $failedCmd] = $next->update(new SharedWithMeFailedMsg('nope'));
        self::assertNotSame($next, $afterFailed);
        self::assertNull($failedCmd);
        self::assertSame('nope', $afterFailed->error());
        self::assertFalse($afterFailed->isLoading());
    }

    public function testFetchFailureResolvesAFailedMsg(): void
    {
        $transport = (new FakeTransport())->fail(new \RuntimeException('boom'));
        $screen = $this->screenWith($transport);

        $msg = $this->runCmd($screen->init());

        self::assertInstanceOf(SharedWithMeFailedMsg::class, $msg);
        // M11 cure flip: raw transport tail replaced by the curated sentence.
        self::assertStringContainsString('Could not reach the server', $msg->reason);
        self::assertStringNotContainsString('boom', $msg->reason);
    }

    // ---- frame rendering (CU-005: the blank-view cure) ---------------------

    public function testViewRendersLoadingThenListWithCursorAndNeverABlankFrame(): void
    {
        $screen = $this->screenWith((new FakeTransport())->json(200, $this->offersEnvelope([])));
        self::assertStringContainsString('Loading shared libraries', $screen->view(), 'a fresh screen shows its spinner state, not a blank frame');

        [$loaded] = $screen->update(new SharedWithMeLoadedMsg($this->sharesPayload()));
        $view = $loaded->view();
        self::assertStringContainsString('Shared With Me', $view);
        self::assertStringContainsString('Movies', $view, 'offer rows render their library names');
        self::assertStringContainsString('Music', $view);
        self::assertStringContainsString('▶', $view, 'the cursor renders on the selected row');
    }

    public function testViewDisclosesTheFailureSentenceAndTheEmptyState(): void
    {
        $screen = $this->screenWith((new FakeTransport())->json(200, $this->offersEnvelope([])));

        [$failed] = $screen->update(new SharedWithMeFailedMsg('Could not reach the server.'));
        self::assertStringContainsString('Could not reach the server', $failed->view(), 'the swallow-the-error bug is dead: failures render');

        [$empty] = $screen->update(new SharedWithMeLoadedMsg([]));
        self::assertStringContainsString('Nothing is waiting for you here', $empty->view(), 'the empty state says so instead of vanishing');
    }

    public function testWindowSizeResizesTheFrame(): void
    {
        $screen = $this->screenWith((new FakeTransport())->json(200, $this->offersEnvelope([])));

        [$next, $cmd] = $screen->update(new WindowSizeMsg(120, 40));

        self::assertNotSame($screen, $next);
        self::assertNull($cmd);
        self::assertStringContainsString('Loading shared libraries', $next->view());
    }

    // ---- keyboard ----------------------------------------------------------

    public function testEscapeIsRoutedByKeyTypeNotRune(): void
    {
        // [review console__docmaint m4] the vendored KeyMsg carries rune '' for
        // Escape; the old rune-match arm was dead code. Escape must navigate
        // back off the frame on the TYPE alone.
        $screen = $this->screenWith((new FakeTransport())->json(200, $this->offersEnvelope([])));

        [, $cmd] = $screen->update(new KeyMsg(KeyType::Escape));
        self::assertNotNull($cmd);
        self::assertInstanceOf(NavigateBackMsg::class, $cmd());

        [, $qCmd] = $screen->update(new KeyMsg(KeyType::Char, 'q'));
        self::assertInstanceOf(NavigateBackMsg::class, $qCmd());
    }

    public function testArrowsMoveTheCursorAndRowsFollow(): void
    {
        // [review console__uxdesign C1] selectedIndex never moved at all in the
        // first cut — every accept answered row 0 no matter where you looked.
        $screen = $this->screenWith((new FakeTransport())->json(200, $this->offersEnvelope([])));
        [$loaded] = $screen->update(new SharedWithMeLoadedMsg($this->sharesPayload()));

        [$down] = $loaded->update(new KeyMsg(KeyType::Down));
        self::assertSame(1, $down->selectedIndex(), 'Down moves the cursor');
        self::assertStringContainsString('▶ Music', $down->view());

        [$up] = $down->update(new KeyMsg(KeyType::Up));
        self::assertSame(0, $up->selectedIndex(), 'Up moves it back');

        [$viaJ] = $loaded->update(new KeyMsg(KeyType::Char, 'j'));
        self::assertSame(1, $viaJ->selectedIndex(), 'vim j mirrors Down');
        [$viaK] = $viaJ->update(new KeyMsg(KeyType::Char, 'k'));
        self::assertSame(0, $viaK->selectedIndex(), 'vim k mirrors Up');
    }

    // ---- accept / reject ---------------------------------------------------

    public function testAcceptKeyReturnsAnAsyncCmdResolvingTheDoneMsg(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->offersEnvelope($this->sharesPayload()))
            // Hub truth: the accept answer is the offer row {id,status,
            // accepted_by} — there is no `message` key [review w01L2console m2].
            ->json(200, ['id' => 'share-1', 'status' => 'accepted', 'accepted_by' => 'user-9']);
        $screen = $this->loaded($transport);

        [, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'a'));
        self::assertNotNull($cmd);
        $outcome = $cmd();
        self::assertInstanceOf(AsyncCmd::class, $outcome);

        $msg = $this->await($outcome->promise);
        self::assertInstanceOf(SharedWithMeActionDoneMsg::class, $msg);
        self::assertSame('accepted', $msg->reason);
        self::assertSame('POST', $transport->lastRequest()['method']);
        self::assertStringContainsString('/library-shares/incoming/share-1/accept', $transport->lastRequest()['url']);
    }

    public function testDoneMsgToastsAndReReadsTheServerList(): void
    {
        // CU-005: the action result must become VISIBLE (toast) and the list
        // must be re-read from the hub — the server owns what stays pending.
        $transport = (new FakeTransport())->json(200, $this->offersEnvelope([]));
        $screen = $this->screenWith($transport);

        [$after, $cmd] = $screen->update(new SharedWithMeActionDoneMsg('accepted'));
        self::assertNotSame($screen, $after);
        self::assertTrue($after->isLoading(), 'the re-read arms the spinner');
        self::assertNotNull($cmd);

        $batch = $cmd();
        self::assertInstanceOf(BatchMsg::class, $batch);
        self::assertCount(2, $batch->cmds, 'toast + refetch ride one batch');
        self::assertInstanceOf(ShowToastMsg::class, ($batch->cmds[0])());
        self::assertStringContainsString('accepted', strtolower((string) (($batch->cmds[0])())->message));
    }

    public function testRejectKeyResolvesTheDoneMsgAndFailureMapsToFailedMsg(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->offersEnvelope($this->sharesPayload()))
            // Hub truth: reject answers the offer row too — status flips to
            // 'rejected', no `message` key exists [review w01L2console m2].
            ->json(200, ['id' => 'share-1', 'status' => 'rejected', 'accepted_by' => 'user-9'])
            ->json(200, $this->offersEnvelope($this->sharesPayload()))
            ->fail(new \RuntimeException('denied'));
        $screen = $this->loaded($transport);

        [, $acceptCmd] = $screen->update(new KeyMsg(KeyType::Char, 'r'));
        $accepted = $this->runCmd($acceptCmd);
        self::assertInstanceOf(SharedWithMeActionDoneMsg::class, $accepted);
        self::assertSame('rejected', $accepted->reason);

        $retryScreen = $this->loaded($transport);
        [, $failCmd] = $retryScreen->update(new KeyMsg(KeyType::Char, 'r'));
        $failed = $this->runCmd($failCmd);
        self::assertInstanceOf(SharedWithMeFailedMsg::class, $failed);
        // M11 cure flip: raw reject-failure tail no longer crosses into display.
        self::assertStringContainsString('Could not reach the server', $failed->reason);
        self::assertStringNotContainsString('denied', $failed->reason);
    }

    public function testActionKeysWithoutLoadedSharesAreNoops(): void
    {
        $screen = $this->screenWith((new FakeTransport())->json(200, $this->offersEnvelope([])));

        [, $acceptCmd] = $screen->update(new KeyMsg(KeyType::Char, 'a'));
        [, $rejectCmd] = $screen->update(new KeyMsg(KeyType::Char, 'r'));

        self::assertNull($acceptCmd);
        self::assertNull($rejectCmd);
    }

    // ---- nested-drain tripwire (the M36 regression probe) ------------------

    /**
     * Run the init command the way Program does — from a tick WHILE the loop
     * is pumping — and count how many times `run()` was entered. A nested
     * `Loop::get()->run()` drain re-enters the shared loop (runCount 2+);
     * a loop-agnostic AsyncCmd closure never enters it (runCount 1).
     */
    public function testInitCommandNeverReEntersTheLoopRun(): void
    {
        $transport = (new FakeTransport())->json(200, $this->offersEnvelope($this->sharesPayload()));
        $screen = $this->screenWith($transport);
        $cmd = $screen->init();

        $runCount = $this->probeRunCount($cmd);

        self::assertSame(
            1,
            $runCount,
            'a cmd closure re-entered Loop::run() to drain its promise — nested drains hijack '
            . "(and their stop() kills) the app's single event pump; ride the outer loop via Cmd::promise",
        );
    }

    /**
     * Installs a counting spy over the global loop, invokes `$cmd` from a
     * future tick while the outer pump runs, and returns how many times
     * run() was entered before everything settled.
     */
    private function probeRunCount(\Closure $cmd): int
    {
        $spy = new RunCountingLoopSpy();
        Loop::set($spy);

        try {
            $spy->futureTick(static function () use ($cmd): void {
                $cmd();
            });
            $spy->addTimer(0.05, static function () use ($spy): void {
                $spy->stop();
            });
            $spy->run();
        } finally {
            Loop::set(new StreamSelectLoop());
        }

        return $spy->runCount;
    }

    // ---- harness (mirrors AdminDlnaScreenTest) -----------------------------

    private function runCmd(?\Closure $cmd): ?Msg
    {
        if ($cmd === null) {
            return null;
        }
        $result = $cmd();
        self::assertIsNotArray($result, 'a cmd closure returned a drained array — nested event-loop drain');

        return $result instanceof Msg ? $this->awaitMsg($result) : null;
    }

    private function awaitMsg(mixed $result): ?Msg
    {
        if ($result instanceof AsyncCmd) {
            $msg = $this->await($result->promise);

            return $msg instanceof Msg ? $msg : null;
        }

        return $result instanceof Msg ? $result : null;
    }

    private function await(PromiseInterface $promise, float $timeout = 2.0): mixed
    {
        $state = ['done' => false, 'value' => null];
        $promise->then(function ($value) use (&$state): void {
            $state['value'] = $value;
            $state['done'] = true;
            Loop::stop();
        });

        if (!$state['done']) {
            $timer = Loop::addTimer($timeout, static fn () => Loop::stop());
            Loop::run();
            Loop::cancelTimer($timer);
        }

        return $state['value'];
    }


    // ---- [S-screens-34] memoised rows + windowed/clipped body -------------

    /** @return list<array<string, mixed>> */
    private function longShares(int $count): array
    {
        $rows = [];
        for ($i = 0; $i < $count; $i++) {
            $rows[] = ['id' => sprintf('s-%d', $i), 'peer_id' => 'hub-alpha', 'library_name' => sprintf('Lib-%03d', $i), 'permission' => 'read'];
        }

        return $rows;
    }

    private function loadedLong(): SharedWithMeScreen
    {
        $screen = $this->screenWith((new FakeTransport())->json(200, $this->offersEnvelope([])));
        [$loaded] = $screen->update(new SharedWithMeLoadedMsg($this->longShares(60)));

        return $loaded;
    }

    public function testIdenticalReframesBuildZeroRows(): void
    {
        $screen = $this->loadedLong();
        $first = $screen->view();
        $built = $screen->rowBuildCount();
        self::assertSame(14, $built, 'the first frame builds the visible window once (bodyHeight(24) - 2 lead lines)');

        self::assertSame($first, $screen->view());
        self::assertSame($built, $screen->rowBuildCount(), 'an unchanged re-frame rebuilds zero rows');

        $shimmer = $screen->withShimmerPhase(1);
        $shimmer->view();
        self::assertSame($built, $shimmer->rowBuildCount(), 'an animation tick over unchanged data builds zero rows [phlix-console-screens-029]');
    }

    public function testALongListIsWindowedInsideTheFrame(): void
    {
        $view = $this->loadedLong()->view();
        $lines = explode("\n", $view);

        self::assertCount(24, $lines, 'the frame keeps exactly the terminal height — Chrome keeps its tail');
        self::assertStringContainsString('▶ Lib-000', $view);
        self::assertStringContainsString('Lib-013', $view, 'the window reaches bodyHeight - the two lead lines');
        self::assertStringNotContainsString('Lib-014', $view, 'rows past the viewport are never rendered');
        self::assertStringNotContainsString('Lib-059', $view);
        self::assertEveryFrameLineFits(80, $view);
    }

    public function testCursorStepsSlideTheWindowOneRowAtATime(): void
    {
        $screen = $this->loadedLong();
        $screen->view();
        $built = $screen->rowBuildCount();

        for ($i = 0; $i < 7; $i++) {
            [$screen] = $screen->update(new KeyMsg(KeyType::Down, ''));
        }
        $view = $screen->view();

        self::assertSame($built + 1, $screen->rowBuildCount(), 'sliding the window opens exactly one new row, memo-served');
        self::assertStringContainsString('▶ Lib-007', $view);
        self::assertStringContainsString('Lib-014', $view);
        self::assertStringNotContainsString('Lib-000', $view, 'the scrolled-out head row leaves the frame');
        self::assertCountSameFrame(24, $view);
    }

    private function assertCountSameFrame(int $rows, string $view): void
    {
        self::assertCount($rows, explode("\n", $view));
    }

    private function assertEveryFrameLineFits(int $cols, string $view): void
    {
        foreach (explode("\n", $view) as $index => $line) {
            self::assertLessThanOrEqual(
                $cols,
                Width::string($line),
                "frame line {$index} is " . Width::string($line) . " cells on a {$cols}-cell terminal: '{$line}'"
            );
        }
    }


    // ---- [S-screens-34 fix1 / MAJOR-1] re-read invalidation is load-bearing ----

    public function testSecondListReReadRebuildsWindowedRows(): void
    {
        $screen = $this->loadedLong();
        $screen->view();
        $built = $screen->rowBuildCount();

        $fresh = [];
        for ($i = 0; $i < 60; $i++) {
            $fresh[] = ['id' => sprintf('s-%d', $i), 'peer_id' => 'hub-alpha', 'library_name' => sprintf('Fresh-%03d', $i), 'permission' => 'read'];
        }
        [$reloaded] = $screen->update(new SharedWithMeLoadedMsg($fresh));
        $view = $reloaded->view();

        self::assertStringContainsString('▶ Fresh-000', $view, 'the re-read payload paints — a stale memo would keep the old rows');
        self::assertStringNotContainsString('Lib-013', $view, 'the superseded label is gone from the frame');
        self::assertSame($built + 14, $reloaded->rowBuildCount(), 'the re-read bumps the row version: exactly one rebuild pass over the 14-row window');

        $before = $reloaded->rowBuildCount();
        self::assertSame($view, $reloaded->view());
        self::assertSame($before, $reloaded->rowBuildCount(), 'the rebuilt window is memoised: further ticks build zero rows');
    }

    // ---- [S-screens-34 fix1 / MINOR-2] the cols leg of the memo key ---------

    public function testResizeRebuildsRowsTruncatedToTheNewWidth(): void
    {
        $rows = [];
        for ($i = 0; $i < 60; $i++) {
            $rows[] = ['id' => sprintf('r%d', $i), 'peer_id' => 'hub-alpha', 'library_name' => sprintf('SharedLibrary-%02d', $i), 'permission' => 'readwrite'];
        }
        $screen = $this->screenWith((new FakeTransport())->json(200, $this->offersEnvelope([])));
        [$loaded] = $screen->update(new SharedWithMeLoadedMsg($rows));
        $wide = $loaded->view();
        self::assertStringContainsString('readwrite', $wide, 'at 80 cols the full row detail renders');
        $built = $loaded->rowBuildCount();

        [$narrow] = $loaded->update(new WindowSizeMsg(48, 24));
        $view = $narrow->view();

        self::assertStringContainsString('SharedLibrary-00', $view, 'the row name survives the narrower frame');
        self::assertStringNotContainsString('readwrite', $view, 'rows are rebuilt truncated to the NEW width — never painted at the old one');
        self::assertSame($built + 14, $narrow->rowBuildCount(), 'all 14 visible rows rebuild once across the cols key leg');

        $before = $narrow->rowBuildCount();
        self::assertSame($view, $narrow->view());
        self::assertSame($before, $narrow->rowBuildCount(), 'the new-width window is memoised');
    }
}
