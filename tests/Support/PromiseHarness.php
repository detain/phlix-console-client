<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Support;

use PHPUnit\Framework\Assert;
use React\EventLoop\Loop;
use React\Promise\PromiseInterface;
use SugarCraft\Core\AsyncCmd;
use SugarCraft\Core\Msg;
use Throwable;

/**
 * The one promise harness for the whole test suite [console-api-014].
 *
 * The await() helper was copy-pasted ~108 times and each copy drifted: the
 * dominant bodies returned NULL when a promise never settled, so a hung
 * promise surfaced as a confusing type/null assertion error somewhere far
 * from the hang (or passed outright). Here a non-settling promise is always
 * loud: every driving arm fails the test with the timeout it tripped.
 *
 * Arms, by what the call site wants to do with a rejection:
 *  - hAwait():    tagged result — fulfillment value or the rejection
 *                 Throwable returned (the screen-command suites filter it).
 *  - hResolve():  value, or the rejection THROWN (the client/store suites
 *                 let the test's try/catch and expectException see it).
 *  - hReject():   the rejection Throwable, failing if the promise resolved.
 *  - hOutcome():  explicit probe [settled, value, error] that never fails —
 *                 for tests whose whole point is a promise that does not
 *                 settle (an unbounded client, a cancelled dial).
 *  - hMsg():      filters a screen command result down to its Msg.
 *
 * All five drive one shared runner: register both promise arms, and only if
 * the promise has not settled synchronously, run the loop until a settle or
 * the safety timer stops it, cancelling the timer on every exit path
 * (otherwise the loop's stream_select stays blocked on that far-future timer
 * for the whole timeout after stop() when there's no other stream activity).
 * A synchronously settled promise never enters the loop — the store tests
 * lean on their deferred futureTick work still being pending after the await.
 */
trait PromiseHarness
{
    /**
     * Drive the promise and return a tagged result: the fulfillment value,
     * the rejection's Throwable (returned, not swallowed), or a loud test
     * failure when the promise never settled within $timeout seconds.
     */
    private function hAwait(PromiseInterface $promise, float $timeout = 5.0): mixed
    {
        [$settled, $value, $error] = $this->runUntilSettled($promise, $timeout);
        if (!$settled) {
            Assert::fail($this->timeoutReason($timeout));
        }

        return $error ?? $value;
    }

    /**
     * Drive the promise to its fulfillment value; a rejection is THROWN so
     * the call site's try/catch and expectException keep working. A promise
     * that never settled fails the test with a reason.
     */
    private function hResolve(PromiseInterface $promise, float $timeout = 5.0): mixed
    {
        [$settled, $value, $error] = $this->runUntilSettled($promise, $timeout);
        if (!$settled) {
            Assert::fail($this->timeoutReason($timeout));
        }
        if ($error !== null) {
            throw $error;
        }

        return $value;
    }

    /**
     * Drive the promise and hand back its rejection Throwable; fails the test
     * if the promise resolved instead, or never settled.
     */
    private function hReject(PromiseInterface $promise, float $timeout = 5.0): Throwable
    {
        [$settled, $value, $error] = $this->runUntilSettled($promise, $timeout);
        if (!$settled) {
            Assert::fail($this->timeoutReason($timeout));
        }
        if ($error === null) {
            Assert::fail('expected the promise to reject, but it resolved with ' . var_export($value, true));
        }

        return $error;
    }

    /**
     * The explicit non-settle probe: [settled, value, error]. Never fails —
     * only for tests that deliberately drive a promise they expect not to
     * settle; those assert on the first element themselves.
     *
     * @return array{0: bool, 1: mixed, 2: ?Throwable}
     */
    private function hOutcome(PromiseInterface $promise, float $timeout = 5.0): array
    {
        return $this->runUntilSettled($promise, $timeout);
    }

    /**
     * Filter a screen command result down to its Msg: a plain Msg passes
     * through, an AsyncCmd is driven to its Msg (rejection thrown, timeout
     * loud), anything else is null.
     */
    private function hMsg(mixed $result): ?Msg
    {
        if ($result instanceof AsyncCmd) {
            $msg = $this->hResolve($result->promise);

            return $msg instanceof Msg ? $msg : null;
        }

        return $result instanceof Msg ? $result : null;
    }

    /**
     * @return array{0: bool, 1: mixed, 2: ?Throwable}
     */
    private function runUntilSettled(PromiseInterface $promise, float $timeout): array
    {
        $state = ['done' => false, 'value' => null, 'error' => null];
        $timer = null;
        $settle = static function () use (&$timer): void {
            if ($timer !== null) {
                Loop::cancelTimer($timer);
                $timer = null;
            }
            Loop::stop();
        };
        $promise->then(
            static function (mixed $value) use (&$state, $settle): void {
                $state['value'] = $value;
                $state['done'] = true;
                $settle();
            },
            static function (Throwable $error) use (&$state, $settle): void {
                $state['error'] = $error;
                $state['done'] = true;
                $settle();
            },
        );

        // The safety timer is cancelled on settle (in $settle above) and on
        // every exit path below: an uncancelled far-future timer would keep
        // the loop's stream_select blocked for the whole timeout after
        // stop() when there is no other stream activity.
        $timer = Loop::addTimer($timeout, static fn () => Loop::stop());

        // A promise that settled synchronously never enters the loop: the
        // dominant body of the retired copy-paste family skipped run()
        // entirely on that path, and store tests lean on it — a persist the
        // store defers onto the loop's futureTick queue must still be pending
        // when the test asserts right after the await.
        if (!$state['done']) {
            Loop::run();
        }
        if ($timer !== null) {
            Loop::cancelTimer($timer);
            $timer = null;
        }

        return [$state['done'], $state['value'], $state['error']];
    }

    private function timeoutReason(float $timeout): string
    {
        return sprintf('the promise never settled within %.1fs — the harness fails on timeout, not with a null', $timeout);
    }
}
