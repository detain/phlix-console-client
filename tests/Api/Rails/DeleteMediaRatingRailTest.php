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
 * Behavioural pin for the `deleteMediaRating` rail [finding console-api-012,
 * step phlix-console-client__api::S-api-012]: DELETE
 * /api/v1/media/{id}/rating — the SINGULAR `/rating` the server registers for
 * DELETE/PUT while GET/POST ride the plural collection [see
 * {@see SetMediaRatingRailTest}]. The verb/suffix pair is the whole contract:
 * a migration to `/ratings` would silently 404 the clear arm.
 */
final class DeleteMediaRatingRailTest extends TestCase
{
    use RailHarness;

    public function testRailDialsItsOwnRequestLine(): void
    {
        $t = (new FakeTransport())->raw(204, '');

        $this->hResolve($this->railClient($t)->deleteMediaRating('m-7'));

        $this->assertRailRequestLine($t->requestAt(0), 'DELETE', '/api/v1/media/m-7/rating');
        $this->assertSame('', $t->requestAt(0)['body'], 'a clear dial carries no body');
        $this->assertSame(1, $t->requestCount(), 'the rail dials once');
    }

    public function testRailDialsTheSingularSuffixNotThePluralCollection(): void
    {
        $t = (new FakeTransport())->raw(204, '');

        $this->hResolve($this->railClient($t)->deleteMediaRating('m-7'));

        $this->assertStringEndsWith(
            '/media/m-7/rating',
            $t->requestAt(0)['url'],
            'DELETE rides the singular /rating — the plural /ratings is the GET/POST surface',
        );
        $this->assertStringNotContainsString(
            '/media/m-7/ratings',
            $t->requestAt(0)['url'],
            'a plural DELETE would 404 against the server route table',
        );
    }

    public function testRailUrlEncodesTheMediaItemId(): void
    {
        $t = (new FakeTransport())->raw(204, '');

        $this->hResolve($this->railClient($t)->deleteMediaRating('a/b c'));

        $this->assertSame(self::BASE . '/api/v1/media/a%2Fb%20c/rating', $t->requestAt(0)['url']);
    }

    public function testRailShapesAnAckAsTrue(): void
    {
        $t = (new FakeTransport())->raw(204, '');

        $result = $this->hResolve($this->railClient($t)->deleteMediaRating('m-7'));

        $this->assertTrue($result, 'a bare 204 is an honest success ack');
    }

    public function testRailRefreshesAndRetriesOnceOn401(): void
    {
        $t = new FakeTransport();

        $result = $this->fortyOneLadder(
            $t,
            'DELETE',
            '/api/v1/media/m-7/rating',
            static fn (ApiClient $api): PromiseInterface => $api->deleteMediaRating('m-7'),
        );

        $this->assertTrue($result, 'the healed leg answers the ack, not the 401');
    }
}
