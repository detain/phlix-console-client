<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Screen;

use Phlix\Console\Api\Dto\Library;
use Phlix\Console\Ui\DisplayCells;

/**
 * A destructive duplicate-merge action that has been armed and is awaiting a
 * typed confirmation on the AdminDuplicatesScreen's status line.
 * Immutable.
 */
final readonly class DuplicatePendingAction
{
    /**
     * @param Library                          $library   The library being acted on
     * @param string                           $primaryId The id of the primary item (kept)
     * @param string                           $primaryName The name of the primary item (for typed confirmation)
     * @param list<string>                     $duplicateIds The ids of items to merge into primary
     * @param string                           $typed     Accumulated typed characters
     */
    public function __construct(
        public Library $library,
        public string $primaryId,
        public string $primaryName,
        public array $duplicateIds,
        public string $typed = '',
    ) {
    }

    /**
     * The confirm prompt text for the typed confirmation.
     */
    public function prompt(): string
    {
        $count = count($this->duplicateIds);
        $item = $this->primaryName === '' ? 'this item' : "'{$this->primaryName}'";
        $label = $count === 1 ? '1 item' : "{$count} items";

        return "Merge {$label} into {$item}? Type '{$this->primaryName}' to confirm: " . $this->typed;
    }

    /**
     * Whether the typed confirmation matches the primary name exactly.
     */
    public function isConfirmed(): bool
    {
        return $this->typed === $this->primaryName;
    }

    /**
     * With an additional typed character.
     */
    public function withTyped(string $char): self
    {
        $next = $this->typed . $char;
        // Cap at the display-cell width of the primary name to prevent
        // unbounded growth [review console__screens-055]: codepoints let a
        // wide-char paste bill more cells than the status line reserves, and
        // an honest prefix never exceeds the target's own cell count, so the
        // exact-match confirmation path stays intact.
        if (DisplayCells::string($next) > DisplayCells::string($this->primaryName)) {
            return $this;
        }

        return new self($this->library, $this->primaryId, $this->primaryName, $this->duplicateIds, $next);
    }
}
