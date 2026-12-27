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
 * Behavioural pin for the `setMediaRating` rail [finding console-api-012,
 * step phlix-console-client__api::S-api-012]: POST
 * /api/v1/media/{id}/ratings (the plural collection) carries the score as a
 * JSON body and folds its ack to `true`.
 *
 * The encode guard already lives in ApiClientTest [console-api-011]; what this
 * file pins is the wire line the rail puts on the transport, which no test
 * observed before — the body-only assertion passed whether the rail dialed
 * POST /ratings, PUT /rating or anything else.
 */
final class SetMediaRatingRailTest extends TestCase
{
    use RailHarness;

    public function testRailDialsItsOwnRequestLine(): void
    {
        $t = (new FakeTransport())->json(200, []);

        $this->hResolve($this->railClient($t)->setMediaRating('m-7', 8.5));

        $req = $t->requestAt(0);
        $this->assertRailRequestLine($req, 'POST', '/api/v1/media/m-7/ratings');
        $this->assertSame('application/json', $req['headers']['Content-Type'], 'a write rail declares its JSON body');
        $this->assertSame(['score' => 8.5], json_decode($req['body'], true), 'the score is the whole payload');
        $this->assertSame(1, $t->requestCount(), 'the rail dials once');
    }

    public function testRailUrlEncodesTheMediaItemId(): void
    {
        $t = (new FakeTransport())->json(200, []);

        $this->hResolve($this->railClient($t)->setMediaRating('a/b c', 5.0));

        $this->assertSame(self::BASE . '/api/v1/media/a%2Fb%20c/ratings', $t->requestAt(0)['url']);
    }

    public function testRailShapesAnAckAsTrue(): void
    {
        $t = (new FakeTransport())->json(200, []);

        $result = $this->hResolve($this->railClient($t)->setMediaRating('m-7', 0.0));

        $this->assertTrue($result, 'the ack folds to true whatever the envelope body says');
    }

    public function testRailRefreshesAndRetriesOnceOn401(): void
    {
        $t = new FakeTransport();

        $result = $this->fortyOneLadder(
            $t,
            'POST',
            '/api/v1/media/m-7/ratings',
            static fn (ApiClient $api): PromiseInterface => $api->setMediaRating('m-7', 9.25),
            200,
            [],
        );

        $this->assertTrue($result, 'the healed leg answers the ack, not the 401');
        $this->assertSame(
            ['score' => 9.25],
            json_decode($t->requestAt(2)['body'], true),
            'the retried leg re-sends the same payload on the fresh bearer',
        );
    }
}
