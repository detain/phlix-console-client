<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Support;

use React\EventLoop\Loop;
use React\Promise\PromiseInterface;
use Throwable;

/**
 * The one shared await() for the screen-test command runners [console-admin-018].
 *
 * Runs the loop until the promise settles or the timeout expires and returns a
 * tagged result: the fulfillment value, the rejection's Throwable (returned, not
 * swallowed), or null when the promise never settled. The retired copy-paste
 * family registered a fulfillment-only then(), so a REJECTED promise fell
 * through the same timeout path and returned null — every null-on-timeout
 * assertion was then also satisfied by an unrelated rejection, hiding exactly
 * the broken settle paths these suites exist to catch. With the tag, rejection
 * reads as a Throwable and can be pinned (or made loud) at the call site.
 */
trait AwaitPromise
{
    private function await(PromiseInterface $promise, float $timeout = 5.0): mixed
    {
        $state = ['done' => false, 'value' => null];
        $timer = null;
        // Cancelling the safety timer on settle is essential: otherwise the
        // loop's stream_select stays blocked on that far-future timer for the
        // whole timeout after stop() when there's no other stream activity.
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
                $state['value'] = $error;
                $state['done'] = true;
                $settle();
            },
        );

        if (!$state['done']) {
            $timer = Loop::addTimer($timeout, static fn () => Loop::stop());
            Loop::run();
            if ($timer !== null) {
                Loop::cancelTimer($timer);
                $timer = null;
            }
        }

        return $state['value'];
    }
}
