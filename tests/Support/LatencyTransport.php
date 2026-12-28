<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Support;

use Phlix\Console\Api\Transport;
use React\EventLoop\Loop;
use React\Http\Message\Response;
use React\Promise\Deferred;
use React\Promise\PromiseInterface;

/**
 * A {@see Transport} that answers each request after a fake latency, tracking
 * how many rows were simultaneously in flight — the bounded gather's whole
 * point — and the Authorization header each dial carried [review
 * console-shell-011]: the queue row holds only a fingerprint, so the header is
 * where a test proves the vault's secret is what reached the wire.
 *
 * Extracted from the anonymous class {@see \Phlix\Console\Tests\AppBootRevocationDrainTest}
 * drove through the bare {@see Transport} type: the interface names only
 * send(), so every `->set()/->urls/->peakInFlight` read was an undefined-member
 * finding on the phpstan-tests gate. Naming the double gives those call sites a
 * type that actually carries them (S448 law: cure at the boundary, never with
 * ignoreErrors or a baseline).
 */
final class LatencyTransport implements Transport
{
    /** @var array<string, array{delay: float, status: int, body: string}> */
    public array $specs = [];

    /** @var list<string> */
    public array $urls = [];

    /** @var array<string, list<string>> url => Authorization headers */
    public array $authHeaders = [];

    public int $inFlight = 0;

    public int $peakInFlight = 0;

    /** @param array<string,string> $headers */
    public function send(string $method, string $url, array $headers, string $body): PromiseInterface
    {
        $this->urls[] = $url;
        foreach ($headers as $name => $value) {
            if (strcasecmp((string) $name, 'Authorization') === 0) {
                $this->authHeaders[$url][] = (string) $value;
            }
        }

        $spec = $this->specs[$url] ?? ['delay' => 0.0, 'status' => 200, 'body' => '{}'];
        $this->inFlight++;
        $this->peakInFlight = max($this->peakInFlight, $this->inFlight);

        $deferred = new Deferred();
        Loop::addTimer($spec['delay'], function () use ($deferred, $spec): void {
            $this->inFlight--;
            $deferred->resolve(
                new Response($spec['status'], ['Content-Type' => 'application/json'], $spec['body']),
            );
        });

        return $deferred->promise();
    }

    /** Script the answer for one URL. */
    public function set(string $url, float $delay, int $status, string $body): void
    {
        $this->specs[$url] = ['delay' => $delay, 'status' => $status, 'body' => $body];
    }
}
