<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Media;

use Phlix\Console\Media\MosaicFactory;
use Phlix\Console\Media\RenderCapability;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Video\Render\Mode;

/**
 * [finding console-playback-049, S-playback-041] One terminal-capability
 * decision, two seats.
 *
 * The poster path refuses the vendored live probe (CONSOLIDATED M17: it
 * misdetects on tmux/generic terms — ~90k malformed lines); the video path
 * used to fall back to `RendererFactory::autoMode()` against that same
 * probe, so one host shape could answer twice. Both seats now read
 * {@see RenderCapability}: the unforced verdict is the pinned constant,
 * and the live probe survives only on its documented opt-in surfaces
 * (`phlix doctor --probe`, explicit `--mode=` picks).
 *
 * These pins are the discriminating kind: route either seat back to its
 * own decision and a case below reddens.
 */
final class RenderCapabilityTest extends TestCase
{
    /**
     * The acceptance shape: on THIS host (whatever TERM/tmux reality the
     * test process runs under), the poster seat and the video seat must
     * report the same verdict for the unforced mode. Before S-playback-041
     * the video leg resolved through the live probe, so on a host the probe
     * misdetects these two lines could disagree.
     */
    public function testUnforcedSeatsAgreeOnThisHost(): void
    {
        foreach ([null, 'auto'] as $unforced) {
            $posterVerdict = MosaicFactory::modeName(MosaicFactory::forPosterGrid($unforced));
            $videoVerdict = RenderCapability::videoMode($unforced)->value;

            self::assertSame(
                $posterVerdict,
                $videoVerdict,
                'poster and video seats answered differently for ' . var_export($unforced, true),
            );
            self::assertSame(
                RenderCapability::UNFORCED_MODE,
                $posterVerdict,
                'the unforced poster verdict must be the pinned capability answer',
            );
        }
    }

    /**
     * Every protocol name shared by the two vocabularies resolves to the
     * same verdict on both seats — an explicit `--mode=` pick is honoured
     * identically by the poster mosaic and the video reel.
     *
     * @return iterable<string, array{string}>
     */
    public static function sharedProtocols(): iterable
    {
        foreach (['halfblock', 'quarterblock', 'ascii', 'ansi256', 'truecolor', 'sixel', 'kitty', 'iterm2'] as $protocol) {
            yield $protocol => [$protocol];
        }
    }

    #[DataProvider('sharedProtocols')]
    public function testForcedSeatsAgreeOnEverySharedProtocol(string $protocol): void
    {
        self::assertSame(
            $protocol,
            MosaicFactory::modeName(MosaicFactory::forMode($protocol)),
            'the poster seat lost its protocol name',
        );
        self::assertSame(
            $protocol,
            RenderCapability::videoMode($protocol)->value,
            'the video seat no longer mirrors the poster protocol',
        );
    }

    /**
     * The documented tmux/generic-term posture, honoured: every token with
     * no video rung — the unforced null/'auto', the poster-only 'chafa' and
     * 'symbols' backends the old docblock waved at, the input aliases, an
     * unknown name — lands on the pinned safe rung instead of the retired
     * probe. This is the arm that used to call `RendererFactory::autoMode()`.
     */
    public function testUnrungTokensFallToThePinnedRungNotTheProbe(): void
    {
        foreach ([null, 'auto', 'chafa', 'symbols', 'half', 'ansi', 'quarter', 'bogus', ''] as $token) {
            self::assertSame(
                Mode::HalfBlock,
                RenderCapability::videoMode($token),
                'token ' . var_export($token, true) . ' must resolve to the pinned half-block rung',
            );
        }
    }

    /**
     * The pinned constant is legal in both vocabularies — the single answer
     * is spellable by each seat. If either vendor enum/protocol roster ever
     * drops 'halfblock', this reddens and the shared verdict must move in
     * one deliberate change, not one seat at a time.
     */
    public function testThePinnedVerdictIsSharedByBothVocabularies(): void
    {
        self::assertSame(Mode::HalfBlock, Mode::tryFrom(RenderCapability::UNFORCED_MODE));
        self::assertSame(
            RenderCapability::UNFORCED_MODE,
            MosaicFactory::modeName(MosaicFactory::forMode(RenderCapability::UNFORCED_MODE)),
        );
    }

    /**
     * Source guard: neither default path may re-adopt the live probe.
     * `RendererFactory::autoMode` must stay absent from the two seats that
     * choose a render mode by default; the opt-in survey
     * (`src/Capabilities.php` via `Mosaic::auto()`) is the documented
     * exception and its presence here is the other half of the posture pin.
     */
    public function testTheLiveProbeStaysOffBothDefaultSeats(): void
    {
        foreach (['src/Screen/PlayerScreen.php', 'src/Media/MosaicFactory.php'] as $relative) {
            $source = self::repoFile($relative);
            self::assertStringNotContainsString(
                'autoMode(',
                $source,
                $relative . ' re-adopted the live capability probe — finding console-playback-049: '
                . 'the default seats answer from RenderCapability, never from the probe.',
            );
        }

        $capabilities = self::repoFile('src/Capabilities.php');
        self::assertStringContainsString(
            'Mosaic::auto()',
            $capabilities,
            'the opt-in doctor survey lost its live probe — the retired-from-defaults posture '
            . 'keeps the probe reachable behind the explicit --probe flag.',
        );
    }

    private static function repoFile(string $relative): string
    {
        $contents = @file_get_contents(dirname(__DIR__, 2) . '/' . $relative);
        if ($contents === false) {
            self::fail('cannot read repo file: ' . $relative);
        }

        return $contents;
    }
}
