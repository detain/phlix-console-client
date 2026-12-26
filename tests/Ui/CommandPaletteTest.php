<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Ui;

use Phlix\Console\Msg\GoHomeMsg;
use Phlix\Console\Ui\CommandPalette;
use Phlix\Console\Ui\PaletteAction;
use PHPUnit\Framework\TestCase;
use SugarCraft\Core\Util\Ansi;

final class CommandPaletteTest extends TestCase
{
    /** @param list<string> $labels */
    private function paletteOf(array $labels, int $cols = 80, int $rows = 24): CommandPalette
    {
        $actions = array_map(static fn (string $l): PaletteAction => new PaletteAction($l, new GoHomeMsg()), $labels);

        return CommandPalette::open($actions, $cols, $rows);
    }

    public function testOpenListsEveryActionUnfiltered(): void
    {
        $p = $this->paletteOf(['Movies', 'Music', 'Books']);

        self::assertSame(['Movies', 'Music', 'Books'], $p->visibleLabels());
        self::assertSame('', $p->filterText());
    }

    public function testTypingFuzzyFiltersAndRanks(): void
    {
        $p = $this->paletteOf(['Movies', 'Music', 'Books']);

        // "Music" is the full subsequence of 'mus' so it ranks first; the matcher
        // is local-alignment, so a weaker partial (e.g. "Movies" via 'm') may
        // also appear lower down — what matters is the ranking.
        $typed = $p->type('m')->type('u')->type('s');

        self::assertSame('mus', $typed->filterText());
        self::assertSame('Music', $typed->visibleLabels()[0], 'the full subsequence ranks first');
    }

    public function testCursorStartsAtTheTopAndMovesDown(): void
    {
        $p = $this->paletteOf(['Apple', 'Banana', 'Cherry']);

        self::assertSame('Apple', $p->selectedAction()?->label);
        self::assertSame('Banana', $p->down()->selectedAction()?->label);
        self::assertSame('Apple', $p->down()->up()->selectedAction()?->label);
    }

    /**
     * [finding phlix-console-shell-029] Paging: PageDown/PageUp scroll one
     * painted page (winHeight-2 rows — the same law dims() uses), and Home/End
     * jump to the ends of the visible list. A 24-row terminal with 15 actions
     * paints a 12-row box (10 item rows), so one PageDown lands on row 11.
     */
    public function testPagingScrollsOnePaintedPage(): void
    {
        $labels = [];
        for ($i = 1; $i <= 15; $i++) {
            $labels[] = 'Act' . $i;
        }
        $p = $this->paletteOf($labels);

        self::assertSame('Act11', $p->pageDown()->selectedAction()?->label, 'one PageDown jumps the 10-row page');
        self::assertSame('Act1', $p->pageDown()->pageUp()->selectedAction()?->label, 'PageUp is the inverse');
        self::assertSame(
            'Act15',
            $p->pageDown()->pageDown()->selectedAction()?->label,
            'a page step past the end clamps to the last action, never overruns',
        );
        self::assertSame(
            'Act15',
            $p->pageDown()->pageDown()->pageDown()->selectedAction()?->label,
            'a third page press stays clamped at the end',
        );
    }

    public function testHomeAndEndJumpToEndsOfTheVisibleList(): void
    {
        $p = $this->paletteOf(['Apple', 'Banana', 'Cherry'])->down();

        self::assertSame('Cherry', $p->last()->selectedAction()?->label);
        self::assertSame('Apple', $p->last()->first()->selectedAction()?->label);
    }

    public function testHomeAndEndRespectTheTypedFilter(): void
    {
        // Typing 'music' ranks Music first while the weaker partial matches
        // stay in the list; the ends are the FILTERED list's ends, in rank
        // order (measured: Music, Movies, Books).
        $p = $this->paletteOf(['Movies', 'Music', 'Books'])->type('music');

        self::assertSame('Books', $p->last()->selectedAction()?->label, 'End jumps to the filtered list tail');
        self::assertSame('Music', $p->last()->first()->selectedAction()?->label, 'Home jumps to its head');
    }

    public function testSelectedActionMapsBackAfterReranking(): void
    {
        $p = $this->paletteOf(['Apple', 'Banana', 'Cherry']);

        // 'cher' ranks Cherry to the top; the selected action is still Cherry's.
        $action = $p->type('c')->type('h')->type('e')->type('r')->selectedAction();

        self::assertSame('Cherry', $action?->label);
        self::assertInstanceOf(GoHomeMsg::class, $action?->msg);
    }

    public function testSelectedActionIsNullWhenNothingMatches(): void
    {
        $p = $this->paletteOf(['Movies', 'Books']);

        $typed = $p->type('z')->type('z')->type('z');

        self::assertSame([], $typed->visibleLabels());
        self::assertNull($typed->selectedAction());
    }

    public function testWithActionsPreservesTheTypedQuery(): void
    {
        $p = $this->paletteOf(['Movies', 'Music'])->type('m')->type('u');
        self::assertSame('Music', $p->visibleLabels()[0]);

        $augmented = $p->withActions([
            new PaletteAction('Movies', new GoHomeMsg()),
            new PaletteAction('Music', new GoHomeMsg()),
            new PaletteAction('Musicals', new GoHomeMsg()),
        ]);

        self::assertSame('mu', $augmented->filterText(), 'the query survives the action swap');
        self::assertContains('Musicals', $augmented->visibleLabels());
    }

    public function testBackspaceRemovesTheLastRune(): void
    {
        $p = $this->paletteOf(['Movies', 'Music'])->type('m')->type('u');

        self::assertSame('m', $p->backspace()->filterText());
    }

    public function testResizedToKeepsTheFilterState(): void
    {
        $p = $this->paletteOf(['Movies', 'Music'])->type('mu');

        $resized = $p->resizedTo(120, 40);

        self::assertSame('mu', $resized->filterText());
        self::assertSame('Music', $resized->visibleLabels()[0]);
    }

    public function testRenderCompositesTheBoxAndDimsTheBackground(): void
    {
        $p = $this->paletteOf(['Movies', 'Music', 'Books']);
        $bg = implode("\n", array_fill(0, 24, str_repeat('.', 80)));

        $out = $p->render($bg);

        self::assertStringContainsString('Movies', $out, 'the box content survives compositing');
        // sugar-overlay dims the backdrop using truecolor (38;2;R;G;B) rather than \e[2m
        self::assertStringContainsString("\e[38;2;153;153;153m", $out, 'sugar-overlay dims the backdrop');
        self::assertSame(24, substr_count($out, "\n") + 1, 'the frame keeps its line count');
        // Nothing typed yet → no per-character match highlight.
        self::assertStringNotContainsString("\e[1m", $out, 'no highlight until the user types');
    }

    public function testRenderHighlightsTheTypedMatchOverADimmedBackdrop(): void
    {
        $p = $this->paletteOf(['Movies', 'Music', 'Books'])->type('m')->type('u')->type('s');
        $bg = implode("\n", array_fill(0, 24, str_repeat('.', 80)));

        $out = $p->render($bg);

        // The fuzzy-matched runes of 'Music' are bold-highlighted and survive
        // compositing now that QuickPick.view() + sugar-overlay composite() are ANSI-aware.
        self::assertStringContainsString("\e[1m", $out, 'the matched runes are highlighted (bold)');
        // The bright box still pops over a dimmed backdrop (truecolor dim, not \e[2m).
        self::assertStringContainsString("\e[38;2;153;153;153m", $out, 'the backdrop is dimmed');
        // The action is shown — its visible text ('Music') survives even though the
        // match highlight splits the raw bytes (e.g. "\e[1mMus\e[0mic").
        $visible = Ansi::strip($out);
        self::assertStringContainsString('Music', $visible, 'the matched action is shown');
        self::assertSame(24, substr_count($out, "\n") + 1, 'the frame keeps its line count');
    }
}
