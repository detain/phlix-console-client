<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Screen;

use SugarCraft\Gallery\PosterCard;

/**
 * The one place the poster placement-mode branch lives (phlix-console-screens-038).
 *
 * A loaded poster arrives as a (marker, imageId) pair. Whether the marker is the
 * paintable payload or merely an escape depends on the terminal's placement mode —
 * the rule is documented in .claude/rules/poster-placement-modes.md and was
 * previously copy-pasted into every screen's accept path (and omitted entirely on
 * four of them, phlix-console-screens-014).
 *
 * Branch:
 *  - inline mode (halfBlock/text): the marker IS the cell art — withPoster();
 *  - overlay mode (sixel/kitty/iterm2) with a live placement: the marker block
 *    references a layer image, so the raw bytes go in via withImage();
 *  - overlay mode whose id was evicted from the layer before delivery: degrade to
 *    the marker text (it carries the block-drawing art) rather than lose the cover.
 *
 * Consumers (single source for the accept-path screen list —
 * .claude/rules/poster-placement-modes.md defers to this docblock): BooksScreen,
 * BrowseScreen, DetailScreen, LibraryScreen, PhotoAlbumScreen, PhotosScreen,
 * SearchScreen.
 *
 * Requires the using class to define:
 *  - private readonly PosterLoader $posters
 */
trait PosterAccept
{
    /**
     * Store a loaded poster on a card, honouring the active placement mode.
     */
    private function acceptPoster(PosterCard $card, string $marker, ?int $imageId): PosterCard
    {
        if ($imageId !== null && !$this->posters->isInline()) {
            $bytes = $this->posters->imageLayer()[$imageId]->bytes ?? $marker;

            return $card->withImage($bytes, $imageId);
        }

        return $card->withPoster($marker);
    }
}
