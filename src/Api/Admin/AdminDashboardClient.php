<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Api\Admin;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\AuthError;
use Phlix\Console\Api\Dto\Admin\AdminDashboard;
use Phlix\Console\Api\Dto\Admin\LogFile;
use Phlix\Console\Api\Dto\Admin\LogTail;
use Phlix\Console\Api\Dto\Coerce;
use React\Promise\PromiseInterface;

use function React\Promise\all;

/**
 *
 * Typed client for the admin dashboard and log rails (the five-panel
 * dashboard fan-out plus the log-file list / tail / merged-tail trio), split
 * out of {@see AdminClient} (S-admin-21 part 2). Byte-identical bodies.
 */
final class AdminDashboardClient
{
    use AdminRailHelpers;

    /** The base path every dashboard endpoint hangs off. */
    private const DASHBOARD = '/api/v1/admin/dashboard';

    /** The base path every log endpoint hangs off. */
    private const LOGS = '/api/v1/admin/logs';

    public function __construct(
        private readonly ApiClient $api,
    ) {
    }

    /**
     * Fetch all five dashboard panels concurrently and assemble the aggregate.
     * Each endpoint returns the `{success, data, count}` envelope; the `data`
     * payload (a list, or the storage map) is extracted and mapped into the
     * {@see AdminDashboard} DTO.
     *
     * [phlix-console-admin-044] per-leg tolerance law: a failed leg no longer
     * sinks the whole fan-out — it is recorded in the DTO's `unavailable` panel
     * list and the screen renders that one panel as unavailable while the other
     * four still render. Only a total wipeout (every leg failed) rejects, so
     * the screen's single error + retry path is preserved for the genuinely
     * dead-server case. Session expiry stays global
     * ([phlix-console-admin-043]): an {@see AuthError} on ANY leg rejects the
     * fan-out untouched — but only after EVERY leg has settled and its result
     * been collected, so a dying session no longer aborts aggregation while
     * its siblings are still in flight.
     *
     * @return PromiseInterface<AdminDashboard>
     */
    public function dashboard(): PromiseInterface
    {
        /** @var list<\Throwable> $errors */
        $errors = [];
        // NOTE: an explicit closure (not an arrow fn) so $errors binds BY
        // REFERENCE into the per-leg handlers — arrow capture is by value and
        // the leg appends would land in a throwaway copy.
        $guarded = static function (PromiseInterface $leg) use (&$errors): PromiseInterface {
            return $leg
                ->then(static fn (mixed $data): array => [true, Coerce::map($data)])
                ->otherwise(static function (\Throwable $e) use (&$errors): array {
                    // Collect, never abort ([phlix-console-admin-043]): an
                    // AuthError used to re-throw here, rejecting the fan-out
                    // while sibling legs already dispatched kept running and
                    // had their results discarded. Record it like any other
                    // leg failure so every leg settles; the join below
                    // classifies.
                    $errors[] = $e;
                    return [false, []];
                });
        };
        /** @var array<string, PromiseInterface<array{0:bool,1:array<string,mixed>}>> $legs */
        $legs = [
            'nowPlaying' => $guarded($this->api->send('GET', self::DASHBOARD . '/now-playing')),
            'topUsers' => $guarded($this->api->send('GET', self::DASHBOARD . '/top-users', ['limit' => 10, 'days' => 30])),
            'topMedia' => $guarded($this->api->send('GET', self::DASHBOARD . '/top-media', ['limit' => 10, 'days' => 30])),
            'storage' => $guarded($this->api->send('GET', self::DASHBOARD . '/storage')),
            'activity' => $guarded($this->api->send('GET', self::DASHBOARD . '/activity', ['limit' => 20])),
        ];

        return all($legs)->then(static function (array $results) use (&$errors): AdminDashboard {
            // Classify only now that every leg has settled. Session expiry is
            // global, not per-panel: an AuthError on ANY leg rejects the whole
            // fan-out untouched so the screen's TranslatesAuthErrors choke
            // point still fires ([phlix-console-admin-043]).
            foreach ($errors as $error) {
                if ($error instanceof AuthError) {
                    throw $error;
                }
            }
            $payload = [];
            $unavailable = [];
            foreach (['nowPlaying', 'topUsers', 'topMedia', 'storage', 'activity'] as $panel) {
                $leg = $results[$panel] ?? [false, []];
                if ($leg[0] !== true) {
                    $unavailable[] = (string) $panel;
                }
                $payload[$panel] = Coerce::map($leg[1]);
            }
            if (count($unavailable) === 5) {
                throw $errors[0] ?? new \RuntimeException('dashboard fan-out failed');
            }

            return AdminDashboard::fromParts(
                // C1.4: decode() returns unwrapped data directly
                $payload['nowPlaying'],
                $payload['topUsers'],
                $payload['topMedia'],
                $payload['storage'],
                $payload['activity'],
                $unavailable,
            );
        });
    }

    /**
     * List the available server log files (most-recently-modified first, per the
     * server). LogController returns a TOP-LEVEL `{files: [...]}` (no
     * `{success, data}` envelope — admin envelopes are per-controller); a
     * non-list payload yields an empty list.
     *
     * @return PromiseInterface<list<LogFile>>
     */
    public function logFiles(): PromiseInterface
    {
        return $this->api->send('GET', self::LOGS)->then(static fn (array $body): array => self::mapList(
            $body['files'] ?? null,
            static fn (array $row): LogFile => LogFile::fromArray($row),
        ));
    }

    /**
     * Tail the last $lines lines of a single log file. The returned
     * {@see LogTail} carries the `file`, its `lines`, and a `truncated` flag.
     *
     * @return PromiseInterface<LogTail>
     */
    public function tailLog(string $file, int $lines): PromiseInterface
    {
        return $this->api->send('GET', self::LOGS . '/tail', ['file' => $file, 'lines' => $lines])
            ->then(static fn (array $body): LogTail => LogTail::fromArray($body));
    }

    /**
     * Tail the last $lines lines across *every* log file, pre-merged
     * chronologically by the server. The returned {@see LogTail} carries the
     * merged source `files`, the prefixed `lines`, and a `truncated` flag.
     *
     * @return PromiseInterface<LogTail>
     */
    public function tailAllLogs(int $lines): PromiseInterface
    {
        return $this->api->send('GET', self::LOGS . '/tail-all', ['lines' => $lines])
            ->then(static fn (array $body): LogTail => LogTail::fromArray($body));
    }
}
