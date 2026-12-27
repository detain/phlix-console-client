<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Unit\Api\SyncPlay;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\Dto\SyncPlayPlaybackCommand;
use Phlix\Console\Api\Dto\SyncPlayUser;
use Phlix\Shared\Relay\SyncPlayDialect;
use Phlix\Console\Api\SyncPlay\SyncPlayService;
use Phlix\Console\I18n\Lang;
use Phlix\Console\I18n\SyncPlayErrors;
use Phlix\Console\Tests\Api\FakeClockLoop;
use Phlix\Console\Tests\Api\FakeTransport;
use Phlix\Console\Tests\Api\RecordingConnection;
use PHPUnit\Framework\TestCase;
use Workerman\Connection\AsyncTcpConnection;

/**
 * Tests the SyncPlayService callback registration and invocation, plus the
 * C6 reconnect ladder (capped 1s×2ⁿ dialing, budget resets, cancellation
 * and stale-socket guards) driven through the injected loop seam.
 */
final class SyncPlayServiceTest extends TestCase
{
    // ------------------------------------------------------------------
    // S-playback-15 (finding phlix-console-playback-010): receive dispatch is
    // proven on the path production actually walks.
    //
    // The pre-step versions of these pins pulled the private callback
    // properties via ReflectionProperty (or invoked handleMessage directly
    // with a hand-rolled json_encode frame) and asserted that "the callback
    // fires when called" — a tautology that stayed green even if the whole
    // `case SyncPlayDialect::TYPE_PLAYBACK_PLAY` arm or the socket's onMessage
    // dispatch line itself were deleted. Every test below ingests a REAL
    // encoded envelope (built with Framing::frame, the same builder the send
    // side uses) through the connected socket's own onMessage closure — the
    // exact wiring the service installs on the live connection — so decode,
    // the Framing::validateEnvelope gate, the dispatch switch, the handler,
    // and the subscriber callback all execute for every assertion: deleting
    // any dispatch arm reddens the pin that names its type.
    // ------------------------------------------------------------------

    public function testInboundPlayFrameDispatchesToThePlaybackCommandCallback(): void
    {
        $harness = $this->createLadderHarness();
        $harness['join']();
        /** @var RecordingConnection $conn */
        $conn = $harness['connections'][0];
        $onConnect = $conn->onWebSocketConnect;
        $onMessage = $conn->onMessage;
        self::assertIsCallable($onConnect, 'dialing must install the connect handler');
        self::assertIsCallable($onMessage, 'dialing must install the message handler');
        $onConnect($conn);

        /** @var list<SyncPlayPlaybackCommand> $commands */
        $commands = [];
        $harness['service']->onPlaybackCommand(static function (SyncPlayPlaybackCommand $command) use (&$commands): void {
            $commands[] = $command;
        });

        $onMessage($conn, \Phlix\Console\Api\SyncPlay\Framing::frame(SyncPlayDialect::TYPE_PLAYBACK_PLAY, [
            'group_id' => 'sp_cca927fbf4ba11f9',
            'member_id' => 'member_peer',
            'position' => 42_000,
            'server_time' => 1_788_300_111_000,
        ]));

        self::assertCount(1, $commands, 'a peer PLAY frame reaches the subscriber through decode -> gate -> dispatch');
        self::assertSame('play', $commands[0]->type, 'the envelope type maps to the DTO verb');
        self::assertSame(42_000, $commands[0]->position);
        self::assertSame('member_peer', $commands[0]->memberId);
    }

    public function testInboundPauseFrameDispatchesToThePlaybackCommandCallback(): void
    {
        $harness = $this->createLadderHarness();
        $harness['join']();
        /** @var RecordingConnection $conn */
        $conn = $harness['connections'][0];
        $onConnect = $conn->onWebSocketConnect;
        $onMessage = $conn->onMessage;
        self::assertIsCallable($onConnect);
        self::assertIsCallable($onMessage);
        $onConnect($conn);

        /** @var list<SyncPlayPlaybackCommand> $commands */
        $commands = [];
        $harness['service']->onPlaybackCommand(static function (SyncPlayPlaybackCommand $command) use (&$commands): void {
            $commands[] = $command;
        });

        $onMessage($conn, \Phlix\Console\Api\SyncPlay\Framing::frame(SyncPlayDialect::TYPE_PLAYBACK_PAUSE, [
            'group_id' => 'sp_cca927fbf4ba11f9',
            'member_id' => 'member_peer',
            'position' => 7_000,
            'server_time' => 1_788_300_111_000,
        ]));

        self::assertCount(1, $commands, 'a peer PAUSE frame reaches the subscriber through the real receive path');
        self::assertSame('pause', $commands[0]->type, 'the PAUSE arm dispatches the pause verb, never the play default');
        self::assertSame(7_000, $commands[0]->position);
    }

    public function testInboundSeekFrameDispatchesTargetPositionToThePlaybackCommandCallback(): void
    {
        $harness = $this->createLadderHarness();
        $harness['join']();
        /** @var RecordingConnection $conn */
        $conn = $harness['connections'][0];
        $onConnect = $conn->onWebSocketConnect;
        $onMessage = $conn->onMessage;
        self::assertIsCallable($onConnect);
        self::assertIsCallable($onMessage);
        $onConnect($conn);

        /** @var list<SyncPlayPlaybackCommand> $commands */
        $commands = [];
        $harness['service']->onPlaybackCommand(static function (SyncPlayPlaybackCommand $command) use (&$commands): void {
            $commands[] = $command;
        });

        // The wire seek leg names its target to_position — the DTO's
        // position ?? to_position parse is part of what the framed
        // ingestion proves here (a hand-invoked closure never exercised it).
        $onMessage($conn, \Phlix\Console\Api\SyncPlay\Framing::frame(SyncPlayDialect::TYPE_PLAYBACK_SEEK, [
            'group_id' => 'sp_cca927fbf4ba11f9',
            'member_id' => 'member_peer',
            'to_position' => 25_000,
            'server_time' => 1_788_300_111_000,
        ]));

        self::assertCount(1, $commands, 'a peer SEEK frame reaches the subscriber through the real receive path');
        self::assertSame('seek', $commands[0]->type);
        self::assertSame(25_000, $commands[0]->position, 'the seek target is parsed at the DTO boundary');
    }

    public function testInboundHostElectFrameDispatchesToTheHostChangedCallback(): void
    {
        $harness = $this->createLadderHarness();
        $harness['join']();
        /** @var RecordingConnection $conn */
        $conn = $harness['connections'][0];
        $onConnect = $conn->onWebSocketConnect;
        $onMessage = $conn->onMessage;
        self::assertIsCallable($onConnect);
        self::assertIsCallable($onMessage);
        $onConnect($conn);

        /** @var list<string> $hosts */
        $hosts = [];
        $harness['service']->onHostChanged(static function (string $newHostId) use (&$hosts): void {
            $hosts[] = $newHostId;
        });

        $onMessage($conn, \Phlix\Console\Api\SyncPlay\Framing::frame(SyncPlayDialect::TYPE_HOST_ELECT, [
            'group_id' => 'sp_cca927fbf4ba11f9',
            'elected_id' => 'member_peer',
        ]));

        self::assertSame(['member_peer'], $hosts, 'the HOST_ELECT arm delivers the elected id through the real receive path');
        self::assertFalse($harness['service']->isHost(), 'electing a peer does not make this connection the host');
    }

    public function testInboundErrorFrameDispatchesToTheErrorCallback(): void
    {
        $harness = $this->createLadderHarness();
        $harness['join']();
        /** @var RecordingConnection $conn */
        $conn = $harness['connections'][0];
        $onConnect = $conn->onWebSocketConnect;
        $onMessage = $conn->onMessage;
        self::assertIsCallable($onConnect);
        self::assertIsCallable($onMessage);
        $onConnect($conn);

        $onMessage($conn, \Phlix\Console\Api\SyncPlay\Framing::frame(SyncPlayDialect::TYPE_ERROR, [
            'group_id' => 'sp_cca927fbf4ba11f9',
            'error_code' => 'NOT_HOST',
            'message' => 'Only the host may do that',
        ]));

        self::assertSame(['NOT_HOST'], $harness['errorCodes'], 'the ERROR arm reaches the subscriber with the wire error_code');
        self::assertSame(['Only the host may do that'], $harness['errorMessages']);
    }

    public function testInboundMemberInfoFrameDispatchesToTheMemberJoinedCallback(): void
    {
        $harness = $this->createLadderHarness();
        $harness['join']();
        /** @var RecordingConnection $conn */
        $conn = $harness['connections'][0];
        $onConnect = $conn->onWebSocketConnect;
        $onMessage = $conn->onMessage;
        self::assertIsCallable($onConnect);
        self::assertIsCallable($onMessage);
        $onConnect($conn);

        /** @var list<SyncPlayUser> $joined */
        $joined = [];
        $harness['service']->onMemberJoined(static function (SyncPlayUser $user) use (&$joined): void {
            $joined[] = $user;
        });

        $onMessage($conn, \Phlix\Console\Api\SyncPlay\Framing::frame(SyncPlayDialect::TYPE_INFO, [
            'group_id' => 'sp_cca927fbf4ba11f9',
            'member_id' => 'member_guest',
            'member_name' => 'Guest',
        ]));

        self::assertCount(1, $joined, 'the INFO arm builds the join DTO and dispatches it');
        self::assertSame('member_guest', $joined[0]->sessionId);
        self::assertSame('Guest', $joined[0]->displayName);
    }

    public function testGroupStateRosterShrinkDispatchesToTheMemberLeftCallback(): void
    {
        $harness = $this->createLadderHarness();
        $harness['join']();
        /** @var RecordingConnection $conn */
        $conn = $harness['connections'][0];
        $onConnect = $conn->onWebSocketConnect;
        $onMessage = $conn->onMessage;
        self::assertIsCallable($onConnect);
        self::assertIsCallable($onMessage);
        $onConnect($conn);

        /** @var list<string> $left */
        $left = [];
        $harness['service']->onMemberLeft(static function (string $memberId) use (&$left): void {
            $left[] = $memberId;
        });

        $state = static fn (array $members): string => \Phlix\Console\Api\SyncPlay\Framing::frame(SyncPlayDialect::TYPE_GROUP_STATE, [
            'group' => [
                'host_id' => 'member_host',
                'members' => $members,
            ],
        ]);

        $onMessage($conn, $state([
            ['id' => 'member_host', 'name' => 'Host One', 'is_host' => true],
            ['id' => 'member_guest', 'name' => 'Guest', 'is_host' => false],
        ]));
        self::assertSame([], $left, 'a first-seen roster observes no departures');

        $onMessage($conn, $state([
            ['id' => 'member_host', 'name' => 'Host One', 'is_host' => true],
        ]));
        self::assertSame(['member_guest'], $left, 'the wire has no member-left frame: the GROUP_STATE roster diff is the dispatch');
    }

    public function testSocketTeardownDispatchesToTheDisconnectCallback(): void
    {
        // The old pin invoked the private closure with a hand-picked bool.
        // This drives the socket's own onClose wiring (the Workerman-arity
        // call the harness documents), so the teardown path — hygiene first,
        // subscriber second — is what is actually asserted.
        $harness = $this->createLadderHarness();
        $harness['join']();
        $harness['closeLive']();

        self::assertSame([false], $harness['disconnects'], 'an unscheduled drop echoes exactly one wasReconnecting=false disconnect');
    }

    // ---- C6 reconnect ladder (fake-clock pins) ------------------------------

    public function testLadderDoublesExactDelaysAndExhaustsLoudAfterFiveRungs(): void
    {
        $harness = $this->createLadderHarness();
        $harness['join']();

        $harness['closeLive']();
        for ($rung = 1; $rung <= 5; $rung++) {
            self::assertSame(
                1,
                $harness['clock']->pendingOneShotCount(),
                sprintf('exactly one rung may be armed at a time (before firing rung %d)', $rung),
            );
            self::assertSame($rung, count($harness['connections']), 'firing the previous rung dialed the next socket');
            $harness['clock']->fireNextOneShot();
            $harness['closeLive']();
        }

        self::assertSame([1.0, 2.0, 4.0, 8.0, 16.0], $harness['clock']->oneShotDelays, 'ladder must double from 1.0s: 1s, 2s, 4s, 8s, 16s');
        self::assertSame(6, count($harness['connections']), 'initial dial plus five ladder dials');
        self::assertSame(0, $harness['clock']->pendingOneShotCount(), 'exhaustion arms no sixth rung');
        self::assertSame([], $harness['clock']->cancelledDelays, 'the natural ladder never cancels a timer');
        self::assertSame(['reconnect_exhausted'], $harness['errorCodes'], 'the terminal state must surface exactly one loud error');
        self::assertSame(
            sprintf('SyncPlay reconnect stopped after %d failed attempts', SyncPlayService::MAX_RECONNECT_ATTEMPTS),
            $harness['errorMessages'][0],
        );
    }

    public function testSuccessfulReconnectResetsTheBudgetSoTheNextLadderStartsAtOneSecond(): void
    {
        $harness = $this->createLadderHarness();
        $harness['join']();

        $harness['closeLive']();
        $harness['clock']->fireNextOneShot();
        $harness['closeLive']();
        $harness['clock']->fireNextOneShot();

        // Second ladder dial succeeds: onWebSocketConnect resets reconnecting/attempts.
        self::assertSame(3, count($harness['connections']));
        $successSocket = $harness['connections'][2];
        $onConnect = $successSocket->onWebSocketConnect;
        self::assertIsCallable($onConnect);
        $onConnect($successSocket);

        $harness['closeLive']();

        self::assertSame([1.0, 2.0, 1.0], $harness['clock']->oneShotDelays, 'a success resets the ladder — the next failure waits 1.0s again');
        // The surface contract of the three closes: first drop (not yet
        // reconnecting), ladder-dial drop (reconnecting), post-success drop
        // (budget was reset, so again "not reconnecting" at echo time).
        self::assertSame([false, true, false], $harness['disconnects']);
    }

    public function testRejoinCancelsTheArmedRungAndRefusesTheCancelledCallback(): void
    {
        $harness = $this->createLadderHarness();
        $harness['join']();
        $harness['closeLive']();

        /** @var \Closure $armedCallback */
        $armedCallback = $harness['clock']->pendingOneShots[0]->getCallback();

        $harness['join']();

        self::assertSame([1.0], $harness['clock']->cancelledDelays, 'a fresh join cancels the outstanding rung');
        self::assertSame([1.0], $harness['clock']->oneShotDelays, 'the rejoin itself arms nothing — the new socket has not dropped yet');
        self::assertSame(2, count($harness['connections']), 'the rejoin dialed exactly one new socket');
        // [S-playback-06] A dropped socket is now detached at onClose: its
        // handlers are silenced and close() is called, so a late echo from the
        // abandoned socket can never flip live state. The replacement dial had
        // no drop yet, so it stays un-closed.
        self::assertSame(1, $harness['connections'][0]->closeCalls);
        self::assertSame(0, $harness['connections'][1]->closeCalls);

        // A stale fire of the cancelled rung must dial nothing: the budget was
        // reset, so the rung's `reconnecting === false` guard turns it away.
        $armedCallback();

        self::assertSame(2, count($harness['connections']), 'the cancelled rung dialed nothing');
        self::assertSame([1.0], $harness['clock']->oneShotDelays, 'the cancelled rung armed nothing');
        self::assertSame(0, $harness['clock']->pendingOneShotCount());

        // The new join owns a brand-new budget: its first drop waits 1.0s again.
        $harness['closeLive']();

        self::assertSame([1.0, 1.0], $harness['clock']->oneShotDelays, 'the fresh join restarted the ladder at 1.0s');
        self::assertSame(1, $harness['clock']->pendingOneShotCount());
        self::assertSame([false, false], $harness['disconnects'], 'both drops echoed while not reconnecting');
    }

    public function testIntentionalLeaveFromConnectedRoomSilencesAndClosesTheSocket(): void
    {
        $harness = $this->createLadderHarness();
        $harness['join']();

        $socket = $harness['connections'][0];
        $onConnect = $socket->onWebSocketConnect;
        self::assertIsCallable($onConnect);
        $onConnect($socket);

        self::assertSame([30.0, 5.0], $harness['clock']->periodicDelays, 'connecting arms the 30s time-sync ping and the 5s position report [S-console-once-32]');

        $harness['service']->leaveRoom();

        self::assertSame([30.0, 5.0], $harness['clock']->cancelledDelays, 'leave cancels the ping and the position report; no rung exists to cancel [S-console-once-32]');
        self::assertSame(0, $harness['clock']->pendingOneShotCount());
        self::assertSame([], $harness['clock']->pendingPeriodics);
        self::assertNull($socket->onClose, 'the departing socket is silenced — its echoes must not resurrect the ladder');
        self::assertNull($socket->onError);
        self::assertNull($socket->onMessage);
        self::assertSame(1, $socket->closeCalls, 'leave closes the current socket explicitly');
        $leave = json_decode($socket->sent[1] ?? '', true);
        self::assertSame(
            SyncPlayDialect::TYPE_GROUP_LEAVE,
            $leave['type'] ?? null,
            'a goodbye frame precedes the goodbye'
        );
        self::assertSame('sp_cca927fbf4ba11f9', $leave['group_id'] ?? null);
        self::assertFalse($harness['service']->isInRoom());
        self::assertSame([], $harness['errorCodes'], 'a goodbye must never surface an error');
        self::assertSame([], $harness['disconnects'], 'an intentional leave surfaces no disconnect');
    }

    public function testIntentionalLeaveWhileRungArmedCancelsLadderAndLeavesEchoesInert(): void
    {
        $harness = $this->createLadderHarness();
        $harness['join']();

        $socket = $harness['connections'][0];
        $onConnect = $socket->onWebSocketConnect;
        self::assertIsCallable($onConnect);
        $onConnect($socket);

        $staleClose = $socket->onClose;
        self::assertIsCallable($staleClose, 'the live socket carries a close handler before the drop');

        $harness['closeLive']();
        self::assertSame(1, $harness['clock']->pendingOneShotCount(), 'the dropped socket armed exactly one reconnect rung');
        /** @var \Closure $armedCallback */
        $armedCallback = $harness['clock']->pendingOneShots[0]->getCallback();
        self::assertSame(1, $socket->closeCalls, 'the drop detaches the abandoned socket [S-playback-06]');
        self::assertNull($socket->onClose, 'the drop silences the abandoned socket handlers');

        $harness['service']->leaveRoom();

        self::assertSame([1.0, 30.0, 5.0], $harness['clock']->cancelledDelays, 'leave cancels the armed ladder rung, the ping timer, and the position report [S-console-once-32]');
        self::assertSame(0, $harness['clock']->pendingOneShotCount());
        self::assertSame([], $harness['clock']->pendingPeriodics);
        self::assertFalse($harness['service']->isInRoom());
        self::assertSame([], $harness['errorCodes'], 'a goodbye must never surface an error');
        self::assertSame([false], $harness['disconnects'], 'only the accidental drop echoed, before the leave');

        // [S-playback-06] The drop already silenced this socket's handlers;
        // the captured pre-drop echo must still be inert — the rung's
        // session-null guard and onClose's identity guard are the belt that
        // keeps a left room dead instead of resurrecting a reconnect.
        $armedCallback();
        $staleClose($socket);

        self::assertSame(1, count($harness['connections']), 'neither the cancelled rung nor the echo dialed anything');
        self::assertSame([1.0], $harness['clock']->oneShotDelays, 'neither the cancelled rung nor the echo armed anything');
        self::assertSame([false], $harness['disconnects'], 'the abandoned socket echo surfaces no further disconnect');
    }

    public function testStaleSocketCallbacksCannotReArmTheLadder(): void
    {
        $harness = $this->createLadderHarness();
        $harness['join']();
        $stale = $harness['connections'][0];

        // Capture the live handlers BEFORE the drop: [S-playback-06] the drop
        // now silences the abandoned socket itself, so the only way to prove
        // the identity guard is to invoke what the drop superseded.
        $staleClose = $stale->onClose;
        self::assertIsCallable($staleClose);
        $staleError = $stale->onError;
        self::assertIsCallable($staleError);

        $harness['closeLive']();
        $harness['clock']->fireNextOneShot();

        // The replacement dial left wsConnection on the NEW socket; the stale
        // one is silenced, detached, and its captured handlers must be inert.
        self::assertNull($stale->onClose, 'the drop silenced the abandoned socket');
        self::assertSame(1, $stale->closeCalls, 'the drop closed the abandoned socket [S-playback-06]');
        $staleClose($stale);
        $staleError($stale, AsyncTcpConnection::CONNECT_FAIL, 'stale socket echo');

        self::assertSame(2, count($harness['connections']), 'a stale echo dials nothing');
        self::assertSame([1.0], $harness['clock']->oneShotDelays, 'a stale echo arms nothing');
        self::assertSame([false], $harness['disconnects'], 'only the genuine first drop echoed');
        self::assertSame([], $harness['errorCodes'], 'a stale echo surfaces no websocket_error');

        // The live socket still drives the ladder normally.
        $harness['closeLive']();

        self::assertSame([1.0, 2.0], $harness['clock']->oneShotDelays, 'the identity guard must not mute the live socket');
        self::assertSame([false, true], $harness['disconnects'], 'the live drop echoes with reconnecting=true');
    }

    public function testExhaustionTearsDownTimersAndSurfacesTerminalStateUntilRejoin(): void
    {
        $harness = $this->createLadderHarness();
        $harness['join']();

        $socket = $harness['connections'][0];
        $onConnect = $socket->onWebSocketConnect;
        self::assertIsCallable($onConnect);
        $onConnect($socket);
        self::assertSame([30.0, 5.0], $harness['clock']->periodicDelays, 'a live connection arms the 30s time-sync ping and the 5s position report [S-console-once-32]');

        $harness['closeLive']();
        for ($rung = 1; $rung <= 5; $rung++) {
            $harness['clock']->fireNextOneShot();
            $harness['closeLive']();
        }

        self::assertSame(['reconnect_exhausted'], $harness['errorCodes']);
        self::assertSame(
            [30.0, 5.0],
            $harness['clock']->cancelledDelays,
            'exhaustion tears the client down — the ping and position report timers are cancelled, never left armed forever [S-playback-06][S-console-once-32]',
        );
        self::assertSame([], $harness['clock']->pendingPeriodics, 'no timer survives a dead ladder');
        self::assertSame(0, $harness['clock']->pendingOneShotCount(), 'exhaustion arms no sixth rung');
        self::assertSame(
            1,
            $harness['connections'][5]->closeCalls,
            'the final dropped socket was detached by its own onClose',
        );
        self::assertFalse(
            $harness['service']->isInRoom(),
            'exhaustion is FINAL: the dead ladder walks the room down through the same door a manual leave uses, so the Player overlay gate (isInRoom) clears instead of lying forever [S-console-once-39 — was pinned as stays-in-room]',
        );
        self::assertSame(
            Lang::t('syncplay.status_not_in_group'),
            $harness['service']->getSyncStatus(),
            'a dead ladder reads not-in-group once the session is gone — the terminal state, not a silent lie [S-console-once-39; previously pinned as status_reconnect_failed]',
        );
        self::assertNotSame(
            Lang::t('syncplay.status_connecting'),
            $harness['service']->getSyncStatus(),
            'a dead ladder must never render Connecting… forever [phlix-console-playback-017]',
        );
        self::assertSame(
            [false, true, true, true, true, true, true],
            $harness['disconnects'],
            'six drop echoes plus the terminal exhaustion echo (true): the screen sees a FINAL disconnect, never a dangling Reconnecting badge [S-console-once-39 — the 7th echo did not exist pre-fix]',
        );
        $leave = $harness['transport']->lastRequest();
        self::assertNotNull($leave, 'the ladder death must record a request at all');
        self::assertSame('POST', $leave['method'], 'exhaustion carries the REST goodbye itself [S-console-once-39]');
        self::assertStringEndsWith(
            '/api/v1/syncplay/groups/sp_cca927fbf4ba11f9/leave',
            $leave['url'],
            'the no-ghost-members duty [S-playback-16] now rides the exhaustion door: no later leaveRoom() can reach it once the session is cleared',
        );

        // A rejoin owns a brand-new ladder: the terminal badge clears and the
        // budget restarts at 1.0s.
        $harness['join']();

        self::assertSame(
            Lang::t('syncplay.status_connecting'),
            $harness['service']->getSyncStatus(),
            'a fresh dial clears the terminal state',
        );
        $harness['closeLive']();
        self::assertSame(
            [1.0, 2.0, 4.0, 8.0, 16.0, 1.0],
            $harness['clock']->oneShotDelays,
            'the rejoin restarts the ladder at its first rung',
        );
    }

    public function testLiveLadderStatusDistinguishesReconnectingFromInitialDial(): void
    {
        $harness = $this->createLadderHarness();
        $harness['join']();

        self::assertSame(
            Lang::t('syncplay.status_connecting'),
            $harness['service']->getSyncStatus(),
            'the very first dial still reads Connecting',
        );

        $harness['closeLive']();

        self::assertSame(
            Lang::t('syncplay.status_reconnecting'),
            $harness['service']->getSyncStatus(),
            'while a ladder rung is armed the badge must read Reconnecting… [phlix-console-playback-017]',
        );

        $harness['clock']->fireNextOneShot();

        self::assertSame(
            Lang::t('syncplay.status_reconnecting'),
            $harness['service']->getSyncStatus(),
            'a rung dial keeps the reconnecting badge until a connection succeeds',
        );

        $success = $harness['connections'][1];
        $onConnect = $success->onWebSocketConnect;
        self::assertIsCallable($onConnect);
        $onConnect($success);

        self::assertNotSame(Lang::t('syncplay.status_reconnecting'), $harness['service']->getSyncStatus());
        self::assertNotSame(Lang::t('syncplay.status_reconnect_failed'), $harness['service']->getSyncStatus());
    }

    public function testReconnectExhaustedLocalizesInsteadOfRawPassthrough(): void
    {
        $raw = sprintf(
            'SyncPlay reconnect stopped after %d failed attempts',
            SyncPlayService::MAX_RECONNECT_ATTEMPTS,
        );

        $localized = SyncPlayErrors::localize('reconnect_exhausted', $raw);

        self::assertSame(Lang::t('syncplay.reconnect_exhausted'), $localized);
        self::assertNotSame(
            $raw,
            $localized,
            'the dead-ladder toast must never pass raw English through [phlix-console-playback-017]',
        );
    }

    public function testReplacedLiveSocketIsDetachedAndCannotFlipConnectedState(): void
    {
        $harness = $this->createLadderHarness();
        $harness['join']();
        $first = $harness['connections'][0];
        $onConnect = $first->onWebSocketConnect;
        self::assertIsCallable($onConnect);
        $onConnect($first);

        // A second dial while the first is still live replaces it.
        $harness['join']();
        self::assertSame(2, count($harness['connections']));

        self::assertNull($first->onWebSocketConnect, 'replaced socket handlers are detached');
        self::assertNull($first->onMessage);
        self::assertNull($first->onClose);
        self::assertNull($first->onError);
    }

    public function testStaleOnConnectAndOnMessageOnAReplacedSocketAreInert(): void
    {
        $harness = $this->createLadderHarness();
        $harness['join']();
        $first = $harness['connections'][0];
        // Capture the handlers BEFORE the replacement detaches them: a late
        // echo from the old socket can still hold these closures [CON-S25].
        $staleConnect = $first->onWebSocketConnect;
        $staleMessage = $first->onMessage;
        self::assertIsCallable($staleConnect);
        self::assertIsCallable($staleMessage);

        $harness['join']();
        $second = $harness['connections'][1];
        $membersBefore = $harness['service']->getMembers();
        $statusBefore = $harness['service']->getSyncStatus();

        $staleConnect($first);
        $staleMessage($first, \Phlix\Console\Api\SyncPlay\Framing::frame(SyncPlayDialect::TYPE_INFO, [
            'member_id' => 'ghost',
            'member_name' => 'Ghost',
        ]));

        self::assertSame($statusBefore, $harness['service']->getSyncStatus(), 'connected state is not flipped');
        self::assertSame([], $second->sent, 'a stale connect sends no group_join on the live socket');
        self::assertEquals($membersBefore, $harness['service']->getMembers(), 'a stale frame does not touch the roster');
    }

    public function testInfoFrameRenamesKnownMembersAndRefusesUnknownOnes(): void
    {
        $harness = $this->createLadderHarness();
        $harness['join']();
        /** @var RecordingConnection $conn */
        $conn = $harness['connections'][0];
        $onConnect = $conn->onWebSocketConnect;
        $onMessage = $conn->onMessage;
        self::assertIsCallable($onConnect);
        self::assertIsCallable($onMessage);
        $onConnect($conn);

        $info = static fn (string $id, string $name): string => \Phlix\Console\Api\SyncPlay\Framing::frame(
            SyncPlayDialect::TYPE_INFO,
            ['member_id' => $id, 'member_name' => $name],
        );

        // Seed the roster through the real GROUP_STATE path so the host is in it.
        $onMessage($conn, \Phlix\Console\Api\SyncPlay\Framing::frame(SyncPlayDialect::TYPE_GROUP_STATE, [
            'group' => [
                'host_id' => 'member_host',
                'members' => [['id' => 'member_host', 'name' => 'Host One', 'is_host' => true]],
            ],
        ]));
        $before = count($harness['service']->getMembers());
        self::assertSame(1, $before, 'the host is on the roster');

        // [S-playback-014, finding phlix-console-playback-018] An id the
        // GROUP_STATE roster never carried is refused for state purposes:
        // INFO may not append to the roster at all, however often it repeats.
        $onMessage($conn, $info('member_new', 'Newcomer'));
        $onMessage($conn, $info('member_new', 'Newcomer'));
        self::assertCount($before, $harness['service']->getMembers(), 'an unknown INFO id is neither appended nor duplicated');

        // A re-sent INFO for the HOST renames but preserves isHost (CON-S26).
        $onMessage($conn, $info('member_host', 'Host Renamed'));
        $byId = [];
        foreach ($harness['service']->getMembers() as $member) {
            $byId[$member->sessionId] = $member;
        }
        self::assertCount($before, $byId, 'the upsert replaced in place');
        self::assertSame('Host Renamed', $byId['member_host']->displayName);
        self::assertTrue($byId['member_host']->isHost, 'the host flag survives the upsert');
    }

    public function testTimeSyncPingTimerIsArmedOnceAndSurvivesReconnects(): void
    {
        $harness = $this->createLadderHarness();
        $harness['join']();

        $first = $harness['connections'][0];
        $onConnect = $first->onWebSocketConnect;
        self::assertIsCallable($onConnect);
        $onConnect($first);

        $harness['closeLive']();
        $harness['clock']->fireNextOneShot();

        $second = $harness['connections'][1];
        $onConnect = $second->onWebSocketConnect;
        self::assertIsCallable($onConnect);
        $onConnect($second);

        self::assertSame([30.0, 5.0], $harness['clock']->periodicDelays, 'two successful connects must share ONE ping timer and ONE position report timer — no stacking [S-console-once-32]');
        self::assertCount(2, $harness['clock']->pendingPeriodics, 'ONE ping + ONE position report survive the reconnect — no stacking per timer kind [S-console-once-32]');
        self::assertSame([], $harness['clock']->cancelledDelays, 'the ping survives reconnects untouched');

        // Drive the periodic once: it self-guards on connected/session, so a
        // single tick must send exactly one time_ping frame on the NEW socket.
        $ping = $harness['clock']->pendingPeriodics[0];
        ($ping->getCallback())($ping);

        $decoded = json_decode($second->sent[1] ?? '', true);
        self::assertSame(SyncPlayDialect::TYPE_TIME_PING, $decoded['type'] ?? null, 'the surviving ping timer keeps ticking on the new socket');
    }

    public function testErrorThenCloseOnLiveSocketArmsOnlyOneRung(): void
    {
        $harness = $this->createLadderHarness();
        $harness['join']();

        $harness['fireErrorOnLive'](AsyncTcpConnection::CONNECT_FAIL, 'ECONNRESET');
        $harness['closeLive']();

        self::assertSame(['websocket_error'], $harness['errorCodes'], 'the error callback surfaces exactly once');
        self::assertSame(
            ['connect failed: ECONNRESET'],
            $harness['errorMessages'],
            'the Workerman code/message pair is normalized into one detail line',
        );
        self::assertSame([1.0], $harness['clock']->oneShotDelays, 'error+close pair dedupes to a single armed rung');
        self::assertSame(1, $harness['clock']->pendingOneShotCount());
        self::assertSame([true], $harness['disconnects'], 'only the close surfaces a disconnect');
    }

    // ---- Vendor invocation-shape pins (the TypeError class of defect) --------

    public function testInitialDialFailureThroughVendorEmitErrorSurfacesEventAndRejectsTheJoinPromise(): void
    {
        $transport = (new FakeTransport())->json(200, self::joinEnvelope());
        $clock = new FakeClockLoop();
        $connection = new RecordingConnection();
        $service = new SyncPlayService(
            new ApiClient('https://srv', $transport),
            $clock,
            static fn (string $url): AsyncTcpConnection => $connection,
        );

        /** @var list<string> $errorCodes */
        $errorCodes = [];
        /** @var list<string> $errorMessages */
        $errorMessages = [];

        $service->onError(static function (string $code, string $message) use (&$errorCodes, &$errorMessages): void {
            $errorCodes[] = $code;
            $errorMessages[] = $message;
        });

        $rejection = null;
        $service->joinRoom('sp_cca927fbf4ba11f9')
            ->then(null, static function (\Throwable $e) use (&$rejection): void {
                $rejection = $e;
            });

        // Drive the vendor's REAL call site, not a hand-written arity:
        // emitError() is the single funnel every Workerman connect/send
        // failure passes through (AsyncTcpConnection.php:304/:453/:512,
        // TcpConnection.php:513/:1130) and it invokes the handler as
        // ($this, $code, $msg) at AsyncTcpConnection.php:336. Pre-fix the
        // Throwable-typed handler turned this into a TypeError that
        // Worker::error() caught and routed to Worker::stopAll(250) — the
        // event below never fired and this promise never rejected.
        $emitError = new \ReflectionMethod(RecordingConnection::class, 'emitError');
        $emitError->invoke($connection, AsyncTcpConnection::CONNECT_FAIL, 'Connection refused');

        self::assertSame(
            ['websocket_error'],
            $errorCodes,
            'a genuine Workerman error must reach the service-level onError exactly once',
        );
        self::assertSame(
            ['connect failed: Connection refused'],
            $errorMessages,
            'the (code, mixed message) pair normalizes into one detail line',
        );
        self::assertInstanceOf(
            \RuntimeException::class,
            $rejection,
            'the initial-dial promise must reject when the dial fails',
        );
        self::assertStringContainsString(
            'WebSocket connection failed: connect failed: Connection refused',
            $rejection?->getMessage() ?? '',
        );
    }

    /**
     * Defense-in-depth pin: every dialed connection carries a logging
     * errorHandler, so a throwing user callback is logged by
     * ConnectionInterface::error() (ConnectionInterface.php:174-186) instead
     * of the default funnel routing to Worker::stopAll(250).
     */
    public function testDialInstallsLoggingErrorHandlerOnTheConnection(): void
    {
        $transport = (new FakeTransport())->json(200, self::joinEnvelope());
        $connection = new RecordingConnection();
        $service = new SyncPlayService(
            new ApiClient('https://srv', $transport),
            new FakeClockLoop(),
            static fn (string $url): AsyncTcpConnection => $connection,
        );

        $service->joinRoom('sp_cca927fbf4ba11f9')->then(null, static fn (): null => null);

        self::assertIsCallable($connection->errorHandler, 'dial must install a per-connection errorHandler');

        $logFile = tempnam(sys_get_temp_dir(), 'phlix-eh-');
        self::assertIsString($logFile);
        $previous = ini_get('error_log');
        ini_set('error_log', $logFile);
        try {
            ($connection->errorHandler)(new \RuntimeException('handler bug'));
        } finally {
            ini_set('error_log', $previous === false ? '' : (string) $previous);
        }

        $written = (string) file_get_contents($logFile);
        unlink($logFile);

        self::assertStringContainsString(
            'SyncPlay WS callback error: handler bug',
            $written,
            'the installed handler logs, it never funnels',
        );
    }

    public function testVendorShapedOnMessageInvocationDispatchesFrameData(): void
    {
        $harness = $this->createLadderHarness();
        $harness['join']();

        /** @var RecordingConnection $connection */
        $connection = $harness['connections'][0];
        $onMessage = $connection->onMessage;
        self::assertIsCallable($onMessage);

        // TcpConnection invokes onMessage as ($connection, $data) on every
        // path (TcpConnection.php:715-831). Pre-fix the string-typed first
        // parameter made every inbound frame a TypeError.
        $onMessage($connection, (string) json_encode([
            'type' => 'error',
            'data' => ['message' => 'Websocket authentication failed'],
            'timestamp' => 1771000000,
        ], JSON_THROW_ON_ERROR));

        self::assertSame(
            ['unknown'],
            $harness['errorCodes'],
            'the frame must reach handleMessage through the vendor call shape',
        );
        self::assertSame(['Websocket authentication failed'], $harness['errorMessages']);
    }

    public function testSocketHandlerSignaturesMatchTheVendorInvocationShapes(): void
    {
        $harness = $this->createLadderHarness();
        $harness['join']();

        /** @var RecordingConnection $connection */
        $connection = $harness['connections'][0];

        $onError = $connection->onError;
        self::assertIsCallable($onError);
        $errorShape = new \ReflectionFunction($onError);
        self::assertSame(
            3,
            $errorShape->getNumberOfParameters(),
            'vendor emits onError($connection, $code, $message) — AsyncTcpConnection.php:336',
        );
        self::assertSame(
            AsyncTcpConnection::class,
            (string) $errorShape->getParameters()[0]->getType(),
            'the first parameter must accept the connection — typing it \\Throwable '
            . 'is the shipped production defect this pin retires',
        );

        $onMessage = $connection->onMessage;
        self::assertIsCallable($onMessage);
        $messageShape = new \ReflectionFunction($onMessage);
        self::assertSame(
            2,
            $messageShape->getNumberOfParameters(),
            'vendor emits onMessage($connection, $data) — TcpConnection.php:831',
        );
        self::assertSame(AsyncTcpConnection::class, (string) $messageShape->getParameters()[0]->getType());

        // [S-playback-008] onWebSocketConnect is invoked as
        // ($connection, $response) (vendor Protocols/Ws.php:495) and onClose as
        // ($connection) (TcpConnection.php:1180). Zero-parameter closures
        // legally ignore those extra positional arguments, so pin only that
        // neither handler DEMANDS more than the vendor ever sends.
        $onWebSocketConnect = $connection->onWebSocketConnect;
        self::assertIsCallable($onWebSocketConnect);
        self::assertLessThanOrEqual(2, (new \ReflectionFunction($onWebSocketConnect))->getNumberOfRequiredParameters());

        $onClose = $connection->onClose;
        self::assertIsCallable($onClose);
        self::assertLessThanOrEqual(1, (new \ReflectionFunction($onClose))->getNumberOfRequiredParameters());
    }

    // ---- Ladder harness ------------------------------------------------------

    /**
     * @return array{
     *     service: SyncPlayService,
     *     clock: FakeClockLoop,
     *     transport: FakeTransport,
     *     connections: list<RecordingConnection>,
     *     errorCodes: list<string>,
     *     errorMessages: list<string>,
     *     disconnects: list<bool>,
     *     join: callable(): mixed,
     *     closeLive: callable(): mixed,
     *     fireErrorOnLive: callable(int|string, mixed): mixed
     * }
     */
    private function createLadderHarness(): array
    {
        $transport = new FakeTransport();
        $clock = new FakeClockLoop();

        /** @var list<RecordingConnection> $connections */
        $connections = [];
        $service = new SyncPlayService(new ApiClient('https://srv', $transport), $clock, static function (string $url) use (&$connections): AsyncTcpConnection {
            $connection = new RecordingConnection();
            $connections[] = $connection;

            return $connection;
        });

        /** @var list<string> $errorCodes */
        $errorCodes = [];
        /** @var list<string> $errorMessages */
        $errorMessages = [];
        /** @var list<bool> $disconnects */
        $disconnects = [];

        $service->onError(static function (string $code, string $message) use (&$errorCodes, &$errorMessages): void {
            $errorCodes[] = $code;
            $errorMessages[] = $message;
        });
        $service->onDisconnect(static function (bool $wasReconnecting) use (&$disconnects): void {
            $disconnects[] = $wasReconnecting;
        });

        $join = static function () use ($transport, $service): mixed {
            $transport->json(200, self::joinEnvelope());

            return $service->joinRoom('sp_cca927fbf4ba11f9')
                ->then(null, static fn (): null => null);
        };

        // Drive the handlers with Workerman's REAL invocation arity:
        // onClose is invoked as ($connection) (TcpConnection.php:1180) and
        // onError as ($connection, $code, $message)
        // (AsyncTcpConnection.php:336). Pre-fix these pins baked the wrong
        // signatures and stayed green while production threw TypeErrors.
        $closeLive = static function () use (&$connections): void {
            /** @var AsyncTcpConnection $connection */
            $connection = end($connections);
            /** @var \Closure $onClose */
            $onClose = $connection->onClose;
            $onClose($connection);
        };

        $fireErrorOnLive = static function (
            int|string $code = AsyncTcpConnection::CONNECT_FAIL,
            mixed $message = 'connect fail',
        ) use (&$connections): void {
            /** @var AsyncTcpConnection $connection */
            $connection = end($connections);
            /** @var \Closure $onError */
            $onError = $connection->onError;
            $onError($connection, $code, $message);
        };

        return [
            'service' => $service,
            'clock' => $clock,
            'transport' => $transport,
            'connections' => &$connections,
            'errorCodes' => &$errorCodes,
            'errorMessages' => &$errorMessages,
            'disconnects' => &$disconnects,
            'join' => $join,
            'closeLive' => $closeLive,
            'fireErrorOnLive' => $fireErrorOnLive,
        ];
    }

    /**
     * Real create/join envelope (group block, golden-vector shape, S414 law:
     * feed the REAL envelope bytes, never mocks-of-own-shape).
     *
     * @return array<string,mixed>
     */
    private static function joinEnvelope(): array
    {
        return json_decode(<<<'JSON'
        {"success": true, "group": {"group_id": "sp_cca927fbf4ba11f9", "group_name": "Movie Night", "member_count": 1, "members": {"member_host": {"id": "member_host", "name": "Host One", "is_host": true, "joined_at": 1788300111}}, "host_id": "member_host", "current_media_id": null, "current_media_duration": 0, "playback_position": 0, "playback_state": "stopped", "queue": [], "created_at": 1788300111, "last_activity_at": 1788300111}}
        JSON, true, 512, JSON_THROW_ON_ERROR);
    }

    // ---- Event-pump stopguard integration (bridge lane, 2026-10-01) ----------

    public function testDefaultFactoryWithoutPumpRejectsTheJoinPromiseLoudly(): void
    {
        // The end-to-end law the TUI depends on: with the production default
        // factory and NO pump installed, the join must arrive as a loud,
        // actionable rejection (pre-fix: an opaque TypeError at connect(),
        // discarded with the promise).
        $globalEventBefore = \Workerman\Worker::$globalEvent;
        \Workerman\Worker::$globalEvent = null;

        try {
            $transport = (new FakeTransport())->json(200, self::joinEnvelope());
            $service = new SyncPlayService(new ApiClient('https://srv', $transport));

            $rejection = null;
            $service->joinRoom('sp_cca927fbf4ba11f9')
                ->then(null, static function (\Throwable $e) use (&$rejection): void {
                    $rejection = $e;
                });

            self::assertInstanceOf(\RuntimeException::class, $rejection);
            self::assertStringContainsString('React-loop event bridge', $rejection?->getMessage() ?? '');
            self::assertStringContainsString('bypassed App boot', $rejection?->getMessage() ?? '');
        } finally {
            \Workerman\Worker::$globalEvent = $globalEventBefore;
        }
    }

    public function testLadderRungWithThrowingFactoryReportsAndClimbsInsteadOfEscaping(): void
    {
        // A dial that throws synchronously inside a ladder rung must not
        // escape into the loop's timer dispatch (that would kill the pump the
        // whole TUI runs on). It reports on the error channel and the next
        // rung arms — the ladder stays honest.
        $transport = new FakeTransport();
        $clock = new FakeClockLoop();

        /** @var list<AsyncTcpConnection> $connections */
        $connections = [];
        $factoryCalls = 0;
        $service = new SyncPlayService(
            new ApiClient('https://srv', $transport),
            $clock,
            static function (string $url) use (&$connections, &$factoryCalls): AsyncTcpConnection {
                $factoryCalls++;
                if ($factoryCalls === 1) {
                    $connection = new RecordingConnection();
                    $connections[] = $connection;

                    return $connection;
                }

                throw new \RuntimeException('pump vanished');
            },
        );

        /** @var list<string> $errorCodes */
        $errorCodes = [];
        /** @var list<string> $errorMessages */
        $errorMessages = [];
        $service->onError(static function (string $code, string $message) use (&$errorCodes, &$errorMessages): void {
            $errorCodes[] = $code;
            $errorMessages[] = $message;
        });

        $transport->json(200, self::joinEnvelope());
        $service->joinRoom('sp_cca927fbf4ba11f9')->then(null, static fn (): null => null);

        // Drop the live socket → the ladder arms rung one (1.0s).
        $connection = $connections[0];
        $onClose = $connection->onClose;
        $onClose($connection);
        self::assertSame([1.0], $clock->oneShotDelays);

        // Fire the rung: the factory throws synchronously. Pre-fix this
        // escaped fireNextOneShot() as an uncaught RuntimeException.
        $clock->fireNextOneShot();

        self::assertSame(['websocket_connect_failed'], $errorCodes);
        // M11 cure flip: the ladder still REPORTS the sync throw on the
        // error channel (code + non-empty message — the intent of this test),
        // but the raw 'pump vanished' internal is no longer baked into the
        // message. It reaches the log via ExceptionSentences::composed; the
        // error-channel message is the curated context sentence, which is
        // what PlayerScreen's localize('websocket_connect_failed', …) (code
        // absent from CODE_KEYS) would pass straight to the toast.
        self::assertSame(
            ['Could not reconnect to the watch group.'],
            $errorMessages,
            'the sync throw is reported on the error channel without raw internals',
        );
        self::assertStringNotContainsString('pump vanished', $errorMessages[0]);
        self::assertSame([1.0, 2.0], $clock->oneShotDelays, 'the ladder climbs to the next rung');
        self::assertSame(1, $clock->pendingOneShotCount());
    }

    public function testHostlessServerUrlRefusesLoudlyWithoutDialling(): void
    {
        $transport = new FakeTransport();
        $clock = new FakeClockLoop();
        $dials = 0;
        $service = new SyncPlayService(
            new ApiClient('https://', $transport),
            $clock,
            static function (string $url) use (&$dials): AsyncTcpConnection {
                $dials++;

                return new RecordingConnection();
            },
        );

        $transport->json(200, self::joinEnvelope());
        $rejection = null;
        $service->joinRoom('sp_cca927fbf4ba11f9')->then(null, static function (\Throwable $e) use (&$rejection): void {
            $rejection = $e;
        });

        self::assertSame(0, $dials, 'a hostless URL must never dial ws://localhost');
        self::assertNotNull($rejection, 'the join must reject loudly');
    }

    // ------------------------------------------------------------------
    // [S-playback-05] findings phlix-console-playback-013 / -057:
    // first ping within seconds of connecting (position-cadence bootstrap),
    // 'Synced' only when the estimator is stable, and a join-side estimator
    // reset so a direct rejoin never inherits the old room's clock.
    // ------------------------------------------------------------------

    public function testUntrainedPositionTickFiresTheBootstrapPingAndTheHeartbeatSurvives(): void
    {
        $harness = $this->createLadderHarness();
        $harness['join']();
        /** @var RecordingConnection $conn */
        $conn = $harness['connections'][0];
        $onConnect = $conn->onWebSocketConnect;
        self::assertIsCallable($onConnect);
        $onConnect($conn);

        // Connecting must not send a ping frame itself: the frozen pacing
        // law (S-console-once-35) belongs to the tick paths. The only thing
        // on the wire so far is GROUP_JOIN.
        $joined = $conn->sent === [] ? [] : array_map(
            static fn (string $f): ?string => (json_decode($f, true)['type'] ?? null),
            $conn->sent,
        );
        self::assertNotContains(
            SyncPlayDialect::TYPE_TIME_PING,
            $joined,
            'connect itself must not ping — the bootstrap rides the position cadence',
        );

        $stamp = $this->fireBootstrapTick($harness);

        self::assertIsInt($stamp, 'an untrained position tick must put exactly one time_ping on the wire');
        self::assertSame(
            $stamp,
            $this->outstandingSlot($harness),
            'the round is anchored against the stamped wall pair',
        );
        $this->fireBootstrapTick($harness, false);
        $this->fireBootstrapTick($harness, false);

        // Round-trips answer; the bootstrap keeps its own rounds honest.
        $this->answerPing($harness, $stamp, 5000);
        $sync = $this->timeSyncOf($harness);
        self::assertSame(1, $sync->getSampleCount(), 'one accepted sample — the window is not yet stable');
        self::assertFalse($sync->isStable());

        $second = $this->fireBootstrapTick($harness);
        self::assertIsInt($second, 'untrained AND slot free: another bootstrap round goes out');
        self::assertSame($second, $this->outstandingSlot($harness), 'the replacement round re-anchored the slot');
    }

    public function testStableEstimatorQuietsTheBootstrapAndTheHeartbeatKeepsSoleOwnership(): void
    {
        $harness = $this->createLadderHarness();
        $harness['join']();
        /** @var RecordingConnection $conn */
        $conn = $harness['connections'][0];
        $onConnect = $conn->onWebSocketConnect;
        self::assertIsCallable($onConnect);
        $onConnect($conn);

        // Drive five real rounds through the bootstrap so the estimator
        // reaches the reference stability bound (5 samples, zero variance).
        // Each answerPing frees the slot, so the next tick is allowed.
        for ($i = 0; $i < 5; $i++) {
            $stamp = $this->fireBootstrapTick($harness);
            self::assertIsInt($stamp);
            $this->answerPing($harness, $stamp, 5000);
        }

        $sync = $this->timeSyncOf($harness);
        self::assertSame(5, $sync->getSampleCount());
        self::assertTrue($sync->isStable(), 'five zero-variance samples earn the stable badge');

        $before = count($conn->sent);
        $this->firePositionTickQuietly($harness);
        self::assertCount($before, $conn->sent, 'a stable estimator means position ticks never ping again');

        // The 30s heartbeat still owns the steady-state cadence (slot free
        // after the last answer): a heartbeat tick goes out.
        $beat = $this->fireHeartbeatTick($harness);
        self::assertIsInt($beat, 'the heartbeat keeps producing rounds once the bootstrap is quiet');
    }

    public function testSyncedBadgeRequiresAStableEstimator(): void
    {
        $harness = $this->createLadderHarness();
        $harness['join']();
        /** @var RecordingConnection $conn */
        $conn = $harness['connections'][0];
        $onConnect = $conn->onWebSocketConnect;
        self::assertIsCallable($onConnect);
        $onConnect($conn);

        // The room says we are playing (handleGroupState adopts the wire's
        // playback_state — write the same property it writes).
        (new \ReflectionProperty(SyncPlayService::class, 'playbackState'))
            ->setValue($harness['service'], 'playing');

        self::assertSame(
            Lang::t('syncplay.status_syncing'),
            $harness['service']->getSyncStatus(),
            'a playing member with an untrained clock must never claim Synced [finding phlix-console-playback-057]',
        );

        $trained = new \Phlix\Console\Api\SyncPlay\TimeSync(
            static fn (): int => 1000,
            static fn (): int => 1000,
        );
        for ($i = 0; $i < 5; $i++) {
            self::assertTrue($trained->addSample(0, 100, 100, 0));
        }
        self::assertTrue($trained->isStable());
        (new \ReflectionProperty(SyncPlayService::class, 'timeSync'))
            ->setValue($harness['service'], $trained);

        self::assertSame(
            Lang::t('syncplay.status_synced'),
            $harness['service']->getSyncStatus(),
            'once stable, the same playing state earns the Synced badge',
        );
    }

    public function testRejoinResetsTheEstimatorEvenWithoutASocketGenerationBoundary(): void
    {
        $harness = $this->createLadderHarness();
        $harness['join']();
        /** @var RecordingConnection $conn */
        $conn = $harness['connections'][0];
        $onConnect = $conn->onWebSocketConnect;
        self::assertIsCallable($onConnect);
        $onConnect($conn);

        // Train one sample through the real bootstrap round.
        $stamp = $this->fireBootstrapTick($harness);
        self::assertIsInt($stamp);
        $this->answerPing($harness, $stamp, 5000);
        self::assertSame(1, $this->timeSyncOf($harness)->getSampleCount(), 'the round trained the clock');

        // Direct rejoin (same service, REST join resolves its then-arm).
        $harness['join']();

        self::assertSame(
            0,
            $this->timeSyncOf($harness)->getSampleCount(),
            'the join arm must wipe the previous room offset/drift [finding phlix-console-playback-013]',
        );
    }

    // ---- S-playback-05 harness helpers ------------------------------------

    /**
     * Invoke the armed 5.0s position periodic — the cadence that carries the
     * bootstrap while the estimator is untrained [finding
     * phlix-console-playback-057]. expectSend=true asserts exactly one new
     * time_ping frame and returns its wire stamp; false asserts the tick
     * wrote nothing.
     *
     * @param array<string,mixed> $harness
     */
    private function fireBootstrapTick(array $harness, bool $expectSend = true): ?int
    {
        $timers = array_values(array_filter(
            $harness['clock']->pendingPeriodics,
            static fn ($timer): bool => $timer->getInterval() === 5.0,
        ));
        self::assertNotEmpty($timers, 'the position periodic must be armed at 5s once the socket is live');

        /** @var RecordingConnection $connection */
        $connection = end($harness['connections']);
        $before = count($connection->sent);

        ($timers[array_key_first($timers)]->getCallback())($timers[array_key_first($timers)]);

        if (!$expectSend) {
            self::assertCount($before, $connection->sent, 'a bootstrap attempt with a live round must write NOTHING');

            return null;
        }

        if (count($connection->sent) === $before) {
            return null;
        }

        self::assertCount($before + 1, $connection->sent, 'the untrained tick ends by writing exactly one frame');
        $decoded = json_decode((string) $connection->sent[$before], true);
        self::assertIsArray($decoded);
        self::assertSame(SyncPlayDialect::TYPE_TIME_PING, $decoded['type'] ?? null);
        self::assertIsInt($decoded['client_time'] ?? null);

        return $decoded['client_time'];
    }

    /**
     * Fire the position periodic expecting NO frame at all (used once the
     * estimator is stable and no surface reports a position).
     *
     * @param array<string,mixed> $harness
     */
    private function firePositionTickQuietly(array $harness): void
    {
        $timers = array_values(array_filter(
            $harness['clock']->pendingPeriodics,
            static fn ($timer): bool => $timer->getInterval() === 5.0,
        ));
        self::assertNotEmpty($timers);
        ($timers[array_key_first($timers)]->getCallback())($timers[array_key_first($timers)]);
    }

    /**
     * Invoke the 30.0s heartbeat periodic directly (same pacing guard as the
     * bootstrap — this is the steady-state owner).
     *
     * @param array<string,mixed> $harness
     */
    private function fireHeartbeatTick(array $harness, bool $expectSend = true): ?int
    {
        $timers = array_values(array_filter(
            $harness['clock']->pendingPeriodics,
            static fn ($timer): bool => $timer->getInterval() === 30.0,
        ));
        self::assertNotEmpty($timers, 'the heartbeat periodic must be armed at 30s once the socket is live');

        /** @var RecordingConnection $connection */
        $connection = end($harness['connections']);
        $before = count($connection->sent);

        ($timers[array_key_first($timers)]->getCallback())($timers[array_key_first($timers)]);

        if (!$expectSend) {
            self::assertCount($before, $connection->sent);

            return null;
        }

        self::assertCount($before + 1, $connection->sent, 'the heartbeat tick writes exactly one frame');
        $decoded = json_decode((string) $connection->sent[$before], true);
        self::assertSame(SyncPlayDialect::TYPE_TIME_PING, $decoded['type'] ?? null);
        self::assertIsInt($decoded['client_time'] ?? null);

        return $decoded['client_time'];
    }

    /**
     * Answer the outstanding ping over the live socket through the REAL
     * message path (handleTimePong validates echo + generation).
     *
     * @param array<string,mixed> $harness
     */
    private function answerPing(array $harness, int $echoStamp, int $serverOffsetMs): void
    {
        /** @var RecordingConnection $connection */
        $connection = end($harness['connections']);
        $onMessage = $connection->onMessage;
        self::assertIsCallable($onMessage);
        $onMessage($connection, \Phlix\Console\Api\SyncPlay\Framing::frame(SyncPlayDialect::TYPE_TIME_PONG, [
            'client_time' => $echoStamp,
            'server_time' => $echoStamp + $serverOffsetMs,
        ]));
    }

    /**
     * @param array<string,mixed> $harness
     */
    private function timeSyncOf(array $harness): \Phlix\Console\Api\SyncPlay\TimeSync
    {
        $timeSync = (new \ReflectionProperty(SyncPlayService::class, 'timeSync'))->getValue($harness['service']);
        self::assertInstanceOf(\Phlix\Console\Api\SyncPlay\TimeSync::class, $timeSync);

        return $timeSync;
    }

    /**
     * @param array<string,mixed> $harness
     */
    private function outstandingSlot(array $harness): ?int
    {
        $slot = (new \ReflectionProperty(SyncPlayService::class, 'lastPingSendTime'))->getValue($harness['service']);
        self::assertTrue($slot === null || is_int($slot));

        return $slot;
    }

    // ------------------------------------------------------------------
    // [S-playback-008] findings phlix-console-playback-008/013: the room
    // claims (connected=true, ladder reset, ping/position loops, GROUP_JOIN,
    // the join Deferred) ride the COMPLETED WS handshake —
    // onWebSocketConnect — never bare TCP establishment. A server that
    // accepts the socket and drops the upgrade must settle the join as a
    // rejection, ship no frames, arm no loops, and let the ladder budget
    // advance to exhaustion.
    // ------------------------------------------------------------------

    public function testJoinDeferredStaysUnsettledUntilTheHandshakeCompletes(): void
    {
        $harness = $this->createLadderHarness();

        $resolved = null;
        $rejection = null;
        $harness['transport']->json(200, self::joinEnvelope());
        $harness['service']->joinRoom('sp_cca927fbf4ba11f9')
            ->then(
                static function (mixed $session) use (&$resolved): void {
                    $resolved = $session;
                },
                static function (\Throwable $error) use (&$rejection): void {
                    $rejection = $error;
                },
            );

        /** @var RecordingConnection $conn */
        $conn = $harness['connections'][0];
        self::assertNull($conn->onConnect, 'the service claims nothing at bare TCP establishment — the vendor fires onConnect BEFORE the handshake is even sent [S-playback-008]');
        self::assertIsCallable($conn->onWebSocketConnect, 'the framed-channel-established hook is where the room claims live');
        self::assertSame([], $conn->sent, 'a socket that completed no upgrade sends no GROUP_JOIN');
        self::assertSame([], $harness['clock']->periodicDelays, 'the ping/position loops must not arm before the 101');
        self::assertNull($resolved, 'the join Deferred must not resolve for a TCP leg that never framed');
        self::assertNull($rejection, 'nothing has failed yet — the dial is simply still in flight');

        /** @var \Closure $onWebSocketConnect */
        $onWebSocketConnect = $conn->onWebSocketConnect;
        $onWebSocketConnect($conn, []);

        self::assertNotNull($resolved, 'the join resolves exactly when the handshake completes');
        self::assertNull($rejection);
        self::assertSame([30.0, 5.0], $harness['clock']->periodicDelays, 'the loops arm at the handshake site');
        $join = json_decode((string) ($conn->sent[0] ?? ''), true);
        self::assertSame(SyncPlayDialect::TYPE_GROUP_JOIN, $join['type'] ?? null, 'GROUP_JOIN rides the framed channel');
    }

    public function testTcpUpThenDroppedUpgradeNeverResolvesTheJoinAndTheLadderExhausts(): void
    {
        $harness = $this->createLadderHarness();

        $resolutions = 0;
        $rejections = 0;
        $harness['transport']->json(200, self::joinEnvelope());
        $harness['service']->joinRoom('sp_cca927fbf4ba11f9')
            ->then(
                static function (mixed $session) use (&$resolutions): void {
                    $resolutions++;
                },
                static function (\Throwable $error) use (&$rejections): void {
                    $rejections++;
                },
            );

        // The vendor door for "TCP lived, the upgrade died": onClose fires
        // with onWebSocketConnect never having fired. Walk every rung of the
        // budget the same way.
        $harness['closeLive']();
        for ($rung = 1; $rung <= 5; $rung++) {
            $harness['clock']->fireNextOneShot();
            $harness['closeLive']();
        }

        self::assertSame(0, $resolutions, 'a dropped upgrade must NEVER resolve the join — the old onConnect shape resolved it for a TCP leg with no framed channel [phlix-console-playback-008]');
        self::assertSame(1, $rejections, 'the initial join Deferred rejects once (at the first close); each rung dial consumes its own rejection');
        self::assertSame([1.0, 2.0, 4.0, 8.0, 16.0], $harness['clock']->oneShotDelays, 'the exhaustion budget advances rung by rung despite the unsettled handshake');
        self::assertSame([], $harness['clock']->periodicDelays, 'no ping/position loop was ever armed — nothing lived to arm them for');
        foreach ($harness['connections'] as $socket) {
            self::assertSame([], $socket->sent, 'a never-framed socket ships no GROUP_JOIN');
        }
        self::assertSame(['reconnect_exhausted'], $harness['errorCodes'], 'the dead ladder fails loud and final through the same door');
        self::assertFalse($harness['service']->isInRoom(), 'exhaustion walks the room down');
    }

    public function testSynchronousDialThrowInJoinRoomClearsRoomStateBeforeRejecting(): void
    {
        $transport = new FakeTransport();
        $service = new SyncPlayService(
            new ApiClient('https://', $transport),
            new FakeClockLoop(),
            static fn (string $url): AsyncTcpConnection => new RecordingConnection(),
        );

        $transport->json(200, self::joinEnvelope());
        $rejection = null;
        $service->joinRoom('sp_cca927fbf4ba11f9', null, 'secret')
            ->then(null, static function (\Throwable $error) use (&$rejection): void {
                $rejection = $error;
            });

        self::assertInstanceOf(\InvalidArgumentException::class, $rejection, 'the hostless dial throw rides the join rejection');
        self::assertFalse($service->isInRoom(), 'a rejected join must leave no phantom room [phlix-console-playback-008]');
        self::assertNull($service->getCurrentRoom());
        self::assertSame([], $service->getMembers());
        self::assertFalse($service->isHost());
        self::assertSame('stopped', $service->getPlaybackState());
        self::assertNull(
            (new \ReflectionProperty(SyncPlayService::class, 'groupPassword'))->getValue($service),
            'the provisional password hold unwinds with the rejection — a failed join must not leak the plaintext into the next room\'s replay [S-console-once-07 r1 x S-playback-008]',
        );
    }

    public function testSynchronousDialThrowInCreateRoomClearsTheHostClaimBeforeRejecting(): void
    {
        $transport = new FakeTransport();
        $service = new SyncPlayService(
            new ApiClient('https://', $transport),
            new FakeClockLoop(),
            static fn (string $url): AsyncTcpConnection => new RecordingConnection(),
        );

        $transport->json(200, self::joinEnvelope());
        $rejection = null;
        $service->createRoom('Phantom Host')
            ->then(null, static function (\Throwable $error) use (&$rejection): void {
                $rejection = $error;
            });

        self::assertInstanceOf(\InvalidArgumentException::class, $rejection);
        self::assertFalse($service->isInRoom());
        self::assertFalse($service->isHost(), 'a create whose dial died synchronously must not leave a host claim behind');
        self::assertSame([], $service->getMembers(), 'the fabricated creator roster is walked down with the rejection');
    }
}
