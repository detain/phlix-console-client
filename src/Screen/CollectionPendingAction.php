<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Screen;

use Phlix\Console\Api\Dto\MediaItem;

/**
 * Tracks the typed "delete" confirmation for a collection deletion.
 * Immutable.
 */
final readonly class CollectionPendingAction
{
    /**
     * @param string    $action     One of: 'delete'
     * @param MediaItem $collection The collection being acted upon
     * @param string    $typed      Accumulated typed characters (for typed confirmation)
     */
    public function __construct(
        public string $action,
        public MediaItem $collection,
        public string $typed = '',
    ) {
    }

    /**
     * With an additional typed character.
     */
    public function withTyped(string $rune): self
    {
        // Only accumulate up to 6 characters ("delete" = 6 chars) — the
        // PlaylistPendingAction donor cap (the Library sibling retired): overshooting
        // keeps the frozen prefix instead of a string that can never confirm.
        $next = $this->typed . $rune;

        return new self($this->action, $this->collection, mb_strlen($next, 'UTF-8') > 6 ? $this->typed : $next);
    }

    public function isConfirmed(): bool
    {
        return $this->typed === 'delete';
    }

    /**
     * Accessor kept for the CollectionsScreen call site; the underlying
     * property is public readonly per the sibling idiom.
     */
    public function getCollection(): MediaItem
    {
        return $this->collection;
    }

    public function prompt(): string
    {
        $name = $this->collection->name === '' ? $this->collection->id : $this->collection->name;

        // [review console__writer CONSOLIDATED M19] the sentence is written
        // per action like the PlaylistPendingAction sibling: the old
        // "{$action}ing" suffix built "deleteing" out of the only action
        // that exists. The echo of $typed is the family's visible contract
        // (playlist's prompt carries it; without it the user's keystrokes
        // vanish from a prompt that asks them to type).
        return match ($this->action) {
            'delete' => "DELETE collection '{$name}'? This action cannot be undone. Type 'delete' to confirm: " . $this->typed,
            default => "Confirm action on collection '{$name}'?",
        };
    }

    /** @return array{action: string, collection: MediaItem, typed: string} */
    public function __debugInfo(): array
    {
        return [
            'action' => $this->action,
            'collection' => $this->collection,
            'typed' => $this->typed,
        ];
    }
}
