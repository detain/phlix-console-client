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
 * Behavioural pin for the `authSessions` rail [finding console-api-012,
 * step phlix-console-client__api::S-api-012]: GET /api/v1/auth/sessions
 * answers a `sessions` envelope of `{id, current, created_at, last_used_at,
 * device_type, device_name}` rows; a row without a usable id is dropped
 * because a session that cannot be addressed cannot be revoked, and a
 * missing envelope is the honest empty list [phlix-console-once-025,
 * S-console-once-18].
 */
final class AuthSessionsRailTest extends TestCase
{
    use RailHarness;

    public function testRailDialsItsOwnRequestLine(): void
    {
        $t = (new FakeTransport())->json(200, ['sessions' => []]);

        $this->hResolve($this->railClient($t)->authSessions());

        $this->assertRailRequestLine($t->requestAt(0), 'GET', '/api/v1/auth/sessions');
        $this->assertSame('', $t->requestAt(0)['body'], 'a read rail sends no body');
        $this->assertSame(1, $t->requestCount(), 'the rail dials once');
    }

    public function testRailShapesTypedSessionRows(): void
    {
        $t = (new FakeTransport())->json(200, ['sessions' => [
            [
                'id' => ' fam-1 ',
                'current' => 1,
                'created_at' => '2026-12-01T00:00:00Z',
                'last_used_at' => '2026-12-27T03:00:00Z',
                'device_type' => 'console',
                'device_name' => 'desk',
                'token' => 'never-decoded',
            ],
            ['id' => '', 'current' => 'yes'],
            'junk',
        ]]);

        $sessions = $this->hResolve($this->railClient($t)->authSessions());

        $this->assertSame(
            [[
                'id' => 'fam-1',
                'current' => true,
                'created_at' => '2026-12-01T00:00:00Z',
                'last_used_at' => '2026-12-27T03:00:00Z',
                'device_type' => 'console',
                'device_name' => 'desk',
            ]],
            $sessions,
            'the id trims and the 0/1 flag folds to a bool; an unaddressable row (empty id, junk) is dropped',
        );
    }

    public function testRailFoldsAbsentArmsToNullAndFalse(): void
    {
        $t = (new FakeTransport())->json(200, ['sessions' => [['id' => 'fam-2']]]);

        $sessions = $this->hResolve($this->railClient($t)->authSessions());

        $this->assertSame([[
            'id' => 'fam-2',
            'current' => false,
            'created_at' => null,
            'last_used_at' => null,
            'device_type' => null,
            'device_name' => null,
        ]], $sessions, 'the fixed key set always lands — a missing timestamp is null, never an unset key');
    }

    public function testRailAnswersTheHonestEmptyListWithoutAnEnvelope(): void
    {
        $t = (new FakeTransport())->json(200, []);

        $this->assertSame([], $this->hResolve($this->railClient($t)->authSessions()));
    }

    public function testRailRefreshesAndRetriesOnceOn401(): void
    {
        $t = new FakeTransport();

        $sessions = $this->fortyOneLadder(
            $t,
            'GET',
            '/api/v1/auth/sessions',
            static fn (ApiClient $api): PromiseInterface => $api->authSessions(),
            200,
            ['sessions' => [['id' => 'fam-3', 'current' => true]]],
        );

        $this->assertSame('fam-3', $sessions[0]['id'], 'the healed leg answers the live list, not a stale empty one');
        $this->assertTrue($sessions[0]['current']);
    }
}
