<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Api;

/**
 * The media-authority law [review console__secaudit m4, M-CONSOLE-55].
 *
 * The server hands the client signed, ABSOLUTE media URLs (stream/transcode/
 * rendition/cast/download targets) — and the client hands those URLs to
 * ffplay/ffprobe, the cast bridge, and the file downloader. A compromised or
 * hostile server could otherwise point any of those sinks at an arbitrary
 * host: the client (and, for casting, a living-room device) becomes the
 * fetcher of someone else's URL.
 *
 * Law: a URL destined for a PLAYBACK/DOWNLOAD sink is honoured only when its
 * host is the configured server itself or a subdomain beneath it
 * (`phlix.example.com` authorises `cdn.phlix.example.com`, which is exactly
 * how signed-CDN offloads are deployed). Artwork/poster URLs are the
 * documented carve-out: the server hands absolute TMDB/CDN links by design,
 * they render as display-only rasters through PosterFetchPolicy, and they are
 * never passed to proc_open or the downloader.
 *
 * Match is on SCHEME and HOST (ports ignored — same-host offloads
 * legitimately run on their own port): the candidate's scheme must equal the
 * base's, hosts compare case-insensitively, and a URL without a parseable
 * host or scheme is never trusted. Subdomain widening applies to domain-name
 * bases only — an IP-literal or localhost base admits exact host equality
 * and nothing else [console-api-004, console-api-005].
 */
final class ServerAuthority
{
    /** Lowercased host of $url, or null when it has none. */
    public static function hostOf(string $url): ?string
    {
        if ($url === '') {
            return null;
        }

        $host = parse_url($url, PHP_URL_HOST);
        if (!is_string($host) || $host === '') {
            return null;
        }

        return strtolower($host);
    }

    /** Lowercased scheme of $url, or null when it has none. */
    public static function schemeOf(string $url): ?string
    {
        if ($url === '') {
            return null;
        }

        $scheme = parse_url($url, PHP_URL_SCHEME);
        if (!is_string($scheme) || $scheme === '') {
            return null;
        }

        return strtolower($scheme);
    }

    /**
     * Does $candidate share the scheme AND the host authority of $baseUrl?
     * An unparseable base or candidate is refused: fail closed.
     *
     * Scheme equality stops an https server's signed media (token-in-query)
     * from being downgraded to cleartext http by a hostile reply
     * [console-api-004]. Subdomain widening is owed to domain names only: an
     * IP-literal or localhost base admits exact host equality alone, because
     * "evil.10.0.0.5" is a registrable label on shared resolvers, not a child
     * of 10.0.0.5 [console-api-005].
     */
    public static function trusted(string $baseUrl, string $candidate): bool
    {
        $baseHost = self::hostOf($baseUrl);
        $candHost = self::hostOf($candidate);
        $baseScheme = self::schemeOf($baseUrl);
        $candScheme = self::schemeOf($candidate);

        if ($baseHost === null || $candHost === null || $baseScheme === null) {
            return false;
        }

        if ($baseScheme !== $candScheme) {
            return false;
        }

        if ($candHost === $baseHost) {
            return true;
        }

        if (filter_var($baseHost, FILTER_VALIDATE_IP) !== false || $baseHost === 'localhost') {
            return false;
        }

        return str_ends_with($candHost, '.' . $baseHost);
    }
}
