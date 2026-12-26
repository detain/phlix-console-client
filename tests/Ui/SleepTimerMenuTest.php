<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Ui;

use Phlix\Console\Ui\SleepTimerMenu;
use Phlix\Console\Ui\Theme;
use PHPUnit\Framework\TestCase;

/**
 * [phlix-console-shell-018] Unit legs for the in-player sleep-timer picker.
 *
 * The preset table (15/30/45/60/90/120 minutes + Cancel edge) is pinned once
 * as rendered literals — breaking a preset reddens exactly that leg — while
 * the cursor law (clone-mutate, clamps at both ends, Cancel mapping to no
 * preset) and the box compositing (header, single highlighted row, resize
 * refit) ride the public accessors.
 */
final class SleepTimerMenuTest extends TestCase
{
    private function background(int $cols, int $rows): string
    {
        return implode("\n", array_fill(0, $rows, str_repeat('x', $cols)));
    }

    public function testOpenPlacesTheCursorOnTheRequestedPreset(): void
    {
        $menu = SleepTimerMenu::open(2, 80, 24);

        self::assertSame(2, $menu->cursor());
        self::assertSame(2, $menu->selectedPresetIndex());
        self::assertFalse($menu->isCancel());
    }

    public function testTheFullPresetTableWalksSixDurationsThenTheCancelEdge(): void
    {
        $menu = SleepTimerMenu::open(0, 80, 24);

        // Down through the whole table: cursor i is preset i for the six
        // durations, and the seventh row is the Cancel edge.
        for ($i = 0; $i <= 5; $i++) {
            self::assertSame($i, $menu->cursor());
            self::assertSame($i, $menu->selectedPresetIndex());
            self::assertFalse($menu->isCancel());
            $menu = $menu->down();
        }

        self::assertSame(6, $menu->cursor());
        self::assertTrue($menu->isCancel());
        self::assertSame(-1, $menu->selectedPresetIndex(), 'Cancel maps to no preset');
    }

    public function testCursorClampsAtBothEndsOfTheTable(): void
    {
        $top = SleepTimerMenu::open(0, 80, 24);
        self::assertSame(0, $top->up()->cursor(), 'up from the first preset stays put');

        $bottom = SleepTimerMenu::open(6, 80, 24);
        $past = $bottom->down();
        self::assertSame(6, $past->cursor(), 'down past Cancel stays at the edge');
        self::assertTrue($past->isCancel());
    }

    public function testUpWalksBackOffTheCancelEdgeIntoTheTable(): void
    {
        $menu = SleepTimerMenu::open(6, 80, 24);

        $walked = $menu->up()->up()->up()->up()->up()->up();

        self::assertSame(0, $walked->cursor());
        self::assertSame(0, $walked->selectedPresetIndex());
        self::assertFalse($walked->isCancel());
    }

    public function testNavigationIsImmutable(): void
    {
        $menu = SleepTimerMenu::open(1, 80, 24);
        $moved = $menu->down();

        self::assertNotSame($menu, $moved, 'clone-mutate: navigation returns a new menu');
        self::assertSame(1, $menu->cursor(), 'the original keeps its cursor');
        self::assertSame(2, $moved->cursor());
    }

    public function testRenderDrawsTheSixPresetsInTableOrder(): void
    {
        $out = SleepTimerMenu::open(0, 80, 24)->render($this->background(80, 24));

        $at = -1;
        foreach (['15 minutes', '30 minutes', '45 minutes', '60 minutes', '90 minutes', '120 minutes'] as $label) {
            $found = strpos($out, $label, $at + 1);
            self::assertIsInt($found, "'{$label}' is on the table");
            self::assertGreaterThan($at, $found, "'{$label}' follows its predecessor");
            $at = $found;
        }
    }

    public function testRenderCentresTheBorderedBoxUnderItsHeader(): void
    {
        $out = SleepTimerMenu::open(3, 80, 24)->render($this->background(80, 24));

        self::assertStringContainsString('Sleep Timer', $out, 'the box carries its header');
        // [console-once-017 r1] the box border is arm-aware now, so the pin
        // reads the arm's own top-left rune rather than a hard-coded ╭.
        self::assertStringContainsString(Theme::frameBorder()->topLeft, $out, 'the box is bordered');
    }

    public function testRenderHighlightsExactlyTheCursorRow(): void
    {
        $out = SleepTimerMenu::open(4, 80, 24)->render($this->background(80, 24));

        $highlighted = array_values(array_filter(
            explode("\n", $out),
            static fn (string $line): bool => str_contains($line, "\033[1;7m"),
        ));

        self::assertCount(1, $highlighted, 'exactly one row carries the reverse+bold highlight');
        self::assertStringContainsString('▶ ', $highlighted[0], 'the cursor row is the highlighted row');
    }

    public function testResizedToPreservesTheCursorAndRefitsTheBox(): void
    {
        $menu = SleepTimerMenu::open(5, 80, 24);

        $resized = $menu->resizedTo(30, 12);

        self::assertSame(5, $resized->cursor(), 'the resize keeps the selected preset');
        self::assertSame(5, $resized->selectedPresetIndex());

        $out = $resized->render($this->background(30, 12));
        self::assertStringContainsString("\033[1;7m", $out, 'the highlighted row still draws in the narrower box');
    }
}
