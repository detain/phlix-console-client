<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Api\Rails;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Tests\Api\FakeTransport;
use PHPUnit\Framework\TestCase;
use React\Promise\PromiseInterface;

/**
 * Behavioural pin for the `putUserSettings` rail [finding console-api-012,
 * step phlix-console-client__api::S-api-012]: PUT /api/v1/users/me/settings
 * sends the settings map as the whole JSON body and hands the caller the
 * server's echoed answer unchanged — the rail is a pass-through, so the shape
 * pin is the echo, not a projection.
 */
final class PutUserSettingsRailTest extends TestCase
{
    use RailHarness;

    public function testRailDialsItsOwnRequestLine(): void
    {
        $t = (new FakeTransport())->json(200, ['settings' => ['theme' => 'jade']]);

        $this->hResolve($this->railClient($t)->putUserSettings(['theme' => 'jade']));

        $req = $t->requestAt(0);
        $this->assertRailRequestLine($req, 'PUT', '/api/v1/users/me/settings');
        $this->assertSame('application/json', $req['headers']['Content-Type'], 'a write rail declares its JSON body');
        $this->assertSame(['theme' => 'jade'], json_decode($req['body'], true), 'the map is the whole payload — no wrapper');
        $this->assertSame(1, $t->requestCount(), 'the rail dials once');
    }

    public function testRailPassesThroughTheServerEcho(): void
    {
        $t = (new FakeTransport())->json(200, ['success' => true, 'data' => ['theme' => 'jade', 'max_streams' => 4]]);

        $body = $this->hResolve($this->railClient($t)->putUserSettings(['theme' => 'jade', 'max_streams' => 4]));

        $this->assertSame(
            ['theme' => 'jade', 'max_streams' => 4],
            $body,
            'the {success,data} envelope unwraps to its data payload — the caller reads the server\'s stored map',
        );
    }

    public function testRailShapesAnEmptyAck(): void
    {
        $t = (new FakeTransport())->raw(204, '');

        $this->assertSame([], $this->hResolve($this->railClient($t)->putUserSettings([])));
    }

    public function testRailRefreshesAndRetriesOnceOn401(): void
    {
        $t = new FakeTransport();

        $body = $this->fortyOneLadder(
            $t,
            'PUT',
            '/api/v1/users/me/settings',
            static fn (ApiClient $api): PromiseInterface => $api->putUserSettings(['theme' => 'void-bloom']),
            200,
            ['theme' => 'void-bloom'],
        );

        $this->assertSame(['theme' => 'void-bloom'], $body, 'the healed leg answers the echo, not the 401');
        $this->assertSame(
            ['theme' => 'void-bloom'],
            json_decode($t->requestAt(2)['body'], true),
            'the retried leg re-sends the same payload on the fresh bearer',
        );
    }
}
