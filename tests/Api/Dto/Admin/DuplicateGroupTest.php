<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Api\Dto\Admin;

use Phlix\Console\Api\Dto\Admin\DuplicateGroup;
use Phlix\Console\Api\Dto\Admin\DuplicateItem;
use PHPUnit\Framework\TestCase;

final class DuplicateGroupTest extends TestCase
{
    public function testMapsAFullGroup(): void
    {
        $group = DuplicateGroup::fromArray([
            'canonical_key' => 'imdb:tt0000001',
            'type' => 'movie',
            'library_id' => 'lib-1',
            'primary' => ['id' => 'm-1', 'name' => 'Hellsing'],
            'duplicates' => [
                ['id' => 'm-2', 'name' => 'Hellsing OVA'],
                ['id' => 'm-3'],
            ],
        ]);

        self::assertSame('imdb:tt0000001', $group->canonicalKey);
        self::assertSame('movie', $group->type);
        self::assertSame('lib-1', $group->libraryId);
        self::assertSame('m-1', $group->primary->id);
        self::assertCount(2, $group->duplicates);
        self::assertContainsOnlyInstancesOf(DuplicateItem::class, $group->duplicates);
        self::assertSame('Hellsing OVA', $group->duplicates[0]->name);
        self::assertSame('m-3', $group->duplicates[1]->name, 'the id fallback runs per item');
    }

    public function testControlBytesNeverSurviveAnyField(): void
    {
        $group = DuplicateGroup::fromArray([
            'canonical_key' => "imdb:\e[31mtt0000002",
            'type' => "mov\x07ie",
            'library_id' => "lib]8;;evil\e[0m-2",
            'primary' => ['id' => "m-\e]0;title\a4", 'name' => "\e[31mHellsing"],
            'duplicates' => [['id' => 'm-5', 'name' => "Hell\x07[\e[0mescaping"]],
        ]);

        foreach ([$group->canonicalKey, $group->type, $group->libraryId, $group->primary->id, $group->primary->name, $group->duplicates[0]->id, $group->duplicates[0]->name] as $field) {
            self::assertStringNotContainsString("\e", $field, 'no escape byte reaches a typed field');
        }

        self::assertSame('imdb:tt0000002', $group->canonicalKey);
        self::assertSame('movie', $group->type);
        self::assertSame('Hellsing', $group->primary->name);
    }

    public function testHostileShapesDegradeTypedNotFatal(): void
    {
        // Pre-DTO the screen paid for this with per-key archaeology; now the
        // boundary absorbs it: a non-array primary is the empty item, a
        // non-array duplicates value is the empty list, scalars in place of
        // the whole group never reach listFromArray at all.
        $group = DuplicateGroup::fromArray([
            'canonical_key' => 'k',
            'type' => ['nested-array'],
            'library_id' => null,
            'primary' => 'not-a-row',
            'duplicates' => 'not-a-list',
        ]);

        self::assertSame('', $group->type, 'a non-scalar collapses to the empty default');
        self::assertSame('', $group->libraryId);
        self::assertSame('', $group->primary->id);
        self::assertSame('', $group->primary->name);
        self::assertSame([], $group->duplicates);
        self::assertSame([], $group->duplicateIds());
    }

    public function testEmptyGroupFromEmptyArray(): void
    {
        $group = DuplicateGroup::fromArray([]);

        self::assertSame('', $group->canonicalKey);
        self::assertSame([], $group->duplicates);
    }

    public function testListFromArrayDropsNonArrayRows(): void
    {
        $groups = DuplicateGroup::listFromArray([
            ['canonical_key' => 'k1', 'primary' => ['id' => 'p1'], 'duplicates' => [['id' => 'd1']]],
            'garbage',
            42,
            ['canonical_key' => 'k2'],
        ]);

        self::assertCount(2, $groups);
        self::assertContainsOnlyInstancesOf(DuplicateGroup::class, $groups);
        self::assertSame('k1', $groups[0]->canonicalKey);
        self::assertSame('p1', $groups[0]->primary->name, 'the id fallback rides into the typed name');
        self::assertSame('k2', $groups[1]->canonicalKey);
    }

    public function testListFromArrayAbsentesNonListPayload(): void
    {
        self::assertSame([], DuplicateGroup::listFromArray(null));
        self::assertSame([], DuplicateGroup::listFromArray('not-a-list'));
    }

    public function testDuplicateIdsKeepsWireOrderAndDropsAbsentIds(): void
    {
        $group = DuplicateGroup::fromArray([
            'canonical_key' => 'k',
            'primary' => ['id' => 'p'],
            'duplicates' => [
                ['id' => 'd-2', 'name' => 'Two'],
                ['name' => 'no id at all'],
                ['id' => "d-\e[31m1", 'name' => 'One'],
            ],
        ]);

        self::assertSame(['d-2', 'd-1'], $group->duplicateIds(), 'order is wire order; a row with no honest id cannot be merged');
    }
}
