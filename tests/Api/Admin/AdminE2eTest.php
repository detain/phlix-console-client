<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Api\Admin;

use Phlix\Console\Api\Admin\AdminAuthProvidersClient;
use Phlix\Console\Api\Admin\AdminBackupsClient;
use Phlix\Console\Api\Admin\AdminClient;
use Phlix\Console\Api\Admin\AdminDashboardClient;
use Phlix\Console\Api\Admin\AdminDlnaClient;
use Phlix\Console\Api\Admin\AdminHubClient;
use Phlix\Console\Api\Admin\AdminLibrariesClient;
use Phlix\Console\Api\Admin\AdminLiveTvClient;
use Phlix\Console\Api\Admin\AdminMetricsClient;
use Phlix\Console\Api\Admin\AdminParentalClient;
use Phlix\Console\Api\Admin\AdminPluginsClient;
use Phlix\Console\Api\Admin\AdminRemoteAccessClient;
use Phlix\Console\Api\Admin\AdminServerSettingsClient;
use Phlix\Console\Api\Admin\AdminTranscodingClient;
use Phlix\Console\Api\Admin\AdminUserProfilesClient;
use Phlix\Console\Api\Admin\AdminUsersClient;
use Phlix\Console\Api\Admin\AdminWatchHistoryClient;
use Phlix\Console\Api\Admin\AdminWebhooksClient;
use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\ApiError;
use Phlix\Console\Api\AuthError;
use Phlix\Console\Api\BrowserTransport;
use Phlix\Console\Api\Dto\Admin\AcceleratorInfo;
use Phlix\Console\Api\Dto\Admin\AdminDashboard;
use Phlix\Console\Api\Dto\Admin\AdminUser;
use Phlix\Console\Api\Dto\Admin\AuthProviderState;
use Phlix\Console\Api\Dto\Admin\Backup;
use Phlix\Console\Api\Dto\Admin\DlnaServerStatus;
use Phlix\Console\Api\Dto\Admin\MetricsSnapshot;
use Phlix\Console\Api\Dto\Admin\Parental\AccessSchedule;
use Phlix\Console\Api\Dto\Admin\Plugin;
use Phlix\Console\Api\Dto\Admin\Profile;
use Phlix\Console\Api\Dto\Admin\RemoteAccessStatus;
use Phlix\Console\Api\Dto\Admin\ServerSetting;
use Phlix\Console\Api\Dto\Admin\ServerSettings;
use Phlix\Console\Api\Dto\Admin\TranscodingAccelerators;
use Phlix\Console\Api\Dto\Admin\Tuner;
use Phlix\Console\Api\Dto\Admin\WatchHistoryEntry;
use Phlix\Console\Api\Dto\Admin\WebhookSubscription;
use Phlix\Console\Api\Dto\Library;
use Phlix\Console\Config\TokenBundle;
use Phlix\Console\Tests\Support\PromiseHarness;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use React\Promise\PromiseInterface;

/**
 * End-to-end admin HTTP coverage [phlix-console-client__admin::S-cadmin-048;
 * findings console-admin-021, console-admin-037].
 *
 * Before this file the admin surface was never exercised over a real socket:
 * the per-rail unit suites dial through {@see \Phlix\Console\Tests\Api\FakeTransport}
 * (a scripted in-memory double), the route-manifest gate is textual
 * (md5-pinned tuples), and the CI smoke leg only ran the `bin --selftest`
 * wiring ladder against a stub that served exactly one path. A client that
 * mis-assembled an admin URL, mis-stripped an envelope, or lost the bearer
 * header could keep every one of those green.
 *
 * This suite closes the gap against the real client stack — {@see ApiClient}
 * over a real {@see BrowserTransport} over a real socket — talking to
 * `tests/stub/router.php`, which now serves the FULL admin route table read
 * live from the vendored manifest (the same 166 tuples the textual gate
 * pins). Two legs per the seat's acceptance:
 *
 *  - one representative round-trip per admin rail family: the request goes
 *    out over HTTP, the stub answers with the controller's real wire shape
 *    (envelopes included), and the DTO the rail returns is asserted field
 *    by field — 18 legs, one per client class in src/Api/Admin;
 *  - the 403 non-admin fixture leg on EVERY admin tuple (console-admin-037):
 *    a `user-token` bearer is refused with a plain ApiError(403) — not an
 *    AuthError, so the session-expiry ladder never fires on an
 *    authorization refusal — across the whole table, plus a 401 leg for the
 *    bearer-less request and a segment-exactness leg proving a {param}
 *    route never absorbs a deeper path.
 *
 * The stub server is spawned once for the class on an ephemeral port
 * (php -S, the same server the CI smoke job runs) and torn down after it;
 * if no port can be bound the whole class skips rather than reddens the
 * suite on a machine that forbids loopback listeners.
 */
final class AdminE2eTest extends TestCase
{
    use PromiseHarness;

    /** @var resource|null */
    private static $serverProcess = null;

    private static int $serverPort = 0;

    private static ?string $serverLogFile = null;

    public static function setUpBeforeClass(): void
    {
        $router = dirname(__DIR__, 2) . '/stub/router.php';
        if (!is_file($router)) {
            self::markTestSkipped("stub router missing at {$router}");
        }

        self::$serverLogFile = (string) tempnam(sys_get_temp_dir(), 'phlix-admin-e2e-');

        $port = random_int(20000, 59000);
        for ($attempt = 0; $attempt < 12; $attempt++, $port++) {
            if (self::portIsListening($port)) {
                continue; // something else owns it — next candidate
            }

            $process = @proc_open(
                [PHP_BINARY, '-S', '127.0.0.1:' . $port, $router],
                [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', self::$serverLogFile, 'a']],
                $pipes,
            );
            if (!is_resource($process)) {
                continue;
            }

            $deadline = microtime(true) + 5.0;
            while (microtime(true) < $deadline) {
                $status = proc_get_status($process);
                if (!$status['running']) {
                    break; // bind failed (port raced) — next candidate
                }
                if (self::portIsListening($port)) {
                    self::$serverProcess = $process;
                    self::$serverPort = $port;

                    return;
                }
                usleep(25000);
            }

            if ((proc_get_status($process))['running']) {
                proc_terminate($process, SIGKILL);
            }
            proc_close($process);
        }

        self::markTestSkipped('could not bind a local php -S stub for the admin e2e legs');
    }

    public static function tearDownAfterClass(): void
    {
        if (is_resource(self::$serverProcess)) {
            proc_terminate(self::$serverProcess, SIGTERM);
            proc_close(self::$serverProcess);
            self::$serverProcess = null;
        }
        if (self::$serverLogFile !== null && is_file(self::$serverLogFile)) {
            @unlink(self::$serverLogFile);
            self::$serverLogFile = null;
        }
    }

    // ---- one representative round-trip per admin rail family -----------

    public function testLibrariesRailRoundTripsTheSelftestPath(): void
    {
        // The exact path the CI smoke rung dials — now with real rows the
        // real client stack maps.
        $libraries = $this->settle((new AdminLibrariesClient($this->api('admin-token')))->libraries());

        self::assertContainsOnlyInstancesOf(Library::class, $libraries);
        self::assertCount(2, $libraries);
        self::assertSame('Movies', $libraries[0]->name);
        self::assertSame(42, $libraries[0]->itemCount);
    }

    public function testUsersRailRoundTripsTheAdminUserList(): void
    {
        $users = $this->settle((new AdminUsersClient($this->api('admin-token')))->users());

        self::assertContainsOnlyInstancesOf(AdminUser::class, $users);
        self::assertCount(2, $users);
        self::assertSame('bob', $users[0]->username);
        self::assertTrue($users[0]->isAdmin);
        self::assertSame('pending', $users[1]->status);
    }

    public function testUserProfilesRailRoundTripsThroughAParamRoute(): void
    {
        // The {userId} template must resolve over the wire, not just on paper.
        $profiles = $this->settle((new AdminUserProfilesClient($this->api('admin-token')))->userProfiles('u-1'));

        self::assertContainsOnlyInstancesOf(Profile::class, $profiles);
        self::assertCount(2, $profiles);
        self::assertSame('Owner', $profiles[0]->name);
        self::assertSame('PG', $profiles[1]->contentRating);
    }

    public function testBackupsRailRoundTripsTheEnvelopedList(): void
    {
        $backups = $this->settle((new AdminBackupsClient($this->api('admin-token')))->backups());

        self::assertContainsOnlyInstancesOf(Backup::class, $backups);
        self::assertCount(1, $backups);
        self::assertSame('nightly', $backups[0]->label);
        self::assertSame(2048, $backups[0]->sizeBytes);
    }

    public function testAuthProvidersRailRoundTripsTheTopLevelList(): void
    {
        $providers = $this->settle((new AdminAuthProvidersClient($this->api('admin-token')))->listAuthProviders());

        self::assertContainsOnlyInstancesOf(AuthProviderState::class, $providers);
        self::assertCount(2, $providers);
        self::assertSame('github', $providers[0]->name);
        self::assertTrue($providers[0]->live);
        self::assertFalse($providers[1]->enabled);
    }

    public function testServerControlRailRoundTripsTheFilesystemBrowse(): void
    {
        // [S-cononce-022] the services status rails this leg used to drive
        // (traktStatus) were pruned with zero non-test callers; the root
        // client's surviving rail is the filesystem browse.
        $rows = $this->settle((new AdminClient($this->api('admin-token')))->browseFilesystem('/srv/media'));

        self::assertIsArray($rows);
        self::assertCount(2, $rows);
        self::assertSame('movies', $rows[0]['name']);
        self::assertSame('dir', $rows[0]['type'], 'a dir-only wire row keeps the dir posture');
        self::assertSame('file', $rows[1]['type'], 'the server type rides through');
        self::assertSame(1234567, $rows[1]['size']);
    }

    public function testDashboardRailRoundTripsAllFiveFanOutLegs(): void
    {
        $dashboard = $this->settle((new AdminDashboardClient($this->api('admin-token')))->dashboard());

        self::assertInstanceOf(AdminDashboard::class, $dashboard);
        self::assertSame([], $dashboard->unavailable, 'a healthy fan-out marks no panel unavailable');
        self::assertSame('joe', $dashboard->nowPlaying[0]->username);
        self::assertSame(12, $dashboard->topUsers[0]->playCount);
        self::assertSame('Heat', $dashboard->topMedia[0]->title);
        self::assertSame(1000, $dashboard->storage->movieBytes);
        self::assertSame('login', $dashboard->activity[0]->eventType);
    }

    public function testDlnaRailRoundTripsTheUnenvelopedStatus(): void
    {
        $status = $this->settle((new AdminDlnaClient($this->api('admin-token')))->dlnaStatus());

        self::assertInstanceOf(DlnaServerStatus::class, $status);
        self::assertTrue($status->enabled);
        self::assertTrue($status->running);
        self::assertSame(1900, $status->port);
    }

    public function testLiveTvRailRoundTripsTheNamedKeyTunersList(): void
    {
        $tuners = $this->settle((new AdminLiveTvClient($this->api('admin-token')))->liveTvTuners());

        self::assertContainsOnlyInstancesOf(Tuner::class, $tuners);
        self::assertCount(2, $tuners);
        self::assertSame('Living Room', $tuners[0]->name);
        self::assertTrue($tuners[0]->enabled);
        self::assertFalse($tuners[1]->enabled);
    }

    public function testMetricsRailRoundTripsTheSnapshotEnvelope(): void
    {
        $snapshot = $this->settle((new AdminMetricsClient($this->api('admin-token')))->metricsSnapshot());

        self::assertInstanceOf(MetricsSnapshot::class, $snapshot);
        self::assertSame(7, $snapshot->activeConnections);
        self::assertSame(12.5, $snapshot->bytesInPerSec);
        self::assertSame(40.0, $snapshot->p95Ms);
    }

    public function testParentalRailRoundTripsThroughItsProfileTwins(): void
    {
        // The parental rail dials /api/v1/profiles/... twins, not the admin
        // group — the stub serves them for any valid bearer.
        $schedules = $this->settle((new AdminParentalClient($this->api('admin-token')))->profileSchedules('p-1'));

        self::assertContainsOnlyInstancesOf(AccessSchedule::class, $schedules);
        self::assertCount(1, $schedules);
        self::assertSame('Weekday Evenings', $schedules[0]->name);
        self::assertTrue($schedules[0]->isActive);
    }

    public function testPluginsRailRoundTripsTheTopLevelList(): void
    {
        $plugins = $this->settle((new AdminPluginsClient($this->api('admin-token')))->plugins());

        self::assertContainsOnlyInstancesOf(Plugin::class, $plugins);
        self::assertCount(2, $plugins);
        self::assertSame('trakt', $plugins[0]->name);
        self::assertTrue($plugins[0]->enabled);
    }

    public function testRemoteAccessRailRoundTripsTheFourLegFanOut(): void
    {
        $status = $this->settle((new AdminRemoteAccessClient($this->api('admin-token')))->remoteStatus());

        self::assertInstanceOf(RemoteAccessStatus::class, $status);
        self::assertTrue($status->hub->paired);
        self::assertTrue($status->subdomain->claimed);
        self::assertTrue($status->relay->connected);
        self::assertTrue($status->portForward->enabled);
        self::assertSame(18096, $status->portForward->externalPort);
    }

    public function testHubRailRoundTripsARealPairMutation(): void
    {
        $claim = $this->settle((new AdminHubClient($this->api('admin-token')))->hubPair('https://hub.example', 'e2e-server'));

        self::assertIsArray($claim);
        self::assertSame(['claimCode' => '492-117', 'claimId' => 'cl-1', 'expiresIn' => 300], $claim);
    }

    public function testServerSettingsRailRoundTripsTheEnvelopedSettings(): void
    {
        $settings = $this->settle((new AdminServerSettingsClient($this->api('admin-token')))->serverSettings());

        self::assertInstanceOf(ServerSettings::class, $settings);
        self::assertCount(3, $settings->settings);
    }

    public function testTranscodingRailRoundTripsTheAcceleratorList(): void
    {
        $accelerators = $this->settle((new AdminTranscodingClient($this->api('admin-token')))->transcodingAccelerators());

        self::assertInstanceOf(TranscodingAccelerators::class, $accelerators);
        self::assertSame('8.0.1', $accelerators->ffmpegVersion);
        self::assertContainsOnlyInstancesOf(AcceleratorInfo::class, $accelerators->accelerators);
        self::assertCount(2, $accelerators->accelerators);
        self::assertTrue($accelerators->accelerators[0]->isHardware);
    }

    public function testWatchHistoryRailRoundTripsTheEnvelopedRows(): void
    {
        $entries = $this->settle((new AdminWatchHistoryClient($this->api('admin-token')))->watchHistory());

        self::assertContainsOnlyInstancesOf(WatchHistoryEntry::class, $entries);
        self::assertCount(1, $entries);
        self::assertSame('Heat', $entries[0]->mediaName);
        self::assertSame('joe', $entries[0]->username);
    }

    public function testWebhooksRailRoundTripsAndMasksTheWireSecret(): void
    {
        $rows = $this->settle((new AdminWebhooksClient($this->api('admin-token')))->webhooks());

        self::assertContainsOnlyInstancesOf(WebhookSubscription::class, $rows);
        self::assertCount(1, $rows);
        self::assertSame('https://hook.example/ep', $rows[0]->url);
        self::assertTrue($rows[0]->active);
        // The mask belt is part of the real stack: the plain secret the stub
        // put on the wire must never survive into the DTO.
        self::assertSame(ServerSetting::MASK, $rows[0]->secret);
    }

    // ---- the authorization legs [finding console-admin-037] ------------

    /**
     * Every admin tuple in the vendored manifest — the same table the
     * textual route gate pins, now driven over a socket.
     *
     * @return iterable<string, array{0: string, 1: string}>
     */
    public static function adminRouteTable(): iterable
    {
        $decoded = json_decode(
            (string) file_get_contents(dirname(__DIR__, 2) . '/fixtures/server-route-manifest.json'),
            true,
        );
        self::assertIsArray($decoded);
        $routes = $decoded['routes'] ?? null;
        self::assertIsArray($routes);

        foreach ($routes as $tuple) {
            if (!is_array($tuple) || count($tuple) < 2 || !is_string($tuple[0]) || !is_string($tuple[1])) {
                continue;
            }

            if (str_starts_with($tuple[1], '/api/v1/admin/')) {
                yield $tuple[0] . ' ' . $tuple[1] => [$tuple[0], $tuple[1]];
            }
        }
    }

    #[DataProvider('adminRouteTable')]
    public function testEveryAdminRouteRefusesTheNonAdminBearer(string $method, string $template): void
    {
        // The 403 non-admin fixture leg per admin route (86 of these tuples
        // are mutating). An authorization refusal must surface as a plain
        // ApiError(403) — never an AuthError, which would drag the session
        // through the 401 expiry/refresh ladder for a permission answer.
        $error = $this->hAwait($this->api('user-token')->send($method, self::concretise($template)), 10.0);

        self::assertInstanceOf(ApiError::class, $error, "{$method} {$template} must refuse the non-admin bearer");
        self::assertNotInstanceOf(AuthError::class, $error, 'a 403 is not a session-expiry signal');
        self::assertSame(403, $error->statusCode);
    }

    public function testAdminRoutesRefuseTheBearerlessRequest(): void
    {
        $error = $this->hAwait($this->api(null)->send('GET', '/api/v1/admin/users'), 10.0);

        self::assertInstanceOf(AuthError::class, $error, 'no bearer is an authentication failure, not an authorization one');
        self::assertSame(401, $error->statusCode);
    }

    public function testAdminRoutesMatchSegmentExactlyNotByPrefix(): void
    {
        // /users/{id} must never absorb a deeper path — the stub's 404 arm
        // keeps a prefix-matching router from masquerading as the server.
        $error = $this->hAwait($this->api('admin-token')->send('GET', '/api/v1/admin/users/e2e-1/extra'), 10.0);

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame(404, $error->statusCode);
    }

    // ---- harness --------------------------------------------------------

    private static function portIsListening(int $port): bool
    {
        $socket = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);
        if (is_resource($socket)) {
            fclose($socket);

            return true;
        }

        return false;
    }

    /** Concrete path for a manifest template: every {param} becomes e2e-1. */
    private static function concretise(string $template): string
    {
        return (string) preg_replace('/\{[^}]+\}/', 'e2e-1', $template);
    }

    /** A real client stack against the stub: ApiClient over BrowserTransport. */
    private function api(?string $accessToken): ApiClient
    {
        $api = new ApiClient('http://127.0.0.1:' . self::$serverPort, new BrowserTransport());
        if ($accessToken !== null) {
            $api->setToken(new TokenBundle($accessToken, 'refresh-e2e', 'Bearer', time() + 3600));
        }

        return $api;
    }

    /** Await a rail leg, rethrowing any rejection so the leg fails loudly. */
    private function settle(PromiseInterface $promise): mixed
    {
        $result = $this->hAwait($promise, 10.0);
        if ($result instanceof \Throwable) {
            throw $result;
        }

        self::assertNotNull($result, 'the e2e leg must settle with a payload');

        return $result;
    }
}
