<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Api\Admin;

use Phlix\Console\Api\Admin\AdminClient;
use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\ApiError;
use Phlix\Console\Config\TokenBundle;
use Phlix\Console\Msg\AdminFilesystemLoadedMsg;
use Phlix\Console\Tests\Api\FakeTransport;
use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use React\Promise\PromiseInterface;

final class AdminClientTest extends TestCase
{
    private const BASE = 'https://srv.example';

    /** Wrap a `data` payload in the server's `{success, data, count}` envelope. */

    private function envelope(mixed $data): array
    {
        return ['success' => true, 'data' => $data, 'count' => is_array($data) ? count($data) : 1];
    }

    private function clientWith(FakeTransport $transport): AdminClient
    {
        $api = new ApiClient(self::BASE, $transport);
        $api->setToken(new TokenBundle('access-1', 'refresh-1', 'Bearer', time() + 3600));

        return new AdminClient($api);
    }

    /**
     * A client whose token has NO refresh half: retryOnAuthError() skips the
     * refresh dance and re-surfaces the 401 as an AuthError immediately, so
     * the propagation leg below exercises the real single-request path.
     */

    private function sessionExpiredClientWith(FakeTransport $transport): AdminClient
    {
        $api = new ApiClient(self::BASE, $transport);
        $api->setToken(new TokenBundle('access-1', '', 'Bearer', time() + 3600));

        return new AdminClient($api);
    }

    // ---- server control (S406: restart + fs browse) ---------------------

    public function testRestartServerPostsAndResolvesTheAckMessage(): void
    {
        // Real wire shape: 200 with NO `data` key — decode() passes the body
        // through, so the ack `message` becomes the promise value.
        $transport = (new FakeTransport())->json(200, ['success' => true, 'message' => 'Restart signal sent']);

        $message = $this->await($this->clientWith($transport)->restartServer());

        self::assertSame('Restart signal sent', $message);
        self::assertSame('POST', $transport->requestAt(0)['method']);
        $url = $transport->requestAt(0)['url'];
        self::assertStringContainsString('/api/v1/admin/restart', $url);
        self::assertStringNotContainsString('/admin/server/', $url, 'the never-registered /admin/server/* spelling must not return');
    }

    public function testRestartServerRejectsWithTheServerMessageOnA500(): void
    {
        // Non-2xx: decode() takes the `error` key as the ApiError message.
        $transport = (new FakeTransport())->json(500, [
            'success' => false,
            'error' => 'Restart failed',
            'message' => 'PID file not found',
        ]);

        $error = $this->awaitError($this->clientWith($transport)->restartServer());

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame('Restart failed', $error->getMessage());
    }

    public function testBrowseFilesystemUnwrapsTheDataEnvelopeAndMapsDirRows(): void
    {
        // Real FsBrowseController wire shape: enveloped, entries are name+path only.
        $transport = (new FakeTransport())->json(200, [
            'success' => true,
            'data' => [
                'path' => '/srv/media',
                'parent' => '/srv',
                'entries' => [
                    ['name' => 'movies', 'path' => '/srv/media/movies'],
                    ['name' => 'tv', 'path' => '/srv/media/tv'],
                ],
            ],
        ]);

        $rows = $this->await($this->clientWith($transport)->browseFilesystem('/srv/media'));

        self::assertSame([
            ['name' => 'movies', 'path' => '/srv/media/movies', 'type' => 'dir', 'size' => 0, 'modified' => ''],
            ['name' => 'tv', 'path' => '/srv/media/tv', 'type' => 'dir', 'size' => 0, 'modified' => ''],
        ], $rows, 'rows map dir-only constants onto the screen shape');
        self::assertSame('GET', $transport->requestAt(0)['method']);
        $url = $transport->requestAt(0)['url'];
        self::assertStringContainsString('/api/v1/admin/fs/browse', $url);
        self::assertStringContainsString('path=%2Fsrv%2Fmedia', $url, 'http_build_query percent-encodes the slashes');

        self::assertSame('s406-admin-restore-v1', AdminFilesystemLoadedMsg::RESTORE_PROVENANCE);
    }

    public function testBrowseFilesystemPassesTheServerTypeThrough(): void
    {
        // console-admin-053 / S-cadmin-038: a row carrying type/size/modified
        // keeps them — the mapping no longer force-types every row 'dir'.
        $transport = (new FakeTransport())->json(200, [
            'success' => true,
            'data' => [
                'path' => '/srv/media',
                'parent' => '/srv',
                'entries' => [
                    ['name' => 'movies', 'path' => '/srv/media/movies', 'type' => 'dir'],
                    ['name' => 'movie.mkv', 'path' => '/srv/media/movie.mkv', 'type' => 'file', 'size' => 1234567, 'modified' => '2026-12-01T00:00:00Z'],
                ],
            ],
        ]);

        $rows = $this->await($this->clientWith($transport)->browseFilesystem('/srv/media'));

        self::assertSame([
            ['name' => 'movies', 'path' => '/srv/media/movies', 'type' => 'dir', 'size' => 0, 'modified' => ''],
            ['name' => 'movie.mkv', 'path' => '/srv/media/movie.mkv', 'type' => 'file', 'size' => 1234567, 'modified' => '2026-12-01T00:00:00Z'],
        ], $rows, 'the server type rides through; absent metadata keeps the dir posture defaults');
    }

    public function testBrowseFilesystemRootsViewToleratesNullServerPath(): void
    {
        // Roots view: no query is sent and the server answers with data.path null.
        $transport = (new FakeTransport())->json(200, [
            'success' => true,
            'data' => [
                'path' => null,
                'parent' => null,
                'entries' => [['name' => 'media', 'path' => '/srv/media']],
            ],
        ]);

        $rows = $this->await($this->clientWith($transport)->browseFilesystem());

        self::assertCount(1, $rows);
        self::assertSame(['name' => 'media', 'path' => '/srv/media', 'type' => 'dir', 'size' => 0, 'modified' => ''], $rows[0]);
        $url = $transport->requestAt(0)['url'];
        self::assertStringNotContainsString('path=', $url, 'the roots view sends no path query');
        self::assertStringContainsString('/api/v1/admin/fs/browse', $url);
    }

    public function testBrowseFilesystemToleratesAMissingEntriesKey(): void
    {
        $transport = (new FakeTransport())->json(200, [
            'success' => true,
            'data' => ['path' => '/srv'],
        ]);

        $rows = $this->await($this->clientWith($transport)->browseFilesystem('/srv'));

        self::assertSame([], $rows, 'a missing entries key is an empty listing, never a crash');
    }

    public function testBrowseFilesystemRejectsOnA403JailEscape(): void
    {
        $transport = (new FakeTransport())->json(403, [
            'success' => false,
            'error' => 'Path is outside the allowed roots',
        ]);

        $error = $this->awaitError($this->clientWith($transport)->browseFilesystem('/etc'));

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame('Path is outside the allowed roots', $error->getMessage());
    }

    public function testRestartServerPropagatesAnAuthErrorUntouched(): void
    {
        $transport = (new FakeTransport())->json(401, ['error' => 'Unauthorized']);

        $error = $this->awaitError($this->sessionExpiredClientWith($transport)->restartServer());

        self::assertInstanceOf(\Phlix\Console\Api\AuthError::class, $error);
    }

    public function testRestartServerSurfacesTheAdminGuardOnA403(): void
    {
        $transport = (new FakeTransport())->json(403, ['error' => 'Admin access required']);

        $error = $this->awaitError($this->clientWith($transport)->restartServer());

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame('Admin access required', $error->getMessage());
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
