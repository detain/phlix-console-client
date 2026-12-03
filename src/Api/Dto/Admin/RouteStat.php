<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Api\Dto\Admin;

use Phlix\Console\Api\Dto\Coerce;

/**
 * One top-route row from `GET /api/v1/admin/metrics/routes`.
 *
 * Mirrors the {@see \Phlix\Server\Http\Controllers\Stats\MetricsController}
 * descriptor `{route, method, request_count, error_count, avg_latency_ms,
 * p95_ms}`. `route` and `method` are sanitized at parse (the {@see Coerce}
 * ingest law) and may be empty when the server omits them — the consuming
 * screen renders its `?`/`/?` placeholders from the empty strings. Immutable.
 */
final readonly class RouteStat
{
    public function __construct(
        public string $route,
        public string $method,
        public int $requestCount,
        public int $errorCount,
        public float $avgLatencyMs,
        public float $p95Ms,
    ) {
    }

    /**
     * @param array<array-key,mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            route: Coerce::str($data['route'] ?? ''),
            method: Coerce::str($data['method'] ?? ''),
            requestCount: Coerce::int($data['request_count'] ?? null),
            errorCount: Coerce::int($data['error_count'] ?? null),
            avgLatencyMs: Coerce::float($data['avg_latency_ms'] ?? null),
            p95Ms: Coerce::float($data['p95_ms'] ?? null),
        );
    }

    /**
     * Decode the routes rail's stripped list into descriptors.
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
