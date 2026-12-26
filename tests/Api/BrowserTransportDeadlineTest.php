<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Api;

use Phlix\Console\Api\BrowserTransport;
use Phlix\Console\Api\RetryAfterError;
use PHPUnit\Framework\TestCase;
use React\Http\Message\Response;
use React\Promise\Deferred;
use React\Promise\PromiseInterface;
use SugarCraft\Async\OperationCancelledException;
use SugarCraft\Async\TimeoutException;

use function React\Promise\resolve;

/**
 * S-api-04 / finding api-024: react/http's withTimeout arms a per-message
 * HEADERS timer only — a response whose body stalls forever never ends, and
 * the redirect chain could multiply the per-hop budget. The transport wraps the
 * whole followRedirects chain in ONE aggregate deadline across every hop, retry
 * and delay; when it fires the deadline cancels the pending request, tearing
 * the stalled socket down.
 *
 * [finding console-api-046] That deadline is sugar-async's work-side combinator
 * ({@see \SugarCraft\Async\Timeouts::withDeadline()}) rather than the raw
 * React\Promise\Timer\timeout call, so the rejection is the labelled
 * {@see TimeoutException}: these tests pin the reason a caller receives — the
 * class, the operation label carried as data, and the message that names it.
 *
 * [findings console-api-040/041/042, step S-api-036] Every proof here settles
 * through the injected {@see FakeClockLoop} and a {@see ScriptedBrowser} rail:
 * no port binds, no wall-clock bands, no busy-wait. The old harness served a
 * stalled body from a live loopback HTTP server and asserted an elapsed-time
 * band (`0.2 <= t < 5.0`) — flaky under CI load, and skippable when the
 * ephemeral bind failed, silently vanishing the law it guarded. Now the
 * deadline trip is a timer the test fires, and the ghost-retry guard [finding
 * console-api-002] is fake-clock bookkeeping: a settled or cancelled caller
 * leaves no armed retry behind. The harness-surface guard at the bottom of
 * this file fails the suite if a bind, a global-loop drive or a skip path ever
 * creeps back into these timing proofs.
 */
final class BrowserTransportDeadlineTest extends TestCase
{
    public function testStalledResponseBodyHitsAggregateDeadlineNotHeadersTimeout(): void
    {
        // A rail that accepts the request and never answers it — the stalled
        // body, scripted: the test holds the only handle that could settle it.
        $stall = new Deferred();
        $browser = new ScriptedBrowser(static fn (): PromiseInterface => $stall->promise());
        $loop = new FakeClockLoop();

        // Headers timeout of 15 s is inert on this rail by construction; the
        // 0.5 s aggregate deadline must be the ONLY timer on the injected loop.
        $transport = new BrowserTransport($browser, 15.0, null, 0.5, $loop);
        $state = $this->watch(
            $transport->send('GET', 'https://rail.example/stall', [], '')
        );

        self::assertFalse($state['settled'], 'a stalled body settles nothing on its own');
        self::assertSame(
            [0.5],
            $loop->oneShotDelays,
            'the aggregate deadline is the only timer armed — the headers timeout never enters the picture'
        );

        // The deadline trip is the test's call, not the scheduler's.
        $loop->fireNextOneShot();

        self::assertTrue($state['settled'], 'firing the injected deadline settles the send');
        self::assertNull($state['value'], 'a stalled body must never resolve the request');
        $error = $state['error'];
        self::assertInstanceOf(TimeoutException::class, $error);
        self::assertSame(
            BrowserTransport::DEADLINE_LABEL,
            $error->label(),
            'the rejection names the wrapped operation as data, not prose'
        );
        self::assertStringContainsString('exceeded its 0.5-second deadline', $error->getMessage());
        self::assertStringContainsString('Operation "browser request"', $error->getMessage());
        self::assertSame(1, $browser->requestCount(), 'the stalled request was dispatched exactly once');
    }

    public function testDeadlineCountsAcrossRedirectHops(): void
    {
        $stall = new Deferred();
        $browser = new ScriptedBrowser(
            static function (array $request) use ($stall): PromiseInterface {
                if ((string) parse_url($request['url'], PHP_URL_PATH) === '/a') {
                    return resolve(new Response(302, ['Location' => '/b']));
                }

                return $stall->promise();
            }
        );
        $loop = new FakeClockLoop();

        $transport = new BrowserTransport($browser, 15.0, null, 0.5, $loop);
        $state = $this->watch(
            $transport->send('GET', 'https://rail.example/a', [], '')
        );

        self::assertSame(
            ['/a', '/b'],
            array_map(
                static fn (array $request): string => (string) parse_url($request['url'], PHP_URL_PATH),
                $browser->requests,
            ),
            'the hop chain ran to the stalling second answer'
        );
        self::assertSame(
            [0.5],
            $loop->oneShotDelays,
            'ONE aggregate deadline counts across every hop — a redirect never re-arms the budget'
        );

        $loop->fireNextOneShot();

        self::assertNull($state['value'], 'the second hop must not resolve past the deadline');
        $error = $state['error'];
        self::assertInstanceOf(TimeoutException::class, $error);
        self::assertSame(
            BrowserTransport::DEADLINE_LABEL,
            $error->label(),
            'the rejection names the wrapped operation as data, not prose'
        );
        self::assertStringContainsString('exceeded its 0.5-second deadline', $error->getMessage());
        self::assertStringContainsString('Operation "browser request"', $error->getMessage());
    }

    /**
     * [finding console-api-002] The socket-free repro for the ghost-retry law:
     * an always-429 rail answers with a 1 s hint inside a 0.5 s budget. The
     * caller settles immediately (typed 429 — the hint cannot fit the
     * remaining budget, so no retry timer is armed at all), and driving the
     * fake clock to exhaustion past that settle must never produce a second
     * request.
     */
    public function testCallerSettledAtDeadlineEmitsNoGhostRetry(): void
    {
        $hits = 0;
        $first = new Deferred();
        $browser = new ScriptedBrowser(
            static function (array $request) use (&$hits, $first): PromiseInterface {
                $hits++;
                if ($hits === 1) {
                    return $first->promise();
                }

                // A ghost retry would land here: a second request the test
                // counts, not a timer it waits on.
                return resolve(new Response(429, ['Retry-After' => '1'], '{"error":"slow down"}'));
            }
        );
        $loop = new FakeClockLoop();

        $transport = new BrowserTransport($browser, 15.0, null, 0.5, $loop);
        $state = $this->watch(
            $transport->send('GET', 'https://rail.example/limited', [], '')
        );

        self::assertSame([0.5], $loop->oneShotDelays, 'only the aggregate deadline is armed until the 429 lands');

        $first->resolve(new Response(429, ['Retry-After' => '1'], '{"error":"slow down"}'));

        self::assertTrue($state['settled'], 'a rate limit inside the budget is never success');
        self::assertNull($state['value']);
        self::assertInstanceOf(RetryAfterError::class, $state['error'], 'the typed 429 survives the deadline race');
        self::assertSame(429, $state['error']->statusCode);
        self::assertSame(1, $hits, 'the initial 429 landed');
        self::assertSame(
            [0.5],
            $loop->oneShotDelays,
            'the un-fittable hint armed no retry timer beside the deadline'
        );
        self::assertSame(
            0,
            $loop->pendingOneShotCount(),
            'the settled chain released its deadline timer — nothing is left armed'
        );

        // The ghost probe: drive the fake clock to exhaustion. A queued retry
        // would find its timer here and issue a second request.
        self::assertSame(
            0,
            $loop->fireAllPendingOneShots(),
            'nothing survives the settle for a ghost retry to hide behind'
        );
        self::assertSame(1, $hits, 'a hint that cannot fit the budget arms no retry, ever');
    }

    /**
     * [finding console-api-002] The settled-state check inside the wait: a
     * hint that DOES fit the budget arms the retry timer, and a caller that
     * cancels mid-wait must see the abandoned retry settle without issuing
     * the queued request.
     */
    public function testCancelDuringRetryWaitNeverFiresTheQueuedRetry(): void
    {
        $hits = 0;
        $first = new Deferred();
        $browser = new ScriptedBrowser(
            static function (array $request) use (&$hits, $first): PromiseInterface {
                $hits++;
                if ($hits === 1) {
                    return $first->promise();
                }

                // The queued retry, if it ever fires, lands here.
                return resolve(new Response(200, [], '{"ok":true}'));
            }
        );
        $loop = new FakeClockLoop();

        $transport = new BrowserTransport($browser, 15.0, null, 10.0, $loop);
        $promise = $transport->send('GET', 'https://rail.example/limited', [], '');
        $state = $this->watch($promise);

        $first->resolve(new Response(429, ['Retry-After' => '1'], '{"error":"slow down"}'));

        self::assertFalse($state['settled'], 'the 1 s hint fits the 10 s budget: the wait is still pending');
        self::assertSame(1, $hits, 'the initial 429 landed');
        self::assertSame(
            [10.0, 1.0],
            $loop->oneShotDelays,
            'the honoured hint arms its retry wait behind the aggregate deadline'
        );

        $promise->cancel();

        self::assertTrue($state['settled'], 'the cancelling caller is answered at once');
        self::assertInstanceOf(
            OperationCancelledException::class,
            $state['error'],
            'the caller learns the truth: the send was cancelled, not timed out'
        );
        self::assertSame([10.0], $loop->cancelledDelays, 'the cancel released the deadline timer');

        // Drive past the hint horizon: the abandoned wait settles the chain
        // without ever issuing the queued request.
        self::assertSame(
            1,
            $loop->fireAllPendingOneShots(),
            'the abandoned retry wait is the only timer left on the fake clock'
        );
        self::assertSame(1, $hits, 'a cancelled send never fires its queued retry');
    }

    /**
     * [finding console-api-019] Loop-equality pin: the aggregate deadline must
     * arm on the SAME injected scheduler the retry sleeps already use. Before
     * the fix, send() left the loop argument off Timer\timeout, so the deadline
     * fell back to React's global loop — a caller driving its own loop (the
     * constructor seam exists for exactly that) could never trip the deadline.
     * Proved by settling the send purely by firing the injected loop's timer
     * while the global loop is never run: a global-loop fallback would leave
     * the recording loop with no timer armed at all (red at the parent).
     */
    public function testDeadlineArmsOnTheInjectedLoopNotTheGlobalOne(): void
    {
        $loop = new RecordingEventLoop();
        $browser = new ScriptedBrowser(static fn (): PromiseInterface => (new Deferred())->promise());

        // Headers timeout of 15 s, aggregate deadline of 0.5 s, scheduler seam set.
        $transport = new BrowserTransport($browser, 15.0, null, 0.5, $loop);

        // A rail that can never answer without the injected scheduler: this
        // request may only settle through the loop the test drives.
        $promise = $transport->send('GET', 'https://rail.example/stall', [], '');

        self::assertSame(
            [0.5],
            $loop->oneShotIntervals,
            'the aggregate deadline timer must arm on the injected loop, not the global one'
        );

        $value = null;
        $error = null;
        $settled = false;
        $promise->then(
            static function ($result) use (&$value, &$settled): void {
                $value = $result;
                $settled = true;
            },
            static function (\Throwable $reason) use (&$error, &$settled): void {
                $error = $reason;
                $settled = true;
            }
        );

        self::assertFalse($settled, 'nothing settles before the deadline timer fires');

        // Drive the injected scheduler exactly as its owner would: the send
        // settles with the aggregate-deadline error without the global loop
        // ever running a tick.
        $loop->fireNextOneShot();

        self::assertTrue($settled, 'firing the injected loop settles the send');
        self::assertNull($value, 'a deadline trip is never a response');
        self::assertInstanceOf(TimeoutException::class, $error);
        self::assertSame(
            BrowserTransport::DEADLINE_LABEL,
            $error->label(),
            'the rejection names the wrapped operation as data, not prose'
        );
        self::assertStringContainsString('exceeded its 0.5-second deadline', $error->getMessage());
        self::assertStringContainsString('Operation "browser request"', $error->getMessage());
        self::assertSame(1, $browser->requestCount(), 'the stalled request reached the rail exactly once');
    }

    /**
     * [findings console-api-040/041/042, step S-api-036 acceptance] The
     * run-level guard: these timing proofs settle via the injected fake clock
     * and scripted rail — never a port bind, a global-loop drive, a
     * wall-clock band or a busy-wait, and above all never a SKIP that hides
     * the law when an ephemeral bind fails. Any residual skip or socket
     * surface in the timing test files fails here, loudly, instead of
     * vanishing from the summary line.
     *
     * Tokens are assembled from fragments so this method's own source never
     * carries the surface it bans.
     */
    public function testTransportTimingHarnessCarriesNoSocketOrSkipSurface(): void
    {
        $banned = [
            'Sock' . 'etServer',
            'Http' . 'Server',
            'markTest' . 'Skipped',
            'Loop::' . 'run',
            'Loop::' . 'addTimer',
            'Loop::' . 'stop',
            'micro' . 'time',
            'hr' . 'time',
            'driveUntil' . 'Armed',
            'WALL_' . 'CLOCK',
        ];

        foreach (
            [
                __DIR__ . '/BrowserTransportDeadlineTest.php',
                __DIR__ . '/RetryAfterTest.php',
            ] as $file
        ) {
            $source = (string) file_get_contents($file);

            foreach ($banned as $token) {
                self::assertStringNotContainsString(
                    $token,
                    $source,
                    basename($file) . ' must stay bind-free, loop-free and skip-free [S-api-036]'
                );
            }
        }
    }

    /**
     * Attach settle capture to a promise without touching any loop: on the
     * scripted rail a promise only settles when a timer fires or a held
     * Deferred resolves, so the state object is the whole story.
     *
     * @param PromiseInterface<mixed> $promise
     */
    private function watch(PromiseInterface $promise): \ArrayObject
    {
        $state = new \ArrayObject(['settled' => false, 'value' => null, 'error' => null]);
        $promise->then(
            static function ($value) use ($state): void {
                $state->exchangeArray(['settled' => true, 'value' => $value, 'error' => null]);
            },
            static function (?\Throwable $reason) use ($state): void {
                $state->exchangeArray(['settled' => true, 'value' => null, 'error' => $reason]);
            }
        );

        return $state;
    }
}
