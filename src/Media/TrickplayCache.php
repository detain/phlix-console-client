<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Media;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\Dto\Trickplay;
use Phlix\Console\Config\Config;
use React\Promise\Deferred;
use React\Promise\PromiseInterface;
use SugarCraft\Core\Util\LruMap;
use SugarCraft\Core\Util\Semaphore;
use SugarCraft\Image\DiskCache;

use function React\Promise\resolve;

/**
 * Caches trickplay sprite-preview data and limits concurrent fetches via a
 * semaphore, so simultaneous player opens don't hammer the server.
 *
 * The cache key is derived from the media ID only; trickplay is regenerated
 * when the media item changes, not when the sprite URL changes.
 *
 * Disk tier [S-playback-36]: {@see self::forProduction()} wires the real
 * {@see DiskCache} (TTL + format version carried IN the blob — DiskCache
 * touches mtime on every read, so mtime cannot age an entry). Both the memory
 * and disk hit paths resolve OUTSIDE the semaphore: a warm read never queues
 * behind in-flight fetches for other media.
 *
 * Repo-local primitives [S-playback-040, console-playback-048]: three pieces
 * here mirror upstream machinery — the $inFlight coalescing (sugar-async
 * AsyncCache's loader dedupe), the tv/ts envelope (versioned-disk TTL) and
 * the 0700 dir-mode heal in {@see self::prepareDiskCacheDir()} (the estate
 * cache-dir idiom). This is recorded as a DELIBERATE no-dep decision, not an
 * oversight: AsyncCache models one live in-memory store aged by a running
 * clock, while this cache ages a DISK tier whose mtime is unusable (the
 * envelope above), must resolve warm reads outside the fetch semaphore, and
 * must fold persisted blobs through the R-CONSOLE-09 host clamp on the way
 * back up — none of which the upstream shape carries. The shared-TTL-helper
 * dedupe landed as {@see \Phlix\Console\Store\ExpiringKeySet} (S-playback-061
 * extracts the sibling helper) and this site deliberately does NOT adopt it:
 * the $inFlight ledger here is settle-keyed, not window-aged — an entry
 * lives exactly as long as its fetch is in flight and is dropped on settle
 * in every arm (success, rejection, synchronous throw), so it carries no
 * horizon to hand the helper and its eviction is event-driven, never a
 * sweep. {@see \Phlix\Console\Download\DownloadService::$inFlight} is the
 * same shape for the same reason. The posture itself is settled here.
 */
final class TrickplayCache
{
    /** Entries the in-memory tier holds before the LRU victim is dropped. */
    private const MEMORY_CAPACITY = 512;

    /** Blob layout version written to disk; a higher version is never read. */
    private const DISK_FORMAT_VERSION = 1;

    /**
     * Maximum age of a disk entry. Trickplay is regenerable on demand, so an
     * expired hit is worse than a refetch: stale timelines outliving a server
     * re-encode would point at rewritten sprite files.
     */
    private const DISK_TTL_SECONDS = 86400;

    /** Soft cap on stored disk entries (LRU by the vendored DiskCache). */
    private const DISK_MAX_ENTRIES = 2048;

    /** In-memory cache of already-resolved trickplay data, keyed by media ID. */
    /** @var LruMap<mixed> — Trickplay values (phpstan cannot bind V on a static new()). */
    private LruMap $memory;

    /** @var array<string, PromiseInterface<Trickplay>>  media id → in-flight fetch */
    private array $inFlight = [];

    public function __construct(
        private readonly ApiClient $api,
        private readonly ?DiskCache $cache = null,
        private readonly ?Semaphore $semaphore = null,
    ) {
        $this->memory = LruMap::new(self::MEMORY_CAPACITY);
    }

    /**
     * Production shape: the constructor default (no disk tier) was the bug
     * [S-playback-36] — the docblock promised a disk cache no build site ever
     * passed. This wires one under the app's own config directory.
     *
     * @param string|null       $dir       override for tests; defaults to Config::dir().'/trickplay'
     * @param Semaphore|null    $semaphore optional concurrency cap on fetches
     */
    public static function forProduction(ApiClient $api, ?string $dir = null, ?Semaphore $semaphore = null): self
    {
        return new self($api, new DiskCache($dir ?? self::prepareDiskCacheDir(), self::DISK_MAX_ENTRIES), $semaphore);
    }

    /**
     * Ensure the trickplay disk-cache directory exists under the app's own
     * custody mode (0700) BEFORE the vendored sugar-image DiskCache sees it:
     * its ensureDir creates with 0775 and early-returns on an existing
     * directory (Config::preparePosterCacheDir idiom, mirrored here because
     * Config.php is outside this fix's scope).
     *
     * @return string the cache directory path (not created-verified: DiskCache
     *                 still owns the failure path and reports mkdir errors)
     */
    private static function prepareDiskCacheDir(): string
    {
        $dir = Config::dir() . '/trickplay';
        if (!is_dir($dir)) {
            // 0700 survives any umask (umask can only strip bits 0700 lacks).
            @mkdir($dir, 0o700, true);
        }
        if (is_dir($dir)) {
            // Heal pre-existing 0775-era caches; a foreign-owned dir simply
            // keeps its mode — DiskCache surfaces a genuine failure later.
            @chmod($dir, 0o700);
        }

        return $dir;
    }

    /**
     * Load trickplay data for $mediaId, using memory/disk cache when available
     * and fetching through the semaphore on cache miss.
     *
     * @return PromiseInterface<Trickplay>
     */
    public function load(string $mediaId): PromiseInterface
    {
        // Memory cache hit — instant resolve without I/O.
        $cached = $this->memory->get($mediaId);
        if ($cached instanceof Trickplay) {
            return resolve($cached);
        }

        $key = 'trickplay:' . $mediaId;

        // Disk cache hit — read outside the semaphore: a warm entry must never
        // queue behind fetches for other media [S-playback-36].
        if ($this->cache !== null) {
            $blob = $this->cache->get($key);
            if ($blob !== null) {
                try {
                    $data = json_decode($blob, true, 8, JSON_THROW_ON_ERROR);
                } catch (\JsonException) {
                    $data = null;
                }
                if (
                    is_array($data)
                    && array_key_exists('sprite_url', $data)
                    && array_key_exists('timeline_url', $data)
                    && $this->diskEntryFresh($data, $key)
                ) {
                    /** @var array{sprite_url: ?string, timeline_url: ?string} $data */
                    // R-CONSOLE-09: persisted blobs re-enter through the SAME
                    // clamp as the wire — a cache file written before the cure
                    // (or tampered on disk) cannot smuggle foreign hosts back
                    // into the DTO or the memory tier.
                    $tp = Trickplay::fromArray($data, $this->api->baseUrl());
                    $this->memory->put($mediaId, $tp);

                    return resolve($tp);
                }
            }
        }

        // Coalesce concurrent misses for the same media ID (MediaStore idiom).
        if (isset($this->inFlight[$mediaId])) {
            return $this->inFlight[$mediaId];
        }

        /** @var Deferred<Trickplay> $deferred */
        $deferred = new Deferred();
        $this->inFlight[$mediaId] = $deferred->promise();

        // Cache miss — fetch via API (optionally through semaphore for concurrency control).
        $api = $this->api;
        $task = static fn (): PromiseInterface => $api->trickplay($mediaId);

        try {
            $promise = $this->semaphore !== null
                ? $this->semaphore->run($task)
                : $task();
        } catch (\Throwable $e) {
            // A synchronous throw must not leave a stuck inFlight entry and an
            // unsettled deferred behind [CON-S38]: settle the coalesced promise
            // as rejected (callers already handle rejection) and drop the entry.
            unset($this->inFlight[$mediaId]);
            $deferred->reject($e);

            return $deferred->promise();
        }

        $promise->then(
            function (Trickplay $tp) use ($mediaId, $key, $deferred): void {
                $this->memory->put($mediaId, $tp);

                if ($this->cache !== null) {
                    try {
                        // tv/ts travel IN the blob: DiskCache::get() touches
                        // mtime on every read, so file age cannot be trusted
                        // for TTL [S-playback-36].
                        $this->cache->put($key, json_encode([
                            'tv' => self::DISK_FORMAT_VERSION,
                            'ts' => time(),
                            'sprite_url' => $tp->spriteUrl,
                            'timeline_url' => $tp->timelineUrl,
                        ], JSON_THROW_ON_ERROR));
                    } catch (\JsonException) {
                        // Unencodable value: skip the disk tier.
                    } catch (\RuntimeException) {
                        // DiskCache write failure (unwritable dir, failed
                        // rename): the memory tier already holds the DTO, and
                        // the deferred MUST still settle — an uncaught throw
                        // here would strand the caller in a permanent wait.
                    }
                }

                unset($this->inFlight[$mediaId]);
                $deferred->resolve($tp);
            },
            function (\Throwable $error) use ($mediaId, $deferred): void {
                unset($this->inFlight[$mediaId]);
                $deferred->reject($error);
            },
        );

        return $deferred->promise();
    }

    /**
     * Freshness gate for a candidate disk blob [S-playback-36, S-playback-040].
     *
     * Blobs this class writes carry tv (layout version) and ts (write clock),
     * and BOTH are required: a blob WITHOUT them predates the envelope (or
     * came from a foreign writer), has no age to judge, and would otherwise
     * serve forever outside the TTL [console-playback-060]. Key-absent is
     * therefore stale — unlinked here and refetched below, the same rolling
     * sweep an expired entry gets.
     *
     * On rejection the entry is deleted so the refetch rewrites a fresh one
     * (self-heal: expired/stale/legacy rows never linger forever). The
     * R-CONSOLE-09 host clamp still guards every blob that PASSES this gate.
     *
     * @param array<array-key, mixed> $data decoded blob
     */
    private function diskEntryFresh(array $data, string $key): bool
    {
        $stale = function () use ($key): false {
            if ($this->cache !== null) {
                $this->cache->delete($key);
            }

            return false;
        };

        if (!array_key_exists('tv', $data) || !array_key_exists('ts', $data)) {
            // Pre-envelope legacy (or foreign-writer) blob: un-TTL-governed,
            // so treat absent as stale rather than trusting it forever.
            return $stale();
        }

        $version = $data['tv'];
        if (!is_int($version) || $version > self::DISK_FORMAT_VERSION) {
            // A newer-layout blob (or garbage in the version slot) is
            // beyond this reader's schema — never interpret it.
            return $stale();
        }

        $writtenAt = $data['ts'];
        if (!is_int($writtenAt) || time() - $writtenAt > self::DISK_TTL_SECONDS) {
            return $stale();
        }

        return true;
    }
}
