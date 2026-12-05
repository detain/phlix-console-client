<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Api\Admin;

use Phlix\Console\Api\Admin\AdminClient;
use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\ApiError;
use Phlix\Console\Api\Dto\Admin\Parental\AccessSchedule;
use Phlix\Console\Api\Dto\Admin\Parental\ProfileStreamLimit;
use Phlix\Console\Api\Dto\Admin\Parental\ProfileTag;
use Phlix\Console\Api\Dto\Admin\PortForwardCandidate;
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

    public function testRemoteStatusSingleLegFailureFallsBackToThatSubArea(): void
    {
        // [phlix-console-admin-044] a failed leg must not sink the other three:
        // the relay leg 500s, everything else still assembles, and the relay
        // sub-area lands on its tolerant unconnected/inactive default.
        $transport = (new FakeTransport())
            ->json(200, ['paired' => true, 'serverId' => 'srv-9', 'hubUrl' => 'https://hub.example'])
            ->json(200, ['claimed' => true, 'subdomain' => 'myserver', 'fqdn' => 'myserver.phlix.tv'])
            ->json(500, ['success' => false, 'message' => 'Failed to load relay status.'])
            ->json(200, ['enabled' => false]);

        $status = $this->await($this->clientWith($transport)->remoteStatus());

        self::assertInstanceOf(RemoteAccessStatus::class, $status);
        self::assertTrue($status->hub->paired, 'the surviving hub leg still renders');
        self::assertTrue($status->subdomain->claimed);
        self::assertFalse($status->relay->connected, 'the failed relay leg falls back to its tolerant default');
        self::assertFalse($status->relay->active);
        self::assertFalse($status->portForward->enabled);
    }

    public function testRemoteStatusRejectsWhenEveryLegFails(): void
    {
        // Total wipeout still rejects — the screen keeps its single error +
        // retry + session-expiry path for the dead-server case.
        $transport = (new FakeTransport())
            ->json(500, ['success' => false, 'message' => 'nope'])
            ->json(500, ['success' => false, 'message' => 'nope'])
            ->json(500, ['success' => false, 'message' => 'nope'])
            ->json(500, ['success' => false, 'message' => 'nope']);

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

    public function testParentalRailsUrlEncodeTheProfileIdPathSegment(): void
    {
        // [phlix-console-admin-040] profile ids are opaque strings — a '/' must
        // not splice an extra segment and a ' ' must not split the path. Every
        // rail below must carry the SAME rawurlencoded segment; the existing
        // 'p-42' pins are the unchanged-direction belt (encoding is a no-op on
        // ids that need none).
        $encoded = 'p%2042%2Fx';
        $cases = [
            'profileSchedules' => [
                (new FakeTransport())->json(200, []),
                static fn (AdminClient $c) => $c->profileSchedules('p 42/x'),
            ],
            'createProfileSchedule' => [
                (new FakeTransport())->json(201, ['message' => 'Schedule created']),
                static fn (AdminClient $c) => $c->createProfileSchedule('p 42/x', 'N', '18:00:00', '22:00:00', ['mon'], true),
            ],
            'deleteProfileSchedule' => [
                (new FakeTransport())->json(200, ['message' => 'Schedule deleted']),
                static fn (AdminClient $c) => $c->deleteProfileSchedule('p 42/x', 1),
            ],
            'profileTags' => [
                (new FakeTransport())->json(200, []),
                static fn (AdminClient $c) => $c->profileTags('p 42/x'),
            ],
            'addProfileTag' => [
                (new FakeTransport())->json(201, ['message' => 'Tag added']),
                static fn (AdminClient $c) => $c->addProfileTag('p 42/x', 'restricted', 'blocked'),
            ],
            'deleteProfileTag' => [
                (new FakeTransport())->json(200, ['message' => 'Tag removed']),
                static fn (AdminClient $c) => $c->deleteProfileTag('p 42/x', 1),
            ],
            'profileStreamLimits' => [
                new FakeTransport(),
                static fn (AdminClient $c) => $c->profileStreamLimits('p 42/x'),
            ],
            'updateProfileStreamLimits' => [
                (new FakeTransport())->json(200, ['message' => 'Stream limits updated']),
                static fn (AdminClient $c) => $c->updateProfileStreamLimits('p 42/x', 5, 2000),
            ],
        ];

        foreach ($cases as $rail => [$transport, $call]) {
            /** @var FakeTransport $transport */
            $this->await($call($this->clientWith($transport)));
            $url = $transport->requestAt(0)['url'];
            self::assertStringContainsString('/api/v1/profiles/' . $encoded, $url, $rail . ' must carry the encoded segment');
            self::assertStringNotContainsString('/api/v1/profiles/p 42', $url, $rail . ' must not leak a raw space');
            self::assertStringNotContainsString('/api/v1/profiles/p 42/x/', $url, $rail . ' must not splice the slash');
        }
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

    public function testHubPollCoercesTheStringFalsePairedFlag(): void
    {
        // [phlix-console-admin-039] a real server answers `paired` as the STRING
        // 'false'; a (bool) cast would call that truthy and report a phantom
        // pairing. Coerce::bool is the SSOT: 'false'/0/'' are false, 'true'/'1'
        // are true, and the optional serverId is omitted when absent-or-empty.
        $transport = (new FakeTransport())->json(200, ['success' => true, 'paired' => 'false']);

        $result = $this->await($this->clientWith($transport)->hubPoll('cl-1', 'https://hub.example'));

        self::assertFalse($result['paired'], "the string 'false' must not cast to true");
        self::assertArrayNotHasKey('serverId', $result, 'an absent serverId is not advertised as present-and-empty');
    }

    public function testHubPollCoercesTruthyPairedFlags(): void
    {
        // The both-directions belt: 'true' and numeric 1 read as paired.
        foreach (['true', 1, '1'] as $truthy) {
            $transport = (new FakeTransport())->json(200, [
                'success' => true,
                'paired' => $truthy,
                'serverId' => 'srv-9',
            ]);

            $result = $this->await($this->clientWith($transport)->hubPoll('cl-1', 'https://hub.example'));

            self::assertTrue($result['paired'], 'paired=' . var_export($truthy, true) . ' must read as paired');
            self::assertSame('srv-9', $result['serverId']);
        }
    }

    public function testHubPollOmitsServerIdWhenEmpty(): void
    {
        $transport = (new FakeTransport())->json(200, ['success' => true, 'paired' => true, 'serverId' => '']);

        $result = $this->await($this->clientWith($transport)->hubPoll('cl-1', 'https://hub.example'));

        self::assertTrue($result['paired']);
        self::assertArrayNotHasKey('serverId', $result, 'an empty serverId keeps the key genuinely optional');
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
