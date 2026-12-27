<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Screen;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\ApiError;
use Phlix\Console\Api\Dto\Chapter;
use Phlix\Console\Api\Dto\MediaItem;
use Phlix\Console\Api\Dto\MediaPage;
use Phlix\Console\Api\Dto\PlaybackMarkers;
use Phlix\Console\Api\Dto\Rendition;
use Phlix\Console\Api\Dto\StreamAudioTrack;
use Phlix\Console\Api\Dto\StreamSubtitleTrack;
use Phlix\Console\Api\Dto\SyncPlayGroup;
use Phlix\Console\Api\Dto\SubtitleTrack;
use Phlix\Console\Api\Dto\SyncPlayUser;
use Phlix\Console\Api\Dto\SyncPlayPlaybackCommand;
use Phlix\Console\Api\Dto\TranscodeJob;
use Phlix\Console\Api\Dto\Trickplay;
use Phlix\Console\Api\MediaQuery;
use Phlix\Console\Api\SyncPlay\SyncPlayControlResult;
use Phlix\Console\Api\SyncPlay\SyncPlayService;
use Phlix\Console\Config\Config;
use Phlix\Console\I18n\ExceptionSentences;
use Phlix\Console\I18n\Lang;
use Phlix\Console\I18n\SyncPlayErrors;
use Phlix\Console\Media\RenderCapability;
use Phlix\Console\Media\SiblingsHuntSeed;
use Phlix\Console\Media\TrickplayCache;
use Phlix\Console\Msg\AccessScheduleDeniedMsg;
use Phlix\Console\Msg\AudioTracksLoadedMsg;
use Phlix\Console\Msg\NavigateBackMsg;
use Phlix\Console\Msg\OpenRecommendationsMsg;
use Phlix\Console\Msg\PlayNextMsg;
use Phlix\Console\Msg\PlaybackMarkersLoadedMsg;
use Phlix\Console\Msg\PlaybackPrefsLoadedMsg;
use Phlix\Console\Msg\PlayerPrepareFailedMsg;
use Phlix\Console\Msg\PlayerReadyMsg;
use Phlix\Console\Msg\ProgressTickMsg;
use Phlix\Console\Msg\ResumeInfoMsg;
use Phlix\Console\Msg\SleepTimerFireMsg;
use Phlix\Console\Msg\SleepTimerTickMsg;
use Phlix\Console\Msg\SessionStartedMsg;
use Phlix\Console\Msg\StallProbeMsg;
use Phlix\Console\Msg\StreamLimitExceededMsg;
use Phlix\Console\Msg\SiblingsLoadedMsg;
use Phlix\Console\Msg\ShowToastMsg;
use Phlix\Console\Msg\SubtitleDownloadedMsg;
use Phlix\Console\Msg\SubtitleVttLoadedMsg;
use Phlix\Console\Msg\SyncPlayDisconnectedMsg;
use Phlix\Console\Msg\SyncPlayFailedMsg;
use Phlix\Console\Msg\SyncPlayHostChangedMsg;
use Phlix\Console\Msg\SyncPlayJoinedMsg;
use Phlix\Console\Msg\SyncPlayMemberJoinedMsg;
use Phlix\Console\Msg\SyncPlayMemberLeftMsg;
use Phlix\Console\Msg\SyncPlayNudgeMsg;
use Phlix\Console\Msg\SyncPlayPlaybackCommandMsg;
use Phlix\Console\Msg\SyncPlayGroupsLoadedMsg;
use Phlix\Console\Msg\SyncPlayRoomContextMsg;
use Phlix\Console\Msg\SyncPlayGroupStateMsg;
use Phlix\Console\Msg\TranscodePollMsg;
use Phlix\Console\Msg\TranscodeStartedMsg;
use Phlix\Console\Msg\TranscodeStatusMsg;
use Phlix\Console\Msg\TrickplayFailedMsg;
use Phlix\Console\Msg\TrickplayLoadedMsg;
use Phlix\Console\Msg\UpNextTickMsg;
use Phlix\Console\Ui\AudioTrackList;
use Phlix\Console\Ui\ChapterList;
use Phlix\Console\Ui\Chrome;
use Phlix\Console\Ui\Clock;
use Phlix\Console\Ui\QualityMenu;
use Phlix\Console\Ui\SleepTimer;
use Phlix\Console\Ui\SleepTimerMenu;
use Phlix\Console\Ui\SubtitleTrackList;
use Phlix\Console\Ui\Scrubber;
use Phlix\Console\Ui\SyncPlayModal;
use Phlix\Console\Ui\SyncPlayOverlay;
use Phlix\Console\Ui\DisplayCells;
use Phlix\Console\Ui\Truncate;
use SugarCraft\Async\Backoff;
use SugarCraft\Core\BatchMsg;
use SugarCraft\Core\Cmd;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Model;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Core\SubscriptionCapable;
use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Width;
use SugarCraft\Video\Msg\ResizeRebuildMsg;
use SugarCraft\Video\Msg\TickMsg as VideoTickMsg;
use SugarCraft\Video\Player;
use SugarCraft\Video\Subtitle\WebVtt;
use SugarCraft\Style\Style;
use React\Promise\PromiseInterface;

use function React\Promise\reject;
use function React\Promise\resolve;
use function React\Promise\Timer\sleep;

/**
 * The in-terminal video player — the centrepiece of Phase 4.
 *
 * It hosts a sugar-video {@see Player} (itself a TEA model) and **direct-plays**
 * the item's signed `stream_url` by feeding it straight to ffmpeg: ffmpeg
 * decodes HEVC/MKV/AV1 natively, so the console plays containers the browser
 * cannot and bypasses the server's HLS transcode entirely. The signed URL needs
 * no auth header (it carries its own `?exp=&sig=`), so it is fed verbatim —
 * and "verbatim" is a recorded tradeoff, not an oversight: the vendor channel
 * hands that bearer-bearing URL to the media children as argv, so a local
 * `` `ps` `` can see it for the play duration. The note, why no stdin/file
 * channel exists on this vendor, and what bounds the exposure live at the
 * construction site, {@see self::productionFactory()} [S-playback-060,
 * console-playback-085].
 *
 * The inner player is built off the synchronous path (its probe + decoder spawn
 * happen inside the init Cmd, after "Preparing…" renders) and delivered via
 * {@see PlayerReadyMsg}; playback then auto-starts. The screen pumps the inner
 * player's frames by forwarding its tick to it, intercepts the keys it
 * overrides (Esc/q → back with teardown; ←/→ → time-based ±10s seek), and
 * forwards the rest (Space/[/]/m/digits) to the inner player unchanged.
 *
 * Stable collaborators are readonly; mutable view state is private and copied
 * via clone-mutate (the established screen idiom). The screen is
 * {@see Teardownable} so leaving it — by Esc, or a global Ctrl-C quit — stops
 * the ffmpeg/ffplay subprocesses rather than leaking them.
 */
final class PlayerScreen implements Model, Teardownable, CapturesSlash, Themed, LineAligned
{
    use SubscriptionCapable;
    use ThemedScreen;
    use LoadState;
    use ResolvesUrls;
    use TranslatesAuthErrors;

    /** Rows reserved below the video: caption + scrubber + status line + 1 slack for the inner player's own status line. */
    private const CHROME_ROWS = 4;
    /**
     * The one "nothing to play" sentence. Its catalog mirror (`detail.play_notice`,
     * presentation-prefixed `▶ `) is pinned against this const by
     * tests/I18n/TranslatorTest.php, so the raw copy here no longer silently
     * drifts from the catalog [review console__writer #15 / CU-039].
     */
    public const NO_PLAYABLE_SOURCE = 'This title has no playable source.';
    /**
     * The one "the server could not get this title playable" sentence, shared by
     * the rejected transcode start and a job that reaches `failed` — the two
     * arms of one outcome, phrased once [review console__writer #11 / CU-036].
     */
    public const PREPARE_FAILED = 'Could not prepare this title for playback.';
    /** Jellyfin-style 100ns ticks per second (the server's progress unit). */
    private const TICKS_PER_SECOND = 10_000_000;
    /** Seconds between throttled progress reports. */
    private const PROGRESS_INTERVAL = 10.0;
    /** Below this, a saved position isn't worth resuming from. */
    private const RESUME_FLOOR = 5.0;
    /** Hide the "Resumed from …" hint once the user is this far past the resume point. */
    private const RESUME_HINT_WINDOW = 45.0;
    /** Minimum display cells the status row keeps for the title [S-playback-054]. */
    private const STATUS_TITLE_FLOOR = 8;
    /**
     * Seconds the playhead must stand still (with play requested) before the
     * status row says 'Buffering' [finding console-playback-039,
     * S-playback-032]. ~3s: long enough that a normal seek settle never
     * reads as a stall, short enough that a network wedge announces itself
     * before the viewer reaches for the keyboard.
     */
    private const STALL_THRESHOLD_SECONDS = 3.0;
    /**
     * Seconds between stall-watch samples [finding console-playback-039,
     * S-playback-032]. The frame pump is self-sustaining only while the
     * inner advances, so a stalled stream leaves no ticks to sample; this
     * heartbeat is the clock the watch rides when the pump is dead.
     */
    private const STALL_PROBE_INTERVAL = 1.0;
    /**
     * How far short of the declared duration a frozen playhead may sit and
     * still count as a clean end rather than a stall [finding
     * console-playback-039, S-playback-032]. A real end lands within a frame
     * of the length the stream promised; a mid-playback network wedge stops
     * where its read-ahead buffer drains — tens of seconds short. The
     * tolerance absorbs that one-frame rounding so a finished title never
     * reads as 'Buffering'.
     */
    private const STALL_END_TOLERANCE = 1.0;
    /** Fraction of duration past which a session is considered complete. */
    private const COMPLETE_THRESHOLD = 0.95;

    /**
     * Upper bound on the sequential season pages fetched for the up-next
     * queue (playback-043). 16 pages of 100 covers a 1,600-episode season —
     * past the 1,000-episode catalog the m36 review walked — and keeps the
     * worst-case open at 17 requests (16 pages + 1 successor probe) instead
     * of the 101 an unbounded walk over a long listing allowed.
     */
    private const MAX_SIBLING_PAGES = 16;
    /** Seconds the up-next card counts down before auto-advancing. */
    private const UP_NEXT_COUNTDOWN = 8;
    /** Seconds between transcode-readiness polls. */
    private const TRANSCODE_POLL_INTERVAL = 2.0;
    /**
     * Wall-clock bound on transcode-readiness polling [finding
     * phlix-console-playback-061, S-playback-048]: past it the 'Preparing…'
     * screen gives up through the same withPrepareFailure path a failed job
     * uses, instead of polling forever. 300s clears the server's own stale-job
     * reaper (TranscodeManager::STALE_JOB_MAX_AGE = 120s) with room for a
     * legitimately long encode that keeps reporting progress.
     */
    private const TRANSCODE_POLL_DEADLINE = 300.0;
    /**
     * Hard cap on poll attempts — the belt to {@see TRANSCODE_POLL_DEADLINE}'s
     * braces. The deadline rides a wall clock; if the wall steps backwards
     * mid-poll the counter still ends the chain at the same nominal duration
     * (interval × cap ≈ the deadline). [S-playback-048]
     */
    private const MAX_TRANSCODE_POLL_ATTEMPTS = 150;

    /** [finding phlix-console-playback-029] createSession retries this many attempts in total. */
    private const MAX_SESSION_CREATE_ATTEMPTS = 3;

    /**
     * Base of the session-create retry ladder in seconds (rung 1) — the
     * wait AFTER the first failed POST [finding phlix-console-playback-052,
     * step S-playback-039]. The retry used to re-POST immediately, hammering
     * a server that was already failing; the doubling law is now the vendor
     * sugar-async {@see Backoff} ceiling schedule, the same object both
     * SyncPlay transports ride.
     */
    private const SESSION_CREATE_BACKOFF_BASE_SECONDS = 1.0;

    private ?Player $inner = null;
    private bool $chromeHidden = false;
    private bool $tornDown = false;
    private ?PlaybackMarkers $markers = null;
    /**
     * The scrubber's chapter-starts fingerprint, computed ONCE when the
     * markers load [finding phlix-console-playback-063, S-playback-050]:
     * {@see scrubberLine()} keys its memo on this string instead of
     * re-imploding the starts every tick, so the O(chapters) work rides the
     * marker-set change, not the frame clock.
     */
    private string $chapterFingerprint = '';
    /**
     * How many times the chapter fingerprint has been built — the test seam
     * pinning "once per marker-set change, not per tick" [S-playback-050].
     */
    private int $chapterFingerprintBuilds = 0;
    /**
     * Watch-session state SHARED by reference across every clone of this screen
     * (the {@see $pendingSyncPlayEvents} \ArrayObject idiom): `sessionId` holds
     * the live playback session, or null once it has been retired. The
     * complete/end chain clears it ASYNCHRONOUSLY — a plain model property
     * would not work, because the update loop keeps whichever clone stack was
     * current when the Cmd fired, and the heartbeat / exit report must observe
     * the closure the moment it lands [finding phlix-console-playback-028].
     *
     * @var \ArrayObject<string, ?string>
     */
    private \ArrayObject $watchState;
    /**
     * One-shot notice latches SHARED by reference across every clone of this
     * screen (the {@see $watchState} \ArrayObject idiom): the session-create
     * exhaustion arm of {@see createSessionAttempt()} runs inside a promise
     * rejection closure that captured the construction-time instance, so a
     * plain model property could not throttle its notice episode-wide
     * [finding console-playback-043, S-playback-031].
     *
     * @var \ArrayObject<string, bool>
     */
    private \ArrayObject $noticeLatches;
    /**
     * Set the moment {@see createSessionCmd} is FIRST issued (synchronously, in
     * the same `onReady` that returns the Cmd) — NOT once `sessionId` itself
     * arrives. `sessionId` only lands asynchronously once the `createSession`
     * HTTP round-trip completes (via {@see onSessionStarted}); guarding the
     * "only one session" check on `sessionId` would race a quality switch that
     * lands (a second `onReady`) before that round-trip finishes — `sessionId`
     * would still be null, so a second `createSessionCmd` would fire, the first
     * session id would be overwritten, and the original session would never be
     * `endSession`'d (orphaned server-side). Guarding on this synchronous flag
     * instead makes the "request the session at most once" decision race-free.
     */
    private bool $sessionRequested = false;
    /**
     * The ONE backoff law behind the session-create retry ladder (finding
     * phlix-console-playback-052, step S-playback-039): vendor {@see Backoff}
     * ceiling schedule, no jitter — 1s after the first failure, 2s after the
     * second, replacing the old back-to-back re-POST. The attempt COUNT stays
     * {@see MAX_SESSION_CREATE_ATTEMPTS}; only the wait between rungs is new.
     */
    private readonly Backoff $sessionCreateBackoff;
    /**
     * Delay seam for that ladder: production arms a real loop timer on the
     * process loop; tests inject a scripted sleeper that records the rung and
     * settles at once, so the timing pins are stated numbers and never spend
     * wall clock (the {@see $transcodePollNow} seam idiom in this class).
     *
     * @var \Closure(float): PromiseInterface<mixed>
     */
    private readonly \Closure $sessionRetryDelay;
    /**
     * True once completeSession has been sent for the current playback run —
     * deliberately NOT cleared by onReady rebuilds, so a quality switch past
     * the completion threshold cannot re-fire complete/end [finding
     * phlix-console-playback-026].
     */
    private bool $completeSent = false;
    private ?float $resumeSeconds = null;
    private bool $resumeApplied = false;
    /**
     * The season's episodes (the up-next queue), or null for a non-episode / no queue.
     *
     * @var list<MediaItem>|null
     */
    private ?array $siblings = null;
    private int $currentIndex = -1;
    /**
     * Where the located sibling window sits inside the season paging — the
     * page offset the hunt resolved on plus the current episode's index
     * within that page. Null/unset until a hunt locates the episode. An
     * advance folds these into a {@see SiblingsHuntSeed} so the next
     * player's hunt starts at the neighbour's slot instead of walking from
     * zero [S-playback-022, finding console-playback-028].
     */
    private ?int $siblingPageOffset = null;
    private int $siblingIndexOnPage = -1;
    /**
     * The positional memo the leaving player handed this screen through
     * PlayNextMsg, or null when this playback run started without one (an
     * open from a browse screen, or a leaving player with no located
     * window). Seeds the FIRST sibling hunt's start offset — consumed and
     * cleared there, so a later re-hunt never replays a stale position
     * [S-playback-022].
     */
    private ?SiblingsHuntSeed $siblingHuntSeed;
    /** Remaining seconds on the end-of-episode up-next countdown, or null when inactive. */
    private ?int $upNext = null;
    /** The parsed caption track, once fetched (null = none / not yet loaded). */
    private ?\SugarCraft\Video\Subtitle\WebVtt $captions = null;
    private bool $captionsOn = false;
    /** True once a caption fetch has been kicked off (so `c` doesn't refetch). */
    private bool $captionsFetched = false;
    /** Transcode fallback (when direct-play fails): tried once, the job id + progress. */
    private bool $transcodeTried = false;
    private bool $transcoding = false;
    private ?string $transcodeJob = null;
    private ?float $transcodeProgress = null;
    /**
     * Polls issued for the current transcode fallback run — the attempt
     * counter of the deadline, armed when polling starts and bumped by every
     * {@see onTranscodePoll()} [finding phlix-console-playback-061,
     * S-playback-048].
     */
    private int $transcodePollAttempts = 0;
    /**
     * Wall-clock (seconds) bound on the poll chain, or null while no polling
     * is armed. Set ONCE when polling starts — each status response never
     * extends it — so a job that keeps reporting progress cannot stretch
     * 'Preparing…' forever [S-playback-048].
     */
    private ?float $transcodePollDeadline = null;
    /**
     * Clock seam for the deadline: production reads {@see \microtime()},
     * tests fast-forward past the deadline (the DownloadService now-seam
     * idiom) [S-playback-048].
     *
     * @var \Closure(): float
     */
    private \Closure $transcodePollNow;
    /**
     * One-shot latch of the decode-failure re-mint ladder [finding
     * console-playback-069, S-playback-053]: true once a mid-playback decode
     * failure over an expired-suspect signed URL has spent its single
     * re-resolve. The retry counter never loops — the SECOND failure lands on
     * the plain error path. Cleared only by {@see retryPrepare()} (the
     * viewer's explicit re-prepare); a new playback run starts a new screen,
     * so advanceTo is fresh by construction.
     */
    private bool $decodeRemintUsed = false;
    /**
     * The URL the live inner player was built from when it is NOT the item's
     * own direct-play stream URL — recorded at every surviving build-dispatch
     * site (the two transcode master builds and the quality switch). null
     * means "the item's signed `streamUrl()`": the only build not routed
     * through a clone is `init()`'s first prepare, and `retryPrepare()`
     * returns the screen to that state by clearing this back to null. The
     * decode-failure re-mint gates on it — `transcodeTried` alone cannot
     * carry the gate, because {@see applyQualitySelection()} deliberately
     * clears that latch [S-playback-029, finding console-playback-035] and a
     * rung player would otherwise suspect-check (and cure through) the wrong
     * URL [S-playback-053 r1 major].
     */
    private ?string $playedUrl = null;
    /**
     * Clock seam for the signed-URL expiry suspect check: production reads
     * wall time, tests pin it (the {@see $transcodePollNow} seam idiom)
     * [finding console-playback-069, S-playback-053].
     *
     * @var \Closure(): float
     */
    private \Closure $signedUrlNow;
    /**
     * Playhead position at the last observed advance — the anchor the stall
     * watch compares the CURRENT position against [finding
     * console-playback-039, S-playback-032]. Null while the watch is parked
     * (paused player, clean end of stream, or no inner yet): the next
     * sample re-anchors instead of accusing the wait.
     */
    private ?float $stallAnchorPosition = null;
    /**
     * Wall-clock seconds behind {@see $stallAnchorPosition} — where the
     * frozen playhead was last seen moving [finding console-playback-039,
     * S-playback-032].
     */
    private ?float $stallAnchorTime = null;
    /**
     * The stall verdict surfaced to the status row: true from the moment
     * the playhead has stood still for {@see STALL_THRESHOLD_SECONDS} with
     * play requested, until the next observed advance [finding
     * console-playback-039, S-playback-032].
     */
    private bool $stallBuffering = false;
    /**
     * Clock seam for the stall watch: production reads wall time, tests
     * fast-forward it (the {@see $transcodePollNow} seam idiom) [finding
     * console-playback-039, S-playback-032].
     *
     * @var \Closure(): float
     */
    private \Closure $stallNow;
    /**
     * Single-slot "a probe tick is in flight" latch SHARED by reference
     * across every clone of this screen (the {@see $watchState}
     * \ArrayObject idiom): the frame-pump rebuilds each run their own
     * onReady, and a second concurrent chain would double-sample the watch.
     * Set when a probe is armed, cleared by the probe handler that consumes
     * it; the central tornDown guard ends the chain without a clear — the
     * screen is dead and nothing re-arms after it.
     *
     * @var \ArrayObject<int, bool>
     */
    private \ArrayObject $stallProbePending;
    /**
     * The first prepare-failure sentence that armed the transcode fallback.
     * Rendered alongside the fallback state, and folded ahead of the final
     * error when the fallback also fails, so the specific codec/fault reason
     * is never hidden behind the generic transcode wording
     * [review phlix-console-playback-061].
     */
    private ?string $prepareFailureReason = null;
    /**
     * True ONLY on the retryable error frame — the terminal prepare failure
     * [S-playback-036 r1 major]. The error frame is ALSO the access-schedule /
     * stream-limit denial frame (S-playback-003), and a denial is a deliberate
     * server refusal: retrying it would re-earn exactly what
     * {@see createSessionCmd()}'s law refuses ("retrying a deliberate refusal
     * would only re-earn it") and re-enact the harm S-playback-003 was filed
     * for, this time with the viewer holding 'r'. Both the 'r' arm and the
     * hint row therefore key off this error CLASS, never off
     * `$error !== null` alone.
     */
    private bool $retryableError = false;
    /**
     * The ABR ladder rungs the active transcode exposes (highest-first), or []
     * for a direct-played / legacy item with no per-rung choice.
     *
     * Populated ONLY from a {@see TranscodeJob}'s `variants` (see
     * {@see rememberLadder}). The server also exposes a pre-flight ladder
     * preview on `GET /api/v1/media/{id}/playback-info`, but the console does
     * NOT fetch or wire it in: every rung in that preview has a `null` `url`
     * (no job exists yet, so there's nothing to pin to), so it cannot drive an
     * actual quality switch and would only add unusable placeholder rows before
     * direct-play has even been attempted. The picker only becomes meaningful
     * once a real transcode job exists and hands back signed per-variant
     * playlist URLs — a deliberate scope decision, not an oversight.
     *
     * @var list<Rendition>
     */
    private array $variants = [];
    /** The signed master (multi-variant) playlist URL — the target for the "Auto" pin. */
    private ?string $transcodeMasterUrl = null;
    /** The pinned rendition id, or null for "Auto" (server-driven ABR / the master). */
    private ?string $selectedQuality = null;
    /** The open quality picker overlay, or null when closed. */
    private ?QualityMenu $qualityMenu = null;
    /** The available audio tracks from playback-info. */
    /** @var list<StreamAudioTrack> */
    private array $audioTracks = [];
    /** The available subtitle tracks from playback-info. */
    /** @var list<StreamSubtitleTrack> */
    private array $subtitleTracks = [];
    /**
     * The picked subtitle track id, or null for "Off". Read back by
     * {@see fetchCaptionsCmd()} (selection-aware re-fetch) and by the overlay
     * pre-highlight — never write-only (finding phlix-console-playback-005).
     */
    private ?string $selectedSubtitleTrack = null;
    /**
     * The server playback preferences (subtitle_mode + preferred languages),
     * or null until the settings round-trip settles [S-console-once-24].
     *
     * @var array<string,string|null>|null
     */
    private ?array $playbackPrefs = null;
    /** True once the start-of-playback caption policy has been evaluated. */
    private bool $captionPolicyDecided = false;
    /** The open audio track picker overlay, or null when closed. */
    private ?AudioTrackList $audioTrackMenu = null;
    /** The open subtitle track picker overlay, or null when closed. */
    private ?SubtitleTrackList $subtitleTrackMenu = null;
    /** The open chapter picker overlay, or null when closed. */
    private ?ChapterList $chapterMenu = null;
    /** A one-shot seek (seconds) to re-apply once a quality-switch rebuild becomes ready. */
    private ?float $pendingSeek = null;
    /**
     * True when a WindowSizeMsg arrived while the player was still preparing
     * (inner null); onReady replays the CURRENT geometry to the spawn so the
     * deferred resize is not lost (finding phlix-console-playback-039).
     */
    private bool $deferredResize = false;
    /**
     * Latched by the FIRST transport keypress the not-ready gate swallows
     * [finding console-playback-071, S-playback-054]: inert-and-silent keys
     * during the resolve/transcode wait read as a dead client, so the
     * preparing frame answers the first ignored press with a one-line
     * 'not ready yet' row. `onReady` clears the latch, so every preparing
     * phase (initial open, quality switch, re-mint) gets its own answer.
     */
    private bool $notReadyHint = false;
    /** The SyncPlay service for group playback sync. */
    private SyncPlayService $syncPlayService;
    /** The open SyncPlay modal, or null when closed. */
    private ?SyncPlayModal $syncPlayModal = null;
    /** The current SyncPlay room name for overlay display, or null when not in a room. */
    private ?string $syncPlayRoomName = null;
    /** The current SyncPlay member count for overlay display. */
    private int $syncPlayMemberCount = 0;
    /** The current SyncPlay sync status for overlay display. */
    private string $syncPlayStatus = '';
    /** Queue/typing room-context line for the SyncPlay overlay, null when empty [finding phlix-console-once-034]. */
    private ?string $syncPlayOverlayInfo = null;
    /** The latest room chat line for the SyncPlay overlay, null when none. */
    private ?string $syncPlayOverlayChat = null;
    /**
     * True while the watch group is terminally degraded — the reconnect ladder
     * gave up and the membership is gone for good until the viewer re-joins.
     * Drives the degraded glyph that survives `f` (chrome hidden), where the
     * overlay status line is off screen entirely [finding console-playback-038,
     * S-playback-031]. Cleared by the next join.
     */
    private bool $syncPlayDegraded = false;
    /**
     * The last applied SyncPlay nudge rate ([S-console-once-32], finding
     * phlix-console-once-039). The SPEC's correction policy is a rate-limited
     * nudge — never a seek (GroupState.php:39) — but the vendored sugar-video
     * Player exposes no public speed seam (its own '['/']' keys mutate a
     * private State at 0.25 steps), so the terminal client is a member of the
     * SPEC R-SP-W2-04 "cannot set playbackRate" consumer class (the Roku
     * client is the named one). The service stores and clamps the rate; this
     * surface holds it for display and drift math, and it is honest: the
     * local video is NOT re-timed by it.
     */
    private float $syncPlayRate = 1.0;
    /**
     * A single-slot handle onto the CURRENT inner player, shared by reference
     * across every clone of this screen (the {@see $pendingSyncPlayEvents}
     * \ArrayObject idiom): the service's position-report closure captures the
     * construction-time instance while the Elm loop keeps only the latest
     * `clone $this` — a per-instance slot would freeze the reported position
     * at the first model. {@see self::update()} mirrors the live inner in.
     *
     * @var \ArrayObject<int, ?Player>
     */
    private \ArrayObject $syncPlaySurface;
    /**
     * Whether the group anchor has been adopted for the current join (SPEC
     * §10.2 joiner clause; finding phlix-console-once-044, step
     * S-console-once-36). The FIRST group_state after a join seeks the local
     * playhead to the group's position exactly once — a joiner holding a
     * stale resume point lands on the group instead of playing alone where
     * they left off. Later states are overlay-only: convergence after
     * adoption belongs to the nudge path, and re-seeking on every state
     * would yank the viewer on each server tick. Re-armed on join, leave and
     * disconnect so a reconnect re-adopts from fresh state (§10.1).
     */
    private bool $syncPlayAnchorAdopted = false;
    /**
     * Pending SyncPlay events to process on the next update cycle. A single
     * \ArrayObject handle SHARED by reference across every clone of this screen:
     * the service callbacks close over the construction-time instance, while the
     * Elm loop keeps only the latest `clone $this` — a per-instance array would
     * strand events on a dead original. Bounded by SYNCPLAY_EVENT_CAP (oldest
     * dropped) so an undrained queue cannot leak.
     *
     * @var \ArrayObject<int, Msg>
     */
    private \ArrayObject $pendingSyncPlayEvents;
    /** Upper bound on queued, not-yet-drained SyncPlay events. */
    private const SYNCPLAY_EVENT_CAP = 256;
    /** The sleep timer (countdown to pause). */
    private SleepTimer $sleepTimer;
    /** The open sleep timer picker overlay, or null when closed. */
    private ?SleepTimerMenu $sleepTimerMenu = null;
    /**
     * The trickplay (sprite-preview) data, fetched lazily on first scrub.
     * Null when not yet loaded or when trickplay is unavailable for this item.
     */
    private ?Trickplay $trickplay = null;
    /** True once the trickplay fetch has been dispatched (prevents re-fetching). */
    private bool $trickplayFetchAttempted = false;
    /**
     * Memo for the three transport rows {@see renderBase()} rebuilds every tick.
     * While playing, the caption/scrubber/status trio recomposes at ~1/fps even
     * when none of its inputs moved — `Lang::t` catalog lookups, cell-aware
     * truncation, bar composition (finding phlix-console-playback-044). Each row
     * is a pure function of the key its call site computes, so an unchanged key
     * re-emits the cached string at zero composition cost; state changes
     * invalidate naturally because everything the row reads is in the key.
     * Bounded at three entries (status/scrubber/caption), replaced not appended,
     * and a cloned screen simply carries it — a stale entry can only miss.
     *
     * @var array<string, array{0: string, 1: string}>
     */
    private array $chromeMemo = [];
    /**
     * How many chrome rows were actually recomposed (memo misses) — the test
     * seam that pins the "identical ticks rebuild nothing" claim
     * [S-playback-23].
     */
    private int $chromeBuildCount = 0;

    /**
     * @param \Closure(string $url, int $cols, int $rows): Player $playerFactory
     *        Builds the inner sugar-video player (injected so tests use a
     *        fake-decoder-backed player instead of spawning real ffmpeg).
     * @param bool $graphicsCapable Whether the terminal renders pixel graphics
     *        (sixel/kitty/iTerm2) rather than inline cell text. This is the
     *        app's single terminal-capability answer — the poster mosaic's
     *        render mode, the same verdict the video path already opens in
     *        [review console-playback-040, S-playback-033]. A cell-text
     *        terminal (the half-block default) has no consumer for trickplay
     *        sprite tiles, so the lazy scrub fetch never dispatches there;
     *        the fail-closed default keeps every other construction site
     *        silent until it states its terminal.
     * @param ?SiblingsHuntSeed $siblingHuntSeed Where the LEAVING player's
     *        sibling hunt resolved in the season paging, handed forward by
     *        the App on an advance [S-playback-022, finding
     *        console-playback-028]. The first hunt starts there instead of
     *        re-walking the season from offset 0; it is a hint only — the
     *        hunt verifies the episode id on the seeded page and falls back
     *        to the full walk when the seed does not hold.
     */
    public function __construct(
        private readonly MediaItem $item,
        private readonly string $baseUrl,
        private readonly ApiClient $api,
        private readonly \Closure $playerFactory,
        SyncPlayService $syncPlayService,
        private int $cols = 80,
        private int $rows = 24,
        private readonly ?TrickplayCache $trickplayCache = null,
        private readonly bool $graphicsCapable = false,
        ?\Closure $sessionRetryDelay = null,
        ?SiblingsHuntSeed $siblingHuntSeed = null,
    ) {
        $this->siblingHuntSeed = $siblingHuntSeed;
        $this->sessionCreateBackoff = Backoff::new(self::SESSION_CREATE_BACKOFF_BASE_SECONDS * 1000.0);
        $this->sessionRetryDelay = $sessionRetryDelay
            ?? static fn (float $seconds): PromiseInterface => sleep($seconds);
        $this->syncPlayService = $syncPlayService;
        $this->pendingSyncPlayEvents = new \ArrayObject();
        /** @var \ArrayObject<int, ?Player> $syncPlaySurface */
        $syncPlaySurface = new \ArrayObject([null]);
        $this->syncPlaySurface = $syncPlaySurface;
        /** @var \ArrayObject<string, ?string> $watchState */
        $watchState = new \ArrayObject(['sessionId' => null]);
        $this->watchState = $watchState;
        /** @var \ArrayObject<string, bool> $noticeLatches */
        $noticeLatches = new \ArrayObject([
            'sessionExhausted' => false,
            'sleepTimerExpired' => false,
            'groupLost' => false,
        ]);
        $this->noticeLatches = $noticeLatches;
        $this->sleepTimer = new SleepTimer();
        $this->transcodePollNow = static fn (): float => microtime(true);
        $this->signedUrlNow = static fn (): float => microtime(true);
        $this->stallNow = static fn (): float => microtime(true);
        $this->stallProbePending = new \ArrayObject([false]);
        $this->syncPlayStatus = Lang::t('syncplay.status_not_in_group');
        $this->initSyncPlay();
    }

    /**
     * The real factory: probe the stream and open an ffmpeg-backed player.
     *
     * Construction site of the signed-URL argv tradeoff [console-playback-085,
     * S-playback-060] — the path chosen here is PINNED by
     * tests/Docs/SignedUrlArgvDocsTest.php, which re-reads both the prose below
     * and the vendor source it describes, so a change on either side reddens
     * the suite.
     *
     * The `$url` handed to {@see Player::open()} is the item's signed
     * `stream_url` — a bearer credential (`?exp=&sig=`) that any local
     * `` `ps` `` observer can read from the ffmpeg/ffplay/mpv child's argv for
     * the play duration. The stdin-option/file channel that would hide it is
     * FORBIDDEN by the vendor channel, not merely unwired here:
     * {@see \SugarCraft\Video\Decode\FfmpegDecoder::buildCommand()} places the
     * source verbatim after `-i` and ends the argv with a bare `-`, which in
     * ffmpeg is the OUTPUT pipe (the decoded frames ride stdout) — there is no
     * input-from-stdin seam to feed a URL through, and
     * {@see \SugarCraft\Video\Decode\FfmpegDecoder::open()} rejects the exotic
     * input protocols (`pipe:`, `fd:`) that could smuggle one. A temp-file
     * input is no cure either: the file would carry the same bearer URL in a
     * world-readable path while adding a cleanup surface. Redacting argv in
     * place is impossible without a shell wrapper, which the vendor's
     * no-shell `proc_open()` array form exists to forbid. (The vendor's
     * SECRET_QUERY_KEY_PATTERN posture — {@see \SugarCraft\Video\AudioPlayer::redactCredentials()}
     * — scrubs signed query values from LOGS and error text, a different
     * channel than the live process listing.)
     *
     * Accepted exposure, stated: a same-uid local observer, only while the
     * child is alive, sees a URL the server already minted short-lived and
     * revocable; the alternative is forking the vendor's decoder boundary. If
     * sugar-video ever grows a non-argv input channel, the pinning test fails
     * and this note must be replaced by that channel.
     *
     * SSRF transport pin [console-playback-005, S-playback-005]: the same
     * signed URL is also the ffmpeg/ffprobe child's FIRST HOP, and the default
     * transport follows redirects — a listed server answering
     * `302 → http://169.254.169.254/…` would ride playback straight out of the
     * authority {@see ResolvesUrls::resolveMediaUrl()} checked the string
     * against. Every http(s) `$url` reaching this factory has already passed
     * that gate (a foreign host resolves to '' and never gets here), so an
     * http(s) source at this site is by law server-bound — and it opens with
     * the vendor's `$hostRestricted` pin, which runs every network child at
     * `-max_redirects 0` (the same allowlist law as
     * {@see \SugarCraft\Video\Reel}'s bound-host path: the string check
     * covers the first hop only, so the transport must not move). A local
     * path has no transport to pin and keeps the vendor default.
     *
     * @param string|null $mode sugar-image protocol the app is rendering with
     *                          ('sixel'/'halfblock'/'quarterblock'/…). The player
     *                          opens in the matching {@see \SugarCraft\Video\Render\Mode}
     *                          so video plays in the same mode as the posters; an
     *                          unknown/`null`/`'auto'` mode resolves through the
     *                          app's single capability answer
     *                          {@see RenderCapability::videoMode()} — the config-pinned
     *                          half-block rung, NOT the live probe. [finding
     *                          console-playback-049, S-playback-041] the probe
     *                          fallback used to disagree with the poster path,
     *                          which refuses to probe (CONSOLIDATED M17: it
     *                          misdetects on tmux/generic terms); both seats now
     *                          read the same constant, so one host shape can
     *                          never answer twice.
     * @param array{cellWidth:int,cellHeight:int}|null $cellSize The terminal's detected
     *                          cell pixel size, straight from {@see \SugarCraft\Image\Mosaic::fontSize()}
     *                          (it reports either a complete measurement or nothing at all).
     *                          Graphics modes decode video at the full pixel resolution
     *                          (cells × cell-pixel-size).
     * @return \Closure(string $url, int $cols, int $rows): Player
     */
    public static function productionFactory(?string $mode = null, ?array $cellSize = null): \Closure
    {
        $reelMode = RenderCapability::videoMode($mode);

        // The measurement from Mosaic::fontSize() is all-or-nothing. When the
        // terminal never reported a cell box the args are simply omitted, so
        // the upstream Player::open() defaults are the single source of truth.
        // The scheme test mirrors the vendor's own network-source predicate
        // (FfmpegCommandBuilder::isNetworkSource): pin exactly what ffmpeg will
        // treat as a network input, nothing else.
        return static function (string $url, int $cols, int $rows) use ($reelMode, $cellSize): Player {
            $hostRestricted = preg_match('#^https?://#i', $url) === 1;

            return $cellSize === null
                ? Player::open($url, $cols, $rows, mode: $reelMode, hostRestricted: $hostRestricted)
                : Player::open(
                    $url,
                    $cols,
                    $rows,
                    mode: $reelMode,
                    cellPxW: $cellSize['cellWidth'],
                    cellPxH: $cellSize['cellHeight'],
                    hostRestricted: $hostRestricted,
                );
        };
    }

    /**
     * Register SyncPlay service callbacks to queue messages.
     */
    private function initSyncPlay(): void
    {
        $this->syncPlayService->onPlaybackCommand(
            function (SyncPlayPlaybackCommand $cmd): void {
                $this->queueSyncPlayEvent(new SyncPlayPlaybackCommandMsg($cmd));
            },
        );

        $this->syncPlayService->onMemberJoined(
            function (SyncPlayUser $member): void {
                $this->queueSyncPlayEvent(new SyncPlayMemberJoinedMsg($member));
            },
        );

        $this->syncPlayService->onMemberLeft(
            function (string $memberId): void {
                $this->queueSyncPlayEvent(new SyncPlayMemberLeftMsg($memberId));
            },
        );

        $this->syncPlayService->onHostChanged(
            function (string $newHostId): void {
                $this->queueSyncPlayEvent(new SyncPlayHostChangedMsg($newHostId));
            },
        );

        $this->syncPlayService->onDisconnect(
            function (bool $wasIntentional): void {
                $this->queueSyncPlayEvent(new SyncPlayDisconnectedMsg($wasIntentional));
            },
        );

        $this->syncPlayService->onError(
            function (string $code, string $message): void {
                $this->queueSyncPlayEvent(ShowToastMsg::error(
                    Lang::t('player.syncplay_error', ['message' => SyncPlayErrors::localize($code, $message)]),
                ));
            },
        );

        $this->syncPlayService->onGroupState(
            function (): void {
                $this->queueSyncPlayEvent(new \Phlix\Console\Msg\SyncPlayGroupStateMsg());
            },
        );

        // Nudge consumption ([S-console-once-32], finding phlix-console-once-039):
        // the service has already clamped the rate into the honest domain
        // [0.9, 1.1]; route it through the queue (same shared-handle law as the
        // sibling registrations — queueSyncPlayEvent writes the ArrayObject the
        // live model drains, not a per-instance slot).
        $this->syncPlayService->onNudge(
            function (float $rate): void {
                $this->queueSyncPlayEvent(new SyncPlayNudgeMsg($rate));
            },
        );

        // The position-report seam ([S-console-once-32]): SPEC §5 wants the
        // REPORTER'S true playhead, integer ms, and the group stamp the service
        // holds is only as fresh as the last group_state. The shared surface
        // slot ({@see $syncPlaySurface}) carries the current inner player even
        // though this closure captures the construction-time instance; null
        // (still preparing / stopped) makes the tick skip — reporting a stale
        // anchor as a live position would be invented precision.
        $this->syncPlayService->setLocalPositionProvider(
            function (): ?array {
                $player = $this->syncPlaySurface[0];
                if (!$player instanceof Player) {
                    return null;
                }

                return [
                    self::syncPlayPositionMs($player->position()),
                    !$player->paused && !$player->isStopped(),
                ];
            },
        );

        $this->syncPlayService->onRoomContext(
            function (): void {
                $this->queueSyncPlayEvent(new SyncPlayRoomContextMsg());
            },
        );
    }

    public function init(): \Closure
    {
        // Build the player and fetch its markers + resume + episode queue concurrently.
        // The resume leg asks the rail only while NO saved position is held: a
        // rail miss resolves ResumeInfoMsg(null), so re-issuing it over an
        // error-frame retry [S-playback-036, finding console-playback-044]
        // would erase the very position that retry is required to preserve.
        // The first prepare holds nothing, so the leg is unconditional there.
        $cmds = [
            $this->buildPlayerCmd($this->streamUrl()),
            $this->fetchMarkers(),
        ];
        if ($this->resumeSeconds === null) {
            $cmds[] = $this->fetchResume();
        }
        $cmds[] = $this->fetchAudioTracks();
        $siblings = $this->fetchSiblings();
        if ($siblings !== null) {
            $cmds[] = $siblings;
        }
        return Cmd::batch(...$cmds);
    }

    /**
     * Queue a SyncPlay event on the shared queue, dropping the oldest when full.
     */
    private function queueSyncPlayEvent(Msg $event): void
    {
        $this->pendingSyncPlayEvents[] = $event;
        while (count($this->pendingSyncPlayEvents) > self::SYNCPLAY_EVENT_CAP) {
            // O(1) drop of the oldest entry (no whole-queue array copy).
            foreach ($this->pendingSyncPlayEvents as $key => $_) {
                unset($this->pendingSyncPlayEvents[$key]);
                break;
            }
        }
    }

    /** @return array{self, ?\Closure} */
    public function update(Msg $msg): array
    {
        // Keep the shared player handle current for the service's position
        // provider before anything else runs ([S-console-once-32]): every
        // mutation here clones the model, and the service closure captured the
        // construction-time instance — the ArrayObject slot is the one place
        // the two views of the model meet.
        $this->syncPlaySurface[0] = $this->inner;
        // Drain SyncPlay events queued by service callbacks first, threading the
        // resulting model (and any Cmds) into the handling of $msg itself.
        $screen = $this;
        $cmds = [];
        while (count($screen->pendingSyncPlayEvents) > 0) {
            $pending = $screen->pendingSyncPlayEvents->getArrayCopy();
            $screen->pendingSyncPlayEvents->exchangeArray([]);
            foreach ($pending as $event) {
                [$screen, $cmd] = $screen->handleMsg($event);
                if ($cmd !== null) {
                    $cmds[] = $cmd;
                }
            }
        }

        [$next, $cmd] = $screen->handleMsg($msg);
        if ($cmd !== null) {
            $cmds[] = $cmd;
        }

        return [$next, $cmds === [] ? null : (count($cmds) === 1 ? $cmds[0] : Cmd::batch(...$cmds))];
    }

    /** @return array{self, ?\Closure} */
    private function handleMsg(Msg $msg): array
    {
        // Central tornDown guard [finding console-playback-029, S-playback-023]:
        // Esc/q (and the App-side pop) tear THIS instance down in place, but the
        // NavigateBackMsg only leaves the frame once the App drains the Cmd —
        // every message that lands in that window used to keep mutating the
        // dying model. The worst arm was the ready one: a build that resolved
        // after the teardown was adopted, auto-played and armed its frame pump
        // on a screen whose teardown had already run — and teardown does not
        // fire twice — so the child lived on as a live orphan. Here the late
        // spawn is stopped instead (paying the debt teardown() could not: its
        // inner was still null when it ran), and every other message — the
        // transcode-poll and up-next tick arms, resizes, late fetches — is
        // dropped with the state untouched.
        if ($this->tornDown) {
            if ($msg instanceof PlayerReadyMsg) {
                $msg->player->stop();
            }

            return [$this, null];
        }

        if ($msg instanceof WindowSizeMsg) {
            return $this->onResize($msg->cols, $msg->rows);
        }
        if ($msg instanceof PlayerReadyMsg) {
            return $this->onReady($msg->player);
        }
        if ($msg instanceof PlayerPrepareFailedMsg) {
            return $this->onPrepareFailed($msg->reason);
        }
        if ($msg instanceof TranscodeStartedMsg) {
            return $this->onTranscodeStarted($msg->job);
        }
        if ($msg instanceof TranscodePollMsg) {
            return $this->onTranscodePoll();
        }
        if ($msg instanceof TranscodeStatusMsg) {
            return $this->onTranscodeStatus($msg->job);
        }
        if ($msg instanceof PlaybackMarkersLoadedMsg) {
            $next = clone $this;
            $next->markers = $msg->markers;
            // The scrubber fingerprint is stored WITH the markers at load —
            // the only site that ever rebuilds it [S-playback-050].
            $next->chapterFingerprint = self::chapterStartsFingerprint($msg->markers->chapters);
            $next->chapterFingerprintBuilds = $this->chapterFingerprintBuilds + 1;

            return [$next, null];
        }
        if ($msg instanceof AudioTracksLoadedMsg) {
            $next = clone $this;
            $next->audioTracks = $msg->audioTracks;
            $next->subtitleTracks = $msg->subtitleTracks;

            // Trigger the server-policy fetch once subtitle tracks are known;
            // with none advertised the policy is a guaranteed no-op, so never
            // spend a request on it — absent preferences keep today's
            // behavior [phlix-console-once-031, S-console-once-24].
            return [$next, $msg->subtitleTracks === [] ? null : $this->fetchPlaybackPrefsCmd()];
        }
        if ($msg instanceof PlaybackPrefsLoadedMsg) {
            $next = clone $this;
            $next->playbackPrefs = $msg->prefs;

            return $this->armCaptionsFromPrefs($next);
        }
        if ($msg instanceof TrickplayLoadedMsg) {
            // Ignore sprites that resolved for the item this player left —
            // the App routes resolved messages to the TOP screen, so the
            // fetch stamps the requested id [review console-msg-009].
            if ($msg->mediaId !== $this->item->id) {
                return [$this, null];
            }
            $next = clone $this;
            $next->trickplay = $msg->trickplay;

            return [$next, null];
        }
        if ($msg instanceof TrickplayFailedMsg) {
            // A miss is a silent identity transition — no strip, no toast —
            // and the id comparison is the same law the loaded arm runs: a
            // failure for the episode the viewer advanced past is never
            // attributed to this player [review console-msg-009].
            if ($msg->mediaId !== $this->item->id) {
                return [$this, null]; // dropped: the miss belongs to another item
            }

            return [$this, null]; // silently absorbed: the player works without previews
        }
        if ($msg instanceof ResumeInfoMsg) {
            return $this->onResumeInfo($msg->seconds);
        }
        if ($msg instanceof SiblingsLoadedMsg) {
            // Ignore a season window hunted for the episode this player left:
            // the fetch stamps the episode it walked for
            // [review console-msg-009], so a late hunt cannot overwrite the
            // advanced player's own up-next queue.
            if ($msg->mediaId !== $this->item->id) {
                return [$this, null];
            }
            $next = clone $this;
            $next->siblings = $msg->siblings;
            $next->currentIndex = $msg->currentIndex;
            // The paging coordinates ride the located window: they are what
            // an advance seeds the next hunt with [S-playback-022]. An
            // unlocated window clears them, so a stale position can never
            // seed a later advance.
            $next->siblingPageOffset = $msg->currentIndex === -1 ? null : $msg->pageOffset;
            $next->siblingIndexOnPage = $msg->currentIndex === -1 ? -1 : ($msg->pageIndex ?? -1);

            if ($msg->currentIndex === -1) {
                return [$next, Cmd::send(ShowToastMsg::error(Lang::t('player.episode_locate_failed')))];
            }

            return [$next, null];
        }
        if ($msg instanceof UpNextTickMsg) {
            return $this->onUpNextTick();
        }
        if ($msg instanceof SubtitleVttLoadedMsg) {
            $next = clone $this;
            $next->captions = $msg->captions;
            if ($msg->captions === null) {
                $next->captionsOn = false; // nothing to show
            }

            return [$next, null];
        }
        if ($msg instanceof SessionStartedMsg) {
            return $this->onSessionStarted($msg->sessionId);
        }
        if ($msg instanceof AccessScheduleDeniedMsg) {
            return $this->onAccessScheduleDenied();
        }
        if ($msg instanceof StreamLimitExceededMsg) {
            return $this->onStreamLimitExceeded();
        }
        if ($msg instanceof SyncPlayGroupsLoadedMsg) {
            return $this->onSyncPlayGroupsLoaded($msg->rooms);
        }
        if ($msg instanceof SyncPlayJoinedMsg) {
            return $this->onSyncPlayJoined($msg->room);
        }
        if ($msg instanceof SyncPlayFailedMsg) {
            return $this->onSyncPlayFailed($msg->reason);
        }
        if ($msg instanceof SyncPlayMemberJoinedMsg) {
            return $this->onSyncPlayMemberJoined($msg->member);
        }
        if ($msg instanceof SyncPlayMemberLeftMsg) {
            return $this->onSyncPlayMemberLeft($msg->memberId);
        }
        if ($msg instanceof SyncPlayPlaybackCommandMsg) {
            return $this->onSyncPlayPlaybackCommand($msg->command);
        }
        if ($msg instanceof SyncPlayHostChangedMsg) {
            return $this->onSyncPlayHostChanged($msg->newHostId);
        }
        if ($msg instanceof SyncPlayGroupStateMsg) {
            return $this->onSyncPlayGroupState();
        }
        if ($msg instanceof SyncPlayNudgeMsg) {
            return $this->onSyncPlayNudge($msg->rate);
        }
        if ($msg instanceof SyncPlayRoomContextMsg) {
            return $this->onSyncPlayRoomContext();
        }
        if ($msg instanceof SyncPlayDisconnectedMsg) {
            return $this->onSyncPlayDisconnected($msg->wasIntentional);
        }
        if ($msg instanceof ProgressTickMsg) {
            return $this->onProgressTick();
        }
        if ($msg instanceof StallProbeMsg) {
            return $this->onStallProbe();
        }
        if ($msg instanceof SleepTimerTickMsg) {
            return $this->onSleepTimerTick($msg);
        }
        if ($msg instanceof SleepTimerFireMsg) {
            return $this->onSleepTimerFire();
        }
        if ($msg instanceof KeyMsg) {
            return $this->handleKey($msg);
        }
        if ($msg instanceof VideoTickMsg) {
            // The frame pump: drive the inner player's wall-clock frame advance.
            return $this->forwardToInner($msg);
        }
        if ($msg instanceof ResizeRebuildMsg) {
            // The debounced second half of a WindowSizeMsg (finding #52): the inner
            // Player owns the pending geometry, and it is the Program's re-dispatch
            // of THIS msg — not the WindowSizeMsg itself — that runs applyPendingResize().
            // Without this arm the msg hits the fall-through below, the decoder/renderer
            // never rebuild, and playback keeps decoding at the pre-resize geometry.
            return $this->forwardToInner($msg);
        }
        if ($msg instanceof SubtitleDownloadedMsg) {
            // A new external subtitle was downloaded — invalidate the cached track
            // list so the next toggleCaptions() call re-fetches the fresh list.
            if ($msg->mediaId === $this->item->id) {
                $next = clone $this;
                $next->captionsFetched = false;
                // Clear the parsed captions so the new track will be picked fresh.
                $next->captions = null;

                return [$next, null];
            }

            return [$this, null];
        }
        return [$this, null];
    }

    /**
     * The graphics-mode frame is NOT line-addressable: its first line carries the
     * whole sixel/kitty/iTerm2 blob (a multi-row payload behind one logical line),
     * so App-level compositors graft over it with absolute cursor moves instead of
     * splicing it — see {@see LineAligned} and {@see \Phlix\Console\Ui\Graft}.
     * Text modes (and the pre-frame placeholder) stay line-aligned.
     */
    public function isLineAligned(): bool
    {
        return !$this->graphicsActive();
    }

    /**
     * True when a pixel-graphics frame is actually emitted: the inner player is in
     * a graphics mode AND the terminal meets the {@see Chrome::MIN_ROWS} floor. Below
     * the floor the blob (innerRows) + the 3 pinned chrome rows cannot fit and the
     * terminal would scroll mid-frame, so the screen self-degrades to Chrome's
     * plain resize notice (line-aligned text) until the next resize heals it.
     */
    private function graphicsActive(): bool
    {
        return $this->inner !== null
            && $this->inner->mode->isGraphics()
            && $this->rows >= Chrome::MIN_ROWS
            && $this->cols >= Chrome::MIN_COLS;
    }

    public function view(): string
    {
        $base = $this->renderBase();
        // A graphics-mode base frame carries its pixel blob on one opaque first line;
        // every box composited below it must ride absolute cursor moves.
        $opaqueFrame = !$this->isLineAligned();
        // The room overlay composes beneath EVERY box layered on the frame — the
        // five pickers included — so a party never loses room identity, member
        // count and sync status the moment 'C'/'A'/'S'/'v'/'Z' opens a picker
        // [finding console-playback-073]. The join modal already worked this way;
        // the pickers early-returned straight over the bare base and hid it.
        // SyncPlayOverlay::render is a no-op when no room is named, so solo
        // playback frames are byte-identical to before.
        $body = SyncPlayOverlay::render(
            $base,
            $this->syncPlayRoomName,
            $this->syncPlayMemberCount,
            $this->syncPlayStatusLabel(),
            $this->cols,
            $this->rows,
            $this->theme(),
            $opaqueFrame,
            $this->syncPlayOverlayInfo,
            $this->syncPlayOverlayChat,
        );
        // The chapter picker dims + centres its box over the overlay-bearing frame.
        if ($this->chapterMenu !== null) {
            return $this->chapterMenu->render($body, $opaqueFrame);
        }
        // The audio track picker dims + centres its box over the overlay-bearing frame.
        if ($this->audioTrackMenu !== null) {
            return $this->audioTrackMenu->render($body, $opaqueFrame);
        }
        // The subtitle track picker dims + centres its box over the overlay-bearing frame.
        if ($this->subtitleTrackMenu !== null) {
            return $this->subtitleTrackMenu->render($body, $opaqueFrame);
        }
        // The quality picker dims + centres its box over the overlay-bearing frame.
        if ($this->qualityMenu !== null) {
            return $this->qualityMenu->render($body, $opaqueFrame);
        }
        // The sleep timer picker dims + centres its box over the overlay-bearing frame.
        if ($this->sleepTimerMenu !== null) {
            return $this->sleepTimerMenu->render($body, $opaqueFrame);
        }
        // The SyncPlay modal (create/join room).
        if ($this->syncPlayModal !== null) {
            return $this->syncPlayModal->render($body, $opaqueFrame);
        }

        // SyncPlay overlay when in a room (but modal not open).
        if ($this->syncPlayService->isInRoom() === true) {
            return $body;
        }

        return $base;
    }

    private function renderBase(): string
    {
        if ($this->error !== null) {
            // Budget the wire reason to the content panel [review M-CONSOLE-70/M15].
            // The error frame's hint row publishes the 'r' retry the handler
            // really arms [S-playback-036, finding console-playback-044] — and
            // ONLY on the retryable class: the same frame is the access-schedule
            // / stream-limit DENIAL frame, where 'r' stays inert (r1 major), so
            // a denial keeps the plain `player.esc_back` row rather than
            // advertising a retry that bypasses the server's refusal. The plain
            // preparing/resize frames also keep `player.esc_back`.
            return Chrome::frame($this->item->name, "\n  " . Truncate::withEllipsis($this->error, $this->cols - 6), $this->retryableError ? Lang::t('player.error_hint') : Lang::t('player.esc_back'), $this->cols, $this->rows, theme: $this->theme());
        }
        if ($this->inner === null) {
            $body = "\n  " . ($this->transcoding
                ? Lang::t('player.transcode_progress', ['percent' => (int) round($this->transcodeProgress ?? 0.0)])
                : Lang::t('player.preparing'));
            if ($this->prepareFailureReason !== null) {
                // Keep the direct-play diagnostic on screen while the fallback runs
                // [review phlix-console-playback-061]; budget it like the error line.
                $body .= "\n  " . Truncate::withEllipsis($this->prepareFailureReason, $this->cols - 6);
            }
            if ($this->notReadyHint) {
                // [finding console-playback-071, S-playback-054] the answer to
                // the first swallowed keypress: one line saying WHY the key did
                // nothing. Same budget as the diagnostic row above.
                $body .= "\n  " . Truncate::withEllipsis(Lang::t('player.not_ready'), $this->cols - 6);
            }

            return Chrome::frame($this->item->name, $body, Lang::t('player.esc_back'), $this->cols, $this->rows, theme: $this->theme());
        }

        if ($this->inner->mode->isGraphics() && !$this->graphicsActive()) {
            return Chrome::frame($this->item->name, '', Lang::t('player.esc_back'), $this->cols, $this->rows, theme: $this->theme());
        }

        $frame = $this->inner->view();
        if ($this->chromeHidden) {
            // [finding console-playback-038, S-playback-031] the one surface
            // that survives `f` while the watch group is terminally degraded:
            // a persistent ⚠ line naming the loss. Text modes append the row
            // (the frame is line-addressable); graphics modes must not gain a
            // newline over the pixel blob, so the row rides an absolute cursor
            // move onto the bottom row — the inner was built CHROME_ROWS short
            // of the frame, so that row is never image payload.
            if ($this->syncPlayDegraded) {
                $notice = Style::new()->bold()->render('⚠ ' . Lang::t('syncplay.status_reconnect_failed'));

                return $this->graphicsActive()
                    ? $frame . Ansi::cursorTo(max(3, $this->rows), 1) . Ansi::eraseLine() . $notice
                    : $frame . "\n" . $notice;
            }

            return $frame;
        }

        // Pixel-graphics modes (sixel/kitty/iTerm2) emit the whole image as one
        // multi-row escape blob. sugar-core's renderer diffs line-by-line — one
        // logical line per "\n" — so appending the chrome with newlines drops it a
        // few rows below the top, right on top of the image (the "progress bar on
        // row 3" bug). Keep the view on a SINGLE logical line and pin the transport
        // chrome to the bottom rows with absolute cursor moves, so it always sits
        // below the image regardless of where the image left the cursor.
        if ($this->graphicsActive()) {
            return $frame . $this->graphicsChrome($this->inner);
        }

        return $frame
            . "\n" . $this->captionLine($this->inner)
            . "\n" . $this->scrubberLine($this->inner)
            . "\n" . $this->statusLine($this->inner);
    }

    /**
     * Caption + scrubber + status pinned to the bottom three terminal rows with
     * absolute cursor positioning, each row cleared first. Used for pixel-graphics
     * modes whose image blob is a single (multi-row) logical line — see {@see view()}.
     */
    private function graphicsChrome(Player $inner): string
    {
        $bottom = max(3, $this->rows); // graphicsActive() guarantees rows >= Chrome::MIN_ROWS

        return Ansi::cursorTo($bottom - 2, 1) . Ansi::eraseLine() . $this->captionLine($inner)
            . Ansi::cursorTo($bottom - 1, 1) . Ansi::eraseLine() . $this->scrubberLine($inner)
            . Ansi::cursorTo($bottom, 1) . Ansi::eraseLine() . $this->statusLine($inner);
    }

    // ---- lifecycle -----------------------------------------------------

    /** A Cmd that builds the inner player from $url (off the synchronous path). */
    private function buildPlayerCmd(string $url): \Closure
    {
        return Cmd::promise(fn (): PromiseInterface => $this->buildPlayer($url));
    }

    /**
     * Build the inner player from a source URL (the probe + decoder spawn happen
     * here, off the synchronous update path). An empty URL or a build failure
     * becomes a {@see PlayerPrepareFailedMsg} (which triggers the transcode
     * fallback) rather than a crash.
     *
     * @return PromiseInterface<Msg>
     */
    private function buildPlayer(string $url): PromiseInterface
    {
        if ($url === '') {
            return resolve(new PlayerPrepareFailedMsg(Lang::t('player.no_playable_source')));
        }

        try {
            $player = ($this->playerFactory)($url, $this->cols, $this->innerRows());

            return resolve(new PlayerReadyMsg($player));
        } catch (\Throwable $e) {
            return resolve(new PlayerPrepareFailedMsg(ExceptionSentences::contextOnly(Lang::t('player.start_failed'), $e)));
        }
    }

    /**
     * Fetch the intro/outro markers + chapters (optional — a failure leaves the
     * scrubber plain; only an auth failure surfaces, as a session expiry, so the
     * App can re-authenticate and tear this player down).
     */
    private function fetchMarkers(): \Closure
    {
        $id = $this->item->id;

        return Cmd::promise(fn (): PromiseInterface => $this->api->playbackMarkers($id)->then(
            static fn (PlaybackMarkers $markers): Msg => new PlaybackMarkersLoadedMsg($markers),
            static fn (\Throwable $e): ?Msg => self::expiredOrNull($e, null),
        ));
    }

    /**
     * Fetch the available audio + subtitle tracks from playback-info (P3B).
     * One round-trip carries both (S413: the subtitle list previously died at
     * the PlaybackInfo boundary, so the subtitle menu could never open).
     */
    private function fetchAudioTracks(): \Closure
    {
        $id = $this->item->id;

        return Cmd::promise(fn (): PromiseInterface => $this->api->playbackInfo($id)->then(
            static fn ($info): Msg => new AudioTracksLoadedMsg($info->audioTracks, $info->subtitleTracks),
            static fn (\Throwable $e): ?Msg => self::expiredOrNull($e, null),
        ));
    }

    /**
     * Fetch trickplay sprite-preview URLs for this item, firing only once —
     * lazily on the first scrub (not on player init) and only when the
     * terminal is graphics-capable (the {@see self::$graphicsCapable} gate in
     * seekBy()). A failure is silently absorbed so the player functions
     * without scrub previews.
     */
    private function fetchTrickplay(): \Closure
    {
        $id = $this->item->id;
        $cache = $this->trickplayCache ?? TrickplayCache::forProduction($this->api);

        return Cmd::promise(fn (): PromiseInterface => $cache->load($id)->then(
            // Stamp the requested id at the request boundary [review
            // console-msg-009]: the App routes resolved messages to the TOP
            // screen, so both arms need to say which item they answer for.
            static fn (Trickplay $tp): Msg => new TrickplayLoadedMsg($id, $tp),
            static fn (\Throwable $_): Msg => new TrickplayFailedMsg($id),
        ));
    }

    /**
     * Skip the intro/outro segment under the playhead by seeking to its end.
     *
     * @return array{self, ?\Closure}
     */
    private function skipMarker(): array
    {
        $inner = $this->inner;
        if ($inner === null || $this->markers === null) {
            return [$this, null];
        }
        $skip = $this->markers->activeSkip($inner->position());
        if ($skip === null) {
            return [$this, null];
        }

        $wasEnded = $inner->ended;
        $seeked = $inner->seekToSeconds($skip->end);
        $broadcastCmd = $this->broadcastTransportSeek($inner->position(), $seeked->position()); // [S-console-once-30]

        $next = clone $this;
        $next->inner = $seeked;

        $cmds = array_filter([$broadcastCmd, $wasEnded ? $this->tickCmd($seeked) : null]);

        return [$next, $cmds === [] ? null : Cmd::batch(...$cmds)];
    }

    /**
     * Restart playback from the beginning and dismiss the resume hint.
     *
     * @return array{self, ?\Closure}
     */
    private function startOver(): array
    {
        $inner = $this->inner;
        if ($inner === null) {
            return [$this, null];
        }

        $wasEnded = $inner->ended;
        $seeked = $inner->seekToSeconds(0.0);
        $broadcastCmd = $this->broadcastTransportSeek($inner->position(), $seeked->position()); // [S-console-once-30]

        $next = clone $this;
        $next->inner = $seeked;
        $next->resumeSeconds = null; // hide the "Resumed from …" hint

        $cmds = array_filter([$broadcastCmd, $wasEnded ? $this->tickCmd($seeked) : null]);

        return [$next, $cmds === [] ? null : Cmd::batch(...$cmds)];
    }

    // ---- resume --------------------------------------------------------

    /**
     * Look up this item's saved position → ResumeInfoMsg, best-effort.
     *
     * When the DTO on hand already carries an in-progress position — a
     * `user_data`-bearing list row or a continue-watching row hoisted at the
     * ApiClient parse boundary — resume straight from it with ZERO rail
     * requests. The watched flag is never consulted: a re-watch re-creates
     * the in-progress playback row while the flag stays set (server S438),
     * so skipping on it would discard a live hint. Otherwise fall through to
     * the single bounded rail fetch; null when the rail misses, the position
     * is at/past {@see self::COMPLETE_THRESHOLD}, or on any error.
     */
    private function fetchResume(): \Closure
    {
        $id = $this->item->id;

        $positionTicks = $this->item->resumePositionTicks ?? 0;
        $durationTicks = $this->item->resumeDurationTicks ?? 0;

        if ($positionTicks > 0 && $durationTicks > 0 && $positionTicks / $durationTicks < self::COMPLETE_THRESHOLD) {
            $seconds = $positionTicks / self::TICKS_PER_SECOND;

            return Cmd::promise(static fn (): PromiseInterface => \React\Promise\resolve(new ResumeInfoMsg($seconds)));
        }

        return Cmd::promise(fn (): PromiseInterface => $this->api->continueWatching()->then(
            static function (array $items) use ($id): Msg {
                foreach ($items as $cw) {
                    // Resume only below the completion cutoff — the same threshold named by self::COMPLETE_THRESHOLD.
                    if ($cw->item->id === $id && $cw->positionTicks > 0 && $cw->progress() < self::COMPLETE_THRESHOLD) {
                        return new ResumeInfoMsg($cw->positionTicks / self::TICKS_PER_SECOND);
                    }
                }

                return new ResumeInfoMsg(null);
            },
            static fn (\Throwable $e): Msg => new ResumeInfoMsg(null),
        ));
    }

    // ---- up-next (episode queue) ---------------------------------------

    /**
     * Fetch the neighbouring episodes of the current episode (the up-next
     * queue), or null when this isn't an episode with a parent season.
     * Best-effort.
     *
     * The server has no sibling-position projection, so the current episode is
     * located by paging the season (100 per page; the server clamps limit to
     * PageLimit::MAX = 100). What the screen ever consumes is a neighbour:
     * nextItem()/prevItem()/the Up Next card. The pre-m36 shape accumulated
     * every episode up to and including the current one and held it on the
     * screen for the whole playback session — the ~10k-DTO spike (10 pages ×
     * 100 full MediaItem DTOs for a 1000-episode catalog) review m36 named.
     * Now each page carries only its last episode forward as the prev-item
     * candidate, the successor page (when the current item ends a page) is
     * probed for its first item, and the promise resolves with the
     * [prev, current, next] window — retention O(1), allocation O(one page).
     *
     * The hunt itself is bounded at {@see self::MAX_SIBLING_PAGES} pages
     * (playback-043): the old shape walked every page of a long season
     * sequentially — up to 100 round-trips in the worst case — before the
     * window could resolve. Past the bound the queue gives up empty, the
     * same best-effort outcome as an exhausted season.
     *
     * A hunt that follows an advance opens on the page the LEAVING player
     * resolved on rather than at offset 0 [S-playback-022, finding
     * console-playback-028]: the neighbour of an episode sits one slot away
     * in the same paging, so the binge walk paid a full season walk per
     * advance for a position it already knew. The memo is a hint — the hunt
     * verifies the episode id on the seeded page and, on a miss (a season
     * reorder or a shrunken season), drops it and walks from zero. A seeded
     * hunt costs at most two page requests: the seeded page, plus one probe
     * for whichever neighbour slot the page itself cannot see (the
     * predecessor of an episode that opens the page, or the successor that
     * ends it).
     */
    private function fetchSiblings(): ?\Closure
    {
        if ($this->item->type !== 'episode' || $this->item->parentId === null) {
            return null;
        }
        $parentId = $this->item->parentId;
        $currentId = $this->item->id;

        // Server clamps to PageLimit::MAX = 100.
        $limit = SiblingsHuntSeed::PAGE_SIZE;

        // The advance memo rides exactly one hunt, so it is consumed here —
        // even when the season check below rejects it [S-playback-022].
        $seed = $this->siblingHuntSeed;
        $this->siblingHuntSeed = null;
        $startOffset = $seed !== null && $seed->sameSeason($parentId) ? $seed->startOffset : 0;

        /**
         * Probe one page ahead for the successor of an item that ended the
         * previous page: its first episode, or none once the season ends
         * (a short page is the season tail; an empty page ends the hunt).
         *
         * A rejected probe is abandoned LOUDLY [finding console-playback-055]:
         * one error_log line naming the class, then null — the same never-silent
         * best-effort posture as the session-create arm [finding 029].
         *
         * @return PromiseInterface<SiblingsLoadedMsg|null>
         */
        $fetchNext = function (int $offset, ?MediaItem $prev, MediaItem $current, int $pageOffset, int $indexOnPage) use ($parentId, $limit): PromiseInterface {
            return $this->api->media(new MediaQuery(parentId: $parentId, limit: $limit, offset: $offset))
                ->then(static function (MediaPage $page) use ($prev, $current, $pageOffset, $indexOnPage): SiblingsLoadedMsg {
                    $items = $page->items;

                    return self::siblingWindow($prev, $current, $items === [] ? null : $items[0], $pageOffset, $indexOnPage);
                }, static function (\Throwable $e): ?SiblingsLoadedMsg {
                    error_log('phlix-player: sibling hunt next-page probe failed: ' . $e::class);

                    return null; // a lost probe never interrupts playback
                });
        };

        /**
         * Probe one page BEHIND a seeded start for its last episode: the walk
         * opened past it, so the predecessor of an episode that opens the
         * seeded page is nowhere the walk can see — and that predecessor is
         * exactly what the `p` key consumes [S-playback-022]. Same loud
         * abandonment law as the forward probe; a lost prev candidate leaves
         * the window season-start-shaped.
         *
         * @return PromiseInterface<SiblingsLoadedMsg|null>
         */
        $fetchPrev = function (int $offset, MediaItem $current, ?MediaItem $next, int $pageOffset, int $indexOnPage) use ($parentId, $limit): PromiseInterface {
            return $this->api->media(new MediaQuery(parentId: $parentId, limit: $limit, offset: $offset))
                ->then(static function (MediaPage $page) use ($current, $next, $pageOffset, $indexOnPage): SiblingsLoadedMsg {
                    $items = $page->items;

                    return self::siblingWindow($items === [] ? null : $items[count($items) - 1], $current, $next, $pageOffset, $indexOnPage);
                }, static function (\Throwable $e): ?SiblingsLoadedMsg {
                    error_log('phlix-player: sibling hunt prev-page probe failed: ' . $e::class);

                    return null; // a lost probe never interrupts playback
                });
        };

        /**
         * Walk pages (sequentially, flattening through the returned promises)
         * until the current episode is found. `$carry` is the last episode of
         * the previous page — the prev-item candidate; nothing else from
         * earlier pages is retained. `$seeded` marks the opening page of a
         * memo-started hunt, whose miss means "the memo is stale", never
         * "the season ended".
         *
         * @param int $offset Current page offset
         * @param ?MediaItem $carry Last episode seen on the previous page
         * @param int $pageCount Number of pages fetched
         * @param bool $seeded True only on the memo-opened first page
         * @return PromiseInterface<Msg|null>
         */
        $fetchPage = null;
        $fetchPage = function (int $offset, ?MediaItem $carry, int $pageCount, bool $seeded) use ($parentId, $currentId, $limit, &$fetchPage, &$fetchNext, &$fetchPrev): \React\Promise\PromiseInterface {
            $pageCount++;

            /**
             * @return \React\Promise\PromiseInterface<SugarCraft\Core\Msg>
             */
            $onPage = function (MediaPage $page) use ($currentId, $offset, $limit, $carry, $pageCount, $seeded, $fetchNext, $fetchPrev, &$fetchPage) {
                $items = $page->items;
                $count = count($items);

                foreach ($items as $i => $episode) {
                    if ($episode->id !== $currentId) {
                        continue;
                    }

                    $prev = $i > 0 ? $items[$i - 1] : $carry;
                    $next = $i + 1 < $count ? $items[$i + 1] : null;

                    if ($i === 0 && $offset > 0 && $prev === null) {
                        // Memo-opened page: the walk started here, so the
                        // predecessor rides the page it skipped.
                        return $fetchPrev($offset - $limit, $episode, $next, $offset, $i);
                    }

                    if ($next !== null) {
                        // Successor is on this page — window complete.
                        return \React\Promise\resolve(self::siblingWindow($prev, $episode, $next, $offset, $i));
                    }

                    // Current is the last item on its page: the successor is
                    // the first item of the next page, if the season continues.
                    if ($count >= $limit && $pageCount < self::MAX_SIBLING_PAGES) {
                        return $fetchNext($offset + $limit, $prev, $episode, $offset, $i);
                    }

                    return \React\Promise\resolve(self::siblingWindow($prev, $episode, null, $offset, $i));
                }

                // Not on this page. A miss on the memo-opened page says the
                // season moved under the hint, not that it ran out: drop the
                // memo and walk from zero, the shape every hunt had before.
                if ($seeded && $offset > 0) {
                    return $fetchPage(0, null, 0, false);
                }

                // Not on this page — carry its last episode and continue.
                if ($count >= $limit && $pageCount < self::MAX_SIBLING_PAGES) {
                    return $fetchPage($offset + $limit, $items[$count - 1], $pageCount, false);
                }

                // Not found after exhausting all pages.
                return \React\Promise\resolve(new SiblingsLoadedMsg($currentId, [], -1));
            };

            return $this->api->media(new MediaQuery(parentId: $parentId, limit: $limit, offset: $offset))
                ->then($onPage, static function (\Throwable $e): ?Msg {
                    // A rejected hunt is abandoned loudly, never silently
                    // [finding console-playback-055].
                    error_log('phlix-player: sibling hunt page fetch failed: ' . $e::class);

                    return null;
                });
        };

        return Cmd::promise(fn () => $fetchPage($startOffset, null, 0, $startOffset > 0));
    }

    /**
     * The three-slot sibling window the player consumes: prev (possibly
     * absent at season start), the current episode, next (possibly absent at
     * season end). `currentIndex` indexes into exactly this list.
     *
     * The window is stamped with the current episode's id [review
     * console-msg-009] — the id the player's arm compares against its own —
     * and with where that episode sits in the season paging (`pageOffset` +
     * `pageIndex`), which is what lets an advance hand the next hunt a
     * starting point [S-playback-022].
     */
    private static function siblingWindow(?MediaItem $prev, MediaItem $current, ?MediaItem $next, int $pageOffset, int $indexOnPage): SiblingsLoadedMsg
    {
        $list = $prev === null ? [$current] : [$prev, $current];
        $index = count($list) - 1;
        if ($next !== null) {
            $list[] = $next;
        }

        return new SiblingsLoadedMsg($current->id, $list, $index, $pageOffset, $indexOnPage);
    }

    private function nextItem(): ?MediaItem
    {
        if ($this->siblings === null || $this->currentIndex < 0) {
            return null;
        }

        return $this->siblings[$this->currentIndex + 1] ?? null;
    }

    private function prevItem(): ?MediaItem
    {
        if ($this->siblings === null || $this->currentIndex <= 0) {
            return null;
        }

        return $this->siblings[$this->currentIndex - 1] ?? null;
    }

    /**
     * Leave for another episode: report a final position + end the session +
     * tear down, then ask the App to swap in the next/prev episode's player.
     *
     * The swap-in carries this window's season-paging position as a hunt
     * seed [S-playback-022, finding console-playback-028]: the neighbour at
     * `$huntStep` (+1 forward, -1 back) sits one slot away in the same
     * paging, so its player's hunt opens there instead of re-walking the
     * season from offset 0. No seed when this player never located its
     * episode (no window, or an unlocated season) — the fresh hunt then
     * walks from zero exactly as before.
     *
     * @return array{self, ?\Closure}
     */
    private function advanceTo(MediaItem $item, int $huntStep): array
    {
        $exit = $this->exitReportCmds();
        $this->teardown();
        $seed = $this->siblingPageOffset !== null && $this->item->parentId !== null
            ? SiblingsHuntSeed::fromWindow($this->item->parentId, $this->siblingPageOffset, $this->siblingIndexOnPage, $huntStep)
            : null;
        $exit[] = Cmd::send(new PlayNextMsg($item, $seed));

        return [$this, Cmd::batch(...$exit)];
    }

    /** @return array{self, ?\Closure} */
    private function onUpNextTick(): array
    {
        // Cancelled — the viewer scrubbed back out of the ended state (or it was
        // never really active). Stop counting.
        if ($this->upNext === null || $this->inner === null || !$this->inner->ended) {
            $next = clone $this;
            $next->upNext = null;

            return [$next, null];
        }

        $remaining = $this->upNext - 1;
        if ($remaining <= 0) {
            $item = $this->nextItem();
            if ($item !== null) {
                return $this->advanceTo($item, 1);
            }
            $next = clone $this;
            $next->upNext = null;

            return [$next, null];
        }

        $next = clone $this;
        $next->upNext = $remaining;

        return [$next, $this->upNextTickCmd()];
    }

    private function upNextTickCmd(): \Closure
    {
        return Cmd::tick(1.0, static fn (): Msg => new UpNextTickMsg());
    }

    // ---- captions ------------------------------------------------------

    /**
     * Toggle captions. The track is fetched lazily on first enable (tracks →
     * the picked track when the subtitle menu pinned one, else the default →
     * WebVTT, in one Cmd); afterwards `c` just flips visibility.
     *
     * @return array{self, ?\Closure}
     */
    private function toggleCaptions(): array
    {
        // Already loaded → flip visibility.
        if ($this->captions !== null) {
            $next = clone $this;
            $next->captionsOn = !$this->captionsOn;

            return [$next, null];
        }
        // Fetched once and found nothing → nothing to toggle.
        if ($this->captionsFetched) {
            return [$this, null];
        }

        // First enable: optimistically on, kick off the fetch.
        $next = clone $this;
        $next->captionsFetched = true;
        $next->captionsOn = true;

        return [$next, $this->fetchCaptionsCmd()];
    }

    /**
     * Fetch the subtitle tracks rail, resolve the row that addresses the
     * CURRENTLY PINNED menu track (or the default/first when nothing is
     * pinned), fetch + parse its WebVTT → SubtitleVttLoadedMsg($captions).
     * If no rail row addresses the selection (or the tracks fetch fails),
     * resolves SubtitleVttLoadedMsg(null) — which clears captions honestly
     * rather than leaving another track's cues on screen. On VTT fetch or
     * parse failure the chain resolves a ShowToastMsg::error
     * ('Could not load the subtitles.') directly — errors travel out-of-band
     * as ShowToastMsg, never stored on the loaded-caption message.
     *
     * Selection-awareness is the cure for finding phlix-console-playback-005:
     * a subtitle pick re-dispatches this Cmd, and it now reads
     * $selectedSubtitleTrack instead of always taking the default row.
     * Known limitation: SubtitleVttLoadedMsg (src/Msg, outside this lane's
     * locks) carries no track identity, and two picks whose fetches overlap
     * could settle out of order — sequential Elm dispatch makes the later
     * resolution win, which matches the later pick in every same-window case.
     *
     * @return \Closure(): Msg
     */
    private function fetchCaptionsCmd(): \Closure
    {
        $id = $this->item->id;
        $selected = $this->selectedSubtitleTrack;

        return Cmd::promise(fn (): PromiseInterface => $this->api->subtitleTracks($id)->then(
            function (array $tracks) use ($id, $selected): PromiseInterface {
                $track = $selected !== null
                    ? $this->joinRailTrack($this->menuTrackById($selected), $tracks)
                    : $this->pickPreferredTrack($tracks);
                if ($track === null) {
                    return resolve(new SubtitleVttLoadedMsg(null));
                }

                return $this->api->subtitleVtt($id, $track->index)
                    ->then(
                        static function (string $vttBody): Msg {
                            try {
                                return new SubtitleVttLoadedMsg(\SugarCraft\Video\Subtitle\WebVtt::parse($vttBody));
                            } catch (\Throwable $e) {
                                return ShowToastMsg::error(Lang::t('player.subtitles_load_failed'));
                            }
                        },
                        static fn (): Msg => ShowToastMsg::error(Lang::t('player.subtitles_load_failed')),
                    );
            },
            static fn (): Msg => new SubtitleVttLoadedMsg(null),
        ));
    }

    /** The loaded menu row with this id, or null when the list no longer carries it. */
    private function menuTrackById(string $id): ?StreamSubtitleTrack
    {
        foreach ($this->subtitleTracks as $track) {
            if ($track->id === $id) {
                return $track;
            }
        }

        return null;
    }

    /**
     * Best-effort join from a playback-info menu row to the /subtitles rail
     * row that addresses the same caption payload. The two rails carry
     * disjoint DTO shapes by the S404 ruling on {@see StreamSubtitleTrack}:
     * the menu row has no index, the rail row no id. Both, however, derive
     * their embedded-text rows from the same ffmpeg ordinals over the same
     * stream order, and both raw language tags come from the same probe
     * source — so (language, codec) plus the occurrence rank within that
     * pair is the stable join key. Labels are NOT join keys: the rail uses a
     * display name, the menu row a raw tag. A miss resolves the honest
     * "no captions for this track" arm.
     *
     * @param list<SubtitleTrack> $railRows
     */
    private function joinRailTrack(?StreamSubtitleTrack $menuTrack, array $railRows): ?SubtitleTrack
    {
        if ($menuTrack === null) {
            return null;
        }

        // Occurrence rank of the pinned row among the EMBEDDED menu rows that
        // share its (language, codec) pair — external rows never join.
        $rank = 0;
        $seen = 0;
        foreach ($this->subtitleTracks as $candidate) {
            if ($candidate->source !== null) {
                continue;
            }
            if ($candidate->language !== $menuTrack->language || $candidate->codec !== $menuTrack->codec) {
                continue;
            }
            if ($candidate->id === $menuTrack->id) {
                $rank = $seen;
            }
            ++$seen;
        }

        $matches = 0;
        foreach ($railRows as $row) {
            if ($row->language !== $menuTrack->language || $row->codec !== $menuTrack->codec) {
                continue;
            }
            if ($matches === $rank) {
                return $row;
            }
            ++$matches;
        }

        return null;
    }

    /**
     * The default track (or the first) from a track list, or null when empty.
     *
     * @param list<SubtitleTrack> $tracks
     */
    private function pickDefaultTrack(array $tracks): ?SubtitleTrack
    {
        foreach ($tracks as $track) {
            if ($track->default) {
                return $track;
            }
        }

        return $tracks[0] ?? null;
    }

    /**
     * Fetch the server playback preferences (subtitle_mode + preferred
     * audio/subtitle languages) from the user settings [S-console-once-24].
     * Non-fatal like the markers fetch: a failure (other than an auth
     * expiry) settles as a null Msg, leaving the player on its legacy
     * captions-off start and default-track pick [phlix-console-once-031].
     */
    private function fetchPlaybackPrefsCmd(): \Closure
    {
        return Cmd::promise(fn (): PromiseInterface => $this->api->getPlaybackPreferences()->then(
            static fn (array $prefs): Msg => new PlaybackPrefsLoadedMsg($prefs),
            static fn (\Throwable $e): ?Msg => self::expiredOrNull($e, null),
        ));
    }

    /**
     * One-shot start-of-playback caption policy [S-console-once-24]: once BOTH
     * the server preferences and the menu subtitle list are known, arm captions
     * when `subtitle_mode` says so. Server-side the settings vocabulary
     * defaults to 'only_foreign' (WebPortalRouter); the console arms on 'on'
     * and the tolerant synonym 'always', arms conditionally on 'only_foreign'
     * (see below), and starts disabled on 'off' / 'none' / unknown / absent —
     * exactly like absent preferences.
     *
     * Guards: a user who already toggled `c` before the preferences settled
     * owns the decision (the shared captionsFetched latch keeps the policy
     * from overriding or double-fetching), and with no advertised subtitle
     * tracks there is nothing to arm — the honest no-op, never a guess.
     *
     * @return array{self, ?\Closure}
     */
    private function armCaptionsFromPrefs(self $s): array
    {
        if ($s->captionPolicyDecided || $s->captionsFetched || $s->playbackPrefs === null || $s->subtitleTracks === []) {
            return [$s, null];
        }
        $s->captionPolicyDecided = true;

        $mode = $s->playbackPrefs['subtitle_mode'] ?? null;
        $enable = $mode === 'on' || $mode === 'always'
            || ($mode === 'only_foreign' && $s->primaryAudioLooksForeign());
        if (!$enable) {
            return [$s, null];
        }

        $s->captionsFetched = true;
        $s->captionsOn = true;

        return [$s, $s->fetchCaptionsCmd()];
    }

    /**
     * 'only_foreign' read: no advertised audio track matches the preferred
     * audio language ({@see languageMatches()} owns the tag rules). A blank
     * preference or an empty track list → honest false: content is never
     * classified as foreign on a guess.
     */
    private function primaryAudioLooksForeign(): bool
    {
        $preferred = strtolower(trim((string) ($this->playbackPrefs['preferred_audio_language'] ?? '')));
        if ($preferred === '' || $this->audioTracks === []) {
            return false;
        }
        foreach ($this->audioTracks as $track) {
            if (self::languageMatches($preferred, $track->language)) {
                return false;
            }
        }

        return true;
    }

    /**
     * BCP-47 language match: primary-subtag compare after case/whitespace
     * folding ('pt-BR' folds to 'pt'), plus the 2-/3-letter ISO bridge the
     * rails mix ('en' ~ 'eng', 'ja' ~ 'jpn'). The unknown sentinels
     * 'und'/'mis' never match either side — an unspecified language is never
     * guessed to be the preferred one [phlix-console-once-031].
     */
    private static function languageMatches(string $preferred, ?string $language): bool
    {
        $base = static function (string $tag): string {
            $tag = strtolower(trim($tag));
            $dash = strpos($tag, '-');

            return $dash === false ? $tag : substr($tag, 0, $dash);
        };
        $a = $base($preferred);
        $b = $base((string) $language);
        if ($a === '' || $b === '' || $a === 'und' || $b === 'und' || $a === 'mis' || $b === 'mis') {
            return false;
        }
        if ($a === $b) {
            return true;
        }

        return (strlen($a) === 2 && str_starts_with($b, $a))
            || (strlen($b) === 2 && str_starts_with($a, $b));
    }

    /**
     * Default-track pick with the server's preferred subtitle language honored
     * [phlix-console-once-031, S-console-once-24]: a {@see languageMatches()}
     * hit on the preference wins, then the rail's own default flag, then the
     * first row. With no preference stored the pick is exactly the legacy
     * {@see pickDefaultTrack()} behavior.
     *
     * @param list<SubtitleTrack> $tracks
     */
    private function pickPreferredTrack(array $tracks): ?SubtitleTrack
    {
        $preferred = strtolower(trim((string) ($this->playbackPrefs['preferred_subtitle_language'] ?? '')));
        if ($preferred !== '') {
            foreach ($tracks as $track) {
                if (self::languageMatches($preferred, $track->language)) {
                    return $track;
                }
            }
        }

        return $this->pickDefaultTrack($tracks);
    }

    // ---- progress reporting --------------------------------------------

    /**
     * Open a playback session; on success → SessionStartedMsg. A generic
     * create failure is retried up to self::MAX_SESSION_CREATE_ATTEMPTS times
     * in total, then logs ONE error_log line and playback continues
     * session-less [finding phlix-console-playback-029]. Classified denials
     * (403 access-schedule / 429 stream-limit) surface immediately — retrying
     * a deliberate refusal would only re-earn it. Since [finding
     * phlix-console-playback-052, step S-playback-039] the retries wait on
     * the vendor {@see Backoff} ladder instead of re-POSTing back-to-back.
     */
    private function createSessionCmd(): \Closure
    {
        return Cmd::promise(fn (): PromiseInterface => $this->createSessionAttempt(1));
    }

    /**
     * One attempt at the watch-session create [finding phlix-console-playback-029]:
     * generic failures recurse until the bounded budget is exhausted, then exactly
     * one error_log line names the failure class and exactly one one-shot
     * ShowToastMsg warns that progress will not persist [finding
     * console-playback-043, S-playback-031]. Classified server denials return
     * before the retry branch and are never re-earned. The recursion waits
     * {@see self::$sessionCreateBackoff} seconds (1s, 2s, …) so a failing
     * server is not hammered with back-to-back POSTs [finding
     * phlix-console-playback-052].
     *
     * @return PromiseInterface<Msg|null>
     */
    private function createSessionAttempt(int $attempt): PromiseInterface
    {
        return $this->api->createSession(Config::deviceId())->then(
            static fn (string $sessionId): ?Msg => $sessionId !== '' ? new SessionStartedMsg($sessionId) : null,
            function (\Throwable $e) use ($attempt): Msg|PromiseInterface|null {
                // P5-S5: Surface access-schedule and stream-limit errors to the
                // viewer — classified FIRST by the machine-readable contract
                // code the server carries in the error body (phlix-contracts
                // registry: `access.scheduled`, `stream.limit_exceeded`; server
                // Response::error dual placement). The English-prose probe
                // survives only as the legacy fallback for servers predating
                // that placement — matching it alone was review m35's silent
                // null-downgrade on any server reword.
                if ($e instanceof ApiError) {
                    $code = isset($e->body['code']) && is_string($e->body['code'])
                        ? $e->body['code']
                        : '';
                    if ($e->statusCode === 403 && ($code === 'access.scheduled' || str_contains($e->getMessage(), 'AccessSchedule'))) {
                        // Constant-sentence denial [S-msg-020]: the carrier is the
                        // classification; the render arm owns the wording.
                        return new AccessScheduleDeniedMsg();
                    }
                    if ($e->statusCode === 429 && ($code === 'stream.limit_exceeded' || str_contains($e->getMessage(), 'StreamLimit'))) {
                        return new StreamLimitExceededMsg();
                    }
                }

                if ($attempt < self::MAX_SESSION_CREATE_ATTEMPTS) {
                    // Transient blips get a bounded retry — on the vendor
                    // Backoff ladder, never the old immediate re-POST
                    // [finding phlix-console-playback-052]. Backoff attempts
                    // are 1-based: this wait follows failure number $attempt.
                    $delaySeconds = $this->sessionCreateBackoff->secondsForAttempt($attempt);

                    return ($this->sessionRetryDelay)($delaySeconds)->then(
                        fn (): PromiseInterface => $this->createSessionAttempt($attempt + 1),
                    );
                }

                error_log('phlix-player: could not open a playback session after ' . $attempt . ' attempts: ' . $e::class);

                // [finding console-playback-043, S-playback-031] the fall-back to
                // local-only playback must not be silent: the viewer keeps
                // watching while nothing persists. One-shot — the latch rides
                // the shared handle because this closure captured the
                // construction-time instance; errors travel out-of-band as
                // ShowToastMsg (the fetchCaptionsCmd idiom), never as a screen
                // mutation. Playback itself still continues.
                if ($this->noticeLatches['sessionExhausted'] === true) {
                    return null; // already noticed this episode
                }
                $this->noticeLatches['sessionExhausted'] = true;

                return ShowToastMsg::warning(Lang::t('player.progress_not_saved'));
            },
        );
    }

    /** @return array{self, ?\Closure} */
    private function onSessionStarted(string $sessionId): array
    {
        // The id lives on the shared watch-state handle (see $watchState): the
        // complete/end chain retires it asynchronously, and every clone must
        // observe that the moment it lands [finding phlix-console-playback-028].
        $this->watchState['sessionId'] = $sessionId;

        // Begin the throttled progress heartbeat.
        return [$this, $this->progressTickCmd()];
    }

    /**
     * P5-S5: Access schedule blocked playback — show error and allow the user to go back.
     *
     * The sentence is rendered HERE, not carried [S-msg-020, finding
     * console-msg-021]: the denial is a constant sentence, so freezing it at
     * the emit site duplicated wording the screen already owns.
     *
     * [S-playback-003, finding console-playback-003] The denial can land while
     * the onReady auto-play child is already streaming — stop it (null-safe:
     * the session create can also deny before the player is ready) BEFORE the
     * error row shows, or ffmpeg keeps pulling a title the server just
     * refused. The stop latch also ends the frame pump: the in-flight tick
     * forwards into the stopped Player and re-arms nothing.
     *
     * @return array{self, ?\Closure}
     */
    private function onAccessScheduleDenied(): array
    {
        $this->inner?->stop();

        // A deliberate refusal is not a transient failure: the frame keeps the
        // plain esc_back hint and 'r' stays inert [S-playback-036 r1 major].
        $denied = $this->withError(Lang::t('player.access_schedule_denied'));
        $denied->retryableError = false;

        return [$denied, null];
    }

    /**
     * P5-S5: Stream limit reached — show error and allow the user to go back.
     *
     * Rendered at the arm for the same reason as {@see self::onAccessScheduleDenied()}.
     *
     * Stops the playing child for the same reason as that arm [S-playback-003,
     * finding console-playback-003]: a 429 that lands after the auto-play has
     * spawned ffmpeg must not leave the child streaming a denied title.
     *
     * @return array{self, ?\Closure}
     */
    private function onStreamLimitExceeded(): array
    {
        $this->inner?->stop();

        // Non-retryable for the same reason as the access-schedule arm
        // [S-playback-036 r1 major].
        $denied = $this->withError(Lang::t('player.stream_limit_denied'));
        $denied->retryableError = false;

        return [$denied, null];
    }

    /** @return array{self, ?\Closure} */
    private function onProgressTick(): array
    {
        // A tick landing after the session was retired (the complete/end chain
        // ran) must neither re-arm the heartbeat nor post against the closed
        // session — the chain dies here [finding phlix-console-playback-028].
        if ($this->watchState['sessionId'] === null) {
            return [$this, null];
        }

        // Report the current position (if still reportable) and re-arm the heartbeat.
        $cmds = [$this->progressTickCmd()];
        $report = $this->reportProgressCmd();
        if ($report !== null) {
            $cmds[] = $report;
        }

        return [$this, Cmd::batch(...$cmds)];
    }

    private function progressTickCmd(): \Closure
    {
        return Cmd::tick(self::PROGRESS_INTERVAL, static fn (): Msg => new ProgressTickMsg());
    }

    /** A best-effort progress POST for the current position, or null if not reportable. */
    private function reportProgressCmd(): ?\Closure
    {
        $inner = $this->inner;
        $sessionId = $this->watchState['sessionId'];
        if ($inner === null || !is_string($sessionId)) {
            return null;
        }

        $positionTicks = (int) round($inner->position() * self::TICKS_PER_SECOND);
        $durationTicks = (int) round($inner->duration() * self::TICKS_PER_SECOND);
        $isPaused = $inner->paused;
        $mediaId = $this->item->id;

        return Cmd::promise(fn (): PromiseInterface => $this->api->reportProgress($sessionId, $mediaId, $positionTicks, $durationTicks, $isPaused)->then(
            static fn (bool $ok): ?Msg => null,
            static function (\Throwable $e): ?Msg {
                // Never interrupt playback on a telemetry error — but never
                // silently [finding console-playback-081].
                error_log('phlix-player: progress report failed: ' . $e::class);

                return null;
            },
        ));
    }

    /**
     * Exit-time Cmds: a final progress report then end the session (both
     * best-effort). Empty when no session was ever opened. Public because the
     * App's quit paths drain it before tearing the stack down on a signal or
     * quit-command exit, where the screen's own Esc arm never runs
     * [review console__playback 067, S-playback-33].
     *
     * @return list<\Closure>
     */
    public function exitReportCmds(): array
    {
        $sessionId = $this->watchState['sessionId'];
        if (!is_string($sessionId)) {
            return [];
        }

        $cmds = [];
        $report = $this->reportProgressCmd();
        if ($report !== null) {
            $cmds[] = $report;
        }
        $cmds[] = Cmd::promise(fn (): PromiseInterface => $this->api->endSession($sessionId)->then(
            static fn (bool $ok): ?Msg => null,
            static function (\Throwable $e): ?Msg {
                // Best-effort exit telemetry, never silent
                // [finding console-playback-081].
                error_log('phlix-player: session end failed: ' . $e::class);

                return null;
            },
        ));

        return $cmds;
    }

    /**
     * Cmd that fires completeSession (first) then endSession, surfacing a
     * ShowToastMsg error if completeSession fails. [finding
     * phlix-console-playback-027] the failure arm no longer drops the
     * following Cmd or skips endSession: it runs a best-effort endSession and
     * resolves a BatchMsg composing the following Cmd with the toast, so the
     * auto-advance (up-next countdown / frame pump) survives a failed
     * mark-as-watched. In BOTH settle paths the shared watch-state handle is
     * retired afterwards, so the heartbeat and the exit report stop posting
     * against the closed session [finding phlix-console-playback-028].
     *
     * @return \Closure(): ?Msg
     */
    private function buildCompleteThenEndCmd(string $sessionId, ?\Closure $following): \Closure
    {
        $api = $this->api;
        $watch = $this->watchState;

        $innerPromise = $api->completeSession($sessionId)->then(
            function (bool $ok) use ($sessionId, $api, $following, $watch): PromiseInterface {
                // Chain endSession after completeSession succeeds; swallow its errors (best-effort).
                return $api->endSession($sessionId)->then(
                    static fn (bool $_): ?Msg => $following !== null ? $following() : null,
                    static fn (\Throwable $_): ?Msg => $following !== null ? $following() : null,
                )->then(static function (?Msg $advanced) use ($sessionId, $watch): ?Msg {
                    // Retire by identity: a newer id from a later rebuild is never blanked.
                    if ($watch['sessionId'] === $sessionId) {
                        $watch['sessionId'] = null;
                    }

                    return $advanced;
                });
            },
            // completeSession failed: the session is still open server-side, so
            // end it best-effort, retire the handle, and RESOLVE (never reject)
            // a batch carrying both the following Cmd and the error toast.
            function (\Throwable $e) use ($sessionId, $api, $following, $watch): Msg {
                $api->endSession($sessionId)->then(
                    static fn (bool $_): ?Msg => null,
                    static fn (\Throwable $_): ?Msg => null,
                );
                // Same retire-by-identity rule as the success arm.
                if ($watch['sessionId'] === $sessionId) {
                    $watch['sessionId'] = null;
                }

                return Cmd::batch($following, Cmd::send(ShowToastMsg::error(Lang::t('player.mark_watched_failed'))))();
            },
        );

        // Wrap in Cmd::promise so Cmd::batch can schedule it.
        return Cmd::promise(static fn (): PromiseInterface => $innerPromise);
    }

    // ---- transcode fallback --------------------------------------------

    /**
     * Direct-play failed. The first time, fall back to a server HLS transcode
     * (the file may have a codec/container ffmpeg here can't direct-play);
     * thereafter (or if the transcode path also fails) show the error.
     *
     * The first failure sentence is retained on the fallback screen and folded
     * into the final error, so the specific reason stays visible through the
     * generic transcode path [review phlix-console-playback-061].
     *
     * @return array{self, ?\Closure}
     */
    private function onPrepareFailed(string $reason): array
    {
        if (!$this->transcodeTried) {
            $next = clone $this;
            $next->transcodeTried = true;
            $next->transcoding = true;
            $next->prepareFailureReason = $reason;

            return [$next, $this->startTranscodeCmd()];
        }

        $failed = $this->withError($this->withPrepareFailure($reason));
        $failed->retryableError = true; // transient prepare failure — 'r' re-runs prepare

        return [$failed, null];
    }

    private function startTranscodeCmd(): \Closure
    {
        $id = $this->item->id;

        return Cmd::promise(fn (): PromiseInterface => $this->api->startTranscode($id)->then(
            static fn (TranscodeJob $job): Msg => new TranscodeStartedMsg($job),
            static fn (\Throwable $e): Msg => new PlayerPrepareFailedMsg(Lang::t('player.prepare_failed')),
        ));
    }

    /** @return array{self, ?\Closure} */
    private function onTranscodeStarted(TranscodeJob $job): array
    {
        $next = clone $this;
        $next->transcodeJob = $job->jobId;
        $next->transcodeProgress = $job->progress;
        $next->rememberLadder($job);

        // Already playable (a reused/complete job) → build now; else start polling.
        if ($job->isPlayable()) {
            $master = $this->resolveMediaUrl($job->masterUrl);
            $next->playedUrl = $master;

            return [$next, $this->buildPlayerCmd($master)];
        }

        // Arm the deadline ONCE, here: the poll chain it starts gives up at
        // the wall bound or the attempt cap, whichever lands first, so a
        // wedged job can never hold the viewer in 'Preparing…' forever
        // [finding phlix-console-playback-061, S-playback-048].
        $next->transcodePollAttempts = 0;
        $next->transcodePollDeadline = ($this->transcodePollNow)() + self::TRANSCODE_POLL_DEADLINE;

        return [$next, $this->transcodePollCmd()];
    }

    /**
     * Record the ABR ladder + master URL a transcode response advertised, so the
     * quality picker has real rungs to offer and an "Auto" (master) target. Only
     * overwrites the master when the job actually carried one. Mutates in place —
     * only ever called on a freshly cloned screen.
     *
     * The ONLY source `$this->variants` is ever populated from — see that
     * field's docblock for why the server's pre-flight `/playback-info` ladder
     * preview is deliberately not wired in here too.
     */
    private function rememberLadder(TranscodeJob $job): void
    {
        if ($job->variants !== []) {
            $this->variants = $job->variants;
        }
        if ($job->masterUrl !== '') {
            $this->transcodeMasterUrl = $this->resolveMediaUrl($job->masterUrl);
        }
    }

    /** @return array{self, ?\Closure} */
    private function onTranscodePoll(): array
    {
        $jobId = $this->transcodeJob;
        if ($jobId === null) {
            return [$this, null];
        }

        // Every tick is counted and clocked [finding phlix-console-playback-061,
        // S-playback-048]: past the wall deadline or the attempt cap the
        // fallback gives up through the SAME withPrepareFailure path a failed
        // job takes, so 'Preparing…' can never run forever. The counter is the
        // belt for a wall clock that steps backwards mid-poll.
        $next = clone $this;
        $next->transcodePollAttempts++;
        $expired = $next->transcodePollAttempts >= self::MAX_TRANSCODE_POLL_ATTEMPTS
            || ($next->transcodePollDeadline !== null && ($next->transcodePollNow)() > $next->transcodePollDeadline);
        if ($expired) {
            $failed = $next->withError($next->withPrepareFailure(Lang::t('player.prepare_failed')));
            $failed->retryableError = true; // the fallback timed out too — 'r' re-runs prepare

            return [$failed, null];
        }

        return [$next, Cmd::promise(fn (): PromiseInterface => $this->api->transcodeStatus($jobId)->then(
            static fn (TranscodeJob $job): Msg => new TranscodeStatusMsg($job),
            static fn (\Throwable $e): Msg => new PlayerPrepareFailedMsg(Lang::t('player.transcode_failed')),
        ))];
    }

    /** @return array{self, ?\Closure} */
    private function onTranscodeStatus(TranscodeJob $job): array
    {
        if ($job->isFailed()) {
            $failed = $this->withError($this->withPrepareFailure(Lang::t('player.prepare_failed')));
            $failed->retryableError = true; // the fallback died too — 'r' re-runs prepare

            return [$failed, null];
        }

        $next = clone $this;
        $next->transcodeProgress = $job->progress;
        $next->rememberLadder($job);

        if ($job->isPlayable()) {
            $master = $this->resolveMediaUrl($job->masterUrl);
            $next->playedUrl = $master;

            return [$next, $this->buildPlayerCmd($master)];
        }

        return [$next, $this->transcodePollCmd()];
    }

    private function transcodePollCmd(): \Closure
    {
        return Cmd::tick(self::TRANSCODE_POLL_INTERVAL, static fn (): Msg => new TranscodePollMsg());
    }

    /** @return array{self, ?\Closure} */
    private function onReady(Player $player): array
    {
        // A resize that arrived while preparing had no inner to forward to;
        // replay the CURRENT geometry now that the spawn is here, so the player
        // is laid out for the live terminal instead of its stale build-time
        // size (finding phlix-console-playback-039). Like any resize, this arms
        // the inner's debounced rebuild rather than reshaping it in place.
        $deferred = null;
        if ($this->deferredResize) {
            [$replayed, $deferred] = $player->update(new WindowSizeMsg($this->cols, $this->innerRows()));
            $player = $replayed instanceof Player ? $replayed : $player;
        }

        // Auto-play: Space toggles the inner player out of its paused initial
        // state — it starts audio and arms the tick chain. The returned Cmd is
        // that first tick, which flows back up to drive the frame pump. Alongside
        // it, open a playback session so progress can be reported.
        [$started, $tick] = $player->update(new KeyMsg(KeyType::Space));

        $next = clone $this;
        $next->inner = $started instanceof Player ? $started : $player;
        $next->deferredResize = false;
        // The player is here — the 'not ready yet' row (if it was answering a
        // swallowed keypress) has expired with the wait [finding
        // console-playback-071, S-playback-054].
        $next->notReadyHint = false;
        // A mid-playback quality switch rebuilt the player — re-seek to where the
        // viewer was (applied before resume, which is a no-op once resumed).
        if ($next->pendingSeek !== null) {
            $next->inner = $next->inner->seekToSeconds($next->pendingSeek);
            $next->pendingSeek = null;
        }
        // If the resume position resolved before the player was ready, apply it now.
        $next->applyResumeInPlace();

        // Compose the surfaced ticks: the auto-play tick, plus the replayed
        // resize's debounce arm when one was deferred (order: resize first, it
        // only schedules a timer; the frame pump follows).
        $cmds = array_values(array_filter([$deferred, $tick], static fn (?\Closure $c): bool => $c !== null));

        // The stall watch begins with the picture [finding
        // console-playback-039, S-playback-032]: sample the (possibly
        // re-seeked / resumed) playhead so the anchor is fresh, and keep
        // exactly ONE probe chain alive — a quality switch re-enters here
        // while the previous chain's sample is still in flight.
        $this->sampleStall($next);
        if (!$this->stallProbePending[0]) {
            $cmds[] = $this->armStallProbe();
        }

        // Open a playback session only the first time a player becomes ready; a
        // quality switch reuses the live session rather than spawning a duplicate.
        // Guarded on the SYNCHRONOUS $sessionRequested flag, not the async
        // $sessionId (see its docblock) — a quality-switch rebuild can become
        // ready again before the first createSession round-trip has resolved.
        if ($this->sessionRequested) {
            return [$next, $cmds === [] ? null : (count($cmds) === 1 ? $cmds[0] : Cmd::batch(...$cmds))];
        }
        $next->sessionRequested = true;
        $cmds[] = $this->createSessionCmd();

        return [$next, Cmd::batch(...$cmds)];
    }

    /**
     * The saved resume position arrived. Seek the (playing) video to it once,
     * unless it's trivial or the player isn't ready yet (then onReady applies it).
     *
     * @return array{self, ?\Closure}
     */
    private function onResumeInfo(?float $seconds): array
    {
        $next = clone $this;
        $next->resumeSeconds = $seconds;
        $next->applyResumeInPlace();

        return [$next, null];
    }

    /**
     * Seek the player to the saved resume position if one is known, the player
     * is ready, and we haven't already resumed. Operates on the current
     * instance — only ever called on a freshly cloned screen.
     */
    private function applyResumeInPlace(): void
    {
        if (
            $this->inner === null || $this->resumeApplied
            || $this->resumeSeconds === null || $this->resumeSeconds < self::RESUME_FLOOR
        ) {
            return;
        }
        $this->inner = $this->inner->seekToSeconds($this->resumeSeconds);
        $this->resumeApplied = true;
    }

    public function teardown(): void
    {
        if ($this->tornDown) {
            return;
        }
        $this->tornDown = true;
        $this->inner?->stop();
        // [S-playback-16] The screen owns the watch group: every exit door —
        // pop, Esc/q, advanceTo's swap-out (PlayNextMsg pops this screen and
        // openPlayer builds a FRESH service), and the App-owned quit
        // chokepoints — must tear the socket down AND leave the group. Before
        // this, leaving a live player orphaned an open WebSocket, the 30s
        // time-sync ping and a re-arming reconnect ladder whose timer
        // closures kept the service alive, with the server still counting us
        // as a member forever (finding phlix-console-playback-004).
        // leaveRoom() self-guards a service that never joined, so a solo
        // playback exit costs nothing, and its REST fallback (QA R-005)
        // covers a socket that was already dead at the goodbye.
        $this->syncPlayService->leaveRoom();
    }

    // ---- input ---------------------------------------------------------

    /**
     * Key law [S-playback-056, finding console-playback-074]: a letter whose
     * two cases drive different things is split — the shift rune opens the picker
     * and the plain rune acts; every other letter answers both cases alike. The
     * split letters are `S`/`s` (subtitle picker / skip intro-outro) and
     * `C`/`c` (chapter picker / captions); every unsplit letter answers both
     * its cases — `o` starts over typed either way. PlayerKeyDocsTest derives
     * each arm's case-set from this law, so an arm that gains or loses a case
     * outside it reddens the suite.
     *
     * @return array{self, ?\Closure}
     */
    private function handleKey(KeyMsg $msg): array
    {
        // While the SyncPlay modal is open it captures every keystroke.
        if ($this->syncPlayModal !== null) {
            return $this->handleSyncPlayKey($this->syncPlayModal, $msg);
        }

        // While the chapter picker is open it captures every keystroke.
        if ($this->chapterMenu !== null) {
            return $this->handleChapterMenuKey($this->chapterMenu, $msg);
        }

        // While the audio track picker is open it captures every keystroke.
        if ($this->audioTrackMenu !== null) {
            return $this->handleAudioTrackKey($this->audioTrackMenu, $msg);
        }

        // While the subtitle track picker is open it captures every keystroke.
        if ($this->subtitleTrackMenu !== null) {
            return $this->handleSubtitleTrackKey($this->subtitleTrackMenu, $msg);
        }

        // While the quality picker is open it captures every keystroke (like the
        // command palette) — navigate / pick / dismiss it before anything else.
        if ($this->qualityMenu !== null) {
            return $this->handleQualityKey($this->qualityMenu, $msg);
        }

        // While the sleep timer picker is open it captures every keystroke.
        if ($this->sleepTimerMenu !== null) {
            return $this->handleSleepTimerKey($this->sleepTimerMenu, $msg);
        }

        // 'r' retries a failed prepare [S-playback-036, finding
        // console-playback-044]: the error frame publishes the key, so the arm
        // must exist. Transient 500/timeout failures re-offer the title in
        // place instead of dumping the viewer to the library; Esc stays as-is.
        // Gated on the RETRYABLE error class, not on `$error !== null`
        // [S-playback-036 r1 major]: the error frame is also the access-
        // schedule / stream-limit denial frame, and a deliberate refusal must
        // never be re-earned by a keystroke — the hint row narrows with this
        // same flag, so the frame only publishes what it really arms.
        if ($this->error !== null && $this->retryableError && $msg->type === KeyType::Char && ($msg->rune === 'r' || $msg->rune === 'R')) {
            return $this->retryPrepare();
        }

        // Esc / q → report a final position, end the session, tear down the
        // subprocesses, and pop back to the detail screen. (Intercepted BEFORE
        // forwarding so the inner player's own quit — which would Cmd::quit the
        // whole app — never fires.) The exit Cmds are captured from the live
        // player before teardown stops it.
        if (
            $msg->type === KeyType::Escape
            || ($msg->type === KeyType::Char && ($msg->rune === 'q' || $msg->rune === 'Q'))
        ) {
            $exit = $this->exitReportCmds();
            $this->teardown();
            if ($exit === []) {
                return [$this, Cmd::send(new NavigateBackMsg())];
            }
            $exit[] = Cmd::send(new NavigateBackMsg());

            return [$this, Cmd::batch(...$exit)];
        }

        // L → leave the watch group ([S-playback-16] the explicit leave
        // control; the deleted SyncPlayLeftMsg arm never dispatched). Intercepted
        // BEFORE the not-ready gate because leaving the group is transport-
        // independent — it must work while the player is still preparing or
        // after the ladder died. Outside a room it is an honest no-op.
        if ($msg->type === KeyType::Char && ($msg->rune === 'l' || $msg->rune === 'L')) {
            return $this->onSyncPlayLeaveControl();
        }

        if ($this->inner === null) {
            // [finding console-playback-071, S-playback-054] every key that
            // reaches this gate WOULD act once the player is ready — the
            // arms above consume Esc/q and the leave control, and everything
            // below is an arm or a forward. So the press is not junk: it is
            // swallowed by the prepare wait, and silence read as a dead
            // client. The FIRST such press latches a one-line 'not ready
            // yet' row on the preparing frame; later presses change nothing
            // (the hint is already on screen) and onReady clears the latch,
            // so each preparing phase — open, quality switch, re-mint —
            // answers once.
            if (!$this->notReadyHint) {
                $next = clone $this;
                $next->notReadyHint = true;

                return [$next, null];
            }

            return [$this, null]; // transport keys do nothing until the player is ready
        }

        // f → toggle the transport chrome for an immersive, video-only view.
        if ($msg->type === KeyType::Char && ($msg->rune === 'f' || $msg->rune === 'F')) {
            $next = clone $this;
            $next->chromeHidden = !$this->chromeHidden;

            return [$next, null];
        }

        // v → open the quality picker (only when the active transcode exposed rungs).
        if ($msg->type === KeyType::Char && ($msg->rune === 'v' || $msg->rune === 'V')) {
            return $this->openQualityMenu();
        }

        // ← / → → time-based ±10s seek (overrides the inner player's frame seek).
        if ($msg->type === KeyType::Left) {
            return $this->seekBy(-10.0);
        }
        if ($msg->type === KeyType::Right) {
            return $this->seekBy(10.0);
        }

        // A → open the audio track picker (when audio tracks are available).
        if ($msg->type === KeyType::Char && ($msg->rune === 'A' || $msg->rune === 'a')) {
            return $this->openAudioTrackMenu();
        }

        // S → open the subtitle track picker (when subtitle tracks are available).
        if ($msg->type === KeyType::Char && ($msg->rune === 'S')) {
            return $this->openSubtitleTrackMenu();
        }

        // C → open the chapter picker (when chapters are available).
        if ($msg->type === KeyType::Char && ($msg->rune === 'C')) {
            return $this->openChapterMenu();
        }

        // s → skip the intro/outro segment under the playhead (if any).
        // Uppercase 'S' never reaches here: the subtitle picker arm above
        // consumes it (case law, handleKey docblock — `S`/`s` is one of the
        // two split letters: shift rune opens the picker, plain rune acts).
        if ($msg->type === KeyType::Char && ($msg->rune === 's')) {
            return $this->skipMarker();
        }

        // o → start over from the beginning (offered after an auto-resume).
        if ($msg->type === KeyType::Char && ($msg->rune === 'o' || $msg->rune === 'O')) {
            return $this->startOver();
        }

        // c → toggle captions (lazily fetching the track on first enable).
        // Uppercase 'C' never reaches here: the chapter picker arm above
        // consumes it (case law, handleKey docblock — `C`/`c` is one of the
        // two split letters: shift rune opens the picker, plain rune acts).
        if ($msg->type === KeyType::Char && ($msg->rune === 'c')) {
            return $this->toggleCaptions();
        }

        // n / p → next / previous episode (manual binge nav).
        if ($msg->type === KeyType::Char && ($msg->rune === 'n' || $msg->rune === 'N')) {
            $next = $this->nextItem();

            return $next !== null ? $this->advanceTo($next, 1) : [$this, null];
        }
        if ($msg->type === KeyType::Char && ($msg->rune === 'p' || $msg->rune === 'P')) {
            $prev = $this->prevItem();

            return $prev !== null ? $this->advanceTo($prev, -1) : [$this, null];
        }

        // W → open the "For You" recommendations screen.
        if ($msg->type === KeyType::Char && ($msg->rune === 'w' || $msg->rune === 'W')) {
            return [$this, Cmd::send(new OpenRecommendationsMsg())];
        }

        // Y → open the SyncPlay modal (create/join room).
        if ($msg->type === KeyType::Char && ($msg->rune === 'y' || $msg->rune === 'Y')) {
            return $this->openSyncPlayModal();
        }

        // Z → open the sleep timer picker.
        if ($msg->type === KeyType::Char && ($msg->rune === 'z' || $msg->rune === 'Z')) {
            return $this->openSleepTimerMenu();
        }

        // Everything else the inner player handles (Space, [ , ] , m, 0–9) → forward.
        return $this->forwardToInner($msg);
    }

    /**
     * Re-run prepare from the error frame [S-playback-036, finding
     * console-playback-044] — the player-screen shape of LoadState's
     * established retry law (clear the sentence, re-arm the wait, dispatch
     * init()). Beside the shared pair it must reset the transcode-fallback
     * flags, or a retried direct-play failure would short-circuit straight to
     * the terminal error (`$transcodeTried` still true) instead of re-offering
     * the fallback, and `resumeApplied` must fall back so the FRESH player
     * re-seeks to the saved position. `$resumeSeconds` itself is deliberately
     * kept: init() skips the rail leg while a position is held, so the retry
     * can never erase the place the viewer is returning to.
     *
     * Reachable ONLY from the retryable prepare-failure frame — the 'r' arm
     * checks `$retryableError`, so a classified denial (access-schedule /
     * stream-limit) can never re-prepare through here [S-playback-036 r1
     * major]: the denial lands after the first ready, so a retry would have
     * played the refused title session-less (`sessionRequested` is already
     * set) over a stopped player showing a frozen frame.
     *
     * @return array{self, ?\Closure}
     */
    private function retryPrepare(): array
    {
        $next = clone $this;
        $next->error = null;
        $next->loading = true;
        $next->retryableError = false;
        $next->transcodeTried = false;
        $next->transcoding = false;
        $next->transcodeJob = null;
        $next->transcodeProgress = null;
        // The previous run's poll deadline dies with it — a fresh fallback
        // re-arms the deadline + counter from now [S-playback-048].
        $next->transcodePollAttempts = 0;
        $next->transcodePollDeadline = null;
        $next->prepareFailureReason = null;
        // The previous run's signed ladder dies with the run [S-playback-036
        // r1 info]: a fresh TranscodeStartedMsg re-runs rememberLadder, and
        // until then the picker must not target the old master URL.
        $next->transcodeMasterUrl = null;
        $next->variants = [];
        $next->resumeApplied = false;
        // An explicit re-prepare is a fresh run: the decode-failure re-mint
        // ladder gets its one shot back [finding console-playback-069,
        // S-playback-053].
        $next->decodeRemintUsed = false;
        // The retry re-prepares from the item's own streamUrl() (init()'s
        // first build), so the direct-play gate reads as direct-play again.
        $next->playedUrl = null;

        return [$next, $this->init()];
    }

    /**
     * Seek the inner player by $delta seconds (time domain), re-arming the tick if it had ended.
     * On the first scrub, also fires the trickplay fetch (lazy — not on player
     * init) but only on a graphics-capable terminal: a cell-text terminal has
     * no consumer for the sprite tiles, so the fetch must not spend a request
     * there [review console-playback-040, S-playback-033].
     *
     * @return array{self, ?\Closure}
     */
    private function seekBy(float $delta): array
    {
        $inner = $this->inner;
        if ($inner === null) {
            return [$this, null];
        }

        // An ended player has stopped ticking; a normally-playing one has a tick
        // already in flight (so seeking needs no new Cmd), and a paused one stays
        // paused (no tick). Only the ended→seek case must re-arm the chain.
        $wasEnded = $inner->ended;
        $newPosition = $inner->position() + $delta;
        $seeked = $inner->seekToSeconds($newPosition);
        $broadcastCmd = $this->broadcastTransportSeek($inner->position(), $seeked->position()); // [S-console-once-30]

        $next = clone $this;
        $next->inner = $seeked;
        // A scrub MOVES the playhead: re-anchor the stall watch immediately
        // so the row clears on the gesture instead of up to a probe later
        // [finding console-playback-039, S-playback-032].
        $this->sampleStall($next);

        // Lazy trickplay fetch on first scrub — not on every render or on
        // init, and only behind the terminal graphics capability: a cell-text
        // terminal has no consumer for the sprite tiles, so it must spend zero
        // requests on them [review console-playback-040, S-playback-033].
        $cmds = $broadcastCmd !== null ? [$broadcastCmd] : [];
        if ($this->graphicsCapable && !$this->trickplayFetchAttempted) {
            $next->trickplayFetchAttempted = true;
            $cmds[] = $this->fetchTrickplay();
        }
        if ($wasEnded) {
            $cmds[] = $this->tickCmd($seeked);
        }

        return $cmds === [] ? [$next, null] : [$next, Cmd::batch(...$cmds)];
    }

    /** @return array{self, ?\Closure} */
    private function forwardToInner(Msg $msg): array
    {
        $inner = $this->inner;
        if ($inner === null) {
            return [$this, null];
        }

        [$updated, $cmd] = $inner->update($msg);
        $nextInner = $updated instanceof Player ? $updated : $inner;

        // A FRESH decode failure (the vendor's M12/M3 choke converts the typed
        // FfmpegDecodeFailure into an ended player carrying the sanitized
        // sentence — the null→non-null transition is the console-side
        // detector). Over an expired-suspect signed URL this is the one case
        // the server can cure without the viewer noticing: re-resolve the
        // item once for a freshly minted URL, re-seek to the last position and
        // keep playing, BEFORE the ended/up-next and completion arms below
        // treat the crashed session as a finished episode [finding
        // console-playback-069, S-playback-053].
        if ($nextInner->failure !== null && $inner->failure === null) {
            $reminted = $this->remintAfterDecodeFailure($inner);
            if ($reminted !== null) {
                return $reminted;
            }
        }

        // Space reached the inner player and flipped its pause flag → a real
        // user transport toggle ([S-console-once-30]): the host broadcasts it
        // to the group. Digits/seek keys handled inside the inner player do
        // not flip the flag, so they fall through untouched here.
        if (
            $msg instanceof KeyMsg && $msg->type === KeyType::Space
            && $nextInner->paused !== $inner->paused
        ) {
            $broadcastCmd = $this->broadcastTransportToggle(!$nextInner->paused, $nextInner);
            if ($broadcastCmd !== null) {
                $cmd = Cmd::batch($cmd, $broadcastCmd);
            }
        }

        $next = clone $this;
        $next->inner = $nextInner;
        // Position-vs-walltime stall watch: every pump tick samples the
        // playhead, so a live stream re-anchors continuously and the row
        // can only appear once ~STALL_THRESHOLD_SECONDS of ticks have
        // carried it nowhere [finding console-playback-039, S-playback-032].
        $this->sampleStall($next);

        // The episode just ended → start the up-next countdown if there's a next one.
        // completeSession must be called BEFORE endSession, exactly as in the natural-end path.
        if ($nextInner->ended && !$inner->ended && $this->upNext === null && $this->nextItem() !== null) {
            $next->upNext = self::UP_NEXT_COUNTDOWN;
            $sessionId = $this->watchState['sessionId'];
            if (is_string($sessionId)) {
                $next->completeSent = true;

                return [$next, $this->buildCompleteThenEndCmd($sessionId, $this->upNextTickCmd())];
            }

            return [$next, $this->upNextTickCmd()];
        }

        // Fire completeSession once when playback reaches self::COMPLETE_THRESHOLD of the duration, or its natural end.
        if (!$this->completeSent) {
            $duration = $nextInner->duration();
            $position = $nextInner->position();
            if ($nextInner->ended || ($duration > 0 && $position / $duration >= self::COMPLETE_THRESHOLD)) {
                $sessionId = $this->watchState['sessionId'];
                if (is_string($sessionId)) {
                    $next->completeSent = true;

                    return [$next, $this->buildCompleteThenEndCmd($sessionId, $cmd)];
                }
            }
        }

        return [$next, $cmd];
    }

    // ---- stall watch (finding console-playback-039, S-playback-032) ----

    /**
     * Sample the position-vs-walltime stall watch onto a freshly cloned
     * screen, mutating it in place (the clone-mutate idiom — the caller
     * owns $screen).
     *
     * The law: with play REQUESTED, a playhead that has not advanced for
     * {@see STALL_THRESHOLD_SECONDS} renders a 'Buffering' row until the
     * next observed advance. Two freezes are deliberately excluded —
     * a deliberate PAUSE (the viewer asked for the still frame) and a CLEAN
     * end of stream (the playhead reached the length it promised, or the
     * length was never known and nothing distinguishes an end from a wedge
     * — the honest answer is silence). A stream that stalls MID-playback is
     * exactly the case the vendored decoder cannot tell apart from an end
     * (its bounded fill answers null for both): its playhead stops short of
     * the declared duration, and that gap is the evidence this watch reads.
     */
    private function sampleStall(self $screen): void
    {
        $inner = $screen->inner;
        if ($inner === null) {
            return;
        }

        // Parked states: pause and clean end. Clear any open verdict so a
        // resume (or a late sample after the end fold) re-anchors fresh.
        $duration = $inner->duration();
        $position = $inner->position();
        if (
            $inner->paused
            || ($inner->ended && ($duration <= 0.0 || $position >= $duration - self::STALL_END_TOLERANCE))
        ) {
            $screen->stallAnchorPosition = null;
            $screen->stallAnchorTime = null;
            $screen->stallBuffering = false;

            return;
        }

        // Any playhead MOVE (first sample included) re-anchors and clears
        // the row — including a backwards seek: the stall signature is the
        // SAME position across samples, not a lower one.
        if ($screen->stallAnchorPosition === null || $position !== $screen->stallAnchorPosition) {
            $screen->stallAnchorPosition = $position;
            $screen->stallAnchorTime = ($this->stallNow)();
            $screen->stallBuffering = false;

            return;
        }

        // Frozen playhead, play requested: the anchor is the last observed
        // advance — the row speaks once the freeze outlives the threshold.
        if (
            !$screen->stallBuffering
            && ($this->stallNow)() - $screen->stallAnchorTime >= self::STALL_THRESHOLD_SECONDS
        ) {
            $screen->stallBuffering = true;
        }
    }

    /**
     * The 1 Hz stall-watch heartbeat [finding console-playback-039,
     * S-playback-032]: the frame pump dies the moment the inner stops
     * advancing (pause, end, stalled-decode end), so without this probe the
     * watch would freeze WITH the picture and never see the threshold
     * cross. Each probe samples and re-arms; the central tornDown guard is
     * the chain's end, and the shared in-flight latch keeps a quality-
     * switch onReady from spawning a second concurrent chain.
     *
     * @return array{self, ?\Closure}
     */
    private function onStallProbe(): array
    {
        $next = clone $this;
        $this->stallProbePending[0] = false;
        $this->sampleStall($next);

        return [$next, $this->armStallProbe()];
    }

    /** Arm the next stall-watch sample (and mark it in flight). */
    private function armStallProbe(): \Closure
    {
        $this->stallProbePending[0] = true;

        return Cmd::tick(self::STALL_PROBE_INTERVAL, static fn (): Msg => new StallProbeMsg());
    }

    // ---- decode-failure re-mint ladder ----------------------------------

    /**
     * Cure a mid-playback decode failure over an expired-suspect signed URL
     * by re-resolving the item ONCE [finding console-playback-069,
     * S-playback-053]. Returns null when the ladder declines — the failure
     * was not an expired direct-play URL, or the one shot is already spent —
     * and the caller adopts the failed player exactly as before (the vendor
     * error row, never a loop).
     *
     * The server re-mints `stream_url` on every media-item read (phlix-server
     * MediaItemController::show), so a fresh GET of the item is a fresh
     * signature; the mobile client's re-mint rung (S-mnative-034) established
     * the same law device-side. On acceptance the crashed child is stopped
     * (no leaked ffmpeg), the last position is preserved through the same
     * {@see $pendingSeek} machinery the quality switch re-uses, and the
     * screen shows 'Preparing…' while the re-mint round-trip settles. The
     * rebuild rides the existing PlayerReadyMsg/PlayerPrepareFailedMsg pair:
     * an echo/empty mint (or any fetch failure) falls through to the
     * prepare-failure path — transcode fallback first, then the error frame —
     * so the viewer never sits on a silently dead frame.
     *
     * The direct-play gate is `$this->playedUrl === null` — the URL the live
     * inner was actually built from, recorded at every build-dispatch site
     * that mutates a surviving clone — not `!$this->transcodeTried`: the
     * viewer's manual quality switch deliberately clears that latch
     * [S-playback-029, finding console-playback-035], so a rung player CAN
     * sit under a not-yet-tried flag, and gating there would suspect-check
     * (and cure through) the item's stale `streamUrl()` instead of the URL
     * that actually failed [S-playback-053 r1 major]. A rung failure never
     * arms the ladder at all: its cure is an ITEM re-resolve, and minting a
     * fresh direct-play URL under a hand-picked rung would tear the pick
     * down while `selectedQuality` stayed set — so the ladder stays the
     * direct-play rescue it was scoped to be.
     *
     * @param Player $failed  the player as it was when the tick/key arrived
     *
     * @return array{self, ?\Closure}|null
     */
    private function remintAfterDecodeFailure(Player $failed): ?array
    {
        $erroredUrl = $this->streamUrl();
        if (
            $this->decodeRemintUsed || $this->playedUrl !== null
            || $erroredUrl === '' || !$this->signedUrlLooksExpired($erroredUrl)
        ) {
            return null;
        }

        $position = $failed->position();
        $failed->stop(); // the crashed child is closed before the replacement spawns

        $next = clone $this;
        $next->decodeRemintUsed = true; // one re-mint per playback run — never loops
        $next->inner = null;            // renders 'Preparing…' while the mint settles
        // Re-seed the last position through the established rebuild seam; the
        // below-floor/resume law matches applyQualitySelection().
        $next->pendingSeek = ($position > 0.0 && ($position > self::RESUME_FLOOR || $this->resumeApplied))
            ? $position
            : null;

        $remintCmd = Cmd::promise(function (): PromiseInterface {
            return $this->api->mediaItem($this->item->id)->then(
                /** @return Msg|PromiseInterface<Msg> buildPlayer's promise flattens through React */
                function (MediaItem $fresh) {
                    $reminted = $this->resolveMediaUrl($fresh->streamUrl ?? '');
                    $erroredUrl = $this->streamUrl();
                    // Echo law (S-mnative-034): a mint that answers with the
                    // same dead signature, or nothing usable, is not a cure —
                    // fall through to the prepare-failure path instead of
                    // re-spawning on the URL that just failed.
                    if ($reminted === '' || $reminted === $erroredUrl) {
                        return new PlayerPrepareFailedMsg(Lang::t('player.start_failed'));
                    }

                    return $this->buildPlayer($reminted);
                },
                static fn (\Throwable $e): Msg => new PlayerPrepareFailedMsg(
                    ExceptionSentences::contextOnly(Lang::t('player.start_failed'), $e),
                ),
            );
        });

        return [$next, $remintCmd];
    }

    /**
     * Is $url a signed stream URL whose `exp` (unix seconds, as minted by
     * phlix-server's SignedUrl::mint) has already passed? A URL without a
     * parseable exp carries no expiry to suspect, so it answers false and the
     * failure keeps today's behaviour verbatim — the ladder fires only where
     * an expired bearer signature is the plausible cause [finding
     * console-playback-069, S-playback-053].
     */
    private function signedUrlLooksExpired(string $url): bool
    {
        $query = parse_url($url, PHP_URL_QUERY);
        if (!is_string($query) || $query === '') {
            return false;
        }

        parse_str($query, $params);
        $exp = $params['exp'] ?? null;

        return is_string($exp) && is_numeric($exp) && (float) $exp <= ($this->signedUrlNow)();
    }

    // ---- quality picker ------------------------------------------------

    /**
     * Open the quality overlay over the live player. A direct-played / legacy
     * item has no ladder to choose from: the press answers with the localized
     * nothing-available toast instead of vanishing silently [S-playback-42].
     *
     * @return array{self, ?\Closure}
     */
    private function openQualityMenu(): array
    {
        if ($this->variants === []) {
            return [$this, Cmd::send(ShowToastMsg::info(Lang::t('player.nothing_available')))];
        }

        $next = clone $this;
        $next->qualityMenu = QualityMenu::open($this->variants, $this->selectedQuality, $this->cols, $this->rows);

        return [$next, null];
    }

    /**
     * Drive the open quality overlay: ↑/↓ move, Enter picks, Esc / q dismisses.
     * Any other key is swallowed so it doesn't leak to the player behind it.
     *
     * @return array{self, ?\Closure}
     */
    private function handleQualityKey(QualityMenu $menu, KeyMsg $msg): array
    {
        if (
            $msg->type === KeyType::Escape
            || ($msg->type === KeyType::Char && ($msg->rune === 'q' || $msg->rune === 'Q'))
        ) {
            $next = clone $this;
            $next->qualityMenu = null;

            return [$next, null];
        }
        if ($msg->type === KeyType::Up) {
            $next = clone $this;
            $next->qualityMenu = $menu->up();

            return [$next, null];
        }
        if ($msg->type === KeyType::Down) {
            $next = clone $this;
            $next->qualityMenu = $menu->down();

            return [$next, null];
        }
        if ($msg->type === KeyType::Enter) {
            return $this->applyQualitySelection($menu);
        }

        return [$this, null];
    }

    /**
     * Apply the highlighted quality: rebuild the player from the pinned rung's
     * signed playlist (or, for "Auto", the master multi-variant stream), stopping
     * the old ffmpeg first (no leak) and re-seeking to the current position. When
     * no target URL is known the menu just closes.
     *
     * The switch is also a fresh prepare for the transcode-fallback state: the
     * auto fallback's `$transcodeTried` latch is cleared here (and only here —
     * the automatic retry ladder stays sticky), so a rung the viewer picked by
     * hand can re-offer the fallback instead of landing the terminal error over
     * the stream that was working moments before [S-playback-029, finding
     * console-playback-035].
     *
     * @return array{self, ?\Closure}
     */
    private function applyQualitySelection(QualityMenu $menu): array
    {
        $rendition = $menu->selectedRendition();
        $url = $rendition?->url;
        $target = ($menu->isAuto() || $url === null || $url === '')
            ? $this->transcodeMasterUrl
            : $this->resolveMediaUrl($url);

        if ($target === null || $target === '') {
            $next = clone $this;
            $next->qualityMenu = null;

            return [$next, null];
        }

        $position = $this->inner?->position();
        $this->inner?->stop(); // stop the old subprocess before spawning the replacement

        $next = clone $this;
        $next->qualityMenu = null;
        $next->selectedQuality = $menu->isAuto() ? null : $rendition?->id;
        $next->inner = null; // show "Preparing…" while the new quality spins up
        // A user-initiated rebuild is a fresh prepare — the fallback
        // diagnostic no longer describes what the screen is waiting for.
        $next->prepareFailureReason = null;
        // The switch is the viewer's OWN retry, so it clears the auto
        // fallback's one-shot latch [S-playback-029, finding
        // console-playback-035]: without this a rung picked by hand after the
        // fallback had run re-triggers the tried-guard on the rebuild's first
        // hiccup and lands the terminal error over a stream that worked
        // seconds before. The automatic ladder (onPrepareFailed) stays
        // sticky — only explicit switches re-arm the fallback.
        $next->transcodeTried = false;
        // Below the resume floor the rebuild normally starts fresh, but when
        // the resume already landed the playhead is real progress the hint
        // and anchors still believe, so the pre-switch position re-seeds the
        // fresh player [S-playback-029, finding console-playback-077].
        $next->pendingSeek = ($position !== null && $position > 0.0
            && ($position > self::RESUME_FLOOR || $this->resumeApplied)) ? $position : null;

        // The rung/master URL is what is now playing — the decode-failure
        // re-mint gate reads this [S-playback-053 r1 major].
        $next->playedUrl = $target;

        return [$next, $this->buildPlayerCmd($target)];
    }

    // ---- audio track picker --------------------------------------------

    /**
     * Open the audio track overlay. With no audio tracks available the press
     * answers with the localized nothing-available toast rather than a silent
     * no-op [S-playback-42]. The overlay is a VIEWER: there is no audio sink
     * wired to a pick (see
     * {@see applyAudioTrackSelection()}), so nothing is pinned and the menu
     * always pre-highlights the first track.
     *
     * @return array{self, ?\Closure}
     */
    private function openAudioTrackMenu(): array
    {
        if ($this->audioTracks === []) {
            return [$this, Cmd::send(ShowToastMsg::info(Lang::t('player.nothing_available')))];
        }

        $next = clone $this;
        $next->audioTrackMenu = AudioTrackList::open($this->audioTracks, null, $this->cols, $this->rows);

        return [$next, null];
    }

    /**
     * Drive the open audio track overlay: ↑/↓ move, Enter picks, Esc / q dismisses.
     *
     * @return array{self, ?\Closure}
     */
    private function handleAudioTrackKey(AudioTrackList $menu, KeyMsg $msg): array
    {
        if (
            $msg->type === KeyType::Escape
            || ($msg->type === KeyType::Char && ($msg->rune === 'q' || $msg->rune === 'Q'))
        ) {
            $next = clone $this;
            $next->audioTrackMenu = null;

            return [$next, null];
        }
        if ($msg->type === KeyType::Up) {
            $next = clone $this;
            $next->audioTrackMenu = $menu->up();

            return [$next, null];
        }
        if ($msg->type === KeyType::Down) {
            $next = clone $this;
            $next->audioTrackMenu = $menu->down();

            return [$next, null];
        }
        if ($msg->type === KeyType::Enter) {
            return $this->applyAudioTrackSelection($menu);
        }

        return [$this, null];
    }

    /**
     * "Apply" the highlighted audio track: close the overlay and disclose the
     * limitation. The console has no audio sink wired to a selection (finding
     * phlix-console-playback-005) — pinning a track id nothing observable, a
     * write-only lie, so the pick now tells the user plainly that switching
     * is not available here instead.
     *
     * @return array{self, ?\Closure}
     */
    private function applyAudioTrackSelection(AudioTrackList $menu): array
    {
        $next = clone $this;
        $next->audioTrackMenu = null;

        return [$next, Cmd::send(ShowToastMsg::warning(Lang::t('player.audio_switching_unavailable')))];
    }

    // ---- sleep timer ---------------------------------------------------

    /**
     * Open the sleep timer picker overlay.
     *
     * @return array{self, ?\Closure}
     */
    private function openSleepTimerMenu(): array
    {
        $next = clone $this;
        $next->sleepTimerMenu = SleepTimerMenu::open($this->sleepTimer->selectedPresetIndex(), $this->cols, $this->rows);

        return [$next, null];
    }

    /**
     * Drive the open sleep timer overlay: ↑/↓ move, Enter picks, Esc / q dismisses.
     *
     * @return array{self, ?\Closure}
     */
    private function handleSleepTimerKey(SleepTimerMenu $menu, KeyMsg $msg): array
    {
        if (
            $msg->type === KeyType::Escape
            || ($msg->type === KeyType::Char && ($msg->rune === 'q' || $msg->rune === 'Q'))
        ) {
            $next = clone $this;
            $next->sleepTimerMenu = null;

            return [$next, null];
        }
        if ($msg->type === KeyType::Up) {
            $next = clone $this;
            $next->sleepTimerMenu = $menu->up();

            return [$next, null];
        }
        if ($msg->type === KeyType::Down) {
            $next = clone $this;
            $next->sleepTimerMenu = $menu->down();

            return [$next, null];
        }
        if ($msg->type === KeyType::Enter) {
            return $this->applySleepTimerSelection($menu);
        }

        return [$this, null];
    }

    /**
     * Apply the highlighted sleep timer selection: start the timer or cancel.
     *
     * @return array{self, ?\Closure}
     */
    private function applySleepTimerSelection(SleepTimerMenu $menu): array
    {
        $next = clone $this;
        $next->sleepTimerMenu = null;

        if ($menu->isCancel()) {
            ['timer' => $canceledTimer, 'cmd' => $cmd] = $this->sleepTimer->cancel();
            $next->sleepTimer = $canceledTimer;

            return [$next, $cmd];
        }

        $presetIndex = $menu->selectedPresetIndex();
        ['timer' => $startedTimer, 'cmd' => $cmd] = $this->sleepTimer->startFromPreset($presetIndex);
        $next->sleepTimer = $startedTimer;

        return [$next, $cmd];
    }

    /**
     * Handle sleep timer tick — dispatch the next tick and update the display.
     *
     * @return array{self, ?\Closure}
     */
    private function onSleepTimerTick(SleepTimerTickMsg $msg): array
    {
        ['timer' => $tickedTimer, 'cmd' => $cmd] = $this->sleepTimer->tick();
        $next = clone $this;
        $next->sleepTimer = $tickedTimer;

        return [$next, $cmd];
    }

    /**
     * Handle sleep timer fire — pause playback and tell the viewer why the
     * frame froze [finding console-playback-037, S-playback-031]. The notice is
     * one-shot per episode: the latch rides the shared handle, so a re-dispatch
     * of the fire (or a clone rebuild) cannot toast twice, while the next
     * playback run gets a fresh screen and a fresh notice.
     *
     * @return array{self, ?\Closure}
     */
    private function onSleepTimerFire(): array
    {
        $inner = $this->inner;
        if ($inner === null) {
            return [$this, null];
        }

        $next = clone $this;
        $next->inner = $inner->pause();

        if ($this->noticeLatches['sleepTimerExpired'] === true) {
            return [$next, null]; // already noticed this episode
        }
        $this->noticeLatches['sleepTimerExpired'] = true;

        return [$next, Cmd::send(ShowToastMsg::info(Lang::t('player.sleep_timer_expired')))];
    }

    // ---- subtitle track picker -----------------------------------------

    /**
     * Open the subtitle track overlay. With no subtitle tracks available the
     * press answers with the localized nothing-available toast rather than a
     * silent no-op [S-playback-42].
     *
     * @return array{self, ?\Closure}
     */
    private function openSubtitleTrackMenu(): array
    {
        if ($this->subtitleTracks === []) {
            return [$this, Cmd::send(ShowToastMsg::info(Lang::t('player.nothing_available')))];
        }

        $next = clone $this;
        $next->subtitleTrackMenu = SubtitleTrackList::open($this->subtitleTracks, $this->selectedSubtitleTrack, $this->cols, $this->rows);

        return [$next, null];
    }

    /**
     * Drive the open subtitle track overlay: ↑/↓ move, Enter picks, Esc / q dismisses.
     *
     * @return array{self, ?\Closure}
     */
    private function handleSubtitleTrackKey(SubtitleTrackList $menu, KeyMsg $msg): array
    {
        if (
            $msg->type === KeyType::Escape
            || ($msg->type === KeyType::Char && ($msg->rune === 'q' || $msg->rune === 'Q'))
        ) {
            $next = clone $this;
            $next->subtitleTrackMenu = null;

            return [$next, null];
        }
        if ($msg->type === KeyType::Up) {
            $next = clone $this;
            $next->subtitleTrackMenu = $menu->up();

            return [$next, null];
        }
        if ($msg->type === KeyType::Down) {
            $next = clone $this;
            $next->subtitleTrackMenu = $menu->down();

            return [$next, null];
        }
        if ($msg->type === KeyType::Enter) {
            return $this->applySubtitleTrackSelection($menu);
        }

        return [$this, null];
    }

    /**
     * Apply the highlighted subtitle track selection (or "Off").
     *
     * Finding phlix-console-playback-015: the "Off" row now actually turns
     * captions OFF — it used to pin a null selection while leaving captionsOn
     * (and the on-screen cues) untouched.
     * Finding phlix-console-playback-005: an embedded pick re-dispatches
     * fetchCaptionsCmd(), which addresses the PINNED row's rail index — the
     * cues on screen become that track's. Downloaded-external rows cannot be
     * addressed through the /subtitles index rail (S404 DTO ruling; see
     * {@see joinRailTrack()}), so the pick is honestly refused with a
     * localized notice instead of faking an enable with another track's cues.
     *
     * @return array{self, ?\Closure}
     */
    private function applySubtitleTrackSelection(SubtitleTrackList $menu): array
    {
        $next = clone $this;
        $next->subtitleTrackMenu = null;

        if ($menu->isOff()) {
            // The pin and visibility clear; a previously fetched cue set stays
            // loaded — a later 'c' toggles visibility of the loaded set
            // regardless of the pin (pre-existing lineage, disclosed r1-i2).
            $next->selectedSubtitleTrack = null;
            $next->captionsOn = false;

            return [$next, null];
        }

        $trackId = $menu->selectedId();
        $track = $trackId === null ? null : $this->menuTrackById($trackId);
        if ($track === null || $track->source !== null) {
            // External row (or a selection that vanished): keep the prior
            // caption state untouched and say why this one cannot open.
            return [$next, Cmd::send(ShowToastMsg::warning(Lang::t('player.subtitle_external_unavailable')))];
        }

        $next->selectedSubtitleTrack = $trackId;
        $next->captionsOn = true;
        $next->captionsFetched = true;

        return [$next, $next->fetchCaptionsCmd()];
    }

    // ---- chapter picker -------------------------------------------------

    /**
     * Open the chapter picker overlay. With no chapters available the press
     * answers with the localized nothing-available toast rather than a silent
     * no-op [S-playback-42].
     *
     * @return array{self, ?\Closure}
     */
    private function openChapterMenu(): array
    {
        if ($this->markers === null || $this->markers->chapters === []) {
            return [$this, Cmd::send(ShowToastMsg::info(Lang::t('player.nothing_available')))];
        }

        $position = $this->inner?->position() ?? 0.0;
        $next = clone $this;
        $next->chapterMenu = ChapterList::open($this->markers->chapters, $position, $this->cols, $this->rows);

        return [$next, null];
    }

    /**
     * Drive the open chapter overlay: ↑/↓ move, Enter picks, Esc / q dismisses.
     *
     * @return array{self, ?\Closure}
     */
    private function handleChapterMenuKey(ChapterList $menu, KeyMsg $msg): array
    {
        if (
            $msg->type === KeyType::Escape
            || ($msg->type === KeyType::Char && ($msg->rune === 'q' || $msg->rune === 'Q'))
        ) {
            $next = clone $this;
            $next->chapterMenu = null;

            return [$next, null];
        }
        if ($msg->type === KeyType::Up) {
            $next = clone $this;
            $next->chapterMenu = $menu->up();

            return [$next, null];
        }
        if ($msg->type === KeyType::Down) {
            $next = clone $this;
            $next->chapterMenu = $menu->down();

            return [$next, null];
        }
        if ($msg->type === KeyType::Enter) {
            return $this->applyChapterSelection($menu);
        }

        return [$this, null];
    }

    /**
     * Apply the highlighted chapter selection — seek to the chapter's start.
     *
     * @return array{self, ?\Closure}
     */
    private function applyChapterSelection(ChapterList $menu): array
    {
        $chapter = $menu->selectedChapter();
        if ($chapter === null || $this->inner === null) {
            $next = clone $this;
            $next->chapterMenu = null;

            return [$next, null];
        }

        // The re-arm discipline seekBy/skipMarker/startOver already honour: a
        // normally-playing chain has a tick already in flight, so arming another
        // here double-ticks (the pump runs at 2× speed). Only the ended→pick
        // case — the chain had stopped — must re-arm.
        // [finding phlix-console-playback-034]
        $wasEnded = $this->inner->ended;

        $next = clone $this;
        $next->chapterMenu = null;
        $seeked = $this->inner->seekToSeconds($chapter->start);
        $broadcastCmd = $this->broadcastTransportSeek($this->inner->position(), $seeked->position()); // [S-console-once-30]
        $next->inner = $seeked;

        $cmds = array_filter([$broadcastCmd, $wasEnded ? $this->tickCmd($seeked) : null]);

        return [$next, $cmds === [] ? null : Cmd::batch(...$cmds)];
    }

    // ---- SyncPlay modal -------------------------------------------------

    /**
     * Open the SyncPlay modal, loading public rooms first.
     *
     * @return array{self, ?\Closure}
     */
    private function openSyncPlayModal(): array
    {
        $next = clone $this;
        $next->syncPlayModal = SyncPlayModal::open([], $this->cols, $this->rows);

        // Load public rooms asynchronously - returns a Cmd that resolves to a Msg
        $loadRooms = Cmd::promise(
            fn (): PromiseInterface => $this->api->listSyncPlayGroups()->then(
                static fn (array $rooms): Msg => new SyncPlayGroupsLoadedMsg($rooms),
                static fn (\Throwable $e): Msg => new SyncPlayFailedMsg(ExceptionSentences::composed(Lang::t('syncplay.ctx_load_failed'), $e, 'Could not load rooms')),
            ),
        );

        return [$next, $loadRooms];
    }

    /**
     * Drive the open SyncPlay modal: ↑/↓ move, Enter picks, Esc / q dismisses
     * (in the typing state q/Q are text — only Esc dismisses there).
     *
     * @return array{self, ?\Closure}
     */
    private function handleSyncPlayKey(SyncPlayModal $menu, KeyMsg $msg): array
    {
        // [S-playback-026 / console-playback-032] Typing state appends FIRST:
        // while the room-name field is open (state 1), every modifier-free
        // character is text, never a command — ctrl/alt combos still carry
        // commands, not text [review console__tuispec, M-CONSOLE-65]. The quit
        // arm used to run above the append arm, so 'q'/'Q' backed out of the
        // creation form mid-name and the 'p'/'P' quiet-party toggle flipped
        // public/private inside the string — naming a room 'Quiet party'
        // emitted 'uiet art' and could quit the dialog as a side effect.
        // Escape is not a Char, so it still reaches the cancel arm below (the
        // form's hint row advertises it). The 'p'/'P' toggle arm is removed
        // outright, not merely gated: its target SyncPlayModal::togglePublic()
        // only acts in the typing state, so an arm excluded from that state
        // would have no state left to fire in. The create form's public
        // default stands (see the modal's isPublic label — a view, per
        // [S-console-once-07]).
        if ($msg->type === KeyType::Char && !$msg->ctrl && !$msg->alt && $menu->state() === 1) {
            $next = clone $this;
            $next->syncPlayModal = $menu->appendChar($msg->rune);

            return [$next, null];
        }

        // Escape or q → close the modal. In the typing state only Escape
        // reaches here — the append-first arm above claims q/Q as text.
        if (
            $msg->type === KeyType::Escape
            || ($msg->type === KeyType::Char && ($msg->rune === 'q' || $msg->rune === 'Q'))
        ) {
            // If in creation state (state=1), go back to list; otherwise close
            if ($menu->state() === 1) {
                $next = clone $this;
                $next->syncPlayModal = $menu->cancel();

                return [$next, null];
            }
            $next = clone $this;
            $next->syncPlayModal = null;

            return [$next, null];
        }

        // Up/Down navigation in list state
        if ($menu->state() === 0) {
            if ($msg->type === KeyType::Up) {
                $next = clone $this;
                $next->syncPlayModal = $menu->up();

                return [$next, null];
            }
            if ($msg->type === KeyType::Down) {
                $next = clone $this;
                $next->syncPlayModal = $menu->down();

                return [$next, null];
            }
        }

        // Enter: select current item
        if ($msg->type === KeyType::Enter) {
            [$modalAfterSelect, $action] = $menu->select();

            $next = clone $this;
            $next->syncPlayModal = $modalAfterSelect;

            if ($action === null) {
                return [$next, null];
            }

            if ($action === 'create') {
                // Create a new room
                $roomName = $modalAfterSelect->roomName() ?? '';
                $isPublic = $modalAfterSelect->isPublic();
                $next->syncPlayModal = $modalAfterSelect->joining();

                // [S-console-once-07] The wire carries no is_public — the
                // server's create vocabulary is {name, password?, memberName?}
                // and the modal collects no password yet, so this creates the
                // (open) group the server actually gets asked for; the local
                // isPublic label below stays a view, not a wire field.
                $createCmd = Cmd::promise(
                    fn (): PromiseInterface => $this->api->createSyncPlayGroup($roomName)->then(
                        static function ($session) use ($roomName, $isPublic): Msg {
                            return new SyncPlayJoinedMsg(new SyncPlayGroup(
                                $session->roomId,
                                $roomName,
                                $isPublic,
                                1,
                            ));
                        },
                        static fn (\Throwable $e): Msg => new SyncPlayFailedMsg(ExceptionSentences::composed(Lang::t('syncplay.ctx_create_failed'), $e, 'Could not create room')),
                    ),
                );

                return [$next, $createCmd];
            }

            // Joining a room [S-playback-07 / playback-019]: Enter no longer runs its
            // own joinSyncPlayGroup REST call — that row POSTed the join twice per
            // direct join (once here, once more through onSyncPlayJoined's joinRoom).
            // joinRoom is the single joiner: hand the selected list row straight to
            // the join handler, which runs the one REST join + socket connect. The
            // row carries the group's real name/member count [playback-055]; the
            // old optimistic ack-shape fabricated the generic default_group_name.
            $rooms = $modalAfterSelect->rooms();
            $row = $rooms[$modalAfterSelect->cursor() - 1] ?? null;

            return $this->onSyncPlayJoined(
                $row ?? new SyncPlayGroup($action, Lang::t('syncplay.default_group_name'), true, 1),
            );
        }

        // Backspace in creation state
        if ($msg->type === KeyType::Backspace && $menu->state() === 1) {
            $next = clone $this;
            $next->syncPlayModal = $menu->backspace();

            return [$next, null];
        }

        // Any other key in error state: dismiss
        if ($menu->state() === 3) {
            $next = clone $this;
            $next->syncPlayModal = null;

            return [$next, null];
        }

        return [$this, null];
    }

    // ---- SyncPlay message handlers --------------------------------------

    /**
     * Handle rooms list loaded - update the modal with rooms.
     *
     * @param list<SyncPlayGroup> $rooms
     * @return array{self, ?\Closure}
     */
    private function onSyncPlayGroupsLoaded(array $rooms): array
    {
        if ($this->syncPlayModal === null) {
            return [$this, null];
        }

        // Refresh only on the rooms-list view. The list load is async, so a
        // late SyncPlayGroupsLoadedMsg from a slow server used to replace the
        // modal unconditionally — wiping a half-typed room name, a join in
        // flight (state 2) or an error the user is still reading (state 3).
        // [review console__playback-036]
        if ($this->syncPlayModal->state() !== 0) {
            return [$this, null];
        }

        $next = clone $this;
        $next->syncPlayModal = SyncPlayModal::open($rooms, $this->cols, $this->rows);

        return [$next, null];
    }

    /**
     * Land a join selection / success: close the modal, mirror the room, and run
     * the single REST join + socket connect through {@see SyncPlayService::joinRoom}.
     *
     * Reached two ways [S-playback-07]: the create flow's SyncPlayJoinedMsg (the
     * create REST already ran, this performs the first join POST) and the modal
     * Enter join line called directly with the picked list row (this IS the join).
     *
     * @return array{self, ?\Closure}
     */
    private function onSyncPlayJoined(SyncPlayGroup $room): array
    {
        $next = clone $this;
        $next->syncPlayModal = null;
        $next->syncPlayRoomName = $room->name;
        $next->syncPlayMemberCount = $room->memberCount;
        $next->syncPlayStatus = Lang::t('syncplay.status_connecting');
        // New room, new adoption: the first group_state of THIS join re-runs
        // the §10.2 anchor seek (previous room's flag must not carry over).
        $next->syncPlayAnchorAdopted = false;
        // New room, new correction state: nudges of the previous room do not
        // carry over ([S-console-once-32]).
        $next->syncPlayRate = 1.0;
        // Previous room's queue/chat/typing legs must not paint the new overlay.
        $next->syncPlayOverlayInfo = null;
        $next->syncPlayOverlayChat = null;
        // A live join ends any terminal degradation of the previous room
        // [finding console-playback-038, S-playback-031].
        $next->syncPlayDegraded = false;

        // The socket join is async and its rejection used to be discarded —
        // every failed join vanished silently. Route it through the Cmd
        // channel instead of the service-callback queue: the queue writes to
        // the instance captured at init time while update() stacks clones, so
        // queued events can orphan after a state transition; Cmd msgs always
        // reach the live loop. The row goes along so the service mirrors it
        // into currentRoom [playback-055].
        return [$next, Cmd::promise(
            fn (): PromiseInterface => $this->syncPlayService->joinRoom($room->id, $room)->then(
                static fn (): ?Msg => null,
                static fn (\Throwable $e): Msg => new SyncPlayFailedMsg(
                    ExceptionSentences::composed(Lang::t('syncplay.ctx_join_failed'), $e),
                ),
            ),
        )];
    }

    /**
     * Whether THIS console may broadcast a transport command to the
     * watch group ([S-console-once-30] / finding phlix-console-once-037):
     * only an in-room host. The player was receive-only before this
     * wiring — the service's senders existed but no control path called
     * them, so the host's Space/seek presses moved only the local player
     * while followers drifted. Followers deliberately never emit (the
     * host is the single authority for the group clock); solo playback
     * never emits either.
     */
    private function syncPlayMayBroadcast(): bool
    {
        return $this->syncPlayService->isInRoom() && $this->syncPlayService->isHost();
    }

    /**
     * Broadcast a host-side play/pause toggle ([S-console-once-30]). The
     * position is read from the post-toggle inner player so the group
     * state matches what the host sees. The service's senders apply
     * their own NOT_HOST gate as a second line of defense.
     *
     * A refused SEND surfaces (finding phlix-console-playback-015, step
     * S-playback-012): the trio used to return SENT whenever a socket
     * object existed, so a dead half-open write moved the host's player
     * while the group never heard — invisible theater again, just one
     * layer down. A SEND_FAILED outcome now rides back as an error toast
     * (the same ShowToastMsg door every other SyncPlay failure uses);
     * the local toggle stands — the host DID toggle, only the broadcast
     * was lost.
     *
     * @return ?\Closure a Cmd emitting the failure toast, null on success
     *                  or when this member may not broadcast at all
     */
    private function broadcastTransportToggle(bool $playing, Player $inner): ?\Closure
    {
        if (!$this->syncPlayMayBroadcast()) {
            return null;
        }

        $positionMs = self::syncPlayPositionMs($inner->position());

        return self::syncPlaySendOutcome(
            $playing
                ? $this->syncPlayService->sendPlay($positionMs)
                : $this->syncPlayService->sendPause($positionMs),
        );
    }

    /**
     * Broadcast a host-side seek ([S-console-once-30]) from the pre-seek
     * to the post-seek position, mirroring the service's sendSeek()
     * contract. Automated mutations (resume prompt, quality re-apply,
     * sleep timer, the auto-play dispatch on ready) stay local by
     * design — this is called only from user-driven transport paths.
     *
     * @return ?\Closure a Cmd emitting the failure toast, null on success
     *                  or when this member may not broadcast at all
     */
    private function broadcastTransportSeek(float $fromSeconds, float $toSeconds): ?\Closure
    {
        if (!$this->syncPlayMayBroadcast()) {
            return null;
        }

        return self::syncPlaySendOutcome($this->syncPlayService->sendSeek(
            self::syncPlayPositionMs($fromSeconds),
            self::syncPlayPositionMs($toSeconds),
        ));
    }

    /**
     * The one surface for a control-send outcome (finding
     * phlix-console-playback-015): SENT rides nothing; every refusal
     * arms a toast carrying the outcome's translated wording. The
     * key-literal catalog law lives in the enum's refusalMessage().
     *
     * @return ?\Closure
     */
    private static function syncPlaySendOutcome(SyncPlayControlResult $result): ?\Closure
    {
        if (!$result->isRefusal()) {
            return null;
        }

        return Cmd::send(ShowToastMsg::error((string) $result->refusalMessage()));
    }

    /** Seconds (float) to the wire's integer milliseconds ([S-console-once-30]). */
    private static function syncPlayPositionMs(float $seconds): int
    {
        return (int) round($seconds * 1000.0);
    }

    /**
     * The explicit leave control ([S-playback-16]): a keypress leaves the
     * watch group NOW — {@see SyncPlayService::leaveRoom()} sends the goodbye
     * over the socket when it is live and falls back to the REST leave when
     * it is dead — and the overlay mirror is reset on the model the loop
     * keeps. The service emits no disconnect echo for an intentional leave
     * (its handlers are silenced before close, S-playback-06), so the mirror
     * reset here is the whole UI story: the overlay vanishes on the next
     * render and the status row reads not-in-group.
     *
     * @return array{self, ?\Closure}
     */
    private function onSyncPlayLeaveControl(): array
    {
        if (!$this->syncPlayService->isInRoom()) {
            return [$this, null];
        }

        $this->syncPlayService->leaveRoom();

        $next = clone $this;
        $next->syncPlayRoomName = null;
        $next->syncPlayMemberCount = 0;
        $next->syncPlayStatus = Lang::t('syncplay.status_not_in_group');
        // No room, no adoption debt — the next join's first group_state owns it.
        $next->syncPlayAnchorAdopted = false;
        // No room, no correction either ([S-console-once-32]).
        $next->syncPlayRate = 1.0;
        // The departed room's queue/chat/typing legs die with it.
        $next->syncPlayOverlayInfo = null;
        $next->syncPlayOverlayChat = null;

        return [$next, null];
    }

    /**
     * Handle SyncPlay failure - show error in modal or close and toast.
     *
     * @return array{self, ?\Closure}
     */
    private function onSyncPlayFailed(string $reason): array
    {
        if ($this->syncPlayModal !== null) {
            $next = clone $this;
            $next->syncPlayModal = $this->syncPlayModal->withError($reason);

            return [$next, null];
        }

        // Modal closed (the join was kicked off from the accepted-room path):
        // a silent drop here hid every socket failure. Toast it — App::update
        // renders ShowToastMsg over the live player.
        return [$this, Cmd::send(ShowToastMsg::error(Lang::t('player.syncplay_error', ['message' => $reason])))];
    }

    /**
     * Handle member joined - update member count.
     *
     * @return array{self, ?\Closure}
     */
    private function onSyncPlayMemberJoined(SyncPlayUser $member): array
    {
        $next = clone $this;
        $next->syncPlayMemberCount = $this->syncPlayService->getMemberCount();
        $next->syncPlayStatus = $this->syncPlayService->getSyncStatus();

        return [$next, null];
    }

    /**
     * Handle member left - update member count.
     *
     * @return array{self, ?\Closure}
     */
    private function onSyncPlayMemberLeft(string $memberId): array
    {
        $next = clone $this;
        // Read the authoritative roster plain, like the joined/group-state
        // handlers: handleGroupState rebuilds the members list BEFORE it
        // diffs and fires this callback, so getMemberCount() already
        // excludes the leaver — the old `max(1, count - 1)` subtracted a
        // second time and an N-member roster rendered N-2 after one
        // departure. [review console__playback-020]
        $next->syncPlayMemberCount = $this->syncPlayService->getMemberCount();
        $next->syncPlayStatus = $this->syncPlayService->getSyncStatus();

        return [$next, null];
    }

    /**
     * Handle playback command from SyncPlay host - pause/play/seek the player.
     *
     * Position adoption law (SPEC §5; finding phlix-console-once-044, step
     * S-console-once-36): every arm drives the playhead to the command's
     * position. Older builds discarded `position` for play/pause, so the
     * group's playhead stayed behind at my local resume point while the
     * status icon flipped. The DTO has already normalized the wire stamp to
     * milliseconds (SPEC §4); a trusted non-zero stamp feeds the §5
     * adjusted-position interpolation — the group advanced by the drift-aware
     * elapsed time since the host took the snapshot. An untrusted or absent
     * stamp adopts verbatim: interpolating elapsed time from a bogus
     * magnitude is exactly the mis-seek this law exists to kill.
     *
     * Pause honors the TimeSync consumer law — while the group is paused the
     * commanded position is HELD, so the pause arm seeks to the anchor and
     * pauses on top of it rather than pausing wherever I happened to be.
     *
     * Bounded-correction law (SPEC §5 advance-law input contract, finding
     * phlix-console-once-012, step S-cononce-012): the interpolation goes
     * through the service's bounded helper, so a correction inside the ±1 s
     * floor uncertainty plus the drift tolerance never becomes a seek — the
     * commanded position is adopted raw and the drop is logged. A jump the
     * pair does explain still seeks to the adjusted anchor.
     *
     * Frame-pump re-arm law [finding phlix-console-playback-002, S-playback-002]:
     * the pump is self-sustaining only while the inner plays, so a command that
     * RESUMES a dead pump (paused or ended) must arm the next tick — seekBy's
     * ended→seek re-arm, applied to remote traffic. Without it the host's play
     * flips the status line to "Synced" and the picture never moves again.
     *
     * @return array{self, ?\Closure}
     */
    private function onSyncPlayPlaybackCommand(SyncPlayPlaybackCommand $command): array
    {
        if ($this->inner === null) {
            return [$this, null];
        }

        $next = clone $this;

        // seekBy's re-arm law (finding phlix-console-playback-002): the frame
        // pump is self-sustaining ONLY while the inner plays — a pause or the
        // end of stream leaves updateTick() with no follow-up Cmd, and a
        // remote command never passes the inner's own Space-key resume arm.
        // So the pump is dead exactly when the pre-command inner was paused
        // or ended, and only a command that resumes play may arm a fresh tick
        // (a still-playing inner already has one in flight — appending a
        // second would double-pump the frame chain).
        $wasPumpDead = $this->inner->paused || $this->inner->ended;
        $wasEnded = $this->inner->ended;

        $targetMs = $command->position;
        if ($command->timestamp > 0) {
            $targetMs = $this->syncPlayService->getBoundedAdjustedPlaybackPosition($command->position, $command->timestamp);
        }

        $positionSeconds = max(0, $targetMs) / 1000.0;

        $cmd = null;

        switch ($command->type) {
            case 'pause':
                $next->inner = $this->inner->seekToSeconds($positionSeconds)->pause();
                $next->syncPlayStatus = Lang::t('syncplay.status_paused');
                break;

            case 'play':
                $next->inner = $this->inner->seekToSeconds($positionSeconds)->play();
                // The 'Synced' badge is a claim about MY clock, not about
                // the arriving frame (finding phlix-console-playback-067,
                // step S-playback-012): an untrained or fossil estimator
                // has no right to it — the honest line while the sync lane
                // has not produced a fresh accepted sample is 'Syncing…',
                // the same predicate the command senders gate server_time
                // on. The playhead adoption below is unaffected.
                $next->syncPlayStatus = $this->syncPlayService->isClockTrained()
                    ? Lang::t('syncplay.status_synced')
                    : Lang::t('syncplay.status_syncing');
                if ($wasPumpDead) {
                    $cmd = $this->tickCmd($next->inner);
                }
                break;

            case 'seek':
                $next->inner = $this->inner->seekToSeconds($positionSeconds);
                // Same badge law as the play arm above (finding
                // phlix-console-playback-067).
                $next->syncPlayStatus = $this->syncPlayService->isClockTrained()
                    ? Lang::t('syncplay.status_synced')
                    : Lang::t('syncplay.status_syncing');
                if ($wasEnded) {
                    $cmd = $this->tickCmd($next->inner);
                }
                break;
        }

        // The commanded transport change moves (or parks) the playhead:
        // sample so a remote resume re-anchors the stall watch without
        // waiting a probe [finding console-playback-039, S-playback-032].
        $this->sampleStall($next);

        return [$next, $cmd];
    }

    /**
     * Handle a directed nudge ([S-console-once-32], finding
     * phlix-console-once-039): store and surface the clamped rate the service
     * accepted. The SPEC policy is rate-limited correction — never a seek —
     * and the service is the clamp SSOT ([0.9, 1.1], honest-domain law: a
     * non-numeric or out-of-band rate never lands). This console cannot
     * re-time the video itself: the vendored sugar-video Player has no public
     * speed seam (only its own key handler mutates speed, at 0.25 steps), so
     * the terminal client joins the Roku client in the SPEC R-SP-W2-04
     * "consumer that cannot set playbackRate" class. The rate is honestly
     * surfaced (overlay suffix) and recorded; closing the seam is the vendor
     * decision R-SP-W2-04 stays open for. A group echo never reaches here —
     * echoes carry no nudge, and absence of a nudge is deliberately NOT a
     * reset (open decision: holding the last rate until the room identity
     * changes is the console's documented stance).
     *
     * @return array{self, ?\Closure}
     */
    private function onSyncPlayNudge(float $rate): array
    {
        $next = clone $this;
        $next->syncPlayRate = $rate;

        return [$next, null];
    }

    /**
     * Handle host changed - update overlay.
     *
     * @return array{self, ?\Closure}
     */
    private function onSyncPlayHostChanged(string $newHostId): array
    {
        $next = clone $this;
        $next->syncPlayStatus = $this->syncPlayService->getSyncStatus();

        return [$next, null];
    }

    /**
     * Handle group state sync - update member count and status from service state.
     *
     * First state of a join additionally adopts the group anchor under the
     * SPEC §10.2 joiner clause (finding phlix-console-once-044): the stored
     * playback_position is sought verbatim, because the wire carries that
     * field with no as-of stamp and a §5 interpolation would be invented
     * precision. Later states are overlay-only (see syncPlayAnchorAdopted).
     *
     * The adoption arm also consults the folded playback state: a group that
     * is PAUSED holds its anchor, so joining mid-pause chains pause() on top
     * of the seek — exactly what the pause arm of
     * {@see self::onSyncPlayPlaybackCommand()} does for a commanded pause
     * (finding phlix-console-playback-036, step S-playback-030). Without it
     * an auto-playing joiner would run on past the anchor it just adopted.
     *
     * @return array{self, ?\Closure}
     */
    private function onSyncPlayGroupState(): array
    {
        $next = clone $this;
        $next->syncPlayMemberCount = $this->syncPlayService->getMemberCount();
        $next->syncPlayStatus = $this->syncPlayService->getSyncStatus();

        if (!$this->syncPlayAnchorAdopted && $this->inner !== null && $this->syncPlayService->isInRoom()) {
            $adopted = $this->inner->seekToSeconds($this->syncPlayService->getPlaybackPosition() / 1000.0);
            if ($this->syncPlayService->getPlaybackState() === 'paused') {
                $adopted = $adopted->pause();
            }
            $next->inner = $adopted;
            $next->syncPlayAnchorAdopted = true;
        }

        return [$next, null];
    }

    /**
     * Handle a room-context frame (queue/chat/typing/group list) - repaint
     * the overlay context lines from the service getters [finding
     * phlix-console-once-034]. Count-then-show floor: queue depth and typing
     * peers share one line, latest chat gets its own.
     *
     * @return array{self, ?\Closure}
     */
    private function onSyncPlayRoomContext(): array
    {
        $next = clone $this;
        $next->syncPlayMemberCount = $this->syncPlayService->getMemberCount();
        $next->syncPlayStatus = $this->syncPlayService->getSyncStatus();

        $parts = [];
        $queue = $this->syncPlayService->getQueueCount();
        if ($queue > 0) {
            $parts[] = Lang::t('syncplay.overlay_queue', ['count' => (string) $queue]);
        }
        $typing = $this->syncPlayService->getTypingNames();
        if ($typing !== []) {
            $parts[] = Lang::t('syncplay.overlay_typing', ['names' => implode(', ', $typing)]);
        }
        $next->syncPlayOverlayInfo = $parts === [] ? null : implode('  ·  ', $parts);

        $chat = $this->syncPlayService->getLatestChat();
        $next->syncPlayOverlayChat = $chat === null
            ? null
            : Lang::t('syncplay.overlay_chat', ['name' => $chat['sender'], 'message' => $chat['message']]);

        return [$next, null];
    }

    /**
     * Handle disconnected - update overlay.
     *
     * The `wasIntentional` echo arriving while the service no longer holds a
     * room is the TERMINAL verdict: the reconnect ladder ran out and
     * {@see SyncPlayService::attemptReconnect()} walked the membership down
     * BEFORE echoing (the S-console-once-35 state-clean-first doctrine), while
     * a rung's socket close echoes `true` with the session still live. A dead
     * group used to surface only as the small overlay line — invisible under
     * `f` — so the terminal arm now also arms the degraded glyph and, once per
     * episode, a warning toast [finding console-playback-038, S-playback-031].
     *
     * @return array{self, ?\Closure}
     */
    private function onSyncPlayDisconnected(bool $wasIntentional): array
    {
        $next = clone $this;
        $next->syncPlayStatus = $wasIntentional ? Lang::t('syncplay.status_not_in_group') : Lang::t('syncplay.status_reconnecting');
        // The rung re-joins after a drop; its first fresh group_state re-adopts
        // the anchor under SPEC §10.1/§10.2 — the pre-drop flag must not
        // swallow that seek.
        $next->syncPlayAnchorAdopted = false;
        // A dropped link also drops the correction authority: the next room's
        // nudges start from honest 1.0 ([S-console-once-32]).
        $next->syncPlayRate = 1.0;

        if (!$wasIntentional || $this->syncPlayService->isInRoom()) {
            return [$next, null]; // recoverable rung: overlay line is the whole story
        }

        $next->syncPlayDegraded = true;
        if ($this->noticeLatches['groupLost'] === true) {
            return [$next, null]; // already noticed this episode
        }
        $this->noticeLatches['groupLost'] = true;

        return [$next, Cmd::send(ShowToastMsg::warning(Lang::t('syncplay.group_lost')))];
    }

    /** @return array{self, ?\Closure} */
    private function onResize(int $cols, int $rows): array
    {
        $next = clone $this;
        $next->cols = $cols;
        $next->rows = $rows;
        if ($this->audioTrackMenu !== null) {
            $next->audioTrackMenu = $this->audioTrackMenu->resizedTo($cols, $rows);
        }
        if ($this->subtitleTrackMenu !== null) {
            $next->subtitleTrackMenu = $this->subtitleTrackMenu->resizedTo($cols, $rows);
        }
        if ($this->chapterMenu !== null) {
            $next->chapterMenu = $this->chapterMenu->resizedTo($cols, $rows);
        }
        if ($this->qualityMenu !== null) {
            $next->qualityMenu = $this->qualityMenu->resizedTo($cols, $rows);
        }
        if ($this->syncPlayModal !== null) {
            $next->syncPlayModal = $this->syncPlayModal->resizedTo($cols, $rows);
        }
        if ($this->sleepTimerMenu !== null) {
            $next->sleepTimerMenu = $this->sleepTimerMenu->resizedTo($cols, $rows);
        }

        if ($this->inner !== null) {
            [$nextInner, $cmd] = $this->inner->update(new WindowSizeMsg($cols, $next->innerRows()));
            $next->inner = $nextInner instanceof Player ? $nextInner : $this->inner;

            return [$next, $cmd];
        }

        // Still preparing — there is no inner player to forward to yet. Remember
        // that the geometry moved so onReady replays the CURRENT size when the
        // spawn lands, instead of leaving it at its stale build-time layout
        // (finding phlix-console-playback-039).
        $next->deferredResize = true;

        return [$next, null];
    }

    // ---- rendering -----------------------------------------------------

    /**
     * The rendered chrome row for $name, recomposed only when the caller-
     * computed $key moved [finding phlix-console-playback-044]. The key must
     * enumerate every input $build reads — that discipline is the memo's whole
     * staleness surface, so each builder inlines its own dependency list.
     */
    private function chromeLine(string $name, string $key, \Closure $build): string
    {
        $memo = $this->chromeMemo[$name] ?? null;
        if ($memo !== null && $memo[0] === $key) {
            return $memo[1];
        }

        $line = $build();
        $this->chromeMemo[$name] = [$key, $line];
        $this->chromeBuildCount++;

        return $line;
    }

    /** The active caption, centered, while captions are on — else a blank line. */
    private function captionLine(Player $inner): string
    {
        if (!$this->captionsOn || $this->captions === null) {
            return '';
        }
        $text = $this->captions->cueAt($inner->position());
        if ($text === null || $text === '') {
            return '';
        }

        // Cue text and row width are the only inputs, so consecutive ticks inside
        // one cue ride the memo — the cell-aware truncation and centering are
        // recomposed only when the cue or the geometry moves.
        $cols = $this->cols;

        return $this->chromeLine('caption', $cols . '|' . $text, static function () use ($text, $cols): string {
            // CU-054 sibling: the caption rides a full frame row, so it truncates
            // and pads by conservative cells — a ▶/⏸ inside cue text the scorer
            // calls 1 cell is charged 2 by an emoji-aware terminal, which would
            // push the row to cols+1, DECAWM-wrap it, and scroll the pixel
            // payloads out from under the absolute chrome.
            $truncated = DisplayCells::truncate(str_replace("\n", '  ', $text), max(1, $cols - 2));
            $pad = max(0, intdiv($cols - DisplayCells::string($truncated), 2));

            return str_repeat(' ', $pad) . Style::new()->bold()->render($truncated);
        });
    }

    /** The progress bar with chapter ticks. */
    private function scrubberLine(Player $inner): string
    {
        $position = $inner->position();
        $duration = $inner->duration();
        // Only chapter starts land in the bar (Scrubber::chapterCell); the
        // fingerprint is that dependency list, stored WITH the markers at load
        // so the O(chapters) implode rides a marker-set change instead of
        // running per tick [finding phlix-console-playback-063, S-playback-050].
        $chapters = $this->chapters();

        return $this->chromeLine(
            'scrubber',
            $position . '|' . $duration . '|' . $this->cols . '|' . $this->chapterFingerprint,
            fn (): string => Scrubber::of($position, $duration, $this->cols, $chapters)->render(),
        );
    }

    /**
     * The scrubber's chapter dependency list: the comma-joined starts of the
     * marker set. Built once at marker load ({@see handleMsg()}), never per
     * frame [S-playback-050].
     *
     * @param list<Chapter> $chapters
     */
    private static function chapterStartsFingerprint(array $chapters): string
    {
        return implode(',', array_map(static fn (Chapter $chapter): float => $chapter->start, $chapters));
    }

    /** play/pause glyph + title + a contextual resume/skip prompt + the key hints. */
    private function statusLine(Player $inner): string
    {
        // The only position-sensitive parts are the resume/skip prompts, so the
        // prompt string itself rides the key: ticks where no prompt, state, or
        // geometry moved perform zero `Lang::t` lookups (finding
        // phlix-console-playback-044). Every input composeStatusLine() reads is
        // enumerated below — the key IS that function's argument list.
        // The stall row outranks every contextual prompt [finding
        // console-playback-039, S-playback-032]: a frozen picture is the
        // louder truth. The Lang::t spend rides the buffering branch only
        // — the zero-lookup law for normal ticks (finding
        // phlix-console-playback-044) is untouched. A live resume hint then
        // wins over the skip prompt (resume usually clears the intro).
        $prompt = $this->stallBuffering
            ? Lang::t('player.buffering')
            : ($this->resumeHint($inner) ?? $this->skipPrompt($inner));
        $next = $this->nextItem();

        $key = implode('|', [
            $this->upNext !== null && $inner->ended ? 'u' : 's',
            $inner->paused ? 'paused' : 'playing',
            $inner->ended ? 'ended' : 'live',
            $this->upNext ?? '-',
            $next !== null ? $this->episodeLabel($next) : '-',
            $prompt,
            $this->captionsOn ? 'cc-on' : 'cc-off',
            // The chip's raw inputs (never rungChip() itself — the memo key is
            // built on EVERY tick and must spend zero Lang::t lookups, the
            // finding phlix-console-playback-044 law this key exists for).
            $this->variants === [] ? 'direct' : ('tc:' . ($this->selectedQuality ?? 'auto')),
            $this->markers !== null && $this->markers->chapters !== [] ? 'ch' : '-',
            $this->audioTracks !== [] ? 'au' : '-',
            $this->subtitleTracks !== [] ? 'su' : '-',
            $this->prevItem() !== null ? 'pv' : '-',
            $this->sleepTimer->isActive() ? $this->sleepTimer->formatRemaining() : '-',
            $this->item->name,
            $this->cols,
        ]);

        return $this->chromeLine('status', $key, fn (): string => $this->composeStatusLine($inner, $prompt));
    }

    /**
     * The normal status row's composition — pure string work, invoked only on a
     * status-memo miss ({@see chromeLine}). $prompt is the caller's resolved
     * resume/skip text, already part of the memo key.
     */
    private function composeStatusLine(Player $inner, string $prompt): string
    {
        // End of episode: the up-next countdown replaces the normal status line
        // (only while actually ended — scrubbing back reveals the normal line).
        if ($this->upNext !== null && $inner->ended) {
            return $this->upNextLine();
        }

        $glyph = $inner->paused ? '⏸' : '▶';
        $nav = $this->nextItem() !== null ? Lang::t('player.hint_next') : '';
        $prev = $this->prevItem() !== null ? Lang::t('player.hint_prev') : '';
        $cc = $this->captionsOn ? Lang::t('player.hint_captions_on') : Lang::t('player.hint_captions_off');
        $quality = $this->variants !== [] ? Lang::t('player.hint_quality') : '';
        $chapters = $this->markers !== null && $this->markers->chapters !== [] ? Lang::t('player.hint_chapters') : '';
        $audio = $this->audioTracks !== [] ? Lang::t('player.hint_audio') : '';
        $subs = $this->subtitleTracks !== [] ? Lang::t('player.hint_subs') : '';
        $sleepTimerDisplay = $this->sleepTimer->isActive()
            ? Lang::t('player.hint_sleep') . $this->sleepTimer->formatRemaining()
            : '';

        // [findings console-playback-070/072, S-playback-054] the strip is
        // composed from the CURRENT state: the live-rung chip names what is
        // serving the picture, and every picker/episode chip rides only while
        // its key is really armed (chapter/audio/subtitle pickers, the p arm).
        // The budget ladder keeps the ALWAYS-true affordances first: the
        // `q/Esc back` tail and the cc state never drop, the transport main
        // row survives while it fits, and the state chips fill what is left in
        // priority order, yielding from the tail. The title keeps its natural
        // width but is capped so the core strip never runs off the frame — the
        // old fixed cols-60 budget let the composed row overrun the terminal,
        // and the row-level truncate then ate the KEY HINTS themselves (the
        // tail) before the title ever gave up a cell.
        $back = Lang::t('player.hint_back');
        $core = Lang::t('player.hint_main') . $cc . $back;
        $lead = DisplayCells::string($glyph . ' ')
            + DisplayCells::string($prompt) + DisplayCells::string(' · ');
        $title = Width::truncate(
            $this->item->name,
            max(self::STATUS_TITLE_FLOOR, $this->cols - $lead - DisplayCells::string($core)),
        );

        $hint = '';
        $free = $this->cols - $lead
            - DisplayCells::string($title) - DisplayCells::string($cc) - DisplayCells::string($back);
        $main = Lang::t('player.hint_main');
        if (DisplayCells::string($main) <= $free) {
            $hint = $main;
            $free -= DisplayCells::string($main);
        }
        $hint .= $cc;

        $chip = $this->rungChip();
        if (DisplayCells::string($chip) > $free) {
            $chip = $this->rungChip(brief: true);
        }

        if (DisplayCells::string($chip) <= $free) {
            $hint .= $chip;
            $free -= DisplayCells::string($chip);
        }

        foreach ([$quality, $nav, $prev, $sleepTimerDisplay, $chapters, $audio, $subs] as $frag) {
            if ($frag === '') {
                continue;
            }

            if (DisplayCells::string($frag) > $free) {
                break;
            }

            $hint .= $frag;
            $free -= DisplayCells::string($frag);
        }
        $hint .= $back;

        $line = sprintf('%s %s%s · %s', $glyph, $title, $prompt, $hint);

        // CU-054: these lines ride the full frame width and lead with ▶/⏸, so
        // truncate by conservative cells — a ⏸ the scorer calls 1 cell is
        // charged 2 by an emoji-aware terminal, which would push the row to
        // cols+1, wrap it, and scroll the pixel payloads out from under the
        // absolute chrome.
        return Style::new()->bold()->render(DisplayCells::truncate($line, max(1, $this->cols)));
    }

    /**
     * The live-rung chip [finding console-playback-072, S-playback-054]: a
     * compact statement of WHICH source is serving the picture — '  direct'
     * for the item's own stream (the $variants law: the ladder populates ONLY
     * from a live transcode job, so an empty ladder is the direct-play
     * verdict), '  {rung} · transcode' for a pinned rung, with 'auto' while
     * server-driven ABR owns the pick. Same 'Preparing…' chrome no longer
     * means the same picture. $brief drops the '· transcode' tail for the
     * width-starved arm — the rung alone still says the picture is served by
     * the ladder, not the source.
     */
    private function rungChip(bool $brief = false): string
    {
        if ($this->variants === []) {
            return Lang::t('player.chip_direct');
        }

        $rung = $this->selectedQuality ?? Lang::t('player.chip_auto');

        return $brief
            ? Lang::t('player.chip_rung_brief', ['rung' => $rung])
            : Lang::t('player.chip_rung', ['rung' => $rung]);
    }

    /** "▶ Up next: S01E03 The Title · starting in 7 seconds…   n play now   q/Esc back". */
    private function upNextLine(): string
    {
        $next = $this->nextItem();
        $title = $next !== null ? $this->episodeLabel($next) : '';
        // The countdown names its unit and inflects through the house
        // _one/_many scheme [S-playback-017, finding console-playback-022].
        $seconds = (int) ($this->upNext ?? 0);
        $line = Lang::t(
            $seconds === 1 ? 'player.up_next_banner_one' : 'player.up_next_banner_many',
            ['title' => $title, 'seconds' => $seconds],
        );

        // CU-054: these lines ride the full frame width and lead with ▶/⏸, so
        // truncate by conservative cells — a ⏸ the scorer calls 1 cell is
        // charged 2 by an emoji-aware terminal, which would push the row to
        // cols+1, wrap it, and scroll the pixel payloads out from under the
        // absolute chrome.
        return Style::new()->bold()->render(DisplayCells::truncate($line, max(1, $this->cols)));
    }

    /** "S01E03 The Title" for an episode, else its name. */
    private function episodeLabel(MediaItem $episode): string
    {
        if ($episode->seasonNumber !== null && $episode->episodeNumber !== null) {
            $code = sprintf('S%02dE%02d', $episode->seasonNumber, $episode->episodeNumber);
            $name = ($episode->episodeTitle !== null && $episode->episodeTitle !== '') ? $episode->episodeTitle : $episode->name;

            return $name !== '' ? "{$code} {$name}" : $code;
        }

        return $episode->name;
    }

    /** "   s Skip Intro/Outro" when the playhead is in a skip window, else ''. */
    private function skipPrompt(Player $inner): string
    {
        $skip = $this->markers?->skipLabel($inner->position());

        return $skip !== null ? "   s {$skip}" : '';
    }

    /** "   ↺ Resumed from m:ss · o start over" for a while after an auto-resume, else ''. */
    private function resumeHint(Player $inner): ?string
    {
        if (!$this->resumeApplied || $this->resumeSeconds === null) {
            return null;
        }
        // Dismiss once the viewer is well past the resume point.
        if ($inner->position() > $this->resumeSeconds + self::RESUME_HINT_WINDOW) {
            return null;
        }

        return Lang::t('player.resumed_from', ['position' => self::clock($this->resumeSeconds)]);
    }

    /** Seconds → "m:ss" (or "h:mm:ss" past an hour). */
    private static function clock(float $seconds): string
    {
        return Clock::format((int) round($seconds));
    }

    /** @return list<\Phlix\Console\Api\Dto\Chapter> */
    private function chapters(): array
    {
        return $this->markers->chapters ?? [];
    }

    /** Resolve the item's signed stream URL against the server base (handles a relative path). */
    private function streamUrl(): string
    {
        return $this->resolveMediaUrl($this->item->streamUrl ?? '');
    }

    /** Rows available for content inside the frame (CHROME_ROWS of chrome reserved). */
    private function innerRows(): int
    {
        return max(4, $this->rows - self::CHROME_ROWS);
    }

    private function tickCmd(Player $player): \Closure
    {
        $fps = $player->fps > 0.0 ? $player->fps : 24.0;

        return Cmd::tick(1.0 / $fps, static fn (): Msg => new VideoTickMsg());
    }


    /**
     * Fold the retained first prepare-failure sentence ahead of a
     * fallback-path error so BOTH render — the generic transcode wording on
     * its own would erase the diagnostic [review phlix-console-playback-061].
     * A no-op when nothing was retained, or when the incoming reason already
     * carries it (a repeated failure with the same sentence).
     */
    private function withPrepareFailure(string $reason): string
    {
        $first = $this->prepareFailureReason;
        if ($first === null || $first === '' || str_contains($reason, $first)) {
            return $reason;
        }

        return $first . ' ' . $reason;
    }

    // ---- accessors (for tests) ----------------------------------------

    public function isReady(): bool
    {
        return $this->inner !== null && $this->error === null;
    }

    public function isPlaying(): bool
    {
        return $this->inner !== null && !$this->inner->paused;
    }

    /** The stall verdict driving the 'Buffering' status row [finding console-playback-039, S-playback-032]. */
    public function isBuffering(): bool
    {
        return $this->stallBuffering;
    }

    public function position(): float
    {
        return $this->inner?->position() ?? 0.0;
    }


    public function isChromeHidden(): bool
    {
        return $this->chromeHidden;
    }

    public function player(): ?Player
    {
        return $this->inner;
    }

    public function markers(): ?PlaybackMarkers
    {
        return $this->markers;
    }

    public function sessionId(): ?string
    {
        $sessionId = $this->watchState['sessionId'];

        return is_string($sessionId) ? $sessionId : null;
    }

    public function resumeSeconds(): ?float
    {
        return $this->resumeSeconds;
    }

    public function isResumed(): bool
    {
        return $this->resumeApplied;
    }

    public function upNextCountdown(): ?int
    {
        return $this->upNext;
    }

    public function hasNext(): bool
    {
        return $this->nextItem() !== null;
    }

    public function hasPrev(): bool
    {
        return $this->prevItem() !== null;
    }

    public function captionsOn(): bool
    {
        return $this->captionsOn;
    }

    public function hasCaptions(): bool
    {
        return $this->captions !== null;
    }

    /**
     * Chrome rows recomposed so far (memo misses) — test seam pinning that
     * unchanged ticks ride the render memo [S-playback-23].
     */
    public function chromeBuildCount(): int
    {
        return $this->chromeBuildCount;
    }

    /**
     * Chapter-fingerprint builds so far — test seam pinning that the scrubber
     * fingerprint implode runs once per marker-set change, not per tick
     * [S-playback-050].
     */
    public function chapterFingerprintBuilds(): int
    {
        return $this->chapterFingerprintBuilds;
    }

    public function isTranscoding(): bool
    {
        return $this->transcoding && $this->inner === null;
    }

    public function transcodeJob(): ?string
    {
        return $this->transcodeJob;
    }

    /** @return list<Rendition> the ABR ladder rungs offered for this item (empty = none). */
    public function variants(): array
    {
        return $this->variants;
    }

    /** The pinned rendition id, or null for "Auto" (server ABR). */
    public function selectedQuality(): ?string
    {
        return $this->selectedQuality;
    }

    public function qualityMenu(): ?QualityMenu
    {
        return $this->qualityMenu;
    }

    public function isQualityMenuOpen(): bool
    {
        return $this->qualityMenu !== null;
    }

    /** @return list<StreamAudioTrack> the available audio tracks. */
    public function audioTracks(): array
    {
        return $this->audioTracks;
    }

    /** @return list<StreamSubtitleTrack> the available subtitle tracks. */
    public function subtitleTracks(): array
    {
        return $this->subtitleTracks;
    }

    /** The selected subtitle track id, or null for "off". */
    public function selectedSubtitleTrack(): ?string
    {
        return $this->selectedSubtitleTrack;
    }

    public function audioTrackMenu(): ?AudioTrackList
    {
        return $this->audioTrackMenu;
    }

    public function isAudioTrackMenuOpen(): bool
    {
        return $this->audioTrackMenu !== null;
    }

    public function subtitleTrackMenu(): ?SubtitleTrackList
    {
        return $this->subtitleTrackMenu;
    }

    public function isSubtitleTrackMenuOpen(): bool
    {
        return $this->subtitleTrackMenu !== null;
    }

    public function chapterMenu(): ?ChapterList
    {
        return $this->chapterMenu;
    }

    public function isChapterMenuOpen(): bool
    {
        return $this->chapterMenu !== null;
    }

    public function syncPlayModal(): ?SyncPlayModal
    {
        return $this->syncPlayModal;
    }

    public function isSyncPlayModalOpen(): bool
    {
        return $this->syncPlayModal !== null;
    }

    public function syncPlayRoomName(): ?string
    {
        return $this->syncPlayRoomName;
    }

    public function syncPlayMemberCount(): int
    {
        return $this->syncPlayMemberCount;
    }

    public function syncPlayStatus(): string
    {
        return $this->syncPlayStatus;
    }

    /**
     * The last accepted SyncPlay nudge rate ([S-console-once-32]) — 1.0 until
     * a directed nudge lands, clamped by the service to [0.9, 1.1].
     */
    public function syncPlayRate(): float
    {
        return $this->syncPlayRate;
    }

    /**
     * The status row as rendered: the raw localized status, decorated with a
     * locale-neutral ' ×1.10'-style suffix while a nudge rate is in effect.
     * Decoration happens only here — the stored status stays a pure catalog
     * string (asserted by existing pins), so no new i18n keys are minted.
     */
    private function syncPlayStatusLabel(): string
    {
        if ($this->syncPlayRate === 1.0) {
            return $this->syncPlayStatus;
        }

        // '×' U+00D7: locale-neutral, renders in every terminal the app targets.
        return $this->syncPlayStatus . ' ×' . number_format($this->syncPlayRate, 2, '.', '');
    }

    public function sleepTimer(): SleepTimer
    {
        return $this->sleepTimer;
    }

    public function isSleepTimerMenuOpen(): bool
    {
        return $this->sleepTimerMenu !== null;
    }

    public function sleepTimerMenu(): ?SleepTimerMenu
    {
        return $this->sleepTimerMenu;
    }

    public function trickplay(): ?Trickplay
    {
        return $this->trickplay;
    }

    public function isTrickplayAvailable(): bool
    {
        return $this->trickplay !== null
            && $this->trickplay->spriteUrl !== null
            && $this->trickplay->timelineUrl !== null;
    }
}
