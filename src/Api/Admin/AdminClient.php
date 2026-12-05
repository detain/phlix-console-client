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
use Phlix\Console\Api\Dto\Admin\Parental\AccessSchedule;
use Phlix\Console\Api\Dto\Admin\Parental\ProfileStreamLimit;
use Phlix\Console\Api\Dto\Admin\Parental\ProfileTag;
use Phlix\Console\Api\Dto\Admin\PortForwardCandidate;
use Phlix\Console\Api\Dto\Admin\PortForwardStatus;
use Phlix\Console\Api\Dto\Admin\RelayStatus;
use Phlix\Console\Api\Dto\Admin\RemoteAccessStatus;
use Phlix\Console\Api\Dto\Admin\SubdomainStatus;
use Phlix\Console\Api\Dto\Admin\ToneMappingSettings;
use Phlix\Console\Api\Dto\Admin\TranscodingAccelerators;
use Phlix\Console\Api\Dto\Coerce;
use React\Promise\PromiseInterface;

use function React\Promise\all;

/**
 * The typed client for the server's admin surfaces, layered over
 * {@see ApiClient::send()} (the public authed-JSON seam). One method per admin
 * surface returns a `PromiseInterface<Dto>`; later surfaces add sibling methods.
 *
 * DUAL AUTHORITY. Most routes here hang off the `/api/v1/admin/...` group,
 * which the server guards with AdminMiddleware. The profile parental screens
 * (schedules / tags / stream limits) deliberately call the user-scoped
 * `/api/v1/profiles/...` twins instead — plain-auth routes that enforce
 * owner-or-admin per-profile in the handler (server `ProfileAccessPolicy`).
 * An admin's token is also a member token, so the narrower route is exactly
 * as authorised for these edits while keeping each request to the principle
 * of least privilege; only the profile-by-id endpoints that truly
 * require admin scope (update/delete/PIN — split out in S-admin-21 part 3
 * to {@see AdminUserProfilesClient}) use the admin group. See the route
 * comments at {@see self::profileSchedules()} et al.
 *
 * The App holds NO AdminClient field — it is built locally in the App's
 * admin-section handler from the shared {@see ApiClient} (mirroring the
 * BooksStore-built-locally pattern), so admin code needs no constructor wiring.
 *
 * S-admin-21 PART 2 (split, continued): the dashboard/logs, server-settings,
 * plugins (+catalog/update) and live-tv rails moved to
 * {@see AdminDashboardClient}, {@see AdminServerSettingsClient},
 * {@see AdminPluginsClient} and {@see AdminLiveTvClient} (bodies byte-ident,
 * base-path consts and the https-source gate traveling with them). The never
 * wired media-match and poster rails and the one-way Trakt/Last.fm
 * disconnect rails were deleted (zero callers estate-wide); the two GET
 * service-status rails stay as the render-before-mutate read surface
 * (S-console-once-51). Manifest pins re-derived from the measured red.
 *
 * S-admin-21 PART 3 (split, continued): the user-management, profile-by-id,
 * library (scan/CRUD/clears/delete-all) and duplicate/merge rails and the
 * DLNA-server rails moved to {@see AdminUsersClient},
 * {@see AdminUserProfilesClient}, {@see AdminLibrariesClient} and
 * {@see AdminDlnaClient} (bodies byte-ident, base-path consts travelling
 * with them; the users base-path const is deliberately duplicated across
 * the two clients whose rails hang off it). The parental schedules/tags/
 * stream-limits twins stay here as the user-scoped least-privilege rails
 * until the part 4 Profiles/Parental client. Manifest pins re-derived from
 * the measured red.
 *
 * MAINTENANCE IS WEB-PORTAL SURFACE. The server exposes eight one-off admin
 * maintenance routes under `/api/v1/admin/maintenance/` — the GETs `tasks`,
 * `jobs` and `jobs/{id}` plus the POSTs `storage-snapshot`, `reap-scan-jobs`,
 * `reap-transcode-jobs`, `cleanup-orphaned-stats` and `dedupe-paths`
 * ({@see \Phlix\Server\Http\Controllers\Admin\MaintenanceController}), the
 * backend of the web portal's admin Tasks page. This client deliberately
 * binds none of them: a console maintenance tab is unfunded, and the
 * Filesystem screen is a directory browser, not a maintenance surface. The
 * scope is documented in docs/clients/console.md (administration section);
 * should the decision flip, the routes belong here as sibling methods plus a
 * manual row — never as ad-hoc calls from a screen.
 */
final class AdminClient
{
    use AdminRailHelpers;

    /** The base path every remote-access endpoint hangs off. */
    private const REMOTE = '/api/v1/admin/remote';

    /** The base path every services endpoint hangs off. */
    private const SERVICES = '/api/v1/admin/services';

    public function __construct(
        private readonly ApiClient $api,
    ) {
    }

    // ---- parental controls (schedules) ---------------------------------
    //
    // These routes, and the tags/stream-limits siblings below, are the
    // user-scoped '/api/v1/profiles/...' twins — NOT the profile-by-id admin
    // rails ({@see AdminUserProfilesClient}) — by least privilege: the server
    // accepts the admin's member token on them and enforces owner-or-admin
    // per profile (ProfileAccessPolicy). Every $profileId path segment here is
    // rawurlencoded ([phlix-console-admin-040]) — ids are opaque strings and a
    // byte like '/' or ' ' must not splice or split the route.

    /**
     * List a profile's access schedules. UNLIKE the user/plugins endpoints (and
     * LIKE the dashboard / backup), the access-schedule controller returns data
     * at the TOP LEVEL with NO `{success, data}` envelope, so the list is read
     * straight from `$body['schedules']`. A non-list payload yields an empty list.
     *
     * @return PromiseInterface<list<AccessSchedule>>
     */
    public function profileSchedules(string $profileId): PromiseInterface
    {
        return $this->api->send('GET', '/api/v1/profiles/' . rawurlencode($profileId) . '/schedules')
            ->then(static function (array $body): array {
                return self::mapList(
                    $body['schedules'] ?? null,
                    static fn (array $row): AccessSchedule => AccessSchedule::fromArray($row),
                );
            });
    }

    /**
     * Create an access schedule for a profile. The body is `{name, start_time,
     * end_time, days_of_week, is_active?}`; on 201 the server returns
     * `{schedule_id, message}` and this resolves the `message`. Rejects with the
     * server `error` on a 400 (validation) — the {@see \Phlix\Console\Api\ApiError}
     * carries it as the exception message.
     *
     * @param list<string> $daysOfWeek
     * @return PromiseInterface<string>
     */
    public function createProfileSchedule(string $profileId, string $name, string $startTime, string $endTime, array $daysOfWeek, bool $isActive = true): PromiseInterface
    {
        return $this->api->send('POST', '/api/v1/profiles/' . rawurlencode($profileId) . '/schedules', [], [
            'name' => $name,
            'start_time' => $startTime,
            'end_time' => $endTime,
            'days_of_week' => $daysOfWeek,
            'is_active' => $isActive,
        ])->then(static fn (array $resp): string => Coerce::str($resp['message'] ?? ''));
    }

    /**
     * Delete a profile's access schedule. Resolves the server `message`; rejects
     * with the server `error` on a 404.
     *
     * @return PromiseInterface<string>
     */
    public function deleteProfileSchedule(string $profileId, int $scheduleId): PromiseInterface
    {
        return $this->api->send('DELETE', '/api/v1/profiles/' . rawurlencode($profileId) . '/schedules/' . $scheduleId)
            ->then(static fn (array $resp): string => Coerce::str($resp['message'] ?? ''));
    }

    // ---- parental controls (tags) ---------------------------------------

    /**
     * List a profile's tags. Like the schedules endpoint, the tag controller
     * returns data at the TOP LEVEL with NO envelope, so the list is read straight
     * from `$body['tags']`. A non-list payload yields an empty list.
     *
     * @return PromiseInterface<list<ProfileTag>>
     */
    public function profileTags(string $profileId): PromiseInterface
    {
        return $this->api->send('GET', '/api/v1/profiles/' . rawurlencode($profileId) . '/tags')
            ->then(static function (array $body): array {
                return self::mapList(
                    $body['tags'] ?? null,
                    static fn (array $row): ProfileTag => ProfileTag::fromArray($row),
                );
            });
    }

    /**
     * Add a tag to a profile. The body is `{tag, type}` (`type` is `blocked` or
     * `allowed`); on 201 the server returns `{tag_id, message}` and this resolves
     * the `message`. Rejects with the server `error` on a 400 (validation) —
     * the {@see \Phlix\Console\Api\ApiError} carries it as the exception message.
     *
     * @return PromiseInterface<string>
     */
    public function addProfileTag(string $profileId, string $tag, string $tagType): PromiseInterface
    {
        return $this->api->send('POST', '/api/v1/profiles/' . rawurlencode($profileId) . '/tags', [], [
            'tag' => $tag,
            // S325b: canonical wire key (@phlix/contracts v0.4.4 / server
            // emission). `type` remained accepted additively since S233, but
            // `tag_type` is the declared spelling every consumer converges on.
            'tag_type' => $tagType,
        ])->then(static fn (array $resp): string => Coerce::str($resp['message'] ?? ''));
    }

    /**
     * Remove a tag from a profile. Resolves the server `message`; rejects with
     * the server `error` on a 404.
     *
     * @return PromiseInterface<string>
     */
    public function deleteProfileTag(string $profileId, int $tagId): PromiseInterface
    {
        return $this->api->send('DELETE', '/api/v1/profiles/' . rawurlencode($profileId) . '/tags/' . $tagId)
            ->then(static fn (array $resp): string => Coerce::str($resp['message'] ?? ''));
    }

    // ---- parental controls (stream limits) ------------------------------

    /**
     * Get a profile's stream limits. The response shape is
     * `{stream_limits: {max_concurrent_streams, max_total_bandwidth_kbps}}`.
     *
     * @return PromiseInterface<ProfileStreamLimit>
     */
    public function profileStreamLimits(string $profileId): PromiseInterface
    {
        return $this->api->send('GET', '/api/v1/profiles/' . rawurlencode($profileId) . '/stream-limits')
            ->then(static fn (array $body): ProfileStreamLimit => ProfileStreamLimit::fromArray(
                Coerce::map($body['stream_limits'] ?? null),
            ));
    }

    /**
     * Update a profile's stream limits. The body is `{max_concurrent_streams}` and
     * optionally `{max_total_bandwidth_kbps}`; on 200 the server returns
     * `{stream_limits, message}` and this resolves the `message`. Rejects with the
     * server `error` on a 400 (validation) — the {@see \Phlix\Console\Api\ApiError}
     * carries it as the exception message.
     *
     * @return PromiseInterface<string>
     */
    public function updateProfileStreamLimits(string $profileId, int $maxConcurrentStreams, ?int $maxTotalBandwidthKbps = null): PromiseInterface
    {
        $body = ['max_concurrent_streams' => $maxConcurrentStreams];
        if ($maxTotalBandwidthKbps !== null) {
            $body['max_total_bandwidth_kbps'] = $maxTotalBandwidthKbps;
        }

        return $this->api->send('PUT', '/api/v1/profiles/' . rawurlencode($profileId) . '/stream-limits', [], $body)
            ->then(static fn (array $resp): string => Coerce::str($resp['message'] ?? ''));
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
     * Unenroll from the hub (remove the pairing). Resolves a confirmation string;
     * a 500 surfaces the friendly `message`.
     *
     * @return PromiseInterface<string>
     */
    public function hubUnenroll(): PromiseInterface
    {
        return $this->remoteAction('/hub/unenroll', static fn (array $resp): string => 'Unenrolled from the hub');
    }

    /**
     * Request a new hub pairing claim code. The server initiates contact with the
     * hub and returns a short-lived claim code the operator enters on the hub
     * website to complete pairing.
     *
     * POST /api/v1/admin/remote/hub/pair → {success:true, claimCode, claimId, expiresIn}
     * or {success:false, message:'...'}
     *
     * @param string $hubUrl     The hub base URL (e.g. https://hub.example.com)
     * @param string $serverName The friendly server name shown on the hub dashboard
     * @return PromiseInterface<array{claimCode:string,claimId:string,expiresIn:int}>
     */
    public function hubPair(string $hubUrl, string $serverName = 'Phlix Server'): PromiseInterface
    {
        return $this->api->send('POST', self::REMOTE . '/hub/pair', [], [
            'hubUrl' => $hubUrl,
            'serverName' => $serverName,
        ])->then(static function (array $body): array {
            // The {success:false} case is now handled centrally in ApiClient::decode(),
            // so any 200 response reaching here is guaranteed to be successful.
            return [
                'claimCode' => Coerce::str($body['claimCode'] ?? ''),
                'claimId' => Coerce::str($body['claimId'] ?? ''),
                'expiresIn' => Coerce::int($body['expiresIn'] ?? 600),
            ];
        }, self::reThrowFriendly(...));
    }

    /**
     * Poll the server for hub pairing completion. The server stores enrollment
     * atomically the moment the hub consumes the claim, so a `paired:true` response
     * means the pairing is complete — the operator has finished the hub web flow.
     *
     * POST /api/v1/admin/remote/hub/poll → {success:true, paired:true, token, hubJwksUrl, serverId}
     *                                   or {success:false, message:'Claim is still pending.'}
     *                                   or {success:false, message:'Claim has expired.'}
     *
     * @param string $claimId The claim ID returned by hubPair()
     * @param string $hubUrl  The hub base URL (used as a fallback when not stored yet)
     * @return PromiseInterface<array{paired:bool, serverId?:string}>
     */
    public function hubPoll(string $claimId, string $hubUrl): PromiseInterface
    {
        return $this->api->send('POST', self::REMOTE . '/hub/poll', [], [
            'claimId' => $claimId,
            'hubUrl' => $hubUrl,
        ])->then(static function (array $body): array {
            // The {success:false} case is now handled centrally in ApiClient::decode(),
            // so any 200 response reaching here is guaranteed to be successful.
            // [phlix-console-admin-039] the hub answers `paired` as a JSON boolean OR a
            // legacy 'true'/'false' string — (bool)'false' is TRUE, so the flag goes
            // through Coerce::bool. `serverId` is present only when the server sends a
            // non-empty one, matching the advertised optional shape.
            $result = ['paired' => Coerce::bool($body['paired'] ?? false)];
            $serverId = Coerce::nstr($body['serverId'] ?? null);
            if ($serverId !== null) {
                $result['serverId'] = $serverId;
            }

            return $result;
        }, self::reThrowFriendly(...));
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

    // ---- transcoding ----------------------------------------------------

    /** The base path every transcoding endpoint hangs off. */
    private const TRANSCODING = '/api/v1/admin/transcoding';

    /**
     * Fetch hardware-accelerator introspection data. UNLIKE the server-settings
     * endpoints (and LIKE the other unenveloped admin controllers), the
     * {@see \Phlix\Server\Http\Controllers\Admin\AdminTranscodingController}
     * returns its payload at the TOP LEVEL with NO `{success, data}` envelope,
     * so the fields are read straight from `$body`. Rejects with the server
     * `error` on a 500 (detection failure).
     *
     * @return PromiseInterface<TranscodingAccelerators>
     */
    public function transcodingAccelerators(): PromiseInterface
    {
        return $this->api->send('GET', self::TRANSCODING . '/accelerators')
            ->then(static fn (array $body): TranscodingAccelerators => TranscodingAccelerators::fromArray($body));
    }

    /**
     * Fetch the HDR tone-mapping settings. UNLIKE the server-settings endpoints
     * (and LIKE the transcoding accelerators), the controller returns its payload
     * at the TOP LEVEL with NO `{success, data}` envelope, so the fields are
     * read straight from `$body`.
     *
     * @return PromiseInterface<ToneMappingSettings>
     */
    public function transcodingToneMapping(): PromiseInterface
    {
        return $this->api->send('GET', self::TRANSCODING . '/tone-mapping')
            ->then(static fn (array $body): ToneMappingSettings => ToneMappingSettings::fromArray($body));
    }

    /**
     * Update the HDR tone-mapping settings. The PUT body is
     * `{tone_mapping_mode, prefer_hdr_output}`; the resolved {@see ToneMappingSettings}
     * reflects the new state (the PUT response carries the full shape). Rejects
     * with the server `error` on a 400 (invalid mode).
     *
     * @return PromiseInterface<ToneMappingSettings>
     */
    public function updateToneMapping(string $toneMappingMode, bool $preferHdrOutput): PromiseInterface
    {
        return $this->api->send('PUT', self::TRANSCODING . '/tone-mapping', [], [
            'tone_mapping_mode' => $toneMappingMode,
            'prefer_hdr_output' => $preferHdrOutput,
        ])->then(static fn (array $body): ToneMappingSettings => ToneMappingSettings::fromArray($body));
    }

    // ---- server control --------------------------------------------------

    /** The base path the restart + filesystem-browse rails hang off. */
    private const ADMIN = '/api/v1/admin';

    /**
     * Trigger a graceful worker reload — `POST /api/v1/admin/restart`.
     *
     * Wire truth ({@see \Phlix\Server\Http\Controllers\Admin\AdminRestartController},
     * routed at `AdminRoutes.php:238`): the endpoint takes NO params; success is
     * HTTP 200 `{success:true, message:"Restart signal sent"}` with NO `data` key,
     * so {@see ApiClient::decode()} passes the body through and the ack `message`
     * becomes the promise value. Failures are 500 `{success:false, error,
     * message}` — decode() centralises them into an ApiError rejection.
     *
     * ACK-BEFORE-SIGNAL (`AdminRestartController.php:38-41`): the JSON ack
     * flushes to the socket BEFORE the deferred SIGUSR2 cycles the worker
     * serving this request; the master never dies. A 200 therefore means
     * "reload scheduled", not "reload finished" — and there is deliberately NO
     * completion poll: the old trio's `/admin/server/status` rail never existed
     * server-side, so nothing could ever answer one.
     *
     * @return PromiseInterface<string> the server's ack message
     */
    public function restartServer(): PromiseInterface
    {
        return $this->api->send('POST', self::ADMIN . '/restart')
            ->then(static fn (array $resp): string => Coerce::str($resp['message'] ?? ''));
    }

    /**
     * Browse the server filesystem — `GET /api/v1/admin/fs/browse?path=…`.
     *
     * Wire truth ({@see \Phlix\Server\Http\Controllers\Admin\FsBrowseController},
     * routed at `AdminRoutes.php:253`): the response IS enveloped
     * `{success:true, data:{path, parent, entries}}` and {@see ApiClient::decode()}
     * unwraps it, so the callback below receives `{path, parent, entries}`
     * directly. `entries` are DIRECTORIES ONLY with `name`+`path` keys only,
     * sorted and jailed to the configured browse roots. An empty/absent `path`
     * returns the roots list with `data.path: null`; outside-jail paths 403,
     * unknown paths 404, non-directories 400 — all centralised into ApiError
     * rejections by decode().
     *
     * The pre-S405 client parse (top-level `entries[]` rows carrying
     * `type`/`size`/`modified`) described a response this server NEVER SENT —
     * it is gone. Rows map to the screen's row shape with directory-only
     * constants (`'dir'` / 0 / `''`). The wire's `parent` (null when the
     * directory IS an allowed root) is NOT plumbed through: the resurrected
     * screen keeps its local pathHistory for up-navigation.
     *
     * @param string|null $path The absolute filesystem path to browse, or null for the roots view
     * @return PromiseInterface<list<array{name:string,path:string,type:string,size:int,modified:string}>>
     */
    public function browseFilesystem(?string $path = null): PromiseInterface
    {
        $query = $path !== null ? ['path' => $path] : [];

        return $this->api->send('GET', self::ADMIN . '/fs/browse', $query)->then(/**
         * @param array{path?: ?string, parent?: ?string, entries?: list<array{name?:string, path?:string}>} $body
         * @return list<array{name:string,path:string,type:string,size:int,modified:string}>
         */
            static function (array $body): array {
                $entries = $body['entries'] ?? null;
                if (!is_array($entries)) {
                    return [];
                }

                return self::mapList(
                    $entries,
                    static fn (array $row): array => [
                    'name' => Coerce::str($row['name'] ?? ''),
                    'path' => Coerce::str($row['path'] ?? ''),
                    'type' => 'dir',
                    'size' => 0,
                    'modified' => '',
                    ],
                );
            }
        );
    }

    // ---- services (Trakt / Last.fm) -------------------------------------

    /**
     * Read the Trakt link state. [S-admin-21 part 2 disposition: the one-way
     * disconnect rail this read used to preface was deleted as an unwired
     * survivor (zero callers estate-wide); the render-before-mutate read
     * surface survives, and the link-cutting mutation remains web-portal
     * only.] The server route `GET /api/v1/admin/services/trakt/status`
     * (wired at phlix-server/src/Server/Core/Application.php:1137 to
     * TraktOAuthController::status) replies with a FLAT
     * `{connected: bool, username: string|null}` payload — no `{success,data}`
     * envelope. Finding phlix-console-once-064: the console only ever POSTed
     * the irreversible disconnects, leaving admins cutting links sight-unseen;
     * this rail is the render-before-mutate read surface. Rejects with the
     * server `error` on non-2xx (AuthError on an expired session).
     *
     * @return PromiseInterface<array{connected: bool, username: ?string}>
     */
    public function traktStatus(): PromiseInterface
    {
        return $this->api->send('GET', self::SERVICES . '/trakt/status')
            ->then(static fn (array $body): array => self::serviceStatus($body));
    }

    /**
     * Read the Last.fm link state (server route
     * phlix-server/src/Server/Core/Application.php:1142 ->
     * LastfmController::status). Same flat `{connected, username}` shape as
     * traktStatus(); render it first — the one-way disconnect rail this read
     * used to preface was deleted as an unwired survivor in the S-admin-21
     * part-2 disposition, so the read surface stands on its own
     * (S-console-once-51).
     *
     * @return PromiseInterface<array{connected: bool, username: ?string}>
     */
    public function lastfmStatus(): PromiseInterface
    {
        return $this->api->send('GET', self::SERVICES . '/lastfm/status')
            ->then(static fn (array $body): array => self::serviceStatus($body));
    }

    /**
     * Fold a service-status body into `{connected, username}`. Only the flat
     * top-level payload is a status: a missing `connected` reads as
     * not-connected, and a stray `{data}` wrapper (never sent by these
     * routes) folds to not-connected rather than trusting envelope bytes.
     *
     * @param array<string,mixed> $body
     * @return array{connected: bool, username: ?string}
     */
    private static function serviceStatus(array $body): array
    {
        return [
            'connected' => isset($body['connected']) ? Coerce::bool($body['connected']) : false,
            'username' => Coerce::nstr($body['username'] ?? null),
        ];
    }
}
