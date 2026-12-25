<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Screen;

use SugarCraft\Gallery\PosterCard;

/**
 * The phlix-side transport policy for filling a {@see \SugarCraft\Gallery\PosterGrid}
 * through sugar-gallery's {@see \SugarCraft\Gallery\PosterGrid::indicesNeedingPoster()}
 * seam. The seam deliberately encodes no transport knowledge; this trait is the
 * application half, passed to the grid as the `$isFillable` closure: a cell is
 * fillable only when its (possibly relative) poster URL resolves — via the host
 * screen's own `resolveUrl()` — to an absolute http/https target. Cells failing
 * the guard are never queued; they keep their skeleton.
 *
 * Deliberate carve-out from the media-authority gate [M-CONSOLE-55]: artwork
 * is NOT host-pinned to the configured server — the server hands absolute
 * TMDB/CDN links by design — because these URLs only ever render as display
 * rasters and are never passed to proc_open, the cast bridge, or the
 * downloader. Playback/download sources use
 * {@see \Phlix\Console\Screen\ResolvesUrls::resolveMediaUrl()} instead.
 *
 * Queue-time adopters (LibraryScreen, PhotoAlbumScreen, PhotosScreen,
 * SearchScreen, DetailScreen) feed the grid seam through the predicate above,
 * so an unfetchable card is never scheduled. BooksScreen, BookDetailScreen and
 * PhotoViewerScreen are discovery-time adopters [phlix-console-screens-016,
 * phlix-console-client__screens::S-screens-013]: their transport mints the URL
 * late (a `book(id)` detail fetch / a raw photo `full_url`), so they call
 * {@see self::fetchableUrl()} on the discovered URL and build the load promise
 * only from the checked value — the same resolve → scheme-check ordering,
 * enforced before the promise is constructed rather than at the grid seam.
 * This paragraph is the single source for the consumer list;
 * .claude/rules/poster-url-resolution.md defers to it.
 *
 * Requires the using class to define:
 *     private function resolveUrl(string $url): string
 * (resolve relative → server-base absolute; absolute/empty pass through).
 */
trait PosterFetchPolicy
{
    /** Seam fillability predicate: queue only cells whose poster URL is fetchable. */
    private function isFillablePoster(PosterCard $card): bool
    {
        return $this->fetchablePosterUrl($card) !== null;
    }

    /**
     * The card's poster URL resolved against the server base (absolute/signed URLs
     * pass through) — or null for a missing, empty, malformed or non-http(s)
     * target, which is treated the same as no poster at all.
     */
    private function fetchablePosterUrl(PosterCard $card): ?string
    {
        if ($card->posterUrl === null || $card->posterUrl === '') {
            return null;
        }

        return $this->fetchableUrl($card->posterUrl);
    }

    /**
     * The transport policy (app-owned, never lib-side): resolve a possibly
     * relative poster URL against the server base (absolute/signed URLs pass
     * through) and require an http/https target. Empty, malformed or non-http(s)
     * URLs return null — the cell keeps its skeleton/placeholder and is never
     * queued. A raw relative URL MUST be resolved before the scheme check, or
     * schemeless relatives would be wrongly dropped.
     */
    private function fetchableUrl(string $url): ?string
    {
        $resolved = $this->resolveUrl($url);
        // parse_url returns false for malformed URLs and null for URLs with no scheme.
        $scheme = parse_url($resolved, PHP_URL_SCHEME);

        return is_string($scheme) && in_array($scheme, ['http', 'https'], true) ? $resolved : null;
    }
}
