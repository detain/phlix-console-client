<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Config;

use Phlix\Console\Config\AtomicJsonPublisher;
use Phlix\Console\Config\LoadErrorCode;
use Phlix\Console\Config\TokenBundle;
use Phlix\Console\Config\TokenStore;
use PHPUnit\Framework\TestCase;

final class TokenStoreTest extends TestCase
{
    private string $dir;
    private string $path;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/phlix-token-' . bin2hex(random_bytes(6));
        $this->path = $this->dir . '/token.json';
    }

    protected function tearDown(): void
    {
        if (is_file($this->dir)) {
            @unlink($this->dir);
        } else {
            foreach (glob($this->dir . '/*') ?: [] as $f) {
                @unlink($f);
            }
            // sidecar lock is dot-prefixed: invisible to glob('*'), swept here
            @unlink($this->dir . '/.token.json.lock');
            @rmdir($this->dir);
        }
        parent::tearDown();
    }

    public function testLoadReturnsNullWhenAbsent(): void
    {
        $store = new TokenStore($this->path);

        self::assertFalse($store->exists());
        self::assertNull($store->load());
    }

    public function testSaveThenLoadRoundTrips(): void
    {
        $store = new TokenStore($this->path);
        $bundle = new TokenBundle('access', 'refresh', 'Bearer', 1_700_000_000);

        $store->save($bundle);

        self::assertTrue($store->exists());
        self::assertEquals($bundle, $store->load());
    }

    public function testSaveCreatesDirectoryAndOwnerOnlyPermissions(): void
    {
        $store = new TokenStore($this->path);
        $store->save(new TokenBundle('a', 'r'));

        self::assertDirectoryExists($this->dir);
        self::assertSame('0600', substr(sprintf('%o', fileperms($this->path)), -4));
    }

    public function testSaveUnderAnOpenUmaskStillLandsOwnerOnlyAndRestoresTheCaller(): void
    {
        $previous = umask(0o000);

        try {
            (new TokenStore($this->path))->save(new TokenBundle('a', 'r'));

            // The temp file is created under a 0o077 mask, so the end state is
            // 0600 even when the caller's umask would admit world reads - and
            // persist() must restore the caller's umask on the way out (a 0o077
            // leak would poison every later file the process creates).
            self::assertSame(0o000, umask());
            self::assertSame('0600', substr(sprintf('%o', fileperms($this->path)), -4));
        } finally {
            umask($previous);
        }
    }

    public function testSaveLeavesNoTempFilesBehind(): void
    {
        $store = new TokenStore($this->path);
        $store->save(new TokenBundle('a', 'r'));

        self::assertSame(['token.json'], array_map('basename', glob($this->dir . '/*') ?: []));
    }

    public function testLoadReturnsNullForInvalidJson(): void
    {
        @mkdir($this->dir, 0o700, true);
        file_put_contents($this->path, 'not json');

        self::assertNull((new TokenStore($this->path))->load());
    }

    public function testLoadReturnsNullForTokenWithoutAccessToken(): void
    {
        @mkdir($this->dir, 0o700, true);
        file_put_contents($this->path, json_encode(['refresh_token' => 'r']));

        self::assertNull((new TokenStore($this->path))->load(), 'a bundle with no access token is invalid');
    }

    public function testClearRemovesToken(): void
    {
        $store = new TokenStore($this->path);
        $store->save(new TokenBundle('a', 'r'));

        $store->clear();

        self::assertFalse($store->exists());
        $store->clear(); // idempotent, must not error
    }

    public function testSaveThrowsWhenDirectoryCannotBeCreated(): void
    {
        // A regular file where the directory should be makes mkdir() fail.
        file_put_contents($this->dir, 'i am a file');
        $store = new TokenStore($this->dir . '/token.json');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Cannot create token directory');

        $store->save(new TokenBundle('a', 'r'));
    }

    public function testDefaultStoreUsesConfigDir(): void
    {
        $prev = getenv('XDG_CONFIG_HOME');
        putenv('XDG_CONFIG_HOME=' . $this->dir);
        try {
            self::assertSame($this->dir . '/phlix/token.json', TokenStore::default()->path());
        } finally {
            $prev === false ? putenv('XDG_CONFIG_HOME') : putenv('XDG_CONFIG_HOME=' . $prev);
        }
    }

    // [CON-36] A token file that exists but cannot be honoured is LOUD, the
    // Config::$loadError idiom: the caller is still signed out (null bundles),
    // but loadError() names why so boot toasts it and doctor WARNs it.

    public function testAbsentTokenFileIsSilence(): void
    {
        self::assertNull(
            (new TokenStore($this->path))->loadError(),
            'a missing token file is a fresh install, not an error',
        );
    }

    public function testValidTokenFileLoadsWithoutALoadError(): void
    {
        (new TokenStore($this->path))->setForServer('s1', new TokenBundle('a', 'r'));

        self::assertNull((new TokenStore($this->path))->loadError());
    }

    public function testInvalidJsonTokenFileCarriesALoadErrorAndIsLeftUntouched(): void
    {
        @mkdir($this->dir, 0o700, true);
        file_put_contents($this->path, '{"by_server": {"s1": {"access_token": "a"');

        $store = new TokenStore($this->path);
        self::assertNull($store->getForServer('s1'));
        self::assertNull($store->load());
        $error = $store->loadError();
        self::assertNotNull($error, 'a corrupted token file must surface a reason, never silence');
        self::assertSame(LoadErrorCode::TokenInvalidJson, $error->code, '#015: the failure carries its machine code');
        self::assertStringContainsString('not valid JSON', $error->message());
        self::assertStringContainsString($this->path, $error->message());
        self::assertSame(
            '{"by_server": {"s1": {"access_token": "a"',
            file_get_contents($this->path),
            'loading must never rewrite the broken file',
        );
    }

    public function testEmptyTokenFileCarriesALoadError(): void
    {
        @mkdir($this->dir, 0o700, true);
        file_put_contents($this->path, '');

        $error = (new TokenStore($this->path))->loadError();
        self::assertSame(LoadErrorCode::TokenEmpty, $error->code, '#015: an empty token file reports its machine code');
        self::assertStringContainsString('empty', $error->message());
    }

    public function testNonObjectTokenFileCarriesALoadError(): void
    {
        @mkdir($this->dir, 0o700, true);
        file_put_contents($this->path, '42');

        $error = (new TokenStore($this->path))->loadError();
        self::assertSame(LoadErrorCode::TokenInvalidJson, $error->code, '#015: a scalar document is an invalid JSON shape');
        self::assertSame('not a JSON object', $error->params['reason'], '#015: the reason rides as a parameter, not baked prose');
        self::assertStringContainsString('not a JSON object', $error->message());
    }

    public function testMalformedByServerMapCarriesALoadError(): void
    {
        @mkdir($this->dir, 0o700, true);
        file_put_contents($this->path, json_encode(['by_server' => 'junk']));

        $error = (new TokenStore($this->path))->loadError();
        self::assertSame(LoadErrorCode::TokenMalformedMap, $error->code, '#015: a non-map by_server reports its machine code');
        self::assertStringContainsString('by_server', $error->message());
    }

    public function testUnreadableTokenFileCarriesALoadError(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            // [S-shell-027] root reads a 0000 file, so the refusal cannot be
            // staged on a root-capable box — and the old body skipped the test
            // WHOLE there, which is exactly where CI tends to run. Run the arm
            // root cannot dodge instead: chmod() is real for root, so a store
            // that stopped minting owner-only bytes is convicted here, on the
            // mode of the paths it created, not excused by the venue.
            (new TokenStore($this->path))->save(new TokenBundle('a', 'r'));

            clearstatcache();
            self::assertSame(
                0o600,
                fileperms($this->path) & 0o777,
                'the token document root writes must still be owner-only — the class, not the uid, sets the mode',
            );
            self::assertSame(
                0o700,
                fileperms($this->dir) & 0o777,
                'the store directory the class creates must be owner-only too',
            );
            self::assertSame(
                0o600,
                fileperms($this->dir . '/.token.json.lock') & 0o777,
                'the sidecar lock must not advertise more reach than the document it guards [#022]',
            );

            return;
        }
        @mkdir($this->dir, 0o700, true);
        file_put_contents($this->path, '{}');
        chmod($this->path, 0o000);
        try {
            $error = (new TokenStore($this->path))->loadError();
            self::assertSame(LoadErrorCode::TokenUnreadable, $error->code, '#015: an unreadable token file reports its machine code');
            self::assertStringContainsString('could not be read', $error->message());
        } finally {
            chmod($this->path, 0o600);
        }
    }

    public function testASuccessfulPersistClearsTheLoadError(): void
    {
        @mkdir($this->dir, 0o700, true);
        file_put_contents($this->path, 'not json');

        $store = new TokenStore($this->path);
        self::assertNotNull($store->loadError());
        $store->setForServer('s1', new TokenBundle('a', 'r'));

        self::assertNull($store->loadError(), 'the next sign-in replaced the broken file; nothing left to warn about');
        self::assertNull((new TokenStore($this->path))->loadError());
    }

    public function testMalformedPerServerEntriesAreCounted(): void
    {
        @mkdir($this->dir, 0o700, true);
        file_put_contents($this->path, json_encode([
            'by_server' => [
                'good' => ['access_token' => 'good-token'],
                'junk' => 'not-an-entry',
                'empty' => [],
            ],
        ]));

        $store = new TokenStore($this->path);
        $error = $store->loadError();
        self::assertNotNull($error, '#037: entries dropped as malformed must be counted, never silence');
        self::assertSame(LoadErrorCode::TokenDroppedEntries, $error->code);
        self::assertSame(2, $error->params['count']);
        self::assertStringContainsString('2', $error->message());
        $good = $store->getForServer('good');
        self::assertNotNull($good, '#037: the honourable entry must still load');
        self::assertSame('good-token', $good->accessToken);
        self::assertNull($store->getForServer('junk'));

        $store->setForServer('s9', new TokenBundle('a', 'r'));
        self::assertNull($store->loadError(), 'the persist replaced the file; the drop note is spent');
    }

    public function testASingleDroppedEntryRendersTheSingularSentence(): void
    {
        // [S-shell-030] The producer's count rides through the plural pair:
        // one rotten row must read '1 saved token entry was …', never the
        // plural 'entries were' with a literal 1 in front of it.
        @mkdir($this->dir, 0o700, true);
        file_put_contents($this->path, json_encode([
            'by_server' => [
                'good' => ['access_token' => 'good-token'],
                'junk' => 'not-an-entry',
            ],
        ]));

        $error = (new TokenStore($this->path))->loadError();
        self::assertNotNull($error);
        self::assertSame(LoadErrorCode::TokenDroppedEntries, $error->code);
        self::assertSame(1, $error->params['count']);
        self::assertStringStartsWith('1 saved token entry was', $error->message());
        self::assertStringNotContainsString('entries were', $error->message());
        // The machine code stays the base key — doctor and tests cite one
        // stable name; only the rendered sentence takes the plural arm.
        self::assertSame('token.load.dropped_entries', $error->machineCode());
    }

    public function testMalformedShapeAccessTokensFoldIntoTheDroppedCount(): void
    {
        // [review phlix-console-shell-039] A corrupt vault entry folds to the
        // invalid sentinel at fromArray (never crashes the load) and lands in
        // the same counted machine code as the #037 malformed-entry path.
        @mkdir($this->dir, 0o700, true);
        file_put_contents($this->path, json_encode([
            'by_server' => [
                'good' => ['access_token' => 'abc-_123/x='],
                'header-splitter' => ['access_token' => "live\r\nx: 1"],
                'wrong-type' => ['access_token' => 'fine', 'token_type' => 'MAC'],
            ],
        ]));

        $store = new TokenStore($this->path);
        $error = $store->loadError();
        self::assertNotNull($error, '#039: a malformed on-disk shape is counted, never a crash');
        self::assertSame(LoadErrorCode::TokenDroppedEntries, $error->code);
        self::assertSame(2, $error->params['count']);
        $good = $store->getForServer('good');
        self::assertNotNull($good, 'the honourable base64url/base64 shape must load');
        self::assertSame('abc-_123/x=', $good->accessToken);
        self::assertNull($store->getForServer('header-splitter'));
        self::assertNull($store->getForServer('wrong-type'));
    }

    // [CON-41] getForServer() returns expired bundles ON PURPOSE: expiry is
    // healed reactively by the ApiClient 401 refresh-and-retry, which needs
    // the stored refresh token. Filtering on expiry would force a re-login.

    public function testGetForServerReturnsAnExpiredBundleSoTheRefreshPathCanHealIt(): void
    {
        $expired = new TokenBundle('a', 'r', 'Bearer', expiresAt: 1);
        (new TokenStore($this->path))->setForServer('s1', $expired);

        $bundle = (new TokenStore($this->path))->getForServer('s1');
        self::assertNotNull($bundle);
        self::assertTrue($bundle->isExpired());
        self::assertSame('r', $bundle->refreshToken);
    }

    // [review console__shell #001] Writes are lock-serialized read-merge-writes:
    // the merge base is the DISK's current map, never this instance's possibly
    // stale cache. A stale second writer can neither clobber a concurrent
    // sign-in nor resurrect an entry another writer cleared.

    public function testMergePreservesAConcurrentWriterSSignIn(): void
    {
        $a = new TokenStore($this->path);
        $a->setForServer('s1', new TokenBundle('a1', 'r1'));

        $b = new TokenStore($this->path);
        self::assertTrue($b->exists()); // b's cache snapshots {s1} — about to go stale

        $a->setForServer('s2', new TokenBundle('a2', 'r2')); // lands while b holds the stale view
        $b->setForServer('s3', new TokenBundle('a3', 'r3'));

        $onDisk = json_decode((string) file_get_contents($this->path), true);
        $keys = array_keys($onDisk['by_server']);
        sort($keys);
        self::assertSame(['s1', 's2', 's3'], $keys, 'b must not persist a stale map over a concurrent write');
        self::assertNotNull(
            $b->getForServer('s2'),
            'a successful persist refreshes the cache from the MERGED state, not the request',
        );
    }

    public function testStaleWriterCannotResurrectAClearedToken(): void
    {
        $a = new TokenStore($this->path);
        $a->setForServer('s1', new TokenBundle('a1', 'r1'));

        $stale = new TokenStore($this->path);
        self::assertTrue($stale->exists()); // snapshots {s1}

        $a->clear(); // a logout revokes s1 on disk
        $stale->setForServer('late', new TokenBundle('l', 'lr')); // async writer with the stale view

        $onDisk = json_decode((string) file_get_contents($this->path), true);
        self::assertSame(
            ['late'],
            array_keys($onDisk['by_server']),
            'a revoked entry stays revoked - the stale writer merges onto the disk, not its cache',
        );
    }

    // [review console__shell #009] An unencodable payload aborts BEFORE any temp
    // exists - nothing is renamed over a good (or absent) file.
    // [review phlix-console-shell-039] restaged: a malformed ACCESS token never
    // survives construction at all, so the unencodable shape now rides the
    // (unvalidated) refresh field to reach the encode abort.

    public function testConstructorRejectsAMalformedAccessTokenBeforeAnythingElse(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new TokenBundle("\xB3bad", 'r');
    }

    public function testUnencodablePayloadAbortsBeforeTheFileIsPublished(): void
    {
        try {
            (new TokenStore($this->path))->setForServer('s1', new TokenBundle('a', "\xB3bad"));
            self::fail('an unencodable bundle must abort the write');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('Cannot encode token file payload', $e->getMessage());
        }

        self::assertFileDoesNotExist($this->path, 'the encode check fires before any publish');
        self::assertSame([], glob($this->dir . '/*.tmp') ?: [], 'no temp debris survives the abort');
    }

    // [review console__shell #010] A positive short byte count (ENOSPC / EIO
    // mid-stream) is an abort, not a success - '=== false' would have renamed a
    // truncated document over the good file.

    public function testShortWriteAbortsAndLeavesTheGoodFileIntact(): void
    {
        (new TokenStore($this->path))->setForServer('s1', new TokenBundle('a1', 'r1'));
        $before = (string) file_get_contents($this->path);

        $shortWriter = new TokenStore($this->path, new AtomicJsonPublisher(
            // fake the ENOSPC/EIO mid-stream shape: a write that returns short
            static fn ($handle, string $payload): int => strlen($payload) - 1,
        ));

        try {
            $shortWriter->setForServer('s2', new TokenBundle('a2', 'r2'));
            self::fail('a short write must abort the publish');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('Cannot write token file', $e->getMessage());
        }

        self::assertSame($before, file_get_contents($this->path), 'the good file survives a short write');
        self::assertSame([], glob($this->dir . '/*.tmp') ?: [], 'the discarded temp leaves no debris behind');
    }

    // [review console__shell #002] A temp that cannot be exclusively created (or,
    // one step earlier, a lock that cannot be taken) is a hard error: there is no
    // fall-through to a non-exclusive write that would follow a symlink or land
    // with default permissions.

    public function testWritesAreRefusedWhenTheLockCannotBeTaken(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            // [S-shell-027] Root walks straight through a 0500 directory, so
            // the refusal cannot be staged there — but the old body skipped the
            // WHOLE test on a root-capable box, which is precisely where CI
            // runs, so the write-protocol leg went unexercised exactly where
            // it matters. Root cannot dodge a mode the class itself mints:
            // chmod()/umask() are real for root, so convict the class on the
            // modes of the paths it created instead of excusing the venue.
            (new TokenStore($this->path))->setForServer('s1', new TokenBundle('a', 'r'));

            clearstatcache();
            self::assertFileExists($this->path);
            self::assertSame(
                0o600,
                fileperms($this->path) & 0o777,
                'a token document written by root must still be owner-only — the class sets the mode, not the uid',
            );
            self::assertSame(
                0o700,
                fileperms($this->dir) & 0o777,
                'the store directory the class creates must be owner-only too',
            );
            self::assertSame(
                0o600,
                fileperms($this->dir . '/.token.json.lock') & 0o777,
                'the sidecar lock must not advertise more reach than the document it guards [#022]',
            );
            self::assertSame([], glob($this->dir . '/*.tmp') ?: [], 'a completed publish leaves no temp debris');

            return;
        }
        @mkdir($this->dir, 0o700, true);
        chmod($this->dir, 0o500);

        try {
            try {
                (new TokenStore($this->path))->setForServer('s1', new TokenBundle('a', 'r'));
                self::fail('the write must be refused when the lock file cannot be opened');
            } catch (\RuntimeException $e) {
                self::assertStringContainsString('Cannot open lock file', $e->getMessage());
            }

            self::assertFileDoesNotExist($this->path);
        } finally {
            chmod($this->dir, 0o700);
        }
    }

    // [review console__shell #001] clear() honors its own 'no-op if absent'
    // docblock literally: an absent store stays absent - no manufactured file.

    public function testClearWithoutAFileCreatesNothing(): void
    {
        $store = new TokenStore($this->path);
        $store->clear();

        self::assertFileDoesNotExist($this->path);
        self::assertFalse(is_dir($this->dir), 'absence means absence: no directory, no file, no error');
    }

    // [review console__shell #036] Crash leftovers from the store's own name
    // family are swept at load; foreign files are untouchable.

    public function testLoadSweepsOwnTempDebrisAndIgnoresForeignNames(): void
    {
        (new TokenStore($this->path))->setForServer('s1', new TokenBundle('a', 'r'));

        file_put_contents($this->path . '.deadbeef.tmp', 'our own leftover');
        file_put_contents($this->dir . '/token.json.tmp', 'deterministic-era leftover');
        file_put_contents($this->dir . '/other.txt.tmp', 'foreign');
        file_put_contents($this->dir . '/token.json.keep', 'foreign');

        self::assertTrue((new TokenStore($this->path))->exists()); // load triggers the sweep

        self::assertFileDoesNotExist($this->path . '.deadbeef.tmp');
        self::assertFileDoesNotExist($this->dir . '/token.json.tmp');
        self::assertFileExists($this->dir . '/other.txt.tmp', 'the sweep only ever touches our own family');
        self::assertFileExists($this->dir . '/token.json.keep');
    }

    // Hygiene law: the sidecar lock is dot-prefixed, so the no-temp-left-behind
    // view of the store directory keeps naming the token file alone.

    public function testTheSidecarLockSitsDotHiddenBesideTheStore(): void
    {
        (new TokenStore($this->path))->save(new TokenBundle('a', 'r'));

        self::assertSame(['token.json'], array_map('basename', glob($this->dir . '/*') ?: []));
        self::assertFileExists(
            $this->dir . '/.token.json.lock',
            'the lock is real - just dot-hidden from hygiene globs',
        );
    }

    // ---- revocation custody [review console-shell-011] ----

    public function testAFingerprintIsTheSha256OfTheBearer(): void
    {
        self::assertSame(
            hash('sha256', 'some-bearer'),
            TokenStore::fingerprint('some-bearer'),
            'the queue reference is the bearer\'s one-way fingerprint',
        );
        self::assertTrue(TokenStore::refIsWellFormed(str_repeat('a', 64)));
        self::assertFalse(TokenStore::refIsWellFormed('short'), 'a bearer is not a well-formed ref');
        self::assertFalse(TokenStore::refIsWellFormed(str_repeat('A', 64)), 'refs are lowercase hex');
    }

    public function testParkedRevocationSecretResolvesBackToTheBearer(): void
    {
        $store = new TokenStore($this->path);
        $ref = $store->parkRevocation('eyJhbGciOi.vaulted');

        self::assertSame(hash('sha256', 'eyJhbGciOi.vaulted'), $ref);
        self::assertSame('eyJhbGciOi.vaulted', (new TokenStore($this->path))->revocationSecret($ref), 'a fresh read resolves it');
        self::assertNull((new TokenStore($this->path))->revocationSecret(str_repeat('b', 64)), 'an unknown ref resolves to nothing');
    }

    public function testParkedSecretsRideTheirOwnSectionAndNeverTheRoster(): void
    {
        $store = new TokenStore($this->path);
        $store->setForServer('s1', new TokenBundle('live-session', 'r1'));
        $ref = $store->parkRevocation('owed-revoke');

        $onDisk = json_decode((string) file_get_contents($this->path), true);
        self::assertSame(['by_server', 'revocations'], array_keys($onDisk), 'the parked secret has its own section');
        self::assertSame(['s1'], array_keys($onDisk['by_server']), 'a parked revoke is never a session entry');
        self::assertSame([$ref => 'owed-revoke'], $onDisk['revocations']);
        self::assertNull($store->getForServer('s2'), 'the parked bearer does not masquerade as a sign-in');
    }

    public function testAnEmptyParkingLotIsAbsentNotAnEmptySection(): void
    {
        $store = new TokenStore($this->path);
        $store->setForServer('s1', new TokenBundle('a', 'r'));

        self::assertSame(
            ['by_server'],
            array_keys(json_decode((string) file_get_contents($this->path), true)),
            'a vault with nothing queued keeps the exact document shape it had before the section existed',
        );

        $ref = $store->parkRevocation('owed');
        $store->dropRevocations([$ref]);

        self::assertSame(
            ['by_server'],
            array_keys(json_decode((string) file_get_contents($this->path), true)),
            'retiring the last parked secret restores the pre-section shape',
        );
    }

    public function testDropRevocationsIsAGenuineNoOpWhenNothingNamedIsParked(): void
    {
        $store = new TokenStore($this->path);
        $store->setForServer('s1', new TokenBundle('a', 'r'));
        $before = (string) file_get_contents($this->path);

        $store->dropRevocations([str_repeat('c', 64)]);

        self::assertSame($before, file_get_contents($this->path), 'an absent drop never rewrites the file');
    }

    public function testParkingIsAMergeAgainstDiskNotAStaleCachePromotion(): void
    {
        $a = new TokenStore($this->path);
        $b = new TokenStore($this->path);
        $a->parkRevocation('first');
        $b->parkRevocation('second');
        $a->parkRevocation('third');

        $store = new TokenStore($this->path);
        foreach (['first', 'second', 'third'] as $bearer) {
            self::assertSame(
                $bearer,
                $store->revocationSecret(TokenStore::fingerprint($bearer)),
                'a concurrent park never clobbers another writer\'s parked secret',
            );
        }
    }

    public function testARottingParkedEntryIsCountedLoudlyAndDropped(): void
    {
        // A bearer whose ref does not match it cannot be resolved by the row
        // that names the ref — it is a malformed saved entry, same register as
        // the bundle-map rot law [console__shell #037].
        @mkdir($this->dir, 0o700, true);
        file_put_contents($this->path, (string) json_encode([
            'by_server' => (object) [],
            'revocations' => [str_repeat('d', 64) => 'mismatched-bearer'],
        ]));

        $store = new TokenStore($this->path);

        self::assertNull($store->revocationSecret(str_repeat('d', 64)), 'the mismatched entry never resolves');
        $error = $store->loadError();
        self::assertNotNull($error, 'per-entry rot inside the parked section is loud, not silent');
        self::assertSame(LoadErrorCode::TokenDroppedEntries, $error->code);
    }

    public function testAWholeGarbageRevocationsSectionReadsAsEmptyAndStaysSilent(): void
    {
        @mkdir($this->dir, 0o700, true);
        file_put_contents($this->path, (string) json_encode([
            'by_server' => ['s1' => ['access_token' => 'a', 'refresh_token' => 'r']],
            'revocations' => 'junk',
        ]));

        $store = new TokenStore($this->path);

        self::assertNull($store->loadError(), 'a lost parked secret is not a sign-in loss — the drain discloses it at the row');
        self::assertNotNull($store->getForServer('s1'), 'the session map is still honoured');
    }

    public function testParkingRefusesABearerThatCouldNeverBeDialled(): void
    {
        $store = new TokenStore($this->path);

        $this->expectException(\InvalidArgumentException::class);
        $store->parkRevocation('bad bearer');
    }
}
