<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Screen;

use Phlix\Console\Api\Dto\MediaItem;
use Phlix\Console\I18n\Lang;
use Phlix\Console\Ui\DisplayCells;

/**
 * A destructive playlist action that has been armed and is awaiting an inline
 * typed confirmation on the PlaylistsScreen's status line.
 * Immutable.
 *
 * Kept local with a pointer [review console-shell-034, S-shell-035]: one of the
 * three PendingAction copies the canonical
 * {@see \Phlix\Console\Ui\ConfirmGate} exists to end — see L-11 in
 * docs/dev/upstream-lifts.md for the in-repo lift (parity pin first, then fold
 * onto the gate's `typedAutoFire()` factory with the entity as payload). The
 * duplication is intentional and census-visible until that lane runs, not a
 * silent fork.
 */
final readonly class PlaylistPendingAction
{
    /** The action token this VO knows. */
    public const ACTION_DELETE = 'delete';

    /**
     * The fixed app confirmation word, resolved from the catalog [review
     * console-screens-050]: the prompt names this string and {@see
     * self::isConfirmed()} compares against it, so the instruction the user
     * reads and the bytes the gate accepts cannot drift apart.
     */
    public static function word(): string
    {
        return Lang::t('confirm.word.delete');
    }

    /**
     * @param string     $action   One of: 'delete'
     * @param MediaItem  $playlist The playlist being acted upon
     * @param string     $typed    Accumulated typed characters (for typed confirmation)
     */
    public function __construct(
        public string $action,
        public MediaItem $playlist,
        public string $typed = '',
    ) {
    }

    /**
     * The confirm prompt text for typed confirmation. The consequence half
     * rides the catalog and the instruction half is minted from the one
     * `confirm.type` key every typed gate shares [review console-screens-050].
     */
    public function prompt(): string
    {
        $name = $this->playlist->name === '' ? $this->playlist->id : $this->playlist->name;

        return match ($this->action) {
            self::ACTION_DELETE => Lang::t('pending.playlist_delete', ['name' => $name]) . ' '
                . Lang::t('confirm.type', ['word' => "'" . self::word() . "'"]) . ': ' . $this->typed,
            default => Lang::t('pending.playlist_generic', ['name' => $name]),
        };
    }

    /**
     * Whether the typed confirmation matches "delete", with the non-empty
     * belt [review phlix-console-admin-004].
     */
    public function isConfirmed(): bool
    {
        return $this->action === self::ACTION_DELETE && $this->typed !== '' && $this->typed === self::word();
    }

    /**
     * With an additional typed character.
     */
    public function withTyped(string $char): self
    {
        // Only accumulate up to the word's display cells ("delete" = 6 cells)
        // [review console__screens-055]: codepoints under-count wide/combining
        // input, so a 6-codepoint paste can bill far more cells than the
        // confirm box reserves; the budget is billed in cells, the thing the
        // grid actually spends.
        $next = $this->typed . $char;

        return new self($this->action, $this->playlist, DisplayCells::string($next) > DisplayCells::string(self::word()) ? $this->typed : $next);
    }
}
