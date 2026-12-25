<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Screen;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\App;
use Phlix\Console\Config\Config;
use Phlix\Console\Config\ServerEntry;
use Phlix\Console\Config\TokenBundle;
use Phlix\Console\Config\TokenStore;
use Phlix\Console\Media\PosterLoader;
use Phlix\Console\Msg\DeviceSessionRevokedMsg;
use Phlix\Console\Msg\DeviceSessionsFailedMsg;
use Phlix\Console\Msg\DeviceSessionsLoadedMsg;
use Phlix\Console\Msg\NavigateBackMsg;
use Phlix\Console\Msg\OpenDeviceSessionsMsg;
use Phlix\Console\Msg\SessionExpiredMsg;
use Phlix\Console\Msg\ShowToastMsg;
use Phlix\Console\Route;
use Phlix\Console\Screen\DeviceSessionsScreen;
use Phlix\Console\Store\AuthStore;
use Phlix\Console\Store\LibrariesStore;
use Phlix\Console\Store\MediaStore;
use Phlix\Console\Tests\Api\FakeTransport;
use Phlix\Console\Tests\Support\RunCountingLoopSpy;
use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use React\EventLoop\StreamSelectLoop;
use ReflectionMethod;
use SugarCraft\Core\AsyncCmd;
use SugarCraft\Core\BatchMsg;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Width;
use SugarCraft\Image\Mosaic;
use Phlix\Console\Tests\Support\AwaitPromise;

/**
 * [phlix-console-once-025, S-console-once-18] contract tests for the sign-in
 * devices screen. The wire truth is the SERVER (phlix-server AuthController):
 * GET /api/v1/auth/sessions answers {sessions: [{id, current, created_at,
 * last_used_at, device_type, device_name}]}, DELETE /api/v1/auth/sessions/{id}
 * answers 204 with no body, and 404 {error: "Session not found"} for unknown
 * or foreign-owned ids (no probe oracle). The screen therefore takes the
 * ApiClient directly — no hub client.
 *
 * Event-loop law (M-CONSOLE-36 lineage): hub/server work rides the OUTER loop
 * as AsyncCmd messages; the screen never re-enters Loop::run()/stop() itself —
 * Program::scheduleCmd() invokes these closures inside the already-running
 * global loop, and the shared StreamSelectLoop has no re-entry guard.
 *
 * The irreversible revoke rides the typed-confirm gate (screens-006 lineage):
 * 'r' only arms, the DELETE fires once the word 'revoke' is spelled out, the
 * buffer freezes at the word length against key repeat, and the busy guard
 * keeps the gate inert behind the spinner.
 */
final class DeviceSessionsScreenTest extends TestCase
{
    use AwaitPromise;

    private string $dir;
    private string|false $prevXdg;

    protected function setUp(): void
    {
        parent::setUp();
        // The App harness below constructs TokenStore::default() (the
        // AppDispatchMapTest precedent); keep any config side effect out of
        // the real home.
        $this->dir = sys_get_temp_dir() . '/phlix-devicesessions-' . bin2hex(random_bytes(6));
        $this->prevXdg = getenv('XDG_CONFIG_HOME');
        putenv('XDG_CONFIG_HOME=' . $this->dir);
    }

    protected function tearDown(): void
    {
        $this->prevXdg === false ? putenv('XDG_CONFIG_HOME') : putenv('XDG_CONFIG_HOME=' . $this->prevXdg);
        foreach (glob($this->dir . '/phlix/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->dir . '/phlix');
        @rmdir($this->dir);
        parent::tearDown();
    }

    // ---- wire fixtures (server TokenSessionRepository roster shape) --------

    /**
     * Rows in the EXACT key order authSessions() re-emits them, so the
     * boundary parse is an identity on well-formed wire data — a fixture the
     * parse had to reshape would silently forgive a parser drift.
     *
     * @return list<array<string, mixed>>
     */
    private function sessionsPayload(): array
    {
        return [
            [
                'id' => 'dev-1',
                'current' => false,
                'created_at' => '2026-12-01T10:00:00+00:00',
                'last_used_at' => '2026-12-04T09:00:00+00:00',
                'device_type' => 'tv',
                'device_name' => 'Living Room TV',
            ],
            [
                'id' => 'dev-2',
                'current' => true,
                'created_at' => '2026-12-03T21:30:00+00:00',
                'last_used_at' => '2026-12-04T09:05:00+00:00',
                'device_type' => 'console',
                'device_name' => null,
            ],
        ];
    }

    /** @param list<array<string, mixed>> $sessions */
    private function sessionsEnvelope(array $sessions): array
    {
        return ['sessions' => $sessions];
    }

    private function screenWith(FakeTransport $transport): DeviceSessionsScreen
    {
        $api = new ApiClient('https://srv', $transport);
        $api->setToken(new TokenBundle('access-1', 'refresh-1', 'Bearer', time() + 3600));

        return new DeviceSessionsScreen($api);
    }

    /**
     * A client whose token carries NO refresh secret: a 401 then rejects as
     * AuthError without a refresh retry, so the screen sees exactly one rail
     * call and one AuthError — the AdminAuthErrorArmTest no-refresh idiom
     * [S-screens-004].
     */
    private function screenWithNoRefresh(FakeTransport $transport): DeviceSessionsScreen
    {
        $api = new ApiClient('https://srv', $transport);
        $api->setToken(new TokenBundle('access-1', '', 'Bearer', time() + 3600));

        return new DeviceSessionsScreen($api);
    }

    /** Drive init → the loaded Msg, then apply it. */
    private function loaded(FakeTransport $transport): DeviceSessionsScreen
    {
        $screen = $this->screenWith($transport);
        $msg = $this->runCmd($screen->init());
        self::assertInstanceOf(DeviceSessionsLoadedMsg::class, $msg);

        return $screen->update($msg)[0];
    }

    // ---- init / loading ----------------------------------------------------

    public function testInitReturnsAnAsyncCmdRidingTheOuterLoop(): void
    {
        $transport = (new FakeTransport())->json(200, $this->sessionsEnvelope($this->sessionsPayload()));
        $screen = $this->screenWith($transport);

        $outcome = ($screen->init())();

        self::assertInstanceOf(AsyncCmd::class, $outcome, 'init must yield an AsyncCmd, not a drained value');

        $msg = $this->await($outcome->promise);
        if ($msg instanceof \Throwable) {
            throw $msg;
        }
        self::assertInstanceOf(DeviceSessionsLoadedMsg::class, $msg);
        self::assertSame($this->sessionsPayload(), $msg->sessions, 'a well-formed wire row crosses the boundary untouched');
        self::assertSame('GET', $transport->lastRequest()['method']);
        self::assertStringContainsString('/api/v1/auth/sessions', $transport->lastRequest()['url']);
    }

    public function testUpdateRoutesPayloadMsgsBackIntoTheModel(): void
    {
        // Clone-mutate law (console__srphp M1 lineage): payloads land on a NEW
        // model; in-place mutation is the bug.
        $screen = $this->screenWith((new FakeTransport())->json(200, $this->sessionsEnvelope([])));

        [$next, $cmd] = $screen->update(new DeviceSessionsLoadedMsg($this->sessionsPayload()));
        self::assertNotSame($screen, $next, 'the screen is immutable: a payload lands on a clone');
        self::assertNull($cmd);
        self::assertFalse($next->isLoading());
        self::assertNull($next->error());
        self::assertSame($this->sessionsPayload(), $next->items());

        [$afterFailed, $failedCmd] = $next->update(new DeviceSessionsFailedMsg('nope'));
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

        self::assertInstanceOf(DeviceSessionsFailedMsg::class, $msg);
        // The raw transport tail must never ride into the display arm: the
        // screen shows the curated network sentence, internals reach the log.
        self::assertStringContainsString('Could not reach the server', $msg->reason);
        self::assertStringNotContainsString('boom', $msg->reason);
    }

    // ---- [S-screens-004] auth-error arms: 401 → session expiry ---------------

    public function testLoad401BecomesSessionExpiry(): void
    {
        // Mirrors AdminAuthErrorArmTest::testWatchHistoryLoad401BecomesSessionExpiry:
        // a spent session must route the operator to login, not to a dead error
        // panel whose every retry fails identically.
        $transport = (new FakeTransport())->json(401, []);
        $screen = $this->screenWithNoRefresh($transport);

        $msg = $this->runCmd($screen->init());

        self::assertInstanceOf(SessionExpiredMsg::class, $msg);
        self::assertSame(1, $transport->requestCount());
        self::assertStringContainsString('/api/v1/auth/sessions', $transport->requestAt(0)['url']);
    }

    public function testRevoke401AfterConfirmBecomesSessionExpiry(): void
    {
        // The DELETE arm is the screen's second reject site: revoking the
        // CURRENT session from a stale roster 401s exactly like an expired
        // token, and must escalate through the same choke point.
        $transport = (new FakeTransport())
            ->json(200, $this->sessionsEnvelope($this->sessionsPayload()))
            ->json(401, []); // DELETE /api/v1/auth/sessions/dev-1 (reject)
        $screen = $this->screenWithNoRefresh($transport);
        $loadedMsg = $this->runCmd($screen->init());
        self::assertInstanceOf(DeviceSessionsLoadedMsg::class, $loadedMsg);
        [$ready] = $screen->update($loadedMsg);

        [$armed] = $ready->update(new KeyMsg(KeyType::Char, 'r'));
        [, $failCmd] = $this->typeWords($armed, 'revoke');

        $msg = $this->runCmd($failCmd);

        self::assertInstanceOf(SessionExpiredMsg::class, $msg);
        self::assertSame(2, $transport->requestCount(), 'load + exactly one DELETE, no refresh retry');
        self::assertSame('DELETE', $transport->requestAt(1)['method']);
        self::assertStringContainsString('/api/v1/auth/sessions/dev-1', $transport->requestAt(1)['url']);
    }

    // ---- frame rendering -----------------------------------------------------

    public function testViewRendersLoadingThenListWithCursorAndNeverABlankFrame(): void
    {
        $screen = $this->screenWith((new FakeTransport())->json(200, $this->sessionsEnvelope([])));
        self::assertStringContainsString('Loading sign-in devices', $screen->view(), 'a fresh screen shows its spinner state, not a blank frame');

        [$loaded] = $screen->update(new DeviceSessionsLoadedMsg($this->sessionsPayload()));
        $view = $loaded->view();
        self::assertStringContainsString('Device Sessions', $view);
        self::assertStringContainsString('Living Room TV', $view, 'the named row renders its device name');
        self::assertStringContainsString('(this device', $view, 'the server current mark renders on the current row');
        self::assertStringContainsString('last used', $view, 'the last-used stamp rides the row');
        self::assertStringContainsString('▶', $view, 'the cursor renders on the selected row');
    }

    public function testViewDisclosesTheFailureSentenceAndTheEmptyState(): void
    {
        $screen = $this->screenWith((new FakeTransport())->json(200, $this->sessionsEnvelope([])));

        [$failed] = $screen->update(new DeviceSessionsFailedMsg('Could not reach the server.'));
        self::assertStringContainsString('Could not reach the server', $failed->view(), 'the swallow-the-error bug is dead: failures render');

        [$empty] = $screen->update(new DeviceSessionsLoadedMsg([]));
        self::assertStringContainsString('No active sign-in devices', $empty->view(), 'the empty state says so instead of vanishing');
    }

    public function testWindowSizeResizesTheFrame(): void
    {
        $screen = $this->screenWith((new FakeTransport())->json(200, $this->sessionsEnvelope([])));

        [$next, $cmd] = $screen->update(new WindowSizeMsg(120, 40));

        self::assertNotSame($screen, $next);
        self::assertNull($cmd);
        self::assertStringContainsString('Loading sign-in devices', $next->view());
    }

    // ---- keyboard --------------------------------------------------------------

    public function testEscapeIsRoutedByKeyTypeNotRune(): void
    {
        // The vendored KeyMsg carries rune '' for Escape; Escape must navigate
        // back off the frame on the TYPE alone.
        $screen = $this->screenWith((new FakeTransport())->json(200, $this->sessionsEnvelope([])));

        [, $cmd] = $screen->update(new KeyMsg(KeyType::Escape));
        self::assertNotNull($cmd);
        self::assertInstanceOf(NavigateBackMsg::class, $cmd());

        [, $qCmd] = $screen->update(new KeyMsg(KeyType::Char, 'q'));
        self::assertInstanceOf(NavigateBackMsg::class, $qCmd());
    }

    public function testArrowsMoveTheCursor(): void
    {
        $transport = (new FakeTransport())->json(200, $this->sessionsEnvelope([]));
        [$screen] = $this->screenWith($transport)->update(new DeviceSessionsLoadedMsg([
            ['id' => 'dev-1', 'current' => false, 'created_at' => null, 'last_used_at' => null, 'device_type' => null, 'device_name' => null],
            ['id' => 'dev-2', 'current' => false, 'created_at' => null, 'last_used_at' => null, 'device_type' => null, 'device_name' => null],
        ]));

        [$down] = $screen->update(new KeyMsg(KeyType::Down));
        self::assertSame(1, $down->selectedIndex(), 'Down moves the cursor');

        [$up] = $down->update(new KeyMsg(KeyType::Up));
        self::assertSame(0, $up->selectedIndex(), 'Up moves it back');
    }

    public function testRetryKeyRerunsTheFetchFromTheErrorState(): void
    {
        $transport = (new FakeTransport())->json(200, $this->sessionsEnvelope([]));
        $screen = $this->screenWith($transport);

        // Put the screen in the disclosed-error state directly (the fetch that
        // failed is simulated — this test pins the RETRY key's command, not
        // the failure path, which its own tests above cover).
        [$failed] = $screen->update(new DeviceSessionsFailedMsg('Could not reach the server.'));
        [, $cmd] = $failed->update(new KeyMsg(KeyType::Char, 'r'));

        self::assertNotNull($cmd, 'on the error frame r is the retry key');
        $msg = $this->runCmd($cmd);
        self::assertInstanceOf(DeviceSessionsLoadedMsg::class, $msg);
        self::assertSame(1, $transport->requestCount(), 'retry re-crossed the wire once');
    }

    // ---- revoke ---------------------------------------------------------------

    public function testRevokeKeyResolvesTheRevokedMsgAndFailureMapsToFailedMsg(): void
    {
        // [screens-006 lineage] 'r' only ARMS the typed-confirm gate; the
        // DELETE fires once 'revoke' is spelled out.
        $transport = (new FakeTransport())
            ->json(200, $this->sessionsEnvelope($this->sessionsPayload()))
            ->raw(204, '') // server DELETE answers 204 with NO body
            ->json(200, $this->sessionsEnvelope($this->sessionsPayload()))
            ->fail(new \RuntimeException('gone'));
        $screen = $this->loaded($transport);

        [$armed] = $screen->update(new KeyMsg(KeyType::Char, 'r'));
        [, $revokeCmd] = $this->typeWords($armed, 'revoke');
        $revoked = $this->runCmd($revokeCmd);
        self::assertInstanceOf(DeviceSessionRevokedMsg::class, $revoked);
        self::assertSame('DELETE', $transport->lastRequest()['method']);
        self::assertStringContainsString('/api/v1/auth/sessions/dev-1', $transport->lastRequest()['url'], 'the DELETE carries the selected row id');

        $retryScreen = $this->loaded($transport);
        [$armed] = $retryScreen->update(new KeyMsg(KeyType::Char, 'r'));
        [, $failCmd] = $this->typeWords($armed, 'revoke');
        $failed = $this->runCmd($failCmd);
        self::assertInstanceOf(DeviceSessionsFailedMsg::class, $failed);
        // The raw transport tail never crosses into display.
        self::assertStringContainsString('Could not reach the server', $failed->reason);
        self::assertStringNotContainsString('gone', $failed->reason);
    }

    public function testNotFoundRevokeSurfacesTheServerSentenceHonestly(): void
    {
        // Wire truth: DELETE answers 404 {error: "Session not found"} for an
        // unknown (or foreign-owned) id — a deliberate no-probe-oracle 404.
        // ApiError messages are intentional wire prose: the sentence surfaces.
        $transport = (new FakeTransport())
            ->json(200, $this->sessionsEnvelope($this->sessionsPayload()))
            ->json(404, ['error' => 'Session not found']);
        $screen = $this->loaded($transport);

        [$armed] = $screen->update(new KeyMsg(KeyType::Char, 'r'));
        [, $failCmd] = $this->typeWords($armed, 'revoke');
        $msg = $this->runCmd($failCmd);

        self::assertInstanceOf(DeviceSessionsFailedMsg::class, $msg);
        self::assertStringContainsString('Session not found', $msg->reason, 'the server error sentence rides the failed Msg — no silent swallow');
        self::assertSame(2, $transport->requestCount());
    }

    /**
     * [screens-006 lineage] The irreversible revoke is gated: a bare 'r' must
     * render the prompt and issue ZERO network requests until the confirm word
     * is typed.
     */
    public function testRevokeKeyArmsTheTypedConfirmGateWithoutTouchingTheServer(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->sessionsEnvelope($this->sessionsPayload()))
            ->raw(204, '');
        $screen = $this->loaded($transport);

        [$armed, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'r'));

        self::assertNull($cmd, 'arming must not fire the DELETE');
        self::assertCount(1, $transport->requests, 'only the initial load crossed the wire');
        $view = Ansi::strip($armed->view());
        self::assertStringContainsString("REVOKE sign-in device 'Living Room TV'", $view, 'the prompt names the snapshot row');
        self::assertStringContainsString("Type 'revoke' to confirm:", $view);
        self::assertStringContainsString('This action cannot be undone', $view);
    }

    /**
     * @return array{0: DeviceSessionsScreen, 1: ?\Closure}
     */
    private function typeWords(DeviceSessionsScreen $screen, string $word): array
    {
        $cmd = null;
        foreach (mb_str_split($word) as $rune) {
            [$screen, $cmd] = $screen->update(new KeyMsg(KeyType::Char, $rune));
        }

        return [$screen, $cmd];
    }

    public function testEscapeThroughTheRevokeGateDisarmsWithoutLeavingTheScreen(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->sessionsEnvelope($this->sessionsPayload()))
            ->raw(204, '');
        $screen = $this->loaded($transport);

        [$armed] = $screen->update(new KeyMsg(KeyType::Char, 'r'));
        [$after, $cmd] = $armed->update(new KeyMsg(KeyType::Escape));

        self::assertStringNotContainsString("Type 'revoke' to confirm", Ansi::strip($after->view()), 'the gate is closed');
        self::assertFalse($after->isLoading(), 'but the screen stays on the list — no busy frame, no pop');
        self::assertInstanceOf(ShowToastMsg::class, $cmd(), 'with a cancel toast');
        self::assertCount(1, $transport->requests, 'Escape never fired the DELETE');

        // ...and the keyboard is returned to the screen: Escape now pops.
        [, $backCmd] = $after->update(new KeyMsg(KeyType::Escape));
        self::assertInstanceOf(NavigateBackMsg::class, $backCmd(), 'disarmed, Escape routes back');
    }

    public function testWrongTypedWordKeepsTheGateArmedInertly(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->sessionsEnvelope($this->sessionsPayload()))
            ->raw(204, '');
        $screen = $this->loaded($transport);

        [$armed] = $screen->update(new KeyMsg(KeyType::Char, 'r'));
        [$wrong, $cmd] = $this->typeWords($armed, 'delete');

        self::assertNull($cmd);
        self::assertCount(1, $transport->requests, 'no DELETE for the wrong word');
        self::assertStringContainsString("confirm: de", Ansi::strip($wrong->view()), 'the gate echoes what was typed');
    }

    public function testRevokeGateFreezesAtSixCharsAgainstKeyRepeat(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->sessionsEnvelope($this->sessionsPayload()))
            ->raw(204, '');
        $screen = $this->loaded($transport);

        [$armed] = $screen->update(new KeyMsg(KeyType::Char, 'r'));
        // Hold the key past the buffer cap: a stuck rune stream must never grow
        // the prompt, and a near-miss word must never execute on overshoot.
        [$after, $cmd] = $this->typeWords($armed, 'revookxxxxx');

        self::assertNull($cmd, 'the frozen prefix never becomes the confirm word');
        self::assertCount(1, $transport->requests);
        $view = Ansi::strip($after->view());
        self::assertStringContainsString("confirm: revook", $view, 'the echo freezes at six characters');
        self::assertStringNotContainsString("confirm: revookx", $view, 'overshoot is dropped, never appended');
    }

    public function testConfirmedRevokeFlipsTheBusyFrameAndClosesTheGate(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->sessionsEnvelope($this->sessionsPayload()))
            ->raw(204, '');
        $screen = $this->loaded($transport);

        [$armed] = $screen->update(new KeyMsg(KeyType::Char, 'r'));

        // The real pin is the in-flight state right after confirm: executeRevoke
        // flips loading BEFORE the promise settles.
        [$inFlight, $cmd] = $this->typeWords($armed, 'revoke');

        self::assertNotNull($cmd);
        self::assertTrue($inFlight->isLoading(), 'execute flips the screen to loading');
        self::assertStringNotContainsString('REVOKE sign-in device', Ansi::strip($inFlight->view()), 'and closes the gate');

        [$stillBusy, $secondCmd] = $inFlight->update(new KeyMsg(KeyType::Char, 'r'));
        self::assertNull($secondCmd, 'in-flight busy guard keeps the irreversible action inert');
        self::assertStringNotContainsString(
            'REVOKE sign-in device',
            Ansi::strip($stillBusy->view()),
            'the re-press never opened the gate behind the spinner',
        );

        // The hazard the guard blocks: mid-flight 'r' ARMING the gate (a
        // stripped guard arms it invisibly under the spinner) so typing the
        // full confirm word dispatches a SECOND irreversible DELETE.
        [, $typedCmd] = $this->typeWords($stillBusy, 'revoke');
        self::assertNull($typedCmd, 'typing the full confirm word mid-flight dispatches nothing');

        $revoked = $this->runCmd($cmd);
        self::assertInstanceOf(DeviceSessionRevokedMsg::class, $revoked);
        self::assertSame(2, $transport->requestCount(), 'load + exactly one DELETE — the repeat found no second target');
    }

    public function testRevokedMsgToastsAndReReadsTheServerList(): void
    {
        $transport = (new FakeTransport())->json(200, $this->sessionsEnvelope([]));
        $screen = $this->screenWith($transport);

        [$after, $cmd] = $screen->update(new DeviceSessionRevokedMsg());
        self::assertNotSame($screen, $after);
        self::assertTrue($after->isLoading(), 'the re-read arms the spinner');

        $batch = $cmd();
        self::assertInstanceOf(BatchMsg::class, $batch);
        self::assertCount(2, $batch->cmds, 'toast + refetch ride one batch');
        self::assertInstanceOf(ShowToastMsg::class, ($batch->cmds[0])());
    }

    public function testRevokeDuringLoadingIsInertBusyGuard(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->sessionsEnvelope($this->sessionsPayload()))
            ->raw(204, '');
        // Fresh screen: loading=true, no rows landed yet — 'r' must not arm.
        $screen = $this->screenWith($transport);

        [$busy, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'r'));

        self::assertNull($cmd);
        self::assertStringNotContainsString(
            'REVOKE sign-in device',
            Ansi::strip($busy->view()),
            'no confirm prompt renders on the busy frame',
        );
        self::assertCount(0, $transport->requests, 'the gate never arms behind the spinner');

        // Whole-frame inertness: the full confirm word on the fresh busy frame
        // dispatches nothing either.
        [, $typedCmd] = $this->typeWords($busy, 'revoke');
        self::assertNull($typedCmd, 'typing the confirm word behind the spinner dispatches nothing');
        self::assertCount(0, $transport->requests, 'the word never reached the server');
    }

    public function testRevokeWithoutLoadedSessionsIsANoop(): void
    {
        $screen = $this->screenWith((new FakeTransport())->json(200, $this->sessionsEnvelope([])));

        [, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'r'));

        self::assertNull($cmd);
    }

    // ---- nested-drain tripwire (the M-CONSOLE-36 regression probe) ----------

    /**
     * Run the init command the way Program does — from a tick WHILE the loop
     * is pumping — and count how many times `run()` was entered. A nested
     * drain re-enters the shared loop (runCount 2+); a loop-agnostic AsyncCmd
     * closure never enters it (runCount 1).
     */
    public function testInitCommandNeverReEntersTheLoopRun(): void
    {
        $transport = (new FakeTransport())->json(200, $this->sessionsEnvelope($this->sessionsPayload()));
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

    // ---- entry points (acceptance: palette + settings reach the screen) -----

    public function testTheCommandPaletteCarriesTheDevicesAction(): void
    {
        $app = $this->appOnBrowse();
        $method = new ReflectionMethod(App::class, 'staticActions');

        $found = false;
        foreach ($method->invoke($app) as $action) {
            if ($action->msg instanceof OpenDeviceSessionsMsg) {
                $found = true;
                self::assertNotSame('', $action->label, 'the palette action carries its label');
            }
        }

        self::assertTrue($found, 'the command palette builds an action that sends OpenDeviceSessionsMsg');
    }

    public function testTheDevicesMsgTravelsAppDispatchToTheScreen(): void
    {
        $app = $this->appOnBrowse();

        [$next, $cmd] = $app->update(new OpenDeviceSessionsMsg());

        self::assertSame(Route::DeviceSessions, $next->route(), 'the palette/Settings msg lands on its own route');
        self::assertInstanceOf(DeviceSessionsScreen::class, $next->screen(), 'the dispatch pushes the devices screen');
        self::assertNotNull($cmd, 'the screen fetches on enter');
    }

    /**
     * An App on a single-frame stack built the AppDispatchMapTest way — direct
     * construction, no boot() side effects. FakeTransport is never invoked:
     * the init command is asserted to EXIST but is deliberately not executed.
     */
    private function appOnBrowse(): App
    {
        $api = new ApiClient('https://srv', new FakeTransport());

        return new App(
            new Config(servers: [new ServerEntry(id: 's1', label: 'Server', url: 'https://srv')], activeServerId: 's1'),
            new AuthStore($api, TokenStore::default()),
            $api,
            new LibrariesStore($api),
            new MediaStore($api),
            new PosterLoader(Mosaic::halfBlock()),
            [['route' => Route::Browse, 'screen' => $this->screenWith(new FakeTransport())]],
        );
    }

    // ---- harness (mirrors InviteLinksScreenTest) ------------------------------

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
            if ($msg instanceof \Throwable) {
                throw $msg;
            }

            return $msg instanceof Msg ? $msg : null;
        }

        return $result instanceof Msg ? $result : null;
    }

    // ---- [S-screens-34] memoised rows + windowed/clipped body -----------------

    /** @return list<array<string, mixed>> */
    private function longSessions(int $count): array
    {
        $rows = [];
        for ($i = 0; $i < $count; $i++) {
            $rows[] = [
                'id' => sprintf('ds-%d', $i),
                'current' => false,
                'created_at' => null,
                'last_used_at' => null,
                'device_type' => null,
                'device_name' => sprintf('Lib-%03d', $i),
            ];
        }

        return $rows;
    }

    private function loadedLong(): DeviceSessionsScreen
    {
        $screen = $this->screenWith((new FakeTransport())->json(200, $this->sessionsEnvelope([])));
        [$loaded] = $screen->update(new DeviceSessionsLoadedMsg($this->longSessions(60)));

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

    // ---- [S-screens-34] re-read invalidation is load-bearing ------------------

    public function testSecondListReReadRebuildsWindowedRows(): void
    {
        $screen = $this->loadedLong();
        $screen->view();
        $built = $screen->rowBuildCount();

        $fresh = [];
        for ($i = 0; $i < 60; $i++) {
            $fresh[] = [
                'id' => sprintf('ds-%d', $i),
                'current' => false,
                'created_at' => null,
                'last_used_at' => null,
                'device_type' => null,
                'device_name' => sprintf('Fresh-%03d', $i),
            ];
        }
        [$reloaded] = $screen->update(new DeviceSessionsLoadedMsg($fresh));
        $view = $reloaded->view();

        self::assertStringContainsString('▶ Fresh-000', $view, 'the re-read payload paints — a stale memo would keep the old rows');
        self::assertStringNotContainsString('Lib-013', $view, 'the superseded label is gone from the frame');
        self::assertSame($built + 14, $reloaded->rowBuildCount(), 'the re-read bumps the row version: exactly one rebuild pass over the 14-row window');

        $before = $reloaded->rowBuildCount();
        self::assertSame($view, $reloaded->view());
        self::assertSame($before, $reloaded->rowBuildCount(), 'the rebuilt window is memoised: further ticks build zero rows');
    }
}
