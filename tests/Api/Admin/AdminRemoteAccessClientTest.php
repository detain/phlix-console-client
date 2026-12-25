<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Api\Admin;

use Phlix\Console\Api\Admin\AdminRemoteAccessClient;
use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\ApiError;
use Phlix\Console\Api\Dto\Admin\PortForwardCandidate;
use Phlix\Console\Api\Dto\Admin\RemoteAccessStatus;
use Phlix\Console\Config\TokenBundle;
use Phlix\Console\Tests\Api\FakeTransport;
use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use React\Promise\PromiseInterface;

final class AdminRemoteAccessClientTest extends TestCase
{
    private const BASE = 'https://srv.example';

    /** Wrap a `data` payload in the server's `{success, data, count}` envelope. */

    private function envelope(mixed $data): array
    {
        return ['success' => true, 'data' => $data, 'count' => is_array($data) ? count($data) : 1];
    }

    private function clientWith(FakeTransport $transport): AdminRemoteAccessClient
    {
        $api = new ApiClient(self::BASE, $transport);
        $api->setToken(new TokenBundle('access-1', 'refresh-1', 'Bearer', time() + 3600));

        return new AdminRemoteAccessClient($api);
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

    public function testRemoteStatusHubLegFailureFallsBackToTheUnpairedDefault(): void
    {
        // [phlix-console-admin-020] per-leg error pin: the hub leg 500s, the
        // hub sub-area lands on its tolerant unpaired default, and the other
        // three legs still assemble.
        $transport = (new FakeTransport())
            ->json(500, ['success' => false, 'message' => 'nope'])
            ->json(200, ['claimed' => true, 'subdomain' => 'myserver', 'fqdn' => 'myserver.phlix.tv'])
            ->json(200, ['connected' => true, 'active' => true])
            ->json(200, ['enabled' => true, 'externalPort' => 32400]);

        $status = $this->await($this->clientWith($transport)->remoteStatus());

        self::assertFalse($status->hub->paired, 'the failed hub leg falls back to its unpaired default');
        self::assertTrue($status->subdomain->claimed, 'the surviving subdomain leg still renders');
        self::assertTrue($status->relay->connected);
        self::assertTrue($status->portForward->enabled);
        self::assertSame(4, $transport->requestCount(), 'the failure does not skip the sibling legs');
    }

    public function testRemoteStatusSubdomainLegFailureFallsBackToTheUnclaimedDefault(): void
    {
        // [phlix-console-admin-020] per-leg error pin: the subdomain leg 500s,
        // the subdomain sub-area lands on its tolerant unclaimed default, and
        // the other three legs still assemble.
        $transport = (new FakeTransport())
            ->json(200, ['paired' => true, 'serverId' => 'srv-9'])
            ->json(500, ['success' => false, 'message' => 'nope'])
            ->json(200, ['connected' => true, 'active' => true])
            ->json(200, ['enabled' => true]);

        $status = $this->await($this->clientWith($transport)->remoteStatus());

        self::assertTrue($status->hub->paired);
        self::assertFalse($status->subdomain->claimed, 'the failed subdomain leg falls back to its unclaimed default');
        self::assertNull($status->subdomain->subdomain);
        self::assertTrue($status->relay->connected);
        self::assertTrue($status->portForward->enabled);
    }

    public function testRemoteStatusPortForwardLegFailureFallsBackToTheDisabledDefault(): void
    {
        // [phlix-console-admin-020] per-leg error pin: the port-forward leg
        // 500s, the port-forward sub-area lands on its tolerant disabled
        // default, and the other three legs still assemble.
        $transport = (new FakeTransport())
            ->json(200, ['paired' => true, 'serverId' => 'srv-9'])
            ->json(200, ['claimed' => true, 'fqdn' => 'myserver.phlix.tv'])
            ->json(200, ['connected' => true, 'active' => true])
            ->json(500, ['success' => false, 'message' => 'nope']);

        $status = $this->await($this->clientWith($transport)->remoteStatus());

        self::assertTrue($status->hub->paired);
        self::assertTrue($status->subdomain->claimed);
        self::assertTrue($status->relay->connected);
        self::assertFalse(
            $status->portForward->enabled,
            'the failed port-forward leg falls back to its disabled default',
        );
        self::assertNull($status->portForward->externalPort);
    }

    public function testRemoteStatusAuthErrorOnOneLegRejectsTheFanOutAfterEveryLegSettles(): void
    {
        // [phlix-console-admin-043] session expiry stays global but no longer
        // aborts sibling aggregation: every leg is dispatched and settles, and
        // the join then re-surfaces the AuthError UNTOUCHED for the screen's
        // session-expiry translation. An empty refresh token keeps the 401 out
        // of ApiClient's refresh-and-retry ladder (the same seam the
        // remoteAction auth pin uses).
        $transport = (new FakeTransport())
            ->json(401, ['error' => 'Unauthorized'])
            ->json(200, ['claimed' => true, 'fqdn' => 'myserver.phlix.tv'])
            ->json(200, ['connected' => true, 'active' => true])
            ->json(200, ['enabled' => true]);
        $api = new ApiClient(self::BASE, $transport);
        $api->setToken(new TokenBundle('access-1', '', 'Bearer', time() + 3600));

        $error = $this->awaitError((new AdminRemoteAccessClient($api))->remoteStatus());

        self::assertInstanceOf(\Phlix\Console\Api\AuthError::class, $error);
        self::assertSame(4, $transport->requestCount(), 'no sibling leg is abandoned mid-flight');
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

        $error = $this->awaitError((new AdminRemoteAccessClient($api))->relayEnable());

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

        $error = $this->awaitError((new AdminRemoteAccessClient($api))->portForwardCandidates());

        self::assertInstanceOf(\Phlix\Console\Api\AuthError::class, $error);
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
