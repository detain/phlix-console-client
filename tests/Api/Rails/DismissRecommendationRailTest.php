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
 * Behavioural pin for the `dismissRecommendation` rail [finding
 * console-api-012, step phlix-console-client__api::S-api-012]: DELETE
 * /api/v1/me/recommendations/{mediaItemId} — note the `/me` root, not the
 * `/users/me` root its history siblings ride — folds its ack to `true`.
 */
final class DismissRecommendationRailTest extends TestCase
{
    use RailHarness;

    public function testRailDialsItsOwnRequestLine(): void
    {
        $t = (new FakeTransport())->raw(204, '');

        $this->hResolve($this->railClient($t)->dismissRecommendation('m-7'));

        $this->assertRailRequestLine($t->requestAt(0), 'DELETE', '/api/v1/me/recommendations/m-7');
        $this->assertSame('', $t->requestAt(0)['body'], 'the id rides the path, not a body');
        $this->assertSame(1, $t->requestCount(), 'one dismissal per dial');
    }

    public function testRailUrlEncodesTheMediaItemId(): void
    {
        $t = (new FakeTransport())->raw(204, '');

        $this->hResolve($this->railClient($t)->dismissRecommendation('a/b c'));

        $this->assertSame(
            self::BASE . '/api/v1/me/recommendations/a%2Fb%20c',
            $t->requestAt(0)['url'],
            'rawurlencode keeps a slash- or space-bearing id inside its own path segment',
        );
    }

    public function testRailShapesAnAckAsTrue(): void
    {
        $t = (new FakeTransport())->raw(204, '');

        $result = $this->hResolve($this->railClient($t)->dismissRecommendation('m-7'));

        $this->assertTrue($result, 'a bare 204 is an honest success ack');
    }

    public function testRailRefreshesAndRetriesOnceOn401(): void
    {
        $t = new FakeTransport();

        $result = $this->fortyOneLadder(
            $t,
            'DELETE',
            '/api/v1/me/recommendations/m-7',
            static fn (ApiClient $api): PromiseInterface => $api->dismissRecommendation('m-7'),
        );

        $this->assertTrue($result, 'the healed leg answers the ack, not the 401');
    }
}
