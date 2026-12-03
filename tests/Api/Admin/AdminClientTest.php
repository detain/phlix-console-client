<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Api\Admin;

use Phlix\Console\Api\Admin\AdminClient;
use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\ApiError;
use Phlix\Console\Api\Dto\Admin\AuthProviderState;
use Phlix\Console\Api\Dto\Admin\AdminDashboard;
use Phlix\Console\Api\Dto\Admin\AdminUser;
use Phlix\Console\Api\Dto\Admin\Backup;
use Phlix\Console\Api\Dto\Admin\BackupSchedule;
use Phlix\Console\Api\Dto\Admin\Channel;
use Phlix\Console\Api\Dto\Admin\ConnectionStat;
use Phlix\Console\Api\Dto\Admin\Parental\AccessSchedule;
use Phlix\Console\Api\Dto\Admin\Parental\ProfileStreamLimit;
use Phlix\Console\Api\Dto\Admin\Parental\ProfileTag;
use Phlix\Console\Api\Dto\Admin\DlnaServerStatus;
use Phlix\Console\Api\Dto\Admin\DuplicateGroup;
use Phlix\Console\Api\Dto\Admin\GuideProgram;
use Phlix\Console\Api\Dto\Admin\LogFile;
use Phlix\Console\Api\Dto\Admin\LogTail;
use Phlix\Console\Api\Dto\Admin\MetricBucket;
use Phlix\Console\Api\Dto\Admin\MetricsSnapshot;
use Phlix\Console\Api\Dto\Admin\Plugin;
use Phlix\Console\Api\Dto\Admin\PluginCatalogResult;
use Phlix\Console\Api\Dto\Admin\PluginDetail;
use Phlix\Console\Api\Dto\Admin\PortForwardCandidate;
use Phlix\Console\Api\Dto\Admin\Profile;
use Phlix\Console\Api\Dto\Admin\Recording;
use Phlix\Console\Api\Dto\Admin\RemoteAccessStatus;
use Phlix\Console\Api\Dto\Admin\RouteStat;
use Phlix\Console\Api\Dto\Admin\SeriesRule;
use Phlix\Console\Api\Dto\Admin\ServerSettings;
use Phlix\Console\Api\Dto\Admin\Tuner;
use Phlix\Console\Api\Dto\Admin\WatchHistoryEntry;
use Phlix\Console\Api\Dto\Admin\WebhookSubscription;
use Phlix\Console\Config\TokenBundle;
use Phlix\Console\Msg\AdminFilesystemLoadedMsg;
use Phlix\Console\Tests\Api\FakeTransport;
use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use React\Promise\PromiseInterface;

final class AdminClientTest extends TestCase
{
    private const BASE = 'https://srv.example';

    /** Wrap a `data` payload in the server's `{success, data, count}` envelope. */
    private function envelope(mixed $data): array
    {
        return ['success' => true, 'data' => $data, 'count' => is_array($data) ? count($data) : 1];
    }

    /**
     * A transport scripted with all five dashboard envelopes, in the order the
     * client fires them (now-playing, top-users, top-media, storage, activity).
     */
    private function dashboardTransport(): FakeTransport
    {
        return (new FakeTransport())
            ->json(200, $this->envelope([
                ['stream_id' => 'st-1', 'username' => 'joe', 'media_title' => 'Heat', 'progress_percent' => 42.0],
            ]))
            ->json(200, $this->envelope([
                ['user_id' => 'u-1', 'username' => 'joe', 'play_count' => 12],
            ]))
            ->json(200, $this->envelope([
                ['media_item_id' => 'm-1', 'title' => 'Heat', 'play_count' => 7],
            ]))
            ->json(200, $this->envelope([
                'movie_bytes' => 1000, 'series_bytes' => 2000, 'music_bytes' => 300,
                'photo_bytes' => 40, 'transcode_cache_bytes' => 5,
            ]))
            ->json(200, $this->envelope([
                ['id' => 'a-1', 'event_type' => 'login', 'username' => 'joe', 'occurred_at' => '2026-06-26 12:00:00'],
            ]));
    }

    private function clientWith(FakeTransport $transport): AdminClient
    {
        $api = new ApiClient(self::BASE, $transport);
        $api->setToken(new TokenBundle('access-1', 'refresh-1', 'Bearer', time() + 3600));

        return new AdminClient($api);
    }

    public function testDashboardFansOutToAllFiveEndpoints(): void
    {
        $transport = $this->dashboardTransport();

        $dashboard = $this->await($this->clientWith($transport)->dashboard());

        self::assertInstanceOf(AdminDashboard::class, $dashboard);
        self::assertSame(5, $transport->requestCount(), 'all five panels are fetched');

        $urls = array_map(static fn (array $r): string => $r['url'], $transport->requests);
        self::assertStringContainsString('/api/v1/admin/dashboard/now-playing', $urls[0]);
        self::assertStringContainsString('/api/v1/admin/dashboard/top-users', $urls[1]);
        self::assertStringContainsString('limit=10', $urls[1]);
        self::assertStringContainsString('days=30', $urls[1]);
        self::assertStringContainsString('/api/v1/admin/dashboard/top-media', $urls[2]);
        self::assertStringContainsString('/api/v1/admin/dashboard/storage', $urls[3]);
        self::assertStringContainsString('/api/v1/admin/dashboard/activity', $urls[4]);
        self::assertStringContainsString('limit=20', $urls[4]);
    }

    public function testDashboardExtractsAndMapsEachPanelsData(): void
    {
        $dashboard = $this->await($this->clientWith($this->dashboardTransport())->dashboard());

        self::assertInstanceOf(AdminDashboard::class, $dashboard);
        self::assertCount(1, $dashboard->nowPlaying);
        self::assertSame('joe', $dashboard->nowPlaying[0]->username);
        self::assertSame('Heat', $dashboard->nowPlaying[0]->mediaTitle);
        self::assertCount(1, $dashboard->topUsers);
        self::assertSame(12, $dashboard->topUsers[0]->playCount);
        self::assertCount(1, $dashboard->topMedia);
        self::assertSame('Heat', $dashboard->topMedia[0]->title);
        self::assertSame(1000, $dashboard->storage->movieBytes);
        self::assertSame(3345, $dashboard->storage->totalBytes());
        self::assertCount(1, $dashboard->activity);
        self::assertSame('login', $dashboard->activity[0]->eventType);
    }

    public function testDashboardAttachesTheBearerToken(): void
    {
        $transport = $this->dashboardTransport();

        $this->await($this->clientWith($transport)->dashboard());

        self::assertSame('Bearer access-1', $transport->requestAt(0)['headers']['Authorization'] ?? null);
    }

    public function testDashboardToleratesEmptyPayloads(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->envelope([]))
            ->json(200, $this->envelope([]))
            ->json(200, $this->envelope([]))
            ->json(200, $this->envelope([]))
            ->json(200, $this->envelope([]));

        $dashboard = $this->await($this->clientWith($transport)->dashboard());

        self::assertInstanceOf(AdminDashboard::class, $dashboard);
        self::assertSame([], $dashboard->nowPlaying);
        self::assertSame(0, $dashboard->storage->movieBytes);
    }

    public function testDashboardRejectsWhenAnyLegFails(): void
    {
        // The storage leg (4th) is a 500; all() rejects the whole fan-out.
        $transport = (new FakeTransport())
            ->json(200, $this->envelope([]))
            ->json(200, $this->envelope([]))
            ->json(200, $this->envelope([]))
            ->json(500, ['error' => 'boom'])
            ->json(200, $this->envelope([]));

        $error = $this->awaitError($this->clientWith($transport)->dashboard());

        self::assertInstanceOf(ApiError::class, $error);
    }

    // ---- logs ----------------------------------------------------------

    public function testLogFilesMapsTheFileList(): void
    {
        $transport = (new FakeTransport())->json(200, [
            'files' => [
                ['name' => 'app.log', 'size' => 4096, 'modified_at' => '2026-06-26T12:00:00-04:00'],
                ['name' => 'error.log', 'size' => 128, 'modified_at' => '2026-06-25T09:00:00-04:00'],
            ],
        ]);

        $files = $this->await($this->clientWith($transport)->logFiles());

        self::assertContainsOnlyInstancesOf(LogFile::class, $files);
        self::assertCount(2, $files);
        self::assertSame('app.log', $files[0]->name);
        self::assertSame(4096, $files[0]->size);
        self::assertStringContainsString('/api/v1/admin/logs', $transport->requestAt(0)['url']);
    }

    public function testLogFilesToleratesAMissingFilesKey(): void
    {
        $transport = (new FakeTransport())->json(200, []);

        $files = $this->await($this->clientWith($transport)->logFiles());

        self::assertSame([], $files);
    }

    public function testLogFilesSkipsNonArrayRows(): void
    {
        $transport = (new FakeTransport())->json(200, [
            'files' => [['name' => 'app.log'], 'not-an-array', 99],
        ]);

        $files = $this->await($this->clientWith($transport)->logFiles());

        self::assertCount(1, $files);
        self::assertSame('app.log', $files[0]->name);
    }

    public function testLogFilesIgnoresAnEnvelopeDataKey(): void
    {
        // Guard against regressing to a dashboard-style `{success, data:{files}}`
        // read: LogController is top-level, so a `data` wrapper must NOT be read.
        $transport = (new FakeTransport())->json(200, [
            'data' => ['files' => [['name' => 'ghost.log']]],
        ]);

        $files = $this->await($this->clientWith($transport)->logFiles());

        self::assertSame([], $files, 'log files are read top-level, not from data');
    }

    public function testTailLogTailsASingleFileWithQuery(): void
    {
        $transport = (new FakeTransport())->json(200, [
            'file' => 'app.log',
            'lines' => ['hello', 'world'],
            'truncated' => true,
        ]);

        $tail = $this->await($this->clientWith($transport)->tailLog('app.log', 200));

        self::assertInstanceOf(LogTail::class, $tail);
        self::assertSame('app.log', $tail->file);
        self::assertSame(['hello', 'world'], $tail->lines);
        self::assertTrue($tail->truncated);

        $url = $transport->requestAt(0)['url'];
        self::assertStringContainsString('/api/v1/admin/logs/tail', $url);
        self::assertStringContainsString('file=app.log', $url);
        self::assertStringContainsString('lines=200', $url);
    }

    public function testTailAllLogsMergesEveryFile(): void
    {
        $transport = (new FakeTransport())->json(200, [
            'files' => ['app.log', 'error.log'],
            'lines' => ['app.log    hi', 'error.log  boom'],
            'truncated' => false,
        ]);

        $tail = $this->await($this->clientWith($transport)->tailAllLogs(50));

        self::assertInstanceOf(LogTail::class, $tail);
        self::assertNull($tail->file);
        self::assertSame(['app.log', 'error.log'], $tail->files);
        self::assertCount(2, $tail->lines);

        $url = $transport->requestAt(0)['url'];
        self::assertStringContainsString('/api/v1/admin/logs/tail-all', $url);
        self::assertStringContainsString('lines=50', $url);
    }

    public function testTailLogAttachesTheBearerToken(): void
    {
        $transport = (new FakeTransport())->json(200, [
            'file' => 'app.log', 'lines' => [], 'truncated' => false,
        ]);

        $this->await($this->clientWith($transport)->tailLog('app.log', 200));

        self::assertSame('Bearer access-1', $transport->requestAt(0)['headers']['Authorization'] ?? null);
    }

    public function testTailLogRejectsOnAServerError(): void
    {
        $transport = (new FakeTransport())->json(404, ['error' => 'Log file not found']);

        $error = $this->awaitError($this->clientWith($transport)->tailLog('missing.log', 200));

        self::assertInstanceOf(ApiError::class, $error);
    }

    // ---- users ---------------------------------------------------------

    public function testUsersMapsTheUserList(): void
    {
        // The real AdminUserController returns the list at the TOP LEVEL, with NO
        // {success, data} envelope (envelopes are per-controller).
        $transport = (new FakeTransport())->json(200, [
            'users' => [
                ['id' => 'u-1', 'username' => 'bob', 'email' => 'bob@x', 'is_admin' => 1, 'status' => 'active', 'last_login' => '2026-06-26'],
                ['id' => 'u-2', 'username' => 'amy', 'email' => 'amy@x', 'is_admin' => 0, 'status' => 'pending'],
            ],
        ]);

        $users = $this->await($this->clientWith($transport)->users());

        self::assertContainsOnlyInstancesOf(AdminUser::class, $users);
        self::assertCount(2, $users);
        self::assertSame('bob', $users[0]->username);
        self::assertTrue($users[0]->isAdmin);
        self::assertSame('pending', $users[1]->status);
        self::assertStringContainsString('/api/v1/admin/users', $transport->requestAt(0)['url']);
        // No status query when none is requested.
        self::assertStringNotContainsString('status=', $transport->requestAt(0)['url']);
    }

    public function testUsersAppliesTheStatusFilterQuery(): void
    {
        $transport = (new FakeTransport())->json(200, ['users' => []]);

        $this->await($this->clientWith($transport)->users('pending'));

        self::assertStringContainsString('status=pending', $transport->requestAt(0)['url']);
    }

    public function testUsersToleratesAMissingUsersKey(): void
    {
        $transport = (new FakeTransport())->json(200, []);

        $users = $this->await($this->clientWith($transport)->users());

        self::assertSame([], $users);
    }

    public function testUsersIgnoresAnEnvelopeDataKey(): void
    {
        // Guard against regressing to the dashboard-style `{success, data:{users}}`
        // read: the real users endpoint is top-level, so a `data` wrapper must NOT
        // be where the list is found.
        $transport = (new FakeTransport())->json(200, [
            'data' => ['users' => [['id' => 'u-9', 'username' => 'ghost']]],
        ]);

        $users = $this->await($this->clientWith($transport)->users());

        self::assertSame([], $users, 'the list is read top-level, not from data');
    }

    public function testUsersSkipsNonArrayRows(): void
    {
        $transport = (new FakeTransport())->json(200, [
            'users' => [['id' => 'u-1', 'username' => 'bob'], 'nope', 7],
        ]);

        $users = $this->await($this->clientWith($transport)->users());

        self::assertCount(1, $users);
        self::assertSame('bob', $users[0]->username);
    }

    public function testApproveUserPostsAndResolvesTheMessage(): void
    {
        $transport = (new FakeTransport())->json(200, ['message' => 'User approved successfully']);

        $message = $this->await($this->clientWith($transport)->approveUser('u-1'));

        self::assertSame('User approved successfully', $message);
        self::assertSame('POST', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/admin/users/u-1/approve', $transport->requestAt(0)['url']);
    }

    public function testDisableUserResolvesTheMessage(): void
    {
        $transport = (new FakeTransport())->json(200, ['message' => 'User disabled successfully']);

        $message = $this->await($this->clientWith($transport)->disableUser('u-1'));

        self::assertSame('User disabled successfully', $message);
        self::assertStringContainsString('/api/v1/admin/users/u-1/disable', $transport->requestAt(0)['url']);
    }

    public function testRejectUserResolvesTheMessage(): void
    {
        $transport = (new FakeTransport())->json(200, ['message' => 'User rejected successfully']);

        $message = $this->await($this->clientWith($transport)->rejectUser('u-1'));

        self::assertSame('User rejected successfully', $message);
        self::assertStringContainsString('/api/v1/admin/users/u-1/reject', $transport->requestAt(0)['url']);
    }

    public function testDeleteUserSendsADeleteAndResolvesTheMessage(): void
    {
        $transport = (new FakeTransport())->json(200, ['message' => 'User deleted successfully']);

        $message = $this->await($this->clientWith($transport)->deleteUser('u-1'));

        self::assertSame('User deleted successfully', $message);
        self::assertSame('DELETE', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/admin/users/u-1', $transport->requestAt(0)['url']);
    }

    public function testSetUserAdminSendsTheBoolFlagInTheBody(): void
    {
        $transport = (new FakeTransport())->json(200, ['message' => 'User admin status updated successfully']);

        $message = $this->await($this->clientWith($transport)->setUserAdmin('u-1', true));

        self::assertSame('User admin status updated successfully', $message);
        self::assertStringContainsString('/api/v1/admin/users/u-1/set-admin', $transport->requestAt(0)['url']);
        /** @var array<string,mixed> $body */
        $body = json_decode($transport->requestAt(0)['body'], true);
        self::assertTrue($body['is_admin']);
    }

    public function testResetUserPasswordResolvesTheNewPassword(): void
    {
        $transport = (new FakeTransport())->json(200, [
            'message' => 'Password reset successfully',
            'new_password' => 'Hunter2!xyz',
        ]);

        $password = $this->await($this->clientWith($transport)->resetUserPassword('u-1'));

        self::assertSame('Hunter2!xyz', $password);
        self::assertStringContainsString('/api/v1/admin/users/u-1/reset-password', $transport->requestAt(0)['url']);
    }

    public function testAUserActionRejectsWithTheServerErrorOnA400(): void
    {
        $transport = (new FakeTransport())->json(400, ['error' => 'Cannot disable the last admin']);

        $error = $this->awaitError($this->clientWith($transport)->disableUser('u-1'));

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame('Cannot disable the last admin', $error->getMessage());
    }

    public function testAUserActionRejectsWithTheServerErrorOnA404(): void
    {
        $transport = (new FakeTransport())->json(404, ['error' => 'User not found']);

        $error = $this->awaitError($this->clientWith($transport)->approveUser('missing'));

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame('User not found', $error->getMessage());
    }

    public function testCreateUserPostsTheFullBodyAndResolvesTheMessage(): void
    {
        $transport = (new FakeTransport())->json(201, ['user_id' => 'u-9', 'message' => 'User created successfully']);

        $message = $this->await($this->clientWith($transport)->createUser('alice_99', 'alice@x.com', 'sup3rsecret', true));

        self::assertSame('User created successfully', $message);
        self::assertSame('POST', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/admin/users', $transport->requestAt(0)['url']);
        /** @var array<string,mixed> $body */
        $body = json_decode($transport->requestAt(0)['body'], true);
        self::assertSame('alice_99', $body['username']);
        self::assertSame('alice@x.com', $body['email']);
        self::assertSame('sup3rsecret', $body['password']);
        self::assertTrue($body['is_admin']);
    }

    public function testCreateUserRejectsWithTheServerErrorOnA400(): void
    {
        $transport = (new FakeTransport())->json(400, [
            'error' => 'Email already in use',
            'field_errors' => ['email' => 'Email already in use'],
        ]);

        $error = $this->awaitError($this->clientWith($transport)->createUser('alice_99', 'taken@x.com', 'sup3rsecret', false));

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame('Email already in use', $error->getMessage());
    }

    public function testUpdateUserPutsOnlyTheProvidedFields(): void
    {
        $transport = (new FakeTransport())->json(200, ['message' => 'User updated successfully']);

        // Only the email changes; username/password are null and omitted.
        $message = $this->await($this->clientWith($transport)->updateUser('u-1', null, 'new@x.com', null));

        self::assertSame('User updated successfully', $message);
        self::assertSame('PUT', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/admin/users/u-1', $transport->requestAt(0)['url']);
        /** @var array<string,mixed> $body */
        $body = json_decode($transport->requestAt(0)['body'], true);
        self::assertSame(['email' => 'new@x.com'], $body, 'only the changed field is sent');
        self::assertArrayNotHasKey('username', $body);
        self::assertArrayNotHasKey('password', $body);
    }

    public function testUpdateUserSendsEveryProvidedField(): void
    {
        $transport = (new FakeTransport())->json(200, ['message' => 'User updated successfully']);

        $this->await($this->clientWith($transport)->updateUser('u-1', 'renamed', 'r@x.com', 'newpassword1'));

        /** @var array<string,mixed> $body */
        $body = json_decode($transport->requestAt(0)['body'], true);
        self::assertSame('renamed', $body['username']);
        self::assertSame('r@x.com', $body['email']);
        self::assertSame('newpassword1', $body['password']);
    }

    public function testUpdateUserWithNoChangedFieldsSendsNoBody(): void
    {
        $transport = (new FakeTransport())->json(200, ['message' => 'User updated successfully']);

        $this->await($this->clientWith($transport)->updateUser('u-1', null, null, null));

        self::assertSame('', $transport->requestAt(0)['body'], 'no provided fields sends no JSON body');
    }

    public function testUpdateUserRejectsWithTheServerErrorOnA404(): void
    {
        $transport = (new FakeTransport())->json(404, ['error' => 'User not found']);

        $error = $this->awaitError($this->clientWith($transport)->updateUser('missing', null, 'x@y.com', null));

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame('User not found', $error->getMessage());
    }

    // ---- plugins -------------------------------------------------------

    public function testPluginsMapsTheTopLevelList(): void
    {
        // The real PluginAdminController returns the list at the TOP LEVEL, with
        // NO {success, data} envelope (envelopes are per-controller).
        $transport = (new FakeTransport())->json(200, [
            'plugins' => [
                ['name' => 'trakt', 'version' => '1.0', 'type' => 'scrobbler', 'enabled' => true, 'installed_at' => '2026-06-26T12:00:00-04:00', 'signed' => true],
                ['name' => 'lastfm', 'version' => '2.0', 'type' => 'scrobbler', 'enabled' => false, 'signed' => false],
            ],
        ]);

        $plugins = $this->await($this->clientWith($transport)->plugins());

        self::assertContainsOnlyInstancesOf(Plugin::class, $plugins);
        self::assertCount(2, $plugins);
        self::assertSame('trakt', $plugins[0]->name);
        self::assertTrue($plugins[0]->enabled);
        self::assertFalse($plugins[1]->enabled);
        self::assertStringContainsString('/api/v1/admin/plugins', $transport->requestAt(0)['url']);
    }

    public function testPluginsToleratesAMissingPluginsKey(): void
    {
        $transport = (new FakeTransport())->json(200, []);

        $plugins = $this->await($this->clientWith($transport)->plugins());

        self::assertSame([], $plugins);
    }

    public function testPluginsIgnoresAnEnvelopeDataKey(): void
    {
        // Guard against regressing to a dashboard-style `{success, data:{plugins}}`
        // read: PluginAdminController is top-level, so a `data` wrapper must NOT
        // be where the list is found.
        $transport = (new FakeTransport())->json(200, [
            'data' => ['plugins' => [['name' => 'ghost']]],
        ]);

        $plugins = $this->await($this->clientWith($transport)->plugins());

        self::assertSame([], $plugins, 'plugins are read top-level, not from data');
    }

    public function testPluginsSkipsNonArrayRows(): void
    {
        $transport = (new FakeTransport())->json(200, [
            'plugins' => [['name' => 'trakt'], 'nope', 7],
        ]);

        $plugins = $this->await($this->clientWith($transport)->plugins());

        self::assertCount(1, $plugins);
        self::assertSame('trakt', $plugins[0]->name);
    }

    public function testPluginsAttachesTheBearerToken(): void
    {
        $transport = (new FakeTransport())->json(200, ['plugins' => []]);

        $this->await($this->clientWith($transport)->plugins());

        self::assertSame('Bearer access-1', $transport->requestAt(0)['headers']['Authorization'] ?? null);
    }

    public function testEnablePluginPostsAndResolvesThePlugin(): void
    {
        $transport = (new FakeTransport())->json(200, ['plugin' => ['name' => 'trakt', 'enabled' => true]]);

        $plugin = $this->await($this->clientWith($transport)->enablePlugin('trakt'));

        self::assertInstanceOf(Plugin::class, $plugin);
        self::assertSame('trakt', $plugin->name);
        self::assertTrue($plugin->enabled);
        self::assertSame('POST', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/admin/plugins/trakt/enable', $transport->requestAt(0)['url']);
    }

    public function testDisablePluginResolvesTheDisabledPlugin(): void
    {
        $transport = (new FakeTransport())->json(200, ['plugin' => ['name' => 'trakt', 'enabled' => false]]);

        $plugin = $this->await($this->clientWith($transport)->disablePlugin('trakt'));

        self::assertFalse($plugin->enabled);
        self::assertStringContainsString('/api/v1/admin/plugins/trakt/disable', $transport->requestAt(0)['url']);
    }

    public function testDisablePluginToleratesAMissingPluginKey(): void
    {
        $transport = (new FakeTransport())->json(200, []);

        $plugin = $this->await($this->clientWith($transport)->disablePlugin('trakt'));

        self::assertInstanceOf(Plugin::class, $plugin);
        self::assertSame('', $plugin->name);
    }

    public function testInstallPluginPostsTheUrlAndResolvesThePlugin(): void
    {
        $transport = (new FakeTransport())->json(201, [
            'plugin' => ['name' => 'trakt', 'version' => '1.0', 'type' => 'scrobbler', 'signed' => true],
        ]);

        $plugin = $this->await($this->clientWith($transport)->installPlugin('https://github.com/owner/repo'));

        self::assertSame('trakt', $plugin->name);
        self::assertSame('1.0', $plugin->version);
        self::assertSame('POST', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/admin/plugins/install', $transport->requestAt(0)['url']);
        /** @var array<string,mixed> $body */
        $body = json_decode($transport->requestAt(0)['body'], true);
        self::assertSame('https://github.com/owner/repo', $body['url']);
    }

    public function testInstallPluginRejectsWithTheServerErrorOnA400(): void
    {
        $transport = (new FakeTransport())->json(400, ['error' => 'Plugin archive could not be fetched']);

        $error = $this->awaitError($this->clientWith($transport)->installPlugin('https://github.com/owner/not-an-archive'));

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame(400, $error->statusCode);
        self::assertSame('Plugin archive could not be fetched', $error->getMessage());
        self::assertSame(1, $transport->requestCount());
    }

    public function testInstallPluginRefusesAnInsecureUrlLocallyWithoutARequest(): void
    {
        $transport = new FakeTransport();

        $error = $this->awaitError($this->clientWith($transport)->installPlugin('http://insecure.example/plugin.zip'));

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame(AdminClient::INSECURE_URL_WARNING, $error->getMessage());
        self::assertSame(0, $transport->requestCount(), 'a non-https URL must never leave the client');
    }

    public function testInstallPluginRefusesASchemelessUrlLocallyWithoutARequest(): void
    {
        $transport = new FakeTransport();

        $error = $this->awaitError($this->clientWith($transport)->installPlugin('github.com/owner/repo'));

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame(AdminClient::INSECURE_URL_WARNING, $error->getMessage());
        self::assertSame(0, $transport->requestCount());
    }

    public function testInstallPluginRejectsWithTheServerErrorOnA422(): void
    {
        $transport = (new FakeTransport())->json(422, ['error' => 'Plugin signature invalid']);

        $error = $this->awaitError($this->clientWith($transport)->installPlugin('https://bad'));

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame('Plugin signature invalid', $error->getMessage());
    }

    public function testUninstallPluginSendsADeleteAndResolvesNull(): void
    {
        // The server returns 204 No Content (an empty body decodes to []).
        $transport = (new FakeTransport())->json(204, []);

        $result = $this->await($this->clientWith($transport)->uninstallPlugin('trakt'));

        self::assertNull($result);
        self::assertSame('DELETE', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/admin/plugins/trakt', $transport->requestAt(0)['url']);
    }

    public function testUninstallPluginRejectsWithTheServerErrorOnA404(): void
    {
        $transport = (new FakeTransport())->json(404, ['error' => 'Plugin not found']);

        $error = $this->awaitError($this->clientWith($transport)->uninstallPlugin('missing'));

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame('Plugin not found', $error->getMessage());
    }

    // ---- plugin detail + settings --------------------------------------

    /** @return array<string,mixed> */
    private function pluginDetailBody(): array
    {
        return ['plugin' => [
            'name' => 'trakt',
            'version' => '1.0',
            'type' => 'scrobbler',
            'enabled' => true,
            'installed_at' => '2026-06-26T12:00:00-04:00',
            'settings_schema' => [
                'api_key' => ['type' => 'string', 'required' => true, 'secret' => true, 'label' => 'API Key'],
                'limit' => ['type' => 'int', 'label' => 'Limit'],
            ],
            'settings' => ['api_key' => '••••', 'limit' => 50],
        ]];
    }

    public function testPluginDetailReadsTheTopLevelPluginKey(): void
    {
        $transport = (new FakeTransport())->json(200, $this->pluginDetailBody());

        $detail = $this->await($this->clientWith($transport)->pluginDetail('trakt'));

        self::assertInstanceOf(PluginDetail::class, $detail);
        self::assertSame('trakt', $detail->name);
        self::assertCount(2, $detail->fields);
        self::assertSame('GET', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/admin/plugins/trakt', $transport->requestAt(0)['url']);
    }

    public function testPluginDetailRawurlencodesTheName(): void
    {
        $transport = (new FakeTransport())->json(200, $this->pluginDetailBody());

        $this->await($this->clientWith($transport)->pluginDetail('a b/c'));

        self::assertStringContainsString('/api/v1/admin/plugins/a%20b%2Fc', $transport->requestAt(0)['url']);
    }

    public function testPluginDetailIgnoresAnEnvelopeDataWrapper(): void
    {
        // Guard against regressing to a `{data:{plugin}}` read: the controller is
        // top-level, so a data wrapper must yield the tolerant empty default.
        $transport = (new FakeTransport())->json(200, ['data' => ['plugin' => ['name' => 'ghost']]]);

        $detail = $this->await($this->clientWith($transport)->pluginDetail('trakt'));

        self::assertInstanceOf(PluginDetail::class, $detail);
        self::assertSame('', $detail->name, 'the plugin is read top-level, not from data');
        self::assertSame([], $detail->fields);
    }

    public function testPluginDetailToleratesAMissingPluginKey(): void
    {
        $transport = (new FakeTransport())->json(200, []);

        $detail = $this->await($this->clientWith($transport)->pluginDetail('trakt'));

        self::assertInstanceOf(PluginDetail::class, $detail);
        self::assertSame('', $detail->name);
    }

    public function testPluginDetailRejectsWithTheServerErrorOnA404(): void
    {
        $transport = (new FakeTransport())->json(404, ['error' => 'Plugin not found']);

        $error = $this->awaitError($this->clientWith($transport)->pluginDetail('missing'));

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame('Plugin not found', $error->getMessage());
    }

    public function testUpdatePluginSettingPutsTheStringSettingAndResolvesTheRefreshedDetail(): void
    {
        $transport = (new FakeTransport())->json(200, $this->pluginDetailBody());

        $detail = $this->await($this->clientWith($transport)->updatePluginSetting('trakt', 'api_key', 'newkey'));

        self::assertInstanceOf(PluginDetail::class, $detail);
        self::assertSame('trakt', $detail->name);
        self::assertSame('PUT', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/admin/plugins/trakt/settings', $transport->requestAt(0)['url']);
        /** @var array<string,mixed> $body */
        $body = json_decode($transport->requestAt(0)['body'], true);
        self::assertSame(['settings' => ['api_key' => 'newkey']], $body);
    }

    public function testUpdatePluginSettingSendsARealBool(): void
    {
        $transport = (new FakeTransport())->json(200, $this->pluginDetailBody());

        $this->await($this->clientWith($transport)->updatePluginSetting('trakt', 'on', true));

        /** @var array<string,mixed> $body */
        $body = json_decode($transport->requestAt(0)['body'], true);
        self::assertSame(['settings' => ['on' => true]], $body);
        self::assertIsBool($body['settings']['on']);
    }

    public function testUpdatePluginSettingSendsARealInt(): void
    {
        $transport = (new FakeTransport())->json(200, $this->pluginDetailBody());

        $this->await($this->clientWith($transport)->updatePluginSetting('trakt', 'limit', 9000));

        /** @var array<string,mixed> $body */
        $body = json_decode($transport->requestAt(0)['body'], true);
        self::assertSame(['settings' => ['limit' => 9000]], $body);
        self::assertIsInt($body['settings']['limit']);
    }

    public function testUpdatePluginSettingSendsAnArrayValue(): void
    {
        $transport = (new FakeTransport())->json(200, $this->pluginDetailBody());

        $this->await($this->clientWith($transport)->updatePluginSetting('trakt', 'hosts', ['a', 'b']));

        /** @var array<string,mixed> $body */
        $body = json_decode($transport->requestAt(0)['body'], true);
        self::assertSame(['settings' => ['hosts' => ['a', 'b']]], $body);
    }

    public function testUpdatePluginSettingRejectsWithTheServerErrorOnA400(): void
    {
        $transport = (new FakeTransport())->json(400, ['error' => 'Invalid setting', 'code' => 'plugin.settings.invalid']);

        $error = $this->awaitError($this->clientWith($transport)->updatePluginSetting('trakt', 'limit', 'nope'));

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame('Invalid setting', $error->getMessage());
    }

    public function testUpdatePluginSettingRawurlencodesTheName(): void
    {
        $transport = (new FakeTransport())->json(200, $this->pluginDetailBody());

        $this->await($this->clientWith($transport)->updatePluginSetting('a/b', 'k', 'v'));

        self::assertStringContainsString('/api/v1/admin/plugins/a%2Fb/settings', $transport->requestAt(0)['url']);
    }

    // ---- plugin catalog ------------------------------------------------

    /** @return array<string,mixed> */
    private function catalogBody(): array
    {
        return [
            'default_source' => 'https://a.com/catalog.json',
            'sources' => ['https://a.com/catalog.json', 'https://b.com/catalog.json'],
            'catalogs' => [
                ['source' => 'https://a.com/catalog.json', 'name' => 'A', 'plugins' => [
                    ['name' => 'trakt', 'title' => 'Trakt', 'repo' => 'https://github.com/owner/trakt', 'installed' => false],
                ]],
                ['source' => 'https://b.com/catalog.json', 'name' => 'B', 'plugins' => [
                    ['name' => 'lastfm', 'title' => 'Last.fm', 'repo' => 'https://github.com/owner/lastfm', 'installed' => true],
                ]],
            ],
            'errors' => ['https://b.com fetch failed'],
        ];
    }

    public function testPluginCatalogReadsTheTopLevelBody(): void
    {
        $transport = (new FakeTransport())->json(200, $this->catalogBody());

        $result = $this->await($this->clientWith($transport)->pluginCatalog());

        self::assertInstanceOf(PluginCatalogResult::class, $result);
        self::assertSame('https://a.com/catalog.json', $result->defaultSource);
        self::assertCount(2, $result->sources);
        self::assertCount(2, $result->catalogs);
        self::assertCount(2, $result->flatPlugins());
        self::assertSame(['https://b.com fetch failed'], $result->errors);
        self::assertSame('GET', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/admin/plugins/catalog', $transport->requestAt(0)['url']);
    }

    public function testPluginCatalogIgnoresAnEnvelopeDataWrapper(): void
    {
        // Guard against regressing to a `{data:{...}}` read: the controller is
        // top-level, so a data wrapper must yield the tolerant empty default.
        $transport = (new FakeTransport())->json(200, ['data' => $this->catalogBody()]);

        $result = $this->await($this->clientWith($transport)->pluginCatalog());

        self::assertInstanceOf(PluginCatalogResult::class, $result);
        self::assertSame('', $result->defaultSource, 'the body is read top-level, not from data');
        self::assertSame([], $result->sources);
        self::assertSame([], $result->catalogs);
    }

    public function testPluginCatalogToleratesAnEmptyBody(): void
    {
        $transport = (new FakeTransport())->json(200, []);

        $result = $this->await($this->clientWith($transport)->pluginCatalog());

        self::assertSame([], $result->catalogs);
        self::assertSame([], $result->sources);
    }

    public function testPluginCatalogAttachesTheBearerToken(): void
    {
        $transport = (new FakeTransport())->json(200, []);

        $this->await($this->clientWith($transport)->pluginCatalog());

        self::assertSame('Bearer access-1', $transport->requestAt(0)['headers']['Authorization'] ?? null);
    }

    public function testAddCatalogSourcePostsTheUrlAndReadsSources(): void
    {
        $transport = (new FakeTransport())->json(200, ['sources' => ['https://a.com/catalog.json', 'https://new.com/catalog.json']]);

        $sources = $this->await($this->clientWith($transport)->addCatalogSource('https://new.com/catalog.json'));

        self::assertSame(['https://a.com/catalog.json', 'https://new.com/catalog.json'], $sources);
        self::assertSame('POST', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/admin/plugins/catalog/sources', $transport->requestAt(0)['url']);
        /** @var array<string,mixed> $body */
        $body = json_decode($transport->requestAt(0)['body'], true);
        self::assertSame(['url' => 'https://new.com/catalog.json'], $body);
    }

    public function testAddCatalogSourceToleratesAMissingSourcesKey(): void
    {
        $transport = (new FakeTransport())->json(200, []);

        $sources = $this->await($this->clientWith($transport)->addCatalogSource('https://new.com'));

        self::assertSame([], $sources);
    }

    public function testAddCatalogSourceRejectsWithTheServerErrorOnA400(): void
    {
        $transport = (new FakeTransport())->json(400, ['error' => 'Source URL is unreachable', 'code' => 'catalog.source.invalid']);

        $error = $this->awaitError($this->clientWith($transport)->addCatalogSource('https://unreachable.example/catalog.json'));

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame(400, $error->statusCode);
        self::assertSame('Source URL is unreachable', $error->getMessage());
        self::assertSame(1, $transport->requestCount());
    }

    public function testAddCatalogSourceRefusesAnInsecureUrlLocallyWithoutARequest(): void
    {
        $transport = new FakeTransport();

        $error = $this->awaitError($this->clientWith($transport)->addCatalogSource('http://nope.example/catalog.json'));

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame(AdminClient::INSECURE_URL_WARNING, $error->getMessage());
        self::assertSame(0, $transport->requestCount(), 'a non-https URL must never leave the client');
    }

    public function testRemoveCatalogSourceSendsADeleteWithTheUrlAndReadsSources(): void
    {
        $transport = (new FakeTransport())->json(200, ['sources' => ['https://a.com/catalog.json']]);

        $sources = $this->await($this->clientWith($transport)->removeCatalogSource('https://b.com/catalog.json'));

        self::assertSame(['https://a.com/catalog.json'], $sources);
        self::assertSame('DELETE', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/admin/plugins/catalog/sources', $transport->requestAt(0)['url']);
        /** @var array<string,mixed> $body */
        $body = json_decode($transport->requestAt(0)['body'], true);
        self::assertSame(['url' => 'https://b.com/catalog.json'], $body);
    }

    public function testRemoveCatalogSourceRejectsWithTheServerErrorOnA400(): void
    {
        $transport = (new FakeTransport())->json(400, ['error' => 'Unknown source']);

        $error = $this->awaitError($this->clientWith($transport)->removeCatalogSource('https://gone'));

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame('Unknown source', $error->getMessage());
    }

    // ---- backups -------------------------------------------------------

    public function testBackupsReadsTheEnvelopedDataList(): void
    {
        // UNLIKE users / plugins, BackupController IS enveloped — the list is under `data`.
        $transport = (new FakeTransport())->json(200, $this->envelope([
            ['id' => 'b-1', 'label' => 'nightly', 'size_bytes' => 2048, 'is_s3' => 0, 'created_at' => '2026-06-26 12:00:00'],
            ['id' => 'b-2', 'label' => '', 'size_bytes' => 4096, 'is_s3' => 1, 'created_at' => '2026-06-25 12:00:00'],
        ]));

        $backups = $this->await($this->clientWith($transport)->backups());

        self::assertContainsOnlyInstancesOf(Backup::class, $backups);
        self::assertCount(2, $backups);
        self::assertSame('nightly', $backups[0]->label);
        self::assertSame(2048, $backups[0]->sizeBytes);
        self::assertTrue($backups[1]->isS3);
        self::assertStringContainsString('/api/v1/admin/backup/list', $transport->requestAt(0)['url']);
    }

    public function testBackupsToleratesAMissingDataKey(): void
    {
        $transport = (new FakeTransport())->json(200, ['success' => true]);

        $backups = $this->await($this->clientWith($transport)->backups());

        self::assertSame([], $backups);
    }

    public function testBackupsSkipsNonArrayRows(): void
    {
        $transport = (new FakeTransport())->json(200, $this->envelope([
            ['id' => 'b-1'], 'nope', 7,
        ]));

        $backups = $this->await($this->clientWith($transport)->backups());

        self::assertCount(1, $backups);
        self::assertSame('b-1', $backups[0]->id);
    }

    public function testCreateBackupPostsTheLabelAndResolvesTheMessage(): void
    {
        $transport = (new FakeTransport())->json(200, [
            'success' => true,
            'data' => ['message' => 'Backup created successfully', 'backup_id' => 'b-9'],
        ]);

        $message = $this->await($this->clientWith($transport)->createBackup('pre-upgrade'));

        self::assertSame('Backup created successfully', $message);
        self::assertSame('POST', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/admin/backup/create', $transport->requestAt(0)['url']);
        /** @var array<string,mixed> $body */
        $body = json_decode($transport->requestAt(0)['body'], true);
        self::assertSame('pre-upgrade', $body['label']);
    }

    public function testCreateBackupWithNullLabelSendsNoBody(): void
    {
        $transport = (new FakeTransport())->json(200, ['success' => true, 'message' => 'Backup created successfully']);

        $this->await($this->clientWith($transport)->createBackup(null));

        self::assertSame('', $transport->requestAt(0)['body'], 'a null label sends no JSON body');
    }

    public function testCreateBackupRejectsWithTheServerErrorOnA500(): void
    {
        $transport = (new FakeTransport())->json(500, ['success' => false, 'error' => 'Backup creation failed']);

        $error = $this->awaitError($this->clientWith($transport)->createBackup(null));

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame('Backup creation failed', $error->getMessage());
    }

    public function testDeleteBackupSendsADeleteAndResolvesTheMessage(): void
    {
        $transport = (new FakeTransport())->json(200, ['success' => true, 'message' => 'Backup deleted successfully']);

        $message = $this->await($this->clientWith($transport)->deleteBackup('b-1'));

        self::assertSame('Backup deleted successfully', $message);
        self::assertSame('DELETE', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/admin/backup/b-1', $transport->requestAt(0)['url']);
    }

    public function testDeleteBackupRejectsWithTheServerErrorOnA404(): void
    {
        $transport = (new FakeTransport())->json(404, ['success' => false, 'error' => 'Backup not found']);

        $error = $this->awaitError($this->clientWith($transport)->deleteBackup('missing'));

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame('Backup not found', $error->getMessage());
    }

    public function testRestoreBackupPostsAndResolvesTheMessage(): void
    {
        $transport = (new FakeTransport())->json(200, ['success' => true, 'message' => 'Restore completed']);

        $message = $this->await($this->clientWith($transport)->restoreBackup('b-1'));

        self::assertSame('Restore completed', $message);
        self::assertSame('POST', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/admin/backup/b-1/restore', $transport->requestAt(0)['url']);
    }

    public function testRestoreBackupRejectsWithTheServerErrorOnA500(): void
    {
        $transport = (new FakeTransport())->json(500, ['success' => false, 'error' => 'Checksum mismatch']);

        $error = $this->awaitError($this->clientWith($transport)->restoreBackup('b-1'));

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame('Checksum mismatch', $error->getMessage());
    }

    public function testUploadBackupToS3PostsAndResolvesTheMessage(): void
    {
        $transport = (new FakeTransport())->json(200, ['success' => true, 'message' => 'Backup uploaded to S3 successfully']);

        $message = $this->await($this->clientWith($transport)->uploadBackupToS3('b-1'));

        self::assertSame('Backup uploaded to S3 successfully', $message);
        self::assertSame('POST', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/admin/backup/b-1/upload-s3', $transport->requestAt(0)['url']);
    }

    public function testUploadBackupToS3RejectsWithTheServerErrorOnA500(): void
    {
        $transport = (new FakeTransport())->json(500, ['success' => false, 'error' => 'S3 upload failed']);

        $error = $this->awaitError($this->clientWith($transport)->uploadBackupToS3('b-1'));

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame('S3 upload failed', $error->getMessage());
    }

    public function testBackupScheduleReadsTheEnvelopedData(): void
    {
        $transport = (new FakeTransport())->json(200, $this->envelope([
            'auto_backup_interval_days' => 7,
            'retention_count' => 5,
            'next_scheduled_backup' => 1893456000,
            'next_scheduled_backup_iso' => '2030-01-01T00:00:00+00:00',
        ]));

        $schedule = $this->await($this->clientWith($transport)->backupSchedule());

        self::assertInstanceOf(BackupSchedule::class, $schedule);
        self::assertSame(7, $schedule->autoBackupIntervalDays);
        self::assertSame(5, $schedule->retentionCount);
        self::assertSame('2030-01-01T00:00:00+00:00', $schedule->nextScheduledBackup);
        self::assertStringContainsString('/api/v1/admin/backup/schedule', $transport->requestAt(0)['url']);
    }

    public function testBackupScheduleToleratesAMissingDataKey(): void
    {
        $transport = (new FakeTransport())->json(200, ['success' => true]);

        $schedule = $this->await($this->clientWith($transport)->backupSchedule());

        self::assertSame(0, $schedule->autoBackupIntervalDays);
    }

    public function testUpdateBackupSchedulePutsBothFieldsAndMapsTheResponse(): void
    {
        $transport = (new FakeTransport())->json(200, [
            'success' => true,
            'message' => 'Schedule updated successfully',
            'data' => ['auto_backup_interval_days' => 14, 'retention_count' => 3],
        ]);

        $schedule = $this->await($this->clientWith($transport)->updateBackupSchedule(14, 3));

        self::assertInstanceOf(BackupSchedule::class, $schedule);
        self::assertSame(14, $schedule->autoBackupIntervalDays);
        self::assertSame(3, $schedule->retentionCount);
        self::assertSame('PUT', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/admin/backup/schedule', $transport->requestAt(0)['url']);
        /** @var array<string,mixed> $body */
        $body = json_decode($transport->requestAt(0)['body'], true);
        self::assertSame(14, $body['auto_backup_interval_days']);
        self::assertSame(3, $body['retention_count']);
    }

    public function testUpdateBackupScheduleRejectsWithTheServerErrorOnA400(): void
    {
        $transport = (new FakeTransport())->json(400, ['success' => false, 'error' => 'Invalid retention count']);

        $error = $this->awaitError($this->clientWith($transport)->updateBackupSchedule(7, 0));

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame('Invalid retention count', $error->getMessage());
    }

    public function testABackupActionAttachesTheBearerToken(): void
    {
        $transport = (new FakeTransport())->json(200, $this->envelope([]));

        $this->await($this->clientWith($transport)->backups());

        self::assertSame('Bearer access-1', $transport->requestAt(0)['headers']['Authorization'] ?? null);
    }

    // ---- server settings -----------------------------------------------

    private function settingsEnvelope(): array
    {
        return $this->envelope([
            'settings' => ['theme' => 'dark', 'port' => 8096, 'debug' => true],
            'types' => ['theme' => 'string', 'port' => 'int', 'debug' => 'bool'],
            'overridden' => ['port'],
        ]);
    }

    public function testServerSettingsReadsTheEnvelopedData(): void
    {
        $transport = (new FakeTransport())->json(200, $this->settingsEnvelope());

        $settings = $this->await($this->clientWith($transport)->serverSettings());

        self::assertInstanceOf(ServerSettings::class, $settings);
        self::assertCount(3, $settings->settings);
        self::assertStringContainsString('/api/v1/admin/settings', $transport->requestAt(0)['url']);
        self::assertSame('GET', $transport->requestAt(0)['method']);

        $byKey = [];
        foreach ($settings->settings as $setting) {
            $byKey[$setting->key] = $setting;
        }
        self::assertSame('dark', $byKey['theme']->displayValue);
        self::assertSame('8096', $byKey['port']->displayValue);
        self::assertTrue($byKey['port']->overridden);
        self::assertSame('true', $byKey['debug']->displayValue);
    }

    public function testServerSettingsToleratesAMissingDataKey(): void
    {
        $transport = (new FakeTransport())->json(200, ['success' => true]);

        $settings = $this->await($this->clientWith($transport)->serverSettings());

        self::assertSame([], $settings->settings);
    }

    public function testServerSettingsReadsFromProperlyEnvelopedData(): void
    {
        // C1.4 FIX VERIFICATION: properly enveloped {success:true,data:{settings}}
        // response is correctly read after envelope unwrapping.
        $transport = (new FakeTransport())->json(200, [
            'success' => true,
            'data' => [
                'settings' => ['theme' => 'dark'],
                'types' => ['theme' => 'string'],
                'overridden' => [],
            ],
        ]);

        $settings = $this->await($this->clientWith($transport)->serverSettings());

        self::assertNotEmpty($settings->settings, 'settings are read from unwrapped data');
        self::assertSame('theme', $settings->settings[0]->key);
    }

    public function testServerSettingsAttachesTheBearerToken(): void
    {
        $transport = (new FakeTransport())->json(200, $this->settingsEnvelope());

        $this->await($this->clientWith($transport)->serverSettings());

        self::assertSame('Bearer access-1', $transport->requestAt(0)['headers']['Authorization'] ?? null);
    }

    public function testUpdateServerSettingPutsABoolAndResolvesTheMessage(): void
    {
        $transport = (new FakeTransport())->json(200, ['success' => true, 'message' => 'Settings updated.']);

        $message = $this->await($this->clientWith($transport)->updateServerSetting('debug', false));

        self::assertSame('Settings updated.', $message);
        self::assertSame('PUT', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/admin/settings', $transport->requestAt(0)['url']);
        /** @var array<string,mixed> $body */
        $body = json_decode($transport->requestAt(0)['body'], true);
        self::assertSame(['settings' => ['debug' => false]], $body);
        self::assertFalse($body['settings']['debug'], 'a real bool is sent (not "false")');
    }

    public function testUpdateServerSettingPutsAnInt(): void
    {
        $transport = (new FakeTransport())->json(200, ['success' => true, 'message' => 'Settings updated.']);

        $this->await($this->clientWith($transport)->updateServerSetting('port', 9000));

        /** @var array<string,mixed> $body */
        $body = json_decode($transport->requestAt(0)['body'], true);
        self::assertSame(['settings' => ['port' => 9000]], $body);
        self::assertIsInt($body['settings']['port']);
    }

    public function testUpdateServerSettingPutsAFloat(): void
    {
        $transport = (new FakeTransport())->json(200, ['success' => true, 'message' => 'Settings updated.']);

        $this->await($this->clientWith($transport)->updateServerSetting('ratio', 1.5));

        /** @var array<string,mixed> $body */
        $body = json_decode($transport->requestAt(0)['body'], true);
        self::assertSame(1.5, $body['settings']['ratio']);
    }

    public function testUpdateServerSettingPutsAString(): void
    {
        $transport = (new FakeTransport())->json(200, ['success' => true, 'message' => 'Settings updated.']);

        $this->await($this->clientWith($transport)->updateServerSetting('theme', 'light'));

        /** @var array<string,mixed> $body */
        $body = json_decode($transport->requestAt(0)['body'], true);
        self::assertSame(['settings' => ['theme' => 'light']], $body);
    }

    public function testUpdateServerSettingPutsAnArray(): void
    {
        $transport = (new FakeTransport())->json(200, ['success' => true, 'message' => 'Settings updated.']);

        $this->await($this->clientWith($transport)->updateServerSetting('hosts', ['a', 'b']));

        /** @var array<string,mixed> $body */
        $body = json_decode($transport->requestAt(0)['body'], true);
        self::assertSame(['settings' => ['hosts' => ['a', 'b']]], $body);
    }

    public function testUpdateServerSettingResolvesAnEmptyMessageWhenAbsent(): void
    {
        $transport = (new FakeTransport())->json(200, ['success' => true]);

        $message = $this->await($this->clientWith($transport)->updateServerSetting('theme', 'light'));

        self::assertSame('', $message);
    }

    public function testUpdateServerSettingRejectsWithTheServerErrorOnA400(): void
    {
        $transport = (new FakeTransport())->json(400, ['success' => false, 'error' => 'Validation failed']);

        $error = $this->awaitError($this->clientWith($transport)->updateServerSetting('port', 0));

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame('Validation failed', $error->getMessage());
    }

    // ---- DLNA server ---------------------------------------------------

    public function testDlnaStatusReadsTheTopLevelBody(): void
    {
        // The AdminDlnaServerController is unenveloped — the status is at the top level.
        $transport = (new FakeTransport())->json(200, [
            'enabled' => true,
            'running' => true,
            'serverId' => 'srv-1',
            'friendlyName' => 'Phlix',
            'port' => 1900,
            'baseUrl' => 'http://10.0.0.5:1900/',
        ]);

        $status = $this->await($this->clientWith($transport)->dlnaStatus());

        self::assertInstanceOf(DlnaServerStatus::class, $status);
        self::assertTrue($status->enabled);
        self::assertTrue($status->running);
        self::assertSame('srv-1', $status->serverId);
        self::assertSame(1900, $status->port);
        self::assertSame('GET', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/admin/dlna/status', $transport->requestAt(0)['url']);
    }

    public function testDlnaStatusReadsFromUnwrappedData(): void
    {
        // C1.4 FIX VERIFICATION: the client correctly reads from the unwrapped
        // {success:true,data:{enabled:…}} envelope, yielding the configured values.
        $transport = (new FakeTransport())->json(200, $this->envelope([
            'enabled' => true,
            'running' => true,
            'port' => 1900,
        ]));

        $status = $this->await($this->clientWith($transport)->dlnaStatus());

        self::assertInstanceOf(DlnaServerStatus::class, $status);
        self::assertTrue($status->enabled, 'an enveloped {data} wrapper must be read');
        self::assertTrue($status->running);
        self::assertSame(1900, $status->port);
        self::assertSame('Running', $status->stateLabel());
    }

    public function testDlnaStatusAttachesTheBearerToken(): void
    {
        $transport = (new FakeTransport())->json(200, ['enabled' => false, 'running' => false]);

        $this->await($this->clientWith($transport)->dlnaStatus());

        self::assertSame('Bearer access-1', $transport->requestAt(0)['headers']['Authorization'] ?? null);
    }

    public function testStartDlnaResolvesTheConfirmationOnSuccess(): void
    {
        $transport = (new FakeTransport())->json(200, ['success' => true]);

        $message = $this->await($this->clientWith($transport)->startDlna());

        self::assertSame('DLNA server started', $message);
        self::assertSame('POST', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/admin/dlna/start', $transport->requestAt(0)['url']);
    }

    public function testStopDlnaResolvesTheConfirmationOnSuccess(): void
    {
        $transport = (new FakeTransport())->json(200, ['success' => true]);

        $message = $this->await($this->clientWith($transport)->stopDlna());

        self::assertSame('DLNA server stopped', $message);
        self::assertSame('POST', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/admin/dlna/stop', $transport->requestAt(0)['url']);
    }

    public function testStartDlnaSurfacesTheBodyMessageOnA409NotTheGenericHttpText(): void
    {
        // LANDMINE: failure bodies use `message`, NOT `error`, so ApiClient::decode()
        // would build the generic "Request failed (HTTP 409)". startDlna must
        // re-surface the friendly `body['message']` instead.
        $transport = (new FakeTransport())->json(409, ['success' => false, 'message' => 'DLNA server is already running']);

        $error = $this->awaitError($this->clientWith($transport)->startDlna());

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame('DLNA server is already running', $error->getMessage());
        self::assertSame(409, $error->statusCode);
    }

    public function testStopDlnaSurfacesTheBodyMessageOnA409(): void
    {
        $transport = (new FakeTransport())->json(409, ['success' => false, 'message' => 'DLNA server is not running']);

        $error = $this->awaitError($this->clientWith($transport)->stopDlna());

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame('DLNA server is not running', $error->getMessage());
    }

    public function testStartDlnaSurfacesTheBodyMessageOnA500(): void
    {
        $transport = (new FakeTransport())->json(500, ['success' => false, 'message' => 'Failed to start DLNA server']);

        $error = $this->awaitError($this->clientWith($transport)->startDlna());

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame('Failed to start DLNA server', $error->getMessage());
        self::assertSame(500, $error->statusCode);
    }

    public function testStartDlnaFallsBackToTheHttpMessageWhenNoBodyMessage(): void
    {
        // A failure with no `message` (and no `error`) leaves the generic text intact.
        $transport = (new FakeTransport())->json(500, ['success' => false]);

        $error = $this->awaitError($this->clientWith($transport)->startDlna());

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame('Request failed (HTTP 500)', $error->getMessage());
    }

    public function testStartDlnaPropagatesAnAuthErrorUntouched(): void
    {
        // A 401 stays an AuthError (NOT re-wrapped as a plain ApiError) so the
        // screen can surface a session expiry rather than a toast. An empty
        // refresh token means the 401 is not retried.
        $transport = (new FakeTransport())->json(401, ['error' => 'Unauthorized']);
        $api = new ApiClient(self::BASE, $transport);
        $api->setToken(new TokenBundle('access-1', '', 'Bearer', time() + 3600));

        $error = $this->awaitError((new AdminClient($api))->startDlna());

        self::assertInstanceOf(\Phlix\Console\Api\AuthError::class, $error);
    }

    // ---- remote access -------------------------------------------------

    /**
     * A transport scripted with the four remote-access status GETs, in the order
     * the client fires them: hub, subdomain, relay, port-forward. ALL TOP-LEVEL
     * (the AdminHubController is unenveloped — admin envelopes are per-controller).
     */
    private function remoteTransport(): FakeTransport
    {
        return (new FakeTransport())
            ->json(200, [
                'paired' => true,
                'serverId' => 'srv-9',
                'hubUrl' => 'https://hub.example',
                'enrolledAt' => '2026-06-26T12:00:00+00:00',
                'lastHeartbeat' => null,
            ])
            ->json(200, [
                'claimed' => true,
                'subdomain' => 'myserver',
                'fqdn' => 'myserver.phlix.tv',
                'certPath' => '/c.pem',
                'keyPath' => '/k.pem',
            ])
            ->json(200, [
                'connected' => true,
                'active' => true,
                'endpoint' => null,
                'establishedAt' => '2026-06-26T10:00:00+00:00',
            ])
            ->json(200, [
                'enabled' => true,
                'method' => 'upnp',
                'externalIp' => '203.0.113.7',
                'externalPort' => 32400,
                'hostname' => 'home.example.com',
            ]);
    }

    public function testRemoteStatusFansOutToTheFourEndpointsAndAssembles(): void
    {
        $transport = $this->remoteTransport();

        $status = $this->await($this->clientWith($transport)->remoteStatus());

        self::assertInstanceOf(RemoteAccessStatus::class, $status);
        self::assertSame(4, $transport->requestCount(), 'all four sub-areas are fetched');

        // Each leg read its TOP-LEVEL body into its DTO.
        self::assertTrue($status->hub->paired);
        self::assertSame('https://hub.example', $status->hub->hubUrl);
        self::assertTrue($status->subdomain->claimed);
        self::assertSame('myserver.phlix.tv', $status->subdomain->fqdn);
        self::assertTrue($status->relay->connected);
        self::assertTrue($status->portForward->enabled);
        self::assertSame(32400, $status->portForward->externalPort);

        // The four GET URLs (in fan-out order).
        self::assertSame('GET', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/admin/remote/hub/status', $transport->requestAt(0)['url']);
        self::assertStringContainsString('/api/v1/admin/remote/subdomain/status', $transport->requestAt(1)['url']);
        self::assertStringContainsString('/api/v1/admin/remote/relay/status', $transport->requestAt(2)['url']);
        self::assertStringContainsString('/api/v1/admin/remote/portforward/status', $transport->requestAt(3)['url']);
    }

    public function testRemoteStatusReadsTheUnpairedAndDisabledDefaults(): void
    {
        $transport = (new FakeTransport())
            ->json(200, ['paired' => false])
            ->json(200, ['claimed' => false])
            ->json(200, ['connected' => false, 'active' => false])
            ->json(200, ['enabled' => false]);

        $status = $this->await($this->clientWith($transport)->remoteStatus());

        self::assertFalse($status->hub->paired);
        self::assertFalse($status->subdomain->claimed);
        self::assertFalse($status->relay->connected);
        self::assertFalse($status->portForward->enabled);
    }

    public function testRemoteStatusReadsFromUnwrappedData(): void
    {
        // C1.4 FIX VERIFICATION: the client correctly reads from each unwrapped
        // {success:true,data:{…}} envelope, yielding the configured values.
        $transport = (new FakeTransport())
            ->json(200, $this->envelope(['paired' => true]))
            ->json(200, $this->envelope(['claimed' => true]))
            ->json(200, $this->envelope(['connected' => true, 'active' => true]))
            ->json(200, $this->envelope(['enabled' => true]));

        $status = $this->await($this->clientWith($transport)->remoteStatus());

        self::assertTrue($status->hub->paired, 'an enveloped {data} wrapper must be read');
        self::assertTrue($status->subdomain->claimed);
        self::assertTrue($status->relay->connected);
        self::assertTrue($status->portForward->enabled);
    }

    public function testRemoteStatusAttachesTheBearerToken(): void
    {
        $transport = $this->remoteTransport();

        $this->await($this->clientWith($transport)->remoteStatus());

        self::assertSame('Bearer access-1', $transport->requestAt(0)['headers']['Authorization'] ?? null);
    }

    public function testRemoteStatusRejectsWhenALegFails(): void
    {
        $transport = (new FakeTransport())
            ->json(200, ['paired' => false])
            ->json(200, ['claimed' => false])
            ->json(500, ['success' => false, 'message' => 'Failed to load relay status.'])
            ->json(200, ['enabled' => false]);

        $error = $this->awaitError($this->clientWith($transport)->remoteStatus());

        self::assertInstanceOf(ApiError::class, $error);
    }

    public function testRelayEnablePostsAndResolvesTheConfirmation(): void
    {
        $transport = (new FakeTransport())->json(200, ['success' => true]);

        $message = $this->await($this->clientWith($transport)->relayEnable());

        self::assertSame('Relay enabled', $message);
        self::assertSame('POST', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/admin/remote/relay/enable', $transport->requestAt(0)['url']);
    }

    public function testRelayDisablePostsAndResolvesTheConfirmation(): void
    {
        $transport = (new FakeTransport())->json(200, ['success' => true]);

        $message = $this->await($this->clientWith($transport)->relayDisable());

        self::assertSame('Relay disabled', $message);
        self::assertStringContainsString('/api/v1/admin/remote/relay/disable', $transport->requestAt(0)['url']);
    }

    public function testRelayPingResolvesTheLatencyDerivedConfirmation(): void
    {
        $transport = (new FakeTransport())->json(200, ['success' => true, 'latencyMs' => 42]);

        $message = $this->await($this->clientWith($transport)->relayPing());

        self::assertSame('Relay ping: 42ms', $message);
        self::assertStringContainsString('/api/v1/admin/remote/relay/ping', $transport->requestAt(0)['url']);
    }

    public function testRelayPingDefaultsTheLatencyToZeroWhenAbsent(): void
    {
        $transport = (new FakeTransport())->json(200, ['success' => true]);

        $message = $this->await($this->clientWith($transport)->relayPing());

        self::assertSame('Relay ping: 0ms', $message);
    }

    public function testRelayPingSurfacesTheBodyMessageOnA409NotTheGenericHttpText(): void
    {
        // LANDMINE: the 409 failure body uses `message`, NOT `error`, so
        // ApiClient::decode() would build "Request failed (HTTP 409)". relayPing
        // must re-surface the friendly `body['message']`.
        $transport = (new FakeTransport())->json(409, ['success' => false, 'message' => 'Relay not connected.']);

        $error = $this->awaitError($this->clientWith($transport)->relayPing());

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame('Relay not connected.', $error->getMessage());
        self::assertSame(409, $error->statusCode);
        self::assertStringNotContainsString('HTTP 409', $error->getMessage());
    }

    public function testPortForwardEnablePostsAndResolvesTheConfirmation(): void
    {
        $transport = (new FakeTransport())->json(200, ['success' => true]);

        $message = $this->await($this->clientWith($transport)->portForwardEnable());

        self::assertSame('Port forwarding enabled', $message);
        self::assertStringContainsString('/api/v1/admin/remote/portforward/enable', $transport->requestAt(0)['url']);
    }

    public function testPortForwardEnableSurfacesTheBodyMessageOnA500(): void
    {
        $transport = (new FakeTransport())->json(500, ['success' => false, 'message' => 'Failed to enable port forwarding: upnp']);

        $error = $this->awaitError($this->clientWith($transport)->portForwardEnable());

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame('Failed to enable port forwarding: upnp', $error->getMessage());
        self::assertSame(500, $error->statusCode);
    }

    public function testPortForwardDisablePostsAndResolvesTheConfirmation(): void
    {
        $transport = (new FakeTransport())->json(200, ['success' => true]);

        $message = $this->await($this->clientWith($transport)->portForwardDisable());

        self::assertSame('Port forwarding disabled', $message);
        self::assertStringContainsString('/api/v1/admin/remote/portforward/disable', $transport->requestAt(0)['url']);
    }

    public function testSubdomainClaimResolvesTheFqdnDerivedConfirmation(): void
    {
        $transport = (new FakeTransport())->json(200, ['success' => true, 'subdomain' => 'myserver', 'fqdn' => 'myserver.phlix.tv']);

        $message = $this->await($this->clientWith($transport)->subdomainClaim());

        self::assertSame('Claimed myserver.phlix.tv', $message);
        self::assertSame('POST', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/admin/remote/subdomain/claim', $transport->requestAt(0)['url']);
    }

    public function testSubdomainClaimFallsBackToSubdomainThenGenericConfirmation(): void
    {
        $sub = $this->await($this->clientWith((new FakeTransport())->json(200, ['success' => true, 'subdomain' => 'myserver']))->subdomainClaim());
        self::assertSame('Claimed myserver', $sub);

        $bare = $this->await($this->clientWith((new FakeTransport())->json(200, ['success' => true]))->subdomainClaim());
        self::assertSame('Subdomain claimed', $bare);
    }

    public function testSubdomainClaimSurfacesTheBodyMessageOnA409(): void
    {
        $transport = (new FakeTransport())->json(409, ['success' => false, 'message' => 'Subdomain already claimed.']);

        $error = $this->awaitError($this->clientWith($transport)->subdomainClaim());

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame('Subdomain already claimed.', $error->getMessage());
        self::assertSame(409, $error->statusCode);
    }

    public function testSubdomainReleasePostsAndResolvesTheConfirmation(): void
    {
        $transport = (new FakeTransport())->json(200, ['success' => true]);

        $message = $this->await($this->clientWith($transport)->subdomainRelease());

        self::assertSame('Subdomain released', $message);
        self::assertStringContainsString('/api/v1/admin/remote/subdomain/release', $transport->requestAt(0)['url']);
    }

    public function testSubdomainReleaseSurfacesTheBodyMessageOnA409(): void
    {
        $transport = (new FakeTransport())->json(409, ['success' => false, 'message' => 'Subdomain not claimed.']);

        $error = $this->awaitError($this->clientWith($transport)->subdomainRelease());

        self::assertSame('Subdomain not claimed.', $error->getMessage());
    }

    public function testHubUnenrollPostsAndResolvesTheConfirmation(): void
    {
        $transport = (new FakeTransport())->json(200, ['success' => true]);

        $message = $this->await($this->clientWith($transport)->hubUnenroll());

        self::assertSame('Unenrolled from the hub', $message);
        self::assertSame('POST', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/admin/remote/hub/unenroll', $transport->requestAt(0)['url']);
    }

    public function testHubUnenrollSurfacesTheBodyMessageOnA500(): void
    {
        $transport = (new FakeTransport())->json(500, ['success' => false, 'message' => 'Failed to unenroll.']);

        $error = $this->awaitError($this->clientWith($transport)->hubUnenroll());

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame('Failed to unenroll.', $error->getMessage());
        self::assertSame(500, $error->statusCode);
    }

    public function testRemoteActionFallsBackToTheHttpMessageWhenNoBodyMessage(): void
    {
        $transport = (new FakeTransport())->json(500, ['success' => false]);

        $error = $this->awaitError($this->clientWith($transport)->relayEnable());

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame('Request failed (HTTP 500)', $error->getMessage());
    }

    public function testRemoteActionPropagatesAnAuthErrorUntouched(): void
    {
        $transport = (new FakeTransport())->json(401, ['error' => 'Unauthorized']);
        $api = new ApiClient(self::BASE, $transport);
        $api->setToken(new TokenBundle('access-1', '', 'Bearer', time() + 3600));

        $error = $this->awaitError((new AdminClient($api))->relayEnable());

        self::assertInstanceOf(\Phlix\Console\Api\AuthError::class, $error);
    }

    // ---- port-forward candidates ---------------------------------------

    public function testPortForwardCandidatesReadsTheTopLevelList(): void
    {
        $transport = (new FakeTransport())->json(200, [
            'candidates' => [
                ['hostname' => 'http://192.168.1.100:32400', 'externalIp' => '203.0.113.7', 'port' => 32400],
                ['hostname' => 'http://10.0.0.5:8096', 'externalIp' => '198.51.100.4', 'port' => 8096],
            ],
        ]);

        $candidates = $this->await($this->clientWith($transport)->portForwardCandidates());

        self::assertCount(2, $candidates);
        self::assertInstanceOf(PortForwardCandidate::class, $candidates[0]);
        self::assertSame('http://192.168.1.100:32400', $candidates[0]->hostname);
        self::assertSame('203.0.113.7', $candidates[0]->externalIp);
        self::assertSame(32400, $candidates[0]->port);
        self::assertSame(8096, $candidates[1]->port);

        self::assertSame('GET', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/admin/remote/portforward/candidates', $transport->requestAt(0)['url']);
    }

    public function testPortForwardCandidatesReadsFromUnwrappedData(): void
    {
        // C1.4 FIX VERIFICATION: the client correctly reads the candidates list
        // from the unwrapped {success:true,data:{candidates}} envelope.
        $transport = (new FakeTransport())->json(200, $this->envelope([
            'candidates' => [['hostname' => 'http://ghost:1', 'externalIp' => 'x', 'port' => 1]],
        ]));

        $candidates = $this->await($this->clientWith($transport)->portForwardCandidates());

        self::assertCount(1, $candidates, 'candidates are read from unwrapped data');
        self::assertSame('http://ghost:1', $candidates[0]->hostname);
    }

    public function testPortForwardCandidatesToleratesAMissingKeyAndSkipsNonArrayRows(): void
    {
        $empty = $this->await($this->clientWith((new FakeTransport())->json(200, ['success' => true]))->portForwardCandidates());
        self::assertSame([], $empty);

        $transport = (new FakeTransport())->json(200, [
            'candidates' => [['hostname' => 'http://host:9', 'externalIp' => 'ip', 'port' => 9], 'nope', 7],
        ]);
        $candidates = $this->await($this->clientWith($transport)->portForwardCandidates());
        self::assertCount(1, $candidates);
    }

    public function testPortForwardCandidatesAttachesTheBearerToken(): void
    {
        $transport = (new FakeTransport())->json(200, ['candidates' => []]);

        $this->await($this->clientWith($transport)->portForwardCandidates());

        self::assertSame('Bearer access-1', $transport->requestAt(0)['headers']['Authorization'] ?? null);
    }

    public function testPortForwardCandidatesSurfacesTheBodyMessageOnA500(): void
    {
        // LANDMINE: the 500 failure body uses `message`, NOT `error`, so
        // ApiClient::decode() would build "Request failed (HTTP 500)". The client
        // must re-surface the friendly `body['message']`.
        $transport = (new FakeTransport())->json(500, ['success' => false, 'message' => 'Failed to discover candidates.']);

        $error = $this->awaitError($this->clientWith($transport)->portForwardCandidates());

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame('Failed to discover candidates.', $error->getMessage());
        self::assertSame(500, $error->statusCode);
        self::assertStringNotContainsString('HTTP 500', $error->getMessage());
    }

    public function testPortForwardCandidatesPropagatesAnAuthErrorUntouched(): void
    {
        $transport = (new FakeTransport())->json(401, ['error' => 'Unauthorized']);
        $api = new ApiClient(self::BASE, $transport);
        $api->setToken(new TokenBundle('access-1', '', 'Bearer', time() + 3600));

        $error = $this->awaitError((new AdminClient($api))->portForwardCandidates());

        self::assertInstanceOf(\Phlix\Console\Api\AuthError::class, $error);
    }

    // ---- libraries -----------------------------------------------------

    /** The real top-level `GET /libraries` shape (NO `{success,data}` envelope). */
    private function librariesPayload(): array
    {
        return [
            'libraries' => [
                ['id' => 'lib-1', 'name' => 'Movies', 'type' => 'movie', 'item_count' => 42],
                ['id' => 'lib-2', 'name' => 'Shows', 'type' => 'series', 'item_count' => 7],
            ],
        ];
    }

    public function testLibrariesReadsTheTopLevelLibrariesList(): void
    {
        $transport = (new FakeTransport())->json(200, $this->librariesPayload());

        $libraries = $this->await($this->clientWith($transport)->libraries());

        self::assertCount(2, $libraries);
        self::assertContainsOnlyInstancesOf(\Phlix\Console\Api\Dto\Library::class, $libraries);
        self::assertSame('Movies', $libraries[0]->name);
        self::assertSame(42, $libraries[0]->itemCount);
        self::assertSame('GET', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/libraries', $transport->requestAt(0)['url']);
    }

    public function testLibrariesIgnoresAnEnvelopeDataKey(): void
    {
        // Regression guard: a `{data:{libraries}}` wrapper must yield an EMPTY list —
        // the endpoint is TOP-LEVEL, so a re-introduced `['data']` read would fail.
        $transport = (new FakeTransport())->json(200, ['data' => $this->librariesPayload()]);

        $libraries = $this->await($this->clientWith($transport)->libraries());

        self::assertSame([], $libraries);
    }

    public function testLibrariesSkipsNonArrayRowsAndToleratesANonListPayload(): void
    {
        $transport = (new FakeTransport())->json(200, ['libraries' => 'nope']);
        self::assertSame([], $this->await($this->clientWith($transport)->libraries()));

        $transport = (new FakeTransport())->json(200, ['libraries' => [['id' => 'lib-1'], 'junk', 5]]);
        $libraries = $this->await($this->clientWith($transport)->libraries());
        self::assertCount(1, $libraries);
        self::assertSame('lib-1', $libraries[0]->id);
    }

    public function testLibrariesSendsTheBearerToken(): void
    {
        $transport = (new FakeTransport())->json(200, $this->librariesPayload());

        $this->await($this->clientWith($transport)->libraries());

        self::assertSame('Bearer access-1', $transport->requestAt(0)['headers']['Authorization'] ?? null);
    }

    public function testScanLibraryPostsTheScanPathAndResolvesTheMessageOn202(): void
    {
        // 202 is a success (the 2xx range ApiClient::send accepts).
        $transport = (new FakeTransport())->json(202, ['job_id' => 'job-1', 'status' => 'queued', 'message' => 'Library scan queued']);

        $message = $this->await($this->clientWith($transport)->scanLibrary('lib-1'));

        self::assertSame('Library scan queued', $message);
        self::assertSame('POST', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/libraries/lib-1/scan', $transport->requestAt(0)['url']);
    }

    public function testRescanLibraryPostsTheRescanPathAndResolvesTheMessage(): void
    {
        $transport = (new FakeTransport())->json(202, ['job_id' => 'job-2', 'status' => 'queued', 'message' => 'Library rescan queued']);

        $message = $this->await($this->clientWith($transport)->rescanLibrary('lib-1'));

        self::assertSame('Library rescan queued', $message);
        self::assertStringContainsString('/api/v1/libraries/lib-1/rescan', $transport->requestAt(0)['url']);
    }

    public function testMatchLibraryMetadataPostsTheMatchPathAndResolvesTheMessage(): void
    {
        $transport = (new FakeTransport())->json(202, ['job_id' => 'job-3', 'status' => 'queued', 'message' => 'Metadata match queued']);

        $message = $this->await($this->clientWith($transport)->matchLibraryMetadata('lib-1'));

        self::assertSame('Metadata match queued', $message);
        self::assertStringContainsString('/api/v1/libraries/lib-1/match-metadata', $transport->requestAt(0)['url']);
    }

    public function testScanLibraryResolvesAnEmptyMessageWhenAbsent(): void
    {
        $transport = (new FakeTransport())->json(202, ['job_id' => 'job-1', 'status' => 'queued']);

        self::assertSame('', $this->await($this->clientWith($transport)->scanLibrary('lib-1')));
    }

    public function testScanLibraryRejectsWithTheServerErrorOnA404(): void
    {
        $transport = (new FakeTransport())->json(404, ['error' => 'Library not found']);

        $error = $this->awaitError($this->clientWith($transport)->scanLibrary('nope'));

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame('Library not found', $error->getMessage());
    }

    public function testLibraryScanStatusReadsTheTopLevelScanStatus(): void
    {
        $transport = (new FakeTransport())->json(200, ['scan_status' => [
            'id' => 'job-1', 'library_id' => 'lib-1', 'type' => 'scan', 'status' => 'running',
            'items_found' => 12, 'items_added' => 3, 'items_updated' => 1, 'items_removed' => 0,
            'current_path' => '/media/movies/a.mkv',
        ]]);

        $job = $this->await($this->clientWith($transport)->libraryScanStatus('lib-1'));

        self::assertInstanceOf(\Phlix\Console\Api\Dto\Admin\ScanJob::class, $job);
        self::assertSame('running', $job->status);
        self::assertSame(12, $job->itemsFound);
        self::assertTrue($job->isActive());
        self::assertSame('GET', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/libraries/lib-1/scan-status', $transport->requestAt(0)['url']);
    }

    public function testLibraryScanStatusResolvesNullWhenNoJobYet(): void
    {
        $transport = (new FakeTransport())->json(200, ['scan_status' => null]);
        self::assertNull($this->await($this->clientWith($transport)->libraryScanStatus('lib-1')));

        // A missing key (or a non-array value) is likewise treated as "no job".
        $transport = (new FakeTransport())->json(200, []);
        self::assertNull($this->await($this->clientWith($transport)->libraryScanStatus('lib-1')));
    }

    public function testLibraryScanStatusRejectsWithTheServerErrorOnA404(): void
    {
        $transport = (new FakeTransport())->json(404, ['error' => 'Library not found']);

        $error = $this->awaitError($this->clientWith($transport)->libraryScanStatus('nope'));

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame('Library not found', $error->getMessage());
    }

    public function testLibraryScanHistoryReadsTheTopLevelHistoryListAndSendsTheLimit(): void
    {
        $transport = (new FakeTransport())->json(200, ['history' => [
            ['id' => 'job-2', 'library_id' => 'lib-1', 'type' => 'scan', 'status' => 'completed',
             'items_found' => 5, 'items_added' => 2, 'items_updated' => 0, 'items_removed' => 0,
             'completed_at' => '2026-06-26 10:00:00'],
            ['id' => 'job-1', 'library_id' => 'lib-1', 'type' => 'rescan', 'status' => 'failed',
             'items_found' => 0, 'items_added' => 0, 'items_updated' => 0, 'items_removed' => 0,
             'error' => 'boom'],
        ]]);

        $history = $this->await($this->clientWith($transport)->libraryScanHistory('lib-1', 20));

        self::assertCount(2, $history);
        self::assertContainsOnlyInstancesOf(\Phlix\Console\Api\Dto\Admin\ScanJob::class, $history);
        self::assertSame('completed', $history[0]->status);
        self::assertSame('failed', $history[1]->status);
        self::assertSame('GET', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/libraries/lib-1/scan-history', $transport->requestAt(0)['url']);
        self::assertStringContainsString('limit=20', $transport->requestAt(0)['url']);
    }

    public function testLibraryScanHistoryIgnoresAnEnvelopeDataKey(): void
    {
        // Regression guard: a `{data:{history}}` wrapper must yield an EMPTY list —
        // the endpoint is TOP-LEVEL, so a re-introduced `['data']` read would fail.
        $transport = (new FakeTransport())->json(200, ['data' => ['history' => [
            ['id' => 'job-1', 'library_id' => 'lib-1', 'type' => 'scan', 'status' => 'completed'],
        ]]]);

        self::assertSame([], $this->await($this->clientWith($transport)->libraryScanHistory('lib-1')));
    }

    public function testLibraryScanHistoryToleratesANonListPayloadAndSkipsNonArrayRows(): void
    {
        $transport = (new FakeTransport())->json(200, ['history' => 'nope']);
        self::assertSame([], $this->await($this->clientWith($transport)->libraryScanHistory('lib-1')));

        $transport = (new FakeTransport())->json(200, ['history' => [['id' => 'job-1'], 'junk', 7]]);
        $history = $this->await($this->clientWith($transport)->libraryScanHistory('lib-1'));
        self::assertCount(1, $history);
        self::assertSame('job-1', $history[0]->id);
    }

    public function testLibraryScanHistoryRejectsWithTheServerErrorOnA404(): void
    {
        $transport = (new FakeTransport())->json(404, ['error' => 'Library not found']);

        $error = $this->awaitError($this->clientWith($transport)->libraryScanHistory('nope'));

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame('Library not found', $error->getMessage());
    }

    // ---- live tv -------------------------------------------------------

    public function testLiveTvTunersReadsTheTopLevelNamedKey(): void
    {
        // The AdminLiveTvController uses the THIRD envelope: the data rides a
        // top-level named key (`tuners`) alongside `success`.
        $transport = (new FakeTransport())->json(200, [
            'success' => true,
            'tuners' => [
                ['id' => 't-1', 'tuner_id' => 'hdhr-1', 'type' => 'hdhomerun', 'name' => 'Living Room', 'enabled' => 1, 'status' => 'online'],
                ['id' => 't-2', 'tuner_id' => 'iptv-1', 'type' => 'iptv', 'name' => 'IPTV', 'enabled' => 0, 'status' => 'offline'],
            ],
        ]);

        $tuners = $this->await($this->clientWith($transport)->liveTvTuners());

        self::assertContainsOnlyInstancesOf(Tuner::class, $tuners);
        self::assertCount(2, $tuners);
        self::assertSame('Living Room', $tuners[0]->name);
        self::assertTrue($tuners[0]->enabled);
        self::assertFalse($tuners[1]->enabled);
        self::assertSame('GET', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/admin/livetv/tuners', $transport->requestAt(0)['url']);
    }

    public function testLiveTvTunersReadsFromUnwrappedData(): void
    {
        // C1.4 FIX VERIFICATION: the client correctly reads the tuners list
        // from the unwrapped {success:true,data:{tuners}} envelope.
        $transport = (new FakeTransport())->json(200, [
            'success' => true,
            'data' => ['tuners' => [['id' => 't-9', 'name' => 'ghost']]],
        ]);

        $tuners = $this->await($this->clientWith($transport)->liveTvTuners());

        self::assertCount(1, $tuners, 'tuners are read from unwrapped data');
        self::assertSame('t-9', $tuners[0]->id);
    }

    public function testLiveTvTunersToleratesAMissingTunersKey(): void
    {
        $transport = (new FakeTransport())->json(200, ['success' => true]);

        self::assertSame([], $this->await($this->clientWith($transport)->liveTvTuners()));
    }

    public function testLiveTvTunersSkipsNonArrayRows(): void
    {
        $transport = (new FakeTransport())->json(200, [
            'tuners' => [['id' => 't-1', 'name' => 'Living Room'], 'nope', 7],
        ]);

        $tuners = $this->await($this->clientWith($transport)->liveTvTuners());

        self::assertCount(1, $tuners);
        self::assertSame('Living Room', $tuners[0]->name);
    }

    public function testLiveTvTunersAttachesTheBearerToken(): void
    {
        $transport = (new FakeTransport())->json(200, ['tuners' => []]);

        $this->await($this->clientWith($transport)->liveTvTuners());

        self::assertSame('Bearer access-1', $transport->requestAt(0)['headers']['Authorization'] ?? null);
    }

    public function testScanTunersRediscoversAndReadsTheNamedKey(): void
    {
        $transport = (new FakeTransport())->json(200, [
            'success' => true,
            'tuners' => [['id' => 't-1', 'name' => 'Living Room']],
        ]);

        $tuners = $this->await($this->clientWith($transport)->scanTuners());

        self::assertCount(1, $tuners);
        self::assertSame('Living Room', $tuners[0]->name);
        self::assertSame('GET', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/admin/livetv/tuners/scan', $transport->requestAt(0)['url']);
    }

    public function testScanTunersSurfacesTheFriendlyMessageOnA500NotTheGenericHttpText(): void
    {
        // LIST-method landmine: the real AdminLiveTvController::error() emits
        // {success:false, message:…} with NO `error` key, but ApiClient::decode()
        // only reads `error`, so without the AdminClient's reThrowFriendly() the
        // rejection would degrade to "Request failed (HTTP 500)".
        $transport = (new FakeTransport())->json(500, ['success' => false, 'message' => 'Tuner scan failed']);

        $error = $this->awaitError($this->clientWith($transport)->scanTuners());

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame('Tuner scan failed', $error->getMessage());
        self::assertStringNotContainsString('Request failed', $error->getMessage());
    }

    public function testLiveTvFallsBackToTheGenericMessageWhenTheBodyCarriesNeitherMessageNorError(): void
    {
        // When the failure body has no friendly text at all, reThrowFriendly()
        // leaves the original ApiError (the generic "Request failed (HTTP …)")
        // untouched.
        $transport = (new FakeTransport())->json(500, ['success' => false]);

        $error = $this->awaitError($this->clientWith($transport)->liveTvTuners());

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame('Request failed (HTTP 500)', $error->getMessage());
    }

    public function testLiveTvTunersPropagatesAnAuthErrorUntouched(): void
    {
        // A 401 must stay an AuthError (NOT re-wrapped by reThrowFriendly) so the
        // screen routes to a session expiry. An empty refresh token means the 401
        // is not retried.
        $transport = (new FakeTransport())->json(401, ['error' => 'Unauthorized']);
        $api = new ApiClient(self::BASE, $transport);
        $api->setToken(new TokenBundle('access-1', '', 'Bearer', time() + 3600));

        $error = $this->awaitError((new AdminClient($api))->liveTvTuners());

        self::assertInstanceOf(\Phlix\Console\Api\AuthError::class, $error);
    }

    public function testSetTunerEnabledPutsTheFlagAndResolvesTheTuner(): void
    {
        $transport = (new FakeTransport())->json(200, [
            'success' => true,
            'tuner' => ['id' => 't-1', 'name' => 'Living Room', 'enabled' => 0, 'status' => 'online'],
        ]);

        $tuner = $this->await($this->clientWith($transport)->setTunerEnabled('t-1', false));

        self::assertInstanceOf(Tuner::class, $tuner);
        self::assertSame('Living Room', $tuner->name);
        self::assertFalse($tuner->enabled);
        self::assertSame('PUT', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/admin/livetv/tuners/t-1', $transport->requestAt(0)['url']);
        /** @var array<string,mixed> $body */
        $body = json_decode($transport->requestAt(0)['body'], true);
        self::assertFalse($body['enabled']);
    }

    public function testSetTunerEnabledToleratesAMissingTunerKey(): void
    {
        $transport = (new FakeTransport())->json(200, ['success' => true]);

        $tuner = $this->await($this->clientWith($transport)->setTunerEnabled('t-1', true));

        self::assertInstanceOf(Tuner::class, $tuner);
        self::assertSame('', $tuner->id);
    }

    public function testSetTunerEnabledSurfacesTheFriendlyMessageOnA404NotTheGenericHttpText(): void
    {
        // Mutating-method counterpart of the list landmine: {success:false, message:…}.
        $transport = (new FakeTransport())->json(404, ['success' => false, 'message' => 'Tuner not found']);

        $error = $this->awaitError($this->clientWith($transport)->setTunerEnabled('missing', true));

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame('Tuner not found', $error->getMessage());
        self::assertStringNotContainsString('Request failed', $error->getMessage());
    }

    public function testDeleteTunerSendsADeleteAndResolvesNull(): void
    {
        $transport = (new FakeTransport())->json(200, ['success' => true]);

        $result = $this->await($this->clientWith($transport)->deleteTuner('t-1'));

        self::assertNull($result);
        self::assertSame('DELETE', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/admin/livetv/tuners/t-1', $transport->requestAt(0)['url']);
    }

    public function testDeleteTunerRejectsWithTheFriendlyMessageOnA404(): void
    {
        $transport = (new FakeTransport())->json(404, ['success' => false, 'message' => 'Tuner not found']);

        $error = $this->awaitError($this->clientWith($transport)->deleteTuner('missing'));

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame('Tuner not found', $error->getMessage());
        self::assertStringNotContainsString('Request failed', $error->getMessage());
    }

    public function testLiveTvChannelsReadsTheNamedKey(): void
    {
        $transport = (new FakeTransport())->json(200, [
            'success' => true,
            'channels' => [
                ['id' => 'c-1', 'channel_id' => 'wxyz.1', 'name' => 'WXYZ', 'number' => 7, 'visibility' => 'visible', 'enabled' => 1],
                ['id' => 'c-2', 'channel_id' => 'abcd.1', 'name' => 'ABCD', 'number' => 9, 'visibility' => 'hidden', 'enabled' => 1],
            ],
        ]);

        $channels = $this->await($this->clientWith($transport)->liveTvChannels());

        self::assertContainsOnlyInstancesOf(Channel::class, $channels);
        self::assertCount(2, $channels);
        self::assertTrue($channels[0]->enabled);
        self::assertFalse($channels[1]->enabled, 'hidden visibility disables');
        self::assertStringContainsString('/api/v1/admin/livetv/channels', $transport->requestAt(0)['url']);
    }

    public function testSetChannelEnabledPutsTheFlagAndResolvesTheChannel(): void
    {
        $transport = (new FakeTransport())->json(200, [
            'success' => true,
            'channel' => ['id' => 'c-1', 'name' => 'WXYZ', 'visibility' => 'hidden', 'enabled' => 1],
        ]);

        $channel = $this->await($this->clientWith($transport)->setChannelEnabled('c-1', false));

        self::assertInstanceOf(Channel::class, $channel);
        self::assertSame('WXYZ', $channel->name);
        self::assertFalse($channel->enabled);
        self::assertSame('PUT', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/admin/livetv/channels/c-1', $transport->requestAt(0)['url']);
        /** @var array<string,mixed> $body */
        $body = json_decode($transport->requestAt(0)['body'], true);
        self::assertFalse($body['enabled']);
    }

    public function testSetChannelEnabledToleratesAMissingChannelKey(): void
    {
        $transport = (new FakeTransport())->json(200, ['success' => true]);

        $channel = $this->await($this->clientWith($transport)->setChannelEnabled('c-1', true));

        self::assertInstanceOf(Channel::class, $channel);
        self::assertSame('', $channel->id);
    }

    public function testLiveTvGuideReadsTheNamedKeyWithoutAChannelFilter(): void
    {
        $transport = (new FakeTransport())->json(200, [
            'success' => true,
            'programs' => [
                ['id' => 'p-1', 'channel_id' => 'wxyz.1', 'title' => 'The Show', 'start_time' => 1750000000, 'end_time' => 1750003600],
            ],
        ]);

        $programs = $this->await($this->clientWith($transport)->liveTvGuide());

        self::assertContainsOnlyInstancesOf(GuideProgram::class, $programs);
        self::assertCount(1, $programs);
        self::assertSame('The Show', $programs[0]->title);
        self::assertStringContainsString('/api/v1/admin/livetv/guide', $transport->requestAt(0)['url']);
        self::assertStringNotContainsString('channel_id=', $transport->requestAt(0)['url']);
    }

    public function testLiveTvGuideAppliesTheChannelFilterQuery(): void
    {
        $transport = (new FakeTransport())->json(200, ['programs' => []]);

        $this->await($this->clientWith($transport)->liveTvGuide('wxyz.1'));

        self::assertStringContainsString('channel_id=wxyz.1', $transport->requestAt(0)['url']);
    }

    public function testRefreshGuideResolvesTheImportedIntCount(): void
    {
        // On refresh, the `programs` key is the INT count of imported programs.
        $transport = (new FakeTransport())->json(200, ['success' => true, 'programs' => 142]);

        $count = $this->await($this->clientWith($transport)->refreshGuide());

        self::assertSame(142, $count);
        self::assertSame('POST', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/admin/livetv/guide/refresh', $transport->requestAt(0)['url']);
    }

    public function testRefreshGuideResolvesZeroWhenTheCountIsAbsent(): void
    {
        $transport = (new FakeTransport())->json(200, ['success' => true]);

        self::assertSame(0, $this->await($this->clientWith($transport)->refreshGuide()));
    }

    public function testRefreshGuideRejectsWithTheFriendlyMessageOnA500(): void
    {
        $transport = (new FakeTransport())->json(500, ['success' => false, 'message' => 'EPG source unreachable']);

        $error = $this->awaitError($this->clientWith($transport)->refreshGuide());

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame('EPG source unreachable', $error->getMessage());
        self::assertStringNotContainsString('Request failed', $error->getMessage());
    }

    public function testRecordingsReadsTheNamedKey(): void
    {
        $transport = (new FakeTransport())->json(200, [
            'success' => true,
            'recordings' => [
                ['recording_id' => 'rec-1', 'channel_id' => 'wxyz.1', 'title' => 'The Show', 'status' => 'recording', 'storage_size' => 1024],
            ],
        ]);

        $recordings = $this->await($this->clientWith($transport)->recordings());

        self::assertContainsOnlyInstancesOf(Recording::class, $recordings);
        self::assertCount(1, $recordings);
        self::assertSame('The Show', $recordings[0]->title);
        self::assertSame(1024, $recordings[0]->storageSize);
        self::assertStringContainsString('/api/v1/admin/livetv/recordings', $transport->requestAt(0)['url']);
        self::assertStringNotContainsString('status=', $transport->requestAt(0)['url']);
    }

    public function testRecordingsAppliesTheStatusFilterQuery(): void
    {
        $transport = (new FakeTransport())->json(200, ['recordings' => []]);

        $this->await($this->clientWith($transport)->recordings('completed'));

        self::assertStringContainsString('status=completed', $transport->requestAt(0)['url']);
    }

    public function testUpcomingRecordingsSendsTheLimitAndReadsTheNamedKey(): void
    {
        $transport = (new FakeTransport())->json(200, [
            'success' => true,
            'recordings' => [['recording_id' => 'rec-1', 'title' => 'The Show']],
        ]);

        $recordings = $this->await($this->clientWith($transport)->upcomingRecordings(5));

        self::assertCount(1, $recordings);
        self::assertSame('The Show', $recordings[0]->title);
        self::assertStringContainsString('/api/v1/admin/livetv/recordings/upcoming', $transport->requestAt(0)['url']);
        self::assertStringContainsString('limit=5', $transport->requestAt(0)['url']);
    }

    public function testUpcomingRecordingsDefaultsTheLimitToTen(): void
    {
        $transport = (new FakeTransport())->json(200, ['recordings' => []]);

        $this->await($this->clientWith($transport)->upcomingRecordings());

        self::assertStringContainsString('limit=10', $transport->requestAt(0)['url']);
    }

    public function testDeleteRecordingSendsADeleteAndResolvesNull(): void
    {
        $transport = (new FakeTransport())->json(200, ['success' => true]);

        $result = $this->await($this->clientWith($transport)->deleteRecording('rec-1'));

        self::assertNull($result);
        self::assertSame('DELETE', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/admin/livetv/recordings/rec-1', $transport->requestAt(0)['url']);
    }

    public function testDeleteRecordingRejectsWithTheFriendlyMessageOnA404(): void
    {
        $transport = (new FakeTransport())->json(404, ['success' => false, 'message' => 'Recording not found']);

        $error = $this->awaitError($this->clientWith($transport)->deleteRecording('missing'));

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame('Recording not found', $error->getMessage());
        self::assertStringNotContainsString('Request failed', $error->getMessage());
    }

    public function testSeriesRulesReadsTheNamedKey(): void
    {
        $transport = (new FakeTransport())->json(200, [
            'success' => true,
            'rules' => [
                ['rule_id' => 'sr-1', 'series_id' => 'SH1', 'title' => 'The Show', 'priority' => 5, 'days_ahead' => 14, 'is_active' => 1],
            ],
        ]);

        $rules = $this->await($this->clientWith($transport)->seriesRules());

        self::assertContainsOnlyInstancesOf(SeriesRule::class, $rules);
        self::assertCount(1, $rules);
        self::assertSame('The Show', $rules[0]->title);
        self::assertTrue($rules[0]->isActive);
        self::assertStringContainsString('/api/v1/admin/livetv/series-rules', $transport->requestAt(0)['url']);
    }

    public function testSeriesRulesToleratesAMissingRulesKey(): void
    {
        $transport = (new FakeTransport())->json(200, ['success' => true]);

        self::assertSame([], $this->await($this->clientWith($transport)->seriesRules()));
    }

    public function testDeleteSeriesRuleSendsADeleteAndResolvesNull(): void
    {
        $transport = (new FakeTransport())->json(200, ['success' => true]);

        $result = $this->await($this->clientWith($transport)->deleteSeriesRule('sr-1'));

        self::assertNull($result);
        self::assertSame('DELETE', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/admin/livetv/series-rules/sr-1', $transport->requestAt(0)['url']);
    }

    public function testDeleteSeriesRuleRejectsWithTheFriendlyMessageOnA404(): void
    {
        $transport = (new FakeTransport())->json(404, ['success' => false, 'message' => 'Rule not found']);

        $error = $this->awaitError($this->clientWith($transport)->deleteSeriesRule('missing'));

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame('Rule not found', $error->getMessage());
        self::assertStringNotContainsString('Request failed', $error->getMessage());
    }

    // ---- live tv: create / edit (P8C.7) --------------------------------

    public function testCreateRecordingPostsTheProgramFields(): void
    {
        $transport = (new FakeTransport())->json(200, ['success' => true, 'recording' => ['recording_id' => 'rec-9']]);

        $result = $this->await($this->clientWith($transport)->createRecording('wxyz.1', 1_700_000_000, 1_700_003_600, 'The News', 'PR1', 3));

        self::assertSame('Recording scheduled', $result);
        $req = $transport->requestAt(0);
        self::assertSame('POST', $req['method']);
        self::assertStringContainsString('/api/v1/admin/livetv/recordings', $req['url']);
        $body = json_decode($req['body'], true);
        self::assertSame('wxyz.1', $body['channel_id']);
        self::assertSame(1_700_000_000, $body['start_time']);
        self::assertSame(1_700_003_600, $body['end_time']);
        self::assertSame('The News', $body['title']);
        self::assertSame('PR1', $body['program_id']);
        self::assertSame(3, $body['priority']);
    }

    public function testCreateRecordingOmitsBlankTitleAndNullOptionals(): void
    {
        $transport = (new FakeTransport())->json(200, ['success' => true]);

        $this->await($this->clientWith($transport)->createRecording('wxyz.1', 100, 200, '', null, null));

        $body = json_decode($transport->requestAt(0)['body'], true);
        self::assertSame(['channel_id' => 'wxyz.1', 'start_time' => 100, 'end_time' => 200], $body);
        self::assertArrayNotHasKey('title', $body);
        self::assertArrayNotHasKey('program_id', $body);
        self::assertArrayNotHasKey('priority', $body);
    }

    public function testCreateRecordingSurfacesTheFriendlyMessageOnA400(): void
    {
        $transport = (new FakeTransport())->json(400, ['success' => false, 'message' => 'channel_id is required']);

        $error = $this->awaitError($this->clientWith($transport)->createRecording('', 1, 2, 'X', null, null));

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame('channel_id is required', $error->getMessage());
        self::assertStringNotContainsString('Request failed', $error->getMessage());
    }

    public function testCreateSeriesRulePostsSeriesAndChannelOmittingNullOptionals(): void
    {
        $transport = (new FakeTransport())->json(200, ['success' => true, 'rule' => ['rule_id' => 'sr-9']]);

        $result = $this->await($this->clientWith($transport)->createSeriesRule('SH1', 'wxyz.1', '', null, null, null, null, null));

        self::assertSame('Series rule created', $result);
        $req = $transport->requestAt(0);
        self::assertSame('POST', $req['method']);
        self::assertStringContainsString('/api/v1/admin/livetv/series-rules', $req['url']);
        $body = json_decode($req['body'], true);
        self::assertSame(['series_id' => 'SH1', 'channel_id' => 'wxyz.1'], $body);
    }

    public function testCreateSeriesRuleIncludesEveryProvidedOptional(): void
    {
        $transport = (new FakeTransport())->json(200, ['success' => true]);

        $this->await($this->clientWith($transport)->createSeriesRule('SH1', 'wxyz.1', 'Doctor Who', 5, 30, 60, 4, 14));

        $body = json_decode($transport->requestAt(0)['body'], true);
        self::assertSame('Doctor Who', $body['title']);
        self::assertSame(5, $body['priority']);
        self::assertSame(30, $body['pre_padding_seconds']);
        self::assertSame(60, $body['post_padding_seconds']);
        self::assertSame(4, $body['max_recordings']);
        self::assertSame(14, $body['days_ahead']);
    }

    public function testCreateSeriesRuleSurfacesTheFriendlyMessageOnA400(): void
    {
        $transport = (new FakeTransport())->json(400, ['success' => false, 'message' => 'series_id is required']);

        $error = $this->awaitError($this->clientWith($transport)->createSeriesRule('', 'c', '', null, null, null, null, null));

        self::assertSame('series_id is required', $error->getMessage());
    }

    public function testUpdateSeriesRulePutsOnlyTheProvidedFields(): void
    {
        $transport = (new FakeTransport())->json(200, ['success' => true, 'rule' => ['rule_id' => 'sr-1']]);

        $result = $this->await($this->clientWith($transport)->updateSeriesRule('sr-1', 'New Title', 7, null, null, null, 21));

        self::assertSame('Series rule updated', $result);
        $req = $transport->requestAt(0);
        self::assertSame('PUT', $req['method']);
        self::assertStringContainsString('/api/v1/admin/livetv/series-rules/sr-1', $req['url']);
        $body = json_decode($req['body'], true);
        self::assertSame(['title' => 'New Title', 'priority' => 7, 'days_ahead' => 21], $body);
        self::assertArrayNotHasKey('pre_padding_seconds', $body);
        self::assertArrayNotHasKey('max_recordings', $body);
    }

    public function testUpdateSeriesRuleWithNoFieldsSendsAnEmptyBody(): void
    {
        $transport = (new FakeTransport())->json(200, ['success' => true]);

        $this->await($this->clientWith($transport)->updateSeriesRule('sr-1', null, null, null, null, null, null));

        $req = $transport->requestAt(0);
        self::assertSame('PUT', $req['method']);
        // No fields → the empty-body path (null), so no field keys are serialised.
        self::assertStringNotContainsString('title', $req['body']);
        self::assertStringNotContainsString('priority', $req['body']);
        self::assertStringNotContainsString('days_ahead', $req['body']);
    }

    public function testUpdateSeriesRuleSurfacesTheFriendlyMessageOnA404(): void
    {
        $transport = (new FakeTransport())->json(404, ['success' => false, 'message' => 'Rule not found']);

        $error = $this->awaitError($this->clientWith($transport)->updateSeriesRule('missing', 'X', null, null, null, null, null));

        self::assertSame('Rule not found', $error->getMessage());
    }

    public function testRenameTunerPutsTheNameAndResolvesTheTuner(): void
    {
        $transport = (new FakeTransport())->json(200, ['success' => true, 'tuner' => ['id' => 't-1', 'name' => 'Den', 'enabled' => 1]]);

        $tuner = $this->await($this->clientWith($transport)->renameTuner('t-1', 'Den'));

        self::assertInstanceOf(Tuner::class, $tuner);
        self::assertSame('Den', $tuner->name);
        $req = $transport->requestAt(0);
        self::assertSame('PUT', $req['method']);
        self::assertStringContainsString('/api/v1/admin/livetv/tuners/t-1', $req['url']);
        self::assertStringContainsString('"name":"Den"', $req['body']);
    }

    public function testRenameTunerToleratesAMissingTunerKey(): void
    {
        $transport = (new FakeTransport())->json(200, ['success' => true]);

        self::assertInstanceOf(Tuner::class, $this->await($this->clientWith($transport)->renameTuner('t-1', 'Den')));
    }

    public function testRenameTunerSurfacesTheFriendlyMessageOnA404(): void
    {
        $transport = (new FakeTransport())->json(404, ['success' => false, 'message' => 'Tuner not found']);

        $error = $this->awaitError($this->clientWith($transport)->renameTuner('missing', 'Den'));

        self::assertSame('Tuner not found', $error->getMessage());
    }

    public function testRenameChannelPutsTheNameAndResolvesTheChannel(): void
    {
        $transport = (new FakeTransport())->json(200, ['success' => true, 'channel' => ['id' => 'c-1', 'name' => 'BBC Two']]);

        $channel = $this->await($this->clientWith($transport)->renameChannel('c-1', 'BBC Two'));

        self::assertInstanceOf(Channel::class, $channel);
        self::assertSame('BBC Two', $channel->name);
        $req = $transport->requestAt(0);
        self::assertSame('PUT', $req['method']);
        self::assertStringContainsString('/api/v1/admin/livetv/channels/c-1', $req['url']);
        self::assertStringContainsString('"name":"BBC Two"', $req['body']);
    }

    public function testRenameChannelToleratesAMissingChannelKey(): void
    {
        $transport = (new FakeTransport())->json(200, ['success' => true]);

        self::assertInstanceOf(Channel::class, $this->await($this->clientWith($transport)->renameChannel('c-1', 'BBC Two')));
    }

    public function testRenameChannelSurfacesTheFriendlyMessageOnA404(): void
    {
        $transport = (new FakeTransport())->json(404, ['success' => false, 'message' => 'Channel not found']);

        $error = $this->awaitError($this->clientWith($transport)->renameChannel('missing', 'X'));

        self::assertSame('Channel not found', $error->getMessage());
    }

    // ---- user profiles -------------------------------------------------

    private function profilesPayload(): array
    {
        return [
            'profiles' => [
                ['id' => 'p-1', 'name' => 'Owner', 'content_rating' => 'R', 'is_active' => 1, 'pin_required_for_admin' => 1],
                ['id' => 'p-2', 'name' => 'Kids', 'content_rating' => 'PG', 'is_active' => 1, 'pin_required_for_admin' => 0],
            ],
        ];
    }

    public function testUserProfilesReadsTheTopLevelProfilesList(): void
    {
        $transport = (new FakeTransport())->json(200, $this->profilesPayload());

        $profiles = $this->await($this->clientWith($transport)->userProfiles('u-1'));

        self::assertContainsOnlyInstancesOf(Profile::class, $profiles);
        self::assertCount(2, $profiles);
        self::assertSame('Owner', $profiles[0]->name);
        self::assertSame('PG', $profiles[1]->contentRating);
        self::assertSame('GET', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/admin/users/u-1/profiles', $transport->requestAt(0)['url']);
    }

    public function testUserProfilesIgnoresAnEnvelopeDataKey(): void
    {
        // Guard against regressing to the dashboard-style `{success, data:{profiles}}`
        // read: the AdminProfileController is top-level, so a `data` wrapper must NOT
        // be where the list is found.
        $transport = (new FakeTransport())->json(200, [
            'data' => ['profiles' => [['id' => 'p-9', 'name' => 'ghost']]],
        ]);

        $profiles = $this->await($this->clientWith($transport)->userProfiles('u-1'));

        self::assertSame([], $profiles, 'the list is read top-level, not from data');
    }

    public function testUserProfilesToleratesAMissingProfilesKeyAndSkipsNonArrayRows(): void
    {
        $missing = $this->await($this->clientWith((new FakeTransport())->json(200, []))->userProfiles('u-1'));
        self::assertSame([], $missing);

        $mixed = $this->await($this->clientWith(
            (new FakeTransport())->json(200, ['profiles' => [['id' => 'p-1', 'name' => 'ok'], 'nope', 7]]),
        )->userProfiles('u-1'));
        self::assertCount(1, $mixed);
        self::assertSame('ok', $mixed[0]->name);
    }

    public function testUserProfilesRejectsWithTheServerErrorOnA404(): void
    {
        $transport = (new FakeTransport())->json(404, ['error' => 'User not found']);

        $error = $this->awaitError($this->clientWith($transport)->userProfiles('missing'));

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame('User not found', $error->getMessage());
    }

    public function testCreateProfilePostsNameAndRatingIndex(): void
    {
        $transport = (new FakeTransport())->json(201, ['profile_id' => 9, 'message' => 'Profile created']);

        $message = $this->await($this->clientWith($transport)->createProfile('u-1', 'Kids', 1));

        self::assertSame('Profile created', $message);
        self::assertSame('POST', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/admin/users/u-1/profiles', $transport->requestAt(0)['url']);
        /** @var array<string,mixed> $body */
        $body = json_decode($transport->requestAt(0)['body'], true);
        self::assertSame('Kids', $body['name']);
        self::assertSame(1, $body['rating']);
    }

    public function testCreateProfileOmitsRatingWhenNull(): void
    {
        $transport = (new FakeTransport())->json(201, ['profile_id' => 9, 'message' => 'Profile created']);

        $this->await($this->clientWith($transport)->createProfile('u-1', 'Kids', null));

        /** @var array<string,mixed> $body */
        $body = json_decode($transport->requestAt(0)['body'], true);
        self::assertSame(['name' => 'Kids'], $body, 'no rating key when null');
        self::assertArrayNotHasKey('rating', $body);
    }

    public function testCreateProfileRejectsWithTheServerErrorOnA400(): void
    {
        $transport = (new FakeTransport())->json(400, ['error' => 'Maximum profiles reached']);

        $error = $this->awaitError($this->clientWith($transport)->createProfile('u-1', 'Extra', 3));

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame('Maximum profiles reached', $error->getMessage());
    }

    public function testUpdateProfilePutsOnlyTheProvidedFields(): void
    {
        $transport = (new FakeTransport())->json(200, ['message' => 'Profile updated']);

        // Only the rating changes; name is null and omitted.
        $message = $this->await($this->clientWith($transport)->updateProfile('p-1', null, 4));

        self::assertSame('Profile updated', $message);
        self::assertSame('PUT', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/admin/profiles/p-1', $transport->requestAt(0)['url']);
        /** @var array<string,mixed> $body */
        $body = json_decode($transport->requestAt(0)['body'], true);
        self::assertSame(['rating' => 4], $body, 'only the changed field is sent');
        self::assertArrayNotHasKey('name', $body);
    }

    public function testUpdateProfileSendsBothFieldsWhenProvided(): void
    {
        $transport = (new FakeTransport())->json(200, ['message' => 'Profile updated']);

        $this->await($this->clientWith($transport)->updateProfile('p-1', 'Renamed', 0));

        /** @var array<string,mixed> $body */
        $body = json_decode($transport->requestAt(0)['body'], true);
        self::assertSame('Renamed', $body['name']);
        self::assertSame(0, $body['rating']);
    }

    public function testUpdateProfileWithNoChangedFieldsSendsNoBody(): void
    {
        $transport = (new FakeTransport())->json(200, ['message' => 'Profile updated']);

        $this->await($this->clientWith($transport)->updateProfile('p-1', null, null));

        self::assertSame('', $transport->requestAt(0)['body'], 'a no-op update sends no JSON body');
    }

    public function testDeleteProfileSendsADeleteAndResolvesTheMessage(): void
    {
        $transport = (new FakeTransport())->json(200, ['message' => 'Profile deleted']);

        $message = $this->await($this->clientWith($transport)->deleteProfile('p-1'));

        self::assertSame('Profile deleted', $message);
        self::assertSame('DELETE', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/admin/profiles/p-1', $transport->requestAt(0)['url']);
    }

    public function testSetProfilePinPostsThePinBody(): void
    {
        $transport = (new FakeTransport())->json(200, ['message' => 'PIN updated']);

        $message = $this->await($this->clientWith($transport)->setProfilePin('p-1', '1234'));

        self::assertSame('PIN updated', $message);
        self::assertSame('POST', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/admin/profiles/p-1/pin', $transport->requestAt(0)['url']);
        /** @var array<string,mixed> $body */
        $body = json_decode($transport->requestAt(0)['body'], true);
        self::assertSame('1234', $body['pin']);
    }

    public function testClearProfilePinSendsADelete(): void
    {
        $transport = (new FakeTransport())->json(200, ['message' => 'PIN cleared']);

        $message = $this->await($this->clientWith($transport)->clearProfilePin('p-1'));

        self::assertSame('PIN cleared', $message);
        self::assertSame('DELETE', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/admin/profiles/p-1/pin', $transport->requestAt(0)['url']);
    }

    public function testAProfileActionRejectsWithTheServerErrorOnA400(): void
    {
        $transport = (new FakeTransport())->json(400, ['error' => 'Invalid PIN length']);

        $error = $this->awaitError($this->clientWith($transport)->setProfilePin('p-1', '12345'));

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame('Invalid PIN length', $error->getMessage());
    }

    // ---- parental controls (schedules) ---------------------------------

    public function testProfileSchedulesFetchesTheScheduleList(): void
    {
        $transport = (new FakeTransport())->json(200, [
            'schedules' => [
                ['id' => 1, 'profile_id' => 'p-42', 'name' => 'Weekday Evenings', 'start_time' => '18:00:00', 'end_time' => '22:00:00', 'days_of_week' => ['mon', 'tue', 'wed', 'thu', 'fri'], 'is_active' => true],
                ['id' => 2, 'profile_id' => 'p-42', 'name' => 'Weekend Mornings', 'start_time' => '08:00:00', 'end_time' => '12:00:00', 'days_of_week' => ['sat', 'sun'], 'is_active' => false],
            ],
        ]);

        $schedules = $this->await($this->clientWith($transport)->profileSchedules('p-42'));

        self::assertCount(2, $schedules);
        self::assertContainsOnlyInstancesOf(AccessSchedule::class, $schedules);
        self::assertSame('Weekday Evenings', $schedules[0]->name);
        self::assertSame(['mon', 'tue', 'wed', 'thu', 'fri'], $schedules[0]->daysOfWeek);
        self::assertTrue($schedules[0]->isActive);
        self::assertFalse($schedules[1]->isActive);
        self::assertSame('GET', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/profiles/p-42/schedules', $transport->requestAt(0)['url']);
    }

    public function testProfileSchedulesToleratesEmptyList(): void
    {
        $transport = (new FakeTransport())->json(200, []);

        $schedules = $this->await($this->clientWith($transport)->profileSchedules('p-42'));

        self::assertSame([], $schedules);
    }

    public function testCreateProfileSchedulePostsAndReturnsMessage(): void
    {
        $transport = (new FakeTransport())->json(201, ['schedule_id' => 5, 'message' => 'Schedule created']);

        $message = $this->await($this->clientWith($transport)->createProfileSchedule('p-42', 'Weekday Evenings', '18:00:00', '22:00:00', ['mon', 'tue', 'wed', 'thu', 'fri'], true));

        self::assertSame('Schedule created', $message);
        self::assertSame('POST', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/profiles/p-42/schedules', $transport->requestAt(0)['url']);
        /** @var array<string,mixed> $body */
        $body = json_decode($transport->requestAt(0)['body'], true);
        self::assertSame('Weekday Evenings', $body['name']);
        self::assertSame('18:00:00', $body['start_time']);
        self::assertSame('22:00:00', $body['end_time']);
        self::assertSame(['mon', 'tue', 'wed', 'thu', 'fri'], $body['days_of_week']);
        self::assertTrue($body['is_active']);
    }

    public function testDeleteProfileScheduleSendsDeleteAndReturnsMessage(): void
    {
        $transport = (new FakeTransport())->json(200, ['message' => 'Schedule deleted']);

        $message = $this->await($this->clientWith($transport)->deleteProfileSchedule('p-42', 1));

        self::assertSame('Schedule deleted', $message);
        self::assertSame('DELETE', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/profiles/p-42/schedules/1', $transport->requestAt(0)['url']);
    }

    // ---- parental controls (tags) ---------------------------------------

    public function testProfileTagsFetchesTheTagList(): void
    {
        $transport = (new FakeTransport())->json(200, [
            'tags' => [
                ['id' => 1, 'profile_id' => 'p-42', 'tag' => 'kids', 'tag_type' => 'blocked'],
                ['id' => 2, 'profile_id' => 'p-42', 'tag' => 'family', 'tag_type' => 'allowed'],
            ],
        ]);

        $tags = $this->await($this->clientWith($transport)->profileTags('p-42'));

        self::assertCount(2, $tags);
        self::assertContainsOnlyInstancesOf(ProfileTag::class, $tags);
        self::assertSame('kids', $tags[0]->tag);
        self::assertSame('blocked', $tags[0]->tagType);
        self::assertSame('GET', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/profiles/p-42/tags', $transport->requestAt(0)['url']);
    }

    public function testAddProfileTagPostsAndReturnsMessage(): void
    {
        $transport = (new FakeTransport())->json(201, ['tag_id' => 3, 'message' => 'Tag added']);

        $message = $this->await($this->clientWith($transport)->addProfileTag('p-42', 'restricted', 'blocked'));

        self::assertSame('Tag added', $message);
        self::assertSame('POST', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/profiles/p-42/tags', $transport->requestAt(0)['url']);
        /** @var array<string,mixed> $body */
        $body = json_decode($transport->requestAt(0)['body'], true);
        self::assertSame('restricted', $body['tag']);
        self::assertSame('blocked', $body['tag_type']);
    }

    public function testDeleteProfileTagSendsDeleteAndReturnsMessage(): void
    {
        $transport = (new FakeTransport())->json(200, ['message' => 'Tag removed']);

        $message = $this->await($this->clientWith($transport)->deleteProfileTag('p-42', 1));

        self::assertSame('Tag removed', $message);
        self::assertSame('DELETE', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/profiles/p-42/tags/1', $transport->requestAt(0)['url']);
    }

    // ---- parental controls (stream limits) ------------------------------

    public function testProfileStreamLimitsFetchesStreamLimits(): void
    {
        $transport = (new FakeTransport())->json(200, [
            'stream_limits' => ['max_concurrent_streams' => 3, 'max_total_bandwidth_kbps' => 1000],
        ]);

        $limit = $this->await($this->clientWith($transport)->profileStreamLimits('p-42'));

        self::assertInstanceOf(ProfileStreamLimit::class, $limit);
        self::assertSame(3, $limit->maxConcurrentStreams);
        self::assertSame(1000, $limit->maxTotalBandwidthKbps);
        self::assertSame('GET', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/profiles/p-42/stream-limits', $transport->requestAt(0)['url']);
    }

    public function testUpdateProfileStreamLimitsPutsNewLimits(): void
    {
        $transport = (new FakeTransport())->json(200, ['message' => 'Stream limits updated', 'stream_limits' => ['max_concurrent_streams' => 5, 'max_total_bandwidth_kbps' => 2000]]);

        $message = $this->await($this->clientWith($transport)->updateProfileStreamLimits('p-42', 5, 2000));

        self::assertSame('Stream limits updated', $message);
        self::assertSame('PUT', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/profiles/p-42/stream-limits', $transport->requestAt(0)['url']);
        /** @var array<string,mixed> $body */
        $body = json_decode($transport->requestAt(0)['body'], true);
        self::assertSame(5, $body['max_concurrent_streams']);
        self::assertSame(2000, $body['max_total_bandwidth_kbps']);
    }

    public function testUpdateProfileStreamLimitsOmitsNullBandwidth(): void
    {
        $transport = (new FakeTransport())->json(200, ['message' => 'Stream limits updated', 'stream_limits' => ['max_concurrent_streams' => 2]]);

        $this->await($this->clientWith($transport)->updateProfileStreamLimits('p-42', 2, null));

        /** @var array<string,mixed> $body */
        $body = json_decode($transport->requestAt(0)['body'], true);
        self::assertSame(2, $body['max_concurrent_streams']);
        self::assertArrayNotHasKey('max_total_bandwidth_kbps', $body);
    }

    // ---- server control (S406: restart + fs browse) ---------------------

    public function testRestartServerPostsAndResolvesTheAckMessage(): void
    {
        // Real wire shape: 200 with NO `data` key — decode() passes the body
        // through, so the ack `message` becomes the promise value.
        $transport = (new FakeTransport())->json(200, ['success' => true, 'message' => 'Restart signal sent']);

        $message = $this->await($this->clientWith($transport)->restartServer());

        self::assertSame('Restart signal sent', $message);
        self::assertSame('POST', $transport->requestAt(0)['method']);
        $url = $transport->requestAt(0)['url'];
        self::assertStringContainsString('/api/v1/admin/restart', $url);
        self::assertStringNotContainsString('/admin/server/', $url, 'the never-registered /admin/server/* spelling must not return');
    }

    public function testRestartServerRejectsWithTheServerMessageOnA500(): void
    {
        // Non-2xx: decode() takes the `error` key as the ApiError message.
        $transport = (new FakeTransport())->json(500, [
            'success' => false,
            'error' => 'Restart failed',
            'message' => 'PID file not found',
        ]);

        $error = $this->awaitError($this->clientWith($transport)->restartServer());

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame('Restart failed', $error->getMessage());
    }

    public function testBrowseFilesystemUnwrapsTheDataEnvelopeAndMapsDirRows(): void
    {
        // Real FsBrowseController wire shape: enveloped, entries are name+path only.
        $transport = (new FakeTransport())->json(200, [
            'success' => true,
            'data' => [
                'path' => '/srv/media',
                'parent' => '/srv',
                'entries' => [
                    ['name' => 'movies', 'path' => '/srv/media/movies'],
                    ['name' => 'tv', 'path' => '/srv/media/tv'],
                ],
            ],
        ]);

        $rows = $this->await($this->clientWith($transport)->browseFilesystem('/srv/media'));

        self::assertSame([
            ['name' => 'movies', 'path' => '/srv/media/movies', 'type' => 'dir', 'size' => 0, 'modified' => ''],
            ['name' => 'tv', 'path' => '/srv/media/tv', 'type' => 'dir', 'size' => 0, 'modified' => ''],
        ], $rows, 'rows map dir-only constants onto the screen shape');
        self::assertSame('GET', $transport->requestAt(0)['method']);
        $url = $transport->requestAt(0)['url'];
        self::assertStringContainsString('/api/v1/admin/fs/browse', $url);
        self::assertStringContainsString('path=%2Fsrv%2Fmedia', $url, 'http_build_query percent-encodes the slashes');

        self::assertSame('s406-admin-restore-v1', AdminFilesystemLoadedMsg::RESTORE_PROVENANCE);
    }

    public function testBrowseFilesystemRootsViewToleratesNullServerPath(): void
    {
        // Roots view: no query is sent and the server answers with data.path null.
        $transport = (new FakeTransport())->json(200, [
            'success' => true,
            'data' => [
                'path' => null,
                'parent' => null,
                'entries' => [['name' => 'media', 'path' => '/srv/media']],
            ],
        ]);

        $rows = $this->await($this->clientWith($transport)->browseFilesystem());

        self::assertCount(1, $rows);
        self::assertSame(['name' => 'media', 'path' => '/srv/media', 'type' => 'dir', 'size' => 0, 'modified' => ''], $rows[0]);
        $url = $transport->requestAt(0)['url'];
        self::assertStringNotContainsString('path=', $url, 'the roots view sends no path query');
        self::assertStringContainsString('/api/v1/admin/fs/browse', $url);
    }

    public function testBrowseFilesystemToleratesAMissingEntriesKey(): void
    {
        $transport = (new FakeTransport())->json(200, [
            'success' => true,
            'data' => ['path' => '/srv'],
        ]);

        $rows = $this->await($this->clientWith($transport)->browseFilesystem('/srv'));

        self::assertSame([], $rows, 'a missing entries key is an empty listing, never a crash');
    }

    public function testBrowseFilesystemRejectsOnA403JailEscape(): void
    {
        $transport = (new FakeTransport())->json(403, [
            'success' => false,
            'error' => 'Path is outside the allowed roots',
        ]);

        $error = $this->awaitError($this->clientWith($transport)->browseFilesystem('/etc'));

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame('Path is outside the allowed roots', $error->getMessage());
    }

    public function testAlternatePostersShapesProvidersCandidatesAndCurrent(): void
    {
        $transport = (new FakeTransport())->json(200, [
            'providers' => [
                [
                    'provider' => 'tmdb',
                    'posters' => [
                        ['url' => '/p/a.jpg', 'url_original' => '/p/a-orig.jpg', 'width' => 500, 'height' => 750, 'language' => 'en'],
                        ['url' => '/p/b.jpg', 'url_original' => '/p/b-orig.jpg', 'width' => 1000, 'height' => 1500],
                    ],
                ],
            ],
            'current' => '/p/a.jpg',
        ]);

        $result = $this->await($this->clientWith($transport)->alternatePosters('item/1'));

        self::assertStringContainsString('/api/v1/media/item%2F1/posters', $transport->requestAt(0)['url']);
        self::assertSame('/p/a.jpg', $result['current']);
        self::assertCount(1, $result['providers']);
        self::assertSame('tmdb', $result['providers'][0]['provider']);
        self::assertSame(
            ['url' => '/p/a.jpg', 'url_original' => '/p/a-orig.jpg', 'width' => 500, 'height' => 750, 'language' => 'en'],
            $result['providers'][0]['posters'][0],
        );
        self::assertNull(
            $result['providers'][0]['posters'][1]['language'],
            'a candidate without a language key coerces to null, never a missing key',
        );
    }

    public function testAlternatePostersToleratesDirtyRows(): void
    {
        $transport = (new FakeTransport())->json(200, [
            'providers' => [
                ['provider' => 'fanart', 'posters' => 'not-a-list'],
                ['provider' => 'tmdb', 'posters' => ['ghost-row', ['url' => '/p/a.jpg']]],
            ],
            'current' => 42,
        ]);

        $result = $this->await($this->clientWith($transport)->alternatePosters('m-1'));

        self::assertSame([], $result['providers'][0]['posters'], 'a non-list posters value is an empty candidate list');
        self::assertSame([['url' => '/p/a.jpg', 'url_original' => '', 'width' => 0, 'height' => 0, 'language' => null]], $result['providers'][1]['posters']);
        self::assertNull($result['current'], 'a non-string current value is null, never the raw scalar');
    }

    public function testAlternatePostersSkipsNonArrayProviderRows(): void
    {
        // The server sends a sequential list (MediaController::alternatePosters
        // appends), so mapList's array_map skip preserves the surviving list
        // indices; this pins the observable truth: ghost rows are absent.
        $transport = (new FakeTransport())->json(200, [
            'providers' => [
                ['provider' => 'tmdb', 'posters' => []],
                'ghost',
            ],
        ]);

        $result = $this->await($this->clientWith($transport)->alternatePosters('m-1'));

        self::assertCount(1, $result['providers']);
        self::assertSame('tmdb', $result['providers'][0]['provider']);
    }

    public function testAlternatePostersToleratesEmptyPayloads(): void
    {
        $transport = (new FakeTransport())->json(200, []);

        $result = $this->await($this->clientWith($transport)->alternatePosters('m-1'));

        self::assertSame([], $result['providers']);
        self::assertNull($result['current']);
    }

    // ---- envelope rails (S-admin-02 / phlix-console-admin-002) ----------
    //
    // Each case feeds the VERBATIM wire JSON of the owning phlix-server
    // controller and asserts the rail resolves non-empty. decode() strips
    // {success:true,data:...} centrally (src/Api/ApiClient.php), so the
    // closure body receives the UNWRAPPED payload; rails that still read
    // $body['data'] resolve silently empty — these pins convict that class.

    public function testMetricsSnapshotResolvesFromTheControllersVerbatimEnvelope(): void
    {
        // phlix-server MetricsController::snapshot (line :79): {success:true,data:{...}}
        $transport = (new FakeTransport())->json(200, [
            'success' => true,
            'data' => [
                'bytes_in_per_sec' => 1234.5,
                'bytes_out_per_sec' => 6789.0,
                'active_connections' => 3,
                'requests_per_sec' => 12.0,
            ],
        ]);

        $snapshot = $this->await($this->clientWith($transport)->metricsSnapshot(60));

        self::assertInstanceOf(MetricsSnapshot::class, $snapshot, 'the rail resolves across the DTO boundary');
        self::assertSame(1234.5, $snapshot->bytesInPerSec);
        self::assertSame(3, $snapshot->activeConnections);
        self::assertStringContainsString('/api/v1/admin/metrics/snapshot', $transport->requestAt(0)['url']);
        self::assertStringContainsString('window=60', $transport->requestAt(0)['url']);
    }

    public function testMetricsSnapshotToleratesAnEmptyDataPayload(): void
    {
        $transport = (new FakeTransport())->json(200, ['success' => true, 'data' => []]);

        $snapshot = $this->await($this->clientWith($transport)->metricsSnapshot());

        self::assertEquals(MetricsSnapshot::zero(), $snapshot, 'an empty snapshot decodes to the typed zeros, not an empty map');
    }

    public function testMetricsHistoryResolvesFromTheControllersVerbatimEnvelope(): void
    {
        // phlix-server MetricsController::history (line :101): {success:true,data:[...]}
        $transport = (new FakeTransport())->json(200, [
            'success' => true,
            'data' => [
                ['bucket' => '2026-12-01 10:00:00', 'bytes_in' => 1, 'bytes_out' => 2, 'requests' => 3, 'errors' => 0],
                ['bucket' => '2026-12-01 10:01:00', 'bytes_in' => 4, 'bytes_out' => 5, 'requests' => 6, 'errors' => 1],
            ],
        ]);

        $history = $this->await($this->clientWith($transport)->metricsHistory(60, 60));

        self::assertCount(2, $history, 'the stripped list must arrive, not an empty list');
        self::assertContainsOnlyInstancesOf(MetricBucket::class, $history);
        self::assertSame('2026-12-01 10:00:00', $history[0]->bucket);
        self::assertSame(6, $history[1]->requests);
    }

    public function testMetricsConnectionsResolvesFromTheControllersVerbatimEnvelope(): void
    {
        // phlix-server MetricsController::connections (line :120): {success:true,data:[...]}
        $transport = (new FakeTransport())->json(200, [
            'success' => true,
            'data' => [
                [
                    'id' => 'c-1', 'kind' => 'websocket', 'user_id' => 'joe',
                    'remote_ip' => '10.0.0.5', 'opened_at' => 1764576000,
                ],
            ],
        ]);

        $connections = $this->await($this->clientWith($transport)->metricsConnections(15));

        self::assertCount(1, $connections, 'the stripped list must arrive, not an empty list');
        self::assertContainsOnlyInstancesOf(ConnectionStat::class, $connections);
        self::assertSame('websocket', $connections[0]->kind);
        self::assertSame('joe', $connections[0]->userId);
        self::assertSame('10.0.0.5', $connections[0]->remoteIp);
        self::assertSame(1764576000, $connections[0]->openedAt);
    }

    public function testMetricsRoutesResolvesFromTheControllersVerbatimEnvelope(): void
    {
        // phlix-server MetricsController::routes (line :145): {success:true,data:[...]}
        $transport = (new FakeTransport())->json(200, [
            'success' => true,
            'data' => [
                ['route' => '/api/v1/media', 'method' => 'GET', 'request_count' => 90, 'error_count' => 2],
            ],
        ]);

        $routes = $this->await($this->clientWith($transport)->metricsRoutes(15, 20));

        self::assertCount(1, $routes, 'the stripped list must arrive, not an empty list');
        self::assertContainsOnlyInstancesOf(RouteStat::class, $routes);
        self::assertSame('/api/v1/media', $routes[0]->route);
        self::assertSame(90, $routes[0]->requestCount);
    }

    public function testWebhooksResolvesFromTheControllersVerbatimEnvelope(): void
    {
        // phlix-server AdminWebhooksController::listSubscriptions (:85-92):
        // {success:true,data:{subscriptions:[...],total:N}} — after the central
        // strip the closure body IS {subscriptions,total}. The wire row is
        // {id,url,events,is_active,created_at,updated_at} — there is no
        // 'enabled' key, and the DTO resolves `is_active` into ->active.
        $transport = (new FakeTransport())->json(200, [
            'success' => true,
            'data' => [
                'subscriptions' => [
                    [
                        'id' => 'w-1', 'url' => 'https://hook.example/ep',
                        'events' => ['item.added'], 'secret' => 'plain-secret',
                        'is_active' => true,
                    ],
                ],
                'total' => 1,
            ],
        ]);

        $rows = $this->await($this->clientWith($transport)->webhooks());

        self::assertCount(1, $rows, 'the stripped subscriptions list must arrive');
        self::assertContainsOnlyInstancesOf(WebhookSubscription::class, $rows);
        self::assertSame('https://hook.example/ep', $rows[0]->url);
        self::assertSame('********', $rows[0]->secret, 'masking still applies on the fixed path');
        self::assertTrue($rows[0]->active, 'the wire is_active flag resolves at the DTO boundary');
        self::assertStringContainsString('/api/v1/admin/webhooks/subscriptions', $transport->requestAt(0)['url']);
    }

    public function testWebhooksRailMasksPassThroughSecretsAndDropsNonArrayRows(): void
    {
        // The mask belt runs BEFORE the DTO: a raw secret value never reaches
        // a parsed row, and hostile non-array entries are dropped whole.
        $transport = (new FakeTransport())->json(200, [
            'success' => true,
            'data' => [
                'subscriptions' => [
                    'garbage',
                    ['id' => 'w-2', 'url' => "https://hook.example/\e[31mred", 'events' => [], 'secret' => 'live-value'],
                ],
                'total' => 1,
            ],
        ]);

        $rows = $this->await($this->clientWith($transport)->webhooks());

        self::assertCount(1, $rows, 'non-array rows are dropped');
        self::assertSame('********', $rows[0]->secret, 'a present secret arrives masked, never raw');
        self::assertStringNotContainsString('live-value', $rows[0]->secret);
        self::assertStringNotContainsString("\e[", $rows[0]->url, 'terminal bytes are neutralised at the DTO boundary');
        self::assertFalse($rows[0]->active, 'an absent is_active fails closed to false');
    }

    public function testWebhooksToleratesAMissingSubscriptionsKey(): void
    {
        $transport = (new FakeTransport())->json(200, ['success' => true, 'data' => ['total' => 0]]);

        self::assertSame([], $this->await($this->clientWith($transport)->webhooks()));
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

    public function testDuplicatesRailSanitizesNestedRowsAndDropsNonArrayGroups(): void
    {
        // S-admin-22c: the duplicate rows arrive as typed DTOs, so the rail
        // test pins the boundary result — hostile non-array group entries are
        // dropped, every typed string field is neutralised, and the nested
        // item shape is no longer reachable as raw arrays.
        $transport = (new FakeTransport())->json(200, [
            'groups' => [
                'not-a-group',
                [
                    'canonical_key' => 'imdb:tt0000001',
                    'type' => 'movie',
                    'library_id' => 'lib-1',
                    'primary' => ['id' => 'm-1', 'name' => "\e[31mHellsing", 'url' => 'https://a/\e]8;;x'],
                    'duplicates' => [
                        ['id' => 'm-2', 'name' => 'Hell["escaping"]\e[0m'],
                    ],
                ],
            ],
        ]);

        $groups = $this->await($this->clientWith($transport)->duplicates('lib-1'));

        self::assertContainsOnlyInstancesOf(DuplicateGroup::class, $groups);
        self::assertCount(1, $groups, 'non-array group entries are dropped');
        self::assertSame('imdb:tt0000001', $groups[0]->canonicalKey);
        self::assertStringNotContainsString("\e", $groups[0]->primary->name, 'escape bytes never reach a typed field');
        self::assertSame('Hellsing', $groups[0]->primary->name);
        self::assertStringNotContainsString("\e", $groups[0]->duplicates[0]->name);
        self::assertSame(['m-2'], $groups[0]->duplicateIds(), 'the merge arm reads typed ids');
    }

    public function testDuplicatesRailToleratesAMissingGroupsKey(): void
    {
        $transport = (new FakeTransport())->json(200, []);

        self::assertSame([], $this->await($this->clientWith($transport)->duplicates('lib-1')));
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

        self::assertSame('********', $config['client_secret'], 'the mask is byte-ident to the providers rail');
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
        // the write would overwrite the stored secret with '********'.
        $transport = (new FakeTransport())->json(200, ['message' => 'OIDC settings saved']);

        $message = $this->await($this->clientWith($transport)->saveOidcConfig([
            'enabled' => true,
            'client_id' => 'console',
            'client_secret' => '',
        ]));

        self::assertSame('OIDC settings saved', $message);
        $request = $transport->requestAt(0);
        self::assertStringEndsWith('/api/v1/admin/auth-providers/oidc/config', $request['url']);
        self::assertStringNotContainsString('********', (string) $request['body'], 'the mask never leaks into the write');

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

        self::assertSame('********', $config['bind_pw']);
        self::assertSame('ldap://dir.example', $config['server']);
    }

    public function testSaveLdapConfigForwardsABlankBindPasswordVerbatim(): void
    {
        $transport = (new FakeTransport())->json(200, ['message' => 'LDAP settings saved']);

        $this->await($this->clientWith($transport)->saveLdapConfig(['bind_pw' => '', 'server' => 'ldap://dir.example']));

        $request = $transport->requestAt(0);
        self::assertStringEndsWith('/api/v1/admin/auth-providers/ldap/config', $request['url']);
        self::assertStringNotContainsString('********', (string) $request['body']);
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

        self::assertSame('********', $config['client_secret']);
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
        self::assertStringNotContainsString('********', (string) $request['body']);
        $posted = json_decode((string) $request['body'], true);
        self::assertSame('ghp_new', $posted['client_secret']);
    }

    public function testWatchHistoryResolvesFromTheControllersVerbatimEnvelope(): void
    {
        // phlix-server WatchHistoryController (:69-73): {success:true,data:[...],count:N}
        // — after the strip the closure body is the row list itself (count discarded).
        $transport = (new FakeTransport())->json(200, [
            'success' => true,
            'data' => [
                [
                    'id' => 'wh-1',
                    'media_item_id' => 'm-1',
                    'media_name' => 'Heat',
                    'media_type' => 'movie',
                    'user_id' => 'u-1',
                    'username' => 'joe',
                    'last_watched_at' => '2026-12-01 09:00:00',
                    'playback_status' => 'completed',
                ],
            ],
            'count' => 1,
        ]);

        $entries = $this->await($this->clientWith($transport)->watchHistory());

        self::assertCount(1, $entries, 'the stripped row list must arrive, not an empty list');
        self::assertInstanceOf(WatchHistoryEntry::class, $entries[0]);
        self::assertSame('joe', $entries[0]->username);
        self::assertSame('Heat', $entries[0]->mediaName);
        self::assertStringContainsString('/api/v1/admin/watch-history', $transport->requestAt(0)['url']);
        self::assertStringContainsString('limit=50', $transport->requestAt(0)['url']);
    }

    public function testWatchHistoryToleratesAnEmptyDataList(): void
    {
        $transport = (new FakeTransport())->json(200, ['success' => true, 'data' => [], 'count' => 0]);

        self::assertSame([], $this->await($this->clientWith($transport)->watchHistory()));
    }

    // ---- bare {data:...} stats rails (S-admin-02 shape pins) ------------
    //
    // phlix-server StatsController emits BARE {data:[...]} bodies with NO
    // success key (StatsController.php:72/:107/:134/:151) — decode() passes
    // them through, so the data key legitimately lives on the closure body.
    // These pins lock that contract so a future envelope migration cannot
    // silently re-wrap or strip these reads.

    public function testStatsPlaybackResolvesFromTheControllersBareDataShape(): void
    {
        $transport = (new FakeTransport())->json(200, [
            'data' => [
                ['date' => '2026-12-01', 'play_count' => 3, 'total_duration' => 100, 'completed_count' => 2],
            ],
        ]);

        $rows = $this->await($this->clientWith($transport)->statsPlayback('-7 days', 'now'));

        self::assertCount(1, $rows);
        self::assertSame('2026-12-01', $rows[0]['date']);
        self::assertSame(3, $rows[0]['play_count']);
        self::assertStringContainsString('/api/v1/admin/stats/playback', $transport->requestAt(0)['url']);
        self::assertStringContainsString('from=-7+days', $transport->requestAt(0)['url']);
    }

    public function testStatsTopUsersResolvesFromTheControllersBareDataShape(): void
    {
        $transport = (new FakeTransport())->json(200, [
            'data' => [
                ['user_id' => 'u-1', 'total_watch_time' => 4000, 'play_count' => 10],
            ],
        ]);

        $rows = $this->await($this->clientWith($transport)->statsTopUsers(10, '-30 days'));

        self::assertCount(1, $rows);
        self::assertSame('u-1', $rows[0]['user_id']);
        self::assertSame(4000, $rows[0]['total_watch_time']);
    }

    public function testStatsTopMediaResolvesFromTheControllersBareDataShape(): void
    {
        $transport = (new FakeTransport())->json(200, [
            'data' => [
                ['media_item_id' => 'm-2', 'play_count' => 7, 'total_duration' => 300],
            ],
        ]);

        $rows = $this->await($this->clientWith($transport)->statsTopMedia());

        self::assertCount(1, $rows);
        self::assertSame('m-2', $rows[0]['media_item_id']);
    }

    public function testStatsStorageResolvesRowsAndTheCurrentStubShape(): void
    {
        // Routed note: StatsController::storage (:151) is a hardcoded {data:[]}
        // stub SERVER-side (owning step stays in phlix-server); the client rail
        // must keep reading the documented bare shape and resolve empty on the stub.
        $stub = $this->await($this->clientWith((new FakeTransport())->json(200, ['data' => []]))->statsStorage());
        self::assertSame([], $stub);

        $rows = $this->await($this->clientWith((new FakeTransport())->json(200, [
            'data' => [
                [
                    'id' => 's-1',
                    'recorded_at' => '2026-12-01 00:00:00',
                    'library_id' => 'l-1',
                    'media_type' => 'movie',
                    'item_count' => 42,
                    'total_bytes' => 1 << 30,
                    'transcode_cache_bytes' => 7,
                ],
            ],
        ]))->statsStorage());

        self::assertCount(1, $rows);
        self::assertSame(42, $rows[0]['item_count']);
        self::assertSame(1 << 30, $rows[0]['total_bytes']);
    }

    // ---- success prose transport seam (R-011) --------------------------

    public function testSuccessProsePrefersTheServerMessageAndCuratesOnlyOnSilence(): void
    {
        // [review phlix-console-admin-034] server prose rides first even when it
        // words the event differently than the curated sentence; the curated one
        // appears only when the body is silent.
        $spoken = $this->await($this->clientWith(
            (new FakeTransport())->json(200, ['message' => 'Trakt tokens cleared for user bob']),
        )->disconnectTrakt());
        self::assertSame('Trakt tokens cleared for user bob', $spoken);

        $silent = $this->await($this->clientWith(
            (new FakeTransport())->json(200, ['success' => true]),
        )->disconnectTrakt());
        self::assertSame('Trakt disconnected', $silent);

        $blank = $this->await($this->clientWith(
            (new FakeTransport())->json(200, ['message' => '']),
        )->disconnectTrakt());
        self::assertSame('Trakt disconnected', $blank, 'an empty message is silence, not prose');
    }

    public function testSubdomainClaimPrefersTheServerMessageThenDerives(): void
    {
        // [review phlix-console-admin-034] this site used to discard the server
        // prose entirely; the derivation ('Claimed {fqdn}' / 'Subdomain claimed')
        // stays only as the on-silence fallback.
        $spoken = $this->await($this->clientWith(
            (new FakeTransport())->json(200, ['message' => 'Your subdomain is live', 'fqdn' => 'my.phlix.is']),
        )->subdomainClaim());
        self::assertSame('Your subdomain is live', $spoken);

        $derived = $this->await($this->clientWith(
            (new FakeTransport())->json(200, ['fqdn' => 'my.phlix.is']),
        )->subdomainClaim());
        self::assertSame('Claimed my.phlix.is', $derived);

        $bare = $this->await($this->clientWith(
            (new FakeTransport())->json(200, []),
        )->subdomainClaim());
        self::assertSame('Subdomain claimed', $bare);
    }

    // ---- admin rails coverage fill (S-admin-15 / phlix-console-admin-021) ----

    /**
     * A client whose token has NO refresh half: retryOnAuthError() skips the
     * refresh dance and re-surfaces the 401 as an AuthError immediately, so
     * the propagation legs below exercise the real single-request path
     * (same shape as the startDlna 401 test above).
     */
    private function sessionExpiredClientWith(FakeTransport $transport): AdminClient
    {
        $api = new ApiClient(self::BASE, $transport);
        $api->setToken(new TokenBundle('access-1', '', 'Bearer', time() + 3600));

        return new AdminClient($api);
    }

    public function testDeleteLibrarySendsDeleteAndResolvesTheMessage(): void
    {
        $transport = (new FakeTransport())->json(200, ['message' => 'Library deleted']);

        $message = $this->await($this->clientWith($transport)->deleteLibrary('lib-7'));

        self::assertSame('Library deleted', $message);
        self::assertSame('DELETE', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/libraries/lib-7', $transport->requestAt(0)['url']);
    }

    public function testDeleteLibrarySurfacesTheServerErrorOnA404(): void
    {
        $transport = (new FakeTransport())->json(404, ['error' => 'Library not found']);

        $error = $this->awaitError($this->clientWith($transport)->deleteLibrary('lib-7'));

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame('Library not found', $error->getMessage());
        self::assertSame(404, $error->statusCode);
    }

    public function testDeleteLibraryPropagatesAnAuthErrorUntouched(): void
    {
        $transport = (new FakeTransport())->json(401, ['error' => 'Unauthorized']);

        $error = $this->awaitError($this->sessionExpiredClientWith($transport)->deleteLibrary('lib-7'));

        self::assertInstanceOf(\Phlix\Console\Api\AuthError::class, $error);
    }

    public function testLibraryMaintenanceRailsPostTheirEnqueuePathAndResolveTheMessage(): void
    {
        // The three scan-family enqueues share the private enqueue() hop: POST
        // on /api/v1/libraries/{id}/<verb> resolving the server's 202 `message`.
        $prune = (new FakeTransport())->json(202, ['job_id' => 'job-1', 'status' => 'queued', 'message' => 'Prune queued']);
        self::assertSame('Prune queued', $this->await($this->clientWith($prune)->pruneLibrary('lib-7')));
        self::assertSame('POST', $prune->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/libraries/lib-7/prune', $prune->requestAt(0)['url']);

        $meta = (new FakeTransport())->json(202, ['job_id' => 'job-2', 'status' => 'queued', 'message' => 'Metadata reset queued']);
        self::assertSame('Metadata reset queued', $this->await($this->clientWith($meta)->clearMetadata('lib-7')));
        self::assertStringContainsString('/api/v1/libraries/lib-7/clear-metadata', $meta->requestAt(0)['url']);

        $art = (new FakeTransport())->json(202, ['job_id' => 'job-3', 'status' => 'queued', 'message' => 'Artwork cache cleared']);
        self::assertSame('Artwork cache cleared', $this->await($this->clientWith($art)->clearArtwork('lib-7')));
        self::assertStringContainsString('/api/v1/libraries/lib-7/clear-artwork', $art->requestAt(0)['url']);
    }

    public function testLibraryMaintenanceRailsSurfaceTheServerErrorOnA422(): void
    {
        $transport = (new FakeTransport())->json(422, ['error' => 'A scan is already running for this library']);

        $error = $this->awaitError($this->clientWith($transport)->pruneLibrary('lib-7'));

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame('A scan is already running for this library', $error->getMessage());

        $again = (new FakeTransport())->json(422, ['error' => 'A scan is already running for this library']);

        $error = $this->awaitError($this->clientWith($again)->clearMetadata('lib-7'));

        self::assertSame('A scan is already running for this library', $error->getMessage());
    }

    public function testDeleteAllLibraryItemsSendsTheConfirmFlagAndResolvesTheMessage(): void
    {
        // LANDMINE: the wipe rail carries its confirm flag as a QUERY parameter
        // (send's third hop), not a JSON body — the server's 400
        // 'library.delete_all.confirm_required' guard depends on that spelling.
        $transport = (new FakeTransport())->json(202, ['job_id' => 'job-9', 'status' => 'queued', 'message' => 'Item deletion queued']);

        $message = $this->await($this->clientWith($transport)->deleteAllLibraryItems('lib-7'));

        self::assertSame('Item deletion queued', $message);
        self::assertSame('POST', $transport->requestAt(0)['method']);
        $url = $transport->requestAt(0)['url'];
        self::assertStringContainsString('/api/v1/libraries/lib-7/delete-all', $url);
        self::assertStringContainsString('confirm=true', $url);
    }

    public function testDeleteAllLibraryItemsPropagatesAnAuthErrorUntouched(): void
    {
        $transport = (new FakeTransport())->json(401, ['error' => 'Unauthorized']);

        $error = $this->awaitError($this->sessionExpiredClientWith($transport)->deleteAllLibraryItems('lib-7'));

        self::assertInstanceOf(\Phlix\Console\Api\AuthError::class, $error);
    }

    public function testCreateWebhookPostsUrlAndEventsAndPrefersServerProse(): void
    {
        $transport = (new FakeTransport())->json(200, ['message' => 'Subscription created for media.added']);

        $message = $this->await($this->clientWith($transport)->createWebhook('https://hook.example', ['media.added']));

        self::assertSame('Subscription created for media.added', $message, 'server prose rides first (R-011 law)');
        self::assertSame('POST', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/admin/webhooks/subscriptions', $transport->requestAt(0)['url']);
        self::assertSame(
            ['url' => 'https://hook.example', 'events' => ['media.added']],
            json_decode($transport->requestAt(0)['body'], true),
        );
    }

    public function testCreateWebhookCuratesTheAcknowledgementOnSilence(): void
    {
        $transport = (new FakeTransport())->json(200, ['success' => true]);

        self::assertSame('Webhook created', $this->await($this->clientWith($transport)->createWebhook('https://hook.example', [])));
    }

    public function testCreateWebhookSurfacesTheValidationErrorOnA422(): void
    {
        $transport = (new FakeTransport())->json(422, ['error' => 'The webhook url must be https.']);

        $error = $this->awaitError($this->clientWith($transport)->createWebhook('http://hook.example', []));

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame('The webhook url must be https.', $error->getMessage());
        self::assertSame(422, $error->statusCode);
    }

    public function testDeleteWebhookResolvesNullOnTheNoContentAck(): void
    {
        $transport = (new FakeTransport())->json(204, []);

        self::assertNull($this->await($this->clientWith($transport)->deleteWebhook('wh-1')));
        self::assertSame('DELETE', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/admin/webhooks/subscriptions/wh-1', $transport->requestAt(0)['url']);
    }

    public function testDeleteWebhookSurfacesTheServerErrorOnA404(): void
    {
        $transport = (new FakeTransport())->json(404, ['error' => 'Subscription not found']);

        $error = $this->awaitError($this->clientWith($transport)->deleteWebhook('wh-1'));

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame('Subscription not found', $error->getMessage());
    }

    public function testDeleteWebhookPropagatesAnAuthErrorUntouched(): void
    {
        $transport = (new FakeTransport())->json(401, ['error' => 'Unauthorized']);

        $error = $this->awaitError($this->sessionExpiredClientWith($transport)->deleteWebhook('wh-1'));

        self::assertInstanceOf(\Phlix\Console\Api\AuthError::class, $error);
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

    public function testDisconnectLastfmPrefersServerProseAndCuratesOnlyOnSilence(): void
    {
        // R-011 law mirrored onto the Last.fm half of the services pair.
        $spoken = (new FakeTransport())->json(200, ['message' => 'Last.fm session revoked for user bob']);

        self::assertSame(
            'Last.fm session revoked for user bob',
            $this->await($this->clientWith($spoken)->disconnectLastfm()),
        );
        self::assertSame('POST', $spoken->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/admin/services/lastfm/disconnect', $spoken->requestAt(0)['url']);

        $blank = (new FakeTransport())->json(200, ['message' => '']);
        self::assertSame('Last.fm disconnected', $this->await($this->clientWith($blank)->disconnectLastfm()));
    }

    public function testDisconnectLastfmPropagatesAnAuthErrorUntouched(): void
    {
        $transport = (new FakeTransport())->json(401, ['error' => 'Unauthorized']);

        $error = $this->awaitError($this->sessionExpiredClientWith($transport)->disconnectLastfm());

        self::assertInstanceOf(\Phlix\Console\Api\AuthError::class, $error);
    }

    public function testHubPairPostsTheDraftIdentityAndResolvesTheClaimTuple(): void
    {
        $transport = (new FakeTransport())->json(200, [
            'success' => true,
            'claimCode' => '492-117',
            'claimId' => 'cl-1',
            'expiresIn' => 300,
        ]);

        $claim = $this->await($this->clientWith($transport)->hubPair('https://hub.example', 'living-room'));

        self::assertSame(['claimCode' => '492-117', 'claimId' => 'cl-1', 'expiresIn' => 300], $claim);
        self::assertSame('POST', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/admin/remote/hub/pair', $transport->requestAt(0)['url']);
        self::assertSame(
            ['hubUrl' => 'https://hub.example', 'serverName' => 'living-room'],
            json_decode($transport->requestAt(0)['body'], true),
        );
    }

    public function testHubPairDefaultsTheServerNameWhenTheScreenOmitsIt(): void
    {
        $transport = (new FakeTransport())->json(200, ['success' => true, 'claimCode' => '111-111']);

        $claim = $this->await($this->clientWith($transport)->hubPair('https://hub.example'));

        self::assertSame(['claimCode' => '111-111', 'claimId' => '', 'expiresIn' => 600], $claim, 'missing fields coerce, never crash');
        self::assertSame(
            ['hubUrl' => 'https://hub.example', 'serverName' => 'Phlix Server'],
            json_decode($transport->requestAt(0)['body'], true),
        );
    }

    public function testHubPairSurfacesTheFriendlyBodyMessageOnA502NotTheGenericHttpText(): void
    {
        // LANDMINE: remote failure bodies ride `message`; without the friendly
        // re-throw binder decode() would surface "Request failed (HTTP 502)".
        $transport = (new FakeTransport())->json(502, ['success' => false, 'message' => 'Hub rejected the pairing request']);

        $error = $this->awaitError($this->clientWith($transport)->hubPair('https://hub.example'));

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame('Hub rejected the pairing request', $error->getMessage());
        self::assertSame(502, $error->statusCode);
    }

    public function testHubPairFallsBackToTheErrorKeyOnA403(): void
    {
        $transport = (new FakeTransport())->json(403, ['success' => false, 'error' => 'Remote access is disabled on this server']);

        $error = $this->awaitError($this->clientWith($transport)->hubPair('https://hub.example'));

        self::assertSame('Remote access is disabled on this server', $error->getMessage());
    }

    public function testHubPairPropagatesAnAuthErrorUntouched(): void
    {
        $transport = (new FakeTransport())->json(401, ['error' => 'Unauthorized']);

        $error = $this->awaitError($this->sessionExpiredClientWith($transport)->hubPair('https://hub.example'));

        self::assertInstanceOf(\Phlix\Console\Api\AuthError::class, $error, 'session expiry stays distinguishable from a pairing failure');
    }

    public function testHubPollResolvesThePairedTuple(): void
    {
        $transport = (new FakeTransport())->json(200, [
            'success' => true,
            'paired' => true,
            'serverId' => 'srv-9',
            'token' => 'jwt-1',
        ]);

        $result = $this->await($this->clientWith($transport)->hubPoll('cl-1', 'https://hub.example'));

        self::assertSame(['paired' => true, 'serverId' => 'srv-9'], $result);
        self::assertSame('POST', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/admin/remote/hub/poll', $transport->requestAt(0)['url']);
        self::assertSame(
            ['claimId' => 'cl-1', 'hubUrl' => 'https://hub.example'],
            json_decode($transport->requestAt(0)['body'], true),
        );
    }

    public function testHubPollSurfacesThePendingClaimAsAFriendlyApiError(): void
    {
        // A still-pending claim answers HTTP 200 with {success:false,message};
        // decode() throws at the SAME status and the binder keeps the prose.
        $transport = (new FakeTransport())->json(200, ['success' => false, 'message' => 'Claim is still pending.']);

        $error = $this->awaitError($this->clientWith($transport)->hubPoll('cl-1', 'https://hub.example'));

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame('Claim is still pending.', $error->getMessage());
        self::assertSame(200, $error->statusCode);
    }

    public function testMergePostsTheIdSetAndResolvesTheCounters(): void
    {
        $transport = (new FakeTransport())->json(200, ['moved' => 2, 'deleted' => 2]);

        $counts = $this->await($this->clientWith($transport)->merge('m-1', ['m-2', 'm-3']));

        self::assertSame(['moved' => 2, 'deleted' => 2], $counts);
        self::assertSame('POST', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/admin/media/merge', $transport->requestAt(0)['url']);
        self::assertSame(
            ['primary_id' => 'm-1', 'duplicate_ids' => ['m-2', 'm-3']],
            json_decode($transport->requestAt(0)['body'], true),
        );
    }

    public function testMergeSurfacesTheSameLibraryGuardOnA400(): void
    {
        $transport = (new FakeTransport())->json(400, ['error' => 'All merge items must be in the same library.']);

        $error = $this->awaitError($this->clientWith($transport)->merge('m-1', ['m-9']));

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame('All merge items must be in the same library.', $error->getMessage());
        self::assertSame(400, $error->statusCode);
    }

    public function testMergePropagatesAnAuthErrorUntouched(): void
    {
        $transport = (new FakeTransport())->json(401, ['error' => 'Unauthorized']);

        $error = $this->awaitError($this->sessionExpiredClientWith($transport)->merge('m-1', ['m-2']));

        self::assertInstanceOf(\Phlix\Console\Api\AuthError::class, $error);
    }

    public function testRestartServerPropagatesAnAuthErrorUntouched(): void
    {
        $transport = (new FakeTransport())->json(401, ['error' => 'Unauthorized']);

        $error = $this->awaitError($this->sessionExpiredClientWith($transport)->restartServer());

        self::assertInstanceOf(\Phlix\Console\Api\AuthError::class, $error);
    }

    public function testRestartServerSurfacesTheAdminGuardOnA403(): void
    {
        $transport = (new FakeTransport())->json(403, ['error' => 'Admin access required']);

        $error = $this->awaitError($this->clientWith($transport)->restartServer());

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame('Admin access required', $error->getMessage());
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
