<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Api;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\AuthResult;
use Phlix\Console\Config\TokenBundle;
use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use React\Promise\PromiseInterface;

/**
 * A throwing onTokenChanged hook (read-only fs, disk full) must not cost the
 * session it was meant to save: refresh()'s coalescing promise settles before
 * the persistence hook runs, and applyToken() catches and loudly logs hook
 * failures. Before the fix a throwing hook left refreshInFlight unsettled
 * forever — every later refresh joined the wedge and auth died until restart
 * [review console-api-014].
 */
final class ApiClientRefreshWedgeTest extends TestCase
{
    private const BASE = 'https://srv.example';

    private string $errorLogFile;
    private string|false $previousErrorLog;

    protected function setUp(): void
    {
        $this->previousErrorLog = ini_get('error_log');
        $path = tempnam(sys_get_temp_dir(), 'phlix-console-wedge-');
        self::assertIsString($path);
        $this->errorLogFile = $path;
        // The redirect itself is installed in each test body: PHPUnit
        // re-applies its own per-test error_log capture file after setUp, so an
        // ini_set here would be overwritten before the client ever runs.
    }

    protected function tearDown(): void
    {
        ini_set('error_log', $this->previousErrorLog === false ? '' : $this->previousErrorLog);
        @unlink($this->errorLogFile);
    }

    public function testThrowingHookStillSettlesRefreshAndLeavesNoWedge(): void
    {
        // Body-level redirect (see setUp note): error_log() output then lands
        // in our file instead of PHPUnit's private capture.
        ini_set('error_log', $this->errorLogFile);

        $t = (new FakeTransport())
            ->json(200, $this->authResponse('access-2', 'refresh-2'))
            ->json(200, $this->authResponse('access-3', 'refresh-3'));
        $client = new ApiClient(self::BASE, $t);
        $client->setToken(new TokenBundle('stale', 'ref-1'));
        $client->onTokenChanged(static function (TokenBundle $bundle): void {
            throw new \RuntimeException('disk says no: ' . $bundle->accessToken);
        });

        $bundle = $this->await($client->refresh());

        self::assertInstanceOf(TokenBundle::class, $bundle, 'a throwing persistence hook must not reject a good refresh');
        self::assertSame('access-2', $bundle->accessToken);
        self::assertSame('access-2', $client->token()?->accessToken, 'the in-memory token is applied despite the hook failure');

        $log = (string) file_get_contents($this->errorLogFile);
        self::assertStringContainsString('onTokenChanged hook failed', $log, 'the failure is logged loudly, never silent');
        self::assertStringContainsString('disk says no: access-2', $log);

        // The wedge probe: the next refresh must issue a NEW request and
        // settle — not join a stuck in-flight promise. (If wedged, await()
        // times out and returns null, failing the instanceof below.)
        $next = $this->await($client->refresh());

        self::assertInstanceOf(TokenBundle::class, $next, 'refresh is not wedged by the earlier hook failure');
        self::assertSame('access-3', $next->accessToken);
        self::assertSame('access-3', $client->token()?->accessToken);
        self::assertSame(2, $t->requestCount(), 'the second refresh hit the network instead of a stale in-flight promise');
    }

    public function testThrowingHookDoesNotUndoGoodLogin(): void
    {
        ini_set('error_log', $this->errorLogFile);

        $t = (new FakeTransport())->json(200, $this->authResponse('access-1', 'refresh-1'));
        $client = new ApiClient(self::BASE, $t);
        $client->onTokenChanged(static function (TokenBundle $bundle): void {
            throw new \RuntimeException('read-only fs');
        });

        $result = $this->await($client->login('joe', 'secret'));

        self::assertInstanceOf(AuthResult::class, $result, 'login succeeds even when persistence fails');
        self::assertSame('access-1', $result->tokens->accessToken);
        self::assertSame('access-1', $client->token()?->accessToken);

        $log = (string) file_get_contents($this->errorLogFile);
        self::assertStringContainsString('onTokenChanged hook failed: read-only fs', $log);
    }

    /** Login/refresh response fixture (same shape as ApiClientTest). */
    private function authResponse(string $access = 'access-1', string $refresh = 'refresh-1'): array
    {
        return [
            'access_token' => $access,
            'refresh_token' => $refresh,
            'token_type' => 'Bearer',
            'expires_in' => 3600,
            'user' => ['id' => 'u1', 'username' => 'joe', 'email' => 'joe@x.tld', 'is_admin' => 0, 'status' => 'active'],
        ];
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
}
