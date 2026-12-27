<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Media;

use Phlix\Console\Api\Dto\MediaItem;
use SugarCraft\Gallery\PosterCard;

/**
 * Maps a Phlix {@see MediaItem} to a generic sugar-gallery {@see PosterCard}.
 *
 * sugar-gallery's card is intentionally domain-agnostic (it knows nothing about
 * Phlix), so this thin adapter lives in the client and is the one place that
 * bridges the server DTO to the widget.
 *
 * When the caller has no explicit ratio, the card picks up the item's own
 * resume data: a library or detail-grid card for a title you have started
 * renders the widget's continue-watching bar. {@see MediaItem::resumeProgress()}
 * yields null when there is none, so the row simply is not drawn.
 */
final class PosterCardFactory
{
    public static function fromMediaItem(MediaItem $item, ?float $progress = null): PosterCard
    {
        return new PosterCard($item->id, $item->name, $item->posterUrl, $progress ?? $item->resumeProgress());
    }
}
