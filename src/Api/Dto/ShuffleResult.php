<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Api\Dto;

/**
 * Result of a shuffle-play request, mirroring `POST /api/v1/shuffle`.
 *
 * The server answers with `{shuffled_ids: [...], mode: 'shuffle'|'single'}`
 * — the shuffled child IDs to queue, and whether the item was a container
 * ('shuffle') or a leaf played as itself ('single'). Degraded branches can
 * omit either key; {@see fromArray()} parses them at the API boundary with
 * the {@see Coerce} doctrine so every downstream success handler receives a
 * total value (empty list + 'shuffle' default) instead of fataling on a
 * missing array key in a strict-typed message constructor.
 *
 * @internal
 */
final readonly class ShuffleResult
{
    /**
     * @param list<string> $shuffledIds The shuffled media item IDs to play.
     * @param string       $mode        'shuffle' for containers, 'single' for leaf items.
     */
    public function __construct(
        public array $shuffledIds,
        public string $mode,
    ) {
    }

    /**
     * Defensive boundary parse: a non-array or missing `shuffled_ids` yields
     * an empty list and only genuine string entries survive (IDs are opaque
     * keys handed back to the server, not display text, so they pass through
     * un-sanitized — the same filter the raw client mapping applied before
     * this DTO existed). A missing or empty `mode` falls back to 'shuffle'.
     *
     * @param array<string,mixed> $data
     */
    public static function fromArray(array $data): self
    {
        /** @var list<string> $shuffledIds */
        $shuffledIds = [];
        foreach (Coerce::map($data['shuffled_ids'] ?? null) as $id) {
            if (is_string($id)) {
                $shuffledIds[] = $id;
            }
        }

        return new self($shuffledIds, Coerce::str($data['mode'] ?? null) ?: 'shuffle');
    }
}
