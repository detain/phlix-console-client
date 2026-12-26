<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Api;

use Psr\Http\Message\ResponseInterface;
use React\Http\Browser;
use React\Promise\PromiseInterface;

/**
 * A socket-free {@see Browser} double for transport timing tests [finding
 * console-api-040/041/042, step S-api-036]: every request is answered by a
 * scripted handler and NOTHING is ever dialled — no port bind, no loopback
 * connect, no real socket I/O. Sibling of {@see FakeClockLoop}, which owns the
 * timer half of the same boundary; together they let deadline, retry and
 * ghost-retry proofs settle deterministically through the injected scheduler.
 *
 * The handler receives `['method' => ..., 'url' => ..., 'headers' => ...,
 * 'body' => ...]` and returns a promise — a resolved {@see ResponseInterface}
 * to answer the hop, a rejected one to fail it, or a Deferred's never-settling
 * promise to stall it. The test holds the Deferred, so when each answer lands
 * is exactly the test's call, not the kernel scheduler's.
 *
 * The fluent `with*()` seam methods return `$this` instead of cloning: the
 * transport's constructor chain (reject-error-response, follow-redirects,
 * timeout, response buffer) must not explode on the double, and the settings
 * it carries are inert here — timing is driven by {@see FakeClockLoop}, not by
 * react/http's internals.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */
final class ScriptedBrowser extends Browser
{
    /** @var list<array{method:string,url:string,headers:array<string,string>,body:string}> */
    public array $requests = [];

    /** @var \Closure(array{method:string,url:string,headers:array<string,string>,body:string}): PromiseInterface */
    private \Closure $handler;

    /**
     * @param \Closure(array{method:string,url:string,headers:array<string,string>,body:string}): PromiseInterface $handler
     */
    public function __construct(\Closure $handler)
    {
        // Deliberately skips parent::__construct: the real Browser would build
        // a Connector and arm its per-hop timeout machinery on the global
        // React loop — exactly the socket/wall-clock surface this double
        // removes. Only request() and the with*() seam participate.
        $this->handler = $handler;
    }

    /** Number of requests dispatched through the double. */
    public function requestCount(): int
    {
        return count($this->requests);
    }

    public function request($method, $url, array $headers = array(), $body = ''): PromiseInterface
    {
        $record = [
            'method' => (string) $method,
            'url' => (string) $url,
            'headers' => $headers,
            'body' => (string) $body,
        ];
        $this->requests[] = $record;

        return ($this->handler)($record);
    }

    public function withTimeout($timeout)
    {
        return $this;
    }

    public function withFollowRedirects($followRedirects)
    {
        return $this;
    }

    public function withRejectErrorResponse($obeySuccessCode)
    {
        return $this;
    }

    public function withResponseBuffer($maximumSize)
    {
        return $this;
    }
}
