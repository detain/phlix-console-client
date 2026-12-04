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
 * `clear` on the WatchHistoryScreen's status line [S-console-once-21].
 * Immutable; same typed-gate shape as PlaylistPendingAction (d4b0716 law).
 */
final readonly class HistoryClearPendingAction
{
    /** The exact word that fires the destructive action. */
    public const WORD = 'clear';

    /**
     * @param string $typed Accumulated typed characters (for typed confirmation)
     */
    public function __construct(
        public string $typed = '',
    ) {
    }

    /**
     * The confirm prompt text for typed confirmation.
     */
    public function prompt(): string
    {
        return Lang::t('history.clear_prompt') . $this->typed;
    }

    /**
     * Whether the typed confirmation matches the word.
     */
    public function isConfirmed(): bool
    {
        return $this->typed === self::WORD;
    }

    /**
     * With an additional typed character.
     */
    public function withTyped(string $char): self
    {
        // [review console__screens-055] idiom: the budget is billed in display
        // cells ("clear" = 5 cells), the thing the status line actually spends.
        $next = $this->typed . $char;

        return new self(DisplayCells::string($next) > 5 ? $this->typed : $next);
    }
}
