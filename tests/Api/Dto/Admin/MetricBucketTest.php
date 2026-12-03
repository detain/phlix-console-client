<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Api\Dto\Admin;

use Phlix\Console\Api\Dto\Admin\MetricBucket;
use PHPUnit\Framework\TestCase;

final class MetricBucketTest extends TestCase
{
    public function testMapsAFullRow(): void
    {
        $bucket = MetricBucket::fromArray([
            'bucket' => '2026-12-01 10:00:00',
            'bytes_in' => 1,
            'bytes_out' => 2,
            'requests' => 3,
            'errors' => 0,
            'p50_ms' => 4,
            'p95_ms' => 9.5,
        ]);

        self::assertSame('2026-12-01 10:00:00', $bucket->bucket);
        self::assertSame(1, $bucket->bytesIn);
        self::assertSame(2, $bucket->bytesOut);
        self::assertSame(3, $bucket->requests);
        self::assertSame(0, $bucket->errors);
        self::assertSame(4.0, $bucket->p50Ms);
        self::assertSame(9.5, $bucket->p95Ms);
    }

    public function testDefaultsEveryMissingKey(): void
    {
        $bucket = MetricBucket::fromArray([]);

        self::assertSame('', $bucket->bucket);
        self::assertSame(0, $bucket->bytesIn);
        self::assertSame(0.0, $bucket->p95Ms);
    }

    public function testClockLabelReadsTheServerDateTimeMinuteVerbatim(): void
    {
        // The live server shape: FROM_UNIXTIME text in the server clock. It must
        // NOT be re-formatted through any timezone — the authored minute survives.
        $bucket = MetricBucket::fromArray(['bucket' => '2026-12-01 10:00:00']);

        self::assertSame('10:00', $bucket->clockLabel());
    }

    public function testClockLabelFallsBackToUtcForNumericLegacyEpochs(): void
    {
        // 1764576000 = 2025-12-01 08:00:00 UTC; gmdate keeps the disclosed UTC basis.
        $bucket = MetricBucket::fromArray(['bucket' => '1764576000']);

        self::assertSame('08:00', $bucket->clockLabel());
    }

    public function testClockLabelRendersUnparseableBucketsAsThemselves(): void
    {
        $bucket = MetricBucket::fromArray(['bucket' => 'nope']);

        self::assertSame('nope', $bucket->clockLabel());
    }

    public function testClockLabelSanitizesControlBytesBeforeRendering(): void
    {
        $bucket = MetricBucket::fromArray(['bucket' => "jo\e[31mnope"]);

        self::assertStringNotContainsString("\e[", $bucket->clockLabel());
    }

    public function testListFromArraySkipsNonArrayRows(): void
    {
        $rows = MetricBucket::listFromArray([
            ['bucket' => '2026-12-01 10:00:00', 'requests' => 3],
            'garbage',
            42,
            ['bucket' => '2026-12-01 10:01:00', 'requests' => 6],
        ]);

        self::assertCount(2, $rows);
        self::assertContainsOnlyInstancesOf(MetricBucket::class, $rows);
        self::assertSame(6, $rows[1]->requests);
    }

    public function testListFromArrayToleratesScalarInput(): void
    {
        self::assertSame([], MetricBucket::listFromArray('nope'));
        self::assertSame([], MetricBucket::listFromArray(null));
    }
}
