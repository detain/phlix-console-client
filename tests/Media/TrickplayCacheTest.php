<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Media;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\Dto\Trickplay;
use Phlix\Console\Config\TokenBundle;
use Phlix\Console\Media\TrickplayCache;
use Phlix\Console\Tests\Api\FakeTransport;
use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use React\Promise\PromiseInterface;
use SugarCraft\Core\Util\Semaphore;
use SugarCraft\Image\DiskCache;

/**
 * The memory tier of {@see TrickplayCache}: a repeated load must not re-hit
 * the API, and the tier must be bounded — an opened-title marathon cannot
 * grow it past the LRU capacity (F-6).
 */
final class TrickplayCacheTest extends TestCase
{
    private const BASE = 'https://srv';

    public function testRepeatedLoadOfOneMediaIdHitsMemoryNotTheApi(): void
    {
        $transport = (new FakeTransport())->json(200, ['sprite_url' => '/sp.jpg', 'timeline_url' => '/tl.json']);
        $cache = $this->cache($transport);

        $first = $this->await($cache->load('m1'));
        $second = $this->await($cache->load('m1'));

        self::assertInstanceOf(Trickplay::class, $first);
        self::assertSame($first, $second, 'the memory tier returns the same resolved DTO');
        self::assertSame('/sp.jpg', $first->spriteUrl);
        self::assertSame(1, $transport->requestCount(), 'the second load must not re-fetch');
    }

    public function testConcurrentMissesForOneMediaIdFetchOnce(): void
    {
        $transport = (new FakeTransport())->json(200, ['sprite_url' => '/sp.jpg', 'timeline_url' => '/tl.json']);
        $cache = $this->cache($transport);

        $a = $cache->load('m1');
        $b = $cache->load('m1');

        $first = $this->await($a);
        $second = $this->await($b);

        self::assertSame($first, $second);
        self::assertSame(1, $transport->requestCount(), 'concurrent misses coalesce into one fetch');
    }

    public function testMemoryTierEvictsLeastRecentlyUsedBeyondCapacity(): void
    {
        $capacity = $this->memoryCapacity();
        // Every dial the loop fires needs a scripted response: the belt [review
        // phlix-console-admin-007] now rejects an over-drain instead of answering
        // with the silent 200 {} these loads used to ride.
        $transport = new FakeTransport();
        $cache = $this->cache($transport);

        foreach (range(1, $capacity + 1) as $i) {
            $transport->json(200, ['sprite_url' => '/sp.jpg', 'timeline_url' => '/tl.json']);
            $this->await($cache->load('m' . $i));
        }

        self::assertSame($capacity + 1, $transport->requestCount(), 'every distinct id fetched once');

        // The most recent entry is still warm: no new request for it.
        $this->await($cache->load('m' . ($capacity + 1)));
        self::assertSame($capacity + 1, $transport->requestCount(), 'the newest id stays cached');

        // The capacity bound evicted the oldest entry, so it re-fetches.
        $transport->json(200, ['sprite_url' => '/sp.jpg', 'timeline_url' => '/tl.json']);
        $this->await($cache->load('m1'));
        self::assertSame(
            $capacity + 2,
            $transport->requestCount(),
            'the LRU victim re-fetches — the tier is bounded',
        );
    }

    public function testSynchronousThrowClearsInFlightAndRejectsTheDeferred(): void
    {
        $transport = new class implements \Phlix\Console\Api\Transport {
            public int $calls = 0;
            public bool $boom = true;

            public function send(string $method, string $url, array $headers, string $body): PromiseInterface
            {
                $this->calls++;
                if ($this->boom) {
                    throw new \RuntimeException('sync boom');
                }

                return \React\Promise\resolve(new \React\Http\Message\Response(
                    200,
                    ['Content-Type' => 'application/json'],
                    '{"sprite_url":"/sp.jpg","timeline_url":"/tl.json"}',
                ));
            }
        };
        $api = new ApiClient(self::BASE, $transport);
        $api->setToken(new TokenBundle('t', 'r'));
        $cache = new TrickplayCache($api);

        $rejected = null;
        try {
            $this->await($cache->load('m1'));
        } catch (\RuntimeException $e) {
            $rejected = $e;
        }
        self::assertNotNull($rejected, 'the synchronous throw surfaces as a rejection, not a hang');
        self::assertSame('sync boom', $rejected->getMessage());

        // The entry is not stuck: a retry reaches the transport again and succeeds.
        $transport->boom = false;
        $callsBefore = $transport->calls;
        $tp = $this->await($cache->load('m1'));
        self::assertInstanceOf(Trickplay::class, $tp);
        self::assertGreaterThan($callsBefore, $transport->calls, 'no stuck inFlight entry short-circuits the retry');
    }

    /**
     * [S-playback-36] acceptance: the PRODUCTION shape (forProduction) serves a
     * warm disk hit with ZERO permits acquired — the reader's semaphore is
     * fully saturated by a foreign holder that never releases, so any fetch
     * path would strand the load; the reader's transport must stay untouched.
     */
    public function testForProductionServesWarmDiskHitWithZeroPermitsAcquired(): void
    {
        $dir = $this->newScratchDir();
        try {
            $writerApi = new ApiClient(self::BASE, (new FakeTransport())->json(
                200,
                ['sprite_url' => '/sp.jpg', 'timeline_url' => '/tl.json'],
            ));
            $writerApi->setToken(new TokenBundle('t', 'r'));
            $writer = TrickplayCache::forProduction($writerApi, $dir);
            self::assertInstanceOf(Trickplay::class, $this->await($writer->load('m1')));

            $sem = Semaphore::new(1);
            $this->await($sem->acquire());
            self::assertSame(0, $sem->available(), 'the only permit is held for the whole read phase');

            $neverTransport = new FakeTransport();
            $readerApi = new ApiClient(self::BASE, $neverTransport);
            $readerApi->setToken(new TokenBundle('t', 'r'));
            $reader = TrickplayCache::forProduction($readerApi, $dir, $sem);

            $tp = $this->await($reader->load('m1'));
            self::assertInstanceOf(Trickplay::class, $tp, 'a warm disk hit must settle, not queue');
            self::assertSame('/sp.jpg', $tp->spriteUrl);

            self::assertSame(0, $neverTransport->requestCount(), 'the warm read never touched the transport');
            self::assertSame(1, $sem->running(), 'no new permit was taken by the warm read');
            self::assertSame(0, $sem->waiting(), 'the warm read never queued on the saturated semaphore');
        } finally {
            $this->rmTree($dir);
        }
    }

    /**
     * [S-playback-36]: freshness travels IN the blob (tv/ts) because
     * DiskCache::get() touches mtime on every read — file age is unusable.
     */
    public function testDiskBlobCarriesFormatVersionAndTimestamp(): void
    {
        $dir = $this->newScratchDir();
        try {
            $disk = new DiskCache($dir);
            $transport = (new FakeTransport())->json(200, ['sprite_url' => '/sp.jpg', 'timeline_url' => '/tl.json']);
            $cache = new TrickplayCache($this->api($transport), $disk);

            self::assertInstanceOf(Trickplay::class, $this->await($cache->load('m1')));

            $raw = $disk->get('trickplay:m1');
            self::assertNotNull($raw, 'the fulfill path must persist the disk tier');
            $data = json_decode((string) $raw, true);
            self::assertIsArray($data);
            self::assertSame($this->diskFormatVersion(), $data['tv'], 'the blob carries the layout version');
            self::assertIsInt($data['ts']);
            self::assertLessThanOrEqual(5, abs(time() - $data['ts']), 'the blob carries the write clock');
            self::assertSame('/sp.jpg', $data['sprite_url']);
        } finally {
            $this->rmTree($dir);
        }
    }

    /** [S-playback-36]: an expired disk entry re-fetches and self-heals the file. */
    public function testExpiredDiskEntryIsRefetchedAndSelfHeals(): void
    {
        $dir = $this->newScratchDir();
        try {
            $disk = new DiskCache($dir);
            $disk->put('trickplay:m1', (string) json_encode([
                'tv' => $this->diskFormatVersion(),
                'ts' => time() - $this->diskTtl() - 10,
                'sprite_url' => '/old.jpg',
                'timeline_url' => '/old.json',
            ]));

            $transport = (new FakeTransport())->json(200, ['sprite_url' => '/new.jpg', 'timeline_url' => '/new.json']);
            $cache = new TrickplayCache($this->api($transport), $disk);

            $tp = $this->await($cache->load('m1'));
            self::assertInstanceOf(Trickplay::class, $tp);
            self::assertSame('/new.jpg', $tp->spriteUrl, 'the expired hit must not serve stale URLs');
            self::assertSame(1, $transport->requestCount());

            $data = json_decode((string) $disk->get('trickplay:m1'), true);
            self::assertIsArray($data);
            self::assertSame('/new.jpg', $data['sprite_url'], 'the refetch rewrote a fresh entry');
        } finally {
            $this->rmTree($dir);
        }
    }

    /**
     * Convicts the delete-on-reject arm specifically: the refetch itself fails,
     * so only the self-heal delete can clear the stale entry — after the
     * rejected load the disk slot must be EMPTY, not expired-but-present.
     */
    public function testExpiredEntryIsDeletedEvenWhenTheRefetchFails(): void
    {
        $dir = $this->newScratchDir();
        try {
            $disk = new DiskCache($dir);
            $disk->put('trickplay:m1', (string) json_encode([
                'tv' => $this->diskFormatVersion(),
                'ts' => time() - $this->diskTtl() - 10,
                'sprite_url' => '/old.jpg',
                'timeline_url' => '/old.json',
            ]));

            $transport = (new FakeTransport())->fail(new \RuntimeException('network down'));
            $cache = new TrickplayCache($this->api($transport), $disk);

            $rejected = null;
            try {
                $this->await($cache->load('m1'));
            } catch (\RuntimeException $e) {
                $rejected = $e;
            }
            self::assertNotNull($rejected, 'the failed refetch surfaces as a rejection');
            self::assertNull($disk->get('trickplay:m1'), 'the rejected stale entry is self-healed away');
        } finally {
            $this->rmTree($dir);
        }
    }

    /** [S-playback-36]: a blob newer than the reader's layout is never interpreted. */
    public function testNewerFormatVersionIsNeverInterpreted(): void
    {
        $dir = $this->newScratchDir();
        try {
            $disk = new DiskCache($dir);
            $disk->put('trickplay:m1', (string) json_encode([
                'tv' => $this->diskFormatVersion() + 1,
                'ts' => time(),
                'sprite_url' => '/old.jpg',
                'timeline_url' => '/old.json',
            ]));

            $transport = (new FakeTransport())->json(200, ['sprite_url' => '/new.jpg', 'timeline_url' => '/new.json']);
            $cache = new TrickplayCache($this->api($transport), $disk);

            $tp = $this->await($cache->load('m1'));
            self::assertInstanceOf(Trickplay::class, $tp);
            self::assertSame('/new.jpg', $tp->spriteUrl);
            self::assertSame(1, $transport->requestCount(), 'the future-layout blob forced a refetch');

            $data = json_decode((string) $disk->get('trickplay:m1'), true);
            self::assertIsArray($data);
            self::assertSame($this->diskFormatVersion(), $data['tv'], 'the rewrite is back at the reader layout');
        } finally {
            $this->rmTree($dir);
        }
    }

    /**
     * [S-playback-040, console-playback-060]: a blob WITHOUT tv/ts (pre-envelope
     * era or foreign writer) has no age to judge and would ride the TTL gate
     * forever — key-absent is stale: the legacy file is unlinked and the load
     * refetches, rewriting an enveloped entry.
     */
    public function testLegacyTimestamplessBlobIsUnlinkedAndRefetched(): void
    {
        $dir = $this->newScratchDir();
        try {
            $disk = new DiskCache($dir);
            $disk->put('trickplay:m1', (string) json_encode([
                'sprite_url' => 'https://evil.example/sp.jpg',
                'timeline_url' => '/tl.json',
            ]));

            $transport = (new FakeTransport())->json(200, ['sprite_url' => '/new.jpg', 'timeline_url' => '/new.json']);
            $cache = new TrickplayCache($this->api($transport), $disk);

            $tp = $this->await($cache->load('m1'));
            self::assertInstanceOf(Trickplay::class, $tp);
            self::assertSame('/new.jpg', $tp->spriteUrl, 'the legacy entry must not serve from disk');
            self::assertSame(1, $transport->requestCount(), 'the key-absent blob forces a refetch');

            $data = json_decode((string) $disk->get('trickplay:m1'), true);
            self::assertIsArray($data);
            self::assertSame($this->diskFormatVersion(), $data['tv'], 'the refetch rewrote an enveloped entry');
            self::assertIsInt($data['ts']);
            self::assertSame('/new.jpg', $data['sprite_url']);
        } finally {
            $this->rmTree($dir);
        }
    }

    /**
     * [S-playback-36]: DiskCache::put() throws RuntimeException on write
     * failure. Uncaught inside the fulfill handler that stranding settles
     * NOTHING — the caller would wait forever. The promise must still resolve.
     */
    public function testUnwritableDiskDirStillResolvesThePromise(): void
    {
        $blocker = (string) tempnam(sys_get_temp_dir(), 'phlix-trickplay-blocker');
        $dir = $blocker . '/trickplay';
        try {
            $transport = (new FakeTransport())->json(200, ['sprite_url' => '/sp.jpg', 'timeline_url' => '/tl.json']);
            $cache = new TrickplayCache($this->api($transport), new DiskCache($dir));

            $tp = $this->await($cache->load('m1'));
            self::assertInstanceOf(Trickplay::class, $tp, 'a disk write failure must not strand the deferred');
            self::assertSame('/sp.jpg', $tp->spriteUrl);

            $again = $this->await($cache->load('m1'));
            self::assertSame($tp, $again, 'the memory tier carries the load regardless of the disk tier');
            self::assertSame(1, $transport->requestCount());
        } finally {
            @unlink($blocker);
        }
    }

    /**
     * [S-playback-36]: the default forProduction dir derives from XDG config
     * custody (Config::dir().'/trickplay') and is created 0700 with entries
     * landing inside it.
     */
    public function testForProductionDefaultDirIsXdgConfigTrickplayWith0700(): void
    {
        $base = $this->newScratchDir() . '/xdg';
        $previous = getenv('XDG_CONFIG_HOME');
        // Force a permissive umask: the 0700 custody must come from the code,
        // never from the luck of a 0077 host default.
        $previousUmask = umask(0o022);
        putenv('XDG_CONFIG_HOME=' . $base);
        try {
            $transport = (new FakeTransport())->json(200, ['sprite_url' => '/sp.jpg', 'timeline_url' => '/tl.json']);
            $cache = TrickplayCache::forProduction($this->api($transport));
            self::assertInstanceOf(Trickplay::class, $this->await($cache->load('m1')));

            $dir = $base . '/phlix/trickplay';
            self::assertDirectoryIsWritable($dir);
            clearstatcache();
            self::assertSame(0o700, fileperms($dir) & 0o777, 'the trickplay dir is owner-only custody');
            $entries = glob($dir . '/*.cache');
            self::assertIsArray($entries);
            self::assertNotEmpty($entries, 'the fetch persisted a disk entry under the custody dir');
        } finally {
            umask($previousUmask);
            if ($previous === false) {
                putenv('XDG_CONFIG_HOME');
            } else {
                putenv('XDG_CONFIG_HOME=' . $previous);
            }
            $this->rmTree($base);
        }
    }

    /**
     * Read the eviction bound from the class under test rather than mirroring
     * a literal, so the pin survives a future capacity change.
     */
    private function memoryCapacity(): int
    {
        $capacity = (new \ReflectionClass(TrickplayCache::class))->getConstant('MEMORY_CAPACITY');
        self::assertIsInt($capacity, 'TrickplayCache::MEMORY_CAPACITY must be an int');

        return $capacity;
    }

    /** Read the disk layout version from the class under test (no mirrored literal). */
    private function diskFormatVersion(): int
    {
        $version = (new \ReflectionClass(TrickplayCache::class))->getConstant('DISK_FORMAT_VERSION');
        self::assertIsInt($version, 'TrickplayCache::DISK_FORMAT_VERSION must be an int');

        return $version;
    }

    /** Read the disk TTL from the class under test (no mirrored literal). */
    private function diskTtl(): int
    {
        $ttl = (new \ReflectionClass(TrickplayCache::class))->getConstant('DISK_TTL_SECONDS');
        self::assertIsInt($ttl, 'TrickplayCache::DISK_TTL_SECONDS must be an int');

        return $ttl;
    }

    private function api(FakeTransport $transport): ApiClient
    {
        $api = new ApiClient(self::BASE, $transport);
        $api->setToken(new TokenBundle('t', 'r'));

        return $api;
    }

    private function newScratchDir(): string
    {
        $dir = sys_get_temp_dir() . '/phlix-trickplay-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($dir, 0o700, true));

        return $dir;
    }

    private function rmTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($items as $item) {
            /** @var \SplFileInfo $item */
            if ($item->isDir()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }
        @rmdir($dir);
    }

    private function cache(FakeTransport $transport): TrickplayCache
    {
        $api = new ApiClient(self::BASE, $transport);
        $api->setToken(new TokenBundle('t', 'r'));

        return new TrickplayCache($api);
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
}
