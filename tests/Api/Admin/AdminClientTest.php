<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Api\Admin;

use Phlix\Console\Api\Admin\AdminClient;
use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\ApiError;
use Phlix\Console\Api\Dto\Admin\AdminUser;
use Phlix\Console\Api\Dto\Admin\Parental\AccessSchedule;
use Phlix\Console\Api\Dto\Admin\Parental\ProfileStreamLimit;
use Phlix\Console\Api\Dto\Admin\Parental\ProfileTag;
use Phlix\Console\Api\Dto\Admin\DlnaServerStatus;
use Phlix\Console\Api\Dto\Admin\DuplicateGroup;
use Phlix\Console\Api\Dto\Admin\PortForwardCandidate;
use Phlix\Console\Api\Dto\Admin\Profile;
use Phlix\Console\Api\Dto\Admin\RemoteAccessStatus;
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

    private function clientWith(FakeTransport $transport): AdminClient
    {
        $api = new ApiClient(self::BASE, $transport);
        $api->setToken(new TokenBundle('access-1', 'refresh-1', 'Bearer', time() + 3600));

        return new AdminClient($api);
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

    // ---- server settings -----------------------------------------------

    private function settingsEnvelope(): array
    {
        return $this->envelope([
            'settings' => ['theme' => 'dark', 'port' => 8096, 'debug' => true],
            'types' => ['theme' => 'string', 'port' => 'int', 'debug' => 'bool'],
            'overridden' => ['port'],
        ]);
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

    // ---- envelope rails (S-admin-02 / phlix-console-admin-002) ----------
    //
    // Each case feeds the VERBATIM wire JSON of the owning phlix-server
    // controller and asserts the rail resolves non-empty. decode() strips
    // {success:true,data:...} centrally (src/Api/ApiClient.php), so the
    // closure body receives the UNWRAPPED payload; rails that still read
    // $body['data'] resolve silently empty — these pins convict that class.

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

    //
    // phlix-server StatsController emits BARE {data:[...]} bodies with NO
    // success key (StatsController.php:72/:107/:134/:151) — decode() passes
    // them through, so the data key legitimately lives on the closure body.
    // These pins lock that contract so a future envelope migration cannot
    // silently re-wrap or strip these reads.

    // ---- success prose transport seam (R-011) --------------------------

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
