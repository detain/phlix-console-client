<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Api;

use Psr\Http\Message\ResponseInterface;
use React\Promise\PromiseInterface;

/**
 * The HTTP browser seam under {@see BrowserTransport}: exactly the surface of
 * `React\Http\Browser` the transport drives — one request call plus the four
 * fluent config arms it pins at construction time (reject-error-response off,
 * follow-redirects off, per-hop timeout, response-buffer cap).
 *
 * Why a seam at all: the vendor class is phpdoc-`@final` ("shouldn't be
 * extended as it is likely to be marked final in a future release"), and this
 * repo's analysis law forbids extending a `@final` class and forbids
 * ignoreErrors/baseline (S448). So test doubles implement THIS interface
 * instead of subclassing the vendor, and {@see ReactHttpBrowser} adapts the
 * real Browser to the seam — the same boundary law {@see Transport} states
 * for the layer above: nothing behind the seam has to be the vendor object
 * at runtime.
 */
interface HttpBrowser
{
    /**
     * @param array<string,string> $headers
     *
     * @return PromiseInterface<ResponseInterface>
     */
    public function request(string $method, string $url, array $headers, string $body): PromiseInterface;

    public function withTimeout(float $timeout): self;

    public function withFollowRedirects(bool $followRedirects): self;

    public function withRejectErrorResponse(bool $obeySuccessCode): self;

    public function withResponseBuffer(int $maximumSize): self;
}
