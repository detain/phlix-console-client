<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Msg;

use SugarCraft\Core\Msg;

/**
 * Playback was denied because the current time is outside the allowed access schedule.
 * The user should return home and try again during allowed hours.
 *
 * Constant-sentence denial [S-msg-020, finding console-msg-021]: the
 * classification is the whole payload — the sentence never varies and
 * {@see \Phlix\Console\Screen\PlayerScreen} already knows the key, so this
 * carrier holds no prose field and the screen renders
 * Lang::t('player.access_schedule_denied') at the arm.
 */
final readonly class AccessScheduleDeniedMsg implements Msg
{
}
