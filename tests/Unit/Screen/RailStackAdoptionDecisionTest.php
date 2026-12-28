<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Unit\Screen;

use Phlix\Console\Screen\BrowseScreen;
use Phlix\Console\Screen\RailStack;
use Phlix\Console\Ui\CursorList;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use SugarCraft\Gallery\Rail;

/**
 * The adopt-or-keep ruling for RailStack vs the vendored sugar-gallery rail
 * [phlix-console-client__screens::S-screens-030, owner ruling `go`
 * RULINGS.tsv:233].
 *
 * The decision is KEEP, and this test is the pin that keeps it honest: the two
 * classes own DIFFERENT axes, so "adopt the vendored rail" is not a consumer-
 * side swap. {@see Rail} is one horizontal carousel — the cursor, scroll, card
 * window and paint of one rail's cards. {@see RailStack} owns the vertical
 * stack — which rail is focused, how many rails the panel shows, the poster
 * keep-window across rails, and the transitions that shrink or grow the set.
 * The ruling and its reasons live in .claude/rules/railstack-vs-vendored-rail.md;
 * these legs pin the facts that ruling was measured on, so a silent flip to
 * "adopt" (or a drift that forks the window laws) goes red here and reopens
 * the ruling rather than passing.
 *
 * Leg 1 pins the vendor's surface: Rail models one carousel and exposes no
 * stack law at all — there is nothing app-side to delegate the stack to.
 * Leg 2 pins RailStack's surface: the stack laws and the app geometry live
 * exactly once, here.
 * Leg 3 pins the delegation: the slide and overscan laws ARE CursorList's,
 * behaviourally and by source — RailStack must never re-inline the math the
 * S-screens-006/-034 cure single-sourced (the drift class it exists to stop).
 * Leg 4 pins the seam is not crossed the other way: RailStack carries no
 * vendored import, and the horizontal axis is already adopted in BrowseScreen
 * (it holds each rail as a Rail and drives left/right through moveCursor()).
 */
final class RailStackAdoptionDecisionTest extends TestCase
{
    /** Every stack-axis law the ruling keeps app-local. */
    private const STACK_LAWS = ['railsFit', 'railWidth', 'visibleRailCount', 'keepWindow', 'move', 'reanchorTo', 'clampTo', 'afterPrepend'];

    private static function src(string $class): string
    {
        $file = (new ReflectionClass($class))->getFileName();
        self::assertIsString($file, $class . ' source is readable');
        $source = file_get_contents($file);
        self::assertIsString($source);

        return $source;
    }

    /**
     * The body of one method, lifted from the source between its signature and
     * the next top-level `}` — the shape the source legs below scan.
     */
    private static function methodBody(string $class, string $method): string
    {
        $ref = new ReflectionMethod($class, $method);
        $lines = explode("\n", self::src($class));
        $body = [];
        $depth = 0;
        $seen = false;
        for ($i = $ref->getStartLine() - 1; $i < count($lines); $i++) {
            $body[] = $lines[$i];
            $depth += substr_count($lines[$i], '{') - substr_count($lines[$i], '}');
            $seen = $seen || str_contains($lines[$i], '{');
            if ($seen && $depth <= 0) {
                break;
            }
        }

        return implode("\n", $body);
    }

    public function testVendoredRailModelsOneCarouselNotAStack(): void
    {
        // The horizontal axis the vendor DOES own — BrowseScreen drives it.
        $methods = array_map(
            static fn (ReflectionMethod $m): string => $m->getName(),
            (new ReflectionClass(Rail::class))->getMethods(ReflectionMethod::IS_PUBLIC),
        );
        foreach (['moveCursor', 'cursorIndex', 'scrollIndex', 'perRow', 'focusedCard'] as $law) {
            self::assertContains($law, $methods, 'Rail owns the card window of one carousel: ' . $law);
        }

        // The vertical axis it does NOT: the vendor has no stack surface, so
        // adopting it for the stack would mean writing new vendor APIs — the
        // estate lane's named upstreaming follow-up, not this pipeline's.
        foreach (self::STACK_LAWS as $law) {
            self::assertNotContains($law, $methods, 'Rail must not grow stack-axis law ' . $law . ' — that axis is RailStack\'s under this ruling');
        }
    }

    public function testRailStackIsTheSingleOwnerOfTheStackAxis(): void
    {
        $methods = array_map(
            static fn (ReflectionMethod $m): string => $m->getName(),
            (new ReflectionClass(RailStack::class))->getMethods(ReflectionMethod::IS_PUBLIC),
        );
        foreach (self::STACK_LAWS as $law) {
            self::assertContains($law, $methods, 'RailStack owns the stack law: ' . $law);
        }

        // The app geometry the ruling cites: the sidebar budget is the screen's,
        // so the fit/collapse law cannot live in the vendor.
        self::assertSame(22, RailStack::SIDEBAR_WIDTH);
        self::assertSame(2, RailStack::SIDEBAR_GAP);
        self::assertSame(12, RailStack::RAIL_HEIGHT);
        self::assertSame(42, RailStack::RAILS_MIN_COLS, '22 + 2 + one card + the 4-cell Chrome border');
        self::assertFalse(RailStack::railsFit(41));
        self::assertTrue(RailStack::railsFit(42));
    }

    public function testStackWindowLawsDelegateToCursorListAndNeverRecopyTheMath(): void
    {
        // Behavioural identity: the rail window IS the list window.
        self::assertSame(
            CursorList::overscanWindow(10, 4, 3),
            RailStack::keepWindow(10, 4, 3),
            'keepWindow delegates to the shared overscan law',
        );
        self::assertSame(
            CursorList::slideTo(5, 0, 2),
            RailStack::start()->move(5, 8, 2)->scroll(),
            'move delegates to the shared slide law',
        );

        // Source identity: the delegation is a call, not a re-inline. The slide
        // and overscan arithmetic may exist once — in CursorList — or the
        // S-screens-006/-034 single-source cure silently forks again. The
        // refused strings use RailStack's own parameter names ($scroll,
        // $perScreen, $visibleCount), which is exactly how a re-inlined copy
        // would spell the math here.
        self::assertStringContainsString('CursorList::slideTo(', self::methodBody(RailStack::class, 'slide'));
        self::assertStringContainsString('CursorList::overscanWindow(', self::methodBody(RailStack::class, 'keepWindow'));
        $source = self::src(RailStack::class);
        foreach (['$scroll + $perScreen', '$cursor - $perScreen', '$scroll - $visibleCount', '$scroll + $visibleCount'] as $fork) {
            self::assertStringNotContainsString($fork, $source, 'window math must not be re-inlined app-side: ' . $fork);
        }
    }

    public function testTheSeamsDoNotCrossTheOtherWay(): void
    {
        // RailStack is vendor-blind: it composes app geometry (GridSweep,
        // Chrome, CursorList), never a vendored widget.
        self::assertStringNotContainsString('SugarCraft\Gallery', self::src(RailStack::class));

        // The horizontal axis is already adopted where it fits: BrowseScreen
        // holds each rail as a vendored Rail and drives the card cursor through
        // it, while the stack field stays a RailStack.
        $browse = self::src(BrowseScreen::class);
        self::assertStringContainsString('use SugarCraft\Gallery\Rail;', $browse);
        self::assertStringContainsString('->moveCursor($delta, $perRow)', $browse);
        self::assertStringContainsString('private RailStack $railStack;', $browse);
    }
}
