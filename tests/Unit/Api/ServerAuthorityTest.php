<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Unit\Api;

use Phlix\Console\Api\ServerAuthority;
use PHPUnit\Framework\TestCase;

/**
 * The media-authority predicate [review console__secaudit m4, M-CONSOLE-55]:
 * a server-supplied absolute URL is honoured by playback/download sinks only
 * when hosted at — or beneath — the configured server's own host.
 */
final class ServerAuthorityTest extends TestCase
{
    public function testExactHostIsTrusted(): void
    {
        self::assertTrue(ServerAuthority::trusted('https://phlix.example.com', 'https://phlix.example.com/api/v1/stream/x?sig=1'));
    }

    public function testSubdomainIsTrustedForSignedCdnOffloads(): void
    {
        self::assertTrue(ServerAuthority::trusted('https://phlix.example.com', 'https://cdn.phlix.example.com/movie.mp4'));
        self::assertTrue(ServerAuthority::trusted('https://phlix.example.com', 'https://a.b.phlix.example.com/movie.mp4'));
    }

    public function testForeignHostIsRefused(): void
    {
        self::assertFalse(ServerAuthority::trusted('https://phlix.example.com', 'https://evil.tld/pwned.mp4'));
    }

    public function testSuffixLookAlikeIsNotASubdomain(): void
    {
        // Classic trust bug: 'evil-phlix.example.com' ENDS WITH the base host
        // text but is a sibling, not a child — only '.<base>' may be appended.
        self::assertFalse(ServerAuthority::trusted('https://phlix.example.com', 'https://evil-phlix.example.com/x.mp4'));
        self::assertFalse(ServerAuthority::trusted('https://example.com', 'https://notexample.com/x.mp4'));
    }

    public function testPortsAreIgnoredHostComparison(): void
    {
        self::assertTrue(ServerAuthority::trusted('https://phlix.example.com:8096', 'https://phlix.example.com:9443/stream'));
    }

    public function testHostComparisonIsCaseInsensitive(): void
    {
        self::assertTrue(ServerAuthority::trusted('https://Phlix.Example.COM', 'https://CDN.phlix.EXAMPLE.com/x'));
    }

    public function testHostlessOrMalformedCandidatesFailClosed(): void
    {
        self::assertFalse(ServerAuthority::trusted('https://phlix.example.com', 'nonsense'));
        self::assertFalse(ServerAuthority::trusted('https://phlix.example.com', ''));
        self::assertFalse(ServerAuthority::trusted('', 'https://phlix.example.com/x'));
        self::assertFalse(ServerAuthority::trusted('not a url', 'https://phlix.example.com/x'));
    }

    public function testSchemeMismatchIsRefused(): void
    {
        // [console-api-004] An https server's signed media (token-in-query)
        // must never be downgraded to cleartext by a hostile reply — and the
        // upgrade direction is refused too: trust follows the configured
        // scheme, it does not float.
        self::assertFalse(ServerAuthority::trusted('https://phlix.example.com', 'http://cdn.phlix.example.com/movie.mp4'));
        self::assertFalse(ServerAuthority::trusted('https://phlix.example.com', 'http://phlix.example.com/stream'));
        self::assertFalse(ServerAuthority::trusted('http://phlix.example.com', 'https://phlix.example.com/stream'));
        // Same-scheme pairs keep working exactly as before.
        self::assertTrue(ServerAuthority::trusted('http://phlix.example:8096', 'http://phlix.example:8096/poster.png'));
    }

    public function testIpLiteralBaseRefusesSubdomainWidening(): void
    {
        // [console-api-005] 'evil.10.0.0.5' is a registrable label on shared
        // resolvers, not a child of the LAN host 10.0.0.5 — an IP base admits
        // exact equality only.
        self::assertFalse(ServerAuthority::trusted('http://10.0.0.5:8096', 'http://evil.10.0.0.5/pwned.mp4'));
        self::assertFalse(ServerAuthority::trusted('http://10.0.0.5:8096', 'http://x.y.10.0.0.5/pwned.mp4'));
        self::assertTrue(ServerAuthority::trusted('http://10.0.0.5:8096', 'http://10.0.0.5:9443/stream'));
    }

    public function testLocalhostBaseRefusesSubdomainWidening(): void
    {
        self::assertFalse(ServerAuthority::trusted('http://localhost:8096', 'http://evil.localhost/pwned.mp4'));
        self::assertTrue(ServerAuthority::trusted('http://localhost:8096', 'http://localhost:8096/poster.png'));
    }

    public function testDomainBasesStillWidenToSubdomains(): void
    {
        // The documented signed-CDN offload law is unchanged for real domain
        // names: only IP-literal and localhost bases lose the widening arm.
        self::assertTrue(ServerAuthority::trusted('https://phlix.example.com', 'https://cdn.phlix.example.com/movie.mp4'));
        self::assertFalse(ServerAuthority::trusted('https://phlix.example.com', 'https://phlixexample.com/movie.mp4'));
    }
}
