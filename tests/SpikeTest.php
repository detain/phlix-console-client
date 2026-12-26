<?php

declare(strict_types=1);

namespace Phlix\Console\Tests;

use Phlix\Console\Spike\PosterSpike;
use Phlix\Console\Spike\VideoSpike;
use PHPUnit\Framework\TestCase;

final class SpikeTest extends TestCase
{
    private string $png = '';
    private string $mp4 = '';

    protected function setUp(): void
    {
        // Synthesize a tiny 2:3 poster with gd — no external asset required.
        $img = imagecreatetruecolor(48, 72);
        imagefilledrectangle($img, 0, 0, 48, 72, imagecolorallocate($img, 200, 40, 40));
        imagefilledrectangle($img, 8, 8, 40, 64, imagecolorallocate($img, 245, 165, 36));
        $this->png = tempnam(sys_get_temp_dir(), 'phlix_poster_') . '.png';
        imagepng($img, $this->png);
        imagedestroy($img);
    }

    protected function tearDown(): void
    {
        foreach ([$this->png, $this->mp4] as $f) {
            if ($f !== '' && is_file($f)) {
                @unlink($f);
            }
        }
    }

    public function testPosterRendersHalfBlockAnsi(): void
    {
        $out = (new PosterSpike())->render($this->png, 20, 10, 'halfblock');

        self::assertNotSame('', $out);
        self::assertStringContainsString("\x1b[", $out, 'half-block output should carry SGR escapes');
    }

    public function testPosterMissingFileThrows(): void
    {
        $this->expectException(\RuntimeException::class);
        (new PosterSpike())->render('/no/such/poster.png', 10);
    }

    public function testProbeReportForNonFileReturnsNotLocalFileMessage(): void
    {
        $report = (new VideoSpike())->probeReport('https://example.com/video.mkv');

        self::assertStringContainsString('not a local file', $report);
        self::assertStringContainsString('video.mkv', $report);
    }

    /**
     * [review console__shell #022] The non-file arm is the one that used to
     * echo the caller's raw string, so a mistyped local path printed its whole
     * private layout onto the terminal while both later arms already printed
     * basename(). Pin the name-only law for both input classes.
     */
    public function testProbeReportForNonFileNeverLeaksTheDirectoryPortion(): void
    {
        $hidden = '/home/private/user/Downloads/secret-name.mkv';
        $report = (new VideoSpike())->probeReport($hidden);

        self::assertStringContainsString('source: secret-name.mkv', $report);
        self::assertStringNotContainsString(
            '/home/private/user',
            $report,
            'the report must name the file, not its path'
        );
        self::assertStringNotContainsString($hidden, $report);

        $url = (new VideoSpike())->probeReport('https://cdn.example.com/a/b/stream.mp4');
        self::assertStringContainsString('source: stream.mp4', $url);
        self::assertStringNotContainsString('cdn.example.com', $url);
    }

    public function testProbeReportForVideoFileReturnsVideoMetadata(): void
    {
        if (!$this->haveFfmpeg()) {
            self::markTestSkipped('ffmpeg not available');
        }

        $this->mp4 = tempnam(sys_get_temp_dir(), 'phlix_video_') . '.mp4';
        exec(sprintf(
            'ffmpeg -y -f lavfi -i testsrc=duration=1:size=320x240:rate=15 -pix_fmt yuv420p %s 2>/dev/null',
            escapeshellarg($this->mp4)
        ), $_, $rc);

        if ($rc !== 0 || !is_file($this->mp4) || filesize($this->mp4) === 0) {
            self::markTestSkipped('could not synthesize a test video');
        }

        $report = (new VideoSpike())->probeReport($this->mp4);

        self::assertStringContainsString('source:', $report);
        self::assertStringContainsString('320x240', $report);
        self::assertStringContainsString('fps', $report);
        self::assertStringContainsString('audio=', $report);
    }

    public function testVideoFrameDecodesToAnsi(): void
    {
        if (!$this->haveFfmpeg()) {
            self::markTestSkipped('ffmpeg not available');
        }

        $this->mp4 = tempnam(sys_get_temp_dir(), 'phlix_video_') . '.mp4';
        exec(sprintf(
            'ffmpeg -y -f lavfi -i testsrc=duration=1:size=320x240:rate=15 -pix_fmt yuv420p %s 2>/dev/null',
            escapeshellarg($this->mp4)
        ), $_, $rc);

        if ($rc !== 0 || !is_file($this->mp4) || filesize($this->mp4) === 0) {
            self::markTestSkipped('could not synthesize a test video');
        }

        $frames = (new VideoSpike())->frames($this->mp4, 1, 40, 12, 'halfblock');

        self::assertCount(1, $frames);
        self::assertNotSame('', $frames[0]);
    }

    public function testVideoFrameDecodesWithAutoMode(): void
    {
        if (!$this->haveFfmpeg()) {
            self::markTestSkipped('ffmpeg not available');
        }

        $this->mp4 = tempnam(sys_get_temp_dir(), 'phlix_video_') . '.mp4';
        exec(sprintf(
            'ffmpeg -y -f lavfi -i testsrc=duration=1:size=320x240:rate=15 -pix_fmt yuv420p %s 2>/dev/null',
            escapeshellarg($this->mp4)
        ), $_, $rc);

        if ($rc !== 0 || !is_file($this->mp4) || filesize($this->mp4) === 0) {
            self::markTestSkipped('could not synthesize a test video');
        }

        // Test with 'auto' mode - exercises the RendererFactory::autoMode() branch
        $frames = (new VideoSpike())->frames($this->mp4, 1, 40, 12, 'auto');

        self::assertCount(1, $frames);
        self::assertNotSame('', $frames[0]);
    }

    public function testVideoFrameDecodesWithNullMode(): void
    {
        if (!$this->haveFfmpeg()) {
            self::markTestSkipped('ffmpeg not available');
        }

        $this->mp4 = tempnam(sys_get_temp_dir(), 'phlix_video_') . '.mp4';
        exec(sprintf(
            'ffmpeg -y -f lavfi -i testsrc=duration=1:size=320x240:rate=15 -pix_fmt yuv420p %s 2>/dev/null',
            escapeshellarg($this->mp4)
        ), $_, $rc);

        if ($rc !== 0 || !is_file($this->mp4) || filesize($this->mp4) === 0) {
            self::markTestSkipped('could not synthesize a test video');
        }

        // Test with null mode - exercises the RendererFactory::autoMode() branch
        $frames = (new VideoSpike())->frames($this->mp4, 1, 40, 12, null);

        self::assertCount(1, $frames);
        self::assertNotSame('', $frames[0]);
    }

    /**
     * Review CON-37: a source ffmpeg cannot decode used to come back as an
     * empty frame list (and `phlix frame` exited 0). A request for >= 1
     * frame that yields none must throw, naming ffmpeg's exit status.
     */
    public function testVideoFrameThrowsNamingFfmpegExitWhenNothingDecodes(): void
    {
        if (!$this->haveFfmpeg()) {
            self::markTestSkipped('ffmpeg not available');
        }

        $this->mp4 = tempnam(sys_get_temp_dir(), 'phlix_video_') . '.mp4';
        file_put_contents($this->mp4, 'this is not a video container');

        try {
            (new VideoSpike())->frames($this->mp4, 1, 20, 6, 'ascii');
            self::fail('a zero-frame decode of a non-empty request must throw');
        } catch (\RuntimeException $e) {
            // The decoder can end this source two lawful ways and which one
            // wins is a reap race inside sugar-video (FfmpegDecoder::
            // refuseAbnormalExit throws the typed FfmpegDecodeFailure only if
            // ffmpeg was already reaped at the first pull; otherwise next()
            // answers the pump timeout-null and frames() takes the zero-frame
            // wrap) [S-api-006 r1 flake]. Both arms are RuntimeExceptions and
            // both name ffmpeg's exit status — that is the CON-37 law; the
            // verdict-line wording differs, so the pin accepts either arm.
            self::assertMatchesRegularExpression(
                '/no frames decoded|before the stream ended/',
                $e->getMessage(),
            );
            self::assertMatchesRegularExpression('/ffmpeg exited with code -?\d+/', $e->getMessage());
        }
    }

    public function testVideoFrameZeroCountIsAnEmptySuccess(): void
    {
        if (!$this->haveFfmpeg()) {
            self::markTestSkipped('ffmpeg not available');
        }

        $this->mp4 = tempnam(sys_get_temp_dir(), 'phlix_video_') . '.mp4';
        file_put_contents($this->mp4, 'this is not a video container');

        self::assertSame([], (new VideoSpike())->frames($this->mp4, 0, 20, 6, 'ascii'));
    }

    /**
     * Review CON-37: VideoSource::probe() fails soft to a zeroed default;
     * the report must not print that as measured `0x0 0.00fps` metadata.
     */
    public function testProbeReportForUnreadableFileDoesNotFabricateMetadata(): void
    {
        $this->mp4 = tempnam(sys_get_temp_dir(), 'phlix_video_') . '.mp4';
        file_put_contents($this->mp4, 'this is not a video container');

        $report = (new VideoSpike())->probeReport($this->mp4);

        self::assertStringContainsString('no video metadata', $report);
        self::assertStringNotContainsString('0x0', $report);
        self::assertStringNotContainsString('fps', $report);
    }

    private function haveFfmpeg(): bool
    {
        exec('command -v ffmpeg', $_, $rc);
        return $rc === 0;
    }
}
