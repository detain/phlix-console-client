<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Api\SyncPlay;

/**
 * Time synchronization for SyncPlay - NTP-style clock estimator per SPEC §5,
 * the verbatim PHP port of the shipped TypeScript reference
 * (`phlix-syncplay/src/time-sync.ts`) and of the server's
 * `src/Session/SyncPlay/TimeSync.php` twin's algorithm (finding
 * phlix-console-once-040 retired this file's median/3-sample/100 ms² copy,
 * its float half-latencies, and the jam-half `applyDriftCorrection`).
 *
 * Since SPEC §5's `S-syncplay-01` ruling the OFFSET SIGN follows classical
 * NTP theta (`t2 - t1 - oneWay`): add the offset to local time to get server
 * time. The pre-ruling `+` form led the true skew by a full rtt. The shipped
 * server still computes its local estimate with the biased `+` form until the
 * flip ruled in the same estate release lands in the phlix-server wave — a
 * SAFE divergence: the offset never crosses the wire (ping/pong carry raw
 * t1/t2 only). This console port agrees with the ruling.
 *
 * ## Algorithm
 *
 *   t1 = client send time      (client_time in the ping)
 *   t2 = server receive time   (server_time in the pong)
 *   t3 = server response time  (== t2 in practice: the server replies in the
 *                               same handler with no measurable processing gap)
 *   t4 = client receive time
 *
 *   rtt    = t4 - t1 - (t3 - t2)
 *   oneWay = trunc(rtt / 2)        // INTEGER-truncated, mirroring the twin
 *   offset = t2 - t1 - oneWay      // classical NTP theta (SPEC §5)
 *
 * Samples with `rtt < 0` (corrupt) or `rtt > MAX_ACCEPTABLE_RTT` are
 * rejected; the bound is strict at 0 so a same-process rtt of exactly 0 is
 * accepted. `getOffset()` is a weighted mean (`weight = 1 / max(1, rtt)`,
 * favouring low-RTT samples; mean = `sum(w * offset) / sum(w)` — the REAL
 * weight sum; the server twin's legacy `max(1, $weightSum)` divisor froze at
 * 1 for realistic RTTs and crushed the raw weighted sum toward zero, an
 * estate-ruled defect this port does not copy) over the most recent
 * `OFFSET_SAMPLE_COUNT` samples, rounded with the reference's `Math.round`
 * semantics (`floor(x + 0.5)`, halves toward positive infinity — PHP's
 * `round()` breaks ties away from zero and would misreport negative means).
 * Sync is "stable" once at least `OFFSET_SAMPLE_COUNT` samples exist AND the
 * population variance of the recent offsets is < 50 (unit ms² — STRICT; the
 * §5 vector with variance exactly 50 is NOT stable). Drift is a WINDOW
 * SLOPE: `driftRate = 1.0 + 0.1 * (offsetDelta / timeDelta) / 1000`,
 * recomputed from the recent window on every accepted sample with no carry
 * from the previous rate, then clamped into [DRIFT_RATE_MIN,
 * DRIFT_RATE_MAX] — client-side hardening only, the wire is unaffected (the
 * server's copy shares the no-carry slope but applies no clamp; recorded in
 * SPEC §7).
 *
 * ## Clock contract (units)
 *
 * Two clocks are wired in, both injectable:
 *
 * - `now` — **epoch milliseconds** wall clock (same scale as the wire
 *   stamps). Every quad timestamp (`t1`..`t4`), every `position` /
 *   `serverTime` argument, the computed offset/latency and the sample
 *   `timestamp` (stored as `now() / 1000`, the display-scale bridge the
 *   `getSampleAgeMs()` accessor converts back) ride this clock.
 * - `mono` — **monotonic milliseconds** from `hrtime(true)` (nanoseconds
 *   divided by 1e6, integer). Interval math runs on this clock so an NTP
 *   step, a suspend/resume jump or any other wall discontinuity cannot
 *   poison it (finding phlix-console-playback-013): the RTT of a ping/pong
 *   round is the monotonic elapsed between {@see self::stampPing()} and the
 *   matching pong, and the drift `timeDelta` is a monotonic difference.
 *   Wall-clock time remains the OFFSET reference (the server speaks wall
 *   time); only DURATIONS are monotonic.
 *
 * SSOT PIN (finding console-playback-046, step S-playback-038): the canonical
 * home of this estimator is now `Phlix\Shared\SyncPlay\TimeSync`
 * (detain/phlix-shared, `src/SyncPlay/TimeSync.php`) — the single source that
 * makes the twin-divisor bug class (the server's legacy `max(1, weightSum)`
 * crush, see computeOffset below) structurally impossible. It landed on
 * shared master with the frozen golden-vector corpus
 * (`phlix-shared/tests/SyncPlay/__fixtures__/SyncPlayGoldenVectors.php`),
 * vendored byte-identically at `tests/fixtures/SyncPlayGoldenVectors.php`
 * and sha256-pinned by `tests/Unit/Api/SyncPlay/SyncPlayGoldenVectorsTest.php`,
 * which runs it against THIS class — every number below is the corpus's
 * contract, pinned at this repo's post-S-playback-012/-013 tip
 * `ad09d8d324063a6e56b82b7267316ac54dedc0fa`.
 *
 * The r2 fix round on that step grew the corpus from 29 to 34 timesync cases
 * and rotated its sha256 (`5945d3c3…` → `8b494619…`, both copies in one
 * commit). The five new cases exist because the SSOT's analyzer cure had
 * moved `computeIsStable()`'s variance into the double domain — invisible to
 * every earlier case, since none combined a >2^53 magnitude with a `stable`
 * expectation — and this file's integer-domain arithmetic (`array_sum() /
 * count()`, an int whenever the total divides exactly, then int differences
 * and int squares) is the law the cure was measured back against. That is the
 * parity the rider's wrapper flip inherits: shared now answers what this class
 * answers, `phlix-shared/scripts/verify-syncplay-golden-vectors.php`
 * re-derives the corpus from this repo's pinned blobs, and a 1,000,000-window
 * sweep of exactly-divisible large-magnitude offsets reports 0 divergences.
 *
 * This file is the seat's stated "console interim: pin comments only" state:
 * delegation to the shared class lands in the rider commit that follows the
 * shared release tag — the estate has no path-repo or dev-master mechanism
 * for unreleased shared code (S-playback-14's SyncPlayDialect adoption waited
 * on v0.55.0 for exactly this reason), and this repo pins
 * `detain/phlix-shared: ^0.60.0`, whose installed dist carries no
 * `SyncPlay/` namespace, so a `use Phlix\Shared\SyncPlay\TimeSync` wrapper
 * today would fatal the battery on class-not-found. The pin rotation the
 * release needs: shared cuts v0.61.0 (additive surface rides the next minor;
 * the cut ritual is S-ctr-018 territory), a vendor-sync seat bumps this
 * repo's constraint + composer.lock to ^0.61.0, and only then do these two
 * classes flip to thin delegating wrappers — the golden-vector runner keeps
 * the console honest across that flip untouched, byte for byte.
 */
final class TimeSync
{
    /** Number of recent samples averaged for offset/latency/stability. */
    public const OFFSET_SAMPLE_COUNT = 5;

    /** Samples with a round-trip time above this (ms) are discarded as unreliable. */
    public const MAX_ACCEPTABLE_RTT = 1000;

    /** Offset-variance threshold (ms² — variance of ms; the server's constant is the unit-less 50) below which sync is stable. */
    public const STABILITY_VARIANCE_THRESHOLD = 50;

    /** Scale factor applied to the window-slope drift estimate (lower = a more conservative rate; no smoothing carry exists). */
    public const DRIFT_CORRECTION_FACTOR = 0.1;

    /**
     * Lower bound for the drift-rate multiplier. A `driftRate` below this
     * would mean the playback clock runs *slower* than wall-clock by more
     * than 1%, and any value < 1.0 risks `getAdjustedPosition` moving the
     * playhead BACKWARDS for a forward-elapsed interval.
     */
    public const DRIFT_RATE_MIN = 0.99;

    /** Upper bound for the drift-rate multiplier (<=1% fast). See DRIFT_RATE_MIN. */
    public const DRIFT_RATE_MAX = 1.01;

    /**
     * Plausibility bound for the aggregate offset (ms) — 10 Julian years,
     * the same window the TIME_PONG admission applies to a server stamp
     * (finding phlix-console-playback-016, step S-playback-013). The §5 RTT
     * gate proves only that the ROUND was fast, never that the stamp was an
     * instant: a buggy or hostile producer that slips a wild offset into
     * the window must still never drive {@see self::getSynchronizedTime()}
     * out of the integer range, where the strict-typed `: int` return
     * TypeErrors into every stamping caller — the throw path above the
     * pump. The clamp in computeOffset is the estimator's last line.
     */
    public const MAX_OFFSET_MS = 315_576_000_000;

    /**
     * Freshness bound (ms) for the TRAINED-clock predicate
     * ({@see self::isTrained()}). The sample window carries no expiry of
     * its own — {@see self::getSampleAgeMs()} only exposes the inputs and
     * the SPEC §5 "Freshness and degradation" paragraph leaves the policy
     * to the client — and this is that policy: 60 000 ms is TWO heartbeat
     * intervals (SyncPlayService's 30.0 s TIME_SYNC cadence), the same two
     * consecutive aged-out rounds at which the reference client declares
     * the sync lane degraded (`UNANSWERED_PING_DEGRADE_THRESHOLD = 2`,
     * phlix-syncplay src/client.ts). Past that, the newest accepted sample
     * describes a measurement lane silent longer than the estimator's own
     * heartbeat can excuse: a stamp riding it is no longer synchronized
     * time, it is a fossil.
     */
    public const TRAINED_SAMPLE_MAX_AGE_MS = 60_000;

    /**
     * Accepted quads as {offset (ms), rtt (ms), timestamp (SECONDS — the
     * now()/1000 display bridge, see addSample), monoMs (monotonic ms at
     * ingest — the interval clock drift reads)}.
     *
     * @var list<array{offset: int, rtt: int, timestamp: float, monoMs: int}>
     */
    private array $samples = [];

    /** Current drift-rate multiplier (1.0 = no drift). */
    private float $driftRate = 1.0;

    /**
     * Monotonic "samples version" — incremented every time the sample window
     * changes (an accepted addSample, reset). The cached window aggregates
     * below are keyed by this value so they invalidate exactly when the
     * inputs change.
     */
    private int $samplesVersion = 0;

    /**
     * Lazily-computed cache of the window aggregates (offset/latency/isStable).
     * `cacheVersion` records the `samplesVersion` the cache was computed at;
     * a mismatch means the cache is stale and must be recomputed. Caching is
     * a pure performance optimization — the returned numbers are identical to
     * recomputing on every call.
     */
    private int $cacheVersion = -1;

    private int $cachedOffset = 0;

    private int $cachedLatency = 0;

    private bool $cachedIsStable = false;

    /** @var \Closure(): int Unix timestamp in ms */
    private \Closure $now;

    /** @var \Closure(): int monotonic timestamp in ms (hrtime-backed; see class "Clock contract") */
    private \Closure $mono;

    /**
     * Outstanding ping/pong RTT anchor: the wall stamp handed to the wire by
     * the last {@see self::stampPing()} and the monotonic reading taken with
     * it. A pong whose echoed `client_time` equals the stamp consumes the
     * pair, and its round is measured on the monotonic leg, immune to a
     * wall-clock step between ping and pong (finding phlix-console-playback-013).
     */
    private ?int $pendingPingWallMs = null;

    private ?int $pendingPingMonoMs = null;

    /**
     * @param \Closure(): int|null $now  Clock source returning **epoch
     *                                   milliseconds**. Omitted in production
     *                                   (wall clock); tests inject a scripted
     *                                   clock. The sample `timestamp` bridge
     *                                   presumes ms — see the class-level
     *                                   "Clock contract".
     * @param \Closure(): int|null $mono Monotonic clock source returning ms
     *                                   (production: `hrtime(true)` / 1e6).
     *                                   Intervals — the RTT round and the
     *                                   drift `timeDelta` — are measured on
     *                                   this clock only.
     */
    public function __construct(?\Closure $now = null, ?\Closure $mono = null)
    {
        $this->now = $now ?? static fn (): int => (int) (microtime(true) * 1000);
        // hrtime(true) is nanoseconds on every supported platform; intdiv
        // truncates to whole monotonic milliseconds.
        $this->mono = $mono ?? static fn (): int => intdiv(hrtime(true), 1_000_000);
    }

    /**
     * Stamp an outgoing time_ping: record the (wall, monotonic) pair this
     * round is measured against and return the WALL stamp the caller puts on
     * the wire as `client_time`. The matching pong consumes the pair via
     * {@see self::processPong()} so the RTT leg comes from the monotonic
     * clock even if the wall clock steps mid-round.
     */
    public function stampPing(): int
    {
        $wall = ($this->now)();
        $this->pendingPingWallMs = $wall;
        $this->pendingPingMonoMs = ($this->mono)();

        return $wall;
    }

    /**
     * Read the wall leg of this clock's own seam (epoch ms). Collaborators
     * that synthesize a quad against this estimator — the service's
     * TIME_SYNC advisory lane — must stamp t4 through here instead of
     * reading `microtime()` directly, so a scripted-clock test pins every
     * leg exactly (finding phlix-console-playback-079).
     */
    public function nowMs(): int
    {
        return ($this->now)();
    }

    /**
     * Add a sample from a completed ping/pong round, using the full NTP quad.
     *
     * @param int $clientSend    t1 — client send time (ms)
     * @param int $serverRecv    t2 — server receive time (ms)
     * @param int $serverResp    t3 — server response time (ms); pass t2 when
     *                           the server pong carries no separate response
     *                           timestamp.
     * @param int $clientReceive t4 — client receive time (ms)
     *
     * @return bool true if the sample was accepted, false if rejected
     *              (rtt < 0 or rtt > MAX_ACCEPTABLE_RTT)
     */
    public function addSample(int $clientSend, int $serverRecv, int $serverResp, int $clientReceive): bool
    {
        $rtt = $clientReceive - $clientSend - ($serverResp - $serverRecv);

        // Reject a negative rtt: it would yield a negative one-way latency
        // and a corrupt offset. `< 0` is strict so rtt === 0 is still
        // accepted (the same-process / test path where the server can
        // legitimately emit rtt 0).
        if ($rtt < 0 || $rtt > self::MAX_ACCEPTABLE_RTT) {
            return false;
        }

        // oneWay = trunc(rtt/2) — INTEGER ms, mirroring the reference's
        // Math.trunc (rtt >= 0 here, so intdiv is truncation toward zero).
        $oneWayLatency = intdiv($rtt, 2);
        // offset = t2 - t1 - oneWay — classical NTP theta (SPEC §5,
        // S-syncplay-01): server receive time minus client send time, MINUS
        // the one-way delay estimate. The pre-ruling `+` form led the true
        // skew by a full rtt.
        $offset = $serverRecv - $clientSend - $oneWayLatency;

        $this->samples[] = [
            'offset' => $offset,
            'rtt' => $rtt,
            // `now()` is epoch MILLISECONDS (see the class "Clock contract"
            // note); we store `now() / 1000` as the display-scale bridge —
            // `getSampleAgeMs()` converts it back. Interval math (the drift
            // window) reads `monoMs` below instead, so a wall step between
            // samples cannot forge or flatten a timeDelta
            // (finding phlix-console-playback-013).
            'timestamp' => ($this->now)() / 1000,
            'monoMs' => ($this->mono)(),
        ];

        // Rolling buffer of up to 2x the sample count.
        if (count($this->samples) > self::OFFSET_SAMPLE_COUNT * 2) {
            array_shift($this->samples);
        }

        // The sample window changed — bump the version so the cached
        // aggregates (offset/latency/isStable) recompute lazily on next access.
        $this->samplesVersion++;

        $this->updateDriftRate();

        return true;
    }

    /**
     * Weighted-mean offset (ms) over the most recent samples:
     * `sum(weight * offset) / sum(weight)` with `weight = 1 / max(1, rtt)`.
     * Add it to local time to get server time (SPEC §5).
     */
    public function getOffset(): int
    {
        $this->ensureWindowCache();

        return $this->cachedOffset;
    }

    /**
     * Estimated one-way latency (ms): mean of rtt/2 over recent samples,
     * truncated toward zero like the reference's `Math.trunc`.
     */
    public function getLatency(): int
    {
        $this->ensureWindowCache();

        return $this->cachedLatency;
    }

    /**
     * True once at least OFFSET_SAMPLE_COUNT samples exist AND the population
     * variance of the recent offsets is strictly below the stability
     * threshold (ms²).
     */
    public function isStable(): bool
    {
        $this->ensureWindowCache();

        return $this->cachedIsStable;
    }

    /**
     * Recompute the local clock drift rate as a WINDOW SLOPE: the offset
     * change per second across the recent sample window (first to last
     * sample), scaled by DRIFT_CORRECTION_FACTOR. The result fully OVERWRITES
     * the previous rate — there is no carry from it. 1.0 = no drift; >1 =
     * local clock gaining, <1 = losing. Then clamped into
     * [DRIFT_RATE_MIN, DRIFT_RATE_MAX]: a noisy or forged offset sequence
     * could otherwise push the raw estimate out of range, and a value < 1.0
     * in particular would let getAdjustedPosition move the playhead backwards
     * for a forward-elapsed interval. Client-side hardening only — the wire
     * is unaffected.
     */
    public function updateDriftRate(): void
    {
        if (count($this->samples) < 2) {
            return;
        }

        $recent = array_slice($this->samples, -self::OFFSET_SAMPLE_COUNT);
        if (count($recent) < 2) {
            return;
        }

        $first = $recent[0];
        $last = $recent[count($recent) - 1];

        // Interval on the MONOTONIC clock (finding phlix-console-playback-013):
        // the seconds conversion keeps the slope formula's scale identical to
        // the pre-mono bridge, but an NTP step between samples can no longer
        // flatten or forge the timeDelta.
        $timeDelta = ($last['monoMs'] - $first['monoMs']) / 1000;
        if ($timeDelta <= 0) {
            return;
        }

        $offsetDelta = $last['offset'] - $first['offset'];
        $drift = $offsetDelta / $timeDelta;

        $this->driftRate = 1.0 + (self::DRIFT_CORRECTION_FACTOR * $drift) / 1000;

        $this->driftRate = min(self::DRIFT_RATE_MAX, max(self::DRIFT_RATE_MIN, $this->driftRate));
    }

    /** Current drift-rate multiplier (1.0 = no drift). */
    public function getDriftRate(): float
    {
        return $this->driftRate;
    }

    /** Number of retained samples. */
    public function getSampleCount(): int
    {
        return count($this->samples);
    }

    /**
     * Age of the NEWEST accepted sample, in **milliseconds**, measured on the
     * monotonic clock; `null` when the window is empty. The window carries no
     * expiry of its own — after a sleep or a frozen timer tab the aggregates
     * keep serving stale time with full confidence — so consumers decide
     * their own freshness bound from this accessor. Clamped at 0 (defensive:
     * a monotonic clock cannot step backwards, but a scripted test clock
     * can). Measuring against the monotonic leg is the point of the second
     * clock: an NTP step between samples must not make an old sample read
     * young, or a young one read ancient (finding phlix-console-playback-013).
     */
    public function getSampleAgeMs(): ?int
    {
        $count = count($this->samples);
        if ($count === 0) {
            return null;
        }

        $last = $this->samples[$count - 1];

        return (int) max(0, ($this->mono)() - $last['monoMs']);
    }

    /**
     * THE TRAINED-CLOCK PREDICATE (findings phlix-console-playback-014/067,
     * step S-playback-012): the clock may vouch for an outbound `server_time`
     * stamp (and for a 'Synced' badge) exactly while the window holds an
     * accepted sample that is still FRESH — `getSampleCount() > 0` AND
     * `getSampleAgeMs()` at or under {@see self::TRAINED_SAMPLE_MAX_AGE_MS}.
     * SPEC §5's sync-readiness law sets the floor (one accepted sample;
     * deliberately not the isStable() law — waiting for stability would stall
     * every stamp through the buffer warm-up); the age bound closes the
     * freshness half the SPEC leaves to client policy: after a sleep, a
     * frozen timer tab or a silently dead sync lane the aggregates keep
     * serving a fossil offset with full confidence, and a fossil stamp is
     * the same lie as an untrained one — the room anchors to a skew nobody
     * has re-measured. Empty window, or an age past the bound, answers false:
     * senders OMIT `server_time` (M-SYNCPLAY-12 legalizes absence — the
     * server's `?? time()` arm owns a missing stamp) and the badge honests
     * down to 'Syncing…'.
     */
    public function isTrained(): bool
    {
        if (count($this->samples) === 0) {
            return false;
        }

        $age = $this->getSampleAgeMs();

        return $age !== null && $age <= self::TRAINED_SAMPLE_MAX_AGE_MS;
    }

    /**
     * Server-synchronized current time (ms): the internal clock plus the
     * weighted-mean offset. No-arg by console contract — SyncPlayService
     * stamps outgoing frames through this (the TS reference passes `now` as a
     * parameter; here the clock is the object's own, same value).
     */
    public function getSynchronizedTime(): int
    {
        return ($this->now)() + $this->getOffset();
    }

    /**
     * Compute the playback position a member should currently be at, given
     * the host's reported `position` captured at `serverTime`, evaluated at
     * local time `now` (defaults to the internal clock). Applies drift to the
     * elapsed synchronized interval.
     *
     * CONSUMER LAW: the advance is UNCONDITIONAL — interpolate ONLY while the
     * group's playback_state is playing; while paused, HOLD the commanded
     * position the frames carry.
     *
     * NEGATIVE-ELAPSED FLOOR (SPEC §5, MUST): elapsed is clamped to >= 0
     * BEFORE drift is applied, so a future-landing `serverTime` (clock skew,
     * forged or reordered stamp) holds the commanded position instead of
     * rewinding the playhead through the content.
     *
     * @param int   $position   Host position (ms) at the moment of `serverTime`.
     * @param int   $serverTime Server-synchronized timestamp the position was captured at (ms).
     * @param int|null $now      Current local wall-clock (ms); null uses the internal clock.
     */
    public function getAdjustedPosition(int $position, int $serverTime, ?int $now = null): int
    {
        $synchronizedNow = ($now ?? ($this->now)()) + $this->getOffset();
        $elapsed = max(0, $synchronizedNow - $serverTime);

        return (int) ($position + $elapsed * $this->driftRate);
    }

    /**
     * Process a TIME_PONG response and update the clock offset.
     *
     * Wire legs: `client_time` is our own t1 echoed back, `server_time` is
     * the server's receive stamp t2; the pong carries no separate response
     * stamp, so t3 === t2 (SPEC §5: the server replies in the same handler
     * with no measurable processing gap), and t4 is this clock on arrival.
     * When the echoed stamp matches the outstanding {@see self::stampPing()}
     * pair, t4 is RECONSTRUCTED on the monotonic leg — `client_time +` the
     * hrtime elapsed since the ping — so a wall-clock step mid-round cannot
     * fabricate a giant (or negative) RTT; the offset leg keeps wall time
     * (the server speaks wall time), only the duration becomes monotonic
     * (finding phlix-console-playback-013). A pong whose round still took
     * longer than MAX_ACCEPTABLE_RTT (or computed negative against a corrupt
     * stamp) is rejected by the §5 admission law — the window simply does
     * not gain that sample.
     *
     * @param int $clientTime The original client timestamp (t1) sent in the PING
     * @param int $serverTime The server receive time (t2) from the PONG
     */
    public function processPong(int $clientTime, int $serverTime): void
    {
        $clientReceive = ($this->now)();
        if (
            $this->pendingPingWallMs !== null
            && $this->pendingPingMonoMs !== null
            && $clientTime === $this->pendingPingWallMs
        ) {
            $elapsed = max(0, ($this->mono)() - $this->pendingPingMonoMs);
            $clientReceive = $clientTime + $elapsed;
            $this->pendingPingWallMs = null;
            $this->pendingPingMonoMs = null;
        }

        $this->addSample($clientTime, $serverTime, $serverTime, $clientReceive);
    }

    /**
     * Project a server-advertised time onto this client through the current
     * drift rate — the server twin's PURE form
     * (`phlix-server src/Session/SyncPlay/TimeSync.php`).
     *
     * This replaces the pre-port "jam-half residual", which mutated the
     * estimator offset by `drift * 0.5` on every TIME_SYNC advisory
     * (finding phlix-console-once-040). The ported law keeps the estimator a
     * pure function of ping/pong quads: this method mutates NOTHING. Since
     * S-console-once-34 the service's handleTimeSync lane rides the §4
     * offset_ms/drift_rate/is_stable advisory legs onto addSample()'s
     * estimator quad; this method is kept only as the server twin's pure
     * projection, its purity pinned by the wire test.
     *
     * @param int $serverTime Server's current time (ms) — the projection target
     * @param int $clientTime Client's last known time (ms) — the projection origin
     */
    public function applyDriftCorrection(int $serverTime, int $clientTime): int
    {
        $timeDelta = $serverTime - $clientTime;

        return (int) ($serverTime + ($timeDelta * (1.0 - $this->driftRate)));
    }

    /**
     * Snapshot of current sync state (parallels the reference's getStatus).
     *
     * @return array{offset: int, latency: int, driftRate: float, isStable: bool, sampleCount: int}
     */
    public function getStatus(): array
    {
        return [
            'offset' => $this->getOffset(),
            'latency' => $this->getLatency(),
            'driftRate' => $this->driftRate,
            'isStable' => $this->isStable(),
            'sampleCount' => count($this->samples),
        ];
    }

    /**
     * Clear all samples, reset drift, and invalidate the cached aggregates
     * (the window changed — a stale cache would keep serving pre-reset
     * numbers). The generation counters riding this shape live on
     * SyncPlayService ([S-console-once-35], SPEC §10.1): the estimator stays
     * a pure clock, the connection lifecycle owns the epochs.
     */
    public function reset(): void
    {
        $this->samples = [];
        $this->driftRate = 1.0;
        $this->pendingPingWallMs = null;
        $this->pendingPingMonoMs = null;
        $this->samplesVersion++;
    }

    /**
     * Recompute the window aggregates into the cache if it is stale, then
     * mark it fresh. Idempotent for a given samplesVersion.
     */
    private function ensureWindowCache(): void
    {
        if ($this->cacheVersion === $this->samplesVersion) {
            return;
        }

        $this->cachedOffset = $this->computeOffset();
        $this->cachedLatency = $this->computeLatency();
        $this->cachedIsStable = $this->computeIsStable();
        $this->cacheVersion = $this->samplesVersion;
    }

    /** Pure weighted-mean offset computation over the recent window. */
    private function computeOffset(): int
    {
        if (count($this->samples) === 0) {
            return 0;
        }

        $recent = array_slice($this->samples, -self::OFFSET_SAMPLE_COUNT);
        $weightedSum = 0.0;
        $weightSum = 0.0;

        foreach ($recent as $sample) {
            $weight = 1 / max(1, $sample['rtt']);
            $weightedSum += $sample['offset'] * $weight;
            $weightSum += $weight;
        }

        // Every accepted sample has rtt <= MAX_ACCEPTABLE_RTT, so each weight
        // is >= 1/1000 > 0 and weightSum is strictly positive for a non-empty
        // window — unreachable today. The guard keeps the function total
        // (never NaN/INF) if the admission bounds ever change.
        if ($weightSum === 0.0) {
            return 0;
        }

        // Divide by the REAL weight sum (not the server twin's legacy
        // max(1, weightSum), which crushed the result toward zero at
        // realistic RTTs). Math.round semantics: floor(x + 0.5), ties toward
        // positive infinity — PHP's round() breaks ties away from zero and
        // would misreport a negative .5 mean. Disclosed divergence from the
        // server's int cast.
        //
        // Plausibility clamp BEFORE the int cast (finding
        // phlix-console-playback-016): the RTT admission proves the ROUND
        // was fast, never that the stamp was an instant, so a wild t2 that
        // slips into the window through any lane must not leave this
        // function's value outside the int range — (int) floor() on a
        // float beyond PHP_INT_MAX is the UB truncation the finding names,
        // and its output then TypeErrors through getSynchronizedTime():int
        // into every stamping caller. Clamping here keeps the estimator a
        // total function whatever the window holds.
        $mean = $weightedSum / $weightSum;
        $mean = min((float) self::MAX_OFFSET_MS, max((float) -self::MAX_OFFSET_MS, $mean));

        return (int) floor($mean + 0.5);
    }

    /** Pure mean-latency computation over the recent window. */
    private function computeLatency(): int
    {
        if (count($this->samples) === 0) {
            return 0;
        }

        $recent = array_slice($this->samples, -self::OFFSET_SAMPLE_COUNT);
        $total = 0.0;
        foreach ($recent as $sample) {
            $total += $sample['rtt'] / 2;
        }

        // Math.trunc(total / max(1, count)) — PHP's int cast truncates
        // toward zero, identical for this non-negative sum.
        return (int) ($total / max(1, count($recent)));
    }

    /** Pure stability (offset-variance) computation over the recent window. */
    private function computeIsStable(): bool
    {
        if (count($this->samples) < self::OFFSET_SAMPLE_COUNT) {
            return false;
        }

        $recent = array_slice($this->samples, -self::OFFSET_SAMPLE_COUNT);
        $offsets = array_column($recent, 'offset');
        $mean = array_sum($offsets) / count($offsets);

        $varianceSum = 0.0;
        foreach ($offsets as $offset) {
            $diff = $offset - $mean;
            $varianceSum += $diff * $diff;
        }
        $variance = $varianceSum / count($offsets);

        return $variance < self::STABILITY_VARIANCE_THRESHOLD;
    }
}
