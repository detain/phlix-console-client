<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Api\Admin;

use Phlix\Console\Api\Admin\AdminParentalClient;
use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\ApiError;
use Phlix\Console\Api\Dto\Admin\Parental\AccessSchedule;
use Phlix\Console\Api\Dto\Admin\Parental\ProfileStreamLimit;
use Phlix\Console\Api\Dto\Admin\Parental\ProfileTag;
use Phlix\Console\Config\TokenBundle;
use Phlix\Console\Tests\Api\FakeTransport;
use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use React\Promise\PromiseInterface;

final class AdminParentalClientTest extends TestCase
{
    private const BASE = 'https://srv.example';

    /** Wrap a `data` payload in the server's `{success, data, count}` envelope. */

    private function envelope(mixed $data): array
    {
        return ['success' => true, 'data' => $data, 'count' => is_array($data) ? count($data) : 1];
    }

    private function clientWith(FakeTransport $transport): AdminParentalClient
    {
        $api = new ApiClient(self::BASE, $transport);
        $api->setToken(new TokenBundle('access-1', 'refresh-1', 'Bearer', time() + 3600));

        return new AdminParentalClient($api);
    }

    // ---- parental controls (schedules) ---------------------------------

    public function testProfileSchedulesFetchesTheScheduleList(): void
    {
        $transport = (new FakeTransport())->json(200, [
            'schedules' => [
                ['id' => 1, 'profile_id' => 'p-42', 'name' => 'Weekday Evenings', 'start_time' => '18:00:00', 'end_time' => '22:00:00', 'days_of_week' => ['mon', 'tue', 'wed', 'thu', 'fri'], 'is_active' => true],
                ['id' => 2, 'profile_id' => 'p-42', 'name' => 'Weekend Mornings', 'start_time' => '08:00:00', 'end_time' => '12:00:00', 'days_of_week' => ['sat', 'sun'], 'is_active' => false],
            ],
        ]);

        $schedules = $this->await($this->clientWith($transport)->profileSchedules('p-42'));

        self::assertCount(2, $schedules);
        self::assertContainsOnlyInstancesOf(AccessSchedule::class, $schedules);
        self::assertSame('Weekday Evenings', $schedules[0]->name);
        self::assertSame(['mon', 'tue', 'wed', 'thu', 'fri'], $schedules[0]->daysOfWeek);
        self::assertTrue($schedules[0]->isActive);
        self::assertFalse($schedules[1]->isActive);
        self::assertSame('GET', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/profiles/p-42/schedules', $transport->requestAt(0)['url']);
    }

    public function testProfileSchedulesToleratesEmptyList(): void
    {
        $transport = (new FakeTransport())->json(200, []);

        $schedules = $this->await($this->clientWith($transport)->profileSchedules('p-42'));

        self::assertSame([], $schedules);
    }

    public function testCreateProfileSchedulePostsAndReturnsMessage(): void
    {
        $transport = (new FakeTransport())->json(201, ['schedule_id' => 5, 'message' => 'Schedule created']);

        $message = $this->await($this->clientWith($transport)->createProfileSchedule('p-42', 'Weekday Evenings', '18:00:00', '22:00:00', ['mon', 'tue', 'wed', 'thu', 'fri'], true));

        self::assertSame('Schedule created', $message);
        self::assertSame('POST', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/profiles/p-42/schedules', $transport->requestAt(0)['url']);
        /** @var array<string,mixed> $body */
        $body = json_decode($transport->requestAt(0)['body'], true);
        self::assertSame('Weekday Evenings', $body['name']);
        self::assertSame('18:00:00', $body['start_time']);
        self::assertSame('22:00:00', $body['end_time']);
        self::assertSame(['mon', 'tue', 'wed', 'thu', 'fri'], $body['days_of_week']);
        self::assertTrue($body['is_active']);
    }

    public function testDeleteProfileScheduleSendsDeleteAndReturnsMessage(): void
    {
        $transport = (new FakeTransport())->json(200, ['message' => 'Schedule deleted']);

        $message = $this->await($this->clientWith($transport)->deleteProfileSchedule('p-42', 1));

        self::assertSame('Schedule deleted', $message);
        self::assertSame('DELETE', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/profiles/p-42/schedules/1', $transport->requestAt(0)['url']);
    }

    // ---- parental controls (tags) ---------------------------------------

    public function testProfileTagsFetchesTheTagList(): void
    {
        $transport = (new FakeTransport())->json(200, [
            'tags' => [
                ['id' => 1, 'profile_id' => 'p-42', 'tag' => 'kids', 'tag_type' => 'blocked'],
                ['id' => 2, 'profile_id' => 'p-42', 'tag' => 'family', 'tag_type' => 'allowed'],
            ],
        ]);

        $tags = $this->await($this->clientWith($transport)->profileTags('p-42'));

        self::assertCount(2, $tags);
        self::assertContainsOnlyInstancesOf(ProfileTag::class, $tags);
        self::assertSame('kids', $tags[0]->tag);
        self::assertSame('blocked', $tags[0]->tagType);
        self::assertSame('GET', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/profiles/p-42/tags', $transport->requestAt(0)['url']);
    }

    public function testAddProfileTagPostsAndReturnsMessage(): void
    {
        $transport = (new FakeTransport())->json(201, ['tag_id' => 3, 'message' => 'Tag added']);

        $message = $this->await($this->clientWith($transport)->addProfileTag('p-42', 'restricted', 'blocked'));

        self::assertSame('Tag added', $message);
        self::assertSame('POST', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/profiles/p-42/tags', $transport->requestAt(0)['url']);
        /** @var array<string,mixed> $body */
        $body = json_decode($transport->requestAt(0)['body'], true);
        self::assertSame('restricted', $body['tag']);
        self::assertSame('blocked', $body['tag_type']);
    }

    public function testDeleteProfileTagSendsDeleteAndReturnsMessage(): void
    {
        $transport = (new FakeTransport())->json(200, ['message' => 'Tag removed']);

        $message = $this->await($this->clientWith($transport)->deleteProfileTag('p-42', 1));

        self::assertSame('Tag removed', $message);
        self::assertSame('DELETE', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/profiles/p-42/tags/1', $transport->requestAt(0)['url']);
    }

    // ---- parental controls (stream limits) ------------------------------

    public function testProfileStreamLimitsFetchesStreamLimits(): void
    {
        $transport = (new FakeTransport())->json(200, [
            'stream_limits' => ['max_concurrent_streams' => 3, 'max_total_bandwidth_kbps' => 1000],
        ]);

        $limit = $this->await($this->clientWith($transport)->profileStreamLimits('p-42'));

        self::assertInstanceOf(ProfileStreamLimit::class, $limit);
        self::assertSame(3, $limit->maxConcurrentStreams);
        self::assertSame(1000, $limit->maxTotalBandwidthKbps);
        self::assertSame('GET', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/profiles/p-42/stream-limits', $transport->requestAt(0)['url']);
    }

    public function testUpdateProfileStreamLimitsPutsNewLimits(): void
    {
        $transport = (new FakeTransport())->json(200, ['message' => 'Stream limits updated', 'stream_limits' => ['max_concurrent_streams' => 5, 'max_total_bandwidth_kbps' => 2000]]);

        $message = $this->await($this->clientWith($transport)->updateProfileStreamLimits('p-42', 5, 2000));

        self::assertSame('Stream limits updated', $message);
        self::assertSame('PUT', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/profiles/p-42/stream-limits', $transport->requestAt(0)['url']);
        /** @var array<string,mixed> $body */
        $body = json_decode($transport->requestAt(0)['body'], true);
        self::assertSame(5, $body['max_concurrent_streams']);
        self::assertSame(2000, $body['max_total_bandwidth_kbps']);
    }

    public function testUpdateProfileStreamLimitsOmitsNullBandwidth(): void
    {
        $transport = (new FakeTransport())->json(200, ['message' => 'Stream limits updated', 'stream_limits' => ['max_concurrent_streams' => 2]]);

        $this->await($this->clientWith($transport)->updateProfileStreamLimits('p-42', 2, null));

        /** @var array<string,mixed> $body */
        $body = json_decode($transport->requestAt(0)['body'], true);
        self::assertSame(2, $body['max_concurrent_streams']);
        self::assertArrayNotHasKey('max_total_bandwidth_kbps', $body);
    }

    public function testParentalRailsUrlEncodeTheProfileIdPathSegment(): void
    {
        // [phlix-console-admin-040] profile ids are opaque strings — a '/' must
        // not splice an extra segment and a ' ' must not split the path. Every
        // rail below must carry the SAME rawurlencoded segment; the existing
        // 'p-42' pins are the unchanged-direction belt (encoding is a no-op on
        // ids that need none).
        $encoded = 'p%2042%2Fx';
        $cases = [
            'profileSchedules' => [
                (new FakeTransport())->json(200, []),
                static fn (AdminParentalClient $c) => $c->profileSchedules('p 42/x'),
            ],
            'createProfileSchedule' => [
                (new FakeTransport())->json(201, ['message' => 'Schedule created']),
                static fn (AdminParentalClient $c) => $c->createProfileSchedule('p 42/x', 'N', '18:00:00', '22:00:00', ['mon'], true),
            ],
            'deleteProfileSchedule' => [
                (new FakeTransport())->json(200, ['message' => 'Schedule deleted']),
                static fn (AdminParentalClient $c) => $c->deleteProfileSchedule('p 42/x', 1),
            ],
            'profileTags' => [
                (new FakeTransport())->json(200, []),
                static fn (AdminParentalClient $c) => $c->profileTags('p 42/x'),
            ],
            'addProfileTag' => [
                (new FakeTransport())->json(201, ['message' => 'Tag added']),
                static fn (AdminParentalClient $c) => $c->addProfileTag('p 42/x', 'restricted', 'blocked'),
            ],
            'deleteProfileTag' => [
                (new FakeTransport())->json(200, ['message' => 'Tag removed']),
                static fn (AdminParentalClient $c) => $c->deleteProfileTag('p 42/x', 1),
            ],
            'profileStreamLimits' => [
                (new FakeTransport())->json(200, []), // [console-admin-007: was riding the silent-200 default]
                static fn (AdminParentalClient $c) => $c->profileStreamLimits('p 42/x'),
            ],
            'updateProfileStreamLimits' => [
                (new FakeTransport())->json(200, ['message' => 'Stream limits updated']),
                static fn (AdminParentalClient $c) => $c->updateProfileStreamLimits('p 42/x', 5, 2000),
            ],
        ];

        foreach ($cases as $rail => [$transport, $call]) {
            /** @var FakeTransport $transport */
            $this->await($call($this->clientWith($transport)));
            $url = $transport->requestAt(0)['url'];
            self::assertStringContainsString('/api/v1/profiles/' . $encoded, $url, $rail . ' must carry the encoded segment');
            self::assertStringNotContainsString('/api/v1/profiles/p 42', $url, $rail . ' must not leak a raw space');
            self::assertStringNotContainsString('/api/v1/profiles/p 42/x/', $url, $rail . ' must not splice the slash');
        }
    }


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
