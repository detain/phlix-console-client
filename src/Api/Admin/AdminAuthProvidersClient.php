<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Api\Admin;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\Dto\Coerce;
use Phlix\Console\Api\Dto\Admin\AuthProviderState;
use React\Promise\PromiseInterface;

/**
  * Typed client for the admin auth-provider rails (providers list, enable /
 * disable, OIDC/LDAP/GitHub config and the LDAP test), split out of
 * {@see AdminClient} (S-admin-21). Byte-identical bodies.
 */
final class AdminAuthProvidersClient
{
    use AdminRailHelpers;

    public function __construct(
        private readonly ApiClient $api,
    ) {
    }

    /** The base path every auth-providers endpoint hangs off. */
    private const AUTH_PROVIDERS = '/api/v1/admin/auth-providers';

    /**
     * List all registered auth providers with their enabled and live state.
     * The AuthProviderController reply is a BARE `{providers: [...]}` object
     * with no success key, so {@see
     * \Phlix\Console\Api\ApiClient::decode()} passes it through untouched and the
     * list is read from top-level `$body['providers']`.
     *
     * Each row carries {name, enabled, supports_authentication, live} — there is
     * NO 'configured' key on the wire. Each row arrives as a parsed
     * {@see AuthProviderState}: the legacy `live` fallback to
     * `supports_authentication` resolves at the DTO boundary, and every string
     * passes the {@see Coerce} terminal-sanitize law. A non-list yields an
     * empty list.
     *
     * @return PromiseInterface<list<AuthProviderState>>
     */
    public function listAuthProviders(): PromiseInterface
    {
        return $this->api->send('GET', self::AUTH_PROVIDERS)
            ->then(static fn (array $body): array => AuthProviderState::listFromArray(
                $body['providers'] ?? null,
            ));
    }

    /**
     * Enable an auth provider by name. Rejects with server `error` on failure.
     *
     * @return PromiseInterface<null>
     */
    public function enableAuthProvider(string $name): PromiseInterface
    {
        return $this->api->send('POST', self::AUTH_PROVIDERS . '/' . rawurlencode($name) . '/enable')
            ->then(static fn (): null => null);
    }

    /**
     * Disable an auth provider by name. Rejects with server `error` on failure.
     *
     * @return PromiseInterface<null>
     */
    public function disableAuthProvider(string $name): PromiseInterface
    {
        return $this->api->send('POST', self::AUTH_PROVIDERS . '/' . rawurlencode($name) . '/disable')
            ->then(static fn (): null => null);
    }

    /**
     * Fetch the OIDC provider configuration. The server strips `client_secret`
     * from the response; this method applies additional defense-in-depth masking.
     *
     * @return PromiseInterface<array<string,mixed>>
     */
    public function getOidcConfig(): PromiseInterface
    {
        return $this->api->send('GET', self::AUTH_PROVIDERS . '/oidc/config')
            ->then(static fn (array $body): array => self::maskKey($body, 'client_secret'));
    }

    /**
     * Save OIDC provider configuration. A blank `client_secret` keeps the stored
     * one. Rejects with server `error` on validation failure.
     *
     * @param array<string, mixed> $config
     * @return PromiseInterface<string>
     */
    public function saveOidcConfig(array $config): PromiseInterface
    {
        return $this->api->send('POST', self::AUTH_PROVIDERS . '/oidc/config', [], $config)
            ->then(static fn (array $resp): string => self::messageOr($resp, 'OIDC settings saved'));
    }

    /**
     * Fetch the LDAP provider configuration. The server strips `bind_pw` from the
     * response; this method applies additional defense-in-depth masking.
     *
     * @return PromiseInterface<array<string,mixed>>
     */
    public function getLdapConfig(): PromiseInterface
    {
        return $this->api->send('GET', self::AUTH_PROVIDERS . '/ldap/config')
            ->then(static fn (array $body): array => self::maskKey($body, 'bind_pw'));
    }

    /**
     * Save LDAP provider configuration. A blank `bind_pw` keeps the stored
     * password. Rejects with server `error` on validation failure.
     *
     * @param array<string, mixed> $config
     * @return PromiseInterface<string>
     */
    public function saveLdapConfig(array $config): PromiseInterface
    {
        return $this->api->send('POST', self::AUTH_PROVIDERS . '/ldap/config', [], $config)
            ->then(static fn (array $resp): string => self::messageOr($resp, 'LDAP settings saved'));
    }

    /**
     * Test LDAP connection with the supplied configuration. Returns a descriptive
     * message string indicating success or failure.
     *
     * @param array<string, mixed> $config
     * @return PromiseInterface<string>
     */
    public function testLdapConnection(array $config): PromiseInterface
    {
        return $this->api->send('POST', self::AUTH_PROVIDERS . '/ldap/test', [], $config)
            ->then(static fn (array $resp): string => self::messageOr($resp, 'Connection test complete'));
    }

    /**
     * Fetch the GitHub OAuth provider configuration. The server strips any secret
     * from the response; defense-in-depth masking is applied.
     *
     * @return PromiseInterface<array<string,mixed>>
     */
    public function getGithubConfig(): PromiseInterface
    {
        return $this->api->send('GET', self::AUTH_PROVIDERS . '/github/config')
            ->then(static fn (array $body): array => self::maskKey($body, 'client_secret'));
    }

    /**
     * Save GitHub OAuth provider configuration. A blank `client_secret` keeps the
     * stored one. Rejects with server `error` on validation failure.
     *
     * @param array<string, mixed> $config
     * @return PromiseInterface<string>
     */
    public function saveGithubConfig(array $config): PromiseInterface
    {
        return $this->api->send('POST', self::AUTH_PROVIDERS . '/github/config', [], $config)
            ->then(static fn (array $resp): string => self::messageOr($resp, 'GitHub settings saved'));
    }
}
