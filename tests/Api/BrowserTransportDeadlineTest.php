<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Api;

use Phlix\Console\Api\BrowserTransport;
use Phlix\Console\Api\RetryAfterError;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use React\EventLoop\Loop;
use React\Http\HttpServer;
use React\Http\Message\Response;
use React\Promise\PromiseInterface;
use React\Socket\SocketServer;
use React\Stream\ThroughStream;
use SugarCraft\Async\TimeoutException;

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
 */
final class BrowserTransportDeadlineTest extends TestCase
{
    /** @var list<\React\Socket\SocketServer> */
    private array $sockets = [];

    protected function tearDown(): void
    {
        foreach ($this->sockets as $socket) {
            $socket->close();
        }
        $this->sockets = [];
    }

    public function testStalledResponseBodyHitsAggregateDeadlineNotHeadersTimeout(): void
    {
        $port = $this->serveStalledBody();

        // Headers timeout of 15s must NEVER be what ends this request; the
        // 0.5s aggregate deadline must.
        $transport = new BrowserTransport(null, 15.0, null, 0.5);
        [$value, $error, $elapsed] = $this->awaitSettled(
            $transport->send('GET', "http://127.0.0.1:{$port}/stall", [], '')
        );

        self::assertNull($value, 'a stalled body must never resolve the request');
        self::assertInstanceOf(TimeoutException::class, $error);
        self::assertSame(
            BrowserTransport::DEADLINE_LABEL,
            $error->label(),
            'the rejection names the wrapped operation as data, not prose'
        );
        self::assertStringContainsString('exceeded its 0.5-second deadline', $error->getMessage());
        self::assertStringContainsString('Operation "browser request"', $error->getMessage());
        self::assertGreaterThanOrEqual(0.2, $elapsed, 'harness fired too early to count');
        self::assertLessThan(5.0, $elapsed, 'the stalled socket must be torn down, not awaited');
    }

    public function testDeadlineCountsAcrossRedirectHops(): void
    {
        $port = $this->serveHopThenStall();

        $transport = new BrowserTransport(null, 15.0, null, 0.5);
        [$value, $error, $elapsed] = $this->awaitSettled(
            $transport->send('GET', "http://127.0.0.1:{$port}/a", [], '')
        );

        self::assertNull($value, 'the second hop must not resolve past the deadline');
        self::assertInstanceOf(TimeoutException::class, $error);
        self::assertSame(
            BrowserTransport::DEADLINE_LABEL,
            $error->label(),
            'the rejection names the wrapped operation as data, not prose'
        );
        self::assertStringContainsString('exceeded its 0.5-second deadline', $error->getMessage());
        self::assertStringContainsString('Operation "browser request"', $error->getMessage());
        self::assertLessThan(5.0, $elapsed, 'aggregate budget counts from request start');
    }

    /**
     * [finding console-api-002] The loop-repro for the ghost-retry law: an
     * always-429 server answers with a 3 s hint inside a 0.5 s budget. The
     * caller settles immediately (typed 429 — the hint cannot fit the
     * remaining budget, so no retry timer is armed at all), and driving the
     * loop well past that settle must never produce a second request.
     */
    public function testCallerSettledAtDeadlineEmitsNoGhostRetry(): void
    {
        $hits = 0;
        // The hint (1 s) lands OUTSIDE the 0.5 s budget but INSIDE the drive
        // window below: before this fix the caller was rejected at 0.5 s and
        // the queued retry still fired at 1 s.
        $port = $this->serveRateLimited(1, $hits);

        $transport = new BrowserTransport(null, 15.0, null, 0.5);
        [$value, $error, $elapsed] = $this->awaitSettledThenDrive(
            $transport->send('GET', "http://127.0.0.1:{$port}/limited", [], ''),
            1.5
        );

        self::assertNull($value, 'a rate limit inside the budget is never success');
        self::assertInstanceOf(RetryAfterError::class, $error, 'the typed 429 survives the deadline race');
        self::assertSame(429, $error->statusCode);
        self::assertLessThan(5.0, $elapsed, 'the caller is answered at once, not at the hint horizon');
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
        $port = $this->serveRateLimited(1, $hits);

        $transport = new BrowserTransport(null, 15.0, null, 10.0);
        $promise = $transport->send('GET', "http://127.0.0.1:{$port}/limited", [], '');

        $state = ['settled' => false];
        $promise->then(
            static function () use (&$state): void {
                $state['settled'] = true;
                Loop::stop();
            },
            static function () use (&$state): void {
                $state['settled'] = true;
                Loop::stop();
            }
        );

        // Let the 429 land and the 1 s retry wait arm, then cancel as a
        // tearing-down caller would.
        $marker = Loop::addTimer(0.3, static function (): void {
            Loop::stop();
        });
        Loop::run();
        Loop::cancelTimer($marker);

        self::assertFalse($state['settled'], 'the 1 s hint fits the 10 s budget: the wait is still pending');
        self::assertSame(1, $hits, 'the initial 429 landed');

        $promise->cancel();

        // Drive past the hint horizon: the abandoned wait settles the chain
        // without ever issuing the queued request.
        $guard = Loop::addTimer(1.5, static function (): void {
            Loop::stop();
        });
        Loop::run();
        Loop::cancelTimer($guard);

        self::assertSame(1, $hits, 'a cancelled send never fires its queued retry');
        self::assertTrue($state['settled'], 'the abandoned wait settles the cancelled chain, leaving no timer behind');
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

        // Headers timeout of 15 s, aggregate deadline of 0.5 s, scheduler seam set.
        $transport = new BrowserTransport(null, 15.0, null, 0.5, $loop);

        // A rail that can never answer without the global loop running: this
        // request may only settle through the injected scheduler.
        $promise = $transport->send('GET', 'http://127.0.0.1:1/stall', [], '');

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
    }

    /** Serve 200 with a declared Content-Length whose body stream never emits. */
    private function serveStalledBody(): int
    {
        $server = new HttpServer(function (): Response {
            $stalled = new ThroughStream();
            return new Response(200, ['Content-Length' => '1024'], $stalled);
        });

        return $this->mount($server);
    }

    /**
     * Always-429 server carrying a `Retry-After: $hintSeconds` delay-seconds
     * hint; counts every request into $hits so a ghost retry is observable.
     */
    private function serveRateLimited(int $hintSeconds, int &$hits): int
    {
        $server = new HttpServer(static function () use ($hintSeconds, &$hits): Response {
            $hits++;

            return new Response(429, ['Retry-After' => (string) $hintSeconds], '{"error":"slow down"}');
        });

        return $this->mount($server);
    }

    /** Serve /a -> 302 /b, then /b stalls its body. */
    private function serveHopThenStall(): int
    {
        $server = new HttpServer(function (\Psr\Http\Message\ServerRequestInterface $request): Response {
            if ($request->getUri()->getPath() === '/a') {
                return new Response(302, ['Location' => '/b']);
            }
            $stalled = new ThroughStream();
            return new Response(200, ['Content-Length' => '1024'], $stalled);
        });

        return $this->mount($server);
    }

    private function mount(\React\Http\HttpServer $server): int
    {
        $socket = new \React\Socket\SocketServer('127.0.0.1:0');
        $this->sockets[] = $socket;
        $server->listen($socket);

        $port = (int) (explode(':', (string) $socket->getAddress())[2] ?? '0');
        if ($port <= 0) {
            self::markTestSkipped('could not bind an ephemeral loopback port');
        }

        return $port;
    }

    /**
     * Drive the loop until the promise settles (or a generous harness timer
     * trips). Returns [value, error, elapsedSeconds].
     *
     * @return array{0: mixed, 1: ?\Throwable, 2: float}
     */
    private function awaitSettled(PromiseInterface $promise): array
    {
        $value = null;
        $error = null;
        $done = false;
        $start = microtime(true);

        $promise->then(
            static function ($result) use (&$value, &$done): void {
                $value = $result;
                $done = true;
                Loop::stop();
            },
            static function (\Throwable $reason) use (&$error, &$done): void {
                $error = $reason;
                $done = true;
                Loop::stop();
            }
        );

        $guard = Loop::addTimer(10.0, static function () use (&$done): void {
            $done = true;
            Loop::stop();
        });
        Loop::run();
        Loop::cancelTimer($guard);

        self::assertTrue($done, 'deadline never settled the request and the harness guard tripped');

        return [$value, $error, microtime(true) - $start];
    }

    /**
     * Like awaitSettled(), but after the promise settles the loop keeps
     * running for another $extraSeconds. That is the ghost-retry probe: a
     * retry armed after the caller was already answered fires inside this
     * window, and the request counter the test holds proves whether it did.
     *
     * @return array{0: mixed, 1: ?\Throwable, 2: float}
     */
    private function awaitSettledThenDrive(PromiseInterface $promise, float $extraSeconds): array
    {
        $value = null;
        $error = null;
        $done = false;
        $start = microtime(true);

        $promise->then(
            static function ($result) use (&$value, &$done): void {
                $value = $result;
                $done = true;
                Loop::stop();
            },
            static function (\Throwable $reason) use (&$error, &$done): void {
                $error = $reason;
                $done = true;
                Loop::stop();
            }
        );

        $guard = Loop::addTimer(10.0, static function (): void {
            Loop::stop();
        });
        Loop::run();
        Loop::cancelTimer($guard);

        self::assertTrue($done, 'deadline never settled the request and the harness guard tripped');
        $elapsed = microtime(true) - $start;

        // Settle observed; now keep the loop alive so any queued ghost retry
        // gets its chance to run.
        $ghost = Loop::addTimer($extraSeconds, static function (): void {
            Loop::stop();
        });
        Loop::run();
        Loop::cancelTimer($ghost);

        return [$value, $error, $elapsed];
    }
}
