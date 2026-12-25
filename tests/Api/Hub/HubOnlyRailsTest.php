<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Api\Hub;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\ApiError;
use Phlix\Console\Api\Hub\HubClient;
use Phlix\Console\Config\TokenBundle;
use Phlix\Console\Tests\Api\FakeTransport;
use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use React\Promise\PromiseInterface;

/**
 * Red-first pins for the hub-only rails guard [phlix-console-once-058].
 *
 * The rails on this client (myServers/invite-links/federation) exist ONLY on a
 * hub; a server-origin connection used to pay a 404 round-trip per dial (or
 * worse, render hub-shaped garbage). The guard is a runtime knowledge latch:
 * declared via {@see ApiClient::setHubConnection()} or learned from a 404 on a
 * hub-marker list route. These pins observe BOTH directions — the short-
 * circuit (zero requests on a known server) and the unchanged dial (unknown or
 * declared hub) — so neither half can silently regress into the other.
 */
final class HubOnlyRailsTest extends TestCase
{
    /** @return array{HubClient, FakeTransport} */
    private function rails(?bool $hubMode): array
    {
        $transport = new FakeTransport();
        $api = new ApiClient('https://hub', $transport);
        $api->setToken(new TokenBundle('access-1', 'refresh-1', 'Bearer', time() + 3600));

        if ($hubMode !== null) {
            $api->setHubConnection($hubMode);
        }

        return [new HubClient($api), $transport];
    }

    // ---- declared server-origin: every rail short-circuits, zero dials ----

    public function testServerOriginMyServersShortCircuitsWithoutA404RoundTrip(): void
    {
        [$hub, $transport] = $this->rails(false);

        self::assertSame([], $this->await($hub->servers()), 'a known server answers the hub list honestly-empty');
        self::assertSame(0, $transport->requestCount(), 'the guard never dials GET /api/v1/me/servers off-hub');
    }

    public function testServerOriginListRailsShortCircuitToEmptyLists(): void
    {
        [$hub, $transport] = $this->rails(false);

        foreach (['sharedWithMe', 'inviteLinks', 'federationSharesOutgoing', 'federationSharesIncoming'] as $rail) {
            self::assertSame([], $this->await($hub->{$rail}()), $rail . ' answers honest [] off-hub');
        }

        self::assertSame(0, $transport->requestCount(), 'no list rail pays a round-trip on a known server');
    }

    public function testServerOriginMutationRailsRejectWithoutADial(): void
    {
        [$hub, $transport] = $this->rails(false);

        foreach (['createInvite', 'revokeInvite', 'acceptShare', 'rejectShare', 'removeShare'] as $rail) {
            $error = null;
            try {
                $this->await($hub->{$rail}('x-1'));
            } catch (ApiError $caught) {
                $error = $caught;
            }

            self::assertInstanceOf(ApiError::class, $error, $rail . ' rejects honestly off-hub instead of dialing');
        }

        self::assertSame(0, $transport->requestCount(), 'mutation rails refuse locally — zero 404 traffic');
    }

    // ---- unknown / declared hub: the dials are UNCHANGED ------------------

    public function testUnknownConnectionStillDialsTheServersRoute(): void
    {
        [$hub, $transport] = $this->rails(null);
        $transport->json(200, ['servers' => [['serverId' => 'srv-1', 'serverName' => 'alpha']]]);

        $rows = $this->await($hub->servers());

        self::assertSame(1, $transport->requestCount(), 'an unproven connection dials, exactly as before the guard');
        self::assertSame('srv-1', $rows[0]['serverId'], 'hub rows pass through untouched');
    }

    public function testDeclaredHubDialsEveryListRail(): void
    {
        [$hub, $transport] = $this->rails(true);

        // Both rails dial for real on a declared hub — script their answers;
        // they used to ride the silent-200 default [review console-admin-007].
        $transport->json(200, ['incoming_offers' => []]);
        $transport->json(200, ['invite_links' => []]);

        self::assertSame([], $this->await($hub->sharedWithMe()));
        self::assertSame([], $this->await($hub->inviteLinks()));

        self::assertSame(2, $transport->requestCount(), 'a declared hub connection never sees the guard');
    }

    // ---- the learning latch ----------------------------------------------

    public function testA404OnTheHubMarkerRouteTeachesTheClientItIsNotOnABaseHub(): void
    {
        [$hub, $transport] = $this->rails(null);
        $transport->json(404, ['error' => 'Not Found']);

        $thrown = null;
        try {
            $this->await($hub->servers());
        } catch (ApiError $caught) {
            $thrown = $caught;
        }

        self::assertInstanceOf(ApiError::class, $thrown, 'the first 404 still surfaces (the learn is a side effect)');
        self::assertSame(404, $thrown->statusCode);

        // Same client, later rails: short-circuited, no further traffic.
        self::assertSame([], $this->await($hub->servers()), 'the second dial never repeats the 404 round-trip');
        self::assertSame([], $this->await($hub->inviteLinks()), 'the lesson covers every hub rail on the connection');
        self::assertSame(1, $transport->requestCount(), 'exactly one physical round-trip was ever paid');
    }

    public function testA404OnAnIdScopedRouteDoesNotLatch(): void
    {
        [$hub, $transport] = $this->rails(null);
        $transport->json(404, ['error' => 'share_not_found']);

        $thrown = null;
        try {
            $this->await($hub->removeShare('missing-1'));
        } catch (ApiError $caught) {
            $thrown = $caught;
        }

        self::assertInstanceOf(ApiError::class, $thrown, 'a legitimate id-scoped 404 stays an error');

        // The connection is NOT demoted: list rails still dial honestly.
        $transport->json(200, ['servers' => []]);
        self::assertSame([], $this->await($hub->servers()));
        self::assertSame(2, $transport->requestCount(), 'a scoped 404 teaches nothing about hub-ness');
    }

    public function testSetBaseUrlResetsTheLearnedKnowledge(): void
    {
        $transport = new FakeTransport();
        $api = new ApiClient('https://hub', $transport);
        $api->setToken(new TokenBundle('access-1', 'refresh-1', 'Bearer', time() + 3600));
        $api->setHubConnection(false);

        $hub = new HubClient($api);
        self::assertSame([], $this->await($hub->servers()), 'known server: short-circuited');
        self::assertSame(0, $transport->requestCount());

        $api->setBaseUrl('https://other');
        $transport->json(200, ['servers' => []]);
        self::assertSame([], $this->await($hub->servers()), 'a fresh connection starts honest: unknown');
        self::assertSame(1, $transport->requestCount(), 'the previous server-origin knowledge is gone with the old base URL');
    }

    /** @return mixed */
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
}
