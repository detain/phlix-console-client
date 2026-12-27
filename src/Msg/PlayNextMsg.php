<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Msg;

use Phlix\Console\Api\Dto\MediaItem;
use Phlix\Console\Media\SiblingsHuntSeed;
use SugarCraft\Core\Msg;

/**
 * Advance to another episode — the App **replaces** the current player frame
 * with a fresh {@see \Phlix\Console\Screen\PlayerScreen} for $item (so the stack
 * doesn't grow as you binge). Sent by the player on up-next auto-advance or the
 * `n`/`p` keys.
 *
 * $seed carries where the leaving player's sibling hunt had resolved in the
 * season paging [S-playback-022, finding console-playback-028]: the advanced
 * player seeds its own hunt from it instead of re-walking the season from
 * offset 0. Null when the leaving player has no located window (a movie, or a
 * hunt that ended unlocated) — the fresh player then walks from zero exactly
 * as before.
 */
final readonly class PlayNextMsg implements Msg
{
    public function __construct(
        public MediaItem $item,
        public ?SiblingsHuntSeed $seed = null,
    ) {
    }
}
