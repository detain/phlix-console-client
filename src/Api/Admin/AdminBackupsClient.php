<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Api\Admin;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\Dto\Coerce;
use Phlix\Console\Api\Dto\Admin\Backup;
use Phlix\Console\Api\Dto\Admin\BackupSchedule;
use React\Promise\PromiseInterface;

/**
  * Typed client for the admin backup rails (list, create, delete, restore,
 * S3 upload, schedule read/update), split out of {@see AdminClient}
 * (S-admin-21). Byte-identical bodies.
 */
final class AdminBackupsClient
{
    use AdminRailHelpers;

    /** The base path every backup-management endpoint hangs off. */
    private const BACKUP = '/api/v1/admin/backup';

    public function __construct(
        private readonly ApiClient $api,
    ) {
    }

    /**
     * List the backup archives (most-recent first, per the server). {@see
     * \Phlix\Server\Http\Controllers\Admin\BackupController} envelops the reply as
     * `{success: true, data: [...]}`; {@see \Phlix\Console\Api\ApiClient::decode()}
     * strips that envelope, so the closure receives the archive list itself as
     * `$body`. A non-list payload yields an empty list.
     *
     * @return PromiseInterface<list<Backup>>
     */
    public function backups(): PromiseInterface
    {
        return $this->api->send('GET', self::BACKUP . '/list')->then(static function (array $body): array {
            return self::mapList(
                $body,  // C1.4: decode() now returns unwrapped data directly
                static fn (array $row): Backup => Backup::fromArray($row),
            );
        });
    }

    /**
     * Create a new backup. The body carries an optional `{label}` (null when the
     * user gives none). Resolves the server `message`; rejects with the server
     * `error` on a 500 (the {@see \Phlix\Console\Api\ApiError} carries it as the
     * exception message).
     *
     * @return PromiseInterface<string>
     */
    public function createBackup(?string $label): PromiseInterface
    {
        $body = $label === null ? [] : ['label' => $label];

        return $this->backupAction('POST', '/create', $body);
    }

    /**
     * Delete a backup by id. Resolves the server `message`; rejects with the
     * server `error` on 400 (missing id) or 404 (unknown id).
     *
     * @return PromiseInterface<string>
     */
    public function deleteBackup(string $id): PromiseInterface
    {
        return $this->backupAction('DELETE', '/' . rawurlencode($id));
    }

    /**
     * Restore from a backup — DESTRUCTIVE: overwrites the current data. Resolves
     * the server `message`; rejects with the server `error` on 400 / 500.
     *
     * @return PromiseInterface<string>
     */
    public function restoreBackup(string $id): PromiseInterface
    {
        return $this->backupAction('POST', '/' . rawurlencode($id) . '/restore');
    }

    /**
     * Upload a backup to S3. Resolves the server `message`; rejects with the
     * server `error` on 400 / 500.
     *
     * @return PromiseInterface<string>
     */
    public function uploadBackupToS3(string $id): PromiseInterface
    {
        return $this->backupAction('POST', '/' . rawurlencode($id) . '/upload-s3');
    }

    /**
     * Fetch the backup schedule (auto-interval, retention, next-run). The
     * controller's `{success: true, data: {...}}` envelope is stripped by
     * {@see \Phlix\Console\Api\ApiClient::decode()}, so the payload arrives as
     * `$body` and is mapped tolerantly.
     *
     * @return PromiseInterface<BackupSchedule>
     */
    public function backupSchedule(): PromiseInterface
    {
        return $this->api->send('GET', self::BACKUP . '/schedule')
            ->then(static fn (array $body): BackupSchedule => BackupSchedule::fromArray(Coerce::map($body)));  // C1.4: decode() returns unwrapped data
    }

    /**
     * Update the backup schedule (interval days + retention count). The PUT body
     * carries both fields; the controller's enveloped response is stripped by
     * decode() and mapped back into a {@see BackupSchedule} from `$body`. Rejects
     * with the server `error` on 400 (invalid interval / retention).
     *
     * @return PromiseInterface<BackupSchedule>
     */
    public function updateBackupSchedule(int $intervalDays, int $retentionCount): PromiseInterface
    {
        return $this->api->send('PUT', self::BACKUP . '/schedule', [], [
            'auto_backup_interval_days' => $intervalDays,
            'retention_count' => $retentionCount,
        ])->then(static fn (array $body): BackupSchedule => BackupSchedule::fromArray(Coerce::map($body)));  // C1.4: decode() returns unwrapped data
    }

    /**
     * Fire one mutating backup action and resolve the server `message`. The
     * shared {@see ApiClient::send()} rejects non-2xx with the server `error`
     * carried on the {@see \Phlix\Console\Api\ApiError}, so this never inspects
     * status.
     *
     * @param array<string,mixed> $body
     * @return PromiseInterface<string>
     */
    private function backupAction(string $method, string $suffix, array $body = []): PromiseInterface
    {
        return $this->api->send($method, self::BACKUP . $suffix, [], $body === [] ? null : $body)
            ->then(static fn (array $resp): string => Coerce::str($resp['message'] ?? ''));
    }
}
