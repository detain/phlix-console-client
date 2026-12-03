<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Api\Dto\Admin;

use Phlix\Console\Api\Dto\Admin\RouteStat;
use PHPUnit\Framework\TestCase;

final class RouteStatTest extends TestCase
{
    public function testMapsAFullRow(): void
    {
        $stat = RouteStat::fromArray([
            'route' => '/api/v1/media',
            'method' => 'GET',
            'request_count' => 90,
            'error_count' => 2,
            'avg_latency_ms' => 4.25,
            'p95_ms' => 18,
        ]);

        self::assertSame('/api/v1/media', $stat->route);
        self::assertSame('GET', $stat->method);
        self::assertSame(90, $stat->requestCount);
        self::assertSame(2, $stat->errorCount);
        self::assertSame(4.25, $stat->avgLatencyMs);
        self::assertSame(18.0, $stat->p95Ms);
    }

    public function testDefaultsEveryMissingKey(): void
    {
        $stat = RouteStat::fromArray([]);

        self::assertSame('', $stat->route);
        self::assertSame('', $stat->method);
        self::assertSame(0, $stat->requestCount);
        self::assertSame(0.0, $stat->p95Ms);
    }

    public function testCoercesHostileShapes(): void
    {
        $stat = RouteStat::fromArray([
            'route' => "/api/v1/media\e[2J",
            'method' => ['nested'],
            'request_count' => '90',
            'avg_latency_ms' => 'nonsense',
        ]);

        self::assertSame('/api/v1/media', $stat->route, 'the escape tail is stripped at parse');
        self::assertSame('', $stat->method);
        self::assertSame(90, $stat->requestCount, 'a numeric string coerces per the server mixed shapes');
        self::assertSame(0.0, $stat->avgLatencyMs);
    }

    public function testListFromArraySkipsNonArrayRows(): void
    {
        $rows = RouteStat::listFromArray([
            ['route' => '/api/v1/media', 'request_count' => 90],
            null,
            ['route' => '/api/v1/stats', 'request_count' => 4],
        ]);

        self::assertCount(2, $rows);
        self::assertContainsOnlyInstancesOf(RouteStat::class, $rows);
        self::assertSame('/api/v1/stats', $rows[1]->route);
    }

    public function testListFromArrayToleratesScalarInput(): void
    {
        self::assertSame([], RouteStat::listFromArray(false));
    }
}
