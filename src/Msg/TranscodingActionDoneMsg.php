<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Msg;

use SugarCraft\Core\Msg;

/**
 * A tone-mapping PUT landed, carrying the toast sentence as `$reason` for
 * {@see \Phlix\Console\Screen\AdminTranscodingScreen}.
 *
 * Done-carrier prose posture [S-msg-020, finding console-msg-021]: the toast
 * text on a `*DoneMsg` is the app's own constant sentence
 * (Lang::t('admin.transcoding.toast_updated'), built at the emit site) and the
 * word is `reason` — the one text word the non-admin family speaks for both
 * error and success prose (see .claude/rules/msg-property-names.md; the
 * ShowToastMsg `message` exception is about the toast envelope, not a second
 * word for Done carriers).
 */
final readonly class TranscodingActionDoneMsg implements Msg
{
    public function __construct(
        public string $reason,
    ) {
    }
}
