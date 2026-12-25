<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Store;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\Dto\AuthUser;
use Phlix\Console\Config\TokenBundle;
use Phlix\Console\Config\TokenStore;
use Phlix\Console\Store\AuthStore;
use Phlix\Console\Tests\Api\FakeTransport;
use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use React\EventLoop\LoopInterface;
use React\EventLoop\TimerInterface;
use React\Promise\PromiseInterface;

final class AuthStoreTest extends TestCase
{
    private string $dir;
    private string $tokenPath;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/phlix-authstore-' . bin2hex(random_bytes(6));
        $this->tokenPath = $this->dir . '/token.json';
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->dir);
        parent::tearDown();
    }

    private function authResponse(string $accessToken = 'access-1'): array
    {
        return [
            'access_token' => $accessToken,
            'refresh_token' => 'refresh-1',
            'token_type' => 'Bearer',
            'expires_in' => 3600,
            'user' => ['id' => 'u1', 'username' => 'joe', 'status' => 'active'],
        ];
    }

    public function testLoginStoresUserAndPersistsToken(): void
    {
        $tokens = new TokenStore($this->tokenPath);
        $api = new ApiClient('https://srv', (new FakeTransport())->json(200, $this->authResponse()));
        $store = new AuthStore($api, $tokens);

        $user = $this->await($store->login('joe', 'pw'));

        self::assertInstanceOf(AuthUser::class, $user);
        self::assertTrue($store->isLoggedIn());
        self::assertSame('joe', $store->currentUser()?->username);
        // The write is deferred off the settle path [review console-api-023]:
        // the login resolves with the bundle pending, and the flush lands it.
        self::assertFalse(file_exists($this->tokenPath), 'login must not block on the disk write');
        $store->flushPending();
        self::assertSame('access-1', $tokens->load()?->accessToken);
    }

    public function testRestoreWithNoStoredTokenResolvesNull(): void
    {
        $store = new AuthStore(new ApiClient('https://srv', new FakeTransport()), new TokenStore($this->tokenPath));

        self::assertNull($this->await($store->restore()));
        self::assertFalse($store->isLoggedIn());
    }

    public function testRestoreValidatesStoredTokenViaMe(): void
    {
        $tokens = new TokenStore($this->tokenPath);
        $tokens->save(new TokenBundle('stored-access', 'stored-refresh', 'Bearer', null));
        $api = new ApiClient('https://srv', (new FakeTransport())->json(200, ['user' => ['id' => 'u1', 'username' => 'joe']]));
        $store = new AuthStore($api, $tokens);

        $user = $this->await($store->restore());

        self::assertSame('joe', $user?->username);
        self::assertSame('joe', $store->currentUser()?->username);
    }

    public function testRestoreClearsTokenOnAuthFailure(): void
    {
        $tokens = new TokenStore($this->tokenPath);
        $tokens->save(new TokenBundle('stale', 'bad-refresh', 'Bearer', null));
        // me() → 401, refresh → 401  → AuthError → token cleared.
        $api = new ApiClient('https://srv', (new FakeTransport())
            ->json(401, ['error' => 'Unauthorized'])
            ->json(401, ['error' => 'Invalid refresh token']));
        $store = new AuthStore($api, $tokens);

        self::assertNull($this->await($store->restore()));
        self::assertFalse($tokens->exists(), 'an auth failure clears the stored token');
    }

    public function testRestoreKeepsTokenOnNetworkFailure(): void
    {
        $tokens = new TokenStore($this->tokenPath);
        $tokens->save(new TokenBundle('valid-but-unverified', 'refresh', 'Bearer', null));
        $api = new ApiClient('https://srv', (new FakeTransport())->fail(new \RuntimeException('Connection refused')));
        $store = new AuthStore($api, $tokens);

        self::assertNull($this->await($store->restore()));
        self::assertTrue($tokens->exists(), 'a transient network failure must not discard a possibly-valid token');
    }

    public function testLogoutClearsEverything(): void
    {
        $tokens = new TokenStore($this->tokenPath);
        $api = new ApiClient('https://srv', (new FakeTransport())->json(200, $this->authResponse()));
        $store = new AuthStore($api, $tokens);
        $this->await($store->login('joe', 'pw'));

        $store->logout();

        self::assertFalse($store->isLoggedIn());
        self::assertNull($store->currentUser());
        self::assertNull($api->token());
        self::assertFalse($tokens->exists());
    }

    // ---- per-server isolation [review console__secaudit #1-#2 / CU-004] ----

    public function testSwitchWithNoBundleForTargetServerIssuesZeroRequests(): void
    {
        // The guard law: after a switch whose target server has no stored
        // bundle, the client holds NO bearer and issues NO authenticated
        // request — the previous server's credential never reaches the new
        // host's origin.
        $tokens = new TokenStore($this->tokenPath);
        $tokens->setForServer('srv-a', new TokenBundle('access-a', 'refresh-a', 'Bearer', null));
        $transport = (new FakeTransport())->json(200, ['user' => ['id' => 'u1', 'username' => 'joe']]);
        $api = new ApiClient('https://a.example', $transport);
        $store = new AuthStore($api, $tokens, 'srv-a');

        self::assertNotNull($this->await($store->restore()), 'a bound server validates its own keyed bundle');

        $api->setBaseUrl('https://b.example');
        $store->setCurrentServer('srv-b');
        $requestsBeforeSwitch = $transport->requestCount();

        self::assertNull($this->await($store->restore()));

        self::assertSame(
            $requestsBeforeSwitch,
            $transport->requestCount(),
            'a switch with no stored bundle for the target issues zero requests',
        );
        self::assertNull($api->token(), 'the foreign bearer is dropped from the client');
        self::assertNotNull($tokens->getForServer('srv-a'), 'srv-a keeps its own entry for its next session');
    }

    public function testRejectedKeyedBundleRemovesOnlyThatServersEntry(): void
    {
        // A rejection proves the REJECTED bundle bad — nothing else. The old
        // design wiped the sole slot (logging out unrelated servers) and the
        // whole-store clear() would do it again through the back door.
        $tokens = new TokenStore($this->tokenPath);
        $tokens->save(new TokenBundle('legacy-access', 'legacy-refresh', 'Bearer', null));
        $tokens->setForServer('srv-a', new TokenBundle('access-a', 'refresh-a', 'Bearer', null));
        $tokens->setForServer('srv-b', new TokenBundle('access-b', 'refresh-b', 'Bearer', null));
        // me() 401 then the transparent refresh() 401 → AuthError reject arm.
        $api = new ApiClient('https://a.example', (new FakeTransport())
            ->json(401, ['error' => 'Unauthorized'])
            ->json(401, ['error' => 'Invalid refresh token']));
        $store = new AuthStore($api, $tokens, 'srv-a');

        self::assertNull($this->await($store->restore()));

        self::assertNull($tokens->getForServer('srv-a'), 'the rejected server entry is removed');
        self::assertNotNull($tokens->getForServer('srv-b'), 'another server entry is untouched');
        self::assertNotNull($tokens->load(), 'the legacy slot is untouched by a keyed rejection');
    }

    public function testLegacyBundleIsHonouredOnceAndStampedToTheValidatingServer(): void
    {
        // Migration feed: the pre-per-server single slot may boot a keyed
        // server ONCE, and the validation that succeeds is the provenance
        // stamp — the bundle then lives keyed, and the slot retires.
        $tokens = new TokenStore($this->tokenPath);
        $tokens->save(new TokenBundle('migrated-access', 'migrated-refresh', 'Bearer', null));
        $api = new ApiClient('https://a.example', (new FakeTransport())->json(200, ['user' => ['id' => 'u1', 'username' => 'joe']]));
        $store = new AuthStore($api, $tokens, 'srv-a');

        self::assertNotNull($this->await($store->restore()));

        $stamped = $tokens->getForServer('srv-a');
        self::assertNotNull($stamped, 'the validated legacy bundle is re-stamped to the server that proved it good');
        self::assertSame('migrated-access', $stamped->accessToken);
        self::assertNull($tokens->load(), 'the legacy slot retires after the migration');
    }

    public function testRotateDuringMeStampsTheNewerBundleNotTheCapturedOne(): void
    {
        // [review console-api-016] Boot validation of a legacy-slot token can
        // transparently refresh INSIDE me(): the persist hook saves the rotated
        // bundle keyed to this server mid-call, and the migration stamp must
        // follow it — re-persisting the pre-rotate capture would clobber the
        // newer bundle and hand next boot a refresh token the server already
        // invalidated (login loop).
        $tokens = new TokenStore($this->tokenPath);
        $tokens->save(new TokenBundle('old-access', 'old-refresh', 'Bearer', null));
        // me() 401 → transparent refresh 200 (rotation) → me() retry 200.
        $api = new ApiClient('https://a.example', (new FakeTransport())
            ->json(401, ['error' => 'Unauthorized'])
            ->json(200, [
                'access_token' => 'rotated-access',
                'refresh_token' => 'rotated-refresh',
                'token_type' => 'Bearer',
                'expires_in' => 3600,
            ])
            ->json(200, ['user' => ['id' => 'u1', 'username' => 'joe']]));
        $store = new AuthStore($api, $tokens, 'srv-a');

        self::assertNotNull($this->await($store->restore()));

        $stamped = $tokens->getForServer('srv-a');
        self::assertNotNull($stamped);
        self::assertSame('rotated-access', $stamped->accessToken, 'the stamp follows the rotate, not the capture');
        self::assertSame('rotated-refresh', $stamped->refreshToken);
        self::assertNull($tokens->load(), 'the legacy slot retires after the migration');

        // Probe the persisted shape from disk, not just the live cache: the
        // on-disk JSON must carry the NEWER bundle under the stamp server.
        $fresh = new TokenStore($this->tokenPath);
        self::assertSame('rotated-access', $fresh->getForServer('srv-a')?->accessToken);
        $decoded = json_decode((string) file_get_contents($this->tokenPath), true);
        $byServer = is_array($decoded) ? ($decoded['by_server'] ?? null) : null;
        $srvAEntry = is_array($byServer) ? ($byServer['srv-a'] ?? null) : null;
        self::assertSame(
            'rotated-access',
            is_array($srvAEntry) ? ($srvAEntry['access_token'] ?? null) : null,
            'the on-disk JSON carries the rotated bundle, not the rotated-out one',
        );
    }

    public function testTokenPersistFailureIsSwallowedButLogged(): void
    {
        // [review console-api-043] Best-effort persist keeps an otherwise-good
        // session alive across a disk hiccup — but the swallow is no longer
        // silent: a read-only mount / full disk must leave a trace, or the
        // user loses their token at next boot with nothing to explain why.
        @mkdir($this->dir);
        $blocked = $this->dir . '/blocked';
        self::assertNotFalse(file_put_contents($blocked, 'stands in for an unwritable mount'));
        $tokens = new TokenStore($blocked . '/token.json');
        $api = new ApiClient('https://srv', (new FakeTransport())->json(200, $this->authResponse()));
        $store = new AuthStore($api, $tokens);

        $logFile = tempnam(sys_get_temp_dir(), 'phlix-authlog-');
        self::assertIsString($logFile);
        $previous = ini_get('error_log');
        ini_set('error_log', $logFile);
        try {
            $user = $this->await($store->login('joe', 'pw'));
            // The persist — and its failure — now runs at flush time, not on
            // the settle path [review console-api-023]; the trace law
            // [console-api-043] is unchanged, only its moment moved.
            $store->flushPending();
        } finally {
            ini_set('error_log', $previous === false ? '' : (string) $previous);
        }

        self::assertInstanceOf(
            AuthUser::class,
            $user,
            'a disk hiccup must not break the otherwise-good session',
        );
        self::assertSame('joe', $user->username);
        $written = (string) file_get_contents($logFile);
        unlink($logFile);

        self::assertStringContainsString('AuthStore::onTokenChanged persist failed', $written);
        self::assertStringContainsString(
            'Cannot create token directory',
            $written,
            'the swallowed throw names itself on the sanctioned log surface',
        );
    }

    public function testUnboundStoreRetiresOnlyTheLegacySlot(): void
    {
        // The env-stub (pre-per-server) shape keeps its old single-slot life:
        // persists land in the legacy slot, logout retires exactly that slot
        // — keyed entries belong to bound sessions and stay.
        $tokens = new TokenStore($this->tokenPath);
        $tokens->save(new TokenBundle('legacy-access', 'legacy-refresh', 'Bearer', null));
        $tokens->setForServer('srv-a', new TokenBundle('access-a', 'refresh-a', 'Bearer', null));
        $api = new ApiClient('https://srv', (new FakeTransport())->json(200, $this->authResponse()));
        $store = new AuthStore($api, $tokens);

        $this->await($store->login('joe', 'pw'));
        $store->flushPending();
        self::assertSame('access-1', $tokens->load()?->accessToken, 'an unbound persist writes the legacy slot');

        $store->logout();

        self::assertNull($tokens->load(), 'unbound logout retires the legacy slot');
        self::assertNotNull($tokens->getForServer('srv-a'), 'keyed entries are not an unbound store to clear');
    }

    public function testDetachServerTokenReturnsTheBundleAndClearsExactlyThatEntry(): void
    {
        // Removal path hands the caller the credential for a best-effort
        // revoke while it is still in hand — and touches nothing else.
        $tokens = new TokenStore($this->tokenPath);
        $tokens->setForServer('srv-a', new TokenBundle('access-a', 'refresh-a', 'Bearer', null));
        $tokens->setForServer('srv-b', new TokenBundle('access-b', 'refresh-b', 'Bearer', null));
        $api = new ApiClient('https://a.example', new FakeTransport());
        $store = new AuthStore($api, $tokens, 'srv-a');
        $bearer = $tokens->getForServer('srv-a');
        self::assertNotNull($bearer);
        $api->setToken($bearer);

        $detached = $store->detachServerToken('srv-b');

        self::assertNotNull($detached, 'the removed server bundle is handed to the caller');
        self::assertSame('access-b', $detached->accessToken);
        self::assertNull($tokens->getForServer('srv-b'), 'its entry is gone');
        self::assertNotNull($api->token(), 'removing another server entry keeps the bound bearer');

        self::assertSame('access-a', $store->detachServerToken('srv-a')?->accessToken);
        self::assertNull($api->token(), 'removing the bound server entry drops the in-memory bearer');
    }

    // ---- deferred, coalesced persistence [review console-api-023] ----

    public function testTokenRotationsCoalesceIntoOneFlushAtLoopIdle(): void
    {
        // The law this cure exists for: the auth settle path carries no disk
        // write, and a burst of rotations before the loop next idles costs
        // ONE flush — the newest bundle, on disk, at 0600. The recording loop
        // makes the coalescing observable: it counts flush jobs armed, and the
        // test decides when "loop idle" happens.
        $tokens = new TokenStore($this->tokenPath);
        $loop = new TickRecordingLoop();
        $api = new ApiClient('https://srv', (new FakeTransport())
            ->json(200, $this->authResponse('access-1'))
            ->json(200, $this->authResponse('access-2'))
            ->json(200, $this->authResponse('access-3')));
        $store = new AuthStore($api, $tokens, null, $loop);

        $this->await($store->login('joe', 'pw'));
        $this->await($store->login('joe', 'pw'));
        $this->await($store->login('joe', 'pw'));

        self::assertCount(1, $loop->ticks, 'three rotations arm one futureTick, not three writes');
        self::assertFalse(file_exists($this->tokenPath), 'nothing reaches the disk while the loop has not idled');

        $loop->drainTicks();

        self::assertSame('access-3', $tokens->load()?->accessToken, 'the single flush writes the NEWEST bundle');
        self::assertCount(0, $loop->ticks, 'the flush consumed its scheduling — no second write is armed');
        clearstatcache();
        self::assertSame(
            0o600,
            fileperms($this->tokenPath) & 0o777,
            'the deferred write keeps the vault mode law [review console__shell #002]',
        );
    }

    public function testLogoutDiscardsAPendingRotationSoTheFlushNeverResurrectsIt(): void
    {
        // Deferral must not smuggle a credential past the removal that ended
        // its session: logout retires the queued write along with the disk
        // entry, so the idle flush that follows writes nothing
        // [review console__secaudit #1 / CU-004].
        $tokens = new TokenStore($this->tokenPath);
        $loop = new TickRecordingLoop();
        $api = new ApiClient('https://srv', (new FakeTransport())->json(200, $this->authResponse()));
        $store = new AuthStore($api, $tokens, null, $loop);

        $this->await($store->login('joe', 'pw'));
        self::assertCount(1, $loop->ticks, 'the rotation is pending, not yet written');

        $store->logout();
        $loop->drainTicks();

        self::assertFalse(file_exists($this->tokenPath), 'the discarded rotation never reaches the disk');
        self::assertFalse($tokens->exists());
    }

    private function await(PromiseInterface $promise, float $timeout = 2.0): mixed
    {
        $state = ['done' => false, 'value' => null, 'error' => null];
        $promise->then(
            function ($v) use (&$state): void {
                $state['value'] = $v;
                $state['done'] = true;
                Loop::stop();
            },
            function ($e) use (&$state): void {
                $state['error'] = $e;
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

/**
 * A LoopInterface double that records futureTick() registrations instead of
 * running a loop. The coalescing proof needs to see HOW MANY flush jobs a
 * rotation burst armed and to fire them at the moment the test calls idle —
 * neither of which a real pump can show without reintroducing timing races.
 *
 * Sibling of {@see \Phlix\Console\Tests\Api\FakeClockLoop}: same unit boundary
 * (everything outside the surface under test throws), narrowed to the tick
 * queue, which is all AuthStore schedules on.
 */
final class TickRecordingLoop implements LoopInterface
{
    /** @var list<callable> Ticks recorded and not yet drained. */
    public array $ticks = [];

    public function futureTick($listener)
    {
        $this->ticks[] = $listener;
    }

    /**
     * Fire every recorded tick exactly as loop idle would: a tick armed by a
     * fired tick runs in the same drain.
     */
    public function drainTicks(): void
    {
        while ($this->ticks !== []) {
            $queue = $this->ticks;
            $this->ticks = [];
            foreach ($queue as $listener) {
                $listener();
            }
        }
    }

    public function addTimer($interval, $callback): TimerInterface
    {
        throw new \LogicException('TickRecordingLoop: timers are outside this pump.');
    }

    public function addPeriodicTimer($interval, $callback): TimerInterface
    {
        throw new \LogicException('TickRecordingLoop: periodic timers are outside this pump.');
    }

    public function cancelTimer(TimerInterface $timer): void
    {
        throw new \LogicException('TickRecordingLoop: timer cancellation is outside this pump.');
    }

    public function addReadStream($stream, $listener)
    {
        throw new \LogicException('TickRecordingLoop: stream scheduling is outside this pump.');
    }

    public function addWriteStream($stream, $listener)
    {
        throw new \LogicException('TickRecordingLoop: stream scheduling is outside this pump.');
    }

    public function removeReadStream($stream)
    {
        throw new \LogicException('TickRecordingLoop: stream scheduling is outside this pump.');
    }

    public function removeWriteStream($stream)
    {
        throw new \LogicException('TickRecordingLoop: stream scheduling is outside this pump.');
    }

    public function addSignal($signal, $listener)
    {
        throw new \LogicException('TickRecordingLoop: signal handling is outside this pump.');
    }

    public function removeSignal($signal, $listener)
    {
        throw new \LogicException('TickRecordingLoop: signal handling is outside this pump.');
    }

    public function run()
    {
        throw new \LogicException('TickRecordingLoop: the test drives ticks explicitly; run() must not be reached.');
    }

    public function stop()
    {
        throw new \LogicException('TickRecordingLoop: the test drives ticks explicitly; stop() must not be reached.');
    }
}
