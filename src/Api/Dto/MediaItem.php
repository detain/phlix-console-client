<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Api\Dto;

/**
 * A media item, mirroring the server's shaped media-item schema
 * (MediaItemShaper::shape / shapeDetail). Immutable.
 *
 * `streamUrl` is only present on the single-item detail endpoint (a signed
 * URL); it is null in list responses.
 *
 * Resume positions: the server emits a per-user `user_data` block on list
 * rows (watched + position/duration ticks + progress) and on the detail
 * envelope (favorite/rating/like_level/watched, no ticks); the shaped row
 * itself carries NO top-level state keys. Every per-user field — flags and
 * tick fields (`position_ticks` / `duration_ticks`, scale 10_000_000 per
 * second) alike — is read from that nested block in the single pass this
 * DTO makes, which is what fills {@see self::$resumePositionTicks} /
 * {@see self::$resumeDurationTicks} below; a flat top-level tick key is
 * consulted only as a fallback for pre-nesting payloads. A row the server
 * sent without a per-user block leaves the state fields on their defaults.
 */
final readonly class MediaItem
{
    /**
     * @param list<string> $genres
     * @param list<CastMember>|null $cast
     * @param list<CrewMember>|null $crew
     */
    public function __construct(
        public string $id,
        public string $name,
        public string $sortTitle,
        public string $type,
        public ?string $path,
        public ?string $posterUrl,
        public ?string $posterSrcset,
        public array $genres,
        public ?int $year,
        public ?string $rating,
        public ?int $runtime,
        public ?int $duration,
        public ?string $overview,
        public ?array $cast,
        public ?array $crew,
        public ?string $parentId,
        public ?int $seasonNumber,
        public ?int $episodeNumber,
        public ?string $episodeTitle,
        public ?string $streamUrl,
        public ?string $createdAt,
        public ?string $updatedAt,
        public bool $isFavorite = false,
        public bool $watched = false,
        public int $likeLevel = 0,
        public ?int $resumePositionTicks = null,
        public ?int $resumeDurationTicks = null,
        /** The signed user rating from `user_data.rating` (1-10), distinct from the content `$rating`. */
        public ?int $userRating = null,
    ) {
    }

    /**
     * Build from a shaped media item (the `items[]` / `item` server shape).
     *
     * Per-user state comes from the nested `user_data` block the server
     * attaches; the shaped row has no top-level state keys, and flat tick
     * keys are read only as a pre-nesting-payload fallback.
     *
     * @param array<array-key,mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $userData = Coerce::map($data['user_data'] ?? null);

        return new self(
            id: Coerce::str($data['id'] ?? ''),
            name: Coerce::str($data['name'] ?? ''),
            sortTitle: Coerce::str($data['sort_title'] ?? ($data['name'] ?? '')),
            type: Coerce::str($data['type'] ?? 'movie', 'movie'),
            path: Coerce::nstr($data['path'] ?? null),
            posterUrl: Coerce::nstr($data['poster_url'] ?? null),
            posterSrcset: Coerce::nstr($data['poster_srcset'] ?? null),
            genres: Coerce::stringList($data['genres'] ?? []),
            year: Coerce::nint($data['year'] ?? null),
            rating: Coerce::nstr($data['rating'] ?? null),
            runtime: Coerce::nint($data['runtime'] ?? null),
            duration: Coerce::nint($data['duration'] ?? null),
            overview: Coerce::nstr($data['overview'] ?? null),
            cast: Coerce::castList($data['cast'] ?? []),
            crew: Coerce::crewList($data['crew'] ?? []),
            parentId: Coerce::nstr($data['parent_id'] ?? null),
            seasonNumber: Coerce::nint($data['season_number'] ?? null),
            episodeNumber: Coerce::nint($data['episode_number'] ?? null),
            episodeTitle: Coerce::nstr($data['episode_title'] ?? null),
            streamUrl: Coerce::nstr($data['stream_url'] ?? null),
            createdAt: Coerce::nstr($data['created_at'] ?? null),
            updatedAt: Coerce::nstr($data['updated_at'] ?? null),
            isFavorite: Coerce::bool($userData['favorite'] ?? false),
            watched: Coerce::bool($userData['watched'] ?? false),
            likeLevel: self::coerceLikeLevel($userData['like_level'] ?? null),
            userRating: Coerce::nint($userData['rating'] ?? null),
            // The server nests the ticks in `user_data`; the flat top-level
            // key is a fallback for pre-nesting payloads only.
            resumePositionTicks: Coerce::nint($userData['position_ticks'] ?? ($data['position_ticks'] ?? null)),
            resumeDurationTicks: Coerce::nint($userData['duration_ticks'] ?? ($data['duration_ticks'] ?? null)),
        );
    }

    /**
     * Coerce a like_level value to the valid [-2, 2] integer range.
     *
     * Parsing is delegated to {@see Coerce::int()} — the same numeric SSOT
     * every other field in this DTO already uses: ints/floats/numeric strings
     * convert, anything else (null, bools, arrays, non-numeric strings such as
     * "false") lands on the 0 default, then the value is clamped to range.
     *
     * @param mixed $value
     */
    private static function coerceLikeLevel(mixed $value): int
    {
        $int = Coerce::int($value);

        return match (true) {
            $int < -2 => -2,
            $int > 2 => 2,
            default => $int,
        };
    }

    /**
     * Build from a continue-watching row, whose media fields live in a nested
     * decoded `metadata` map and which uses `media_item_id` / `season` /
     * `episode` / `duration_seconds` instead of the shaped names.
     *
     * @param array<string,mixed> $row
     */
    public static function fromContinueWatching(array $row): self
    {
        $meta = Coerce::map($row['metadata'] ?? null);
        $userData = Coerce::map($row['user_data'] ?? null);

        return new self(
            id: Coerce::str($row['media_item_id'] ?? ($row['id'] ?? '')),
            name: Coerce::str($row['name'] ?? ''),
            sortTitle: Coerce::str($row['name'] ?? ''),
            type: Coerce::str($row['type'] ?? 'movie', 'movie'),
            path: null,
            // Prefer the top-level re-minted poster_url (fresh signature) and fall
            // back to the nested metadata value; the server copies the re-minted URL
            // into metadata too, but reading the top-level field is defense-in-depth
            // and works even before that server fix deploys.
            posterUrl: Coerce::nstr($row['poster_url'] ?? ($meta['poster_url'] ?? null)),
            posterSrcset: null,
            genres: Coerce::stringList($meta['genres'] ?? []),
            year: Coerce::nint($meta['year'] ?? null),
            rating: Coerce::nstr($meta['rating'] ?? null),
            runtime: Coerce::nint($meta['runtime'] ?? null),
            duration: Coerce::nint($meta['duration_seconds'] ?? null),
            overview: Coerce::nstr($meta['overview'] ?? null),
            cast: Coerce::castList($meta['cast'] ?? []),
            crew: Coerce::crewList($meta['crew'] ?? []),
            parentId: null,
            seasonNumber: Coerce::nint($meta['season'] ?? null),
            episodeNumber: Coerce::nint($meta['episode'] ?? null),
            episodeTitle: Coerce::nstr($meta['episode_title'] ?? null),
            streamUrl: null,
            createdAt: Coerce::nstr($row['created_at'] ?? null),
            updatedAt: Coerce::nstr($row['updated_at'] ?? null),
            isFavorite: Coerce::bool($userData['favorite'] ?? false),
            watched: Coerce::bool($userData['watched'] ?? false),
            likeLevel: self::coerceLikeLevel($userData['like_level'] ?? null),
            userRating: Coerce::nint($userData['rating'] ?? null),
            // Continue-watching rows carry the ticks top-level; today the server
            // attaches no per-user block to them, so the state fields land on
            // their defaults until it does.
            resumePositionTicks: Coerce::nint($row['position_ticks'] ?? null),
            resumeDurationTicks: Coerce::nint($row['duration_ticks'] ?? null),
        );
    }

    /**
     * Copy with the watched flag replaced — every other field carried forward.
     */
    public function withWatched(bool $watched): self
    {
        return new self(
            id: $this->id,
            name: $this->name,
            sortTitle: $this->sortTitle,
            type: $this->type,
            path: $this->path,
            posterUrl: $this->posterUrl,
            posterSrcset: $this->posterSrcset,
            genres: $this->genres,
            year: $this->year,
            rating: $this->rating,
            runtime: $this->runtime,
            duration: $this->duration,
            overview: $this->overview,
            cast: $this->cast,
            crew: $this->crew,
            parentId: $this->parentId,
            seasonNumber: $this->seasonNumber,
            episodeNumber: $this->episodeNumber,
            episodeTitle: $this->episodeTitle,
            streamUrl: $this->streamUrl,
            createdAt: $this->createdAt,
            updatedAt: $this->updatedAt,
            isFavorite: $this->isFavorite,
            watched: $watched,
            likeLevel: $this->likeLevel,
            resumePositionTicks: $this->resumePositionTicks,
            resumeDurationTicks: $this->resumeDurationTicks,
            userRating: $this->userRating,
        );
    }

    /**
     * Continue-watching progress as a fraction in [0, 1], or null when the
     * item carries no usable resume data. Null means "draw no progress row",
     * not "draw an empty one" — a card renderer omits the row entirely and
     * the grid pads the reserved height itself, so an item without resume
     * data renders byte-identical to one that never had the fields.
     */
    public function resumeProgress(): ?float
    {
        $position = $this->resumePositionTicks;
        $duration = $this->resumeDurationTicks;

        if ($position === null || $duration === null || $position <= 0 || $duration <= 0) {
            return null;
        }

        return max(0.0, min(1.0, $position / $duration));
    }

    /** Whether this item has a child hierarchy worth drilling into. */
    public function isContainer(): bool
    {
        return $this->type === 'series' || $this->type === 'season';
    }
}
