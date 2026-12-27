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
 * Behavioural pin for the `clearHistory` rail [finding console-api-012,
 * step phlix-console-client__api::S-api-012]: DELETE /api/v1/users/me/history
 * (the collection root, with no id segment — the sibling of
 * {@see RemoveFromHistoryRailTest}) is a session-scoped ack that folds to
 * `true`.
 */
final class ClearHistoryRailTest extends TestCase
{
    use RailHarness;

    public function testRailDialsItsOwnRequestLine(): void
    {
        $t = (new FakeTransport())->raw(204, '');

        $this->hResolve($this->railClient($t)->clearHistory());

        $this->assertRailRequestLine($t->requestAt(0), 'DELETE', '/api/v1/users/me/history');
        $this->assertSame('', $t->requestAt(0)['body'], 'the whole-history dial carries no body');
        $this->assertSame(1, $t->requestCount(), 'one dial wipes the active profile history');
    }

    public function testRailShapesAnAckAsTrue(): void
    {
        $t = (new FakeTransport())->raw(204, '');

        $result = $this->hResolve($this->railClient($t)->clearHistory());

        $this->assertTrue($result, 'a bare 204 is an honest success ack');
    }

    public function testRailDialsTheCollectionRootNotAnIdSegment(): void
    {
        $t = (new FakeTransport())->raw(204, '');

        $this->hResolve($this->railClient($t)->clearHistory());

        $this->assertStringEndsWith(
            '/users/me/history',
            $t->requestAt(0)['url'],
            'the collection root is the clear law — a trailing segment would turn the wipe into a single-row delete',
        );
    }

    public function testRailRefreshesAndRetriesOnceOn401(): void
    {
        $t = new FakeTransport();

        $result = $this->fortyOneLadder(
            $t,
            'DELETE',
            '/api/v1/users/me/history',
            static fn (ApiClient $api): PromiseInterface => $api->clearHistory(),
        );

        $this->assertTrue($result, 'the healed leg answers the ack, not the 401');
    }
}
