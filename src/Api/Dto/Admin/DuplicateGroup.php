<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Api\Dto\Admin;

use Phlix\Console\Api\Dto\Coerce;

/**
 * One duplicate group from `GET .../libraries/{id}/duplicates`.
 *
 * The controller answers with a BARE `{groups: [...]}` object (no envelope)
 * whose rows are `{canonical_key, type, library_id, primary, duplicates}`.
 * S-admin-22c closes the typed-consumption swap: every scalar is sanitized at
 * this boundary (no per-key `Coerce` archaeology survives screen-side), a
 * missing/non-array `primary` degrades to the empty item, a non-array
 * `duplicates` value degrades to the empty list, and hostile non-array group
 * rows are dropped whole. Immutable.
 */
final readonly class DuplicateGroup
{
    /**
     * @param list<DuplicateItem> $duplicates
     */
    public function __construct(
        public string $canonicalKey,
        public string $type,
        public string $libraryId,
        public DuplicateItem $primary,
        public array $duplicates,
    ) {
    }

    /**
     * @param array<array-key,mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $primary = $data['primary'] ?? null;

        return new self(
            canonicalKey: Coerce::str($data['canonical_key'] ?? null),
            type: Coerce::str($data['type'] ?? null),
            libraryId: Coerce::str($data['library_id'] ?? null),
            primary: is_array($primary) ? DuplicateItem::fromArray($primary) : new DuplicateItem('', ''),
            duplicates: DuplicateItem::listFromArray($data['duplicates'] ?? null),
        );
    }

    /**
     * Decode the closure body's `groups` list, dropping non-array rows.
     *
     * @return list<self>
     */
    public static function listFromArray(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        $out = [];
        foreach ($value as $row) {
            if (is_array($row)) {
                $out[] = self::fromArray($row);
            }
        }

        return $out;
    }

    /**
     * The ids the merge command re-parents, in wire order. Items whose id
     * absentised to nothing (a row with no honest id cannot be merged) are
     * skipped, matching the pre-DTO `Coerce::stringList` law.
     *
     * @return list<string>
     */
    public function duplicateIds(): array
    {
        $ids = [];
        foreach ($this->duplicates as $item) {
            if ($item->id !== '') {
                $ids[] = $item->id;
            }
        }

        return $ids;
    }
}
