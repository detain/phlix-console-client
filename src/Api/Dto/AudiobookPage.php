<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Api\Dto;

/**
 * A page of audiobooks, mirroring the server's `/audiobooks` shape
 * `{audiobooks:[…], limit, offset}`.
 *
 * The server sends NO total count (the list is capped server-side at 100), so
 * like {@see BookPage} this DTO has no `total`. Its `audiobooks` are raw list
 * rows mapped through {@see Audiobook::fromArray()}. The `limit`/`offset` trio
 * parse is shared via {@see PageEnvelope}: a missing server `limit` reads as
 * the returned page length, not 0 (unified with the other page DTOs,
 * phlix-console-api-030). Immutable.
 */
final readonly class AudiobookPage
{
    /**
     * @param list<Audiobook> $audiobooks
     */
    public function __construct(
        public array $audiobooks,
        public int $limit,
        public int $offset,
    ) {
    }

    /**
     * @param array<string,mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $audiobooks = [];
        foreach (Coerce::map($data['audiobooks'] ?? null) as $row) {
            if (is_array($row)) {
                $audiobooks[] = Audiobook::fromArray($row);
            }
        }

        $page = PageEnvelope::fromArray($data, count($audiobooks));

        return new self(
            audiobooks: $audiobooks,
            limit: $page->limit,
            offset: $page->offset,
        );
    }
}
