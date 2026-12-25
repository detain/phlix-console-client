<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Ui;

use SugarCraft\Core\AsyncCmd;
use SugarCraft\Core\Kind;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Subscription;
use SugarCraft\Core\Subscriptions;

use function React\Promise\resolve;

/**
 * Cancellable poll subscription VO: a bounded retry chain expressed as ONE
 * declarative arm instead of a recursive promise chain whose timer handles
 * nobody holds.
 *
 * The Program reconciles subscriptions after every update cycle: an arm the
 * model no longer declares is cancelled, a re-declared arm with the same
 * id and signature is left running, and a changed one replaces it. So the
 * model that stops wanting this poll — by closing its wizard, cancelling,
 * or being left entirely — kills the armed timer structurally, and re-entry
 * re-arms a single chain rather than stacking a second one on the first.
 * The old recursion could do neither: each step armed a fresh one-shot
 * sleep and no handle survived to cancel it. [review console-admin-030]
 *
 * The VO owns the attempt budget and the countdown: every attempt spends
 * one of the budget and hands the remaining count to the tick closure, so
 * the figure is live — it decrements with the timer instead of being
 * derived once from a TTL and never read again.
 *
 * A tick starts ONE attempt: it receives the attempts remaining AFTER this
 * one (so it can tell the final try from a retry) and a settle callback it
 * MUST invoke when that attempt's outcome lands (fulfilled or rejected —
 * settling releases the in-flight slot). Whatever Msg it returns is
 * dispatched by the Program, so an attempt returns an AsyncCmd carrying its
 * async outcome. A skip (no attempt started) also returns an AsyncCmd — one
 * whose promise resolves to null, which the Program's AsyncCmd arm dispatches
 * nothing for. That is how a plain "retry on the next tick" is expressed:
 * the chain stays strictly sequential, an in-flight attempt blocks the next
 * tick, and when the budget is spent the VO ticks no more.
 */
final class Poll
{
    private int $remaining;

    private bool $inFlight = false;

    private readonly Subscription $subscription;

    /**
     * The id, interval and budget are validated here (not merely typed), so a
     * caller that ignores the contract fails loudly at the arm rather than
     * arming a dead subscription; the guards narrow the values for the
     * constructor's declared non-empty/positive types.
     *
     * @param string                       $id              subscription id the Program reconciles under
     * @param float                        $intervalSeconds gap between attempts, in seconds
     * @param int                          $attempts        poll budget
     * @param \Closure(int, \Closure): Msg $onTick starts one attempt; its Msg is dispatched by the Program
     */
    public static function until(string $id, float $intervalSeconds, int $attempts, \Closure $onTick): self
    {
        if ($id === '') {
            throw new \LogicException('Poll: the subscription id must be non-empty');
        }
        if (!is_finite($intervalSeconds) || $intervalSeconds <= 0.0) {
            throw new \LogicException('Poll: the interval must be a positive number of seconds');
        }
        if ($attempts < 1) {
            throw new \LogicException('Poll: the attempt budget must be at least 1');
        }

        return new self($id, $intervalSeconds, $attempts, $onTick);
    }

    /**
     * @param non-empty-string $id
     * @param positive-float   $intervalSeconds
     * @param positive-int     $attempts
     * @param \Closure(int, \Closure): Msg $onTick
     */
    private function __construct(
        string $id,
        float $intervalSeconds,
        int $attempts,
        private readonly \Closure $onTick,
    ) {
        $this->remaining = $attempts;

        // The producer is built ONCE here and reused by every subscriptions()
        // call: the reconcile signature includes the producer's object
        // identity, so a closure rebuilt per cycle would stop and re-arm the
        // timer on every update instead of keeping the cadence (sugar-core-009).
        $this->subscription = new Subscription(
            $id,
            Kind::Custom,
            ['interval' => $intervalSeconds, 'attempts' => $attempts],
            fn (): Msg => $this->tick(),
        );
    }

    /**
     * The declaration the owning model returns from subscriptions(). The arm
     * is the same object every cycle, so the Program's signature diff keeps
     * the live timer untouched until the model stops declaring it.
     */
    public function subscriptions(): Subscriptions
    {
        return new Subscriptions([$this->subscription]);
    }

    /**
     * Cmd running the FIRST attempt immediately, for the update() that arms
     * the poll: the subscription's own cadence starts one interval after the
     * arm, so without this the chain would idle before its first request. The
     * attempt goes through the same budget as every tick.
     */
    public function first(): \Closure
    {
        return fn (): Msg => $this->tick();
    }

    /**
     * Start one attempt if the budget and the in-flight slot allow it — the
     * subscription producer's body, and the seam a test drives the chain
     * through when no Program is running the periodic timer. A skip (nothing
     * started) hands back an AsyncCmd whose promise resolves to null, which
     * the Program's AsyncCmd arm never dispatches: the producer keeps the
     * `Closure(): Msg` shape the vendored Subscription declares while the
     * tick itself stays a no-op.
     */
    public function tick(): Msg
    {
        if ($this->inFlight || $this->remaining <= 0) {
            return new AsyncCmd(resolve(null));
        }

        $this->remaining--;
        $this->inFlight = true;

        $msg = ($this->onTick)(
            $this->remaining,
            function (): void {
                $this->inFlight = false;
            },
        );

        if (!$msg instanceof AsyncCmd) {
            // A synchronous outcome still has to clear the in-flight slot —
            // nothing is pending that could settle it later.
            $this->inFlight = false;
        }

        return $msg;
    }

    /** Attempts still to come — the live countdown the timer drives. */
    public function remaining(): int
    {
        return $this->remaining;
    }

    public function isSpent(): bool
    {
        return $this->remaining <= 0;
    }
}
