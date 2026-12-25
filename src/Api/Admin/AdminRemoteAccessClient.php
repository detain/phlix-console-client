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
use Phlix\Console\I18n\Lang;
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
     * preserving the screen's single-failure + `r` retry path. Session expiry
     * stays global ([phlix-console-admin-043]): an {@see AuthError} on ANY leg
     * rejects the fan-out untouched — but only after EVERY leg has settled and
     * its result been collected, so a dying session no longer aborts the
     * aggregation while its siblings are still in flight.
     *
     * @return PromiseInterface<RemoteAccessStatus>
     */
    public function remoteStatus(): PromiseInterface
    {
        // Collected by the legs' otherwise-handlers; settled before all() joins.
        /** @var list<\Throwable> $errors */
        $errors = [];
        // One guarded arm for all four legs ([phlix-console-admin-020]): the
        // idiom AdminDashboardClient already carries — the four verbatim
        // catch arms it replaces here are what made the error mapping
        // untestable per leg. NOTE: an explicit closure (not an arrow fn) so
        // $errors binds BY REFERENCE into the per-leg handlers — arrow capture
        // is by value and the leg appends would land in a throwaway copy.
        $guarded = static function (PromiseInterface $leg) use (&$errors): PromiseInterface {
            return $leg
                ->then(static fn (mixed $body): array => [true, Coerce::map($body)])
                ->otherwise(static function (\Throwable $e) use (&$errors): array {
                    // Collect, never abort ([phlix-console-admin-043]): even
                    // an AuthError is recorded like any other leg failure so
                    // every sibling settles; the join classifies below.
                    $errors[] = $e;

                    return [false, []];
                });
        };
        /** @var array<string, PromiseInterface<array{0:bool,1:array<string,mixed>}>> $legs */
        $legs = [
            'hub' => $guarded($this->api->send('GET', self::REMOTE . '/hub/status')),
            'subdomain' => $guarded($this->api->send('GET', self::REMOTE . '/subdomain/status')),
            'relay' => $guarded($this->api->send('GET', self::REMOTE . '/relay/status')),
            'portforward' => $guarded($this->api->send('GET', self::REMOTE . '/portforward/status')),
        ];

        return all($legs)->then(static function (array $results) use (&$errors): RemoteAccessStatus {
            // Classify only now that every leg has settled. Session expiry is
            // global, not per-sub-area: an AuthError on ANY leg rejects the
            // whole fan-out untouched so the screen's session-expiry
            // translation still fires ([phlix-console-admin-043]).
            foreach ($errors as $error) {
                if ($error instanceof AuthError) {
                    throw $error;
                }
            }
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
     * Enable the relay tunnel. Resolves a confirmation on a 200 — server prose
     * first, the curated `admin.remote_access.ack_relay_enabled` sentence on a
     * silent body [review console-admin-004]; on a
     * failure the friendly server `message` is surfaced (see the message-not-error
     * landmine on {@see remoteAction()}).
     *
     * @return PromiseInterface<string>
     */
    public function relayEnable(): PromiseInterface
    {
        return $this->remoteAction('/relay/enable', static fn (array $resp): string => self::messageOr($resp, Lang::t('admin.remote_access.ack_relay_enabled')));
    }

    /**
     * Disable the relay tunnel. Resolves a confirmation string (server prose
     * first, `admin.remote_access.ack_relay_disabled` on silence); surfaces the
     * friendly `message` on failure.
     *
     * @return PromiseInterface<string>
     */
    public function relayDisable(): PromiseInterface
    {
        return $this->remoteAction('/relay/disable', static fn (array $resp): string => self::messageOr($resp, Lang::t('admin.remote_access.ack_relay_disabled')));
    }

    /**
     * Ping the relay tunnel. Resolves the server's own prose when the 200 body
     * carries a `message`; otherwise the catalog `admin.remote_access.ack_relay_ping`
     * sentence with the body's {latency} [review console-admin-004 — the English
     * 'Relay ping: Nms' glue is gone from this client]. A 409 (relay not
     * connected) surfaces the friendly `message`.
     *
     * @return PromiseInterface<string>
     */
    public function relayPing(): PromiseInterface
    {
        return $this->remoteAction(
            '/relay/ping',
            static fn (array $resp): string => self::messageOr($resp, Lang::t('admin.remote_access.ack_relay_ping', ['latency' => Coerce::int($resp['latencyMs'] ?? 0)])),
        );
    }

    /**
     * Enable port forwarding. Resolves a confirmation string (server prose first,
     * `admin.remote_access.ack_portforward_enabled` on silence); a 500 surfaces the
     * friendly `message`.
     *
     * @return PromiseInterface<string>
     */
    public function portForwardEnable(): PromiseInterface
    {
        return $this->remoteAction('/portforward/enable', static fn (array $resp): string => self::messageOr($resp, Lang::t('admin.remote_access.ack_portforward_enabled')));
    }

    /**
     * Disable port forwarding. Resolves a confirmation string (server prose first,
     * `admin.remote_access.ack_portforward_disabled` on silence); surfaces the
     * friendly `message` on failure.
     *
     * @return PromiseInterface<string>
     */
    public function portForwardDisable(): PromiseInterface
    {
        return $this->remoteAction('/portforward/disable', static fn (array $resp): string => self::messageOr($resp, Lang::t('admin.remote_access.ack_portforward_disabled')));
    }

    /**
     * List the discovered port-forward candidates — the reachable hostname URLs
     * the server probed for itself, each with its detected external IP + port. Like
     * the remote-access status GETs (and UNLIKE the dashboard), the
     * {@see \Phlix\Server\Http\Controllers\Admin\AdminHubController} is per-controller
     * TOP-LEVEL, so the list is read straight from `$body['candidates']` via
     * {@see PortForwardCandidate::listFromArray()}; a `{data:{candidates}}` wrapper
     * therefore yields an empty list.
     * A rejection re-surfaces the server's friendly `message` — the candidates 500
     * body uses `message`, NOT `error` (see {@see reThrowFriendly()}).
     *
     * @return PromiseInterface<list<PortForwardCandidate>>
     */
    public function portForwardCandidates(): PromiseInterface
    {
        return $this->api->send('GET', self::REMOTE . '/portforward/candidates')
            ->then(static fn (array $body): array => PortForwardCandidate::listFromArray($body['candidates'] ?? null))
            ->otherwise(self::reThrowFriendly(...));
    }

    /**
     * Claim a managed subdomain. Server prose rides first ([review
     * phlix-console-admin-034]); when the 200 body is silent, the resolved string
     * falls back to the catalog `admin.remote_access.ack_subdomain_claimed_fqdn`
     * sentence with the body's {fqdn}, then `admin.remote_access.ack_subdomain_claimed`
     * [review console-admin-004: the English 'Claimed ' glue is gone — the
     * interpolation rides the catalog's {fqdn} slot]. A 409 (already claimed)
     * surfaces the friendly `message`.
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

            return $fqdn === null
                ? Lang::t('admin.remote_access.ack_subdomain_claimed')
                : Lang::t('admin.remote_access.ack_subdomain_claimed_fqdn', ['fqdn' => $fqdn]);
        });
    }

    /**
     * Release the managed subdomain. Resolves a confirmation string (server prose
     * first, `admin.remote_access.ack_subdomain_released` on silence); a 409 (not
     * claimed) surfaces the friendly `message`.
     *
     * @return PromiseInterface<string>
     */
    public function subdomainRelease(): PromiseInterface
    {
        return $this->remoteAction('/subdomain/release', static fn (array $resp): string => self::messageOr($resp, Lang::t('admin.remote_access.ack_subdomain_released')));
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
