<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Ui;

use Phlix\Console\Ui\KeyRune;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * [review CONSOLE-SCREENS-PHP-007 / phlix-console-client__screens::S-screens-056]
 * A keyed shortcut fires on ONE codepoint, compared as a codepoint. The byte
 * range compare this replaces let a pasted "12" and a "1" trailed by a
 * variation selector into every digit band, and the (int) cast behind such a
 * gate truncates them to the leading digit — so the shortcut acted on a key
 * nobody pressed. These pins hold both halves of the law: what counts as a
 * single codepoint, and what a digit band accepts.
 */
final class KeyRuneTest extends TestCase
{
    /** @return array<string, array{0: string, 1: int|null}> */
    public static function codepointProvider(): array
    {
        return [
            'letter' => ['a', 97],
            'digit' => ['4', 52],
            'space' => [' ', 32],
            'bmp glyph' => ['★', 9733],
            'astral glyph is one codepoint' => ["\u{1F600}", 128512],
            'empty is not a key' => ['', null],
            'pasted digits' => ['12', null],
            'base glyph + variation selector' => ["1\u{FE0F}", null],
            'base glyph + combining mark' => ["e\u{0301}", null],
            'flag pair is two codepoints' => ["\u{1F1FA}\u{1F1F8}", null],
            'invalid utf-8 byte' => ["\xFF", null],
        ];
    }

    #[DataProvider('codepointProvider')]
    public function testCodepointAdmitsExactlyOneCodepoint(string $rune, ?int $expected): void
    {
        self::assertSame($expected, KeyRune::codepoint($rune));
    }

    /** @return array<string, array{0: string, 1: int|null}> */
    public static function digitBandProvider(): array
    {
        return [
            'band floor' => ['1', 0],
            'band ceiling' => ['6', 5],
            'mid band' => ['3', 2],
            'below the band' => ['0', null],
            'above the band' => ['7', null],
            'a letter is not a digit' => ['x', null],
            'pasted 12 is not the key 1' => ['12', null],
            'pasted 16 is not the key 1' => ['16', null],
            'a selector after the digit is a second codepoint' => ["1\u{FE0F}", null],
            'Arabic-Indic three is one codepoint, outside the ASCII band' => ['٣', null],
            'superscript three is one codepoint, outside the ASCII band' => ['³', null],
            'fullwidth one is one codepoint, outside the ASCII band' => ['１', null],
            'nothing' => ['', null],
        ];
    }

    #[DataProvider('digitBandProvider')]
    public function testDigitIndexRoutesBandCodepointsToTheirSlot(string $rune, ?int $expected): void
    {
        self::assertSame($expected, KeyRune::digitIndex($rune, '1', '6'));
    }

    public function testEveryRuneInASixSlotBandRoutesToItsOwnSlot(): void
    {
        foreach (['1', '2', '3', '4', '5', '6'] as $slot => $rune) {
            self::assertSame($slot, KeyRune::digitIndex($rune, '1', '6'), "`$rune` selects slot $slot");
        }
    }

    public function testTheDefaultBandIsTheZeroBasedAsciiDigits(): void
    {
        self::assertSame(0, KeyRune::digitIndex('0'));
        self::assertSame(9, KeyRune::digitIndex('9'));
        self::assertNull(KeyRune::digitIndex('a'));
        self::assertNull(KeyRune::digitIndex('12'));
    }
}
