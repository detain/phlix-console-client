<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Ui;

use Phlix\Console\Api\Dto\LetterIndex;
use SugarCraft\Style\Style;

/**
 * A one-row A–Z jump bar bound to a {@see LetterIndex}: `#` then `A`–`Z`, with
 * letters that have items shown bright, empty ones dimmed, and the current
 * letter (the bucket the grid cursor sits in) highlighted. Pressing a letter
 * jumps the grid to that bucket's offset — the screen owns that wiring; this
 * widget is just the indicator.
 *
 * This adapter is deliberately NOT a vendor delegation [review console__shell-055]:
 * the vendor tree offers no letter rail to adopt — sugar-table ships none, the
 * suspected sugar-listtable package does not exist in `vendor/`, and the only
 * vendor `Rail` class ({@see \SugarCraft\Gallery\Rail}) is sugar-gallery's
 * poster carousel, a different widget keyed on cards/cursor/scroll with no
 * letter buckets. The full probe and the re-adoption condition are recorded in
 * docs/vendor-patches.md (item 4); the rendered bytes are pinned by
 * tests/Ui/DisplayCellsParityTest.php so the adapter's behavior cannot drift
 * silently, and the vendor-API-shape pins there redden the suite the day a
 * real letter rail appears upstream.
 */
final class LetterRail
{
    /** @var array<string, string> fully-rendered rail line, pre-computed per bucket letter. */
    private readonly array $lines;
    /** The rail line with no bucket selected. */
    private readonly string $plain;

    public function __construct(
        public readonly LetterIndex $index,
        public ?string $current = null,
    ) {
        // The glyph model is built once, here: every selection variant of the
        // rail is pre-rendered so a frame only moves $current — the old shape
        // rebuilt all 27 styled cells per view() though only the cursor's
        // bucket changes [review console-screens-054].
        $base = [];
        foreach ($index->letters as $bucket) {
            $base[] = $bucket->count > 0
                ? $bucket->letter
                : Style::new()->faint()->render($bucket->letter);
        }
        $this->plain = implode(' ', $base);

        $lines = [];
        foreach ($index->letters as $i => $bucket) {
            $cells = $base;
            $cells[$i] = Style::new()->reverse()->bold()->render($bucket->letter);
            $lines[$bucket->letter] = implode(' ', $cells);
        }
        $this->lines = $lines;
    }

    /** Immutable selection change; the clone shares the pre-built model (copy-on-write). */
    public function withCurrent(?string $letter): self
    {
        $next = clone $this;
        $next->current = $letter;

        return $next;
    }

    /** Move the highlight in place — the point of building the model once. */
    public function setCurrent(?string $letter): void
    {
        $this->current = $letter;
    }

    public function render(): string
    {
        return $this->current !== null && isset($this->lines[$this->current])
            ? $this->lines[$this->current]
            : $this->plain;
    }
}
