<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Api\Dto;

use Phlix\Console\Api\Dto\Album;
use Phlix\Console\Api\Dto\AlbumPage;
use PHPUnit\Framework\TestCase;

final class AlbumPageTest extends TestCase
{
    public function testFromArrayMapsAllFields(): void
    {
        $page = AlbumPage::fromArray([
            'albums' => [
                ['name' => 'Abbey Road', 'artist' => 'The Beatles', 'year' => 1969],
                ['name' => 'Let It Be', 'artist' => 'The Beatles', 'year' => 1970],
            ],
            'total' => 12,
            'limit' => 2,
            'offset' => 4,
        ]);

        self::assertContainsOnlyInstancesOf(Album::class, $page->albums);
        self::assertCount(2, $page->albums);
        self::assertSame('Abbey Road', $page->albums[0]->name);
        self::assertSame(12, $page->total);
        self::assertSame(2, $page->limit);
        self::assertSame(4, $page->offset);
    }

    public function testMissingLimitAndTotalReadPageLength(): void
    {
        $page = AlbumPage::fromArray([
            'albums' => [
                ['name' => 'A'],
                ['name' => 'B'],
                ['name' => 'C'],
            ],
        ]);

        self::assertSame(3, $page->limit, 'missing server limit reads page-size [api-030]');
        self::assertSame(3, $page->total);
        self::assertSame(0, $page->offset);
    }

    public function testNonArrayAlbumRowsAreSkipped(): void
    {
        $page = AlbumPage::fromArray([
            'albums' => [
                ['name' => 'Keep'],
                'garbage',
                42,
                null,
                ['name' => 'Also Keep'],
            ],
            'total' => 10,
        ]);

        self::assertCount(2, $page->albums);
        self::assertSame('Keep', $page->albums[0]->name);
        self::assertSame('Also Keep', $page->albums[1]->name);
    }

    public function testEmptyPayloadReadsAllZero(): void
    {
        $page = AlbumPage::fromArray([]);

        self::assertSame([], $page->albums);
        self::assertSame(0, $page->limit);
        self::assertSame(0, $page->total);
        self::assertSame(0, $page->offset);
    }

    public function testNumericStringEnvelopeFields(): void
    {
        $page = AlbumPage::fromArray([
            'albums' => [['name' => 'A']],
            'total' => '57',
            'limit' => '20',
            'offset' => '40',
        ]);

        self::assertSame(57, $page->total);
        self::assertSame(20, $page->limit);
        self::assertSame(40, $page->offset);
    }

    public function testHasMoreUsesTheSharedPagingRule(): void
    {
        $page = AlbumPage::fromArray([
            'albums' => [['name' => 'A'], ['name' => 'B']],
            'total' => 5,
            'limit' => 2,
            'offset' => 2,
        ]);

        self::assertTrue($page->hasMore());

        $end = AlbumPage::fromArray([
            'albums' => [['name' => 'A'], ['name' => 'B']],
            'total' => 4,
            'limit' => 2,
            'offset' => 2,
        ]);

        self::assertFalse($end->hasMore());
    }
}
