<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Ui;

use SugarCraft\Core\Util\Width;

/**
 * Conservative cell accounting for emoji-presentation glyphs.
 *
 * The vendored {@see Width} scorer is the ONLY width authority here: it pins
 * wcwidth plus the Unicode 16.0 Emoji_Presentation=Yes set, so its combining,
 * zero-width, East-Asian-wide and emoji tables cover everything an earlier
 * revision of this class carried privately — those fork tables are gone and
 * this class no longer measures anything itself. The one place the scorer
 * diverges from some terminals: U+23F8 (⏸) and U+25B6 (▶) are Emoji=Yes but
 * Emoji_Presentation=No, so {@see Width} scores them ONE cell — while
 * emoji-aware terminals (kitty, WezTerm, foot with an emoji-first font
 * fallback) render them TWO cells wide. Any line our renderer pads/truncates
 * to EXACTLY the terminal width and that carries one of these glyphs can
 * therefore occupy width+1 cells: on the last physical row a DECAWM wrap
 * scrolls the screen a line, sliding sixel/kitty pixel payloads under
 * PlayerScreen's absolute chrome [review console__tuispec #2 / CU-054].
 *
 * The scorer cannot be patched (vendored dep, vendor-patches policy), so this
 * is the client-side reservation: every glyph in {@see WIDE_GLYPHS} is billed
 * an extra cell, turning an under-count into a (visibly harmless) one-cell
 * over-count on 1-cell terminals. The reservation is the whole of the fork's
 * delta — {@see tests/Ui/DisplayCellsParityTest.php} sweeps the vendor scorer
 * across the codepoint ranges and pins it, so a re-introduced private table
 * reddens the suite first; the upstream ask to move the reservation into
 * vendor is recorded in docs/vendor-patches.md (item 3). U+21B5 (↵, the
 * hints' Enter key since phlix-console-screens-069, as the legacy U+23CE (⏎)
 * before it) is not Emoji=Yes at all and needs no reservation; CJK
 * and the thumbs-up pair already score 2 in the vendor.
 *
 * This class is only for lines that ride the FULL terminal width. Rows inside
 * a bordered panel have slack (the panel's own placement clips them), so the
 * app's cursor prefixes and table cells stay on {@see Width} unchanged —
 * dispositions enumerated in the CU-054 register entry.
 */
final class DisplayCells
{
    /**
     * Codepoints the vendor scores as 1 cell but an emoji-aware terminal may
     * render as 2: the pause and play glyphs this client leads full-width
     * lines with. (U+23F8 ⏸, U+25B6 ▶.)
     */
    public const WIDE_GLYPHS = ['⏸', '▶'];

    /** Extra cells $text may occupy beyond the vendor's own count. */
    public static function extra(string $text): int
    {
        $extra = 0;
        foreach (self::WIDE_GLYPHS as $glyph) {
            $extra += substr_count($text, $glyph);
        }

        return $extra;
    }

    /** Cells a conservative emoji-aware terminal charges for $text. */
    public static function string(string $text): int
    {
        return Width::string($text) + self::extra($text);
    }

    /**
     * Cut $text to at most $cells conservative cells. The vendor cut runs
     * first; while the emoji reservation is exceeded the budget shrinks by
     * the surviving glyph count, so every iteration strictly shortens the
     * vendor width and terminates.
     */
    public static function truncate(string $text, int $cells): string
    {
        if ($cells <= 0) {
            return '';
        }

        $out = Width::truncate($text, $cells);
        while (self::string($out) > $cells) {
            $out = Width::truncate($out, $cells - self::extra($out));
        }

        return $out;
    }

    /**
     * Split $text into grapheme clusters.
     *
     * Walks the vendor's own {@see Width::nextCluster()}, the SAME splitter
     * every Width truncation path uses (the E68 lesson: measure and cut must
     * not disagree on segmentation). Input fields that cut with mb_substr()
     * split emoji/ZWJ sequences and strand combining marks; anything editing
     * user-typed text cuts through here instead.
     *
     * @return list<string>
     */
    public static function graphemes(string $text): array
    {
        $clusters = [];
        $offset = 0;
        $length = strlen($text);
        while ($offset < $length) {
            $cluster = Width::nextCluster($text, $offset);
            $clusters[] = $cluster;
            $offset += strlen($cluster);
        }

        return $clusters;
    }

    /**
     * $text with its LAST grapheme cluster removed — the backspace every
     * editing field should run. One press removes one visible glyph: a ZWJ
     * family emoji leaves nothing, not half a family and a stray ZWJ.
     */
    public static function backspace(string $text): string
    {
        $clusters = self::graphemes($text);
        array_pop($clusters);

        return implode('', $clusters);
    }
}
