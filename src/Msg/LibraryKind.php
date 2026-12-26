<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Msg;

/**
 * The kind of library an {@see OpenLibraryMsg} asks the App to open.
 *
 * Backed values mirror the seven members of the server's libraries.type
 * ENUM (migrations 001 + 035: movie, series, music, photo, video, book,
 * audiobook) plus one client-side case: Unknown ('') is the spelling a rail
 * carries before its library entry has arrived, and the fallback a wire
 * value outside the set collapses onto. Introduced [S-msg-007] so the App's
 * openLibrary routing is a total match: music/book/audiobook/photo reach
 * their own screens, movie/series/video reach the poster grid explicitly,
 * and an unknown type takes its own logged arm instead of a silent
 * poster-grid fallthrough.
 */
enum LibraryKind: string
{
    case Unknown = '';
    case Movie = 'movie';
    case Series = 'series';
    case Music = 'music';
    case Photo = 'photo';
    case Video = 'video';
    case Book = 'book';
    case Audiobook = 'audiobook';

    /**
     * Boundary parse of a wire type string into the total enum, mirroring
     * {@see ShufflePlayMode::fromWire()}: an unrecognised value falls back
     * to {@see self::Unknown} — the TUI keeps browsing (it must not fail
     * closed) while one error_log line names the unknown value, so the
     * carrier's $kind is never a stray string that escaped the documented
     * set [S-msg-007].
     */
    public static function fromWire(string $type): self
    {
        $parsed = self::tryFrom($type);
        if ($parsed === null) {
            error_log('phlix-console: unrecognized library type on the wire: ' . $type);

            return self::Unknown;
        }

        return $parsed;
    }

    /**
     * The App-side trace for an open routed onto {@see self::Unknown}
     * [S-msg-007]: the explicit logged arm of the total openLibrary match —
     * the TUI fails open onto the generic poster grid, but never in silence.
     * Lives here (outside the src/App.php i18n guard scope) with the same
     * log-only posture as {@see self::fromWire()} and
     * {@see ShufflePlayMode::fromWire()}.
     */
    public static function logUnknownOpen(string $libraryId): void
    {
        error_log('phlix-console: opening library with unrecognized kind: ' . $libraryId);
    }
}
