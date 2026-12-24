<?php

/**
 * Pins for the S-shell-036 home-strip belt: PanelRender::plain() drops one
 * leading cursor-home from a rendered panels frame. The internal producer
 * emits the bare `ESC[H` and its removal stays byte-exact; the pattern also
 * catches the parameterised CSI-H spelling (`ESC[<row>;<col>H`, CUP to
 * origin) so a host that ever prefixes that form cannot leak a mid-composite
 * home into the line splice [review console-shell-035].
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Unit\Ui;

use Phlix\Console\Ui\PanelRender;
use PHPUnit\Framework\TestCase;

final class PanelRenderTest extends TestCase
{
    public function testTheBareHomePrefixIsStrippedByteExactly(): void
    {
        // The producer's own spelling: removal is the literal length, and
        // the body comes through untouched.
        self::assertSame("row one\nrow two", PanelRender::plain("\x1b[Hrow one\nrow two"));
    }

    public function testAFrameWithNoHomePrefixPassesThroughUntouched(): void
    {
        $frame = "  Top Users\n    Ada — 12 plays";

        self::assertSame($frame, PanelRender::plain($frame));
    }

    public function testTheParameterisedHomeIsStrippedToo(): void
    {
        // CUP to origin is the same move as bare home; either parameter
        // shape (1;1, single, empty-run) must not slip the belt.
        self::assertSame('body', PanelRender::plain("\x1b[1;1Hbody"));
        self::assertSame('body', PanelRender::plain("\x1b[4;20Hbody"));
        self::assertSame('body', PanelRender::plain("\x1b[Hbody"));
    }

    public function testOnlyTheLeadingHomeIsDroppedAndOnlyOnce(): void
    {
        // The strip is a prefix rule, not a scrub: a home that appears
        // after the first byte is the frame's own content and stays.
        self::assertSame("a\x1b[Hb\x1b[H", PanelRender::plain("a\x1b[Hb\x1b[H"));
        // Stacked homes lose exactly the leading one — limit 1, the same
        // behavior the old literal strip had on the producer's spelling.
        self::assertSame("\x1b[Hbody", PanelRender::plain("\x1b[H\x1b[Hbody"));
    }

    public function testOtherCsiSequencesAreNeverMistakenForHome(): void
    {
        // The pattern is anchored and terminates on H only: a clear-screen
        // or an SGR at the head is content the caller must keep.
        self::assertSame("\x1b[2Jbody", PanelRender::plain("\x1b[2Jbody"));
        self::assertSame("\x1b[1mbold\x1b[0m", PanelRender::plain("\x1b[1mbold\x1b[0m"));
        self::assertSame('x', PanelRender::plain("\x1b[;Hx"), 'an empty-parameter H is still a home form');
    }
}
