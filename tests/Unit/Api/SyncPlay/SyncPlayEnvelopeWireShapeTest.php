<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Unit\Api\SyncPlay;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\Dto\SyncPlayGroup;
use Phlix\Console\Api\Dto\SyncPlaySession;
use Phlix\Console\Api\SyncPlay\Framing;
use Phlix\Shared\Relay\SyncPlayDialect;
use Phlix\Console\Api\SyncPlay\SyncPlayService;
use Phlix\Console\Config\TokenBundle;
use Phlix\Console\Tests\Api\FakeTransport;
use PHPUnit\Framework\TestCase;
use Workerman\Connection\AsyncTcpConnection;

/**
 * S414 wire-shape gate — the console's SyncPlay DTOs must unwrap the envelope
 * the server ACTUALLY emits.
 *
 * Authority ruling (phlix-server `01340633`, live paths only — re-verified at
 * dispatch): create/join emit `{success:true, group:{…}}` with the
 * `GroupState::getState()` payload (identity key `group_id`); list rows are
 * `{groups:[{id, name, member_count, has_password, current_media,
 * is_playing}]}`. Top-level `room_id`/`session_id`/`server_url` are emitted by
 * NOTHING live (they only ever lived in the dead `WebSocket/SyncPlay` classes)
 * — the pre-S414 DTOs parsed exactly those, so `roomId` was always `''` and
 * every WS join frame carried `group_id => ''`.
 *
 * The envelope bytes below are COPIED VERBATIM from phlix-contracts
 * `test/fixtures/syncplay-envelope-vectors.json` (rails `createGroup` and
 * `listGroups`) — the real responses captured from the real
 * SyncPlayController/manager/snapshot-service at `01340633` by
 * `scripts/dump-server-syncplay-vectors.php` (S345 law: feed the REAL
 * envelope bytes, never mocks-of-own-shape — the S406 lesson).
 *
 * The frames asserted here are built by the REAL frame builders
 * (`Framing::frame` inside `SyncPlayService`'s onWebSocketConnect/leave paths); the
 * injected stand-in replaces ONLY the socket object.
 */
final class SyncPlayEnvelopeWireShapeTest extends TestCase
{
    /** The real group id from the S415 golden vector. */
    private const REAL_GROUP_ID = 'sp_cca927fbf4ba11f9';

    /** Stand-in access token for the bearer sub-protocol carrier pins. */
    private const TEST_JWT = 'eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiJ1MSJ9.sig';

    /** @return array<string,mixed> */
    private static function createEnvelope(): array
    {
        return json_decode(<<<'JSON'
        {"success": true, "group": {"group_id": "sp_cca927fbf4ba11f9", "group_name": "Movie Night", "member_count": 1, "members": {"member_host": {"id": "member_host", "name": "Host One", "is_host": true, "joined_at": 1788300111}}, "host_id": "member_host", "current_media_id": null, "current_media_duration": 0, "playback_position": 0, "playback_state": "stopped", "queue": [], "created_at": 1788300111, "last_activity_at": 1788300111}}
        JSON, true, 512, JSON_THROW_ON_ERROR);
    }

    /** @return array<string,mixed> */
    private static function listEnvelope(): array
    {
        return json_decode(<<<'JSON'
        {"groups": [{"id": "sp_cca927fbf4ba11f9", "name": "Movie Night", "member_count": 2, "has_password": true, "current_media": null, "is_playing": false}]}
        JSON, true, 512, JSON_THROW_ON_ERROR);
    }

    // ---- DTO boundary ------------------------------------------------------

    public function testSessionUnwrapsTheGroupEnvelopeToTheRealGroupId(): void
    {
        $session = SyncPlaySession::fromArray(self::createEnvelope(), 'https://srv');

        self::assertSame(self::REAL_GROUP_ID, $session->roomId, 'roomId must ride group.group_id — never the empty string the phantom room_id read produced');
        self::assertSame('https://srv', $session->serverUrl, 'serverUrl is the DERIVED configured base, not a wire field');
    }

    public function testSessionFailsClosedOnThePhantomTopLevelKeys(): void
    {
        // The pre-S414 INPUT fiction: top-level room_id/session_id/server_url
        // (never emitted live). The DTO must refuse to synthesize roomId from
        // them — planted-broken guard against re-reading phantom keys.
        $session = SyncPlaySession::fromArray([
            'room_id' => 'phantom',
            'session_id' => 'phantom',
            'server_url' => 'wss://phantom',
        ], 'https://srv');

        self::assertSame('', $session->roomId, 'a payload with no group block carries NO room — fail closed');
        self::assertSame('https://srv', $session->serverUrl);
    }

    public function testIsPublicIsTheInvertedHasPasswordBothDirections(): void
    {
        $locked = SyncPlayGroup::fromArray(self::listEnvelope()['groups'][0]);
        self::assertFalse($locked->isPublic, 'has_password=true ⇒ NOT public (the S414 bug resolved every group public)');

        $open = SyncPlayGroup::fromArray([
            'id' => 'g2', 'name' => 'Open', 'member_count' => 1,
            'has_password' => false, 'current_media' => null, 'is_playing' => true,
        ]);
        self::assertTrue($open->isPublic, 'has_password=false ⇒ public');

        // The honest absent-key decision (docblock): the row never claims
        // privacy, so it reads public — and the retired `is_public` wire key
        // (never emitted) must NOT steer it.
        $absent = SyncPlayGroup::fromArray(['id' => 'g3', 'name' => 'X', 'is_public' => false]);
        self::assertTrue($absent->isPublic, 'absent has_password ⇒ public; the phantom is_public key is ignored');
    }

    // ---- ApiClient over the real envelopes ---------------------------------

    public function testCreateSyncPlayGroupResolvesTheRealIdFromFakeTransport(): void
    {
        $transport = (new FakeTransport())->json(200, self::createEnvelope());
        $api = new ApiClient('https://srv', $transport);

        $resolved = null;
        $api->createSyncPlayGroup('Movie Night')->then(
            static function (SyncPlaySession $s) use (&$resolved): void {
                $resolved = $s;
            },
        );

        self::assertInstanceOf(SyncPlaySession::class, $resolved);
        self::assertSame(self::REAL_GROUP_ID, $resolved->roomId);
        self::assertSame('https://srv', $resolved->serverUrl, 'derived from the configured base (no wire field exists)');
    }

    public function testListSyncPlayGroupsMapsTheRealListRow(): void
    {
        $transport = (new FakeTransport())->json(200, self::listEnvelope());
        $api = new ApiClient('https://srv', $transport);

        $groups = null;
        $api->listSyncPlayGroups()->then(
            static function (array $g) use (&$groups): void {
                $groups = $g;
            },
        );

        self::assertIsArray($groups);
        self::assertCount(1, $groups);
        self::assertSame(self::REAL_GROUP_ID, $groups[0]->id);
        self::assertFalse($groups[0]->isPublic, 'the listed password group must NOT masquerade public');
    }

    // ---- create/join → FRAME BUILDER (no client mock) ----------------------

    /**
     * A recording stand-in for the socket OBJECT ONLY (the class Workerman
     * would connect with). Constructed without touching the network: the
     * frames it records are built entirely by the production code path
     * (`Framing::frame(...)` on the DTO-parsed session fields).
     */
    private static function recordingConnection(): AsyncTcpConnection
    {
        return new class () extends AsyncTcpConnection {
            /** @var list<string> */
            public array $sent = [];

            public function __construct()
            {
                // Deliberately skips parent::__construct — no socket, no DNS,
                // no event loop. Only send()/onWebSocketConnect participate below.
            }

            public function send(mixed $sendBuffer, bool $raw = false): bool|null
            {
                $this->sent[] = (string) $sendBuffer;

                return true;
            }

            public function connect(): void
            {
                // No event loop in tests — the onWebSocketConnect callback is driven
                // manually by the test, exactly as Workerman would.
            }

            public function close(mixed $data = null, bool $raw = false): void
            {
            }

            public function destroy(): void
            {
            }
        };
    }

    public function testCreateRoomDrivesTheRealEnvelopeIntoTheJoinFrameBuilder(): void
    {
        $transport = (new FakeTransport())->json(200, self::createEnvelope());
        $api = new ApiClient('https://srv', $transport);
        $api->setToken(new TokenBundle(self::TEST_JWT, 'r1'));

        $urlRef = null;
        $sinkRef = null;
        $service = new SyncPlayService($api, null, static function (string $url) use (&$urlRef, &$sinkRef): AsyncTcpConnection {
            $urlRef = $url;
            $sinkRef = self::recordingConnection();

            return $sinkRef;
        });

        $service->createRoom('Movie Night');

        // createRoom resolves through connectWebSocket's Deferred ONLY when
        // onWebSocketConnect fires — drive the recorded callback the way Workerman
        // would, then observe the frames the REAL builder produced.
        self::assertNotNull($sinkRef, 'the injected factory built the connection stand-in');
        $onConnect = $sinkRef->onWebSocketConnect;
        self::assertIsCallable($onConnect, 'the production path registered onWebSocketConnect');
        $onConnect($sinkRef);

        self::assertNotSame('', (string) $urlRef);
        // Endpoint law: the WS dial targets the DEDICATED :8097 SyncPlay
        // worker at the /api/v1/syncplay/ws convention path — never the
        // :8096 HTTP base port, which does not upgrade. Carrier law
        // (phlix-server 424c14d0): the URL carries NO credential; the JWT
        // rides the handshake header.
        self::assertStringStartsWith('wss://srv:8097/api/v1/syncplay/ws', (string) $urlRef, 'the WS dial must hit the dedicated :8097 SyncPlay worker on the SPEC §8.4 convention path, derived from the configured base (the :8096 HTTP port never upgrades)');
        // Access-log hygiene (phlix-console-once-046): the group id rides
        // the join frame — never the dial URL.
        self::assertStringNotContainsString(rawurlencode(self::REAL_GROUP_ID), (string) $urlRef, 'the dial URL must never carry the group id, encoded or raw');
        self::assertStringNotContainsString(self::REAL_GROUP_ID, (string) $urlRef, 'the dial URL must never carry the raw group id');
        self::assertStringNotContainsString('?token=', (string) $urlRef, 'the retired query carrier must not reappear — dual-carrier mismatch is refused pre-101 by the server');
        // Bearer sub-protocol offer (the flipped carrier): two comma-
        // separated entries, marker then credential, set on the connection
        // BEFORE connect() so the vendor handshake builder emits the header.
        self::assertSame('bearer, ' . self::TEST_JWT, (string) $sinkRef->websocketClientProtocol);

        $frames = $sinkRef->sent ?? [];
        self::assertNotEmpty($frames, 'onWebSocketConnect must send the join frame');

        $join = json_decode($frames[0], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(SyncPlayDialect::TYPE_GROUP_JOIN, $join['type'] ?? null);
        self::assertSame(
            self::REAL_GROUP_ID,
            $join['group_id'] ?? null,
            'THE S414 bug: the join frame carried group_id => "" because the DTO read a phantom room_id; it must carry the REAL group id from the envelope',
        );

        // The leave frame rides the same session field.
        $service->leaveRoom();
        $leave = json_decode((string) ($sinkRef->sent[1] ?? ''), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(SyncPlayDialect::TYPE_GROUP_LEAVE, $leave['type'] ?? null);
        self::assertSame(self::REAL_GROUP_ID, $leave['group_id'] ?? null);

        self::assertSame($transport->requestCount(), 1, 'createRoom issued exactly one REST call');
        self::assertStringEndsWith('/api/v1/syncplay/groups', $transport->requestAt(0)['url']);
        // Framing bytes stay parseable JSON with the type FIRST key (wire law).
        self::assertSame('type', array_keys((array) json_decode((string) $frames[0], true))[0]);
        unset($frames, $join, $leave);
    }

    /**
     * Empty-token posture after the carrier flip: no bearer offer header is
     * set AND the retired `?token=` query must not return as a fallback —
     * the server rejects such a handshake pre-101 exactly as it rejected the
     * legacy empty `?token=`, so there is no silent-anonymous path.
     */
    public function testHandshakeWithoutTokenOffersNoCarrierAndNoQuery(): void
    {
        $transport = (new FakeTransport())->json(200, self::createEnvelope());
        $api = new ApiClient('https://srv', $transport); // deliberately no setToken()

        $urlRef = null;
        $sinkRef = null;
        $service = new SyncPlayService($api, null, static function (string $url) use (&$urlRef, &$sinkRef): AsyncTcpConnection {
            $urlRef = $url;
            $sinkRef = self::recordingConnection();

            return $sinkRef;
        });

        $service->createRoom('Movie Night');

        self::assertNotNull($sinkRef, 'the injected factory built the connection stand-in');
        self::assertFalse(isset($sinkRef->websocketClientProtocol), 'no token must mean NO Sec-WebSocket-Protocol offer — an empty or marker-only offer would be a fake credential');
        self::assertStringNotContainsString('token=', (string) $urlRef, 'the retired query carrier must not reappear as the no-token fallback');
        self::assertStringStartsWith('wss://srv:8097/api/v1/syncplay/ws', (string) $urlRef, 'the dial still targets the dedicated :8097 worker path on the SPEC §8.4 convention path');
    }

    public function testJoinFrameGroupMatchesFramingDecoder(): void
    {
        // Belt for the belt: decode the recorded bytes through the console's
        // OWN Framing::decode to prove the frame is well-formed end-to-end.
        $envelope = self::createEnvelope();
        self::assertSame(self::REAL_GROUP_ID, $envelope['group']['group_id']);

        $frame = Framing::frame(SyncPlayDialect::TYPE_GROUP_JOIN, ['group_id' => SyncPlaySession::fromArray($envelope, 'https://srv')->roomId]);
        $decoded = Framing::decode($frame);

        self::assertSame(SyncPlayDialect::TYPE_GROUP_JOIN, $decoded['type'] ?? null);
        self::assertSame(self::REAL_GROUP_ID, $decoded['group_id'] ?? null);
    }

    /**
     * S-playback-15 (finding phlix-console-playback-010, R-007): the wire
     * guard iterates the WHOLE vocabulary.
     *
     * The pre-existing mirror guard
     * (SyncPlayErrorWireTest::testConstantsMirrorServerWireStrings) compares
     * hand-typed literals against constants for 6 of the 19 declared types,
     * so 13 constants could drift to any wire string at all and nothing
     * would redden. This guard carries no literal list: it enumerates the
     * constants themselves (ReflectionClass::getConstants filtered by the
     * TYPE_ name prefix), so every declared type — including any a future
     * step adds — must pass this way. The census is pinned from the measured
     * value at tip: since S-playback-14 the vocabulary is the estate SSOT
     * SyncPlayDialect (detain/phlix-shared), which declares exactly the same
     * 19 TYPE_ constants with byte-identical wire strings; the pin re-derived
     * from its own measured value at the swap, unchanged at 19.
     */
    public function testEveryDeclaredMessageTypeCarriesTheWireShapeLaw(): void
    {
        $wireTypes = [];

        foreach ((new \ReflectionClass(SyncPlayDialect::class))->getConstants() as $name => $value) {
            if (preg_match('/^TYPE_/', $name) !== 1) {
                // WIRE_PREFIX sits outside the vocabulary; the envelope
                // members PROTOCOL_VERSION and the dispatch-only
                // LEGACY_TYPE_ERROR live on Framing, not the dialect.
                continue;
            }

            self::assertIsString($value, $name . ' must stay a string wire type');
            self::assertStringStartsWith('syncplay_', $value, $name . ' must carry the syncplay_ namespace on the wire (SPEC §4 type discipline)');
            self::assertTrue(
                SyncPlayDialect::isValidType($value),
                $name . ' must sit in the sendable SSOT vocabulary (SyncPlayDialect::isValidType)'
            );

            $wireTypes[$name] = $value;
        }

        self::assertCount(19, $wireTypes, 'this build declares 19 message types — census pinned from the measured value at tip');
        self::assertSame($wireTypes, array_unique($wireTypes), 'two constants must not collide on one wire string');

        // Round-trip EVERY type through the real framer: the encoder stamps
        // the type as the FIRST key with the protocol version, the decoder
        // reads it back verbatim, and the receive gate the live dispatch path
        // runs (handleMessage -> validateEnvelope) accepts what we ourselves
        // would send.
        foreach ($wireTypes as $name => $value) {
            $frame = Framing::frame($value, ['group_id' => 'g-' . $name]);
            $decoded = Framing::decode($frame);

            self::assertSame('type', array_keys($decoded)[0], $name . ' frames must keep the type-first key law');
            self::assertSame($value, $decoded['type'] ?? null, $name . ' must round-trip its wire string through Framing verbatim');
            self::assertSame(Framing::PROTOCOL_VERSION, $decoded['protocol_version'] ?? null, $name . ' frames must carry the framed protocol version');
            self::assertTrue(Framing::validateEnvelope($decoded), $name . ' frames from our own framer must pass the receive gate');
        }
    }
}
