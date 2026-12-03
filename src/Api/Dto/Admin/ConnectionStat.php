<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Api\Dto\Admin;

use Phlix\Console\Api\Dto\Coerce;

/**
 * One live WebSocket connection from `GET /api/v1/admin/metrics/connections`.
 *
 * Mirrors the {@see \Phlix\Server\Http\Controllers\Stats\MetricsController}
 * descriptor row `{id, kind, user_id, remote_ip, opened_at}`. Every string is
 * neutralised for terminal control sequences at parse ({@see Coerce} ingest
 * law) — a hostile client-supplied user id or IP can never paint escapes into
 * the frame; `opened_at` is the server-shaped epoch int. Immutable.
 */
final readonly class ConnectionStat
{
    public function __construct(
        public string $id,
        public string $kind,
        public string $userId,
        public string $remoteIp,
        public int $openedAt,
    ) {
    }

    /**
     * @param array<array-key,mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            id: Coerce::str($data['id'] ?? ''),
            kind: Coerce::str($data['kind'] ?? ''),
            userId: Coerce::str($data['user_id'] ?? ''),
            remoteIp: Coerce::str($data['remote_ip'] ?? ''),
            openedAt: Coerce::int($data['opened_at'] ?? null),
        );
    }

    /**
     * Decode the connections rail's stripped list into descriptors.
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
