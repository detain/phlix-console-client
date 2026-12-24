<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Api\Admin;

use Phlix\Console\Api\ApiClient;

/**
 * The construction seam for the admin rail clients [finding console-admin-042].
 *
 * Every admin screen used to hand-spell `new <Domain>Client($this->api)` over
 * the shared {@see ApiClient}, so the admin surfaces had no place to carry a
 * per-request deadline default: a stalled admin request stayed unresolved until
 * the loop-level watchdog ended the spinner. This factory is that place — the
 * deadline is configured once here (or per client with
 * {@see ApiClient::setDeadline()}) and every rail built through it inherits
 * the same budget.
 *
 * The factory is deliberately STATELESS and configures the App's live
 * {@see ApiClient} IN PLACE rather than deriving a copy: a copy would carry
 * its own token slot, and a 401 refresh landing on one instance would leave
 * the other dialling with an already-rotated bearer — the estate's refresh
 * coalescing ([S-api-17] ledger, generation guards) is built around the one
 * shared client. Minting a rail client per screen open stays as cheap as the
 * old constructor call and keeps the "the App holds no AdminClient field"
 * rule the per-domain clients document.
 */
final class AdminClientFactory
{
    /**
     * The default per-request budget (seconds) for an admin rail. It is the
     * transport header timeout ({@see \Phlix\Console\Api\BrowserTransport}
     * default, 15s) plus the 401 refresh-and-retry leg the admin seam can
     * take, so a healthy request — even one that has to refresh its token and
     * go round again — is never cut short by the deadline; only a stalled
     * server is. Configurable per process with
     * {@see ENV_DEADLINE_SECONDS} (env beats the parameter, house doctrine) or
     * per client with {@see ApiClient::setDeadline()}.
     */
    public const DEFAULT_DEADLINE_SECONDS = 30.0;

    /**
     * Environment variable overriding {@see DEFAULT_DEADLINE_SECONDS} — set it
     * to `0` (or any non-positive value) to place no client-side bound at all.
     */
    public const ENV_DEADLINE_SECONDS = 'PHLIX_ADMIN_DEADLINE_SECONDS';

    /**
     * The deadline default this factory builds with: the env override when set
     * and numeric, else {@see DEFAULT_DEADLINE_SECONDS}. A non-numeric value is
     * ignored rather than guessed at — a malformed budget must not silently
     * become an unbounded one or a zero one.
     */
    public static function deadlineSeconds(): float
    {
        $env = getenv(self::ENV_DEADLINE_SECONDS);
        if ($env !== false && $env !== '' && is_numeric($env)) {
            return (float) $env;
        }

        return self::DEFAULT_DEADLINE_SECONDS;
    }

    /**
     * The ApiClient every admin rail dials through: the App's shared client,
     * configured in place with this factory's deadline default. Idempotent —
     * a client that already carries a budget keeps it. An explicit
     * $deadlineSeconds always replaces the budget (pass 0.0 for unbounded).
     *
     * @param ?float $deadlineSeconds null takes {@see deadlineSeconds()}
     */
    public static function api(ApiClient $api, ?float $deadlineSeconds = null): ApiClient
    {
        if ($deadlineSeconds !== null) {
            $api->setDeadline($deadlineSeconds);

            return $api;
        }

        if ($api->deadline() === null) {
            $api->setDeadline(self::deadlineSeconds());
        }

        return $api;
    }

    public static function client(ApiClient $api): AdminClient
    {
        return new AdminClient(self::api($api));
    }

    public static function authProviders(ApiClient $api): AdminAuthProvidersClient
    {
        return new AdminAuthProvidersClient(self::api($api));
    }

    public static function backups(ApiClient $api): AdminBackupsClient
    {
        return new AdminBackupsClient(self::api($api));
    }

    public static function dashboard(ApiClient $api): AdminDashboardClient
    {
        return new AdminDashboardClient(self::api($api));
    }

    public static function dlna(ApiClient $api): AdminDlnaClient
    {
        return new AdminDlnaClient(self::api($api));
    }

    public static function hub(ApiClient $api): AdminHubClient
    {
        return new AdminHubClient(self::api($api));
    }

    public static function libraries(ApiClient $api): AdminLibrariesClient
    {
        return new AdminLibrariesClient(self::api($api));
    }

    public static function liveTv(ApiClient $api): AdminLiveTvClient
    {
        return new AdminLiveTvClient(self::api($api));
    }

    public static function metrics(ApiClient $api): AdminMetricsClient
    {
        return new AdminMetricsClient(self::api($api));
    }

    public static function parental(ApiClient $api): AdminParentalClient
    {
        return new AdminParentalClient(self::api($api));
    }

    public static function plugins(ApiClient $api): AdminPluginsClient
    {
        return new AdminPluginsClient(self::api($api));
    }

    public static function remoteAccess(ApiClient $api): AdminRemoteAccessClient
    {
        return new AdminRemoteAccessClient(self::api($api));
    }

    public static function serverSettings(ApiClient $api): AdminServerSettingsClient
    {
        return new AdminServerSettingsClient(self::api($api));
    }

    public static function transcoding(ApiClient $api): AdminTranscodingClient
    {
        return new AdminTranscodingClient(self::api($api));
    }

    public static function userProfiles(ApiClient $api): AdminUserProfilesClient
    {
        return new AdminUserProfilesClient(self::api($api));
    }

    public static function users(ApiClient $api): AdminUsersClient
    {
        return new AdminUsersClient(self::api($api));
    }

    public static function watchHistory(ApiClient $api): AdminWatchHistoryClient
    {
        return new AdminWatchHistoryClient(self::api($api));
    }

    public static function webhooks(ApiClient $api): AdminWebhooksClient
    {
        return new AdminWebhooksClient(self::api($api));
    }
}
