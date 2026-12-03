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
use Phlix\Console\Api\Dto\Admin\AdminDashboard;
use Phlix\Console\Api\Dto\Admin\AdminUser;
use Phlix\Console\Api\Dto\Admin\AuthProviderState;
use Phlix\Console\Api\Dto\Admin\Backup;
use Phlix\Console\Api\Dto\Admin\BackupSchedule;
use Phlix\Console\Api\Dto\Admin\Channel;
use Phlix\Console\Api\Dto\Admin\ConnectionStat;
use Phlix\Console\Api\Dto\Admin\DlnaServerStatus;
use Phlix\Console\Api\Dto\Admin\DuplicateGroup;
use Phlix\Console\Api\Dto\Admin\GuideProgram;
use Phlix\Console\Api\Dto\Admin\LogFile;
use Phlix\Console\Api\Dto\Admin\LogTail;
use Phlix\Console\Api\Dto\Admin\MetricBucket;
use Phlix\Console\Api\Dto\Admin\MetricsSnapshot;
use Phlix\Console\Api\Dto\Admin\HubStatus;
use Phlix\Console\Api\Dto\Admin\Plugin;
use Phlix\Console\Api\Dto\Admin\PluginCatalogResult;
use Phlix\Console\Api\Dto\Admin\PluginDetail;
use Phlix\Console\Api\Dto\Admin\Parental\AccessSchedule;
use Phlix\Console\Api\Dto\Admin\Parental\ProfileStreamLimit;
use Phlix\Console\Api\Dto\Admin\Parental\ProfileTag;
use Phlix\Console\Api\Dto\Admin\PortForwardCandidate;
use Phlix\Console\Api\Dto\Admin\Profile;
use Phlix\Console\Api\Dto\Admin\PortForwardStatus;
use Phlix\Console\Api\Dto\Admin\Recording;
use Phlix\Console\Api\Dto\Admin\RelayStatus;
use Phlix\Console\Api\Dto\Admin\RemoteAccessStatus;
use Phlix\Console\Api\Dto\Admin\RouteStat;
use Phlix\Console\Api\Dto\Admin\ScanJob;
use Phlix\Console\Api\Dto\Admin\SubdomainStatus;
use Phlix\Console\Api\Dto\Admin\SeriesRule;
use Phlix\Console\Api\Dto\Admin\ServerSettings;
use Phlix\Console\Api\Dto\Admin\ToneMappingSettings;
use Phlix\Console\Api\Dto\Admin\TranscodingAccelerators;
use Phlix\Console\Api\Dto\Admin\Tuner;
use Phlix\Console\Api\Dto\Admin\WatchHistoryEntry;
use Phlix\Console\Api\Dto\Admin\WebhookSubscription;
use Phlix\Console\Api\Dto\Coerce;
use Phlix\Console\Api\Dto\Library;
use React\Promise\PromiseInterface;
use SugarCraft\Core\Util\Sanitize;

use function React\Promise\all;
use function React\Promise\reject;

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
 * require admin scope (update/delete/PIN via {@see self::PROFILES}) use the
 * admin group. See the route comments at {@see self::profileSchedules()} et al.
 *
 * The App holds NO AdminClient field — it is built locally in the App's
 * admin-section handler from the shared {@see ApiClient} (mirroring the
 * BooksStore-built-locally pattern), so admin code needs no constructor wiring.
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
    /** The base path every dashboard endpoint hangs off. */
    private const DASHBOARD = '/api/v1/admin/dashboard';

    /** The base path every log endpoint hangs off. */
    private const LOGS = '/api/v1/admin/logs';

    /** The base path every user-management endpoint hangs off. */
    private const USERS = '/api/v1/admin/users';

    /**
     * The base path the profile-by-id endpoints (update/delete/PIN) hang off —
     * ADMIN scope (AdminMiddleware). The parental schedules/tags/stream-limits
     * methods below intentionally do NOT use it: they call the user-scoped
     * `/api/v1/profiles/...` twins by least privilege (see the class docblock).
     */
    private const PROFILES = '/api/v1/admin/profiles';

    /** The base path every plugin-management endpoint hangs off. */
    private const PLUGINS = '/api/v1/admin/plugins';

    /** The base path every backup-management endpoint hangs off. */
    private const BACKUP = '/api/v1/admin/backup';

    /** The base path the server-settings endpoints hang off. */
    private const SETTINGS = '/api/v1/admin/settings';

    /** The base path every DLNA-server endpoint hangs off. */
    private const DLNA = '/api/v1/admin/dlna';

    /** The base path every remote-access endpoint hangs off. */
    private const REMOTE = '/api/v1/admin/remote';

    /** The base path every library endpoint hangs off. */
    private const LIBRARIES = '/api/v1/libraries';

    /**
     * The base path for the ADMIN-prefixed library rails (S405). Distinct from
     * {@see self::LIBRARIES}: the duplicate-detection rail is registered under
     * `/api/v1/admin/libraries`, while the other library rails this client
     * calls genuinely live under `/api/v1/libraries` — the two bases must not
     * be collapsed into one const.
     */
    private const ADMIN_LIBRARIES = '/api/v1/admin/libraries';

    /** The base path every Live-TV endpoint hangs off. */
    private const LIVETV = '/api/v1/admin/livetv';

    /** The base path every metrics endpoint hangs off. */
    private const METRICS = '/api/v1/admin/metrics';

    /** The base path every stats endpoint hangs off. */
    private const STATS = '/api/v1/admin/stats';

    /** The base path every services endpoint hangs off. */
    private const SERVICES = '/api/v1/admin/services';

    /** The base path every media item endpoint hangs off. */
    private const MEDIA = '/api/v1/media';

    /**
     * Explicit warning carried by the local refusal of a plugin-install or
     * catalog-source URL that is not https://. The server accepts https://
     * sources only, so a foreign scheme is refused HERE — before any request
     * leaves the client — while the server stays the authority for everything
     * that is actually sent.
     */
    public const INSECURE_URL_WARNING = 'This URL must be an https:// address; refused locally, no request was sent.';

    public function __construct(
        private readonly ApiClient $api,
    ) {
    }

    /**
     * Is this plugin / catalog URL sendable? The server takes https:// sources
     * only, so the scheme is parsed at this boundary; anything else can never
     * succeed and is refused without a round-trip.
     */
    public static function isSecureSourceUrl(string $url): bool
    {
        return preg_match('#^https://#i', trim($url)) === 1;
    }

    /**
     * Fetch all five dashboard panels concurrently and assemble the aggregate.
     * Each endpoint returns the `{success, data, count}` envelope; the `data`
     * payload (a list, or the storage map) is extracted and mapped into the
     * {@see AdminDashboard} DTO. A rejection of any leg rejects the whole call —
     * the screen surfaces it as a single failure with a retry.
     *
     * @return PromiseInterface<AdminDashboard>
     */
    public function dashboard(): PromiseInterface
    {
        /** @var array<string, PromiseInterface<array<string,mixed>>> $legs */
        $legs = [
            'nowPlaying' => $this->api->send('GET', self::DASHBOARD . '/now-playing'),
            'topUsers' => $this->api->send('GET', self::DASHBOARD . '/top-users', ['limit' => 10, 'days' => 30]),
            'topMedia' => $this->api->send('GET', self::DASHBOARD . '/top-media', ['limit' => 10, 'days' => 30]),
            'storage' => $this->api->send('GET', self::DASHBOARD . '/storage'),
            'activity' => $this->api->send('GET', self::DASHBOARD . '/activity', ['limit' => 20]),
        ];

        return all($legs)->then(static function (array $results): AdminDashboard {
            return AdminDashboard::fromParts(
                // C1.4: decode() returns unwrapped data directly
                Coerce::map($results['nowPlaying'] ?? null),
                Coerce::map($results['topUsers'] ?? null),
                Coerce::map($results['topMedia'] ?? null),
                Coerce::map($results['storage'] ?? null),
                Coerce::map($results['activity'] ?? null),
            );
        });
    }

    /**
     * List the available server log files (most-recently-modified first, per the
     * server). LogController returns a TOP-LEVEL `{files: [...]}` (no
     * `{success, data}` envelope — admin envelopes are per-controller); a
     * non-list payload yields an empty list.
     *
     * @return PromiseInterface<list<LogFile>>
     */
    public function logFiles(): PromiseInterface
    {
        return $this->api->send('GET', self::LOGS)->then(static fn (array $body): array => self::mapList(
            $body['files'] ?? null,
            static fn (array $row): LogFile => LogFile::fromArray($row),
        ));
    }

    /**
     * Tail the last $lines lines of a single log file. The returned
     * {@see LogTail} carries the `file`, its `lines`, and a `truncated` flag.
     *
     * @return PromiseInterface<LogTail>
     */
    public function tailLog(string $file, int $lines): PromiseInterface
    {
        return $this->api->send('GET', self::LOGS . '/tail', ['file' => $file, 'lines' => $lines])
            ->then(static fn (array $body): LogTail => LogTail::fromArray($body));
    }

    /**
     * Tail the last $lines lines across *every* log file, pre-merged
     * chronologically by the server. The returned {@see LogTail} carries the
     * merged source `files`, the prefixed `lines`, and a `truncated` flag.
     *
     * @return PromiseInterface<LogTail>
     */
    public function tailAllLogs(int $lines): PromiseInterface
    {
        return $this->api->send('GET', self::LOGS . '/tail-all', ['lines' => $lines])
            ->then(static fn (array $body): LogTail => LogTail::fromArray($body));
    }

    // ---- users ---------------------------------------------------------

    /**
     * List the server's users, optionally filtered by account status
     * (`pending|active|disabled`; null = all). UNLIKE the dashboard endpoints, the
     * admin `AdminUserController` returns its payload at the TOP LEVEL with NO
     * `{success, data}` envelope (envelopes are per-controller, and the admin route
     * group has no response-wrapping middleware), so the list is read straight from
     * `$body['users']`. A non-list payload yields an empty list.
     *
     * @return PromiseInterface<list<AdminUser>>
     */
    public function users(?string $status = null): PromiseInterface
    {
        $query = $status === null ? [] : ['status' => $status];

        return $this->api->send('GET', self::USERS, $query)->then(static function (array $body): array {
            return self::mapList(
                $body['users'] ?? null,
                static fn (array $row): AdminUser => AdminUser::fromArray($row),
            );
        });
    }

    /**
     * Approve a pending signup (status → active). Resolves the server `message`;
     * rejects with the server `error` on 400/404 (the {@see \Phlix\Console\Api\ApiError}
     * carries it as the exception message).
     *
     * @return PromiseInterface<string>
     */
    public function approveUser(string $id): PromiseInterface
    {
        return $this->userAction('POST', '/' . rawurlencode($id) . '/approve');
    }

    /**
     * Disable a user (status → disabled). Resolves the server `message`; rejects
     * with the server `error` on 400 (self / last admin) or 404.
     *
     * @return PromiseInterface<string>
     */
    public function disableUser(string $id): PromiseInterface
    {
        return $this->userAction('POST', '/' . rawurlencode($id) . '/disable');
    }

    /**
     * Reject (delete) a still-pending signup. Resolves the server `message`;
     * rejects with the server `error` on 400 (already active) or 404.
     *
     * @return PromiseInterface<string>
     */
    public function rejectUser(string $id): PromiseInterface
    {
        return $this->userAction('POST', '/' . rawurlencode($id) . '/reject');
    }

    /**
     * Delete a user outright. Resolves the server `message`; rejects with the
     * server `error` on 400 (last admin) or 404.
     *
     * @return PromiseInterface<string>
     */
    public function deleteUser(string $id): PromiseInterface
    {
        return $this->userAction('DELETE', '/' . rawurlencode($id));
    }

    /**
     * Promote/demote a user's admin flag. Resolves the server `message`; rejects
     * with the server `error` on 400 (self / last admin) or 404.
     *
     * @return PromiseInterface<string>
     */
    public function setUserAdmin(string $id, bool $isAdmin): PromiseInterface
    {
        return $this->userAction('POST', '/' . rawurlencode($id) . '/set-admin', ['is_admin' => $isAdmin]);
    }

    /**
     * Reset a user's password to a server-generated value, shown ONCE. Resolves
     * the `new_password` string (NOT the message — the caller reveals it); rejects
     * with the server `error` on 404.
     *
     * The "ONCE" contract is ENFORCED by the caller-side reveal
     * ({@see \Phlix\Console\Screen\AdminUsersScreen}): the new password is
     * painted on the status line with a copy-it-now instruction and the next
     * keypress retires it, never duplicated into the toast channel
     * [review phlix-console-admin-035]. A resolve that carries no password (an
     * empty string) is surfaced as a distinct failure, never a dangling reveal.
     *
     * @return PromiseInterface<string>
     */
    public function resetUserPassword(string $id): PromiseInterface
    {
        return $this->api->send('POST', self::USERS . '/' . rawurlencode($id) . '/reset-password')
            ->then(static fn (array $body): string => Coerce::str($body['new_password'] ?? ''));
    }

    /**
     * Create a new user. The body is `{username, email, password, is_admin}`; on
     * 201 the server returns `{user_id, message}` and this resolves the `message`.
     * Rejects with the server `error` on a 400 (validation / duplicate email) —
     * the {@see \Phlix\Console\Api\ApiError} carries it as the exception message.
     * (A `field_errors` map also rides the 400 body but only `error` is surfaced.)
     *
     * @return PromiseInterface<string>
     */
    public function createUser(string $username, string $email, string $password, bool $isAdmin): PromiseInterface
    {
        return $this->api->send('POST', self::USERS, [], [
            'username' => $username,
            'email' => $email,
            'password' => $password,
            'is_admin' => $isAdmin,
        ])->then(static fn (array $resp): string => Coerce::str($resp['message'] ?? ''));
    }

    /**
     * Update a user. Every field is optional: the PUT body carries ONLY the
     * non-null fields (a blank/unchanged field is passed as null and omitted), so
     * an unchanged value is left as-is server-side. On 200 the server returns
     * `{message}` and this resolves it. Rejects with the server `error` on a 400
     * (per-field validation) or 404 (unknown user).
     *
     * @return PromiseInterface<string>
     */
    public function updateUser(string $id, ?string $username, ?string $email, ?string $password): PromiseInterface
    {
        $body = [];
        if ($username !== null) {
            $body['username'] = $username;
        }
        if ($email !== null) {
            $body['email'] = $email;
        }
        if ($password !== null) {
            $body['password'] = $password;
        }

        return $this->api->send('PUT', self::USERS . '/' . rawurlencode($id), [], $body === [] ? null : $body)
            ->then(static fn (array $resp): string => Coerce::str($resp['message'] ?? ''));
    }

    /**
     * Fire one mutating user action and resolve the server `message`. The shared
     * {@see ApiClient::send()} rejects non-2xx with the server `error` carried on
     * the {@see \Phlix\Console\Api\ApiError}, so this never has to inspect status.
     *
     * @param array<string,mixed>|null $body
     * @return PromiseInterface<string>
     */
    private function userAction(string $method, string $suffix, ?array $body = null): PromiseInterface
    {
        return $this->api->send($method, self::USERS . $suffix, [], $body)
            ->then(static fn (array $resp): string => Coerce::str($resp['message'] ?? ''));
    }

    // ---- user profiles -------------------------------------------------

    /**
     * List a user's viewer profiles. Like the user endpoints (and UNLIKE the
     * dashboard), {@see \Phlix\Server\Http\Controllers\Admin\AdminProfileController}
     * returns its payload at the TOP LEVEL with NO `{success, data}` envelope
     * (admin envelopes are per-controller), so the list is read straight from
     * `$body['profiles']` — a `{data:{profiles}}` wrapper therefore yields the
     * tolerant empty list. Rejects with the server `error` on a 404 (unknown user).
     *
     * @return PromiseInterface<list<Profile>>
     */
    public function userProfiles(string $userId): PromiseInterface
    {
        return $this->api->send('GET', self::USERS . '/' . rawurlencode($userId) . '/profiles')
            ->then(static function (array $body): array {
                return self::mapList(
                    $body['profiles'] ?? null,
                    static fn (array $row): Profile => Profile::fromArray($row),
                );
            });
    }

    /**
     * Create a profile under a user. The body is `{name}` plus an optional
     * `{rating}` (the 0-6 content-rating index, omitted when null so the server
     * applies its default). On 201 the server returns `{profile_id, message}` and
     * this resolves the `message`. Rejects with the server `error` on a 400
     * (name length / rating range / max-profiles reached) — the
     * {@see \Phlix\Console\Api\ApiError} carries it as the exception message.
     *
     * @return PromiseInterface<string>
     */
    public function createProfile(string $userId, string $name, ?int $rating): PromiseInterface
    {
        $body = ['name' => $name];
        if ($rating !== null) {
            $body['rating'] = $rating;
        }

        return $this->api->send('POST', self::USERS . '/' . rawurlencode($userId) . '/profiles', [], $body)
            ->then(static fn (array $resp): string => Coerce::str($resp['message'] ?? ''));
    }

    /**
     * Update a profile. Both fields are optional: the PUT body carries ONLY the
     * provided (non-null) fields — `{name}` and/or `{rating}` (the 0-6 index) — so an
     * unchanged value is left as-is server-side. On 200 the server returns
     * `{message}` and this resolves it. Rejects with the server `error` on a 400 or
     * 404 (unknown profile).
     *
     * @return PromiseInterface<string>
     */
    public function updateProfile(string $profileId, ?string $name, ?int $rating): PromiseInterface
    {
        $body = [];
        if ($name !== null) {
            $body['name'] = $name;
        }
        if ($rating !== null) {
            $body['rating'] = $rating;
        }

        return $this->api->send('PUT', self::PROFILES . '/' . rawurlencode($profileId), [], $body === [] ? null : $body)
            ->then(static fn (array $resp): string => Coerce::str($resp['message'] ?? ''));
    }

    /**
     * Delete a profile. Resolves the server `message`; rejects with the server
     * `error` on a 404 (unknown profile).
     *
     * @return PromiseInterface<string>
     */
    public function deleteProfile(string $profileId): PromiseInterface
    {
        return $this->api->send('DELETE', self::PROFILES . '/' . rawurlencode($profileId))
            ->then(static fn (array $resp): string => Coerce::str($resp['message'] ?? ''));
    }

    /**
     * Set (or change) a profile's admin PIN. The body is `{pin}` (4 OR 6 digits —
     * the caller client-validates so a guaranteed-400 never round-trips). Resolves
     * the server `message`; rejects with the server `error` on a 400 (PIN length /
     * non-digit) or 404.
     *
     * @return PromiseInterface<string>
     */
    public function setProfilePin(string $profileId, string $pin): PromiseInterface
    {
        return $this->api->send('POST', self::PROFILES . '/' . rawurlencode($profileId) . '/pin', [], ['pin' => $pin])
            ->then(static fn (array $resp): string => Coerce::str($resp['message'] ?? ''));
    }

    /**
     * Clear a profile's admin PIN (DELETE). Resolves the server `message`; rejects
     * with the server `error` on a 404.
     *
     * @return PromiseInterface<string>
     */
    public function clearProfilePin(string $profileId): PromiseInterface
    {
        return $this->api->send('DELETE', self::PROFILES . '/' . rawurlencode($profileId) . '/pin')
            ->then(static fn (array $resp): string => Coerce::str($resp['message'] ?? ''));
    }

    // ---- parental controls (schedules) ---------------------------------
    //
    // These routes, and the tags/stream-limits siblings below, are the
    // user-scoped '/api/v1/profiles/...' twins — NOT self::PROFILES admin
    // rails — by least privilege: the server accepts the admin's member token
    // on them and enforces owner-or-admin per profile (ProfileAccessPolicy).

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
        return $this->api->send('GET', '/api/v1/profiles/' . $profileId . '/schedules')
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
        return $this->api->send('POST', '/api/v1/profiles/' . $profileId . '/schedules', [], [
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
        return $this->api->send('DELETE', '/api/v1/profiles/' . $profileId . '/schedules/' . $scheduleId)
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
        return $this->api->send('GET', '/api/v1/profiles/' . $profileId . '/tags')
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
        return $this->api->send('POST', '/api/v1/profiles/' . $profileId . '/tags', [], [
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
        return $this->api->send('DELETE', '/api/v1/profiles/' . $profileId . '/tags/' . $tagId)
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
        return $this->api->send('GET', '/api/v1/profiles/' . $profileId . '/stream-limits')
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

        return $this->api->send('PUT', '/api/v1/profiles/' . $profileId . '/stream-limits', [], $body)
            ->then(static fn (array $resp): string => Coerce::str($resp['message'] ?? ''));
    }

    // ---- plugins -------------------------------------------------------

    /**
     * List the installed plugins. Like the user endpoints (and UNLIKE the
     * dashboard), {@see \Phlix\Server\Http\Controllers\PluginAdminController}
     * returns its payload at the TOP LEVEL with NO `{success, data}` envelope, so
     * the list is read straight from `$body['plugins']`. A non-list payload yields
     * an empty list.
     *
     * @return PromiseInterface<list<Plugin>>
     */
    public function plugins(): PromiseInterface
    {
        return $this->api->send('GET', self::PLUGINS)->then(static function (array $body): array {
            return self::mapList(
                $body['plugins'] ?? null,
                static fn (array $row): Plugin => Plugin::fromArray($row),
            );
        });
    }

    /**
     * Install a plugin from a URL. The body is `{url}`; on 201 the server returns
     * `{plugin: ManifestJson}` (the freshly-installed plugin). A URL that is not
     * https:// is refused LOCALLY with {@see self::INSECURE_URL_WARNING} before
     * any request is sent; everything that is sent still rejects with the
     * server `error` on 400 (missing / non-HTTPS URL) or 422 (install / signature
     * failure) — the {@see \Phlix\Console\Api\ApiError} carries it as the exception
     * message.
     *
     * @return PromiseInterface<Plugin>
     */
    public function installPlugin(string $url): PromiseInterface
    {
        if (!self::isSecureSourceUrl($url)) {
            return reject(new ApiError(self::INSECURE_URL_WARNING));
        }

        return $this->api->send('POST', self::PLUGINS . '/install', [], ['url' => $url])
            ->then(static fn (array $body): Plugin => self::plugin($body));
    }

    /**
     * Enable a previously-installed plugin. Resolves the refreshed
     * {@see Plugin} (the server returns `{plugin: {name, enabled: true}}`); rejects
     * with the server `error` on 404 / 422.
     *
     * @return PromiseInterface<Plugin>
     */
    public function enablePlugin(string $name): PromiseInterface
    {
        return $this->api->send('POST', self::PLUGINS . '/' . rawurlencode($name) . '/enable')
            ->then(static fn (array $body): Plugin => self::plugin($body));
    }

    /**
     * Disable a currently-enabled plugin. Resolves the refreshed {@see Plugin}
     * (the server returns `{plugin: {name, enabled: false}}`); rejects with the
     * server `error` on 404.
     *
     * @return PromiseInterface<Plugin>
     */
    public function disablePlugin(string $name): PromiseInterface
    {
        return $this->api->send('POST', self::PLUGINS . '/' . rawurlencode($name) . '/disable')
            ->then(static fn (array $body): Plugin => self::plugin($body));
    }

    /**
     * Uninstall a plugin entirely (removes files + DB row). The server returns
     * `204 No Content`, so this resolves null; rejects with the server `error` on
     * 404.
     *
     * @return PromiseInterface<null>
     */
    public function uninstallPlugin(string $name): PromiseInterface
    {
        return $this->api->send('DELETE', self::PLUGINS . '/' . rawurlencode($name))
            ->then(static fn (array $body): ?Plugin => null);
    }

    /**
     * Fetch one plugin's full detail (`GET .../plugins/{name}`). Like the plugin
     * LIST (and UNLIKE the dashboard), {@see \Phlix\Server\Http\Controllers\PluginAdminController}
     * is unenveloped (admin envelopes are per-controller), so the detail is read
     * straight from `$body['plugin']` — NOT `$body['data']['plugin']`; a
     * `{data:{plugin}}` wrapper therefore yields the tolerant empty default. The
     * name is rawurlencoded into the path. Rejects with the server `error` on 404.
     *
     * @return PromiseInterface<PluginDetail>
     */
    public function pluginDetail(string $name): PromiseInterface
    {
        return $this->api->send('GET', self::PLUGINS . '/' . rawurlencode($name))
            ->then(static fn (array $body): PluginDetail => self::pluginDetailOf($body));
    }

    /**
     * Update one plugin setting. The PUT body is `{settings:{$key:$value}}`; the
     * value is already coerced to its field type by the caller (a real bool / int /
     * float / string / array — and for a secret, only ever a non-blank value, since
     * a blank secret edit is a caller-side no-op). Resolves the REFRESHED
     * {@see PluginDetail} the server returns under `$body['plugin']` (so the screen
     * swaps the whole detail in). Rejects with the server `error` on a 400
     * (`plugin.settings.invalid` — unknown key / wrong type) or 404 — the
     * {@see \Phlix\Console\Api\ApiError} carries it as the exception message.
     *
     * @param bool|int|float|string|array<array-key,mixed> $value
     * @return PromiseInterface<PluginDetail>
     */
    public function updatePluginSetting(string $name, string $key, bool|int|float|string|array $value): PromiseInterface
    {
        return $this->api->send('PUT', self::PLUGINS . '/' . rawurlencode($name) . '/settings', [], ['settings' => [$key => $value]])
            ->then(static fn (array $body): PluginDetail => self::pluginDetailOf($body));
    }

    /**
     * Map a `{plugin: {...}}` detail response to a {@see PluginDetail}; a missing/
     * non-array `plugin` key (e.g. a wrong `{data:{plugin}}` wrapper) yields a
     * tolerant empty detail so the mapping never breaks.
     *
     * @param array<string,mixed> $body
     */
    private static function pluginDetailOf(array $body): PluginDetail
    {
        $plugin = $body['plugin'] ?? null;

        return PluginDetail::fromArray(is_array($plugin) ? $plugin : []);
    }

    /**
     * Map a `{plugin: {...}}` action response to a {@see Plugin}; a missing/
     * non-array `plugin` key yields a tolerant empty plugin (so a thin
     * enable/disable shape never breaks the mapping).
     *
     * @param array<string,mixed> $body
     */
    private static function plugin(array $body): Plugin
    {
        $plugin = $body['plugin'] ?? null;

        return Plugin::fromArray(is_array($plugin) ? $plugin : []);
    }

    // ---- plugin catalog ------------------------------------------------

    /**
     * Fetch the plugin catalog (browse + install-from-catalog + manage sources).
     * Like the plugin LIST (and UNLIKE the dashboard), the
     * {@see \Phlix\Server\Http\Controllers\PluginCatalogController} is unenveloped
     * (admin envelopes are per-controller), so the WHOLE body is read TOP-LEVEL into
     * {@see PluginCatalogResult::fromArray} — NOT `$body['data']`. A `{data:{...}}`
     * wrapper therefore yields the tolerant empty/default result. Rejects with the
     * server `error` on a non-2xx.
     *
     * @return PromiseInterface<PluginCatalogResult>
     */
    public function pluginCatalog(): PromiseInterface
    {
        return $this->api->send('GET', self::PLUGINS . '/catalog')
            ->then(static fn (array $body): PluginCatalogResult => PluginCatalogResult::fromArray($body));
    }

    /**
     * Add a catalog source URL. The body is `{url}`; on success the server returns
     * the updated `{sources}` list, read TOP-LEVEL from `$body['sources']`. A URL
     * that is not https:// is refused LOCALLY with {@see self::INSECURE_URL_WARNING}
     * before any request is sent; everything that is sent still rejects with the
     * server `error` on a 400 (invalid / unreachable URL) — the
     * {@see \Phlix\Console\Api\ApiError} carries it as the exception message.
     *
     * @return PromiseInterface<list<string>>
     */
    public function addCatalogSource(string $url): PromiseInterface
    {
        if (!self::isSecureSourceUrl($url)) {
            return reject(new ApiError(self::INSECURE_URL_WARNING));
        }

        return $this->api->send('POST', self::PLUGINS . '/catalog/sources', [], ['url' => $url])
            ->then(static fn (array $body): array => Coerce::stringList($body['sources'] ?? null));
    }

    /**
     * Remove a catalog source URL. The body is `{url}`; on success the server
     * returns the updated `{sources}` list, read TOP-LEVEL from `$body['sources']`.
     * Rejects with the server `error` on a 400.
     *
     * @return PromiseInterface<list<string>>
     */
    public function removeCatalogSource(string $url): PromiseInterface
    {
        return $this->api->send('DELETE', self::PLUGINS . '/catalog/sources', [], ['url' => $url])
            ->then(static fn (array $body): array => Coerce::stringList($body['sources'] ?? null));
    }

    /**
     * Fetch the catalog update channel. The GET returns `{channel: string}` read
     * TOP-LEVEL from the body. Rejects with the server `error` on non-2xx.
     *
     * @return PromiseInterface<string>
     */
    public function pluginCatalogChannel(): PromiseInterface
    {
        return $this->api->send('GET', self::PLUGINS . '/catalog/channel')
            ->then(static fn (array $body): string => Coerce::str($body['channel'] ?? ''));
    }

    /**
     * Set the catalog update channel. The PUT body is `{channel: string}`; on
     * success the server returns `{message}`. Rejects with the server `error` on
     * a 400 (invalid channel).
     *
     * @return PromiseInterface<string>
     */
    public function setPluginCatalogChannel(string $channel): PromiseInterface
    {
        return $this->api->send('PUT', self::PLUGINS . '/catalog/channel', [], ['channel' => $channel])
            ->then(static fn (array $body): string => Coerce::str($body['message'] ?? ''));
    }

    /**
     * Fetch the auto-update setting. The GET returns `{auto_update: bool}` read
     * TOP-LEVEL from the body. Rejects with the server `error` on non-2xx.
     *
     * @return PromiseInterface<bool>
     */
    public function pluginAutoUpdate(): PromiseInterface
    {
        return $this->api->send('GET', self::PLUGINS . '/auto-update')
            ->then(static fn (array $body): bool => Coerce::bool($body['auto_update'] ?? false));
    }

    /**
     * Set the auto-update setting. The PUT body is `{auto_update: bool}`; on
     * success the server returns `{message}`. Rejects with the server `error` on
     * a 400.
     *
     * @return PromiseInterface<string>
     */
    public function setPluginAutoUpdate(bool $enabled): PromiseInterface
    {
        return $this->api->send('PUT', self::PLUGINS . '/auto-update', [], ['auto_update' => $enabled])
            ->then(static fn (array $body): string => Coerce::str($body['message'] ?? ''));
    }

    /**
     * Check for available plugin updates. The GET returns `{updates: list<{name,
     * current_version, latest_version}>}` read TOP-LEVEL from the body. An empty
     * list means no updates are available. Rejects with the server `error` on
     * non-2xx.
     *
     * @return PromiseInterface<list<array{name:string,current_version:string,latest_version:string}>>
     */
    public function pluginUpdates(): PromiseInterface
    {
        return $this->api->send('GET', self::PLUGINS . '/updates')->then(
            static function (array $body): array {
                /** @var list<array{name:string,current_version:string,latest_version:string}> $updates */
                $updates = self::mapList(
                    $body['updates'] ?? null,
                    static fn (array $row): array => [
                        'name' => Coerce::str($row['name'] ?? ''),
                        'current_version' => Coerce::str($row['current_version'] ?? ''),
                        'latest_version' => Coerce::str($row['latest_version'] ?? ''),
                    ],
                );

                return $updates;
            },
        );
    }

    /**
     * Fetch available plugin update info. The GET returns `{updates: list<{name,
     * current_version, latest_version}>}` read TOP-LEVEL from the body. An empty
     * list means no updates are available. Rejects with the server `error` on
     * non-2xx.
     *
     * @return PromiseInterface<list<array{name:string,current_version:string,latest_version:string}>>
     */
    public function pluginUpdateInfo(): PromiseInterface
    {
        return $this->api->send('GET', self::PLUGINS . '/updates')->then(
            static function (array $body): array {
                /** @var list<array{name:string,current_version:string,latest_version:string}> $updates */
                $updates = self::mapList(
                    $body['updates'] ?? null,
                    static fn (array $row): array => [
                        'name' => Coerce::str($row['name'] ?? ''),
                        'current_version' => Coerce::str($row['current_version'] ?? ''),
                        'latest_version' => Coerce::str($row['latest_version'] ?? ''),
                    ],
                );

                return $updates;
            },
        );
    }

    /**
     * Apply all available plugin updates. ⚠️ Plugin updates can destroy settings
     * (including OAuth tokens). The POST returns `{message}` on success.
     * Rejects with the server `error` on non-2xx.
     *
     * @return PromiseInterface<string>
     */
    public function applyPluginUpdates(): PromiseInterface
    {
        return $this->api->send('POST', self::PLUGINS . '/updates/apply')
            ->then(static fn (array $body): string => Coerce::str($body['message'] ?? ''));
    }

    // ---- backups -------------------------------------------------------

    /**
     * List the backup archives (most-recent first, per the server). {@see
     * \Phlix\Server\Http\Controllers\Admin\BackupController} envelops the reply as
     * `{success: true, data: [...]}`; {@see \Phlix\Console\Api\ApiClient::decode()}
     * strips that envelope, so the closure receives the archive list itself as
     * `$body`. A non-list payload yields an empty list.
     *
     * @return PromiseInterface<list<Backup>>
     */
    public function backups(): PromiseInterface
    {
        return $this->api->send('GET', self::BACKUP . '/list')->then(static function (array $body): array {
            return self::mapList(
                $body,  // C1.4: decode() now returns unwrapped data directly
                static fn (array $row): Backup => Backup::fromArray($row),
            );
        });
    }

    /**
     * Create a new backup. The body carries an optional `{label}` (null when the
     * user gives none). Resolves the server `message`; rejects with the server
     * `error` on a 500 (the {@see \Phlix\Console\Api\ApiError} carries it as the
     * exception message).
     *
     * @return PromiseInterface<string>
     */
    public function createBackup(?string $label): PromiseInterface
    {
        $body = $label === null ? [] : ['label' => $label];

        return $this->backupAction('POST', '/create', $body);
    }

    /**
     * Delete a backup by id. Resolves the server `message`; rejects with the
     * server `error` on 400 (missing id) or 404 (unknown id).
     *
     * @return PromiseInterface<string>
     */
    public function deleteBackup(string $id): PromiseInterface
    {
        return $this->backupAction('DELETE', '/' . rawurlencode($id));
    }

    /**
     * Restore from a backup — DESTRUCTIVE: overwrites the current data. Resolves
     * the server `message`; rejects with the server `error` on 400 / 500.
     *
     * @return PromiseInterface<string>
     */
    public function restoreBackup(string $id): PromiseInterface
    {
        return $this->backupAction('POST', '/' . rawurlencode($id) . '/restore');
    }

    /**
     * Upload a backup to S3. Resolves the server `message`; rejects with the
     * server `error` on 400 / 500.
     *
     * @return PromiseInterface<string>
     */
    public function uploadBackupToS3(string $id): PromiseInterface
    {
        return $this->backupAction('POST', '/' . rawurlencode($id) . '/upload-s3');
    }

    /**
     * Fetch the backup schedule (auto-interval, retention, next-run). The
     * controller's `{success: true, data: {...}}` envelope is stripped by
     * {@see \Phlix\Console\Api\ApiClient::decode()}, so the payload arrives as
     * `$body` and is mapped tolerantly.
     *
     * @return PromiseInterface<BackupSchedule>
     */
    public function backupSchedule(): PromiseInterface
    {
        return $this->api->send('GET', self::BACKUP . '/schedule')
            ->then(static fn (array $body): BackupSchedule => BackupSchedule::fromArray(Coerce::map($body)));  // C1.4: decode() returns unwrapped data
    }

    /**
     * Update the backup schedule (interval days + retention count). The PUT body
     * carries both fields; the controller's enveloped response is stripped by
     * decode() and mapped back into a {@see BackupSchedule} from `$body`. Rejects
     * with the server `error` on 400 (invalid interval / retention).
     *
     * @return PromiseInterface<BackupSchedule>
     */
    public function updateBackupSchedule(int $intervalDays, int $retentionCount): PromiseInterface
    {
        return $this->api->send('PUT', self::BACKUP . '/schedule', [], [
            'auto_backup_interval_days' => $intervalDays,
            'retention_count' => $retentionCount,
        ])->then(static fn (array $body): BackupSchedule => BackupSchedule::fromArray(Coerce::map($body)));  // C1.4: decode() returns unwrapped data
    }

    /**
     * Fire one mutating backup action and resolve the server `message`. The
     * shared {@see ApiClient::send()} rejects non-2xx with the server `error`
     * carried on the {@see \Phlix\Console\Api\ApiError}, so this never inspects
     * status.
     *
     * @param array<string,mixed> $body
     * @return PromiseInterface<string>
     */
    private function backupAction(string $method, string $suffix, array $body = []): PromiseInterface
    {
        return $this->api->send($method, self::BACKUP . $suffix, [], $body === [] ? null : $body)
            ->then(static fn (array $resp): string => Coerce::str($resp['message'] ?? ''));
    }

    // ---- server settings -----------------------------------------------

    /**
     * Fetch the full server-settings set. {@see
     * \Phlix\Server\Http\Controllers\Admin\AdminSettingsController} envelops the
     * reply as `{success: true, data: {settings, overridden, types}}`; {@see
     * \Phlix\Console\Api\ApiClient::decode()} strips that envelope, so the
     * `{settings, overridden, types}` maps arrive as `$body` itself. A payload
     * without those keys yields an empty set.
     *
     * @return PromiseInterface<ServerSettings>
     */
    public function serverSettings(): PromiseInterface
    {
        return $this->api->send('GET', self::SETTINGS)
            ->then(static fn (array $body): ServerSettings => ServerSettings::fromArray(Coerce::map($body)));  // C1.4: decode() returns unwrapped data
    }

    /**
     * Update one setting. The PUT body is `{settings:{$key:$value}}`; the value
     * is already coerced to its internal type by the caller (a real bool / int /
     * float / string / array). Resolves the server `message` (the PUT response
     * carries no `types`, so the screen refetches via GET). Rejects with the
     * server `error` on a 400 (validation / invalid payload) or 500 — the
     * {@see \Phlix\Console\Api\ApiError} carries it as the exception message.
     *
     * @param bool|int|float|string|array<array-key,mixed> $value
     * @return PromiseInterface<string>
     */
    public function updateServerSetting(string $key, bool|int|float|string|array $value): PromiseInterface
    {
        return $this->api->send('PUT', self::SETTINGS, [], ['settings' => [$key => $value]])
            ->then(static fn (array $body): string => Coerce::str($body['message'] ?? ''));
    }

    // ---- DLNA server ---------------------------------------------------

    /**
     * Fetch the DLNA media-server status. Like the users / plugins endpoints
     * (and UNLIKE the dashboard / backup / settings), the
     * {@see \Phlix\Server\Http\Controllers\Admin\AdminDlnaServerController}
     * returns its payload at the TOP LEVEL with NO `{success, data}` envelope, so
     * the status is read straight from `$body` (not `$body['data']`). A
     * `{data:{...}}` wrapper therefore yields the tolerant not-configured default.
     *
     * @return PromiseInterface<DlnaServerStatus>
     */
    public function dlnaStatus(): PromiseInterface
    {
        return $this->api->send('GET', self::DLNA . '/status')
            ->then(static fn (array $body): DlnaServerStatus => DlnaServerStatus::fromArray($body));
    }

    /**
     * Start the DLNA server. Resolves a confirmation string on a 200; on a 409
     * (not configured / already running) or 500 the failure body carries the
     * human text in `message`, NOT `error`, so {@see ApiClient::decode()} would
     * surface the generic "Request failed (HTTP …)". This maps the
     * {@see ApiError::$body}['message'] back onto the rejection so the screen
     * toasts e.g. "DLNA server is already running".
     *
     * @return PromiseInterface<string>
     */
    public function startDlna(): PromiseInterface
    {
        return $this->dlnaAction('/start', 'DLNA server started');
    }

    /**
     * Stop the DLNA server. Resolves a confirmation string on a 200; on a 409
     * (not configured / not running) or 500 the friendly `message` is surfaced
     * (see {@see startDlna()} for the message-not-error landmine).
     *
     * @return PromiseInterface<string>
     */
    public function stopDlna(): PromiseInterface
    {
        return $this->dlnaAction('/stop', 'DLNA server stopped');
    }

    /**
     * Fire one DLNA start/stop POST and resolve the given confirmation string.
     * On rejection, prefer the server's friendly `message` (carried on the
     * {@see ApiError::$body}) over the generic HTTP message — the start/stop
     * failure bodies put their human text in `message`, not `error`.
     *
     * @return PromiseInterface<string>
     */
    private function dlnaAction(string $suffix, string $confirmation): PromiseInterface
    {
        return $this->api->send('POST', self::DLNA . $suffix)->then(
            static fn (array $resp): string => $confirmation,
            self::reThrowFriendly(...),
        );
    }

    // ---- remote access -------------------------------------------------

    /**
     * Fetch all four remote-access statuses concurrently and assemble the
     * aggregate. Each of the four GETs is unenveloped (the
     * {@see \Phlix\Server\Http\Controllers\Admin\AdminHubController} is
     * per-controller TOP-LEVEL), so each leg's body is read straight into its DTO
     * (NOT `$body['data']`); a `{data:{...}}` wrapper therefore yields that
     * sub-area's tolerant unpaired / unclaimed / disconnected / disabled default.
     * The four GETs return 200 normally, so no per-leg tolerance is applied — a
     * genuine rejection rejects the whole call (the screen's error + `r` retry).
     *
     * @return PromiseInterface<RemoteAccessStatus>
     */
    public function remoteStatus(): PromiseInterface
    {
        /** @var array<string, PromiseInterface<array<string,mixed>>> $legs */
        $legs = [
            'hub' => $this->api->send('GET', self::REMOTE . '/hub/status'),
            'subdomain' => $this->api->send('GET', self::REMOTE . '/subdomain/status'),
            'relay' => $this->api->send('GET', self::REMOTE . '/relay/status'),
            'portforward' => $this->api->send('GET', self::REMOTE . '/portforward/status'),
        ];

        return all($legs)->then(static function (array $results): RemoteAccessStatus {
            return RemoteAccessStatus::fromParts(
                HubStatus::fromArray($results['hub']),
                SubdomainStatus::fromArray($results['subdomain']),
                RelayStatus::fromArray($results['relay']),
                PortForwardStatus::fromArray($results['portforward']),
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
            return [
                'paired' => (bool) ($body['paired'] ?? false),
                'serverId' => Coerce::str($body['serverId'] ?? ''),
            ];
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

    // ---- libraries -----------------------------------------------------

    /**
     * List the media libraries (each row + the router-added `item_count`). Like
     * the users / plugins endpoints (and UNLIKE the dashboard / backup / settings),
     * {@see \Phlix\Server\Http\Controllers\LibraryController} returns its payload at
     * the TOP LEVEL with NO `{success, data}` envelope, so the list is read straight
     * from `$body['libraries']`. A non-list payload yields an empty list.
     *
     * @return PromiseInterface<list<Library>>
     */
    public function libraries(): PromiseInterface
    {
        return $this->api->send('GET', self::LIBRARIES)->then(static function (array $body): array {
            return self::mapList(
                $body['libraries'] ?? null,
                static fn (array $row): Library => Library::fromArray($row),
            );
        });
    }

    /**
     * Enqueue a scan of a library (add new items). The server returns 202 with
     * `{job_id, status, message}`; this resolves the `message`. Rejects with the
     * server `error` on 404 (the {@see \Phlix\Console\Api\ApiError} carries it as
     * the exception message).
     *
     * @return PromiseInterface<string>
     */
    public function scanLibrary(string $id): PromiseInterface
    {
        return $this->enqueue('/' . rawurlencode($id) . '/scan');
    }

    /**
     * Enqueue a rescan of a library — DESTRUCTIVE-ish: purges then rescans. The
     * server returns 202 with `{job_id, status, message}`; this resolves the
     * `message`. Rejects with the server `error` on 404.
     *
     * @return PromiseInterface<string>
     */
    public function rescanLibrary(string $id): PromiseInterface
    {
        return $this->enqueue('/' . rawurlencode($id) . '/rescan');
    }

    /**
     * Enqueue a metadata re-match of a library (reuses the scan-job queue, so
     * scan-status shows its progress too). The server returns 202 with
     * `{job_id, status, message}`; this resolves the `message`. Rejects with the
     * server `error` on 404.
     *
     * @return PromiseInterface<string>
     */
    public function matchLibraryMetadata(string $id): PromiseInterface
    {
        return $this->enqueue('/' . rawurlencode($id) . '/match-metadata');
    }

    /**
     * Fetch a library's latest scan-job status. Read TOP-LEVEL from
     * `$body['scan_status']`; a null (or non-array) value means no job has run yet
     * and resolves null. Rejects (via {@see ApiClient::send()}) on a non-2xx.
     *
     * @return PromiseInterface<?ScanJob>
     */
    public function libraryScanStatus(string $id): PromiseInterface
    {
        return $this->api->send('GET', self::LIBRARIES . '/' . rawurlencode($id) . '/scan-status')
            ->then(static function (array $body): ?ScanJob {
                $status = $body['scan_status'] ?? null;

                return is_array($status) ? ScanJob::fromArray($status) : null;
            });
    }

    /**
     * Fetch a library's recent scan-job history (newest first; the server clamps
     * `limit` to `[1,100]`, default 20). Read TOP-LEVEL from `$body['history']` via
     * {@see mapList} — like the other LibraryController endpoints there is NO
     * `{success, data}` envelope, so a `{data:{history}}` wrapper yields an empty
     * list. The rows are the SAME shape as scan-status, so each is mapped to a
     * {@see ScanJob}. Rejects (via {@see ApiClient::send()}) with the server `error`
     * on a 404.
     *
     * @return PromiseInterface<list<ScanJob>>
     */
    public function libraryScanHistory(string $id, int $limit = 20): PromiseInterface
    {
        return $this->api->send('GET', self::LIBRARIES . '/' . rawurlencode($id) . '/scan-history', ['limit' => $limit])
            ->then(static function (array $body): array {
                return self::mapList(
                    $body['history'] ?? null,
                    static fn (array $row): ScanJob => ScanJob::fromArray($row),
                );
            });
    }

    /**
     * Fire one scan-enqueue POST (scan / rescan / match-metadata) and resolve the
     * server `message`. The server returns 202 (a success in the 2xx range that
     * {@see ApiClient::send()} accepts); a non-2xx rejects with the server `error`.
     *
     * @return PromiseInterface<string>
     */
    private function enqueue(string $suffix): PromiseInterface
    {
        return $this->api->send('POST', self::LIBRARIES . $suffix)
            ->then(static fn (array $resp): string => Coerce::str($resp['message'] ?? ''));
    }

    /**
     * Create a new library. The server returns 201 with `{library_id, job_id,
     * status, message}`; this resolves the `message`. Rejects with the server
     * `error` on validation failure (400) or 404.
     *
     * @param string                $name       The library name
     * @param string                $type       One of MediaItemType::validLibraryTypes()
     * @param list<string>          $paths      One or more filesystem paths to scan
     * @param array<string, mixed>  $options    Optional library options
     * @return PromiseInterface<string>
     */
    public function createLibrary(string $name, string $type, array $paths, array $options = []): PromiseInterface
    {
        return $this->api->send('POST', self::LIBRARIES, [], [
            'name' => $name,
            'type' => $type,
            'paths' => $paths,
            'options' => $options,
        ])->then(static fn (array $resp): string => Coerce::str($resp['message'] ?? ''));
    }

    /**
     * Update an existing library. The server returns 200 with `{message}`; this
     * resolves the `message`. Rejects with the server `error` on 400/404.
     *
     * @param string               $id     The library UUID
     * @param array<string,mixed>  $data   Partial update: name?, type?, paths?, options?
     * @return PromiseInterface<string>
     */
    public function updateLibrary(string $id, array $data): PromiseInterface
    {
        return $this->api->send('PUT', self::LIBRARIES . '/' . rawurlencode($id), [], $data)
            ->then(static fn (array $resp): string => Coerce::str($resp['message'] ?? ''));
    }

    /**
     * Delete a library and all its items. The server returns 200 with `{message}`;
     * this resolves the `message`. Rejects with the server `error` on 404.
     *
     * @return PromiseInterface<string>
     */
    public function deleteLibrary(string $id): PromiseInterface
    {
        return $this->api->send('DELETE', self::LIBRARIES . '/' . rawurlencode($id))
            ->then(static fn (array $resp): string => Coerce::str($resp['message'] ?? ''));
    }

    /**
     * Enqueue a prune of a library (drop items whose files are gone). The server
     * returns 202 with `{job_id, status, message}`; this resolves the `message`.
     *
     * @return PromiseInterface<string>
     */
    public function pruneLibrary(string $id): PromiseInterface
    {
        return $this->enqueue('/' . rawurlencode($id) . '/prune');
    }

    /**
     * Enqueue a metadata reset for a library (strip fetched metadata, keep items).
     * The server returns 202 with `{job_id, status, message}`; this resolves the
     * `message`.
     *
     * @return PromiseInterface<string>
     */
    public function clearMetadata(string $id): PromiseInterface
    {
        return $this->enqueue('/' . rawurlencode($id) . '/clear-metadata');
    }

    /**
     * Enqueue an artwork-cache purge for a library (free disk; re-downloads on next
     * match). The server returns 202 with `{job_id, status, message}`; this
     * resolves the `message`.
     *
     * @return PromiseInterface<string>
     */
    public function clearArtwork(string $id): PromiseInterface
    {
        return $this->enqueue('/' . rawurlencode($id) . '/clear-artwork');
    }

    /**
     * Enqueue a DESTRUCTIVE full item wipe for a library (remove every item, keeping
     * the library row). Requires `confirm=true` in the request body. The server
     * returns 202 with `{job_id, status, message}`; this resolves the `message`.
     * Without confirm it returns 400 with `library.delete_all.confirm_required`.
     *
     * @return PromiseInterface<string>
     */
    public function deleteAllLibraryItems(string $id): PromiseInterface
    {
        return $this->api->send('POST', self::LIBRARIES . '/' . rawurlencode($id) . '/delete-all', ['confirm' => 'true'])
            ->then(static fn (array $resp): string => Coerce::str($resp['message'] ?? ''));
    }

    // ---- duplicates & merge --------------------------------------------

    /**
     * Fetch the duplicate groups for one library. Each group carries a
     * designated primary + a list of duplicate items, all hydrated from
     * `media_items` with an added `descendant_count`. Groups with fewer than
     * two members are excluded. An empty library yields `{groups: []}` (200,
     * not 404). The controller returns data at the TOP LEVEL with NO
     * `{success, data}` envelope (admin envelopes are per-controller), so
     * the list is read straight from `$body['groups']`. S-admin-22c closes
     * the family's typed-consumption swap: the rows arrive as
     * {@see DuplicateGroup} DTOs, so every scalar (and the nested
     * primary/duplicate item fields) is sanitized at the {@see Coerce}
     * boundary and the screens read typed fields with no per-key
     * archaeology; non-array group rows are dropped whole.
     *
     * @return PromiseInterface<list<DuplicateGroup>>
     */
    public function duplicates(string $libraryId): PromiseInterface
    {
        return $this->api->send('GET', self::ADMIN_LIBRARIES . '/' . rawurlencode($libraryId) . '/duplicates')
            ->then(static fn (array $body): array => DuplicateGroup::listFromArray($body['groups'] ?? null));
    }

    /**
     * Apply a merge: re-parent every duplicate's children onto the primary
     * and delete the empty duplicate shells. The POST body is
     * `{primary_id, duplicate_ids[]}`; the response is `{moved, deleted}`.
     * Merge is destructive — the server validates all items are in the same
     * library and of the same type before mutating anything.
     *
     * @param list<string> $duplicateIds
     * @return PromiseInterface<array{moved:int,deleted:int}>
     */
    public function merge(string $primaryId, array $duplicateIds): PromiseInterface
    {
        return $this->api->send('POST', '/api/v1/admin/media/merge', [], [
            'primary_id' => $primaryId,
            'duplicate_ids' => $duplicateIds,
        ])->then(static fn (array $body): array => [
            'moved' => Coerce::int($body['moved'] ?? 0),
            'deleted' => Coerce::int($body['deleted'] ?? 0),
        ]);
    }

    // ---- live tv -------------------------------------------------------

    /**
     * List the configured Live-TV tuners. {@see \Phlix\Server\Http\Controllers\Admin\AdminLiveTvController}
     * uses a THIRD envelope pattern — the data rides a TOP-LEVEL NAMED KEY
     * alongside `success` (`{success, tuners:[...]}`, NOT `{success, data}` and NOT
     * bare), so the list is read straight from `$body['tuners']`. A `{data:{tuners}}`
     * wrapper (the WRONG envelope) therefore yields an empty list. A rejection
     * re-surfaces the server's friendly `message` (see {@see reThrowFriendly()}).
     *
     * @return PromiseInterface<list<Tuner>>
     */
    public function liveTvTuners(): PromiseInterface
    {
        return $this->api->send('GET', self::LIVETV . '/tuners')->then(static function (array $body): array {
            return self::mapList(
                $body['tuners'] ?? null,
                static fn (array $row): Tuner => Tuner::fromArray($row),
            );
        })->otherwise(self::reThrowFriendly(...));
    }

    /**
     * Re-discover tuners (GET `/tuners/scan` rescans hardware/IPTV sources and
     * returns the refreshed set). Reads the top-level `tuners` named key. A
     * rejection re-surfaces the server's friendly `message` (see
     * {@see reThrowFriendly()}).
     *
     * @return PromiseInterface<list<Tuner>>
     */
    public function scanTuners(): PromiseInterface
    {
        return $this->api->send('GET', self::LIVETV . '/tuners/scan')->then(static function (array $body): array {
            return self::mapList(
                $body['tuners'] ?? null,
                static fn (array $row): Tuner => Tuner::fromArray($row),
            );
        })->otherwise(self::reThrowFriendly(...));
    }

    /**
     * Enable/disable a tuner (PUT `{enabled}`). Resolves the single updated
     * {@see Tuner} from the top-level `tuner` named key; a missing/non-array `tuner`
     * yields the tolerant empty default. Rejects with the server `error` on non-2xx.
     *
     * @return PromiseInterface<Tuner>
     */
    public function setTunerEnabled(string $id, bool $enabled): PromiseInterface
    {
        return $this->api->send('PUT', self::LIVETV . '/tuners/' . rawurlencode($id), [], ['enabled' => $enabled])
            ->then(static function (array $body): Tuner {
                $tuner = $body['tuner'] ?? null;

                return Tuner::fromArray(is_array($tuner) ? $tuner : []);
            })->otherwise(self::reThrowFriendly(...));
    }

    /**
     * Delete a tuner. The server returns `{success:true}` (or an empty body), so
     * this resolves null; rejects with the server `error` on non-2xx.
     *
     * @return PromiseInterface<null>
     */
    public function deleteTuner(string $id): PromiseInterface
    {
        return $this->api->send('DELETE', self::LIVETV . '/tuners/' . rawurlencode($id))
            ->then(static fn (array $body): ?Tuner => null)
            ->otherwise(self::reThrowFriendly(...));
    }

    /**
     * List the Live-TV channels. Reads the top-level `channels` named key; a
     * `{data:{channels}}` wrapper yields an empty list.
     *
     * @return PromiseInterface<list<Channel>>
     */
    public function liveTvChannels(): PromiseInterface
    {
        return $this->api->send('GET', self::LIVETV . '/channels')->then(static function (array $body): array {
            return self::mapList(
                $body['channels'] ?? null,
                static fn (array $row): Channel => Channel::fromArray($row),
            );
        })->otherwise(self::reThrowFriendly(...));
    }

    /**
     * Enable/disable a channel (PUT `{enabled}`; the server maps it onto
     * `visibility`). Resolves the single updated {@see Channel} from the top-level
     * `channel` named key. Rejects with the server `error` on non-2xx.
     *
     * @return PromiseInterface<Channel>
     */
    public function setChannelEnabled(string $id, bool $enabled): PromiseInterface
    {
        return $this->api->send('PUT', self::LIVETV . '/channels/' . rawurlencode($id), [], ['enabled' => $enabled])
            ->then(static function (array $body): Channel {
                $channel = $body['channel'] ?? null;

                return Channel::fromArray(is_array($channel) ? $channel : []);
            })->otherwise(self::reThrowFriendly(...));
    }

    /**
     * List the guide programs, optionally scoped to a single channel (GET `/guide`
     * with an optional `channel_id`). Reads the top-level `programs` named key; a
     * `{data:{programs}}` wrapper yields an empty list.
     *
     * @return PromiseInterface<list<GuideProgram>>
     */
    public function liveTvGuide(?string $channelId = null): PromiseInterface
    {
        $query = $channelId === null ? [] : ['channel_id' => $channelId];

        return $this->api->send('GET', self::LIVETV . '/guide', $query)->then(static function (array $body): array {
            return self::mapList(
                $body['programs'] ?? null,
                static fn (array $row): GuideProgram => GuideProgram::fromArray($row),
            );
        })->otherwise(self::reThrowFriendly(...));
    }

    /**
     * Refresh the EPG (POST `/guide/refresh`). UNLIKE the guide LIST, the refresh
     * response's `programs` key is the INT count of programs imported, so this
     * resolves that count. Rejects with the server `error` on non-2xx.
     *
     * @return PromiseInterface<int>
     */
    public function refreshGuide(): PromiseInterface
    {
        return $this->api->send('POST', self::LIVETV . '/guide/refresh')
            ->then(static fn (array $body): int => Coerce::int($body['programs'] ?? 0))
            ->otherwise(self::reThrowFriendly(...));
    }

    /**
     * List recordings, optionally filtered by status (GET `/recordings` with an
     * optional `status`). Reads the top-level `recordings` named key; a
     * `{data:{recordings}}` wrapper yields an empty list.
     *
     * @return PromiseInterface<list<Recording>>
     */
    public function recordings(?string $status = null): PromiseInterface
    {
        $query = $status === null ? [] : ['status' => $status];

        return $this->api->send('GET', self::LIVETV . '/recordings', $query)->then(static function (array $body): array {
            return self::mapList(
                $body['recordings'] ?? null,
                static fn (array $row): Recording => Recording::fromArray($row),
            );
        })->otherwise(self::reThrowFriendly(...));
    }

    /**
     * List the next upcoming recordings (GET `/recordings/upcoming?limit`). Reads
     * the top-level `recordings` named key.
     *
     * @return PromiseInterface<list<Recording>>
     */
    public function upcomingRecordings(int $limit = 10): PromiseInterface
    {
        return $this->api->send('GET', self::LIVETV . '/recordings/upcoming', ['limit' => $limit])
            ->then(static function (array $body): array {
                return self::mapList(
                    $body['recordings'] ?? null,
                    static fn (array $row): Recording => Recording::fromArray($row),
                );
            })->otherwise(self::reThrowFriendly(...));
    }

    /**
     * Delete a recording. The server returns `{success:true}` (or an empty body),
     * so this resolves null; rejects with the server `error` on non-2xx.
     *
     * @return PromiseInterface<null>
     */
    public function deleteRecording(string $id): PromiseInterface
    {
        return $this->api->send('DELETE', self::LIVETV . '/recordings/' . rawurlencode($id))
            ->then(static fn (array $body): ?Recording => null)
            ->otherwise(self::reThrowFriendly(...));
    }

    /**
     * List the series-recording rules. Reads the top-level `rules` named key; a
     * `{data:{rules}}` wrapper yields an empty list.
     *
     * @return PromiseInterface<list<SeriesRule>>
     */
    public function seriesRules(): PromiseInterface
    {
        return $this->api->send('GET', self::LIVETV . '/series-rules')->then(static function (array $body): array {
            return self::mapList(
                $body['rules'] ?? null,
                static fn (array $row): SeriesRule => SeriesRule::fromArray($row),
            );
        })->otherwise(self::reThrowFriendly(...));
    }

    /**
     * Delete a series rule. The server returns `{success:true}` (or an empty
     * body), so this resolves null; rejects with the server `error` on non-2xx.
     *
     * @return PromiseInterface<null>
     */
    public function deleteSeriesRule(string $id): PromiseInterface
    {
        return $this->api->send('DELETE', self::LIVETV . '/series-rules/' . rawurlencode($id))
            ->then(static fn (array $body): ?SeriesRule => null)
            ->otherwise(self::reThrowFriendly(...));
    }

    /**
     * Schedule a one-off recording FROM a selected guide program — the caller
     * passes the program's `channel_id`, `start_time`/`end_time` (epoch ints),
     * `title`, and `program_id` directly, so no manual time entry is ever needed.
     * The POST body is `{channel_id, start_time, end_time, title?, program_id?,
     * priority?}` (a blank title / null program_id / null priority is omitted).
     * Resolves a confirmation string; rejects with the server's friendly `message`
     * on a 400 (missing channel/start/end) or 500 (see {@see reThrowFriendly()}).
     *
     * @return PromiseInterface<string>
     */
    public function createRecording(string $channelId, int $startTime, int $endTime, string $title, ?string $programId, ?int $priority): PromiseInterface
    {
        $body = [
            'channel_id' => $channelId,
            'start_time' => $startTime,
            'end_time' => $endTime,
        ];
        if ($title !== '') {
            $body['title'] = $title;
        }
        if ($programId !== null && $programId !== '') {
            $body['program_id'] = $programId;
        }
        if ($priority !== null) {
            $body['priority'] = $priority;
        }

        return $this->api->send('POST', self::LIVETV . '/recordings', [], $body)->then(
            static fn (array $resp): string => 'Recording scheduled',
            self::reThrowFriendly(...),
        );
    }

    /**
     * Create a series-recording rule FROM a selected guide program — the caller
     * passes the program's `series_id` and `channel_id`. The POST body is
     * `{series_id, channel_id, title?, priority?, pre_padding_seconds?,
     * post_padding_seconds?, max_recordings?, days_ahead?}`; every null optional is
     * OMITTED so the server applies its defaults. Resolves a confirmation string;
     * rejects with the server's friendly `message` on a 400 (missing
     * series/channel) or 500 (see {@see reThrowFriendly()}).
     *
     * @return PromiseInterface<string>
     */
    public function createSeriesRule(string $seriesId, string $channelId, string $title, ?int $priority, ?int $prePad, ?int $postPad, ?int $maxRecordings, ?int $daysAhead): PromiseInterface
    {
        $body = [
            'series_id' => $seriesId,
            'channel_id' => $channelId,
        ];
        if ($title !== '') {
            $body['title'] = $title;
        }
        $body += self::ruleOptionals($priority, $prePad, $postPad, $maxRecordings, $daysAhead);

        return $this->api->send('POST', self::LIVETV . '/series-rules', [], $body)->then(
            static fn (array $resp): string => 'Series rule created',
            self::reThrowFriendly(...),
        );
    }

    /**
     * Update a series-recording rule (PUT `/series-rules/{id}`). Every field is
     * optional: the body carries ONLY the provided (non-null, and for the title
     * non-blank) fields, so an unchanged value is left as-is server-side. Resolves a
     * confirmation string; rejects with the server's friendly `message` on a 400 /
     * 404 (see {@see reThrowFriendly()}).
     *
     * @return PromiseInterface<string>
     */
    public function updateSeriesRule(string $id, ?string $title, ?int $priority, ?int $prePad, ?int $postPad, ?int $maxRecordings, ?int $daysAhead): PromiseInterface
    {
        $body = [];
        if ($title !== null && $title !== '') {
            $body['title'] = $title;
        }
        $body += self::ruleOptionals($priority, $prePad, $postPad, $maxRecordings, $daysAhead);

        // The docblock re-declaration is load-bearing: the optional-title
        // guard above makes phpstan 2.3.1 CERTAIN $body is a non-empty-array
        // (it flags `=== []` identical.alwaysFalse — a false positive; the
        // all-null call genuinely sends a null body, pinned by
        // AdminClientTest). Re-stating the possible-empty map type at the
        // decision point expresses the real contract; behavior is
        // byte-identical.
        /** @var array<string, int|non-empty-string> $payload */
        $payload = $body;

        return $this->api->send('PUT', self::LIVETV . '/series-rules/' . rawurlencode($id), [], $payload === [] ? null : $payload)->then(
            static fn (array $resp): string => 'Series rule updated',
            self::reThrowFriendly(...),
        );
    }

    /**
     * Build the optional numeric fields shared by the series-rule create/update
     * bodies, omitting every null so the server keeps its default / current value.
     *
     * @return array<string, int>
     */
    private static function ruleOptionals(?int $priority, ?int $prePad, ?int $postPad, ?int $maxRecordings, ?int $daysAhead): array
    {
        $body = [];
        if ($priority !== null) {
            $body['priority'] = $priority;
        }
        if ($prePad !== null) {
            $body['pre_padding_seconds'] = $prePad;
        }
        if ($postPad !== null) {
            $body['post_padding_seconds'] = $postPad;
        }
        if ($maxRecordings !== null) {
            $body['max_recordings'] = $maxRecordings;
        }
        if ($daysAhead !== null) {
            $body['days_ahead'] = $daysAhead;
        }

        return $body;
    }

    /**
     * Rename a tuner (PUT `/tuners/{id}` `{name}`). Reuses the existing
     * enabled-toggle endpoint with a `name` field. Resolves the single updated
     * {@see Tuner} from the top-level `tuner` named key; a missing/non-array `tuner`
     * yields the tolerant empty default. Rejects with the server's friendly
     * `message` on non-2xx (see {@see reThrowFriendly()}).
     *
     * @return PromiseInterface<Tuner>
     */
    public function renameTuner(string $id, string $name): PromiseInterface
    {
        return $this->api->send('PUT', self::LIVETV . '/tuners/' . rawurlencode($id), [], ['name' => $name])
            ->then(static function (array $body): Tuner {
                $tuner = $body['tuner'] ?? null;

                return Tuner::fromArray(is_array($tuner) ? $tuner : []);
            })->otherwise(self::reThrowFriendly(...));
    }

    /**
     * Rename a channel (PUT `/channels/{id}` `{name}`). Reuses the existing
     * enabled-toggle endpoint with a `name` field. Resolves the single updated
     * {@see Channel} from the top-level `channel` named key. Rejects with the
     * server's friendly `message` on non-2xx (see {@see reThrowFriendly()}).
     *
     * @return PromiseInterface<Channel>
     */
    public function renameChannel(string $id, string $name): PromiseInterface
    {
        return $this->api->send('PUT', self::LIVETV . '/channels/' . rawurlencode($id), [], ['name' => $name])
            ->then(static function (array $body): Channel {
                $channel = $body['channel'] ?? null;

                return Channel::fromArray(is_array($channel) ? $channel : []);
            })->otherwise(self::reThrowFriendly(...));
    }

    // ---- metrics -------------------------------------------------------

    /**
     * Fetch the current metrics snapshot (bytes in/out per sec, active connections,
     * requests per sec, error rate, latency percentiles). The
     * {@see \Phlix\Server\Http\Controllers\Stats\MetricsController} replies with the
     * `{success: true, data: {...}}` envelope; {@see \Phlix\Console\Api\ApiClient::decode()}
     * strips it, so the closure receives the snapshot object itself as `$body` —
     * parsed across the {@see MetricsSnapshot} boundary (every field arrives typed,
     * absent/non-numeric shapes land on zero).
     *
     * @return PromiseInterface<MetricsSnapshot>
     */
    public function metricsSnapshot(int $window = 60): PromiseInterface
    {
        return $this->api->send('GET', self::METRICS . '/snapshot', ['window' => $window])
            ->then(static fn (array $body): MetricsSnapshot => MetricsSnapshot::fromArray($body));
    }

    /**
     * Fetch historical metrics time-series. MetricsController envelopes the reply as
     * `{success: true, data: [...]}`; decode() strips it, so the closure receives the
     * list of bucket objects directly as `$body`, decoded through
     * {@see MetricBucket::listFromArray()} (non-array rows are skipped).
     *
     * @return PromiseInterface<list<MetricBucket>>
     */
    public function metricsHistory(int $minutes = 60, int $resolution = 60): PromiseInterface
    {
        return $this->api->send('GET', self::METRICS . '/history', ['minutes' => $minutes, 'resolution' => $resolution])
            ->then(static fn (array $body): array => MetricBucket::listFromArray($body));
    }

    /**
     * Fetch live WebSocket connections. MetricsController envelopes the reply as
     * `{success: true, data: [...]}`; decode() strips it, so the closure receives the
     * list of connection descriptor objects directly as `$body`, decoded through
     * {@see ConnectionStat::listFromArray()} — every string arrives terminal-safe.
     *
     * @return PromiseInterface<list<ConnectionStat>>
     */
    public function metricsConnections(int $ttl = 15): PromiseInterface
    {
        return $this->api->send('GET', self::METRICS . '/connections', ['ttl' => $ttl])
            ->then(static fn (array $body): array => ConnectionStat::listFromArray($body));
    }

    /**
     * Fetch top routes by request count. MetricsController envelopes the reply as
     * `{success: true, data: [...]}`; decode() strips it, so the closure receives the
     * list of route descriptor objects directly as `$body`, decoded through
     * {@see RouteStat::listFromArray()} (non-array rows are skipped).
     *
     * @return PromiseInterface<list<RouteStat>>
     */
    public function metricsRoutes(int $minutes = 15, int $limit = 20): PromiseInterface
    {
        return $this->api->send('GET', self::METRICS . '/routes', ['minutes' => $minutes, 'limit' => $limit])
            ->then(static fn (array $body): array => RouteStat::listFromArray($body));
    }

    // ---- stats ----------------------------------------------------------

    /**
     * Get playback statistics as a time-series grouped by day.
     *
     * `GET /api/v1/admin/stats/playback?from=...&to=...` →
     * `{data: [{date, play_count, total_duration, completed_count}, ...]}`
     *
     * StatsController is a BARE `{data: [...]}` reply with no success key, so
     * decode() passes it through untouched and the rows live under `data`.
     *
     * @param string|null $from Start date (YYYY-MM-DD or relative like "-30 days")
     * @param string|null $to   End date (YYYY-MM-DD or "now")
     *
     * @return PromiseInterface<list<array{date:string, play_count:int, total_duration:int, completed_count:int}>>
     */
    public function statsPlayback(?string $from = null, ?string $to = null): PromiseInterface
    {
        $query = [];
        if ($from !== null) {
            $query['from'] = $from;
        }
        if ($to !== null) {
            $query['to'] = $to;
        }

        return $this->api->send('GET', self::STATS . '/playback', $query)
            ->then(static function (array $payload): array {
                /** @var list<array{date:string, play_count:int, total_duration:int, completed_count:int}> $data */
                $data = self::mapList(
                    $payload['data'] ?? null,
                    static fn (array $row): array => [
                        'date' => Coerce::str($row['date'] ?? ''),
                        'play_count' => Coerce::int($row['play_count'] ?? 0),
                        'total_duration' => Coerce::int($row['total_duration'] ?? 0),
                        'completed_count' => Coerce::int($row['completed_count'] ?? 0),
                    ],
                );

                return $data;
            });
    }

    /**
     * Get top users by total watch time.
     *
     * `GET /api/v1/admin/stats/top-users?limit=10&since=...` →
     * `{data: [{user_id, total_watch_time, play_count}, ...]}`
     *
     * Bare `{data: [...]}` reply (no success key): decode() passes it through.
     *
     * @param int         $limit Max users to return (default 10)
     * @param string|null $since Start date (YYYY-MM-DD or relative like "-30 days")
     *
     * @return PromiseInterface<list<array{user_id:string, total_watch_time:int, play_count:int}>>
     */
    public function statsTopUsers(int $limit = 10, ?string $since = null): PromiseInterface
    {
        $query = ['limit' => (string) $limit];
        if ($since !== null) {
            $query['since'] = $since;
        }

        return $this->api->send('GET', self::STATS . '/top-users', $query)
            ->then(static function (array $payload): array {
                /** @var list<array{user_id:string, total_watch_time:int, play_count:int}> $data */
                $data = self::mapList(
                    $payload['data'] ?? null,
                    static fn (array $row): array => [
                        'user_id' => Coerce::str($row['user_id'] ?? ''),
                        'total_watch_time' => Coerce::int($row['total_watch_time'] ?? 0),
                        'play_count' => Coerce::int($row['play_count'] ?? 0),
                    ],
                );

                return $data;
            });
    }

    /**
     * Get top media items by play count.
     *
     * `GET /api/v1/admin/stats/top-media?limit=10&since=...` →
     * `{data: [{media_item_id, play_count, total_duration}, ...]}`
     *
     * Bare `{data: [...]}` reply (no success key): decode() passes it through.
     *
     * @param int         $limit Max items to return (default 10)
     * @param string|null $since Start date (YYYY-MM-DD or relative like "-30 days")
     *
     * @return PromiseInterface<list<array{media_item_id:string, play_count:int, total_duration:int}>>
     */
    public function statsTopMedia(int $limit = 10, ?string $since = null): PromiseInterface
    {
        $query = ['limit' => (string) $limit];
        if ($since !== null) {
            $query['since'] = $since;
        }

        return $this->api->send('GET', self::STATS . '/top-media', $query)
            ->then(static function (array $payload): array {
                /** @var list<array{media_item_id:string, play_count:int, total_duration:int}> $data */
                $data = self::mapList(
                    $payload['data'] ?? null,
                    static fn (array $row): array => [
                        'media_item_id' => Coerce::str($row['media_item_id'] ?? ''),
                        'play_count' => Coerce::int($row['play_count'] ?? 0),
                        'total_duration' => Coerce::int($row['total_duration'] ?? 0),
                    ],
                );

                return $data;
            });
    }

    /**
     * Get storage usage snapshots.
     *
     * `GET /api/v1/admin/stats/storage` →
     * `{data: [{id, recorded_at, library_id, media_type, item_count, total_bytes, transcode_cache_bytes}, ...]}`
     *
     * Bare `{data: [...]}` reply (no success key): decode() passes it through. The
     * controller currently answers with a hardcoded empty `data` list; the rail still
     * maps rows so a server-side fix resolves without a client change.
     *
     * @return PromiseInterface<list<array{id:string, recorded_at:string, library_id:string, media_type:string, item_count:int, total_bytes:int, transcode_cache_bytes:int}>>
     */
    public function statsStorage(): PromiseInterface
    {
        return $this->api->send('GET', self::STATS . '/storage')
            ->then(static function (array $payload): array {
                /** @var list<array{id:string, recorded_at:string, library_id:string, media_type:string, item_count:int, total_bytes:int, transcode_cache_bytes:int}> $data */
                $data = self::mapList(
                    $payload['data'] ?? null,
                    static fn (array $row): array => [
                        'id' => Coerce::str($row['id'] ?? ''),
                        'recorded_at' => Coerce::str($row['recorded_at'] ?? ''),
                        'library_id' => Coerce::str($row['library_id'] ?? ''),
                        'media_type' => Coerce::str($row['media_type'] ?? ''),
                        'item_count' => Coerce::int($row['item_count'] ?? 0),
                        'total_bytes' => Coerce::int($row['total_bytes'] ?? 0),
                        'transcode_cache_bytes' => Coerce::int($row['transcode_cache_bytes'] ?? 0),
                    ],
                );

                return $data;
            });
    }

    /**
     * Get an overview of all stats combined.
     *
     * Combines playback, storage, top_media, and top_users stats into a single call.
     *
     * @return PromiseInterface<array<string, mixed>>
     */
    public function statsOverview(): PromiseInterface
    {
        return all([
            'playback' => $this->statsPlayback(),
            'storage' => $this->statsStorage(),
            'top_media' => $this->statsTopMedia(),
            'top_users' => $this->statsTopUsers(),
        ])->then(static function (array $stats): array {
            /** @var array<string, mixed> $result */
            $result = [
                'playback' => $stats['playback'] ?? null,
                'storage' => $stats['storage'] ?? null,
                'top_media' => $stats['top_media'] ?? null,
                'top_users' => $stats['top_users'] ?? null,
            ];

            return $result;
        });
    }

    // ---- webhooks -------------------------------------------------------

    /** The base path every webhooks endpoint hangs off. */
    private const WEBHOOKS = '/api/v1/admin/webhooks';

    /**
     * List all webhook subscriptions. The controller answers with the enveloped
     * `{success: true, data: {subscriptions: [...], total: N}}` shape; {@see
     * \Phlix\Console\Api\ApiClient::decode()} strips it, so the closure receives
     * `{subscriptions, total}` as `$body` and the list is read from
     * `$body['subscriptions']`. Each row arrives as a parsed
     * {@see WebhookSubscription}: the rail masks any `secret` value to
     * `********` (secrets are write-only and the server never returns one —
     * the belt exists for bypassed shapes), and the DTO's {@see Coerce}
     * boundary neutralises terminal control bytes in every string. A
     * non-list yields an empty list.
     *
     * @return PromiseInterface<list<WebhookSubscription>>
     */
    public function webhooks(): PromiseInterface
    {
        return $this->api->send('GET', self::WEBHOOKS . '/subscriptions')
            ->then(static fn (array $body): array => WebhookSubscription::listFromArray(
                self::mapList(
                    $body['subscriptions'] ?? null,
                    static fn (array $row): array => self::maskKey($row, 'secret'),
                ),
            ));
    }

    /**
     * Create a new webhook subscription. The POST body is `{url, events}`; on
     * 201 the server resolves the call. Rejects with the server `error` on a
     * 400 (validation) — the {@see \Phlix\Console\Api\ApiError} carries it as
     * the exception message.
     *
     * @param string        $url    The webhook endpoint URL
     * @param list<string>  $events The event types to subscribe to
     * @return PromiseInterface<string>
     */
    public function createWebhook(string $url, array $events): PromiseInterface
    {
        return $this->api->send('POST', self::WEBHOOKS . '/subscriptions', [], [
            'url' => $url,
            'events' => $events,
        ])->then(static fn (array $resp): string => self::messageOr($resp, 'Webhook created'));
    }

    /**
     * Delete a webhook subscription. The server returns 204 No Content, so
     * this resolves null; rejects with the server `error` on 404.
     *
     * @return PromiseInterface<null>
     */
    public function deleteWebhook(string $id): PromiseInterface
    {
        return $this->api->send('DELETE', self::WEBHOOKS . '/subscriptions/' . rawurlencode($id))
            ->then(static fn (): null => null);
    }

    /** The fixed display stand-in for a write-only secret. */
    private const SECRET_MASK = '********';

    /**
     * The single display-mask primitive: replace every present, non-empty
     * value under $keys in a row with the {@see self::SECRET_MASK}
     * placeholder. Webhook `secret`, OIDC/GitHub `client_secret` and LDAP
     * `bind_pw` all ran byte-identical guards apart from the key name — one
     * mask, keyed by the field, replaces the four helpers (S-admin-22). The
     * server never returns real secrets on GET, but this keeps the intent
     * explicit at the client boundary for any future API change.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function maskKey(array $row, string ...$keys): array
    {
        foreach ($keys as $key) {
            if (array_key_exists($key, $row) && $row[$key] !== null && $row[$key] !== '') {
                $row[$key] = self::SECRET_MASK;
            }
        }

        return $row;
    }

    // ---- auth providers --------------------------------------------------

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

    // ---- watch history ---------------------------------------------------

    /**
     * Fetch recent watch-history rows across all users. Supports filtering by
     * userId; the server clamps limit to [1, 200] (default 50). The controller
     * returns an enveloped `{success: true, data: [...], count: N}` response;
     * {@see \Phlix\Console\Api\ApiClient::decode()} strips it, so the closure
     * receives the row list directly as `$body` (the count is discarded).
     *
     * @return PromiseInterface<list<WatchHistoryEntry>>
     */
    public function watchHistory(?string $userId = null, int $limit = 50): PromiseInterface
    {
        $query = ['limit' => $limit];
        if ($userId !== null) {
            $query['userId'] = $userId;
        }

        return $this->api->send('GET', '/api/v1/admin/watch-history', $query)
            ->then(static function (array $body): array {
                return self::mapList(
                    $body,
                    static fn (array $row): WatchHistoryEntry => WatchHistoryEntry::fromArray($row),
                );
            });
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
     * Read the Trakt link state BEFORE offering the disconnect below. The
     * server route `GET /api/v1/admin/services/trakt/status` (wired at
     * phlix-server/src/Server/Core/Application.php:1137 to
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
     * traktStatus(); render it before the irreversible disconnect below.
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

    /**
     * R-011 transport seam ([review phlix-console-admin-034]): server wire prose
     * rides FIRST — a non-empty `message` in the response is passed through as the
     * user-visible status. The curated `$curated` sentence is the EMPTY-MESSAGE
     * fallback only, never a replacement for what the server chose to say. Full
     * structured status+data arrives with the S-admin-21 sub-client split; until
     * then every success-prose site in this class that carries a curated fallback
     * sentence resolves through here.
     *
     * @param array<string, mixed> $resp
     */
    private static function messageOr(array $resp, string $curated): string
    {
        return Coerce::nstr($resp['message'] ?? null) ?? $curated;
    }

    /**
     * Disconnect the Trakt OAuth session (clear stored tokens). ⚠️ Tokens are
     * precious and were wiped on a previous plugin update — this action is
     * irreversible for the user. The server returns `{message}` on success.
     * Rejects with the server `error` on non-2xx.
     *
     * @return PromiseInterface<string>
     */
    public function disconnectTrakt(): PromiseInterface
    {
        return $this->api->send('POST', self::SERVICES . '/trakt/disconnect')
            ->then(static fn (array $body): string => self::messageOr($body, 'Trakt disconnected'));
    }

    /**
     * Disconnect the Last.fm session. The server returns `{message}` on success.
     * Rejects with the server `error` on non-2xx.
     *
     * @return PromiseInterface<string>
     */
    public function disconnectLastfm(): PromiseInterface
    {
        return $this->api->send('POST', self::SERVICES . '/lastfm/disconnect')
            ->then(static fn (array $body): string => self::messageOr($body, 'Last.fm disconnected'));
    }

    // ---- media metadata match --------------------------------------------

    /**
     * Apply a metadata match to a media item. Resolves with the updated item
     * and applied status; rejects with ApiError on failure.
     *
     * @param string $itemId The media item ID
     * @param string $tmdbId The TMDB ID to match against
     * @param string|null $type The type ('tv' or 'movie'), auto-derived if null
     *
     * @return PromiseInterface<array{item: array<string,mixed>, applied: array<string,mixed>}>
     */
    public function matchMetadata(string $itemId, string $tmdbId, ?string $type = null): PromiseInterface
    {
        $body = ['tmdb_id' => $tmdbId];
        if ($type !== null && ($type === 'tv' || $type === 'movie')) {
            $body['type'] = $type;
        }

        return $this->api->send('POST', self::MEDIA . '/' . rawurlencode($itemId) . '/match/apply', [], $body)
            ->then(static function (array $body): array {
                return [
                    'item' => Coerce::map($body['item'] ?? null),
                    'applied' => Coerce::map($body['applied'] ?? null),
                ];
            });
    }

    // ---- media posters ----------------------------------------------------

    /**
     * Fetch available alternate poster candidates for a media item.
     *
     * @param string $itemId The media item ID
     *
     * @return PromiseInterface<array{providers: list<array{provider: string, posters: list<array{url: string, url_original: string, width: int, height: int, language: string|null}>}>, current: string|null}>
     */
    public function alternatePosters(string $itemId): PromiseInterface
    {
        return $this->api->send('GET', self::MEDIA . '/' . rawurlencode($itemId) . '/posters')
            ->then(static function (array $body): array {
                return [
                    'providers' => self::mapList(
                        $body['providers'] ?? null,
                        self::posterProviderFromWire(...),
                    ),
                    'current' => is_string($body['current'] ?? null) ? $body['current'] : null,
                ];
            });
    }

    /**
     * Shape one `providers` row of the alternatePosters payload. Extracted as
     * a named method so {@see mapList}'s template binds from the docblock
     * return shape: two inline nested-closure factories over nested mapList
     * calls defeat PHPStan's template inference (the bare return types widen
     * `posters` to list<array> and the production phpstan leg goes red —
     * C1 review fix). First-class callables carry the declared shape.
     *
     * @param array<array-key, mixed> $provider
     *
     * @return array{provider: string, posters: list<array{url: string, url_original: string, width: int, height: int, language: string|null}>}
     */
    private static function posterProviderFromWire(array $provider): array
    {
        return [
            'provider' => Coerce::str($provider['provider'] ?? ''),
            'posters' => self::mapList(
                $provider['posters'] ?? null,
                self::posterCandidateFromWire(...),
            ),
        ];
    }

    /**
     * Shape one poster candidate of the alternatePosters payload.
     *
     * @param array<array-key, mixed> $poster
     *
     * @return array{url: string, url_original: string, width: int, height: int, language: string|null}
     */
    private static function posterCandidateFromWire(array $poster): array
    {
        return [
            'url' => Coerce::str($poster['url'] ?? ''),
            'url_original' => Coerce::str($poster['url_original'] ?? ''),
            'width' => Coerce::int($poster['width'] ?? 0),
            'height' => Coerce::int($poster['height'] ?? 0),
            'language' => is_string($poster['language'] ?? null) ? $poster['language'] : null,
        ];
    }

    /**
     * Set a poster URL on a media item. The URL must be among the known
     * poster candidates for the item (anti-SSRF validation).
     *
     * @param string $itemId The media item ID
     * @param string $posterUrl The poster URL to set
     *
     * @return PromiseInterface<array<string,mixed>> The updated media item
     */
    public function setPoster(string $itemId, string $posterUrl): PromiseInterface
    {
        return $this->api->send('PUT', self::MEDIA . '/' . rawurlencode($itemId) . '/poster', [], ['poster_url' => $posterUrl])
            ->then(static fn (array $body): array => Coerce::map($body['item'] ?? null));
    }

    /**
     * Set an alternate poster URL on a media item. Alias for setPoster.
     *
     * @param string $itemId The media item ID
     * @param string $posterUrl The poster URL to set
     *
     * @return PromiseInterface<bool> True on success
     */
    public function setAlternatePoster(string $itemId, string $posterUrl): PromiseInterface
    {
        return $this->setPoster($itemId, $posterUrl)->then(static fn ($result): bool => true);
    }

    /**
     * admin controllers that wrap failures in an `error()` helper emit
     * `{success:false, message:…}` with NO `error` key (DLNA, Remote Access,
     * Live TV), but {@see ApiClient::decode()} only reads `error`, so without this
     * the failure degrades to the generic "Request failed (HTTP …)". This prefers
     * `body['message']`, then `body['error']`, re-throwing a new {@see ApiError}
     * whose message is the friendly text. An {@see AuthError} (401) is let through
     * UNTOUCHED so the screen can route to a session expiry rather than a toast.
     */
    private static function reThrowFriendly(\Throwable $e): never
    {
        if ($e instanceof ApiError && !$e instanceof AuthError) {
            $message = $e->body['message'] ?? $e->body['error'] ?? null;
            if (is_string($message) && $message !== '') {
                throw new ApiError(Sanitize::untrustedForDisplay($message), $e->statusCode, $e->body, $e);
            }
        }

        throw $e;
    }

    /**
     * Map every array row of a loosely-typed list payload through $factory,
     * skipping any non-array entry. Returns a re-indexed `list<T>`.
     *
     * @template T
     * @param mixed                               $rows
     * @param \Closure(array<array-key,mixed>): T $factory
     * @return list<T>
     */
    private static function mapList(mixed $rows, \Closure $factory): array
    {
        if (!is_array($rows)) {
            return [];
        }

        $out = [];
        foreach ($rows as $row) {
            if (is_array($row)) {
                $out[] = $factory($row);
            }
        }

        return $out;
    }
}
