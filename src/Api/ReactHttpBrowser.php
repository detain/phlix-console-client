<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Api;

use Psr\Http\Message\ResponseInterface;
use React\Http\Browser;
use React\Promise\PromiseInterface;

/**
 * Production adapter from the vendor {@see Browser} onto the {@see HttpBrowser}
 * seam that {@see BrowserTransport} drives.
 *
 * The vendor class is phpdoc-`@final`, so it must not be extended in this
 * repo's code or tests (S448 analysis law: no `@final` subclassing, no
 * ignoreErrors, no baseline). Wrapping it here keeps the seam the transport
 * depends on while the real HTTP stack stays exactly where react/http put it:
 * each fluent `with*()` arm forwards to the vendor clone and re-wraps it, and
 * {@see request()} forwards verbatim.
 */
final class ReactHttpBrowser implements HttpBrowser
{
    public function __construct(private readonly Browser $browser)
    {
    }

    /**
     * @param array<string,string> $headers
     *
     * @return PromiseInterface<ResponseInterface>
     */
    public function request(string $method, string $url, array $headers, string $body): PromiseInterface
    {
        return $this->browser->request($method, $url, $headers, $body);
    }

    public function withTimeout(float $timeout): HttpBrowser
    {
        return new self($this->browser->withTimeout($timeout));
    }

    public function withFollowRedirects(bool $followRedirects): HttpBrowser
    {
        return new self($this->browser->withFollowRedirects($followRedirects));
    }

    public function withRejectErrorResponse(bool $obeySuccessCode): HttpBrowser
    {
        return new self($this->browser->withRejectErrorResponse($obeySuccessCode));
    }

    public function withResponseBuffer(int $maximumSize): HttpBrowser
    {
        return new self($this->browser->withResponseBuffer($maximumSize));
    }
}
