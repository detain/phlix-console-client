<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Ui;

use Phlix\Console\Api\Dto\LetterIndex;
use Phlix\Console\Ui\DisplayCells;
use Phlix\Console\Ui\LetterRail;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionParameter;
use SugarCraft\Core\Util\Width;
use SugarCraft\Gallery\Rail as GalleryRail;

/**
 * Width/rail divergence consolidation [review console__shell-026 / shell-055].
 *
 * shell-026 verdict: DisplayCells' private combining/wide tables are gone —
 * every measurement runs through the vendor oracle {@see Width}, and the only
 * fork delta left is the +1-cell emoji reservation for U+23F8/U+25B6. The
 * codepoint sweep below pins that delta to EXACTLY those two glyphs across the
 * shared ranges, so a re-introduced private table reddens the suite instead of
 * drifting silently (estate width-drift law); the upstream ask is recorded in
 * docs/vendor-patches.md (item 3).
 *
 * shell-055 verdict: vendor offers no letter rail to delegate to — the probe
 * is pinned here (the sugar-listtable package must stay absent, and the one
 * vendor Rail class must stay the poster carousel with its exact signature),
 * and the console adapter's rendered bytes are pinned verbatim. If upstream
 * ever ships a real A–Z rail these pins redden and the delegation decision
 * happens on purpose. Docs record: docs/vendor-patches.md (item 4).
 */
final class DisplayCellsParityTest extends TestCase
{
    /**
     * Text drawn from every range the vendor scorer covers: ASCII, combining
     * bands, variation selectors, ZWJ sequences, skin tones, regional
     * indicators, EAW-wide scripts, tabs, and SGR-wrapped runs. None of these
     * may diverge from the vendor by even one cell.
     *
     * @return \Generator<string, array{string}>
     */
    public static function sharedRangeProvider(): \Generator
    {
        yield 'ascii' => ['Now Playing 4/12'];
        yield 'combining-grave' => ["e\u{0300}clair"];
        yield 'combining-marks-bands' => ["a\u{0301}\u{0302}\u{1AB0}\u{1DC0}b"];
        yield 'variation-selector' => ["\u{2764}\u{FE0F}"];
        yield 'keycap' => ["1\u{20E3}"];
        yield 'zwj-family' => ["\u{1F468}\u{200D}\u{1F469}\u{200D}\u{1F467}"];
        yield 'skin-tone' => ["\u{1F44D}\u{1F3FD}"];
        yield 'regional-indicators' => ["\u{1F1FA}\u{1F1F8}"];
        yield 'cjk' => ['你好世界'];
        yield 'hangul' => ['안녕하세요'];
        yield 'fullwidth-forms' => ['！？：；（）'];
        yield 'tab' => ["left\tright"];
        yield 'ansi-truecolor' => ["\e[38;2;255;120;0mTitle\e[0m"];
        yield 'mixed-sentence' => ['El niño dijo 你好 👍 ok'];
        yield 'zero-width-joiner-only' => ["a\u{200D}b"];
    }

    /** @return \Generator<string, array{string}> */
    public static function reservedTextProvider(): \Generator
    {
        yield 'pause' => ['⏸'];
        yield 'play' => ['▶'];
        yield 'mixed-media-line' => ['⏸ Now Playing ▶'];
        yield 'ansi-wrapped-glyph' => ["\e[1m⏸ title\e[0m"];
    }

    #[DataProvider('sharedRangeProvider')]
    public function testTheForkAgreesWithTheVendorByteForByteOutsideTheReservation(string $text): void
    {
        self::assertSame(0, DisplayCells::extra($text), 'only WIDE_GLYPHS may reserve');
        self::assertSame(Width::string($text), DisplayCells::string($text));
    }

    #[DataProvider('sharedRangeProvider')]
    public function testTruncationIsTheVendorOutsideTheReservation(string $text): void
    {
        $limit = Width::string($text) + 2;
        for ($cells = 0; $cells <= $limit; $cells++) {
            self::assertSame(
                Width::truncate($text, $cells),
                DisplayCells::truncate($text, $cells),
                "cut at {$cells} cells of <{$text}>",
            );
        }
    }

    /**
     * The load-bearing pin: across every assigned codepoint of the BMP and
     * the emoji plane, the fork's count minus the vendor's count is 1 for
     * exactly U+23F8 and U+25B6 and 0 everywhere else. No hidden table can
     * survive this sweep unnoticed.
     */
    public function testTheOnlyDeltaIsTheTwoReservedMediaGlyphs(): void
    {
        $reserved = [0x23F8 => true, 0x25B6 => true];
        $mismatches = [];

        for ($cp = 0x20; $cp <= 0x1FFFF; $cp++) {
            if ($cp >= 0xD800 && $cp <= 0xDFFF) {
                continue;
            }

            $ch = mb_chr($cp, 'UTF-8');
            if ($ch === '' || $ch === false) {
                continue;
            }

            $delta = DisplayCells::string($ch) - Width::string($ch);
            $expected = isset($reserved[$cp]) ? 1 : 0;
            if ($delta !== $expected) {
                $mismatches[] = sprintf('U+%04X delta %d expected %d', $cp, $delta, $expected);
            }
        }

        self::assertSame([], $mismatches, 'fork-vs-vendor cell delta must be exactly the reservation');
    }

    /**
     * The reservation itself: the vendor charges one cell for the media
     * glyphs, the conservative metric charges two, and the over-count never
     * lets a full-width line spill into a scroll.
     */
    #[DataProvider('reservedTextProvider')]
    public function testTheReservationChargesTheSecondCellTheTerminalsMayTake(string $text): void
    {
        self::assertSame(
            Width::string($text) + DisplayCells::extra($text),
            DisplayCells::string($text),
        );
        self::assertGreaterThan(Width::string($text), DisplayCells::string($text));
    }

    public function testTheMediaGlyphsScoreOneInVendorAndTwoConservatively(): void
    {
        foreach (DisplayCells::WIDE_GLYPHS as $glyph) {
            self::assertSame(1, Width::string($glyph), 'wcwidth charges the glyph one cell');
            self::assertSame(2, DisplayCells::string($glyph), 'the fork reserves its second cell');
        }
    }

    public function testConservativeTruncateNeverOverChargesTheBudget(): void
    {
        foreach (['⏸⏸xx', 'x⏸y▶z⏸', '▶', '⏸ ' . 'a⏸b▶c'] as $text) {
            for ($cells = 1; $cells <= 9; $cells++) {
                $cut = DisplayCells::truncate($text, $cells);

                self::assertLessThanOrEqual($cells, DisplayCells::string($cut), "<{$text}> at {$cells}");
                self::assertSame(
                    $cut,
                    mb_substr($text, 0, mb_strlen($cut, 'UTF-8'), 'UTF-8'),
                    'the cut stays a prefix of the input',
                );
            }
        }
    }

    #[DataProvider('sharedRangeProvider')]
    public function testGraphemeSplitIsTheVendorsOwnClusterWalk(string $text): void
    {
        $manual = [];
        $offset = 0;
        $length = strlen($text);
        while ($offset < $length) {
            $cluster = Width::nextCluster($text, $offset);
            $manual[] = $cluster;
            $offset += strlen($cluster);
        }

        self::assertSame($manual, DisplayCells::graphemes($text));
        self::assertSame($text, implode('', DisplayCells::graphemes($text)));
    }

    public function testBackspaceRemovesWholeVisibleClustersNotStrands(): void
    {
        self::assertSame('', DisplayCells::backspace(''));
        self::assertSame('ab', DisplayCells::backspace('abc'));
        self::assertSame('', DisplayCells::backspace("e\u{0301}"), 'base + combining mark is one cluster');
        self::assertSame('x', DisplayCells::backspace("x\u{1F44D}\u{1F3FD}"), 'skin-tone emoji leaves nothing half');
    }

    // ------------------------------------------------ shell-055 rail pins --

    public function testTheSuspectedListTablePackageDoesNotExistInVendor(): void
    {
        $craftDir = dirname((new ReflectionClass(Width::class))->getFileName(), 4);

        self::assertDirectoryExists($craftDir . '/sugar-core', 'Width must live in vendor/sugarcraft/sugar-core');
        self::assertDirectoryDoesNotExist(
            $craftDir . '/sugar-listtable',
            'shell-055 cited a vendor listtable rail; none may exist — if one lands, delegate and delete LetterRail',
        );
    }

    public function testTheOnlyVendorRailIsThePosterCarouselNotALetterRail(): void
    {
        $constructor = (new ReflectionMethod(GalleryRail::class, '__construct'))
            ->getParameters();

        // sugar-gallery-036: the stored-geometry carrier ({railWidth,cardWidth,
        // spacing} layout tuple) joined the carousel's own layout vocabulary —
        // re-derived from vendor/Rail.php at the dep-wave 41709c0 pin. This is
        // poster-carousel plumbing, NOT a letter-shaped API: the shell-055
        // question is re-opened here and answered "stay".
        self::assertSame(
            ['title', 'cards', 'cursor', 'scroll', 'geometry'],
            array_map(static fn (ReflectionParameter $p): string => $p->getName(), $constructor),
            'vendor Rail must stay the poster carousel — a letter-shaped API here means re-open shell-055',
        );

        self::assertSame(
            ['railWidth', 'focused', 'cardWidth', 'posterHeight', 'spacing', 'zones'],
            array_map(
                static fn (ReflectionParameter $p): string => $p->getName(),
                (new ReflectionMethod(GalleryRail::class, 'render'))->getParameters(),
            ),
        );

        foreach ((new ReflectionClass(GalleryRail::class))->getMethods() as $method) {
            foreach ($method->getParameters() as $parameter) {
                self::assertStringNotContainsStringIgnoringCase(
                    'letter',
                    $parameter->getName(),
                    'vendor Rail grew a letter parameter: delegate LetterRail upstream instead of diverging',
                );
            }
        }
    }

    public function testRailRendersThePinnedAdaptedBytes(): void
    {
        $index = LetterIndex::fromArray([
            'letters' => [
                ['letter' => '#', 'offset' => 0, 'count' => 0],
                ['letter' => 'A', 'offset' => 0, 'count' => 5],
                ['letter' => 'B', 'offset' => 5, 'count' => 0],
            ],
            'total' => 5,
        ]);

        self::assertSame(
            "\e[2m#\e[0m A \e[2mB\e[0m",
            (new LetterRail($index))->render(),
            'empty buckets faint, filled bucket plain, joined by single spaces',
        );

        self::assertSame(
            "\e[2m#\e[0m \e[1;7mA\e[0m \e[2mB\e[0m",
            (new LetterRail($index))->withCurrent('A')->render(),
            'the current bucket rides reverse+bold',
        );

        self::assertSame(
            "\e[2m#\e[0m A \e[2mB\e[0m",
            (new LetterRail($index))->withCurrent('Z')->render(),
            'a current outside the buckets changes nothing',
        );
    }
}
