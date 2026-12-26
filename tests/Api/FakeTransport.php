<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Api;

use Phlix\Console\Api\Transport;
use Psr\Http\Message\ResponseInterface;
use React\Http\Message\Response;
use React\Promise\Deferred;
use React\Promise\PromiseInterface;

use function React\Promise\reject;
use function React\Promise\resolve;

/**
 * A scripted {@see Transport} for ApiClient tests: queue canned responses (or a
 * transport failure), then assert on the recorded requests. No real HTTP,
 * no live server — exactly what CI needs.
 *
 * [finding console-api-016] The 429 arm of the client reads its Retry-After
 * hint off the RESPONSE at its law home ({@see \Phlix\Console\Api\RetryAfterHint}),
 * never through a static of the production transport — so a hint scripted here
 * ({@see json()}'s headers argument) rides to decode exactly as the browser's
 * would, and retry-aware client behaviour is testable without BrowserTransport
 * anywhere in the process.
 */
final class FakeTransport implements Transport
{
    /** @var list<array{method:string,url:string,headers:array<string,string>,body:string}> */
    public array $requests = [];

    /** @var list<ResponseInterface|\Throwable> */
    private array $queue = [];

    private bool $pending = false;

    /**
     * @param array<string,mixed>  $body
     * @param array<string,string> $headers [review console-api-043] Optional
     *     response headers (Location, WWW-Authenticate, Retry-After, …) merged
     *     over the default Content-Type — rails that need a header combo used
     *     to grow per-test doubles because this fake could not script one.
     */
    public function json(int $status, array $body, array $headers = []): self
    {
        $this->queue[] = new Response(
            $status,
            array_merge(['Content-Type' => 'application/json'], $headers),
            (string) json_encode($body),
        );

        return $this;
    }

    /**
     * @param array<string,string> $headers Optional response headers [review console-api-043].
     */
    public function raw(int $status, string $body, array $headers = []): self
    {
        $this->queue[] = new Response($status, $headers, $body);

        return $this;
    }

    /** Queue a transport-level failure (no HTTP response). */
    public function fail(\Throwable $error): self
    {
        $this->queue[] = $error;

        return $this;
    }

    /** Make every request hang unresolved (to observe in-flight behaviour). */
    public function pending(): self
    {
        $this->pending = true;

        return $this;
    }

    public function send(string $method, string $url, array $headers, string $body): PromiseInterface
    {
        $this->requests[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body];

        if ($this->pending) {
            return (new Deferred())->promise();
        }

        $next = array_shift($this->queue);

        if ($next === null) {
            // [review phlix-console-admin-007] Fail loud on over-drain: an
            // unscripted request used to be answered with a silent 200 {} —
            // a bug that fired traffic during a cancelled confirm got a
            // cheerful reply and the test stayed green. The rejection rides the
            // promise chain (so a screen's own error arm classifies it) and the
            // request is recorded above, so the failure names the unexpected call.
            return reject(new \LogicException(sprintf(
                'FakeTransport over-drained: unexpected %s %s — %d scripted response(s) consumed by %d request(s)',
                $method,
                $url,
                count($this->requests) - 1,
                count($this->requests),
            )));
        }

        return $next instanceof \Throwable ? reject($next) : resolve($next);
    }

    public function requestCount(): int
    {
        return count($this->requests);
    }

    /** @return array{method:string,url:string,headers:array<string,string>,body:string}|null */
    public function lastRequest(): ?array
    {
        return $this->requests === [] ? null : $this->requests[array_key_last($this->requests)];
    }

    /** @return array{method:string,url:string,headers:array<string,string>,body:string} */
    public function requestAt(int $index): array
    {
        return $this->requests[$index];
    }
}
