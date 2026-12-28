<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Support;

use Phlix\Console\Api\Transport;
use React\Http\Message\Response;
use React\Promise\PromiseInterface;

use function React\Promise\resolve;

/**
 * A {@see Transport} that answers the four cast-discovery legs with canned
 * device/renderer rows and then SYNC-THROWS on every later request — the
 * dead-HTTP-stack shape the command wrap must normalize into a rejection
 * instead of letting escape the command [finding console-playback-053].
 * Safe today only because ApiClient::send() never sync-throws; the wrap is
 * what keeps the next edit from being the one that does.
 *
 * A named double (not an anonymous class typed as the bare {@see Transport}
 * interface) so a test reading {@see $requests} resolves against a member
 * that exists on the phpstan-tests gate — S448 law: cure at the type, never
 * with ignoreErrors or a baseline.
 */
final class DeadAfterDiscoveryTransport implements Transport
{
    /** @var list<array{method:string,url:string,headers:array<string,string>,body:string}> */
    public array $requests = [];

    /** @param array<string,string> $headers */
    public function send(string $method, string $url, array $headers, string $body): PromiseInterface
    {
        $this->requests[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body];
        $leg = count($this->requests);
        if ($leg <= 4) {
            $key = $leg === 4 ? 'renderers' : 'devices';
            $row = $leg === 4
                ? ['udn' => 'uuid:1', 'friendly_name' => 'Samsung TV']
                : ['device_id' => 'dev-' . $leg, 'name' => 'Device ' . $leg];

            return resolve(new Response(
                200,
                ['Content-Type' => 'application/json'],
                (string) json_encode([$key => [$row]]),
            ));
        }

        throw new \RuntimeException('the HTTP stack is dead');
    }
}
