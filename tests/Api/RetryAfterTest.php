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
use React\Http\Message\Response;
use React\Promise\Deferred;
use React\Promise\PromiseInterface;

use function React\Promise\resolve;

/**
 * 429 / Retry-After handling [finding phlix-console-api-008].
 *
 * Covers the three laws this fix stands on: the transport honours the
 * server's Retry-After hint on a SLEEP-FREE timer, the GET/HEAD-only retry
 * law holds for 429 answers too (a POST earns exactly one attempt), and a
 * retry that is rate-limited again still RESOLVES AS THE 429 — a rate limit
 * is never success. At the client seam, the hint rides the typed ApiError
 * body, and a 429 on the token-refresh call stays backoff pressure instead
 * of being laundered into a dead-session AuthError.
 *
 * [findings console-api-040/041/042, step S-api-036] The transport-honour
 * proofs settle entirely through the injected {@see FakeClockLoop} and a
 * {@see ScriptedBrowser} rail: the 429 lands on a Deferred the test holds,
 * the honoured delay is read verbatim off the fake's arming history, and the
 * retry fires when the test says so. The old harness drove the REAL loop in
 * 0.01 s bursts until the retry timer landed on the fake and gave up on a
 * five-second wall-clock budget — busy-wait timing, plus a bind the
 * run-level guard in {@see BrowserTransportDeadlineTest} now bans outright
 * for these files. The client-seam arm never touched a socket and stays on
 * {@see FakeTransport}.
 */
final class RetryAfterTest extends TestCase
{
    private const BASE = 'https://srv.example';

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
        $first = new Deferred();
        $browser = new ScriptedBrowser(
            static function (array $request) use (&$hits, $first): PromiseInterface {
                $hits++;
                if ($hits === 1) {
                    return $first->promise();
                }

                return resolve(new Response(200, ['Content-Type' => 'application/json'], '{"ok":true}'));
            }
        );

        $fake = new FakeClockLoop();
        $transport = new BrowserTransport($browser, 15.0, null, null, $fake);
        $state = $this->watch($transport->send('GET', self::BASE . '/limited', [], ''));

        self::assertSame([15.0], $fake->oneShotDelays, 'the deadline is the only timer until the 429 lands');

        $first->resolve(new Response(429, ['Retry-After' => '3'], '{"error":"slow down"}'));

        // The hint is honoured verbatim: 3.0 s, not the 0.25 s default. The
        // aggregate deadline now arms on the same injected loop [finding
        // console-api-019], so it leads the arming history.
        self::assertSame([15.0, 3.0], $fake->oneShotDelays, 'the Retry-After hint decides the retry delay');
        self::assertSame(1, $hits, 'the retry only starts when its timer fires');
        self::assertFalse($state['settled'], 'the hint wait is held by the fake clock, not the wall clock');

        $this->fireRetryTimer($fake);

        self::assertTrue($state['settled'], 'firing the retry timer settles the send');
        self::assertSame(200, $state['value']->getStatusCode());
        self::assertSame(2, $hits, 'initial attempt plus exactly one hint-delayed retry');
        self::assertSame([15.0], $fake->cancelledDelays, 'the settled answer releases the deadline timer');
        self::assertSame(0, $fake->pendingOneShotCount(), 'the chain leaves no timer armed');
    }

    public function testGet429WithoutHintFallsBackToTheDefaultDelay(): void
    {
        $hits = 0;
        $first = new Deferred();
        $browser = new ScriptedBrowser(
            static function (array $request) use (&$hits, $first): PromiseInterface {
                $hits++;
                if ($hits === 1) {
                    return $first->promise();
                }

                return resolve(new Response(429, [], '{"error":"slow down"}'));
            }
        );

        $fake = new FakeClockLoop();
        $transport = new BrowserTransport($browser, 15.0, null, null, $fake);
        $state = $this->watch($transport->send('GET', self::BASE . '/limited', [], ''));

        $first->resolve(new Response(429, [], '{"error":"slow down"}'));

        self::assertSame([15.0, 0.25], $fake->oneShotDelays, 'a missing hint keeps the flat default retry delay');

        $this->fireRetryTimer($fake);

        // Retry budget exhausted on an always-429 rail: the 429 is handed
        // back verbatim — rate limited is never reported as success.
        self::assertTrue($state['settled']);
        self::assertSame(429, $state['value']->getStatusCode());
        self::assertSame(2, $hits);
        self::assertSame([15.0, 0.25], $fake->oneShotDelays, 'one retry scheduled, beside the deadline timer');
    }

    public function testPost429IsNeverRetried(): void
    {
        $hits = 0;
        $browser = new ScriptedBrowser(
            static function (array $request) use (&$hits): PromiseInterface {
                $hits++;

                return resolve(new Response(429, ['Retry-After' => '3'], '{"error":"slow down"}'));
            }
        );

        $fake = new FakeClockLoop();
        $transport = new BrowserTransport($browser, 15.0, null, null, $fake);
        $state = $this->watch($transport->send('POST', self::BASE . '/submit', [], '{}'));

        self::assertSame(429, $state['value']->getStatusCode());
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
        // budget, and the caller gets the TYPED 429/RetryAfter reason —
        // not the generic deadline timeout, and never a retry request. On the
        // fake clock the race the old wall-clock harness could not rule out
        // is structural: the deadline timer is never fired, so the typed 429
        // is the ONLY answer this rail can ever produce.
        $hits = 0;
        $browser = new ScriptedBrowser(
            static function (array $request) use (&$hits): PromiseInterface {
                $hits++;

                return resolve(new Response(429, ['Retry-After' => '999999999'], '{"error":"slow down"}'));
            }
        );

        $fake = new FakeClockLoop();
        $transport = new BrowserTransport($browser, 15.0, null, 10.0, $fake);
        $state = $this->watch($transport->send('GET', self::BASE . '/limited', [], ''));

        self::assertInstanceOf(RetryAfterError::class, $state['error'], 'the 429 arm surfaces a typed reason, not a timeout');
        self::assertSame(429, $state['error']->statusCode);
        self::assertSame(
            BrowserTransport::MAX_RETRY_AFTER_SECONDS,
            $state['error']->body['retry_after_seconds'] ?? null,
            'the hint rides clamped to the ceiling, never the raw 999999999'
        );
        self::assertSame(1, $hits, 'a clamped hint that cannot fit the budget earns no retry request');
        self::assertSame(
            [10.0],
            $fake->oneShotDelays,
            'the un-fittable clamped wait arms no retry timer at all'
        );
    }

    // ---- client seam ------------------------------------------------------

    public function testClientSurfacesRateLimitHintOnApiError(): void
    {
        $double = (new FakeTransport())->json(429, ['error' => 'slow down'], ['Retry-After' => '7']);

        $client = new ApiClient(self::BASE, $double);
        $client->setToken(new TokenBundle('access-1', 'refresh-1'));

        $state = $this->watch($client->send('GET', '/api/v1/media'));

        self::assertTrue($state['settled'], 'the scripted rail answers without any scheduler at all');
        self::assertInstanceOf(ApiError::class, $state['error']);
        self::assertNotInstanceOf(AuthError::class, $state['error']);
        self::assertSame(429, $state['error']->statusCode);
        self::assertSame('slow down', $state['error']->getMessage());
        self::assertSame(7.0, $state['error']->body['retry_after_seconds'] ?? null, 'the server hint rides the typed error');
    }

    public function testRateLimitedTokenRefreshStaysBackoffPressure(): void
    {
        $double = (new FakeTransport())
            ->json(401, ['error' => 'token expired'])
            ->json(429, ['error' => 'too many refreshes'], ['Retry-After' => '9']);

        $client = new ApiClient(self::BASE, $double);
        $client->setToken(new TokenBundle('stale-access', 'refresh-1'));

        $state = $this->watch($client->send('GET', '/api/v1/media'));

        self::assertTrue($state['settled']);
        self::assertInstanceOf(ApiError::class, $state['error']);
        self::assertNotInstanceOf(AuthError::class, $state['error'], 'a rate-limited refresh must not look like a dead session');
        self::assertSame(429, $state['error']->statusCode);
        self::assertSame(9.0, $state['error']->body['retry_after_seconds'] ?? null);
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
