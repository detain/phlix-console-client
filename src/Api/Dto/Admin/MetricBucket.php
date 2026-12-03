<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Api\Dto\Admin;

use Phlix\Console\Api\Dto\Coerce;

/**
 * One time bucket from `GET /api/v1/admin/metrics/history`.
 *
 * The {@see \Phlix\Server\Http\Controllers\Stats\MetricsController} row is
 * `{bucket, bytes_in, bytes_out, requests, errors, p50_ms, p95_ms}`. `bucket`
 * is the server-clock datetime string (e.g. `2026-12-01 10:00:00`) that
 * MetricsRepository shapes with `FROM_UNIXTIME`; a legacy row may still carry
 * a numeric epoch. {@see self::clockLabel()} renders the minute-of-day from
 * either shape WITHOUT re-basing it: the string is server wall-clock text, so
 * it is shown as authored; only a numeric epoch is read back as a timestamp
 * and then formatted with `gmdate` (a UTC basis, disclosed), because a bucket
 * epoch has no client-side timezone to attribute it to. Immutable.
 */
final readonly class MetricBucket
{
    public function __construct(
        public string $bucket,
        public int $bytesIn,
        public int $bytesOut,
        public int $requests,
        public int $errors,
        public float $p50Ms,
        public float $p95Ms,
    ) {
    }

    /**
     * @param array<array-key,mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            bucket: Coerce::str($data['bucket'] ?? ''),
            bytesIn: Coerce::int($data['bytes_in'] ?? null),
            bytesOut: Coerce::int($data['bytes_out'] ?? null),
            requests: Coerce::int($data['requests'] ?? null),
            errors: Coerce::int($data['errors'] ?? null),
            p50Ms: Coerce::float($data['p50_ms'] ?? null),
            p95Ms: Coerce::float($data['p95_ms'] ?? null),
        );
    }

    /**
     * Decode the history rail's stripped list into buckets.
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
     * The bucket's minute-of-day label, `HH:MM`.
     *
     * A datetime string (the live server shape) has its `HH:MM` slice read
     * positionally — never re-formatted through a timezone, so a server-
     * authored minute is not silently shifted into host-local. A numeric
     * legacy epoch is formatted with `gmdate` (UTC basis). Anything else falls
     * back to the sanitized bucket text; a caller never sees a blank cell.
     */
    public function clockLabel(): string
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}[ T](\d{2}:\d{2})/', $this->bucket, $m) === 1) {
            return $m[1];
        }

        $epoch = Coerce::nint($this->bucket);
        if ($epoch !== null) {
            return gmdate('H:i', $epoch);
        }

        return $this->bucket;
    }
}
