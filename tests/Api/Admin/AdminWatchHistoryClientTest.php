<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Api\Admin;

use PHPUnit\Framework\TestCase;
use Phlix\Console\Api\Admin\AdminWatchHistoryClient;
use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\Dto\Admin\WatchHistoryEntry;
use Phlix\Console\Config\TokenBundle;
use Phlix\Console\Tests\Api\FakeTransport;
use React\EventLoop\Loop;
use React\Promise\PromiseInterface;

final class AdminWatchHistoryClientTest extends TestCase
{
    private const BASE = 'https://srv.example';

    /** Wrap a `data` payload in the server's `{success, data, count}` envelope. */
    private function envelope(mixed $data): array
    {
        return ['success' => true, 'data' => $data, 'count' => is_array($data) ? count($data) : 1];
    }

    private function clientWith(FakeTransport $transport): AdminWatchHistoryClient
    {
        $api = new ApiClient(self::BASE, $transport);
        $api->setToken(new TokenBundle('access-1', 'refresh-1', 'Bearer', time() + 3600));

        return new AdminWatchHistoryClient($api);
    }

    public function testWatchHistoryResolvesFromTheControllersVerbatimEnvelope(): void
    {
        // phlix-server WatchHistoryController (:69-73): {success:true,data:[...],count:N}
        // — after the strip the closure body is the row list itself (count discarded).
        $transport = (new FakeTransport())->json(200, [
            'success' => true,
            'data' => [
                [
                    'id' => 'wh-1',
                    'media_item_id' => 'm-1',
                    'media_name' => 'Heat',
                    'media_type' => 'movie',
                    'user_id' => 'u-1',
                    'username' => 'joe',
                    'last_watched_at' => '2026-12-01 09:00:00',
                    'playback_status' => 'completed',
                ],
            ],
            'count' => 1,
        ]);

        $entries = $this->await($this->clientWith($transport)->watchHistory());

        self::assertCount(1, $entries, 'the stripped row list must arrive, not an empty list');
        self::assertInstanceOf(WatchHistoryEntry::class, $entries[0]);
        self::assertSame('joe', $entries[0]->username);
        self::assertSame('Heat', $entries[0]->mediaName);
        self::assertStringContainsString('/api/v1/admin/watch-history', $transport->requestAt(0)['url']);
        self::assertStringContainsString('limit=50', $transport->requestAt(0)['url']);
    }

    public function testWatchHistoryToleratesAnEmptyDataList(): void
    {
        $transport = (new FakeTransport())->json(200, ['success' => true, 'data' => [], 'count' => 0]);

        self::assertSame([], $this->await($this->clientWith($transport)->watchHistory()));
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
