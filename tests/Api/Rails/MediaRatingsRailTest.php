<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Api\Rails;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\Dto\MediaRatings;
use Phlix\Console\Api\Dto\Rating;
use Phlix\Console\Tests\Api\FakeTransport;
use PHPUnit\Framework\TestCase;
use React\Promise\PromiseInterface;

/**
 * Behavioural pin for the `mediaRatings` rail [finding console-api-012,
 * step phlix-console-client__api::S-api-012]: GET
 * /api/v1/media/{id}/ratings folds the body into a typed {@see MediaRatings}
 * (the plural collection — the DELETE twin is singular, see
 * {@see DeleteMediaRatingRailTest}).
 */
final class MediaRatingsRailTest extends TestCase
{
    use RailHarness;

    public function testRailDialsItsOwnRequestLine(): void
    {
        $t = (new FakeTransport())->json(200, ['item_id' => 'm-7', 'ratings' => []]);

        $this->hResolve($this->railClient($t)->mediaRatings('m-7'));

        $this->assertRailRequestLine($t->requestAt(0), 'GET', '/api/v1/media/m-7/ratings');
        $this->assertSame('', $t->requestAt(0)['body'], 'a read rail sends no body');
        $this->assertSame(1, $t->requestCount(), 'the rail dials once, on its own path');
    }

    public function testRailUrlEncodesTheMediaItemId(): void
    {
        $t = (new FakeTransport())->json(200, []);

        $this->hResolve($this->railClient($t)->mediaRatings('a/b c'));

        $this->assertSame(self::BASE . '/api/v1/media/a%2Fb%20c/ratings', $t->requestAt(0)['url']);
    }

    public function testRailShapesTypedRatings(): void
    {
        $t = (new FakeTransport())->json(200, [
            'item_id' => 'm-7',
            'aggregate_score' => 7.4,
            'ratings' => [
                ['id' => 1, 'media_item_id' => 'm-7', 'source' => 'tmdb', 'type' => 'average', 'score' => 7.8, 'votes' => 120],
                'junk',
                ['id' => 2, 'media_item_id' => 'm-7', 'source' => 'user', 'type' => 'user', 'score' => 9.0, 'votes' => null],
            ],
        ]);

        $ratings = $this->hResolve($this->railClient($t)->mediaRatings('m-7'));

        $this->assertInstanceOf(MediaRatings::class, $ratings);
        $this->assertSame('m-7', $ratings->itemId);
        $this->assertSame(7.4, $ratings->aggregateScore);
        $this->assertSame(7.4, $ratings->displayScore());
        $this->assertContainsOnlyInstancesOf(Rating::class, $ratings->ratings);
        $this->assertCount(2, $ratings->ratings, 'a non-array row is dropped, never coerced');
        $this->assertSame('tmdb', $ratings->ratings[0]->source);
        $this->assertSame(7.8, $ratings->ratings[0]->score);
        $this->assertSame(120, $ratings->ratings[0]->votes);
        $this->assertNull($ratings->ratings[1]->votes, 'a null vote count stays null, not zero');
        $user = $ratings->userRating();
        $this->assertInstanceOf(Rating::class, $user, 'the user arm of the list is addressable');
        $this->assertSame(9.0, $user->score);
    }

    public function testRailShapesAnEmptyEnvelopeHonestly(): void
    {
        $t = (new FakeTransport())->json(200, []);

        $ratings = $this->hResolve($this->railClient($t)->mediaRatings('m-7'));

        $this->assertSame('', $ratings->itemId);
        $this->assertSame([], $ratings->ratings);
        $this->assertNull($ratings->aggregateScore, 'an absent aggregate is absent, not zero');
        $this->assertNull($ratings->userRating());
    }

    public function testRailRefreshesAndRetriesOnceOn401(): void
    {
        $t = new FakeTransport();

        $ratings = $this->fortyOneLadder(
            $t,
            'GET',
            '/api/v1/media/m-7/ratings',
            static fn (ApiClient $api): PromiseInterface => $api->mediaRatings('m-7'),
            200,
            ['item_id' => 'm-7', 'ratings' => [], 'aggregate_score' => 6.5],
        );

        $this->assertInstanceOf(MediaRatings::class, $ratings);
        $this->assertSame(6.5, $ratings->aggregateScore, 'the healed leg answers the typed shape, not a stale empty DTO');
    }
}
