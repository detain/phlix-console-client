<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Screen;

use Phlix\Console\I18n\Lang;
use Phlix\Console\Ui\DisplayCells;
use SugarCraft\Style\Style;

/**
 * A destructive duplicate-merge action that has been armed and is awaiting a
 * typed confirmation on the AdminDuplicatesScreen's status line.
 * Immutable.
 *
 * The confirmation word is FIXED app text ('merge', the same law the restart
 * screen obeys with 'restart') — never derived from server data
 * [phlix-console-admin-004]. The old gate demanded a retyped copy of the
 * primary item's name: a present-but-empty name made the armed gate
 * self-confirming ('' === '' before a single keypress, so the destructive
 * merge fired on the first printable key), a name that neutralised to
 * nothing asked the operator to type a 36-char UUID, and a bidi/control
 * name was literally untypeable. A fixed word is always typeable, always
 * short, and honest about what it gates; the primary name survives as a
 * display label only.
 *
 * The action no longer carries a fabricated Library value object
 * [phlix-console-admin-046]: the merge rail is keyed by item ids and the
 * completion copy is merge-flavoured, so nothing here needs a library DTO
 * the caller would have to invent.
 */
final readonly class DuplicatePendingAction
{
    /** The fixed word that confirms a merge — app text, never server data. */
    public const CONFIRM_WORD = 'merge';

    /**
     * @param string       $primaryId   The id of the primary item (kept)
     * @param string       $primaryName The display name of the primary item (label only, never the gate)
     * @param list<string> $duplicateIds The ids of items to merge into primary
     * @param string       $typed       Accumulated typed characters
     */
    public function __construct(
        public string $primaryId,
        public string $primaryName,
        public array $duplicateIds,
        public string $typed = '',
    ) {
    }

    /**
     * The confirm prompt text for the typed confirmation. States plainly
     * that the duplicates are deleted [phlix-console-admin-004], and quotes
     * the magic word in the family's single-quote form [CU-030].
     */
    public function prompt(): string
    {
        $count = count($this->duplicateIds);
        $item = $this->primaryName === '' ? Lang::t('pending.this_item') : "'{$this->primaryName}'";
        $label = $count === 1 ? Lang::t('pending.item_one') : Lang::t('library.items_many', ['count' => $count]);

        // The word is a single-quoted literal wrapped in the family's bold
        // style [review phlix-console-admin-054]; the CU-030 quoting law is
        // enforced at runtime — the tests strip the ANSI and re-check the
        // `Type 'word' to confirm` adjacency, so the bold wrap never lets the
        // token drift out of the family shape. The const is the runtime value;
        // the literal here must equal it, pinned by PendingActionTest.
        $word = Style::new()->bold()->render("'merge'");

        return "Merge {$label} into {$item}? The duplicates will be deleted. Type {$word} to confirm: {$this->typed}";
    }

    /**
     * Whether the typed buffer holds the confirmation word exactly. The
     * non-empty guard is deliberate belt: an armed destructive gate must
     * never confirm on an empty buffer, whatever the word becomes later.
     */
    public function isConfirmed(): bool
    {
        return $this->typed !== '' && $this->typed === self::CONFIRM_WORD;
    }

    /**
     * With an additional typed character, capped at the display-cell width
     * of the fixed word [review console__screens-055]: codepoints let a
     * wide-char paste bill more cells than the status line reserves, and the
     * cell budget of the honest word is the only budget that matters.
     */
    public function withTyped(string $char): self
    {
        $next = $this->typed . $char;
        if (DisplayCells::string($next) > DisplayCells::string(self::CONFIRM_WORD)) {
            return $this;
        }

        return new self($this->primaryId, $this->primaryName, $this->duplicateIds, $next);
    }

    /**
     * Delete the last typed codepoint [phlix-console-admin-050]: a mistype
     * used to freeze the buffer at the cap with Esc-cancel as the only
     * recovery, punishing one wrong key on a destructive gate with a full
     * re-arm. Codepoint cut with the encoding pinned [review
     * console__shell-035], the same law the shell group's boxes follow.
     */
    public function withBackspace(): self
    {
        if ($this->typed === '') {
            return $this;
        }

        return new self(
            $this->primaryId,
            $this->primaryName,
            $this->duplicateIds,
            mb_substr($this->typed, 0, mb_strlen($this->typed, 'UTF-8') - 1, 'UTF-8'),
        );
    }
}
