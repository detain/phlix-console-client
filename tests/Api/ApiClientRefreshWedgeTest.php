<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Api;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\ApiError;
use Phlix\Console\Api\AuthError;
use Phlix\Console\Api\AuthResult;
use Phlix\Console\Api\Transport;
use Phlix\Console\Config\TokenBundle;
use Phlix\Console\I18n\Lang;
use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use React\Http\Message\Response;
use React\Promise\Deferred;
use React\Promise\PromiseInterface;

/**
 * A throwing onTokenChanged hook (read-only fs, disk full) must not cost the
 * session it was meant to save: refresh()'s coalescing promise settles before
 * the persistence hook runs, and applyToken() catches and loudly logs hook
 * failures. Before the fix a throwing hook left refreshInFlight unsettled
 * forever — every later refresh joined the wedge and auth died until restart
 * [review console-api-014].
 *
 * The file also carries the refresh-and-retry ladder's server-switch arms: a
 * setBaseUrl() that lands between the refresh and the retried leg must re-type
 * that leg's 401 as a server-switch failure, never a session-expired of the
 * wrong server [review console-api-022].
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

    /**
     * [review console-api-022] The retried leg of retryOnAuthError must carry
     * the same [CON-S7] generation recheck as the first leg and the
     * refresh-failure leg: if setBaseUrl() lands while the retry is in flight,
     * the second 401 is a wrong-server artifact (the retried dial carries the
     * PREVIOUS server's rotated token to the NEW base URL), not an expiry of
     * the new server's session. Before the fix it surfaced raw — an AuthError
     * the App renders as auth.session_expired, bouncing the user to login on
     * the wrong server; it must instead re-type as the non-auth
     * api.server_changed ApiError.
     */
    public function testServerSwitchBetweenRefreshAndRetryRetypesTheSecondFourOne(): void
    {
        $transport = new class () implements Transport {
            /** @var Deferred<ResponseInterface> */
            public Deferred $pending;

            public int $sends = 0;

            public function send(string $method, string $url, array $headers, string $body): PromiseInterface
            {
                $this->sends++;
                $this->pending = new Deferred();

                return $this->pending->promise();
            }
        };
        $client = new ApiClient(self::BASE, $transport);
        $client->setToken(new TokenBundle('stale', 'ref-A', 'Bearer', null));

        $outcome = null;
        $client->libraries()->then(
            static function () use (&$outcome): void {
                $outcome = 'resolved';
            },
            static function (\Throwable $e) use (&$outcome): void {
                $outcome = $e;
            },
        );

        // Leg 1: server A answers 401, so the ladder starts a refresh against A.
        $transport->pending->resolve(new Response(401, [], ''));
        self::assertSame(2, $transport->sends, 'the refresh dial is in flight');

        // A's refresh settles; the retried leg goes out while the client
        // still points at A.
        $transport->pending->resolve(new Response(
            200,
            ['Content-Type' => 'application/json'],
            (string) json_encode($this->authResponse('access-A', 'refresh-A')),
        ));
        self::assertSame(3, $transport->sends, 'the retried leg went out after the refresh');

        // The user switches to server B while the retried leg is in flight,
        // and that leg comes back 401.
        $client->setBaseUrl('https://other.example');
        $transport->pending->resolve(new Response(401, [], ''));

        self::assertInstanceOf(ApiError::class, $outcome);
        self::assertNotInstanceOf(
            AuthError::class,
            $outcome,
            "the retried leg's stale 401 must not surface as a session-expired AuthError (the App would bounce B to login)",
        );
        self::assertSame(Lang::t('api.server_changed'), $outcome->getMessage());
        self::assertSame(0, $outcome->statusCode, 'the re-typed server-switch error carries no HTTP status');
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
