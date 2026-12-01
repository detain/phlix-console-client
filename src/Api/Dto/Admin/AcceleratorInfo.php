<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Api\Dto\Admin;

use Phlix\Console\Api\Dto\Coerce;

/**
 * One detected hardware accelerator with its available encoders.
 *
 * Fields pass the {@see Coerce} ingest boundary (api-dto-coercion rule): the
 * server may shape `isHardware` as bool/tinyint and every display string is
 * neutralised for terminal control sequences at parse time.
 */
final readonly class AcceleratorInfo
{
    /**
     * @param list<string> $encoders
     */
    public function __construct(
        public string $name,
        public array $encoders,
        public bool $isHardware,
    ) {
    }

    /**
     * @param array<array-key,mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            name: Coerce::str($data['name'] ?? null, 'Unknown'),
            encoders: Coerce::stringList($data['encoders'] ?? null),
            isHardware: Coerce::bool($data['isHardware'] ?? false),
        );
    }

    /**
     * Decode an `accelerators` field into a list of infos.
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
