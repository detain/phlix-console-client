<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Api\Rails;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\Dto\RecentlyWatchedItem;
use Phlix\Console\Tests\Api\FakeTransport;
use PHPUnit\Framework\TestCase;
use React\Promise\PromiseInterface;

/**
 * Behavioural pin for the `recentlyWatched` rail [finding console-api-012,
 * step phlix-console-client__api::S-api-012]: GET
 * /api/v1/users/me/recently-watched answers an `items` envelope that folds
 * into a list of typed {@see RecentlyWatchedItem} rows.
 */
final class RecentlyWatchedRailTest extends TestCase
{
    use RailHarness;

    /** @return array<string,mixed> one wire row in the server's shape */
    private static function row(string $id = 'ps-1'): array
    {
        return [
            'id' => $id,
            'media_item_id' => 'm-7',
            'name' => 'Episode 7',
            'type' => 'episode',
            'position_ticks' => 30000000,
            'duration_ticks' => 60000000,
            'playback_status' => 'in_progress',
            'progress_percent' => 50.0,
            'updated_at' => '2026-12-27T03:00:00Z',
        ];
    }

    public function testRailDialsItsOwnRequestLine(): void
    {
        $t = (new FakeTransport())->json(200, ['items' => []]);

        $this->hResolve($this->railClient($t)->recentlyWatched());

        $this->assertRailRequestLine($t->requestAt(0), 'GET', '/api/v1/users/me/recently-watched');
        $this->assertSame('', $t->requestAt(0)['body'], 'a read rail sends no body');
        $this->assertSame(1, $t->requestCount(), 'the rail dials once, on its own path');
    }

    public function testRailShapesTypedItems(): void
    {
        $t = (new FakeTransport())->json(200, [
            'items' => [self::row(), 'junk', self::row('ps-2')],
        ]);

        /** @var list<RecentlyWatchedItem> $items */
        $items = $this->hResolve($this->railClient($t)->recentlyWatched());

        $this->assertSame([RecentlyWatchedItem::class, RecentlyWatchedItem::class], array_map('get_class', $items));
        $this->assertSame('ps-1', $items[0]->id);
        $this->assertSame('m-7', $items[0]->mediaItemId);
        $this->assertSame('Episode 7', $items[0]->name);
        $this->assertSame('episode', $items[0]->type);
        $this->assertSame(30000000, $items[0]->positionTicks);
        $this->assertSame(60000000, $items[0]->durationTicks);
        $this->assertSame('in_progress', $items[0]->playbackStatus);
        $this->assertSame(50.0, $items[0]->progressPercent);
        $this->assertSame('2026-12-27T03:00:00Z', $items[0]->updatedAt);
        $this->assertSame(0.5, $items[0]->progress(), 'the derived fraction rides the tick pair');
        $this->assertSame('ps-2', $items[1]->id, 'a non-array row is dropped, never coerced');
    }

    public function testRailAnswersTheHonestEmptyListWithoutAnEnvelope(): void
    {
        $t = (new FakeTransport())->json(200, []);

        $this->assertSame([], $this->hResolve($this->railClient($t)->recentlyWatched()));
    }

    public function testRailRefreshesAndRetriesOnceOn401(): void
    {
        $t = new FakeTransport();

        $answer = $this->fortyOneLadder(
            $t,
            'GET',
            '/api/v1/users/me/recently-watched',
            static fn (ApiClient $api): PromiseInterface => $api->recentlyWatched(),
            200,
            ['items' => [self::row()]],
        );

        $this->assertIsArray($answer);
        $this->assertContainsOnlyInstancesOf(RecentlyWatchedItem::class, $answer);
        $this->assertSame('ps-1', $answer[0]->id, 'the healed leg answers the typed shape, not a stale empty list');
    }
}
