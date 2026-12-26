<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Api;

use Phlix\Console\Api\BrowserTransport;
use Phlix\Console\Api\NetworkError;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use React\EventLoop\Loop;
use React\EventLoop\TimerInterface;
use React\Http\Browser;
use React\Http\HttpServer;
use React\Http\Message\Response;
use React\Promise\PromiseInterface;
use React\Socket\Connector;
use React\Socket\ConnectorInterface;
use React\Socket\SocketServer;
use React\Stream\ThroughStream;

/**
 * Exercises the real ReactPHP-backed transport against an ephemeral
 * 127.0.0.1 server — no external network, but the genuine HTTP path.
 */
final class BrowserTransportTest extends \PHPUnit\Framework\TestCase
{
    /** Bytes past {@see BrowserTransport::MAX_RESPONSE_BYTES} the fixtures send. */
    private const OVER_CAP_BYTES = 11 * 1024 * 1024;

    /** Chunk size the streamed over-cap fixture drips. */
    private const STREAM_CHUNK_BYTES = 1024 * 1024;

    private ?SocketServer $socket = null;
    private int $port = 0;

    /**
     * Timers armed by the oversized-stream fixture. React's loop is a
     * process-wide singleton, so every one is cancelled in tearDown — a leaked
     * periodic timer would keep writing into whichever test runs next.
     *
     * @var list<TimerInterface>
     */
    private array $timers = [];

    protected function tearDown(): void
    {
        foreach ($this->timers as $timer) {
            Loop::cancelTimer($timer);
        }
        $this->timers = [];
        $this->socket?->close();
        $this->socket = null;
        parent::tearDown();
    }

    public function testResolvesOnSuccess(): void
    {
        $this->startServer();
        $transport = new BrowserTransport();

        $response = $this->await($transport->send('GET', $this->url('/ok'), [], ''));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['hello' => 'world'], json_decode((string) $response->getBody(), true));
    }

    public function testResolvesRatherThanRejectsOnErrorStatus(): void
    {
        // The contract the ApiClient relies on: a 5xx must RESOLVE (so the
        // client can read the status), not reject the promise.
        $this->startServer();
        $transport = new BrowserTransport();

        $response = $this->await($transport->send('GET', $this->url('/boom'), [], ''));

        self::assertSame(500, $response->getStatusCode());
    }

    public function testForwardsMethodHeadersAndBody(): void
    {
        $seen = [];
        $this->startServer($seen);
        $transport = new BrowserTransport();

        $response = $this->await($transport->send(
            'POST',
            $this->url('/echo'),
            ['X-Token' => 'abc', 'Content-Type' => 'application/json'],
            '{"k":"v"}',
        ));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('POST', $seen['method'] ?? null);
        self::assertSame('abc', $seen['x-token'] ?? null);
        self::assertSame('{"k":"v"}', $seen['body'] ?? null);
    }

    public function testPostWithServerErrorIsAttemptedExactlyOnce(): void
    {
        // POST should not be retried (non-idempotent), even on error status.
        // withRejectErrorResponse(false) means 5xx resolves, it does not reject.
        $requestCount = 0;
        $this->startServerWithCounter($requestCount);
        $transport = new BrowserTransport();

        $response = $this->await($transport->send('POST', $this->url('/fail'), [], ''));

        self::assertSame(500, $response->getStatusCode());
        self::assertSame(1, $requestCount, 'POST with server error should be attempted exactly once');
    }

    public function testGetWithServerErrorIsAttemptedExactlyOnce(): void
    {
        // GET with HTTP 500 should not be retried - a status is not a transport error.
        // withRejectErrorResponse(false) means 5xx resolves, it does not reject.
        $requestCount = 0;
        $this->startServerWithCounter($requestCount);
        $transport = new BrowserTransport();

        $response = $this->await($transport->send('GET', $this->url('/fail'), [], ''));

        self::assertSame(500, $response->getStatusCode());
        self::assertSame(1, $requestCount, 'GET returning HTTP 500 should be attempted exactly once');
    }

    /**
     * GET with a genuine transport error must EXECUTE the retry arm: with
     * MAX_RETRIES=1 the total is the initial attempt plus one retry = exactly
     * 2 connection attempts.
     *
     * The fixture is a bind-then-close loopback port: binding reserves an
     * ephemeral 127.0.0.1 port, closing the listener frees it, and the kernel
     * refuses every connect to a closed loopback port IMMEDIATELY
     * (ECONNREFUSED) — no timeout, no external network, no environment
     * sensitivity. Attempts are counted exactly by wrapping the real
     * Connector in the Browser we inject into the transport, so this asserts
     * the attempt count rather than merely the eventual exception.
     */
    public function testGetWithConnectionErrorIsAttemptedExactlyTwice(): void
    {
        $port = $this->bindThenClosePort();
        $connector = $this->countingConnector();
        $transport = new BrowserTransport(new Browser($connector));

        $error = null;
        try {
            $this->await($transport->send('GET', "http://127.0.0.1:{$port}/", [], ''));
        } catch (\Throwable $e) {
            $error = $e;
        }

        self::assertInstanceOf(\RuntimeException::class, $error, 'GET against a refused port must reject');
        self::assertStringContainsString('Connection refused', $error->getMessage());
        self::assertSame(2, $connector->attempts, 'GET is idempotent: initial attempt plus exactly one retry');
    }

    /**
     * POST with a genuine transport error must NOT retry: POST is not
     * idempotent, so a second submission must be impossible even on failure —
     * exactly 1 connection attempt. Same bind-then-close loopback fixture as
     * the GET arm.
     */
    public function testPostWithConnectionErrorIsAttemptedExactlyOnce(): void
    {
        $port = $this->bindThenClosePort();
        $connector = $this->countingConnector();
        $transport = new BrowserTransport(new Browser($connector));

        $error = null;
        try {
            $this->await($transport->send('POST', "http://127.0.0.1:{$port}/", [], ''));
        } catch (\Throwable $e) {
            $error = $e;
        }

        self::assertInstanceOf(\RuntimeException::class, $error, 'POST against a refused port must reject');
        self::assertStringContainsString('Connection refused', $error->getMessage());
        self::assertSame(1, $connector->attempts, 'POST is non-idempotent: exactly one attempt, never retried');
    }

    /**
     * [finding console-api-001] An over-cap declared Content-Length is refused
     * AT THE HEADERS: react/http compares the known body size against the
     * buffer cap before it accumulates a single byte, so a hostile or
     * misbehaving trusted-tier server announcing an 11 MiB answer costs the TUI
     * one connect and zero body bytes — the OOM the finding named is gone. The
     * rejection is the typed {@see NetworkError} family the screens' error arms
     * classify (raw \OverflowException rides `previous` to the log, never into
     * the UI), and because a retry would re-download the same oversized answer
     * the request is dialed EXACTLY ONCE even though GET is idempotent.
     *
     * Red at the parent commit: there was no cap, so the stalled 11 MiB answer
     * sat on the 15 s header timeout and this harness gave up at 5 s without
     * ever settling.
     */
    public function testOverCapDeclaredContentLengthRefusesAtTheHeadersOnce(): void
    {
        $requests = 0;
        $this->startOversizedLengthServer($requests);
        $connector = $this->countingConnector();
        $transport = new BrowserTransport(new Browser($connector));

        $error = null;
        $start = microtime(true);
        try {
            $this->await($transport->send('GET', $this->url('/huge'), [], ''));
        } catch (\Throwable $e) {
            $error = $e;
        }
        $elapsed = microtime(true) - $start;

        self::assertInstanceOf(NetworkError::class, $error, 'an over-cap body must reject with the typed error');
        self::assertSame(
            \Phlix\Console\I18n\Lang::t('errors.network'),
            $error->getMessage(),
            'the user-facing half is the curated network sentence',
        );
        self::assertSame(0, $error->statusCode, 'no HTTP answer reached the caller');
        self::assertInstanceOf(
            \OverflowException::class,
            $error->getPrevious(),
            'the size diagnostic rides the previous chain',
        );
        self::assertSame(1, $requests, 'a header refusal is final: the oversized answer is never re-dialed');
        self::assertSame(1, $connector->attempts, 'exactly one connect for the refused answer');
        self::assertLessThan(5.0, $elapsed, 'refused at the headers, not by a timeout');
    }

    /**
     * [finding console-api-001] The streamed arm: a server with nothing to
     * declare rides chunked transfer-encoding, so the bounded buffer is the
     * only guard left. The cap is crossed mid-stream, the promise rejects with
     * the same typed {@see NetworkError}, and the socket is closed rather than
     * drained into one string cast.
     *
     * Red at the parent commit: under react/http's own undocumented 16 MiB
     * default the 11 MiB body simply RESOLVED, whole, in memory.
     */
    public function testOverCapStreamedBodyRejectsWithTypedNetworkError(): void
    {
        $requests = 0;
        $this->startOversizedStreamServer($requests);
        $connector = $this->countingConnector();
        $transport = new BrowserTransport(new Browser($connector));

        $error = null;
        $start = microtime(true);
        try {
            $this->await($transport->send('GET', $this->url('/stream'), [], ''));
        } catch (\Throwable $e) {
            $error = $e;
        }
        $elapsed = microtime(true) - $start;

        self::assertInstanceOf(NetworkError::class, $error, 'an over-cap streamed body must reject, not resolve');
        self::assertSame(0, $error->statusCode);
        self::assertInstanceOf(\OverflowException::class, $error->getPrevious());
        self::assertSame(1, $requests, 'the truncated stream is never re-fetched');
        self::assertSame(1, $connector->attempts);
        self::assertLessThan(5.0, $elapsed, 'the buffer trips at the cap, not at the deadline');
    }

    /**
     * Bind an ephemeral 127.0.0.1 listener, then close it. The freed port
     * refuses connects at the kernel level instantly — the deterministic
     * transport error the retry-coverage arms need, replacing the old
     * non-routable-IP approach that was skipped as environment-sensitive.
     */
    private function bindThenClosePort(): int
    {
        $socket = new SocketServer('127.0.0.1:0');
        $port = (int) parse_url((string) $socket->getAddress(), PHP_URL_PORT);
        $socket->close();

        return $port;
    }

    /**
     * A real React\Socket Connector that counts every connect() call, so a
     * test can assert BrowserTransport's exact number of transport attempts.
     *
     * @return ConnectorInterface&object{attempts: int}
     */
    private function countingConnector(): ConnectorInterface
    {
        return new class implements ConnectorInterface {
            public int $attempts = 0;

            private Connector $inner;

            public function __construct()
            {
                $this->inner = new Connector();
            }

            public function connect($uri): PromiseInterface
            {
                $this->attempts++;

                return $this->inner->connect($uri);
            }
        };
    }

    /**
     * A 200 that DECLARES {@see self::OVER_CAP_BYTES} bytes of JSON and then
     * stalls the body forever. The whole point of the fixture is that the
     * declared size alone must trip the cap: nothing is ever written, so a
     * transport that only guarded the accumulated buffer would sit here until
     * its deadline, and the test's own elapsed assertion names the difference.
     */
    private function startOversizedLengthServer(int &$requests): void
    {
        $server = new HttpServer(function () use (&$requests): Response {
            $requests++;

            return new Response(
                200,
                ['Content-Type' => 'application/json', 'Content-Length' => (string) self::OVER_CAP_BYTES],
                new ThroughStream(),
            );
        });

        $this->mount($server);
    }

    /**
     * A 200 that streams chunked JSON past the cap: no Content-Length to
     * refuse, so only the bounded accumulation buffer can catch it. Chunks ride
     * a periodic timer (not a synchronous write loop) so the client gets to
     * read between them and the shared loop can settle the rejection; the timer
     * stands the moment the refused body closes.
     */
    private function startOversizedStreamServer(int &$requests): void
    {
        $server = new HttpServer(function (ServerRequestInterface $request) use (&$requests): Response {
            $requests++;
            $body = new ThroughStream();
            $chunk = str_repeat('x', self::STREAM_CHUNK_BYTES);
            $remaining = self::OVER_CAP_BYTES;

            $timer = Loop::addPeriodicTimer(0.001, function () use ($body, $chunk, &$remaining, &$timer): void {
                if (!$body->isReadable()) {
                    Loop::cancelTimer($timer);

                    return;
                }
                if ($remaining <= 0) {
                    $body->end();
                    Loop::cancelTimer($timer);

                    return;
                }
                $body->write($chunk);
                $remaining -= strlen($chunk);
            });
            $this->timers[] = $timer;

            return new Response(200, ['Content-Type' => 'application/json'], $body);
        });

        $this->mount($server);
    }

    /** Bind the server on an ephemeral loopback port and record its port. */
    private function mount(HttpServer $server): void
    {
        $this->socket = new SocketServer('127.0.0.1:0');
        $server->listen($this->socket);
        $this->port = (int) parse_url((string) $this->socket->getAddress(), PHP_URL_PORT);
    }

    /** @param array<string,string> $seen */
    private function startServer(array &$seen = []): void
    {
        $server = new HttpServer(static function (ServerRequestInterface $request) use (&$seen): Response {
            $seen['method'] = $request->getMethod();
            $seen['body'] = (string) $request->getBody();
            foreach ($request->getHeaders() as $name => $values) {
                $seen[strtolower($name)] = implode(',', $values);
            }

            return match ($request->getUri()->getPath()) {
                '/ok'   => new Response(200, ['Content-Type' => 'application/json'], (string) json_encode(['hello' => 'world'])),
                '/echo' => new Response(200, ['Content-Type' => 'application/json'], (string) json_encode(['ok' => true])),
                default => new Response(500, ['Content-Type' => 'application/json'], (string) json_encode(['error' => 'boom'])),
            };
        });

        $this->socket = new SocketServer('127.0.0.1:0');
        $server->listen($this->socket);
        $this->port = (int) parse_url((string) $this->socket->getAddress(), PHP_URL_PORT);
    }

    private function startServerWithCounter(int &$requestCount): void
    {
        $server = new HttpServer(static function (ServerRequestInterface $request) use (&$requestCount): Response {
            $requestCount++;

            return match ($request->getUri()->getPath()) {
                '/ok'   => new Response(200, ['Content-Type' => 'application/json'], (string) json_encode(['hello' => 'world'])),
                '/echo' => new Response(200, ['Content-Type' => 'application/json'], (string) json_encode(['ok' => true])),
                default => new Response(500, ['Content-Type' => 'application/json'], (string) json_encode(['error' => 'boom'])),
            };
        });

        $this->socket = new SocketServer('127.0.0.1:0');
        $server->listen($this->socket);
        $this->port = (int) parse_url((string) $this->socket->getAddress(), PHP_URL_PORT);
    }

    private function url(string $path): string
    {
        return "http://127.0.0.1:{$this->port}{$path}";
    }

    /**
     * @param PromiseInterface<ResponseInterface> $promise
     */
    private function await(PromiseInterface $promise, float $timeout = 5.0): ResponseInterface
    {
        $settled = null;
        $error = null;
        $promise->then(
            function ($value) use (&$settled): void {
                $settled = $value;
                Loop::stop();
            },
            function ($reason) use (&$error): void {
                $error = $reason;
                Loop::stop();
            },
        );

        $timer = Loop::addTimer($timeout, static fn () => Loop::stop());
        Loop::run();
        Loop::cancelTimer($timer);

        if ($error !== null) {
            throw $error;
        }
        self::assertInstanceOf(ResponseInterface::class, $settled, 'transport did not settle in time');

        return $settled;
    }
}
