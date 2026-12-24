<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Api;

use Phlix\Console\Api\MediaQuery;
use PHPUnit\Framework\TestCase;

final class MediaQueryTest extends TestCase
{
    public function testDefaultsToLimitAndOffsetOnly(): void
    {
        self::assertSame(['limit' => 50, 'offset' => 0], (new MediaQuery())->toParams());
    }

    public function testForLibrary(): void
    {
        $params = MediaQuery::forLibrary('lib-1', limit: 18, offset: 36)->toParams();

        self::assertSame('lib-1', $params['libraryId']);
        self::assertSame(18, $params['limit']);
        self::assertSame(36, $params['offset']);
        self::assertSame('1', $params['topLevel'], 'forLibrary emits topLevel=1 so containers get real posters');
    }

    public function testOmitsUnsetFields(): void
    {
        $params = (new MediaQuery(libraryId: 'l', search: '', topLevel: false))->toParams();

        self::assertArrayHasKey('libraryId', $params);
        self::assertArrayNotHasKey('search', $params, 'empty search omitted');
        self::assertArrayNotHasKey('topLevel', $params, 'topLevel only when true');
    }

    public function testRendersAllFields(): void
    {
        $params = (new MediaQuery(
            libraryId: 'l1',
            search: 'matrix',
            parentId: 'p1',
            topLevel: true,
            sort: 'year',
            order: 'desc',
            genres: ['Action', 'Sci-Fi'],
            yearFrom: 1990,
            yearTo: 2000,
            ratings: ['R'],
            actors: ['Keanu Reeves'],
            match: 'matched',
            limit: 25,
            offset: 50,
        ))->toParams();

        self::assertSame('matrix', $params['search']);
        self::assertSame('p1', $params['parentId']);
        self::assertSame('1', $params['topLevel']);
        self::assertSame('year', $params['sort']);
        self::assertSame('desc', $params['order']);
        self::assertSame(['Action', 'Sci-Fi'], $params['genres']);
        self::assertSame(1990, $params['yearFrom']);
        self::assertSame(2000, $params['yearTo']);
        self::assertSame(['R'], $params['ratings']);
        self::assertSame(['Keanu Reeves'], $params['actors']);
        self::assertSame('matched', $params['match']);
        self::assertSame(25, $params['limit']);
        self::assertSame(50, $params['offset']);
    }

    public function testHttpBuildQueryProducesArrayBrackets(): void
    {
        $query = http_build_query((new MediaQuery(genres: ['Action', 'Drama']))->toParams());

        self::assertStringContainsString('genres%5B0%5D=Action', $query);
        self::assertStringContainsString('genres%5B1%5D=Drama', $query);
    }

    public function testWithOffsetAndWithLimitPreserveFilters(): void
    {
        $base = new MediaQuery(libraryId: 'l1', search: 'x', genres: ['Action']);

        $paged = $base->withOffset(20)->withLimit(10);

        self::assertSame('l1', $paged->libraryId);
        self::assertSame('x', $paged->search);
        self::assertSame(['Action'], $paged->genres);
        self::assertSame(20, $paged->offset);
        self::assertSame(10, $paged->limit);
    }

    public function testCacheKeyIgnoresPaging(): void
    {
        $a = new MediaQuery(libraryId: 'l1', search: 'x', offset: 0, limit: 18);
        $b = new MediaQuery(libraryId: 'l1', search: 'x', offset: 90, limit: 50);
        $c = new MediaQuery(libraryId: 'l2', search: 'x');

        self::assertSame($a->cacheKey(), $b->cacheKey(), 'same filters, different page → same key');
        self::assertNotSame($a->cacheKey(), $c->cacheKey(), 'different library → different key');
    }

    /**
     * Every field carries a distinct, type-checkable value, so any
     * neighbour-scrambling rebuild (positional drift in a wither) either
     * shifts a value into the wrong slot (assertion) or trips a TypeError.
     * The named-arg rebuild must carry all fourteen fields through both
     * paging withers untouched except the one being set.
     */
    public function testWithersNeverScrambleNeighboursUnderDistinctiveFields(): void
    {
        $base = new MediaQuery(
            libraryId: 'lib-1',
            search: 'search-term',
            parentId: 'parent-1',
            topLevel: true,
            sort: 'year',
            order: 'desc',
            genres: ['Action', 'Sci-Fi'],
            yearFrom: 1990,
            yearTo: 2000,
            ratings: ['R', 'PG-13'],
            actors: ['Keanu Reeves'],
            match: 'matched',
            limit: 25,
            offset: 50,
        );

        $fields = static fn (MediaQuery $q): array => [
            $q->libraryId, $q->search, $q->parentId, $q->topLevel, $q->sort,
            $q->order, $q->genres, $q->yearFrom, $q->yearTo, $q->ratings,
            $q->actors, $q->match, $q->limit, $q->offset,
        ];

        $byOffset = $base->withOffset(7);
        self::assertSame(
            [...\array_slice($fields($base), 0, 12), 25, 7],
            $fields($byOffset),
            'withOffset must move only offset',
        );

        $byLimit = $base->withLimit(9);
        self::assertSame(
            [...\array_slice($fields($base), 0, 12), 9, 50],
            $fields($byLimit),
            'withLimit must move only limit',
        );

        // yearFrom/yearTo and the three list fields are the classic
        // adjacency casualties of a positional rebuild: pin them again
        // after chained withers.
        $chained = $base->withOffset(0)->withLimit(12)->withOffset(999);
        self::assertSame(1990, $chained->yearFrom);
        self::assertSame(2000, $chained->yearTo);
        self::assertSame(['Action', 'Sci-Fi'], $chained->genres);
        self::assertSame(['R', 'PG-13'], $chained->ratings);
        self::assertSame(['Keanu Reeves'], $chained->actors);
        self::assertSame('desc', $chained->order);
        self::assertSame(12, $chained->limit);
        self::assertSame(999, $chained->offset);
    }

    /**
     * Same twelve fields, differently built instances, repeated calls:
     * the key must be byte-identical every time (pin is construction-
     * and call-order-independent).
     */
    public function testCacheKeyIsByteStableForEqualFilters(): void
    {
        $a = new MediaQuery(
            libraryId: 'l1',
            search: 'x',
            topLevel: true,
            sort: 'title',
            genres: ['Action', 'Drama'],
            yearFrom: 1990,
            yearTo: 2000,
            ratings: ['R'],
            actors: [' Someone With Spaces '],
            match: 'matched',
            limit: 18,
            offset: 0,
        );
        // Same twelve filter fields, argument order deliberately shuffled:
        // the key must not notice.
        $b = new MediaQuery(
            actors: [' Someone With Spaces '],
            yearTo: 2000,
            genres: ['Action', 'Drama'],
            order: null,
            sort: 'title',
            topLevel: true,
            match: 'matched',
            parentId: null,
            ratings: ['R'],
            yearFrom: 1990,
            search: 'x',
            libraryId: 'l1',
            limit: 50,
            offset: 90,
        );

        self::assertSame($a->cacheKey(), $a->cacheKey(), 'repeated calls are byte-identical');
        self::assertSame($a->cacheKey(), $b->cacheKey(), 'equal filter fields ⇒ equal key bytes');
        self::assertStringContainsString('libraryId=l1', $a->cacheKey());
        self::assertStringContainsString('yearFrom=1990', $a->cacheKey());
        self::assertStringNotContainsString('limit', $a->cacheKey(), 'paging must never leak into the key');
        self::assertStringNotContainsString('offset', $a->cacheKey(), 'paging must never leak into the key');
    }

    /**
     * The plain-query key must keep separating states the sha1 key did:
     * null (absent) vs '' (present-but-empty) vs a same-looking value on a
     * neighbour field.
     */
    public function testCacheKeySeparatesNullEmptyAndAdjacentLookalikes(): void
    {
        $nullSearch = new MediaQuery(libraryId: 'l1', search: null);
        $emptySearch = new MediaQuery(libraryId: 'l1', search: '');
        $topLevelFalse = new MediaQuery(libraryId: 'l1', topLevel: false);

        self::assertNotSame($nullSearch->cacheKey(), $emptySearch->cacheKey(), 'null vs empty-string stay distinct');
        self::assertNotSame($nullSearch->cacheKey(), $topLevelFalse->cacheKey(), 'different field shapes stay distinct');
        self::assertNotSame(
            (new MediaQuery(genres: ['A', 'B']))->cacheKey(),
            (new MediaQuery(genres: ['B', 'A']))->cacheKey(),
            'list order is significant',
        );
    }

    /**
     * MediaStore::pageKey joins cacheKey . ':' . offset . ':' . limit, so a
     * raw colon inside a filter value must never survive encoding —
     * otherwise two different queries could share a page key.
     */
    public function testCacheKeyCarriesNoRawSeparatorsForPageKeyJoining(): void
    {
        $hostile = new MediaQuery(
            libraryId: 'a:b:c',
            search: 'x=1&y=2',
            sort: 'a&b:c',
            match: 'k=v',
        );

        $key = $hostile->cacheKey();

        self::assertStringNotContainsString(':', $key, 'pageKey joins with \':\', so no raw colon may survive');
        self::assertStringContainsString('search=x%3D1%26y%3D2', $key, 'value-internal = and & are escaped');
        self::assertStringStartsWith('libraryId=a%3Ab%3Ac&', $key);

        $pageKey = static fn (MediaQuery $q): string => $q->cacheKey() . ':' . $q->offset . ':' . $q->limit;
        $other = new MediaQuery(libraryId: 'a', search: '', sort: 'b%3Ac', match: '');
        self::assertNotSame($pageKey($hostile), $pageKey($other), 'page-key join stays unambiguous');
    }

    public function testTypesSerializeIntoParams(): void
    {
        $query = new MediaQuery(topLevel: true, types: ['movie', 'series']);

        self::assertSame(['movie', 'series'], $query->toParams()['types'], 'selected media types ride the browse request');

        $plain = new MediaQuery(topLevel: true);
        self::assertArrayNotHasKey('types', $plain->toParams(), 'the default (all types) stays absent from the wire');
    }

    public function testTypesRideTheCacheKey(): void
    {
        $movie = (new MediaQuery(topLevel: true, types: ['movie']))->cacheKey();
        $series = (new MediaQuery(topLevel: true, types: ['series']))->cacheKey();
        $any = (new MediaQuery(topLevel: true))->cacheKey();

        self::assertNotSame($movie, $series, 'different type filters must never share a cache page');
        self::assertNotSame($movie, $any, 'a type filter must never share the all-types cache page');
        self::assertStringContainsString('types%5B0%5D=movie', $movie, 'http_build_query bracket form for list fields');
    }

    public function testWithersCarryTypes(): void
    {
        $query = new MediaQuery(search: 'matrix', topLevel: true, types: ['movie'], limit: 50);

        self::assertSame(['movie'], $query->withOffset(50)->types, 'withOffset carries the type filter');
        self::assertSame(['movie'], $query->withLimit(24)->types, 'withLimit carries the type filter');
    }

    /**
     * [S-api-028 / finding console-api-032] The copyWith kernel's surface must
     * equal the constructor's: every constructor parameter is a legal override
     * key (COPY_KEYS) and is forwarded by copyDefaults(). Adding a field to
     * the constructor without teaching the kernel about it fails this pin —
     * the silent-drop the hand-spelled wither lists used to allow.
     */
    public function testKernelSurfaceEqualsConstructorSurface(): void
    {
        $ctorParams = array_map(
            static fn (\ReflectionParameter $p): string => $p->getName(),
            (new \ReflectionMethod(MediaQuery::class, '__construct'))->getParameters()
        );

        $copyKeys = (new \ReflectionClass(MediaQuery::class))->getConstant('COPY_KEYS');
        self::assertIsArray($copyKeys, 'COPY_KEYS is reachable for the pin');

        $defaultsMethod = new \ReflectionMethod(MediaQuery::class, 'copyDefaults');
        $defaults = $defaultsMethod->invoke(new MediaQuery());
        self::assertIsArray($defaults, 'copyDefaults() returns the forwarded map');

        self::assertSame(
            $ctorParams,
            $copyKeys,
            'every constructor parameter is a copyWith override key, in order — '
                . 'a new field cannot silently drop out of the kernel'
        );
        self::assertSame(
            $ctorParams,
            array_keys($defaults),
            'copyDefaults() forwards every constructor parameter, in order'
        );
    }
}
