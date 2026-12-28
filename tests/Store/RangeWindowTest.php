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
use Phlix\Console\Store\RangeWindow;
use Phlix\Console\Tests\Api\FakeTransport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use React\Promise\PromiseInterface;
use Phlix\Console\Tests\Support\PromiseHarness;

/**
 * The shared page-window law [S-api-006]: every paged store routes its limit
 * through {@see RangeWindow::clampLimit()} — max(1, $limit) ahead of any
 * intdiv — and its covering-page fan-out through
 * {@see RangeWindow::offsets()}, which slices at
 * {@see RangeWindow::MAX_RANGE_PAGES}.
 *
 * Two findings, two shapes of evidence:
 *  - [phlix-console-api-024] four of the seven stores fed $limit straight
 *    into intdiv: a zero limit threw DivisionByZeroError inside the promise
 *    chain, a negative one walked the window backwards forever. The clamp
 *    legs below drive limit 0 and limit -5 through EVERY store: the call
 *    must resolve, not throw, and must fetch as if limit were 1.
 *  - [phlix-console-api-007] none of the seven capped the fan-out, so an
 *    inflated server total all()-promised every covering page at once. The
 *    total-inflation legs below hand every store a 100000-row window at
 *    limit 10 and assert the REQUEST COUNT — exactly
 *    MAX_RANGE_PAGES envelopes queued, exactly MAX_RANGE_PAGES requests
 *    made. FakeTransport fails loud on over-drain, so a 17th dial rejects
 *    the promise and reddens the leg rather than being silently served.
 */
final class RangeWindowTest extends TestCase
{
    use PromiseHarness;

    private const LIMIT = 10;

    /** A window so wide that the covering-page count dwarfs the cap. */
    private const HUGE_END = 100000;

    // ---------------------------------------------------------------- clamp

    #[DataProvider('limitCases')]
    public function testClampLimitNeverLetsWindowMathSeeZeroOrLess(int $in, int $out): void
    {
        self::assertSame($out, RangeWindow::clampLimit($in));
    }

    /**
     * @return iterable<string, array{int, int}>
     */
    public static function limitCases(): iterable
    {
        yield 'zero becomes one' => [0, 1];
        yield 'negative becomes one' => [-5, 1];
        yield 'one stays one' => [1, 1];
        yield 'positive passes through' => [100, 100];
    }

    // ------------------------------------------------------------- offsets

    public function testOffsetsCoverAnInclusiveWindowPageAligned(): void
    {
        // [9, 10] at limit 10 spans pages 0 and 10 — the inclusive-$end law
        // [S-api-07] stays visible through the helper.
        self::assertSame([0, 10], RangeWindow::offsets(9, 10, 10));
        // Ending on a page's LAST index needs no next page.
        self::assertSame([0], RangeWindow::offsets(0, 9, 10));
    }

    public function testOffsetsEmptyWindowIsEmpty(): void
    {
        self::assertSame([], RangeWindow::offsets(5, 2, 10));
    }

    public function testOffsetsClampsTheLimitInternally(): void
    {
        // A zero limit cannot reach the arithmetic even if a caller forgets
        // clampLimit(): offsets() clamps first, so no throw and no spin.
        self::assertSame([0, 1, 2], RangeWindow::offsets(0, 2, 0));
        self::assertSame([0, 1, 2], RangeWindow::offsets(-5, 2, -3));
    }

    // ------------------------------------------------- known-total clamp

    /**
     * The clamp law [S-api-042 / phlix-console-api-018]: a KNOWN total pulls
     * the window end back to the last index that can exist; an unknown one
     * (total 0 or less — the envelope-carried totals the other stores read
     * only after the dial) passes through untouched.
     */
    #[DataProvider('clampEndCases')]
    public function testClampEndPullsTheWindowToTheKnownTotal(int $end, int $total, int $out): void
    {
        self::assertSame($out, RangeWindow::clampEnd($end, $total));
    }

    /**
     * @return iterable<string, array{int, int, int}>
     */
    public static function clampEndCases(): iterable
    {
        yield 'overscan past a known total' => [100, 25, 24];
        yield 'window already inside' => [10, 25, 10];
        yield 'end lands on the last index' => [24, 25, 24];
        yield 'unknown total passes through' => [100, 0, 100];
        yield 'negative total is unknown' => [100, -1, 100];
    }

    /**
     * The drift the finding measured: BooksStore clamped the window end to
     * total-1 while PhotosStore did not — one store inlining a law another
     * omitted. Post-adoption the law is a single pinned helper and every
     * store that knows its total rides it, so the two total-carrying stores
     * agree on identical inputs: the same clamped indices, the same bounded
     * request count. PhotosStore is NOT a drift to delete — its total is
     * envelope-carried (unknown until the dial lands), which is exactly the
     * `total <= 0` arm above; the fan-out cap bounds it instead.
     */
    #[DataProvider('knownTotalStoreProvider')]
    public function testStoresThatKnowTheirTotalShareOneClampLaw(string $kind): void
    {
        $total = 25;
        $transport = new FakeTransport();
        for ($i = 0; $i < 3; $i++) {
            $transport->json(200, $this->pageEnvelope($kind, $i * self::LIMIT, self::LIMIT));
        }
        $fetch = $this->fetcher($kind, $transport, self::LIMIT, $total);

        $items = $this->hResolve($fetch(0, self::HUGE_END));

        self::assertSame(
            range(0, $total - 1),
            array_keys($items),
            "{$kind}: the overscan is clamped to the known total, index for index",
        );
        self::assertSame(
            3,
            $transport->requestCount(),
            "{$kind}: the clamped end bounds the fan-out — pages past the last row are never dialed",
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function knownTotalStoreProvider(): iterable
    {
        yield 'books' => ['books'];
        yield 'audiobooks' => ['audiobooks'];
    }

    public function testOffsetsSlicesAtMaxRangePages(): void
    {
        $offsets = RangeWindow::offsets(0, self::HUGE_END, self::LIMIT);

        self::assertCount(
            RangeWindow::MAX_RANGE_PAGES,
            $offsets,
            'a 10000-page window is sliced to the cap, not refused and not fanned out',
        );
        self::assertSame(range(0, (RangeWindow::MAX_RANGE_PAGES - 1) * self::LIMIT, self::LIMIT), $offsets);
    }

    // ------------------------------------------------- stores: total-inflation

    /**
     * The acceptance leg [phlix-console-api-007]: an inflated total drives
     * every store's ensureRange() and the request count is ASSERTED, not
     * observed — exactly MAX_RANGE_PAGES envelopes are queued, and the
     * FakeTransport rejects any further dial loudly.
     */
    #[DataProvider('storeProvider')]
    public function testInflatedWindowRequestsAtMostMaxRangePages(string $kind): void
    {
        $transport = new FakeTransport();
        for ($i = 0; $i < RangeWindow::MAX_RANGE_PAGES; $i++) {
            $transport->json(200, $this->pageEnvelope($kind, $i * self::LIMIT, self::LIMIT));
        }
        $fetch = $this->fetcher($kind, $transport);

        $items = $this->hResolve($fetch(0, self::HUGE_END));

        self::assertSame(
            RangeWindow::MAX_RANGE_PAGES,
            $transport->requestCount(),
            "{$kind}: fan-out is capped at MAX_RANGE_PAGES requests, whatever the window claims",
        );
        // The head of the window is served: the first cap*limit rows, keyed
        // by absolute index — a truncated range, not an error.
        self::assertSame(
            range(0, RangeWindow::MAX_RANGE_PAGES * self::LIMIT - 1),
            array_keys($items),
            "{$kind}: the capped window still covers the head contiguously",
        );
    }

    // ------------------------------------------------------ stores: clamp

    /**
     * [phlix-console-api-024]: a zero limit used to throw
     * DivisionByZeroError from inside the promise chain and a negative one
     * spun the window forever. Every store must now resolve, fetching as if
     * the page size were 1.
     */
    #[DataProvider('storeBadLimitCases')]
    public function testEveryStoreSurvivesAnUnclampedLimit(string $kind, int $limit): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->pageEnvelope($kind, 0, 1));
        $fetch = $this->fetcher($kind, $transport, $limit);

        $items = $this->hResolve($fetch(0, 0));

        self::assertSame([0], array_keys($items), "{$kind}: limit {$limit} clamps to 1 and resolves");
        self::assertSame(1, $transport->requestCount(), "{$kind}: the clamped window fetches exactly one page");
    }

    /**
     * Every store × every limit the old inline code could not survive.
     *
     * @return iterable<string, array{string, int}>
     */
    public static function storeBadLimitCases(): iterable
    {
        foreach (['zero' => 0, 'negative' => -5] as $label => $limit) {
            foreach (self::storeKinds() as $kind) {
                yield "{$kind}/{$label} limit" => [$kind, $limit];
            }
        }
    }

    /**
     * @return list<string>
     */
    private static function storeKinds(): array
    {
        return ['media', 'music', 'artistAlbums', 'musicArtists', 'books', 'photos', 'audiobooks'];
    }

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
     * Page envelope whose item identities equal their ABSOLUTE index (as a
     * string) — same shape as EnsureRangeBoundaryTest so both suites read
     * alike.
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

        return [$key => $rows, 'total' => self::HUGE_END, 'limit' => $count, 'offset' => $offset];
    }

    /**
     * Adapter: runs the store's ensureRange for the inclusive window with the
     * test page size and resolves to a plain map of absolute index → the
     * item's identity string. $total is the caller-known total the two
     * no-total endpoints take as an argument [S-api-042]; the envelope-based
     * stores ignore it (their total arrives with the pages).
     *
     * @return callable(int, int): PromiseInterface<array<int, string>>
     */
    private function fetcher(string $kind, FakeTransport $transport, int $limit = self::LIMIT, int $total = self::HUGE_END): callable
    {
        $api = new ApiClient('https://srv', $transport);
        $clock = static fn (): float => 1000.0;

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
            'books' => (static function () use ($api, $clock, $limit, $total): callable {
                $store = new BooksStore($api, 60.0, $clock);
                return static fn (int $start, int $end): PromiseInterface => $store
                    ->ensureRange('lib-1', $total, $start, $end, $limit)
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
            'audiobooks' => (static function () use ($api, $clock, $limit, $total): callable {
                $store = new AudiobooksStore($api, 60.0, $clock);
                return static fn (int $start, int $end): PromiseInterface => $store
                    ->ensureRange('lib-1', $total, $start, $end, $limit)
                    ->then(static fn (AudiobookRange $range): array => array_map(
                        static fn ($book): string => $book->id,
                        $range->audiobooks,
                    ));
            })(),
            default => self::fail("unknown store kind {$kind}"),
        };
    }
}
