<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Unit\Api\SyncPlay;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\Dto\SyncPlaySession;
use Phlix\Console\Api\SyncPlay\Framing;
use Phlix\Shared\Relay\SyncPlayDialect;
use Phlix\Console\Api\SyncPlay\SyncPlayService;
use Phlix\Console\Tests\Api\FakeClockLoop;
use Phlix\Console\Tests\Api\FakeTransport;
use Phlix\Console\Tests\Api\RecordingConnection;
use PHPUnit\Framework\TestCase;
use Workerman\Connection\AsyncTcpConnection;

/**
 * S-console-once-07 — the console's SyncPlay create/join requests must speak
 * the server's ACTUAL vocabulary (finding phlix-console-once-024).
 *
 * Server truth (phlix-server SyncPlayController, re-verified at dispatch):
 *   REST create body: {name, password?, memberName?} — NO is_public key
 *       exists in the create vocabulary at all; the old console POST sent
 *       exactly one bogus key and zero real access keys.
 *   REST join body:   {password?, memberName?} — the old console POSTed a
 *       body-less request, so a password-protected group could never be
 *       entered over REST.
 *   WS join payload:  {group_id, member_name, password_hash? (SPEC §4 — the
 *       client's own SHA-256 hex digest; the server consumes it verbatim and
 *       the plaintext NEVER rides the socket)} — the old frame carried no
 *       credential, so even after a successful REST join the socket join
 *       hit the password gate empty-handed.
 *
 * Reconnect law: a held group password must be REPLAYED on every join frame
 * the ladder produces (the server treats the rejoin as a fresh gated join),
 * and must never leak into a later join of a different, open group — the
 * hold is scoped to the room, cleared on leave.
 *
 * Wire bytes are asserted on what the REAL builders emit: FakeTransport
 * records the exact JSON body ApiClient produced, and the join frames are
 * built by the production onWebSocketConnect path over the golden-vector envelope
 * (S414 law: real envelope bytes, stand-in only for the socket object).
 */
final class SyncPlayAccessVocabularyWireTest extends TestCase
{
    private const GROUP_ID = 'sp_cca927fbf4ba11f9';

    /** @return array<string,mixed> */
    private static function groupEnvelope(): array
    {
        return json_decode(<<<'JSON'
        {"success": true, "group": {"group_id": "sp_cca927fbf4ba11f9", "group_name": "Movie Night", "member_count": 1, "members": {"member_host": {"id": "member_host", "name": "Host One", "is_host": true, "joined_at": 1788300111}}, "host_id": "member_host", "current_media_id": null, "current_media_duration": 0, "playback_position": 0, "playback_state": "stopped", "queue": [], "created_at": 1788300111, "last_activity_at": 1788300111}}
        JSON, true, 512, JSON_THROW_ON_ERROR);
    }

    /** @return array<string,mixed> */
    private static function decodeBody(FakeTransport $transport, int $index = 0): array
    {
        $body = $transport->requestAt($index)['body'];

        return $body === '' ? [] : (array) json_decode($body, true, 512, JSON_THROW_ON_ERROR);
    }

    // ---- REST create ---------------------------------------------------------

    public function testCreatePostsServerVocabularyWithoutIsPublic(): void
    {
        $transport = (new FakeTransport())->json(200, self::groupEnvelope());
        $api = new ApiClient('https://srv', $transport);

        $api->createSyncPlayGroup('Movie Night', 'secret-pass', 'Hosty')->then(
            static fn (SyncPlaySession $s): mixed => null,
        );

        $body = self::decodeBody($transport);

        self::assertSame(['name', 'password', 'memberName'], array_keys($body), 'create must send exactly the server-admitted keys');
        self::assertSame('Movie Night', $body['name']);
        self::assertSame('secret-pass', $body['password'], 'the create body must carry the group password the user chose');
        self::assertSame('Hosty', $body['memberName'], 'the create body must carry the display name (server REST vocabulary is camelCase memberName)');
        self::assertArrayNotHasKey('is_public', $body, 'is_public is NOT in the server create vocabulary — the legacy phantom key must stay off the wire');
    }

    public function testCreateWithoutAccessDataPostsBareName(): void
    {
        $transport = (new FakeTransport())->json(200, self::groupEnvelope());
        $api = new ApiClient('https://srv', $transport);

        $api->createSyncPlayGroup('Movie Night')->then(static fn (SyncPlaySession $s): mixed => null);

        // An open group is an ABSENCE, not an empty string: the server type-
        // checks password as ?string and its gate treats a present-but-empty
        // digest as malformed — omitted keys are the honest open shape.
        self::assertSame(['name'], array_keys(self::decodeBody($transport)));
    }

    // ---- REST join -----------------------------------------------------------

    public function testJoinCarriesPasswordAndMemberName(): void
    {
        $transport = (new FakeTransport())->json(200, self::groupEnvelope());
        $api = new ApiClient('https://srv', $transport);

        $api->joinSyncPlayGroup(self::GROUP_ID, 'secret-pass', 'Guesty')->then(
            static fn (SyncPlaySession $s): mixed => null,
        );

        $request = $transport->requestAt(0);
        self::assertStringEndsWith('/api/v1/syncplay/groups/' . self::GROUP_ID . '/join', $request['url']);
        $body = self::decodeBody($transport);
        self::assertSame(['password', 'memberName'], array_keys($body), 'join must POST the access keys, not a body-less request');
        self::assertSame('secret-pass', $body['password']);
        self::assertSame('Guesty', $body['memberName']);
    }

    public function testJoinWithoutAccessDataSendsNoBodyAtAll(): void
    {
        $transport = (new FakeTransport())->json(200, self::groupEnvelope());
        $api = new ApiClient('https://srv', $transport);

        $api->joinSyncPlayGroup(self::GROUP_ID)->then(static fn (SyncPlaySession $s): mixed => null);

        $request = $transport->requestAt(0);
        self::assertSame('', $request['body'], 'an open join keeps the byte shape it always had: no JSON body, no content-type');
        self::assertArrayNotHasKey('Content-Type', $request['headers']);
    }

    // ---- service: REST legs ride the vocabulary ------------------------------

    public function testServiceJoinRoomRunsTheRestJoinWithAccessDataAndIdentity(): void
    {
        $transport = new FakeTransport();
        $connection = new RecordingConnection();
        $service = new SyncPlayService(
            new ApiClient('https://srv', $transport),
            new FakeClockLoop(),
            static fn (string $url): AsyncTcpConnection => $connection,
        );
        $service->setMemberName('Terminal Tom');
        $transport->json(200, self::groupEnvelope());

        $service->joinRoom(self::GROUP_ID, null, 'secret-pass')->then(static fn (): mixed => null);

        $body = self::decodeBody($transport);
        self::assertSame('secret-pass', $body['password'] ?? null, 'joinRoom must hand the chosen password to the REST join');
        self::assertSame('Terminal Tom', $body['memberName'] ?? null, 'with no explicit per-call name, the service identity rides the join as memberName');
    }

    public function testServiceCreateRoomHoldsPasswordForTheSocketAndDropsIsPublic(): void
    {
        $transport = new FakeTransport();
        $connection = new RecordingConnection();
        $service = new SyncPlayService(
            new ApiClient('https://srv', $transport),
            new FakeClockLoop(),
            static fn (string $url): AsyncTcpConnection => $connection,
        );
        $transport->json(200, self::groupEnvelope());

        $service->createRoom('Movie Night', 'secret-pass')->then(static fn (): mixed => null);

        self::assertSame(['name', 'password'], array_keys(self::decodeBody($transport)), 'the service create leg speaks the server vocabulary — no is_public');

        $onConnect = $connection->onWebSocketConnect;
        self::assertIsCallable($onConnect);
        $onConnect($connection);

        $join = (array) json_decode($connection->sent[0] ?? '', true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(SyncPlayDialect::TYPE_GROUP_JOIN, $join['type'] ?? null);
        self::assertSame(
            strtolower(hash('sha256', 'secret-pass')),
            $join['password_hash'] ?? null,
            'the creator of a locked group must present the SPEC §4 digest on the socket join too',
        );
        self::assertArrayNotHasKey('password', $join, 'the plaintext must never ride the socket');
    }

    // ---- WS join frame -------------------------------------------------------

    public function testWsJoinFrameCarriesHeldPassword(): void
    {
        $transport = new FakeTransport();
        $connection = new RecordingConnection();
        $service = new SyncPlayService(
            new ApiClient('https://srv', $transport),
            new FakeClockLoop(),
            static fn (string $url): AsyncTcpConnection => $connection,
        );
        $transport->json(200, self::groupEnvelope());

        $service->joinRoom(self::GROUP_ID, null, 'secret-pass')->then(static fn (): mixed => null);

        $onConnect = $connection->onWebSocketConnect;
        self::assertIsCallable($onConnect);
        $onConnect($connection);

        $join = Framing::decode((string) ($connection->sent[0] ?? ''));
        self::assertSame(SyncPlayDialect::TYPE_GROUP_JOIN, $join['type'] ?? null);
        self::assertSame(self::GROUP_ID, $join['group_id'] ?? null);
        self::assertSame(
            strtolower(hash('sha256', 'secret-pass')),
            $join['password_hash'] ?? null,
            'a password-gated group must present the client-side SHA-256 digest the server gate consumes verbatim',
        );
        self::assertArrayNotHasKey('password', $join, 'the plaintext password must never reach the wire');
    }

    public function testWsJoinFrameOmitsPasswordForOpenGroup(): void
    {
        $transport = new FakeTransport();
        $connection = new RecordingConnection();
        $service = new SyncPlayService(
            new ApiClient('https://srv', $transport),
            new FakeClockLoop(),
            static fn (string $url): AsyncTcpConnection => $connection,
        );
        $transport->json(200, self::groupEnvelope());

        $service->joinRoom(self::GROUP_ID)->then(static fn (): mixed => null);

        $onConnect = $connection->onWebSocketConnect;
        self::assertIsCallable($onConnect);
        $onConnect($connection);

        $join = Framing::decode((string) ($connection->sent[0] ?? ''));
        self::assertSame(SyncPlayDialect::TYPE_GROUP_JOIN, $join['type'] ?? null);
        self::assertArrayNotHasKey('password', $join, 'an open join must not invent an empty credential — the server gate reads a present-but-malformed value as a refusal');
    }

    public function testRejoinAfterReconnectReplaysHeldPassword(): void
    {
        $transport = new FakeTransport();
        $clock = new FakeClockLoop();

        /** @var list<RecordingConnection> $connections */
        $connections = [];
        $service = new SyncPlayService(
            new ApiClient('https://srv', $transport),
            $clock,
            static function (string $url) use (&$connections): AsyncTcpConnection {
                $connection = new RecordingConnection();
                $connections[] = $connection;

                return $connection;
            },
        );
        $transport->json(200, self::groupEnvelope());

        $service->joinRoom(self::GROUP_ID, null, 'secret-pass')->then(static fn (): mixed => null);

        $first = $connections[0];
        $onConnect = $first->onWebSocketConnect;
        self::assertIsCallable($onConnect);
        $onConnect($first);

        // Drop the live socket, run one ladder rung, land the second socket.
        $onClose = $first->onClose;
        self::assertIsCallable($onClose);
        $onClose($first);
        $clock->fireNextOneShot();

        self::assertCount(2, $connections, 'the ladder dialed exactly one new socket');
        $second = $connections[1];
        $onConnect = $second->onWebSocketConnect;
        self::assertIsCallable($onConnect);
        $onConnect($second);

        $rejoin = Framing::decode((string) ($second->sent[0] ?? ''));
        self::assertSame(SyncPlayDialect::TYPE_GROUP_JOIN, $rejoin['type'] ?? null, 'the first frame on a reconnected socket is the join again');
        self::assertSame(
            strtolower(hash('sha256', 'secret-pass')),
            $rejoin['password_hash'] ?? null,
            'the server treats every join frame as a gated join — the held access digest must survive the reconnect, not just the first dial',
        );
    }

    public function testHeldPasswordNeverLeaksIntoALaterOpenJoin(): void
    {
        $transport = new FakeTransport();
        $connection = new RecordingConnection();
        $service = new SyncPlayService(
            new ApiClient('https://srv', $transport),
            new FakeClockLoop(),
            static fn (string $url): AsyncTcpConnection => $connection,
        );
        $transport->json(200, self::groupEnvelope());

        $service->joinRoom(self::GROUP_ID, null, 'secret-pass')->then(static fn (): mixed => null);
        $onConnect = $connection->onWebSocketConnect;
        self::assertIsCallable($onConnect);
        $onConnect($connection);

        $service->leaveRoom();

        $transport->json(200, self::groupEnvelope());
        $service->joinRoom(self::GROUP_ID)->then(static fn (): mixed => null);

        $body = self::decodeBody($transport, 1);
        self::assertSame([], $body, 'the second (open) join must not replay the previous room password over REST');

        // The factory hands back the same stand-in; drive the fresh dial's
        // onWebSocketConnect so the LAST recorded frame is this join's socket frame.
        $onConnect = $connection->onWebSocketConnect;
        self::assertIsCallable($onConnect);
        $onConnect($connection);

        self::assertGreaterThanOrEqual(3, count($connection->sent));
        $rejoin = Framing::decode((string) $connection->sent[count($connection->sent) - 1]);
        self::assertSame(SyncPlayDialect::TYPE_GROUP_JOIN, $rejoin['type'] ?? null);
        self::assertArrayNotHasKey('password', $rejoin, 'the hold is room-scoped: leaving clears it, a later open join carries no credential');
    }

    /**
     * [S-console-once-07 r1] A FAILED join attempt must not overwrite the hold
     * of the LIVE room. The hold is replayed on every ladder rung, so a
     * rejected attempt that leaves its credential (or null) behind silently
     * poisons the live room's next rejoin — the server gate treats that frame
     * as a fresh gated join and refuses the stranger, dropping the member.
     */
    public function testFailedJoinAttemptLeavesTheLiveRoomsHoldIntact(): void
    {
        $transport = new FakeTransport();
        $clock = new FakeClockLoop();

        /** @var list<RecordingConnection> $connections */
        $connections = [];
        $service = new SyncPlayService(
            new ApiClient('https://srv', $transport),
            $clock,
            static function (string $url) use (&$connections): AsyncTcpConnection {
                $connection = new RecordingConnection();
                $connections[] = $connection;

                return $connection;
            },
        );

        // Live protected room A: join with pwA, connect.
        $transport->json(200, self::groupEnvelope());
        $service->joinRoom(self::GROUP_ID, null, 'pwA')->then(static fn (): mixed => null);
        $first = $connections[0];
        $onConnect = $first->onWebSocketConnect;
        self::assertIsCallable($onConnect);
        $onConnect($first);

        // Attempt room B with the wrong password: the REST leg rejects (400).
        $transport->json(400, ['error' => 'Invalid password']);
        $rejection = null;
        $service->joinRoom('sp_beefbeefbeefbeef', null, 'pwB')->then(
            static fn (): never => throw new \LogicException('the rejected join must not fulfil'),
            static function (\Throwable $error) use (&$rejection): void {
                $rejection = $error;
            },
        );
        self::assertInstanceOf(\Throwable::class, $rejection, 'sanity: the attempt actually rejected');

        // Drop the live socket and run one ladder rung: the rejoin frame on A
        // must still present pwA — the failed attempt's pwB must not have
        // survived into the hold.
        $onClose = $first->onClose;
        self::assertIsCallable($onClose);
        $onClose($first);
        $clock->fireNextOneShot();

        self::assertCount(2, $connections, 'the ladder dialed exactly one new socket');
        $second = $connections[1];
        $onConnect = $second->onWebSocketConnect;
        self::assertIsCallable($onConnect);
        $onConnect($second);

        $rejoin = Framing::decode((string) ($second->sent[0] ?? ''));
        self::assertSame(SyncPlayDialect::TYPE_GROUP_JOIN, $rejoin['type'] ?? null);
        self::assertSame(
            strtolower(hash('sha256', 'pwA')),
            $rejoin['password_hash'] ?? null,
            'a rejected join attempt must not mutate the live room\'s access hold — the ladder replay presents the hold as the room\'s credential',
        );
    }

    /**
     * [S-console-once-07 r1] Same law on the create rail: a rejected group
     * create (while already seated in a protected room) restores the previous
     * hold, so the live room's reconnect rejoin keeps its credential.
     */
    public function testFailedCreateAttemptLeavesTheLiveRoomsHoldIntact(): void
    {
        $transport = new FakeTransport();
        $clock = new FakeClockLoop();

        /** @var list<RecordingConnection> $connections */
        $connections = [];
        $service = new SyncPlayService(
            new ApiClient('https://srv', $transport),
            $clock,
            static function (string $url) use (&$connections): AsyncTcpConnection {
                $connection = new RecordingConnection();
                $connections[] = $connection;

                return $connection;
            },
        );

        // Live protected room A: join with pwA, connect.
        $transport->json(200, self::groupEnvelope());
        $service->joinRoom(self::GROUP_ID, null, 'pwA')->then(static fn (): mixed => null);
        $first = $connections[0];
        $onConnect = $first->onWebSocketConnect;
        self::assertIsCallable($onConnect);
        $onConnect($first);

        // Attempt to CREATE a protected room: the REST leg rejects (400).
        $transport->json(400, ['error' => 'Invalid password']);
        $rejection = null;
        $service->createRoom('Other Night', 'pwB')->then(
            static fn (): never => throw new \LogicException('the rejected create must not fulfil'),
            static function (\Throwable $error) use (&$rejection): void {
                $rejection = $error;
            },
        );
        self::assertInstanceOf(\Throwable::class, $rejection, 'sanity: the attempt actually rejected');

        // Drop the live socket and run one ladder rung: the rejoin still carries pwA.
        $onClose = $first->onClose;
        self::assertIsCallable($onClose);
        $onClose($first);
        $clock->fireNextOneShot();

        self::assertCount(2, $connections, 'the ladder dialed exactly one new socket');
        $second = $connections[1];
        $onConnect = $second->onWebSocketConnect;
        self::assertIsCallable($onConnect);
        $onConnect($second);

        $rejoin = Framing::decode((string) ($second->sent[0] ?? ''));
        self::assertSame(SyncPlayDialect::TYPE_GROUP_JOIN, $rejoin['type'] ?? null);
        self::assertSame(
            strtolower(hash('sha256', 'pwA')),
            $rejoin['password_hash'] ?? null,
            'a rejected create attempt must not mutate the live room\'s access hold',
        );
    }
}
