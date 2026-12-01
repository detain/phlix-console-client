<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Api\Dto;

/**
 * A page of books, mirroring the server's `/books` shape
 * `{books:[…], limit, offset}`.
 *
 * The server returns NO total count (the list is capped at the requested
 * `limit`, or up to 1000 across libraries when no `library_id` is given), so
 * unlike {@see MediaPage} this DTO has no `total`. Its `books` are raw rows
 * mapped through {@see Book::fromArray()}. The `limit`/`offset` trio parse is
 * shared via {@see PageEnvelope}: a missing server `limit` reads as the
 * returned page length, not 0 (unified with the other page DTOs,
 * phlix-console-api-030). Immutable.
 */
final readonly class BookPage
{
    /**
     * @param list<Book> $books
     */
    public function __construct(
        public array $books,
        public int $limit,
        public int $offset,
    ) {
    }

    /**
     * @param array<string,mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $books = [];
        foreach (Coerce::map($data['books'] ?? null) as $row) {
            if (is_array($row)) {
                $books[] = Book::fromArray($row);
            }
        }

        $page = PageEnvelope::fromArray($data, count($books));

        return new self(
            books: $books,
            limit: $page->limit,
            offset: $page->offset,
        );
    }
}
