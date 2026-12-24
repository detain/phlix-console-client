<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Msg;

use SugarCraft\Core\Msg;

/**
 * An accept/reject/remove federation share action succeeded, carrying the
 * action token as `$reason` for
 * {@see \Phlix\Console\Screen\FederationSharesScreen}.
 *
 * Done-carrier prose posture [S-msg-020, finding console-msg-021]: the toast
 * text on a `*DoneMsg` rides the word `reason` — the one text word the
 * non-admin family speaks for both error and success prose (see
 * .claude/rules/msg-property-names.md; the ShowToastMsg `message` exception is
 * about the toast envelope, not a second word for Done carriers). This
 * carrier's sentence varies per action, so it keeps the field; the screen
 * turns the token into the sentence via Lang::t — app wording only, never
 * raw server prose (server text must pass Coerce::str/Sanitize at the DTO
 * boundary). The screen refetches the list after this.
 */
final readonly class FederationShareActionDoneMsg implements Msg
{
    public function __construct(
        public string $reason,
    ) {
    }
}
