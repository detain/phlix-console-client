<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Api\Admin;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\Dto\Coerce;
use React\Promise\PromiseInterface;

/**
 * The root typed client for the server's admin surfaces, layered over
 * {@see ApiClient::send()} (the public authed-JSON seam). After the
 * S-admin-21 split it carries the server-control rails (restart, filesystem
 * browse) and the services read surface (Trakt / Last.fm status); every
 * other admin rail family lives in its own per-domain sub-client below.
 *
 * DUAL AUTHORITY. The routes here hang off the `/api/v1/admin/...` group,
 * which the server guards with AdminMiddleware. The profile parental
 * screens (schedules / tags / stream limits) deliberately call the
 * user-scoped `/api/v1/profiles/...` twins instead — plain-auth routes that
 * enforce owner-or-admin per-profile in the handler (server
 * `ProfileAccessPolicy`) — and live on in {@see AdminParentalClient}; an
 * admin's token is also a member token, so the narrower route is exactly as
 * authorised for those edits while keeping each request to the principle of
 * least privilege. Only the profile-by-id endpoints that truly require
 * admin scope (update/delete/PIN — split out in S-admin-21 part 3 to
 * {@see AdminUserProfilesClient}) use the admin group.
 *
 * The App holds NO AdminClient field — it is built locally in the App's
 * admin-section handler through {@see AdminClientFactory} (the one seam that
 * configures the per-request deadline default [finding console-admin-042])
 * from the shared {@see ApiClient} (mirroring the BooksStore-built-locally
 * pattern), so admin code needs no constructor wiring.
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
 * the two clients whose rails hang off it). Manifest pins re-derived from
 * the measured red.
 *
 * S-admin-21 PART 4 (split, completed): the remote-access rails moved to
 * {@see AdminRemoteAccessClient}, its hub-pairing siblings to
 * {@see AdminHubClient} (the remote base-path const and the private
 * remote-action glue travel byte-ident into BOTH clients — same deliberate
 * const-duplication precedent as part 3), the transcoding rails to
 * {@see AdminTranscodingClient} and the user-scoped parental schedules/
 * tags/stream-limits twins to {@see AdminParentalClient}. The root client
 * is now the server-control rails plus the services read surface. Manifest
 * pins re-derived from the measured red.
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

    /** The base path the restart + filesystem-browse rails hang off. */
    private const ADMIN = '/api/v1/admin';

    /** The base path every services endpoint hangs off. */
    private const SERVICES = '/api/v1/admin/services';

    public function __construct(
        private readonly ApiClient $api,
    ) {
    }

    // ---- server control --------------------------------------------------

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
     * `type`/`size`/`modified`) described a response this server NEVER SENT.
     * console-admin-053 (S-cadmin-038) un-hardcodes the remap: rows pass the
     * server's `type`/`size`/`modified` through when a row carries them and
     * default to the dir posture (`'dir'` / 0 / `''`) when absent — which is
     * what the current dir-only wire sends, so today's listings are
     * byte-identical. A row that ever does carry `type: 'file'` now reaches
     * the screen's file branch instead of being force-typed a directory.
     * The wire's `parent` (null when the directory IS an allowed root) is
     * NOT plumbed through: the resurrected screen keeps its local
     * pathHistory for up-navigation.
     *
     * @param string|null $path The absolute filesystem path to browse, or null for the roots view
     * @return PromiseInterface<list<array{name:string,path:string,type:string,size:int,modified:string}>>
     */
    public function browseFilesystem(?string $path = null): PromiseInterface
    {
        $query = $path !== null ? ['path' => $path] : [];

        return $this->api->send('GET', self::ADMIN . '/fs/browse', $query)->then(/**
         * @param array{path?: ?string, parent?: ?string, entries?: list<array{name?:string, path?:string, type?:string, size?:int|string, modified?:string}>} $body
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
                    'type' => Coerce::str($row['type'] ?? 'dir', 'dir'),
                    'size' => Coerce::int($row['size'] ?? 0),
                    'modified' => Coerce::str($row['modified'] ?? ''),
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
