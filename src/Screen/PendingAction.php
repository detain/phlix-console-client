<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Screen;

use Phlix\Console\Api\Dto\Admin\AdminUser;

/**
 * A destructive user action that has been armed and is awaiting an inline (y/n)
 * confirmation on the {@see AdminUsersScreen}'s status line. Immutable.
 */
final readonly class PendingAction
{
    public function __construct(
        public string $action,
        public AdminUser $user,
    ) {
    }

    /**
     * The confirm prompt, e.g. "Delete user 'bob'? All its data is deleted and
     * every device is signed out. (y/n)".
     *
     * [review phlix-console-admin-020] Every arm names its consequence in the
     * question sentence — the house standard the library/backup prompts already
     * set — so the operator sees what the keypress costs before pressing it.
     * The sentences are kept short so a typical name still fits the status
     * leaf's cols-4 budget head-first (the echo/(y/n) tail is what a long
     * name clips first — the same posture the library delete set). The old
     * catch-all "Confirm action on ..." arm asked permission for an unnamed
     * action; an unknown verb now fails loud instead.
     */
    public function prompt(): string
    {
        $name = $this->user->label();

        $verb = match ($this->action) {
            'delete' => "Delete user '{$name}'? All its data is deleted and every device is signed out.",
            'reject' => "Reject (delete) pending user '{$name}'? The request is deleted and cannot be restored.",
            'disable' => "Disable user '{$name}'? They cannot sign in until an admin re-enables them.",
            'set-admin' => $this->user->isAdmin
                ? "Remove admin from '{$name}'? They lose access to every admin screen."
                : "Make '{$name}' an admin? They gain full control of every admin screen.",
            default => throw new \LogicException("PendingAction: no prompt for action '{$this->action}'"),
        };

        return $verb . ' (y/n)';
    }
}
