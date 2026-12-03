<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Api\Dto\Admin;

use Phlix\Console\Api\Dto\Admin\DuplicateItem;
use PHPUnit\Framework\TestCase;

final class DuplicateItemTest extends TestCase
{
    public function testMapsAFullDescriptor(): void
    {
        $item = DuplicateItem::fromArray(['id' => 'm-1', 'name' => 'Hellsing']);

        self::assertSame('m-1', $item->id);
        self::assertSame('Hellsing', $item->name);
    }

    public function testNameFallsBackToTheIdAtTheBoundary(): void
    {
        // The data rule the screen leans on: an item with any honest id never
        // asks its consumer to invent a label. Absent, empty, non-scalar and
        // pure-control-payload names all resolve to the sanitized id.
        self::assertSame('m-2', DuplicateItem::fromArray(['id' => 'm-2'])->name, 'absent name');
        self::assertSame('m-3', DuplicateItem::fromArray(['id' => 'm-3', 'name' => ''])->name, 'empty name');
        self::assertSame('m-4', DuplicateItem::fromArray(['id' => 'm-4', 'name' => ['nested']])->name, 'non-scalar name');
        self::assertSame('m-5', DuplicateItem::fromArray(['id' => 'm-5', 'name' => "\e[31m\x07"])->name, 'a pure control payload is absent text');
    }

    public function testSanitizesBothFields(): void
    {
        $item = DuplicateItem::fromArray(['id' => "m-\e[31m1", 'name' => "Hell\x07ing"]);

        self::assertSame('m-1', $item->id, 'terminal escapes are neutralized at parse');
        self::assertSame('Helling', $item->name, 'bell bytes are neutralized at parse');
    }

    public function testDefaultsEveryMissingKey(): void
    {
        $item = DuplicateItem::fromArray([]);

        self::assertSame('', $item->id);
        self::assertSame('', $item->name);
    }

    public function testListFromArraySkipsNonArrayRows(): void
    {
        $rows = DuplicateItem::listFromArray([
            ['id' => 'm-1'],
            'garbage',
            7,
            ['id' => 'm-2', 'name' => 'Second'],
        ]);

        self::assertCount(2, $rows);
        self::assertContainsOnlyInstancesOf(DuplicateItem::class, $rows);
        self::assertSame('m-1', $rows[0]->name, 'row one kept its id fallback');
        self::assertSame('Second', $rows[1]->name);
    }

    public function testListFromArrayAbsentesNonListPayload(): void
    {
        self::assertSame([], DuplicateItem::listFromArray(null));
        self::assertSame([], DuplicateItem::listFromArray('not-a-list'));
    }
}
