<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Msg;

use SugarCraft\Core\Msg;

/**
 * The plugin update settings and available updates arrived — the
 * AdminPluginUpdateScreen builds its display.
 *
 * `$seq` is the fetch attempt token [phlix-console-admin-025]: every fetch or
 * mutation the screen dispatches retires the previous token, and an arrival
 * tagged with a superseded one is dropped instead of clearing the busy flag a
 * live mutation set.
 */
final readonly class AdminPluginUpdateLoadedMsg implements Msg
{
    /**
     * @param list<array{name:string,current_version:string,latest_version:string}> $updates
     */
    public function __construct(
        public string $channel,
        public bool $autoUpdate,
        public array $updates,
        public int $seq = 0,
    ) {
    }
}
