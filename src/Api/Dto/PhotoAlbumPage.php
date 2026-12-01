<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Api\Dto;

/**
 * A page of photo albums, mirroring the server's `/photo/albums` shape
 * `{albums:[…], total, limit, offset}`. Albums are raw rows mapped through
 * {@see PhotoAlbum::fromArray()}. The `limit`/`offset`/`total` trio parse and
 * the paging rule are shared via {@see PageEnvelope}. Immutable.
 */
final readonly class PhotoAlbumPage
{
    /**
     * @param list<PhotoAlbum> $albums
     */
    public function __construct(
        public array $albums,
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
        $albums = [];
        foreach (Coerce::map($data['albums'] ?? null) as $row) {
            if (is_array($row)) {
                $albums[] = PhotoAlbum::fromArray($row);
            }
        }

        $page = PageEnvelope::fromArray($data, count($albums));

        return new self(
            albums: $albums,
            total: $page->total,
            limit: $page->limit,
            offset: $page->offset,
        );
    }

    /** Whether more albums exist beyond this page. */
    public function hasMore(): bool
    {
        return PageEnvelope::hasMoreBeyond($this->offset, count($this->albums), $this->total);
    }
}
