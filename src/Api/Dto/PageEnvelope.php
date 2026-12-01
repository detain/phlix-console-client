<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Api\Dto;

/**
 * The shared paging envelope behind all six *Page DTOs (book, audiobook,
 * media, album, photo-album, music-artist).
 *
 * Every server list response repeats the same `{list, total, limit, offset}`
 * envelope, differing only in the list key and the row mapper. Each DTO used
 * to re-implement the trio parse and two of them drifted: BookPage and
 * AudiobookPage read a missing `limit` as 0 while the other four read it as
 * the returned page length — the copy-paste pathology this VO closes
 * [phlix-console-api-030]. This class is now the single parser and the single
 * paging rule; the DTOs keep their typed row lists and public shapes.
 *
 * Uniform default law (all six DTOs):
 * - a missing/null/non-numeric `limit` reads as the page length — never 0,
 *   so a populated page without a server limit cannot divide-by-limit;
 * - a missing/null/non-numeric `total` reads as the page length;
 * - a missing/null/non-numeric `offset` reads as 0.
 *
 * Immutable.
 */
final readonly class PageEnvelope
{
    public function __construct(
        public int $offset,
        public int $limit,
        public int $total,
    ) {
    }

    /**
     * Parse the envelope trio from a server page payload.
     *
     * @param array<string,mixed> $data       the raw decoded page object
     * @param int                 $pageLength number of list rows the caller mapped
     */
    public static function fromArray(array $data, int $pageLength): self
    {
        return new self(
            offset: Coerce::int($data['offset'] ?? 0),
            limit: Coerce::int($data['limit'] ?? $pageLength, $pageLength),
            total: Coerce::int($data['total'] ?? $pageLength, $pageLength),
        );
    }

    /**
     * The single paging rule shared by the DTOs that expose `total`: does a
     * page of $pageLength rows starting at $offset leave items behind it?
     */
    public static function hasMoreBeyond(int $offset, int $pageLength, int $total): bool
    {
        return $offset + $pageLength < $total;
    }
}
