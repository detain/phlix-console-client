<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Api\Admin;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\ApiError;
use Phlix\Console\Api\AuthError;
use Phlix\Console\Api\Dto\Admin\HubStatus;
use Phlix\Console\Api\Dto\Admin\PortForwardCandidate;
use Phlix\Console\Api\Dto\Admin\PortForwardStatus;
use Phlix\Console\Api\Dto\Admin\RelayStatus;
use Phlix\Console\Api\Dto\Admin\RemoteAccessStatus;
use Phlix\Console\Api\Dto\Admin\SubdomainStatus;
use Phlix\Console\Api\Dto\Coerce;
use React\Promise\PromiseInterface;

use function React\Promise\all;

/**
 *
 * Typed client for the admin remote-access rails (hub/subdomain/relay/
 * port-forward status fan-out, relay + port-forward toggles, candidate
 * probes and managed-subdomain claim/release), split out of
 * {@see AdminClient} (S-admin-21 part 4). Byte-identical bodies.
 *
 * The hub-pairing siblings ({@see AdminHubClient}) share this class's base
 * path: the REMOTE const and the private {@see self::remoteAction()} glue
 * travel byte-ident into BOTH clients — the deliberate const-duplication
 * precedent set by the part-3 users split (each client stands alone).
 */
final class AdminRemoteAccessClient
{
    use AdminRailHelpers;

    /** The base path every remote-access endpoint hangs off. */
    private const REMOTE = '/api/v1/admin/remote';

    public function __construct(
        private readonly ApiClient $api,
    ) {
    }

    // ---- remote access -------------------------------------------------

    /**
     * Fetch all four remote-access statuses concurrently and assemble the
     * aggregate. Each of the four GETs is unenveloped (the
     * {@see \Phlix\Server\Http\Controllers\Admin\AdminHubController} is
     * per-controller TOP-LEVEL), so each leg's body is read straight into its DTO
     * (NOT `$body['data']`); a `{data:{...}}` wrapper therefore yields that
     * sub-area's tolerant unpaired / unclaimed / disconnected / disabled default.
     * Per-leg tolerance ([phlix-console-admin-044]): a leg that rejects resolves
     * `[]` into that same tolerant default, so one failing sub-area no longer
     * blanks the other three. Only if EVERY leg rejects is the aggregate
     * meaningless — then the first error is re-thrown and the call rejects,
     * preserving the screen's single-failure + `r` retry path (and its
     * session-expiry translation, since an auth failure rejects every leg).
     *
     * @return PromiseInterface<RemoteAccessStatus>
     */
    public function remoteStatus(): PromiseInterface
    {
        // Collected by the legs' otherwise-handlers; settled before all() joins.
        $errors = [];
        /** @var array<string, PromiseInterface<array{0:bool,1:array<string,mixed>}>> $legs */
        $legs = [
            'hub' => $this->api->send('GET', self::REMOTE . '/hub/status')
                ->then(static fn (mixed $body): array => [true, Coerce::map($body)])
                ->otherwise(static function (\Throwable $e) use (&$errors): array {
                    // Session expiry is global, not per-sub-area: an AuthError
                    // on ANY leg rejects the whole fan-out untouched.
                    if ($e instanceof AuthError) {
                        throw $e;
                    }
                    $errors[] = $e;

                    return [false, []];
                }),
            'subdomain' => $this->api->send('GET', self::REMOTE . '/subdomain/status')
                ->then(static fn (mixed $body): array => [true, Coerce::map($body)])
                ->otherwise(static function (\Throwable $e) use (&$errors): array {
                    // Session expiry is global, not per-sub-area: an AuthError
                    // on ANY leg rejects the whole fan-out untouched.
                    if ($e instanceof AuthError) {
                        throw $e;
                    }
                    $errors[] = $e;

                    return [false, []];
                }),
            'relay' => $this->api->send('GET', self::REMOTE . '/relay/status')
                ->then(static fn (mixed $body): array => [true, Coerce::map($body)])
                ->otherwise(static function (\Throwable $e) use (&$errors): array {
                    // Session expiry is global, not per-sub-area: an AuthError
                    // on ANY leg rejects the whole fan-out untouched.
                    if ($e instanceof AuthError) {
                        throw $e;
                    }
                    $errors[] = $e;

                    return [false, []];
                }),
            'portforward' => $this->api->send('GET', self::REMOTE . '/portforward/status')
                ->then(static fn (mixed $body): array => [true, Coerce::map($body)])
                ->otherwise(static function (\Throwable $e) use (&$errors): array {
                    // Session expiry is global, not per-sub-area: an AuthError
                    // on ANY leg rejects the whole fan-out untouched.
                    if ($e instanceof AuthError) {
                        throw $e;
                    }
                    $errors[] = $e;

                    return [false, []];
                }),
        ];

        return all($legs)->then(static function (array $results) use (&$errors): RemoteAccessStatus {
            $down = static fn (string $key): bool => ($results[$key] ?? [false, []])[0] !== true;
            if ($down('hub') && $down('subdomain') && $down('relay') && $down('portforward')) {
                throw $errors[0] ?? new \RuntimeException('remote-status fan-out failed');
            }

            return RemoteAccessStatus::fromParts(
                HubStatus::fromArray($results['hub'][1] ?? []),
                SubdomainStatus::fromArray($results['subdomain'][1] ?? []),
                RelayStatus::fromArray($results['relay'][1] ?? []),
                PortForwardStatus::fromArray($results['portforward'][1] ?? []),
            );
        });
    }

    /**
     * Enable the relay tunnel. Resolves a confirmation string on a 200; on a
     * failure the friendly server `message` is surfaced (see the message-not-error
     * landmine on {@see remoteAction()}).
     *
     * @return PromiseInterface<string>
     */
    public function relayEnable(): PromiseInterface
    {
        return $this->remoteAction('/relay/enable', static fn (array $resp): string => 'Relay enabled');
    }

    /**
     * Disable the relay tunnel. Resolves a confirmation string; surfaces the
     * friendly `message` on failure.
     *
     * @return PromiseInterface<string>
     */
    public function relayDisable(): PromiseInterface
    {
        return $this->remoteAction('/relay/disable', static fn (array $resp): string => 'Relay disabled');
    }

    /**
     * Ping the relay tunnel. Resolves "Relay ping: {latencyMs}ms" derived from the
     * 200 body; a 409 (relay not connected) surfaces the friendly `message`.
     *
     * @return PromiseInterface<string>
     */
    public function relayPing(): PromiseInterface
    {
        return $this->remoteAction(
            '/relay/ping',
            static fn (array $resp): string => 'Relay ping: ' . Coerce::int($resp['latencyMs'] ?? 0) . 'ms',
        );
    }

    /**
     * Enable port forwarding. Resolves a confirmation string; a 500 surfaces the
     * friendly `message`.
     *
     * @return PromiseInterface<string>
     */
    public function portForwardEnable(): PromiseInterface
    {
        return $this->remoteAction('/portforward/enable', static fn (array $resp): string => 'Port forwarding enabled');
    }

    /**
     * Disable port forwarding. Resolves a confirmation string; surfaces the
     * friendly `message` on failure.
     *
     * @return PromiseInterface<string>
     */
    public function portForwardDisable(): PromiseInterface
    {
        return $this->remoteAction('/portforward/disable', static fn (array $resp): string => 'Port forwarding disabled');
    }

    /**
     * List the discovered port-forward candidates — the reachable hostname URLs
     * the server probed for itself, each with its detected external IP + port. Like
     * the remote-access status GETs (and UNLIKE the dashboard), the
     * {@see \Phlix\Server\Http\Controllers\Admin\AdminHubController} is per-controller
     * TOP-LEVEL, so the list is read straight from `$body['candidates']` via
     * {@see mapList}; a `{data:{candidates}}` wrapper therefore yields an empty list.
     * A rejection re-surfaces the server's friendly `message` — the candidates 500
     * body uses `message`, NOT `error` (see {@see reThrowFriendly()}).
     *
     * @return PromiseInterface<list<PortForwardCandidate>>
     */
    public function portForwardCandidates(): PromiseInterface
    {
        return $this->api->send('GET', self::REMOTE . '/portforward/candidates')->then(static function (array $body): array {
            return self::mapList(
                $body['candidates'] ?? null,
                static fn (array $row): PortForwardCandidate => PortForwardCandidate::fromArray($row),
            );
        })->otherwise(self::reThrowFriendly(...));
    }

    /**
     * Claim a managed subdomain. Server prose rides first ([review
     * phlix-console-admin-034]); when the 200 body is silent, the resolved string
     * falls back to "Claimed {fqdn}" derived from the body, then the curated
     * 'Subdomain claimed'. A 409 (already claimed) surfaces the friendly `message`.
     *
     * @return PromiseInterface<string>
     */
    public function subdomainClaim(): PromiseInterface
    {
        return $this->remoteAction('/subdomain/claim', static function (array $resp): string {
            $server = Coerce::nstr($resp['message'] ?? null);
            if ($server !== null) {
                return $server;
            }

            $fqdn = Coerce::nstr($resp['fqdn'] ?? null) ?? Coerce::nstr($resp['subdomain'] ?? null);

            return $fqdn === null ? 'Subdomain claimed' : 'Claimed ' . $fqdn;
        });
    }

    /**
     * Release the managed subdomain. Resolves a confirmation string; a 409 (not
     * claimed) surfaces the friendly `message`.
     *
     * @return PromiseInterface<string>
     */
    public function subdomainRelease(): PromiseInterface
    {
        return $this->remoteAction('/subdomain/release', static fn (array $resp): string => 'Subdomain released');
    }

    /**
     * Fire one remote-access POST and resolve a confirmation string derived from
     * the 200 body. On rejection, prefer the server's friendly `message` (carried
     * on {@see ApiError::$body}) over the generic HTTP text — the remote-access
     * failure bodies (409 / 500) put their human text in `message`, NOT `error`,
     * so {@see ApiClient::decode()} would otherwise surface "Request failed
     * (HTTP …)". An {@see AuthError} (401) is let through untouched so the screen
     * can surface a session expiry rather than a toast.
     *
     * @param \Closure(array<string,mixed>): string $confirm
     * @return PromiseInterface<string>
     */
    private function remoteAction(string $suffix, \Closure $confirm): PromiseInterface
    {
        return $this->api->send('POST', self::REMOTE . $suffix)->then(
            static fn (array $resp): string => $confirm($resp),
            self::reThrowFriendly(...),
        );
    }
}
