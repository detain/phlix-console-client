<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Screen;

use Phlix\Console\Api\Dto\MediaItem;
use Phlix\Console\Ui\DisplayCells;

/**
 * A destructive playlist action that has been armed and is awaiting an inline
 * typed confirmation on the PlaylistsScreen's status line.
 * Immutable.
 */
final readonly class PlaylistPendingAction
{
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
     * The confirm prompt text for typed confirmation.
     */
    public function prompt(): string
    {
        $name = $this->playlist->name === '' ? $this->playlist->id : $this->playlist->name;

        $verb = match ($this->action) {
            'delete' => "DELETE playlist '{$name}'? This action cannot be undone. Type 'delete' to confirm: " . $this->typed,
            default => "Confirm action on playlist '{$name}'?",
        };

        return $verb;
    }

    /**
     * Whether the typed confirmation matches "delete".
     */
    public function isConfirmed(): bool
    {
        return $this->action === 'delete' && $this->typed === 'delete';
    }

    /**
     * With an additional typed character.
     */
    public function withTyped(string $char): self
    {
        // Only accumulate up to 6 display cells ("delete" = 6 cells)
        // [review console__screens-055]: codepoints under-count wide/combining
        // input, so a 6-codepoint paste can bill far more cells than the
        // confirm box reserves; the budget is billed in cells, the thing the
        // grid actually spends.
        $next = $this->typed . $char;

        return new self($this->action, $this->playlist, DisplayCells::string($next) > 6 ? $this->typed : $next);
    }
}
