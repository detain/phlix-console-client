<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Api\Admin;

use Phlix\Console\Api\Admin\AdminDlnaClient;
use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\ApiError;
use Phlix\Console\Api\Dto\Admin\DlnaServerStatus;
use Phlix\Console\Config\TokenBundle;
use Phlix\Console\Tests\Api\FakeTransport;
use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use React\Promise\PromiseInterface;

final class AdminDlnaClientTest extends TestCase
{
    private const BASE = 'https://srv.example';

    /** Wrap a `data` payload in the server's `{success, data, count}` envelope. */
    private function envelope(mixed $data): array
    {
        return ['success' => true, 'data' => $data, 'count' => is_array($data) ? count($data) : 1];
    }

    private function clientWith(FakeTransport $transport): AdminDlnaClient
    {
        $api = new ApiClient(self::BASE, $transport);
        $api->setToken(new TokenBundle('access-1', 'refresh-1', 'Bearer', time() + 3600));

        return new AdminDlnaClient($api);
    }

    // ---- DLNA server ---------------------------------------------------

    public function testDlnaStatusReadsTheTopLevelBody(): void
    {
        // The AdminDlnaServerController is unenveloped — the status is at the top level.
        $transport = (new FakeTransport())->json(200, [
            'enabled' => true,
            'running' => true,
            'serverId' => 'srv-1',
            'friendlyName' => 'Phlix',
            'port' => 1900,
            'baseUrl' => 'http://10.0.0.5:1900/',
        ]);

        $status = $this->await($this->clientWith($transport)->dlnaStatus());

        self::assertInstanceOf(DlnaServerStatus::class, $status);
        self::assertTrue($status->enabled);
        self::assertTrue($status->running);
        self::assertSame('srv-1', $status->serverId);
        self::assertSame(1900, $status->port);
        self::assertSame('GET', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/admin/dlna/status', $transport->requestAt(0)['url']);
    }

    public function testDlnaStatusReadsFromUnwrappedData(): void
    {
        // C1.4 FIX VERIFICATION: the client correctly reads from the unwrapped
        // {success:true,data:{enabled:…}} envelope, yielding the configured values.
        $transport = (new FakeTransport())->json(200, $this->envelope([
            'enabled' => true,
            'running' => true,
            'port' => 1900,
        ]));

        $status = $this->await($this->clientWith($transport)->dlnaStatus());

        self::assertInstanceOf(DlnaServerStatus::class, $status);
        self::assertTrue($status->enabled, 'an enveloped {data} wrapper must be read');
        self::assertTrue($status->running);
        self::assertSame(1900, $status->port);
        // [S-cadmin-006] the DTO emits a catalog key; the screen translates.
        self::assertSame('admin.dlna.state_running', $status->stateLabel());
    }

    public function testDlnaStatusAttachesTheBearerToken(): void
    {
        $transport = (new FakeTransport())->json(200, ['enabled' => false, 'running' => false]);

        $this->await($this->clientWith($transport)->dlnaStatus());

        self::assertSame('Bearer access-1', $transport->requestAt(0)['headers']['Authorization'] ?? null);
    }

    public function testStartDlnaResolvesTheConfirmationOnSuccess(): void
    {
        $transport = (new FakeTransport())->json(200, ['success' => true]);

        $message = $this->await($this->clientWith($transport)->startDlna());

        self::assertSame('DLNA server started', $message);
        self::assertSame('POST', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/admin/dlna/start', $transport->requestAt(0)['url']);
    }

    public function testStopDlnaResolvesTheConfirmationOnSuccess(): void
    {
        $transport = (new FakeTransport())->json(200, ['success' => true]);

        $message = $this->await($this->clientWith($transport)->stopDlna());

        self::assertSame('DLNA server stopped', $message);
        self::assertSame('POST', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/admin/dlna/stop', $transport->requestAt(0)['url']);
    }

    public function testStartDlnaSurfacesTheBodyMessageOnA409NotTheGenericHttpText(): void
    {
        // LANDMINE: failure bodies use `message`, NOT `error`, so ApiClient::decode()
        // would build the generic "Request failed (HTTP 409)". startDlna must
        // re-surface the friendly `body['message']` instead.
        $transport = (new FakeTransport())->json(409, ['success' => false, 'message' => 'DLNA server is already running']);

        $error = $this->awaitError($this->clientWith($transport)->startDlna());

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame('DLNA server is already running', $error->getMessage());
        self::assertSame(409, $error->statusCode);
    }

    public function testStopDlnaSurfacesTheBodyMessageOnA409(): void
    {
        $transport = (new FakeTransport())->json(409, ['success' => false, 'message' => 'DLNA server is not running']);

        $error = $this->awaitError($this->clientWith($transport)->stopDlna());

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame('DLNA server is not running', $error->getMessage());
    }

    public function testStartDlnaSurfacesTheBodyMessageOnA500(): void
    {
        $transport = (new FakeTransport())->json(500, ['success' => false, 'message' => 'Failed to start DLNA server']);

        $error = $this->awaitError($this->clientWith($transport)->startDlna());

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame('Failed to start DLNA server', $error->getMessage());
        self::assertSame(500, $error->statusCode);
    }

    public function testStartDlnaFallsBackToTheHttpMessageWhenNoBodyMessage(): void
    {
        // A failure with no `message` (and no `error`) leaves the generic text intact.
        $transport = (new FakeTransport())->json(500, ['success' => false]);

        $error = $this->awaitError($this->clientWith($transport)->startDlna());

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame('Request failed (HTTP 500)', $error->getMessage());
    }

    public function testStartDlnaPropagatesAnAuthErrorUntouched(): void
    {
        // A 401 stays an AuthError (NOT re-wrapped as a plain ApiError) so the
        // screen can surface a session expiry rather than a toast. An empty
        // refresh token means the 401 is not retried.
        $transport = (new FakeTransport())->json(401, ['error' => 'Unauthorized']);
        $api = new ApiClient(self::BASE, $transport);
        $api->setToken(new TokenBundle('access-1', '', 'Bearer', time() + 3600));

        $error = $this->awaitError((new AdminDlnaClient($api))->startDlna());

        self::assertInstanceOf(\Phlix\Console\Api\AuthError::class, $error);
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
