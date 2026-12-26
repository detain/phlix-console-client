<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Api;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\ApiError;
use Phlix\Console\Api\AuthError;
use Phlix\Console\Api\BrowserTransport;
use Phlix\Console\Api\RetryAfterError;
use Phlix\Console\Config\TokenBundle;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use React\EventLoop\Loop;
use React\Http\HttpServer;
use React\Http\Message\Response;
use React\Promise\PromiseInterface;
use React\Socket\SocketServer;

/**
 * 429 / Retry-After handling [finding phlix-console-api-008].
 *
 * Covers the three laws this fix stands on: the transport honours the
 * server's Retry-After hint on a SLEEP-FREE timer (FakeClockLoop proves the
 * honoured delay verbatim without spending wall clock — the real socket path
 * is driven in short loop bursts until the retry timer lands on the fake),
 * the GET/HEAD-only retry law holds for 429 answers too (a POST earns exactly
 * one attempt), and a retry that is rate-limited again still RESOLVES AS THE
 * 429 — a rate limit is never success. At the client seam, the hint rides the
 * typed ApiError body, and a 429 on the token-refresh call stays backoff
 * pressure instead of being laundered into a dead-session AuthError.
 */
final class RetryAfterTest extends TestCase
{
    private const BASE = 'https://srv.example';
    private const WALL_CLOCK_SECONDS = 5.0;

    private ?SocketServer $socket = null;
    private int $port = 0;

    protected function tearDown(): void
    {
        $this->socket?->close();
        $this->socket = null;
        parent::tearDown();
    }

    // ---- header parser --------------------------------------------------

    public function testParserAcceptsDelaySecondsForm(): void
    {
        self::assertSame(3.0, BrowserTransport::retryAfterSeconds($this->withHeader('Retry-After', '3')));
        self::assertSame(0.0, BrowserTransport::retryAfterSeconds($this->withHeader('Retry-After', '0')));
        self::assertSame(42.0, BrowserTransport::retryAfterSeconds($this->withHeader('Retry-After', ' 42 ')));
    }

    public function testParserRejectsAbsentHeaderAndJunk(): void
    {
        self::assertNull(BrowserTransport::retryAfterSeconds($this->withHeader(null, null)));
        self::assertNull(BrowserTransport::retryAfterSeconds($this->withHeader('Retry-After', 'soon')));
        self::assertNull(BrowserTransport::retryAfterSeconds($this->withHeader('Retry-After', '-5')));
        // Carries a plausible year but is not an IMF-fixdate: the strict
        // format fails and the year-token guard already let it through — the
        // parse, not the guard, must be what rejects it.
        self::assertNull(BrowserTransport::retryAfterSeconds($this->withHeader('Retry-After', 'Mon 1 January 2030')));
    }

    public function testParserReadsFutureHttpDateAgainstTheClock(): void
    {
        $date = (new \DateTimeImmutable('+1 hour'))
            ->setTimezone(new \DateTimeZone('GMT'))
            ->format('D, d M Y H:i:s \G\M\T');

        $seconds = BrowserTransport::retryAfterSeconds($this->withHeader('Retry-After', $date));

        self::assertNotNull($seconds);
        self::assertGreaterThan(3595.0, $seconds);
        self::assertLessThan(3605.0, $seconds);
    }

    public function testParserClampsPastHttpDateToZero(): void
    {
        $date = (new \DateTimeImmutable('-1 hour'))
            ->setTimezone(new \DateTimeZone('GMT'))
            ->format('D, d M Y H:i:s \G\M\T');

        self::assertSame(0.0, BrowserTransport::retryAfterSeconds($this->withHeader('Retry-After', $date)));
    }

    // ---- transport honour -----------------------------------------------

    public function testGet429WaitsTheRetryAfterHintBeforeRetrying(): void
    {
        $hits = 0;
        $this->startServer(static function (ServerRequestInterface $request) use (&$hits): Response {
            $hits++;
            if ($hits === 1) {
                return new Response(429, ['Retry-After' => '3'], (string) json_encode(['error' => 'slow down']));
            }

            return new Response(200, ['Content-Type' => 'application/json'], (string) json_encode(['ok' => true]));
        });

        $fake = new FakeClockLoop();
        $transport = new BrowserTransport(null, 15.0, null, null, $fake);
        $promise = $transport->send('GET', $this->url('/limited'), [], '');

        $this->driveUntilArmed($fake);

        // The hint is honoured verbatim: 3.0 s, not the 0.25 s default. The
        // aggregate deadline now arms on the same injected loop [finding
        // console-api-019], so it leads the arming history.
        self::assertSame([15.0, 3.0], $fake->oneShotDelays, 'the Retry-After hint decides the retry delay');
        self::assertSame(1, $hits, 'the retry only starts when its timer fires');

        $this->fireRetryTimer($fake);

        $response = $this->await($promise);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(2, $hits, 'initial attempt plus exactly one hint-delayed retry');
    }

    public function testGet429WithoutHintFallsBackToTheDefaultDelay(): void
    {
        $hits = 0;
        $this->startServer(static function (ServerRequestInterface $request) use (&$hits): Response {
            $hits++;

            return new Response(429, [], (string) json_encode(['error' => 'slow down']));
        });

        $fake = new FakeClockLoop();
        $transport = new BrowserTransport(null, 15.0, null, null, $fake);
        $promise = $transport->send('GET', $this->url('/limited'), [], '');

        $this->driveUntilArmed($fake);

        self::assertSame([15.0, 0.25], $fake->oneShotDelays, 'a missing hint keeps the flat default retry delay');

        $this->fireRetryTimer($fake);

        $response = $this->await($promise);

        // Retry budget exhausted on an always-429 server: the 429 is handed
        // back verbatim — rate limited is never reported as success.
        self::assertSame(429, $response->getStatusCode());
        self::assertSame(2, $hits);
        self::assertSame([15.0, 0.25], $fake->oneShotDelays, 'one retry scheduled, beside the deadline timer');
    }

    public function testPost429IsNeverRetried(): void
    {
        $hits = 0;
        $this->startServer(static function (ServerRequestInterface $request) use (&$hits): Response {
            $hits++;

            return new Response(429, ['Retry-After' => '3'], (string) json_encode(['error' => 'slow down']));
        });

        $fake = new FakeClockLoop();
        $transport = new BrowserTransport(null, 15.0, null, null, $fake);

        $response = $this->await($transport->send('POST', $this->url('/submit'), [], '{}'));

        self::assertSame(429, $response->getStatusCode());
        self::assertSame(1, $hits, 'POST is non-idempotent: the GET-only retry law holds for 429 too');
        self::assertSame(
            [15.0],
            $fake->oneShotDelays,
            'a POST 429 arms the aggregate deadline and nothing else — no retry timer'
        );
    }

    public function testGiantRetryAfterHintClampsToRemainingBudgetAndSurfacesTyped429(): void
    {
        // [finding console-api-002] A hostile `Retry-After: 999999999` must
        // never arm a ~31-year timer on the shared loop: the hint is clamped
        // to MAX_RETRY_AFTER_SECONDS, the clamped wait no longer fits the
        // 0.5 s budget, and the caller gets the TYPED 429/RetryAfter reason —
        // not the generic deadline timeout, and never a retry request.
        $hits = 0;
        $this->startServer(static function (ServerRequestInterface $request) use (&$hits): Response {
            $hits++;

            return new Response(429, ['Retry-After' => '999999999'], (string) json_encode(['error' => 'slow down']));
        });

        $transport = new BrowserTransport(null, 15.0, null, 0.5);
        $error = $this->awaitError($transport->send('GET', $this->url('/limited'), [], ''));

        self::assertInstanceOf(RetryAfterError::class, $error, 'the 429 arm surfaces a typed reason, not a timeout');
        self::assertSame(429, $error->statusCode);
        self::assertSame(
            BrowserTransport::MAX_RETRY_AFTER_SECONDS,
            $error->body['retry_after_seconds'] ?? null,
            'the hint rides clamped to the ceiling, never the raw 999999999'
        );
        self::assertSame(1, $hits, 'a clamped hint that cannot fit the budget earns no retry request');
    }

    // ---- client seam ------------------------------------------------------

    public function testClientSurfacesRateLimitHintOnApiError(): void
    {
        $double = (new FakeTransport())->json(429, ['error' => 'slow down'], ['Retry-After' => '7']);

        $client = new ApiClient(self::BASE, $double);
        $client->setToken(new TokenBundle('access-1', 'refresh-1'));

        $error = $this->awaitError($client->send('GET', '/api/v1/media'));

        self::assertInstanceOf(ApiError::class, $error);
        self::assertNotInstanceOf(AuthError::class, $error);
        self::assertSame(429, $error->statusCode);
        self::assertSame('slow down', $error->getMessage());
        self::assertSame(7.0, $error->body['retry_after_seconds'] ?? null, 'the server hint rides the typed error');
    }

    public function testRateLimitedTokenRefreshStaysBackoffPressure(): void
    {
        $double = (new FakeTransport())
            ->json(401, ['error' => 'token expired'])
            ->json(429, ['error' => 'too many refreshes'], ['Retry-After' => '9']);

        $client = new ApiClient(self::BASE, $double);
        $client->setToken(new TokenBundle('stale-access', 'refresh-1'));

        $error = $this->awaitError($client->send('GET', '/api/v1/media'));

        self::assertInstanceOf(ApiError::class, $error);
        self::assertNotInstanceOf(AuthError::class, $error, 'a rate-limited refresh must not look like a dead session');
        self::assertSame(429, $error->statusCode);
        self::assertSame(9.0, $error->body['retry_after_seconds'] ?? null);
        self::assertSame('POST', $double->requests[1]['method'] ?? null);
        self::assertStringEndsWith('/api/v1/auth/refresh', $double->requests[1]['url'] ?? '');
        self::assertSame('stale-access', $client->token()?->accessToken, 'a 429 refresh leaves tokens alone');
    }

    // ---- helpers ----------------------------------------------------------

    private function withHeader(?string $name, ?string $value): ResponseInterface
    {
        $headers = $name === null ? [] : [$name => $value];

        return new Response(429, $headers, (string) json_encode(['error' => 'rate limited']));
    }

    /**
     * Run the REAL event loop (single continuous run, exactly how await()
     * drives it) and observe the transport's retry timer landing on the fake
     * clock: the 429 round-trip completes on the wall clock, the delay wait
     * itself never does — the fake holds it for the test to fire.
     *
     * The aggregate deadline is now armed on the same injected loop [finding
     * console-api-019] and is always the first pending one-shot; the helper
     * waits for the retry wait to land BEHIND it, so the second timer is the
     * one the test is actually waiting for.
     */
    private function driveUntilArmed(FakeClockLoop $fake): void
    {
        $deadline = hrtime(true) + (int) (self::WALL_CLOCK_SECONDS * 1_000_000_000);
        $check = static function () use ($fake, &$check, $deadline): void {
            if ($fake->pendingOneShotCount() > 1 || hrtime(true) > $deadline) {
                Loop::stop();

                return;
            }

            Loop::addTimer(0.01, $check);
        };
        Loop::addTimer(0.01, $check);
        Loop::run();

        self::assertGreaterThan(1, $fake->pendingOneShotCount(), 'the 429 never armed a retry behind the deadline');
    }

    /**
     * Fire the retry wait rather than the deadline: with the aggregate
     * deadline armed on the injected loop too [finding console-api-019], the
     * fake's earliest pending one-shot is the deadline — the retry is the
     * timer that follows it.
     */
    private function fireRetryTimer(FakeClockLoop $fake): void
    {
        $retry = $fake->pendingOneShots[1] ?? null;
        self::assertNotNull($retry, 'no retry timer armed behind the deadline timer');
        array_splice($fake->pendingOneShots, 1, 1);

        ($retry->getCallback())($retry);
    }

    /**
     * @param \Closure(ServerRequestInterface): Response $handler
     */
    private function startServer(\Closure $handler): void
    {
        $server = new HttpServer($handler);
        $this->socket = new SocketServer('127.0.0.1:0');
        $server->listen($this->socket);
        $this->port = (int) parse_url((string) $this->socket->getAddress(), PHP_URL_PORT);
    }

    private function url(string $path): string
    {
        return "http://127.0.0.1:{$this->port}{$path}";
    }

    /**
     * @param PromiseInterface<mixed> $promise
     */
    private function await(PromiseInterface $promise, float $timeout = 5.0): mixed
    {
        $state = ['done' => false, 'value' => null, 'error' => null];
        $promise->then(
            function ($value) use (&$state): void {
                $state['value'] = $value;
                $state['done'] = true;
                Loop::stop();
            },
            function ($error) use (&$state): void {
                $state['error'] = $error;
                $state['done'] = true;
                Loop::stop();
            },
        );

        if (!$state['done']) {
            $timer = Loop::addTimer($timeout, static fn () => Loop::stop());
            Loop::run();
            Loop::cancelTimer($timer);
        }

        if ($state['error'] !== null) {
            throw $state['error'];
        }

        self::assertTrue($state['done'], 'promise did not settle within the timeout');

        return $state['value'];
    }

    private function awaitError(PromiseInterface $promise): \Throwable
    {
        try {
            $this->await($promise);
        } catch (\Throwable $e) {
            return $e;
        }

        self::fail('Expected the promise to reject, but it resolved.');
    }
}
