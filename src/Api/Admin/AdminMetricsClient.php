<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Api\Admin;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\AuthError;
use Phlix\Console\Api\Dto\Coerce;
use Phlix\Console\Api\Dto\Admin\ConnectionStat;
use Phlix\Console\Api\Dto\Admin\MetricBucket;
use Phlix\Console\Api\Dto\Admin\MetricsSnapshot;
use Phlix\Console\Api\Dto\Admin\RouteStat;
use React\Promise\PromiseInterface;

use function React\Promise\all;

/**
  * Typed client for the admin metrics and stats rails, split out of
 * {@see AdminClient} (S-admin-21). It shares the ApiClient seam and the
 * AdminRailHelpers primitives, and its method bodies are byte-identical to the
 * pre-split originals.
 */
final class AdminMetricsClient
{
    use AdminRailHelpers;

    /** The base path every metrics endpoint hangs off. */
    private const METRICS = '/api/v1/admin/metrics';
    /** The base path every stats endpoint hangs off. */
    private const STATS = '/api/v1/admin/stats';

    public function __construct(
        private readonly ApiClient $api,
    ) {
    }

    /**
     * Fetch the current metrics snapshot (bytes in/out per sec, active connections,
     * requests per sec, error rate, latency percentiles). The
     * {@see \Phlix\Server\Http\Controllers\Stats\MetricsController} replies with the
     * `{success: true, data: {...}}` envelope; {@see \Phlix\Console\Api\ApiClient::decode()}
     * strips it, so the closure receives the snapshot object itself as `$body` —
     * parsed across the {@see MetricsSnapshot} boundary (every field arrives typed,
     * absent/non-numeric shapes land on zero).
     *
     * @return PromiseInterface<MetricsSnapshot>
     */
    public function metricsSnapshot(int $window = 60): PromiseInterface
    {
        return $this->api->send('GET', self::METRICS . '/snapshot', ['window' => $window])
            ->then(static fn (array $body): MetricsSnapshot => MetricsSnapshot::fromArray($body));
    }

    /**
     * Fetch historical metrics time-series. MetricsController envelopes the reply as
     * `{success: true, data: [...]}`; decode() strips it, so the closure receives the
     * list of bucket objects directly as `$body`, decoded through
     * {@see MetricBucket::listFromArray()} (non-array rows are skipped).
     *
     * @return PromiseInterface<list<MetricBucket>>
     */
    public function metricsHistory(int $minutes = 60, int $resolution = 60): PromiseInterface
    {
        return $this->api->send('GET', self::METRICS . '/history', ['minutes' => $minutes, 'resolution' => $resolution])
            ->then(static fn (array $body): array => MetricBucket::listFromArray($body));
    }

    /**
     * Fetch live WebSocket connections. MetricsController envelopes the reply as
     * `{success: true, data: [...]}`; decode() strips it, so the closure receives the
     * list of connection descriptor objects directly as `$body`, decoded through
     * {@see ConnectionStat::listFromArray()} — every string arrives terminal-safe.
     *
     * @return PromiseInterface<list<ConnectionStat>>
     */
    public function metricsConnections(int $ttl = 15): PromiseInterface
    {
        return $this->api->send('GET', self::METRICS . '/connections', ['ttl' => $ttl])
            ->then(static fn (array $body): array => ConnectionStat::listFromArray($body));
    }

    /**
     * Fetch top routes by request count. MetricsController envelopes the reply as
     * `{success: true, data: [...]}`; decode() strips it, so the closure receives the
     * list of route descriptor objects directly as `$body`, decoded through
     * {@see RouteStat::listFromArray()} (non-array rows are skipped).
     *
     * @return PromiseInterface<list<RouteStat>>
     */
    public function metricsRoutes(int $minutes = 15, int $limit = 20): PromiseInterface
    {
        return $this->api->send('GET', self::METRICS . '/routes', ['minutes' => $minutes, 'limit' => $limit])
            ->then(static fn (array $body): array => RouteStat::listFromArray($body));
    }

    /**
     * Fetch all four MetricsController rails at once for the metrics screen.
     *
     * [finding console-admin-002] the screen once called only
     * {@see metricsSnapshot()} and handed its panels three empty lists, so
     * history, connections and routes rendered their placeholders forever.
     * This fan-out is the per-leg-tolerant `all()` idiom
     * ({@see AdminDashboardClient::dashboard}): every leg settles and its
     * result is collected, so one dead rail no longer sinks the load — it
     * arrives as the empty list the panel already renders honestly, while the
     * surviving rails show their data. Two failures are load failures:
     * the snapshot (the screen's spine, with no panel of its own to mark
     * unavailable) and an {@see AuthError} on ANY leg — session expiry stays
     * global, but only after EVERY leg has settled, so a dying session cannot
     * abort aggregation while its siblings are still in flight
     * ([phlix-console-admin-043]).
     *
     * @return PromiseInterface<array{
     *     snapshot: MetricsSnapshot,
     *     history: list<MetricBucket>,
     *     connections: list<ConnectionStat>,
     *     routes: list<RouteStat>,
     * }>
     */
    public function metricsAll(): PromiseInterface
    {
        /** @var list<\Throwable> $errors */
        $errors = [];
        // NOTE: an explicit closure (not an arrow fn) so $errors binds BY
        // REFERENCE into the per-leg handlers — arrow capture is by value and
        // the leg appends would land in a throwaway copy.
        $guarded = static function (PromiseInterface $leg) use (&$errors): PromiseInterface {
            return $leg
                ->then(static fn (mixed $data): array => [true, $data])
                ->otherwise(static function (\Throwable $e) use (&$errors): array {
                    // Collect, never abort: an AuthError is recorded like any
                    // other leg failure so every sibling settles; the join
                    // below classifies.
                    $errors[] = $e;

                    return [false, null];
                });
        };
        /** @var array<string, PromiseInterface<array{0:bool, 1:mixed}>> $legs */
        $legs = [
            'snapshot' => $guarded($this->metricsSnapshot()),
            'history' => $guarded($this->metricsHistory()),
            'connections' => $guarded($this->metricsConnections()),
            'routes' => $guarded($this->metricsRoutes()),
        ];

        return all($legs)->then(static function (array $legs) use (&$errors): array {
            // Classify only now that every leg has settled. Session expiry is
            // global, not per-panel: the AuthError re-throws untouched so the
            // screen's TranslatesAuthErrors choke point still fires.
            foreach ($errors as $error) {
                if ($error instanceof AuthError) {
                    throw $error;
                }
            }
            if (($legs['snapshot'][0] ?? false) !== true) {
                // The snapshot is the spine the whole frame is built on.
                throw $errors[0] ?? new \RuntimeException('metrics fan-out failed');
            }

            /** @var MetricsSnapshot $snapshot */
            $snapshot = $legs['snapshot'][1];
            /** @var list<MetricBucket> $history */
            $history = $legs['history'][0] === true ? $legs['history'][1] : [];
            /** @var list<ConnectionStat> $connections */
            $connections = $legs['connections'][0] === true ? $legs['connections'][1] : [];
            /** @var list<RouteStat> $routes */
            $routes = $legs['routes'][0] === true ? $legs['routes'][1] : [];

            return [
                'snapshot' => $snapshot,
                'history' => $history,
                'connections' => $connections,
                'routes' => $routes,
            ];
        });
    }

    /**
     * Get playback statistics as a time-series grouped by day.
     *
     * `GET /api/v1/admin/stats/playback?from=...&to=...` →
     * `{data: [{date, play_count, total_duration, completed_count}, ...]}`
     *
     * StatsController is a BARE `{data: [...]}` reply with no success key, so
     * decode() passes it through untouched and the rows live under `data`.
     *
     * @param string|null $from Start date (YYYY-MM-DD or relative like "-30 days")
     * @param string|null $to   End date (YYYY-MM-DD or "now")
     *
     * @return PromiseInterface<list<array{date:string, play_count:int, total_duration:int, completed_count:int}>>
     */
    public function statsPlayback(?string $from = null, ?string $to = null): PromiseInterface
    {
        $query = [];
        if ($from !== null) {
            $query['from'] = $from;
        }
        if ($to !== null) {
            $query['to'] = $to;
        }

        return $this->api->send('GET', self::STATS . '/playback', $query)
            ->then(static function (array $payload): array {
                /** @var list<array{date:string, play_count:int, total_duration:int, completed_count:int}> $data */
                $data = self::mapList(
                    $payload['data'] ?? null,
                    static fn (array $row): array => [
                        'date' => Coerce::str($row['date'] ?? ''),
                        'play_count' => Coerce::int($row['play_count'] ?? 0),
                        'total_duration' => Coerce::int($row['total_duration'] ?? 0),
                        'completed_count' => Coerce::int($row['completed_count'] ?? 0),
                    ],
                );

                return $data;
            });
    }

    /**
     * Get top users by total watch time.
     *
     * `GET /api/v1/admin/stats/top-users?limit=10&since=...` →
     * `{data: [{user_id, total_watch_time, play_count}, ...]}`
     *
     * Bare `{data: [...]}` reply (no success key): decode() passes it through.
     *
     * @param int         $limit Max users to return (default 10)
     * @param string|null $since Start date (YYYY-MM-DD or relative like "-30 days")
     *
     * @return PromiseInterface<list<array{user_id:string, total_watch_time:int, play_count:int}>>
     */
    public function statsTopUsers(int $limit = 10, ?string $since = null): PromiseInterface
    {
        $query = ['limit' => (string) $limit];
        if ($since !== null) {
            $query['since'] = $since;
        }

        return $this->api->send('GET', self::STATS . '/top-users', $query)
            ->then(static function (array $payload): array {
                /** @var list<array{user_id:string, total_watch_time:int, play_count:int}> $data */
                $data = self::mapList(
                    $payload['data'] ?? null,
                    static fn (array $row): array => [
                        'user_id' => Coerce::str($row['user_id'] ?? ''),
                        'total_watch_time' => Coerce::int($row['total_watch_time'] ?? 0),
                        'play_count' => Coerce::int($row['play_count'] ?? 0),
                    ],
                );

                return $data;
            });
    }

    /**
     * Get top media items by play count.
     *
     * `GET /api/v1/admin/stats/top-media?limit=10&since=...` →
     * `{data: [{media_item_id, play_count, total_duration}, ...]}`
     *
     * Bare `{data: [...]}` reply (no success key): decode() passes it through.
     *
     * @param int         $limit Max items to return (default 10)
     * @param string|null $since Start date (YYYY-MM-DD or relative like "-30 days")
     *
     * @return PromiseInterface<list<array{media_item_id:string, play_count:int, total_duration:int}>>
     */
    public function statsTopMedia(int $limit = 10, ?string $since = null): PromiseInterface
    {
        $query = ['limit' => (string) $limit];
        if ($since !== null) {
            $query['since'] = $since;
        }

        return $this->api->send('GET', self::STATS . '/top-media', $query)
            ->then(static function (array $payload): array {
                /** @var list<array{media_item_id:string, play_count:int, total_duration:int}> $data */
                $data = self::mapList(
                    $payload['data'] ?? null,
                    static fn (array $row): array => [
                        'media_item_id' => Coerce::str($row['media_item_id'] ?? ''),
                        'play_count' => Coerce::int($row['play_count'] ?? 0),
                        'total_duration' => Coerce::int($row['total_duration'] ?? 0),
                    ],
                );

                return $data;
            });
    }

    /**
     * Get storage usage snapshots.
     *
     * `GET /api/v1/admin/stats/storage` →
     * `{data: [{id, recorded_at, library_id, media_type, item_count, total_bytes, transcode_cache_bytes}, ...]}`
     *
     * Bare `{data: [...]}` reply (no success key): decode() passes it through. The
     * controller currently answers with a hardcoded empty `data` list; the rail still
     * maps rows so a server-side fix resolves without a client change.
     *
     * @return PromiseInterface<list<array{id:string, recorded_at:string, library_id:string, media_type:string, item_count:int, total_bytes:int, transcode_cache_bytes:int}>>
     */
    public function statsStorage(): PromiseInterface
    {
        return $this->api->send('GET', self::STATS . '/storage')
            ->then(static function (array $payload): array {
                /** @var list<array{id:string, recorded_at:string, library_id:string, media_type:string, item_count:int, total_bytes:int, transcode_cache_bytes:int}> $data */
                $data = self::mapList(
                    $payload['data'] ?? null,
                    static fn (array $row): array => [
                        'id' => Coerce::str($row['id'] ?? ''),
                        'recorded_at' => Coerce::str($row['recorded_at'] ?? ''),
                        'library_id' => Coerce::str($row['library_id'] ?? ''),
                        'media_type' => Coerce::str($row['media_type'] ?? ''),
                        'item_count' => Coerce::int($row['item_count'] ?? 0),
                        'total_bytes' => Coerce::int($row['total_bytes'] ?? 0),
                        'transcode_cache_bytes' => Coerce::int($row['transcode_cache_bytes'] ?? 0),
                    ],
                );

                return $data;
            });
    }

    /**
     * Get an overview of all stats combined.
     *
     * Combines playback, storage, top_media, and top_users stats into a single call.
     *
     * @return PromiseInterface<array<string, mixed>>
     */
    public function statsOverview(): PromiseInterface
    {
        return all([
            'playback' => $this->statsPlayback(),
            'storage' => $this->statsStorage(),
            'top_media' => $this->statsTopMedia(),
            'top_users' => $this->statsTopUsers(),
        ])->then(static function (array $stats): array {
            /** @var array<string, mixed> $result */
            $result = [
                'playback' => $stats['playback'] ?? null,
                'storage' => $stats['storage'] ?? null,
                'top_media' => $stats['top_media'] ?? null,
                'top_users' => $stats['top_users'] ?? null,
            ];

            return $result;
        });
    }
}
