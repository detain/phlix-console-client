<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Api\Admin;

use PHPUnit\Framework\TestCase;
use Phlix\Console\Api\Admin\AdminAuthProvidersClient;
use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\ApiError;
use Phlix\Console\Api\Dto\Admin\AuthProviderState;
use Phlix\Console\Config\TokenBundle;
use Phlix\Console\Tests\Api\FakeTransport;
use React\EventLoop\Loop;
use React\Promise\PromiseInterface;

final class AdminAuthProvidersClientTest extends TestCase
{
    private const BASE = 'https://srv.example';

    /** Wrap a `data` payload in the server's `{success, data, count}` envelope. */
    private function envelope(mixed $data): array
    {
        return ['success' => true, 'data' => $data, 'count' => is_array($data) ? count($data) : 1];
    }

    private function clientWith(FakeTransport $transport): AdminAuthProvidersClient
    {
        $api = new ApiClient(self::BASE, $transport);
        $api->setToken(new TokenBundle('access-1', 'refresh-1', 'Bearer', time() + 3600));

        return new AdminAuthProvidersClient($api);
    }

    /**
     * A client whose token has NO refresh half: retryOnAuthError() skips the
     * refresh dance and re-surfaces the 401 as an AuthError immediately, so
     * the propagation legs below exercise the real single-request path.
     */
    private function sessionExpiredClientWith(FakeTransport $transport): AdminAuthProvidersClient
    {
        $api = new ApiClient(self::BASE, $transport);
        $api->setToken(new TokenBundle('access-1', '', 'Bearer', time() + 3600));

        return new AdminAuthProvidersClient($api);
    }

    public function testListAuthProvidersResolvesFromTheControllersBareShape(): void
    {
        // phlix-server AuthProviderController::list (:117) emits a BARE
        // {providers:[...]} — no success key — so decode() passes it through
        // untouched and the list sits at the TOP LEVEL of the closure body.
        // The old client docblock claimed {success,data:{providers}}: never true.
        // Rows carry {name, supports_authentication, live, enabled} and NO
        // 'configured' key: the DTO parses each row into an AuthProviderState.
        $transport = (new FakeTransport())->json(200, [
            'providers' => [
                ['name' => 'oidc', 'supports_authentication' => true, 'live' => true, 'enabled' => true],
            ],
        ]);

        $providers = $this->await($this->clientWith($transport)->listAuthProviders());

        self::assertCount(1, $providers, 'the bare top-level providers list must arrive');
        self::assertContainsOnlyInstancesOf(AuthProviderState::class, $providers);
        self::assertSame('oidc', $providers[0]->name);
        self::assertTrue($providers[0]->enabled);
        self::assertTrue($providers[0]->live, 'live parses at the boundary');
        self::assertArrayNotHasKey(
            'configured',
            get_object_vars($providers[0]),
            'the server emits no configured key — parsed rows never carry one',
        );
    }

    public function testListAuthProvidersRailResolvesTheLegacyLiveFallback(): void
    {
        // On the server, live and supports_authentication are emitted from one
        // value, so an old row lacking `live` must still read the legacy key;
        // an explicit live=false is NOT resurrected by the legacy key.
        $transport = (new FakeTransport())->json(200, [
            'providers' => [
                ['name' => 'ldap', 'supports_authentication' => true],
                ['name' => 'github', 'supports_authentication' => true, 'live' => false],
            ],
        ]);

        $providers = $this->await($this->clientWith($transport)->listAuthProviders());

        self::assertTrue($providers[0]->live, 'a legacy row without live reads supports_authentication');
        self::assertFalse($providers[1]->live, 'an explicit live keeps precedence');
    }

    public function testListAuthProvidersToleratesAMissingProvidersKey(): void
    {
        $transport = (new FakeTransport())->json(200, []);

        self::assertSame([], $this->await($this->clientWith($transport)->listAuthProviders()));
    }

    public function testEnableAuthProviderPostsTheNamedRailAndResolvesNull(): void
    {
        $transport = (new FakeTransport())->json(200, ['success' => true]);

        self::assertNull($this->await($this->clientWith($transport)->enableAuthProvider('oidc')));
        self::assertSame('POST', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/admin/auth-providers/oidc/enable', $transport->requestAt(0)['url']);
    }

    public function testDisableAuthProviderPostsTheNamedRailAndResolvesNull(): void
    {
        $transport = (new FakeTransport())->json(200, ['success' => true]);

        self::assertNull($this->await($this->clientWith($transport)->disableAuthProvider('github')));
        self::assertStringContainsString('/api/v1/admin/auth-providers/github/disable', $transport->requestAt(0)['url']);
    }

    public function testEnableAuthProviderSurfacesTheGuardOnA403(): void
    {
        $transport = (new FakeTransport())->json(403, ['error' => 'Admin access required']);

        $error = $this->awaitError($this->clientWith($transport)->enableAuthProvider('oidc'));

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame('Admin access required', $error->getMessage());
        self::assertSame(403, $error->statusCode);
    }

    public function testDisableAuthProviderSurfacesTheLockoutGuardOnA422(): void
    {
        // The server's F7 all-off lockout guard answers with its reason in `error`.
        $transport = (new FakeTransport())->json(422, ['error' => 'Cannot disable the last enabled authentication method.']);

        $error = $this->awaitError($this->clientWith($transport)->disableAuthProvider('password'));

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame('Cannot disable the last enabled authentication method.', $error->getMessage());
    }

    public function testEnableAuthProviderPropagatesAnAuthErrorUntouched(): void
    {
        $transport = (new FakeTransport())->json(401, ['error' => 'Unauthorized']);

        $error = $this->awaitError($this->sessionExpiredClientWith($transport)->enableAuthProvider('oidc'));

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
