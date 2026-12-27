<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Media;

use SugarCraft\Video\Render\Mode;

/**
 * The app's ONE terminal-capability answer [finding console-playback-049,
 * S-playback-041].
 *
 * Before this class the two render seats could disagree on the same host:
 * the poster path ({@see MosaicFactory::forMode()}) refuses to probe at all
 * and defaults to the universal half-block cell renderer, while the video
 * path (`PlayerScreen::productionFactory()`) fell back to
 * {@see \SugarCraft\Video\Render\RendererFactory::autoMode()} — the SAME
 * vendored probe the poster side retired. [review console__qa CONSOLIDATED
 * M17] documents why that probe is refused on every default path: it
 * misdetects on tmux/generic terms (the spike buried users under ~90k
 * malformed lines per invocation), so an auto-detected flourish is not paid
 * for with a wrong answer. The live probe stays reachable where it is
 * honest: the explicit `--mode=sixel`-style picks, and the opt-in
 * `phlix doctor --probe` survey in {@see \Phlix\Console\Capabilities}.
 *
 * The decision itself is the {@see self::UNFORCED_MODE} constant: one value
 * both seats read. {@see MosaicFactory::forMode()} maps null/'auto' onto it
 * for the poster mosaic; {@see self::videoMode()} maps it (and every token
 * outside the video vocabulary) onto the matching sugar-video {@see Mode}
 * for the player.
 */
final class RenderCapability
{
    /**
     * The unforced verdict: the universal half-block cell renderer, chosen
     * without touching the terminal. It is a sugar-image protocol name AND a
     * sugar-video Mode value, so both seats key on this one string.
     */
    public const UNFORCED_MODE = 'halfblock';

    /**
     * The video player's rung for a given render protocol — the shared
     * resolution `PlayerScreen::productionFactory()` opens with.
     *
     * Every protocol {@see MosaicFactory} can hand out that names a video
     * rung ('halfblock', 'quarterblock', 'ascii', 'ansi256', 'truecolor',
     * 'sixel', 'kitty', 'iterm2') maps to its matching {@see Mode}, so the
     * reel mirrors the poster grid the app is already rendering. `null`,
     * `'auto'` and every token with no video rung (the poster-only 'chafa'
     * and 'symbols' backends, the 'half'/'ansi'/'quarter' aliases, an
     * unknown name) answer {@see self::UNFORCED_MODE} — never the retired
     * live probe. An explicit graphics pick is still honoured; whether the
     * seat can actually receive it is the vendor renderer door's verdict at
     * open time, not this resolution's.
     */
    public static function videoMode(?string $mode): Mode
    {
        return ($mode !== null ? Mode::tryFrom($mode) : null) ?? Mode::from(self::UNFORCED_MODE);
    }

    /**
     * Static-only decision point; the class carries no instances.
     */
    private function __construct()
    {
    }
}
