<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Api\Dto;

/**
 * A page of media items, mirroring `GET /api/v1/media`'s
 * `{items, total, offset, limit}` shape. The `limit`/`offset`/`total` trio
 * parse and the paging rule are shared via {@see PageEnvelope}. Immutable.
 */
final readonly class MediaPage
{
    /**
     * @param list<MediaItem> $items
     */
    public function __construct(
        public array $items,
        public int $total,
        public int $offset,
        public int $limit,
    ) {
    }

    /**
     * @param array<string,mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $items = [];
        foreach (Coerce::map($data['items'] ?? null) as $row) {
            if (is_array($row)) {
                $items[] = MediaItem::fromArray($row);
            }
        }

        $page = PageEnvelope::fromArray($data, count($items));

        return new self(
            items: $items,
            total: $page->total,
            offset: $page->offset,
            limit: $page->limit,
        );
    }

    /** Whether more items exist beyond this page. */
    public function hasMore(): bool
    {
        return PageEnvelope::hasMoreBeyond($this->offset, count($this->items), $this->total);
    }

    /**
     * Copy with the one item matching `$id` flipped to `$watched`, or null
     * when this page holds no item that would change — the caller keeps its
     * cached original then. [phlix-console-screens-063]
     */
    public function patchedWatched(string $id, bool $watched): ?self
    {
        $items = $this->items;
        $changed = false;
        foreach ($items as $index => $item) {
            if ($item->id === $id && $item->watched !== $watched) {
                $items[$index] = $item->withWatched($watched);
                $changed = true;
                break;
            }
        }
        if (!$changed) {
            return null;
        }

        return new self(items: $items, total: $this->total, offset: $this->offset, limit: $this->limit);
    }
}
