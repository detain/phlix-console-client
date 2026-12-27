<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Unit\Screen;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\Dto\Chapter;
use Phlix\Console\Api\Dto\MediaItem;
use Phlix\Console\Api\Dto\Rendition;
use Phlix\Console\Api\Dto\StreamAudioTrack;
use Phlix\Console\Api\Dto\StreamSubtitleTrack;
use Phlix\Console\Api\Dto\SyncPlayGroup;
use Phlix\Console\Api\Dto\SyncPlayPlaybackCommand;
use Phlix\Console\Api\Dto\SyncPlaySession;
use Phlix\Console\Api\Dto\SyncPlayUser;
use Phlix\Console\Api\SyncPlay\SyncPlayService;
use Phlix\Console\I18n\Lang;
use Phlix\Console\Msg\PlayerReadyMsg;
use Phlix\Console\Msg\ShowToastMsg;
use Phlix\Console\Msg\SleepTimerFireMsg;
use Phlix\Console\Msg\SyncPlayDisconnectedMsg;
use Phlix\Console\Msg\SyncPlayFailedMsg;
use Phlix\Console\Msg\SyncPlayGroupStateMsg;
use Phlix\Console\Msg\SyncPlayGroupsLoadedMsg;
use Phlix\Console\Msg\SyncPlayJoinedMsg;
use Phlix\Console\Msg\SyncPlayHostChangedMsg;
use Phlix\Console\Msg\SyncPlayMemberJoinedMsg;
use Phlix\Console\Msg\SyncPlayMemberLeftMsg;
use Phlix\Console\Msg\SyncPlayPlaybackCommandMsg;
use Phlix\Console\Screen\PlayerScreen;
use Phlix\Console\Tests\Api\FakeTransport;
use Phlix\Console\Tests\Api\RecordingConnection;
use Phlix\Console\Tests\Support\FakeDecoder;
use Phlix\Console\Ui\AudioTrackList;
use Phlix\Console\Ui\ChapterList;
use Phlix\Console\Ui\QualityMenu;
use Phlix\Console\Ui\SleepTimerMenu;
use Phlix\Console\Ui\SubtitleTrackList;
use Phlix\Console\Ui\SyncPlayModal;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Core\TickRequest;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Util\Ansi;
use SugarCraft\Video\Decode\RgbFrame;
use SugarCraft\Video\Msg\TickMsg as VideoTickMsg;
use SugarCraft\Video\Player;
use SugarCraft\Toast\ToastType;
use Workerman\Connection\AsyncTcpConnection;

/**
 * Tests that SyncPlay callbacks registered in PlayerScreen produce the expected messages.
 */
final class PlayerScreenSyncPlayTest extends TestCase
{
    protected function setUp(): void
    {
        \SugarCraft\Core\I18n\T::reset();
    }

    protected function tearDown(): void
    {
        \SugarCraft\Core\I18n\T::reset();
    }

    private function item(): MediaItem
    {
        return MediaItem::fromArray([
            'id' => 'm1',
            'name' => 'Test Movie',
            'type' => 'movie',
            'stream_url' => 'https://srv/media/m1/stream?exp=1&sig=abc',
        ]);
    }

    private function createScreen(): PlayerScreen
    {
        $item = $this->item();
        $api = new ApiClient('https://srv', new FakeTransport());

        // Use a stub player factory - the factory is not called in these tests
        // since we never call init() on the screen
        $playerFactory = static fn (string $url, int $cols, int $rows): \SugarCraft\Video\Player => throw new \RuntimeException('Not used in this test');

        $syncPlayService = new SyncPlayService($api);

        return new PlayerScreen(
            $item,
            'https://srv',
            $api,
            $playerFactory,
            $syncPlayService,
        );
    }

    public function testOnMemberJoinedCallbackProducesSyncPlayMemberJoinedMsg(): void
    {
        $screen = $this->createScreen();

        // Get the SyncPlayService from the screen via reflection
        $screenReflection = new \ReflectionClass($screen);
        $serviceProperty = $screenReflection->getProperty('syncPlayService');
        /** @var SyncPlayService $syncPlayService */
        $syncPlayService = $serviceProperty->getValue($screen);

        // Trigger the onMemberJoined callback on the SyncPlayService
        $user = new SyncPlayUser('member-abc', 'Alice', false);
        $serviceReflection = new \ReflectionClass($syncPlayService);
        $onMemberJoined = $serviceReflection->getProperty('onMemberJoined');
        /** @var \Closure $callback */
        $callback = $onMemberJoined->getValue($syncPlayService);
        $callback($user);

        // Verify the message was queued in pendingSyncPlayEvents on the screen
        $pendingProperty = $screenReflection->getProperty('pendingSyncPlayEvents');
        /** @var list<SyncPlayMemberJoinedMsg|SyncPlayPlaybackCommandMsg|SyncPlayDisconnectedMsg|SyncPlayHostChangedMsg|Msg> $pendingEvents */
        $pendingEvents = $pendingProperty->getValue($screen);

        $this->assertCount(1, $pendingEvents);
        $this->assertInstanceOf(SyncPlayMemberJoinedMsg::class, $pendingEvents[0]);
        /** @var SyncPlayMemberJoinedMsg $msg */
        $msg = $pendingEvents[0];
        $this->assertSame('member-abc', $msg->member->sessionId);
        $this->assertSame('Alice', $msg->member->displayName);
    }

    /**
     * [S-msg-17b] msg-014 emission pin: the screen's onMemberLeft registration
     * (PlayerScreen::initSyncPlay) turns the service callback into a queued
     * SyncPlayMemberLeftMsg carrying the raw member id. Handling of the fed
     * carrier is pinned separately (the feed test reads the rebuilt count).
     */
    public function testOnMemberLeftCallbackProducesSyncPlayMemberLeftMsg(): void
    {
        $screen = $this->createScreen();

        // Get the SyncPlayService from the screen via reflection
        $screenReflection = new \ReflectionClass($screen);
        $serviceProperty = $screenReflection->getProperty('syncPlayService');
        /** @var SyncPlayService $syncPlayService */
        $syncPlayService = $serviceProperty->getValue($screen);

        // Trigger the onMemberLeft callback on the SyncPlayService
        $serviceReflection = new \ReflectionClass($syncPlayService);
        $onMemberLeft = $serviceReflection->getProperty('onMemberLeft');
        /** @var \Closure $callback */
        $callback = $onMemberLeft->getValue($syncPlayService);
        $callback('member-c');

        // Verify the message was queued in pendingSyncPlayEvents on the screen
        $pendingProperty = $screenReflection->getProperty('pendingSyncPlayEvents');
        /** @var \ArrayObject<array-key, Msg> $pendingEvents */
        $pendingEvents = $pendingProperty->getValue($screen);

        $this->assertCount(1, $pendingEvents);
        $this->assertInstanceOf(SyncPlayMemberLeftMsg::class, $pendingEvents[0]);
        /** @var SyncPlayMemberLeftMsg $msg */
        $msg = $pendingEvents[0];
        $this->assertSame('member-c', $msg->memberId);
    }

    public function testOnPlaybackCommandCallbackProducesSyncPlayPlaybackCommandMsg(): void
    {
        $screen = $this->createScreen();

        // Get the SyncPlayService from the screen via reflection
        $screenReflection = new \ReflectionClass($screen);
        $serviceProperty = $screenReflection->getProperty('syncPlayService');
        /** @var SyncPlayService $syncPlayService */
        $syncPlayService = $serviceProperty->getValue($screen);

        // Trigger the onPlaybackCommand callback on the SyncPlayService
        $command = \Phlix\Console\Api\Dto\SyncPlayPlaybackCommand::fromArray([
            'type' => 'play',
            'position' => 10000,
            'server_time' => time() * 1000,
        ]);
        $serviceReflection = new \ReflectionClass($syncPlayService);
        $onPlaybackCommand = $serviceReflection->getProperty('onPlaybackCommand');
        /** @var \Closure $callback */
        $callback = $onPlaybackCommand->getValue($syncPlayService);
        $callback($command);

        // Verify the message was queued in pendingSyncPlayEvents on the screen
        $pendingProperty = $screenReflection->getProperty('pendingSyncPlayEvents');
        /** @var list<SyncPlayMemberJoinedMsg|SyncPlayPlaybackCommandMsg|SyncPlayDisconnectedMsg|SyncPlayHostChangedMsg|Msg> $pendingEvents */
        $pendingEvents = $pendingProperty->getValue($screen);

        $this->assertCount(1, $pendingEvents);
        $this->assertInstanceOf(SyncPlayPlaybackCommandMsg::class, $pendingEvents[0]);
    }

    public function testOnGroupStateCallbackProducesSyncPlayGroupStateMsg(): void
    {
        $screen = $this->createScreen();

        // Get the SyncPlayService from the screen via reflection
        $screenReflection = new \ReflectionClass($screen);
        $serviceProperty = $screenReflection->getProperty('syncPlayService');
        /** @var SyncPlayService $syncPlayService */
        $syncPlayService = $serviceProperty->getValue($screen);

        // Trigger the onGroupState callback on the SyncPlayService
        $serviceReflection = new \ReflectionClass($syncPlayService);
        $onGroupState = $serviceReflection->getProperty('onGroupState');
        /** @var \Closure $callback */
        $callback = $onGroupState->getValue($syncPlayService);
        $callback();

        // Verify the message was queued in pendingSyncPlayEvents on the screen
        $pendingProperty = $screenReflection->getProperty('pendingSyncPlayEvents');
        /** @var list<SyncPlayGroupStateMsg|SyncPlayMemberJoinedMsg|SyncPlayPlaybackCommandMsg|SyncPlayDisconnectedMsg|SyncPlayHostChangedMsg|Msg> $pendingEvents */
        $pendingEvents = $pendingProperty->getValue($screen);

        $this->assertCount(1, $pendingEvents);
        $this->assertInstanceOf(SyncPlayGroupStateMsg::class, $pendingEvents[0]);
    }

    public function testPendingSyncPlayEventsAreProcessedInUpdate(): void
    {
        $screen = $this->createScreen();

        $screenReflection = new \ReflectionClass($screen);

        // Manually queue a SyncPlayMemberJoinedMsg
        $pendingProperty = $screenReflection->getProperty('pendingSyncPlayEvents');
        $user = new SyncPlayUser('member-xyz', 'Bob', false);
        /** @var \ArrayObject<int, Msg> $queue */
        $queue = $pendingProperty->getValue($screen);
        $queue->append(new SyncPlayMemberJoinedMsg($user));

        // Call update with WindowSizeMsg to trigger event processing
        $msg = new WindowSizeMsg(80, 24);
        [$nextScreen] = $screen->update($msg);

        // Verify pending events were processed and queue is now empty
        $pendingProperty = $screenReflection->getProperty('pendingSyncPlayEvents');
        $this->assertCount(0, $pendingProperty->getValue($nextScreen));

        // Verify the syncPlayStatus was updated (it calls getSyncStatus on the service)
        $statusProperty = $screenReflection->getProperty('syncPlayStatus');
        $status = $statusProperty->getValue($nextScreen);
        // Since we haven't joined a room, status should be 'Not in room'
        $this->assertIsString($status);
    }

    /**
     * CON-1/CON-13 regression: the service callbacks close over the ORIGINAL
     * screen, but the Elm loop only holds the latest clone. An event fired after
     * the screen was cloned must still reach the model returned by update().
     */
    public function testEventFiredAfterCloneReachesReturnedModel(): void
    {
        $screen = $this->createScreen();
        [$cloned] = $screen->update(new WindowSizeMsg(100, 30));
        $this->assertNotSame($screen, $cloned);

        $ref = new \ReflectionClass($screen);
        $svc = $ref->getProperty('syncPlayService');
        $service = $svc->getValue($screen);
        $onMemberJoined = (new \ReflectionClass($service))->getProperty('onMemberJoined');
        /** @var \Closure $callback */
        $callback = $onMemberJoined->getValue($service);
        $callback(new SyncPlayUser('late', 'Late', false));

        // Same shared queue is visible from the clone...
        $q = $ref->getProperty('pendingSyncPlayEvents');
        $this->assertCount(1, $q->getValue($cloned));

        // ...and one update() cycle drains it into the returned model.
        [$next] = $cloned->update(new WindowSizeMsg(100, 30));
        $this->assertCount(0, $q->getValue($next));
    }

    public function testPendingQueueIsBounded(): void
    {
        $screen = $this->createScreen();
        $ref = new \ReflectionClass($screen);
        $svc = $ref->getProperty('syncPlayService');
        $service = $svc->getValue($screen);
        $p = (new \ReflectionClass($service))->getProperty('onGroupState');
        /** @var \Closure $cb */
        $cb = $p->getValue($service);
        for ($i = 0; $i < 1000; $i++) {
            $cb();
        }
        $q = $ref->getProperty('pendingSyncPlayEvents');
        $this->assertLessThanOrEqual(256, count($q->getValue($screen)));
    }

    /** Overflow drops the OLDEST events and keeps the newest, in order [CON-S1]. */
    public function testPendingQueueDropsTheOldestWhenFull(): void
    {
        $screen = $this->createScreen();
        $ref = new \ReflectionClass($screen);
        $svc = $ref->getProperty('syncPlayService');
        $service = $svc->getValue($screen);
        $p = (new \ReflectionClass($service))->getProperty('onMemberLeft');
        /** @var \Closure $cb */
        $cb = $p->getValue($service);
        for ($i = 0; $i < 300; $i++) {
            $cb('m' . $i);
        }
        $q = $ref->getProperty('pendingSyncPlayEvents');
        $ids = array_map(
            static fn ($m) => $m->memberId,
            array_values($q->getValue($screen)->getArrayCopy()),
        );
        $this->assertCount(256, $ids);
        $this->assertSame('m44', $ids[0], 'the 44 oldest events were dropped');
        $this->assertSame('m299', $ids[255], 'the newest event is retained');
    }

    /**
     * Drive a server-shaped syncplay_error frame through the screen's real
     * wire path: service handleMessage -> onError closure -> queued toast.
     *
     * @param array<string, mixed> $frame
     */
    private function dispatchErrorFrame(PlayerScreen $screen, array $frame): void
    {
        $screenReflection = new \ReflectionClass($screen);
        $serviceProperty = $screenReflection->getProperty('syncPlayService');
        /** @var SyncPlayService $service */
        $service = $serviceProperty->getValue($screen);

        $handle = new \ReflectionMethod($service, 'handleMessage');
        $handle->invoke($service, json_encode($frame, JSON_THROW_ON_ERROR));
    }

    /**
     * @param array<string, mixed> $frame
     */
    private function errorToast(PlayerScreen $screen, array $frame): ShowToastMsg
    {
        $this->dispatchErrorFrame($screen, $frame);

        $screenReflection = new \ReflectionClass($screen);
        $pendingProperty = $screenReflection->getProperty('pendingSyncPlayEvents');
        /** @var list<Msg> $pendingEvents */
        $pendingEvents = $pendingProperty->getValue($screen);

        $this->assertCount(1, $pendingEvents);
        $this->assertInstanceOf(ShowToastMsg::class, $pendingEvents[0]);
        /** @var ShowToastMsg $toast */
        $toast = $pendingEvents[0];

        return $toast;
    }

    public function testKnownErrorCodeToastIsLocalizedInSpanish(): void
    {
        Lang::t('syncplay.unknown_error'); // registers the real catalog directory
        \SugarCraft\Core\I18n\T::setLocale('es');
        $screen = $this->createScreen();

        $toast = $this->errorToast($screen, [
            'type' => 'syncplay_error',
            'protocol_version' => 1,
            'error_code' => 'NOT_IN_GROUP',
            'message' => 'Player is not in a group',
            'timestamp' => 1771000000,
        ]);

        $this->assertSame('Grupo de visionado: No estás en un grupo de visionado.', $toast->message);
    }

    public function testKnownErrorCodeToastIsLocalizedInJapanese(): void
    {
        Lang::t('syncplay.unknown_error');
        \SugarCraft\Core\I18n\T::setLocale('ja');
        $screen = $this->createScreen();

        $toast = $this->errorToast($screen, [
            'type' => 'syncplay_error',
            'protocol_version' => 1,
            'error_code' => 'JOIN_FAILED',
            'message' => 'Could not join the watch group',
            'timestamp' => 1771000000,
        ]);

        $this->assertSame('ウォッチグループ: ウォッチグループに参加できませんでした。', $toast->message);
    }

    public function testLocalizedCodeWinsOverServerEnglishText(): void
    {
        Lang::t('syncplay.unknown_error');
        \SugarCraft\Core\I18n\T::setLocale('es');
        $screen = $this->createScreen();

        $toast = $this->errorToast($screen, [
            'type' => 'syncplay_error',
            'protocol_version' => 1,
            'error_code' => 'CREATE_FAILED',
            'message' => 'raw internal db detail',
            'timestamp' => 1771000000,
        ]);

        $this->assertSame('Grupo de visionado: No se pudo crear el grupo de visionado.', $toast->message);
        $this->assertStringNotContainsString('raw internal db detail', $toast->message);
    }

    public function testUnknownErrorCodeShowsGenericLocalizedLine(): void
    {
        Lang::t('syncplay.unknown_error');
        \SugarCraft\Core\I18n\T::setLocale('ja');
        $screen = $this->createScreen();

        $toast = $this->errorToast($screen, [
            'type' => 'syncplay_error',
            'protocol_version' => 1,
            'error_code' => 'SOME_FUTURE_CODE',
            'message' => 'brand new server diagnostic',
            'timestamp' => 1771000000,
        ]);

        // [S-playback-41, finding phlix-console-playback-012] the raw server
        // diagnostic no longer rides the toast — it goes to the log and the
        // screen gets the localized catalog line behind the brand prefix.
        $this->assertSame('ウォッチグループ: 同期エラーが発生しました。', $toast->message);
        $this->assertStringNotContainsString('brand new server diagnostic', $toast->message);
    }

    public function testUnknownCodeWithoutMessageShowsGenericLocalizedLine(): void
    {
        Lang::t('syncplay.unknown_error');
        $screen = $this->createScreen();

        $toast = $this->errorToast($screen, [
            'type' => 'syncplay_error',
            'protocol_version' => 1,
            'error_code' => 'SOME_FUTURE_CODE',
            'timestamp' => 1771000000,
        ]);

        $this->assertSame('Watch group: A sync error occurred.', $toast->message);
    }

    // ---- Rejection surfacing (event-loop bridge lane, 2026-10-01) ------------

    public function testSocketJoinRejectionSurfacesAsSyncPlayFailedMsgViaCmd(): void
    {
        // The discarded joinRoom promise was the silence: a failed socket
        // join vanished without a trace. The rejection must now ride the Cmd
        // channel to a SyncPlayFailedMsg dispatched into the live loop.
        // Driven end-to-end: default factory + no pump = stopguard rejection.
        $globalEventBefore = \Workerman\Worker::$globalEvent;
        \Workerman\Worker::$globalEvent = null;

        try {
            $transport = new FakeTransport();
            $api = new ApiClient('https://srv', $transport);
            $item = $this->item();
            $playerFactory = static fn (): \SugarCraft\Video\Player => throw new \RuntimeException('unused');
            $screen = new PlayerScreen(
                $item,
                'https://srv',
                $api,
                $playerFactory,
                new SyncPlayService($api),
            );

            $transport->json(200, json_decode(<<<'JSON'
            {
              "success": true,
              "group": {
                "group_id": "sp_cca927fbf4ba11f9",
                "group_name": "Movie Night",
                "member_count": 1,
                "members": {
                  "member_host": {
                    "id": "member_host",
                    "name": "Host One",
                    "is_host": true,
                    "joined_at": 1788300111
                  }
                },
                "host_id": "member_host",
                "current_media_id": null,
                "current_media_duration": 0,
                "playback_position": 0,
                "playback_state": "stopped",
                "queue": [],
                "created_at": 1788300111,
                "last_activity_at": 1788300111
              }
            }
            JSON, true, 512, JSON_THROW_ON_ERROR));

            $room = new SyncPlayGroup('sp_cca927fbf4ba11f9', 'Movie Night', true, 1);
            [, $cmd] = $screen->update(new SyncPlayJoinedMsg($room));

            $this->assertInstanceOf(\Closure::class, $cmd);
            $async = $cmd();
            $this->assertInstanceOf(\SugarCraft\Core\AsyncCmd::class, $async);

            $settled = null;
            $async->promise->then(static function (?\SugarCraft\Core\Msg $msg) use (&$settled): void {
                $settled = $msg;
            });

            $this->assertInstanceOf(SyncPlayFailedMsg::class, $settled);
            // M11 cure flip (console__copywriter M6): the bridge stopguard
            // throw is program-internal prose — under the old shape it rode
            // verbatim into the visible toast ('…: React-loop event bridge
            // …'). Post-cure the user sees the context sentence alone; the
            // bridge detail reaches the log (ExceptionSentences::composed
            // non-API arm). [console-playback-006] the context clause is now
            // the glossary key syncplay.ctx_join_failed — the CON-S18 term
            // ('Could not join watch group'), not the retired wire-jargon
            // 'SyncPlay socket join failed' row.
            $this->assertSame('Could not join watch group.', $settled?->reason ?? '');
            $this->assertStringNotContainsString('React-loop event bridge', $settled?->reason ?? '');
            $this->assertStringNotContainsString('socket', $settled?->reason ?? '');
        } finally {
            \Workerman\Worker::$globalEvent = $globalEventBefore;
        }
    }

    // ---- Single-joiner flow (S-playback-07 / playback-019, playback-055) -----

    /**
     * joinRoom must mirror the joined room into currentRoom exactly as
     * createRoom already does [playback-055]. Before the cure the joiner's
     * currentRoom stayed null: the guard-protected GROUP_STATE label/count
     * rebuild branch was a permanent no-op for joiners and getCurrentRoom()
     * lied about the membership.
     *
     * [S-playback-008] The dial is injected instead of left to the vendor
     * stopguard: this pin names the REST→mirror half, and a stopguard dial now
     * walks down the room it used to leave behind (the cleared shape is pinned
     * in SyncPlayServiceTest). The socket leg stays in flight —
     * onWebSocketConnect has not fired — so the mirror must already hold while
     * the join promise does not settle.
     */
    public function testJoinRoomSetsCurrentRoomForJoiner(): void
    {
        $transport = new FakeTransport();
        $api = new ApiClient('https://srv', $transport);
        $service = new SyncPlayService(
            $api,
            null,
            static fn (string $url): AsyncTcpConnection => new RecordingConnection(),
        );

        $transport->json(200, ['success' => true, 'group' => ['group_id' => 'r-77']]);

        $settled = false;
        $service->joinRoom('r-77', new SyncPlayGroup('r-77', 'Movie Night', true, 3))
            ->then(null, static function (\Throwable $e) use (&$settled): void {
                $settled = true;
            });

        $room = $service->getCurrentRoom();
        $this->assertNotNull($room, 'joinRoom must set currentRoom — the createRoom asymmetry');
        $this->assertSame('r-77', $room?->id, 'identity stays session-authoritative (S414)');
        $this->assertSame('Movie Night', $room?->name, 'the caller-known row becomes the room label');
        $this->assertSame(3, $room?->memberCount);
        $this->assertTrue($service->isInRoom(), 'the REST ack holds the room while the framed channel is still dialing');
        $this->assertFalse($settled, 'the join promise must not settle for a handshake that never completed [S-playback-008]');
    }

    /**
     * The one-arg legacy call shape (every existing service caller) must
     * still land a non-null currentRoom — identity-only, unknown labels.
     * See {@see self::testJoinRoomSetsCurrentRoomForJoiner()} for why the
     * dial is injected [S-playback-008].
     */
    public function testJoinRoomWithoutKnownRoomStillSetsIdentity(): void
    {
        $transport = new FakeTransport();
        $api = new ApiClient('https://srv', $transport);
        $service = new SyncPlayService(
            $api,
            null,
            static fn (string $url): AsyncTcpConnection => new RecordingConnection(),
        );

        $transport->json(200, ['success' => true, 'group' => ['group_id' => 'r-88']]);

        $service->joinRoom('r-88')->then(null, static function (\Throwable $e): void {
        });

        $room = $service->getCurrentRoom();
        $this->assertNotNull($room, 'even the caller-blind join mirrors the room');
        $this->assertSame('r-88', $room?->id);
        $this->assertSame(1, $room?->memberCount, 'joiner count starts at the self-join floor when unknown');
    }

    /**
     * The direct join POSTed joinSyncPlayGroup TWICE [playback-019]: once in
     * the modal Enter handler and once more when onSyncPlayJoined drove
     * joinRoom. Enter now hands the selected list row straight to the join
     * handler so joinRoom is the sole joiner — exactly one join REST per
     * join, and the overlay shows the row's REAL name/member count instead
     * of the default_group_name placeholder the ack-fabrication carried.
     */
    public function testEnterJoinRestsJoinExactlyOnce(): void
    {
        $globalEventBefore = \Workerman\Worker::$globalEvent;
        \Workerman\Worker::$globalEvent = null;

        try {
            $transport = new FakeTransport();
            $api = new ApiClient('https://srv', $transport);
            $playerFactory = static fn (): \SugarCraft\Video\Player => throw new \RuntimeException('unused');
            $screen = new PlayerScreen(
                $this->item(),
                'https://srv',
                $api,
                $playerFactory,
                new SyncPlayService($api),
            );

            // Two identical acks: the cured single joiner consumes the first;
            // the parent's second join POST consumes the second, so the
            // regression measurement is HTTP-count only, never queue-starved.
            $ack = ['success' => true, 'group' => ['group_id' => 'r-42']];
            $transport->json(200, $ack)->json(200, $ack);

            $screen = $this->withModal($screen, SyncPlayModal::open([
                new SyncPlayGroup('r-42', 'Movie Night', true, 3),
            ], 80, 24));

            // Cursor 0 is "Create new room"; one Down lands on the r-42 row.
            [$atRoom] = $screen->update(new KeyMsg(KeyType::Down));
            $this->assertSame(1, $this->modal($atRoom)->cursor());

            [$afterEnter, $cmd] = $atRoom->update(new KeyMsg(KeyType::Enter));
            $this->assertNotNull($cmd);
            $this->assertSame(
                'Movie Night',
                $afterEnter->syncPlayRoomName(),
                'the selected row name lands on the overlay at Enter, no placeholder',
            );
            $this->assertSame(3, $afterEnter->syncPlayMemberCount());

            // Drain the cmd channel: every settled Msg is dispatched back
            // into update() (the Program does the same) so any follow-up
            // join attempt the screen still makes gets exercised and counted.
            $pending = [$cmd];
            $model = $afterEnter;
            $hops = 0;
            while ($pending !== [] && $hops < 5) {
                $hops++;
                $result = (array_shift($pending))();
                $settled = null;
                if ($result instanceof \SugarCraft\Core\AsyncCmd) {
                    $result->promise->then(static function (?\SugarCraft\Core\Msg $msg) use (&$settled): void {
                        $settled = $msg;
                    });
                } elseif ($result instanceof \SugarCraft\Core\Msg) {
                    $settled = $result;
                }
                if ($settled === null) {
                    continue;
                }
                [$model, $follow] = $model->update($settled);
                if ($follow !== null) {
                    $pending[] = $follow;
                }
            }

            $joinPosts = 0;
            foreach ($transport->requests as $req) {
                if (str_ends_with($req['url'], '/join')) {
                    $joinPosts++;
                }
            }
            $this->assertSame(
                1,
                $joinPosts,
                'joinRoom is the single joiner — the Enter handler must not POST join a second time',
            );
        } finally {
            \Workerman\Worker::$globalEvent = $globalEventBefore;
        }
    }

    public function testSyncPlayFailedWithoutModalToastsesInsteadOfVanishing(): void
    {
        // Modal-closed failures used to return silently ("just log"); every
        // socket error after a successful join was invisible. Now: a toast.
        $screen = $this->createScreen();

        [, $cmd] = $screen->update(new SyncPlayFailedMsg('boom'));

        $this->assertInstanceOf(\Closure::class, $cmd);
        $msg = $cmd();
        $this->assertInstanceOf(ShowToastMsg::class, $msg);
        $this->assertSame('Watch group: boom', $msg->message);
    }

    // ---- Member-count law (S-playback-08 / phlix-console-playback-020) -----

    /**
     * Drive a server-shaped frame through the service's real wire path.
     *
     * @param array<string, mixed> $frame
     */
    private function dispatchFrame(PlayerScreen $screen, array $frame): void
    {
        $ref = new \ReflectionClass($screen);
        $svc = $ref->getProperty('syncPlayService');
        /** @var SyncPlayService $service */
        $service = $svc->getValue($screen);

        $handle = new \ReflectionMethod($service, 'handleMessage');
        $handle->invoke($service, json_encode($frame, JSON_THROW_ON_ERROR));
    }

    /**
     * @param array<string, array<string, mixed>> $members keyed by session id
     * @return array<string, mixed>
     */
    private function groupStateFrame(array $members, int $memberCount): array
    {
        return [
            'type' => 'syncplay_group_state',
            'protocol_version' => 1,
            'group' => [
                'members' => $members,
                'host_id' => array_key_first($members),
                'member_count' => $memberCount,
            ],
        ];
    }

    /**
     * Roster-rebuild-before-diff law: handleGroupState replaces $members
     * BEFORE it diffs and fires onMemberLeft, so when the UI sees a
     * SyncPlayMemberLeftMsg the authoritative getMemberCount() already
     * excludes the leaver. The handler must read the count plain (like the
     * joined/group-state handlers): the old `max(1, getMemberCount() - 1)`
     * subtracted a second time, rendering N-2 after one departure.
     * [review console__playback-020]
     */
    public function testMemberLeftHandlerReadsTheRebuiltRosterCount(): void
    {
        $screen = $this->createScreen();

        // The post-departure roster (A, B remain; C left) is what the service
        // holds by the time a member-left event reaches the screen.
        $this->dispatchFrame($screen, $this->groupStateFrame([
            'member-a' => ['id' => 'member-a', 'name' => 'Alice', 'is_host' => true],
            'member-b' => ['id' => 'member-b', 'name' => 'Bob', 'is_host' => false],
        ], 2));

        // Drain the seeded group-state event: overlay shows 2 members.
        [$two] = $screen->update(new WindowSizeMsg(80, 24));
        $this->assertSame(2, $two->syncPlayMemberCount());

        // The departure-diff event lands on top of the rebuilt roster: the
        // count must stay 2, never drop to 1.
        [$after] = $two->update(new SyncPlayMemberLeftMsg('member-c'));
        $this->assertSame(
            2,
            $after->syncPlayMemberCount(),
            'a 2-member roster renders 2 after one member left',
        );
    }

    /**
     * Full wire sequence: 3 members, then a state frame with 2 — the pair of
     * events handleGroupState queues (member-left, then group-state) must
     * settle on the authoritative count, whatever order they drain in.
     */
    public function testMemberLeftViaWireSettlesOnRebuiltRosterCount(): void
    {
        $screen = $this->createScreen();

        $this->dispatchFrame($screen, $this->groupStateFrame([
            'member-a' => ['id' => 'member-a', 'name' => 'Alice', 'is_host' => true],
            'member-b' => ['id' => 'member-b', 'name' => 'Bob', 'is_host' => false],
            'member-c' => ['id' => 'member-c', 'name' => 'Cleo', 'is_host' => false],
        ], 3));
        [$three] = $screen->update(new WindowSizeMsg(80, 24));
        $this->assertSame(3, $three->syncPlayMemberCount());

        $this->dispatchFrame($three, $this->groupStateFrame([
            'member-a' => ['id' => 'member-a', 'name' => 'Alice', 'is_host' => true],
            'member-b' => ['id' => 'member-b', 'name' => 'Bob', 'is_host' => false],
        ], 2));
        [$after] = $three->update(new WindowSizeMsg(80, 24));
        $this->assertSame(2, $after->syncPlayMemberCount());
    }

    // ---- Late group-list vs the create form (S-playback-08 / playback-036) --

    /**
     * A slow-server SyncPlayGroupsLoadedMsg used to replace the modal
     * unconditionally — landing while the user typed a room name wiped the
     * half-filled creation form. The refresh may only touch the rooms-list
     * view; every other state (create form, join in flight, visible error)
     * must survive the late response. [review console__playback-036]
     */
    public function testGroupsLoadedPreservesHalfTypedRoomName(): void
    {
        // Seed the modal exactly as openSyncPlayModal() builds it on 'y';
        // the key path behind the ready-gate is out of scope here, and
        // handleKey captures every keystroke once a modal is open.
        $screen = $this->withModal($this->createScreen(), SyncPlayModal::open([], 80, 24));
        $this->assertSame(0, $this->modal($screen)->state());
        $listed = $screen;

        // Cursor starts on "Create new room": Enter enters the name form.
        [$form] = $listed->update(new KeyMsg(KeyType::Enter));
        $this->assertSame(1, $this->modal($form)->state());

        // Type half a room name.
        $typed = $form;
        foreach (['M', 'o', 'v', 'i', 'e'] as $rune) {
            [$typed] = $typed->update(new KeyMsg(KeyType::Char, $rune));
        }
        $this->assertSame('Movie', $this->modal($typed)->roomName());

        // The late list response lands mid-typing.
        [$after] = $typed->update(new SyncPlayGroupsLoadedMsg([
            new SyncPlayGroup('r1', 'Some Public Room', true, 4),
        ]));

        $preserved = $this->modal($after);
        $this->assertSame(1, $preserved->state(), 'still on the create form');
        $this->assertSame('Movie', $preserved->roomName(), 'the half-typed room name survives');

        // The gate must not invert: on the list view the refresh still lands.
        [$refreshed] = $listed->update(new SyncPlayGroupsLoadedMsg([
            new SyncPlayGroup('r1', 'Some Public Room', true, 4),
        ]));
        $listModal = $this->modal($refreshed);
        $this->assertSame(0, $listModal->state());
        $this->assertCount(1, $listModal->rooms(), 'the list view still refreshes');
    }

    /**
     * Read the private syncPlayModal off a (possibly cloned) screen model.
     */
    private function modal(PlayerScreen $screen): SyncPlayModal
    {
        $ref = new \ReflectionClass($screen);
        $p = $ref->getProperty('syncPlayModal');
        $modal = $p->getValue($screen);
        $this->assertInstanceOf(SyncPlayModal::class, $modal);

        return $modal;
    }

    /**
     * Seed the private syncPlayModal on a fresh screen model.
     */
    private function withModal(PlayerScreen $screen, SyncPlayModal $modal): PlayerScreen
    {
        $ref = new \ReflectionClass($screen);
        $p = $ref->getProperty('syncPlayModal');
        $p->setValue($screen, $modal);

        return $screen;
    }

    // ---- Room overlay beneath the pickers (S-playback-055 / console-playback-073) --

    /**
     * The five picker early-returns in view() used to composite their box
     * straight over the bare base frame, so opening C/A/S/v/Z mid-party hid
     * the room overlay the join modal already preserved: room identity,
     * member count and sync status all vanished for as long as the picker
     * was open [finding console-playback-073]. The overlay now composes
     * beneath every box, exactly as the modal path already did.
     *
     * @return array<string, array{string, \Closure(): object, string}>
     */
    public static function pickerOverlays(): array
    {
        return [
            'chapter' => [
                'chapterMenu',
                static fn (): ChapterList => ChapterList::open(
                    [new Chapter(start: 0.0, end: 60.0, title: 'Cap 0')],
                    0.0,
                    80,
                    24,
                ),
                'Cap 0',
            ],
            'audio track' => [
                'audioTrackMenu',
                static fn (): AudioTrackList => AudioTrackList::open(
                    [StreamAudioTrack::fromArray([
                        'id' => 'track-0', 'codec' => 'aac', 'language' => 'en-US',
                        'channels' => 2, 'title' => null,
                    ])],
                    null,
                    80,
                    24,
                ),
                'en-US (2 ch)',
            ],
            'subtitle track' => [
                'subtitleTrackMenu',
                static fn (): SubtitleTrackList => SubtitleTrackList::open(
                    [StreamSubtitleTrack::fromArray([
                        'id' => 'sub-0', 'codec' => 'srt', 'language' => 'en', 'label' => 'English',
                    ])],
                    null,
                    80,
                    24,
                ),
                'Off',
            ],
            'quality' => [
                'qualityMenu',
                static fn (): QualityMenu => QualityMenu::open(
                    [Rendition::fromArray(['id' => '720p', 'label' => '720p', 'url' => '/hls/j1/media_v720p.m3u8'])],
                    null,
                    80,
                    24,
                ),
                'Auto (recommended)',
            ],
            'sleep timer' => [
                'sleepTimerMenu',
                static fn (): SleepTimerMenu => SleepTimerMenu::open(0, 80, 24),
                '15 minutes',
            ],
        ];
    }

    /** Seed the private party state the overlay renders from. */
    private function withRoom(PlayerScreen $screen): PlayerScreen
    {
        $ref = new \ReflectionClass($screen);
        $ref->getProperty('syncPlayRoomName')->setValue($screen, 'Movie Night');
        $ref->getProperty('syncPlayMemberCount')->setValue($screen, 3);
        $ref->getProperty('syncPlayStatus')->setValue($screen, 'Synced');

        return $screen;
    }

    /** Seed one of the five private picker overlays. */
    private function withPicker(PlayerScreen $screen, string $property, object $menu): PlayerScreen
    {
        (new \ReflectionClass($screen))->getProperty($property)->setValue($screen, $menu);

        return $screen;
    }

    /**
     * A party-state picker frame shows room identity, member count and sync
     * status under the picker box — and the picker box is still there on top.
     */
    #[DataProvider('pickerOverlays')]
    public function testPartyPickerFrameKeepsTheRoomOverlayBeneathTheBox(
        string $property,
        \Closure $makeMenu,
        string $pickerNeedle,
    ): void {
        $screen = $this->withPicker($this->withRoom($this->createScreen()), $property, $makeMenu());

        $view = Ansi::strip($screen->view());

        $this->assertStringContainsString('Movie Night', $view, $property . ' must not hide the room identity');
        $this->assertStringContainsString('(3)', $view, $property . ' must not hide the member count');
        $this->assertStringContainsString('Synced', $view, $property . ' must not hide the sync status');
        $this->assertStringContainsString($pickerNeedle, $view, 'the picker box itself still renders on top');

        // The picker genuinely layers OVER the overlay-bearing frame — the
        // frame with the picker open differs from the same party frame with
        // it closed (the box + its dim veil), so the assertions above are
        // reading a composited stack, not one box alone.
        $bare = Ansi::strip($this->withRoom($this->createScreen())->view());
        $this->assertNotSame($bare, $view, 'the picker box rides above the overlay frame');
    }

    /**
     * No-overlay mutation: solo playback (room name unset) must keep the
     * picker frames overlay-free — the cure must not paint a phantom room.
     */
    #[DataProvider('pickerOverlays')]
    public function testSoloPickerFrameCarriesNoRoomOverlay(
        string $property,
        \Closure $makeMenu,
        string $pickerNeedle,
    ): void {
        $screen = $this->withPicker($this->createScreen(), $property, $makeMenu());

        $view = Ansi::strip($screen->view());

        $this->assertStringContainsString($pickerNeedle, $view, 'sanity: the picker box renders');
        $this->assertStringNotContainsString('Movie Night', $view, 'solo frames carry no room identity');
        $this->assertStringNotContainsString('◉', $view, 'solo frames carry no overlay box');
    }

    // ---- Frame-pump re-arm on remote commands (S-playback-002 / console-playback-002) --

    /** @return list<RgbFrame> content is irrelevant; the double just replays these. */
    private function frames(int $count): array
    {
        $frames = [];
        for ($i = 0; $i < $count; $i++) {
            $frames[] = new RgbFrame(str_repeat("\x20\x30\x40", 64), 8, 8);
        }

        return $frames;
    }

    /** Seed the private inner through the real PlayerReadyMsg path. */
    private function withInner(PlayerScreen $screen, Player $player): PlayerScreen
    {
        [$ready] = $screen->update(new PlayerReadyMsg($player));

        return $ready;
    }

    /** A live (playing, not ended) inner: fromDecoder paused + onReady's auto-play Space. */
    private function playingScreen(): PlayerScreen
    {
        $decoder = new FakeDecoder($this->frames(2401));
        $player = Player::fromDecoder(
            $decoder,
            fps: 24.0,
            totalFrames: 2400,
            videoPath: '/fake',
            paused: true,
        );

        return $this->withInner($this->createScreen(), $player);
    }

    /** A paused inner: the auto-play Space toggle lands on paused instead. */
    private function pausedScreen(): PlayerScreen
    {
        $decoder = new FakeDecoder($this->frames(2401));
        $player = Player::fromDecoder(
            $decoder,
            fps: 24.0,
            totalFrames: 2400,
            videoPath: '/fake',
            paused: false,
        );

        return $this->withInner($this->createScreen(), $player);
    }

    /** An ended inner: an empty decoder runs out on the first tick (non-loop → ended). */
    private function endedScreen(): PlayerScreen
    {
        $emptyInner = Player::fromDecoder(
            new FakeDecoder([]),
            fps: 24.0,
            totalFrames: 0,
            videoPath: '/fake',
            paused: false,
        );
        [$ended] = $emptyInner->update(new VideoTickMsg());
        $this->assertInstanceOf(Player::class, $ended);
        $this->assertTrue($ended->ended, 'the empty decoder ends the player');

        return $this->withInner($this->createScreen(), $ended);
    }

    /** Assert a returned Cmd is the frame-pump arm: a TickRequest producing a video tick. */
    private function assertTickArm(?\Closure $cmd): void
    {
        $this->assertNotNull($cmd, 'a remote resume must re-arm the frame pump');
        $request = $cmd();
        $this->assertInstanceOf(TickRequest::class, $request);
        $this->assertInstanceOf(VideoTickMsg::class, ($request->produce)());
    }

    /**
     * The finding: a remote play while locally paused only flipped the status
     * line — the pump had stopped at the pause (updateTick returns no
     * follow-up Cmd when paused) and nothing re-armed it, so the picture
     * never moved again. seekBy's re-arm law, applied to remote traffic.
     */
    public function testRemotePlayWhilePausedReArmsTheFramePump(): void
    {
        $screen = $this->pausedScreen();
        $this->assertFalse($screen->isPlaying(), 'sanity: the inner is paused');

        [, $cmd] = $screen->update(new SyncPlayPlaybackCommandMsg(
            new SyncPlayPlaybackCommand('play', 10_000, 0),
        ));

        $this->assertTickArm($cmd);
    }

    /** Same law on the ended→play edge: the ended pump must restart. */
    public function testRemotePlayWhileEndedReArmsTheFramePump(): void
    {
        $screen = $this->endedScreen();

        [, $cmd] = $screen->update(new SyncPlayPlaybackCommandMsg(
            new SyncPlayPlaybackCommand('play', 10_000, 0),
        ));

        $this->assertTickArm($cmd);
    }

    /** seekBy's exact case mirrored: a remote seek landing on an ended player re-arms. */
    public function testRemoteSeekWhileEndedReArmsTheFramePump(): void
    {
        $screen = $this->endedScreen();

        [, $cmd] = $screen->update(new SyncPlayPlaybackCommandMsg(
            new SyncPlayPlaybackCommand('seek', 10_000, 0),
        ));

        $this->assertTickArm($cmd);
    }

    /** The pause arm must never arm a tick: pausing kills the pump, it does not restart it. */
    public function testRemotePauseArmsNoTick(): void
    {
        $screen = $this->playingScreen();

        [, $cmd] = $screen->update(new SyncPlayPlaybackCommandMsg(
            new SyncPlayPlaybackCommand('pause', 10_000, 0),
        ));

        $this->assertNull($cmd, 'a remote pause must not emit a tick Cmd');
    }

    /**
     * The no-double-pump half of the law: a normally-playing inner already has
     * a tick in flight, so a redundant remote play (or a plain seek) must not
     * append a second one.
     */
    public function testRemotePlayWhilePlayingArmsNoSecondTick(): void
    {
        $screen = $this->playingScreen();
        $this->assertTrue($screen->isPlaying(), 'sanity: the inner is playing');

        [, $play] = $screen->update(new SyncPlayPlaybackCommandMsg(
            new SyncPlayPlaybackCommand('play', 10_000, 0),
        ));
        $this->assertNull($play, 'a still-playing inner has its tick in flight');

        [, $seek] = $screen->update(new SyncPlayPlaybackCommandMsg(
            new SyncPlayPlaybackCommand('seek', 20_000, 0),
        ));
        $this->assertNull($seek, 'a seek while playing needs no new tick (seekBy law)');
    }

    // ---- Silent terminal states (S-playback-031 / console-playback-037, -038) --

    /**
     * console-playback-038: the terminal verdict (the ladder died and the room
     * came down BEFORE the echo, so isInRoom() is already false) used to rewrite
     * the overlay string only — invisible under `f`. It now arms the degraded
     * flag AND fires exactly one warning toast.
     */
    public function testTerminalGroupLossFiresOneShotWarningToast(): void
    {
        $screen = $this->createScreen();

        [, $cmd] = $screen->update(new SyncPlayDisconnectedMsg(true));
        $this->assertInstanceOf(\Closure::class, $cmd, 'the terminal verdict must speak');
        $toast = $cmd();
        $this->assertInstanceOf(ShowToastMsg::class, $toast);
        $this->assertSame(ToastType::Warning, $toast->type, 'a loss is a warning, not an error');
        $this->assertSame('Watch group lost — playback continues without the group.', $toast->message);

        // Throttle pin: the episode's second terminal echo stays silent.
        [, $again] = $screen->update(new SyncPlayDisconnectedMsg(true));
        $this->assertNull($again, 'one notice per episode — the latch is shared across clones');
    }

    /**
     * The recoverable rung (a dropped socket with the session still live) keeps
     * the old quiet overlay line: the toast belongs to the FINAL verdict only.
     */
    public function testRecoverableRungEchoStaysQuiet(): void
    {
        $screen = $this->createScreen();

        [, $cmd] = $screen->update(new SyncPlayDisconnectedMsg(false));
        $this->assertNull($cmd, 'a live ladder still has hope — no warning for a rung');

        // A terminal echo while the service still holds its room is a rung by
        // the same law (attemptReconnect clears state BEFORE echoing true).
        $service = (new \ReflectionClass($screen))->getProperty('syncPlayService')->getValue($screen);
        (new \ReflectionClass($service))->getProperty('session')
            ->setValue($service, new SyncPlaySession('room-1', 'https://srv'));
        [, $held] = $screen->update(new SyncPlayDisconnectedMsg(true));
        $this->assertNull($held, 'wasIntentional=true with a live session is not the terminal verdict');
    }

    /**
     * The degraded glyph: while chrome is hidden (`f`) the ⚠ row is the one
     * surface naming the loss; with the group healthy the hidden frame stays
     * pixel-identical to before the cure.
     */
    public function testDegradedGlyphSurvivesHiddenChrome(): void
    {
        $ref = new \ReflectionClass(PlayerScreen::class);

        $degraded = $this->playingScreen();
        $ref->getProperty('chromeHidden')->setValue($degraded, true);
        $ref->getProperty('syncPlayDegraded')->setValue($degraded, true);
        $view = Ansi::strip($degraded->view());
        $this->assertStringContainsString('⚠', $view, 'the degraded line rides the chrome-hidden frame');
        $this->assertStringContainsString('Reconnect failed', $view, 'and it names the loss');

        $healthy = $this->playingScreen();
        $ref->getProperty('chromeHidden')->setValue($healthy, true);
        $this->assertStringNotContainsString('⚠', Ansi::strip($healthy->view()), 'no phantom degradation on a healthy frame');
    }

    /**
     * console-playback-037: the timer expiry paused the video with no
     * explanation. Now a one-shot info notice rides the pause, and the freeze
     * itself still happens.
     */
    public function testSleepTimerFirePausesAndNoticesOnce(): void
    {
        $screen = $this->playingScreen();

        [$after, $cmd] = $screen->update(new SleepTimerFireMsg());
        $this->assertFalse($after->isPlaying(), 'the pause is still the core behaviour');
        $this->assertInstanceOf(\Closure::class, $cmd);
        $toast = $cmd();
        $this->assertInstanceOf(ShowToastMsg::class, $toast);
        $this->assertSame(ToastType::Info, $toast->type);
        $this->assertSame('Sleep timer expired — playback paused.', $toast->message);

        // Throttle pin: a re-dispatched fire (clone rebuild, tick race) stays silent.
        [, $again] = $after->update(new SleepTimerFireMsg());
        $this->assertNull($again, 'one notice per episode');
    }
}
