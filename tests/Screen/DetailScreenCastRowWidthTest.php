<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Screen;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\Dto\MediaItem;
use Phlix\Console\Media\PosterLoader;
use Phlix\Console\Msg\DetailLoadedMsg;
use Phlix\Console\Screen\Detail\DetailMetadata;
use Phlix\Console\Screen\DetailScreen;
use Phlix\Console\Store\FavoritesStore;
use Phlix\Console\Store\MediaStore;
use Phlix\Console\Tests\Api\FakeTransport;
use Phlix\Console\Ui\DisplayCells;
use Phlix\Console\Ui\Theme;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use SugarCraft\Image\Mosaic;

/**
 * [review console-screens-027 / S-screens-025] Cast-row composition budget.
 *
 * appendCastLines() used to cut the name+role run to $width - 3 while the
 * avatar chip it leads with is 2 + cells(initials) wide plus a joining space:
 * a 2-cell ASCII chip composed exactly width + 2 — two cells over the column,
 * and Layout pads to each column's max, so the whole row wrapped. A CJK chip
 * (花佐 scores 4) was over by four. The cure bills the chip's ACTUAL cells
 * (DisplayCells::string of the rendered avatar) and cuts the remainder with
 * the conservative scorer; initials() additionally clamps the chip contents
 * to INITIALS_MAX_CELLS so the box itself has a stated law.
 */
final class DetailScreenCastRowWidthTest extends TestCase
{
    /**
     * A loaded leaf screen at $cols with the given cast, mirroring the
     * MetaLineGlyphWidthTest construction idiom.
     *
     * @param list<array{name: string, role: ?string}> $cast
     */
    private function screenWithCast(int $cols, array $cast): DetailScreen
    {
        $api = new ApiClient('https://srv', new FakeTransport());
        $rows = [];
        foreach ($cast as $member) {
            $rows[] = ['name' => $member['name'], 'role' => $member['role'], 'profile_url' => null];
        }
        $item = MediaItem::fromArray([
            'id' => 'm1',
            'name' => 'Ghost in the Shell',
            'type' => 'movie',
            'year' => 1995,
            'cast' => $rows,
        ]);

        [$screen] = (new DetailScreen(
            'm1',
            'Ghost in the Shell',
            new MediaStore($api),
            new FavoritesStore($api),
            new PosterLoader(Mosaic::halfBlock()),
            $api->baseUrl(),
            cols: $cols,
            rows: 24,
        ))->update(new DetailLoadedMsg($item));

        return $screen;
    }

    /** @return list<string> */
    private function castLines(DetailScreen $screen, int $width): array
    {
        $item = $screen->item();
        self::assertNotNull($item, 'the screen is loaded');

        // [step S-screens-022] appendCastLines moved to the DetailMetadata
        // seam; the theme its avatar chips bill rides in as a parameter.
        return $screen->metadata()->appendCastLines([], $item, $width, $this->themeOf($screen));
    }

    private function themeOf(DetailScreen $screen): Theme
    {
        return (new ReflectionMethod($screen, 'theme'))->invoke($screen);
    }

    private function columnWidth(DetailScreen $screen): int
    {
        return (int) (new ReflectionMethod($screen, 'columnWidth'))->invoke($screen);
    }

    private static function initials(string $name): string
    {
        // [step S-screens-022] initials() is the metadata seam's public law
        // now — no reflection, and the seam is a plain leaf object.
        return (new DetailMetadata('m1'))->initials($name);
    }

    public static function provideWideInitialCast(): iterable
    {
        // CJK initials score 4 cells, so the chip is 6 wide: the old fixed
        // width-3 name budget put the row 4 cells over the column.
        yield 'cjk name and role' => [
            40,
            [
                ['name' => '佐藤 花子', 'role' => '主人公役を演じる非常に長い役割の名前です'],
                ['name' => '田中 一郎', 'role' => '声優'],
            ],
        ];
        // A ZWJ family emoji initial scores 2 cells (S + family = 3): the chip
        // is 5 wide and the emoji reservation must be billed by the cut too.
        yield 'zwj emoji initial' => [
            40,
            [["name" => "\u{1F468}\u{200D}\u{1F4BB} Silva", 'role' => 'a very long role name that must be cut short']],
        ];
        // Plain ASCII at a genuinely tight width: even a 2-cell chip must not
        // push the composed row past the column.
        yield 'ascii at tight width' => [
            30,
            [['name' => 'Christopher Walken', 'role' => 'the moderator with an impossibly long description']],
        ];
    }

    #[DataProvider('provideWideInitialCast')]
    public function testEveryComposedCastRowFitsTheColumn(int $cols, array $cast): void
    {
        $screen = $this->screenWithCast($cols, $cast);
        $width = $this->columnWidth($screen);

        foreach ($this->castLines($screen, $width) as $line) {
            self::assertLessThanOrEqual(
                $width,
                DisplayCells::string($line),
                "no cast row may wrap: [{$line}]",
            );
        }
    }

    public function testTheCjkChipIsWiderThanTheOldFixedBudgetAssumed(): void
    {
        // The probe half: 花佐 really scores 4 cells, so a budget that assumed
        // the ASCII chip's 2 would overrun — the fix must bill the chip, not
        // a constant.
        self::assertSame('花佐', self::initials('佐藤 花子'));
        self::assertSame(4, DisplayCells::string(self::initials('佐藤 花子')));

        $screen = $this->screenWithCast(40, [['name' => '佐藤 花子', 'role' => '主人公役を演じる非常に長い役割の名前です']]);
        $width = $this->columnWidth($screen);
        [$row] = array_slice($this->castLines($screen, $width), 2);

        // 6-cell chip + space + a name run cut to width-7: exactly the column,
        // where the old width-3 cut put 40 cells into a 36-cell column.
        self::assertSame($width, DisplayCells::string($row));
    }

    public static function provideChipNames(): iterable
    {
        yield 'cjk pair' => ['佐藤 花子'];
        yield 'two CJK words single name' => ['日本語'];
        yield 'zwj family pair' => ["\u{1F468}\u{200D}\u{1F4BB} \u{1F469}\u{200D}\u{1F4BB}"];
        yield 'flag pair' => ["\u{1F1E7}\u{1F1F7} \u{1F1EF}\u{1F1F5}"];
        yield 'ascii pair' => ['Luke Robinson'];
        yield 'thumb with skin tone' => ["\u{1F44D}\u{1F3FD} \u{1F44D}\u{1F3FD}"];
    }

    #[DataProvider('provideChipNames')]
    public function testInitialsNeverExceedTheChipCellCap(string $name): void
    {
        self::assertLessThanOrEqual(4, DisplayCells::string(self::initials($name)));
    }
}
