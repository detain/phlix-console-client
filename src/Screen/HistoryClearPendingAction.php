<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Screen;

use Phlix\Console\I18n\Lang;
use Phlix\Console\Ui\DisplayCells;

/**
 * The watch-history clear-all armed with `D`, awaiting the typed word
 * `clear` (resolved from the `confirm.word.clear` catalog key [review
 * console-screens-050]) on the WatchHistoryScreen's status line
 * [S-console-once-21]. Immutable; same typed-gate shape as
 * PlaylistPendingAction (d4b0716 law).
 *
 * Kept local with a pointer [review console-shell-034, S-shell-035]: one of the
 * three PendingAction copies the canonical
 * {@see \Phlix\Console\Ui\ConfirmGate} exists to end — see L-11 in
 * docs/dev/upstream-lifts.md for the in-repo lift (parity pin first, then fold
 * onto the gate's `typedAutoFire()` factory with the entity as payload). The
 * duplication is intentional and census-visible until that lane runs, not a
 * silent fork.
 */
final readonly class HistoryClearPendingAction
{
    /**
     * @param string $typed Accumulated typed characters (for typed confirmation)
     */
    public function __construct(
        public string $typed = '',
    ) {
    }

    /**
     * The fixed app confirmation word, resolved from the catalog [review
     * console-screens-050]: the prompt names this string and {@see
     * self::isConfirmed()} compares against it, so the instruction the user
     * reads and the bytes the gate accepts cannot drift apart.
     */
    public static function word(): string
    {
        return Lang::t('confirm.word.clear');
    }

    /**
     * The confirm prompt text for typed confirmation. The consequence half
     * rides `history.clear_prompt`; the instruction half is minted from the
     * one `confirm.type` key every typed gate shares [review
     * console-screens-050] — English renders byte-identically to the frame
     * this replaces, and no locale bolts fixed English onto a translated line.
     */
    public function prompt(): string
    {
        return Lang::t('history.clear_prompt') . ' '
            . Lang::t('confirm.type', ['word' => "'" . self::word() . "'"])
            . ': ' . $this->typed;
    }

    /**
     * Whether the typed confirmation matches the word, with the non-empty
     * belt [review phlix-console-admin-004].
     */
    public function isConfirmed(): bool
    {
        return $this->typed !== '' && $this->typed === self::word();
    }

    /**
     * With an additional typed character.
     */
    public function withTyped(string $char): self
    {
        // [review console__screens-055] idiom: the budget is billed in display
        // cells of the word ("clear" = 5 cells), the thing the status line
        // actually spends — and the word is the resolved catalog token
        // [review console-screens-050], so cap and gate can never disagree.
        $next = $this->typed . $char;

        return new self(DisplayCells::string($next) > DisplayCells::string(self::word()) ? $this->typed : $next);
    }
}
