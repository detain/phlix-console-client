<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Api;

use Phlix\Console\Api\BrowserTransport;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use React\EventLoop\Loop;
use React\Http\HttpServer;
use React\Http\Message\Response;
use React\Promise\PromiseInterface;
use React\Promise\Timer\TimeoutException;
use React\Socket\SocketServer;
use React\Stream\ThroughStream;

/**
 * S-api-04 / finding api-024: react/http's withTimeout arms a per-message
 * HEADERS timer only — a response whose body stalls forever never ends, and
 * the redirect chain could multiply the per-hop budget. The transport now
 * wraps the whole followRedirects chain in a React\Promise\Timer\timeout:
 * one aggregate deadline across every hop, retry and delay; when it fires
 * the timeout cancels the pending request, tearing the stalled socket down.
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
        self::assertStringContainsString('Timed out after 0.5', $error->getMessage());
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
        self::assertStringContainsString('Timed out after 0.5', $error->getMessage());
        self::assertLessThan(5.0, $elapsed, 'aggregate budget counts from request start');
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
}
