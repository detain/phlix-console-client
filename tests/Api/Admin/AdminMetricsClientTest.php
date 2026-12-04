<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Api\Admin;

use PHPUnit\Framework\TestCase;
use Phlix\Console\Api\Admin\AdminMetricsClient;
use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\Dto\Admin\ConnectionStat;
use Phlix\Console\Api\Dto\Admin\MetricBucket;
use Phlix\Console\Api\Dto\Admin\MetricsSnapshot;
use Phlix\Console\Api\Dto\Admin\RouteStat;
use Phlix\Console\Config\TokenBundle;
use Phlix\Console\Tests\Api\FakeTransport;
use React\EventLoop\Loop;
use React\Promise\PromiseInterface;

final class AdminMetricsClientTest extends TestCase
{
    private const BASE = 'https://srv.example';

    /** Wrap a `data` payload in the server's `{success, data, count}` envelope. */
    private function envelope(mixed $data): array
    {
        return ['success' => true, 'data' => $data, 'count' => is_array($data) ? count($data) : 1];
    }

    private function clientWith(FakeTransport $transport): AdminMetricsClient
    {
        $api = new ApiClient(self::BASE, $transport);
        $api->setToken(new TokenBundle('access-1', 'refresh-1', 'Bearer', time() + 3600));

        return new AdminMetricsClient($api);
    }

    public function testMetricsSnapshotResolvesFromTheControllersVerbatimEnvelope(): void
    {
        // phlix-server MetricsController::snapshot (line :79): {success:true,data:{...}}
        $transport = (new FakeTransport())->json(200, [
            'success' => true,
            'data' => [
                'bytes_in_per_sec' => 1234.5,
                'bytes_out_per_sec' => 6789.0,
                'active_connections' => 3,
                'requests_per_sec' => 12.0,
            ],
        ]);

        $snapshot = $this->await($this->clientWith($transport)->metricsSnapshot(60));

        self::assertInstanceOf(MetricsSnapshot::class, $snapshot, 'the rail resolves across the DTO boundary');
        self::assertSame(1234.5, $snapshot->bytesInPerSec);
        self::assertSame(3, $snapshot->activeConnections);
        self::assertStringContainsString('/api/v1/admin/metrics/snapshot', $transport->requestAt(0)['url']);
        self::assertStringContainsString('window=60', $transport->requestAt(0)['url']);
    }

    public function testMetricsSnapshotToleratesAnEmptyDataPayload(): void
    {
        $transport = (new FakeTransport())->json(200, ['success' => true, 'data' => []]);

        $snapshot = $this->await($this->clientWith($transport)->metricsSnapshot());

        self::assertEquals(MetricsSnapshot::zero(), $snapshot, 'an empty snapshot decodes to the typed zeros, not an empty map');
    }

    public function testMetricsHistoryResolvesFromTheControllersVerbatimEnvelope(): void
    {
        // phlix-server MetricsController::history (line :101): {success:true,data:[...]}
        $transport = (new FakeTransport())->json(200, [
            'success' => true,
            'data' => [
                ['bucket' => '2026-12-01 10:00:00', 'bytes_in' => 1, 'bytes_out' => 2, 'requests' => 3, 'errors' => 0],
                ['bucket' => '2026-12-01 10:01:00', 'bytes_in' => 4, 'bytes_out' => 5, 'requests' => 6, 'errors' => 1],
            ],
        ]);

        $history = $this->await($this->clientWith($transport)->metricsHistory(60, 60));

        self::assertCount(2, $history, 'the stripped list must arrive, not an empty list');
        self::assertContainsOnlyInstancesOf(MetricBucket::class, $history);
        self::assertSame('2026-12-01 10:00:00', $history[0]->bucket);
        self::assertSame(6, $history[1]->requests);
    }

    public function testMetricsConnectionsResolvesFromTheControllersVerbatimEnvelope(): void
    {
        // phlix-server MetricsController::connections (line :120): {success:true,data:[...]}
        $transport = (new FakeTransport())->json(200, [
            'success' => true,
            'data' => [
                [
                    'id' => 'c-1', 'kind' => 'websocket', 'user_id' => 'joe',
                    'remote_ip' => '10.0.0.5', 'opened_at' => 1764576000,
                ],
            ],
        ]);

        $connections = $this->await($this->clientWith($transport)->metricsConnections(15));

        self::assertCount(1, $connections, 'the stripped list must arrive, not an empty list');
        self::assertContainsOnlyInstancesOf(ConnectionStat::class, $connections);
        self::assertSame('websocket', $connections[0]->kind);
        self::assertSame('joe', $connections[0]->userId);
        self::assertSame('10.0.0.5', $connections[0]->remoteIp);
        self::assertSame(1764576000, $connections[0]->openedAt);
    }

    public function testMetricsRoutesResolvesFromTheControllersVerbatimEnvelope(): void
    {
        // phlix-server MetricsController::routes (line :145): {success:true,data:[...]}
        $transport = (new FakeTransport())->json(200, [
            'success' => true,
            'data' => [
                ['route' => '/api/v1/media', 'method' => 'GET', 'request_count' => 90, 'error_count' => 2],
            ],
        ]);

        $routes = $this->await($this->clientWith($transport)->metricsRoutes(15, 20));

        self::assertCount(1, $routes, 'the stripped list must arrive, not an empty list');
        self::assertContainsOnlyInstancesOf(RouteStat::class, $routes);
        self::assertSame('/api/v1/media', $routes[0]->route);
        self::assertSame(90, $routes[0]->requestCount);
    }

    public function testStatsPlaybackResolvesFromTheControllersBareDataShape(): void
    {
        $transport = (new FakeTransport())->json(200, [
            'data' => [
                ['date' => '2026-12-01', 'play_count' => 3, 'total_duration' => 100, 'completed_count' => 2],
            ],
        ]);

        $rows = $this->await($this->clientWith($transport)->statsPlayback('-7 days', 'now'));

        self::assertCount(1, $rows);
        self::assertSame('2026-12-01', $rows[0]['date']);
        self::assertSame(3, $rows[0]['play_count']);
        self::assertStringContainsString('/api/v1/admin/stats/playback', $transport->requestAt(0)['url']);
        self::assertStringContainsString('from=-7+days', $transport->requestAt(0)['url']);
    }

    public function testStatsTopUsersResolvesFromTheControllersBareDataShape(): void
    {
        $transport = (new FakeTransport())->json(200, [
            'data' => [
                ['user_id' => 'u-1', 'total_watch_time' => 4000, 'play_count' => 10],
            ],
        ]);

        $rows = $this->await($this->clientWith($transport)->statsTopUsers(10, '-30 days'));

        self::assertCount(1, $rows);
        self::assertSame('u-1', $rows[0]['user_id']);
        self::assertSame(4000, $rows[0]['total_watch_time']);
    }

    public function testStatsTopMediaResolvesFromTheControllersBareDataShape(): void
    {
        $transport = (new FakeTransport())->json(200, [
            'data' => [
                ['media_item_id' => 'm-2', 'play_count' => 7, 'total_duration' => 300],
            ],
        ]);

        $rows = $this->await($this->clientWith($transport)->statsTopMedia());

        self::assertCount(1, $rows);
        self::assertSame('m-2', $rows[0]['media_item_id']);
    }

    public function testStatsStorageResolvesRowsAndTheCurrentStubShape(): void
    {
        // Routed note: StatsController::storage (:151) is a hardcoded {data:[]}
        // stub SERVER-side (owning step stays in phlix-server); the client rail
        // must keep reading the documented bare shape and resolve empty on the stub.
        $stub = $this->await($this->clientWith((new FakeTransport())->json(200, ['data' => []]))->statsStorage());
        self::assertSame([], $stub);

        $rows = $this->await($this->clientWith((new FakeTransport())->json(200, [
            'data' => [
                [
                    'id' => 's-1',
                    'recorded_at' => '2026-12-01 00:00:00',
                    'library_id' => 'l-1',
                    'media_type' => 'movie',
                    'item_count' => 42,
                    'total_bytes' => 1 << 30,
                    'transcode_cache_bytes' => 7,
                ],
            ],
        ]))->statsStorage());

        self::assertCount(1, $rows);
        self::assertSame(42, $rows[0]['item_count']);
        self::assertSame(1 << 30, $rows[0]['total_bytes']);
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
