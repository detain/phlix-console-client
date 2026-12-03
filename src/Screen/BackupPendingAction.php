<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Screen;

use Phlix\Console\Api\Dto\Admin\Backup;
use SugarCraft\Style\Style;

/**
 * A backup action that has been armed and is awaiting an inline confirmation on
 * the {@see AdminBackupScreen}'s status line. Immutable.
 *
 * Restore is DESTRUCTIVE — [review console__admin #009] a bare `y` is far too
 * easy to hit by reflex, so restore is confirmed by TYPING the fixed word
 * `restore` (the {@see LibraryPendingAction} delete-all withTyped/isConfirmed
 * idiom); delete and the S3 upload keep the light-weight (y/n) gate.
 */
final readonly class BackupPendingAction
{
    /** The word restore must be typed to confirm; also the buffer cap. */
    public const RESTORE_WORD = 'restore';

    /**
     * @param string  $action  One of: 'delete', 'restore', 'upload-s3'
     * @param Backup  $backup  The backup being acted upon
     * @param string  $typed   Accumulated typed characters (restore confirmation)
     */
    public function __construct(
        public string $action,
        public Backup $backup,
        public string $typed = '',
    ) {
    }

    /** The confirm prompt, e.g. "Delete 'pre-upgrade'? (y/n)". */
    public function prompt(): string
    {
        $name = $this->backup->displayLabel();

        // Each arm names verb + object + consequence [review phlix-console-admin-020];
        // the typed confirm word is a single-quoted literal carried in the
        // prompt (rendered bold [review phlix-console-admin-054]) and must
        // equal RESTORE_WORD, pinned by PendingActionTest at runtime.
        return match ($this->action) {
            'restore' => "Restore '{$name}'? This OVERWRITES current data. Type "
                . Style::new()->bold()->render("'restore'")
                . " to confirm: " . $this->typed,
            'upload-s3' => "Upload '{$name}' to S3? A copy goes to the configured bucket. (y/n)",
            'delete' => "Delete '{$name}'? The backup file is deleted for good. (y/n)",
            default => throw new \LogicException("BackupPendingAction: no prompt for action '{$this->action}'"),
        };
    }

    /**
     * Whether the typed confirmation matches the fixed word 'restore'.
     * Only meaningful for the restore action; the y/n actions never
     * confirm through typing.
     */
    public function isConfirmed(): bool
    {
        return $this->action === 'restore' && $this->typed === self::RESTORE_WORD;
    }

    /**
     * With an additional typed character, capped at the word's length in
     * CODEPOINTS (the family mb_strlen law, M-CONSOLE-67).
     */
    public function withTyped(string $char): self
    {
        $next = $this->typed . $char;

        return new self($this->action, $this->backup, mb_strlen($next, 'UTF-8') > 7 ? $this->typed : $next);
    }
}
