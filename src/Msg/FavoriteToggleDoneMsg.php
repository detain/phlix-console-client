<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Msg;

use SugarCraft\Core\Msg;

/**
 * The favorite toggle API call succeeded; confirms the optimistic update.
 */
final readonly class FavoriteToggleDoneMsg implements Msg
{
    public function __construct(
        public string $mediaId,
        public bool $isFavorite,
    ) {
    }
}
