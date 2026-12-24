<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Msg;

use SugarCraft\Core\Msg;

/**
 * Signals that a parental-controls mutation completed, carrying the
 * toast-ready sentence as `$reason`, for
 * {@see \Phlix\Console\Screen\ParentalControlsScreen}.
 *
 * Done-carrier prose posture [S-msg-020, finding console-msg-021]: the toast
 * text on a `*DoneMsg` rides the word `reason` — the one text word the
 * non-admin family speaks for both error and success prose (see
 * .claude/rules/msg-property-names.md; the ShowToastMsg `message` exception is
 * about the toast envelope, not a second word for Done carriers). This
 * carrier's sentence genuinely varies per action, so it keeps the field: the
 * server's success message (already Coerce::str'd at the DTO boundary, never
 * raw prose) with the screen's per-action Lang::t fallback when it is empty.
 */
final readonly class ParentalActionDoneMsg implements Msg
{
    public function __construct(public string $reason)
    {
    }
}
