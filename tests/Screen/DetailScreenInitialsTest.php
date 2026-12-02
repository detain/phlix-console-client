<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Screen;

use Phlix\Console\Screen\DetailScreen;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Cast-avatar initials (review M-CONSOLE-69): the helper cut BYTES on UTF-8
 * names, so an accented or non-Latin cast member rendered mojibake inside the
 * avatar chip. The M-CONSOLE-69 cure moved to codepoint cuts + codepoint
 * folding; [review console__screens-052] moved one layer further — GRAPHEME
 * CLUSTERS. Codepoints still split a ZWJ family emoji in half and dropped the
 * combining mark off an accented capital. initials() now slices through
 * DisplayCells::graphemes (the same splitter Width measures with); the two
 * provider sets below pin both eras of the contract.
 */
final class DetailScreenInitialsTest extends TestCase
{
    private static function initials(string $name): string
    {
        $method = new ReflectionMethod(DetailScreen::class, 'initials');
        $screen = (new ReflectionClass(DetailScreen::class))->newInstanceWithoutConstructor();

        return $method->invoke($screen, $name);
    }

    public static function provideInitials(): iterable
    {
        // name => abbreviation. Order is the SHIPPED one, pinned before the
        // codepoint cure and preserved by it: last part's initial first.
        yield 'ascii first-last' => ['Luke Robinson', 'RL'];
        yield 'reversed parts take last then first' => ['Jonah H.-King', 'HJ'];
        yield 'single word takes two letters' => ['Madonna', 'MA'];
        yield 'surrounding whitespace is ignored' => ['  Uwe  Occupation  ', 'OU'];
        yield 'accented latin folds whole' => ['José Gómez', 'GJ'];
        yield 'cyrillic uppercases whole codepoints' => ['Анна Иванова', 'ИА'];
        yield 'cjk keeps whole characters' => ['佐藤 花子', '花佐'];
    }

    /**
     * [review console__screens-052] codepoint cuts are still byte-blind to
     * clusters: 👨‍💻 is 3 codepoints but ONE initial (man+ZWJ+laptop), and a
     * combining accent must ride its base letter through the fold. These
     * expectations fail if initials() falls back to mb_substr-style cutting —
     * the family splits into halves and the lone combining mark strands.
     */
    public static function provideGraphemeClusters(): iterable
    {
        yield 'zwj family emoji is one whole initial' => ["\u{1F468}\u{200D}\u{1F4BB}", "\u{1F468}\u{200D}\u{1F4BB}"];
        yield 'family plus surname keeps both clusters intact' => [
            "\u{1F468}\u{200D}\u{1F4BB} Silva",
            "S\u{1F468}\u{200D}\u{1F4BB}",
        ];
        yield 'combining accent rides its base letter through the fold' => ["e\u{0301}clair", "E\u{0301}C"];
        yield 'accent keeps its mark as a surname initial' => ["e\u{0301}clair Zola", "ZE\u{0301}"];
        yield 'regional-flag pair is one initial' => ["\u{1F1E7}\u{1F1F7} Ballet", "B\u{1F1E7}\u{1F1F7}"];
    }

    #[DataProvider('provideGraphemeClusters')]
    public function testInitialsCutGraphemeClustersNotCodepoints(string $name, string $expected): void
    {
        self::assertSame($expected, self::initials($name));
    }

    #[DataProvider('provideInitials')]
    public function testInitialsCutCodepointsNotBytes(string $name, string $expected): void
    {
        self::assertSame($expected, self::initials($name));
    }

    public function testEmptyNameYieldsNoInitials(): void
    {
        self::assertSame('', self::initials('   '));
    }
}
