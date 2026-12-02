<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Api\SyncPlay;

use Phlix\Console\I18n\Lang;

/**
 * Typed outcome of a host-only SyncPlay control command.
 *
 * The sendPlay/sendPause/sendSeek trio previously answered "you may not do
 * that" by returning void with a silent guard — identical shape to success
 * (finding phlix-console-playback-001, critical): a non-host pressing play
 * in the player saw nothing happen and had no way to learn why. Every
 * refusal arm now surfaces as a named case with a translated, user-visible
 * message; SENT is the only non-refusal.
 *
 * Refusal wording reuses the frozen catalog keys already carried by the
 * error vocabulary (src/I18n/SyncPlayErrors.php: 'syncplay.not_host',
 * 'syncplay.not_in_group') — zero new user-facing strings, all seven
 * catalogs resolve both keys.
 */
enum SyncPlayControlResult: string
{
    /** The command frame was written to the group socket. */
    case SENT = 'sent';

    /** The local member is not the group host; host-only commands are refused. */
    case NOT_HOST = 'not_host';

    /** There is no live group connection to carry the command. */
    case NOT_CONNECTED = 'not_connected';

    /**
     * Whether this outcome is a refusal (anything but a successful send).
     */
    public function isRefusal(): bool
    {
        return $this !== self::SENT;
    }

    /**
     * The user-visible refusal wording, or null for a successful send.
     *
     * Both key arms are literal at the call site per the catalog-coverage
     * law (scripts/check-i18n-catalogs.php greps Lang::t('...') strings).
     */
    public function refusalMessage(): ?string
    {
        return match ($this) {
            self::SENT => null,
            self::NOT_HOST => Lang::t('syncplay.not_host'),
            self::NOT_CONNECTED => Lang::t('syncplay.not_in_group'),
        };
    }
}
