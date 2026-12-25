<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Api\Dto\Admin;

use Phlix\Console\Api\Dto\Coerce;

/**
 * The counters a duplicate-merge answered with, mirroring
 * `POST /api/v1/admin/media/merge` → `{moved(int), deleted(int)}`.
 *
 * S-cadmin-042 (finding console-admin-058) retires the anonymous
 * `array{moved:int,deleted:int}` hand-indexed shape the rail used to resolve:
 * the merge POST is the ONE admin rail whose success payload was re-indexed
 * per-key at every consumer, so the DTO coercion law now holds here too —
 * both counters pass {@see Coerce::int()} at this boundary (the server shapes
 * them as ints or numeric strings depending on the code path, and a degraded
 * branch may omit either key) and screens read typed fields. Immutable.
 */
final readonly class MergeResult
{
    public function __construct(
        public int $moved,
        public int $deleted,
    ) {
    }

    /**
     * @param array<array-key,mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            moved: Coerce::int($data['moved'] ?? 0),
            deleted: Coerce::int($data['deleted'] ?? 0),
        );
    }
}
