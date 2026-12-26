<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Docs;

use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Pins for the signed-media-URL argv tradeoff (finding console-playback-085,
 * step S-playback-060).
 *
 * The item's `stream_url` is a bearer credential (`?exp=&sig=`) and the
 * vendor sugar-video channel hands it to every media child as argv, so a
 * local `ps` observer can read it for the play duration. The seat's
 * acceptance allows either a stdin/file channel (the mpv IPC idiom) or the
 * tradeoff documented at the construction site with the reason — and the
 * vendor channel FORBIDS the first arm: `FfmpegDecoder::buildCommand()`
 * places the source verbatim after `-i` and ends the argv with a bare `-`,
 * which in ffmpeg is the OUTPUT pipe (decoded frames ride stdout), the
 * decoder closes its child's stdin immediately after spawning, and exotic
 * input protocols (`pipe:`, `fd:`) are refused by the local-file check.
 * The chosen arm is therefore the documented tradeoff, stated in the
 * `PlayerScreen::productionFactory()` docblock.
 *
 * Doctrine (PlayerKeyDocsTest / TerminalGraphicsDocsTest precedent): the
 * real state is DERIVED from the sources at runtime, never restated from
 * prose. This is a two-sided lock:
 *
 * 1. If the PlayerScreen prose is rewritten so it no longer states the
 *    tradeoff (or drops its pointer to this test), the prose pin reddens.
 * 2. If the vendor decoder EVER grows a non-argv input seam — the `-i`
 *    verbatim placement, the closed stdin, the protocol refusal, or the
 *    trailing output-pipe `-` moves — the vendor pin reddens with a message
 *    saying to re-examine the tradeoff and take the new channel rather than
 *    let the note go stale.
 */
final class SignedUrlArgvDocsTest extends TestCase
{
    /** The construction site carrying the documented tradeoff. */
    private const PLAYER_SOURCE = 'src/Screen/PlayerScreen.php';

    /** Vendor decoder whose argv shape is the reason the tradeoff exists. */
    private const VENDOR_DECODER = 'vendor/sugarcraft/sugar-video/src/Decode/FfmpegDecoder.php';

    /** Vendor public seam that accepts the source only as a positional string. */
    private const VENDOR_PLAYER = 'vendor/sugarcraft/sugar-video/src/Player.php';

    public function testTheTradeoffIsStatedAtTheConstructionSite(): void
    {
        $docblock = self::productionFactoryDocblock();

        foreach (
            [
                'bearer credential',
                'ps',
                'FORBIDDEN by the vendor channel',
                'SignedUrlArgvDocsTest.php',
                'Accepted exposure',
            ] as $phrase
        ) {
            self::assertStringContainsString(
                $phrase,
                $docblock,
                'The productionFactory() docblock no longer states "' . $phrase . '" — the signed-URL '
                . 'argv tradeoff (console-playback-085, S-playback-060) must stay documented at the '
                . 'construction site in ' . self::PLAYER_SOURCE
                . ' unless the vendor channel changes (then take the new channel and move this pin).'
            );
        }
    }

    public function testTheClassDocblockPointsAtTheConstructionSite(): void
    {
        $source = self::readRepoFile(self::PLAYER_SOURCE);

        // The class docblock still says "fed verbatim" — that word is only
        // honest while it names the note it defers to.
        self::assertStringContainsString(
            'construction site',
            $source,
            'The PlayerScreen class docblock feeds the signed URL "verbatim" and must keep pointing at '
            . 'the construction-site note (productionFactory()) that states why (console-playback-085).'
        );
        self::assertMatchesRegularExpression(
            '/self::productionFactory\(\)/',
            $source,
            'The PlayerScreen class docblock must keep the {@see self::productionFactory()} pointer — '
            . 'the argv tradeoff note lives there (S-playback-060).'
        );
    }

    public function testTheVendorStillCarriesTheSourceVerbatimInArgv(): void
    {
        $decoder = self::readRepoFile(self::VENDOR_DECODER);

        self::assertMatchesRegularExpression(
            '/\'-i\',\s*\$source/',
            $decoder,
            'The vendor decoder no longer places the source verbatim after -i: the argv exposure this '
            . 'pin documents may have changed. Re-read FfmpegDecoder::buildCommand() and move the '
            . 'productionFactory() tradeoff note (or the chosen channel) accordingly.'
        );
    }

    public function testTheVendorStillHasNoInputFromStdinSeam(): void
    {
        $decoder = self::readRepoFile(self::VENDOR_DECODER);

        // The trailing bare `-` is the OUTPUT pipe (frames ride stdout) — the
        // only pipe the child reads from is closed right after the spawn, so
        // there is no stdin seam a URL could arrive on.
        self::assertMatchesRegularExpression(
            '/\'-vf\',\s*\$vf,\s*\'-\'\s*\)/',
            $decoder,
            'The vendor decoder argv no longer ends with the bare "-" output pipe: if that moved, an '
            . 'input-from-stdin channel may now exist — re-examine the console-playback-085 tradeoff.'
        );
        self::assertMatchesRegularExpression(
            '/fclose\(\$pipes\[0\]\)/',
            $decoder,
            'The vendor decoder no longer closes its child stdin after spawning: a writable stdin seam '
            . 'may have landed — the signed URL could move off argv; re-examine S-playback-060.'
        );
        self::assertMatchesRegularExpression(
            '/!self::isNetworkSource\(\$source\) && !is_file\(\$source\)/',
            $decoder,
            'The vendor decoder no longer refuses non-http(s) non-file sources (pipe:, fd:): the exotic-'
            . 'protocol arm of the "no stdin channel" reason may have changed — re-read FfmpegDecoder::open().'
        );
    }

    public function testTheVendorPublicSeamTakesTheSourceAsAPositionalString(): void
    {
        $player = self::readRepoFile(self::VENDOR_PLAYER);

        self::assertMatchesRegularExpression(
            '/public static function open\(string \$videoPath/',
            $player,
            'Player::open() no longer takes the source as its first positional string: the public seam '
            . 'this screen builds on moved — check whether a non-argv input channel now exists before '
            . 're-accepting the argv tradeoff.'
        );
    }

    /**
     * The productionFactory() docblock, sliced from the source between its
     * opening line and the method signature (the repo's read-the-file idiom —
     * the prose is never restated here, only located and required).
     */
    private static function productionFactoryDocblock(): string
    {
        $source = self::readRepoFile(self::PLAYER_SOURCE);

        $start = strpos($source, '* The real factory:');
        $end = strpos($source, 'public static function productionFactory');

        if ($start === false || $end === false || $end < $start) {
            throw new RuntimeException(
                'productionFactory() or its docblock opening moved in ' . self::PLAYER_SOURCE
                . '; update ' . self::class . '.'
            );
        }

        return substr($source, $start, $end - $start);
    }

    private static function readRepoFile(string $relative): string
    {
        $path = dirname(__DIR__, 2) . '/' . $relative;
        if (!is_file($path)) {
            throw new RuntimeException($relative . ' moved or was deleted; update ' . self::class . '.');
        }

        $contents = file_get_contents($path);
        if (!is_string($contents)) {
            throw new RuntimeException('Unable to read ' . $relative . '.');
        }

        return $contents;
    }
}
