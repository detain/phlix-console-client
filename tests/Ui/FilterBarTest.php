<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Ui;

use Phlix\Console\Ui\FilterBar;
use PHPUnit\Framework\TestCase;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;

final class FilterBarTest extends TestCase
{
    private function char(string $rune): KeyMsg
    {
        return new KeyMsg(KeyType::Char, $rune);
    }

    public function testNewIsEmptyAndSearchFocused(): void
    {
        $bar = FilterBar::new();

        self::assertSame('', $bar->search);
        self::assertNull($bar->sort);
        self::assertNull($bar->order);
        self::assertSame(0, $bar->active);
        self::assertFalse($bar->isActive());
    }

    public function testTypingAppendsToSearch(): void
    {
        $bar = FilterBar::new()->handleKey($this->char('m'))->handleKey($this->char('a'));

        self::assertSame('ma', $bar->search);
        self::assertTrue($bar->isActive());
    }

    /**
     * [review console__tuispec, M-CONSOLE-65] modifier combos are commands,
     * not text — neither ctrl/alt+Char nor ctrl/alt+Space appends.
     */
    public function testModifierTypedCharactersDoNotAppendToSearch(): void
    {
        $bar = FilterBar::new()
            ->handleKey(new KeyMsg(KeyType::Char, 'm', ctrl: true))
            ->handleKey(new KeyMsg(KeyType::Char, 'a', alt: true))
            ->handleKey(new KeyMsg(KeyType::Space, '', alt: false, ctrl: true));

        self::assertSame('', $bar->search);
        self::assertFalse($bar->isActive());
    }

    public function testSpaceAndBackspaceEditSearch(): void
    {
        $bar = FilterBar::new()
            ->handleKey($this->char('a'))
            ->handleKey(new KeyMsg(KeyType::Space))
            ->handleKey($this->char('b'));
        self::assertSame('a b', $bar->search);

        $bar = $bar->handleKey(new KeyMsg(KeyType::Backspace));
        self::assertSame('a ', $bar->search);

        // Backspace on empty is a no-op (same instance).
        $empty = FilterBar::new();
        self::assertSame($empty, $empty->handleKey(new KeyMsg(KeyType::Backspace)));
    }

    /**
     * [review console__shell-035] The backspace cut pins its encoding: under a
     * legacy single-byte mbstring.internal_encoding (some distros ship one for
     * CLI), a bare mb_substr slices one BYTE off the composed e-acute and
     * orphans its lead byte mid-word. The explicit 'UTF-8' argument keeps this
     * surface and the SyncPlayModal sibling on one codepoint law whatever the
     * host's mbstring default says.
     */
    public function testBackspaceCutsCodepointsRegardlessOfMbstringInternalEncoding(): void
    {
        $bar = FilterBar::new()
            ->handleKey($this->char('c'))
            ->handleKey($this->char('a'))
            ->handleKey($this->char('f'))
            ->handleKey($this->char("\u{00E9}"));
        self::assertSame("caf\u{00E9}", $bar->search);

        $previous = mb_internal_encoding();
        mb_internal_encoding('ISO-8859-1');
        try {
            $bar = $bar->handleKey(new KeyMsg(KeyType::Backspace));
        } finally {
            mb_internal_encoding($previous);
        }

        self::assertSame('caf', $bar->search);
        self::assertTrue(mb_check_encoding($bar->search, 'UTF-8'), 'no partial sequence survives');
    }

    public function testNextAndPrevCycleControls(): void
    {
        $bar = FilterBar::new();

        self::assertSame(1, $bar->next()->active);
        self::assertSame(2, $bar->next()->next()->active);
        self::assertSame(0, $bar->next()->next()->next()->active, 'wraps back to search without facets (3-cycle)');
        self::assertSame(2, $bar->prev()->active, 'prev from search wraps to order');
    }

    public function testGenreJoinsTheCycleOnlyWithFacets(): void
    {
        $bar = FilterBar::new()->withGenres(['Drama', 'Comedy']);

        $order = $bar->next()->next();
        self::assertSame(2, $order->active);

        $genre = $order->next();
        self::assertSame(3, $genre->active, 'with facets the cycle reaches a 4th control');
        self::assertSame(0, $genre->next()->active, 'and wraps back to search');
        $prev = FilterBar::new()->withGenres(['Drama'])->prev();
        self::assertSame(3, $prev->active, 'with facets, prev from search wraps to genre');

        // Facet-less bars keep the original 3-control cycle.
        self::assertSame(0, $bar->withGenres([])->next()->next()->next()->active);
    }

    public function testGenreArrowsMoveCursorWithWrap(): void
    {
        $bar = FilterBar::new()->withGenres(['Drama', 'Comedy', 'Sci-Fi'])->next()->next()->next();
        self::assertSame(3, $bar->active, 'focused GENRE');
        self::assertSame(0, $bar->genreCursorIndex());

        self::assertSame(1, $bar->handleKey(new KeyMsg(KeyType::Right))->genreCursorIndex());
        $doubleRight = $bar->handleKey(new KeyMsg(KeyType::Right))->handleKey(new KeyMsg(KeyType::Right));
        self::assertSame(2, $doubleRight->genreCursorIndex());
        $wrapped = $bar->handleKey(new KeyMsg(KeyType::Left));
        self::assertSame(2, $wrapped->genreCursorIndex(), 'left from chip 0 wraps to the last chip');
        self::assertSame(0, $bar->genreCursorIndex(), 'the bar stays immutable');
    }

    public function testGenreSpaceTogglesChipUnderCursor(): void
    {
        $bar = FilterBar::new()->withGenres(['Drama', 'Comedy'])->next()->next()->next();

        $selected = $bar->handleKey(new KeyMsg(KeyType::Space));
        self::assertSame(['Drama'], $selected->genres);
        self::assertSame(0, $selected->genreCursorIndex(), 'toggling keeps the cursor');
        self::assertTrue($selected->isActive());

        $doubled = $selected->handleKey(new KeyMsg(KeyType::Right))->handleKey(new KeyMsg(KeyType::Enter));
        self::assertSame(['Drama', 'Comedy'], $doubled->genres, 'Enter toggles too; selection accumulates');

        $removed = $doubled->handleKey(new KeyMsg(KeyType::Left))->handleKey(new KeyMsg(KeyType::Space));
        self::assertSame(['Comedy'], $removed->genres, 'space on a selected chip deselects it');

        // Unreachable keys are no-ops on the genre control.
        self::assertSame($bar, $bar->handleKey($this->char('x')));
    }

    public function testWithGenresClampsCursorAndFocus(): void
    {
        $focused = FilterBar::new()->withGenres(['A', 'B', 'C'])
            ->next()->next()->next()
            ->handleKey(new KeyMsg(KeyType::Right))->handleKey(new KeyMsg(KeyType::Right));
        self::assertSame(3, $focused->active);
        self::assertSame(2, $focused->genreCursorIndex());

        $shrunk = $focused->withGenres(['A']);
        self::assertSame(0, $shrunk->genreCursorIndex(), 'cursor clamps to the surviving list');

        $emptied = $focused->withGenres([]);
        self::assertSame(0, $emptied->active, 'focus falls back to search when the control disappears');
        self::assertSame(0, $emptied->genreCursorIndex());
    }

    public function testRenderShowsLabeledGenreChips(): void
    {
        $rendered = FilterBar::new()->withGenres(['Drama', 'Comedy'])->render();

        self::assertStringContainsString('Genres:', $rendered);
        self::assertStringContainsString('[Drama]', $rendered);
        self::assertStringContainsString('[Comedy]', $rendered);
        self::assertStringNotContainsString('Genres:', FilterBar::new()->render(), 'no facet section without data');
    }

    public function testSortControlCyclesFields(): void
    {
        $bar = FilterBar::new()->next(); // focus Sort

        $right = $bar->handleKey(new KeyMsg(KeyType::Right));
        self::assertSame('year', $right->sort, 'name → year');

        $left = $bar->handleKey(new KeyMsg(KeyType::Left));
        self::assertSame('artist', $left->sort, 'name → (wrap) artist');
    }

    public function testOrderControlToggles(): void
    {
        $bar = FilterBar::new()->next()->next(); // focus Order

        $desc = $bar->handleKey(new KeyMsg(KeyType::Right));
        self::assertSame('desc', $desc->order);
        self::assertSame('asc', $desc->handleKey(new KeyMsg(KeyType::Space))->order);
    }

    public function testControlsIgnoreIrrelevantKeys(): void
    {
        // Sort control ignores a typed letter; search control ignores arrows —
        // each returns the same instance (a no-op).
        $sortBar = FilterBar::new()->next();
        self::assertSame($sortBar, $sortBar->handleKey($this->char('x')));

        $searchBar = FilterBar::new();
        self::assertSame($searchBar, $searchBar->handleKey(new KeyMsg(KeyType::Right)));
    }

    public function testRenderHighlightsTheActiveControl(): void
    {
        $searchFocused = FilterBar::new()->render();
        $sortFocused = FilterBar::new()->next()->render();

        self::assertStringContainsString('Search:', $searchFocused);
        self::assertStringContainsString('Sort: name', $searchFocused);
        self::assertStringContainsString('Order: asc', $searchFocused);
        self::assertStringContainsString("\033[", $searchFocused, 'the active control is styled');
        self::assertNotSame($searchFocused, $sortFocused, 'moving focus changes the highlight');
    }

    /**
     * [review console__copywriter, CU-010] the sort field and the order ride
     * their own catalog keys: under ja the enum names and raw 'desc' must
     * never reach the screen — one press on order used to replace the
     * translated '昇順' with the untranslated wire value 'desc'.
     */
    public function testTheSortFieldAndOrderSpeakTheActiveLocale(): void
    {
        $bar = new FilterBar(sort: 'date_added', order: 'desc');

        \SugarCraft\Core\I18n\T::setLocale('ja');

        try {
            $rendered = $bar->render();
        } finally {
            \SugarCraft\Core\I18n\T::setLocale('en');
        }

        self::assertStringContainsString('追加日', $rendered, 'the sort field is the translated label');
        self::assertStringNotContainsString('date_added', $rendered, 'the wire enum never renders');
        self::assertStringContainsString('降順', $rendered, 'the order label survives the toggle (the dead key is live)');
        self::assertStringNotContainsString('desc', $rendered, 'the raw order value never renders');
    }

    public function testTheEnglishSortFieldStillRendersTheFamilyWords(): void
    {
        $bar = new FilterBar(sort: 'runtime');

        self::assertStringContainsString('Sort: runtime', $bar->render(), 'en keeps the familiar lowercase field words');
    }
}
