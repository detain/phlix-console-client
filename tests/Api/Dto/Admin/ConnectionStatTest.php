<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Api\Dto\Admin;

use Phlix\Console\Api\Dto\Admin\ConnectionStat;
use PHPUnit\Framework\TestCase;

final class ConnectionStatTest extends TestCase
{
    public function testMapsAFullDescriptor(): void
    {
        $stat = ConnectionStat::fromArray([
            'id' => 'c-1',
            'kind' => 'websocket',
            'user_id' => 'joe',
            'remote_ip' => '10.0.0.5',
            'opened_at' => 1764576000,
        ]);

        self::assertSame('c-1', $stat->id);
        self::assertSame('websocket', $stat->kind);
        self::assertSame('joe', $stat->userId);
        self::assertSame('10.0.0.5', $stat->remoteIp);
        self::assertSame(1764576000, $stat->openedAt);
    }

    public function testDefaultsEveryMissingKey(): void
    {
        $stat = ConnectionStat::fromArray([]);

        self::assertSame('', $stat->id);
        self::assertSame('', $stat->kind);
        self::assertSame('', $stat->userId);
        self::assertSame('', $stat->remoteIp);
        self::assertSame(0, $stat->openedAt);
    }

    public function testCoercesHostileShapes(): void
    {
        $stat = ConnectionStat::fromArray([
            'id' => ['nested'],
            'kind' => "web\e[31msocket",
            'user_id' => "jo\x07e",
            'opened_at' => 'not-a-number',
        ]);

        self::assertSame('', $stat->id, 'a non-scalar collapses to the empty default');
        self::assertSame('websocket', $stat->kind, 'terminal escapes are neutralized at parse');
        self::assertSame('joe', $stat->userId, 'control bytes are neutralized at parse');
        self::assertSame(0, $stat->openedAt);
    }

    public function testListFromArraySkipsNonArrayRows(): void
    {
        $rows = ConnectionStat::listFromArray([
            ['id' => 'c-1', 'kind' => 'websocket'],
            'garbage',
            ['id' => 'c-2', 'kind' => 'rest'],
        ]);

        self::assertCount(2, $rows);
        self::assertContainsOnlyInstancesOf(ConnectionStat::class, $rows);
        self::assertSame('c-2', $rows[1]->id);
    }

    public function testListFromArrayToleratesScalarInput(): void
    {
        self::assertSame([], ConnectionStat::listFromArray(null));
    }
}
