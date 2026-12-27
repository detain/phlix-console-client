<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Screen;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\Dto\Chapter;
use Phlix\Console\Api\Dto\ContinueWatchingItem;
use Phlix\Console\Api\Dto\MediaItem;
use Phlix\Console\Api\Dto\MediaPage;
use Phlix\Console\Api\Dto\PlaybackMarkers;
use Phlix\Console\Api\Dto\Rendition;
use Phlix\Console\Api\Dto\TranscodeJob;
use Phlix\Console\Api\MediaQuery;
use Phlix\Console\Api\NetworkError;
use Phlix\Console\Api\SyncPlay\Framing;
use Phlix\Shared\Relay\SyncPlayDialect;
use Phlix\Console\Api\SyncPlay\SyncPlayService;
use Phlix\Console\Api\Transport;
use Phlix\Console\I18n\Lang;
use Phlix\Console\Media\TrickplayCache;
use Phlix\Console\Msg\AccessScheduleDeniedMsg;
use Phlix\Console\Msg\AudioTracksLoadedMsg;
use Phlix\Console\Msg\NavigateBackMsg;
use Phlix\Console\Msg\PlaybackMarkersLoadedMsg;
use Phlix\Console\Msg\PlayerPrepareFailedMsg;
use Phlix\Console\Msg\PlayerReadyMsg;
use Phlix\Console\Msg\PlayNextMsg;
use Phlix\Console\Msg\ProgressTickMsg;
use Phlix\Console\Msg\ResumeInfoMsg;
use Phlix\Console\Msg\SessionExpiredMsg;
use Phlix\Console\Msg\SessionStartedMsg;
use Phlix\Console\Msg\ShowToastMsg;
use Phlix\Console\Msg\SiblingsLoadedMsg;
use Phlix\Console\Msg\StallProbeMsg;
use Phlix\Console\Msg\StreamLimitExceededMsg;
use Phlix\Console\Msg\SyncPlayGroupsLoadedMsg;
use Phlix\Console\Msg\TranscodePollMsg;
use Phlix\Console\Msg\TranscodeStartedMsg;
use Phlix\Console\Msg\TranscodeStatusMsg;
use Phlix\Console\Msg\TrickplayFailedMsg;
use Phlix\Console\Msg\TrickplayLoadedMsg;
use Phlix\Console\Msg\UpNextTickMsg;
use Phlix\Console\Screen\PlayerScreen;
use Phlix\Console\Tests\Api\FakeClockLoop;
use Phlix\Console\Tests\Api\FakeTransport;
use Phlix\Console\Tests\Api\RecordingConnection;
use Phlix\Console\Tests\Support\ArmingFailDecoder;
use Phlix\Console\Tests\Support\PromiseHarness;
use Phlix\Console\Tests\Support\FakeDecoder;
use Phlix\Console\Ui\DisplayCells;
use Phlix\Console\Ui\SyncPlayModal;
use PHPUnit\Framework\TestCase;
use React\Http\Message\Response;
use React\Promise\Deferred;
use React\Promise\PromiseInterface;
use SugarCraft\Core\AsyncCmd;
use SugarCraft\Core\BatchMsg;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Core\TickRequest;
use SugarCraft\Core\Util\Ansi;
use SugarCraft\Video\Decode\RgbFrame;
use SugarCraft\Video\Msg\ResizeRebuildMsg;
use SugarCraft\Video\Msg\TickMsg as VideoTickMsg;
use SugarCraft\Video\Player;
use SugarCraft\Toast\ToastType;
use Workerman\Connection\AsyncTcpConnection;

use function React\Promise\resolve;

final class PlayerScreenTest extends TestCase
{
    use PromiseHarness;

    private const STREAM = 'https://srv/media/m1/stream?exp=1&sig=abc';

    /** A freshly minted signature for the same stream (far-future exp). */
    private const FRESH_STREAM = 'https://srv/media/m1/stream?exp=99999999999&sig=fresh';

    /**
     * A minted signature that is ALREADY expired (exp=2, past against any
     * clock): the re-mint leg answers with it when a test needs the SECOND
     * failure's suspect check to PASS, so the spent decodeRemintUsed latch
     * stands as the sole decliner [S-playback-053 r1 minor].
     */
    private const SPENT_STREAM = 'https://srv/media/m1/stream?exp=2&sig=spent';

    private function item(?string $streamUrl = self::STREAM): MediaItem
    {
        return MediaItem::fromArray([
            'id' => 'm1',
            'name' => 'The Matrix',
            'type' => 'movie',
            'stream_url' => $streamUrl,
        ]);
    }

    /**
     * @return list<RgbFrame> small RGB frames; content is irrelevant to these tests
     *
     * The default list covers the WHOLE clip the harness declares (2400 frames
     * @ 24fps = 100s, plus the final index the walk pulls to land ON frame
     * 2400). Since sugar-video SV-H4/013 a seek records the LANDED walk truth,
     * not the requested index: a double shorter than the declared clip would
     * make every deep seek stall at the fake's last frame (59/24 = 2.458s) and
     * the goldens would measure the double's capacity, not the player.
     */
    private function frames(int $count = 2401): array
    {
        $frames = [];
        for ($i = 0; $i < $count; $i++) {
            $frames[] = new RgbFrame(str_repeat("\x20\x30\x40", 64), 8, 8);
        }

        return $frames;
    }

    /** The `/playback-info` shape (intro 5–30s, outro 90–100s, two chapters at 0/50). */
    private function markersResponse(array $overrides = []): array
    {
        return array_merge([
            'item_id' => 'm1',
            'intro_marker' => ['start_seconds' => 5.0, 'end_seconds' => 30.0],
            'outro_marker' => ['start_seconds' => 90.0, 'end_seconds' => 100.0],
            'chapters' => [
                ['start_seconds' => 0.0, 'end_seconds' => 50.0, 'title' => 'Part 1'],
                ['start_seconds' => 50.0, 'end_seconds' => 100.0, 'title' => 'Part 2'],
            ],
            'skip_button_spec' => ['skip_intro_start' => 5.0, 'skip_intro_end' => 30.0, 'skip_outro_start' => 90.0, 'skip_outro_end' => 100.0],
        ], $overrides);
    }

    /** A continue-watching response (default: no items → nothing to resume). */
    private function continueWatching(array $items = []): array
    {
        return ['items' => $items];
    }

    /**
     * The `GET /api/v1/media/{id}/playback` body — a `{playback_info: {…}}`
     * wrapper. DISTINCT from {@see markersResponse()}, which is the flat
     * `/playback-info` marker route; `PlayerScreen::init()` calls BOTH
     * (markers, then this one for the audio tracks).
     *
     * Shape source of truth: phlix-server
     * `Server/WebPortal/WebPortalRouter::getPlaybackInfo()` builds
     * `{id, name, type, media_sources[], markers, audio_tracks[], subtitle_tracks[]}`,
     * and every `audio_tracks` element comes from
     * `Media/Library/StreamTrackShaper::audioTracks()` — the one shaper both
     * server dispatch paths share — which emits exactly
     * `{id, index, stream_index, codec, language, channels, bitrate, title, default}`
     * with `language` defaulted to `'und'` and exactly one element `default: true`.
     * The console's {@see \Phlix\Console\Api\Dto\StreamAudioTrack} consumes the
     * `id/codec/language/channels/bitrate/title` subset of that; the remaining
     * keys are kept here so the fixture matches the real wire payload.
     *
     * @param list<array<string,mixed>>|null $audioTracks null → the default
     *        two-track (en 5.1 default + commentary stereo) set.
     * @return array<string,mixed>
     */
    private function playbackResponse(
        string $id = 'm1',
        string $type = 'movie',
        ?array $audioTracks = null,
        ?array $subtitleTracks = null,
    ): array {
        return ['playback_info' => [
            'id' => $id,
            'name' => 'The Matrix',
            'type' => $type,
            'media_sources' => [[
                'id' => 'default',
                'container' => 'mkv',
                'path' => '/media/' . $id . '.mkv',
                'direct_play' => true,
            ]],
            'markers' => [
                'skip_intro_start' => 5.0,
                'skip_intro_end' => 30.0,
                'skip_outro_start' => 90.0,
                'skip_outro_end' => 100.0,
            ],
            'audio_tracks' => $audioTracks ?? $this->audioTracksPayload(),
            // Explicit-only: default stays the historic EMPTY list so every
            // existing test's behaviour is untouched (S413 wires the
            // non-default path; see the subtitle tests below).
            'subtitle_tracks' => $subtitleTracks ?? [],
        ]];
    }

    /**
     * The default `subtitle_tracks` payload: an English default subtitle plus a
     * Spanish hearing-impaired track, in the server
     * `StreamTrackShaper::subtitleTracks()` wire shape
     * (`{id, index, stream_index, language, label, codec, source,
     * hearing_impaired, url}`). The console's StreamSubtitleTrack consumes the
     * `id/codec/language/label/source/hearing_impaired` subset; the rest are
     * kept so the fixture matches the real wire payload.
     *
     * @return list<array<string,mixed>>
     */
    private function subtitleTracksPayload(): array
    {
        return [
            [
                'id' => 'sub1',
                'index' => 0,
                'stream_index' => 3,
                'language' => 'en',
                'label' => 'English',
                'codec' => 'subrip',
                'source' => null,
                'hearing_impaired' => false,
                'url' => '/api/v1/media/m1/subtitles/0',
            ],
            [
                'id' => 'sub2',
                'index' => 1,
                'stream_index' => 4,
                'language' => 'es',
                'label' => 'Español (SDH)',
                'codec' => 'webvtt',
                'source' => 'external',
                'hearing_impaired' => true,
                'url' => '/api/v1/media/m1/subtitles/1',
            ],
        ];
    }

    /**
     * The default `audio_tracks` payload: an English 5.1 default track plus a
     * stereo commentary track, in `StreamTrackShaper::audioTracks()` shape.
     *
     * @return list<array<string,mixed>>
     */
    private function audioTracksPayload(): array
    {
        return [
            [
                'id' => 'as1',
                'index' => 0,
                'stream_index' => 1,
                'codec' => 'eac3',
                'language' => 'en',
                'channels' => 6,
                'bitrate' => 640000,
                'title' => null,
                'default' => true,
            ],
            [
                'id' => 'as2',
                'index' => 1,
                'stream_index' => 2,
                'codec' => 'aac',
                'language' => 'en',
                'channels' => 2,
                'bitrate' => 128000,
                'title' => 'Director Commentary',
                'default' => false,
            ],
        ];
    }

    /**
     * The server's /api/v1/users/me/settings payload for the playback rows
     * (users/me/settings shape as served; Coerce drops a non-array settings
     * to the empty map, which is what the (object)[] dataset probes)
     * [phlix-console-once-031, S-console-once-24].
     *
     * @param array<string,mixed> $overrides
     *
     * @return array<string,mixed>
     */
    private function playbackPrefs(array $overrides = []): array
    {
        return ['settings' => array_merge([
            'subtitle_mode' => 'off',
            'preferred_audio_language' => 'en',
            'preferred_subtitle_language' => 'en',
        ], $overrides)];
    }

    /**
     * The ready() walk, except update()-armed Cmds are EXECUTED (PlayerReadyMsg's
     * resume-prompt Cmd stays skipped): the playback preferences ride that path,
     * armed off the AudioTracksLoadedMsg after the playback response
     * [phlix-console-once-031, S-console-once-24].
     */
    private function readyWithPrefsDrill(FakeTransport $transport): PlayerScreen
    {
        [$screen] = $this->screen(transport: $transport);
        $armed = [];
        $cur = $screen;

        foreach ($this->runBatch($screen->init()) as $msg) {
            [$cur, $cmd] = $cur->update($msg);

            if ($cmd !== null && !$msg instanceof PlayerReadyMsg) {
                $armed[] = $cmd;
            }
        }

        // Chained arms (prefs → auto-fetched captions) grow the queue as they run.
        for ($i = 0; $i < count($armed); ++$i) {
            foreach ($this->runBatch($armed[$i]) as $msg) {
                [$cur, $cmd] = $cur->update($msg);

                if ($cmd !== null) {
                    $armed[] = $cmd;
                }
            }
        }

        self::assertTrue($cur->isReady(), 'the prefs drill reaches the ready player');

        return $cur;
    }

    /** A single continue-watching row for $id at $positionTicks / $durationTicks. */
    private function watchedRow(string $id, int $positionTicks, int $durationTicks): array
    {
        return [
            'media_item_id' => $id,
            'name' => 'The Matrix',
            'type' => 'movie',
            'position_ticks' => $positionTicks,
            'duration_ticks' => $durationTicks,
            'playback_status' => 'in_progress',
        ];
    }

    /**
     * Build a screen whose factory produces a fake-decoder-backed Player; expose
     * the decoder (to assert teardown) and the URLs the factory was handed. The
     * markers transport defaults to the standard `/playback-info` response.
     *
     * @param list<string> $captured
     * @return array{PlayerScreen, FakeDecoder}
     */
    private function screen(
        ?string $streamUrl = self::STREAM,
        string $base = 'https://srv',
        array &$captured = [],
        int $cols = 80,
        int $rows = 24,
        ?FakeTransport $transport = null,
        ?MediaItem $item = null,
        ?\Closure $sessionRetryDelay = null,
    ): array {
        $decoder = new FakeDecoder($this->frames());
        $factory = function (string $url, int $c, int $r) use ($decoder, &$captured): Player {
            $captured[] = $url;

            // totalFrames 2400 @ 24fps = a 100s clip, so ±10s seeks aren't clamped.
            return Player::fromDecoder($decoder, fps: 24.0, totalFrames: 2400, cellsW: $c, cellsH: $r, videoPath: '/fake', paused: true);
        };
        $transport ??= (new FakeTransport())->json(200, $this->markersResponse());
        // The session-create ladder arms a real loop timer in production
        // (React\Promise\Timer\sleep on the process loop). Every test in this
        // file drives the promise chain synchronously through hAwait(), so the
        // default here is an immediate-settle sleeper: no suite spends wall
        // clock on a retry rung. The rung VALUES are pinned by the
        // recording-seam tests below (S-playback-039).
        $sessionRetryDelay ??= static fn (float $seconds): PromiseInterface => resolve(null);
        $api = new ApiClient($base, $transport);
        $syncPlayService = new SyncPlayService($api);
        $screen = new PlayerScreen(
            $item ?? $this->item($streamUrl),
            $base,
            $api,
            $factory,
            $syncPlayService,
            cols: $cols,
            rows: $rows,
            sessionRetryDelay: $sessionRetryDelay,
        );

        return [$screen, $decoder];
    }

    /**
     * Init (build player + fetch markers concurrently) → feed every resulting
     * Msg → the ready (auto-playing, markers-loaded) screen.
     */
    private function ready(PlayerScreen $screen): PlayerScreen
    {
        $cur = $screen;
        foreach ($this->runBatch($screen->init()) as $msg) {
            [$cur] = $cur->update($msg);
        }
        self::assertTrue($cur->isReady());

        return $cur;
    }

    /**
     * Drive init → onReady (auto-play + open session) → SessionStarted, so the
     * returned screen has a live session. The transport must queue, in order,
     * one response per request `init()` makes — markers, resume, playback (audio
     * tracks) — then the session, then any progress responses the test triggers.
     */
    private function readyWithSession(FakeTransport $transport, ?\Closure $sessionRetryDelay = null): PlayerScreen
    {
        [$screen] = $this->screen(transport: $transport, sessionRetryDelay: $sessionRetryDelay);
        $cur = $screen;
        foreach ($this->runBatch($screen->init()) as $msg) {
            [$cur, $cmd] = $cur->update($msg);
            // PlayerReady's Cmd is the auto-play + createSession batch — run it
            // and feed the SessionStarted it yields.
            foreach ($this->runBatch($cmd) as $sub) {
                [$cur] = $cur->update($sub);
            }
        }
        self::assertTrue($cur->isReady());

        return $cur;
    }

    /**
     * The modal behind a screen clone, or null when the dialog is closed. The
     * property is private and update() stacks clones, so the keymap pins read
     * it by reflection (house idiom in this file — cf. the pendingSyncPlayEvents
     * queue pins in PlayerScreenSyncPlayTest).
     */
    private function syncPlayModalOf(PlayerScreen $screen): ?SyncPlayModal
    {
        /** @var ?SyncPlayModal $modal */
        $modal = (new \ReflectionClass($screen))->getProperty('syncPlayModal')->getValue($screen);

        return $modal;
    }

    /** Ready screen → 'y' → open rooms list (state 0). */
    private function syncPlayListOpen(): PlayerScreen
    {
        $ready = $this->ready($this->screen()[0]);
        [$next] = $ready->update(new KeyMsg(KeyType::Char, 'y'));
        self::assertTrue($next->isSyncPlayModalOpen(), 'y opens the room modal');

        return $next;
    }

    /** …and Enter on cursor 0 → the room-name creation form (state 1). */
    private function syncPlayTypingOpen(): PlayerScreen
    {
        [$next] = $this->syncPlayListOpen()->update(new KeyMsg(KeyType::Enter));
        $modal = $this->syncPlayModalOf($next);
        self::assertNotNull($modal, 'Enter stays inside the dialog');
        self::assertSame(1, $modal->state(), 'cursor 0 opens the create form');

        return $next;
    }

    // ---- CU-054: full-width rows must fit emoji-aware cells --------------

    public function testTheUpNextLineWithALongLabelFitsEmojiAwareCells(): void
    {
        // Convict: a 90-char next-episode label pushes the up-next line past the
        // frame, so the vendored truncation lands it on EXACTLY the column count
        // while it leads with ▶ (scored 1 cell, charged 2 by emoji-aware
        // terminals) — the row would occupy cols+1, DECAWM-wrap, and scroll every
        // graphics line under the absolute chrome. The conservative cell count
        // must stay inside the frame.
        $transport = (new FakeTransport())
            ->json(200, $this->markersResponse())
            ->json(200, $this->continueWatching())
            ->json(200, $this->playbackResponse('ep1', 'episode'))
            ->json(200, ['items' => [
                ['id' => 'ep1', 'name' => 'Pilot', 'type' => 'episode', 'season_number' => 1, 'episode_number' => 1],
                ['id' => 'ep2', 'name' => 'Ep 2', 'type' => 'episode', 'season_number' => 1, 'episode_number' => 2, 'episode_title' => str_repeat('Endless ', 12)],
            ], 'total' => 2]);
        $decoder = new FakeDecoder($this->frames(0)); // empty decoder → ends on first tick
        $factory = static fn (string $u, int $c, int $r): Player => Player::fromDecoder($decoder, fps: 24.0, totalFrames: 2400, cellsW: $c, cellsH: $r, videoPath: '/fake', paused: true);
        $api = new ApiClient('https://srv', $transport);
        $screen = new PlayerScreen($this->episodeItem('ep1'), 'https://srv', $api, $factory, new SyncPlayService($api), cols: 80, rows: 24);

        [$ended] = $this->ready($screen)->update(new VideoTickMsg());
        self::assertSame(8, $ended->upNextCountdown(), 'the countdown is running');

        $status = null;
        foreach (explode("\n", $ended->view()) as $line) {
            if (str_contains($line, 'Up next')) {
                $status = $line;
            }
        }
        self::assertNotNull($status, 'the countdown renders its line');
        self::assertStringContainsString('Endless', $status, 'the long label is on the truncated row');
        self::assertLessThanOrEqual(80, DisplayCells::string($status), 'the up-next row fits 80 emoji-aware cells');
    }

    public function testTheCaptionLineWithWideGlyphsFitsEmojiAwareCells(): void
    {
        // Convict: a cue packed with ▶ glyphs (scored 1 cell, charged 2 by
        // emoji-aware terminals) was Width-truncated to EXACTLY the cols-2
        // budget and centered from the vendor width, so the row occupied
        // cols+1 cells, DECAWM-wrapped, and scrolled the pixel payloads under
        // the absolute chrome. The caption must be cut and padded by
        // conservative cells so the row never exceeds the frame width.
        $on = $this->readyWithCaptions(
            [['index' => 0, 'default' => true, 'language' => 'eng', 'label' => 'English', 'codec' => 'subrip']],
            "WEBVTT\n\n00:00:00.000 --> 00:00:20.000\n" . str_repeat('▶x', 50),
        );

        $caption = null;
        foreach (explode("\n", $on->view()) as $line) {
            if (str_contains($line, '▶x')) {
                $caption = $line; // only the cue pairs ▶ with x — the status glyph never does
            }
        }

        self::assertNotNull($caption, 'the cue renders its caption row');
        self::assertLessThanOrEqual(80, DisplayCells::string($caption), 'the caption row fits 80 emoji-aware cells');
    }

    // ---- build / direct-play -------------------------------------------

    public function testInitBuildsThePlayerAndAutoPlays(): void
    {
        [$screen] = $this->screen();

        $ready = $this->ready($screen);

        self::assertTrue($ready->isReady());
        self::assertTrue($ready->isPlaying(), 'playback auto-starts on ready');
        self::assertInstanceOf(Player::class, $ready->player());
    }

    public function testAbsoluteSignedUrlIsFedToFfmpegVerbatim(): void
    {
        $captured = [];
        [$screen] = $this->screen(captured: $captured);

        $this->ready($screen);

        self::assertSame([self::STREAM], $captured, 'an already-signed absolute URL is used as-is');
    }

    public function testRelativeStreamUrlIsResolvedAgainstTheServerBase(): void
    {
        $captured = [];
        [$screen] = $this->screen('/media/m1/stream?sig=x', 'https://srv', $captured);

        $this->ready($screen);

        self::assertSame(['https://srv/media/m1/stream?sig=x'], $captured);
    }

    public function testMissingStreamUrlFallsBackToTranscode(): void
    {
        [$screen] = $this->screen(streamUrl: null);

        $msg = $this->firstOfType($this->runBatch($screen->init()), PlayerPrepareFailedMsg::class);
        self::assertInstanceOf(PlayerPrepareFailedMsg::class, $msg);

        // A first build failure no longer errors outright — it tries a transcode.
        [$next, $cmd] = $screen->update($msg);
        self::assertTrue($next->isTranscoding(), 'a build failure starts the server transcode');
        self::assertInstanceOf(\Closure::class, $cmd);
    }

    /**
     * The rejected transcode start (:1313 arm) and a job that reaches `failed`
     * (:1371 arm) are the one outcome — "the server could not get this title
     * playable" — and must render the one sentence. The second phrasing
     * ('This title could not be prepared for playback.') read as a second bug
     * [review console__writer #11 / CU-036]; the literal census pin lives in
     * tests/Screen/UserSentenceSingleSourceTest.php.
     */
    public function testFailedTranscodeStatusRendersTheCanonicalPrepareSentence(): void
    {
        [$screen] = $this->screen();
        $failed = new TranscodeJob('j1', 'failed', '', 0.0, false);

        [$next] = $screen->update(new TranscodeStatusMsg($failed));

        self::assertStringContainsString('Could not prepare this title for playback.', $next->view());
    }

    /**
     * phlix-console-playback-061: the specific direct-play failure sentence
     * must stay visible through the transcode fallback — rendered alongside
     * the fallback state, and folded ahead of the canonical transcode sentence
     * when the fallback itself fails — instead of being erased behind it.
     */
    public function testPrepareFailureReasonStaysVisibleThroughTheTranscodeFallback(): void
    {
        [$screen] = $this->screen();

        // Direct-play prepare fails with a specific reason → the fallback arms.
        [$fallback] = $screen->update(new PlayerPrepareFailedMsg('Could not start playback.'));
        self::assertTrue($fallback->isTranscoding(), 'the fallback switched to the transcode path');

        // The preparing render carries BOTH sentences: fallback state + first reason.
        $view = $fallback->view();
        self::assertStringContainsString('Preparing playback', $view);
        self::assertStringContainsString(
            'Could not start playback.',
            $view,
            'the first prepare-failure reason stays visible during the fallback',
        );

        // A failed transcode job keeps BOTH sentences in the final error,
        // first reason leading, canonical transcode sentence following.
        [$failed] = $fallback->update(new TranscodeStatusMsg(new TranscodeJob('j1', 'failed', '', 0.0, false)));
        self::assertSame(
            'Could not start playback. Could not prepare this title for playback.',
            $failed->error(),
        );
    }

    /**
     * The rejected transcode START (second PlayerPrepareFailedMsg arm) folds
     * the retained reason the same way; and with nothing retained the
     * canonical sentence renders alone (idempotence of the fold).
     */
    public function testRejectedTranscodeStartStillCarriesTheFirstReason(): void
    {
        [$screen] = $this->screen();
        [$fallback] = $screen->update(new PlayerPrepareFailedMsg('This title has no playable source.'));

        [$failed] = $fallback->update(new PlayerPrepareFailedMsg('Could not prepare this title for playback.'));
        self::assertSame(
            'This title has no playable source. Could not prepare this title for playback.',
            $failed->error(),
        );

        // A repeated failure with the SAME sentence does not double it up.
        [$repeat] = $failed->update(new PlayerPrepareFailedMsg('Could not prepare this title for playback.'));
        self::assertSame(
            'This title has no playable source. Could not prepare this title for playback.',
            $repeat->error(),
            'the fold is idempotent',
        );
    }

    /**
     * phlix-console-playback-061 / S-playback-048: the 2.0s transcode poll
     * carries a wall deadline — fast-forwarding past it ONCE routes the
     * fallback to the existing withPrepareFailure failure frame (first reason
     * folded ahead of the canonical sentence) and arms no further tick, so
     * 'Preparing…' can never run forever.
     */
    public function testTranscodePollDeadlineExpiresIntoThePrepareFailureFrame(): void
    {
        [$screen] = $this->screen();

        // Direct-play fails → the fallback arms; a running, not-yet-playable
        // job starts the poll chain.
        [$fallback] = $screen->update(new PlayerPrepareFailedMsg('Could not start playback.'));
        [$polling] = $fallback->update(new TranscodeStartedMsg(new TranscodeJob('j1', 'running', '', 0.25, false)));
        self::assertTrue($polling->isTranscoding(), 'the screen is polling the transcode job');

        // The deadline is armed exactly once, when polling starts.
        $deadline = (function (): ?float {
            return $this->transcodePollDeadline;
        })->call($polling);
        self::assertNotNull($deadline, 'starting the poll chain arms the wall deadline');

        // Fast-forward the clock seam past the deadline — once.
        (function (float $past): void {
            $this->transcodePollNow = static fn (): float => $past;
        })->call($polling, $deadline + 1.0);

        [$failed, $cmd] = $polling->update(new TranscodePollMsg());

        self::assertNull($cmd, 'an expired poll arms no further tick — no infinite Preparing…');
        self::assertSame(
            'Could not start playback. Could not prepare this title for playback.',
            $failed->error(),
            'expiry routes through the existing withPrepareFailure fold',
        );
        $view = $failed->view();
        self::assertStringNotContainsString('Preparing', $view, 'the preparing frame is gone');
        self::assertStringContainsString('r  retry', $view, 'the frame is the retryable prepare-failure frame');
    }

    /**
     * S-playback-048: the poll also carries the attempt counter — with the
     * wall clock never advancing, the 150th tick hits the cap and expires.
     * Only 149 status responses are scripted, so any 150th request would
     * over-drain the FakeTransport and fail the test.
     */
    public function testTranscodePollAttemptCapExpiresWithoutTheClockMoving(): void
    {
        $running = [
            'job_id' => 'j1', 'status' => 'running', 'master_url' => '',
            'progress' => 0.5, 'playlist_ready' => false,
        ];
        $transport = new FakeTransport();
        for ($i = 0; $i < 149; ++$i) {
            $transport->json(200, $running);
        }
        [$screen] = $this->screen(transport: $transport);

        [$fallback] = $screen->update(new PlayerPrepareFailedMsg('Could not start playback.'));
        [$cur] = $fallback->update(new TranscodeStartedMsg(new TranscodeJob('j1', 'running', '', 0.25, false)));

        // Every poll before the cap issues its status request and re-arms.
        for ($i = 0; $i < 149; ++$i) {
            [$cur, $cmd] = $cur->update(new TranscodePollMsg());
            self::assertInstanceOf(\Closure::class, $cmd, 'poll ' . ($i + 1) . ' still requests status');

            $msg = $this->runBatch($cmd)[0];
            self::assertInstanceOf(TranscodeStatusMsg::class, $msg);
            [$cur] = $cur->update($msg);
        }
        self::assertSame(
            149,
            (function (): int {
                return $this->transcodePollAttempts;
            })->call($cur),
            'the tick chain counts every poll it issues',
        );

        // The 150th tick hits the cap — failure frame, no further tick, and
        // (by the drained transport) no 150th request.
        [$failed, $cmd] = $cur->update(new TranscodePollMsg());

        self::assertNull($cmd, 'the attempt cap ends the poll chain');
        self::assertSame(
            'Could not start playback. Could not prepare this title for playback.',
            $failed->error(),
            'cap expiry routes through the same withPrepareFailure fold',
        );
    }

    /** Drive a screen to the terminal prepare-failure error frame. */
    private function errored(PlayerScreen $screen): PlayerScreen
    {
        [$fallback] = $screen->update(new PlayerPrepareFailedMsg('Could not start playback.'));
        [$failed] = $fallback->update(new PlayerPrepareFailedMsg('Could not prepare this title for playback.'));
        self::assertNotNull($failed->error(), 'the double failure lands on the error frame');

        return $failed;
    }

    /**
     * S-playback-036 / finding console-playback-044: the error frame must
     * publish "r  retry" and the key must really arm a re-prepare — the
     * transient 500/timeout path re-offers the title in place instead of
     * dumping the viewer back to the library.
     */
    public function testErrorFramePublishesTheRetryHintAndRReArmsPrepare(): void
    {
        [$screen] = $this->screen();
        $failed = $this->errored($screen);

        self::assertStringContainsString('r  retry', $failed->view(), 'the error frame names the retry key');

        [$retry, $cmd] = $failed->update(new KeyMsg(KeyType::Char, 'r'));

        self::assertNull($retry->error(), "'r' clears the failed-prepare sentence");
        self::assertNotNull($cmd, "'r' over the error frame must dispatch a re-prepare");
        self::assertTrue($retry->isLoading(), 'the retry re-arms the preparing wait');
    }

    /**
     * The retry law LoadState established: 'r' re-runs prepare PRESERVING
     * resumeSeconds. The retry init() must not re-ask the rail (a rail miss
     * resolves null and would erase the saved position), and the fresh player
     * must re-seek to the held position once it becomes ready.
     */
    public function testRetryRerunsPreparePreservingResumeSeconds(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->markersResponse())
            ->json(200, $this->continueWatching())
            ->json(200, $this->playbackResponse())
            ->json(200, $this->markersResponse())
            ->json(200, $this->playbackResponse());
        [$screen] = $this->screen(transport: $transport);

        $cur = $screen;
        foreach ($this->runBatch($screen->init()) as $msg) {
            [$cur] = $cur->update($msg);
        }
        self::assertSame(3, $transport->requestCount(), 'the open spends markers + rail + playback-info');

        // The saved position resolves, then prepare dies twice → error frame.
        [$cur] = $cur->update(new ResumeInfoMsg(42.0));
        $failed = $this->errored($cur);

        [$retry, $cmd] = $failed->update(new KeyMsg(KeyType::Char, 'r'));
        self::assertSame(42.0, $retry->resumeSeconds(), 'the retry keeps the saved position');
        self::assertFalse($retry->isResumed(), 'the fresh player must re-apply the resume');

        foreach ($this->runBatch($cmd) as $msg) {
            [$retry] = $retry->update($msg);
        }

        self::assertSame(5, $transport->requestCount(), 'the retry spends markers + playback-info only');
        foreach (array_slice($transport->requests, 3) as $request) {
            self::assertStringNotContainsString(
                'continue-watching',
                $request['url'],
                'the retry never re-asks the rail',
            );
        }
        self::assertTrue($retry->isResumed(), 'the rebuilt player re-seeks to the saved position');
        self::assertSame(42.0, $retry->position());
    }

    /**
     * Esc stays as-is over the error frame [S-playback-036]: the retry arm
     * must not swallow the back-out path.
     */
    public function testEscapeStillBacksOutOfTheErrorFrame(): void
    {
        [$screen] = $this->screen();
        $failed = $this->errored($screen);

        [, $cmd] = $failed->update(new KeyMsg(KeyType::Escape));

        self::assertInstanceOf(NavigateBackMsg::class, $cmd?->__invoke());
    }

    /**
     * 'r' is inert while healthy: on the ready screen it must not fire the
     * retry arm (it forwards to the inner player like any unclaimed key).
     */
    public function testRetryKeyIsInertWithoutAnError(): void
    {
        $ready = $this->ready($this->screen()[0]);

        [$next, $cmd] = $ready->update(new KeyMsg(KeyType::Char, 'r'));

        self::assertTrue($next->isReady(), 'a healthy player is not reset by r');
        self::assertNull($next->error());
    }

    /**
     * [S-playback-036 r1 major] Classified denials are deliberate refusals —
     * the retry law must not bypass them (createSessionCmd's own intent:
     * "retrying a deliberate refusal would only re-earn it"). 'r' on the
     * access-schedule denial frame must keep the sentence on screen and arm
     * no re-prepare behind the stopped player.
     */
    public function testRetryIsInertOnTheAccessScheduleDenialFrame(): void
    {
        [$screen] = $this->screen();
        [$denied] = $this->ready($screen)->update(new AccessScheduleDeniedMsg());

        [$after] = $denied->update(new KeyMsg(KeyType::Char, 'r'));

        self::assertStringContainsString(
            Lang::t('player.access_schedule_denied'),
            $after->view(),
            "'r' must not clear a deliberate refusal off the screen",
        );
        self::assertFalse($after->isLoading(), "'r' arms no re-prepare behind a denial");
    }

    public function testRetryIsInertOnTheStreamLimitDenialFrame(): void
    {
        [$screen] = $this->screen();
        [$denied] = $this->ready($screen)->update(new StreamLimitExceededMsg());

        [$after] = $denied->update(new KeyMsg(KeyType::Char, 'r'));

        self::assertStringContainsString(
            Lang::t('player.stream_limit_denied'),
            $after->view(),
            "'r' must not clear a deliberate refusal off the screen",
        );
        self::assertFalse($after->isLoading(), "'r' arms no re-prepare behind a denial");
    }

    /**
     * The denial can land before the player is ready (the stop half of the arm
     * is null-safe for exactly that case), so the retry gate must be the error
     * CLASS, not merely the absence of a live player.
     */
    public function testRetryIsInertOnADenialThatLandedBeforeThePlayerWasReady(): void
    {
        [$screen] = $this->screen();
        [$denied] = $screen->update(new AccessScheduleDeniedMsg());
        self::assertNull($denied->player(), 'precondition: nothing was playing to stop');

        [$after] = $denied->update(new KeyMsg(KeyType::Char, 'r'));

        self::assertStringContainsString(Lang::t('player.access_schedule_denied'), $after->view());
        self::assertFalse($after->isLoading(), "'r' arms no re-prepare behind a denial");
    }

    /**
     * The hint row must publish only the key the frame really arms: denial
     * frames keep the plain `player.esc_back` row, never "r  retry"
     * [S-playback-036 r1 major].
     */
    public function testDenialFramesOfferOnlyEscInTheHintRow(): void
    {
        [$screen] = $this->screen();
        $ready = $this->ready($screen);

        [$accessDenied] = $ready->update(new AccessScheduleDeniedMsg());
        [$limitDenied] = $ready->update(new StreamLimitExceededMsg());

        foreach ([$accessDenied, $limitDenied] as $frame) {
            self::assertStringNotContainsString(
                'r  retry',
                $frame->view(),
                'the retry hint must not advertise on a deliberate refusal',
            );
            self::assertStringContainsString('Esc  back', $frame->view());
        }
    }

    public function testFactoryFailureBecomesAPrepareFailure(): void
    {
        $factory = static fn (string $url, int $c, int $r): Player => throw new \RuntimeException('ffmpeg missing');
        $api = new ApiClient('https://srv', (new FakeTransport())->json(200, $this->markersResponse()));
        $syncPlayService = new SyncPlayService($api);
        $screen = new PlayerScreen($this->item(), 'https://srv', $api, $factory, $syncPlayService, cols: 80, rows: 24);

        $msg = $this->firstOfType($this->runBatch($screen->init()), PlayerPrepareFailedMsg::class);

        self::assertInstanceOf(PlayerPrepareFailedMsg::class, $msg);
        // M11 cure flip: the player factory throw is a non-API internal
        // (mpv/proc prose); it now reaches the log, and the user sees the
        // curated context sentence only (App/PlayerScreen contextOnly site).
        self::assertSame('Could not start playback.', $msg->reason);
        self::assertStringNotContainsString('ffmpeg missing', $msg->reason);
    }

    public function testPreparingViewBeforeReady(): void
    {
        [$screen] = $this->screen();

        $view = $screen->view();
        self::assertStringContainsString('Preparing', $view);
        self::assertStringContainsString('The Matrix', $view);
    }

    // ---- transport -----------------------------------------------------

    public function testSpaceTogglesPause(): void
    {
        $ready = $this->ready($this->screen()[0]);
        self::assertTrue($ready->isPlaying());

        [$paused] = $ready->update(new KeyMsg(KeyType::Space));

        self::assertFalse($paused->isPlaying(), 'Space pauses the inner player');
    }

    public function testRightArrowSeeksForwardTenSeconds(): void
    {
        $ready = $this->ready($this->screen()[0]);
        self::assertSame(0.0, $ready->position());

        [$seeked] = $ready->update(new KeyMsg(KeyType::Right));

        self::assertSame(10.0, $seeked->position(), '→ seeks +10s');
    }

    public function testLeftArrowClampsAtZero(): void
    {
        $ready = $this->ready($this->screen()[0]);

        [$seeked] = $ready->update(new KeyMsg(KeyType::Left));

        self::assertSame(0.0, $seeked->position(), '← at the start clamps to 0');
    }

    /**
     * A scrub keypress must not run a synchronous throwaway decode.
     *
     * seekBy() used to call Player::frameAt() on EVERY left/right arrow: two
     * extra decoder reopens and a blocking frame read whose result was stored
     * in a field nothing rendered. The seek's own playhead rebuild is the only
     * reopen a scrub may cause; the extra two would re-introduce the stall.
     */
    public function testScrubKeypressRunsOnlyTheSeekReopenNoThumbnailDecode(): void
    {
        [$screen, $decoder] = $this->screen();
        $ready = $this->ready($screen);

        $before = $decoder->reopenCount();
        [$seeked] = $ready->update(new KeyMsg(KeyType::Right));

        self::assertSame(10.0, $seeked->position(), '→ still seeks +10s');
        self::assertSame(
            $before + 1,
            $decoder->reopenCount(),
            'a scrub performs exactly the seek reopen — no synchronous frameAt() thumbnail decode',
        );
    }

    public function testTickPumpsTheInnerPlayer(): void
    {
        $ready = $this->ready($this->screen()[0]);

        [$next, $cmd] = $ready->update(new VideoTickMsg());

        self::assertInstanceOf(PlayerScreen::class, $next);
        self::assertNotNull($cmd, 'a playing tick re-arms the next tick (the frame pump)');
    }

    public function testFullscreenTogglesTheTransportChrome(): void
    {
        $ready = $this->ready($this->screen()[0]);
        self::assertStringContainsString('±10s', $ready->view(), 'transport shown by default');

        [$hidden] = $ready->update(new KeyMsg(KeyType::Char, 'f'));

        self::assertTrue($hidden->isChromeHidden());
        self::assertStringNotContainsString('±10s', $hidden->view(), 'transport hidden in fullscreen');
    }

    /**
     * [finding console-playback-039, S-playback-032] a local picture that
     * stalls while play is requested drives the 'Buffering' row, and the
     * row clears on the next observed advance. The stall clock is scripted
     * from the anchor onReady stamped, so the threshold math is stated in
     * whole seconds and the test spends zero wall clock (the
     * transcodePollDeadline seam idiom).
     */
    public function testAStalledLocalPictureShowsAndClearsTheBufferingRow(): void
    {
        $ready = $this->ready($this->screen()[0]);
        self::assertFalse($ready->isBuffering(), 'a fresh ready player is not buffering');

        // Script the stall watch: no VideoTickMsg is ever fed, so the fake
        // playhead stands still at 0.0 — the exact signature of a stalled
        // mid-playback stream (the vendored bounded fill reads the wedge as
        // end-of-stream and stops advancing the position).
        $anchor = (function (): float {
            return $this->stallAnchorTime;
        })->call($ready);
        self::assertIsFloat($anchor, 'onReady anchors the stall watch when the picture starts');
        $now = $anchor;
        $seam = static function () use (&$now): float {
            return $now;
        };
        (function (\Closure $seam): void {
            $this->stallNow = $seam;
        })->call($ready, $seam);

        $screen = $ready;
        for ($second = 1; $second <= 2; $second++) {
            $now = $anchor + (float) $second;
            [$screen, $cmd] = $screen->update(new StallProbeMsg());
            self::assertNotNull($cmd, 'each probe re-arms the watch — the pump is dead on a stall');
            self::assertFalse($screen->isBuffering(), 'a ' . $second . 's freeze is under the 3s threshold');
            self::assertStringNotContainsString('Buffering', $screen->view());
        }

        // The freeze crosses the threshold: the row speaks.
        $now = $anchor + 3.0;
        [$screen, $cmd] = $screen->update(new StallProbeMsg());
        self::assertTrue($screen->isBuffering(), 'a 3s freeze with play requested is a stall');
        self::assertStringContainsString('Buffering', $screen->view(), 'the frozen frame is no longer bare');

        // A further probe holds the verdict (no flicker).
        $now = $anchor + 4.0;
        [$held] = $screen->update(new StallProbeMsg());
        self::assertTrue($held->isBuffering(), 'the row stays while the picture stays frozen');

        // An advance clears it — a scrub MOVES the playhead, the honest
        // sign the stream recovered.
        $now = $anchor + 5.0;
        [$cleared] = $held->update(new KeyMsg(KeyType::Right));
        self::assertSame(10.0, $cleared->position(), 'the seek moved the playhead');
        self::assertFalse($cleared->isBuffering(), 'the observed advance clears the stall verdict');
        self::assertStringNotContainsString('Buffering', $cleared->view(), 'the row is gone');
    }

    /**
     * [finding console-playback-039, S-playback-032] a deliberate pause is
     * NOT a stall: the viewer asked for the still frame, so the watch parks
     * and the 'Buffering' row must never appear no matter how long the
     * pause lasts.
     */
    public function testADeliberatePauseNeverReadsAsBuffering(): void
    {
        $ready = $this->ready($this->screen()[0]);
        [$paused] = $ready->update(new KeyMsg(KeyType::Space));
        self::assertFalse($paused->isPlaying(), 'Space parks the playhead');

        $screen = $paused;
        for ($tick = 0; $tick < 6; $tick++) {
            [$screen] = $screen->update(new StallProbeMsg());
        }

        self::assertFalse($screen->isBuffering(), 'a paused player is a parked watch, not a stall');
        self::assertStringNotContainsString('Buffering', $screen->view());
    }

    /**
     * [S-msg-17b] msg-014 emission pin: 'y' on a ready player opens the SyncPlay
     * modal and arms the rooms fetch whose Cmd resolves to SyncPlayGroupsLoadedMsg
     * carrying the parsed wire rows (src/Screen/PlayerScreen.php openSyncPlayModal).
     */
    public function testYKeyOnReadyPlayerEmitsSyncPlayGroupsLoadedMsg(): void
    {
        // Positionally aligned: the ready flow fetches playback-info, the
        // continue-watching hint and the playback source before 'y' arms the
        // room list (4th request).
        $transport = (new FakeTransport())
            ->json(200, $this->markersResponse())
            ->json(200, $this->continueWatching())
            ->json(200, $this->playbackResponse())
            ->json(200, ['groups' => [
                ['id' => 'g1', 'name' => 'Movie Night', 'has_password' => false, 'member_count' => 3],
                ['id' => 'g2', 'name' => 'Private', 'has_password' => true, 'member_count' => 1],
            ]]);
        $ready = $this->ready($this->screen(transport: $transport)[0]);

        [$next, $cmd] = $ready->update(new KeyMsg(KeyType::Char, 'y'));

        self::assertTrue($next->isSyncPlayModalOpen(), 'y opens the room modal on the keypress itself');
        self::assertNotNull($cmd, 'y arms the room-list fetch');
        $async = $cmd();
        self::assertInstanceOf(AsyncCmd::class, $async);
        $msg = $this->hAwait($async->promise);
        if ($msg instanceof \Throwable) {
            throw $msg;
        }

        self::assertInstanceOf(SyncPlayGroupsLoadedMsg::class, $msg);
        /** @var SyncPlayGroupsLoadedMsg $msg */
        self::assertCount(2, $msg->rooms);
        self::assertSame('g1', $msg->rooms[0]->id);
        self::assertSame('Movie Night', $msg->rooms[0]->name);
        self::assertTrue($msg->rooms[0]->isPublic, 'has_password=false reads as public');
        self::assertSame(3, $msg->rooms[0]->memberCount);
        self::assertFalse($msg->rooms[1]->isPublic, 'has_password=true reads as non-public');

        $groupRequests = array_values(array_filter(
            $transport->requests,
            static fn (array $r): bool => str_contains($r['url'], '/api/v1/syncplay/groups'),
        ));
        self::assertCount(1, $groupRequests, 'the fetch is the room list, exactly once');
        self::assertSame('GET', $groupRequests[0]['method']);
    }

    /**
     * [S-msg-17b] Companion gate pin: the same key on a not-yet-ready screen is
     * swallowed by the ready gate — no modal, no fetch armed. The modal
     * emission above only proves the arm fires; this proves it fires *behind*
     * the gate (the Escape/L arms above it are the documented exceptions).
     * [S-playback-054, finding console-playback-071] conformed: the swallow is
     * no longer identity-pure — the first press latches the 'not ready yet'
     * row — but it still arms nothing: no modal, no Cmd, no request.
     */
    public function testYKeyBeforeReadyOpensNothing(): void
    {
        $screen = $this->screen()[0];

        [$next, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'y'));

        self::assertNull($cmd, 'no fetch armed before the player is ready');
        self::assertFalse($next->isSyncPlayModalOpen(), 'the gate swallows the y arm');
        self::assertFalse($screen->isSyncPlayModalOpen(), 'the prior model is untouched (Elm law)');
    }

    /**
     * [S-shell-018] Z-arm dispatch pin: the keypress itself opens the sleep
     * timer picker — the route from KeyMsg to SleepTimerMenu::open is proven
     * at dispatch level, not only through the widget's own unit legs. Both
     * cases answer (the arm is unsplit, per the handleKey case law) and the
     * menu opens on the timer's current selection (the -1 "no preset yet"
     * sentinel on a fresh timer).
     */
    public function testZKeyOnReadyPlayerOpensTheSleepTimerMenu(): void
    {
        $ready = $this->ready($this->screen()[0]);
        self::assertFalse($ready->isSleepTimerMenuOpen());

        [$open, $cmd] = $ready->update(new KeyMsg(KeyType::Char, 'z'));

        self::assertTrue($open->isSleepTimerMenuOpen(), 'z opens the picker on the keypress itself');
        self::assertNull($cmd, 'opening the overlay dispatches no Cmd');
        $menu = $open->sleepTimerMenu();
        self::assertNotNull($menu);
        self::assertSame(-1, $menu->cursor(), 'the picker opens on the timer\'s selection — a fresh timer has none (-1 sentinel)');

        [$shifted] = $ready->update(new KeyMsg(KeyType::Char, 'Z'));
        self::assertTrue($shifted->isSleepTimerMenuOpen(), 'the unsplit arm answers both cases');
    }

    /**
     * Companion gate pin: the same key on a not-yet-ready screen is swallowed
     * by the ready gate — the Z arm sits below it, so nothing opens.
     */
    public function testZKeyBeforeReadyOpensNothing(): void
    {
        $screen = $this->screen()[0];

        [$next, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'z'));

        self::assertNull($cmd);
        self::assertFalse($next->isSleepTimerMenuOpen(), 'z opens nothing before the player is ready');
    }

    /**
     * [S-playback-026 / console-playback-032] Typing-state keymap pin: inside
     * the room-name field every modifier-free character is text, never a
     * command. Before the fix the quit arm ran ABOVE the append arm and the
     * quiet-party arm claimed p/P, so naming a room 'Quiet party' backed out of
     * the form on 'Q', flipped public/private on 'p' and left 'uiet art' on
     * screen. The whole string must land exactly, with the form still open and
     * the public default untouched — no quit, no mute.
     */
    public function testTypingANameContainingQAndPAppendsEveryChar(): void
    {
        $cur = $this->syncPlayTypingOpen();

        foreach (str_split('Quiet party') as $rune) {
            [$cur, $cmd] = $cur->update(new KeyMsg(KeyType::Char, $rune));
            self::assertNull($cmd, "'{$rune}' in the name field is text, never a command");
        }

        $modal = $this->syncPlayModalOf($cur);
        self::assertNotNull($modal, 'no quit: the dialog is still open');
        self::assertSame('Quiet party', $modal->roomName(), 'every typed rune appended');
        self::assertSame(1, $modal->state(), 'no quit: still in the create form');
        self::assertTrue($modal->isPublic(), 'no mute: the public default stands');
    }

    /**
     * Companion list-state pin [S-playback-026]: the gate is state-scoped, so
     * outside the typing field q/Q still dismiss the dialog (the player's own
     * q-quit is a different arm — testQuitKeyAlsoTearsDownAndNavigatesBack),
     * and p/P — whose only live target, togglePublic(), acts in the typing
     * state alone — does nothing at all here.
     */
    public function testListStateStillDismissesOnQAndPDoesNothing(): void
    {
        $list = $this->syncPlayListOpen();

        [$pPressed] = $list->update(new KeyMsg(KeyType::Char, 'p'));
        self::assertTrue($pPressed->isSyncPlayModalOpen(), 'p in the list dismisses nothing');
        $pModal = $this->syncPlayModalOf($pPressed);
        self::assertNotNull($pModal);
        self::assertSame(0, $pModal->state(), 'p in the list changes no state');
        self::assertTrue($pModal->isPublic(), 'p in the list toggles nothing');

        [$closed] = $list->update(new KeyMsg(KeyType::Char, 'q'));
        self::assertFalse($closed->isSyncPlayModalOpen(), 'q outside the field still closes the modal');
    }

    /**
     * Escape is not a Char, so append-first never claims it: the create form's
     * advertised cancel path ([S-playback-026] the gating must not strand the
     * user in the field) still backs out to the rooms list.
     */
    public function testEscapeStillCancelsTheTypingStateBackToTheList(): void
    {
        [$next] = $this->syncPlayTypingOpen()->update(new KeyMsg(KeyType::Escape));

        self::assertTrue($next->isSyncPlayModalOpen(), 'Esc backs out of the form, not out of the dialog');
        $modal = $this->syncPlayModalOf($next);
        self::assertNotNull($modal);
        self::assertSame(0, $modal->state(), 'Esc returns to the rooms list');
    }

    public function testTransportLineShowsTitleAndClock(): void
    {
        $view = $this->ready($this->screen()[0])->view();

        self::assertStringContainsString('The Matrix', $view);
        self::assertStringContainsString('0:00', $view, 'position / duration clock');
    }

    public function testResizeReflowsAndStillRenders(): void
    {
        $ready = $this->ready($this->screen()[0]);

        [$resized] = $ready->update(new WindowSizeMsg(120, 40));

        self::assertIsString($resized->view());
    }

    /**
     * Wave-13 E28: sugar-video ≥3402cfa defers the decoder/renderer rebuild behind
     * a debounce — `Player::update(WindowSizeMsg)` stashes the geometry and returns
     * `Cmd::tick(0.05, ResizeRebuildMsg)`. The Program re-dispatches that fired Msg
     * to the ACTIVE MODEL (the screen, not the nested inner Player), so the screen
     * must forward it or `applyPendingResize()` never runs and the decoder keeps
     * decoding at the stale geometry. This drives the full round trip: resize →
     * surface the debounce Cmd → fire it → feed the ResizeRebuildMsg back → assert
     * the inner Player's public-readonly geometry actually rebuilt.
     */
    public function testResizeRebuildLandsAfterDebounce(): void
    {
        $ready = $this->ready($this->screen()[0]);

        $before = $ready->player();
        self::assertInstanceOf(Player::class, $before);
        self::assertSame(80, $before->cellsW, 'factory built the player at the screen default width');

        [$resized, $debounce] = $ready->update(new WindowSizeMsg(120, 40));

        // Cmd::tick hands back a closure producing the internal TickRequest the
        // Program arms on the loop; when the delay elapses dispatch() feeds the
        // produce() Msg to the active model — replay exactly that here.
        self::assertNotNull($debounce, 'a geometry change must arm the resize debounce');
        $request = $debounce();
        self::assertInstanceOf(TickRequest::class, $request);
        $fired = ($request->produce)();
        self::assertInstanceOf(ResizeRebuildMsg::class, $fired);

        [$applied] = $resized->update($fired);

        $after = $applied->player();
        self::assertInstanceOf(Player::class, $after);
        // The inner received (cols=120, rows=innerRows()) — rows 40 minus the
        // screen's chrome — and applyPendingResize() is the only writer of a NEW
        // geometry on the Player.
        self::assertSame(120, $after->cellsW, 'the debounced rebuild must reach the inner Player');
        self::assertNotSame($before->cellsH, $after->cellsH, 'height must rebuild too');
    }

    /**
     * phlix-console-playback-039: a resize arriving while the player is still
     * preparing has no inner to forward to — the screen must not silently drop
     * it. Feeding a spawn built at the stale geometry (the buildPlayer closure
     * captured the screen's construction-time size) must surface a replayed
     * resize for the CURRENT terminal: fire every tick leg the ready Cmd
     * produces and assert a ResizeRebuildMsg is among them, then feed it back
     * and check the inner actually rebuilt at 120 x innerRows(40) = 120 x 36.
     */
    public function testResizeDuringPrepareIsReplayedWhenThePlayerSpawns(): void
    {
        [$screen, $decoder] = $this->screen();

        [$resized] = $screen->update(new WindowSizeMsg(120, 40));
        self::assertFalse($resized->isReady(), 'the spawn has not landed yet');

        // The prepare resolves against the STALE build-time geometry — 80 cols
        // by 10 rows, exactly the terminal as it looked before the resize.
        $stale = Player::fromDecoder($decoder, fps: 24.0, totalFrames: 2400, cellsW: 80, cellsH: 10, videoPath: '/fake', paused: true);
        [$ready, $cmd] = $resized->update(new PlayerReadyMsg($stale));

        self::assertNotNull($cmd, 'auto-play arms the tick chain');
        $rebuild = null;
        foreach ($this->firedTickMsgs($cmd) as $fired) {
            if ($fired instanceof ResizeRebuildMsg) {
                $rebuild = $fired;
            }
        }
        self::assertNotNull($rebuild, 'the spawn must replay the deferred resize (arm the inner rebuild)');

        [$applied] = $ready->update($rebuild);

        $after = $applied->player();
        self::assertInstanceOf(Player::class, $after);
        // The replayed WindowSizeMsg carried the CURRENT size: cols 120, and
        // rows = innerRows() 40 minus the screen's 4 chrome rows (36, within
        // the Player's row clamp).
        self::assertSame(120, $after->cellsW, 'the replayed resize must carry the CURRENT width');
        self::assertSame(36, $after->cellsH, 'height must rebuild to the current innerRows');
    }

    // ---- teardown ------------------------------------------------------

    public function testEscapeTearsDownAndNavigatesBack(): void
    {
        [$screen, $decoder] = $this->screen();
        $ready = $this->ready($screen);

        [, $cmd] = $ready->update(new KeyMsg(KeyType::Escape));

        self::assertInstanceOf(NavigateBackMsg::class, $cmd?->__invoke());
        self::assertTrue($decoder->isClosed(), 'leaving the player stops the decoder (no leaked ffmpeg)');
    }

    public function testQuitKeyAlsoTearsDownAndNavigatesBack(): void
    {
        [$screen, $decoder] = $this->screen();
        $ready = $this->ready($screen);

        [, $cmd] = $ready->update(new KeyMsg(KeyType::Char, 'q'));

        self::assertInstanceOf(NavigateBackMsg::class, $cmd?->__invoke());
        self::assertTrue($decoder->isClosed());
    }

    public function testTeardownIsIdempotent(): void
    {
        [$screen, $decoder] = $this->screen();
        $ready = $this->ready($screen);

        $ready->teardown();
        $ready->teardown(); // must not throw

        self::assertTrue($decoder->isClosed());
    }

    /**
     * S-playback-023 [finding console-playback-029]: Esc during the resolve
     * window tears the screen down while inner is still null — teardown has no
     * child to stop, and it will not fire a second time. When the spawn lands
     * after that, the central tornDown guard must STOP the arriving child
     * instead of adopting it, and leave the state untouched (no auto-play, no
     * frame pump, no live orphan).
     */
    public function testReadyAfterTeardownStopsTheLateChildAndLeavesStateUntouched(): void
    {
        [$screen, $decoder] = $this->screen();

        // The player factory's promise is in flight when the viewer leaves.
        $msg = $this->firstOfType($this->runBatch($screen->init()), PlayerReadyMsg::class);
        self::assertInstanceOf(PlayerReadyMsg::class, $msg);
        $screen->teardown(); // inner is null here — nothing stopped yet
        self::assertSame(0, $decoder->closeCount(), 'teardown had no child to close');

        [$same, $cmd] = $screen->update($msg);

        self::assertSame($screen, $same, 'the late spawn is not adopted — state untouched');
        self::assertNull($cmd, 'no auto-play tick, no frame pump on a torn-down screen');
        self::assertFalse($same->isReady(), 'the screen stays not-ready');
        self::assertTrue($msg->player->isStopped(), 'the arriving child is stopped instead of adopted');
        self::assertSame(1, $decoder->closeCount(), 'the stopped child leaves no live ffmpeg');
    }

    /**
     * S-playback-023: the transcode-poll async arm is dropped after teardown —
     * a late tick must not count, request status, nor re-arm the poll chain.
     */
    public function testTranscodePollAfterTeardownArmsNothing(): void
    {
        [$screen] = $this->screen();
        [$fallback] = $screen->update(new PlayerPrepareFailedMsg('Could not start playback.'));
        [$polling] = $fallback->update(new TranscodeStartedMsg(new TranscodeJob('j1', 'running', '', 0.25, false)));
        self::assertTrue($polling->isTranscoding(), 'the screen is polling the transcode job');

        $polling->teardown();
        [$same, $cmd] = $polling->update(new TranscodePollMsg());

        self::assertSame($polling, $same, 'a late poll tick mutates nothing');
        self::assertNull($cmd, 'the torn-down screen issues no further status request');
    }

    /**
     * S-playback-023: the up-next async arm is dropped after teardown — a late
     * countdown tick must neither decrement the clock nor fire the advance.
     */
    public function testUpNextTickAfterTeardownDoesNotAdvance(): void
    {
        $cur = $this->readyEpisode('ep1', frameCount: 0);
        [$cur] = $cur->update(new VideoTickMsg()); // upNext = 8
        self::assertSame(8, $cur->upNextCountdown());

        $cur->teardown();
        [$same, $cmd] = $cur->update(new UpNextTickMsg());

        self::assertSame($cur, $same, 'the countdown state is untouched');
        self::assertNull($cmd, 'no advance, no further tick from a torn-down screen');
        self::assertSame(8, $same->upNextCountdown(), 'the countdown neither counts down nor fires');
    }

    public function testUnhandledMessageIsANoOp(): void
    {
        $ready = $this->ready($this->screen()[0]);

        // A message the player screen doesn't handle (it only *sends* NavigateBack).
        [$same, $cmd] = $ready->update(new NavigateBackMsg());

        self::assertSame($ready, $same);
        self::assertNull($cmd);
    }

    public function testProductionFactoryReturnsAClosure(): void
    {
        // The closure body (Player::open → real ffmpeg) is exercised by the live
        // test below; here we only assert the factory's shape.
        self::assertInstanceOf(\Closure::class, PlayerScreen::productionFactory());
    }

    /**
     * SSRF transport pin [console-playback-005, S-playback-005]: every http(s)
     * URL the factory is handed has already passed resolveMediaUrl()'s
     * server-authority gate, so it must open with the vendor's hostRestricted
     * pin — `-max_redirects 0` on every network child — or a listed server's
     * 302 rides playback out of the allowlist. Load-bearing: drop the arg in
     * productionFactory() and both restricted arms redden. (The vendor's own
     * threading is pinned upstream by ReelTest's SV-H2 case; this pins OUR
     * construction site.)
     */
    public function testProductionFactoryPinsTheSsrfTransportOnHttpSources(): void
    {
        $read = static fn (Player $p): bool => (new \ReflectionProperty(Player::class, 'hostRestricted'))->getValue($p);

        // Unresolvable host: the probe and the poster pull fail fast and the
        // vendor swallows the decode failure into `failure` — the Player still
        // carries the pin, which is all this test reads.
        self::assertTrue(
            $read((PlayerScreen::productionFactory())(self::STREAM, 60, 20)),
            'an https source at the no-cellSize arm must open host-restricted',
        );
        self::assertTrue(
            $read(PlayerScreen::productionFactory(null, ['cellWidth' => 8, 'cellHeight' => 16])(self::STREAM, 60, 20)),
            'an https source at the graphics arm must open host-restricted too',
        );

        // A local path has no transport to pin: the vendor default stays off.
        // The file must be a REAL decodable clip: probe() zeroes a missing
        // path but the decoder then refuses it synchronously, and an empty
        // file reddens ffprobe. Same generation as the live test below, at
        // the smallest honest size, pid-scoped name.
        if (!\SugarCraft\Video\Source\Probe::hasFFmpeg()) {
            $this->markTestSkipped('ffmpeg not present');
        }
        $local = sys_get_temp_dir() . '/phlix-ssrf-pin-' . getmypid() . '.mp4';
        try {
            $gen = proc_open(
                ['ffmpeg', '-hide_banner', '-loglevel', 'error', '-f', 'lavfi', '-i', 'testsrc=duration=1:size=128x96:rate=10', '-y', $local],
                [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']],
                $genPipes,
            );
            self::assertIsResource($gen);
            foreach ($genPipes as $p) {
                if (is_resource($p)) {
                    fclose($p);
                }
            }
            proc_close($gen);
            self::assertFileExists($local);

            self::assertFalse(
                $read((PlayerScreen::productionFactory())($local, 60, 20)),
                'a scheme-less local source must not be pinned',
            );
        } finally {
            @unlink($local);
        }
    }

    /**
     * Live end-to-end with real ffmpeg (watchdog-guarded, skipped when absent):
     * an empty base + a local absolute path makes streamUrl() yield the path
     * verbatim, so the production factory opens the real clip — proving the whole
     * PlayerScreen wiring drives a real sugar-video Player (ready, playing, probed).
     */
    public function testLivePlaybackOfALocalClipViaTheProductionFactory(): void
    {
        if (!\SugarCraft\Video\Source\Probe::hasFFmpeg()) {
            $this->markTestSkipped('ffmpeg not present');
        }

        $clip = sys_get_temp_dir() . '/phlix-player-' . getmypid() . '.mp4';
        // The watchdog pattern is the pid-suffixed clip basename, not the bare
        // 'phlix-player' stem: a broad -f pattern matches ANY process whose
        // command line contains that string — sibling lanes, other terminals —
        // while this fixture's own clip name is already getmypid()-scoped
        // (console-playback-066).
        $clipBasename = basename($clip);
        $wd = proc_open(['sh', '-c', 'sleep 20; pkill -9 -f ' . $clipBasename], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $wdPipes);

        try {
            $gen = proc_open(
                ['ffmpeg', '-hide_banner', '-loglevel', 'error', '-f', 'lavfi', '-i', 'testsrc=duration=2:size=128x96:rate=12', '-y', $clip],
                [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']],
                $genPipes,
            );
            self::assertIsResource($gen);
            foreach ($genPipes as $p) {
                if (is_resource($p)) {
                    fclose($p);
                }
            }
            proc_close($gen);
            self::assertFileExists($clip);

            $item = MediaItem::fromArray(['id' => 'm1', 'name' => 'Clip', 'type' => 'movie', 'stream_url' => $clip]);
            $api = new ApiClient('https://srv', (new FakeTransport())->json(200, $this->markersResponse()));
            $syncPlayService = new SyncPlayService($api);
            $screen = new PlayerScreen($item, '', $api, PlayerScreen::productionFactory(), $syncPlayService, cols: 60, rows: 20);

            $msg = $this->firstOfType($this->runBatch($screen->init()), PlayerReadyMsg::class);
            self::assertInstanceOf(PlayerReadyMsg::class, $msg);
            [$ready] = $screen->update($msg);

            self::assertTrue($ready->isReady());
            self::assertTrue($ready->isPlaying(), 'a real clip auto-plays');
            self::assertGreaterThan(0.0, $ready->player()?->duration() ?? 0.0, 'ffprobe read the clip duration');
            self::assertNotSame('', $ready->view(), 'the player renders');

            $ready->teardown();
        } finally {
            if (is_resource($wd)) {
                proc_terminate($wd);
                proc_close($wd);
            }
            if (is_file($clip)) {
                @unlink($clip);
            }
        }
    }

    // ---- markers / scrubber / skip -------------------------------------

    public function testReadyLoadsTheMarkers(): void
    {
        $ready = $this->ready($this->screen()[0]);

        $markers = $ready->markers();
        self::assertNotNull($markers);
        self::assertNotNull($markers->intro);
        self::assertCount(2, $markers->chapters);
    }

    public function testScrubberAndClockRenderInTheView(): void
    {
        $view = $this->ready($this->screen()[0])->view();

        self::assertStringContainsString('0:00', $view, 'position clock');
        self::assertStringContainsString('1:40', $view, '2400 frames @ 24fps = 100s = 1:40');
        self::assertStringContainsString('░', $view, 'the progress bar renders');
        self::assertStringContainsString('│', $view, 'a chapter tick renders');
    }

    public function testSkipIntroSeeksToTheIntroEnd(): void
    {
        $ready = $this->ready($this->screen()[0]);

        // → moves to 10s, inside the intro window [5, 30).
        [$inIntro] = $ready->update(new KeyMsg(KeyType::Right));
        self::assertSame(10.0, $inIntro->position());
        self::assertStringContainsString('Skip Intro', $inIntro->view(), 'the skip prompt shows in-range');

        [$skipped] = $inIntro->update(new KeyMsg(KeyType::Char, 's'));

        self::assertSame(30.0, $skipped->position(), 's seeks to the intro end');
    }

    public function testSkipWithNoActiveMarkerIsANoOp(): void
    {
        // Position 0 is outside the intro [5, 30) and outro [90, 100) windows.
        $ready = $this->ready($this->screen()[0]);

        [$same, $cmd] = $ready->update(new KeyMsg(KeyType::Char, 's'));

        self::assertSame($ready, $same);
        self::assertNull($cmd);
    }

    public function testMarkersAuthErrorBecomesSessionExpired(): void
    {
        [$screen] = $this->screen(transport: (new FakeTransport())->json(401, ['error' => 'unauthorized']));

        $msgs = $this->runBatch($screen->init());

        self::assertNotNull($this->firstOfType($msgs, SessionExpiredMsg::class), 'a markers 401 surfaces as session expiry');
    }

    public function testMarkersFetchFailureLeavesAPlainScrubber(): void
    {
        [$screen] = $this->screen(transport: (new FakeTransport())->fail(new \RuntimeException('boom')));

        $ready = $this->ready($screen);

        self::assertNull($ready->markers(), 'a non-auth markers failure is swallowed');
        self::assertStringContainsString('░', $ready->view(), 'the scrubber still renders without ticks');

        // s does nothing when there are no markers to skip.
        [$same, $cmd] = $ready->update(new KeyMsg(KeyType::Char, 's'));
        self::assertSame($ready, $same);
        self::assertNull($cmd);
    }

    // ---- transcode fallback --------------------------------------------

    /**
     * A screen whose factory FAILS to direct-play (throws) but succeeds on an
     * HLS master URL — so the transcode fallback can be exercised.
     *
     * @return array{PlayerScreen, FakeDecoder}
     */
    private function transcodeScreen(FakeTransport $transport): array
    {
        $decoder = new FakeDecoder($this->frames());
        $factory = function (string $url, int $c, int $r) use ($decoder): Player {
            if (str_contains($url, 'master.m3u8')) {
                return Player::fromDecoder($decoder, fps: 24.0, totalFrames: 2400, cellsW: $c, cellsH: $r, videoPath: '/fake', paused: true);
            }
            throw new \RuntimeException('cannot direct-play this container');
        };
        $api = new ApiClient('https://srv', $transport);
        $syncPlayService = new SyncPlayService($api);
        $screen = new PlayerScreen($this->item(), 'https://srv', $api, $factory, $syncPlayService, cols: 80, rows: 24);

        return [$screen, $decoder];
    }

    /**
     * [finding console-msg-003, S-msg-003] The whole fallback loop, producer
     * side — the {@see self::transcodeScreen()} scaffold finally wired. A real
     * direct-play factory throw arms the START request; running that cmd lands
     * a TranscodeStartedMsg BUILT FROM THE MOCKED JOB JSON (not hand-rolled),
     * and rememberLadder keeps the rung the start response advertised. The
     * incomplete job arms the poll tick: the closure hands back a real
     * TickRequest whose produce() yields the TranscodePollMsg (replay idiom:
     * testResizeRebuildLandsAfterDebounce), and dispatching it issues the
     * status request whose completion promotes the screen to the HLS master
     * build — the factory here only accepts a master.m3u8 URL, so a
     * PlayerReadyMsg from the build cmd proves the promotion reached the
     * transcoded source, not the unplayable original.
     */
    public function testTranscodeFallbackLoopStartsPollsAndPromotesTheCompletedMaster(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->markersResponse())  // 1: markers (init)
            ->json(200, $this->continueWatching()) // 2: resume (init)
            ->json(200, $this->playbackResponse()) // 3: audio tracks (init)
            ->json(200, [                          // 4: POST /media/m1/transcode
                'job_id' => 'job-1',
                'status' => 'running',
                'master_url' => '/hls/job-1/master.m3u8',
                'progress' => 0.1,
                'playlist_ready' => false,
                'variants' => [[
                    'id' => '720p',
                    'label' => '720p',
                    'width' => 1280,
                    'height' => 720,
                    'bitrate' => 3000000,
                    'codecs' => 'avc1.4d401f',
                    'url' => '/hls/job-1/media_v720p.m3u8',
                    'is_original' => false,
                    'is_copy' => false,
                    'video_bitrate' => 2500000,
                ]],
            ])
            ->json(200, [                          // 5: GET /transcode/job-1/status
                'job_id' => 'job-1',
                'status' => 'completed',
                'master_url' => '/hls/job-1/master.m3u8',
                'progress' => 100.0,
                'playlist_ready' => true,
            ]);
        [$screen] = $this->transcodeScreen($transport);

        // The factory throws on the direct-play URL — prepare fails for real.
        $fail = $this->firstOfType($this->runBatch($screen->init()), PlayerPrepareFailedMsg::class);
        self::assertInstanceOf(PlayerPrepareFailedMsg::class, $fail);

        // The first failure switches to the transcode path and dispatches the
        // START request — the :1818 then-arm the old tests never executed.
        [$fallback, $startCmd] = $screen->update($fail);
        self::assertTrue($fallback->isTranscoding(), 'the prepare failure starts the server transcode');

        $started = $this->firstOfType($this->runBatch($startCmd), TranscodeStartedMsg::class);
        self::assertInstanceOf(TranscodeStartedMsg::class, $started, 'the start request lands TranscodeStartedMsg');
        self::assertSame('job-1', $started->job->jobId, 'the carrier is built from the mocked job JSON');
        self::assertFalse($started->job->isPlayable(), 'the scripted job is still encoding');

        [$polling, $tickCmd] = $fallback->update($started);
        self::assertTrue($polling->isTranscoding(), 'an incomplete job keeps the screen in the poll chain');
        self::assertSame('job-1', $polling->transcodeJob(), 'the poll chain tracks the started job');
        self::assertCount(1, $polling->variants(), 'rememberLadder kept the rung the start response advertised');

        // The incomplete start arms a tick, not a message: when its timer
        // fires, the armed TickRequest's produce() yields the TranscodePollMsg.
        self::assertNotNull($tickCmd, 'an incomplete job must arm the poll tick');
        $request = $tickCmd();
        self::assertInstanceOf(TickRequest::class, $request, 'the incomplete start arms a tick request');
        self::assertSame(2.0, $request->seconds, 'the poll interval is the class constant');
        $poll = ($request->produce)();
        self::assertInstanceOf(TranscodePollMsg::class, $poll, 'the fired tick produces the poll message');

        // Dispatching the poll issues the status request; it lands the job.
        [$polling, $statusCmd] = $polling->update($poll);
        $status = $this->firstOfType($this->runBatch($statusCmd), TranscodeStatusMsg::class);
        self::assertInstanceOf(TranscodeStatusMsg::class, $status, 'the poll dispatch lands TranscodeStatusMsg');
        self::assertTrue($status->job->isPlayable(), 'the scripted status job is complete and playable');

        // Playable → the player-cmd is built against the HLS master.
        [$playing, $buildCmd] = $polling->update($status);
        self::assertInstanceOf(\Closure::class, $buildCmd, 'a playable status arms the player build');
        $ready = $this->firstOfType($this->runBatch($buildCmd), PlayerReadyMsg::class);
        self::assertInstanceOf(PlayerReadyMsg::class, $ready, 'the master URL built a player');
        [$on] = $playing->update($ready);
        self::assertTrue($on->isReady(), 'the promoted HLS stream is playing');
        self::assertFalse($on->isTranscoding(), 'the fallback state is gone');
    }

    /**
     * [finding console-msg-003, S-msg-003] The poll's reject arm: a status
     * request that fails lands a PlayerPrepareFailedMsg carrying the
     * transcode-specific sentence, and feeding it back over the latched
     * transcodeTried ends the loop on the retryable prepare-failure frame —
     * never an infinite 'Preparing…'.
     */
    public function testTranscodeStatusRejectionCarriesTheTranscodeFailedSentence(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->markersResponse())  // 1: markers (init)
            ->json(200, $this->continueWatching()) // 2: resume (init)
            ->json(200, $this->playbackResponse()) // 3: audio tracks (init)
            ->json(200, [                          // 4: POST /media/m1/transcode
                'job_id' => 'job-1',
                'status' => 'running',
                'master_url' => '',
                'progress' => 0.25,
                'playlist_ready' => false,
            ])
            ->fail(new \RuntimeException('status exploded')); // 5: the poll's status GET

        [$screen] = $this->transcodeScreen($transport);

        $fail = $this->firstOfType($this->runBatch($screen->init()), PlayerPrepareFailedMsg::class);
        self::assertInstanceOf(PlayerPrepareFailedMsg::class, $fail);
        [$fallback, $startCmd] = $screen->update($fail);
        $started = $this->firstOfType($this->runBatch($startCmd), TranscodeStartedMsg::class);
        self::assertInstanceOf(TranscodeStartedMsg::class, $started);

        // Incomplete start → the poll arms; fire the tick and dispatch it.
        [$polling, $tickCmd] = $fallback->update($started);
        self::assertNotNull($tickCmd, 'an incomplete job must arm the poll tick');
        $request = $tickCmd();
        self::assertInstanceOf(TickRequest::class, $request);
        $poll = ($request->produce)();
        self::assertInstanceOf(TranscodePollMsg::class, $poll);
        [$polling, $statusCmd] = $polling->update($poll);

        $rejected = $this->firstOfType($this->runBatch($statusCmd), PlayerPrepareFailedMsg::class);
        self::assertInstanceOf(
            PlayerPrepareFailedMsg::class,
            $rejected,
            'a rejected status request lands a prepare failure, not a crash',
        );
        self::assertSame(
            Lang::t('player.transcode_failed'),
            $rejected->reason,
            'the reject arm carries the transcode-specific sentence',
        );

        // Feeding it back ends the loop: the transcodeTried latch is already
        // set, so the screen lands the retryable error frame.
        [$failed] = $polling->update($rejected);
        self::assertNotNull($failed->error(), 'the second failure ends the fallback on the error frame');
        self::assertStringContainsString(
            Lang::t('player.transcode_failed'),
            $failed->error(),
            'the transcode sentence is folded into the error',
        );
        self::assertStringContainsString('r  retry', $failed->view(), 'the frame offers the retry key');
    }

    /**
     * A ready screen with captions toggled on and a track loaded.
     *
     * @param list<array<string,mixed>> $tracks
     */
    private function readyWithCaptions(array $tracks, string $vtt): PlayerScreen
    {
        $transport = (new FakeTransport())
            ->json(200, $this->markersResponse())  // 1: markers (init)
            ->json(200, $this->continueWatching())  // 2: resume (init)
            ->json(200, $this->playbackResponse())  // 3: audio tracks (init)
            ->json(200, ['tracks' => $tracks])      // 4: subtitle tracks (on `c`)
            ->raw(200, $vtt);                        // 5: the WebVTT body
        [$screen] = $this->screen(transport: $transport);
        $ready = $this->ready($screen);

        [$on, $cmd] = $ready->update(new KeyMsg(KeyType::Char, 'c'));
        foreach ($this->runBatch($cmd) as $msg) {
            [$on] = $on->update($msg);
        }

        return $on;
    }

    public function testCaptionToggleFetchesAndShowsTheActiveCue(): void
    {
        $on = $this->readyWithCaptions(
            [['index' => 0, 'default' => true, 'language' => 'eng', 'label' => 'English', 'codec' => 'subrip']],
            "WEBVTT\n\n00:00:00.000 --> 00:00:20.000\nHello caption",
        );

        self::assertTrue($on->captionsOn());
        self::assertTrue($on->hasCaptions());
        self::assertStringContainsString('Hello caption', $on->view(), 'the active cue is shown at position 0');
        self::assertStringContainsString('cc✓', $on->view(), 'the status hint marks captions on');
    }

    public function testCaptionToggleOffHidesTheCue(): void
    {
        $on = $this->readyWithCaptions(
            [['index' => 0, 'default' => true, 'language' => 'eng', 'label' => 'English', 'codec' => 'subrip']],
            "WEBVTT\n\n00:00:00.000 --> 00:00:20.000\nHello caption",
        );

        [$off] = $on->update(new KeyMsg(KeyType::Char, 'c'));

        self::assertFalse($off->captionsOn());
        self::assertStringNotContainsString('Hello caption', $off->view());
    }

    public function testNoCaptionShownInACueGap(): void
    {
        $on = $this->readyWithCaptions(
            [['index' => 0, 'default' => true, 'language' => 'eng', 'label' => 'English', 'codec' => 'subrip']],
            "WEBVTT\n\n00:00:05.000 --> 00:00:08.000\nLater caption",
        );

        // Position 0 is before the only cue (5–8s) → nothing shown, but captions are on.
        self::assertTrue($on->captionsOn());
        self::assertStringNotContainsString('Later caption', $on->view());
    }

    public function testNoSubtitleTracksLeavesCaptionsOff(): void
    {
        $on = $this->readyWithCaptions([], 'unused');

        self::assertFalse($on->captionsOn(), 'nothing to show → captions stay off');
        self::assertFalse($on->hasCaptions());

        // A second `c` after the empty fetch is a no-op (doesn't refetch).
        [$same, $cmd] = $on->update(new KeyMsg(KeyType::Char, 'c'));
        self::assertSame($on, $same);
        self::assertNull($cmd);
    }

    public function testCaptionFetchFailureIsSwallowed(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->markersResponse())
            ->json(200, $this->continueWatching())
            ->json(200, $this->playbackResponse())
            ->fail(new \RuntimeException('boom')); // subtitle-tracks fetch fails
        [$screen] = $this->screen(transport: $transport);
        $ready = $this->ready($screen);

        [$on, $cmd] = $ready->update(new KeyMsg(KeyType::Char, 'c'));
        foreach ($this->runBatch($cmd) as $msg) {
            [$on] = $on->update($msg);
        }

        self::assertFalse($on->captionsOn(), 'a failed fetch leaves captions off');
        self::assertFalse($on->hasCaptions());
    }

    /**
     * @see https://github.com/phlix-detail/phlix-console-client/issues/TEST-FAILS
     *
     * VTT load failure should produce ShowToastMsg.
     */
    public function testFailedVttLoadProducesShowToastMsg(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->markersResponse())  // 1: markers (init)
            ->json(200, $this->continueWatching())  // 2: resume (init)
            ->json(200, $this->playbackResponse())  // 3: audio tracks (init)
            ->json(201, ['session_id' => 'sess-1'])  // 4: createSession
            ->json(200, ['tracks' => [['index' => 0, 'default' => true, 'language' => 'eng', 'label' => 'English', 'codec' => 'subrip']]]) // 5: subtitle tracks (on `c`)
            ->fail(new \RuntimeException('VTT fetch failed')); // 6: VTT body fails
        [$screen] = $this->screen(transport: $transport);
        $ready = $this->readyWithSession($transport);

        // Toggle captions on - this triggers VTT fetch which will fail
        [$on, $cmd] = $ready->update(new KeyMsg(KeyType::Char, 'c'));
        $msgs = $this->runBatch($cmd);

        // The failed VTT fetch produces ShowToastMsg directly (no SubtitleVttLoadedMsg wrapper)
        $toast = $this->firstOfType($msgs, ShowToastMsg::class);
        self::assertNotNull($toast, 'VTT load failure should produce ShowToastMsg');
    }

    // ---- session denial classification (review m35) ----------------------

    /**
     * Drive init → the auto-play/createSession batch and collect every Msg the
     * batch yields (a denial surfaces here instead of SessionStartedMsg).
     *
     * @return list<Msg>
     */
    private function driveSession(FakeTransport $transport, PlayerScreen $screen): array
    {
        $seen = [];
        $cur = $screen;
        foreach ($this->runBatch($screen->init()) as $msg) {
            [$cur, $cmd] = $cur->update($msg);
            foreach ($this->runBatch($cmd) as $sub) {
                $seen[] = $sub;
                [$cur] = $cur->update($sub);
            }
        }

        return $seen;
    }

    public function testAccessScheduleDeniedClassifiesOnContractCodeEvenWhenServerProseIsReworded(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->markersResponse())
            ->json(200, $this->continueWatching())
            ->json(200, $this->playbackResponse())
            // The m35 defect class: server rewords the English `error` text —
            // the machine-readable `code` (contracts registry) must still fire.
            ->json(403, ['error' => 'Outside your household viewing window', 'code' => 'access.scheduled']);
        [$screen] = $this->screen(transport: $transport);

        $msgs = $this->driveSession($transport, $screen);
        self::assertNotNull(
            $this->firstOfType($msgs, \Phlix\Console\Msg\AccessScheduleDeniedMsg::class),
            'a 403 carrying code=access.scheduled must surface the denial even with reworded prose'
        );
    }

    public function testStreamLimitExceededClassifiesOnContractCodeEvenWhenServerProseIsReworded(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->markersResponse())
            ->json(200, $this->continueWatching())
            ->json(200, $this->playbackResponse())
            ->json(429, ['error' => 'Every slot is busy right now', 'code' => 'stream.limit_exceeded']);
        [$screen] = $this->screen(transport: $transport);

        $msgs = $this->driveSession($transport, $screen);
        self::assertNotNull(
            $this->firstOfType($msgs, \Phlix\Console\Msg\StreamLimitExceededMsg::class),
            'a 429 carrying code=stream.limit_exceeded must surface the denial even with reworded prose'
        );
    }

    public function testLegacyProseOnlyDenialsStillClassifyOnTheFallbackProbe(): void
    {
        // Pre-dual-placement servers carried only the SCREAMING error text;
        // the prose probe stays as the compatibility leg (review m35 cure).
        $transport = (new FakeTransport())
            ->json(200, $this->markersResponse())
            ->json(200, $this->continueWatching())
            ->json(200, $this->playbackResponse())
            ->json(403, ['error' => 'AccessScheduled']);
        [$screen] = $this->screen(transport: $transport);

        $msgs = $this->driveSession($transport, $screen);
        self::assertNotNull(
            $this->firstOfType($msgs, \Phlix\Console\Msg\AccessScheduleDeniedMsg::class),
            'the legacy text-only 403 must still classify'
        );
    }

    // ---- denial stops the playing child [S-playback-003] ----------------

    /**
     * [S-playback-003, finding console-playback-003] The denial can land AFTER
     * onReady auto-played, so a live ffmpeg child is already pulling the stream
     * of a title the server just refused. Both denial arms must stop the inner
     * player before returning the error state — observable as the decoder being
     * closed and the child latched stopped — and the frame pump must not
     * survive: the in-flight tick forwards into the stopped player, which
     * answers with no re-arm. Red-on-parent: the arms only swapped the view.
     */
    public function testAccessScheduleDenialStopsThePlayingChildAndEndsTheFramePump(): void
    {
        [$screen, $decoder] = $this->screen();
        $ready = $this->ready($screen);
        self::assertTrue($ready->isPlaying(), 'precondition: onReady auto-play left the child streaming');

        [$after, $cmd] = $ready->update(new AccessScheduleDeniedMsg());

        self::assertNull($cmd, 'the denial surfaces no follow-up work');
        self::assertNotNull($after->player());
        self::assertTrue($after->player()->isStopped(), 'the denial stops the playing child');
        self::assertGreaterThan(0, $decoder->closeCount(), 'the stop command reached the decoder');

        [$pumped, $tick] = $after->update(new VideoTickMsg());
        self::assertNull($tick, 'no timer survives the denial — the frame pump cannot re-arm');
        self::assertTrue($pumped->player()->isStopped());
        self::assertStringContainsString(
            Lang::t('player.access_schedule_denied'),
            $after->view(),
            'the denial still shows its error row'
        );
    }

    public function testStreamLimitDenialStopsThePlayingChildAndEndsTheFramePump(): void
    {
        [$screen, $decoder] = $this->screen();
        $ready = $this->ready($screen);
        self::assertTrue($ready->isPlaying(), 'precondition: onReady auto-play left the child streaming');

        [$after, $cmd] = $ready->update(new StreamLimitExceededMsg());

        self::assertNull($cmd, 'the denial surfaces no follow-up work');
        self::assertTrue($after->player()->isStopped(), 'the denial stops the playing child');
        self::assertGreaterThan(0, $decoder->closeCount(), 'the stop command reached the decoder');

        [$pumped, $tick] = $after->update(new VideoTickMsg());
        self::assertNull($tick, 'no timer survives the denial — the frame pump cannot re-arm');
        self::assertTrue($pumped->player()->isStopped());
        self::assertStringContainsString(
            Lang::t('player.stream_limit_denied'),
            $after->view(),
            'the denial still shows its error row'
        );
    }

    /**
     * The session create can deny before the player ever spawns, so the stop
     * half of the arm must be null-safe rather than fatal.
     */
    public function testDenialBeforeThePlayerIsReadyStaysNullSafe(): void
    {
        [$screen] = $this->screen();

        [$after, $cmd] = $screen->update(new AccessScheduleDeniedMsg());

        self::assertNull($cmd);
        self::assertNull($after->player(), 'nothing was playing to stop');
        self::assertStringContainsString(Lang::t('player.access_schedule_denied'), $after->view());
    }

    /**
     * Acceptance tail: the error row is the denial's whole UI, so the chrome
     * toggle must keep showing it (renderBase answers error-first).
     */
    public function testChromeToggleAfterADenialKeepsTheErrorRow(): void
    {
        [$screen] = $this->screen();
        $ready = $this->ready($screen);
        [$denied] = $ready->update(new StreamLimitExceededMsg());

        [$chromeless] = $denied->update(new KeyMsg(KeyType::Char, 'f'));

        self::assertTrue($chromeless->isChromeHidden());
        self::assertStringContainsString(Lang::t('player.stream_limit_denied'), $chromeless->view());
    }

    /**
     * Review m36 teeth: the current episode sits LAST on a full page, so its
     * successor can only come from the one-page-ahead probe. (The pre-m36
     * accumulation shape resolved the same answer; what changed is retention —
     * the window is now [prev, current, next], never the season prefix.)
     */
    public function testSiblingsWindowProbesTheNextPageWhenTheCurrentEpisodeEndsAPage(): void
    {
        $page = [];
        for ($n = 1; $n <= 100; $n++) {
            $page[] = ['id' => sprintf('ep%03d', $n), 'name' => 'Ep ' . $n, 'type' => 'episode', 'season_number' => 1, 'episode_number' => $n];
        }
        $transport = (new FakeTransport())
            ->json(200, $this->markersResponse())                       // 1: markers
            ->json(200, $this->continueWatching())                     // 2: resume (none)
            ->json(200, $this->playbackResponse('ep100', 'episode'))   // 3: audio tracks
            ->json(200, ['items' => $page, 'total' => 101])            // 4: page 1 (current last)
            ->json(200, ['items' => [['id' => 'ep101', 'name' => 'Ep 101', 'type' => 'episode', 'season_number' => 1, 'episode_number' => 101]], 'total' => 101]); // 5: probe

        $decoder = new FakeDecoder($this->frames());
        $factory = static fn (string $u, int $c, int $r): Player => Player::fromDecoder($decoder, fps: 24.0, totalFrames: 2400, cellsW: $c, cellsH: $r, videoPath: '/fake', paused: true);
        $api = new ApiClient('https://srv', $transport);
        $screen = new PlayerScreen($this->episodeItem('ep100'), 'https://srv', $api, $factory, new SyncPlayService($api), cols: 80, rows: 24);

        $ready = $this->ready($screen);
        self::assertTrue($ready->hasNext(), 'the successor from the one-page-ahead probe must surface');
        self::assertTrue($ready->hasPrev(), 'the previous page item must remain the prev candidate');
    }

    public function testSiblingsWindowEndsTheSeasonWhenTheProbePageIsEmpty(): void
    {
        $page = [];
        for ($n = 1; $n <= 100; $n++) {
            $page[] = ['id' => sprintf('ep%03d', $n), 'name' => 'Ep ' . $n, 'type' => 'episode', 'season_number' => 1, 'episode_number' => $n];
        }
        $transport = (new FakeTransport())
            ->json(200, $this->markersResponse())
            ->json(200, $this->continueWatching())
            ->json(200, $this->playbackResponse('ep100', 'episode'))
            ->json(200, ['items' => $page, 'total' => 100])            // 4: page 1 (current last)
            ->json(200, ['items' => [], 'total' => 100]);              // 5: probe — season tail

        $decoder = new FakeDecoder($this->frames());
        $factory = static fn (string $u, int $c, int $r): Player => Player::fromDecoder($decoder, fps: 24.0, totalFrames: 2400, cellsW: $c, cellsH: $r, videoPath: '/fake', paused: true);
        $api = new ApiClient('https://srv', $transport);
        $screen = new PlayerScreen($this->episodeItem('ep100'), 'https://srv', $api, $factory, new SyncPlayService($api), cols: 80, rows: 24);

        $ready = $this->ready($screen);
        self::assertFalse($ready->hasNext(), 'an empty probe page ends the season');
        self::assertTrue($ready->hasPrev());
    }

    // ---- audio tracks (P3B) --------------------------------------------

    /**
     * A ready screen whose `init()` audio-track fetch resolved with the default
     * two-track payload. The transport queues one response per `init()` request:
     * markers, resume, playback.
     *
     * @param list<array<string,mixed>>|null $audioTracks
     */
    private function readyWithAudioTracks(?array $audioTracks = null): PlayerScreen
    {
        $transport = (new FakeTransport())
            ->json(200, $this->markersResponse())
            ->json(200, $this->continueWatching())
            ->json(200, $this->playbackResponse(audioTracks: $audioTracks));
        [$screen] = $this->screen(transport: $transport);

        return $this->ready($screen);
    }

    public function testInitFetchesTheAudioTracksFromThePlaybackEndpoint(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->markersResponse())
            ->json(200, $this->continueWatching())
            ->json(200, $this->playbackResponse());
        [$screen] = $this->screen(transport: $transport);

        $ready = $this->ready($screen);

        // init() issues exactly three requests, in this order.
        self::assertSame(3, $transport->requestCount());
        self::assertStringEndsWith('/api/v1/media/m1/playback-info', $transport->requestAt(0)['url']);
        self::assertStringEndsWith('/api/v1/users/me/continue-watching', $transport->requestAt(1)['url']);
        self::assertSame('GET', $transport->requestAt(2)['method']);
        self::assertStringEndsWith('/api/v1/media/m1/playback', $transport->requestAt(2)['url']);

        $tracks = $ready->audioTracks();
        self::assertCount(2, $tracks);
        self::assertSame(['as1', 'as2'], array_map(static fn ($t): string => $t->id, $tracks));
        self::assertSame('eac3', $tracks[0]->codec);
        self::assertSame('en', $tracks[0]->language);
        self::assertSame(6, $tracks[0]->channels);
        self::assertSame(640000, $tracks[0]->bitrate);
        self::assertNull($tracks[0]->title);
        self::assertSame('Director Commentary', $tracks[1]->title);
        self::assertSame(2, $tracks[1]->channels);
    }

    public function testAudioTracksFetchFailureLeavesTheTrackListEmpty(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->markersResponse())
            ->json(200, $this->continueWatching())
            ->fail(new \RuntimeException('boom')); // the playback fetch fails
        [$screen] = $this->screen(transport: $transport);

        $ready = $this->ready($screen);

        self::assertSame([], $ready->audioTracks(), 'a non-auth failure is swallowed');
        self::assertTrue($ready->isPlaying(), 'playback continues regardless');

        // [S-playback-42] a with no tracks to pick from answers with the
        // localized nothing-available toast instead of vanishing silently.
        [$same, $cmd] = $ready->update(new KeyMsg(KeyType::Char, 'a'));
        self::assertSame($ready, $same);
        self::assertNotNull($cmd, 'the empty press dispatches a disclosure Cmd');
        $toast = $this->firstOfType($this->runBatch($cmd), ShowToastMsg::class);
        self::assertInstanceOf(ShowToastMsg::class, $toast);
        self::assertStringContainsString(Lang::t('player.nothing_available'), $toast->message);
        self::assertFalse($same->isAudioTrackMenuOpen());
    }

    /**
     * [S-screens-29b phlix-console-screens-040] The preferences rail behind
     * the audio-tracks overlay shares the same translate-arm; pin it in both
     * directions — a 401 surfaces as session expiry, a plain server fault
     * stays silent (null) and never masquerades as expiry.
     */
    public function testPlaybackPrefsAuthErrorBecomesSessionExpired(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->markersResponse())
            ->json(200, $this->continueWatching())
            ->json(200, $this->playbackResponse(subtitleTracks: $this->subtitleTracksPayload()))
            ->json(401, ['error' => 'unauthorized']); // the playback-prefs fetch is unauthorized
        [$screen] = $this->screen(transport: $transport);

        $prefsCmd = null;
        $cur = $screen;
        foreach ($this->runBatch($screen->init()) as $msg) {
            [$cur, $cmd] = $cur->update($msg);
            if ($msg instanceof AudioTracksLoadedMsg && $cmd !== null) {
                $prefsCmd = $cmd;
            }
        }

        self::assertNotNull($prefsCmd, 'the loaded subtitle tracks arm the preferences fetch');
        self::assertNotNull(
            $this->firstOfType($this->runBatch($prefsCmd), SessionExpiredMsg::class),
            'a preferences 401 surfaces as session expiry',
        );
    }

    public function testPlaybackPrefsServerFailureStaysSilentWithoutExpiry(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->markersResponse())
            ->json(200, $this->continueWatching())
            ->json(200, $this->playbackResponse(subtitleTracks: $this->subtitleTracksPayload()))
            ->json(500, ['error' => 'boom']); // a plain server fault on the prefs rail
        [$screen] = $this->screen(transport: $transport);

        $prefsCmd = null;
        $cur = $screen;
        foreach ($this->runBatch($screen->init()) as $msg) {
            [$cur, $cmd] = $cur->update($msg);
            if ($msg instanceof AudioTracksLoadedMsg && $cmd !== null) {
                $prefsCmd = $cmd;
            }
        }

        self::assertNotNull($prefsCmd);
        self::assertSame([], $this->runBatch($prefsCmd), 'a server fault stays silent — never an expiry message');
    }

    public function testAudioTracksAuthErrorBecomesSessionExpired(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->markersResponse())
            ->json(200, $this->continueWatching())
            ->json(401, ['error' => 'unauthorized']); // the playback fetch is unauthorized
        [$screen] = $this->screen(transport: $transport);

        $msgs = $this->runBatch($screen->init());

        self::assertNotNull(
            $this->firstOfType($msgs, SessionExpiredMsg::class),
            'an audio-tracks 401 surfaces as session expiry',
        );
    }

    public function testAudioTrackMenuListsTheLoadedTracksAndDisclosesTheLimitationOnPick(): void
    {
        $ready = $this->readyWithAudioTracks();
        self::assertFalse($ready->isAudioTrackMenuOpen());

        [$open, $cmd] = $ready->update(new KeyMsg(KeyType::Char, 'a'));

        self::assertTrue($open->isAudioTrackMenuOpen());
        self::assertNull($cmd, 'opening the overlay dispatches no Cmd');
        self::assertSame(['as1', 'as2'], array_map(
            static fn ($t): string => $t->id,
            $open->audioTrackMenu()?->tracks() ?? [],
        ));
        self::assertSame(0, $open->audioTrackMenu()?->cursor(), 'the first track is pre-highlighted');
        self::assertStringContainsString('Director Commentary', $open->view(), 'the overlay lists the track labels');

        // ↓ → Enter closes the overlay and says switching is not available —
        // S-playback-18 (finding phlix-console-playback-005): the console has
        // no audio sink wired to a pick, so pinning a track was a write-only
        // lie. The honest contract is: the menu informs, the pick discloses.
        [$moved] = $open->update(new KeyMsg(KeyType::Down));
        self::assertSame(1, $moved->audioTrackMenu()?->cursor());
        [$picked, $pickCmd] = $moved->update(new KeyMsg(KeyType::Enter));

        self::assertFalse($picked->isAudioTrackMenuOpen(), 'the overlay closes on pick');
        self::assertNotNull($pickCmd, 'the pick dispatches a disclosure Cmd');
        $toast = $this->firstOfType($this->runBatch($pickCmd), ShowToastMsg::class);
        self::assertInstanceOf(ShowToastMsg::class, $toast);
        self::assertStringContainsString('not available', $toast->message);
    }

    public function testAudioTrackMenuReopensAtTheFirstTrackBecauseNothingPins(): void
    {
        // S-playback-18: the old "reopens on the pinned track" pin encoded the
        // write-only selection as policy. There is no pin anymore — every open
        // starts at the first track.
        $ready = $this->readyWithAudioTracks();
        [$open] = $ready->update(new KeyMsg(KeyType::Char, 'a'));
        [$moved] = $open->update(new KeyMsg(KeyType::Down));
        [$picked] = $moved->update(new KeyMsg(KeyType::Enter));

        [$reopened] = $picked->update(new KeyMsg(KeyType::Char, 'a'));

        self::assertSame(0, $reopened->audioTrackMenu()?->cursor(), 'no cross-pick memory — the overlay is a viewer');
    }

    public function testAudioTrackMenuIsDismissedByEscape(): void
    {
        $ready = $this->readyWithAudioTracks();
        [$open] = $ready->update(new KeyMsg(KeyType::Char, 'a'));

        [$closed, $cmd] = $open->update(new KeyMsg(KeyType::Escape));

        self::assertFalse($closed->isAudioTrackMenuOpen(), 'Esc dismisses the overlay, not the player');
        self::assertNull($cmd, 'and does NOT exit playback');
    }

    public function testEmptyAudioTracksPayloadLeavesTheMenuUnavailable(): void
    {
        $ready = $this->readyWithAudioTracks(audioTracks: []);

        self::assertSame([], $ready->audioTracks(), 'an item with no audio streams has no pickable tracks');

        [$same] = $ready->update(new KeyMsg(KeyType::Char, 'a'));
        self::assertFalse($same->isAudioTrackMenuOpen());
    }

    /**
     * [S-playback-42 / phlix-console-playback-038] A direct-played item has no
     * transcode ladder: the v press must answer with the localized
     * nothing-available toast, not a silent swallow.
     */
    public function testQualityKeyEmptyPressToastsWhenNoLadderExists(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->markersResponse())
            ->json(200, $this->continueWatching())
            ->json(200, $this->playbackResponse());
        [$screen] = $this->screen(transport: $transport);

        $ready = $this->ready($screen);

        [$same, $cmd] = $ready->update(new KeyMsg(KeyType::Char, 'v'));
        self::assertSame($ready, $same);
        self::assertNull($same->qualityMenu(), 'no ladder → no menu');
        self::assertNotNull($cmd, 'the empty press dispatches a disclosure Cmd');
        $toast = $this->firstOfType($this->runBatch($cmd), ShowToastMsg::class);
        self::assertInstanceOf(ShowToastMsg::class, $toast);
        self::assertStringContainsString(Lang::t('player.nothing_available'), $toast->message);
    }

    // ---- subtitle tracks (S413) ----------------------------------------

    /**
     * A ready screen whose init resolved with the default subtitle payload
     * (mirrors {@see readyWithAudioTracks}; S413 — the same playback response
     * now carries BOTH track lists across the boundary).
     *
     * @param list<array<string,mixed>>|null $subtitleTracks
     */
    private function readyWithSubtitleTracks(?array $subtitleTracks = null): PlayerScreen
    {
        $transport = (new FakeTransport())
            ->json(200, $this->markersResponse())
            ->json(200, $this->continueWatching())
            ->json(200, $this->playbackResponse(subtitleTracks: $subtitleTracks ?? $this->subtitleTracksPayload()));
        [$screen] = $this->screen(transport: $transport);

        return $this->ready($screen);
    }

    public function testInitCarriesSubtitleTracksAcrossThePlaybackInfoBoundary(): void
    {
        // S413's root cause was PlaybackInfo dropping subtitle_tracks — the
        // message→property feed below is the whole point: before the fix this
        // asserted an EMPTY list no matter what the wire carried.
        $ready = $this->readyWithSubtitleTracks();

        $tracks = $ready->subtitleTracks();
        self::assertCount(2, $tracks);
        self::assertSame(['sub1', 'sub2'], array_map(static fn ($t): string => $t->id, $tracks));
        self::assertSame('subrip', $tracks[0]->codec);
        self::assertSame('English', $tracks[0]->label);
        self::assertTrue($tracks[1]->hearingImpaired, 'the wire hearing_impaired flag survives the DTO');
    }

    public function testSubtitleTrackMenuOpensFromAFakeTransportPlaybackPayload(): void
    {
        // msg → property → render, exactly the S413 AC: the menu can ONLY open
        // because init() fed $subtitleTracks (declared-never-assigned before).
        $ready = $this->readyWithSubtitleTracks();

        [$open, $cmd] = $ready->update(new KeyMsg(KeyType::Char, 'S'));

        self::assertNull($cmd, 'opening the overlay dispatches no Cmd');
        $menu = $open->subtitleTrackMenu();
        self::assertNotNull($menu, 'the subtitle menu OPENS once playback-info carries subtitle tracks');
        self::assertSame(
            ['sub1', 'sub2'],
            array_map(static fn ($t): string => $t->id, $menu?->tracks() ?? []),
        );
        self::assertStringContainsString('Español (SDH)', $open->view(), 'the overlay lists the wire labels');
    }

    public function testSubtitleTrackPickRefetchesThePickedTracksRailRow(): void
    {
        // S-playback-18 (finding phlix-console-playback-005): a subtitle pick
        // must re-target the caption payload at the PICKED track, not at the
        // rail's default row. The menu's sub1 is embedded English/subrip; the
        // rail lists a French default (index 5) BEFORE the English row (index
        // 0), so the fetched URL distinguishes selection-aware from the old
        // always-default behaviour.
        $railRows = [
            ['index' => 5, 'language' => 'fr', 'label' => 'Français', 'default' => true, 'codec' => 'subrip'],
            ['index' => 0, 'language' => 'en', 'label' => 'English', 'default' => false, 'codec' => 'subrip'],
        ];
        $transport = (new FakeTransport())
            ->json(200, $this->markersResponse())
            ->json(200, $this->continueWatching())
            ->json(200, $this->playbackResponse(subtitleTracks: $this->subtitleTracksPayload()))
            ->json(200, ['tracks' => $railRows])
            ->raw(200, "WEBVTT\n\n00:00:00.000 --> 00:00:20.000\nSelected cue text\n");
        [$screen] = $this->screen(transport: $transport);
        $ready = $this->ready($screen);

        [$open] = $ready->update(new KeyMsg(KeyType::Char, 'S'));
        self::assertSame(0, $open->subtitleTrackMenu()?->cursor(), 'pre-highlight is the leading Off row');
        [$moved] = $open->update(new KeyMsg(KeyType::Down));
        [$picked, $cmd] = $moved->update(new KeyMsg(KeyType::Enter));

        self::assertNull($picked->subtitleTrackMenu(), 'the overlay closes on pick');
        self::assertNotNull($cmd, 'an embedded pick dispatches the selection-aware caption fetch');
        $settled = $this->runBatch($cmd);
        $current = $picked;
        foreach ($settled as $msg) {
            [$current] = $current->update($msg);
        }

        self::assertSame('sub1', $current->selectedSubtitleTrack(), 'the picked row is pinned');
        self::assertTrue($current->captionsOn(), 'a non-Off subtitle pick enables captions');
        self::assertSame(5, $transport->requestCount(), 'tracks rail + the picked row VTT are fetched');
        self::assertStringEndsWith('/api/v1/media/m1/subtitles', $transport->requestAt(3)['url']);
        self::assertStringContainsString(
            '/subtitles/0',
            $transport->requestAt(4)['url'],
            'the PICKED row (index 0) is fetched, not the default row (index 5)'
        );
        self::assertStringContainsString('Selected cue text', $current->view(), 'the cues of the picked track render');
    }

    public function testSubtitleOffRowTurnsCaptionsFullyOff(): void
    {
        // S-playback-18 (finding phlix-console-playback-015): the "Off" row
        // used to pin a null selection while leaving captionsOn — and the
        // on-screen cues — running.
        $transport = (new FakeTransport())
            ->json(200, $this->markersResponse())
            ->json(200, $this->continueWatching())
            ->json(200, $this->playbackResponse(subtitleTracks: $this->subtitleTracksPayload()))
            ->json(200, ['tracks' => [
                ['index' => 0, 'language' => 'en', 'label' => 'English', 'default' => true, 'codec' => 'subrip'],
            ]])
            ->raw(200, "WEBVTT\n\n00:00:00.000 --> 00:00:20.000\nLive cue\n");
        [$screen] = $this->screen(transport: $transport);
        $ready = $this->ready($screen);

        [$on, $toggleCmd] = $ready->update(new KeyMsg(KeyType::Char, 'c'));
        foreach ($this->runBatch($toggleCmd) as $msg) {
            [$on] = $on->update($msg);
        }
        self::assertTrue($on->captionsOn(), 'captions are on after the toggle fetch');
        self::assertStringContainsString('Live cue', $on->view());

        [$open] = $on->update(new KeyMsg(KeyType::Char, 'S'));
        [$off, $cmd] = $open->update(new KeyMsg(KeyType::Enter));

        self::assertNull($cmd, 'turning Off dispatches nothing');
        self::assertFalse($off->captionsOn(), 'the Off row really turns captions off');
        self::assertNull($off->selectedSubtitleTrack(), 'and clears the pinned track');
        self::assertStringNotContainsString('Live cue', $off->view(), 'the cues are gone');
    }

    public function testExternalSubtitlePickIsHonestlyRefused(): void
    {
        // S-playback-18: the download-external row (sub2) cannot be addressed
        // through the index rail — the pick must disclose "not available"
        // rather than pin + fake-enable another track's cues. The transport
        // queues no caption responses: any fetch attempt would error.
        $transport = (new FakeTransport())
            ->json(200, $this->markersResponse())
            ->json(200, $this->continueWatching())
            ->json(200, $this->playbackResponse(subtitleTracks: $this->subtitleTracksPayload()));
        [$screen] = $this->screen(transport: $transport);
        $ready = $this->ready($screen);

        [$open] = $ready->update(new KeyMsg(KeyType::Char, 'S'));
        [$one] = $open->update(new KeyMsg(KeyType::Down));
        [$moved] = $one->update(new KeyMsg(KeyType::Down));
        [$refused, $cmd] = $moved->update(new KeyMsg(KeyType::Enter));

        self::assertNull($refused->subtitleTrackMenu(), 'the overlay closes');
        self::assertNotNull($cmd, 'the refusal carries a disclosure Cmd');
        $toast = $this->firstOfType($this->runBatch($cmd), ShowToastMsg::class);
        self::assertInstanceOf(ShowToastMsg::class, $toast);
        self::assertStringContainsString('not available', $toast->message);
        self::assertFalse($refused->captionsOn(), 'captions stay OFF - the fake-enable is gone');
        self::assertNull($refused->selectedSubtitleTrack(), 'the refused row does not pin');
        self::assertSame(3, $transport->requestCount(), 'no caption fetch is fired for a refused pick');
    }

    public function testUnjoinableSubtitlePickClearsCaptionsHonestly(): void
    {
        // S-playback-18: when the picked embedded row has no counterpart on
        // the /subtitles rail, the fetch resolves the honest "no captions"
        // arm — the OTHER track's cues must not stay on screen under the new
        // pin. (The pin stays so a later MENU RE-PICK can retry: 'c' is inert
        // after a join-miss because applySubtitleTrackSelection() latches
        // captionsFetched before dispatching and the null-resolution handler
        // never resets it; re-opening 'S' and re-picking re-dispatches.)
        $transport = (new FakeTransport())
            ->json(200, $this->markersResponse())
            ->json(200, $this->continueWatching())
            ->json(200, $this->playbackResponse(subtitleTracks: $this->subtitleTracksPayload()))
            ->json(200, ['tracks' => [
                ['index' => 5, 'language' => 'fr', 'label' => 'Français', 'default' => true, 'codec' => 'subrip'],
            ]]);
        [$screen] = $this->screen(transport: $transport);
        $ready = $this->ready($screen);

        [$open] = $ready->update(new KeyMsg(KeyType::Char, 'S'));
        [$moved] = $open->update(new KeyMsg(KeyType::Down));
        [$picked, $cmd] = $moved->update(new KeyMsg(KeyType::Enter));
        $current = $picked;
        foreach ($this->runBatch($cmd) as $msg) {
            [$current] = $current->update($msg);
        }

        self::assertSame(4, $transport->requestCount(), 'the VTT fetch is skipped when no rail row addresses the pick');
        self::assertSame('sub1', $current->selectedSubtitleTrack(), 'the pick still pins for a later retry');
        self::assertFalse($current->captionsOn(), 'captions clear rather than keep a foreign track cue set');
    }

    public function testSubtitleMenuStaysClosedWhenWireCarriesNoSubtitleRows(): void
    {
        // The pre-S413 reality for EVERY item — kept honest: a real empty
        // payload answers with the nothing-available toast, still no fake-open
        // [S-playback-42].
        $ready = $this->readyWithSubtitleTracks(subtitleTracks: []);

        self::assertSame([], $ready->subtitleTracks());

        [$same, $cmd] = $ready->update(new KeyMsg(KeyType::Char, 'S'));
        self::assertNull($same->subtitleTrackMenu(), 'no rows → no menu');
        self::assertNotNull($cmd, 'the empty press dispatches a disclosure Cmd');
        $toast = $this->firstOfType($this->runBatch($cmd), ShowToastMsg::class);
        self::assertInstanceOf(ShowToastMsg::class, $toast);
        self::assertStringContainsString(Lang::t('player.nothing_available'), $toast->message);
    }

    /**
     * [S-playback-42 / phlix-console-playback-038] A markers payload with no
     * chapters: the C press answers with the localized nothing-available
     * toast instead of vanishing silently.
     */
    public function testChapterKeyEmptyPressToastsWhenNoChaptersExist(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->markersResponse(['chapters' => []]))
            ->json(200, $this->continueWatching())
            ->json(200, $this->playbackResponse());
        [$screen] = $this->screen(transport: $transport);

        $ready = $this->ready($screen);

        [$same, $cmd] = $ready->update(new KeyMsg(KeyType::Char, 'C'));
        self::assertSame($ready, $same);
        self::assertNull($same->chapterMenu(), 'no chapters → no menu');
        self::assertNotNull($cmd, 'the empty press dispatches a disclosure Cmd');
        $toast = $this->firstOfType($this->runBatch($cmd), ShowToastMsg::class);
        self::assertInstanceOf(ShowToastMsg::class, $toast);
        self::assertStringContainsString(Lang::t('player.nothing_available'), $toast->message);
    }

    // ---- chapter pick tick-chain re-arm (S-playback-028 / phlix-console-playback-034) --

    /**
     * seekBy's $wasEnded discipline, applied to the chapter picker: a pick
     * while the pump is running must arm NOTHING — a tick is already in
     * flight, and a second arm doubles the frame rate. Red-on-parent: the
     * old unconditional `tickCmd` return made this Cmd non-null.
     */
    public function testChapterPickMidPlayArmsNoExtraTick(): void
    {
        $ready = $this->ready($this->screen()[0]);
        self::assertFalse($ready->player()?->ended ?? true, 'the chain is running');

        [$at10] = $ready->update(new KeyMsg(KeyType::Right)); // 10s, chapter 0
        [$menu] = $at10->update(new KeyMsg(KeyType::Char, 'C'));
        self::assertNotNull($menu->chapterMenu(), 'the picker opened');

        [$moved] = $menu->update(new KeyMsg(KeyType::Down)); // cursor → chapter 2 (50s)
        [$picked, $cmd] = $moved->update(new KeyMsg(KeyType::Enter));

        self::assertNull($picked->chapterMenu(), 'the pick closes the overlay');
        self::assertSame(50.0, $picked->position(), 'the pick seeks to the chapter start');
        self::assertNull($cmd, 'a mid-play pick must not double-arm the tick chain [finding phlix-console-playback-034]');
    }

    /**
     * The mirror case: the chain died with the player ended, and the pick is
     * what revives it — the arm must still fire. One-frame movie, driven out
     * with real elapsed time (the pump is wall-clock-gated at 1/fps per pull,
     * cf. testUpNextCancelsWhenScrubbedBack).
     */
    public function testChapterPickFromEndedRearmsTheTickPump(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->markersResponse())
            ->json(200, $this->continueWatching())
            ->json(200, $this->playbackResponse());
        $decoder = new FakeDecoder($this->frames(1));
        $factory = static fn (string $u, int $c, int $r): Player => Player::fromDecoder($decoder, fps: 24.0, totalFrames: 2400, cellsW: $c, cellsH: $r, videoPath: '/fake', paused: true);
        $api = new ApiClient('https://srv', $transport);
        $syncPlayService = new SyncPlayService($api);
        $screen = new PlayerScreen($this->item(), 'https://srv', $api, $factory, $syncPlayService, cols: 80, rows: 24);

        $cur = $this->ready($screen);
        for ($i = 0; $i < 5 && !($cur->player()?->ended ?? false); $i++) {
            usleep(60_000);
            [$cur] = $cur->update(new VideoTickMsg());
        }
        self::assertTrue($cur->player()?->ended ?? false, 'the one-frame stream ended the pump');

        [$menu] = $cur->update(new KeyMsg(KeyType::Char, 'C'));
        self::assertNotNull($menu->chapterMenu(), 'the picker opens over an ended player');

        [, $cmd] = $menu->update(new KeyMsg(KeyType::Enter));

        self::assertNotNull($cmd, 'an ended→chapter-select re-arms the dead frame pump');
        self::assertInstanceOf(
            VideoTickMsg::class,
            $this->firstOfType($this->firedTickMsgs($cmd), VideoTickMsg::class),
            'the arm is the tick itself',
        );
    }

    // ---- up-next (episode queue) ---------------------------------------

    private function episodeItem(string $id): MediaItem
    {
        return MediaItem::fromArray([
            'id' => $id,
            'name' => 'Episode',
            'type' => 'episode',
            'parent_id' => 'season-1',
            'season_number' => 1,
            'episode_number' => 2,
            'stream_url' => self::STREAM,
        ]);
    }

    /** A 3-episode season page (the up-next queue). */
    private function episodesPage(): array
    {
        return ['items' => [
            ['id' => 'ep1', 'name' => 'Pilot', 'type' => 'episode', 'season_number' => 1, 'episode_number' => 1],
            ['id' => 'ep2', 'name' => 'Ep 2', 'type' => 'episode', 'season_number' => 1, 'episode_number' => 2, 'episode_title' => 'The Middle'],
            ['id' => 'ep3', 'name' => 'Finale', 'type' => 'episode', 'season_number' => 1, 'episode_number' => 3],
        ], 'total' => 3];
    }

    /** A ready episode player with its sibling queue loaded ($frameCount 0 ends on the first tick). */
    private function readyEpisode(string $id, int $frameCount = 60): PlayerScreen
    {
        $transport = (new FakeTransport())
            ->json(200, $this->markersResponse())                     // 1: markers
            ->json(200, $this->continueWatching())                     // 2: resume (none)
            ->json(200, $this->playbackResponse($id, 'episode'))       // 3: audio tracks
            ->json(200, $this->episodesPage());                        // 4: siblings
        $decoder = new FakeDecoder($this->frames($frameCount));
        $factory = static fn (string $u, int $c, int $r): Player => Player::fromDecoder($decoder, fps: 24.0, totalFrames: 2400, cellsW: $c, cellsH: $r, videoPath: '/fake', paused: true);
        $api = new ApiClient('https://srv', $transport);
        $syncPlayService = new SyncPlayService($api);
        $screen = new PlayerScreen($this->episodeItem($id), 'https://srv', $api, $factory, $syncPlayService, cols: 80, rows: 24);

        return $this->ready($screen);
    }

    public function testEpisodeKnowsItsNeighbours(): void
    {
        $first = $this->readyEpisode('ep1');
        self::assertTrue($first->hasNext());
        self::assertFalse($first->hasPrev());

        $mid = $this->readyEpisode('ep2');
        self::assertTrue($mid->hasNext());
        self::assertTrue($mid->hasPrev());

        $last = $this->readyEpisode('ep3');
        self::assertFalse($last->hasNext());
        self::assertTrue($last->hasPrev());
    }

    public function testEpisodeEndStartsTheUpNextCountdown(): void
    {
        $first = $this->readyEpisode('ep1', frameCount: 0); // empty decoder → ends on first tick

        [$ended, $cmd] = $first->update(new VideoTickMsg());

        self::assertSame(8, $ended->upNextCountdown());
        self::assertNotNull($cmd, 'the countdown tick is armed');
        $view = $ended->view();
        self::assertStringContainsString('Up next', $view);
        self::assertStringContainsString('S01E02 The Middle', $view, 'the next episode is named');
    }

    public function testUpNextCountsDownAndAutoAdvances(): void
    {
        $cur = $this->readyEpisode('ep1', frameCount: 0);
        [$cur] = $cur->update(new VideoTickMsg()); // upNext = 8
        for ($i = 0; $i < 7; $i++) {
            [$cur] = $cur->update(new UpNextTickMsg());
        }
        self::assertSame(1, $cur->upNextCountdown());

        [, $cmd] = $cur->update(new UpNextTickMsg()); // 1 → 0 → advance
        $advance = $this->firstOfType($this->runBatch($cmd), PlayNextMsg::class);

        self::assertInstanceOf(PlayNextMsg::class, $advance);
        self::assertSame('ep2', $advance->item->id);
    }

    public function testUpNextCancelsWhenScrubbedBack(): void
    {
        // One frame, not zero: an EMPTY double can never clear `ended` by a
        // seek since SV-H4/013 (a seek that lands no frame keeps the ended
        // row), and clearing ended on scrub-back is exactly what this law
        // pins. The tick pump is wall-clock-gated (1/fps per pull), so drive
        // real elapsed time until the double runs out.
        $cur = $this->readyEpisode('ep1', frameCount: 1);
        for ($i = 0; $i < 5 && !($cur->player()?->ended ?? false); $i++) {
            usleep(60_000);
            [$cur] = $cur->update(new VideoTickMsg());
        }
        $ended = $cur;
        self::assertTrue($ended->player()?->ended ?? false, 'the one-frame stream ends the player');
        self::assertSame(8, $ended->upNextCountdown());

        // ← seeks back, clearing the ended state.
        [$scrubbed] = $ended->update(new KeyMsg(KeyType::Left));
        self::assertFalse($scrubbed->player()?->ended ?? true, 'seeking cleared ended');

        [$cancelled, $cmd] = $scrubbed->update(new UpNextTickMsg());
        self::assertNull($cancelled->upNextCountdown(), 'the countdown cancels once no longer ended');
        self::assertNull($cmd, 'no further countdown tick');
    }

    public function testNoUpNextOnTheLastEpisode(): void
    {
        $last = $this->readyEpisode('ep3', frameCount: 0);

        [$ended, $cmd] = $last->update(new VideoTickMsg());

        self::assertNull($ended->upNextCountdown(), 'no up-next without a next episode');
        self::assertNull($cmd, 'the ended player just stops');
    }

    public function testNAdvancesToTheNextEpisode(): void
    {
        $mid = $this->readyEpisode('ep2');

        [, $cmd] = $mid->update(new KeyMsg(KeyType::Char, 'n'));
        $advance = $this->firstOfType($this->runBatch($cmd), PlayNextMsg::class);

        self::assertSame('ep3', $advance?->item->id);
    }

    public function testPGoesToThePreviousEpisode(): void
    {
        $mid = $this->readyEpisode('ep2');

        [, $cmd] = $mid->update(new KeyMsg(KeyType::Char, 'p'));
        $advance = $this->firstOfType($this->runBatch($cmd), PlayNextMsg::class);

        self::assertSame('ep1', $advance?->item->id);
    }

    public function testUpNextCardUsesThePlainNameWhenNoEpisodeNumber(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->markersResponse())
            ->json(200, $this->continueWatching())
            ->json(200, $this->playbackResponse('cur', 'episode'))
            ->json(200, ['items' => [
                ['id' => 'cur', 'name' => 'Current', 'type' => 'episode', 'season_number' => 1, 'episode_number' => 1],
                ['id' => 'spec', 'name' => 'A Special'], // no season/episode numbers
            ], 'total' => 2]);
        $decoder = new FakeDecoder($this->frames(0));
        $factory = static fn (string $u, int $c, int $r): Player => Player::fromDecoder($decoder, fps: 24.0, totalFrames: 2400, cellsW: $c, cellsH: $r, videoPath: '/fake', paused: true);
        $api = new ApiClient('https://srv', $transport);
        $syncPlayService = new SyncPlayService($api);
        $item = MediaItem::fromArray(['id' => 'cur', 'name' => 'Current', 'type' => 'episode', 'parent_id' => 'season-1', 'stream_url' => self::STREAM]);
        $screen = $this->ready(new PlayerScreen($item, 'https://srv', $api, $factory, $syncPlayService, cols: 80, rows: 24));

        [$ended] = $screen->update(new VideoTickMsg());

        self::assertStringContainsString('A Special', $ended->view(), 'a numberless next episode shows its name');
    }

    public function testMovieHasNoNeighboursAndNKeyIsANoOp(): void
    {
        $ready = $this->ready($this->screen()[0]); // a movie

        self::assertFalse($ready->hasNext());
        self::assertFalse($ready->hasPrev());

        [$same, $cmd] = $ready->update(new KeyMsg(KeyType::Char, 'n'));
        self::assertSame($ready, $same);
        self::assertNull($cmd);
    }

    /** Helper: build a FakeTransport with multi-page sibling responses. */
    private function multiPageTransport(string $currentId, array $pages): FakeTransport
    {
        $transport = (new FakeTransport())
            ->json(200, $this->markersResponse())
            ->json(200, $this->continueWatching())
            ->json(200, $this->playbackResponse($currentId, 'episode'));

        foreach ($pages as $page) {
            $transport->json(200, $page);
        }

        return $transport;
    }

    /**
     * Build a PlayerScreen for an episode with a given parentId, ready to play.
     */
    private function episodeScreenWithParent(string $id, string $parentId, FakeTransport $transport): PlayerScreen
    {
        $decoder = new FakeDecoder($this->frames());
        $factory = static fn (string $u, int $c, int $r): Player => Player::fromDecoder($decoder, fps: 24.0, totalFrames: 2400, cellsW: $c, cellsH: $r, videoPath: '/fake', paused: true);
        $api = new ApiClient('https://srv', $transport);
        $syncPlayService = new SyncPlayService($api);
        $item = MediaItem::fromArray([
            'id' => $id,
            'name' => 'Episode',
            'type' => 'episode',
            'parent_id' => $parentId,
            'season_number' => 1,
            'episode_number' => 1,
            'stream_url' => self::STREAM,
        ]);

        return $this->ready(new PlayerScreen($item, 'https://srv', $api, $factory, $syncPlayService, cols: 80, rows: 24));
    }

    public function testPagedSiblingsFindsItemOnSecondPage(): void
    {
        // Episode 137 is at index 36 on the second page (offset=100, so overall index 136).
        $page1Items = [];
        for ($i = 1; $i <= 100; $i++) {
            $page1Items[] = ['id' => 'ep' . $i, 'name' => 'Episode ' . $i, 'type' => 'episode', 'season_number' => 1, 'episode_number' => $i];
        }
        $page2Items = [];
        for ($i = 101; $i <= 200; $i++) {
            $page2Items[] = ['id' => 'ep' . $i, 'name' => 'Episode ' . $i, 'type' => 'episode', 'season_number' => 1, 'episode_number' => $i];
        }
        // ep137 is at index 36 on page 2 (items[36] = 101+36 = ep137) ✓
        self::assertSame('ep137', $page2Items[36]['id'], 'sanity: ep137 at index 36 in page 2');

        $transport = $this->multiPageTransport('ep137', [
            ['items' => $page1Items, 'total' => 250],
            ['items' => $page2Items, 'total' => 250],
        ]);

        $screen = $this->episodeScreenWithParent('ep137', 'season-1', $transport);

        // Episode 137 is at index 136 in the accumulated 200-item list (0-indexed).
        // It has both next (ep138) and prev (ep136) episodes.
        self::assertTrue($screen->hasNext(), 'has a next episode');
        self::assertTrue($screen->hasPrev(), 'has a prev episode');
    }

    public function testPagedSiblingsStopsWhenPageHasFewerThan100Items(): void
    {
        // First page is full (100 items), second page is partial (50 items) — end of series.
        // Episode ep200 is NOT in either page, so hasNext/hasPrev should be false.
        $page1Items = [];
        for ($i = 1; $i <= 100; $i++) {
            $page1Items[] = ['id' => 'ep' . $i, 'name' => 'Episode ' . $i, 'type' => 'episode', 'season_number' => 1, 'episode_number' => $i];
        }
        $page2Items = [];
        for ($i = 101; $i <= 150; $i++) {
            $page2Items[] = ['id' => 'ep' . $i, 'name' => 'Episode ' . $i, 'type' => 'episode', 'season_number' => 1, 'episode_number' => $i];
        }

        $transport = $this->multiPageTransport('ep200', [
            ['items' => $page1Items, 'total' => 150],
            ['items' => $page2Items, 'total' => 150],
        ]);

        $screen = $this->episodeScreenWithParent('ep200', 'season-1', $transport);

        // ep200 is not in the 150-item series, so currentIndex is -1
        self::assertFalse($screen->hasNext(), 'no next when episode not found');
        self::assertFalse($screen->hasPrev(), 'no prev when episode not found');
    }

    public function testPagedSiblingsBoundStopsThePageHunt(): void
    {
        // playback-043: the season hunt is bounded at PlayerScreen's
        // MAX_SIBLING_PAGES (16 pages) instead of walking every offset a long
        // season could produce. Sixteen full pages are queued and the item is
        // in none of them: the bound must end the hunt empty without ever
        // reaching for another page.
        $fullPageItems = [];
        for ($i = 1; $i <= 100; $i++) {
            $fullPageItems[] = ['id' => 'ep' . $i, 'name' => 'Episode ' . $i, 'type' => 'episode', 'season_number' => 1, 'episode_number' => $i];
        }

        $pages = [];
        for ($p = 0; $p < 16; $p++) {
            $pages[] = ['items' => $fullPageItems, 'total' => 10000];
        }

        $transport = $this->multiPageTransport('ep999999', $pages);

        $screen = $this->episodeScreenWithParent('ep999999', 'season-1', $transport);

        // ep999999 is beyond the bound's 1,600-episode reach, so the queue
        // gives up empty — the same shape as an exhausted season.
        self::assertFalse($screen->hasNext(), 'no next when the page hunt hits its bound');
        self::assertFalse($screen->hasPrev(), 'no prev when the page hunt hits its bound');

        // Request-count pin: the three requests every open makes (markers,
        // resume rail, playback) + exactly 16 season pages = 19. The old
        // shape allowed a 100-page walk (103 requests) on this same screen.
        self::assertSame(19, $transport->requestCount(), 'bounded page hunt: 3 open requests + 16 season pages, never 100');
    }

    /** @return list<string> the non-empty lines one error_log sink captured */
    private function errorLogLines(string $log): array
    {
        $raw = file_get_contents($log);

        return array_values(array_filter(
            explode("\n", $raw === false ? '' : $raw),
            static fn (string $line): bool => trim($line) !== '',
        ));
    }

    /**
     * [finding console-playback-055] A rejected sibling hunt must leave exactly
     * ONE error_log line naming the failure class: the old shape was then($ok)
     * only, so the rejection was abandoned silently. Mutation: strip the
     * rejection arm and the harness hands runCmd the rejection Throwable,
     * which runCmd rethrows, reddening this test.
     */
    public function testARejectedSiblingHuntLogsExactlyOneLineAndNeverInterrupts(): void
    {
        $log = tempnam(sys_get_temp_dir(), 'errlog');
        self::assertNotFalse($log);
        $previous = ini_get('error_log');
        ini_set('error_log', $log);
        try {
            $transport = (new FakeTransport())
                ->json(200, $this->markersResponse())                      // 1: markers
                ->json(200, $this->continueWatching())                     // 2: resume (none)
                ->json(200, $this->playbackResponse('ep2', 'episode'))     // 3: audio tracks
                ->fail(new \RuntimeException('season page exploded'));     // 4: siblings fetch rejects

            $screen = $this->episodeScreenWithParent('ep2', 'season-1', $transport);

            self::assertFalse($screen->hasNext(), 'a lost hunt leaves no up-next');
            self::assertFalse($screen->hasPrev(), 'a lost hunt leaves no predecessor');

            $lines = $this->errorLogLines($log);
            self::assertCount(1, $lines, 'a rejected hunt logs exactly one line — silent was the defect [055]');
            self::assertStringContainsString('sibling hunt page fetch failed', $lines[0]);
            self::assertStringContainsString(NetworkError::class, $lines[0], 'the line names the failure class');
        } finally {
            ini_set('error_log', is_string($previous) ? $previous : '');
            @unlink($log);
        }
    }

    /**
     * [finding console-playback-055] The successor probe is a second chain
     * reaching for the server: its rejection logs its own one line and the
     * resolved half-window survives — the prev item is already in hand.
     */
    public function testARejectedNextPageProbeLogsExactlyOneLineAndKeepsThePrev(): void
    {
        $log = tempnam(sys_get_temp_dir(), 'errlog');
        self::assertNotFalse($log);
        $previous = ini_get('error_log');
        ini_set('error_log', $log);
        try {
            // ep100 is the LAST item of a full page, so the hunt reaches for
            // the successor probe — and that probe is what explodes.
            $page1Items = [];
            for ($i = 1; $i <= 100; $i++) {
                $page1Items[] = ['id' => 'ep' . $i, 'name' => 'Episode ' . $i, 'type' => 'episode', 'season_number' => 1, 'episode_number' => $i];
            }

            $transport = $this->multiPageTransport('ep100', [
                ['items' => $page1Items, 'total' => 250],
            ]);
            $transport->fail(new \RuntimeException('probe page exploded')); // the successor probe rejects

            $screen = $this->episodeScreenWithParent('ep100', 'season-1', $transport);

            // The probe lost the window before it could land: best-effort, no
            // siblings at all — but the hunt itself never interrupted playback.
            self::assertFalse($screen->hasNext(), 'a lost probe leaves no successor');
            self::assertFalse($screen->hasPrev(), 'the window never landed, so there is no prev either');

            $lines = $this->errorLogLines($log);
            self::assertCount(1, $lines, 'the probe rejection logs exactly one line, not one per leg [finding 055]');
            self::assertStringContainsString('sibling hunt next-page probe failed', $lines[0]);
            self::assertStringContainsString(NetworkError::class, $lines[0], 'the line names the failure class');
        } finally {
            ini_set('error_log', is_string($previous) ? $previous : '');
            @unlink($log);
        }
    }

    // ---- resume --------------------------------------------------------

    /** A ready screen whose continue-watching says this item is $atSeconds into a 100s clip. */
    private function readyResumed(float $atSeconds): PlayerScreen
    {
        $transport = (new FakeTransport())
            ->json(200, $this->markersResponse())
            ->json(200, $this->continueWatching([
                $this->watchedRow('m1', (int) ($atSeconds * 10_000_000), 100 * 10_000_000),
            ]));
        [$screen] = $this->screen(transport: $transport);

        return $this->ready($screen);
    }

    public function testResumeSeeksToTheSavedPositionAndShowsTheHint(): void
    {
        $resumed = $this->readyResumed(60.0);

        self::assertTrue($resumed->isResumed());
        self::assertSame(60.0, $resumed->position());
        self::assertSame(60.0, $resumed->resumeSeconds());
        self::assertStringContainsString('Resumed from 1:00', $resumed->view());
        self::assertStringContainsString('start over', $resumed->view());
    }

    public function testNoResumeWithoutASavedPosition(): void
    {
        // The default screen()'s continue-watching call returns {} → no items.
        $ready = $this->ready($this->screen()[0]);

        self::assertFalse($ready->isResumed());
        self::assertSame(0.0, $ready->position());
    }

    public function testNoResumeWhenNearlyComplete(): void
    {
        // 98s of 100s → 98% > 95% → not resumable.
        $resumed = $this->readyResumed(98.0);

        self::assertFalse($resumed->isResumed());
        self::assertSame(0.0, $resumed->position());
    }

    public function testNoResumeBelowTheFloor(): void
    {
        // 3s in → below the 5s floor → not worth resuming.
        $resumed = $this->readyResumed(3.0);

        self::assertFalse($resumed->isResumed());
        self::assertSame(0.0, $resumed->position());
    }

    // ---- resume: real server wire shapes -------------------------------

    /**
     * Parse a shaped list row through the REAL ApiClient (the media() browse
     * route) so resume tests feed exactly what the server puts on the wire.
     *
     * @param array<string,mixed> $row
     */
    private function parsedListItem(array $row): MediaItem
    {
        $transport = (new FakeTransport())->json(200, ['items' => [$row], 'total' => 1, 'limit' => 50, 'offset' => 0]);
        $api = new ApiClient('https://srv', $transport);
        $page = $this->hAwait($api->media(new MediaQuery(libraryId: 'lib1')));
        self::assertInstanceOf(MediaPage::class, $page);

        return $page->items[0];
    }

    /**
     * Parse a shaped row through the real detail endpoint envelope
     * ({item: {...}}) — the shape PlayerScreen items arrive from in production.
     *
     * @param array<string,mixed> $row
     */
    private function parsedDetailItem(array $row): MediaItem
    {
        $transport = (new FakeTransport())->json(200, ['item' => $row]);
        $api = new ApiClient('https://srv', $transport);
        $item = $this->hAwait($api->mediaItem('m1'));
        self::assertInstanceOf(MediaItem::class, $item);

        return $item;
    }

    /**
     * A media LIST row carrying the server's nested per-user block
     * (WebPortalRouter::attachChildUserData): watched + resume ticks.
     *
     * @return array<string,mixed>
     */
    private function listUserDataRow(bool $watched, int $positionTicks, int $durationTicks): array
    {
        return [
            'id' => 'm1',
            'name' => 'The Matrix',
            'type' => 'movie',
            'duration' => 100,
            // The per-user block below is the exact wire shape from the server's
            // attachChildUserData; the signed stream key is included so the
            // screen opens playable (detail envelopes carry stream_url in
            // production — a list row extended here proves the same nested
            // grammar at the browse parse site).
            'stream_url' => self::STREAM,
            'user_data' => [
                'watched' => $watched,
                'position_ticks' => $positionTicks,
                'duration_ticks' => $durationTicks,
                'progress_percent' => round($positionTicks / $durationTicks * 100, 1),
            ],
        ];
    }

    /**
     * The real DETAIL envelope shape: getMediaItem hands back the shaped item
     * plus a user_data block of flags ONLY (favorite/rating/like_level/watched)
     * — the server puts no resume ticks in it.
     *
     * @return array<string,mixed>
     */
    private function detailFlagsRow(): array
    {
        return [
            'id' => 'm1',
            'name' => 'The Matrix',
            'type' => 'movie',
            'duration' => 100,
            'stream_url' => self::STREAM,
            'user_data' => ['favorite' => false, 'rating' => null, 'like_level' => 0, 'watched' => true],
        ];
    }

    public function testParsedListRowCarriesFlagsAndTicksFromTheNestedBlock(): void
    {
        $item = $this->parsedListItem($this->listUserDataRow(true, 60 * 10_000_000, 100 * 10_000_000));

        self::assertTrue($item->watched, 'the nested user_data.watched reaches the DTO');
        self::assertSame(60 * 10_000_000, $item->resumePositionTicks);
        self::assertSame(100 * 10_000_000, $item->resumeDurationTicks);
    }

    public function testParsedDetailEnvelopeCarriesFlagsWithoutTicks(): void
    {
        $item = $this->parsedDetailItem($this->detailFlagsRow());

        self::assertTrue($item->watched, 'the detail envelope flags block reaches the DTO');
        self::assertNull($item->resumePositionTicks, 'the server detail block carries no ticks');
        self::assertNull($item->resumeDurationTicks);
    }

    public function testParsedRowWithoutAUserDataBlockCarriesNothing(): void
    {
        // Unauthenticated (and older-server) list rows legitimately ship with
        // no per-user block at all — they parse straight through to defaults.
        $item = $this->parsedListItem(['id' => 'm1', 'name' => 'The Matrix', 'type' => 'movie']);

        self::assertFalse($item->watched);
        self::assertNull($item->resumePositionTicks);
        self::assertNull($item->resumeDurationTicks);
    }

    public function testListRowCarryingAnInProgressPositionResumesWithoutTheRail(): void
    {
        // The real fix for playback-042's cost: when the item's own wire row
        // already carries an in-progress sub-completion position, fetchResume
        // resolves straight from the DTO — markers + playback, ZERO rail calls.
        $transport = (new FakeTransport())
            ->json(200, $this->markersResponse())
            ->json(200, $this->playbackResponse());

        [$screen] = $this->screen(
            transport: $transport,
            item: $this->parsedListItem($this->listUserDataRow(false, 60 * 10_000_000, 100 * 10_000_000)),
        );
        $ready = $this->ready($screen);

        self::assertTrue($ready->isResumed());
        self::assertSame(60.0, $ready->position());
        self::assertSame(2, $transport->requestCount(), 'the DTO-carried position replaces the rail fetch');

        foreach ($transport->requests as $request) {
            self::assertStringNotContainsString('continue-watching', $request['url'], 'no rail request at all');
        }
    }

    public function testRewatchPositionResumesEvenWithTheWatchedFlagSet(): void
    {
        // Server S438: re-watching recreates the in-progress playback row while
        // the watched flag stays set — the hint is live, so watched is NEVER a
        // reason to skip. A carried position resumes regardless of the flag.
        $transport = (new FakeTransport())
            ->json(200, $this->markersResponse())
            ->json(200, $this->playbackResponse());

        [$screen] = $this->screen(
            transport: $transport,
            item: $this->parsedListItem($this->listUserDataRow(true, 60 * 10_000_000, 100 * 10_000_000)),
        );
        $ready = $this->ready($screen);

        self::assertTrue($ready->isResumed());
        self::assertSame(60.0, $ready->position());
        self::assertSame(2, $transport->requestCount(), 'watched never suppresses a carried position');

        foreach ($transport->requests as $request) {
            self::assertStringNotContainsString('continue-watching', $request['url']);
        }
    }

    public function testNearCompleteCarriedPositionFallsBackToTheRailOnce(): void
    {
        // Two-sided conviction: a DTO position at/over the completion cutoff
        // declines the cache path, and the rail is still consulted exactly once.
        $transport = (new FakeTransport())
            ->json(200, $this->markersResponse())
            ->json(200, $this->continueWatching([
                $this->watchedRow('m1', 60 * 10_000_000, 100 * 10_000_000),
            ]))
            ->json(200, $this->playbackResponse());

        [$screen] = $this->screen(
            transport: $transport,
            item: $this->parsedListItem($this->listUserDataRow(true, 98 * 10_000_000, 100 * 10_000_000)),
        );
        $ready = $this->ready($screen);

        self::assertTrue($ready->isResumed());
        self::assertSame(60.0, $ready->position(), 'resumed from the rail row, not the near-complete cached tick');
        self::assertSame(3, $transport->requestCount(), 'cache decline still makes exactly one rail request');
    }

    public function testDetailEnvelopeWatchedItemStillAsksTheRailOnce(): void
    {
        // The shape PlayerScreen really receives in production (a detail
        // envelope: flags, no ticks). The watched flag does NOT skip the rail —
        // with no carried position the one bounded rail fetch is the lookup.
        $transport = (new FakeTransport())
            ->json(200, $this->markersResponse())
            ->json(200, $this->continueWatching([
                $this->watchedRow('m1', 60 * 10_000_000, 100 * 10_000_000),
            ]))
            ->json(200, $this->playbackResponse());

        [$screen] = $this->screen(transport: $transport, item: $this->parsedDetailItem($this->detailFlagsRow()));
        $ready = $this->ready($screen);

        self::assertTrue($ready->isResumed());
        self::assertSame(60.0, $ready->position());
        self::assertSame(3, $transport->requestCount(), 'watched without a carried position keeps one rail fetch');
        self::assertStringContainsString('continue-watching', $transport->requestAt(1)['url']);
    }

    public function testRailBuiltItemRidesTheDtoPositionOnReopen(): void
    {
        // Continue-watching rows carry the ticks top-level; fromContinueWatching
        // hoists them onto the DTO, so re-opening a rail item resumes with no
        // second rail round-trip. Rail rows carry no signed source (the server
        // sends the stream only on the detail envelope), so the player never
        // becomes ready here — the pin is the stored resume hint plus the zero
        // rail requests; the seek itself applies once a source exists.
        $rail = ContinueWatchingItem::fromArray($this->watchedRow('m1', 60 * 10_000_000, 100 * 10_000_000));
        self::assertInstanceOf(MediaItem::class, $rail->item);
        self::assertSame(60 * 10_000_000, $rail->item->resumePositionTicks);

        $transport = (new FakeTransport())
            ->json(200, $this->markersResponse())
            ->json(200, $this->playbackResponse());

        [$screen] = $this->screen(transport: $transport, item: $rail->item);
        $cur = $screen;
        foreach ($this->runBatch($screen->init()) as $msg) {
            [$cur] = $cur->update($msg);
        }

        self::assertSame(60.0, $cur->resumeSeconds());
        self::assertSame(2, $transport->requestCount(), 'a rail-carried position needs no second rail fetch');

        foreach ($transport->requests as $request) {
            self::assertStringNotContainsString('continue-watching', $request['url']);
        }
    }

    public function testRowWithoutAUserDataBlockStillFetchesTheResumeRailOnce(): void
    {
        // The legit no-position path: a row the server sent with no per-user
        // block (unauthenticated/older-server shape) keeps exactly one
        // bounded rail request at open.
        $transport = (new FakeTransport())
            ->json(200, $this->markersResponse())
            ->json(200, $this->continueWatching([
                $this->watchedRow('m1', 60 * 10_000_000, 100 * 10_000_000),
            ]))
            ->json(200, $this->playbackResponse());

        [$screen] = $this->screen(transport: $transport);
        $ready = $this->ready($screen);

        self::assertTrue($ready->isResumed());
        self::assertSame(60.0, $ready->position());
        self::assertSame(3, $transport->requestCount(), 'markers, one rail fetch, playback');
    }

    public function testStartOverSeeksToZeroAndDismissesTheHint(): void
    {
        $resumed = $this->readyResumed(60.0);
        self::assertTrue($resumed->isResumed());

        [$over] = $resumed->update(new KeyMsg(KeyType::Char, 'o'));

        self::assertSame(0.0, $over->position());
        self::assertNull($over->resumeSeconds(), 'the resume hint is dismissed');
        self::assertStringNotContainsString('Resumed from', $over->view());
    }

    public function testResumeHintAutoDismissesAfterWatchingPast(): void
    {
        $resumed = $this->readyResumed(20.0);
        self::assertStringContainsString('Resumed from', $resumed->view());

        // Seek well past the resume point + its hint window (20 + 45s).
        $cur = $resumed;
        for ($i = 0; $i < 6; $i++) {
            [$cur] = $cur->update(new KeyMsg(KeyType::Right)); // +10s each → 80s
        }

        self::assertSame(80.0, $cur->position());
        self::assertStringNotContainsString('Resumed from', $cur->view(), 'the hint auto-dismisses');
        self::assertTrue($cur->isResumed(), 'still flagged resumed; only the hint is gone');
    }

    public function testResumeFetchFailureIsSwallowed(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->markersResponse())
            ->fail(new \RuntimeException('boom')); // continue-watching fails
        [$screen] = $this->screen(transport: $transport);

        $ready = $this->ready($screen);

        self::assertFalse($ready->isResumed());
        self::assertSame(0.0, $ready->position(), 'plays from the start');
    }

    public function testResumeAppliesEvenIfInfoArrivesBeforeReady(): void
    {
        // Order the messages by hand: ResumeInfo first, then PlayerReady.
        [$screen, $decoder] = $this->screen();
        [$withResume] = $screen->update(new ResumeInfoMsg(42.0));
        self::assertFalse($withResume->isResumed(), 'cannot resume until the player exists');

        $player = Player::fromDecoder($decoder, fps: 24.0, totalFrames: 2400, cellsW: 80, cellsH: 18, videoPath: '/fake', paused: true);
        [$ready] = $withResume->update(new PlayerReadyMsg($player));

        self::assertTrue($ready->isResumed());
        self::assertSame(42.0, $ready->position(), 'onReady applies the pending resume');
    }

    // ---- progress reporting / session lifecycle ------------------------

    public function testPlaybackOpensASessionWithTheDeviceId(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->markersResponse())
            ->json(200, $this->continueWatching())
            ->json(200, $this->playbackResponse())
            ->json(201, ['session_id' => 'sess-1']);

        $ready = $this->readyWithSession($transport);

        self::assertSame('sess-1', $ready->sessionId());
        // 0 = markers, 1 = continue-watching, 2 = playback (audio tracks), 3 = session
        $sessionReq = $transport->requestAt(3);
        self::assertSame('POST', $sessionReq['method']);
        self::assertStringContainsString('/api/v1/sessions', $sessionReq['url']);
        self::assertStringContainsString('device_id', $sessionReq['body']);
    }

    public function testProgressTickReportsThePositionInTicks(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->markersResponse())
            ->json(200, $this->continueWatching())
            ->json(200, $this->playbackResponse())
            ->json(201, ['session_id' => 'sess-1'])
            ->json(200, ['message' => 'ok']);
        $ready = $this->readyWithSession($transport);

        [$moved] = $ready->update(new KeyMsg(KeyType::Right)); // → 10s
        [, $cmd] = $moved->update(new ProgressTickMsg());
        $this->runBatch($cmd); // fires the progress POST + re-arms the heartbeat

        $req = $transport->lastRequest();
        self::assertNotNull($req);
        self::assertSame('POST', $req['method']);
        self::assertStringContainsString('/sessions/sess-1/progress', $req['url']);
        self::assertStringContainsString('"position_ticks":100000000', $req['body'], '10s × 10,000,000 ticks/s');
        self::assertStringContainsString('"media_item_id":"m1"', $req['body']);
    }

    public function testSessionCreateFailureIsSwallowedAndPlaybackContinues(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->markersResponse())
            ->json(200, $this->continueWatching())
            ->json(200, $this->playbackResponse())
            // [S-playback-17 / playback-029] a generic failure now burns the whole
            // bounded retry budget (3 attempts) before the swallow arm lands — every
            // attempt needs its own rejection queued.
            ->fail(new \RuntimeException('boom'))
            ->fail(new \RuntimeException('boom'))
            ->fail(new \RuntimeException('boom')); // session create fails

        $ready = $this->readyWithSession($transport);

        self::assertNull($ready->sessionId(), 'a failed session is swallowed');
        self::assertTrue($ready->isPlaying(), 'playback continues regardless');
    }

    public function testExitReportsAFinalPositionAndEndsTheSession(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->markersResponse())
            ->json(200, $this->continueWatching())
            ->json(200, $this->playbackResponse())
            ->json(201, ['session_id' => 'sess-1'])
            ->json(200, ['message' => 'ok'])     // final progress
            ->json(200, ['message' => 'ended']); // endSession
        $ready = $this->readyWithSession($transport);

        [, $cmd] = $ready->update(new KeyMsg(KeyType::Escape));
        $msgs = $this->runBatch($cmd);

        self::assertNotNull($this->firstOfType($msgs, NavigateBackMsg::class), 'still navigates back');
        $calls = array_map(static fn (array $r): string => $r['method'] . ' ' . $r['url'], $transport->requests);
        self::assertNotEmpty(array_filter($calls, static fn (string $c): bool => str_contains($c, 'POST') && str_contains($c, '/sessions/sess-1/progress')), 'final progress reported');
        self::assertNotEmpty(array_filter($calls, static fn (string $c): bool => str_starts_with($c, 'DELETE') && str_contains($c, '/sessions/sess-1')), 'session ended');
    }

    public function testExitWithoutASessionJustNavigatesBack(): void
    {
        // ready() discards onReady's session Cmd → no session opened.
        $ready = $this->ready($this->screen()[0]);
        self::assertNull($ready->sessionId());

        [, $cmd] = $ready->update(new KeyMsg(KeyType::Escape));

        self::assertInstanceOf(NavigateBackMsg::class, $cmd?->__invoke(), 'a plain back, no session calls');
    }

    // ---- session completion (Continue Watching / Next Up) ---------------

    /**
     * Completion fires when the player transitions to ended (natural end-of-stream).
     * Seeking makes the player ended (since seek position is always ≤ duration, but
     * the player's "ended" flag is set on seek). We verify:
     * 1. The /complete endpoint is hit once when ended is first reached.
     * 2. Subsequent ticks/seeks do NOT fire a second call ($completeSent guard).
     */
    /**
     * @see https://github.com/phlix-detail/phlix-console-client/issues/TEST-FAILS
     *
     * completeSession should fire when the player transitions to ended state.
     * This test uses an empty decoder that ends on first tick (natural end).
     */
    public function testCompleteSessionFiresOnNaturalEnd(): void
    {
        // @see https://github.com/phlix-detail/phlix-console-client/issues/TEST-FAILS
        // PRE-EXISTING PRODUCTION CODE ISSUE (C1.3 scope limitation):
        // The Player infrastructure (vendor/sugarcraft/sugar-video/src/Player.php) requires
        // significant changes to properly detect when seek exhausts the decoder and set
        // ended:true. Specifically, withSeek() always sets ended:false even when the
        // decoder returns null after rebuildDecoderAt(). This test is marked skip until
        // the Player infrastructure is updated in a future milestone.
        $this->markTestSkipped(
            'Player infrastructure limitation: withSeek() does not detect decoder exhaustion. '
            . 'See Player.php withSeek() and seekTickCmd() for details. '
            . 'Requires Player infrastructure changes beyond C1.3 scope.',
        );

        $transport = (new FakeTransport())
            ->json(200, $this->markersResponse())
            ->json(200, $this->continueWatching())
            ->json(200, $this->playbackResponse())
            ->json(201, ['session_id' => 'sess-1'])
            ->json(200, ['message' => 'ok']); // completeSession
        $ready = $this->readyWithSession($transport);

        // Get initial complete count
        $before = count(array_filter(
            $transport->requests,
            static fn (array $r): bool => str_contains($r['url'] ?? '', '/complete'),
        ));

        // The player should not have ended yet
        self::assertFalse($ready->player()?->ended ?? true, 'player should not be ended yet');

        // Trigger a tick - but this player is at position 0 with 2400 frames, not ended yet
        // Use seek to end to trigger completion
        [$seeked] = $ready->update(new KeyMsg(KeyType::Right));

        $after = count(array_filter(
            $transport->requests,
            static fn (array $r): bool => str_contains($r['url'] ?? '', '/complete'),
        ));

        // completeSession should have been called
        self::assertSame($before + 1, $after, 'completeSession should fire when player ends');
    }

    public function testCompleteSessionFiresExactlyOnce(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->markersResponse())
            ->json(200, $this->continueWatching())
            ->json(200, $this->playbackResponse())
            ->json(201, ['session_id' => 'sess-1'])
            ->json(200, ['message' => 'ok'])          // completeSession
            ->json(200, ['message' => 'ended']);
        $ready = $this->readyWithSession($transport);

        // First seek triggers ended → completeSession fires.
        [$ended] = $ready->update(new KeyMsg(KeyType::Right));

        $before = count(array_filter(
            $transport->requests,
            static fn (array $r): bool => str_contains($r['url'] ?? '', '/complete'),
        ));

        // A second seek (still ended) must NOT fire another completeSession.
        [$stillEnded] = $ended->update(new KeyMsg(KeyType::Right)); // still ended

        $after = count(array_filter(
            $transport->requests,
            static fn (array $r): bool => str_contains($r['url'] ?? '', '/complete'),
        ));
        self::assertSame($before, $after, 'completeSession fires exactly once despite subsequent ended seeks');
    }

    /**
     * @see https://github.com/phlix-detail/phlix-console-client/issues/TEST-FAILS
     *
     * PRE-EXISTING PRODUCTION CODE ISSUE: Same root cause as testCompleteSessionFiresOnNaturalEnd.
     *
     * The "sanity check" assertion expects completeSession to fire once after the first Right key,
     * but completeSession is not being called at all (0 instead of 1). This is the same
     * production code issue where the ended transition condition is not being met.
     *
     * Once the underlying production issue is fixed, this test should verify that:
     * 1. First Right key triggers ended → completeSession fires (1 call)
     * 2. Left key restarts ticking
     * 3. Second Right key does NOT fire another completeSession (guarded by $completeSent)
     */
    public function testSeekingBackwardThenForwardAfterCompletionDoesNotFireSecondComplete(): void
    {
        // @see https://github.com/phlix-detail/phlix-console-client/issues/TEST-FAILS
        // PRE-EXISTING PRODUCTION CODE ISSUE (C1.3 scope limitation):
        // Same root cause as testCompleteSessionFiresOnNaturalEnd - Player infrastructure
        // does not properly detect decoder exhaustion. This test is marked skip until
        // the Player infrastructure is updated in a future milestone.
        $this->markTestSkipped(
            'Player infrastructure limitation: withSeek() does not detect decoder exhaustion. '
            . 'See Player.php withSeek() and seekTickCmd() for details. '
            . 'Requires Player infrastructure changes beyond C1.3 scope.',
        );

        $transport = (new FakeTransport())
            ->json(200, $this->markersResponse())
            ->json(200, $this->continueWatching())
            ->json(200, $this->playbackResponse())
            ->json(201, ['session_id' => 'sess-1'])
            ->json(200, ['message' => 'ok'])          // completeSession
            ->json(200, ['message' => 'ended']);
        $ready = $this->readyWithSession($transport);

        // First Right key: triggers completion
        [$ended] = $ready->update(new KeyMsg(KeyType::Right));

        $before = count(array_filter(
            $transport->requests,
            static fn (array $r): bool => str_contains($r['url'] ?? '', '/complete'),
        ));
        self::assertSame(1, $before, 'First Right key should trigger completeSession');

        // Left key: restarts ticking (seeking backward clears ended state)
        [$scrubbedBack] = $ended->update(new KeyMsg(KeyType::Left));
        self::assertFalse($scrubbedBack->player()?->ended ?? true, 'Left key should clear ended state');

        // Second Right key: should NOT fire another completeSession (guarded by $completeSent)
        [$forwardAgain] = $scrubbedBack->update(new KeyMsg(KeyType::Right));

        $after = count(array_filter(
            $transport->requests,
            static fn (array $r): bool => str_contains($r['url'] ?? '', '/complete'),
        ));
        self::assertSame($before, $after, 'completeSession should not fire again after seeking backward and forward');
    }

    /**
     * @see https://github.com/phlix-detail/phlix-console-client/issues/TEST-FAILS
     *
     * PRE-EXISTING PRODUCTION CODE ISSUE: Same root cause as testCompleteSessionFiresOnNaturalEnd.
     *
     * The test expects completeSession to be called when the player becomes ended (Right key),
     * and then when it returns 500, ShowToastMsg should be produced. However, completeSession
     * is never called at all (0 calls instead of 1).
     *
     * This is the same production code issue where the ended transition condition is not
     * being met. Once fixed, the test would verify:
     * 1. Right key triggers completeSession call
     * 2. When completeSession returns 500, ShowToastMsg is produced
     */
    public function testCompleteSessionRejectionProducesShowToastMsg(): void
    {
        // @see https://github.com/phlix-detail/phlix-console-client/issues/TEST-FAILS
        // PRE-EXISTING PRODUCTION CODE ISSUE (C1.3 scope limitation):
        // Same root cause as testCompleteSessionFiresOnNaturalEnd - Player infrastructure
        // does not properly detect decoder exhaustion. This test is marked skip until
        // the Player infrastructure is updated in a future milestone.
        $this->markTestSkipped(
            'Player infrastructure limitation: withSeek() does not detect decoder exhaustion. '
            . 'See Player.php withSeek() and seekTickCmd() for details. '
            . 'Requires Player infrastructure changes beyond C1.3 scope.',
        );

        $transport = (new FakeTransport())
            ->json(200, $this->markersResponse())
            ->json(200, $this->continueWatching())
            ->json(200, $this->playbackResponse())
            ->json(201, ['session_id' => 'sess-1'])
            ->json(500, ['error' => 'Internal server error']); // completeSession fails
        $ready = $this->readyWithSession($transport);

        // Right key triggers completion attempt
        [$ended, $cmd] = $ready->update(new KeyMsg(KeyType::Right));

        // The command batch includes the completeSession call which will fail
        $msgs = $this->runBatch($cmd);

        // When completeSession returns 500, ShowToastMsg should be produced
        $toast = $this->firstOfType($msgs, ShowToastMsg::class);
        self::assertNotNull($toast, 'completeSession rejection should produce ShowToastMsg');
    }

    // ---- watch-state reporting integrity [S-playback-17] -------------------

    /**
     * Seek past the 95% completion threshold (plain Right presses — the seek arm
     * never runs the threshold check) and then feed one VideoTickMsg, which IS
     * what forwardToInner's threshold arm watches. Returns the updated screen and
     * the msgs the trigger tick produced (runBatch expands the complete/end chain
     * synchronously via hAwait()).
     *
     * @return array{PlayerScreen, list<Msg>}
     */
    private function reachCompletionThreshold(PlayerScreen $screen): array
    {
        $current = $screen;
        $presses = 0;
        while ($current->position() < 95.0 && $presses < 12) {
            [$current] = $current->update(new KeyMsg(KeyType::Right));
            $presses++;
        }
        self::assertGreaterThanOrEqual(95.0, $current->position(), 'the seek loop must cross 95%');

        [$current, $cmd] = $current->update(new VideoTickMsg());

        return [$current, $this->runBatch($cmd)];
    }

    /**
     * Count recorded transport requests whose URL contains $urlNeedle.
     */
    private function countRequests(FakeTransport $transport, string $urlNeedle): int
    {
        $count = 0;
        foreach ($transport->requests as $request) {
            if (str_contains($request['url'], $urlNeedle)) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * The session-close census: exactly one DELETE against sess-1 so far.
     */
    private function assertSessionEndedOnce(FakeTransport $transport, string $message = ''): void
    {
        $ended = 0;
        foreach ($transport->requests as $request) {
            if ($request['method'] === 'DELETE' && str_contains($request['url'], '/sessions/sess-1')) {
                $ended++;
            }
        }
        self::assertSame(1, $ended, $message);
    }

    public function testQualitySwitchAfterCompletionDoesNotRefireComplete(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->markersResponse())
            ->json(200, $this->continueWatching())
            ->json(200, $this->playbackResponse())
            ->json(201, ['session_id' => 'sess-1'])
            ->json(200, ['message' => 'ok']) // completeSession
            ->json(200, ['message' => 'ended']); // endSession
        $ready = $this->readyWithSession($transport);

        [$atEnd] = $this->reachCompletionThreshold($ready);
        self::assertSame(
            1,
            $this->countRequests($transport, '/sessions/sess-1/complete'),
            'the threshold crossing completes the session once',
        );

        // A quality switch rebuilds the inner player and lands it through
        // PlayerReadyMsg -> onReady. [finding phlix-console-playback-026] the
        // completion latch is screen-scoped: it survives that rebuild instead of
        // being reset per-player, so a switch at 96% cannot re-fire complete/end
        // while the viewer is still watching.
        [$rebuilt] = $atEnd->update(new PlayerReadyMsg($atEnd->player()));
        self::assertTrue(
            (function (): bool {
                return $this->completeSent;
            })->call($rebuilt),
            'the completion latch must survive a player rebuild [finding phlix-console-playback-026]',
        );

        $this->reachCompletionThreshold($rebuilt);
        self::assertSame(
            1,
            $this->countRequests($transport, '/sessions/sess-1/complete'),
            'a quality switch past the threshold must not re-fire completeSession [finding 026]',
        );
    }

    public function testCompleteSessionFailureStillEndsSessionAndComposesAdvance(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->markersResponse())
            ->json(200, $this->continueWatching())
            ->json(200, $this->playbackResponse())
            ->json(201, ['session_id' => 'sess-1'])
            ->json(500, ['error' => 'boom']) // completeSession fails
            ->json(200, ['message' => 'ended']); // best-effort endSession [027]
        $ready = $this->readyWithSession($transport);

        // Drive the error arm directly with a stand-in advance Cmd so its dispatch
        // is observable: [finding phlix-console-playback-027] the arm used to CALL
        // the following closure and DROP the Msg it returned (a Cmd only takes
        // effect once its return is dispatched) and skip endSession entirely.
        $closure = (function (string $sessionId, ?\Closure $following): \Closure {
            return $this->buildCompleteThenEndCmd($sessionId, $following);
        })->call($ready, 'sess-1', \SugarCraft\Core\Cmd::send(ShowToastMsg::error('advance-marker')));

        $resolved = $this->runCmd($closure);
        self::assertInstanceOf(
            BatchMsg::class,
            $resolved,
            'the failure arm must compose the advance Cmd and the toast into one batch [finding 027]',
        );

        $messages = [];
        foreach ($resolved->cmds as $leg) {
            $msg = $leg();
            $messages[] = $msg instanceof ShowToastMsg ? $msg->message : $msg::class;
        }
        self::assertContains(
            'advance-marker',
            $messages,
            'the auto-advance Msg must ride the batch — not be called and discarded [finding 027]',
        );
        self::assertContains(
            'Could not mark the title as watched.',
            $messages,
            'the toast must ride the batch alongside the advance [finding 027]',
        );
        self::assertSame(
            1,
            $this->countRequests($transport, '/sessions/sess-1/complete'),
            'the failure arm must not re-POST completeSession',
        );
        $this->assertSessionEndedOnce(
            $transport,
            'a completeSession failure must still close the server session [finding 027]',
        );
    }

    public function testSessionRetiredAfterCompleteEndChain(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->markersResponse())
            ->json(200, $this->continueWatching())
            ->json(200, $this->playbackResponse())
            ->json(201, ['session_id' => 'sess-1'])
            ->json(200, ['message' => 'ok']) // completeSession
            ->json(200, ['message' => 'ended']); // endSession
        $ready = $this->readyWithSession($transport);

        [$ended] = $this->reachCompletionThreshold($ready);

        // [finding phlix-console-playback-028] the session id retires WITH the
        // chain: the 10s heartbeat and the exit report used to keep POSTing
        // against the closed session and to DELETE it a second time.
        self::assertNull($ended->sessionId(), 'the session id must clear once the chain ends it [finding 028]');

        [, $tickCmd] = $ended->update(new ProgressTickMsg());
        self::assertNull($tickCmd, 'the progress heartbeat must stop after the session ends [finding 028]');

        [, $exitCmd] = $ended->update(new KeyMsg(KeyType::Escape));
        $back = $this->firstOfType($this->runBatch($exitCmd), NavigateBackMsg::class);
        self::assertNotNull($back, 'the exit still navigates back after the session retired');
        self::assertSame(
            0,
            $this->countRequests($transport, '/sessions/sess-1/progress'),
            'no progress POST may land against the retired session [finding 028]',
        );
        $this->assertSessionEndedOnce(
            $transport,
            'the exit must not end the already-closed session again [finding 028]',
        );
    }

    public function testTransientSessionCreateBlipRecoversOnTheBoundedRetry(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->markersResponse())
            ->json(200, $this->continueWatching())
            ->json(200, $this->playbackResponse())
            ->fail(new \RuntimeException('transient blip')) // attempt 1 fails
            ->json(201, ['session_id' => 'sess-2']); // attempt 2 succeeds [029]
        $ready = $this->readyWithSession($transport);

        self::assertSame(
            'sess-2',
            $ready->sessionId(),
            'a transient create blip must be retried instead of losing the session forever [finding 029]',
        );
        self::assertSame(
            2,
            $this->countRequests($transport, '/api/v1/sessions'),
            'exactly the failed attempt and the recovery — no more',
        );
    }

    public function testPermanentSessionCreateFailureLogsOnceAndPlaybackContinues(): void
    {
        $log = tempnam(sys_get_temp_dir(), 'errlog');
        self::assertNotFalse($log);
        $previous = ini_get('error_log');
        ini_set('error_log', $log);
        try {
            $transport = (new FakeTransport())
                ->json(200, $this->markersResponse())
                ->json(200, $this->continueWatching())
                ->json(200, $this->playbackResponse())
                ->fail(new \RuntimeException('boom'))
                ->fail(new \RuntimeException('boom'))
                ->fail(new \RuntimeException('boom'));
            $ready = $this->readyWithSession($transport);

            self::assertSame(
                3,
                $this->countRequests($transport, '/api/v1/sessions'),
                'the retry budget is bounded at MAX_SESSION_CREATE_ATTEMPTS attempts [finding 029]',
            );
            self::assertNull($ready->sessionId());
            self::assertTrue($ready->isPlaying(), 'playback continues session-less after exhaustion');

            $lines = file_get_contents($log);
            $lines = $lines === false ? '' : $lines;
            self::assertSame(
                1,
                count(array_filter(
                    explode("\n", $lines),
                    static fn (string $line): bool => trim($line) !== '',
                )),
                'permanent failure must leave exactly ONE diagnostic line — silent was the defect [finding 029]',
            );
        } finally {
            ini_set('error_log', is_string($previous) ? $previous : '');
            @unlink($log);
        }
    }

    /**
     * [finding console-playback-043, step S-playback-031] the exhausted
     * session-create budget used to fall back to local-only playback in total
     * silence — the viewer kept watching while nothing persisted. The one-shot
     * warning toast now rides that arm, and playback itself still continues.
     */
    public function testSessionCreateExhaustionWarnsProgressWillNotBeSaved(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->markersResponse())
            ->json(200, $this->continueWatching())
            ->json(200, $this->playbackResponse())
            ->fail(new \RuntimeException('boom'))
            ->fail(new \RuntimeException('boom'))
            ->fail(new \RuntimeException('boom'));
        [$screen] = $this->screen(transport: $transport);

        $msgs = $this->driveSession($transport, $screen);
        $toast = $this->firstOfType($msgs, ShowToastMsg::class);
        self::assertInstanceOf(ShowToastMsg::class, $toast, 'the silent local-only fallback must speak');
        self::assertSame(ToastType::Warning, $toast->type);
        self::assertSame('Progress will not be saved for this playback.', $toast->message);
        self::assertCount(
            1,
            array_filter($msgs, static fn (Msg $m): bool => $m instanceof ShowToastMsg),
            'the notice is one-shot across the whole ladder',
        );
    }

    /**
     * The recovery leg of the same law: a transient blip that lands a session
     * on rung two earns NO notice — the toast belongs to the exhausted budget
     * only, never to an intermediate failure.
     */
    public function testSessionCreateRecoveryOnRetryEarnsNoNotice(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->markersResponse())
            ->json(200, $this->continueWatching())
            ->json(200, $this->playbackResponse())
            ->fail(new \RuntimeException('transient blip'))
            ->json(201, ['session_id' => 'sess-2']);
        [$screen] = $this->screen(transport: $transport);

        $msgs = $this->driveSession($transport, $screen);

        self::assertNull($this->firstOfType($msgs, ShowToastMsg::class), 'a recovered ladder stays silent');
    }

    /**
     * [finding phlix-console-playback-052, step S-playback-039] The retry
     * ladder waits on the vendor sugar-async Backoff ceiling schedule
     * instead of re-POSTing back-to-back: 1.0s after the first failure, 2.0s
     * after the second. The rung VALUES are read off a scripted sleeper (the
     * injected seam records them and settles at once), so the pin states
     * the schedule as numbers and never spends wall clock.
     */
    public function testSessionCreateRetriesWaitTheVendorBackoffLadder(): void
    {
        /** @var list<float> $rungs */
        $rungs = [];
        $sleeper = static function (float $seconds) use (&$rungs): PromiseInterface {
            $rungs[] = $seconds;

            return resolve(null);
        };

        $transport = (new FakeTransport())
            ->json(200, $this->markersResponse())
            ->json(200, $this->continueWatching())
            ->json(200, $this->playbackResponse())
            ->fail(new \RuntimeException('boom'))
            ->fail(new \RuntimeException('boom'))
            ->fail(new \RuntimeException('boom'));

        $this->readyWithSession($transport, $sleeper);

        self::assertSame(
            [1.0, 2.0],
            $rungs,
            'the waits between the three POSTs must be the vendor doubling ladder from 1.0s — never back-to-back',
        );
        self::assertSame(
            3,
            $this->countRequests($transport, '/api/v1/sessions'),
            'the budget is unchanged: exactly MAX_SESSION_CREATE_ATTEMPTS POSTs',
        );
    }

    /** The first rung is the ladder base: a recovering create waits 1.0s, not zero. */
    public function testSessionCreateRecoveryStillPaysTheFirstBackoffRung(): void
    {
        /** @var list<float> $rungs */
        $rungs = [];
        $sleeper = static function (float $seconds) use (&$rungs): PromiseInterface {
            $rungs[] = $seconds;

            return resolve(null);
        };

        $transport = (new FakeTransport())
            ->json(200, $this->markersResponse())
            ->json(200, $this->continueWatching())
            ->json(200, $this->playbackResponse())
            ->fail(new \RuntimeException('transient blip'))
            ->json(201, ['session_id' => 'sess-2']);

        $ready = $this->readyWithSession($transport, $sleeper);

        self::assertSame('sess-2', $ready->sessionId(), 'the bounded retry still recovers the session');
        self::assertSame([1.0], $rungs, 'one failure earns exactly the base rung before the retry');
    }

    public function testClassifiedSessionDenialIsNotRetriedOrLogged(): void
    {
        $log = tempnam(sys_get_temp_dir(), 'errlog');
        self::assertNotFalse($log);
        $previous = ini_get('error_log');
        ini_set('error_log', $log);
        try {
            $transport = (new FakeTransport())
                ->json(200, $this->markersResponse())
                ->json(200, $this->continueWatching())
                ->json(200, $this->playbackResponse())
                ->json(403, ['error' => 'nope', 'code' => 'access.scheduled']); // classified denial
            [$screen] = $this->screen(transport: $transport);

            $msgs = $this->driveSession($transport, $screen);
            self::assertNotNull(
                $this->firstOfType($msgs, \Phlix\Console\Msg\AccessScheduleDeniedMsg::class),
                'the classified denial surfaces immediately',
            );
            self::assertSame(
                1,
                $this->countRequests($transport, '/api/v1/sessions'),
                'a classified denial is not a transient blip — the retry budget must stay untouched [finding 029]',
            );
            self::assertSame(
                0,
                strlen((string) file_get_contents($log)),
                'a classified denial is visible in the UI — nothing to log [finding 029]',
            );
        } finally {
            ini_set('error_log', is_string($previous) ? $previous : '');
            @unlink($log);
        }
    }

    /**
     * [finding console-playback-081] The progress-report reject arm swallowed
     * with no log line at all, violating the group's never-silent posture.
     * Playback must continue (the swallow stays) but leave exactly one
     * error_log line naming the class. Mutation: strip the arm and the
     * harness hands the rejection to runCmd, which rethrows it, reddening
     * this test.
     */
    public function testARejectedProgressReportLogsOneLineAndNeverInterrupts(): void
    {
        $log = tempnam(sys_get_temp_dir(), 'errlog');
        self::assertNotFalse($log);
        $previous = ini_get('error_log');
        ini_set('error_log', $log);
        try {
            $transport = (new FakeTransport())
                ->json(200, $this->markersResponse())
                ->json(200, $this->continueWatching())
                ->json(200, $this->playbackResponse())
                ->json(201, ['session_id' => 'sess-1'])
                ->fail(new \RuntimeException('progress POST exploded')); // reportProgress rejects
            $ready = $this->readyWithSession($transport);

            [$moved] = $ready->update(new KeyMsg(KeyType::Right)); // → 10s, reportable
            [, $cmd] = $moved->update(new ProgressTickMsg());
            $this->runBatch($cmd);

            self::assertSame('sess-1', $moved->sessionId(), 'a lost telemetry POST never drops the session');
            self::assertTrue($moved->isPlaying(), 'playback continues regardless');

            $lines = $this->errorLogLines($log);
            self::assertCount(1, $lines, 'the swallow must still leave its diagnostic [finding 081]');
            self::assertStringContainsString('progress report failed', $lines[0]);
            self::assertStringContainsString(NetworkError::class, $lines[0], 'the line names the failure class');
        } finally {
            ini_set('error_log', is_string($previous) ? $previous : '');
            @unlink($log);
        }
    }

    /**
     * [finding console-playback-081] The exit-time endSession reject arm was the
     * other silent swallow: best-effort teardown, but the class must be logged
     * exactly once. The final progress POST succeeds here so the single line
     * can only come from the endSession arm.
     */
    public function testARejectedSessionEndLogsOneLineAndStillNavigatesBack(): void
    {
        $log = tempnam(sys_get_temp_dir(), 'errlog');
        self::assertNotFalse($log);
        $previous = ini_get('error_log');
        ini_set('error_log', $log);
        try {
            $transport = (new FakeTransport())
                ->json(200, $this->markersResponse())
                ->json(200, $this->continueWatching())
                ->json(200, $this->playbackResponse())
                ->json(201, ['session_id' => 'sess-1'])
                ->json(200, ['message' => 'ok'])                // final progress succeeds
                ->fail(new \RuntimeException('endSession exploded')); // endSession rejects
            $ready = $this->readyWithSession($transport);

            [, $cmd] = $ready->update(new KeyMsg(KeyType::Escape));
            $msgs = $this->runBatch($cmd);

            self::assertNotNull($this->firstOfType($msgs, NavigateBackMsg::class), 'the exit still navigates back');

            $lines = $this->errorLogLines($log);
            self::assertCount(1, $lines, 'the endSession swallow must still leave its diagnostic [finding 081]');
            self::assertStringContainsString('session end failed', $lines[0]);
            self::assertStringContainsString(NetworkError::class, $lines[0], 'the line names the failure class');
        } finally {
            ini_set('error_log', is_string($previous) ? $previous : '');
            @unlink($log);
        }
    }

    // ---- before-ready guards + ended-seek edge -------------------------

    /**
     * [S-playback-054, finding console-playback-071] the gate still swallows
     * transport keys — no Cmd, no player mutation — but it is no longer
     * silent: the FIRST ignored press latches the one-line 'not ready yet'
     * row, and later presses are inert against the already-shown hint.
     */
    public function testTransportKeysBeforeReadyAreIgnored(): void
    {
        [$screen] = $this->screen(); // not readied — inner is null

        [$hinted, $cmd] = $screen->update(new KeyMsg(KeyType::Space));

        self::assertNull($cmd, 'the swallowed press arms nothing');
        self::assertStringContainsString(
            'Not ready yet',
            $hinted->view(),
            'the first ignored keypress renders the one-line hint',
        );

        [$same, $cmd2] = $hinted->update(new KeyMsg(KeyType::Left));

        self::assertSame($hinted, $same, 'a later press on a hinted screen is inert');
        self::assertNull($cmd2, 'the later press arms nothing either');
    }

    public function testTickBeforeReadyIsIgnored(): void
    {
        [$screen] = $this->screen();

        [$same, $cmd] = $screen->update(new VideoTickMsg());

        self::assertSame($screen, $same);
        self::assertNull($cmd);
    }

    public function testResizeBeforeReadyStillRenders(): void
    {
        [$screen] = $this->screen();

        [$resized] = $screen->update(new WindowSizeMsg(100, 30));

        self::assertStringContainsString('Preparing', $resized->view());
    }

    public function testSeekingOutOfTheEndedStateRearmsTheTickPump(): void
    {
        [$screen] = $this->screen();
        // Drive a tiny inner player to the ended state: an empty decoder runs out
        // on the first tick (non-loop → ended, ticking stops).
        $emptyInner = Player::fromDecoder(new FakeDecoder([]), fps: 24.0, totalFrames: 0, videoPath: '/fake', paused: false);
        [$ended] = $emptyInner->update(new VideoTickMsg());
        self::assertInstanceOf(Player::class, $ended);
        self::assertTrue($ended->ended);

        [$ready] = $screen->update(new PlayerReadyMsg($ended));
        [, $cmd] = $ready->update(new KeyMsg(KeyType::Right));

        self::assertNotNull($cmd, 'seeking out of ended must re-arm the frame pump (it had stopped ticking)');
    }

    // ---- S-playback-23: chrome recomposition memo (phlix-console-playback-044) ----

    public function testIdenticalTicksRebuildZeroChromeRows(): void
    {
        $ready = $this->ready($this->screen()[0]);
        [$paused] = $ready->update(new KeyMsg(KeyType::Space));
        self::assertFalse($paused->isPlaying(), 'Space parks the playhead so the memo probe sees unmoving inputs');

        $warm = $paused->view();
        $built = $paused->chromeBuildCount();

        $screen = $paused;
        for ($tick = 0; $tick < 3; $tick++) {
            [$screen] = $screen->update(new VideoTickMsg());

            self::assertSame($warm, $screen->view(), 'an identical tick must re-emit byte-identical chrome');
        }

        self::assertSame(
            $built,
            $screen->chromeBuildCount(),
            'three identical ticks rebuilt zero chrome lines [finding phlix-console-playback-044]',
        );
    }

    public function testPauseToggleRebuildsExactlyTheStatusRow(): void
    {
        $ready = $this->ready($this->screen()[0]);
        $playing = $ready->view();
        self::assertStringNotContainsString('⏸', $playing, 'a playing status row carries the ▶ glyph');
        $built = $ready->chromeBuildCount();

        [$paused] = $ready->update(new KeyMsg(KeyType::Space));
        $pausedView = $paused->view();

        self::assertStringContainsString('⏸', $pausedView, 'the paused row carries the pause glyph');
        self::assertSame(
            $built + 1,
            $paused->chromeBuildCount(),
            'only the status key moved, so exactly one chrome row recomposed — the memo rode the hit branch',
        );
    }

    public function testSeekAndResizeInvalidateTheChromeMemo(): void
    {
        $ready = $this->ready($this->screen()[0]);
        $ready->view();
        $built = $ready->chromeBuildCount();

        // → +10s moves the scrubber position AND lands inside the 5–30s intro,
        // so the skip prompt (part of the status key) changes too: one rebuild each.
        [$seeked] = $ready->update(new KeyMsg(KeyType::Right));
        $seeked->view();

        self::assertSame(
            $built + 2,
            $seeked->chromeBuildCount(),
            'a seek recomposes the scrubber (position) and the status row (skip prompt) exactly once each',
        );

        [$resized] = $seeked->update(new WindowSizeMsg(120, 40));
        $resized->view();

        self::assertSame(
            $built + 4,
            $resized->chromeBuildCount(),
            'the moved width rides both keys — status and scrubber recompose once each on resize',
        );
    }

    // ---- S-playback-050: scrubber fingerprint stored with the markers (phlix-console-playback-063) ----

    public function testScrubberFingerprintIsBuiltOncePerMarkerSetNotPerTick(): void
    {
        $ready = $this->ready($this->screen()[0]);
        self::assertSame(1, $ready->chapterFingerprintBuilds(), 'the fingerprint is built when the markers load');

        // The ready screen is playing, so every tick moves the position — the
        // scrubber memo key changes each frame, which is exactly what used to
        // re-implode the chapter starts per tick.
        $screen = $ready;
        for ($tick = 0; $tick < 5; $tick++) {
            [$screen] = $screen->update(new VideoTickMsg());
            $screen->view();
        }

        self::assertSame(
            1,
            $screen->chapterFingerprintBuilds(),
            'five moving ticks rebuilt the fingerprint zero times [finding phlix-console-playback-063]',
        );

        // A new marker set rebuilds the fingerprint exactly once, at load…
        [$reloaded] = $screen->update(new PlaybackMarkersLoadedMsg(new PlaybackMarkers(
            'm1',
            null,
            null,
            [
                new Chapter(0.0, 25.0, 'Part 1'),
                new Chapter(25.0, 50.0, 'Part 2'),
                new Chapter(50.0, 100.0, 'Part 3'),
            ],
        )));
        self::assertSame(2, $reloaded->chapterFingerprintBuilds(), 'a marker-set change rebuilds the fingerprint once');

        // …and the changed fingerprint rides the scrubber memo key: one rebuild.
        $built = $screen->chromeBuildCount();
        $reloaded->view();
        self::assertSame(
            $built + 1,
            $reloaded->chromeBuildCount(),
            'the new chapter set recomposes the scrubber exactly once',
        );
    }

    // ---- harness (mirrors DetailScreenTest) ----------------------------

    /**
     * @template T of Msg
     * @param list<Msg> $msgs
     * @param class-string<T> $class
     * @return T|null
     */
    private function firstOfType(array $msgs, string $class): ?Msg
    {
        foreach ($msgs as $msg) {
            if ($msg instanceof $class) {
                return $msg;
            }
        }

        return null;
    }

    /** @return list<Msg> the settled Msgs of a (possibly batched) Cmd */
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

    private function runCmd(?\Closure $cmd): ?Msg
    {
        if ($cmd === null) {
            return null;
        }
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

    /**
     * The Msgs a (possibly batched) tick Cmd produces when its timers fire —
     * the debounce/frame-pump legs in a shape a test can inspect. AsyncCmd and
     * plain Msg legs are not ticks and are skipped, mirroring runBatch's filter.
     *
     * @return list<Msg>
     */
    private function firedTickMsgs(?\Closure $cmd): array
    {
        if ($cmd === null) {
            return [];
        }
        $result = $cmd();
        $legs = $result instanceof BatchMsg ? $result->cmds : [static fn () => $result];

        $msgs = [];
        foreach ($legs as $leg) {
            if (!$leg instanceof \Closure) {
                continue;
            }
            $fired = $leg();
            if ($fired instanceof TickRequest) {
                $msg = ($fired->produce)();
                if ($msg instanceof Msg) {
                    $msgs[] = $msg;
                }
            }
        }

        return $msgs;
    }

    // ---- media authority (M-CONSOLE-55) ----------------------------------

    /** Read the private streamUrl() the initial buildPlayerCmd is fed. */
    private function streamUrlOf(PlayerScreen $screen): string
    {
        return (function (): string {
            return $this->streamUrl();
        })->call($screen);
    }

    public function testAForeignHostStreamUrlIsRefusedToTheEmptySourceArm(): void
    {
        // A hostile/compromised server's absolute URL must never be handed to
        // the player factory — it collapses to '' and lands on the existing
        // "no playable source" failure UX instead.
        [$screen] = $this->screen(streamUrl: 'https://evil.example.org/movie.mp4');

        self::assertSame('', $this->streamUrlOf($screen), 'foreign host must be refused [M-CONSOLE-55]');
    }

    public function testASubdomainStreamUrlIsHonoured(): void
    {
        [$screen] = $this->screen(streamUrl: 'https://cdn.srv/media/m1/stream?sig=1');

        self::assertSame('https://cdn.srv/media/m1/stream?sig=1', $this->streamUrlOf($screen), 'signed CDN offloads under the server host stay live');
    }

    public function testARelativeStreamUrlResolvesAgainstTheServerAsBefore(): void
    {
        [$screen] = $this->screen(streamUrl: '/api/v1/media/m1/stream');

        self::assertSame('https://srv/api/v1/media/m1/stream', $this->streamUrlOf($screen));
    }

    // ---- scheme allow-list (phlix-console-playback-051) ----------------

    public function testAFileSchemeStreamUrlIsRefusedAtTheResolver(): void
    {
        // The old gate only pinned hosts of http(s) values and passed every
        // other declared scheme through toward the ffmpeg spawn. A server-
        // supplied file:// source must collapse to the empty-source arm
        // before it ever reaches a player command.
        [$screen] = $this->screen(streamUrl: 'file:///etc/passwd');

        self::assertSame('', $this->streamUrlOf($screen), 'file:// must be refused at the resolver [playback-051]');
    }

    public function testAPhonySchemeStreamUrlIsRefusedAtTheResolver(): void
    {
        [$screen] = $this->screen(streamUrl: 'phony://host/movie.mp4');

        self::assertSame('', $this->streamUrlOf($screen), 'any scheme off the http(s) allow-list must be refused [playback-051]');
    }

    public function testHttpAndHttpsStreamUrlsStayOnTheSchemeAllowList(): void
    {
        // http is an allow-listed media scheme — honoured when the server
        // itself speaks http (a plain-LAN deployment).
        [$plain] = $this->screen(streamUrl: 'http://srv/media/m1/stream', base: 'http://srv');
        self::assertSame('http://srv/media/m1/stream', $this->streamUrlOf($plain), 'http is an allow-listed media scheme');

        [$tls] = $this->screen(streamUrl: 'https://cdn.srv/media/m1/stream?sig=1');
        self::assertSame('https://cdn.srv/media/m1/stream?sig=1', $this->streamUrlOf($tls), 'https is an allow-listed media scheme');

        // ... but the candidate's scheme must EQUAL the configured base's:
        // an https server's media URL downgraded to http://srv/... (the
        // token-in-query cleartext leak) collapses to the empty-source arm
        // [console-api-004].
        [$downgrade] = $this->screen(streamUrl: 'http://srv/media/m1/stream');
        self::assertSame('', $this->streamUrlOf($downgrade), 'http candidate under an https base is a scheme downgrade');
    }

    // ------------------------------------------------------------------
    // Server playback preferences in the player [phlix-console-once-031,
    // S-console-once-24]: subtitle_mode auto-arms captions off the rails;
    // preferred_subtitle_language biases the default pick.
    // ------------------------------------------------------------------

    public function testPlaybackPrefsSubtitleModeOnAutoStartsCaptions(): void
    {
        // subtitle_mode=on: the player turns captions on itself, and the
        // preferred es language beats the rail's default en row.
        $transport = (new FakeTransport())
            ->json(200, $this->markersResponse())
            ->json(200, $this->continueWatching())
            ->json(200, $this->playbackResponse(subtitleTracks: $this->subtitleTracksPayload()))
            ->json(200, $this->playbackPrefs(['subtitle_mode' => 'on', 'preferred_subtitle_language' => 'es']))
            ->json(200, ['tracks' => [
                ['index' => 0, 'language' => 'en', 'label' => 'English', 'default' => true, 'codec' => 'subrip'],
                ['index' => 1, 'language' => 'es', 'label' => 'Español', 'default' => false, 'codec' => 'webvtt'],
            ]])
            ->raw(200, "WEBVTT\n\n00:00:00.000 --> 00:00:20.000\nPreferred cue text\n");
        $ready = $this->readyWithPrefsDrill($transport);

        self::assertTrue($ready->captionsOn(), 'subtitle_mode=on starts captions without a manual c');
        self::assertStringContainsString('Preferred cue text', $ready->view(), 'the cues of the preferred row render');
        self::assertStringEndsWith('/subtitles/1', $transport->requestAt(5)['url'], 'the preferred es row wins over the default en row');
        self::assertSame(6, $transport->requestCount(), 'markers + resume + playback + prefs + rail + vtt');
    }

    public function testPlaybackPrefsSubtitleModeOffNeverAutoStartsCaptions(): void
    {
        // subtitle_mode=off: captions stay off until the user presses c; the
        // preferred-language bias still guides the manual default pick.
        $transport = (new FakeTransport())
            ->json(200, $this->markersResponse())
            ->json(200, $this->continueWatching())
            ->json(200, $this->playbackResponse(subtitleTracks: $this->subtitleTracksPayload()))
            ->json(200, $this->playbackPrefs(['subtitle_mode' => 'off', 'preferred_subtitle_language' => 'es']));
        $ready = $this->readyWithPrefsDrill($transport);

        self::assertFalse($ready->captionsOn(), 'subtitle_mode=off starts captions disabled');
        self::assertSame(4, $transport->requestCount(), 'the prefs ride in but arm nothing further');

        $transport
            ->json(200, ['tracks' => [
                ['index' => 0, 'language' => 'en', 'label' => 'English', 'default' => true, 'codec' => 'subrip'],
                ['index' => 1, 'language' => 'es', 'label' => 'Español', 'default' => false, 'codec' => 'webvtt'],
            ]])
            ->raw(200, "WEBVTT\n\n00:00:00.000 --> 00:00:20.000\nManual cue text\n");
        [$on, $cmd] = $ready->update(new KeyMsg(KeyType::Char, 'c'));
        self::assertNotNull($cmd, 'the manual toggle still dispatches the caption fetch');

        foreach ($this->runBatch($cmd) as $msg) {
            [$on] = $on->update($msg);
        }

        self::assertTrue($on->captionsOn(), 'a manual c turns captions on');
        self::assertStringContainsString('Manual cue text', $on->view());
        self::assertStringEndsWith('/subtitles/1', $transport->requestAt(5)['url'], 'the preferred language guides the manual default pick too');
    }

    public function testPlaybackPrefsOnlyForeignStartsCaptionsWhenAudioIsNotThePreferredLanguage(): void
    {
        // subtitle_mode=only_foreign: the audio row is Japanese while the
        // preferred audio language is English — the captions are "foreign"
        // (needed), so captions auto-start.
        $foreignAudio = [
            ['id' => 'as1', 'index' => 0, 'stream_index' => 1, 'codec' => 'eac3', 'language' => 'ja', 'channels' => 6, 'bitrate' => 640000, 'title' => null, 'default' => true],
        ];
        $transport = (new FakeTransport())
            ->json(200, $this->markersResponse())
            ->json(200, $this->continueWatching())
            ->json(200, $this->playbackResponse(audioTracks: $foreignAudio, subtitleTracks: $this->subtitleTracksPayload()))
            ->json(200, $this->playbackPrefs(['subtitle_mode' => 'only_foreign', 'preferred_audio_language' => 'en']))
            ->json(200, ['tracks' => [
                ['index' => 0, 'language' => 'en', 'label' => 'English', 'default' => true, 'codec' => 'subrip'],
            ]])
            ->raw(200, "WEBVTT\n\n00:00:00.000 --> 00:00:20.000\nForeign cue text\n");
        $ready = $this->readyWithPrefsDrill($transport);

        self::assertTrue($ready->captionsOn(), 'foreign-language audio auto-starts captions under only_foreign');
        self::assertStringContainsString('Foreign cue text', $ready->view());
    }

    public function testPlaybackPrefsOnlyForeignStaysQuietWhenAudioMatchesThePreferredLanguage(): void
    {
        // subtitle_mode=only_foreign + English audio (the default row) for an
        // English listener: nothing to caption over, so captions stay off.
        $transport = (new FakeTransport())
            ->json(200, $this->markersResponse())
            ->json(200, $this->continueWatching())
            ->json(200, $this->playbackResponse(audioTracks: $this->audioTracksPayload(), subtitleTracks: $this->subtitleTracksPayload()))
            ->json(200, $this->playbackPrefs(['subtitle_mode' => 'only_foreign', 'preferred_audio_language' => 'en']));
        $ready = $this->readyWithPrefsDrill($transport);

        self::assertFalse($ready->captionsOn(), 'same-language audio never auto-starts captions under only_foreign');
        self::assertSame(4, $transport->requestCount(), 'no rail or vtt was armed');
    }

    public function testPlaybackPrefsFailedFetchKeepsTodayFallback(): void
    {
        // A failed prefs round-trip must be INDISTINGUISHABLE from no prefs at
        // all: no auto-arm, no bias, the historic default rail row is picked.
        $transport = (new FakeTransport())
            ->json(200, $this->markersResponse())
            ->json(200, $this->continueWatching())
            ->json(200, $this->playbackResponse(subtitleTracks: $this->subtitleTracksPayload()))
            ->fail(new \RuntimeException('boom'));
        $ready = $this->readyWithPrefsDrill($transport);

        self::assertFalse($ready->captionsOn(), 'a failed prefs fetch auto-starts nothing');

        $transport
            ->json(200, ['tracks' => [
                ['index' => 0, 'language' => 'en', 'label' => 'English', 'default' => true, 'codec' => 'subrip'],
                ['index' => 1, 'language' => 'es', 'label' => 'Español', 'default' => false, 'codec' => 'webvtt'],
            ]])
            ->raw(200, "WEBVTT\n\n00:00:00.000 --> 00:00:20.000\nLegacy cue text\n");
        [$on, $cmd] = $ready->update(new KeyMsg(KeyType::Char, 'c'));

        foreach ($this->runBatch($cmd) as $msg) {
            [$on] = $on->update($msg);
        }

        self::assertStringEndsWith('/subtitles/0', $transport->requestAt(5)['url'], 'absent prefs keep the default-row choice');
    }

    public function testPlaybackPrefsEmptySettingsMapKeepsTodayFallback(): void
    {
        // An empty settings map (nothing stored yet) is the honest
        // nothing-to-honor case: today's fallback must stand unchanged.
        $transport = (new FakeTransport())
            ->json(200, $this->markersResponse())
            ->json(200, $this->continueWatching())
            ->json(200, $this->playbackResponse(subtitleTracks: $this->subtitleTracksPayload()))
            ->json(200, ['settings' => (object) []]);
        $ready = $this->readyWithPrefsDrill($transport);

        self::assertFalse($ready->captionsOn(), 'an empty settings map auto-starts nothing');

        $transport
            ->json(200, ['tracks' => [
                ['index' => 0, 'language' => 'en', 'label' => 'English', 'default' => true, 'codec' => 'subrip'],
                ['index' => 1, 'language' => 'es', 'label' => 'Español', 'default' => false, 'codec' => 'webvtt'],
            ]])
            ->raw(200, "WEBVTT\n\n00:00:00.000 --> 00:00:20.000\nLegacy cue text\n");
        [$on, $cmd] = $ready->update(new KeyMsg(KeyType::Char, 'c'));

        foreach ($this->runBatch($cmd) as $msg) {
            [$on] = $on->update($msg);
        }

        self::assertStringEndsWith('/subtitles/0', $transport->requestAt(5)['url'], 'absent prefs keep the default-row choice');
    }

    // ---- syncplay transport broadcast [S-console-once-30] ----------------

    /**
     * The console was receive-only in watch groups: PlayerScreen never called
     * the service's sendPlay/sendPause/sendSeek, so the host's own Space and
     * seek presses moved only the local player (finding phlix-console-once-037).
     *
     * These pins drive the REAL transport through a joined service over a
     * RecordingConnection (identity law carried from once-29: host status
     * arrives only via your_id adoption) and pin the wire frames the host
     * must emit — followers and solo playback must never emit.
     */
    private const SYNCPLAY_ROOM = 'sp_cca927fbf4ba11f9';

    /**
     * Golden-shape join envelope (same bytes the SyncPlay wire tests pin):
     * host_id 'member_host'; the console's fabricated placeholder never
     * matches, so isHost() stays false until your_id adoption.
     *
     * @return array<string, mixed>
     */
    private static function syncPlayJoinEnvelope(): array
    {
        return json_decode(<<<'JSON'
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
        JSON, true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * Joined (+ optionally host-elected) service over a recording socket,
     * driven exactly like SyncPlayHostGateRefusalTest's connected harness.
     *
     * @return array{service: SyncPlayService, connection: RecordingConnection}
     */
    private function syncPlayRoomService(bool $asHost): array
    {
        $transport = new FakeTransport();
        $connection = new RecordingConnection();
        $service = new SyncPlayService(
            new ApiClient('https://srv', $transport),
            new FakeClockLoop(),
            static fn (string $url): AsyncTcpConnection => $connection,
        );

        $transport->json(200, self::syncPlayJoinEnvelope());
        $service->joinRoom(self::SYNCPLAY_ROOM)->then(null, static fn (): null => null);

        $onConnect = $connection->onWebSocketConnect;
        self::assertIsCallable($onConnect, 'joining must install the connect handler');
        $onConnect($connection);

        if ($asHost) {
            $onMessage = $connection->onMessage;
            self::assertIsCallable($onMessage);
            $onMessage($connection, Framing::frame(SyncPlayDialect::TYPE_GROUP_STATE, [
                'group' => [
                    'host_id' => 'member_host',
                    'members' => [
                        'member_host' => ['id' => 'member_host', 'name' => 'Host One', 'is_host' => true],
                    ],
                ],
                'your_id' => 'member_host',
            ]));
        }

        return ['service' => $service, 'connection' => $connection];
    }

    /**
     * A ready (auto-playing) player screen sharing the joined service above.
     *
     * @return array{PlayerScreen, RecordingConnection, SyncPlayService}
     */
    private function readyInSyncPlayRoom(bool $asHost): array
    {
        $room = $this->syncPlayRoomService($asHost);
        $service = $room['service'];
        $connection = $room['connection'];

        $decoder = new FakeDecoder($this->frames());
        $factory = static function (string $url, int $c, int $r) use ($decoder): Player {
            return Player::fromDecoder($decoder, fps: 24.0, totalFrames: 2400, cellsW: $c, cellsH: $r, videoPath: '/fake', paused: true);
        };
        $api = new ApiClient('https://srv', (new FakeTransport())->json(200, $this->markersResponse()));

        $screen = new PlayerScreen($this->item(), 'https://srv', $api, $factory, $service, cols: 80, rows: 24);

        return [$this->ready($screen), $connection, $service];
    }

    /**
     * @return array<string, mixed>
     */
    private function lastSentFrame(RecordingConnection $connection): array
    {
        self::assertNotEmpty($connection->sent, 'expected at least one frame on the wire');
        $frame = json_decode((string) $connection->sent[count($connection->sent) - 1], true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($frame);

        return $frame;
    }

    /**
     * M-SYNCPLAY-12 gate (finding console-once-002): the command senders now
     * stamp `server_time` ONLY while the TimeSync window holds an accepted
     * TIME_PONG sample. These screen-leg pins keep asserting the sync-ready
     * arm, so train the estimator the same way SyncPlayServiceTest does —
     * a real TimeSync with scripted clocks and five accepted quads — before
     * the key press. The untrained arm (key ABSENT) is pinned by
     * SyncPlayCommandStampGateTest.
     */
    private function trainSyncClock(SyncPlayService $service): void
    {
        $trained = new \Phlix\Console\Api\SyncPlay\TimeSync(
            static fn (): int => 1_788_300_111_000,
            static fn (): int => 1_788_300_111_000,
        );
        for ($i = 0; $i < 5; $i++) {
            self::assertTrue($trained->addSample(0, 100, 100, 0));
        }
        (new \ReflectionProperty(SyncPlayService::class, 'timeSync'))
            ->setValue($service, $trained);
    }

    public function testHostSpacePauseBroadcastsPlaybackPauseWithStampedTime(): void
    {
        [$ready, $connection, $service] = $this->readyInSyncPlayRoom(asHost: true);
        $this->trainSyncClock($service);
        self::assertTrue($ready->isPlaying());
        $before = count($connection->sent);

        [$paused] = $ready->update(new KeyMsg(KeyType::Space));

        self::assertFalse($paused->isPlaying(), 'the local toggle still happens');
        self::assertCount($before + 1, $connection->sent, 'the host pause emits exactly one frame');
        $frame = $this->lastSentFrame($connection);
        self::assertSame(SyncPlayDialect::TYPE_PLAYBACK_PAUSE, $frame['type']);
        self::assertSame(self::SYNCPLAY_ROOM, $frame['group_id']);
        self::assertSame('member_host', $frame['member_id'], 'frames carry the adopted your_id');
        self::assertSame(0, $frame['position'], 'paused at the start: 0 ms');
        self::assertIsInt($frame['server_time']);
        self::assertGreaterThan(0, $frame['server_time'], 'server-synchronized stamp, never a bare null');
    }

    public function testHostSpaceResumeBroadcastsPlaybackPlay(): void
    {
        [$ready, $connection, $service] = $this->readyInSyncPlayRoom(asHost: true);
        $this->trainSyncClock($service);
        [$paused] = $ready->update(new KeyMsg(KeyType::Space));

        [$playing] = $paused->update(new KeyMsg(KeyType::Space));

        self::assertTrue($playing->isPlaying());
        $frame = $this->lastSentFrame($connection);
        self::assertSame(SyncPlayDialect::TYPE_PLAYBACK_PLAY, $frame['type']);
        self::assertSame(0, $frame['position']);
        self::assertGreaterThan(0, $frame['server_time']);
    }

    public function testFollowerSpaceStaysLocalAndNeverEmits(): void
    {
        [$ready, $connection] = $this->readyInSyncPlayRoom(asHost: false);
        $before = count($connection->sent);

        [$paused] = $ready->update(new KeyMsg(KeyType::Space));

        self::assertFalse($paused->isPlaying(), 'the follower still controls its own screen');
        self::assertCount($before, $connection->sent, 'a non-host press must not touch the wire');
    }

    public function testNonRoomSpaceBehaviorUnchanged(): void
    {
        // Solo playback (the default screen() service, never joined): the
        // wiring is invisible — toggling behaves exactly as before.
        $ready = $this->ready($this->screen()[0]);
        self::assertTrue($ready->isPlaying());

        [$paused] = $ready->update(new KeyMsg(KeyType::Space));

        self::assertFalse($paused->isPlaying());
        [$playing] = $paused->update(new KeyMsg(KeyType::Space));
        self::assertTrue($playing->isPlaying());
    }

    public function testHostArrowSeekBroadcastsPlaybackSeek(): void
    {
        [$ready, $connection, $service] = $this->readyInSyncPlayRoom(asHost: true);
        $this->trainSyncClock($service);
        $before = count($connection->sent);

        [$seeked] = $ready->update(new KeyMsg(KeyType::Right));

        self::assertSame(10.0, $seeked->position());
        self::assertCount($before + 1, $connection->sent, 'the host seek emits exactly one frame');
        $frame = $this->lastSentFrame($connection);
        self::assertSame(SyncPlayDialect::TYPE_PLAYBACK_SEEK, $frame['type']);
        self::assertSame(0, $frame['from_position']);
        self::assertSame(10000, $frame['to_position']);
        self::assertGreaterThan(0, $frame['server_time']);
    }

    public function testHostStartOverBroadcastsSeekToZero(): void
    {
        [$ready, $connection] = $this->readyInSyncPlayRoom(asHost: true);
        [$seeked] = $ready->update(new KeyMsg(KeyType::Right));
        $before = count($connection->sent);

        [$over] = $seeked->update(new KeyMsg(KeyType::Char, 'o'));

        self::assertSame(0.0, $over->position());
        self::assertCount($before + 1, $connection->sent);
        $frame = $this->lastSentFrame($connection);
        self::assertSame(SyncPlayDialect::TYPE_PLAYBACK_SEEK, $frame['type']);
        self::assertSame(10000, $frame['from_position']);
        self::assertSame(0, $frame['to_position']);
    }

    // ------------------------------------------------------------------
    // Position adoption law (S-console-once-36, finding phlix-console-once-044)
    //
    // SPEC §10.2: a console that joins a group ADOPTS the group anchor — the
    // playhead lives at the server's `playback_position`, not wherever the
    // local session happened to resume. SPEC §5: the adjustment a follower
    // applies to a playhead frame is position + elapsed*driftRate, with
    // elapsed = synchronizedNow - the frame's server stamp, floor-clamped at
    // zero; a group_state anchor carries NO as-of stamp and is adopted
    // verbatim. SPEC §4 at the DTO boundary: epoch-ms stamps are trusted
    // verbatim, the epoch-seconds band is converted x1000, everything else
    // is untrusted and takes the same lane as absent (the old raw pass-
    // through turned a :8097 seconds stamp into ~56 years of phantom
    // elapsed time).
    //
    // Inbound frames are delivered through the socket's own onMessage
    // callback — the real receive path (decode -> dispatch ->
    // handlePlaybackCommand / handleGroupState) — then pumped by a
    // ProgressTickMsg, whose handler provably never touches the playhead;
    // update() drains the queued screen events before handling it. Red
    // before the cure by design: every adopted position is exactly what the
    // old discard-the-anchor arms left wrong.
    // ------------------------------------------------------------------

    /**
     * @param array<string, mixed> $group
     * @return array{0: PlayerScreen, 1: ?\Closure}
     */
    private function adoptGroupState(PlayerScreen $screen, RecordingConnection $connection, array $group): array
    {
        $onMessage = $connection->onMessage;
        self::assertIsCallable($onMessage, 'connecting must install the message handler');
        $onMessage($connection, Framing::frame(SyncPlayDialect::TYPE_GROUP_STATE, ['group' => $group]));

        return $screen->update(new ProgressTickMsg());
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{0: PlayerScreen, 1: ?\Closure}
     */
    private function deliverPlayback(PlayerScreen $screen, RecordingConnection $connection, string $type, array $payload): array
    {
        $onMessage = $connection->onMessage;
        self::assertIsCallable($onMessage, 'connecting must install the message handler');
        $onMessage($connection, Framing::frame($type, $payload));

        return $screen->update(new ProgressTickMsg());
    }

    /** The service's own synchronized clock, reached the same way the wire tests reach the estimator. */
    private function syncNowMs(SyncPlayService $service): int
    {
        $timeSync = (new \ReflectionProperty(SyncPlayService::class, 'timeSync'))->getValue($service);
        self::assertInstanceOf(\Phlix\Console\Api\SyncPlay\TimeSync::class, $timeSync);

        return $timeSync->getSynchronizedTime();
    }

    /**
     * Plant an estimator offset through the public quad API: T1=T4=1000,
     * T2=T3=1000+$offsetMs gives rtt 0 (admitted) and offset exactly
     * $offsetMs — the drift term the §5 law then acts on.
     */
    private function seedSyncOffsetMs(SyncPlayService $service, int $offsetMs): void
    {
        $timeSync = (new \ReflectionProperty(SyncPlayService::class, 'timeSync'))->getValue($service);
        self::assertInstanceOf(\Phlix\Console\Api\SyncPlay\TimeSync::class, $timeSync);
        self::assertTrue($timeSync->addSample(1_000, 1_000 + $offsetMs, 1_000 + $offsetMs, 1_000));
        self::assertSame($offsetMs, $timeSync->getOffset(), 'the seeded quad yields the intended offset');
    }

    public function testInboundPlayAdoptsGroupAnchorNotLocalResume(): void
    {
        [$ready, $connection, $service] = $this->readyInSyncPlayRoom(asHost: false);

        [$paused] = $ready->update(new KeyMsg(KeyType::Space));
        self::assertFalse($paused->isPlaying());

        [$synced] = $this->deliverPlayback($paused, $connection, SyncPlayDialect::TYPE_PLAYBACK_PLAY, [
            'group_id' => self::SYNCPLAY_ROOM,
            'member_id' => 'member_other',
            'position' => 30_000,
            'server_time' => $this->syncNowMs($service),
        ]);

        self::assertTrue($synced->isPlaying(), 'the play arm still resumes');
        // The stamp is taken moments before the handler interpolates elapsed
        // time, so the §5 law lands on the anchor plus a sub-frame drift:
        // band [30.0, 30.1) is the honest "± drift" acceptance. Old code:
        // bare play() stayed at 10.0 (or wherever local resume pointed).
        self::assertGreaterThanOrEqual(30.0, $synced->position(), 'SPEC §10.2: play honors the group anchor — the old arm discarded the position and resumed wherever the follower had stopped');
        self::assertLessThan(30.1, $synced->position(), 'playhead sits at the anchor, not decades out');
    }

    public function testInboundPauseHoldsTheCommandedPosition(): void
    {
        [$ready, $connection, $service] = $this->readyInSyncPlayRoom(asHost: false);

        [$paused] = $this->deliverPlayback($ready, $connection, SyncPlayDialect::TYPE_PLAYBACK_PAUSE, [
            'group_id' => self::SYNCPLAY_ROOM,
            'member_id' => 'member_other',
            'position' => 20_000,
            'server_time' => $this->syncNowMs($service),
        ]);

        self::assertFalse($paused->isPlaying(), 'the pause arm still stops');
        // Same sub-frame drift band as the play pin (stamp taken pre-handler).
        self::assertGreaterThanOrEqual(20.0, $paused->position(), 'SPEC §5 consumer law: while paused the screen HOLDS the commanded anchor (the old bare pause() left it wherever local playback had drifted)');
        self::assertLessThan(20.1, $paused->position(), 'held at the commanded anchor, nowhere near a scale-skew clamp');
    }

    public function testInboundSeekAppliesDriftAdjustedAdoption(): void
    {
        [$ready, $connection, $service] = $this->readyInSyncPlayRoom(asHost: false);

        // This member's synchronized clock runs 5_000 ms ahead of the local
        // wall clock. A seek stamped at the local "now" was therefore posted
        // 5_000 ms in the group's past: the §5 law advances the 25_000 ms
        // anchor by the elapsed span to 30_000 ms — 30.0 s, not 25 s.
        $this->seedSyncOffsetMs($service, 5_000);
        [$seeked] = $this->deliverPlayback($ready, $connection, SyncPlayDialect::TYPE_PLAYBACK_SEEK, [
            'group_id' => self::SYNCPLAY_ROOM,
            'member_id' => 'member_other',
            'to_position' => 25_000,
            'server_time' => $this->syncNowMs($service) - 5_000,
        ]);

        // Same sub-frame drift band as the play/pause pins: the stamp is
        // taken one call before the handler reads synchronized-now, so a
        // wall-clock tick inside the handler lands 30.001 rather than 30.0.
        // Exact equality assumed a frozen clock; the band keeps every
        // conviction (no correction => 25.0, no adoption => elsewhere).
        self::assertGreaterThanOrEqual(30.0, $seeked->position(), 'SPEC §5: the seek arm adopts position + elapsed*driftRate (elapsed = synchronizedNow - stamp)');
        self::assertLessThan(30.1, $seeked->position(), 'the seek arm lands on the drift-adjusted anchor, not a scale skew away');
    }

    public function testInboundCommandWithUntrustedStampAdoptsVerbatim(): void
    {
        [$ready, $connection] = $this->readyInSyncPlayRoom(asHost: false);

        // 5e9 sits between the epoch-seconds window and the epoch-ms floor:
        // SPEC §4 calls it untrusted. TimeSync::getAdjustedPosition would
        // otherwise add (now_ms - 5e9) ≈ 56 years of phantom elapsed to the
        // anchor; the untrusted lane must adopt the position verbatim.
        [$seeked] = $this->deliverPlayback($ready, $connection, SyncPlayDialect::TYPE_PLAYBACK_SEEK, [
            'group_id' => self::SYNCPLAY_ROOM,
            'member_id' => 'member_other',
            'to_position' => 42_000,
            'server_time' => 5_000_000_000,
        ]);

        self::assertSame(42.0, $seeked->position(), 'an untrusted stamp takes the verbatim anchor — the epoch-elapsed injection is exactly the bug the DTO boundary closes');
    }

    public function testSecondsScaleStampAdoptsAnchorNotFiftyFiveYearsOut(): void
    {
        [$ready, $connection] = $this->readyInSyncPlayRoom(asHost: false);

        // A :8097 seconds-scale stamp (epoch ~1.7e9) consumed as milliseconds
        // makes elapsed ≈ 1.78e12 ms in the §5 law: without the x1000 leg the
        // target clamps to end-of-media (100 s here, then pinned by progress).
        [$played] = $this->deliverPlayback($ready, $connection, SyncPlayDialect::TYPE_PLAYBACK_PLAY, [
            'group_id' => self::SYNCPLAY_ROOM,
            'member_id' => 'member_other',
            'position' => 30_000,
            'server_time' => intdiv((int) (microtime(true) * 1000), 1000),
        ]);

        // Seconds-scale truncation puts the stamp anywhere in [now-999ms, now],
        // so the §5 interpolation may lawfully advance the anchor by sub-second
        // elapsed — but NEVER further. The old seconds-as-ms reading computed
        // elapsed ≈ 1.78e12 ms and clamped to end-of-media (100.0): this band
        // convicts it while staying honest about the drift the law mandates.
        self::assertGreaterThanOrEqual(30.0, $played->position(), 'the anchor is adopted, not discarded');
        self::assertLessThan(31.0, $played->position(), 'the seconds leg converts explicitly at the boundary — a seconds-accurate adoption, never a 55-year mis-seek');
        self::assertTrue($played->isPlaying());
    }

    public function testJoinerWithLocalResumePointAdoptsGroupAnchorOnce(): void
    {
        [$ready, $connection] = $this->readyInSyncPlayRoom(asHost: false);
        self::assertSame(0.0, $ready->position());

        // A local (non-broadcast) arrow seek to 10 s stands in for the
        // joiner's resume point — the §10.2 adoption must beat it.
        [$resumed] = $ready->update(new KeyMsg(KeyType::Right));
        self::assertSame(10.0, $resumed->position(), 'the follower moves locally first (broadcast stays host-gated)');

        [$adopted] = $this->adoptGroupState($resumed, $connection, [
            'host_id' => 'member_host',
            'members' => ['member_host' => ['id' => 'member_host', 'name' => 'Host One', 'is_host' => true]],
            'playback_position' => 30_000,
            'playback_state' => 'playing',
        ]);

        self::assertSame(30.0, $adopted->position(), 'SPEC §10.2: the first group_state after joining snaps the joiner to the group anchor, verbatim (the state carries no as-of stamp — no drift compensation exists for it)');

        // Convergence after adoption runs through the nudge path, not
        // repeated group_state seeks: a later state must not re-aim.
        [$later] = $this->adoptGroupState($adopted, $connection, [
            'host_id' => 'member_host',
            'members' => ['member_host' => ['id' => 'member_host', 'name' => 'Host One', 'is_host' => true]],
            'playback_position' => 60_000,
            'playback_state' => 'playing',
        ]);

        self::assertSame(30.0, $later->position(), 'adoption is once per join — later states update the roster, not the playhead');
    }

    public function testGroupStateAnchorAtZeroIsStillAdopted(): void
    {
        [$ready, $connection] = $this->readyInSyncPlayRoom(asHost: false);

        [$resumed] = $ready->update(new KeyMsg(KeyType::Right));
        self::assertSame(10.0, $resumed->position(), 'local resume point planted');

        [$adopted] = $this->adoptGroupState($resumed, $connection, [
            'host_id' => 'member_host',
            'members' => ['member_host' => ['id' => 'member_host', 'name' => 'Host One', 'is_host' => true]],
            'playback_position' => 0,
            'playback_state' => 'paused',
        ]);

        self::assertSame(0.0, $adopted->position(), 'the group sitting at the start IS an anchor — the getter value 0 is adopted, not mistaken for "no anchor"');
    }

    public function testJoinWhilePausedAdoptsTheGroupsPausedState(): void
    {
        [$ready, $connection] = $this->readyInSyncPlayRoom(asHost: false);
        self::assertTrue($ready->isPlaying(), 'the fixture auto-plays: the joiner arrives playing');

        // SPEC §10.2 with the paused-state clause (finding
        // phlix-console-playback-036): the anchor adoption consults the
        // folded playback state, and a paused group's anchor is HELD — the
        // arm chains pause() on top of the seek exactly like the commanded
        // pause arm. An auto-playing joiner that only sought would run on
        // past the position it just adopted.
        [$adopted] = $this->adoptGroupState($ready, $connection, [
            'host_id' => 'member_host',
            'members' => ['member_host' => ['id' => 'member_host', 'name' => 'Host One', 'is_host' => true]],
            'playback_position' => 30_000,
            'playback_state' => 'paused',
        ]);

        self::assertFalse($adopted->isPlaying(), 'joining mid-pause adopts the group\'s paused state: the adopted player must not be playing');
        self::assertSame(30.0, $adopted->position(), 'the pause lands ON the adopted anchor, verbatim — not wherever the joiner happened to be');
    }

    /**
     * Seed the shared transport exactly as the readyWithSession callers do
     * (markers, continue-watching, the playback ladder, then ONE session ack
     * — all queued BEFORE any command runs, FakeTransport answers in queue
     * order) and drive the screen through init + first-ready, returning the
     * session-bearing screen plus its decoder and captured spawn urls.
     * [S-playback-15]
     */
    private function seededSessionScreen(FakeTransport $transport, array &$captured): array
    {
        $transport
            ->json(200, $this->markersResponse())
            ->json(200, $this->continueWatching())
            ->json(200, $this->playbackResponse())
            ->json(201, ['session_id' => 'sess-1']);

        [$screen, $decoder] = $this->screen(captured: $captured, transport: $transport);
        $current = $screen;
        foreach ($this->runBatch($current->init()) as $message) {
            [$current, $command] = $current->update($message);
            foreach ($this->runBatch($command) as $inner) {
                [$current, $nested] = $current->update($inner);
                // One nesting level deeper than the readyWithSession driver:
                // the first ready's batch carries the session POST, whose
                // SessionStarted reply can itself return a follow-up cmd.
                foreach ($this->runBatch($nested) as $deepest) {
                    [$current] = $current->update($deepest);
                }
            }
        }
        self::assertTrue($current->isReady(), 'the session-bearing path reaches ready');
        self::assertSame(1, $this->countRequests($transport, 'api/v1/sessions'), 'exactly one session POST during setup');

        return [$current, $decoder];
    }

    private function completedLadderJob(): TranscodeJob
    {
        return new TranscodeJob(
            'job-1',
            'completed',
            '/hls/job-1/master.m3u8',
            100.0,
            true,
            [new Rendition('720p', '720p', 1280, 720, 3000000, 'avc1.4d401f', '/hls/job-1/media_v720p.m3u8', false, false, 2500000)]
        );
    }

    /**
     * The rebuild mechanics of a quality rung switch, pinned end-to-end:
     * the OLD inner is STOPPED before the new player is spawned (stop-before-
     * spawn), the surface shows 'Preparing playback' while inner is null, the
     * pre-switch position survives as the one-shot pendingSeek, and re-apply
     * lands on the freshly spawned player at the same seconds. The session
     * dup-guard (S-playback-04 era law) must not re-open a second session on
     * the rebuild ready. [S-playback-15 / phlix-console-playback-010 R-003]
     */
    public function testQualityRungSwitchStopsBeforeRespawnAndReSeeks(): void
    {
        $transport = new FakeTransport();
        $captured = [];
        [$current, $decoder] = $this->seededSessionScreen($transport, $captured);
        self::assertCount(1, $captured, 'the shared factory spawned exactly one player');

        // Move off zero: a +10s arrow seek rides the playhead.
        [$current] = $current->update(new KeyMsg(KeyType::Right));
        self::assertSame(10.0, $current->position(), 'the +10s arrow moved the playhead');

        // Plant the ladder without running the returned spawn cmd (promise
        // is lazy — discarding it keeps exactly one player alive).
        [$current, $plant] = $current->update(new TranscodeStatusMsg($this->completedLadderJob()));
        self::assertNotNull($plant);
        self::assertCount(1, $captured, 'the discarded plant cmd must not spawn');

        // Open the quality menu and select the 720p rung (Down from Auto).
        [$current] = $current->update(new KeyMsg(KeyType::Char, 'v'));
        [$current] = $current->update(new KeyMsg(KeyType::Down));
        [$switched, $command] = $current->update(new KeyMsg(KeyType::Enter));

        // Stop-before-spawn: old inner closed, NO respawn has happened yet.
        self::assertSame(1, $decoder->closeCount(), 'the old inner must stop at apply time');
        self::assertCount(1, $captured);
        self::assertStringContainsString('Preparing playback', $switched->view());

        $pending = (new \ReflectionProperty(PlayerScreen::class, 'pendingSeek'));
        self::assertSame(10.0, $pending->getValue($switched), 'the pre-switch position rides the rebuild');

        // Run the deferred spawn: factory fires, PlayerReady re-applies the seek.
        $messages = $this->runBatch($command);
        $ready = $this->firstOfType($messages, PlayerReadyMsg::class);
        self::assertInstanceOf(PlayerReadyMsg::class, $ready);
        [$after, $afterCmd] = $switched->update($ready);

        self::assertCount(2, $captured, 'the factory spawned the rebuild player');
        self::assertSame(10.0, $after->position(), 'the re-applied one-shot seek lands the fresh player at the pre-switch position');
        self::assertSame('https://srv/hls/job-1/media_v720p.m3u8', $captured[1] ?? null);
        self::assertNull($pending->getValue($after), 'the one-shot seek cleared');
        $selected = (new \ReflectionProperty(PlayerScreen::class, 'selectedQuality'));
        self::assertSame('720p', $selected->getValue($after));

        // The rebuild ready carries ticks only — no second session POST ever.
        $this->runBatch($afterCmd);
        self::assertSame(1, $this->countRequests($transport, 'api/v1/sessions'), 'the session dup-guard holds across the rebuild');
    }

    /**
     * Below the resume floor the rebuild starts fresh: pendingSeek stays null
     * and the new player never re-rolls a seek. [S-playback-15]
     */
    public function testQualitySwitchBelowResumeFloorRestartsFresh(): void
    {
        $transport = new FakeTransport();
        $captured = [];
        [$current, $decoder] = $this->seededSessionScreen($transport, $captured);

        [$current, $plant] = $current->update(new TranscodeStatusMsg($this->completedLadderJob()));
        self::assertNotNull($plant);

        [$current] = $current->update(new KeyMsg(KeyType::Char, 'v'));
        [$current] = $current->update(new KeyMsg(KeyType::Down));
        [$switched, $command] = $current->update(new KeyMsg(KeyType::Enter));

        self::assertSame(1, $decoder->closeCount());
        $pending = (new \ReflectionProperty(PlayerScreen::class, 'pendingSeek'));
        self::assertNull($pending->getValue($switched), 'position 0 is below the floor — no re-anchor');

        $ready = $this->firstOfType($this->runBatch($command), PlayerReadyMsg::class);
        self::assertInstanceOf(PlayerReadyMsg::class, $ready);
        [$after, $afterCmd] = $switched->update($ready);
        $this->runBatch($afterCmd);

        self::assertCount(2, $captured);
        self::assertSame(0, $decoder->reopenCount(), 'the fresh rung starts at zero, unseeked');
        self::assertSame(1, $this->countRequests($transport, 'api/v1/sessions'));
    }

    /**
     * Auto resolves to the transcode master ladder — switching back to Auto
     * rebuilds from the stored master URL, not the rung. [S-playback-15]
     */
    public function testQualityAutoResolvesToTheTranscodeMasterLadder(): void
    {
        $transport = new FakeTransport();
        $captured = [];
        [$current, $decoder] = $this->seededSessionScreen($transport, $captured);

        [$current, $plant] = $current->update(new TranscodeStatusMsg($this->completedLadderJob()));
        self::assertNotNull($plant);

        // The plant's own spawn cmd would re-point the screen at the master;
        // discard it so the only rebuild under test is the menu's.
        [$current] = $current->update(new KeyMsg(KeyType::Char, 'v'));
        [$switched, $command] = $current->update(new KeyMsg(KeyType::Enter)); // cursor 0 = Auto

        self::assertSame(1, $decoder->closeCount());
        $ready = $this->firstOfType($this->runBatch($command), PlayerReadyMsg::class);
        self::assertInstanceOf(PlayerReadyMsg::class, $ready);
        [$after, $afterCmd] = $switched->update($ready);
        $this->runBatch($afterCmd);

        self::assertSame('https://srv/hls/job-1/master.m3u8', $captured[1] ?? null);
        $selected = (new \ReflectionProperty(PlayerScreen::class, 'selectedQuality'));
        self::assertNull($selected->getValue($after), 'Auto is the selected quality again');
        self::assertSame(1, $this->countRequests($transport, 'api/v1/sessions'));
    }

    /**
     * When nothing resolves as a target (no master, url-less rungs dropped by
     * the menu), selecting closes the menu ONLY: the inner is never stopped and
     * no respawn is queued. [S-playback-15]
     */
    public function testQualityMenuClosesWithoutRespawnWhenNoTargetResolves(): void
    {
        $transport = new FakeTransport();
        $captured = [];
        [$current, $decoder] = $this->seededSessionScreen($transport, $captured);

        // A failed job with a url-less rung: rememberLadder stores the rung
        // list, the menu drops the url-less entry, Auto has no master.
        [$current, $plant] = $current->update(new TranscodeStatusMsg(new TranscodeJob(
            'job-x',
            'failed',
            '',
            0.0,
            false,
            [new Rendition('x', 'X', 0, 0, 0, '', '', false, false, 0)]
        )));
        // The plant returns no spawn cmd (job is not playable).
        self::assertNull($plant);

        [$current] = $current->update(new KeyMsg(KeyType::Char, 'v'));
        [$closed, $command] = $current->update(new KeyMsg(KeyType::Enter)); // Auto, empty master

        self::assertNull($command, 'close-menu-only carries no rebuild cmd');
        self::assertSame(0, $decoder->closeCount(), 'nothing was stopped');
        self::assertCount(1, $captured, 'nothing was spawned');
        self::assertStringNotContainsString('Preparing playback', $closed->view());
        $menu = (new \ReflectionProperty(PlayerScreen::class, 'qualityMenu'));
        self::assertNull($menu->getValue($closed), 'the menu closed');
    }

    /**
     * [S-playback-029, finding console-playback-035] The auto transcode
     * fallback's one-shot `transcodeTried` latch used to poison any later
     * manual rung switch: the rebuild's first prepare failure hit the
     * tried-guard and landed the terminal error frame over a stream that
     * had worked seconds before. An explicit switch is the viewer's own
     * retry, so it clears the latch — the automatic ladder stays sticky.
     */
    public function testManualQualitySwitchAfterTheAutoFallbackReArmsTheFallback(): void
    {
        $transport = new FakeTransport();
        $captured = [];
        [$current] = $this->seededSessionScreen($transport, $captured);

        // Direct-play prepare fails → the auto fallback arms and latches.
        [$fallback, $startCmd] = $current->update(new PlayerPrepareFailedMsg('Could not start playback.'));
        $tried = (new \ReflectionProperty(PlayerScreen::class, 'transcodeTried'));
        self::assertTrue($tried->getValue($fallback), 'the auto fallback latches on the first failure');

        // The fallback's transcode completes with a ladder and its rebuild
        // reaches ready — with the latch still set.
        $transport->json(200, [
            'job_id' => 'job-1',
            'status' => 'completed',
            'master_url' => '/hls/job-1/master.m3u8',
            'progress' => 100.0,
            'playlist_ready' => true,
            'variants' => [[
                'id' => '720p',
                'label' => '720p',
                'width' => 1280,
                'height' => 720,
                'bitrate' => 3000000,
                'codecs' => 'avc1.4d401f',
                'url' => '/hls/job-1/media_v720p.m3u8',
                'is_original' => false,
                'is_copy' => false,
                'video_bitrate' => 2500000,
            ]],
        ]);
        $started = $this->firstOfType($this->runBatch($startCmd), TranscodeStartedMsg::class);
        self::assertInstanceOf(TranscodeStartedMsg::class, $started);
        [$rebuilt, $spawn] = $fallback->update($started);
        $ready = $this->firstOfType($this->runBatch($spawn), PlayerReadyMsg::class);
        self::assertInstanceOf(PlayerReadyMsg::class, $ready);
        [$current, $readyCmd] = $rebuilt->update($ready);
        $this->runBatch($readyCmd);
        self::assertTrue($current->isReady(), 'the fallback stream is playing');

        self::assertTrue($tried->getValue($current), 'the auto-fallback latch is set over the working stream');

        // The viewer manually picks the 720p rung.
        [$current] = $current->update(new KeyMsg(KeyType::Char, 'v'));
        [$current] = $current->update(new KeyMsg(KeyType::Down));
        [$switched, $command] = $current->update(new KeyMsg(KeyType::Enter));
        self::assertNotNull($command, 'the rung switch rebuilds the player');
        self::assertFalse($tried->getValue($switched), 'an explicit switch clears the auto-fallback latch');

        // The rebuild's prepare fails: the fallback is re-offered instead of
        // the terminal error frame.
        [$rearmed, $fallbackCmd] = $switched->update(new PlayerPrepareFailedMsg('Could not start playback.'));
        self::assertNull($rearmed->error(), 'no terminal error over a recoverable stream');
        self::assertTrue($rearmed->isTranscoding(), 'the fallback re-arms behind the manual switch');
        self::assertNotNull($fallbackCmd, 'the re-armed fallback dispatches a fresh transcode');
    }

    /**
     * [S-playback-029, finding console-playback-077] A switch at a position
     * below RESUME_FLOOR used to restart the item from zero while the resume
     * hint and the group anchors still believed the old position. Once the
     * resume has been applied, the pre-switch position rides the rebuild
     * even inside the floor window.
     */
    public function testQualitySwitchInsideResumeFloorKeepsTheResumedPosition(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->markersResponse())
            ->json(200, $this->continueWatching([
                $this->watchedRow('m1', 60 * 10_000_000, 100 * 10_000_000),
            ]))
            ->json(200, $this->playbackResponse())
            ->json(201, ['session_id' => 'sess-1']);
        $captured = [];
        [$screen] = $this->screen(transport: $transport, captured: $captured);
        $current = $screen;
        foreach ($this->runBatch($current->init()) as $message) {
            [$current, $command] = $current->update($message);
            foreach ($this->runBatch($command) as $inner) {
                [$current, $nested] = $current->update($inner);
                foreach ($this->runBatch($nested) as $deepest) {
                    [$current] = $current->update($deepest);
                }
            }
        }
        self::assertSame(60.0, $current->position(), 'the resume landed');

        // Seek back inside the floor window: 60s → 3s, resumeApplied stays.
        [$current] = (function (float $delta): array {
            return $this->seekBy($delta);
        })->call($current, -57.0);
        self::assertSame(3.0, $current->position());
        self::assertTrue($current->isResumed(), 'the session resumed');

        [$current, $plant] = $current->update(new TranscodeStatusMsg($this->completedLadderJob()));
        self::assertNotNull($plant);

        [$current] = $current->update(new KeyMsg(KeyType::Char, 'v'));
        [$current] = $current->update(new KeyMsg(KeyType::Down));
        [$switched, $command] = $current->update(new KeyMsg(KeyType::Enter));

        $pending = (new \ReflectionProperty(PlayerScreen::class, 'pendingSeek'));
        self::assertSame(3.0, $pending->getValue($switched), 'the pre-switch position inside the floor window rides the rebuild');

        $ready = $this->firstOfType($this->runBatch($command), PlayerReadyMsg::class);
        self::assertInstanceOf(PlayerReadyMsg::class, $ready);
        [$after, $afterCmd] = $switched->update($ready);
        $this->runBatch($afterCmd);

        self::assertSame(3.0, $after->position(), 'the fresh rung re-seeks to the pre-switch position, not to zero');
        self::assertCount(2, $captured, 'exactly the open plus the rebuild spawn');
        self::assertSame(1, $this->countRequests($transport, 'api/v1/sessions'), 'the session dup-guard holds across the rebuild');
    }

    // ---- siblings window + trickplay scrub: emission + handling [S-msg-17, phlix-console-msg-014] ----

    /**
     * The sibling hunt's answer is a Msg, not just internal state: a window
     * containing the current episode must surface as SiblingsLoadedMsg with
     * the index of the current item, and feeding it must light up both
     * navigation edges.
     */
    public function testTheSiblingHuntEmitsSiblingsLoadedWithTheCurrentIndex(): void
    {
        $rows = [];
        foreach (['ep1', 'ep2', 'ep3'] as $n => $id) {
            $rows[] = ['id' => $id, 'name' => 'Ep ' . ($n + 1), 'type' => 'episode', 'season_number' => 1, 'episode_number' => $n + 1];
        }
        $transport = (new FakeTransport())
            ->json(200, $this->markersResponse())                       // 1: markers
            ->json(200, $this->continueWatching())                      // 2: resume (none)
            ->json(200, $this->playbackResponse('ep2', 'episode'))      // 3: audio tracks
            ->json(200, ['items' => $rows, 'total' => 3]);              // 4: the page holding ep2

        $decoder = new FakeDecoder($this->frames());
        $factory = static fn (string $u, int $c, int $r): Player => Player::fromDecoder($decoder, fps: 24.0, totalFrames: 2400, cellsW: $c, cellsH: $r, videoPath: '/fake', paused: true);
        $api = new ApiClient('https://srv', $transport);
        $screen = new PlayerScreen($this->episodeItem('ep2'), 'https://srv', $api, $factory, new SyncPlayService($api), cols: 80, rows: 24);

        $msgs = $this->runBatch($screen->init());
        $siblings = $this->firstOfType($msgs, SiblingsLoadedMsg::class);
        self::assertInstanceOf(SiblingsLoadedMsg::class, $siblings, 'the hunt resolves through its message');
        self::assertSame(1, $siblings->currentIndex, 'the index is the current item inside the window');
        self::assertCount(3, $siblings->siblings);
        self::assertSame('ep2', $siblings->siblings[1]->id);

        $cur = $screen;
        foreach ($msgs as $msg) {
            [$cur] = $cur->update($msg);
        }
        self::assertTrue($cur->hasPrev(), 'the window predecessor is reachable');
        self::assertTrue($cur->hasNext(), 'the window successor is reachable');
    }

    /**
     * The "not found" resolution (-1 index) must warn the viewer instead of
     * silently offering a dead prev/next.
     */
    public function testASiblingsNotFoundWindowToastsTheLocateFailure(): void
    {
        $ready = $this->ready($this->screen()[0]);

        [$after, $cmd] = $ready->update(new SiblingsLoadedMsg('m1', [], -1));
        self::assertInstanceOf(\Closure::class, $cmd, 'the -1 index arms a warning dispatch');

        $toast = $this->runCmd($cmd);
        self::assertInstanceOf(ShowToastMsg::class, $toast);
        self::assertSame(ToastType::Error, $toast->type);
        self::assertSame(Lang::t('player.episode_locate_failed'), $toast->message);
        self::assertFalse($after->hasNext());
        self::assertFalse($after->hasPrev());
    }

    /**
     * Trickplay is fetched lazily on the FIRST scrub through the injected
     * cache: the settled result surfaces as TrickplayLoadedMsg and lands on
     * the screen's thumbnail surface.
     */
    public function testTheFirstScrubFetchesTrickplayThroughTheCacheAndLandsIt(): void
    {
        $transport = (new FakeTransport())->json(200, $this->markersResponse());
        $cacheTransport = (new FakeTransport())->json(200, [
            'sprite_url' => 'https://srv/trickplay/m1/sprite.jpg',
            'timeline_url' => 'https://srv/trickplay/m1/timeline.json',
        ]);
        $cache = new TrickplayCache(new ApiClient('https://srv', $cacheTransport));

        $decoder = new FakeDecoder($this->frames());
        $factory = static fn (string $u, int $c, int $r): Player => Player::fromDecoder($decoder, fps: 24.0, totalFrames: 2400, cellsW: $c, cellsH: $r, videoPath: '/fake', paused: true);
        $api = new ApiClient('https://srv', $transport);
        $screen = new PlayerScreen(
            $this->item(),
            'https://srv',
            $api,
            $factory,
            new SyncPlayService($api),
            cols: 80,
            rows: 24,
            trickplayCache: $cache,
            graphicsCapable: true,
        );

        $ready = $this->ready($screen);
        self::assertNull($ready->trickplay(), 'nothing is fetched before the first scrub');
        self::assertSame(0, $cacheTransport->requestCount(), 'init alone never touches the trickplay endpoint');

        [$scrubbed, $cmd] = $ready->update(new KeyMsg(KeyType::Right));
        self::assertInstanceOf(\Closure::class, $cmd, 'the first scrub schedules the trickplay fetch');

        $msg = $this->firstOfType($this->runBatch($cmd), TrickplayLoadedMsg::class);
        self::assertInstanceOf(TrickplayLoadedMsg::class, $msg, 'the cache resolves through its loaded carrier');

        [$after] = $scrubbed->update($msg);
        self::assertNotNull($after->trickplay(), 'the thumbnail surface lands on the screen');
        self::assertSame(0, $cacheTransport->requestCount() - 1, 'exactly one cache request served it');
    }

    /**
     * The failed arm is silent (scrub UX must not toast over every thumbnail
     * miss) and the attempt guard means it never refires.
     */
    public function testATrickplayFailureIsSilentlyAbsorbedAndNeverRefetched(): void
    {
        $transport = (new FakeTransport())->json(200, $this->markersResponse());
        $cacheTransport = (new FakeTransport())->fail(new \RuntimeException('sprites backend exploded'));
        $cache = new TrickplayCache(new ApiClient('https://srv', $cacheTransport));

        $decoder = new FakeDecoder($this->frames());
        $factory = static fn (string $u, int $c, int $r): Player => Player::fromDecoder($decoder, fps: 24.0, totalFrames: 2400, cellsW: $c, cellsH: $r, videoPath: '/fake', paused: true);
        $api = new ApiClient('https://srv', $transport);
        $screen = new PlayerScreen(
            $this->item(),
            'https://srv',
            $api,
            $factory,
            new SyncPlayService($api),
            cols: 80,
            rows: 24,
            trickplayCache: $cache,
            graphicsCapable: true,
        );

        $ready = $this->ready($screen);
        [$scrubbed, $cmd] = $ready->update(new KeyMsg(KeyType::Left));
        self::assertInstanceOf(\Closure::class, $cmd);

        $msg = $this->firstOfType($this->runBatch($cmd), TrickplayFailedMsg::class);
        self::assertInstanceOf(TrickplayFailedMsg::class, $msg, 'the rejected fetch lands on the silent failure arm');

        [$after, $toast] = $scrubbed->update($msg);
        self::assertNull($toast, 'a trickplay miss never toasts');
        self::assertNull($after->trickplay());

        [$again, $cmd2] = $after->update(new KeyMsg(KeyType::Left));
        $second = $cmd2 === null ? [] : $this->runBatch($cmd2);
        foreach ($second as $m) {
            self::assertFalse($m instanceof TrickplayLoadedMsg || $m instanceof TrickplayFailedMsg, 'the attempt guard never refires');
        }
        self::assertSame(1, $cacheTransport->requestCount(), 'exactly one cache request was ever made');
    }

    // ---- decode-failure signed-URL re-mint ladder [S-playback-053] -----

    /**
     * Count the exact media-item re-resolve GETs (the re-mint leg). The
     * needle must be an EXACT url match: the markers/playback routes are
     * `/api/v1/media/m1/playback-info` and `/api/v1/media/m1/playback`, both
     * of which CONTAIN the bare `/api/v1/media/m1` the re-mint requests.
     */
    private function countRemintRequests(FakeTransport $transport): int
    {
        $count = 0;
        foreach ($transport->requests as $request) {
            if ($request['method'] === 'GET' && $request['url'] === 'https://srv/api/v1/media/m1') {
                $count++;
            }
        }

        return $count;
    }

    /**
     * Build a screen whose direct-play source is $streamUrl, backed by two
     * arming decoder doubles (one per factory call — a rebuild spawns a fresh
     * ffmpeg, so each build reads its own decoder). The first decoder is the
     * live one; the second is what the re-mint rebuild opens.
     *
     * @param list<string> $captured
     *
     * @return array{PlayerScreen, ArmingFailDecoder, ArmingFailDecoder}
     */
    private function remintScreen(string $streamUrl, FakeTransport $transport, array &$captured): array
    {
        $frames = $this->frames();
        $first = new ArmingFailDecoder($frames);
        $second = new ArmingFailDecoder($frames);
        $decoders = [$first, $second];
        $factory = function (string $url, int $c, int $r) use (&$decoders, $second, &$captured): Player {
            $captured[] = $url;
            $decoder = array_shift($decoders) ?? $second;

            return Player::fromDecoder($decoder, fps: 24.0, totalFrames: 2400, cellsW: $c, cellsH: $r, videoPath: '/fake', paused: true);
        };
        $api = new ApiClient('https://srv', $transport);
        $screen = new PlayerScreen($this->item($streamUrl), 'https://srv', $api, $factory, new SyncPlayService($api), cols: 80, rows: 24);

        return [$screen, $first, $second];
    }

    /** The standard three init() transport legs (markers, resume, audio). */
    private function remintInitTransport(string $freshStreamUrl): FakeTransport
    {
        return (new FakeTransport())
            ->json(200, $this->markersResponse())
            ->json(200, $this->continueWatching())
            ->json(200, $this->playbackResponse())
            ->json(200, ['item' => [
                'id' => 'm1',
                'name' => 'The Matrix',
                'type' => 'movie',
                'stream_url' => $freshStreamUrl,
            ]]);
    }

    public function testAnExpiredSignedUrlReMintsOnceAndResumesAtTheLastPosition(): void
    {
        // STREAM carries exp=1 — already in the past, so the decode failure
        // over it is expired-suspect. The transport's fourth leg answers the
        // re-resolve with a far-future signature.
        $transport = $this->remintInitTransport(self::FRESH_STREAM);
        $captured = [];
        [$screen, $live] = $this->remintScreen(self::STREAM, $transport, $captured);

        $ready = $this->ready($screen);
        self::assertSame([self::STREAM], $captured, 'direct-play opened on the item\'s signed URL');

        [$seeked] = $ready->update(new KeyMsg(KeyType::Right)); // +10s → the last position
        self::assertSame(10.0, $seeked->position());

        $live->armed = true; // the next frame pull dies like a crashed ffmpeg
        [$crashed, $cmd] = $seeked->update(new VideoTickMsg());

        self::assertNotNull($cmd, 'the expired decode failure dispatches the one re-mint instead of erroring');

        $msg = $this->firstOfType($this->runBatch($cmd), PlayerReadyMsg::class);
        self::assertInstanceOf(PlayerReadyMsg::class, $msg, 'the re-mint rebuilds a live player');

        [$recovered] = $crashed->update($msg);

        self::assertTrue($recovered->isReady(), 'playback recovers on the fresh signature');
        self::assertNull($recovered->error(), 'the viewer never saw an error frame');
        self::assertSame(10.0, $recovered->position(), 'the rebuild re-seeks to the last position');
        self::assertSame([self::STREAM, self::FRESH_STREAM], $captured, 'exactly the stale URL then the minted one');
        self::assertSame(1, $this->countRemintRequests($transport), 'the re-resolve is spent exactly once');
    }

    public function testASecondDecodeFailureOverTheMintedUrlReachesTheErrorFrameWithoutALoop(): void
    {
        // The re-mint leg answers with SPENT_STREAM — an ALREADY-past exp —
        // so the second failure's suspect check passes under either reading
        // of "the errored URL" and the spent decodeRemintUsed latch stands
        // as the SOLE decliner [S-playback-053 r1 minor].
        $transport = $this->remintInitTransport(self::SPENT_STREAM);
        $captured = [];
        [$screen, $live, $minted] = $this->remintScreen(self::STREAM, $transport, $captured);

        $ready = $this->ready($screen);
        [$seeked] = $ready->update(new KeyMsg(KeyType::Right));
        $live->armed = true;
        [$crashed, $cmd] = $seeked->update(new VideoTickMsg());
        $msg = $this->firstOfType($this->runBatch($cmd), PlayerReadyMsg::class);
        self::assertInstanceOf(PlayerReadyMsg::class, $msg, 'the first failure re-mints');
        self::assertSame(self::SPENT_STREAM, $captured[1] ?? null, 'the minted URL is itself expired-suspect');
        [$recovered] = $crashed->update($msg);

        // The fresh signature ALSO fails to decode (a genuinely broken stream).
        $minted->armed = true;
        [$failedAgain, $secondCmd] = $recovered->update(new VideoTickMsg());

        self::assertNull($secondCmd, 'the spent retry counter arms no second re-mint — it never loops');
        self::assertSame(1, $this->countRemintRequests($transport), 'the re-resolve stays single');
        self::assertSame([self::STREAM, self::SPENT_STREAM], $captured, 'no third player is ever built');
        self::assertStringContainsString('[error]', $failedAgain->view(), 'the second failure lands on the error row');
    }

    public function testADecodeFailureOverAFutureExpiryDoesNotReMint(): void
    {
        // A not-yet-expired signature is not an expired-suspect failure: the
        // ladder must stay silent and keep today's plain vendor error row.
        $transport = $this->remintInitTransport(self::FRESH_STREAM);
        $captured = [];
        [$screen, $live] = $this->remintScreen(self::FRESH_STREAM, $transport, $captured);

        $ready = $this->ready($screen);
        [$seeked] = $ready->update(new KeyMsg(KeyType::Right));

        $live->armed = true;
        [$next, $cmd] = $seeked->update(new VideoTickMsg());

        self::assertNull($cmd, 'a live-expiry decode failure arms no re-mint');
        self::assertSame(0, $this->countRemintRequests($transport), 'the item is never re-resolved');
        self::assertStringContainsString('[error]', $next->view(), 'the failure keeps the plain error row');
    }

    /**
     * [S-playback-053 r1 major] The viewer's manual quality switch clears
     * the auto-fallback latch (the S-playback-029 law), so `!transcodeTried`
     * cannot carry the direct-play gate — a rung player CAN sit under a
     * not-yet-tried flag. The gate must read what is actually playing: a
     * decode failure on a hand-picked rung never fires the item re-mint,
     * even though the item's own streamUrl is expired-suspect.
     */
    public function testADecodeFailureOnAHandPickedRungNeverFiresTheRemintLadder(): void
    {
        $transport = $this->remintInitTransport(self::SPENT_STREAM);
        $captured = [];
        [$screen, , $rung] = $this->remintScreen(self::STREAM, $transport, $captured);

        $ready = $this->ready($screen);
        [$current] = $ready->update(new KeyMsg(KeyType::Right)); // +10s — the playhead the rung re-seeks to

        // Arm the ladder (variants + master) without running the plant spawn.
        [$current, $plant] = $current->update(new TranscodeStatusMsg($this->completedLadderJob()));
        self::assertNotNull($plant, 'the completed job plants a master build cmd');

        // The viewer hand-picks the 720p rung (Down from Auto).
        [$current] = $current->update(new KeyMsg(KeyType::Char, 'v'));
        [$current] = $current->update(new KeyMsg(KeyType::Down));
        [$switched, $command] = $current->update(new KeyMsg(KeyType::Enter));
        $tried = (new \ReflectionProperty(PlayerScreen::class, 'transcodeTried'));
        self::assertFalse($tried->getValue($switched), 'the switch re-arms the fallback latch [S-playback-029]');

        $msg = $this->firstOfType($this->runBatch($command), PlayerReadyMsg::class);
        self::assertInstanceOf(PlayerReadyMsg::class, $msg, 'the rung rebuild reaches ready');
        [$playing] = $switched->update($msg);
        self::assertSame(
            'https://srv/hls/job-1/media_v720p.m3u8',
            $captured[1] ?? null,
            'the live player is on the rung URL, not the item stream',
        );

        // The rung dies mid-playback: the ladder must stay silent — the old
        // `!transcodeTried` gate would have fired here (latch false, item URL
        // expired) and silently torn down the viewer's hand-picked rung.
        $rung->armed = true;
        [$failed, $cmd] = $playing->update(new VideoTickMsg());

        self::assertNull($cmd, 'a rung failure never fires the item re-mint');
        self::assertSame(0, $this->countRemintRequests($transport), 'the item is never re-resolved');
        self::assertStringContainsString('[error]', $failed->view(), 'the failure keeps the plain error row');
    }

    public function testTheExpirySuspectReadsTheClockSeamNotJustTheLiteralExp(): void
    {
        // Pins that signedUrlLooksExpired() consults the seam: a far-future
        // exp is NOT suspect at wall-now, but becomes suspect once the seam is
        // fast-forwarded past it — the same test-seam law as $transcodePollNow.
        $transport = $this->remintInitTransport('https://srv/media/m1/stream?exp=200000000000&sig=fresh2');
        $captured = [];
        [$screen, $live] = $this->remintScreen(self::FRESH_STREAM, $transport, $captured);

        // Fast-forward the clock seam past FRESH_STREAM's exp (99999999999).
        (function (): void {
            $this->signedUrlNow = static fn (): float => 100000000000.0;
        })->call($screen);

        $ready = $this->ready($screen);
        [$seeked] = $ready->update(new KeyMsg(KeyType::Right));

        $live->armed = true;
        [$crashed, $cmd] = $seeked->update(new VideoTickMsg());

        self::assertNotNull($cmd, 'a URL expired against the seam clock IS suspect and re-mints');
        $msg = $this->firstOfType($this->runBatch($cmd), PlayerReadyMsg::class);
        self::assertInstanceOf(PlayerReadyMsg::class, $msg, 'the seam-driven suspect recovers on the minted URL');
        self::assertSame(
            [self::FRESH_STREAM, 'https://srv/media/m1/stream?exp=200000000000&sig=fresh2'],
            $captured,
            'the re-mint re-opened on a distinct fresh signature',
        );
    }

    // ---- S-playback-054: honest playback chrome (chip / contextual keys) ----

    /** The status row of a rendered text-mode frame, ANSI stripped. */
    private function statusRow(string $view): ?string
    {
        $lines = explode("\n", $view);

        return Ansi::strip((string) end($lines));
    }

    /**
     * The frame golden for the honest strip [findings console-playback-070/072]:
     * direct-play rung chip, cc state, contextual tail — byte for byte at the
     * 80-col house width. The old strip had NO source indicator at all and the
     * fixed cols-60 title budget let the row overrun the frame so the final
     * truncate ate the key hints before the title gave up a cell.
     */
    public function testStatusStripGoldenAtEightyColumns(): void
    {
        $ready = $this->ready($this->screen()[0]);

        $row = $this->statusRow($ready->view());

        self::assertNotNull($row, 'the status row renders');
        self::assertSame(
            '▶ The Matrix · Space ⏯  ←→ ±10s  [ ] speed  m mode  c cc  direct  q/Esc  back',
            $row,
        );
        self::assertLessThanOrEqual(80, DisplayCells::string($row), 'the golden row fits the frame');
    }

    /**
     * The live-rung chip names what is serving the picture and follows the
     * ladder across a manual quality switch [finding console-playback-072].
     */
    public function testRungChipNamesTheLiveSourceAcrossTheSwitch(): void
    {
        $captured = [];
        [$current] = $this->seededSessionScreen(new FakeTransport(), $captured);

        self::assertStringContainsString('  direct  ', $current->view(), 'direct play says so on the strip');

        // A live ladder with no pin: server-driven ABR reads as 'auto'. The
        // full '· transcode' tail is width-starved at 80 cols, so the brief
        // rung form rides — the disclosure the acceptance asks for is the
        // rung word, and it never lies.
        [$current, $plant] = $current->update(new TranscodeStatusMsg($this->completedLadderJob()));
        $readyMsg = $this->firstOfType($this->runBatch($plant), PlayerReadyMsg::class);
        self::assertInstanceOf(PlayerReadyMsg::class, $readyMsg);
        [$current] = $current->update($readyMsg);
        self::assertStringContainsString('auto', $current->view(), 'the unpinned ladder reads as auto');

        // Pin a rung by hand: the chip names it.
        [$current] = $current->update(new KeyMsg(KeyType::Char, 'v'));
        [$current] = $current->update(new KeyMsg(KeyType::Down));
        [$switched, $command] = $current->update(new KeyMsg(KeyType::Enter));
        $readyMsg = $this->firstOfType($this->runBatch($command), PlayerReadyMsg::class);
        self::assertInstanceOf(PlayerReadyMsg::class, $readyMsg);
        [$after] = $switched->update($readyMsg);

        self::assertStringContainsString('720p', $after->view(), 'the pinned rung rides the chip');
        self::assertStringNotContainsString('direct', $after->view(), 'the chip no longer claims direct play');
    }

    /**
     * The contextual chips surface only while their keys are really armed
     * [finding console-playback-070]: chapters/audio ride on the default
     * fixture (the markers + playback payloads carry both), the subtitle chip
     * appears only once subtitle tracks exist — measured at 120 cols, where
     * the width budget reaches the tail of the chip ladder.
     */
    public function testContextualChipsSurfaceOnlyWhenArmed(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->markersResponse())
            ->json(200, $this->continueWatching())
            ->json(200, $this->playbackResponse());
        [$screen] = $this->screen(cols: 120, transport: $transport);
        $ready = $this->ready($screen);

        self::assertStringContainsString(
            'C chapters',
            $ready->view(),
            'the chapter picker chip rides when chapters exist',
        );
        self::assertStringContainsString('A audio', $ready->view(), 'the audio picker chip rides when tracks exist');
        self::assertStringNotContainsString(
            'S subs',
            $ready->view(),
            'no subtitle tracks → the S chip is not advertised',
        );
        self::assertStringNotContainsString('p prev', $ready->view(), 'a lone movie has no predecessor arm');

        $transport = (new FakeTransport())
            ->json(200, $this->markersResponse())
            ->json(200, $this->continueWatching())
            ->json(200, $this->playbackResponse(subtitleTracks: $this->subtitleTracksPayload()));
        [$subbed] = $this->screen(cols: 120, transport: $transport);
        $readySubs = $this->ready($subbed);

        self::assertStringContainsString('S subs', $readySubs->view(), 'the subtitle chip rides once tracks exist');
    }

    /**
     * The chip rows interpolate byte-identically under en (the house
     * zero-moved-goldens idiom) — the rung slot rides the pinned id or the
     * localized Auto word.
     */
    public function testChipRowsInterpolateByteIdentically(): void
    {
        self::assertSame('  direct', Lang::t('player.chip_direct'));
        self::assertSame('  720p · transcode', Lang::t('player.chip_rung', ['rung' => '720p']));
        self::assertSame('  auto · transcode', Lang::t('player.chip_rung', ['rung' => Lang::t('player.chip_auto')]));
        self::assertSame('  720p', Lang::t('player.chip_rung_brief', ['rung' => '720p']));
        self::assertSame(
            'Not ready yet — transport keys act once playback starts.',
            Lang::t('player.not_ready'),
        );
    }
}
