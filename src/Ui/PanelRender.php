<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Ui;

use SugarCraft\Panels\Node;
use SugarCraft\Panels\SugarPanels;

/**
 * The one door through which this app turns a sugar-panels layout into text.
 *
 * Recent sugar-panels releases prefix EVERY rendered frame with an absolute
 * cursor-home (CUP, `ESC[H`) so a diff-replaying host always paints from the
 * origin. This app never replays panel frames: every call site renders a fresh
 * {@see SugarPanels} once and treats the result as plain layout TEXT — a screen
 * body handed to the runtime, or a modal box spliced/grafted into another
 * frame line by line. A leading CUP inside that text would land mid-composite
 * (corrupting the line splice and the width maths) and breaks the
 * monochrome-Nocturne "zero escape" identity. The home prefix is therefore
 * dropped here, once; a frame that carries no prefix passes through untouched.
 */
final class PanelRender
{
    /**
     * The leading cursor-home a host may prefix a frame with: the bare
     * `ESC[H` this app's sugar-panels producer emits, and its
     * parameterised CUP spelling `ESC[<row>;<col>H` — both are the same
     * move to origin, and [review console-shell-035] the strip is a belt,
     * so neither may slip past into the composite.
     */
    private const HOME_PATTERN = '/^\x1b\[[0-9;]*H/';

    /** Render a layout tree to plain frame text (no leading cursor-home). */
    public static function render(Node $root, int $width, int $height): string
    {
        return self::plain(SugarPanels::new()->render($root, $width, $height));
    }

    /**
     * Drop one leading cursor-home from an already-rendered panels frame.
     * The anchored pattern removes the bare `ESC[H` byte-exactly, exactly
     * as the literal-prefix strip did — the internal producer's removal
     * law is unchanged; only the belt got wider.
     */
    public static function plain(string $frame): string
    {
        return (string) preg_replace(self::HOME_PATTERN, '', $frame, 1);
    }
}
