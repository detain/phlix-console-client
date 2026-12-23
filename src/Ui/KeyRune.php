<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Ui;

/**
 * The single-codepoint gate for keyed runes.
 *
 * A {@see \SugarCraft\Core\Msg\KeyMsg} rune is whatever the decoder put in the
 * event, and paste is one of those paths: a bracketed paste of "12" arrives as
 * one Char event carrying a two-codepoint rune, and a rune can carry a
 * variation selector or combining mark behind its first visible glyph. So a
 * digit shortcut written as a byte-wise range compare (`$rune >= '1' &&
 * $rune <= '6'`) admits both: PHP's string compare stops at the first byte
 * that differs, so "12" and "1\u{FE0F}" sit inside the '1'..'6' band, and the
 * `(int)` cast that follows silently truncates them to the leading digit — the
 * shortcut then acts on a digit nobody pressed and lands wherever the clamp
 * happens to leave it [review CONSOLE-SCREENS-PHP-007].
 *
 * The rule this class states once: a keyed rune selects only when it is
 * exactly ONE codepoint, compared as a codepoint (mb_ord), never as bytes. A
 * multi-codepoint paste is not a key, and a single non-ASCII codepoint that
 * merely looks like a digit ('٣', '³', '１') is outside the ASCII band by
 * codepoint value, not by accident of encoding.
 */
final class KeyRune
{
    /**
     * The codepoint of $rune when it is exactly one codepoint, else null.
     *
     * null covers both shapes of "not a single key": several codepoints
     * (pasted text, a base glyph plus a variation selector or combining mark)
     * and a byte sequence that is not valid UTF-8 at all.
     */
    public static function codepoint(string $rune): ?int
    {
        if (mb_strlen($rune, 'UTF-8') !== 1 || !mb_check_encoding($rune, 'UTF-8')) {
            return null;
        }

        // mb_ord() reports false only for an undecodable byte sequence, which
        // the guard above just excluded; the cast states that for the ?int
        // signature instead of re-testing a branch the guard already ruled out.
        return (int) mb_ord($rune, 'UTF-8');
    }

    /**
     * Zero-based position of $rune inside the inclusive digit band
     * $first..$last, or null when $rune is not a single codepoint in it.
     *
     * The band endpoints are codepoints too, so the arithmetic is
     * codepoint-minus-codepoint: `digitIndex('3', '1', '6')` is 2, and
     * `digitIndex('12', '1', '6')`, `digitIndex('1️', '1', '6')` and
     * `digitIndex('٣', '1', '6')` are all null.
     */
    public static function digitIndex(string $rune, string $first = '0', string $last = '9'): ?int
    {
        $ord = self::codepoint($rune);
        $from = self::codepoint($first);
        $to = self::codepoint($last);

        if ($ord === null || $from === null || $to === null || $ord < $from || $ord > $to) {
            return null;
        }

        return $ord - $from;
    }
}
