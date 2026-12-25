<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Api\Admin;

use PHPUnit\Framework\TestCase;
use Phlix\Console\Api\Admin\AdminAuthProvidersClient;
use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\ApiError;
use Phlix\Console\Api\Dto\Admin\AuthProviderState;
use Phlix\Console\Api\Dto\Admin\ServerSetting;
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

    public function testGetOidcConfigMasksThePresentClientSecret(): void
    {
        // phlix-server AdminAuthProviderController: 'A blank client_secret
        // keeps the stored one' — the GET belt replaces a present secret with
        // the literal mask, leaves every other setting intact, and passes a
        // blank/absent value through untouched.
        $transport = (new FakeTransport())->json(200, [
            'enabled' => true,
            'issuer' => 'https://idp.example/',
            'client_id' => 'console',
            'client_secret' => 'live-secret-material',
        ]);

        $config = $this->await($this->clientWith($transport)->getOidcConfig());

        self::assertSame(ServerSetting::MASK, $config['client_secret'], 'the mask is byte-ident to the providers rail');
        self::assertSame('console', $config['client_id'], 'non-secret keys survive verbatim');
        self::assertTrue($config['enabled']);
    }

    public function testGetOidcConfigPassesABlankClientSecretThrough(): void
    {
        $transport = (new FakeTransport())->json(200, ['client_id' => 'console', 'client_secret' => '']);

        $config = $this->await($this->clientWith($transport)->getOidcConfig());

        self::assertSame('', $config['client_secret'], 'an empty value is the server\'s keep-stored signal, never a mask');
    }

    public function testSaveOidcConfigPostsTheBodyVerbatimWithoutAFabricatedMask(): void
    {
        // The blank-keeps-stored merge is a SERVER law; the client's half is
        // to forward the form untouched — substituting the display mask into
        // the write would overwrite the stored secret with ServerSetting::MASK.
        $transport = (new FakeTransport())->json(200, ['message' => 'OIDC settings saved']);

        $message = $this->await($this->clientWith($transport)->saveOidcConfig([
            'enabled' => true,
            'client_id' => 'console',
            'client_secret' => '',
        ]));

        self::assertSame('OIDC settings saved', $message);
        $request = $transport->requestAt(0);
        self::assertStringEndsWith('/api/v1/admin/auth-providers/oidc/config', $request['url']);
        self::assertStringNotContainsString(ServerSetting::MASK, (string) $request['body'], 'the mask never leaks into the write');

        $posted = json_decode((string) $request['body'], true);
        self::assertSame('', $posted['client_secret'], 'a blank secret is forwarded verbatim (keep-stored)');
        self::assertSame('console', $posted['client_id']);
    }

    public function testGetLdapConfigMasksTheBindPassword(): void
    {
        $transport = (new FakeTransport())->json(200, [
            'enabled' => false,
            'server' => 'ldap://dir.example',
            'bind_pw' => 'hunter2',
        ]);

        $config = $this->await($this->clientWith($transport)->getLdapConfig());

        self::assertSame(ServerSetting::MASK, $config['bind_pw']);
        self::assertSame('ldap://dir.example', $config['server']);
    }

    public function testSaveLdapConfigForwardsABlankBindPasswordVerbatim(): void
    {
        $transport = (new FakeTransport())->json(200, ['message' => 'LDAP settings saved']);

        $this->await($this->clientWith($transport)->saveLdapConfig(['bind_pw' => '', 'server' => 'ldap://dir.example']));

        $request = $transport->requestAt(0);
        self::assertStringEndsWith('/api/v1/admin/auth-providers/ldap/config', $request['url']);
        self::assertStringNotContainsString(ServerSetting::MASK, (string) $request['body']);
        $posted = json_decode((string) $request['body'], true);
        self::assertSame('', $posted['bind_pw']);
    }

    public function testGetGithubConfigMasksTheClientSecret(): void
    {
        $transport = (new FakeTransport())->json(200, [
            'enabled' => true,
            'client_id' => 'gh-app',
            'client_secret' => 'ghp_secret',
        ]);

        $config = $this->await($this->clientWith($transport)->getGithubConfig());

        self::assertSame(ServerSetting::MASK, $config['client_secret']);
        self::assertSame('gh-app', $config['client_id']);
        self::assertArrayNotHasKey('bind_pw', $config, 'only the config\'s own keys pass through');
    }

    public function testSaveGithubConfigForwardsAPresentSecretOnlyAsTyped(): void
    {
        // A present value the operator re-typed is forwarded as-is (that IS
        // the new secret); the client's law is verbatim passthrough both ways.
        $transport = (new FakeTransport())->json(200, ['message' => 'GitHub settings saved']);

        $this->await($this->clientWith($transport)->saveGithubConfig(['client_secret' => 'ghp_new', 'client_id' => 'gh-app']));

        $request = $transport->requestAt(0);
        self::assertStringEndsWith('/api/v1/admin/auth-providers/github/config', $request['url']);
        self::assertStringNotContainsString(ServerSetting::MASK, (string) $request['body']);
        $posted = json_decode((string) $request['body'], true);
        self::assertSame('ghp_new', $posted['client_secret']);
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

    public function testConfigSaveRailsSurfaceTheValidationErrorOnA422(): void
    {
        $transport = (new FakeTransport())->json(422, ['error' => 'The issuer url must be https.']);

        $error = $this->awaitError($this->clientWith($transport)->saveOidcConfig(['issuer' => 'http://idp.example']));

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame('The issuer url must be https.', $error->getMessage());
        self::assertSame(422, $error->statusCode);
    }

    public function testConfigSaveRailsPropagateAnAuthErrorUntouched(): void
    {
        $transport = (new FakeTransport())->json(401, ['error' => 'Unauthorized']);

        $error = $this->awaitError($this->sessionExpiredClientWith($transport)->saveLdapConfig(['servers' => ['ldap.example']]));

        self::assertInstanceOf(\Phlix\Console\Api\AuthError::class, $error);
    }

    public function testTestLdapConnectionPostsTheDraftConfigAndPrefersServerProse(): void
    {
        $spoken = (new FakeTransport())->json(200, ['message' => 'Connection succeeded - 12 users would be found']);

        $message = $this->await($this->clientWith($spoken)->testLdapConnection(['servers' => ['ldap.example'], 'bind_dn' => 'cn=admin']));

        self::assertSame('Connection succeeded - 12 users would be found', $message);
        self::assertSame('POST', $spoken->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/admin/auth-providers/ldap/test', $spoken->requestAt(0)['url']);
        self::assertSame(
            ['servers' => ['ldap.example'], 'bind_dn' => 'cn=admin'],
            json_decode($spoken->requestAt(0)['body'], true),
            'the draft form data is posted verbatim',
        );

        $silent = (new FakeTransport())->json(200, []);
        self::assertSame('Connection test complete', $this->await($this->clientWith($silent)->testLdapConnection([])));
    }

    public function testTestLdapConnectionSurfacesTheServerErrorOnA500(): void
    {
        $transport = (new FakeTransport())->json(500, ['error' => 'LDAP test timed out']);

        $error = $this->awaitError($this->clientWith($transport)->testLdapConnection([]));

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame('LDAP test timed out', $error->getMessage());
        self::assertSame(500, $error->statusCode);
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
