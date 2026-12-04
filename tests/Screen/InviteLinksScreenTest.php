<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Screen;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\Hub\HubClient;
use Phlix\Console\Config\TokenBundle;
use Phlix\Console\Msg\InviteLinkCreatedMsg;
use Phlix\Console\Msg\InviteLinkRevokedMsg;
use Phlix\Console\Msg\InviteLinksFailedMsg;
use Phlix\Console\Msg\InviteLinksLoadedMsg;
use Phlix\Console\Msg\NavigateBackMsg;
use Phlix\Console\Msg\ShowToastMsg;
use Phlix\Console\Screen\InviteLinksScreen;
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
 * M-CONSOLE-36 contract for InviteLinksScreen: hub work rides the OUTER
 * event loop as AsyncCmd messages. The screen must never re-enter
 * `Loop::run()`/`Loop::stop()` itself — Program::scheduleCmd() invokes these
 * closures inside the already-running global loop, and the shared
 * StreamSelectLoop has no re-entry guard (the nested drain's stop() kills
 * the app pump).
 *
 * CU-005 [review console__uxdesign C1] added the frame/render laws the first
 * cut never had (it shipped view() returning '') and moved every fixture onto
 * the hub's ACTUAL wire shapes: the list envelope is `{invite_links: [...]}`
 * (the old `inviteLinks` key was fabricated and parsed empty forever), rows
 * are `{id, url, permission, max_uses, use_count, ...}` — there is no `code`
 * key on the wire — and create resolves the server's flat 201 row instead of
 * the screen inventing an empty placeholder. [review w01L2console C1] added
 * the REQUEST direction those tests never observed: the create path is pinned
 * end-to-end (roster GET then POST) with the exact POST body, so a body the
 * hub would reject can no longer ride a body-blind canned 201 to a green
 * suite.
 */
final class InviteLinksScreenTest extends TestCase
{
    /** @return list<array<string, mixed>> invite-link rows (hub InviteLink::toPayload shape) */
    private function linksPayload(): array
    {
        return [
            ['id' => 'inv-1', 'url' => 'https://hub/accept-invite/ABCD', 'permission' => 'read', 'max_uses' => 5, 'use_count' => 0],
        ];
    }

    /** @param list<array<string, mixed>> $links */
    private function linksEnvelope(array $links): array
    {
        return ['invite_links' => $links];
    }

    /**
     * Hub roster rows as the hub actually sends them: ServerInfoDto::toPayload
     * is camelCase — `serverId` is the UUID createInvite must carry [review
     * w01L2console C1; estate SSOT phlix-hub src/Hub/ServerInfoDto.php, second
     * source phlix-ui src/api/invite-links.ts's `Server` interface].
     *
     * @return list<array<string, mixed>>
     */
    private function hubServers(int $count = 1): array
    {
        $rows = [];
        for ($i = 1; $i <= $count; $i++) {
            $rows[] = [
                'serverId' => "srv-$i",
                'serverName' => "Server $i",
                'status' => 'active',
                'libraryCount' => 3,
            ];
        }

        return $rows;
    }

    private function screenWith(FakeTransport $transport): InviteLinksScreen
    {
        $api = new ApiClient('https://srv', $transport);
        $api->setToken(new TokenBundle('access-1', 'refresh-1', 'Bearer', time() + 3600));

        return new InviteLinksScreen(new HubClient($api));
    }

    /** Drive init → the loaded Msg, then apply it. */
    private function loaded(FakeTransport $transport): InviteLinksScreen
    {
        $screen = $this->screenWith($transport);
        $msg = $this->runCmd($screen->init());
        self::assertInstanceOf(InviteLinksLoadedMsg::class, $msg);

        return $screen->update($msg)[0];
    }

    // ---- init / loading --------------------------------------------------

    public function testInitReturnsAnAsyncCmdRidingTheOuterLoop(): void
    {
        $transport = (new FakeTransport())->json(200, $this->linksEnvelope($this->linksPayload()));
        $screen = $this->screenWith($transport);

        $outcome = ($screen->init())();

        self::assertInstanceOf(AsyncCmd::class, $outcome, 'init must yield an AsyncCmd, not a drained value');

        $msg = $this->await($outcome->promise);
        self::assertInstanceOf(InviteLinksLoadedMsg::class, $msg);
        self::assertSame($this->linksPayload(), $msg->links);
        self::assertSame('GET', $transport->lastRequest()['method']);
        self::assertStringContainsString('/api/v1/me/invite-links', $transport->lastRequest()['url']);
    }

    public function testUpdateRoutesPayloadMsgsBackIntoTheModel(): void
    {
        // CU-005 clone-mutate law [review console__srphp M1]: payloads land on
        // a NEW model; the old in-place mutation (assertSame) is the bug.
        $screen = $this->screenWith((new FakeTransport())->json(200, $this->linksEnvelope([])));

        [$next, $cmd] = $screen->update(new InviteLinksLoadedMsg($this->linksPayload()));
        self::assertNotSame($screen, $next, 'the screen is immutable: a payload lands on a clone');
        self::assertNull($cmd);
        self::assertFalse($next->isLoading());
        self::assertNull($next->error());
        self::assertSame($this->linksPayload(), $next->items());

        [$afterFailed, $failedCmd] = $next->update(new InviteLinksFailedMsg('nope'));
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

        self::assertInstanceOf(InviteLinksFailedMsg::class, $msg);
        // M11 cure flip (console__copywriter M6): pre-fix, the raw transport
        // tail rode the NetworkError message into this display arm. Post-cure
        // the screen shows the curated network sentence; internals reach the
        // log surface only (ApiClientTest::testTransportFailureBecomesNetworkError).
        self::assertStringContainsString('Could not reach the server', $msg->reason);
        self::assertStringNotContainsString('boom', $msg->reason);
    }

    // ---- frame rendering (CU-005: the blank-view cure) ---------------------

    public function testViewRendersLoadingThenListWithCursorAndNeverABlankFrame(): void
    {
        $screen = $this->screenWith((new FakeTransport())->json(200, $this->linksEnvelope([])));
        self::assertStringContainsString('Loading invite links', $screen->view(), 'a fresh screen shows its spinner state, not a blank frame');

        [$loaded] = $screen->update(new InviteLinksLoadedMsg($this->linksPayload()));
        $view = $loaded->view();
        self::assertStringContainsString('Invite Links', $view);
        self::assertStringContainsString('https://hub/accept-invite/ABCD', $view, 'rows render the invite URL the hub actually sends');
        self::assertStringContainsString('0/5 used', $view, 'use counters ride the row');
        self::assertStringContainsString('▶', $view, 'the cursor renders on the selected row');
    }

    public function testViewDisclosesTheFailureSentenceAndTheEmptyState(): void
    {
        $screen = $this->screenWith((new FakeTransport())->json(200, $this->linksEnvelope([])));

        [$failed] = $screen->update(new InviteLinksFailedMsg('Could not reach the server.'));
        self::assertStringContainsString('Could not reach the server', $failed->view(), 'the swallow-the-error bug is dead: failures render');

        [$empty] = $screen->update(new InviteLinksLoadedMsg([]));
        self::assertStringContainsString('No invite links yet', $empty->view(), 'the empty state says so instead of vanishing');
    }

    public function testWindowSizeResizesTheFrame(): void
    {
        $screen = $this->screenWith((new FakeTransport())->json(200, $this->linksEnvelope([])));

        [$next, $cmd] = $screen->update(new WindowSizeMsg(120, 40));

        self::assertNotSame($screen, $next);
        self::assertNull($cmd);
        self::assertStringContainsString('Loading invite links', $next->view());
    }

    // ---- keyboard ----------------------------------------------------------

    public function testEscapeIsRoutedByKeyTypeNotRune(): void
    {
        // [review console__docmaint m4] the vendored KeyMsg carries rune '' for
        // Escape; the old rune-match arm was dead code. Escape must navigate
        // back off the frame on the TYPE alone.
        $screen = $this->screenWith((new FakeTransport())->json(200, $this->linksEnvelope([])));

        [, $cmd] = $screen->update(new KeyMsg(KeyType::Escape));
        self::assertNotNull($cmd);
        self::assertInstanceOf(NavigateBackMsg::class, $cmd());

        [, $qCmd] = $screen->update(new KeyMsg(KeyType::Char, 'q'));
        self::assertInstanceOf(NavigateBackMsg::class, $qCmd());
    }

    public function testArrowsMoveTheCursor(): void
    {
        // [review console__uxdesign C1] selectedIndex never moved at all in the
        // first cut — revoke always hit row 0 no matter where you looked.
        $transport = (new FakeTransport())->json(200, $this->linksEnvelope([]));
        [$screen] = $this->screenWith($transport)->update(new InviteLinksLoadedMsg([
            ['id' => 'inv-1', 'url' => 'https://hub/accept-invite/AAAA'],
            ['id' => 'inv-2', 'url' => 'https://hub/accept-invite/BBBB'],
        ]));

        [$down] = $screen->update(new KeyMsg(KeyType::Down));
        self::assertSame(1, $down->selectedIndex(), 'Down moves the cursor');

        [$up] = $down->update(new KeyMsg(KeyType::Up));
        self::assertSame(0, $up->selectedIndex(), 'Up moves it back');
    }

    // ---- create / revoke ---------------------------------------------------

    public function testCreateKeyReturnsAnAsyncCmdResolvingTheCreatedMsg(): void
    {
        // [review w01L2console C1] The hub's create endpoint REQUIRES a
        // non-empty `server_id` (400 missing_server_id without it) — the
        // first cut posted a fabricated `{label}` body and stayed green
        // because this test pinned only METHOD and URL against a body-blind
        // canned 201. The screen now resolves the target from
        // GET /api/v1/me/servers first, so the whole REQUEST DIRECTION is
        // pinned: both requests, their order, and the exact POST body.
        $created = ['id' => 'inv-9', 'url' => 'https://hub/accept-invite/WXYZ', 'permission' => 'read', 'max_uses' => 1, 'use_count' => 0];
        $transport = (new FakeTransport())
            ->json(200, ['servers' => $this->hubServers(1)])
            ->json(201, $created);
        $screen = $this->screenWith($transport);

        [, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'c'));
        self::assertNotNull($cmd);
        $outcome = $cmd();
        self::assertInstanceOf(AsyncCmd::class, $outcome);

        $msg = $this->await($outcome->promise);
        self::assertInstanceOf(InviteLinkCreatedMsg::class, $msg);
        self::assertSame($created, $msg->link, 'the created row crosses the boundary parsed');

        self::assertSame(2, $transport->requestCount(), 'create resolves the hub roster, then posts');
        self::assertSame('GET', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/me/servers', $transport->requestAt(0)['url']);
        self::assertSame('POST', $transport->lastRequest()['method']);
        self::assertStringContainsString('/api/v1/me/invite-links', $transport->lastRequest()['url']);
        self::assertSame(
            ['server_id' => 'srv-1'],
            json_decode($transport->lastRequest()['body'], true),
            'the POST body is exactly the hub-required shape — server_id, and no '
            . 'fabricated keys (label/expires_in_seconds never exist on this wire)',
        );
    }

    public function testCreateOnMultiServerHubFailsLoudAndNeverPosts(): void
    {
        // No per-invite server picker ships today, so a hub hosting several
        // servers is a fail-loud stop — never a silently guessed id.
        $transport = (new FakeTransport())->json(200, ['servers' => $this->hubServers(2)]);
        $screen = $this->screenWith($transport);

        [, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'c'));
        $outcome = $cmd();
        self::assertInstanceOf(AsyncCmd::class, $outcome);
        $msg = $this->await($outcome->promise);

        self::assertInstanceOf(InviteLinksFailedMsg::class, $msg);
        self::assertStringContainsString('2 servers', $msg->reason);
        self::assertStringContainsString('web portal', $msg->reason);
        self::assertSame(1, $transport->requestCount(), 'no POST may follow an ambiguous roster');
    }

    public function testCreateOnServerlessHubFailsLoudAndNeverPosts(): void
    {
        $transport = (new FakeTransport())->json(200, ['servers' => []]);
        $screen = $this->screenWith($transport);

        [, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'c'));
        $outcome = $cmd();
        self::assertInstanceOf(AsyncCmd::class, $outcome);
        $msg = $this->await($outcome->promise);

        self::assertInstanceOf(InviteLinksFailedMsg::class, $msg);
        self::assertStringContainsString('no servers registered', $msg->reason);
        self::assertSame(1, $transport->requestCount());
    }

    public function testCreateWithServerIdlessRowFailsLoudAndNeverPosts(): void
    {
        // A malformed roster row (no serverId) is the guessed-id trap itself.
        $transport = (new FakeTransport())->json(200, ['servers' => [['serverName' => 'ghost']]]);
        $screen = $this->screenWith($transport);

        [, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'c'));
        $outcome = $cmd();
        self::assertInstanceOf(AsyncCmd::class, $outcome);
        $msg = $this->await($outcome->promise);

        self::assertInstanceOf(InviteLinksFailedMsg::class, $msg);
        // [S-screens-26] the user-facing sentence no longer leaks the
        // wire field name; pin the loud plain-voice copy instead.
        self::assertStringContainsString('has not assigned a server id', $msg->reason);
        self::assertSame(1, $transport->requestCount());
    }

    public function testCreatedMsgToastsAndReReadsTheServerList(): void
    {
        $transport = (new FakeTransport())->json(200, $this->linksEnvelope([]));
        $screen = $this->screenWith($transport);

        [$after, $cmd] = $screen->update(new InviteLinkCreatedMsg(['id' => 'inv-9']));
        self::assertNotSame($screen, $after);
        self::assertTrue($after->isLoading(), 'the re-read arms the spinner');

        $batch = $cmd();
        self::assertInstanceOf(BatchMsg::class, $batch);
        self::assertCount(2, $batch->cmds, 'toast + refetch ride one batch');
        self::assertInstanceOf(ShowToastMsg::class, ($batch->cmds[0])());
    }

    public function testRevokedMsgToastsAndReReadsTheServerList(): void
    {
        $transport = (new FakeTransport())->json(200, $this->linksEnvelope([]));
        $screen = $this->screenWith($transport);

        [$after, $cmd] = $screen->update(new InviteLinkRevokedMsg());
        self::assertNotSame($screen, $after);
        self::assertTrue($after->isLoading());

        $batch = $cmd();
        self::assertInstanceOf(BatchMsg::class, $batch);
        self::assertCount(2, $batch->cmds, 'toast + refetch ride one batch');
        self::assertInstanceOf(ShowToastMsg::class, ($batch->cmds[0])());
    }

    public function testRevokeKeyResolvesTheRevokedMsgAndFailureMapsToFailedMsg(): void
    {
        // [phlix-console-screens-006] 'r' only ARMS the typed-confirm gate; the
        // DELETE fires once 'revoke' is spelled out.
        $transport = (new FakeTransport())
            ->json(200, $this->linksEnvelope($this->linksPayload()))
            ->raw(204, '') // hub DELETE answers 204 with NO body [review w01L2console m2]
            ->json(200, $this->linksEnvelope($this->linksPayload()))
            ->fail(new \RuntimeException('gone'));
        $screen = $this->loaded($transport);

        [$armed] = $screen->update(new KeyMsg(KeyType::Char, 'r'));
        [, $revokeCmd] = $this->typeWords($armed, 'revoke');
        $revoked = $this->runCmd($revokeCmd);
        self::assertInstanceOf(InviteLinkRevokedMsg::class, $revoked);
        self::assertSame('DELETE', $transport->lastRequest()['method']);
        self::assertStringContainsString('/api/v1/me/invite-links/inv-1', $transport->lastRequest()['url']);

        $retryScreen = $this->loaded($transport);
        [$armed] = $retryScreen->update(new KeyMsg(KeyType::Char, 'r'));
        [, $failCmd] = $this->typeWords($armed, 'revoke');
        $failed = $this->runCmd($failCmd);
        self::assertInstanceOf(InviteLinksFailedMsg::class, $failed);
        // M11 cure flip: raw revoke-failure tail no longer crosses into display.
        self::assertStringContainsString('Could not reach the server', $failed->reason);
        self::assertStringNotContainsString('gone', $failed->reason);
    }

    /**
     * [phlix-console-screens-006] The irreversible revoke is gated: a bare 'r'
     * must render the donor prompt and issue ZERO network requests until the
     * confirm word is typed.
     */
    public function testRevokeKeyArmsTheTypedConfirmGateWithoutTouchingTheHub(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->linksEnvelope($this->linksPayload()))
            ->raw(204, '');
        $screen = $this->loaded($transport);

        [$armed, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'r'));

        self::assertNull($cmd, 'arming must not fire the DELETE');
        self::assertCount(1, $transport->requests, 'only the initial load crossed the wire');
        $view = Ansi::strip($armed->view());
        self::assertStringContainsString("REVOKE invite link 'https://hub/accept-invite/ABCD'", $view, 'the prompt names the snapshot row');
        self::assertStringContainsString("Type 'revoke' to confirm:", $view);
        self::assertStringContainsString('This action cannot be undone', $view);
    }

    /**
     * @return array{0: \Phlix\Console\Screen\InviteLinksScreen, 1: ?\Closure}
     */
    private function typeWords(\Phlix\Console\Screen\InviteLinksScreen $screen, string $word): array
    {
        $cmd = null;
        foreach (mb_str_split($word) as $rune) {
            [$screen, $cmd] = $screen->update(new KeyMsg(KeyType::Char, $rune));
        }

        return [$screen, $cmd];
    }

    public function testEscapeThroughTheInviteRevokeGateDisarmsWithoutLeavingTheScreen(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->linksEnvelope($this->linksPayload()))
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

    public function testWrongTypedWordKeepsTheInviteGateArmedInertly(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->linksEnvelope($this->linksPayload()))
            ->raw(204, '');
        $screen = $this->loaded($transport);

        [$armed] = $screen->update(new KeyMsg(KeyType::Char, 'r'));
        [$wrong, $cmd] = $this->typeWords($armed, 'delete');

        self::assertNull($cmd);
        self::assertCount(1, $transport->requests, 'no DELETE for the wrong word');
        self::assertStringContainsString("confirm: de", Ansi::strip($wrong->view()), 'the gate echoes what was typed');
    }

    public function testInviteRevokeGateFreezesAtSixCharsAgainstKeyRepeat(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->linksEnvelope($this->linksPayload()))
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

    public function testConfirmedInviteRevokeFlipsTheBusyFrameAndClosesTheGate(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->linksEnvelope($this->linksPayload()))
            ->raw(204, '');
        $screen = $this->loaded($transport);

        [$armed] = $screen->update(new KeyMsg(KeyType::Char, 'r'));

        // Busy guard while armed-with-spinner impossible; the real pin is the
        // in-flight state right after confirm: executeRevoke flips loading
        // BEFORE the promise settles.
        [$inFlight, $cmd] = $this->typeWords($armed, 'revoke');

        self::assertNotNull($cmd);
        self::assertTrue($inFlight->isLoading(), 'execute flips the screen to loading');
        self::assertStringNotContainsString('REVOKE invite link', Ansi::strip($inFlight->view()), 'and closes the gate');

        [$stillBusy, $secondCmd] = $inFlight->update(new KeyMsg(KeyType::Char, 'r'));
        self::assertNull($secondCmd, 'in-flight busy guard keeps the irreversible action inert');
        self::assertStringNotContainsString(
            'REVOKE invite link',
            Ansi::strip($stillBusy->view()),
            'the re-press never opened the gate behind the spinner',
        );

        // The hazard the guard blocks: mid-flight 'r' ARMING the gate (a
        // stripped guard arms it invisibly under the spinner) so typing the
        // full confirm word dispatches a SECOND irreversible DELETE. The whole
        // word on the busy frame must stay inert — this leg convicts the guard.
        [, $typedCmd] = $this->typeWords($stillBusy, 'revoke');
        self::assertNull($typedCmd, 'typing the full confirm word mid-flight dispatches nothing');

        $revoked = $this->runCmd($cmd);
        self::assertInstanceOf(InviteLinkRevokedMsg::class, $revoked);
        self::assertSame(2, $transport->requestCount(), 'load + exactly one DELETE — the repeat found no second target');
    }

    public function testRevokeDuringLoadingIsInertBusyGuard(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->linksEnvelope($this->linksPayload()))
            ->raw(204, '');
        // Fresh screen: loading=true, no rows landed yet — 'r' must not arm.
        $screen = $this->screenWith($transport);

        [$busy, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'r'));

        self::assertNull($cmd);
        self::assertStringNotContainsString(
            'REVOKE invite link',
            Ansi::strip($busy->view()),
            'no confirm prompt renders on the busy frame',
        );
        self::assertCount(0, $transport->requests, 'the gate never arms behind the spinner');

        // Whole-frame inertness: the full confirm word on the fresh busy frame
        // dispatches nothing either (guard-strip conviction rides the rows the
        // in-flight pin above carries; this leg pins the prompt-free frame).
        [, $typedCmd] = $this->typeWords($busy, 'revoke');
        self::assertNull($typedCmd, 'typing the confirm word behind the spinner dispatches nothing');
        self::assertCount(0, $transport->requests, 'the word never reached the hub');
    }

    public function testRevokeWithoutLoadedLinksIsANoop(): void
    {
        $screen = $this->screenWith((new FakeTransport())->json(200, $this->linksEnvelope([])));

        [, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'r'));

        self::assertNull($cmd);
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
        $transport = (new FakeTransport())->json(200, $this->linksEnvelope($this->linksPayload()));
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
    private function longLinks(int $count): array
    {
        $rows = [];
        for ($i = 0; $i < $count; $i++) {
            $rows[] = ['id' => sprintf('il-%d', $i), 'url' => sprintf('https://hub/invite/Lib-%03d', $i), 'permission' => 'read', 'use_count' => 1, 'max_uses' => 10];
        }

        return $rows;
    }

    private function loadedLong(): InviteLinksScreen
    {
        $screen = $this->screenWith((new FakeTransport())->json(200, $this->linksEnvelope([])));
        [$loaded] = $screen->update(new InviteLinksLoadedMsg($this->longLinks(60)));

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
        self::assertStringContainsString('▶ https://hub/invite/Lib-000', $view);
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


    // ---- [S-screens-34 fix1 / MAJOR-1] re-read invalidation is load-bearing ----

    public function testSecondListReReadRebuildsWindowedRows(): void
    {
        $screen = $this->loadedLong();
        $screen->view();
        $built = $screen->rowBuildCount();

        $fresh = [];
        for ($i = 0; $i < 60; $i++) {
            $fresh[] = ['id' => sprintf('il-%d', $i), 'url' => sprintf('https://hub/invite/Fresh-%03d', $i), 'permission' => 'read', 'use_count' => 1, 'max_uses' => 10];
        }
        [$reloaded] = $screen->update(new InviteLinksLoadedMsg($fresh));
        $view = $reloaded->view();

        self::assertStringContainsString('▶ https://hub/invite/Fresh-000', $view, 'the re-read payload paints — a stale memo would keep the old rows');
        self::assertStringNotContainsString('invite/Lib-013', $view, 'the superseded label is gone from the frame');
        self::assertSame($built + 14, $reloaded->rowBuildCount(), 'the re-read bumps the row version: exactly one rebuild pass over the 14-row window');

        $before = $reloaded->rowBuildCount();
        self::assertSame($view, $reloaded->view());
        self::assertSame($before, $reloaded->rowBuildCount(), 'the rebuilt window is memoised: further ticks build zero rows');
    }
}
