<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Api\Dto;

/**
 * A page of music artists, mirroring the server's `/music/artists` shape
 * `{artists:[…], total, limit, offset}`. Artists are raw rows mapped through
 * {@see MusicArtist::fromArray()}. The `limit`/`offset`/`total` trio parse and
 * the paging rule are shared via {@see PageEnvelope}. Immutable.
 */
final readonly class MusicArtistPage
{
    /**
     * @param list<MusicArtist> $artists
     */
    public function __construct(
        public array $artists,
        public int $total,
        public int $limit,
        public int $offset,
    ) {
    }

    /**
     * @param array<string,mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $artists = [];
        foreach (Coerce::map($data['artists'] ?? null) as $row) {
            if (is_array($row)) {
                $artists[] = MusicArtist::fromArray($row);
            }
        }

        $page = PageEnvelope::fromArray($data, count($artists));

        return new self(
            artists: $artists,
            total: $page->total,
            limit: $page->limit,
            offset: $page->offset,
        );
    }

    /** Whether more artists exist beyond this page. */
    public function hasMore(): bool
    {
        return PageEnvelope::hasMoreBeyond($this->offset, count($this->artists), $this->total);
    }
}
