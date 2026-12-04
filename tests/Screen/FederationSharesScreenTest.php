<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Screen;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\Hub\HubClient;
use Phlix\Console\Config\TokenBundle;
use Phlix\Console\Msg\FederationShareActionDoneMsg;
use Phlix\Console\Msg\FederationSharesFailedMsg;
use Phlix\Console\Msg\FederationSharesOutgoingLoadedMsg;
use Phlix\Console\Msg\NavigateBackMsg;
use Phlix\Console\Msg\ShowToastMsg;
use Phlix\Console\Screen\FederationSharesScreen;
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
use SugarCraft\Core\Util\Ansi;

/**
 * CU-006 [review console__uxdesign C2, console__docmaint m4] — the cure of the
 * blank, key-dead Federation Shares modal. The first cut shipped body()
 * returning '' (an empty Chrome frame), update() returning [$this, null] for
 * EVERY message (not even Escape/q could leave it — the only exit was knowing
 * the palette carried Home), and hardcoded 80x24 geometry that ignored
 * WindowSizeMsg. It now rides the canonical hub-screen shape of its two
 * siblings (SharedWithMeScreen, InviteLinksScreen): AsyncCmd fetch on the
 * outer loop, loading/error/empty/list frames, Escape routed by KEY TYPE, and
 * `r` revoking the selected outgoing share against the hub's DELETE verb.
 *
 * Every fixture here is the hub's ACTUAL wire shape, re-derived from
 * FederationController::getOutgoingShares (top-level `outgoing_shares` rows
 * keyed by `id`) — the body-blind era where a stale `$body['outgoing']` read
 * parsed the list forever-empty is exactly what these pins kill.
 */
final class FederationSharesScreenTest extends TestCase
{
    /** @return list<array<string, mixed>> outgoing-share rows (hub getOutgoingShares shape) */
    private function outgoingPayload(): array
    {
        return [
            [
                'id' => 'os-1',
                'library_id' => 'lib-1',
                'library_name' => 'Movies',
                'peer_id' => 'hub-alpha',
                'permission' => 'read',
                'status' => 'active',
                'shared_at' => '2026-10-01T00:00:00Z',
                'revoked_at' => null,
            ],
            [
                'id' => 'os-2',
                'library_id' => 'lib-2',
                'library_name' => 'Music',
                'peer_id' => 'hub-beta',
                'permission' => 'readwrite',
                'status' => 'pending',
                'shared_at' => '2026-10-05T00:00:00Z',
                'revoked_at' => null,
            ],
        ];
    }

    /** @param list<array<string, mixed>> $shares */
    private function outgoingEnvelope(array $shares): array
    {
        return ['outgoing_shares' => $shares];
    }

    private function screenWith(FakeTransport $transport): FederationSharesScreen
    {
        $api = new ApiClient('https://srv', $transport);
        $api->setToken(new TokenBundle('access-1', 'refresh-1', 'Bearer', time() + 3600));

        return new FederationSharesScreen(new HubClient($api));
    }

    /** Drive init → the loaded Msg, then apply it. */
    private function loaded(FakeTransport $transport): FederationSharesScreen
    {
        $screen = $this->screenWith($transport);
        $msg = $this->runCmd($screen->init());
        self::assertInstanceOf(FederationSharesOutgoingLoadedMsg::class, $msg);

        return $screen->update($msg)[0];
    }

    // ---- init / loading --------------------------------------------------

    public function testInitReturnsAnAsyncCmdRidingTheOuterLoop(): void
    {
        $transport = (new FakeTransport())->json(200, $this->outgoingEnvelope($this->outgoingPayload()));
        $screen = $this->screenWith($transport);

        $cmd = $screen->init();
        self::assertNotNull($cmd, 'the screen must fetch on open, not render a dead frame');

        $outcome = $cmd();
        self::assertInstanceOf(AsyncCmd::class, $outcome, 'init must yield an AsyncCmd, not a drained value');

        $msg = $this->await($outcome->promise);
        self::assertInstanceOf(FederationSharesOutgoingLoadedMsg::class, $msg);
        self::assertSame($this->outgoingPayload(), $msg->shares);
        self::assertSame('GET', $transport->lastRequest()['method']);
        self::assertStringContainsString('/api/v1/me/federation/library-shares/outgoing', $transport->lastRequest()['url']);
    }

    public function testFetchFailureResolvesAFailedMsg(): void
    {
        $transport = (new FakeTransport())->fail(new \RuntimeException('boom'));
        $screen = $this->screenWith($transport);

        $msg = $this->runCmd($screen->init());

        self::assertInstanceOf(FederationSharesFailedMsg::class, $msg);
        self::assertStringContainsString('Could not reach the server', $msg->reason);
        self::assertStringNotContainsString('boom', $msg->reason);
    }

    public function testUpdateRoutesPayloadMsgsOntoClones(): void
    {
        $screen = $this->screenWith((new FakeTransport())->json(200, $this->outgoingEnvelope([])));

        [$next, $cmd] = $screen->update(new FederationSharesOutgoingLoadedMsg($this->outgoingPayload()));
        self::assertNotSame($screen, $next, 'the screen is immutable: a payload lands on a clone');
        self::assertNull($cmd);
        self::assertFalse($next->isLoading());
        self::assertNull($next->error());
        self::assertSame($this->outgoingPayload(), $next->items());

        [$afterFailed, $failedCmd] = $next->update(new FederationSharesFailedMsg('nope'));
        self::assertNotSame($next, $afterFailed);
        self::assertNull($failedCmd);
        self::assertSame('nope', $afterFailed->error());
        self::assertFalse($afterFailed->isLoading());
    }

    // ---- frame rendering (CU-006: the blank-view cure) --------------------

    public function testViewRendersLoadingThenListWithCursorAndNeverABlankFrame(): void
    {
        $screen = $this->screenWith((new FakeTransport())->json(200, $this->outgoingEnvelope([])));
        self::assertStringContainsString('Loading outgoing shares', $screen->view(), 'a fresh screen shows its spinner state, not a blank frame');

        [$loaded] = $screen->update(new FederationSharesOutgoingLoadedMsg($this->outgoingPayload()));
        $view = $loaded->view();
        self::assertStringContainsString('Federation Shares', $view);
        self::assertStringContainsString('Movies', $view, 'share rows render their library names');
        self::assertStringContainsString('Music', $view);
        self::assertStringContainsString('hub-alpha', $view, 'the peer the library was shared with is visible');
        self::assertStringContainsString('▶', $view, 'the cursor renders on the selected row');
    }

    public function testViewDisclosesTheFailureSentenceAndTheEmptyState(): void
    {
        $screen = $this->screenWith((new FakeTransport())->json(200, $this->outgoingEnvelope([])));

        [$failed] = $screen->update(new FederationSharesFailedMsg('Could not reach the server.'));
        self::assertStringContainsString('Could not reach the server', $failed->view(), 'the swallow-the-error bug is dead: failures render');

        [$empty] = $screen->update(new FederationSharesOutgoingLoadedMsg([]));
        self::assertStringContainsString('not shared any library', $empty->view(), 'the empty state says so instead of vanishing');
    }

    public function testWindowSizeResizesTheFrame(): void
    {
        $screen = $this->screenWith((new FakeTransport())->json(200, $this->outgoingEnvelope([])));

        [$next, $cmd] = $screen->update(new WindowSizeMsg(120, 40));

        self::assertNotSame($screen, $next);
        self::assertNull($cmd);
        self::assertStringContainsString('Loading outgoing shares', $next->view());
    }

    // ---- keyboard (CU-006: the key-dead-modal cure) -----------------------

    public function testEscapeIsRoutedByKeyTypeNotRune(): void
    {
        // [review console__docmaint m4] the vendored KeyMsg carries rune '' for
        // Escape; only the TYPE arm can close the frame. The swallow-all
        // update() ignored BOTH — that is the dead-end this pin kills.
        $screen = $this->screenWith((new FakeTransport())->json(200, $this->outgoingEnvelope([])));

        [, $cmd] = $screen->update(new KeyMsg(KeyType::Escape));
        self::assertNotNull($cmd, 'Escape must close the screen — no more modal dead end');
        self::assertInstanceOf(NavigateBackMsg::class, $cmd());

        [, $qCmd] = $screen->update(new KeyMsg(KeyType::Char, 'q'));
        self::assertInstanceOf(NavigateBackMsg::class, $qCmd());

        [, $qShiftCmd] = $screen->update(new KeyMsg(KeyType::Char, 'Q'));
        self::assertInstanceOf(NavigateBackMsg::class, $qShiftCmd());
    }

    public function testArrowsMoveTheCursorAndRowsFollow(): void
    {
        $screen = $this->screenWith((new FakeTransport())->json(200, $this->outgoingEnvelope([])));
        [$loaded] = $screen->update(new FederationSharesOutgoingLoadedMsg($this->outgoingPayload()));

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

    // ---- revoke -----------------------------------------------------------

    public function testRevokeKeySendsTheHubDeleteAndResolvesTheDoneMsg(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->outgoingEnvelope($this->outgoingPayload()))
            // Hub truth (revokeOutgoingShare): success is 204 with NO body.
            ->raw(204, '');
        $screen = $this->loaded($transport);

        // [phlix-console-screens-006] 'r' now ARMS the typed-confirm gate; the
        // DELETE rides only after the confirm word is spelled out.
        [$armed] = $screen->update(new KeyMsg(KeyType::Char, 'r'));
        [, $cmd] = $this->typeWords($armed, 'revoke');
        self::assertNotNull($cmd);
        $outcome = $cmd();
        self::assertInstanceOf(AsyncCmd::class, $outcome);

        $msg = $this->await($outcome->promise);
        self::assertInstanceOf(FederationShareActionDoneMsg::class, $msg);
        self::assertSame('revoked', $msg->reason);
        self::assertSame('DELETE', $transport->lastRequest()['method']);
        self::assertStringContainsString('/library-shares/outgoing/os-1', $transport->lastRequest()['url']);
        self::assertSame('', $transport->lastRequest()['body'], 'revoke carries no request body');
    }

    public function testRevokeKeyArmsTheTypedConfirmGateWithoutTouchingTheHub(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->outgoingEnvelope($this->outgoingPayload()))
            ->raw(204, '');
        $screen = $this->loaded($transport);

        [$armed, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'r'));

        self::assertNull($cmd, 'the arm keystroke never reaches the hub');
        self::assertSame(1, $transport->requestCount(), 'only the opening fetch has run');
        $view = Ansi::strip($armed->view());
        self::assertStringContainsString("REVOKE outgoing share 'Movies'", $view, 'the gate names the row it will delete');
        self::assertStringContainsString("Type 'revoke' to confirm:", $view);
        self::assertStringContainsString('This action cannot be undone', $view);
    }

    public function testEscapeThroughTheRevokeGateDisarmsWithoutLeavingTheScreen(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->outgoingEnvelope($this->outgoingPayload()))
            ->raw(204, '');
        $screen = $this->loaded($transport);
        [$armed] = $screen->update(new KeyMsg(KeyType::Char, 'r'));

        [$disarmed, $cmd] = $armed->update(new KeyMsg(KeyType::Escape));

        self::assertStringNotContainsString("Type 'revoke' to confirm", Ansi::strip($disarmed->view()), 'the gate is closed');
        self::assertFalse($disarmed->isLoading(), 'the screen stays on the list — the Escape cancels, it does not pop');
        self::assertNotNull($cmd);
        self::assertInstanceOf(ShowToastMsg::class, $cmd(), 'with a cancel toast');
        self::assertSame(1, $transport->requestCount());

        [, $backCmd] = $disarmed->update(new KeyMsg(KeyType::Escape));
        self::assertInstanceOf(NavigateBackMsg::class, $backCmd(), 'and the second Escape still leaves');
    }

    public function testRevokeGateFreezesAtSixCharsAgainstKeyRepeat(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->outgoingEnvelope($this->outgoingPayload()))
            ->raw(204, '');
        $screen = $this->loaded($transport);
        [$armed] = $screen->update(new KeyMsg(KeyType::Char, 'r'));

        [$after, $cmd] = $this->typeWords($armed, 'revookxxxxx');

        self::assertNull($cmd, 'a stuck-key stream never reaches the hub');
        self::assertSame(1, $transport->requestCount());
        $view = Ansi::strip($after->view());
        self::assertStringContainsString("confirm: revook", $view, 'the echo freezes at six characters');
        self::assertStringNotContainsString("confirm: revookx", $view, 'overshoot is dropped, never appended');
    }

    public function testConfirmedShareRevokeFlipsTheBusyFrameAndClosesTheGate(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->outgoingEnvelope($this->outgoingPayload()))
            ->raw(204, '');
        $screen = $this->loaded($transport);
        [$armed] = $screen->update(new KeyMsg(KeyType::Char, 'r'));

        [$inFlight, $cmd] = $this->typeWords($armed, 'revoke');

        self::assertTrue($inFlight->isLoading(), 'execute flips the screen to loading');
        self::assertStringNotContainsString('REVOKE outgoing share', Ansi::strip($inFlight->view()), 'and closes the gate');

        // A second 'r' while the DELETE is in flight must be inert (no double send).
        [$alsoInert, $secondCmd] = $inFlight->update(new KeyMsg(KeyType::Char, 'r'));
        self::assertNull($secondCmd, 'the busy guard swallows a re-arm mid-flight');
        self::assertStringNotContainsString(
            'REVOKE outgoing share',
            Ansi::strip($alsoInert->view()),
            'the re-press never opened the gate behind the spinner',
        );
        self::assertSame(2, $transport->requestCount(), 'GET + one DELETE, nothing more');

        // The hazard the guard blocks: mid-flight 'r' ARMING the gate (a
        // stripped guard arms it invisibly under the spinner) so typing the
        // full confirm word dispatches a SECOND irreversible hub DELETE. The
        // whole word on the busy frame must stay inert — this leg convicts.
        [, $typedCmd] = $this->typeWords($alsoInert, 'revoke');
        self::assertNull($typedCmd, 'typing the full confirm word mid-flight dispatches nothing');
        self::assertSame(2, $transport->requestCount(), 'the stuck-key stream never reached the hub');

        $outcome = $cmd();
        self::assertInstanceOf(AsyncCmd::class, $outcome);
        $msg = $this->await($outcome->promise);
        self::assertInstanceOf(FederationShareActionDoneMsg::class, $msg);
        self::assertSame(2, $transport->requestCount());
    }

    public function testRevokeDuringLoadingIsInertBusyGuard(): void
    {
        $transport = (new FakeTransport())->json(200, $this->outgoingEnvelope($this->outgoingPayload()));
        $screen = $this->screenWith($transport);

        [$busy, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'r'));

        self::assertNull($cmd, 'revoke cannot fire against a not-yet-loaded (stale) row set');
        self::assertStringNotContainsString(
            'REVOKE outgoing share',
            Ansi::strip($busy->view()),
            'no confirm prompt renders on the busy frame',
        );
        self::assertSame(0, $transport->requestCount());

        // Whole-frame inertness: the full confirm word on the fresh busy frame
        // dispatches nothing either (guard-strip conviction rides the rows the
        // in-flight pin above carries; this leg pins the prompt-free frame).
        [, $typedCmd] = $this->typeWords($busy, 'revoke');
        self::assertNull($typedCmd, 'typing the confirm word behind the spinner dispatches nothing');
        self::assertSame(0, $transport->requestCount(), 'the word never reached the hub');
    }

    /**
     * Feed the confirm word one rune at a time (the way the real input pump
     * delivers it); returns the screen after the LAST rune plus its command.
     *
     * @return array{0: FederationSharesScreen, 1: ?\Closure}
     */
    private function typeWords(FederationSharesScreen $screen, string $word): array
    {
        $cmd = null;
        foreach (mb_str_split($word) as $rune) {
            [$screen, $cmd] = $screen->update(new KeyMsg(KeyType::Char, $rune));
        }

        return [$screen, $cmd];
    }

    public function testDoneMsgToastsAndReReadsTheServerList(): void
    {
        $transport = (new FakeTransport())->json(200, $this->outgoingEnvelope([]));
        $screen = $this->screenWith($transport);

        [$after, $cmd] = $screen->update(new FederationShareActionDoneMsg('revoked'));
        self::assertNotSame($screen, $after);
        self::assertTrue($after->isLoading(), 'the re-read arms the spinner');
        self::assertNotNull($cmd);

        $batch = $cmd();
        self::assertInstanceOf(BatchMsg::class, $batch);
        self::assertCount(2, $batch->cmds, 'toast + refetch ride one batch');
        self::assertInstanceOf(ShowToastMsg::class, ($batch->cmds[0])());
        self::assertStringContainsString('revoked', strtolower((string) (($batch->cmds[0])())->message));
    }

    public function testRevokeKeyWithoutLoadedSharesIsANoop(): void
    {
        $screen = $this->screenWith((new FakeTransport())->json(200, $this->outgoingEnvelope([])));

        [, $revokeCmd] = $screen->update(new KeyMsg(KeyType::Char, 'r'));

        self::assertNull($revokeCmd);
    }

    // ---- nested-drain tripwire (the M36 regression probe) ------------------

    public function testInitCommandNeverReEntersTheLoopRun(): void
    {
        $transport = (new FakeTransport())->json(200, $this->outgoingEnvelope($this->outgoingPayload()));
        $screen = $this->screenWith($transport);
        $cmd = $screen->init();

        self::assertNotNull($cmd);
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

    // ---- harness (mirrors SharedWithMeScreenTest) --------------------------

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
            $rows[] = ['id' => sprintf('os-%d', $i), 'library_id' => 'lib-1', 'library_name' => sprintf('Lib-%03d', $i), 'peer_id' => 'hub-alpha', 'permission' => 'read', 'status' => 'active'];
        }

        return $rows;
    }

    private function loadedLong(): FederationSharesScreen
    {
        $screen = $this->screenWith((new FakeTransport())->json(200, $this->outgoingEnvelope([])));
        [$loaded] = $screen->update(new FederationSharesOutgoingLoadedMsg($this->longShares(60)));

        return $loaded;
    }

    public function testIdenticalReframesBuildZeroRows(): void
    {
        $screen = $this->loadedLong();
        $first = $screen->view();
        $built = $screen->rowBuildCount();
        self::assertSame(14, $built, 'the first frame builds the visible window once');

        self::assertSame($first, $screen->view());
        self::assertSame($built, $screen->rowBuildCount(), 'an unchanged re-frame rebuilds zero rows');
    }

    public function testALongListIsWindowedInsideTheFrame(): void
    {
        $view = $this->loadedLong()->view();

        self::assertCount(24, explode("\n", $view), 'the frame keeps exactly the terminal height');
        self::assertStringContainsString('▶ Lib-000', $view);
        self::assertStringContainsString('Lib-013', $view);
        self::assertStringNotContainsString('Lib-014', $view, 'rows past the viewport are never rendered');
        self::assertStringNotContainsString('Lib-059', $view);
        self::assertEveryFrameLineFits(80, $view);
    }

    public function testArmedRevokeGateFitsAboveTheWindowedList(): void
    {
        $screen = $this->loadedLong();
        $screen->view();
        $built = $screen->rowBuildCount();

        [$armed] = $screen->update(new KeyMsg(KeyType::Char, 'r'));
        $view = $armed->view();
        $lines = explode("\n", $view);

        self::assertCount(24, $lines, 'prompt + window together never steal the Chrome tail');
        self::assertStringContainsString("Type 'revoke' to confirm:", $view);
        $confirm = '';
        foreach ($lines as $line) {
            if (str_contains($line, "Type 'revoke' to confirm:")) {
                $confirm = $line;
            }
        }
        self::assertStringNotContainsString('Lib-', $confirm, 'the confirm line owns its row — the first list line never glues onto it');
        self::assertStringContainsString('▶ Lib-000', $view);
        self::assertStringContainsString('Lib-010', $view, 'the gate spends five body lines: 16 - 5 = 11 rows');
        self::assertStringNotContainsString('Lib-011', $view);
        self::assertSame($built, $armed->rowBuildCount(), 'the gate window is a subset of the warm memo — zero rebuilds to arm');
        self::assertEveryFrameLineFits(80, $view);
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
            $fresh[] = ['id' => sprintf('os-%d', $i), 'library_id' => 'lib-1', 'library_name' => sprintf('Fresh-%03d', $i), 'peer_id' => 'hub-alpha', 'permission' => 'read', 'status' => 'active'];
        }
        [$reloaded] = $screen->update(new FederationSharesOutgoingLoadedMsg($fresh));
        $view = $reloaded->view();

        self::assertStringContainsString('▶ Fresh-000', $view, 'the re-read payload paints — a stale memo would keep the old rows');
        self::assertStringNotContainsString('Lib-013', $view, 'the superseded label is gone from the frame');
        self::assertSame($built + 14, $reloaded->rowBuildCount(), 'the re-read bumps the row version: exactly one rebuild pass over the 14-row window');

        $before = $reloaded->rowBuildCount();
        self::assertSame($view, $reloaded->view());
        self::assertSame($before, $reloaded->rowBuildCount(), 'the rebuilt window is memoised: further ticks build zero rows');
    }
}
