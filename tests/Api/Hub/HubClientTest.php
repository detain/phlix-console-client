<?php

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
 * Wire-shape pins for the hub surface at the CLIENT seam — the request body
 * that crosses the transport, not just method+URL [review w01L2console C1].
 *
 * The invite-create fiction (a `{label, expires_in_seconds?}` body against a
 * hub that requires `server_id` and names its expiry key `expires_in`) was
 * concealed by a test that queued a canned 201 regardless of what was sent.
 * These tests make the REQUEST direction observable: every POST is asserted
 * against the hub's parsed body contract, verbatim.
 */
final class HubClientTest extends TestCase
{
    private function hubWith(FakeTransport $transport): HubClient
    {
        $api = new ApiClient('https://hub', $transport);
        $api->setToken(new TokenBundle('access-1', 'refresh-1', 'Bearer', time() + 3600));

        return new HubClient($api);
    }

    /** @param array<string,mixed> $expected */
    private function assertJsonBody(string $actual, array $expected, string $message): void
    {
        self::assertSame($expected, json_decode($actual, true), $message);
    }

    public function testCreateInvitePostsTheHubRequiredServerIdBody(): void
    {
        // Hub authority: src/Http/Controllers/InviteLinkController.php
        // createInviteLink — `$body['server_id'] ?? null`; empty ⇒ 400
        // missing_server_id. Nothing else is required: permission/max_uses/
        // library_id/expires_in all fall back to hub-side defaults.
        $transport = (new FakeTransport())->json(201, [
            'url' => 'https://hub/invite/t0ken',
            'token' => 't0ken',
            'expires_at' => 1780000000,
            'id' => 'inv-1',
            'permission' => 'read',
            'max_uses' => 1,
            'library_id' => null,
        ]);

        $row = $this->await($this->hubWith($transport)->createInvite('srv-1'));

        self::assertSame('inv-1', $row['id']);
        $this->assertJsonBody(
            $transport->lastRequest()['body'],
            ['server_id' => 'srv-1'],
            'the create body is exactly {server_id} — no fabricated label/expires_in_seconds keys',
        );
    }

    public function testCreateInviteCarriesExpiryOnTheHubKeyNamedExpiresIn(): void
    {
        // The hub reads `expires_in`; `expires_in_seconds` was fiction. This
        // pin keeps the key NAME on the wire, not just its presence.
        $transport = (new FakeTransport())->json(201, ['id' => 'inv-2']);

        $this->await($this->hubWith($transport)->createInvite('srv-1', 3600));

        $this->assertJsonBody(
            $transport->lastRequest()['body'],
            ['server_id' => 'srv-1', 'expires_in' => 3600],
            'expiry rides the hub-parsed key name expires_in',
        );
    }

    // ---- federation shares (CU-006: envelope-key re-derivation) ----------

    public function testFederationSharesOutgoingReadsTheHubOutgoingSharesKey(): void
    {
        // Hub authority: src/Http/Controllers/FederationController.php
        // getOutgoingShares — the top-level key is `outgoing_shares`. The
        // first cut read a stale `$body['outgoing']`, so the parse was
        // forever-empty against the real hub — the same body-blind class the
        // createInvite CRIT died of. This pin speaks the hub's key verbatim.
        $rows = [[
            'id' => 'os-1',
            'library_id' => 'lib-1',
            'library_name' => 'Movies',
            'peer_id' => 'hub-alpha',
            'permission' => 'read',
            'status' => 'active',
            'shared_at' => '2026-10-01T00:00:00Z',
            'revoked_at' => null,
        ]];
        $transport = (new FakeTransport())->json(200, ['outgoing_shares' => $rows]);

        $parsed = $this->await($this->hubWith($transport)->federationSharesOutgoing());

        self::assertSame('GET', $transport->lastRequest()['method']);
        self::assertStringContainsString('/api/v1/me/federation/library-shares/outgoing', $transport->lastRequest()['url']);
        self::assertSame($rows, $parsed, 'the hub rows pass through under their real envelope key');
    }

    public function testFederationSharesIncomingReadsTheHubIncomingOffersKey(): void
    {
        // Same controller, sibling verb getIncomingOffers: top-level
        // `incoming_offers`, never a bare `incoming`.
        $rows = [[
            'id' => 'in-1',
            'peer_id' => 'hub-gamma',
            'library_id' => 'lib-9',
            'library_name' => 'TV',
            'permission' => 'read',
            'status' => 'pending',
            'offered_at' => '2026-10-02T00:00:00Z',
            'responded_at' => null,
            'accepted_by' => null,
        ]];
        $transport = (new FakeTransport())->json(200, ['incoming_offers' => $rows]);

        $parsed = $this->await($this->hubWith($transport)->federationSharesIncoming());

        self::assertSame('GET', $transport->lastRequest()['method']);
        self::assertStringContainsString('/api/v1/me/federation/library-shares/incoming', $transport->lastRequest()['url']);
        self::assertSame($rows, $parsed);
    }

    public function testRemoveShareDeletesTheOutgoingShareAndResolvesEmptyOnHubNoContent(): void
    {
        // Hub truth (revokeOutgoingShare): success is 204 with NO body — the
        // docblock once narrated a `message` the verb never sends. The client
        // must ride the empty decode (ApiClient turns 204 into []) and yield
        // '' rather than read fiction off the wire.
        $transport = (new FakeTransport())->raw(204, '');

        $message = $this->await($this->hubWith($transport)->removeShare('os/1'));

        self::assertSame('DELETE', $transport->lastRequest()['method']);
        self::assertStringContainsString('/api/v1/me/federation/library-shares/outgoing/os%2F1', $transport->lastRequest()['url']);
        self::assertSame('', $message, 'a 204 carries no message; the screen supplies its own sentence');
    }

    public function testServersDelegatesToTheCanonicalMyServersRoster(): void
    {
        // One canonical GET /api/v1/me/servers site lives in ApiClient
        // (GateScanner HUB_TUPLES law); HubClient rides it, rows pass through
        // as the hub's camelCase ServerInfoDto payloads.
        $transport = (new FakeTransport())->json(200, ['servers' => [
            ['serverId' => 'srv-1', 'serverName' => 'Main', 'status' => 'active'],
        ]]);

        $rows = $this->await($this->hubWith($transport)->servers());

        self::assertSame('GET', $transport->lastRequest()['method']);
        self::assertStringContainsString('/api/v1/me/servers', $transport->lastRequest()['url']);
        self::assertCount(1, $rows);
        self::assertSame('srv-1', $rows[0]['serverId']);
    }

    // ---- mapList ingest boundary (S-api-15: api-011/028/031/039) ---------

    public function testMapListSurvivesTheAcceptanceHostileListWithoutTypeError(): void
    {
        // phlix-console-api-011 acceptance payload: a list whose entries are
        // not all rows. The old array_map(+identity fn(array)) signature
        // TypeErrors the moment the hub sends one degraded entry; the row
        // guard skips them and the well-formed row still maps.
        $transport = (new FakeTransport())->json(200, [
            'incoming_offers' => ['ok', 42, null, ['host' => 'x']],
        ]);

        $parsed = $this->await($this->hubWith($transport)->federationSharesIncoming());

        self::assertSame([['host' => 'x']], $parsed, 'non-array rows are skipped, the array row survives');
    }

    public function testInviteLinksGuardSkipsJunkRowsAndToleratesNonListPayload(): void
    {
        $transport = (new FakeTransport())
            ->json(200, ['invite_links' => ['ok', 42, null, ['id' => 'inv-3']]])
            ->json(200, ['invite_links' => 'garbage']);

        $rows = $this->await($this->hubWith($transport)->inviteLinks());
        self::assertSame([['id' => 'inv-3']], $rows);

        $junk = $this->await($this->hubWith($transport)->inviteLinks());
        self::assertSame([], $junk, 'a non-list payload stays the documented empty list');
    }

    public function testSharedWithMeAndFederationSharesIncomingAreAliasesOfOneKernel(): void
    {
        // phlix-console-api-028 twin fold: the two public names answer the
        // SAME path through the SAME parse kernel — same URL, same rows.
        // (Separate physical send sites stay on purpose: GateScanner
        // HUB_TUPLES pins both GET verbs on this one path.)
        $rows = [['id' => 'in-9', 'library_name' => 'TV', 'status' => 'pending']];
        $transport = (new FakeTransport())
            ->json(200, ['incoming_offers' => $rows])
            ->json(200, ['incoming_offers' => $rows]);

        $hub = $this->hubWith($transport);
        $viaShared = $this->await($hub->sharedWithMe());
        $viaFederation = $this->await($hub->federationSharesIncoming());

        self::assertSame($viaShared, $viaFederation, 'the aliases resolve identically — parse logic lives in one kernel');
        self::assertSame(
            $transport->requestAt(0)['url'],
            $transport->requestAt(1)['url'],
            'both names dial the same incoming-offers path',
        );
    }

    public function testIngestSanitizeStripsTerminalControlSequencesFromRowLeaves(): void
    {
        // phlix-console-api-039 decision: INGEST OWNS LEAF SAFETY — hub list
        // rows are sanitized once at the mapList boundary (house Coerce tree,
        // api-031), so screens consume them as trusted display text.
        $transport = (new FakeTransport())->json(200, [
            'outgoing_shares' => [[
                'host' => "evil\x1b[31mhost",
                'library_name' => "TV\x1b]0;danger\x07",
                'max_uses' => 3,
            ]],
        ]);

        $parsed = $this->await($this->hubWith($transport)->federationSharesOutgoing());

        self::assertSame('evilhost', $parsed[0]['host']);
        self::assertSame('TV', $parsed[0]['library_name']);
        self::assertSame(3, $parsed[0]['max_uses'], 'non-string leaves pass through untouched');
        self::assertStringNotContainsString("\x1b", json_encode($parsed));
    }

    public function testAcceptShareResolvesAlwaysEmptyStringOnMessagelessHubBody(): void
    {
        // phlix-console-api-028 void semantics: the accept success body is the
        // offer row, NO `message` key — the resolved string is '' and the
        // settle is the signal.
        $transport = (new FakeTransport())->json(200, ['id' => 'in-1', 'status' => 'accepted']);

        $message = $this->await($this->hubWith($transport)->acceptShare('in-1'));

        self::assertSame('POST', $transport->lastRequest()['method']);
        self::assertStringContainsString('/api/v1/me/federation/library-shares/incoming/in-1/accept', $transport->lastRequest()['url']);
        self::assertSame('', $message);
    }

    public function testRejectSharePostsTheIncomingRejectVerbAndResolvesEmpty(): void
    {
        // Sibling verb of acceptShare on the reject arm: the success body is
        // the offer row `{id, status: 'rejected', accepted_by}` (hub
        // FederationController rejectIncomingOffer) — again NO `message`, so
        // the same void semantics resolve '' and the screen discards the
        // value. The URL pin keeps the verb from silently aiming at /accept.
        $transport = (new FakeTransport())->json(200, [
            'id' => 'in/1',
            'status' => 'rejected',
            'accepted_by' => null,
        ]);

        $message = $this->await($this->hubWith($transport)->rejectShare('in/1'));

        self::assertSame('POST', $transport->lastRequest()['method']);
        self::assertStringContainsString('/api/v1/me/federation/library-shares/incoming/in%2F1/reject', $transport->lastRequest()['url']);
        self::assertSame('', $message, 'void semantics: a messageless body yields the always-"" string');
    }

    public function testRevokeInviteDeletesTheInviteLinkAndResolvesEmptyOnHubNoContent(): void
    {
        // Hub truth (InviteLinkController delete verb): success is 204 with NO
        // body, so the client rides the empty decode to '' exactly like its
        // sibling verb removeShare — the settle is the signal and the screen
        // re-reads the server-owned list.
        $transport = (new FakeTransport())->raw(204, '');

        $message = $this->await($this->hubWith($transport)->revokeInvite('inv/1'));

        self::assertSame('DELETE', $transport->lastRequest()['method']);
        self::assertStringContainsString('/api/v1/me/invite-links/inv%2F1', $transport->lastRequest()['url']);
        self::assertSame('', $message);
    }

    // ---- ApiError pass-through (S-api-22: phlix-console-api-038) ----------

    public function testSharedWithMeSkipsNonArrayRowsThroughTheSharedKernel(): void
    {
        // The row guard is a property of the SHARED incomingOfferRows→mapList
        // kernel, so the degraded-list tolerance must hold under the
        // sharedWithMe name too, not only under its federationSharesIncoming
        // twin. Same hostile-list shape as the kernel pin, different public
        // door.
        $transport = (new FakeTransport())->json(200, [
            'incoming_offers' => ['ok', 42, null, ['id' => 'in-7', 'library_name' => 'TV']],
        ]);

        $parsed = $this->await($this->hubWith($transport)->sharedWithMe());

        self::assertSame([['id' => 'in-7', 'library_name' => 'TV']], $parsed);
    }

    public function testAcceptShareRejectsWithTheHubErrorTextOnAlreadyResponded(): void
    {
        // Hub truth (FederationController acceptIncomingOffer): an already
        // answered offer is a 409 carrying `{error: 'offer_already_responded'}`.
        // The screen's sentence is built from this text, so the client seam
        // must deliver the typed ApiError intact — message, statusCode and
        // decoded body — never swallow it or re-type it as a generic failure.
        $transport = (new FakeTransport())->json(409, ['error' => 'offer_already_responded']);

        try {
            $this->await($this->hubWith($transport)->acceptShare('in-1'));
            self::fail('the 409 must reject with the hub error text');
        } catch (ApiError $error) {
            self::assertSame('offer_already_responded', $error->getMessage());
            self::assertSame(409, $error->statusCode);
            self::assertSame('offer_already_responded', $error->body['error']);
        }
    }

    public function testRejectShareRejectsWithTheHubErrorTextOnUnknownOffer(): void
    {
        // Sibling rejection: the reject verb against an unknown id answers 404
        // `offer_not_found`. Same pass-through law: the server error string
        // arrives verbatim as the ApiError message.
        $transport = (new FakeTransport())->json(404, ['error' => 'offer_not_found']);

        try {
            $this->await($this->hubWith($transport)->rejectShare('nope'));
            self::fail('the 404 must reject with the hub error text');
        } catch (ApiError $error) {
            self::assertSame('offer_not_found', $error->getMessage());
            self::assertSame(404, $error->statusCode);
        }
    }

    public function testRevokeInviteRejectsWithTheHubErrorTextOnUnknownLink(): void
    {
        // The invite delete surfaces the hub's 404 on an unknown/already
        // revoked link as the server error text; ApiError pass-through is what
        // lets the screen distinguish 'gone' from a network failure.
        $transport = (new FakeTransport())->json(404, ['error' => 'invite_link_not_found']);

        try {
            $this->await($this->hubWith($transport)->revokeInvite('gone'));
            self::fail('the 404 must reject with the hub error text');
        } catch (ApiError $error) {
            self::assertSame('invite_link_not_found', $error->getMessage());
            self::assertSame(404, $error->statusCode);
        }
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
}
