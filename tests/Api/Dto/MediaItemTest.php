<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Api\Dto;

use Phlix\Console\Api\Dto\CastMember;
use Phlix\Console\Api\Dto\CrewMember;
use Phlix\Console\Api\Dto\MediaItem;
use PHPUnit\Framework\TestCase;

final class MediaItemTest extends TestCase
{
    public function testFromArrayMapsEveryShapedField(): void
    {
        $item = MediaItem::fromArray([
            'id' => 'abc-123',
            'name' => 'The Matrix',
            'sort_title' => 'Matrix',
            'type' => 'movie',
            'path' => '/media/matrix.mkv',
            'poster_url' => 'https://srv/p.jpg',
            'poster_srcset' => 'https://srv/p.jpg 1x',
            'genres' => ['Action', 'Sci-Fi'],
            'year' => 1999,
            'rating' => 'R',
            'runtime' => 136,
            'duration' => 8160,
            'overview' => 'A hacker learns the truth.',
            'cast' => [
                ['name' => 'Keanu Reeves', 'role' => 'Neo', 'profile_url' => null],
            ],
            'crew' => [
                ['name' => 'The Wachowskis', 'job' => 'Director', 'profile_url' => null],
            ],
            'parent_id' => null,
            'season_number' => null,
            'episode_number' => null,
            'episode_title' => null,
            'stream_url' => 'https://srv/stream?sig=x',
            'created_at' => '2020-01-01 00:00:00',
            'updated_at' => '2020-02-01 00:00:00',
        ]);

        self::assertSame('abc-123', $item->id);
        self::assertSame('The Matrix', $item->name);
        self::assertSame('Matrix', $item->sortTitle);
        self::assertSame('movie', $item->type);
        self::assertSame('/media/matrix.mkv', $item->path);
        self::assertSame('https://srv/p.jpg', $item->posterUrl);
        self::assertSame('https://srv/p.jpg 1x', $item->posterSrcset);
        self::assertSame(['Action', 'Sci-Fi'], $item->genres);
        self::assertSame(1999, $item->year);
        self::assertSame('R', $item->rating);
        self::assertSame(136, $item->runtime);
        self::assertSame(8160, $item->duration);
        self::assertSame('A hacker learns the truth.', $item->overview);
        self::assertEquals([
            new CastMember('Keanu Reeves', 'Neo', null),
        ], $item->cast);
        self::assertEquals([
            new CrewMember('The Wachowskis', 'Director', null),
        ], $item->crew);
        self::assertNull($item->parentId);
        self::assertSame('https://srv/stream?sig=x', $item->streamUrl);
        self::assertSame('2020-02-01 00:00:00', $item->updatedAt);
    }

    public function testFromArrayDefaultsAndNumericStrings(): void
    {
        $item = MediaItem::fromArray([
            'id' => 1,                 // numeric id from DB
            'name' => 'Episode',
            'type' => 'episode',
            'year' => '2021',          // numeric string
            'season_number' => '2',
            'episode_number' => '5',
        ]);

        self::assertSame('1', $item->id);
        self::assertSame('Episode', $item->sortTitle, 'sort_title falls back to name');
        self::assertSame(2021, $item->year);
        self::assertSame(2, $item->seasonNumber);
        self::assertSame(5, $item->episodeNumber);
        self::assertNull($item->posterUrl);
        self::assertSame([], $item->genres);
        self::assertNull($item->cast);
        self::assertNull($item->crew);
        self::assertNull($item->streamUrl);
    }

    public function testFromArrayDefaultsTypeToMovie(): void
    {
        $item = MediaItem::fromArray(['id' => 'x', 'name' => 'No Type']);

        self::assertSame('movie', $item->type);
    }

    public function testFromArrayNormalisesCastAndCrewObjects(): void
    {
        $item = MediaItem::fromArray([
            'id' => 'x',
            'name' => 'Cast',
            'cast' => [
                ['name' => 'Actor One', 'role' => 'Hero', 'profile_url' => null],
                ['name' => 'Actor Two', 'role' => null, 'profile_url' => null],
            ],
            'crew' => [
                ['name' => 'Director One', 'job' => 'Director', 'profile_url' => null],
            ],
        ]);

        self::assertEquals([
            new CastMember('Actor One', 'Hero', null),
            new CastMember('Actor Two', null, null),
        ], $item->cast);
        self::assertEquals([
            new CrewMember('Director One', 'Director', null),
        ], $item->crew);
    }

    public function testFromContinueWatchingPullsFromNestedMetadata(): void
    {
        $item = MediaItem::fromContinueWatching([
            'id' => 'playback-state-id',
            'media_item_id' => 'media-42',
            'name' => 'Dr. Stone',
            'type' => 'episode',
            'metadata' => [
                'poster_url' => 'https://srv/drstone.jpg',
                'year' => 2019,
                'rating' => 'TV-14',
                'runtime' => 24,
                'duration_seconds' => 1440,
                'genres' => ['Anime'],
                'overview' => 'Science!',
                'cast' => [['name' => 'Yusuke Kobayashi', 'role' => 'voice', 'profile_url' => null]],
                'crew' => [['name' => 'Iino', 'job' => 'Director', 'profile_url' => null]],
                'season' => 1,
                'episode' => 3,
                'episode_title' => 'Weapons of Science',
            ],
        ]);

        self::assertSame('media-42', $item->id, 'uses media_item_id, not the playback-state id');
        self::assertSame('Dr. Stone', $item->name);
        self::assertSame('episode', $item->type);
        self::assertSame('https://srv/drstone.jpg', $item->posterUrl);
        self::assertSame(2019, $item->year);
        self::assertSame(1440, $item->duration);
        self::assertSame(['Anime'], $item->genres);
        self::assertEquals([
            new CastMember('Yusuke Kobayashi', 'voice', null),
        ], $item->cast);
        self::assertEquals([
            new CrewMember('Iino', 'Director', null),
        ], $item->crew);
        self::assertSame(1, $item->seasonNumber);
        self::assertSame(3, $item->episodeNumber);
        self::assertSame('Weapons of Science', $item->episodeTitle);
    }

    public function testFromContinueWatchingPrefersTopLevelPosterUrl(): void
    {
        // The server re-mints the top-level poster_url (fresh artwork signature);
        // fromContinueWatching must PREFER it over the nested metadata value so the
        // console fetches a non-expired artwork URL.
        $item = MediaItem::fromContinueWatching([
            'media_item_id' => 'media-42',
            'name' => 'Dr. Stone',
            'type' => 'episode',
            'poster_url' => '/api/v1/artwork/series-1?size=w500&exp=999&sig=fresh',
            'metadata' => [
                'poster_url' => '/api/v1/artwork/series-1?size=w500&exp=1&sig=stale',
            ],
        ]);

        self::assertSame('/api/v1/artwork/series-1?size=w500&exp=999&sig=fresh', $item->posterUrl);
    }

    public function testFromContinueWatchingFallsBackToNestedPosterUrl(): void
    {
        // When the top-level poster_url is absent, fall back to the nested value.
        $item = MediaItem::fromContinueWatching([
            'media_item_id' => 'media-42',
            'name' => 'Dr. Stone',
            'type' => 'episode',
            'metadata' => [
                'poster_url' => 'https://srv/drstone.jpg',
            ],
        ]);

        self::assertSame('https://srv/drstone.jpg', $item->posterUrl);
    }

    public function testFromContinueWatchingToleratesMissingMetadata(): void
    {
        $item = MediaItem::fromContinueWatching([
            'media_item_id' => 'm1',
            'name' => 'Bare',
            'type' => 'movie',
        ]);

        self::assertSame('m1', $item->id);
        self::assertNull($item->posterUrl);
        self::assertNull($item->year);
        self::assertSame([], $item->genres);
    }

    public function testIsContainer(): void
    {
        self::assertTrue(MediaItem::fromArray(['id' => 's', 'name' => 'S', 'type' => 'series'])->isContainer());
        self::assertTrue(MediaItem::fromArray(['id' => 's', 'name' => 'S', 'type' => 'season'])->isContainer());
        self::assertFalse(MediaItem::fromArray(['id' => 'm', 'name' => 'M', 'type' => 'movie'])->isContainer());
        self::assertFalse(MediaItem::fromArray(['id' => 'e', 'name' => 'E', 'type' => 'episode'])->isContainer());
    }

    public function testBooleanFieldsCoerceStringForms(): void
    {
        // The per-user flags ride in the nested `user_data` block; the server
        // may hand back booleans as "true"/"false" text (raw metadata paths)
        // or as 0/1 ints and "0"/"1" numeric strings (PDO-era shapes).
        // A raw (bool) cast read string "false" as TRUE; Coerce::bool is the SSOT.
        $item = MediaItem::fromArray([
            'id' => 'x',
            'name' => 'Bool',
            'user_data' => ['favorite' => 'false', 'watched' => 'true'],
        ]);

        self::assertFalse($item->isFavorite, 'string "false" is absent, not a truthy PHP string');
        self::assertTrue($item->watched);

        $item = MediaItem::fromArray([
            'id' => 'x',
            'name' => 'Bool',
            'user_data' => ['favorite' => '1', 'watched' => '0'],
        ]);

        self::assertTrue($item->isFavorite);
        self::assertFalse($item->watched);

        $item = MediaItem::fromArray([
            'id' => 'x',
            'name' => 'Bool',
            'user_data' => ['favorite' => 1, 'watched' => 0],
        ]);

        self::assertTrue($item->isFavorite);
        self::assertFalse($item->watched);

        $item = MediaItem::fromArray([
            'id' => 'x',
            'name' => 'Bool',
            'user_data' => ['favorite' => true, 'watched' => false],
        ]);

        self::assertTrue($item->isFavorite);
        self::assertFalse($item->watched);
    }

    public function testFromContinueWatchingCoercesStringForms(): void
    {
        $item = MediaItem::fromContinueWatching([
            'media_item_id' => 'm1',
            'name' => 'Bare',
            'type' => 'movie',
            'user_data' => ['favorite' => 'false', 'watched' => 'true'],
        ]);

        self::assertFalse($item->isFavorite);
        self::assertTrue($item->watched);
    }

    public function testLikeLevelCoercesStringFormsAndClamps(): void
    {
        // like_level arrives inside `user_data`, parses through Coerce::int
        // (numeric strings convert, the string "false" and other non-numeric
        // text land on 0) and clamps to the valid [-2, 2] range.
        $level = static fn (mixed $value): int => MediaItem::fromArray(
            ['id' => 'x', 'name' => 'L', 'user_data' => ['like_level' => $value]],
        )->likeLevel;

        self::assertSame(1, $level('1'));
        self::assertSame(2, $level('3'), 'out-of-range numeric string clamps up');
        self::assertSame(-2, $level('-5'), 'out-of-range negative numeric string clamps down');
        self::assertSame(0, $level('false'), 'string "false" is not a like level');
        self::assertSame(0, $level('not-a-number'));
        self::assertSame(2, $level(7));
        self::assertSame(-2, $level(-3));
        self::assertSame(0, $level(null));
        self::assertSame(0, MediaItem::fromArray(['id' => 'x', 'name' => 'L'])->likeLevel);
    }

    public function testFromArrayParsesNestedUserDataDetailBlock(): void
    {
        // The server's detail envelope carries the per-user state in a nested
        // `user_data` block: {favorite, rating, like_level, watched} (no ticks).
        $item = MediaItem::fromArray([
            'id' => 'x',
            'name' => 'Detail',
            'user_data' => ['favorite' => true, 'rating' => 8, 'like_level' => 2, 'watched' => true],
        ]);

        self::assertTrue($item->isFavorite);
        self::assertTrue($item->watched);
        self::assertSame(2, $item->likeLevel);
        self::assertSame(8, $item->userRating);
    }

    public function testFromArrayParsesNestedUserDataListBlock(): void
    {
        // Drill-down list rows carry `user_data` = {watched, position_ticks,
        // duration_ticks, progress_percent} — favorite/rating/like_level are NOT
        // in that block, so they stay on their defaults even on a watched row.
        // The ticks are read from the nested block in MediaItem's single parse
        // pass (S-api-033: no ApiClient pre-pass flattens them any more).
        $item = MediaItem::fromArray([
            'id' => 'x',
            'name' => 'List',
            'user_data' => [
                'watched' => true, 'position_ticks' => 90, 'duration_ticks' => 300, 'progress_percent' => 30,
            ],
        ]);

        self::assertTrue($item->watched);
        self::assertFalse($item->isFavorite);
        self::assertSame(0, $item->likeLevel);
        self::assertNull($item->userRating);
        self::assertSame(90, $item->resumePositionTicks);
        self::assertSame(300, $item->resumeDurationTicks);
    }

    public function testFromArrayFallsBackToFlatTicksWithoutAUserDataBlock(): void
    {
        // Pre-nesting payloads (and rows the shaper emits with flat resume
        // keys) still reach the DTO: the nested block wins when present, the
        // flat keys are the fallback — never the other way around.
        $item = MediaItem::fromArray([
            'id' => 'x',
            'name' => 'Flat',
            'position_ticks' => 90,
            'duration_ticks' => 300,
        ]);

        self::assertSame(90, $item->resumePositionTicks);
        self::assertSame(300, $item->resumeDurationTicks);

        $item = MediaItem::fromArray([
            'id' => 'x',
            'name' => 'Both',
            'position_ticks' => 999,
            'user_data' => ['position_ticks' => 90],
        ]);

        self::assertSame(90, $item->resumePositionTicks, 'the nested block outranks a stale flat key');
    }

    public function testFromArrayIgnoresPhantomTopLevelStateKeys(): void
    {
        // MediaItemShaper never emits top-level is_favorite/like_level keys —
        // parsing them was the phantom bug (detail favorite/like silently
        // stayed false/0 on the hosted API). The nested `user_data` block is
        // the only source: truthy top-level keys must NOT reach the DTO.
        $item = MediaItem::fromArray([
            'id' => 'x',
            'name' => 'Phantom',
            'is_favorite' => true,
            'like_level' => 2,
            'user_data' => ['favorite' => false, 'like_level' => 0, 'watched' => false],
        ]);

        self::assertFalse($item->isFavorite);
        self::assertSame(0, $item->likeLevel);
        self::assertFalse($item->watched);
        self::assertNull($item->userRating);
    }

    public function testFromContinueWatchingParsesNestedUserData(): void
    {
        // Continue-watching rows carry ticks top-level and (when the server
        // starts attaching one) the same nested per-user block; absent block
        // lands on defaults, present block fills the state fields.
        $item = MediaItem::fromContinueWatching([
            'media_item_id' => 'm1',
            'name' => 'CW',
            'position_ticks' => 4,
            'duration_ticks' => 10,
            'user_data' => ['favorite' => true, 'rating' => 3, 'like_level' => -1, 'watched' => false],
        ]);

        self::assertTrue($item->isFavorite);
        self::assertSame(-1, $item->likeLevel);
        self::assertSame(3, $item->userRating);
        self::assertFalse($item->watched);
        self::assertSame(4, $item->resumePositionTicks);

        $item = MediaItem::fromContinueWatching(['media_item_id' => 'm2', 'name' => 'CW']);

        self::assertFalse($item->isFavorite);
        self::assertSame(0, $item->likeLevel);
        self::assertNull($item->userRating);
    }
}
