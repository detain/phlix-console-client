<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Api\Dto\Admin;

use Phlix\Console\Api\Dto\Coerce;

/**
 * One item inside a duplicate group from `GET .../libraries/{id}/duplicates`.
 *
 * Rows arrive inside {@see DuplicateGroup} payloads (`primary` and each
 * `duplicates` entry) as `{id, name, url, ...}` — the extra keys are not
 * modelled because the console never renders them. Both strings are sanitized
 * at the boundary; `name` falls back to the id when absent, empty or pure
 * control payload (the display placeholder stays screen-side, this guarantee
 * is the data rule: an item with any honest id never asks its consumer to
 * invent a label). Immutable.
 */
final readonly class DuplicateItem
{
    public function __construct(
        public string $id,
        public string $name,
    ) {
    }

    /**
     * @param array<array-key,mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $id = Coerce::str($data['id'] ?? null);

        return new self(
            id: $id,
            name: Coerce::nstr($data['name'] ?? null) ?? $id,
        );
    }

    /**
     * Decode a `duplicates` list, dropping non-array rows whole.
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
}
