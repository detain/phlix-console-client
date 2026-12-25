<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Msg;

use Phlix\Console\Api\Dto\Admin\LogTail;
use SugarCraft\Core\Msg;

/**
 * A tailed log payload arrived — the AdminLogsScreen renders it in the viewport.
 *
 * `$epoch` tags a follow-poll arrival with the follow generation it was
 * issued under [phlix-console-admin-022]: the next tick arms in this msg's
 * settle path, and only when the tag still matches the screen's live epoch —
 * a manual tail (Enter / `r`) carries the default 0 and never re-arms.
 */
final readonly class AdminLogTailLoadedMsg implements Msg
{
    public function __construct(
        public LogTail $tail,
        public int $epoch = 0,
    ) {
    }
}
