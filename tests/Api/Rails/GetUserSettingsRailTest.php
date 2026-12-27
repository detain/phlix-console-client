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
 * Behavioural pin for the `getUserSettings` rail [finding console-api-012,
 * step phlix-console-client__api::S-api-012]: GET
 * /api/v1/users/me/settings.
 *
 * ApiClientTest already owns this rail's sanitization law [console-api-009] —
 * what no test observed before is the wire line (the rail could have dialed any
 * path and those assertions stayed green) or the 401 ladder it inherits.
 */
final class GetUserSettingsRailTest extends TestCase
{
    use RailHarness;

    public function testRailDialsItsOwnRequestLine(): void
    {
        $t = (new FakeTransport())->json(200, ['settings' => []]);

        $this->hResolve($this->railClient($t)->getUserSettings());

        $this->assertRailRequestLine($t->requestAt(0), 'GET', '/api/v1/users/me/settings');
        $this->assertSame('', $t->requestAt(0)['body'], 'a read rail sends no body');
        $this->assertSame(1, $t->requestCount(), 'the rail dials once');
    }

    public function testRailShapesTheSettingsMap(): void
    {
        $t = (new FakeTransport())->json(200, [
            'settings' => ['theme' => 'jade', 'max_streams' => 4],
            'updated_at' => '2026-12-27T03:00:00Z',
        ]);

        $body = $this->hResolve($this->railClient($t)->getUserSettings());

        $this->assertIsArray($body);
        $this->assertSame(['theme' => 'jade', 'max_streams' => 4], $body['settings'], 'the envelope nesting survives the pass');
        $this->assertSame('2026-12-27T03:00:00Z', $body['updated_at']);
    }

    public function testRailAnswersTheBareBodyShapeHonestly(): void
    {
        $t = (new FakeTransport())->json(200, []);

        $this->assertSame([], $this->hResolve($this->railClient($t)->getUserSettings()));
    }

    public function testRailRefreshesAndRetriesOnceOn401(): void
    {
        $t = new FakeTransport();

        $body = $this->fortyOneLadder(
            $t,
            'GET',
            '/api/v1/users/me/settings',
            static fn (ApiClient $api): PromiseInterface => $api->getUserSettings(),
            200,
            ['settings' => ['theme' => 'jade']],
        );

        $this->assertSame(['theme' => 'jade'], $body['settings'], 'the healed leg answers the live map, not a stale one');
    }
}
