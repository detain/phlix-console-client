<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Api\Admin;

use PHPUnit\Framework\TestCase;
use Phlix\Console\Api\Admin\AdminBackupsClient;
use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\ApiError;
use Phlix\Console\Api\Dto\Admin\Backup;
use Phlix\Console\Api\Dto\Admin\BackupSchedule;
use Phlix\Console\Config\TokenBundle;
use Phlix\Console\Tests\Api\FakeTransport;
use React\EventLoop\Loop;
use React\Promise\PromiseInterface;

final class AdminBackupsClientTest extends TestCase
{
    private const BASE = 'https://srv.example';

    /** Wrap a `data` payload in the server's `{success, data, count}` envelope. */
    private function envelope(mixed $data): array
    {
        return ['success' => true, 'data' => $data, 'count' => is_array($data) ? count($data) : 1];
    }

    private function clientWith(FakeTransport $transport): AdminBackupsClient
    {
        $api = new ApiClient(self::BASE, $transport);
        $api->setToken(new TokenBundle('access-1', 'refresh-1', 'Bearer', time() + 3600));

        return new AdminBackupsClient($api);
    }

    public function testBackupsReadsTheEnvelopedDataList(): void
    {
        // UNLIKE users / plugins, BackupController IS enveloped — the list is under `data`.
        $transport = (new FakeTransport())->json(200, $this->envelope([
            ['id' => 'b-1', 'label' => 'nightly', 'size_bytes' => 2048, 'is_s3' => 0, 'created_at' => '2026-06-26 12:00:00'],
            ['id' => 'b-2', 'label' => '', 'size_bytes' => 4096, 'is_s3' => 1, 'created_at' => '2026-06-25 12:00:00'],
        ]));

        $backups = $this->await($this->clientWith($transport)->backups());

        self::assertContainsOnlyInstancesOf(Backup::class, $backups);
        self::assertCount(2, $backups);
        self::assertSame('nightly', $backups[0]->label);
        self::assertSame(2048, $backups[0]->sizeBytes);
        self::assertTrue($backups[1]->isS3);
        self::assertStringContainsString('/api/v1/admin/backup/list', $transport->requestAt(0)['url']);
    }

    public function testBackupsToleratesAMissingDataKey(): void
    {
        $transport = (new FakeTransport())->json(200, ['success' => true]);

        $backups = $this->await($this->clientWith($transport)->backups());

        self::assertSame([], $backups);
    }

    public function testBackupsSkipsNonArrayRows(): void
    {
        $transport = (new FakeTransport())->json(200, $this->envelope([
            ['id' => 'b-1'], 'nope', 7,
        ]));

        $backups = $this->await($this->clientWith($transport)->backups());

        self::assertCount(1, $backups);
        self::assertSame('b-1', $backups[0]->id);
    }

    public function testCreateBackupPostsTheLabelAndResolvesTheMessage(): void
    {
        $transport = (new FakeTransport())->json(200, [
            'success' => true,
            'data' => ['message' => 'Backup created successfully', 'backup_id' => 'b-9'],
        ]);

        $message = $this->await($this->clientWith($transport)->createBackup('pre-upgrade'));

        self::assertSame('Backup created successfully', $message);
        self::assertSame('POST', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/admin/backup/create', $transport->requestAt(0)['url']);
        /** @var array<string,mixed> $body */
        $body = json_decode($transport->requestAt(0)['body'], true);
        self::assertSame('pre-upgrade', $body['label']);
    }

    public function testCreateBackupWithNullLabelSendsNoBody(): void
    {
        $transport = (new FakeTransport())->json(200, ['success' => true, 'message' => 'Backup created successfully']);

        $this->await($this->clientWith($transport)->createBackup(null));

        self::assertSame('', $transport->requestAt(0)['body'], 'a null label sends no JSON body');
    }

    public function testCreateBackupRejectsWithTheServerErrorOnA500(): void
    {
        $transport = (new FakeTransport())->json(500, ['success' => false, 'error' => 'Backup creation failed']);

        $error = $this->awaitError($this->clientWith($transport)->createBackup(null));

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame('Backup creation failed', $error->getMessage());
    }

    public function testDeleteBackupSendsADeleteAndResolvesTheMessage(): void
    {
        $transport = (new FakeTransport())->json(200, ['success' => true, 'message' => 'Backup deleted successfully']);

        $message = $this->await($this->clientWith($transport)->deleteBackup('b-1'));

        self::assertSame('Backup deleted successfully', $message);
        self::assertSame('DELETE', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/admin/backup/b-1', $transport->requestAt(0)['url']);
    }

    public function testDeleteBackupRejectsWithTheServerErrorOnA404(): void
    {
        $transport = (new FakeTransport())->json(404, ['success' => false, 'error' => 'Backup not found']);

        $error = $this->awaitError($this->clientWith($transport)->deleteBackup('missing'));

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame('Backup not found', $error->getMessage());
    }

    public function testRestoreBackupPostsAndResolvesTheMessage(): void
    {
        $transport = (new FakeTransport())->json(200, ['success' => true, 'message' => 'Restore completed']);

        $message = $this->await($this->clientWith($transport)->restoreBackup('b-1'));

        self::assertSame('Restore completed', $message);
        self::assertSame('POST', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/admin/backup/b-1/restore', $transport->requestAt(0)['url']);
    }

    public function testRestoreBackupRejectsWithTheServerErrorOnA500(): void
    {
        $transport = (new FakeTransport())->json(500, ['success' => false, 'error' => 'Checksum mismatch']);

        $error = $this->awaitError($this->clientWith($transport)->restoreBackup('b-1'));

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame('Checksum mismatch', $error->getMessage());
    }

    public function testUploadBackupToS3PostsAndResolvesTheMessage(): void
    {
        $transport = (new FakeTransport())->json(200, ['success' => true, 'message' => 'Backup uploaded to S3 successfully']);

        $message = $this->await($this->clientWith($transport)->uploadBackupToS3('b-1'));

        self::assertSame('Backup uploaded to S3 successfully', $message);
        self::assertSame('POST', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/admin/backup/b-1/upload-s3', $transport->requestAt(0)['url']);
    }

    public function testUploadBackupToS3RejectsWithTheServerErrorOnA500(): void
    {
        $transport = (new FakeTransport())->json(500, ['success' => false, 'error' => 'S3 upload failed']);

        $error = $this->awaitError($this->clientWith($transport)->uploadBackupToS3('b-1'));

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame('S3 upload failed', $error->getMessage());
    }

    public function testBackupScheduleReadsTheEnvelopedData(): void
    {
        $transport = (new FakeTransport())->json(200, $this->envelope([
            'auto_backup_interval_days' => 7,
            'retention_count' => 5,
            'next_scheduled_backup' => 1893456000,
            'next_scheduled_backup_iso' => '2030-01-01T00:00:00+00:00',
        ]));

        $schedule = $this->await($this->clientWith($transport)->backupSchedule());

        self::assertInstanceOf(BackupSchedule::class, $schedule);
        self::assertSame(7, $schedule->autoBackupIntervalDays);
        self::assertSame(5, $schedule->retentionCount);
        self::assertSame('2030-01-01T00:00:00+00:00', $schedule->nextScheduledBackup);
        self::assertStringContainsString('/api/v1/admin/backup/schedule', $transport->requestAt(0)['url']);
    }

    public function testBackupScheduleToleratesAMissingDataKey(): void
    {
        $transport = (new FakeTransport())->json(200, ['success' => true]);

        $schedule = $this->await($this->clientWith($transport)->backupSchedule());

        self::assertSame(0, $schedule->autoBackupIntervalDays);
    }

    public function testUpdateBackupSchedulePutsBothFieldsAndMapsTheResponse(): void
    {
        $transport = (new FakeTransport())->json(200, [
            'success' => true,
            'message' => 'Schedule updated successfully',
            'data' => ['auto_backup_interval_days' => 14, 'retention_count' => 3],
        ]);

        $schedule = $this->await($this->clientWith($transport)->updateBackupSchedule(14, 3));

        self::assertInstanceOf(BackupSchedule::class, $schedule);
        self::assertSame(14, $schedule->autoBackupIntervalDays);
        self::assertSame(3, $schedule->retentionCount);
        self::assertSame('PUT', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/admin/backup/schedule', $transport->requestAt(0)['url']);
        /** @var array<string,mixed> $body */
        $body = json_decode($transport->requestAt(0)['body'], true);
        self::assertSame(14, $body['auto_backup_interval_days']);
        self::assertSame(3, $body['retention_count']);
    }

    public function testUpdateBackupScheduleRejectsWithTheServerErrorOnA400(): void
    {
        $transport = (new FakeTransport())->json(400, ['success' => false, 'error' => 'Invalid retention count']);

        $error = $this->awaitError($this->clientWith($transport)->updateBackupSchedule(7, 0));

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame('Invalid retention count', $error->getMessage());
    }

    public function testABackupActionAttachesTheBearerToken(): void
    {
        $transport = (new FakeTransport())->json(200, $this->envelope([]));

        $this->await($this->clientWith($transport)->backups());

        self::assertSame('Bearer access-1', $transport->requestAt(0)['headers']['Authorization'] ?? null);
    }

    // ---- helpers -------------------------------------------------------

    private function await(PromiseInterface $promise, float $timeout = 2.0): mixed
    {
        $state = ['done' => false, 'value' => null, 'error' => null];
        $promise->then(
            function ($value) use (&$state): void {
                $state['value'] = $value;
                $state['done'] = true;
                Loop::stop();
            },
            function ($error) use (&$state): void {
                $state['error'] = $error;
                $state['done'] = true;
                Loop::stop();
            },
        );

        if (!$state['done']) {
            $timer = Loop::addTimer($timeout, static fn () => Loop::stop());
            Loop::run();
            Loop::cancelTimer($timer);
        }

        if ($state['error'] !== null) {
            throw $state['error'];
        }

        return $state['value'];
    }

    private function awaitError(PromiseInterface $promise): \Throwable
    {
        try {
            $this->await($promise);
        } catch (\Throwable $e) {
            return $e;
        }

        self::fail('expected the promise to reject');
    }
}
