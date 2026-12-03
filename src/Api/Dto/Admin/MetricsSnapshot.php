<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Api\Dto\Admin;

use Phlix\Console\Api\Dto\Coerce;

/**
 * The live metrics snapshot from `GET /api/v1/admin/metrics/snapshot`.
 *
 * Mirrors the {@see \Phlix\Server\Http\Controllers\Stats\MetricsController}
 * snapshot object ({bytes_in_per_sec, bytes_out_per_sec, active_connections,
 * requests_per_sec, error_rate, p50_ms, p95_ms, p99_ms}); {@see
 * \Phlix\Console\Api\ApiClient::decode()} strips the `{success, data}`
 * envelope, so the rail receives the snapshot map itself. Every field passes
 * the {@see Coerce} ingest boundary: absent, null or non-numeric shapes land
 * on the zero default, so the screen reads real numbers without guard code.
 * Immutable.
 */
final readonly class MetricsSnapshot
{
    public function __construct(
        public float $bytesInPerSec,
        public float $bytesOutPerSec,
        public int $activeConnections,
        public float $requestsPerSec,
        public float $errorRate,
        public float $p50Ms,
        public float $p95Ms,
        public float $p99Ms,
    ) {
    }

    /**
     * @param array<array-key,mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            bytesInPerSec: Coerce::float($data['bytes_in_per_sec'] ?? null),
            bytesOutPerSec: Coerce::float($data['bytes_out_per_sec'] ?? null),
            activeConnections: Coerce::int($data['active_connections'] ?? null),
            requestsPerSec: Coerce::float($data['requests_per_sec'] ?? null),
            errorRate: Coerce::float($data['error_rate'] ?? null),
            p50Ms: Coerce::float($data['p50_ms'] ?? null),
            p95Ms: Coerce::float($data['p95_ms'] ?? null),
            p99Ms: Coerce::float($data['p99_ms'] ?? null),
        );
    }

    /** The all-zeros snapshot (an empty `data: []` payload). */
    public static function zero(): self
    {
        return self::fromArray([]);
    }
}
