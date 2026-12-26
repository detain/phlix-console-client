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
 * The HTTP seam under {@see ApiClient}: send a request, resolve with the
 * response regardless of status code, and only reject on a transport failure
 * (DNS, connection refused, timeout — anything with no HTTP response).
 *
 * Keeping status interpretation in the ApiClient (not the transport) makes the
 * client mockable with a trivial fake and independent of any Browser config.
 *
 * The same seam law covers the 429 hint [finding console-api-016]: a transport
 * resolves the RESPONSE, and the Retry-After parse is a pure function of that
 * response at {@see RetryAfterHint}. Nothing behind this interface has to be a
 * {@see BrowserTransport} — or even exist at runtime — for a rate-limited
 * answer to carry its hint to the client, so a scripted fake exercises the
 * retry-aware rails exactly as the production transport does.
 */
interface Transport
{
    /**
     * @param array<string,string> $headers
     * @return PromiseInterface<ResponseInterface>
     */
    public function send(string $method, string $url, array $headers, string $body): PromiseInterface;
}
