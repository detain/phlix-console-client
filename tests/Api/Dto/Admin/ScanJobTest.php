<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Api\Dto\Admin;

use Phlix\Console\Api\Dto\Admin\ScanJob;
use PHPUnit\Framework\TestCase;

final class ScanJobTest extends TestCase
{
    public function testMapsAFullRow(): void
    {
        $job = ScanJob::fromArray([
            'id' => 'job-1',
            'library_id' => 'lib-1',
            'type' => 'rescan',
            'status' => 'running',
            'items_found' => '12',
            'items_added' => 3,
            'items_updated' => 1,
            'items_removed' => 2,
            'current_path' => '/media/a.mkv',
            'error' => null,
            'queued_at' => '2026-06-26 12:00:00',
            'started_at' => '2026-06-26 12:00:01',
            'completed_at' => null,
        ]);

        self::assertSame('job-1', $job->id);
        self::assertSame('lib-1', $job->libraryId);
        self::assertSame('rescan', $job->type);
        self::assertSame('running', $job->status);
        self::assertSame(12, $job->itemsFound, 'a numeric string is coerced to int');
        self::assertSame(3, $job->itemsAdded);
        self::assertSame(1, $job->itemsUpdated);
        self::assertSame(2, $job->itemsRemoved);
        self::assertSame('/media/a.mkv', $job->currentPath);
        self::assertNull($job->error);
        self::assertSame('2026-06-26 12:00:00', $job->queuedAt);
        self::assertSame('2026-06-26 12:00:01', $job->startedAt);
        self::assertNull($job->completedAt);
    }

    public function testToleratesAnEmptyRow(): void
    {
        $job = ScanJob::fromArray([]);

        self::assertSame('', $job->id);
        self::assertSame('', $job->libraryId);
        self::assertSame('', $job->type);
        self::assertSame('', $job->status);
        self::assertSame(0, $job->itemsFound);
        self::assertSame(0, $job->itemsAdded);
        self::assertSame(0, $job->itemsUpdated);
        self::assertSame(0, $job->itemsRemoved);
        self::assertNull($job->currentPath);
        self::assertNull($job->error);
        self::assertNull($job->queuedAt);
        self::assertNull($job->startedAt);
        self::assertNull($job->completedAt);
    }

    public function testIsActiveForQueuedAndRunning(): void
    {
        self::assertTrue(ScanJob::fromArray(['status' => 'queued'])->isActive());
        self::assertTrue(ScanJob::fromArray(['status' => 'running'])->isActive());
    }

    public function testIsNotActiveForCompletedFailedOrUnknown(): void
    {
        self::assertFalse(ScanJob::fromArray(['status' => 'completed'])->isActive());
        self::assertFalse(ScanJob::fromArray(['status' => 'failed'])->isActive());
        self::assertFalse(ScanJob::fromArray(['status' => ''])->isActive());
    }

    // [S-cadmin-006] the prose summary() is gone: the DTO carries the
    // structured int counts (itemsFound/itemsAdded/itemsUpdated/itemsRemoved,
    // asserted above) and emits a catalog key for its state; the screen
    // composes the whole line from those params.
    public function testStateLabelEmitsCatalogKeys(): void
    {
        self::assertSame('admin.libraries.state_queued', ScanJob::fromArray(['status' => 'queued'])->stateLabel());
        self::assertSame('admin.libraries.state_running', ScanJob::fromArray(['status' => 'running'])->stateLabel());
        self::assertSame('admin.libraries.state_completed', ScanJob::fromArray(['status' => 'completed'])->stateLabel());
        self::assertSame('admin.libraries.state_failed', ScanJob::fromArray(['status' => 'failed'])->stateLabel());
    }

    public function testStateLabelFallsBackToUnknownForAnEmptyOrForeignStatus(): void
    {
        self::assertSame('admin.libraries.state_unknown', ScanJob::fromArray([])->stateLabel());
        self::assertSame('admin.libraries.state_unknown', ScanJob::fromArray(['status' => 'zombie'])->stateLabel());
    }

    public function testListFromArraySkipsNonArrayRows(): void
    {
        $rows = ScanJob::listFromArray([
            ['id' => 'job-1', 'status' => 'running'],
            'garbage',
            ['id' => 'job-2', 'status' => 'completed'],
        ]);

        self::assertCount(2, $rows);
        self::assertContainsOnlyInstancesOf(ScanJob::class, $rows);
        self::assertSame('job-1', $rows[0]->id);
        self::assertTrue($rows[0]->isActive());
        self::assertFalse($rows[1]->isActive());
    }

    public function testListFromArrayToleratesScalarInput(): void
    {
        self::assertSame([], ScanJob::listFromArray('nope'));
    }
}
