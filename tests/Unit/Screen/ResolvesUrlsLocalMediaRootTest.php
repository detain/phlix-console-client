<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Unit\Screen;

use Phlix\Console\Screen\ResolvesUrls;
use PHPUnit\Framework\TestCase;

/**
 * The local-media-root confinement of resolveMediaUrl()'s scheme-less arm
 * [finding console-playback-083 / S-playback-049]: the pass-through exists for
 * the dev/selftest local clip (the live PlayerScreen test generates its
 * fixture under the system temp directory), and it used to honour ANY
 * resolved value without a host — '/etc/passwd', a bare relative path, a
 * '../' escape — straight toward ffmpeg/downloads/renderer devices. The arm is
 * now pinned to the roots the trait declares, and everything outside it lands
 * on the same empty-string refusal as a foreign host.
 */
final class ResolvesUrlsLocalMediaRootTest extends TestCase
{
    /** The dev/selftest posture: no server base at all, paths resolve bare. */
    private const NO_BASE = '';

    private function host(string $baseUrl = self::NO_BASE): LocalMediaRootProbeHost
    {
        return new LocalMediaRootProbeHost($baseUrl);
    }

    public function testTheSanctionedLocalClipPathStillPasses(): void
    {
        $clip = sys_get_temp_dir() . '/phlix-player-clip.mp4';

        self::assertSame(
            $clip,
            $this->host()->probe($clip),
            'the dev/selftest clip arm the pass-through exists for keeps flowing',
        );
        self::assertSame(
            sys_get_temp_dir() . '/nested/dir/clip.mp4',
            $this->host()->probe(sys_get_temp_dir() . '/nested/dir/clip.mp4'),
            'a path BENEATH the root is inside it too',
        );
    }

    public function testAHostileAbsolutePathOutsideTheRootsIsRefused(): void
    {
        self::assertSame(
            '',
            $this->host()->probe('/etc/passwd'),
            'an absolute path no server would ever sign is not local media',
        );
        self::assertSame('', $this->host()->probe('/dev/null'));
        self::assertSame('', $this->host()->probe('/home/someone/clip.mp4'));
    }

    public function testABareRelativePathIsRefused(): void
    {
        // With no base to join onto, a relative value used to pass through
        // verbatim and reach the ffmpeg spawn as a cwd-relative path.
        self::assertSame('', $this->host()->probe('media/clip.mp4'));
        self::assertSame('', $this->host()->probe('./clip.mp4'));
    }

    public function testADotDotEscapeFromTheRootIsRefused(): void
    {
        self::assertSame('', $this->host()->probe(sys_get_temp_dir() . '/../../etc/passwd'));
        self::assertSame('', $this->host()->probe('/tmp/../etc/passwd'));
    }

    public function testTheHttpArmsAreUnchangedByTheConfinement(): void
    {
        // The gate the confinement sits beside still decides these: trusted
        // host passes, foreign host and off-list schemes refuse.
        self::assertSame(
            'https://srv.example/media/m-7/stream?sig=x',
            $this->host('https://srv.example')->probe('https://srv.example/media/m-7/stream?sig=x'),
        );
        self::assertSame('', $this->host('https://srv.example')->probe('https://evil.example.org/movie.mp4'));
        self::assertSame('', $this->host('https://srv.example')->probe('file:///etc/passwd'));
    }
}

/**
 * Fixture host: the minimal trait shape the screens stand on — a private
 * $baseUrl string and a public door onto the trait's private resolver, the
 * same seam {@see ResolvesUrls} documents for its users.
 */
final class LocalMediaRootProbeHost
{
    use ResolvesUrls;

    public function __construct(private readonly string $baseUrl)
    {
    }

    public function probe(string $url): string
    {
        return $this->resolveMediaUrl($url);
    }
}
