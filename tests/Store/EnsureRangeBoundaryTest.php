<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Store;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\Dto\MediaItem;
use Phlix\Console\Api\MediaQuery;
use Phlix\Console\Api\Transport;
use Phlix\Console\Store\AudiobookRange;
use Phlix\Console\Store\AudiobooksStore;
use Phlix\Console\Store\ArtistAlbumsStore;
use Phlix\Console\Store\BooksStore;
use Phlix\Console\Store\MediaRange;
use Phlix\Console\Store\MediaStore;
use Phlix\Console\Store\MusicArtistsRange;
use Phlix\Console\Store\MusicArtistsStore;
use Phlix\Console\Store\MusicRange;
use Phlix\Console\Store\MusicStore;
use Phlix\Console\Store\PhotoRange;
use Phlix\Console\Store\PhotosStore;
use Phlix\Console\Tests\Api\FakeTransport;
use Phlix\Console\Tests\Support\DeferredTransport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use React\Promise\PromiseInterface;

/**
 * Shared boundary regression for the sparse absolute-index window fetchers
 * [S-api-07 / phlix-console-api-001].
 *
 * Every store's ensureRange() must cover the inclusive window [$start, $end]
 * with page requests. The old window calculation used $end - 1, so whenever
 * $end landed on the FIRST index of a page (end % limit === 0) the last
 * covering page was never requested and the item at $end was silently
 * missing from the resolved range. These cases drive every store through the
 * same boundary via an adapter closure, so the paging arithmetic stays pinned
 * across the whole family rather than only in MediaStoreTest.
 */
final class EnsureRangeBoundaryTest extends TestCase
{
    private const LIMIT = 10;

    /**
     * @return iterable<string, array{string}>
     */
    public static function storeProvider(): iterable
    {
        yield 'media' => ['media'];
        yield 'music' => ['music'];
        yield 'artistAlbums' => ['artistAlbums'];
        yield 'musicArtists' => ['musicArtists'];
        yield 'books' => ['books'];
        yield 'photos' => ['photos'];
        yield 'audiobooks' => ['audiobooks'];
    }

    /**
     * Window [limit-1, limit]: item `limit` is the first row of the NEXT page.
     * Both covering pages must be fetched and the boundary item returned.
     */
    #[DataProvider('storeProvider')]
    public function testBoundaryWindowFetchesItemOnPageStart(string $kind): void
    {
        $limit = self::LIMIT;
        $transport = (new FakeTransport())
            ->json(200, $this->pageEnvelope($kind, 0, $limit))
            ->json(200, $this->pageEnvelope($kind, $limit, $limit));
        $fetch = $this->fetcher($kind, $transport);

        $items = $this->await($fetch($limit - 1, $limit));

        self::assertSame(
            [$limit - 1, $limit],
            array_keys($items),
            "{$kind}: inclusive window [limit-1, limit] returns both items",
        );
        self::assertSame(
            (string) $limit,
            $items[$limit],
            "{$kind}: item on the next page's first index is fetched, not silently dropped",
        );
        self::assertSame(2, $transport->requestCount(), "{$kind}: both covering pages fetched");
        self::assertStringContainsString('offset=0', $transport->requestAt(0)['url'], $kind);
        self::assertStringContainsString("offset={$limit}", $transport->requestAt(1)['url'], $kind);
    }

    /**
     * A wider window whose end lands on a page start: [3, limit*2] spans pages
     * 0, 10 and 20; page 20 holds the boundary item.
     */
    #[DataProvider('storeProvider')]
    public function testWideWindowEndingOnPageStartFetchesEveryCoveringPage(string $kind): void
    {
        $limit = self::LIMIT;
        $end = $limit * 2;
        $transport = (new FakeTransport())
            ->json(200, $this->pageEnvelope($kind, 0, $limit))
            ->json(200, $this->pageEnvelope($kind, $limit, $limit))
            ->json(200, $this->pageEnvelope($kind, $end, $limit));
        $fetch = $this->fetcher($kind, $transport);

        $items = $this->await($fetch(3, $end));

        self::assertSame(range(3, $end), array_keys($items), "{$kind}: contiguous window incl. boundary item");
        self::assertSame((string) $end, $items[$end], "{$kind}: boundary item present");
        self::assertSame(3, $transport->requestCount(), "{$kind}: three covering pages fetched");
    }

    /**
     * Mirror leg: when $end is the LAST index of a page the window needs no
     * next page — the fix must not turn into an over-fetch.
     */
    #[DataProvider('storeProvider')]
    public function testWindowEndingOnPageLastIndexFetchesSinglePage(string $kind): void
    {
        $limit = self::LIMIT;
        $transport = (new FakeTransport())
            ->json(200, $this->pageEnvelope($kind, 0, $limit));
        $fetch = $this->fetcher($kind, $transport);

        $items = $this->await($fetch(0, $limit - 1));

        self::assertSame(range(0, $limit - 1), array_keys($items), $kind);
        self::assertSame(1, $transport->requestCount(), "{$kind}: no over-fetch past the page end");
        self::assertStringContainsString('offset=0', $transport->requestAt(0)['url'], $kind);
    }

    /**
     * Order-invariant pin [S-api-030 / console-api-034]: the merged window is
     * appended strictly ascending because RangeWindow::offsets() hands out
     * ascending offsets and all() keys its result by that INPUT order rather
     * than by settle order — so the ksort the stores used to run was a no-op.
     * This drives a three-page window with a transport whose pages settle in
     * REVERSE request order (the worst case for settle-order leakage) and
     * asserts the resolved map's keys are still ascending. If a future edit
     * ever made the merge arrival-order dependent, this pin goes red first.
     */
    #[DataProvider('storeProvider')]
    public function testReverseSettleOrderStillYieldsAnOrderedWindow(string $kind): void
    {
        $limit = self::LIMIT;
        $end = $limit * 2;
        $transport = new DeferredTransport();
        $fetch = $this->fetcher($kind, $transport);

        $promise = $fetch(3, $end);
        self::assertSame(3, $transport->requestCount(), "{$kind}: three covering pages requested");
        self::assertStringContainsString('offset=0', $transport->requests[0]['url'], $kind);
        self::assertStringContainsString("offset={$end}", $transport->requests[2]['url'], $kind);

        // Settle the LAST page first and the FIRST page last: the merge must
        // not depend on arrival order now that no re-sort follows it.
        $transport->respondJson(2, $this->pageEnvelope($kind, $end, $limit));
        $transport->respondJson(1, $this->pageEnvelope($kind, $limit, $limit));
        $transport->respondJson(0, $this->pageEnvelope($kind, 0, $limit));

        $items = $this->await($promise);

        self::assertSame(
            range(3, $end),
            array_keys($items),
            "{$kind}: reverse settle order still yields an ascending window",
        );
        self::assertSame((string) $end, $items[$end], "{$kind}: boundary item present");
    }

    /**
     * Build a page envelope for the store kind whose item identities equal
     * their ABSOLUTE index (as a string), so a range can be asserted
     * positionally.
     */
    private function pageEnvelope(string $kind, int $offset, int $count): array
    {
        $rows = [];
        for ($i = 0; $i < $count; $i++) {
            $abs = $offset + $i;
            $rows[] = match ($kind) {
                'media' => ['id' => (string) $abs, 'name' => "Item {$abs}", 'type' => 'movie'],
                'music', 'artistAlbums' => [
                    'name' => (string) $abs,
                    'artist' => 'The Beatles',
                    'year' => 1969,
                    'track_count' => 0,
                    'tracks' => [],
                ],
                'musicArtists' => ['name' => (string) $abs],
                'books' => [
                    'id' => (string) $abs,
                    'name' => "b{$abs}.epub",
                    'path' => "/x/b{$abs}.epub",
                    'metadata' => ['title' => "Book {$abs}"],
                ],
                'photos' => [
                    'id' => (string) $abs,
                    'date' => '2023-11-14',
                    'photo_count' => 0,
                    'cover_photo' => null,
                    'photos' => [],
                ],
                'audiobooks' => [
                    'id' => (string) $abs,
                    'title' => "Book {$abs}",
                    'metadata' => ['author' => 'A'],
                ],
                default => self::fail("unknown store kind {$kind}"),
            };
        }

        $key = match ($kind) {
            'media' => 'items',
            'music', 'artistAlbums', 'photos' => 'albums',
            'musicArtists' => 'artists',
            'books' => 'books',
            'audiobooks' => 'audiobooks',
            default => self::fail("unknown store kind {$kind}"),
        };

        return [$key => $rows, 'total' => 100, 'limit' => $count, 'offset' => $offset];
    }

    /**
     * Adapter: an invokable that runs the store's ensureRange for the given
     * inclusive window and resolves to a plain map of absolute index → the
     * item's identity string (its id or name, which the envelopes above set
     * equal to the absolute index).
     *
     * @return callable(int, int): PromiseInterface<array<int, string>>
     */
    private function fetcher(string $kind, Transport $transport): callable
    {
        $api = new ApiClient('https://srv', $transport);
        $clock = static fn (): float => 1000.0;
        $limit = self::LIMIT;

        return match ($kind) {
            'media' => (static function () use ($api, $clock, $limit): callable {
                $store = new MediaStore($api, 60.0, $clock);
                return static fn (int $start, int $end): PromiseInterface => $store
                    ->ensureRange(MediaQuery::forLibrary('lib', limit: $limit), $start, $end)
                    ->then(static fn (MediaRange $range): array => array_map(
                        static fn (MediaItem $item): string => $item->id,
                        $range->items,
                    ));
            })(),
            'music' => (static function () use ($api, $clock, $limit): callable {
                $store = new MusicStore($api, 60.0, $clock);
                return static fn (int $start, int $end): PromiseInterface => $store
                    ->ensureRange($start, $end, $limit)
                    ->then(static fn (MusicRange $range): array => array_map(
                        static fn ($album): string => $album->name,
                        $range->albums,
                    ));
            })(),
            'artistAlbums' => (static function () use ($api, $clock, $limit): callable {
                $store = new ArtistAlbumsStore($api, 'The Beatles', 60.0, $clock);
                return static fn (int $start, int $end): PromiseInterface => $store
                    ->ensureRange($start, $end, $limit)
                    ->then(static fn (MusicRange $range): array => array_map(
                        static fn ($album): string => $album->name,
                        $range->albums,
                    ));
            })(),
            'musicArtists' => (static function () use ($api, $clock, $limit): callable {
                $store = new MusicArtistsStore($api, 60.0, $clock);
                return static fn (int $start, int $end): PromiseInterface => $store
                    ->ensureRange($start, $end, $limit)
                    ->then(static fn (MusicArtistsRange $range): array => array_map(
                        static fn ($artist): string => $artist->name,
                        $range->artists,
                    ));
            })(),
            'books' => (static function () use ($api, $clock, $limit): callable {
                $store = new BooksStore($api, 60.0, $clock);
                return static fn (int $start, int $end): PromiseInterface => $store
                    ->ensureRange('lib-1', 100, $start, $end, $limit)
                    ->then(static fn (array $books): array => array_map(
                        static fn ($book): string => $book->id,
                        $books,
                    ));
            })(),
            'photos' => (static function () use ($api, $clock, $limit): callable {
                $store = new PhotosStore($api, 60.0, $clock);
                return static fn (int $start, int $end): PromiseInterface => $store
                    ->ensureRange('lib-1', $start, $end, $limit)
                    ->then(static fn (PhotoRange $range): array => array_map(
                        static fn ($album): string => $album->id,
                        $range->albums,
                    ));
            })(),
            'audiobooks' => (static function () use ($api, $clock, $limit): callable {
                $store = new AudiobooksStore($api, 60.0, $clock);
                return static fn (int $start, int $end): PromiseInterface => $store
                    ->ensureRange('lib-1', 100, $start, $end, $limit)
                    ->then(static fn (AudiobookRange $range): array => array_map(
                        static fn ($book): string => $book->id,
                        $range->audiobooks,
                    ));
            })(),
            default => self::fail("unknown store kind {$kind}"),
        };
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
