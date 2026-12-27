<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Api\SyncPlay;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\Dto\SyncPlayGroup;
use Phlix\Console\Api\Dto\SyncPlaySession;
use Phlix\Console\Api\Dto\SyncPlayPlaybackCommand;
use Phlix\Console\Api\Dto\SyncPlayUser;
use Phlix\Console\Api\Dto\Coerce;
use Phlix\Console\I18n\ExceptionSentences;
use Phlix\Console\I18n\Lang;
use Phlix\Shared\Relay\SyncPlayDialect;
use React\EventLoop\LoopInterface;
use React\EventLoop\TimerInterface;
use React\Promise\Deferred;
use React\Promise\PromiseInterface;
use SugarCraft\Async\Backoff;
use SugarCraft\Core\Cmd;
use SugarCraft\Core\Util\Sanitize;
use Throwable;
use Workerman\Connection\AsyncTcpConnection;

/**
 * SyncPlay manager handling room lifecycle and WebSocket communication.
 *
 * Uses Workerman's AsyncTcpConnection for WebSocket communication with the
 * SyncPlay server. Owns the protocol state machine and time sync.
 *
 * Endpoint law (phlix-server): the SyncPlay WebSocket lives on the DEDICATED
 * plaintext worker at port {@see DEFAULT_WS_PORT} (:8097), NOT on the HTTP
 * API port (:8096) — the HTTP worker does not upgrade `/api/v1/*`. The dial
 * uses the estate convention path `/api/v1/syncplay/ws` (phlix-syncplay
 * SPEC §8.4): the worker gates on the handshake credential and never routes
 * on the path, so the group id rides the join/leave frames — not the URL
 * (access-log hygiene, finding phlix-console-once-046). The
 * handshake carries the JWT in the `Sec-WebSocket-Protocol: bearer, <jwt>`
 * request header (Workerman seam: the `websocketClientProtocol` connection
 * property, read by the vendored client handshake builder
 * `Protocols\Ws::sendHandshake()`); the server 101 echoes only the
 * `bearer` marker and the vendored client never inspects that echo, so the
 * subset response is accepted. RETIRED (phlix-server 424c14d0,
 * docs/dev/WEBSOCKET_AUTH_CARRIERS.md): the `?token=` query carrier — the
 * server keeps it as a transitional fallback for older clients only, and
 * sending BOTH carriers with differing values is rejected pre-101, so this
 * client sends exactly one. No token ⇒ no offer at all, which the server
 * rejects pre-101 exactly as it rejected an empty `?token=`.
 *
 * Reconnect law: capped exponential backoff on the vendor sugar-async
 * {@see Backoff} ceiling schedule (finding console-playback-047, step
 * S-playback-039 — the doubling law moved upstream, shared with
 * {@see HubRelayConsumer} instead of each transport hand-rolling
 * `base * 2 ** n`): base delay doubling per attempt, at most
 * {@see MAX_RECONNECT_ATTEMPTS}, then a terminal stop until the room is
 * (re)joined.
 */
final class SyncPlayService
{
    /**
     * Dedicated plaintext SyncPlay WebSocket port on phlix-server
     * (server `config/server.php` → `websocket.port`). Overridable per
     * server entry via {@see \Phlix\Console\Config\ServerEntry::$wsPort}.
     */
    public const DEFAULT_WS_PORT = 8097;

    /**
     * Escape-hatch environment variable for the SyncPlay WebSocket scheme
     * (S-playback-11): `ws` or `wss` forces the dial explicitly, overriding
     * the https/http inference from the server base URL. Read once at
     * construction; a malformed value fails loudly, never silently ignored.
     * Precedence: this env var > the `syncplay_ws_scheme` config knob passed
     * as {@see self::$wsScheme} > inference — matching the documented
     * "env beats config.json" doctrine for every PHLIX_* variable.
     */
    public const ENV_WS_SCHEME = 'PHLIX_SYNCPLAY_WS_SCHEME';

    /**
     * One honest sentence for the inferred-wss trap: a `wss://` dial that dies
     * with a TLS-transport signature against a server whose base is https
     * most likely hit the plaintext-only :8097 SyncPlay worker. Surfacing raw
     * OpenSSL prose on the toast would read as generic failure with no way
     * out; this names the cause AND the escape hatch.
     */
    public const TLS_ESCAPE_HATCH_HINT = 'wss:// SyncPlay dial failed — the :8097 worker may be plaintext-only. '
        . 'Set syncplay_ws_scheme (config.json) or ' . self::ENV_WS_SCHEME . '=ws to force the scheme.';

    /**
     * Bearer sub-protocol marker offered in the `Sec-WebSocket-Protocol`
     * handshake header, mirroring the server constant
     * `SyncPlayAuthMiddleware::BEARER_SUBPROTOCOL` (phlix-server 424c14d0).
     * The full offer sent to the server is `bearer, <jwt>` — two comma-
     * separated entries: this marker plus the credential.
     */
    public const BEARER_SUBPROTOCOL = 'bearer';

    /** Reconnect ladder budget — same idiom as {@see HubRelayConsumer}. */
    public const MAX_RECONNECT_ATTEMPTS = 5;

    /** First rung of the doubling reconnect ladder, in seconds. */
    public const RECONNECT_BASE_DELAY_SECONDS = 1.0;

    /**
     * The ONE backoff law behind the reconnect ladder (finding
     * console-playback-047, step S-playback-039): the vendor {@see Backoff}
     * ceiling schedule, no jitter — the same object shape
     * {@see HubRelayConsumer} now keeps instead of both classes
     * re-formulating `base * 2 ** n`.
     */
    private readonly Backoff $reconnectBackoff;

    /** Protocol ping cadence while connected, in seconds. */
    private const TIME_SYNC_INTERVAL_SECONDS = 30.0;

    /**
     * Position-report cadence while PLAYING, in seconds (SPEC §9 item 2,
     * finding phlix-console-once-039, step S-console-once-32). The wire
     * never polices report pacing (SPEC §9.1: "Send pacing is likewise
     * client behavior") — the interval is this client's quality choice,
     * mirroring the @phlix/ui consumer's POSITION_REPORT_INTERVAL_MS=5000
     * rationale: every report makes the server re-broadcast group state to
     * the whole room, so the cost is quadratic in group size; 5s sits
     * inside the server's 2000 ms drift tolerance (GroupState default) with
     * room to spare. Reports are skipped while not playing: the group
     * position does not advance for a paused member, so a paused report is
     * pure fan-out with no consumer (same skip law the ui store grew).
     */
    private const POSITION_REPORT_INTERVAL_SECONDS = 5.0;

    /**
     * Inclusive band a `suggested_rate` may be trusted at (finding
     * phlix-console-once-039). The producers mint rates as 1 ± k *
     * NUDGE_RATE_STEP (phlix-server GroupState NUDGE_RATE_STEP = 0.1), so
     * [0.9, 1.1] is the whole honest domain; anything beyond it is treated
     * as fabricated and refused. See {@see self::normalizeNudge()} for the
     * clamp-vs-drop posture note.
     */
    private const NUDGE_RATE_MIN = 0.9;
    private const NUDGE_RATE_MAX = 1.1;

    /**
     * SPEC §4 delivery-policy lower bound of the epoch-MILLISECOND band:
     * a stamp at or above this magnitude is an epoch-ms as-of instant
     * (the hub's playback_sync shape) and is trusted verbatim. Shared
     * law with {@see \Phlix\Console\Api\Dto\SyncPlayPlaybackCommand}'s
     * command-path normalization; the numbers are the §4 bands, not a
     * carrier-specific quirk.
     */
    private const EPOCH_MS_FLOOR = 1_000_000_000_000;

    /**
     * Upper bound of the epoch-MILLISECOND band — the §4 mirror of the
     * seconds ceiling below (4e9 s = 4e12 ms, the year-2096 LW-050
     * frontier). A stamp at or above it has no honest epoch-ms producer
     * (finding phlix-console-playback-016/017, step S-playback-013): it is
     * the 1e18/2^62 shape that force-EOFs the playhead and poisons the
     * clock, and it lands in the same untrusted lane as junk.
     */
    private const EPOCH_MS_CEIL = 4_000_000_000_000;

    /**
     * Headroom the group_state position band adds over a known
     * `current_media_duration` (finding phlix-console-playback-017). The
     * server projects its broadcast position ahead of the last sample by
     * roughly one report cadence (5 s) inside a 2 s drift tolerance; 30 s
     * swallows every honest overshoot with an order of magnitude to spare
     * while still refusing the epoch-scale junk the band exists for.
     */
    private const GROUP_POSITION_SLACK_MS = 30_000;

    /**
     * Local TTL of a typing indicator (ms) — SPEC §4.3's consumer duty
     * (finding phlix-console-once-040, step S-cononce-030): "Typing has no
     * protocol-level cleanup floor", the wire carries only explicit
     * `is_typing` flips, and a member whose socket drops mid-typing sends no
     * `false`. Consumers MUST therefore expire a stale indicator locally on a
     * few-second timer per typer, reset by each `true` and cleared on that
     * member's departure. 5 s is the estate's own report cadence
     * ({@see self::POSITION_REPORT_INTERVAL_SECONDS}) — long enough that a
     * continuous typist re-arms before its indicator can blink out, short
     * enough that a vanished one stops being claimed.
     */
    public const TYPING_TTL_MS = 5000;

    /**
     * LW-050 consumer-bound trust window (§4 delivery policy): the :8097
     * `server_time` advisory leg arrives as UNIX SECONDS — §4's named unit
     * exception (the hub's same leg is ms, and the hub has no producer) —
     * so a plausible epoch-seconds stamp sits in [1e9, 4e9) (2001–2096)
     * before any arithmetic may touch it. A malformed or ms-scale stamp is
     * refused whole, never scale-divided into the clock.
     */
    private const ADVISORY_SERVER_TIME_MIN_SEC = 1_000_000_000;
    private const ADVISORY_SERVER_TIME_MAX_SEC = 4_000_000_000;

    /**
     * Clock-step tolerance window (ms) of the GROUP_STATE staleness guard
     * (phlix-syncplay SPEC §10.1 "Stale replay", finding
     * phlix-console-once-010, step S-cononce-010). The envelope `timestamp`
     * is minted on the PRODUCER's clock (server `Messages::frame()`, hub
     * `SyncPlayRelayWorker::canonicalFrame()` — both strip any payload copy
     * and stamp server `microtime`-ms), so comparing it against this
     * client's adjusted-now must swallow the estate's own repair-loop
     * magnitude: 2000 ms, the same drift tolerance the server's
     * `GroupState` carries. A trusted stamp more than this window below
     * adjusted-now is a late frame and folds nowhere.
     */
    private const STATE_WATERMARK_TOLERANCE_MS = 2000;

    /**
     * Floor uncertainty of a §5 adjusted-position advance (ms) — the
     * SPEC §5 advance-law input contract (finding phlix-console-once-012,
     * step S-cononce-012): a `:8097`-echoed `server_time` names the START
     * of the second the position was read, so `synchronizedNow -
     * serverTime` is an UPPER bound inflated by up to 999 ms per echo, and
     * consumers MUST treat the advance as floor-uncertain to ±1 s.
     */
    private const SYNC_FLOOR_UNCERTAINTY_MS = 1000;

    /**
     * Player drift tolerance the bounded-correction floor rides on (ms):
     * the same 2000 ms the server's GroupState carries (see
     * {@see self::STATE_WATERMARK_TOLERANCE_MS} for the estate law). A
     * correction no larger than the §5 floor plus this band cannot be told
     * apart from stamp inflation or ordinary in-sync drift, so the pair
     * does not EXPLAIN it and the consumer drops the correction instead of
     * rubber-banding the playhead forward.
     */
    private const SYNC_CORRECTION_TOLERANCE_MS = 2000;

    /**
     * The five room-scoped playback fan-outs LW-044 refuses outside a group
     * (phlix-syncplay SPEC §4 "Grouped-delivery law", finding
     * phlix-console-once-011, step S-cononce-011). Their frames carry no
     * group the receiver must not already have — membership is implicit in
     * the broadcast — so a client holding no room cannot attribute them:
     * applying one (or defaulting its identity to empty) mints player and
     * overlay state for a room this client is not in. The lane is reachable
     * ungrouped because an onError drop leaves the onMessage closure wired
     * until the detachSocket ladder, so post-leave in-flight frames still
     * land here. The LW-044 NAMED exceptions with honest ungrouped
     * producers — error, time_sync/time_pong, group_list, chat, typing,
     * host_elect and INFO message-frames — are deliberately NOT in this
     * list and keep processing outside a room.
     */
    private const GROUPED_PLAYBACK_TYPES = [
        SyncPlayDialect::TYPE_PLAYBACK_PLAY,
        SyncPlayDialect::TYPE_PLAYBACK_PAUSE,
        SyncPlayDialect::TYPE_PLAYBACK_SEEK,
        SyncPlayDialect::TYPE_PLAYBACK_SYNC,
        SyncPlayDialect::TYPE_PLAYBACK_QUEUE,
    ];

    /**
     * Hard ceiling on the roster this client holds from the wire (finding
     * phlix-console-playback-018, step S-playback-014). It mirrors phlix-
     * server `GroupState::MAX_MEMBERS` — the only honest producer of a
     * GROUP_STATE member list — so a frame carrying more members than the
     * server itself can ever hold is contract breach, and the excess is
     * dropped instead of growing the member array without bound.
     */
    public const MAX_ROSTER_MEMBERS = 50;

    /**
     * Hard ceiling on the live typing set (finding phlix-console-playback-019,
     * step S-playback-014). Typing entries are re-intersected with the roster
     * on every GROUP_STATE, so an honest producer cannot reach this bound; it
     * is the belt that keeps the map — and the single overlay line that
     * implodes it — bounded between those frames. Same named bound as the
     * roster.
     */
    public const MAX_TYPING_MEMBERS = 50;

    private ?SyncPlaySession $session = null;
    private ?SyncPlayGroup $currentRoom = null;
    private ?\Workerman\Connection\AsyncTcpConnection $wsConnection = null;
    /**
     * "Who am I" for this client: starts as the fabricated pre-join placeholder
     * from {@see self::generateMemberId()} and becomes the server-stamped
     * `your_id` the moment the first group_state ack adopts it (SPEC §9.2).
     */
    private ?string $memberId = null;
    private ?string $memberName = null;
    /**
     * Room-scoped group access data (S-console-once-07): the plaintext
     * password the user entered for THIS room, held so every join frame the
     * connection path produces — the first dial AND every reconnect rung —
     * replays it. The server gate treats each join as fresh, so a ladder
     * rejoin without the credential silently degrades a re-attached member
     * to an refused stranger. Cleared on leave; never outlives the room —
     * and a REJECTED create/join attempt restores the previous hold, so a
     * failed attempt can never mutate the live room's access data
     * [S-console-once-07 r1].
     */
    private ?string $groupPassword = null;
    private bool $isHost = false;

    /**
     * The host identity this client currently caches (display-sanitized):
     * folded from GROUP_STATE's `host_id` leg and updated by every accepted
     * HOST_ELECT. It is the compare leg for the same-host replay law (SPEC
     * §3 "Known limits", finding phlix-console-once-036, step S-cononce-030):
     * `handleHostElect` announces `onHostChanged` only when the elected id
     * DIFFERS from this cache, so a duplicate election of the host already
     * held is a whole no-op (the reference client's S-syncplay-41 arm; a
     * replay is otherwise indistinguishable from a fresh event — no wire
     * frame-id exists). Null means "no host cached" — an ungrouped or
     * freshly dropped view — where every election is a change; the cache
     * dies with the room view in {@see self::clearRoomState()} and
     * {@see self::dropConnectionGeneration()}.
     */
    private ?string $currentHostId = null;

    /** @var list<SyncPlayUser> */
    private array $members = [];

    private string $playbackState = 'stopped';
    /** @internal */
    private int $playbackPosition = 0;
    /** @internal */
    /** @phpstan-ignore-next-line property.onlyWritten */
    private string $currentMediaId = '';

    private bool $connected = false;
    private bool $reconnecting = false;
    private int $reconnectAttempts = 0;
    /**
     * Ladder ran out of rungs — terminal display state until the next
     * (re)join resets it, so a dead ladder never renders 'Connecting…'
     * forever [phlix-console-playback-017].
     */
    private bool $reconnectExhausted = false;
    private ?TimerInterface $reconnectTimer = null;
    private ?TimerInterface $pingTimer = null;
    private ?TimerInterface $positionTimer = null;

    /**
     * Room-scoped overlay context from frames that used to die dark on the
     * default arm (finding phlix-console-once-034): queue depth, the latest
     * chat leg, and the live typing set. Every leg is display-sanitized at
     * write time and re-set to zero when a room is entered or left.
     */
    private int $queueCount = 0;
    private int $chatCount = 0;
    private ?string $lastChatSender = null;
    private ?string $lastChatMessage = null;
    /**
     * Members holding a live typing indicator, keyed by member id, each
     * entry carrying the display name and the synchronized-ms stamp of the
     * `true` leg that (re-)armed it. SPEC §4.3's consumer duty (finding
     * phlix-console-once-040, step S-cononce-030): the wire has no cleanup
     * floor — a typer whose socket drops mid-typing never sends `false` —
     * so every entry rides the local {@see self::TYPING_TTL_MS} expiry,
     * reset by each `true`.
     *
     * @var array<string, array{name: string, stamp_ms: int}>
     */
    private array $typingMembers = [];
    /** Group-list size from the last GROUP_LIST reply (browse-scoped). */
    private int $groupListCount = 0;

    /** @var \Closure(SyncPlayPlaybackCommand): void */
    private \Closure $onPlaybackCommand;

    /** @var \Closure(string, string): void */
    private \Closure $onError;

    /** @var \Closure(SyncPlayUser): void */
    private \Closure $onMemberJoined;

    /** @var \Closure(string): void */
    private \Closure $onMemberLeft;

    /** @var \Closure(string): void */
    private \Closure $onHostChanged;

    /** @var \Closure(bool): void */
    private \Closure $onDisconnect;

    /** @var \Closure(): void */
    private \Closure $onGroupState;

    /** @var \Closure(float): void */
    private \Closure $onNudge;

    /** @var \Closure(): void */
    private \Closure $onRoomContext;

    private ?LoopInterface $loop = null;

    /**
     * The client_time of the TIME_PING currently OUTSTANDING (SPEC §10.1),
     * null while no ping awaits its pong. [S-console-once-35] Findings
     * phlix-console-once-041/043 convicted the old bare-counter shape: a zero
     * read as "no ping yet" while a legitimate first ping could itself stamp
     * near-zero shapes, and every inbound pong was accepted against it —
     * a mismatched or absent echo silently poisoned the clock.
     */
    private ?int $lastPingSendTime = null;

    /**
     * Connection generation: bumped on every socket teardown (SPEC §10.1
     * "onDisconnect bumps a generation counter"). A pong can only be
     * accepted when the ping that armed it was stamped in the CURRENT
     * generation — an integer-ms straggler from a dead connection can
     * otherwise collide with the live slot's t1 and re-tick the old clock.
     */
    private int $connectionEpoch = 0;

    /** Generation stamped at the moment the outstanding ping was sent. */
    private int $pingEpoch = 0;

    /**
     * Per-room GROUP_STATE high-water mark (SPEC §10.1 "Stale replay",
     * finding phlix-console-once-010, step S-cononce-010): the trusted
     * envelope stamp of the LAST ADOPTED group_state, and the room id that
     * stamp was adopted for. The slot is single and scoped to the last
     * adopted room — a trusted stamp for a DIFFERENT room is not the
     * convicted class and adopts, moving the slot — and it deliberately
     * survives {@see self::dropConnectionGeneration()} and
     * {@see self::clearRoomState()}: the stale backlog in flight across a
     * reconnect IS the replay class, and honest fresh frames always
     * outrank a surviving watermark. A trusted stamp more than
     * {@see self::STATE_WATERMARK_TOLERANCE_MS} below this client's
     * adjusted-now, or below the watermark of the same room, is refused
     * whole; absent/untrusted stamps on either side always adopt (absence
     * is not evidence of staleness).
     */
    private ?int $stateWatermarkMs = null;
    private ?string $stateWatermarkRoomId = null;

    /**
     * The intended-membership latch (SPEC §10.1 "Post-leave echo", finding
     * phlix-console-once-035, step S-cononce-030): this client MUST NOT
     * re-adopt the room it voluntarily left, and a `group_state` echo still
     * in flight server-side MUST be refused. Armed at construction (a
     * server-pushed first state is a legitimate adoption — §10.2's resume
     * path), re-armed by every explicit createRoom()/joinRoom() BEFORE their
     * dispatch (a throwing send sink still counts — the caller asked to join
     * either way), and disarmed by leaveRoom() BEFORE its `group_leave`
     * ships, so the refusal covers even the leg where the goodbye send throws
     * and the REST fallback hangs. While disarmed an inbound group_state is
     * refused whole through the same 'malformed'-drop lane the LW-044
     * grouped refusals use: zero writes to cached state and no callback.
     * The involuntary doors deliberately do NOT disarm: a drop or a dead
     * ladder is not an intent to leave, and §10.2's recovery law makes the
     * next fresh group_state the ONLY resume path, so it must adopt.
     */
    private bool $wantsRoomMembership = true;

    /**
     * The locally applied nudge rate (SPEC §4.2, finding
     * phlix-console-once-039): 1.0 until a directed nudge frame carries a
     * usable `suggested_rate`. The server's policy is explicitly "a
     * rate-limited NUDGE — never a seek", so this is a play-RATE, not a
     * position, and the terminal Player cannot be externally re-timed (no
     * public speed seam, R-SP-W2-04 consumer class) — the value is stored,
     * surfaced via {@see self::getPlaybackRate()}, handed to the screen via
     * {@see self::onNudge()} for drift math and display, and held across
     * echoes: SPEC declares NO reset frame exists (`suggested_rate` exactly
     * 1.0 has no producer), and whether absence-of-nudge must reset is the
     * still-open R-SP-W2-04 — this client deliberately does NOT silently
     * reset on echoes, and instead resets only with room identity
     * (create/join/leave), which is the observable end of the regime the
     * nudge governed.
     */
    private float $playbackRate = 1.0;

    /**
     * Read seam for the player's true playhead (finding
     * phlix-console-once-039): `fn(): ?array{0:int,1:bool}` returning
     * [position_ms, is_playing] from the actual video surface, or null when
     * the surface is not live — in which case the report loop falls back to
     * the group-stamped anchor + state. Registered by PlayerScreen so the
     * service never reaches into the screen's internals.
     *
     * @var (callable(): mixed)|null
     */
    private $localPositionProvider = null;

    /** Time sync engine. */
    private TimeSync $timeSync;

    /**
     * WebSocket connection factory seam.
     *
     * Production default builds a real Workerman `AsyncTcpConnection`
     * through {@see WebSocketDialer} (v5.2.2 has no `Protocols\Wss`; the
     * dialer translates the canonical `wss://` URL into `ws` framing +
     * `ssl` transport instead of throwing at construction). Tests
     * inject a recording stand-in so the REST→DTO→handshake→frame path can be
     * driven end-to-end WITHOUT a socket (S414 wire-shape tests). The seam
     * replaces the connection object ONLY — every byte the captured frames
     * assert is built by the real {@see Framing} + real DTO fields.
     *
     * @var \Closure(string):AsyncTcpConnection
     */
    private \Closure $connectionFactory;

    /**
     * Resolved explicit WebSocket scheme ('ws'|'wss') or null to infer from
     * the session's server base URL (https → wss, else ws). See
     * {@see ENV_WS_SCHEME} for the escape hatch this carries.
     */
    private readonly ?string $wsScheme;

    /**
     * Exactly-once latch for {@see TLS_ESCAPE_HATCH_HINT} per join/create
     * chain (reset by {@see self::startFreshLadder()}).
     */
    private bool $tlsHonestSurfaced = false;

    /**
     * Exactly-once latch (per service instance) for the cleartext-ws-with-
     * credentials warning [finding phlix-console-playback-011]: a bearer
     * JWT dialing plaintext ws:// to a non-loopback host rides the wire
     * unencrypted, and until now nothing anywhere in the path said so.
     */
    private bool $cleartextCredentialWarned = false;

    /**
     * Exactly-once latch (per service instance) for the https-base hatch
     * downgrade warning [finding phlix-console-playback-011]: the escape
     * hatch (PHLIX_SYNCPLAY_WS_SCHEME / syncplay_ws_scheme) forcing `ws`
     * under an https base is deliberate, but never silent.
     */
    private bool $hatchDowngradeWarned = false;

    /**
     * @param (callable(string):AsyncTcpConnection)|null $connectionFactory
     * @param int|null                                    $wsPort SyncPlay WebSocket port override;
     *                                                            null → {@see DEFAULT_WS_PORT}.
     * @param string|null                                 $wsSchemeOverride explicit 'ws'/'wss' for the
     *                                                            SyncPlay dial; null → infer from the
     *                                                            server URL. {@see ENV_WS_SCHEME}
     *                                                            (env) takes precedence over this
     *                                                            parameter, per the documented
     *                                                            env-over-config doctrine.
     */
    public function __construct(
        private readonly ApiClient $api,
        ?LoopInterface $loop = null,
        ?callable $connectionFactory = null,
        private readonly ?int $wsPort = null,
        ?string $wsSchemeOverride = null,
    ) {
        $this->loop = $loop;
        $this->timeSync = new TimeSync();
        $this->memberId = $this->generateMemberId();
        $this->wsScheme = self::resolveScheme($wsSchemeOverride);
        $this->connectionFactory = $connectionFactory !== null
            ? \Closure::fromCallable($connectionFactory)
            : static fn (string $url): AsyncTcpConnection => WebSocketDialer::dial($url);
        $this->reconnectBackoff = Backoff::new(self::RECONNECT_BASE_DELAY_SECONDS * 1000.0);
    }

    /**
     * Resolve the effective dial scheme: environment escape hatch first,
     * then the constructor parameter (the config.json knob), then inference
     * (null). A malformed value in either explicit source throws loudly at
     * construction — a silently-ignored transport knob is exactly the
     * fail-closed theater this hatch exists to prevent.
     */
    private static function resolveScheme(?string $wsSchemeOverride): ?string
    {
        $fromEnv = getenv(self::ENV_WS_SCHEME);
        if (is_string($fromEnv) && $fromEnv !== '') {
            return self::normalizeScheme($fromEnv, 'environment variable ' . self::ENV_WS_SCHEME);
        }

        if ($wsSchemeOverride !== null && $wsSchemeOverride !== '') {
            return self::normalizeScheme($wsSchemeOverride, 'syncplay_ws_scheme');
        }

        return null;
    }

    /**
     * Parse a scheme word at a trust boundary: 'ws'/'wss' case-insensitively,
     * with the '://' transport suffix tolerated. Everything else is loud.
     */
    private static function normalizeScheme(string $value, string $source): string
    {
        $candidate = strtolower(rtrim(trim($value), ':/'));
        if ($candidate === 'ws' || $candidate === 'wss') {
            return $candidate;
        }

        throw new \InvalidArgumentException(sprintf(
            'SyncPlay WebSocket scheme from %s must be "ws" or "wss", got "%s".',
            $source,
            $value,
        ));
    }

    // ---- Public API ----------------------------------------------------

    /**
     * Set the display name for this member.
     */
    public function setMemberName(string $name): void
    {
        $this->memberName = $name;
    }

    /**
     * Get the current session.
     */
    public function getSession(): ?SyncPlaySession
    {
        return $this->session;
    }

    /**
     * Get the current room.
     */
    public function getCurrentRoom(): ?SyncPlayGroup
    {
        return $this->currentRoom;
    }

    /**
     * Get the member id for this client.
     */
    public function getMemberId(): string
    {
        return $this->memberId ?? '';
    }

    /**
     * Check if currently in a SyncPlay room.
     */
    public function isInRoom(): bool
    {
        return $this->session !== null;
    }

    /**
     * Check if this client is the room host.
     */
    public function isHost(): bool
    {
        return $this->isHost;
    }

    /**
     * Get current members in the room.
     *
     * @return list<SyncPlayUser>
     */
    public function getMembers(): array
    {
        return $this->members;
    }

    /**
     * Get member count.
     */
    public function getMemberCount(): int
    {
        return count($this->members);
    }

    /**
     * The group's current anchor playhead in milliseconds (SPEC §10.2
     * adoption input; finding phlix-console-once-044, step S-console-once-36,
     * re-anchor law from finding phlix-console-playback-002, step
     * S-playback-04).
     *
     * Written by two frame kinds with different stamp laws. A group_state
     * `playback_position` leg carries NO as-of stamp on the wire, so that
     * adoption is verbatim — the value is the group position at the instant
     * the server emitted the frame and delay compensation would be invented
     * precision. A playback_sync echo carries `server_time` as its as-of
     * instant, so while the room is playing the anchor is stored ADVANCED
     * to "now" via the §5 adjusted-position formula (and held verbatim
     * while paused); a playback_sync without a trustworthy stamp folds
     * verbatim like group_state. 0 means no anchor has arrived this session
     * (start of content, or the field was absent); callers must treat 0 as
     * "begin at the beginning", not "no data".
     */
    public function getPlaybackPosition(): int
    {
        return $this->playbackPosition;
    }

    /**
     * The room's folded playback state ('playing'|'paused'|'stopped').
     *
     * Same read-only seam as getPlaybackPosition(): group_state AND
     * playback_sync frames fold it; the report leg's playing gate reads it
     * when no player provider is wired.
     */
    public function getPlaybackState(): string
    {
        return $this->playbackState;
    }

    /**
     * Advance a trusted playhead stamp by the synchronized elapsed time
     * since it was taken (SPEC §5 adjusted-position law, delegated to
     * TimeSync).
     *
     * Input contract: $positionMs/$serverTimeMs must come from a stamp the
     * DTO already cleared the SPEC §4 epoch-magnitude bands with (a non-zero
     * normalized timestamp). TimeSync performs no magnitude guard of its own,
     * so feeding it an untrusted or absent stamp would interpolate decades
     * of phantom elapsed time; untrusted commands adopt verbatim instead
     * (see PlayerScreen's playback-command handler).
     */
    public function getAdjustedPlaybackPosition(int $positionMs, int $serverTimeMs): int
    {
        return $this->timeSync->getAdjustedPosition($positionMs, $serverTimeMs);
    }

    /**
     * The §5 advance with the bounded-correction law applied (finding
     * phlix-console-once-012, step S-cononce-012): return the adjusted
     * position ONLY when the correction it computes is larger than the
     * ±1 s floor uncertainty plus the player drift tolerance — i.e. only
     * when the (position, server_time) pair actually EXPLAINS the jump.
     *
     * SPEC §5's advance-law input contract: a `:8097`-echoed stamp names
     * the START of the second the position was read, so the interpolated
     * elapsed is an upper bound inflated by up to 999 ms per echo, and
     * consumers MUST treat the advance as floor-uncertain to ±1 s and
     * bound any correction to the discontinuity the pair explains. A
     * correction inside that band plus the drift tolerance is
     * indistinguishable from stamp inflation or ordinary in-sync drift,
     * so it is dropped (the raw position folds) and logged — never
     * silently, and never rubber-banding the playhead forward on noise the
     * stamp does not justify. The durable cure is §4's producer-side
     * same-instant fix; this is the consumer bound the law names, coarse
     * on purpose (an arm detector would be the client-side fudge the SPEC
     * warns against).
     */
    public function getBoundedAdjustedPlaybackPosition(int $positionMs, int $serverTimeMs): int
    {
        $adjusted = $this->getAdjustedPlaybackPosition($positionMs, $serverTimeMs);
        $correction = abs($adjusted - $positionMs);
        $bound = self::SYNC_FLOOR_UNCERTAINTY_MS + self::SYNC_CORRECTION_TOLERANCE_MS;

        if ($correction <= $bound) {
            error_log(sprintf(
                'SyncPlay adjusted-position bounded drop: correction %d ms is within the %d ms floor plus %d ms tolerance — holding the raw position',
                $correction,
                self::SYNC_FLOOR_UNCERTAINTY_MS,
                self::SYNC_CORRECTION_TOLERANCE_MS,
            ));

            return $positionMs;
        }

        return $adjusted;
    }

    /**
     * Whether this member's clock may vouch for a stamp or a 'Synced'
     * badge (findings phlix-console-playback-014/067, step S-playback-012):
     * the delegate to {@see TimeSync::isTrained()} — at least one accepted
     * TIME_PONG sample AND that sample younger than the freshness bound.
     * The outbound senders gate `server_time` on this same predicate, and
     * PlayerScreen's remote-command badge arms read it through here, so the
     * wire and the UI never disagree about what "synced" claims.
     */
    public function isClockTrained(): bool
    {
        return $this->timeSync->isTrained();
    }

    /**
     * Get current sync status string for UI display.
     */
    public function getSyncStatus(): string
    {
        if (!$this->isInRoom()) {
            return Lang::t('syncplay.status_not_in_group');
        }

        if (!$this->connected) {
            // Three-way, so a dead ladder is distinguishable from a live one
            // [phlix-console-playback-017]: exhausted → terminal line, armed
            // rung → 'Reconnecting…', initial dial → 'Connecting…'.
            if ($this->reconnectExhausted) {
                return Lang::t('syncplay.status_reconnect_failed');
            }

            return $this->reconnecting
                ? Lang::t('syncplay.status_reconnecting')
                : Lang::t('syncplay.status_connecting');
        }

        if ($this->playbackState === 'playing') {
            // 'Synced' is a claim about the clock, not about the playhead
            // [S-playback-05, finding phlix-console-playback-057]: it is
            // earned only when the estimator is stable — otherwise the
            // honest line is 'Syncing…' (the bootstrap rounds are still
            // buying the first samples).
            return $this->timeSync->isStable()
                ? Lang::t('syncplay.status_synced')
                : Lang::t('syncplay.status_syncing');
        }

        if ($this->playbackState === 'paused') {
            return Lang::t('syncplay.status_paused');
        }

        return Lang::t('syncplay.status_ready');
    }

    /**
     * The locally applied nudge rate (1.0 when no nudge has been consumed
     * this room). SPEC §4.2: the server's correction policy is "a
     * rate-limited NUDGE — never a seek", so consumers consult this before
     * any drift math. {@see self::onNudge()} is the live-signal form; this
     * is the synchronous read seam.
     */
    public function getPlaybackRate(): float
    {
        return $this->playbackRate;
    }

    /**
     * Register the player's true-playhead read seam for position reporting
     * (finding phlix-console-once-039). The closure returns
     * [position_ms, is_playing] or null when the video surface is not live;
     * with no provider registered the periodic reporter falls back to the
     * group-stamped anchor and playback state.
     *
     * @param (callable(): mixed)|null $provider
     */
    public function setLocalPositionProvider(?callable $provider): void
    {
        $this->localPositionProvider = $provider;
    }

    /**
     * Report this member's playback state to the group (SPEC §9 item 2,
     * finding phlix-console-once-039 — the periodic reporter calls it, and
     * tests pin it directly).
     *
     * Member-permitted state report: unlike the host-gated play/pause/seek
     * senders, ANY in-room member may report (both server producers guard
     * only NOT_AUTHENTICATED / NOT_IN_GROUP). Shape law:
     *  - `position` is exact milliseconds, `is_playing` the honest local
     *    transport truth;
     *  - `server_time` is stamped ONLY while the TimeSync clock is TRAINED
     *    (at least one accepted TIME_PONG sample AND that sample younger
     *    than the freshness bound — finding phlix-console-playback-014) and
     *    is OMITTED ENTIRELY otherwise (MUST law, M-SYNCPLAY-12: the absence
     *    is legal — the server owns the missing stamp — while an
     *    unsynchronized OR fossil value would poison the drift gate);
     *  - no NOT_HOST gate is applied here (that law belongs to the command
     *    senders only).
     *
     * @return bool true when the frame was dispatched over the socket.
     */
    public function reportPosition(int $positionMs, bool $isPlaying): bool
    {
        if (!$this->connected || $this->session === null || $this->memberId === null || $this->memberId === '') {
            return false;
        }

        $fields = [
            'group_id' => $this->session->roomId,
            'member_id' => $this->memberId,
            'position' => $positionMs,
            'is_playing' => $isPlaying,
        ];

        // M-SYNCPLAY-12 + finding phlix-console-playback-014: stamp
        // server_time only while the clock is TRAINED — an accepted sample
        // exists AND it is fresh; the key is ABSENT, not null, while zero
        // TIME_PONG samples are accepted and while the newest one has aged
        // past TimeSync::TRAINED_SAMPLE_MAX_AGE_MS (a fossil offset is the
        // same lie as an untrained one).
        if ($this->timeSync->isTrained()) {
            $fields['server_time'] = $this->timeSync->getSynchronizedTime();
        }

        $message = Framing::frame(SyncPlayDialect::TYPE_PLAYBACK_SYNC, $fields);

        return $this->wsConnection?->send($message) === true;
    }

    /**
     * Register callback for directed nudge frames (finding
     * phlix-console-once-039). Fired ONLY when an inbound
     * syncplay_playback_sync carries a usable suggested_rate — group echoes
     * never fire it (they carry no nudge), and SPEC declares no reset
     * signal exists, so the absence of a nudge means "hold the regime",
     * not "return to 1.0" (open decision R-SP-W2-04; this client resets
     * only with room identity — see the `$playbackRate` property docblock).
     *
     * @param \Closure(float): void $callback receives the clamped rate
     */
    public function onNudge(\Closure $callback): void
    {
        $this->onNudge = $callback;
    }

    /**
     * Register callback for playback commands from other members.
     *
     * @param \Closure(SyncPlayPlaybackCommand): void $callback
     */
    public function onPlaybackCommand(\Closure $callback): void
    {
        $this->onPlaybackCommand = $callback;
    }

    /**
     * Register callback for errors.
     *
     * @param \Closure(string, string): void $callback (code, message)
     */
    public function onError(\Closure $callback): void
    {
        $this->onError = $callback;
    }

    /**
     * Register callback for member joined events.
     *
     * @param \Closure(SyncPlayUser): void $callback
     */
    public function onMemberJoined(\Closure $callback): void
    {
        $this->onMemberJoined = $callback;
    }

    /**
     * Register callback for member left events.
     *
     * @param \Closure(string): void $callback (member id)
     */
    public function onMemberLeft(\Closure $callback): void
    {
        $this->onMemberLeft = $callback;
    }

    /**
     * Register callback for host changed events.
     *
     * @param \Closure(string): void $callback (new host id)
     */
    public function onHostChanged(\Closure $callback): void
    {
        $this->onHostChanged = $callback;
    }

    /**
     * Register callback for disconnect events.
     *
     * @param \Closure(bool): void $callback (was intentional)
     */
    public function onDisconnect(\Closure $callback): void
    {
        $this->onDisconnect = $callback;
    }

    /**
     * Register callback for group state sync events.
     *
     * @param \Closure(): void $callback
     */
    public function onGroupState(\Closure $callback): void
    {
        $this->onGroupState = $callback;
    }

    /**
     * Register callback for room-context frames (playback queue, chat,
     * typing indicators, group list) [finding phlix-console-once-034].
     *
     * @param \Closure(): void $callback
     */
    public function onRoomContext(\Closure $callback): void
    {
        $this->onRoomContext = $callback;
    }

    /** Queue depth from the last PLAYBACK_QUEUE broadcast (0 until seen). */
    public function getQueueCount(): int
    {
        return $this->queueCount;
    }

    /** Chat messages surfaced in the current room since the last join. */
    public function getChatCount(): int
    {
        return $this->chatCount;
    }

    /**
     * The latest room chat, display-sanitized, or null when none arrived.
     *
     * @return ?array{sender: string, message: string}
     */
    public function getLatestChat(): ?array
    {
        if ($this->lastChatMessage === null) {
            return null;
        }

        return ['sender' => (string) $this->lastChatSender, 'message' => $this->lastChatMessage];
    }

    /**
     * Display names of the members currently typing. The read sweeps the
     * local TTL first (SPEC §4.3 consumer duty, finding
     * phlix-console-once-040): an indicator whose typer went silent — or
     * whose socket died mid-typing, the leg the wire never cleans up —
     * stops being claimed once {@see self::TYPING_TTL_MS} has passed since
     * its last `true`, whatever repaint path did or did not run.
     *
     * @return list<string>
     */
    public function getTypingNames(): array
    {
        $this->sweepTyping();

        return array_map(static fn (array $entry): string => $entry['name'], array_values($this->typingMembers));
    }

    /** Group-list size from the last GROUP_LIST reply (0 until seen). */
    public function getGroupListCount(): int
    {
        return $this->groupListCount;
    }

    // ---- Room Management ------------------------------------------------

    /**
     * Create a new SyncPlay room.
     *
     * S-console-once-07: the create legs speaks the server's vocabulary —
     * {name, password?, memberName?}. The old `is_public` request key never
     * existed server-side, so a group created through the public/private
     * toggle was silently created under the server's own rules instead. The
     * local isPublic LABEL (a view, not a wire field — SyncPlayGroup derives
     * it from has_password) is now honest: a room created with a password is
     * the room that is not public.
     *
     * @param string|null $password   Plaintext group password; held for the
     *                                socket join and every reconnect replay
     * @param string|null $memberName Display name override for the creator
     *                                (defaults to the service identity)
     *
     * @return PromiseInterface<SyncPlaySession>
     */
    public function createRoom(string $name, ?string $password = null, ?string $memberName = null): PromiseInterface
    {
        // SPEC §10.1's latch re-arm rides the CALLER'S intent, not the
        // outcome: armed here, before the REST dispatch, so a rejecting or
        // throwing create still leaves this client willing to adopt the
        // room it asked for (and its in-flight echoes lawful).
        $this->wantsRoomMembership = true;

        // [S-console-once-07 r1] The hold switch is provisional until the REST
        // leg settles: capture the live room's access data and restore it on
        // rejection. The ladder replays whatever the hold says as the room's
        // fresh-gate credential, so a rejected attempt that leaves its own
        // password (or null) behind silently poisons the LIVE room's rejoin.
        $previousPassword = $this->groupPassword;
        $this->groupPassword = $password;

        return $this->api->createSyncPlayGroup($name, $password, $memberName ?? $this->memberName)->then(function (SyncPlaySession $session) use ($name, $password) {
            $this->session = $session;
            $this->currentRoom = new SyncPlayGroup($session->roomId, $name, $password === null || $password === '', 1);
            $this->isHost = true;
            $this->members = [
                new SyncPlayUser($this->memberId ?? '', $this->memberName ?? Lang::t('syncplay.you'), true),
            ];
            $this->playbackState = 'stopped';
            $this->playbackRate = 1.0;
            // Join-side estimator hygiene [S-playback-05, finding
            // phlix-console-playback-013]: SPEC §10.1's reset belongs to the
            // CONNECTION generation, not only the socket teardown — a direct
            // rejoin that never crossed a dropConnectionGeneration (host
            // create, or a join adopted over a still-warm estimator) must
            // never carry the old room's offset/drift into the new round.
            $this->timeSync->reset();
            $this->clearRoomContext();
            $this->startFreshLadder();

            try {
                return $this->connectWebSocket($session);
            } catch (Throwable $error) {
                // [S-playback-008, finding phlix-console-playback-008] A dial
                // that throws SYNCHRONOUSLY (hostless URL, transport
                // construction failure, vanished event pump) never opens a
                // framed channel: tear the socket down deterministically and
                // walk every room-scoped field back down BEFORE rethrowing, so
                // the rejected join promise and the service state agree —
                // isInRoom() must never claim a room whose dial died at
                // construction.
                $this->disconnectWebSocket();
                $this->clearRoomState();

                throw $error;
            }
        }, function (Throwable $error) use ($previousPassword): never {
            $this->groupPassword = $previousPassword;

            throw $error;
        });
    }

    /**
     * Join an existing SyncPlay room — the SOLE joiner [S-playback-07 / playback-019].
     *
     * A direct join used to POST joinSyncPlayGroup twice: once from the modal
     * Enter handler in PlayerScreen and again here via onSyncPlayJoined. The
     * Enter handler now emits the selected list row and this method is the
     * only joinSyncPlayGroup caller on the join rail.
     *
     * The join also mirrors the room into currentRoom [playback-055] — the
     * asymmetry vs createRoom (which sets it from the caller's arguments)
     * left the guard-protected GROUP_STATE label/count rebuild branch a
     * permanent no-op for joiners, and getCurrentRoom() null after an
     * otherwise successful join. Identity stays session-authoritative
     * (S414: the join ack's group_id); only the label fields borrow the
     * caller-known row, exactly as createRoom borrows its name and derives its
     * publicness from the password it actually sent.
     *
     * @param SyncPlayGroup|null $knownRoom the list row the user picked, when the caller has it
     * @param string|null        $password  Plaintext group password; held for
     *                                      the socket join and replayed on
     *                                      every reconnect rung [S-console-once-07]
     * @param string|null        $memberName Display name override for the
     *                                      joiner (defaults to the service identity)
     *
     * @return PromiseInterface<SyncPlaySession>
     */
    public function joinRoom(string $roomId, ?SyncPlayGroup $knownRoom = null, ?string $password = null, ?string $memberName = null): PromiseInterface
    {
        // SPEC §10.1's latch re-arm rides the CALLER'S intent, not the
        // outcome: armed here, before the REST dispatch, so a rejecting or
        // throwing join still leaves this client willing to adopt the room
        // it asked for (and its in-flight echoes lawful).
        $this->wantsRoomMembership = true;

        // [S-console-once-07 r1] Provisional hold switch, restored on REST
        // rejection: a failed join of another room must never overwrite the
        // live room's access data (see createRoom for the replay law).
        $previousPassword = $this->groupPassword;
        $this->groupPassword = $password;

        return $this->api->joinSyncPlayGroup($roomId, $password, $memberName ?? $this->memberName)->then(function (SyncPlaySession $session) use ($knownRoom) {
            $this->session = $session;
            $this->currentRoom = new SyncPlayGroup(
                $session->roomId,
                $knownRoom !== null ? $knownRoom->name : '',
                $knownRoom !== null ? $knownRoom->isPublic : true,
                $knownRoom !== null ? $knownRoom->memberCount : 1,
            );
            $this->isHost = false;
            $this->playbackState = 'stopped';
            $this->playbackRate = 1.0;
            // Join-side estimator hygiene [S-playback-05, finding
            // phlix-console-playback-013]: see createRoom — the rejoin's
            // fresh round must start from an untrained clock even when the
            // previous room ended without a generation boundary.
            $this->timeSync->reset();
            $this->clearRoomContext();
            $this->startFreshLadder();

            try {
                return $this->connectWebSocket($session);
            } catch (Throwable $error) {
                // [S-playback-008, finding phlix-console-playback-008] A dial
                // that throws SYNCHRONOUSLY never opens a framed channel: tear
                // the socket down deterministically and walk every room-scoped
                // field back down BEFORE rethrowing, so the rejected join
                // promise and the service state agree — isInRoom() must never
                // claim a room whose dial died at construction.
                $this->disconnectWebSocket();
                $this->clearRoomState();

                throw $error;
            }
        }, function (Throwable $error) use ($previousPassword): never {
            $this->groupPassword = $previousPassword;

            throw $error;
        });
    }

    /**
     * Leave the current SyncPlay room.
     *
     * [S-playback-16] The goodbye must land even when the socket is dead.
     * Before this, a leave while the reconnect ladder held the session (or
     * after exhaustion — S-playback-06) only cancelled local timers: the
     * server kept the membership as a ghost member forever, and the REST
     * door {@see ApiClient::leaveSyncPlayGroup()} had zero callers (finding
     * phlix-console-playback-004, QA R-005). When the GROUP_LEAVE frame did
     * not go out — socket already dropped, dial never completed, or the send
     * itself threw — the REST leave fires fire-and-forget once local state
     * is cleared. A REST failure means the membership was already gone
     * (kicked, expired) with no door left to knock, so its rejection is
     * swallowed rather than toasted from a sync call site.
     *
     * [S-console-once-39] Exhaustion now walks this same door itself — it
     * clears the session and carries the REST goodbye at the moment the
     * ladder dies ({@see self::attemptReconnect()}) — so a later leaveRoom()
     * from the UI early-returns on the session guard and never double-leaves.
     */
    public function leaveRoom(): void
    {
        if ($this->session === null) {
            return;
        }

        $roomId = $this->session->roomId;

        // SPEC §10.1's intended-membership latch DISARMS here, BEFORE the
        // `group_leave` ships — the law's own ordering — so the refusal
        // covers every leg of this door: a socket send that throws, a
        // write that returns false, or the REST fallback hanging unresolved
        // can never leave a post-leave in-flight group_state echo to
        // re-adopt the room this call just left.
        $this->wantsRoomMembership = false;

        // Send leave message if connected
        $leftOverSocket = false;
        if ($this->connected && $this->wsConnection !== null) {
            $leaveMessage = Framing::frame(SyncPlayDialect::TYPE_GROUP_LEAVE, [
                'group_id' => $roomId,
                'member_id' => $this->memberId ?? '',
            ]);

            try {
                // A false return is a failed write just like a throw: the
                // goodbye never left this process, so the REST door must carry it.
                $leftOverSocket = $this->wsConnection->send($leaveMessage) !== false;
            } catch (\Throwable) {
                // Ignore send errors during disconnect; the REST fallback below carries the goodbye.
            }
        }

        $this->disconnectWebSocket();
        $this->clearRoomState();

        if (!$leftOverSocket) {
            $this->api->leaveSyncPlayGroup($roomId)
                ->then(null, static fn (\Throwable $e): ?bool => null);
        }
    }

    /**
     * Walk every room-scoped piece of service state down.
     *
     * Shared by the intentional leave ({@see self::leaveRoom()}) and the
     * terminal reconnect-exhaustion door ([S-console-once-39], finding
     * phlix-console-once-047): a dead ladder means the membership is over, so
     * both paths must land on identical state — and the access hold stays
     * room-scoped either way ([S-console-once-07]: a later join of a
     * different, open group must never replay this room's password).
     */
    private function clearRoomState(): void
    {
        $this->session = null;
        $this->groupPassword = null;
        $this->currentRoom = null;
        $this->members = [];
        $this->isHost = false;
        $this->playbackState = 'stopped';
        $this->playbackPosition = 0;
        $this->playbackRate = 1.0;
        $this->currentMediaId = '';
        $this->currentHostId = null;
        $this->clearRoomContext();
    }

    /**
     * List public rooms.
     *
     * @return PromiseInterface<list<SyncPlayGroup>>
     */
    public function listRooms(): PromiseInterface
    {
        return $this->api->listSyncPlayGroups();
    }

    // ---- Playback Commands (Host Only) ----------------------------------

    /**
     * Send a play command to all members.
     *
     * Host-gated: a non-host call is refused with a typed, translated
     * outcome (finding phlix-console-playback-001) — never the old silent
     * void that made theater of the guard.
     *
     * @param int $position Position in milliseconds
     */
    public function sendPlay(int $position): SyncPlayControlResult
    {
        if (!$this->isHost) {
            return SyncPlayControlResult::NOT_HOST;
        }
        if (!$this->connected) {
            return SyncPlayControlResult::NOT_CONNECTED;
        }

        $fields = [
            'group_id' => $this->session->roomId ?? '',
            'member_id' => $this->memberId ?? '',
            'position' => $position,
        ];

        // M-SYNCPLAY-12 (findings console-once-002, console-playback-014):
        // same law the report leg obeys — stamp server_time only while the
        // clock is TRAINED; with zero accepted TIME_PONG samples (or one
        // aged past the freshness bound) the key is ABSENT, never a bare
        // local-clock read or a fossil offset dressed up as synchronized
        // time.
        if ($this->timeSync->isTrained()) {
            $fields['server_time'] = $this->timeSync->getSynchronizedTime();
        }

        $message = Framing::frame(SyncPlayDialect::TYPE_PLAYBACK_PLAY, $fields);

        // Finding phlix-console-playback-015: the write result is no longer
        // discarded — the old unconditional `return SENT` made a dead
        // half-open socket report success. Anything but a `true` from
        // send() (false, or null from a partial write or the null-connection
        // `?->` — the report leg pins the same `=== true` law) names itself
        // SEND_FAILED instead.
        if ($this->wsConnection?->send($message) !== true) {
            return SyncPlayControlResult::SEND_FAILED;
        }

        return SyncPlayControlResult::SENT;
    }

    /**
     * Send a pause command to all members.
     *
     * Host-gated with a typed, translated refusal outcome (finding
     * phlix-console-playback-001).
     *
     * @param int $position Position in milliseconds
     */
    public function sendPause(int $position): SyncPlayControlResult
    {
        if (!$this->isHost) {
            return SyncPlayControlResult::NOT_HOST;
        }
        if (!$this->connected) {
            return SyncPlayControlResult::NOT_CONNECTED;
        }

        $fields = [
            'group_id' => $this->session->roomId ?? '',
            'member_id' => $this->memberId ?? '',
            'position' => $position,
        ];

        // M-SYNCPLAY-12 (findings console-once-002, console-playback-014):
        // stamp only while the clock is TRAINED — see the sendPlay arm for
        // the law.
        if ($this->timeSync->isTrained()) {
            $fields['server_time'] = $this->timeSync->getSynchronizedTime();
        }

        $message = Framing::frame(SyncPlayDialect::TYPE_PLAYBACK_PAUSE, $fields);

        // Finding phlix-console-playback-015: honour the write result — see
        // the sendPlay arm.
        if ($this->wsConnection?->send($message) !== true) {
            return SyncPlayControlResult::SEND_FAILED;
        }

        return SyncPlayControlResult::SENT;
    }

    /**
     * Send a seek command to all members.
     *
     * Host-gated with a typed, translated refusal outcome (finding
     * phlix-console-playback-001).
     *
     * @param int $fromPosition Position being seeked from (ms)
     * @param int $toPosition Target position (ms)
     */
    public function sendSeek(int $fromPosition, int $toPosition): SyncPlayControlResult
    {
        if (!$this->isHost) {
            return SyncPlayControlResult::NOT_HOST;
        }
        if (!$this->connected) {
            return SyncPlayControlResult::NOT_CONNECTED;
        }

        $fields = [
            'group_id' => $this->session->roomId ?? '',
            'member_id' => $this->memberId ?? '',
            'from_position' => $fromPosition,
            'to_position' => $toPosition,
        ];

        // M-SYNCPLAY-12 (findings console-once-002, console-playback-014):
        // stamp only while the clock is TRAINED — see the sendPlay arm for
        // the law.
        if ($this->timeSync->isTrained()) {
            $fields['server_time'] = $this->timeSync->getSynchronizedTime();
        }

        $message = Framing::frame(SyncPlayDialect::TYPE_PLAYBACK_SEEK, $fields);

        // Finding phlix-console-playback-015: honour the write result — see
        // the sendPlay arm.
        if ($this->wsConnection?->send($message) !== true) {
            return SyncPlayControlResult::SEND_FAILED;
        }

        return SyncPlayControlResult::SENT;
    }

    // ---- Internal -------------------------------------------------------

    /**
     * Connect to the SyncPlay WebSocket relay.
     *
     * @return PromiseInterface<SyncPlaySession>
     */
    private function connectWebSocket(SyncPlaySession $session): PromiseInterface
    {
        $deferred = new Deferred();

        // Close + detach any prior socket before dialing: its late callbacks
        // must never mutate state owned by the new connection.
        $this->detachSocket($this->wsConnection);
        $this->wsConnection = null;

        // Build WebSocket URL
        $wsUrl = $this->buildWebSocketUrl($session);

        // Cleartext exposure must be loud, not merely inferable [finding
        // phlix-console-playback-011]: the bearer JWT (and, on the join frame,
        // the group credential digest) ride this socket, and until now no
        // arm of the path — neither the http:// inference nor the documented
        // escape hatch — said so. Runs BEFORE the dial so the trace exists
        // even when the socket then fails to connect.
        $this->warnOnCleartextDial($wsUrl, $session->serverUrl);

        // Create async TCP connection (Workerman-style; via the injectable
        // seam — S414. Production path constructs the identical object).
        $conn = ($this->connectionFactory)($wsUrl);
        $this->wsConnection = $conn;

        // A throwing user callback on this connection would otherwise hit the
        // vendor funnel: ConnectionInterface::error() with no errorHandler set
        // calls Worker::stopAll(250) (ConnectionInterface.php:174-186) and
        // takes the whole TUI down for one bad handler. Pinning a logging
        // errorHandler at dial keeps the socket contract honest — the bridge's
        // safeCall already refuses to let one handler kill the pump; the
        // connection layer must not either. (error() only reads this property;
        // no handshake/TLS path touches it, and destroy() nulls it on teardown.)
        $conn->errorHandler = static function (Throwable $throwable): void {
            error_log('SyncPlay WS callback error: ' . $throwable->getMessage());
        };

        // Auth carrier (phlix-server 424c14d0 dual-carrier law, query
        // RETIRING): the JWT rides in the WS handshake as
        // `Sec-WebSocket-Protocol: bearer, <jwt>` via the vendor's
        // websocketClientProtocol seam — MUST be set before connect(),
        // because Ws::onConnect builds the handshake the moment the TCP
        // socket is established. Empty token ⇒ no offer header at all:
        // the server rejects the upgrade pre-101 exactly as it rejected
        // the legacy empty `?token=`, so there is no silent-anonymous path.
        $token = $this->getAuthToken();
        if ($token !== '') {
            $conn->websocketClientProtocol = self::BEARER_SUBPROTOCOL . ', ' . $token;
        }

        // Set up handlers against Workerman's REAL invocation shapes (verified
        // against the vendored call sites): onMessage is invoked as
        // ($connection, $data) (TcpConnection.php:715-831), onError as
        // ($connection, $code, $message) (AsyncTcpConnection.php:336,
        // TcpConnection.php:513/:1130). Typing these any other way turns every
        // genuine socket event into a TypeError that the vendor's try/catch
        // catches only to hand it to `error()` — which with no custom
        // errorHandler calls `Worker::stopAll(250)` — so the event never
        // reaches us and the process goes down with it.
        // onClose is invoked as ($connection) (TcpConnection.php:1180) and
        // onWebSocketConnect as ($connection, $response) (Protocols/Ws.php:
        // 493-495); the zero-parameter closures below accept those extra
        // arguments silently, as PHP does for user callables.
        //
        // A handler from a socket the service has already replaced (or torn
        // down on purpose) is a stale echo and is ignored via the identity
        // guard, so old sockets can never resurrect the ladder for a newer one.
        //
        // [S-playback-008, findings phlix-console-playback-008/013] The room
        // claims ride onWebSocketConnect, NOT onConnect: the vendor fires
        // onConnect the moment the TCP socket establishes and only THEN builds
        // the WS handshake (AsyncTcpConnection.php:565-568 → Ws::sendHandshake),
        // while onWebSocketConnect fires only after the 101 response validates
        // (Protocols/Ws.php:476-495). A server that accepts TCP and drops the
        // upgrade is not a live SyncPlay channel — connected=true, the ladder
        // reset, the ping/position loops and the GROUP_JOIN frame must wait for
        // a framed channel that actually lives, and the join Deferred must not
        // settle for a handshake that never completed.
        $conn->onWebSocketConnect = function () use ($deferred, $session, $conn): void {
            if ($conn !== $this->wsConnection) {
                return;
            }

            $this->connected = true;
            $this->reconnecting = false;
            $this->reconnectAttempts = 0;
            $this->reconnectExhausted = false;
            $this->cancelReconnectTimer();

            // Start time sync ping loop
            $this->startTimeSyncPing();

            // ...and the position-report loop (SPEC §9 item 2, finding
            // phlix-console-once-039): same handshake site, same guard
            // posture, the 5s cadence is client-side policy the wire owns.
            $this->startPeriodicPositionReport();

            // Join the group. [S-console-once-07] The held room credential rides
            // every join frame this path produces — first dial or reconnect
            // rung — because the server gate treats each one as a fresh join;
            // omitted (not emptied) for open groups, which is the shape the
            // gate's malformed-digest refusal is written around.
            // [phlix-console-once-001] On the socket that credential is the
            // client's OWN SHA-256 digest (SPEC §4 `password_hash`), never the
            // plaintext: the server consumes the digest verbatim, so a captured
            // or logged frame can never be replayed as a password. The REST
            // legacy arm (ApiClient create/join) still sends `password` and is
            // hashed server-side — deliberately unchanged.
            $joinPayload = [
                'group_id' => $session->roomId,
                'member_id' => $this->memberId ?? '',
                'member_name' => $this->memberName ?? 'Anonymous',
            ];
            if ($this->groupPassword !== null && $this->groupPassword !== '') {
                $joinPayload['password_hash'] = strtolower(hash('sha256', $this->groupPassword));
            }

            $joinMessage = Framing::frame(SyncPlayDialect::TYPE_GROUP_JOIN, $joinPayload);

            $this->wsConnection?->send($joinMessage);
            $deferred->resolve($session);
        };

        $conn->onMessage = function (AsyncTcpConnection $_connection, string $data) use ($conn): void {
            if ($conn !== $this->wsConnection) {
                return;
            }

            $this->handleMessage($data);
        };

        $conn->onError = function (
            AsyncTcpConnection $_connection,
            int|string $code,
            mixed $message,
        ) use (
            $deferred,
            $conn,
        ): void {
            if ($conn !== $this->wsConnection) {
                return;
            }

            $detail = self::describeConnectionError($code, $message);

            $this->connected = false;
            ($this->onError ?? fn () => null)('websocket_error', $this->honestErrorSurface($detail));

            try {
                $deferred->reject(new \RuntimeException('WebSocket connection failed: ' . $detail));
            } catch (\Throwable) {
                // Already resolved, ignore
            }

            $this->attemptReconnect();
        };

        $conn->onClose = function () use ($deferred, $conn): void {
            if ($conn !== $this->wsConnection) {
                return;
            }

            $this->connected = false;
            // SPEC §10.1 disconnect hygiene [S-console-once-35]: generation
            // bump + estimator reset + room/roster invalidation run BEFORE
            // the consumer callback and the ladder, so what onDisconnect
            // subscribers observe is an already-clean service (a reporting
            // screen must never render a room whose socket just died), and
            // every pong racing the teardown is refused against the new
            // epoch.
            $this->dropConnectionGeneration();
            // Deterministic teardown, the HubRelayConsumer::close() discipline
            // [phlix-console-playback-016]: silence this socket's handlers and
            // close it HERE, so the slot never hands a half-wired socket to a
            // later dial. The vendor has destroyed the connection by the time
            // onClose fires; close() on a destroyed socket is a documented
            // no-op (TcpConnection::close() early-returns on CLOSED status).
            $this->detachSocket($conn);
            $this->wsConnection = null;
            // [S-playback-008] A dial whose TCP leg lived but whose upgrade was
            // dropped never reaches onWebSocketConnect: reject the join promise
            // here too, or the awaiting consumer hangs forever while the ladder
            // quietly climbs. A close after a completed handshake finds the
            // deferred already settled and is swallowed exactly as the onError
            // arm swallows its late pair.
            try {
                $deferred->reject(new \RuntimeException('WebSocket connection closed before the handshake completed'));
            } catch (\Throwable) {
                // Already settled, ignore
            }
            ($this->onDisconnect ?? fn () => null)($this->reconnecting);

            $this->attemptReconnect();
        };

        // Connect asynchronously
        $conn->connect();

        /** @var PromiseInterface<SyncPlaySession> */
        return $deferred->promise();
    }

    /**
     * Normalize Workerman's onError pair — an int constant code
     * (CONNECT_FAIL/SEND_FAIL) plus a free-form mixed message — into the
     * single-line detail string the service-level onError consumers receive.
     * The vendor's `emitError(int $code, mixed $msg)` types the message
     * `mixed`, so nothing beyond the int constants is trusted at this
     * boundary: scalars stringify, everything else degrades to its type name.
     */
    private static function describeConnectionError(int|string $code, mixed $message): string
    {
        $label = match (true) {
            $code === AsyncTcpConnection::CONNECT_FAIL => 'connect failed',
            $code === AsyncTcpConnection::SEND_FAIL => 'send failed',
            is_string($code) => $code,
            default => 'error ' . $code,
        };

        $detail = match (true) {
            is_string($message) => $message,
            is_scalar($message) => (string) $message,
            $message === null => '',
            default => gettype($message) . ' detail',
        };

        return $detail === '' ? $label : $label . ': ' . $detail;
    }

    /**
     * Silence every handler on the given socket, then close it.
     */
    private function detachSocket(?AsyncTcpConnection $conn): void
    {
        if ($conn === null) {
            return;
        }

        $conn->onConnect = null;
        $conn->onWebSocketConnect = null;
        $conn->onMessage = null;
        $conn->onError = null;
        $conn->onClose = null;

        try {
            $conn->close();
        } catch (\Throwable) {
            // Ignore close errors
        }
    }

    /**
     * Tear the socket down on purpose: cancel the ladder, silence the
     * handlers, close. Intentional exits must never re-arm a reconnect
     * loop nor surface a 'disconnected' event for our own goodbyes.
     */
    private function disconnectWebSocket(): void
    {
        $this->reconnecting = false;
        $this->cancelReconnectTimer();
        $this->cancelPingTimer();
        $this->cancelPositionTimer();

        $conn = $this->wsConnection;
        $this->wsConnection = null;

        $this->detachSocket($conn);

        $this->connected = false;

        // An intentional exit is still a generation boundary [S-console-once-35]:
        // the leaveRoom and reconnect-exhausted paths end the current
        // connection without an onClose of a live socket, so the same hygiene
        // must run here — a later join on this instance must never validate a
        // pong against a slot or clock left over from the room just left.
        $this->dropConnectionGeneration();
    }

    /**
     * Arm a fresh reconnect budget for a (re)joined room.
     */
    private function startFreshLadder(): void
    {
        $this->cancelReconnectTimer();
        $this->reconnectAttempts = 0;
        $this->reconnecting = false;
        $this->reconnectExhausted = false;
        $this->tlsHonestSurfaced = false;
    }

    /**
     * Decide what the error surface shows for one failed rung.
     *
     * The inferred-https→wss trap (finding console-playback-047): against a
     * server whose :8097 worker terminates no TLS, the handshake dies with
     * raw OpenSSL prose and the user sees noise, not the exit door. When the
     * scheme was INFERRED (no explicit override — the caller already knows
     * what it asked for) and the failure carries a TLS-transport signature,
     * surface {@see TLS_ESCAPE_HATCH_HINT} exactly once per chain; every
     * later rung keeps the raw detail, and the deferred rejection always
     * carries the full raw detail for the log surface.
     */
    private function honestErrorSurface(string $detail): string
    {
        if (
            $this->wsScheme === null
            && !$this->tlsHonestSurfaced
            && self::carriesTlsSignature($detail)
        ) {
            $this->tlsHonestSurfaced = true;

            return self::TLS_ESCAPE_HATCH_HINT;
        }

        return $detail;
    }

    /**
     * Recognise the transport-layer fingerprints of a wss dial against a
     * plaintext listener (OpenSSL alert strings observed on this estate).
     */
    private static function carriesTlsSignature(string $detail): bool
    {
        $needle = strtolower($detail);
        foreach (['ssl', 'tls', 'handshake', 'wrong version', 'unknown protocol', 'packet length'] as $signature) {
            if (str_contains($needle, $signature)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Attempt to reconnect after an unexpected disconnect — capped
     * exponential ladder (1s, 2s, 4s, …), same budget idiom as
     * {@see HubRelayConsumer}. Exhaustion fails loud, not forever — and
     * since [S-console-once-39] (finding phlix-console-once-047) it also
     * fails FINAL: the room comes down and a terminal disconnect echoes.
     */
    private function attemptReconnect(): void
    {
        if ($this->session === null || $this->reconnectTimer !== null) {
            return;
        }

        if ($this->reconnectAttempts >= self::MAX_RECONNECT_ATTEMPTS) {
            // [S-console-once-39] Capture the room id while the guard above
            // still narrows the session to non-null — every teardown step
            // below (and PHPStan's call-site skepticism) can lose sight of it,
            // and the REST goodbye needs the id after the state is cleared.
            $roomId = $this->session->roomId;

            // Terminal: tear down the session's long-lived resources BEFORE
            // declaring the ladder dead [phlix-console-playback-016]. Without
            // this the 30s time-sync ping keeps ticking forever against a dead
            // transport (its callback captures $this, so the service can never
            // be collected) and a still-held errored socket keeps its handlers.
            $this->disconnectWebSocket();
            $this->reconnectExhausted = true;

            // [S-console-once-39] A dead ladder is a dead membership (finding
            // phlix-console-once-047): the room comes down through the very
            // door a manual leave uses, so isInRoom() stops claiming a live
            // room and the Player's Reconnecting overlay — gated on the
            // service still holding one — clears instead of lying forever.
            $this->clearRoomState();

            // State clean BEFORE subscribers see it (the S-console-once-35
            // onClose doctrine). The terminal echo carries true: the screen
            // takes its not-in-group arm, and nothing downstream can read
            // this connection as "still reconnecting".
            ($this->onDisconnect ?? fn () => null)(true);

            ($this->onError ?? fn () => null)(
                'reconnect_exhausted',
                sprintf('SyncPlay reconnect stopped after %d failed attempts', self::MAX_RECONNECT_ATTEMPTS)
                    . ($this->tlsHonestSurfaced
                        ? ' — a plaintext-only :8097 worker can cause this; see ' . self::ENV_WS_SCHEME . '.'
                        : ''),
            );

            // No-ghost-members duty [S-playback-16]: with the session already
            // cleared, no later leaveRoom() will ever reach the REST door
            // (its guard early-returns), so the goodbye must ride NOW or
            // never. Fire-and-forget with the same swallowed-failure law as
            // leaveRoom: a rejection here means the membership was already
            // gone (kick/expiry), not a problem to surface twice.
            $this->api->leaveSyncPlayGroup($roomId)
                ->then(null, static fn (\Throwable $e): ?bool => null);

            return;
        }

        if ($this->loop === null) {
            // No scheduler wired — honest no-op (App injects the global
            // react loop; a service built without one simply never retries).
            return;
        }

        $this->reconnecting = true;
        // Backoff attempts are 1-based: this rung follows failure number
        // reconnectAttempts + 1 of the current budget.
        $delay = $this->reconnectBackoff->secondsForAttempt($this->reconnectAttempts + 1);
        $this->reconnectAttempts++;

        $this->reconnectTimer = $this->loop->addTimer($delay, function (): void {
            $this->reconnectTimer = null;

            if ($this->session === null || $this->reconnecting === false) {
                return;
            }

            /** @var SyncPlaySession $session */
            $session = $this->session;
            // An onError-only drop leaves the failed socket in the slot (no
            // onClose pair yet). Detach it deterministically before dialing
            // the replacement; a bare null would strand it half-wired with an
            // unclosed fd [phlix-console-playback-016].
            $this->detachSocket($this->wsConnection);
            $this->wsConnection = null;

            // A dial that throws synchronously (the event-pump stopguard, a
            // transport construction failure) must not escape into the loop's
            // timer dispatch — it would kill the pump the whole TUI runs on.
            // Surface it on the error channel and climb to the next rung.
            try {
                // The dial failed asynchronously: its onError handler has
                // already surfaced the event and armed the next rung; consume
                // the rung's rejection so react/promise never prints an
                // "Unhandled promise rejection" notice for a controlled retry.
                $this->connectWebSocket($session)->then(null, static function (): void {
                });
            } catch (\Throwable $throwable) {
                ($this->onError ?? static fn (): null => null)(
                    'websocket_connect_failed',
                    ExceptionSentences::composed(Lang::t('syncplay.ctx_reconnect_failed'), $throwable),
                );
                $this->attemptReconnect();
            }
        });
    }

    private function cancelReconnectTimer(): void
    {
        if ($this->loop !== null && $this->reconnectTimer !== null) {
            $this->loop->cancelTimer($this->reconnectTimer);
        }

        $this->reconnectTimer = null;
    }

    private function cancelPingTimer(): void
    {
        if ($this->loop !== null && $this->pingTimer !== null) {
            $this->loop->cancelTimer($this->pingTimer);
        }

        $this->pingTimer = null;
    }

    /**
     * Build the WebSocket URL for a session.
     *
     * Scheme and host follow the configured server base; the PORT is the
     * dedicated SyncPlay worker ({@see DEFAULT_WS_PORT}, overridable per
     * server entry) — never the API port baked into serverUrl, because the
     * :8096 HTTP worker does not perform the WebSocket upgrade. The PATH is
     * the estate convention {@code /api/v1/syncplay/ws} (phlix-syncplay
     * SPEC §8.4): the :8097 worker authenticates from the handshake and
     * does NOT route on the path, so the group is addressed inside the
     * GROUP_JOIN/GROUP_LEAVE frames (see onWebSocketConnect) and the raw group id
     * never enters the dial URL — WS path access logs stay free of room
     * identifiers (finding phlix-console-once-046). The URL
     * carries NO credential: since phlix-server 424c14d0 the handshake
     * law is the `Sec-WebSocket-Protocol: bearer, <jwt>` header (see
     * class docblock and server docs/dev/WEBSOCKET_AUTH_CARRIERS.md);
     * the retired `?token=` query carrier must not reappear here —
     * sending both with differing values is refused pre-101.
     *
     * The `wss://` form (https base) is canonical wire notation; the
     * default connection seam ({@see WebSocketDialer}) translates it
     * into Workerman v5.2.2's two-layer TLS form — the vendor has no
     * `Protocols\Wss` class and would throw at construction otherwise.
     *
     * Escape hatch (S-playback-11): when an explicit scheme is resolved
     * ({@see self::$wsScheme} — env PHLIX_SYNCPLAY_WS_SCHEME or the
     * syncplay_ws_scheme config knob) it wins over the https/http
     * inference, so an https API base whose :8097 worker serves plaintext
     * can still dial ws:// deliberately.
     *
     * The https/http test is case-insensitive (S-playback-10,
     * phlix-console-playback-022): normalizeUrl preserves a typed
     * `HTTPS://` base verbatim, and the lowercased haystack is also what
     * Config::isInsecureUrl tests — a case-sensitive check here derived
     * plaintext ws:// for such a base while no warning path fired.
     */
    private function buildWebSocketUrl(SyncPlaySession $session): string
    {
        $scheme = ($this->wsScheme
            ?? (str_starts_with(strtolower($session->serverUrl), 'https://') ? 'wss' : 'ws')) . '://';
        $host = parse_url($session->serverUrl, PHP_URL_HOST);
        if (!is_string($host) || $host === '') {
            throw new \InvalidArgumentException(
                sprintf('SyncPlay server URL has no host: "%s"', $session->serverUrl),
            );
        }
        $port = $this->wsPort ?? self::DEFAULT_WS_PORT;

        return sprintf(
            '%s%s:%d/api/v1/syncplay/ws',
            $scheme,
            $host,
            $port,
        );
    }

    /**
     * Name the cleartext exposure at the moment of the dial [finding
     * phlix-console-playback-011, merged NET-001/SEC-003].
     *
     * Two arms, each surfacing exactly once per service instance (the
     * reconnect ladder would otherwise shout the same sentence every rung):
     *  - a plaintext ws:// carrying credentials to a NON-loopback host: the
     *    bearer JWT (and the join frame's credential) ride unencrypted. The
     *    dial is not refused — LAN deployments legitimately run plaintext
     *    :8097 and Config's own http:// posture is warn-never-block — but it
     *    never stays silent either. Loopback targets are exempt: the bytes
     *    never leave the machine.
     *  - the https-base hatch downgrade: an explicit scheme override
     *    (PHLIX_SYNCPLAY_WS_SCHEME / syncplay_ws_scheme) forcing ws:// under
     *    an https API base is the operator's deliberate escape hatch (the
     *    plaintext-only :8097 worker case TLS_ESCAPE_HATCH_HINT exists for),
     *    and a deliberate decision must read as one in the log.
     *
     * The line rides the sanctioned off-tty error_log sink (stdout is the
     * TUI canvas); only fixed prose plus the dialled host appear — never
     * the token.
     */
    private function warnOnCleartextDial(string $wsUrl, string $serverUrl): void
    {
        $host = parse_url($wsUrl, PHP_URL_HOST);
        if (!is_string($host) || $host === '') {
            return;
        }

        $isPlaintext = strtolower((string) parse_url($wsUrl, PHP_URL_SCHEME)) === 'ws';
        if (!$isPlaintext) {
            return;
        }

        $httpsBase = str_starts_with(strtolower($serverUrl), 'https://');
        if ($this->wsScheme === 'ws' && $httpsBase && !$this->hatchDowngradeWarned) {
            $this->hatchDowngradeWarned = true;
            error_log(sprintf(
                'SyncPlay TLS downgrade: the https base %s is dialing plaintext ws:// because the scheme '
                . 'override (%s / syncplay_ws_scheme) forced it.',
                $host,
                self::ENV_WS_SCHEME,
            ));
        }

        if ($this->cleartextCredentialWarned || $this->getAuthToken() === '' || self::hostIsLoopback($host)) {
            return;
        }

        $this->cleartextCredentialWarned = true;
        error_log(sprintf(
            'SyncPlay cleartext warning: the bearer token to %s dials unencrypted ws:// — the credential '
            . 'is readable on the network path. Use an https server base (or a trusted LAN) for this server.',
            $host,
        ));
    }

    /**
     * Loopback test for the cleartext warning: 127.0.0.0/8 (any spelling),
     * ::1 (bracketed or bare, as parse_url hands each) and the localhost
     * name. Everything else is "somebody else's wire".
     */
    private static function hostIsLoopback(string $host): bool
    {
        $bare = strtolower(trim($host, '[]'));
        if ($bare === 'localhost' || $bare === '::1') {
            return true;
        }

        return filter_var($bare, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false
            && str_starts_with($bare, '127.');
    }

    /**
     * Get the auth token for the WebSocket bearer sub-protocol carrier.
     */
    private function getAuthToken(): string
    {
        // Get token from ApiClient
        $token = $this->api->token();

        if ($token === null) {
            return '';
        }

        // Return the access token
        return $token->accessToken;
    }

    /**
     * Handle an incoming WebSocket message.
     */
    private function handleMessage(string $raw): void
    {
        try {
            $message = Framing::decode($raw);
        } catch (\Throwable $throwable) {
            // Malformed inbound text is dropped, but never swallowed dark
            // (S-playback-02, XPLAT fold of playback-018): one diagnostic
            // line rides the sanctioned off-tty error_log sink so an
            // upstream writing garbage onto our socket is visible instead
            // of looking like a dead room. Only the exception's own
            // message is quoted — never the raw frame bytes. Both quoted
            // legs are decode-error text this process did not author:
            // each passes through the display sanitizer and a 96-char
            // bound, so an error_log sink that inherits stderr can never
            // render control bytes or an overlong field (console-
            // playback-084, the shape S-playback-004 standardised).
            error_log(
                'SyncPlay inbound frame undecodable: '
                . substr(Sanitize::untrustedForDisplay($throwable::class), 0, 96)
                . ': '
                . substr(Sanitize::untrustedForDisplay($throwable->getMessage()), 0, 96)
            );

            return;
        }

        // SPEC §2 receive law at the dispatch entry (S-console-once-31): a
        // frame whose `protocol_version` this build does not understand is
        // dropped whole — never read, never dispatched. Absent versions and
        // the deprecated {type,data} error envelope stay tolerated exactly
        // like the server's BC lanes; see the validator's docblock for the
        // arm-by-arm law and the silent-drop posture rationale. The refusal
        // is never dark (S-playback-02 law, finding phlix-console-once-037,
        // step S-cononce-030): the library's onFrameDropped('malformed')
        // vocabulary has no console transport, so the sanctioned off-tty
        // error_log sink names the refused frame's type leg — untrusted wire
        // text, so it rides the sink sanitized and 96-char bounded (the
        // console-playback-084 shape), exactly like every other refusal arm.
        if (!Framing::validateEnvelope($message)) {
            error_log(
                'SyncPlay inbound frame refused by the envelope gate: '
                . substr(Sanitize::untrustedForDisplay(self::describeEnvelopeType($message)), 0, 96)
            );

            return;
        }

        $type = $message['type'] ?? '';

        // SPEC §4 grouped-delivery law (LW-044, finding phlix-console-once-011,
        // step S-cononce-011): the five room-scoped playback fan-outs are
        // refused WHOLE by a client holding no group — membership is implicit
        // in the broadcast, so a post-leave in-flight (or forged) frame is
        // unattributable, and applying it mints player and overlay state for
        // a room this client is not in. The lane is genuinely reachable
        // ungrouped: an onError drop leaves this onMessage closure wired
        // until the detachSocket ladder, while leaveRoom()/the terminal door
        // have already cleared the session. The LW-044 named exceptions with
        // honest ungrouped producers (error, time_sync/time_pong, group_list,
        // chat, typing, host_elect, INFO message-frames) are deliberately not
        // in the roster and keep their arms below. The refusal is never dark
        // (S-playback-02): the type is untrusted wire text, so it rides the
        // sink sanitized and 96-char bounded (console-playback-084 shape),
        // and the is_string leg mirrors the default arm's narrowing belt —
        // the envelope gate already pins it, this arm still never casts blind
        // mixed.
        if ($this->session === null && is_string($type) && in_array($type, self::GROUPED_PLAYBACK_TYPES, true)) {
            error_log(
                'SyncPlay playback frame refused without a current room: '
                . substr(Sanitize::untrustedForDisplay($type), 0, 96)
            );

            return;
        }

        switch ($type) {
            case SyncPlayDialect::TYPE_GROUP_STATE:
                $this->handleGroupState($message);
                break;

            case SyncPlayDialect::TYPE_TIME_PONG:
                $this->handleTimePong($message);
                break;

            case SyncPlayDialect::TYPE_TIME_SYNC:
                $this->handleTimeSync($message);
                break;

            case SyncPlayDialect::TYPE_PLAYBACK_PLAY:
            case SyncPlayDialect::TYPE_PLAYBACK_PAUSE:
            case SyncPlayDialect::TYPE_PLAYBACK_SEEK:
                $this->handlePlaybackCommand($message);
                break;

            case SyncPlayDialect::TYPE_ERROR:
            case Framing::LEGACY_TYPE_ERROR:
                $this->handleError($message);
                break;

            case SyncPlayDialect::TYPE_INFO:
                $this->handleInfo($message);
                break;

            case SyncPlayDialect::TYPE_HOST_ELECT:
                $this->handleHostElect($message);
                break;

            case SyncPlayDialect::TYPE_PLAYBACK_SYNC:
                $this->handlePlaybackSync($message);
                break;

            case SyncPlayDialect::TYPE_PLAYBACK_QUEUE:
                $this->handlePlaybackQueue($message);
                break;

            case SyncPlayDialect::TYPE_CHAT_MESSAGE:
                $this->handleChatMessage($message);
                break;

            case SyncPlayDialect::TYPE_CHAT_TYPING:
                $this->handleChatTyping($message);
                break;

            case SyncPlayDialect::TYPE_GROUP_LIST:
                $this->handleGroupList($message);
                break;

            default:
                // The envelope gate (SPEC §2, S-console-once-31) guarantees
                // a string type but deliberately owns no vocabulary — that is
                // the dispatcher's domain. Any type reaching no arm above
                // (a future server feature, or a declared-in-dialect type
                // this client never grew a handler for: host_transfer/
                // group_create/group_join/group_leave...) is dropped,
                // never silently (S-playback-02): one line per frame names
                // the type on the off-tty sink so server-side contract
                // drift is observable instead of dark. The is_string guard is
                // the type-narrowing belt mirroring what the gate already
                // pins (the validator refuses non-string types): the log arm
                // must never cast blind mixed on this config's rules. The
                // type is an untrusted wire field, so it rides the sink
                // sanitized and length-bounded — the same 96-char
                // untrustedForDisplay shape as every other arm (console-
                // playback-084).
                if (is_string($type)) {
                    error_log(
                        'SyncPlay inbound frame type has no handler: '
                        . substr(Sanitize::untrustedForDisplay($type), 0, 96)
                    );
                }
                break;
        }
    }

    /**
     * Name the type leg of an envelope-refused frame for the diagnostic
     * sink. Never casts blind mixed: Framing::decode has already pinned the
     * decoded shape to an array, but the gate convicts frames whose `type`
     * is absent or non-string, and frames with a valid type beside a bad
     * `protocol_version`. The type leg (or its class name when it is not a
     * string) is what identifies the offender upstream; the output is
     * display-safe by construction and the caller still bounds it.
     *
     * @param array<array-key, mixed> $message
     */
    private static function describeEnvelopeType(array $message): string
    {
        $type = $message['type'] ?? null;

        return is_string($type) && $type !== '' ? $type : get_debug_type($type);
    }

    /**
     * Handle GROUP_STATE message - full group sync.
     * @param array<string, mixed> $message
     */
    private function handleGroupState(array $message): void
    {
        $group = $message['group'] ?? [];
        if (!is_array($group)) {
            return;
        }

        // SPEC §10.1 "Post-leave echo — the intended-membership latch"
        // (finding phlix-console-once-035, step S-cononce-030): a voluntary
        // leaveGroup() is a stronger claim than item 2's involuntary drop —
        // while the latch is disarmed an inbound group_state is refused
        // WHOLE through the same 'malformed' drop lane LW-044's grouped
        // refusals use: zero writes to the cached group, and no onGroupState,
        // roster-diff onMemberLeft, identity adoption, or host re-eval fires
        // for a refused frame. The room id rides the sink sanitized and
        // 96-char bounded (the console-playback-084 shape) when the frame
        // names one; a frame with no honest room leg still refuses, with a
        // bare prefix. The ONLY way back to adoption is an explicit join —
        // createRoom()/joinRoom() re-arm at their call site.
        if (!$this->wantsRoomMembership) {
            $refusedRoomId = $group['group_id'] ?? null;
            error_log(
                'SyncPlay group_state refused after leave'
                . (is_string($refusedRoomId) && $refusedRoomId !== ''
                    ? ': ' . substr(Sanitize::untrustedForDisplay($refusedRoomId), 0, 96)
                    : '')
            );

            return;
        }

        // SPEC §10.1 replay/staleness gate (finding phlix-console-once-010,
        // step S-cononce-010) — runs BEFORE any adoption, so a refused frame
        // has zero side effects: no identity write, no store write, no roster
        // diff, no onGroupState repaint. Both producers mint the envelope
        // `timestamp` server-side at emit (phlix-server Messages::frame() and
        // hub SyncPlayRelayWorker::canonicalFrame() strip any payload copy and
        // stamp microtime-ms), so within one producer's clock it is a send-time
        // ordering no payload writer can forge.
        //
        // Room identity first: a group_state naming a room other than the live
        // mirror is not ours to fold. An absent/non-string group_id is not a
        // signal (the join-ack legs of older producers), and with no mirrored
        // room there is nothing to mismatch — §10.2's recovery law makes a
        // fresh group_state the ONLY resume path, so it must adopt.
        $rawRoomId = $group['group_id'] ?? null;
        $frameRoomId = is_string($rawRoomId) && $rawRoomId !== '' ? $rawRoomId : null;
        if ($frameRoomId !== null && $this->currentRoom !== null && $frameRoomId !== $this->currentRoom->id) {
            // The room id is untrusted wire text: sanitized and 96-char
            // bounded before the sink, the console-playback-084 shape.
            error_log(
                'SyncPlay group_state refused: names a room other than the current one: '
                . substr(Sanitize::untrustedForDisplay($frameRoomId), 0, 96)
            );

            return;
        }

        // The watermark slot is keyed on the frame's room when the wire
        // names one, else on the live mirror — the same room identity the
        // fold above just cleared.
        $slotRoomId = $frameRoomId ?? $this->currentRoom?->id;

        // Trust law (§4, the same bands normalizeWireStamp implements for
        // playback_sync): finite, epoch-band, unit-normalized to ms; anything
        // else reads as ABSENT (0) and adopts — absence is not evidence of
        // staleness, and the guard is opportunistic, never stricter than the
        // data allows.
        $stampMs = self::normalizeWireStamp($message['timestamp'] ?? null);
        if ($stampMs > 0) {
            $adjustedNowMs = $this->timeSync->getSynchronizedTime();

            // Leg 1 — late frame: more than the clock-step tolerance (2000 ms,
            // the estate's own repair-loop magnitude) behind adjusted-now is
            // backlog, not state, whatever the watermark says.
            if ($stampMs < $adjustedNowMs - self::STATE_WATERMARK_TOLERANCE_MS) {
                error_log(sprintf(
                    'SyncPlay group_state refused as stale: trusted stamp %d is more than %d ms behind adjusted-now %d',
                    $stampMs,
                    self::STATE_WATERMARK_TOLERANCE_MS,
                    $adjustedNowMs,
                ));

                return;
            }

            // Leg 2 — replay behind the room's high-water: a strict
            // magnitude comparison, so an EQUAL or within-tolerance-older
            // stamp adopts (same-millisecond refreshes are real on ms
            // clocks) and a sustained server clock step cannot freeze the
            // room behind a stale epoch. Only the SAME room's watermark
            // convicts: a fresher room's state moves the slot.
            if (
                $this->stateWatermarkMs !== null
                && $this->stateWatermarkRoomId === $slotRoomId
                && $stampMs < $this->stateWatermarkMs - self::STATE_WATERMARK_TOLERANCE_MS
            ) {
                error_log(sprintf(
                    'SyncPlay group_state refused as a replay: stamp %d is more than %d ms below the last adopted %d',
                    $stampMs,
                    self::STATE_WATERMARK_TOLERANCE_MS,
                    $this->stateWatermarkMs,
                ));

                return;
            }

            // Adopted with a trusted stamp: the watermark FOLLOWS it in both
            // directions and re-scopes to this frame's room. An untrusted
            // stamp never touches the slot (nothing trustworthy to record).
            $this->stateWatermarkMs = $stampMs;
            $this->stateWatermarkRoomId = $slotRoomId;
        }

        // Identity adoption (SPEC §9.2, finding phlix-console-once-036): the
        // server stamps `your_id` — the id THIS connection is known by —
        // beside `group` on the create/join acks (phlix-server
        // SyncPlayManager.php:1937/:1993 direct :8097 carrier; hub relay
        // SyncPlayRelayWorker.php:2291-2294 per-connection uuid carrier).
        // Host truth (`$hostId === $this->memberId` below) and the self-echo
        // discrimination built on it are only meaningful against the
        // server-stamped id, so the fabricated placeholder is replaced here —
        // BEFORE the host eval, so the very ack that assigns identity also
        // resolves it. Broadcast group_states carry no `your_id` (one frame
        // cannot hold per-recipient identity): absent or non-string is not a
        // signal and never reopens the adopted value, exactly like the
        // @phlix/syncplay library's onIdentityMismatch law. Sanitized on
        // storage per the C22/M-CONSOLE-33 ingest law — no raw server string
        // enters service state; a hostile id that sanitizes to something the
        // host frames never match just fails closed (isHost stays false).
        $yourId = $message['your_id'] ?? null;
        if (is_string($yourId) && $yourId !== '') {
            $this->memberId = Sanitize::untrustedForDisplay($yourId);
        }

        // Update room info.
        //
        // Ingest law (C22 lineage, M-CONSOLE-33): every server-sourced string
        // is terminal-sanitized when the frame is PARSED. `current_media_id`
        // and `playback_state` are WS bytes; today they only feed string
        // comparisons (`getSyncStatus()`'s === 'playing'/'paused' arms) and the
        // media id has no display reader at all — but the comparisons' INPUT is
        // still hostile-wire bytes, and the day any status line or future sink
        // embeds either field, this parse boundary is the only place left that
        // can defuse it. Sanitizing now keeps the whole WS ingest uniform: no
        // raw server string is ever stored in service state.
        $currentMediaId = $group['current_media_id'] ?? '';
        $this->currentMediaId = is_string($currentMediaId) ? Sanitize::untrustedForDisplay($currentMediaId) : '';
        // Position law of the state fold (finding phlix-console-playback-017
        // band, step S-playback-013; SPEC §4 "State-fold alignment" clamp
        // cure, finding phlix-console-once-039, step S-cononce-030): the
        // playhead consumer seeks the adopted anchor VERBATIM, so the fold
        // CLAMPS instead of the old fold-to-zero — a beyond-duration anchor
        // lands at the end of content, not a rewind to its top that throws
        // the member off the group anchor. The honest overshoot window
        // (report cadence projection inside the drift tolerance) still adopts
        // verbatim up to duration + GROUP_POSITION_SLACK_MS; the slack is
        // never painted onto the clamp. Only epoch-scale junk — a magnitude
        // no honest playhead reaches, the 1e18/2^62/PHP_INT_MAX class the
        // band exists to kill — keeps the fold to 0, as does a non-int leg.
        // With no positive duration this client holds, an over-duration
        // position is unclappable and the §4 law invents no ceiling: it
        // adopts under the absolute epoch-ms bound.
        $playbackPosition = $group['playback_position'] ?? 0;
        $durationMs = is_int($group['current_media_duration'] ?? null) ? $group['current_media_duration'] : 0;
        if (!is_int($playbackPosition) || $playbackPosition >= self::EPOCH_MS_CEIL) {
            $this->playbackPosition = 0;
        } elseif ($durationMs > 0 && $playbackPosition >= $durationMs + self::GROUP_POSITION_SLACK_MS) {
            $this->playbackPosition = $durationMs;
        } else {
            $this->playbackPosition = max(0, $playbackPosition);
        }
        $playbackState = $group['playback_state'] ?? 'stopped';
        $this->playbackState = is_string($playbackState) ? Sanitize::untrustedForDisplay($playbackState) : 'stopped';

        // Update members.
        //
        // Early-exit probe (finding phlix-console-playback-027, step
        // S-playback-021): the server re-broadcasts GROUP_STATE on every
        // position report (see POSITION_REPORT_INTERVAL_SECONDS), so the
        // honest steady state is the SAME id list arriving frame after
        // frame. The rebuild below can only change membership, and
        // membership is the id list — so when the incoming list equals
        // the retained one entry-for-entry, every fromArray() would
        // reproduce a DTO the roster already holds, the departure diff
        // is provably empty, and the mirrored group object would be
        // reallocated with identical fields. The probe reads the id leg
        // exactly as {@see SyncPlayUser::fromArray()} computes it
        // ({@see self::rosterEntryId()}) under the same
        // MAX_ROSTER_MEMBERS cap, so equality here is equality of what
        // the rebuild would produce: the roster objects and the group
        // are kept, not refreshed. Name-only wire drift is the accepted
        // cost — renames ride INFO in place (roster-authority law,
        // step S-playback-014) and the next membership change adopts
        // every leg the frame carries.
        $membersData = $group['members'] ?? [];
        $rosterUnchanged = false;
        if (is_array($membersData)) {
            $previousIds = array_map(static fn (SyncPlayUser $u): string => $u->sessionId, $this->members);
            $incomingIds = array_values(array_map(
                static fn (mixed $m): string => self::rosterEntryId($m),
                array_slice($membersData, 0, self::MAX_ROSTER_MEMBERS),
            ));
            if ($incomingIds === $previousIds) {
                $rosterUnchanged = true;
            } else {
                $this->members = [];
                foreach ($membersData as $m) {
                    // Roster cap (finding phlix-console-playback-018, step
                    // S-playback-014): the members list is hostile-wire bytes,
                    // and an oversized frame used to be adopted entry-for-entry.
                    // The only honest producer caps its own roster at
                    // GroupState::MAX_MEMBERS (phlix-server :50), so every entry
                    // past {@see self::MAX_ROSTER_MEMBERS} is contract breach and
                    // is dropped — the roster this client renders can never
                    // outrun the server's own ceiling.
                    if (count($this->members) >= self::MAX_ROSTER_MEMBERS) {
                        break;
                    }
                    $this->members[] = SyncPlayUser::fromArray(is_array($m) ? $m : []);
                }
                // Roster diff: any previously-known member absent from the new
                // roster has left (the wire has no explicit member-left frame).
                // On the equal-list arm above this diff is provably empty — no
                // id left the roster — which is half of why that arm exists.
                $currentIds = array_map(static fn (SyncPlayUser $u): string => $u->sessionId, $this->members);
                foreach (array_diff($previousIds, $currentIds) as $leftId) {
                    unset($this->typingMembers[$leftId]);
                    ($this->onMemberLeft ?? fn () => null)($leftId);
                }
            }
        }

        // Typing/roster intersection law (finding phlix-console-playback-019,
        // step S-playback-014): a typing indicator is only honest while its
        // id lives on the CURRENT roster. The departure-diff above prunes
        // known leavers, but CHAT_TYPING accepts any string member_id, so a
        // replayed/hostile stream seeded entries no roster ever carried;
        // every group_state now re-intersects the live set against the
        // current roster, whatever path grew the entries — INCLUDING the
        // S-playback-021 early-exit arm: the wash prunes ids, and ghost
        // entries can arrive between two identical rosters, so this leg
        // never short-circuits.
        $rosterIdSet = array_flip(array_map(static fn (SyncPlayUser $u): string => $u->sessionId, $this->members));
        // TTL sweep beside the roster wash (finding phlix-console-once-040,
        // step S-cononce-030): the intersection prunes ids off the roster,
        // the sweep prunes silent typists still ON it — the two together
        // bound the live set between repaints.
        $this->sweepTyping();
        $this->typingMembers = array_intersect_key($this->typingMembers, $rosterIdSet);

        // Update host status
        $hostId = $group['host_id'] ?? null;
        $this->isHost = ($hostId === $this->memberId);
        // Host cache leg for the §3 same-host replay law: a string host_id
        // re-keys the cached identity (sanitized, the same display form the
        // HOST_ELECT compare runs on); an absent/non-string leg is not a
        // signal and leaves the cache alone, like every other partial fold.
        if (is_string($hostId)) {
            $this->currentHostId = Sanitize::untrustedForDisplay($hostId);
        }

        // Update member count.
        //
        // The mirrored group object carries only fields this client owns
        // (id/name/isPublic from the join or create leg) plus this count,
        // and an honest producer's member_count is the roster length — so
        // on the equal-id-list arm the reallocated object would be
        // field-for-field the one already held, and the churn it costs
        // every re-broadcast is pure garbage. Non-membership legs that
        // drift on an unchanged roster (a hostile count, a wire rename)
        // are the accepted cost of the early exit, documented at the
        // probe; renames ride INFO in place.
        if (!$rosterUnchanged && $this->currentRoom !== null) {
            $memberCount = is_int($group['member_count'] ?? null) ? $group['member_count'] : count($this->members);
            $this->currentRoom = new SyncPlayGroup(
                $this->currentRoom->id,
                $this->currentRoom->name,
                $this->currentRoom->isPublic,
                $memberCount,
            );
        }

        ($this->onGroupState ?? fn () => null)();
    }

    /**
     * The id {@see SyncPlayUser::fromArray()} would mint for one wire
     * roster entry, computed without building the rest of the DTO.
     *
     * The S-playback-021 equality probe needs only this leg, and it must
     * be byte-identical to what the rebuild stores — the same key
     * precedence and the same display sanitization Coerce::str applies —
     * or the probe could declare a changed roster unchanged (stale
     * member) or churn on an equal one. A non-array entry parses like
     * the rebuild's belt: fromArray([]).
     *
     * @param mixed $entry
     */
    private static function rosterEntryId(mixed $entry): string
    {
        $data = is_array($entry) ? $entry : [];

        return Coerce::str($data['id'] ?? $data['session_id'] ?? '');
    }

    /**
     * Handle PLAYBACK_QUEUE broadcast - record the queue depth so the
     * player overlay can surface it [finding phlix-console-once-034].
     *
     * @param array<string, mixed> $message
     */
    private function handlePlaybackQueue(array $message): void
    {
        $queue = $message['queue'] ?? null;
        $this->queueCount = is_array($queue) ? count($queue) : 0;

        ($this->onRoomContext ?? fn () => null)();
    }

    /**
     * Handle CHAT_MESSAGE broadcast - keep the latest sender and text,
     * display-sanitized, for the overlay chat line. Both carriers stamp
     * member_name on the wire (SPEC §4.3; phlix-server
     * SyncPlayManager.php:1437-1439, phlix-hub
     * SyncPlayRelayWorker.php:2862-2866 canonicalFrame), so the on-wire
     * name is preferred; the roster display name is the fallback and the
     * sanitized member id the last resort (mirroring the handleInfo idiom
     * already in this file).
     *
     * @param array<string, mixed> $message
     */
    private function handleChatMessage(array $message): void
    {
        $text = Coerce::str($message['message'] ?? null, '');
        if ($text === '') {
            return;
        }

        // Forward correction [S-console-once-27 fix1]: the carrier claimed
        // the server stamps member_id only — falsified against SPEC §4.3 and
        // both live producers, which carry member_name (server roster record,
        // hub normalized leg, 'Unknown' fallback server-side). A chat
        // arriving before this joiner's first GROUP_STATE/INFO used to
        // surface the raw member id on the overlay while the wire already
        // supplied the name; prefer it.
        $wireName = Coerce::str($message['member_name'] ?? null, '');
        if ($wireName !== '') {
            $this->lastChatSender = $wireName;
        } else {
            $memberId = Coerce::nstr($message['member_id'] ?? null);
            $this->lastChatSender = $memberId === null ? '' : $this->displayNameFor($memberId);
        }
        $this->lastChatMessage = $text;
        $this->chatCount++;

        ($this->onRoomContext ?? fn () => null)();
    }

    /**
     * Handle CHAT_TYPING broadcast - maintain the live typing set. A
     * member vanishing from the roster prunes its indicator in
     * handleGroupState's diff, so a lost is_typing:false leg cannot strand.
     * New entries are bounded by {@see self::MAX_TYPING_MEMBERS}: the
     * roster intersection prunes stale legs at every group_state, but
     * between those frames a hostile (or replayed) stream of unique
     * member_ids used to grow the map without bound, and the overlay
     * implodes every name it holds into one painted line
     * [finding phlix-console-playback-019, step S-playback-014]. A known
     * id re-asserts in place; a brand-new id at the bound is dropped —
     * the indicator is decorative, and no honest producer can hold more
     * simultaneous typists than the roster cap allows anyway.
     *
     * @param array<string, mixed> $message
     */
    private function handleChatTyping(array $message): void
    {
        // Sweep first: an expired indicator must not be counted as a live
        // entry when the cap below is evaluated, and the onRoomContext
        // repaint this handler always fires carries the swept set.
        $this->sweepTyping();

        $memberId = Coerce::nstr($message['member_id'] ?? null);
        if ($memberId === null) {
            return;
        }

        if (($message['is_typing'] ?? false) === true) {
            if (isset($this->typingMembers[$memberId]) || count($this->typingMembers) < self::MAX_TYPING_MEMBERS) {
                // Every `true` RE-ARMS the TTL window (SPEC §4.3: the local
                // timer is "reset by each true") — a continuous typist
                // re-stamps on each frame instead of ageing out mid-sentence.
                $this->typingMembers[$memberId] = [
                    'name' => $this->displayNameFor($memberId),
                    'stamp_ms' => $this->timeSync->getSynchronizedTime(),
                ];
            }
        } else {
            unset($this->typingMembers[$memberId]);
        }

        ($this->onRoomContext ?? fn () => null)();
    }

    /**
     * Expire typing indicators older than {@see self::TYPING_TTL_MS}
     * (SPEC §4.3's local-expiry consumer duty, finding
     * phlix-console-once-040, step S-cononce-030). The age rides the same
     * synchronized-ms seam that armed the stamp, so a stamp written through
     * the estimator and a sweep through it can never disagree across a local
     * clock step. Returns whether anything was dropped.
     */
    private function sweepTyping(): bool
    {
        if ($this->typingMembers === []) {
            return false;
        }

        $nowMs = $this->timeSync->getSynchronizedTime();
        $expired = false;
        foreach ($this->typingMembers as $memberId => $entry) {
            if ($nowMs - $entry['stamp_ms'] >= self::TYPING_TTL_MS) {
                unset($this->typingMembers[$memberId]);
                $expired = true;
            }
        }

        return $expired;
    }

    /**
     * Handle GROUP_LIST reply - record how many groups the server listed.
     * The REST reply carries the browse data itself; this leg existed only
     * as dark vocabulary until the finding phlix-console-once-034 pass.
     *
     * @param array<string, mixed> $message
     */
    private function handleGroupList(array $message): void
    {
        $count = $message['count'] ?? null;
        $groups = $message['groups'] ?? null;
        $this->groupListCount = is_int($count)
            ? $count
            : (is_array($groups) ? count($groups) : 0);

        ($this->onRoomContext ?? fn () => null)();
    }

    /**
     * Resolve a member id to its roster display name; unknown ids fall back
     * to the id itself (already sanitized by the wire parser).
     */
    private function displayNameFor(string $memberId): string
    {
        foreach ($this->members as $member) {
            if ($member->sessionId === $memberId) {
                return $member->displayName;
            }
        }

        return $memberId;
    }

    /**
     * Drop the room-scoped overlay context (queue, chat, typing) on every
     * join and leave so the next room never paints the last one's state
     * [finding phlix-console-once-034]. The group-list count is
     * browse-scoped and survives.
     */
    private function clearRoomContext(): void
    {
        $this->queueCount = 0;
        $this->chatCount = 0;
        $this->lastChatSender = null;
        $this->lastChatMessage = null;
        $this->typingMembers = [];
    }

    /**
     * Handle TIME_PONG message — update time sync, gated by the round-trip
     * validation law (SPEC §10.1, findings phlix-console-once-041/043).
     *
     * A pong is only evidence about ONE outstanding ping. The validation
     * ladder, in the order the @phlix/syncplay reference client runs it:
     *
     *  1. no ping outstanding ⇒ refuse before touching the estimator (a
     *     straggler from a dropped/replaced round has no live subject);
     *  2. the echoed client_time MUST be an int equal to the outstanding
     *     stamp — mismatched OR absent drops the sample (step acceptance
     *     for this row; the console's real producers, phlix-server and
     *     phlix-hub, always echo). A refusal leaves the slot ALIVE: the
     *     genuine pong of that ping may still arrive;
     *  3. the ping must have been armed in the current connection
     *     generation — an integer-ms straggler whose echo collides with
     *     the live slot still cannot retick a dead clock;
     *  4. a matched pong FREES the slot even if it then fails the
     *     server_time leg — keeping the slot would wedge pacing until the
     *     loss escape ages it out.
     *
     * Wire-boundary law (S-playback-02, playback-014) is preserved: every
     * leg is read `?? null` BEFORE any type test, so a short pong can never
     * surface "Undefined array key" warnings onto the TUI surface, and a
     * frame missing a time leg is refused whole — never coerced to zero.
     *
     * @param array<string, mixed> $message
     */
    private function handleTimePong(array $message): void
    {
        $outstanding = $this->lastPingSendTime;
        if ($outstanding === null) {
            return;
        }

        $clientTime = $message['client_time'] ?? null;
        if (!is_int($clientTime) || $clientTime !== $outstanding) {
            return;
        }

        if ($this->pingEpoch !== $this->connectionEpoch) {
            return;
        }

        $this->lastPingSendTime = null;

        $serverTime = $message['server_time'] ?? null;
        if (!is_int($serverTime)) {
            return;
        }

        // Epoch-window plausibility band (finding phlix-console-playback-016,
        // step S-playback-013): the echo/RTT gates prove the ROUND was fast,
        // never that the server's stamp was an instant — a buggy or hostile
        // producer's 1e18 `server_time` rode straight into the estimator and
        // drove the aggregate offset past the int range, where the
        // strict-typed getSynchronizedTime(): int TypeErrors into every
        // stamping caller (the throw path above the pump). A pong claiming a
        // server clock more than TimeSync::MAX_OFFSET_MS (±10 years) away
        // from this client's wall clock has no honest producer and is
        // refused whole; the slot stays freed (reference ordering law — a
        // matched pong releases it before this leg).
        $localMs = $this->timeSync->nowMs();
        if (
            $serverTime < $localMs - TimeSync::MAX_OFFSET_MS
            || $serverTime > $localMs + TimeSync::MAX_OFFSET_MS
        ) {
            return;
        }

        $this->timeSync->processPong($clientTime, $serverTime);
    }

    /**
     * Handle TIME_SYNC message — the server-initiated sync advisory (§4.5).
     *
     * @param array<string, mixed> $message
     */
    private function handleTimeSync(array $message): void
    {
        // Wire-boundary law (S-playback-02, playback-014): `?? null` BEFORE
        // the type tests. This frame carries NO client_time leg at all (SPEC
        // §4.5 field audit) — finding phlix-console-once-042 convicted
        // exactly that expectation: the old handler read `client_time ?? 0`
        // and fed the resulting zero, plus the SECONDS-scale server_time,
        // into ms-scale arithmetic, shoving the offset by tens of millions
        // of seconds while the legs that actually carry the correction
        // (offset_ms, drift_rate, is_stable) went unconsumed.
        $serverTimeSec = $message['server_time'] ?? null;
        $offsetMs = $message['offset_ms'] ?? null;
        $driftRate = $message['drift_rate'] ?? null;
        $isStable = $message['is_stable'] ?? null;

        // §4.5 shape: offset_ms is integer ms, is_stable is a bool, and the
        // seconds leg must sit inside the LW-050 trust window.
        if (
            !is_int($serverTimeSec)
            || !is_int($offsetMs)
            || !is_bool($isStable)
            || $serverTimeSec < self::ADVISORY_SERVER_TIME_MIN_SEC
            || $serverTimeSec >= self::ADVISORY_SERVER_TIME_MAX_SEC
        ) {
            return;
        }

        // A drift leg must at least be NUMERIC when present — and only that:
        // §4.5's drift_rate describes the SERVER's clock, while the ported
        // estimator (§5) keeps this client's drift as its own window slope.
        // An advisory never overwrites that measurement; a foreign-shaped
        // leg marks the whole frame untrustworthy.
        if ($driftRate !== null && !is_numeric($driftRate)) {
            return;
        }

        // Advisory honesty (SPEC §4.5, S-syncplay-09): the shipped server's
        // estimator feed is dead — offset_ms 0, latency_ms 0, drift_rate 1.0,
        // is_stable false — and those bytes are not sync knowledge. This
        // client only moves its clock on an advisory the server ATTESTES
        // stable; unattested frames are ignored and ping/pong stays the sole
        // measurement path. That is the consumer-side leg of "MUST NOT read
        // those four bytes as server sync knowledge".
        if (!$isStable) {
            return;
        }

        // The boundary conversion the finding names (§4's named exception
        // delivers seconds; every TimeSync contract is ms): multiply once,
        // explicitly, HERE — never inside the estimator, never implicitly.
        $serverTimeMs = $serverTimeSec * 1000;

        // Land the advisory on the ported §5 arithmetic (S-console-once-33),
        // NOT the retired jam-half mutation, in the same synthesized-quad
        // shape processPong() builds: t2 = t3 = the attested instant (§5's
        // single-handler same-instant reply law), t1 = the client instant the
        // offset implies at that attestation (add the offset to local to get
        // server time), t4 = arrival on this client's clock (the service's
        // own ms idiom, cf. the ping stamp at lastPingSendTime). The
        // estimator then owns validity: its rtt ∈ [0, MAX_ACCEPTABLE_RTT]
        // admission denies stale or bogus advisories outright — the seconds
        // truncation rides inside that round trip as at most 999 ms of
        // quantization slack — and accepted advisories enter the weighted
        // mean weighted down like every other sample. latency_ms is
        // deliberately NOT consumed: its round-trip component is already
        // part of the measured arrival gap.
        $this->timeSync->addSample(
            $serverTimeMs - $offsetMs,
            $serverTimeMs,
            $serverTimeMs,
            // t4 rides the estimator's own now-seam, never a raw microtime:
            // the wall leg is the one clock the seam owns, so a scripted
            // clock pins all four timestamps exactly (finding
            // phlix-console-playback-079).
            $this->timeSync->nowMs(),
        );
    }

    /**
     * Handle a playback command from the host.
     *
     * Self-echo suppression (SPEC §9.1 MUST, finding phlix-console-once-045):
     * the direct :8097 server answers a host command by sending the frame
     * back to the SENDER socket (phlix-server SyncPlayManager.php:1164)
     * before broadcasting it to the rest of the group (:1167), so a frame
     * stamped with this connection's own id is an echo of a command the
     * local player already executed — applying it again re-seeks the host
     * into the visible rubber-band. The @phlix/syncplay library drops these
     * same echoes in handlePlayback/handleSeek; this is the console's leg.
     *
     * The comparison is only meaningful against the server-assigned identity
     * adopted from `your_id` (SPEC §9.2, S-console-once-29), and only
     * trustworthy because the server overwrites any self-asserted sender id
     * with the authenticated connection's id on rebroadcast (SPEC §9 item
     * 3, S289) — the same documented dependency the library carries. Sup-
     * pression is an exact match on a present id: a frame with no member_id
     * cannot equal anything and is applied (fail-open obeys, never a default
     * drop). playback_sync is a per-member STATE report exempt from §9.1
     * and never reaches this method (the dispatcher routes only play/
     * pause/seek).
     *
     * @param array<string, mixed> $message
     */
    private function handlePlaybackCommand(array $message): void
    {
        // [S-console-once-39] The old `default => 'play'` silently misrouted
        // ANY frame that ever reached this handler without one of the three
        // command types: the dispatcher guards the trio today, but a widened
        // arm or a new call site would have turned junk into a play command.
        // Unknown actions now drop, never silently — the S-playback-02
        // doctrine, with the same is_string belt as the dispatcher's default
        // arm (the envelope gate owns frame shape; this method still never
        // casts blind mixed into a log line).
        $rawType = $message['type'] ?? null;
        $type = match ($rawType) {
            SyncPlayDialect::TYPE_PLAYBACK_PLAY => 'play',
            SyncPlayDialect::TYPE_PLAYBACK_PAUSE => 'pause',
            SyncPlayDialect::TYPE_PLAYBACK_SEEK => 'seek',
            default => null,
        };

        if ($type === null) {
            if (is_string($rawType)) {
                // The action type is an untrusted wire field: sanitized
                // and bounded to 96 chars before the sink (console-
                // playback-084).
                error_log(
                    'SyncPlay playback command carries no known action type: '
                    . substr(Sanitize::untrustedForDisplay($rawType), 0, 96)
                );
            }

            return;
        }

        // The DTO speaks the lowercase verb; the frame carries it in the
        // ENVELOPE type only. Without merging the mapped action in,
        // fromArray would see 'syncplay_playback_*', match neither branch
        // arm, and default EVERY inbound pause/seek to 'play' (latent since
        // the mapping landed; convicted by S-console-once-36's adoption
        // pins, finding phlix-console-once-044's command-path corollary).
        $command = SyncPlayPlaybackCommand::fromArray([
            ...$message,
            'type' => $type,
        ]);

        if ($command->memberId !== '' && $command->memberId === $this->memberId) {
            return;
        }

        ($this->onPlaybackCommand ?? fn () => null)($command);
    }

    /**
     * Handle an error frame.
     *
     * Per SPEC.md read-order doctrine, server `syncplay_error` frames carry
     * `error_code` (via the server-side Messages::error()) while legacy sendError() frames
     * carry `code` — so `error_code` wins, `code` is the fallback. An empty
     * string is passed when no text is present so the presentation layer can
     * localize the generic fallback.
     *
     * Terminal-injection law (fix campaign C22): the message text is
     * neutralized HERE — the boundary where raw WS-frame text enters this
     * client's trusted state — mirroring the HTTP-side treatment:
     * `ApiClient::decode()` sanitizes error-envelope text at extraction and
     * `Coerce::str()` sanitizes DTO text at construction. Downstream
     * presentation (`SyncPlayErrors::localize`'s unknown-code verbatim
     * fallback, PlayerScreen's error toast) therefore renders trusted text
     * by construction and applies only the app's OWN styling. The deprecated
     * `{type:'error', data:{message}}` envelope shares this choke point via
     * {@see legacyEnvelopeMessage()}.
     *
     * @param array<string, mixed> $message
     */
    private function handleError(array $message): void
    {
        $code = $message['error_code'] ?? $message['code'] ?? 'unknown';
        $errorMsg = $message['message'] ?? $this->legacyEnvelopeMessage($message) ?? '';

        $codeStr = is_string($code) ? $code : (is_int($code) ? (string) $code : 'unknown');
        $errorStr = is_string($errorMsg) ? Sanitize::untrustedForDisplay($errorMsg) : '';
        ($this->onError ?? fn () => null)($codeStr, $errorStr);
    }

    /**
     * Extract the message text from a deprecated `{type:'error', data:{...}}`
     * envelope, if present.
     * @param array<string, mixed> $message
     */
    private function legacyEnvelopeMessage(array $message): ?string
    {
        $data = $message['data'] ?? null;

        if (!is_array($data)) {
            return null;
        }

        $inner = $data['message'] ?? null;

        return is_string($inner) ? $inner : null;
    }

    /**
     * Handle INFO message - member join notifications.
     *
     * Roster-authority law (finding phlix-console-playback-018, step
     * S-playback-014): the GROUP_STATE members list is the SOLE member-
     * arrival source. INFO may only UPDATE an entry the roster already
     * carries (rename, host flag preserved); an id the roster does not know
     * is refused for state purposes — the old blind append let any stream
     * of INFO frames (a replay, or a producer breach) grow the member array
     * without bound. The join announcement still fires: the event is
     * display context, the roster is state, and only the state was the
     * unbounded leg.
     *
     * The join DTO is built through {@see SyncPlayUser::fromArray()} — the
     * same Coerce parse boundary the GROUP_STATE member lists use — by
     * mapping the SPEC §4 INFO fields onto its canonical wire keys. WS
     * `member_id`/`member_name` text is therefore terminal-inert by
     * construction exactly like HTTP-shaped text (fix campaign C22: the
     * direct-ctor bypass routed raw server strings into trusted DTO state).
     * @param array<string, mixed> $message
     */
    private function handleInfo(array $message): void
    {
        // Check for member joined info
        $memberId = $message['member_id'] ?? null;
        $memberName = $message['member_name'] ?? null;

        if ($memberId !== null && $memberName !== null) {
            $user = SyncPlayUser::fromArray(['id' => $memberId, 'name' => $memberName]);
            // Upsert by id, KNOWN ids only (roster-authority law, see the
            // method docblock): a re-sent INFO renames in place and must
            // neither duplicate the roster entry nor create one.
            foreach ($this->members as $i => $existing) {
                if ($existing->sessionId === $user->sessionId) {
                    $this->members[$i] = new SyncPlayUser($user->sessionId, $user->displayName, $existing->isHost);
                    break;
                }
            }
            ($this->onMemberJoined ?? fn () => null)($user);
        }
    }

    /**
     * Handle HOST_ELECT message - host transfer.
     *
     * The elected id is untrusted wire text: it is sanitized with the same
     * Sanitize::untrustedForDisplay pass once-29 applies to the adopted
     * your_id (75886e1), so the compare is symmetric on both sides and
     * subscribers only ever see display-safe text (finding
     * phlix-console-playback-050). The int cast and the `!== null` gate
     * (no identity, no event) are carried forward unchanged; SPEC §3's
     * same-host replay law adds the compare-and-skip against the cached
     * host identity (finding phlix-console-once-036, step S-cononce-030).
     *
     * @param array<string, mixed> $message
     */
    private function handleHostElect(array $message): void
    {
        $newHostId = $message['elected_id'] ?? null;
        if ($newHostId !== null) {
            $newHostIdStr = is_string($newHostId) ? $newHostId : (is_int($newHostId) ? (string) $newHostId : '');
            $electedId = Sanitize::untrustedForDisplay($newHostIdStr);
            // SPEC §3 same-host replay law (finding phlix-console-once-036,
            // step S-cononce-030): announce only on a CHANGE. A duplicate
            // election naming the host this client already caches is a whole
            // no-op — no callback, no re-evaluation — because no wire frame-id
            // exists to distinguish a replay from a fresh event, so the only
            // honest comparison is the frame's claim against cached state
            // (the reference client's handleHostElect, S-syncplay-41).
            if ($electedId === $this->currentHostId) {
                return;
            }

            $this->currentHostId = $electedId;
            $this->isHost = ($electedId === $this->memberId);
            ($this->onHostChanged ?? fn () => null)($electedId);
        }
    }

    /**
     * Consume an inbound syncplay_playback_sync frame (SPEC §4.2, finding
     * phlix-console-once-039). Two shapes share this type:
     *
     *  - the GROUP ECHO the server broadcasts to every member (including
     *    the sender) after ingesting a report, stamped with the HOST id and
     *    carrying no nudge — consumed even by the host and even when the
     *    frame carries this connection's own id: the §9.1 self-echo
     *    suppression law is COMMANDS-only (S294: in a one-member group the
     *    echo is the only re-anchor source);
     *  - the DIRECTED NUDGE the server unicasts to a member reported
     *    outside tolerance, carrying the recipient's own member_id plus a
     *    nudge object; the policy is "a rate-limited NUDGE — never a seek",
     *    so the frame lands as a play-rate, never a position command.
     *
     * Group legs fold into service state exactly like handleGroupState's
     * partial arms (absent/non-typed legs leave the stored value alone);
     * the position band law is the command path's: an is_int leg only.
     *
     * Offset-adjusted re-anchor (finding phlix-console-playback-002, step
     * S-playback-04): unlike group_state's as-of-less `playback_position`,
     * a playback_sync frame pairs its position with `server_time` — the
     * as-of instant the §5 adjusted-position formula interpolates from.
     * The echo is the group's LIVE anchor (S294: "the only re-anchor
     * source" for the host), and a raw fold re-anchors to where the group
     * WAS when the server sampled, so every consumption drags the anchor
     * back by one report cadence. When the stamp is trustworthy (§4
     * delivery bands, normalized at parse exactly like the command DTO)
     * AND the frame's own is_playing leg is true, the anchor advances by
     * the synchronized elapsed time; while paused the position is HELD
     * verbatim — the §5 consumer law the command path's pause arm
     * already obeys ("interpolate ONLY while playing"). An absent,
     * unparseable or out-of-band stamp folds verbatim like group_state:
     * absence is legal per §4.2 and interpolation from a bogus magnitude
     * is the mis-seek this law exists to kill.
     *
     * @param array<string, mixed> $message
     */
    private function handlePlaybackSync(array $message): void
    {
        $position = $message['position'] ?? null;
        $isPlaying = $message['is_playing'] ?? null;
        if (is_int($position)) {
            $stampMs = self::normalizeWireStamp($message['server_time'] ?? null);
            $this->playbackPosition = $stampMs > 0 && $isPlaying === true
                ? $this->getBoundedAdjustedPlaybackPosition($position, $stampMs)
                : $position;
        }

        if (is_bool($isPlaying)) {
            $this->playbackState = $isPlaying ? 'playing' : 'paused';
        }

        $nudge = self::normalizeNudge($message);
        if ($nudge === null) {
            // Group echo (or an nudge whose rate leg was absent/refused).
            // SPEC: there is NO reset frame — suggested_rate exactly 1.0
            // has no producer — and MUST-reset-on-absence is the open
            // decision R-SP-W2-04; this client holds the last applied rate
            // until room identity changes. Absence fires nothing.
            return;
        }

        $rate = $nudge['suggested_rate'];
        if ($rate === null) {
            return;
        }

        $this->playbackRate = $rate;
        ($this->onNudge ?? static function (): void {
        })($rate);
    }

    /**
     * Parse the nudge leg of a playback_sync frame (the SSOT both the
     * service and the tests read). A frame with no object-shaped nudge is
     * not a nudge at all — `null`. Field filters mirror the library
     * normalizer (client.ts nudgeRateOrUndefined lineage): non-finite or
     * wrong-typed legs read as ABSENT, never fabricated (a missing rate is
     * never silently zero, a missing count is never silently -1).
     *
     * Rate posture note: the library DROPS a rate outside [0.9, 1.1] as
     * fabricated (`nudgeRateOrUndefined`) and so does this client — the
     * old accept-and-clamp divergence was convicted by finding
     * phlix-console-once-038 (step S-cononce-030): a clamped out-of-band
     * rate launders a value no honest producer can mint (server rates are
     * 1 ± k * NUDGE_RATE_STEP) into a real correction. Both refusals share
     * the same rationale (values beyond 1 ± 0.1 have no honest producer);
     * the fold above keeps an absent rate holding the last applied value
     * (R-SP-W2-04 reset law), so a dropped rate changes nothing.
     *
     * @param array<string, mixed> $message
     *
     * @return array{suggested_rate: float|null, drift_ms: int|null, direction: string|null, tolerance_ms: int|null, cooldown_ms: int|null}|null
     */
    private static function normalizeNudge(array $message): ?array
    {
        $nudge = $message['nudge'] ?? null;
        if (!is_array($nudge)) {
            return null;
        }

        $rate = $nudge['suggested_rate'] ?? null;
        $suggestedRate = null;
        if (is_numeric($rate)) {
            $rateFloat = (float) $rate;
            // DROP-out-of-band, not clamped (SPEC §4.2's honest producer
            // band, finding phlix-console-once-038, step S-cononce-030):
            // the reference library's `nudgeRateOrUndefined` drops anything
            // outside [0.9, 1.1] as FABRICATED rather than folding it into
            // the band. A clamped 2.0 would pretend the server asked for
            // 1.1 — minting a correction no honest producer ever sent and
            // laundering the fabrication into a real rate change. This port
            // used to clamp (the old posture note below); the divergence is
            // closed. A finite in-band rate applies verbatim; anything else
            // — including a finite-but-outside value — reads as ABSENT.
            if (is_finite($rateFloat) && $rateFloat >= self::NUDGE_RATE_MIN && $rateFloat <= self::NUDGE_RATE_MAX) {
                $suggestedRate = $rateFloat;
            }
        }

        $direction = $nudge['direction'] ?? null;

        return [
            'suggested_rate' => $suggestedRate,
            'drift_ms' => self::finiteIntOrNull($nudge['drift_ms'] ?? null),
            'direction' => is_string($direction) ? $direction : null,
            'tolerance_ms' => self::nonnegIntOrNull($nudge['tolerance_ms'] ?? null),
            'cooldown_ms' => self::nonnegIntOrNull($nudge['cooldown_ms'] ?? null),
        ];
    }

    /**
     * Normalize a raw wire stamp to milliseconds per the SPEC §4 delivery
     * bands: a stamp inside [EPOCH_MS_FLOOR, EPOCH_MS_CEIL) is an epoch-ms
     * as-of instant (the hub's playback_sync shape) and is trusted verbatim;
     * a stamp inside [1e9, 4e9) seconds is the :8097 UNIX-seconds shape
     * (§4's named unit exception) and is converted x1000. Anything else —
     * relative uptime, junk, a float leg the §4.2 int law rejects, a
     * 1e18-scale value no honest epoch-ms clock can reach (finding
     * phlix-console-playback-016, S-playback-013 ceiling) — yields
     * 0, meaning "no trustworthy as-of instant arrived", and the consumer
     * folds the paired position verbatim instead of interpolating garbage.
     *
     * Same band law the command DTO applies to playback_command server_time
     * (SyncPlayPlaybackCommand's private normalization); restated on the
     * service side because the playback_sync fold owns its own parse.
     */
    private static function normalizeWireStamp(mixed $raw): int
    {
        if (!is_int($raw)) {
            return 0;
        }

        if ($raw >= self::EPOCH_MS_FLOOR && $raw < self::EPOCH_MS_CEIL) {
            return $raw;
        }

        if ($raw >= self::ADVISORY_SERVER_TIME_MIN_SEC && $raw < self::ADVISORY_SERVER_TIME_MAX_SEC) {
            return $raw * 1000;
        }

        return 0;
    }

    /**
     * An int-or-numeric-string leg as int; junk/float-truncation stays in
     * the honest-absent lane (a signed drift count is meaningful — behind
     * is negative — so no clamping here).
     */
    private static function finiteIntOrNull(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }

        return is_numeric($value) && (string) (int) $value === (string) $value
            ? (int) $value
            : null;
    }

    /** A duration/count leg: finite int and >= 0, else honest absent. */
    private static function nonnegIntOrNull(mixed $value): ?int
    {
        $int = self::finiteIntOrNull($value);

        return $int !== null && $int >= 0 ? $int : null;
    }

    /**
     * Arm the periodic position reporter (finding phlix-console-once-039).
     * Same single-arm lifecycle as {@see self::startTimeSyncPing()}: the
     * timer rides reconnects and self-guards; a ladder never stacks copies.
     */
    private function startPeriodicPositionReport(): void
    {
        if ($this->loop === null || $this->positionTimer !== null) {
            return;
        }

        $this->positionTimer = $this->loop->addPeriodicTimer(self::POSITION_REPORT_INTERVAL_SECONDS, function (): void {
            if (!$this->connected || $this->session === null) {
                return;
            }

            // First-round bootstrap [S-playback-05, finding phlix-console-playback-057]:
            // the 30.0s heartbeat alone cannot produce the first offset sample
            // for up to half a minute after a connect, so the 'Synced' label
            // had no clock to stand on. The reference clients run their sync
            // loop at their own cadence BEHIND the timePingAllowed() pacing
            // guard (phlix-syncplay src/client.ts) — this service's other
            // cadence is the position tick, so until the estimator is stable
            // the bootstrap round rides it. sendTimePing() is self-paced: a
            // live round silences every further attempt, and once stable the
            // bootstrap goes quiet and the heartbeat keeps sole ownership.
            if (!$this->timeSync->isStable()) {
                $this->sendTimePing();
            }

            // Playing-only (the step's emission law, same skip as the ui
            // store): a paused report is fan-out with no consumer. The
            // player surface answers when live; with no surface the group
            // legs are the honest proxy.
            if ($this->localPositionProvider !== null) {
                $local = ($this->localPositionProvider)();
                if (!is_array($local) || !isset($local[0], $local[1]) || !is_int($local[0]) || !is_bool($local[1])) {
                    return;
                }

                $positionMs = $local[0];
                $isPlaying = $local[1];
            } else {
                $positionMs = $this->playbackPosition;
                $isPlaying = $this->playbackState === 'playing';
            }

            if (!$isPlaying) {
                return;
            }

            $this->reportPosition($positionMs, $isPlaying);
        });
    }

    /** Disarm the periodic position reporter (teardown symmetric leg). */
    private function cancelPositionTimer(): void
    {
        if ($this->loop !== null && $this->positionTimer !== null) {
            $this->loop->cancelTimer($this->positionTimer);
        }

        $this->positionTimer = null;
    }

    /**
     * Start the periodic time sync ping.
     *
     * Single-arm: the timer survives reconnects (it self-guards on
     * `connected`), so a reconnect ladder must never stack copies of it.
     *
     * Pacing law (SPEC §10.1, finding phlix-console-once-043): a tick while
     * a ping is OUTSTANDING is ignored — the next slot is taken only after
     * the round resolves, the pong refuses, or the {@see timePingAllowed()}
     * loss escape ages the stale stamp out.
     */
    private function startTimeSyncPing(): void
    {
        if ($this->loop === null || $this->pingTimer !== null) {
            return;
        }

        $this->pingTimer = $this->loop->addPeriodicTimer(self::TIME_SYNC_INTERVAL_SECONDS, function (): void {
            $this->sendTimePing();
        });
    }

    /**
     * Run one time_ping round if the pacing law allows it [S-playback-05].
     *
     * The heartbeat timer and the position-cadence bootstrap share this
     * single body, so the echo slot and the connection generation are
     * stamped from ONE code path. The wire stamp is the pair the estimator
     * just anchored: {@see TimeSync::stampPing()} records the monotonic
     * leg with it so the pong measures round-trip on the monotonic clock
     * (finding phlix-console-playback-013), while the payload keeps the
     * epoch-milliseconds form SPEC §4.5 requires.
     */
    private function sendTimePing(): void
    {
        if (!$this->connected || $this->session === null) {
            return;
        }

        $nowMs = (int) (microtime(true) * 1000);
        if (!self::timePingAllowed($this->lastPingSendTime, $nowMs)) {
            return;
        }

        $this->lastPingSendTime = $this->timeSync->stampPing();
        $this->pingEpoch = $this->connectionEpoch;

        $pingMessage = Framing::frame(SyncPlayDialect::TYPE_TIME_PING, [
            'client_time' => $this->lastPingSendTime,
        ]);

        $this->wsConnection?->send($pingMessage);
    }

    /**
     * May a new ping be armed now? (verbatim port of the reference client's
     * `timePingAllowed`, phlix-syncplay src/client.ts.)
     *
     * An outstanding stamp inside the plausible round-trip window
     * [0, MAX_ACCEPTABLE_RTT] means the round is still in flight — refuse.
     * An older stamp is treated as LOST (the pong died with the route, the
     * server dropped it), so pacing must not wedge forever; a NEGATIVE age
     * (a backward system-clock step) lets the newest send take the slot,
     * exactly like the reference's `!(age >= 0 && age <= cap)`, which keeps
     * a clock jump from silencing every future tick.
     */
    private static function timePingAllowed(?int $outstanding, int $nowMs): bool
    {
        if ($outstanding === null) {
            return true;
        }

        $age = $nowMs - $outstanding;

        return !($age >= 0 && $age <= TimeSync::MAX_ACCEPTABLE_RTT);
    }

    /**
     * Disconnect hygiene for every socket teardown (SPEC §10.1, finding
     * phlix-console-once-043; the reference client's onDisconnect sequence).
     *
     * Bumps the connection generation so stragglers of the dead epoch can
     * never be validated against a live slot, drops the outstanding ping,
     * resets the estimator (samples and drift go with the connection they
     * measured), and invalidates the room/roster view — a room the socket
     * was lost on is not a room this client can prove until a fresh
     * GROUP_STATE repopulates it. The session survives: the reconnect
     * ladder is the caller's business and re-joins with it.
     */
    private function dropConnectionGeneration(): void
    {
        $this->connectionEpoch++;
        $this->lastPingSendTime = null;
        $this->timeSync->reset();

        $this->currentRoom = null;
        $this->members = [];
        $this->isHost = false;
        // The host cache is part of the room view: with the roster gone
        // there is no cached identity to replay against, and the next
        // election (or fresh group_state) re-establishes it.
        $this->currentHostId = null;
    }

    /**
     * Generate the PRE-JOIN PLACEHOLDER member id for this client.
     *
     * This id is only the claim the constructor stamps onto the very first
     * GROUP_JOIN (the server ignores it for identity and re-derives from the
     * authenticated connection — SPEC §9 item 1). The authoritative identity
     * is the `your_id` the server echoes on the create/join group_state ack,
     * adopted by {@see self::handleGroupState()} (SPEC §9.2, finding
     * phlix-console-once-036); every host comparison and echo decision
     * downstream runs against THAT value once the first ack lands.
     */
    private function generateMemberId(): string
    {
        return sprintf(
            'console-%s-%s',
            substr(sha1((string) gethostname()), 0, 8),
            substr(bin2hex(random_bytes(4)), 0, 8),
        );
    }
}
