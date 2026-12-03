<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Api\Dto\Admin;

use Phlix\Console\Api\Dto\Admin\MetricsSnapshot;
use PHPUnit\Framework\TestCase;

final class MetricsSnapshotTest extends TestCase
{
    public function testMapsAFullSnapshot(): void
    {
        $snapshot = MetricsSnapshot::fromArray([
            'bytes_in_per_sec' => 1234.5,
            'bytes_out_per_sec' => 6789.0,
            'active_connections' => 3,
            'requests_per_sec' => 12.0,
            'error_rate' => 0.42,
            'p50_ms' => 5,
            'p95_ms' => 18.75,
            'p99_ms' => '41.5',
        ]);

        self::assertSame(1234.5, $snapshot->bytesInPerSec);
        self::assertSame(6789.0, $snapshot->bytesOutPerSec);
        self::assertSame(3, $snapshot->activeConnections);
        self::assertSame(12.0, $snapshot->requestsPerSec);
        self::assertSame(0.42, $snapshot->errorRate);
        self::assertSame(5.0, $snapshot->p50Ms);
        self::assertSame(18.75, $snapshot->p95Ms);
        self::assertSame(41.5, $snapshot->p99Ms, 'a numeric string arrives as a float');
    }

    public function testDefaultsEveryMissingKey(): void
    {
        self::assertEquals(MetricsSnapshot::zero(), MetricsSnapshot::fromArray([]));
        self::assertSame(0.0, MetricsSnapshot::zero()->bytesInPerSec);
        self::assertSame(0, MetricsSnapshot::zero()->activeConnections);
    }

    public function testCoercesHostileShapesToZero(): void
    {
        $snapshot = MetricsSnapshot::fromArray([
            'bytes_in_per_sec' => ['nested'],
            'active_connections' => 'not-a-number',
            'p95_ms' => null,
        ]);

        self::assertSame(0.0, $snapshot->bytesInPerSec);
        self::assertSame(0, $snapshot->activeConnections);
        self::assertSame(0.0, $snapshot->p95Ms);
    }
}
