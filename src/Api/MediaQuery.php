<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Api;

/**
 * An immutable `GET /api/v1/media` query. {@see MediaQuery::toParams()} renders
 * it to a parameter map, omitting anything unset so the URL stays clean.
 */
final readonly class MediaQuery
{
    /**
     * @param list<string> $genres
     * @param list<string> $ratings
     * @param list<string> $actors
     */
    public function __construct(
        public ?string $libraryId = null,
        public ?string $search = null,
        public ?string $parentId = null,
        public ?bool $topLevel = null,
        public ?string $sort = null,
        public ?string $order = null,
        public array $genres = [],
        public ?int $yearFrom = null,
        public ?int $yearTo = null,
        public array $ratings = [],
        public array $actors = [],
        /** @var list<string> media types to keep (server-validated against ItemRepository::TYPES) */
        public array $types = [],
        public ?string $match = null,
        public int $limit = 50,
        public int $offset = 0,
    ) {
    }

    /**
     * Creates a query for the home library rail (Anime/TV/Movies).
     * Sets topLevel=1 so the API returns series/season items with real posters
     * instead of individual episodes with stills.
     */
    public static function forLibrary(string $libraryId, int $limit = 50, int $offset = 0): self
    {
        return new self(libraryId: $libraryId, limit: $limit, offset: $offset, topLevel: true);
    }

    /**
     * The full set of keys {@see copyWith()} accepts — the constructor's own
     * parameter names, pinned. [S-api-028 / finding console-api-032]
     *
     * @var list<string>
     */
    private const COPY_KEYS = [
        'libraryId', 'search', 'parentId', 'topLevel', 'sort', 'order',
        'genres', 'yearFrom', 'yearTo', 'ratings', 'actors', 'types',
        'match', 'limit', 'offset',
    ];

    /**
     * [S-api-028 / finding console-api-032] The single copy-with kernel of
     * the with* family. Each wither used to hand-spell the whole 15-argument
     * named rebuild, so a field added to the constructor had to be added to
     * every wither by hand or it silently reset to its default on the next
     * paging step. Now there is one place to extend, and the test suite
     * pins {@see COPY_KEYS} and {@see copyDefaults()} against constructor
     * reflection so a new field cannot slip through uncarried.
     *
     * Unknown override keys throw: the kernel fails loud on a mistyped copy
     * rather than silently dropping it into the spread (same law as
     * {@see \Phlix\Console\App::copyWith()}).
     *
     * @phpstan-param array{
     *     libraryId?: ?string, search?: ?string, parentId?: ?string,
     *     topLevel?: ?bool, sort?: ?string, order?: ?string,
     *     genres?: list<string>, yearFrom?: ?int, yearTo?: ?int,
     *     ratings?: list<string>, actors?: list<string>,
     *     types?: list<string>, match?: ?string, limit?: int,
     *     offset?: int
     * } $overrides
     */
    private function copyWith(array $overrides): self
    {
        /** @var array<int, string> $keys */
        $keys = array_keys($overrides);
        foreach ($keys as $key) {
            if (!in_array($key, self::COPY_KEYS, true)) {
                throw new \InvalidArgumentException(
                    'MediaQuery::copyWith(): unknown override key ' . $key . '.'
                );
            }
        }

        return new self(...array_merge($this->copyDefaults(), $overrides));
    }

    /**
     * The complete constructor-value set forwarded from the current instance.
     *
     * @phpstan-return array{
     *     libraryId: ?string, search: ?string, parentId: ?string,
     *     topLevel: ?bool, sort: ?string, order: ?string,
     *     genres: list<string>, yearFrom: ?int, yearTo: ?int,
     *     ratings: list<string>, actors: list<string>,
     *     types: list<string>, match: ?string, limit: int,
     *     offset: int
     * }
     */
    private function copyDefaults(): array
    {
        return [
            'libraryId' => $this->libraryId,
            'search' => $this->search,
            'parentId' => $this->parentId,
            'topLevel' => $this->topLevel,
            'sort' => $this->sort,
            'order' => $this->order,
            'genres' => $this->genres,
            'yearFrom' => $this->yearFrom,
            'yearTo' => $this->yearTo,
            'ratings' => $this->ratings,
            'actors' => $this->actors,
            'types' => $this->types,
            'match' => $this->match,
            'limit' => $this->limit,
            'offset' => $this->offset,
        ];
    }

    public function withOffset(int $offset): self
    {
        return $this->copyWith(['offset' => $offset]);
    }

    public function withLimit(int $limit): self
    {
        return $this->copyWith(['limit' => $limit]);
    }

    /**
     * A stable identity for this query *ignoring paging* — the cache key a
     * store uses to group pages of the same filtered result set.
     *
     * The key is the plain percent-encoded filter string, not a digest: the
     * old json+sha1 cost was paid on every call (pageKey builds it per
     * lookup) for a value nobody outside this process ever reads — every
     * consumer is a process-local in-memory LruMap ({@see \Phlix\Console\Store\MediaStore}).
     * A digest adds no separation and hides the key's shape. http_build_query
     * self-labels each field, drops nulls (null is the only state that
     * renders as absence), and escapes ':' / '=' / '&' so the key stays
     * collision-free when pageKey joins paging onto it with ':'. The
     * separator is pinned because the default follows the
     * arg_separator.output ini — byte-stability across hosts demands an
     * explicit '&'. The value differs from the retired sha1 era; that is a
     * process-local cache-invalidation event only, no persisted keys exist.
     * Memoizing the string instead would mutate this readonly object on read;
     * page loops hoist the key out of the loop and serialize once per window
     * [S-api-032 / finding console-api-036, {@see \Phlix\Console\Store\MediaStore::ensureRange()}].
     */
    public function cacheKey(): string
    {
        self::keySerializationCount(1);

        return http_build_query([
            'libraryId' => $this->libraryId,
            'search' => $this->search,
            'parentId' => $this->parentId,
            'topLevel' => $this->topLevel,
            'sort' => $this->sort,
            'order' => $this->order,
            'genres' => $this->genres,
            'yearFrom' => $this->yearFrom,
            'yearTo' => $this->yearTo,
            'ratings' => $this->ratings,
            'actors' => $this->actors,
            'types' => $this->types,
            'match' => $this->match,
        ], arg_separator: '&');
    }

    /**
     * [S-api-032 / finding console-api-036] Serializations actually run by
     * {@see cacheKey()} in this process — the counter seam the store tests
     * pin with: one ensureRange window must pay the 13-field
     * http_build_query once, not once per covering page. cacheKey() bumps
     * it; a zero-argument read never does. The counter is process-wide and
     * never resets, so callers assert on deltas. It lives in a function-
     * local static because a readonly class cannot hold a mutable static
     * property — the class marker makes every declared property readonly.
     *
     * @internal Test seam; not part of the query's public shape.
     */
    public static function keySerializationCount(int $bump = 0): int
    {
        static $count = 0;
        $count += $bump;

        return $count;
    }

    /**
     * @return array<string,scalar|list<string>>
     */
    public function toParams(): array
    {
        $params = ['limit' => $this->limit, 'offset' => $this->offset];

        if ($this->libraryId !== null) {
            $params['libraryId'] = $this->libraryId;
        }
        if ($this->search !== null && $this->search !== '') {
            $params['search'] = $this->search;
        }
        if ($this->parentId !== null) {
            $params['parentId'] = $this->parentId;
        }
        if ($this->topLevel === true) {
            $params['topLevel'] = '1';
        }
        if ($this->sort !== null) {
            $params['sort'] = $this->sort;
        }
        if ($this->order !== null) {
            $params['order'] = $this->order;
        }
        if ($this->genres !== []) {
            $params['genres'] = $this->genres;
        }
        if ($this->yearFrom !== null) {
            $params['yearFrom'] = $this->yearFrom;
        }
        if ($this->yearTo !== null) {
            $params['yearTo'] = $this->yearTo;
        }
        if ($this->ratings !== []) {
            $params['ratings'] = $this->ratings;
        }
        if ($this->actors !== []) {
            $params['actors'] = $this->actors;
        }
        if ($this->types !== []) {
            $params['types'] = $this->types;
        }
        if ($this->match !== null) {
            $params['match'] = $this->match;
        }

        return $params;
    }
}
