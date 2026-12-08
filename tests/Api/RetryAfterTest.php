<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Api;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\ApiError;
use Phlix\Console\Api\AuthError;
use Phlix\Console\Api\BrowserTransport;
use Phlix\Console\Api\Transport;
use Phlix\Console\Config\TokenBundle;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use React\EventLoop\Loop;
use React\Http\HttpServer;
use React\Http\Message\Response;
use React\Promise\PromiseInterface;
use React\Socket\SocketServer;

use function React\Promise\resolve;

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

        // The hint is honoured verbatim: 3.0 s, not the 0.25 s default.
        self::assertSame([3.0], $fake->oneShotDelays, 'the Retry-After hint decides the retry delay');
        self::assertSame(1, $hits, 'the retry only starts when its timer fires');

        $fake->fireNextOneShot();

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

        self::assertSame([0.25], $fake->oneShotDelays, 'a missing hint keeps the flat default retry delay');

        $fake->fireNextOneShot();

        $response = $this->await($promise);

        // Retry budget exhausted on an always-429 server: the 429 is handed
        // back verbatim — rate limited is never reported as success.
        self::assertSame(429, $response->getStatusCode());
        self::assertSame(2, $hits);
        self::assertSame([0.25], $fake->oneShotDelays, 'exactly one retry was scheduled');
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
        self::assertSame([], $fake->oneShotDelays, 'a POST 429 arms no retry timer at all');
    }

    // ---- client seam ------------------------------------------------------

    public function testClientSurfacesRateLimitHintOnApiError(): void
    {
        $double = $this->canned(new Response(
            429,
            ['Retry-After' => '7', 'Content-Type' => 'application/json'],
            (string) json_encode(['error' => 'slow down']),
        ));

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
        $double = $this->canned(
            new Response(
                401,
                ['Content-Type' => 'application/json'],
                (string) json_encode(['error' => 'token expired']),
            ),
            new Response(
                429,
                ['Retry-After' => '9', 'Content-Type' => 'application/json'],
                (string) json_encode(['error' => 'too many refreshes']),
            ),
        );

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
     */
    private function driveUntilArmed(FakeClockLoop $fake): void
    {
        $deadline = hrtime(true) + (int) (self::WALL_CLOCK_SECONDS * 1_000_000_000);
        $check = static function () use ($fake, &$check, $deadline): void {
            if ($fake->pendingOneShotCount() > 0 || hrtime(true) > $deadline) {
                Loop::stop();

                return;
            }

            Loop::addTimer(0.01, $check);
        };
        Loop::addTimer(0.01, $check);
        Loop::run();

        self::assertGreaterThan(0, $fake->pendingOneShotCount(), 'the 429 never armed a retry timer');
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
     * A Transport double serving pre-scripted responses (FakeTransport cannot
     * carry custom headers) and recording every request. Responses are handed
     * in at construction and the queue stays private: an object{} shape's
     * properties are read-only to phpstan, so an externally-poked queue would
     * make the double untypeable — the recording reads are all any test needs.
     *
     * @return Transport&object{
     *     requests: list<array{method: string, url: string, headers: array<string, string>, body: string}>
     * }
     */
    private function canned(ResponseInterface ...$responses): Transport
    {
        return new class ($responses) implements Transport {
            /** @var list<ResponseInterface> */
            private array $queue;

            /** @var list<array{method: string, url: string, headers: array<string, string>, body: string}> */
            public array $requests = [];

            /** @param list<ResponseInterface> $responses */
            public function __construct(array $responses)
            {
                $this->queue = $responses;
            }

            /**
             * @param array<string,string> $headers
             * @return PromiseInterface<ResponseInterface>
             */
            public function send(string $method, string $url, array $headers, string $body): PromiseInterface
            {
                $this->requests[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body];
                $response = array_shift($this->queue);
                if (!$response instanceof ResponseInterface) {
                    throw new \LogicException('RetryAfterTest canned transport ran out of responses.');
                }

                return resolve($response);
            }
        };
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
