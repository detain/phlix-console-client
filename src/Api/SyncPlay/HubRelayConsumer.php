<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Api\SyncPlay;

use JsonException;
use SugarCraft\Async\Backoff;
use SugarCraft\Core\Util\Sanitize;
use Throwable;
use Workerman\Connection\AsyncTcpConnection;
use Workerman\Timer;

/**
 * Hub-relay `pending_command` consumer (S298, console half).
 *
 * The ONLY Phlix surface that can receive "Alexa, play X" is the hub's SyncPlay
 * relay WebSocket (`ws://<hub>:8804/syncplay/{server_id}`). This class is the
 * console's consumer for that surface:
 *
 * - **URL** — `ws(s)://<hub-host>:<port>/syncplay/<server_id>`, `<port>`
 *   resolving knob → base port → 8804 default, scheme case-insensitively,
 *   hostless base failing loud (S-playback-10; the path the
 *   relay's `onWebSocketConnect()` parses the server id from). No room/group
 *   API: the hub delivers `pending_command` to an authenticated (user, server)
 *   socket regardless of room membership.
 * - **Token carrier** — the `Authorization: Bearer <token>` upgrade header.
 *   The relay accepts `Authorization: Bearer` OR the `bearer, <token>`
 *   subprotocol (S237); a PHP Workerman client CAN set request headers, so the
 *   header is the natural carrier here (the Roku half chose the same side of
 *   the S237 fork; only browsers are forced onto the subprotocol). Query-string
 *   tokens are refused by design — this class never puts one there.
 * - **Vocabulary** — the relay's own JSON frames (`group_join`, `playback_*`,
 *   `room_state`, `pending_command`, …). ONLY `pending_command` /
 *   `play_media` is consumed here (S93's frame); everything else is ignored,
 *   fast-skipped by a substring pre-filter before the full decode.
 *   The frame is parsed at this boundary (parse-don't-validate): a typed
 *   command comes out, garbage yields `null` and is dropped. A well-formed
 *   command whose `issued_at` is older than
 *   {@see self::STALE_COMMAND_HORIZON_SECONDS} is dropped at ingestion as a
 *   stale replay, not dispatched, and one dated further ahead than
 *   {@see self::FUTURE_ISSUED_AT_GRACE_SECONDS} is refused as an anomalous
 *   future stamp (clock skew inside the grace still dispatches).
 * - **Lifecycle** — open-whenever: `open()` connects immediately and keeps the
 *   socket up with a capped, self-terminating reconnect ladder until `close()`.
 *   The token is re-read on EVERY (re)connect attempt because relay tokens
 *   expire (1h default); a provider that returns `null` (or throws) is a
 *   reconnectable failure — the ladder retries on the same capped backoff and
 *   emits `exhausted` once the budget is spent.
 *
 * The class owns no event loop (mirrors {@see SyncPlayService}): the caller
 * must run one. The `bin/phlix watch` command wires the loop, the token
 * provider and the load-a-new-title dispatch.
 */
final class HubRelayConsumer
{
    /**
     * The hub relay's SyncPlay WebSocket port
     * (hub `SyncPlayRelayWorker::DEFAULT_PORT`).
     */
    public const DEFAULT_PORT = 8804;

    /**
     * Maximum reconnect attempts before giving up (mirrors the ui consumer).
     */
    public const MAX_RECONNECT_ATTEMPTS = 5;

    /**
     * Base delay in seconds for the exponential backoff ladder — rung 1
     * of the vendor {@see Backoff} schedule (finding console-playback-047,
     * step S-playback-039: the doubling law is the vendor's, not a local
     * `base * 2 ** n` re-formulation).
     */
    public const RECONNECT_BASE_DELAY_SECONDS = 1.0;

    /**
     * Freshness horizon for delivered frames (phlix-console-playback-059).
     *
     * The hub's `PendingCommandDispatcher` stamps `issued_at = time()` and
     * pushes immediately (no server-side queue), so a frame arriving more
     * than this many seconds after it was issued is a replay or an anomalous
     * delay — not current user intent — and {@see handleFrame()} drops it at
     * ingestion instead of loading old media. The horizon rejects only the
     * stale side: a slightly future `issued_at` (hub/client clock skew) is
     * dispatched normally.
     */
    public const STALE_COMMAND_HORIZON_SECONDS = 60;

    /**
     * Future-stamp ceiling for delivered frames (finding
     * console-playback-058, step S-playback-043).
     *
     * The stale horizon above is one-sided: a far-future `issued_at` passed
     * it and churned the dedupe window for a full horizon. The hub's
     * dispatcher stamps `issued_at = time()`, so a frame dated more than
     * this many seconds ahead of the client clock is an anomalous or
     * forged replay, not current intent, and {@see handleFrame()} refuses it
     * at ingestion — BEFORE the dedupe guard, so the idempotence map never
     * sees the triple. The ceiling tolerates the skew side: a slightly
     * future `issued_at` (hub/client clock drift) is dispatched normally,
     * exactly as the stale horizon's docblock has always promised.
     */
    public const FUTURE_ISSUED_AT_GRACE_SECONDS = 30;

    /**
     * Client-side dedupe window for delivered commands (phlix-console-once-049).
     *
     * The hub's fan-out can deliver one `pending_command` to the same socket
     * twice (a double push, or a re-delivery after a re-dial); two answers
     * to one voice command would load the title twice, so
     * {@see handleFrame()} answers a `(server_id, media_id, issued_at)`
     * triple at most once per this window and re-admits it afterwards. The
     * window is deliberately far shorter than
     * {@see STALE_COMMAND_HORIZON_SECONDS}: it governs the duplicate burst,
     * not a replay of intent — the hub's dispatcher stamps `issued_at =
     * time()` per request, so a genuinely repeated request is a NEW triple
     * and always answers. The map is per-instance (one consumer, one
     * socket), which is exactly the double-answer surface this guards.
     */
    public const DUPLICATE_COMMAND_WINDOW_SECONDS = 10;

    private ?AsyncTcpConnection $socket = null;
    private int $reconnectAttempts = 0;

    /**
     * The backoff rung currently armed, as the closure that disarms it — the
     * scheduler seam's own cancel token (finding console-playback-030, step
     * S-playback-024), replacing the raw Workerman timer id that could only
     * be cancelled through the process-wide `Timer` facade.
     *
     * @var \Closure(): void|null
     */
    private ?\Closure $disarmRung = null;

    private bool $opened = false;
    private bool $closing = false;

    /**
     * Whether the WebSocket HANDSHAKE is open (set on the 101, cleared on
     * close) — distinct from the TCP socket state.
     */
    private bool $wsOpen = false;

    /** @var \Closure(): ?string */
    private \Closure $tokenProvider;

    /**
     * Command triples answered inside the current dedupe window: NUL-joined
     * `serverId.mediaId.issuedAt => unix second of the answer`. The parser
     * sanitizes both id fields through `Sanitize::untrustedForDisplay()`,
     * which strips every NUL (C0 0x00-0x08), so the separator can never
     * occur inside an id and the join is unambiguous. Pruned by
     * {@see wasAnsweredWithinDedupeWindow()} on every check.
     *
     * @var array<string,int>
     */
    private array $answeredCommands = [];

    /** @var \Closure(PendingPlayMediaCommand): void */
    private \Closure $onPendingCommand;

    /** @var \Closure(string): void|null */
    private ?\Closure $onStatusChange;

    /**
     * Connection-construction seam (mirrors SyncPlayService S414): production
     * default builds the socket through {@see WebSocketDialer} — Workerman
     * v5.2.2 has no `Protocols\Wss`, so a raw `new AsyncTcpConnection()` of
     * the `wss://` relay URL would throw at construction; tests inject a
     * stand-in.
     *
     * @var \Closure(string): AsyncTcpConnection
     */
    private \Closure $connectionFactory;

    /**
     * Time source in unix seconds, shared by the two ingestion horizons —
     * the stale-command horizon and the dedupe window. Production reads the
     * wall clock; tests inject a scripted clock so a fixture's distance from
     * "now" is a stated number rather than a race against the runner
     * (finding console-api-045).
     *
     * @var \Closure(): int
     */
    private readonly \Closure $clock;

    /**
     * Scheduler seam for the reconnect ladder (finding console-playback-030,
     * step S-playback-024): production arms one-shots through Workerman's
     * static `Timer` facade, which is process-wide — so before this seam
     * existed the documented ladder law (rung timings, exhaustion, the
     * S-playback-004 throw path) could only be reached by re-writing the
     * facade's private event property from a test. The seam takes the rung's
     * delay in seconds and the rung itself, and returns the closure that
     * cancels it; tests inject a scripted scheduler and drive the ladder by
     * firing rungs on demand, exactly as {@see SyncPlayService}'s React loop
     * seam lets the C6 pins drive its own. The exact shapes are
     * `fn (float $delaySeconds, Closure $rung): (Closure(): void)` — the rung
     * takes no argument (the facade forwards none today) and the cancel
     * closure is likewise nullary.
     *
     * @var \Closure(float, \Closure): \Closure
     */
    private readonly \Closure $scheduler;

    /**
     * The ONE backoff law behind the reconnect ladder (finding
     * console-playback-047, step S-playback-039): the vendor sugar-async
     * {@see Backoff} ceiling schedule `base * 2^(n-1)` after the n-th
     * failure, no jitter — replacing the hand-rolled `base * 2 ** n`
     * re-formulation this class and {@see SyncPlayService} each kept.
     * The rung COUNT stays this class's budget ({@see MAX_RECONNECT_ATTEMPTS});
     * only the delay law moved upstream.
     */
    private readonly Backoff $reconnectBackoff;

    /**
     * @param string  $hubBaseUrl     Hub base origin, e.g. `https://hub.example.com`.
     *                                Its port is honored as the relay port
     *                                when present (S-playback-10); absent,
     *                                the relay default 8804 applies unless
     *                                `$relayPort` overrides both.
     * @param string  $serverId       Server the socket is bound to (the
     *                                `/syncplay/{server_id}` path AND the token's
     *                                server scope). The media ids in delivered
     *                                commands belong to this server.
     * @param \Closure(): ?string $tokenProvider
     *                                Returns the hub relay token to present on this
     *                                (re)connect attempt. Re-read on EVERY attempt
     *                                because relay tokens are short-lived (1h
     *                                default); returning `null` (or throwing)
     *                                schedules a capped retry instead of stalling.
     * @param \Closure(PendingPlayMediaCommand): void $onPendingCommand
     *                                Called once per delivered `pending_command` /
     *                                `play_media` frame — the dispatch point the
     *                                watch command wires its load-a-new-title path
     *                                to.
     * @param \Closure(string): void|null $onStatusChange
     *                                Optional lifecycle visibility: `connecting`,
     *                                `reconnecting`, `open`, `closed`, `exhausted`.
     * @param \Closure(string): AsyncTcpConnection|null $connectionFactory
     *                                Optional seam replacing ONLY socket
     *                                construction (tests); production passes
     *                                nothing and gets {@see WebSocketDialer::dial()}.
     * @param int|null $relayPort     Optional relay-port knob
     *                                (S-playback-10): overrides both the
     *                                base URL's port and the 8804 default —
     *                                for deployments where the relay is
     *                                reachable on a port unrelated to the
     *                                origin it was configured from.
     * @param \Closure(): int|null $clock
     *                                Optional time source in unix seconds
     *                                (console-api-045): production omits it
     *                                and reads the wall clock; tests inject
     *                                a scripted clock so the stale-command
     *                                horizon and the dedupe window are
     *                                driven by stated numbers, never by
     *                                wall-clock drift during the run.
     * @param \Closure(float, \Closure): \Closure|null $scheduler
     *                                Optional ladder-scheduler seam
     *                                (console-playback-030): production
     *                                omits it and arms rungs through the
     *                                Workerman `Timer` facade; the closure
     *                                receives the rung delay in seconds and
     *                                the rung, and returns the callable that
     *                                cancels that rung. Tests inject a
     *                                scripted scheduler so the ladder law
     *                                is drivable without the process-wide
     *                                facade.
     */
    public function __construct(
        private readonly string $hubBaseUrl,
        private readonly string $serverId,
        \Closure $tokenProvider,
        \Closure $onPendingCommand,
        ?\Closure $onStatusChange = null,
        ?\Closure $connectionFactory = null,
        private readonly ?int $relayPort = null,
        ?\Closure $clock = null,
        ?\Closure $scheduler = null,
    ) {
        $this->tokenProvider = $tokenProvider;
        $this->onPendingCommand = $onPendingCommand;
        $this->onStatusChange = $onStatusChange;
        $this->connectionFactory = $connectionFactory
            ?? static fn (string $url): AsyncTcpConnection => WebSocketDialer::dial($url);
        $this->clock = $clock ?? static fn (): int => time();
        $this->scheduler = $scheduler ?? static function (float $delay, \Closure $rung): \Closure {
            $timerId = Timer::add($delay, $rung, [], false);

            return static function () use ($timerId): void {
                Timer::del($timerId);
            };
        };
        $this->reconnectBackoff = Backoff::new(self::RECONNECT_BASE_DELAY_SECONDS * 1000.0);
    }

    // ---- lifecycle -------------------------------------------------------

    /**
     * Open the hub relay socket (open-whenever).
     *
     * NOT gated on a SyncPlay room join — the hub delivers `pending_command`
     * to an authenticated (user, server) socket regardless of room membership,
     * and the primary "Alexa, play X" case has no room at all. The socket stays
     * up with a capped reconnect ladder until {@see close()}; calling `open()`
     * again restarts the ladder from a fresh budget.
     */
    public function open(): void
    {
        $this->closing = false;
        $this->reconnectAttempts = 0;

        // A restart must not race a pending backoff timer from the previous
        // ladder (two connect()s would otherwise run concurrently).
        $this->cancelArmedRung();

        // A second open() while a socket is still live must not create a
        // duplicate connection. Detach the old socket's onClose first so its
        // (async) close event cannot arm the ladder against the new socket.
        if ($this->socket !== null) {
            // Null every handler (not just onClose): a late frame or error
            // from the superseded socket must not reach the consumer.
            $this->socket->onConnect = null;
            $this->socket->onWebSocketConnect = null;
            $this->socket->onMessage = null;
            $this->socket->onError = null;
            $this->socket->onClose = null;
            $this->socket->close();
            $this->socket = null;
            $this->wsOpen = false;
        }

        $this->opened = true;
        $this->connect();
    }

    /**
     * Close the socket and stop the reconnect ladder.
     */
    public function close(): void
    {
        $this->closing = true;
        $this->opened = false;
        $this->wsOpen = false;

        $this->cancelArmedRung();

        if ($this->socket !== null) {
            // Detach the callback first, mirroring open(): a replaced socket's
            // deferred onClose must not clobber the new connection's state.
            // Null every handler (not just onClose): a late frame or error
            // from the superseded socket must not reach the consumer.
            $this->socket->onConnect = null;
            $this->socket->onWebSocketConnect = null;
            $this->socket->onMessage = null;
            $this->socket->onError = null;
            $this->socket->onClose = null;
            $this->socket->close();
            $this->socket = null;
        }

        $this->reconnectAttempts = 0;
        $this->setStatus('closed');
    }

    /**
     * Whether the WebSocket handshake is currently open (the 101 has been
     * accepted and verified).
     */
    public function isOpen(): bool
    {
        return $this->wsOpen;
    }

    // ---- parsing ---------------------------------------------------------

    /**
     * Coerce one raw relay frame into a typed play-media command.
     *
     * The parse boundary: the hub's `PendingCommandDispatcher` emits
     * `{type:'pending_command', command:'play_media', server_id, media_id,
     * title, issued_at, source}` — this validates that shape; anything else
     * (unknown frame types, malformed bodies, a missing/non-int `issued_at`)
     * returns `null` and is dropped. Exported for tests and for consumers
     * that want to parse a frame without opening a socket.
     */
    public static function parsePendingCommandFrame(string $raw): ?PendingPlayMediaCommand
    {
        try {
            $frame = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        if (!is_array($frame)) {
            return null;
        }

        if (($frame['type'] ?? null) !== 'pending_command') {
            return null;
        }
        if (($frame['command'] ?? null) !== 'play_media') {
            return null;
        }

        $serverId = $frame['server_id'] ?? null;
        $mediaId = $frame['media_id'] ?? null;
        $title = $frame['title'] ?? null;
        if (!is_string($serverId) || $serverId === '') {
            return null;
        }
        if (!is_string($mediaId) || $mediaId === '') {
            return null;
        }
        if (!is_string($title) || $title === '') {
            return null;
        }

        // `issued_at` is always present on the hub's frame (the dispatcher
        // stamps `time()`); a missing or non-int value marks a malformed
        // frame, not a reason to fabricate a timestamp (parse-don't-validate).
        $issuedAt = $frame['issued_at'] ?? null;
        if (!is_int($issuedAt)) {
            return null;
        }

        $source = $frame['source'] ?? null;

        return new PendingPlayMediaCommand(
            // Sanitized at the parse boundary: the TUI renders `title` and the
            // `bin/phlix watch` command fwrites these fields to raw stdout, so
            // an injected ESC/OSC in a hub frame must be inert in both sinks.
            serverId: Sanitize::untrustedForDisplay($serverId),
            mediaId: Sanitize::untrustedForDisplay($mediaId),
            title: Sanitize::untrustedForDisplay($title),
            issuedAt: $issuedAt,
            source: is_string($source) && $source !== ''
                ? Sanitize::untrustedForDisplay($source)
                : 'unknown',
        );
    }

    /**
     * Build the relay URL: `ws(s)://<host>:<port>/syncplay/<server_id>`.
     *
     * The scheme follows `$hubBaseUrl` case-insensitively (`https:` →
     * `wss:` — a typed `HTTPS://` origin must never dial plaintext with the
     * bearer token riding it, S-playback-10). Port resolution is:
     * explicit `$relayPort` knob wins, then the base URL's own port (a hub
     * mapping its relay to a non-standard port on the origin stays
     * representable), then the relay default {@see DEFAULT_PORT}. A hostless
     * base fails loud — the old silent `localhost` fallback dialed a live
     * token at the wrong machine (parity with
     * {@see SyncPlayService::buildWebSocketUrl()}). The `wss:` form is
     * canonical wire notation — the connection seam ({@see WebSocketDialer})
     * is what turns it into Workerman v5.2.2's `ws` framing + `ssl`
     * transport. Exported for tests.
     */
    public static function buildRelayUrl(string $hubBaseUrl, string $serverId, ?int $relayPort = null): string
    {
        $scheme = str_starts_with(strtolower($hubBaseUrl), 'https://') ? 'wss://' : 'ws://';
        $host = parse_url($hubBaseUrl, PHP_URL_HOST);
        if (!is_string($host) || $host === '') {
            throw new \InvalidArgumentException(
                sprintf('Hub relay URL has no host: "%s"', $hubBaseUrl),
            );
        }
        $basePort = parse_url($hubBaseUrl, PHP_URL_PORT);
        $port = $relayPort ?? (is_int($basePort) ? $basePort : self::DEFAULT_PORT);

        return $scheme . $host . ':' . $port . '/syncplay/' . rawurlencode($serverId);
    }

    // ---- internals -------------------------------------------------------

    /**
     * Connect (or reconnect) the relay socket with the current token.
     *
     * Deliberately NOT the caller-initiated entry point — the reconnect timer
     * must not reset the backoff budget it is computed from (ui consumer
     * lesson, same pattern as the syncplay socket).
     */
    private function connect(): void
    {
        if (!$this->opened || $this->closing) {
            return;
        }

        try {
            $token = ($this->tokenProvider)();
        } catch (\Throwable $throwable) {
            // A throwing provider (e.g. a mint failure) is a null token.
            // The failure must not be silent (console-playback-078, step
            // S-playback-043): one line, class only — never the message,
            // which can carry token material — sanitized and length-bounded
            // so nothing reaching this sink can splice the terminal
            // (console-playback-084, the shape the reconnect arm keeps).
            error_log(
                'Hub relay token provider error: '
                . substr(Sanitize::untrustedForDisplay($throwable::class), 0, 96)
            );
            $token = null;
        }

        if ($token === null || $token === '') {
            // No token is a RECONNECTABLE failure: re-read (re-mint) on the
            // capped backoff ladder instead of stalling the watch forever.
            // The ladder emits `exhausted` once the budget is spent.
            $this->scheduleReconnect();
            return;
        }

        $url = self::buildRelayUrl($this->hubBaseUrl, $this->serverId, $this->relayPort);
        $this->setStatus($this->reconnectAttempts > 0 ? 'reconnecting' : 'connecting');

        /** @var AsyncTcpConnection $socket */
        $socket = ($this->connectionFactory)($url);

        // Mirror of the syncplay socket's 22faf00 pin: a throwing user callback
        // here would otherwise hit the vendor funnel — ConnectionInterface::error()
        // with no errorHandler set calls Worker::stopAll(250) (ConnectionInterface.php:
        // 174-186). On the interactive bridge that funnel is doubly hostile: the
        // child branch logs through safeEcho, whose feof(null) (Worker.php:2427)
        // eats the ORIGINAL, and the secondary TypeError reaches the pump watchdog
        // (c28395e) — the bridge drains and the relay lane dies for one bad handler.
        // Pinning a logging errorHandler at dial keeps the socket contract honest:
        // the connection stays alive, the handler bug is logged. (error() only reads
        // this property; no handshake path touches it, and destroy() nulls it on
        // teardown.)
        $socket->errorHandler = static function (Throwable $throwable): void {
            // The message can carry wire-derived text: sanitized and
            // length-bounded so nothing reaching this sink can splice the
            // terminal when error_log inherits stderr (console-playback-084,
            // the shape the reconnect arm above standardises).
            error_log(
                'Hub relay WS callback error: '
                . substr(Sanitize::untrustedForDisplay($throwable->getMessage()), 0, 96)
            );
        };

        // S237/S298: the relay token travels in the upgrade request's
        // `Authorization: Bearer` header — the carrier the hub accepts and the
        // one a PHP Workerman client can set (the browser-only subprotocol
        // carrier is unnecessary here). Query-string tokens are refused by
        // design.
        $socket->headers = ['Authorization' => 'Bearer ' . $token];

        // Every handler ignores a stale echo from a socket this consumer has
        // already replaced or torn down (identity guard, as SyncPlayService).
        $socket->onWebSocketConnect = function () use ($socket): void {
            if ($this->socket !== $socket) {
                return;
            }
            // Measured OPEN: Workerman's client Ws protocol fired this only
            // after the 101 response arrived AND its Sec-WebSocket-Accept
            // hash matched the key we sent.
            $this->wsOpen = true;
            $this->reconnectAttempts = 0;
            $this->setStatus('open');
        };

        $socket->onMessage = function (AsyncTcpConnection $connection, string $data) use ($socket): void {
            if ($this->socket !== $socket) {
                return;
            }
            $this->handleFrame($data);
        };

        // The vendor may hand a STRING close code here — the shape
        // SyncPlayService's own onError arm documents (console-playback-051,
        // step S-playback-043). Under strict_types an `int $code` parameter
        // would TypeError inside the pump for one late echo, so the widened
        // signature is the contract; nothing is read off the code today.
        $socket->onError = function (AsyncTcpConnection $connection, int|string $code, mixed $msg): void {
            // `onClose` follows `onError` for a failed socket; the ladder lives there.
        };

        $socket->onClose = function () use ($socket): void {
            if ($this->socket !== $socket) {
                return;
            }
            $this->socket = null;
            $this->wsOpen = false;
            $this->setStatus('closed');
            $this->scheduleReconnect();
        };

        $this->socket = $socket;
        $socket->connect();
    }

    /**
     * Schedule the next reconnect attempt on the vendor {@see Backoff}
     * ladder (finding console-playback-047: the doubling law is the
     * vendor's, not a local `base * 2 ** n`).
     *
     * Capped and self-terminating: after {@see MAX_RECONNECT_ATTEMPTS} the
     * ladder gives up and emits the terminal `exhausted` status — the caller
     * re-invokes {@see open()} to restart it with a fresh budget.
     */
    private function scheduleReconnect(): void
    {
        if (!$this->opened || $this->closing) {
            return;
        }

        // Never arm a ladder while a socket is still live: a stale onClose
        // from a replaced socket must not create a duplicate connection.
        if ($this->socket !== null) {
            return;
        }

        if ($this->reconnectAttempts >= self::MAX_RECONNECT_ATTEMPTS) {
            $this->setStatus('exhausted');
            return;
        }

        // Backoff attempts are 1-based: this rung follows failure number
        // reconnectAttempts + 1 of the current budget.
        $delay = $this->reconnectBackoff->secondsForAttempt($this->reconnectAttempts + 1);
        $this->reconnectAttempts++;
        $this->setStatus('reconnecting');

        $this->disarmRung = ($this->scheduler)($delay, function (): void {
            // The rung has fired — nothing is left to cancel. Clearing the
            // token before the dial keeps a later close()/open() from
            // cancelling (or pretending to cancel) a dead one-shot.
            $this->disarmRung = null;

            // A dial that throws SYNCHRONOUSLY must not escape into Workerman's
            // timer dispatch: the throw surfaces through the vendor error
            // funnel on the pump the whole TUI runs on, and one bad rung would
            // take the process with it. `connect()` has two such calls outside
            // its only try block — `buildRelayUrl()` (a hostless base) and the
            // injected connection seam (socket construction) — so this rung
            // really can throw rather than reject. Mirrors the syncplay
            // ladder ({@see SyncPlayService::attemptReconnect()}).
            //
            // This rung is TERMINAL, not retried: the socket never got built,
            // so climbing the ladder would burn the remaining budget on the
            // same deterministic failure. The caller restarts the whole ladder
            // by re-invoking {@see open()}, which is what the `exhausted`
            // status means to the UI.
            try {
                $this->connect();
            } catch (Throwable $throwable) {
                // One line, class only — never the message, which can carry
                // the relay URL and therefore the connection scope. Run through
                // the display sanitizer and length-bounded so nothing reaching
                // this sink can splice the terminal (console-playback-084).
                error_log(
                    'Hub relay reconnect error: '
                    . substr(Sanitize::untrustedForDisplay($throwable::class), 0, 96)
                );
                $this->setStatus('exhausted');
            }
        });
    }

    /**
     * Cancel the backoff rung armed through {@see self::$scheduler}, if any.
     *
     * The rung's own cancel token — not the process-wide `Timer` facade — is
     * what makes a restart or a close reachable from a test: an armed rung
     * that survives {@see close()} would otherwise dial long after the caller
     * asked for the socket to stop.
     */
    private function cancelArmedRung(): void
    {
        if ($this->disarmRung === null) {
            return;
        }

        $disarm = $this->disarmRung;
        $this->disarmRung = null;
        $disarm();
    }

    /**
     * Route one inbound relay frame to the dispatch point.
     *
     * Ingestion is four guards deep, cheapest first (phlix-console-playback-
     * 063 / -059, phlix-console-once-049), and a handler failure is loud
     * but survivable (phlix-console-playback-021). Frames that are not a valid
     * `pending_command` / `play_media` are dropped; a well-formed but stale
     * frame is dropped by the freshness horizon; and a fresh frame whose
     * `(server_id, media_id, issued_at)` triple was already answered inside
     * {@see DUPLICATE_COMMAND_WINDOW_SECONDS} is dropped as a duplicate
     * fan-out delivery (phlix-console-once-049). A throwing consumer no
     * longer fails dark — it is error_log'd and the socket stays open (the
     * hub keeps the connection either way).
     */
    private function handleFrame(string $raw): void
    {
        // Substring pre-filter (phlix-console-playback-063): the relay also
        // pumps group_join / room_state / playback_* frames through this
        // socket, and decoding each one only to discard it was one wasted
        // branch on the hot pump. The hub's json_encode never escapes any
        // character of the token, so every real `pending_command` frame
        // carries the literal — a frame lacking it can never survive the
        // full parse either. This only ACCELERATES rejection: a frame that
        // contains the token incidentally (e.g. a room_state title naming
        // it) still faces the complete validation below and is still
        // dropped by shape.
        if (!str_contains($raw, 'pending_command')) {
            return;
        }

        $command = self::parsePendingCommandFrame($raw);
        if ($command === null) {
            return;
        }

        // Freshness horizon (phlix-console-playback-059, see
        // {@see STALE_COMMAND_HORIZON_SECONDS}): a well-formed but stale
        // frame is a replay, not an instruction. Running BEFORE the dedupe
        // window keeps stale replays out of the idempotence map entirely.
        if (($this->clock)() - $command->issuedAt > self::STALE_COMMAND_HORIZON_SECONDS) {
            return;
        }

        // Future ceiling (console-playback-058, step S-playback-043, see
        // {@see FUTURE_ISSUED_AT_GRACE_SECONDS}): the horizon above is
        // one-sided, so a far-future stamp used to pass it and churn the
        // dedupe window for a full minute. Refusing it here — before the
        // dedupe guard — keeps the forged/anomalous triple out of the
        // idempotence map too. Skew inside the grace still dispatches.
        if ($command->issuedAt - ($this->clock)() > self::FUTURE_ISSUED_AT_GRACE_SECONDS) {
            return;
        }

        // Dedupe window (phlix-console-once-049): one voice command, one
        // load, even when the hub's fan-out delivers the frame twice.
        if ($this->wasAnsweredWithinDedupeWindow($command)) {
            return;
        }

        try {
            ($this->onPendingCommand)($command);
        } catch (Throwable $throwable) {
            // The socket must stay open, but the failure never goes silent
            // (phlix-console-playback-021): one line to error_log — the
            // sanctioned sink, which S-playback-01's boot redirect routes to
            // the app log dir so it cannot splice the TUI canvas.
            error_log(
                'Hub relay pending-command handler error: '
                . $throwable::class . ': ' . $throwable->getMessage()
            );
        }
    }

    private function setStatus(string $status): void
    {
        if ($this->onStatusChange !== null) {
            ($this->onStatusChange)($status);
        }
    }

    /**
     * Whether this command's idempotence triple was already answered inside
     * {@see DUPLICATE_COMMAND_WINDOW_SECONDS}.
     *
     * The first frame of a triple answers and stamps the window; an
     * identical triple arriving before the stamp ages out is a duplicate
     * fan-out delivery and is suppressed. The stamp marks ADMISSION, not
     * handler success: a handler failure is error_log'd loudly
     * (phlix-console-playback-021), so the suppressed echo hides nothing
     * that was not already surfaced.
     *
     * Expired entries are swept on every check. `pending_command` frames are
     * user-intent events — voice commands, far below any volume where one
     * pass over a ten-second window costs anything — and the sweep is what
     * bounds the map.
     */
    private function wasAnsweredWithinDedupeWindow(PendingPlayMediaCommand $command): bool
    {
        $now = ($this->clock)();

        foreach ($this->answeredCommands as $answeredKey => $answeredAt) {
            if ($now - $answeredAt >= self::DUPLICATE_COMMAND_WINDOW_SECONDS) {
                unset($this->answeredCommands[$answeredKey]);
            }
        }

        $key = $command->serverId . "\0" . $command->mediaId . "\0" . $command->issuedAt;

        if (isset($this->answeredCommands[$key])) {
            return true;
        }

        $this->answeredCommands[$key] = $now;

        return false;
    }
}
