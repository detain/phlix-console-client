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
 * Typed client for the admin auth-provider rails (providers list and
 * enable / disable), split out of {@see AdminClient} (S-admin-21). The
 * OIDC/LDAP/GitHub config and LDAP-test rails that came with the split had
 * zero callers in src — the settings form the screen docblock claimed was
 * never built (console-admin-011) — and were deleted in S-cadmin-022.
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
}
