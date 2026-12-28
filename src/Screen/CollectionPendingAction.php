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
 * Tracks the typed "delete" confirmation for a collection deletion.
 * Immutable.
 *
 * Kept local with a pointer [review console-shell-034, S-shell-035]: this is
 * one of the three PendingAction copies the canonical
 * {@see \Phlix\Console\Ui\ConfirmGate} exists to end — its `word()`,
 * `isConfirmed()` and `withTyped()` re-express the gate's typed-word tier, and
 * it lacks the gate's backspace, stray-key, mismatch-sentence and
 * chord-rejection arms. The in-repo lift is recorded as L-11 in
 * docs/dev/upstream-lifts.md (parity pin first, then fold onto
 * the gate's `typedAutoFire()` factory with the entity as payload); the
 * duplication is intentional and census-visible until that lane runs, not a
 * silent fork.
 */
final readonly class CollectionPendingAction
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
        // Only accumulate up to the word's display cells — the
        // PlaylistPendingAction donor cap (the Library sibling retired): overshooting
        // keeps the frozen prefix instead of a string that can never confirm.
        $next = $this->typed . $rune;

        return new self($this->action, $this->collection, DisplayCells::string($next) > DisplayCells::string(self::word()) ? $this->typed : $next);
    }

    public function isConfirmed(): bool
    {
        return $this->typed !== '' && $this->typed === self::word();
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
        // per action like the PlaylistPendingAction sibling. The consequence
        // half rides the catalog and the instruction half is minted from the
        // one `confirm.type` key every typed gate shares [review
        // console-screens-050]; the echo of $typed is the family's visible
        // contract (playlist's prompt carries it; without it the user's
        // keystrokes vanish from a prompt that asks them to type).
        return match ($this->action) {
            self::ACTION_DELETE => Lang::t('pending.collection_delete', ['name' => $name]) . ' '
                . Lang::t('confirm.type', ['word' => "'" . self::word() . "'"]) . ': ' . $this->typed,
            default => Lang::t('pending.collection_generic', ['name' => $name]),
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
