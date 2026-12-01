<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Api\Dto;

use Phlix\Console\Api\Dto\PhotoAlbum;
use Phlix\Console\Api\Dto\PhotoAlbumPage;
use PHPUnit\Framework\TestCase;

final class PhotoAlbumPageTest extends TestCase
{
    public function testFromArrayMapsAllFields(): void
    {
        $page = PhotoAlbumPage::fromArray([
            'albums' => [
                ['id' => 'd1', 'date' => '2024-05-01', 'photos' => []],
                ['id' => 'd2', 'date' => '2024-05-02', 'photos' => []],
            ],
            'total' => 30,
            'limit' => 2,
            'offset' => 6,
        ]);

        self::assertContainsOnlyInstancesOf(PhotoAlbum::class, $page->albums);
        self::assertCount(2, $page->albums);
        self::assertSame('d1', $page->albums[0]->id);
        self::assertSame(30, $page->total);
        self::assertSame(2, $page->limit);
        self::assertSame(6, $page->offset);
    }

    public function testMissingLimitAndTotalReadPageLength(): void
    {
        $page = PhotoAlbumPage::fromArray([
            'albums' => [
                ['id' => 'd1', 'date' => '2024-05-01'],
                ['id' => 'd2', 'date' => '2024-05-02'],
            ],
        ]);

        self::assertSame(2, $page->limit, 'missing server limit reads page-size [api-030]');
        self::assertSame(2, $page->total);
        self::assertSame(0, $page->offset);
    }

    public function testNonArrayAlbumRowsAreSkipped(): void
    {
        $page = PhotoAlbumPage::fromArray([
            'albums' => [
                ['id' => 'd1', 'date' => '2024-05-01'],
                'garbage',
                42,
                null,
                ['id' => 'd2', 'date' => '2024-05-02'],
            ],
            'total' => 10,
        ]);

        self::assertCount(2, $page->albums);
        self::assertSame('d1', $page->albums[0]->id);
        self::assertSame('d2', $page->albums[1]->id);
    }

    public function testEmptyPayloadReadsAllZero(): void
    {
        $page = PhotoAlbumPage::fromArray([]);

        self::assertSame([], $page->albums);
        self::assertSame(0, $page->limit);
        self::assertSame(0, $page->total);
        self::assertSame(0, $page->offset);
    }

    public function testNumericStringEnvelopeFields(): void
    {
        $page = PhotoAlbumPage::fromArray([
            'albums' => [['id' => 'd1', 'date' => '2024-05-01']],
            'total' => '250',
            'limit' => '50',
            'offset' => '100',
        ]);

        self::assertSame(250, $page->total);
        self::assertSame(50, $page->limit);
        self::assertSame(100, $page->offset);
    }

    public function testHasMoreUsesTheSharedPagingRule(): void
    {
        $page = PhotoAlbumPage::fromArray([
            'albums' => [['id' => 'd1'], ['id' => 'd2']],
            'total' => 5,
            'limit' => 2,
            'offset' => 0,
        ]);

        self::assertTrue($page->hasMore());

        $end = PhotoAlbumPage::fromArray([
            'albums' => [['id' => 'd1'], ['id' => 'd2']],
            'total' => 2,
            'limit' => 2,
            'offset' => 0,
        ]);

        self::assertFalse($end->hasMore());
    }
}
