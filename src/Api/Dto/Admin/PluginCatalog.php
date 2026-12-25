<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Api\Dto\Admin;

use Phlix\Console\Api\Dto\Coerce;

/**
 * One catalog source's contents, mirroring a `catalogs[]` entry from
 * `GET /api/v1/admin/plugins/catalog`: `{source(string), name(string),
 * plugins:[entry]}`. Each entry is mapped to a {@see CatalogPlugin}.
 *
 * Immutable; the tolerant `fromArray` defaults a missing/non-array `plugins`
 * payload to an empty list and skips non-array rows.
 */
final readonly class PluginCatalog
{
    /**
     * @param list<CatalogPlugin> $plugins
     */
    public function __construct(
        public string $source,
        public string $name,
        public array $plugins,
    ) {
    }

    /**
     * @param array<array-key,mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            source: Coerce::str($data['source'] ?? ''),
            name: Coerce::str($data['name'] ?? ''),
            plugins: CatalogPlugin::listFromArray($data['plugins'] ?? null),
        );
    }

    /**
     * Decode the catalog response's `catalogs` list, dropping non-array rows.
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
