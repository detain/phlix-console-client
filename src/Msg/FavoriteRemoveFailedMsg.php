<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Msg;

use SugarCraft\Core\Msg;

/**
 * Curated sentence for a refused list-side unfavorite; the row stays
 * listed (the favorite may still exist server-side).
 */
final readonly class FavoriteRemoveFailedMsg implements Msg
{
    public function __construct(
        public string $reason,
    ) {
    }
}
