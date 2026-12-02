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
final readonly class LetterRail
{
    public function __construct(
        public LetterIndex $index,
        public ?string $current = null,
    ) {
    }

    public function withCurrent(?string $letter): self
    {
        return new self($this->index, $letter);
    }

    public function render(): string
    {
        $cells = [];
        foreach ($this->index->letters as $bucket) {
            if ($bucket->letter === $this->current) {
                $cells[] = Style::new()->reverse()->bold()->render($bucket->letter);
            } elseif ($bucket->count > 0) {
                $cells[] = $bucket->letter;
            } else {
                $cells[] = Style::new()->faint()->render($bucket->letter);
            }
        }

        return implode(' ', $cells);
    }
}
