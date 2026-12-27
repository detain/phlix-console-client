<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Store;

/**
 * The shared TTL key set: one expiring admission window over string keys.
 *
 * {@see containsOrAdmit()} answers "was this key admitted inside the current
 * window?" and, when it was not, admits it now — the dedupe law
 * {@see \Phlix\Console\Api\SyncPlay\HubRelayConsumer} hand-rolled for its
 * `(server_id, media_id, issued_at)` triples (finding console-playback-086,
 * step S-playback-061), lifted out of the consumer so the window is a
 * parameter instead of a second bespoke copy. The set hardcodes no horizon:
 * every caller passes the one its own law names (the relay's
 * `DUPLICATE_COMMAND_WINDOW_SECONDS` today, any sibling window tomorrow),
 * which is what collapses the relay's horizon constants onto shared
 * machinery — the constants stay with the class that owns them, and this
 * helper is driven by whichever one a call site hands it.
 *
 * The sweep runs on every check (the consumer's pre-extraction shape, kept
 * verbatim): admissions older than — or exactly as old as — the window are
 * removed before the lookup, so the set is bounded by the burst volume
 * inside one window and an aged-out key re-admits cleanly. The comparison is
 * `>=` (age equal to the window is expired), matching the consumer law to
 * the second.
 *
 * Like {@see CachePolicy} this is expire-on-touch doctrine, not a background
 * timer: nothing ages unless a check walks the map, which is the honest cost
 * at the volumes these sets see (voice commands, fan-out echoes — far below
 * any rate where one pass over a short window matters).
 */
final class ExpiringKeySet
{
    /**
     * Admitted keys mapped to the unix second of their admission. Swept by
     * {@see containsOrAdmit()} on every check — the sweep is what bounds
     * the set.
     *
     * @var array<string,int>
     */
    private array $admittedAt = [];

    /**
     * Time source in unix seconds. Production reads the wall clock; tests
     * inject a scripted clock so window arithmetic is stated numbers, never
     * runner drift (the console-api-045 seam law).
     *
     * @var \Closure(): int
     */
    private readonly \Closure $clock;

    /**
     * @param int                     $windowSeconds the expiry horizon, passed
     *                                               in by the caller — this
     *                                               class owns no constant
     * @param (\Closure(): int)|null  $clock         optional time source in
     *                                               unix seconds; null reads
     *                                               the wall clock
     */
    public function __construct(
        private readonly int $windowSeconds,
        ?\Closure $clock = null,
    ) {
        $this->clock = $clock ?? static fn (): int => time();
    }

    /**
     * Whether $key was already admitted inside the current window — and when
     * it was not, admits it now, stamped with the current clock reading.
     *
     * The stamp marks ADMISSION, not the success of whatever the caller went
     * on to do: a caller that suppresses the duplicate has already surfaced
     * the first admission loudly, so a later failure of the admitted action
     * is not retried by this set.
     */
    public function containsOrAdmit(string $key): bool
    {
        $now = ($this->clock)();

        foreach ($this->admittedAt as $admittedKey => $admittedAt) {
            if ($now - $admittedAt >= $this->windowSeconds) {
                unset($this->admittedAt[$admittedKey]);
            }
        }

        if (isset($this->admittedAt[$key])) {
            return true;
        }

        $this->admittedAt[$key] = $now;

        return false;
    }

    /**
     * How many keys the set currently holds — including any that have aged
     * out but not yet been swept, since sweeping happens only on a check.
     * Tests use it to pin the sweep: after one check of ANY key, an entry
     * aged past the window is gone without ever being looked up itself.
     */
    public function size(): int
    {
        return count($this->admittedAt);
    }
}
