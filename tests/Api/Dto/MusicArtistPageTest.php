<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Api\Dto;

use Phlix\Console\Api\Dto\MusicArtist;
use Phlix\Console\Api\Dto\MusicArtistPage;
use PHPUnit\Framework\TestCase;

final class MusicArtistPageTest extends TestCase
{
    public function testFromArrayMapsAllFields(): void
    {
        $page = MusicArtistPage::fromArray([
            'artists' => [
                ['name' => 'Artist A', 'album_count' => 3],
                ['name' => 'Artist B', 'album_count' => 1],
            ],
            'total' => 9,
            'limit' => 2,
            'offset' => 4,
        ]);

        self::assertContainsOnlyInstancesOf(MusicArtist::class, $page->artists);
        self::assertCount(2, $page->artists);
        self::assertSame('Artist A', $page->artists[0]->name);
        self::assertSame(3, $page->artists[0]->albumCount);
        self::assertSame(9, $page->total);
        self::assertSame(2, $page->limit);
        self::assertSame(4, $page->offset);
    }

    public function testMissingLimitAndTotalReadPageLength(): void
    {
        $page = MusicArtistPage::fromArray([
            'artists' => [
                ['name' => 'Artist A'],
                ['name' => 'Artist B'],
                ['name' => 'Artist C'],
            ],
        ]);

        self::assertSame(3, $page->limit, 'missing server limit reads page-size [api-030]');
        self::assertSame(3, $page->total);
        self::assertSame(0, $page->offset);
    }

    public function testNonArrayArtistRowsAreSkipped(): void
    {
        $page = MusicArtistPage::fromArray([
            'artists' => [
                ['name' => 'Keep'],
                'garbage',
                42,
                null,
                ['name' => 'Also Keep'],
            ],
            'total' => 10,
        ]);

        self::assertCount(2, $page->artists);
        self::assertSame('Keep', $page->artists[0]->name);
        self::assertSame('Also Keep', $page->artists[1]->name);
    }

    public function testEmptyPayloadReadsAllZero(): void
    {
        $page = MusicArtistPage::fromArray([]);

        self::assertSame([], $page->artists);
        self::assertSame(0, $page->limit);
        self::assertSame(0, $page->total);
        self::assertSame(0, $page->offset);
    }

    public function testNumericStringEnvelopeFields(): void
    {
        $page = MusicArtistPage::fromArray([
            'artists' => [['name' => 'A']],
            'total' => '120',
            'limit' => '40',
            'offset' => '80',
        ]);

        self::assertSame(120, $page->total);
        self::assertSame(40, $page->limit);
        self::assertSame(80, $page->offset);
    }

    public function testHasMoreUsesTheSharedPagingRule(): void
    {
        $page = MusicArtistPage::fromArray([
            'artists' => [['name' => 'A'], ['name' => 'B']],
            'total' => 5,
            'limit' => 2,
            'offset' => 2,
        ]);

        self::assertTrue($page->hasMore());

        $end = MusicArtistPage::fromArray([
            'artists' => [['name' => 'A'], ['name' => 'B']],
            'total' => 4,
            'limit' => 2,
            'offset' => 2,
        ]);

        self::assertFalse($end->hasMore());
    }
}
