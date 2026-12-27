<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Ui;

use Phlix\Console\I18n\Lang;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Width;
use SugarCraft\Style\Style;

/**
 * The library filter/sort controls, shown as one row in "filter mode": a search
 * box, a sort field, a sort order, and selectable genre chips. Immutable; the
 * owning screen reads the resulting {@see search}/{@see sort}/{@see order}/
 * {@see genres} into a MediaQuery. Tab cycles the focused control (the screen
 * calls {@see next()}/{@see prev()}); per-control editing goes through
 * {@see handleKey()}.
 *
 * The GENRE control joins the cycle only once facet data arrives from the
 * server — chips the user cannot reach are dead affordances, so the facet
 * list is tabbable whenever it is non-empty (←/→ move the chip cursor,
 * Space/Enter toggles the chip under it).
 *
 * `sort`/`order` are null until touched (the server defaults to name-ascending);
 * once edited they hold an explicit value.
 */
final readonly class FilterBar
{
    /** @var list<string> */
    public const SORTS = ['name', 'year', 'rating', 'date_added', 'runtime', 'genre', 'artist'];

    private const SEARCH = 0;
    private const SORT = 1;
    private const ORDER = 2;
    private const GENRE = 3;

    /** Controls present even without facet data (SEARCH, SORT, ORDER). */
    private const CORE_CONTROLS = 3;

    /**
     * @param list<string> $genres        Selected genre filters
     * @param list<string> $availableGenres Available genre facets from the server
     * @param int          $genreCursor   Index of the highlighted chip while the GENRE control is focused
     */
    public function __construct(
        public string $search = '',
        public ?string $sort = null,
        public ?string $order = null,
        public int $active = self::SEARCH,
        public array $genres = [],
        public array $availableGenres = [],
        public int $genreCursor = 0,
    ) {
    }

    public static function new(): self
    {
        return new self();
    }

    /**
     * Create a bar with available genre facets from the server.
     *
     * @param list<string> $availableGenres
     */
    public function withGenres(array $availableGenres): self
    {
        $cursor = $availableGenres === [] ? 0 : min($this->genreCursor, count($availableGenres) - 1);

        // Facets vanished between polls: never strand focus on a control
        // that is no longer part of the cycle.
        $active = $availableGenres === [] && $this->active === self::GENRE ? self::SEARCH : $this->active;

        return new self(
            $this->search,
            $this->sort,
            $this->order,
            $active,
            $this->genres,
            $availableGenres,
            $cursor,
        );
    }

    public function focusSearch(): self
    {
        return new self(
            $this->search,
            $this->sort,
            $this->order,
            self::SEARCH,
            $this->genres,
            $this->availableGenres,
            $this->genreCursor,
        );
    }

    public function next(): self
    {
        return new self(
            $this->search,
            $this->sort,
            $this->order,
            ($this->active + 1) % $this->cycleSize(),
            $this->genres,
            $this->availableGenres,
            $this->genreCursor,
        );
    }

    public function prev(): self
    {
        return new self(
            $this->search,
            $this->sort,
            $this->order,
            ($this->active - 1 + $this->cycleSize()) % $this->cycleSize(),
            $this->genres,
            $this->availableGenres,
            $this->genreCursor,
        );
    }

    /** Whether any filter/sort/facet is set (vs the default name-ascending unfiltered view). */
    public function isActive(): bool
    {
        return $this->search !== '' || $this->sort !== null || $this->order !== null || $this->genres !== [];
    }

    /** Apply a key to the focused control, returning the updated bar (or self). */
    public function handleKey(KeyMsg $msg): self
    {
        return match ($this->active) {
            self::SEARCH => $this->editSearch($msg),
            self::SORT => $this->editSort($msg),
            self::ORDER => $this->editOrder($msg),
            self::GENRE => $this->editGenres($msg),
            default => $this,
        };
    }

    /**
     * Toggle a genre facet by name. If already selected, remove it; otherwise add it.
     */
    public function toggleGenre(string $genre): self
    {
        return $this->toggled($genre);
    }

    /** @return int Controls in the Tab cycle: 3, plus GENRE while facets exist. */
    public function cycleSize(): int
    {
        return $this->availableGenres === [] ? self::CORE_CONTROLS : self::CORE_CONTROLS + 1;
    }

    /** Index of the highlighted genre chip. */
    public function genreCursorIndex(): int
    {
        return $this->genreCursor;
    }

    private function editSearch(KeyMsg $msg): self
    {
        if ($msg->type === KeyType::Backspace) {
            if ($this->search === '') {
                return $this;
            }

            return new self(
                // Codepoint cut with the encoding pinned [review console__shell-035]:
                // bare mb_substr follows mbstring.internal_encoding, so a host set
                // to a legacy single-byte codepage would slice UTF-8 searches into
                // mojibake tails. SyncPlayModal::backspace() already spells it out.
                mb_substr($this->search, 0, -1, 'UTF-8'),
                $this->sort,
                $this->order,
                $this->active,
                $this->genres,
                $this->availableGenres,
                $this->genreCursor,
            );
        }
        if ($msg->type === KeyType::Space && !$msg->ctrl && !$msg->alt) {
            return new self(
                $this->search . ' ',
                $this->sort,
                $this->order,
                $this->active,
                $this->genres,
                $this->availableGenres,
                $this->genreCursor,
            );
        }
        // Modifier-free typing only [review console__tuispec, M-CONSOLE-65]:
        // ctrl/alt combos carry commands, not text.
        if ($msg->type === KeyType::Char && $msg->rune !== '' && !$msg->ctrl && !$msg->alt) {
            return new self(
                $this->search . $msg->rune,
                $this->sort,
                $this->order,
                $this->active,
                $this->genres,
                $this->availableGenres,
                $this->genreCursor,
            );
        }

        return $this;
    }

    private function editSort(KeyMsg $msg): self
    {
        $delta = match ($msg->type) {
            KeyType::Right => 1,
            KeyType::Left => -1,
            default => 0,
        };
        if ($delta === 0) {
            return $this;
        }

        $current = array_search($this->sort ?? 'name', self::SORTS, true);
        $index = (($current === false ? 0 : $current) + $delta + count(self::SORTS)) % count(self::SORTS);

        return new self(
            $this->search,
            self::SORTS[$index],
            $this->order,
            $this->active,
            $this->genres,
            $this->availableGenres,
            $this->genreCursor,
        );
    }

    private function editOrder(KeyMsg $msg): self
    {
        if (!in_array($msg->type, [KeyType::Left, KeyType::Right, KeyType::Space, KeyType::Enter], true)) {
            return $this;
        }

        $next = ($this->order ?? 'asc') === 'asc' ? 'desc' : 'asc';

        return new self(
            $this->search,
            $this->sort,
            $next,
            $this->active,
            $this->genres,
            $this->availableGenres,
            $this->genreCursor,
        );
    }

    private function editGenres(KeyMsg $msg): self
    {
        if ($this->availableGenres === []) {
            return $this;
        }

        $count = count($this->availableGenres);

        if ($msg->type === KeyType::Right) {
            return $this->cursor(($this->genreCursor + 1) % $count);
        }
        if ($msg->type === KeyType::Left) {
            return $this->cursor(($this->genreCursor - 1 + $count) % $count);
        }
        if (in_array($msg->type, [KeyType::Space, KeyType::Enter], true)) {
            return $this->toggled($this->availableGenres[$this->genreCursor]);
        }

        return $this;
    }

    private function cursor(int $genreCursor): self
    {
        return new self(
            $this->search,
            $this->sort,
            $this->order,
            $this->active,
            $this->genres,
            $this->availableGenres,
            $genreCursor,
        );
    }

    private function toggled(string $genre): self
    {
        $genres = in_array($genre, $this->genres, true)
            ? array_values(array_filter($this->genres, static fn (string $g): bool => $g !== $genre))
            : [...$this->genres, $genre];

        return new self(
            $this->search,
            $this->sort,
            $this->order,
            $this->active,
            $genres,
            $this->availableGenres,
            $this->genreCursor,
        );
    }

    /**
     * Draw the bar. Pass the terminal width to budget the genre chip strip;
     * a zero (unknown-width) caller keeps the legacy unbounded row.
     */
    public function render(int $cols = 0): string
    {
        $search = $this->search === '' ? Lang::t('filter.search_placeholder') : $this->search;

        $base = $this->segment(self::SEARCH, Lang::t('filter.search_label') . $search)
            // The sort field and order ship through their own catalog keys
            // [review console__copywriter, CU-010]: the enum names ('name',
            // 'asc') are WIRE values, not display text — one press on order
            // used to replace the translated label with a raw 'desc'.
            . '    ' . $this->segment(self::SORT, Lang::t('filter.sort_label') . Lang::t('filter.sort_' . ($this->sort ?? self::SORTS[0])))
            . '    ' . $this->segment(self::ORDER, Lang::t('filter.order_label') . Lang::t('filter.order_' . ($this->order ?? 'asc')));

        if ($this->availableGenres === []) {
            return $base;
        }

        $prefix = $base . '    ' . $this->segment(self::GENRE, Lang::t('filter.genre_label'));
        $count = count($this->availableGenres);

        if ($cols <= 0) {
            // Unbounded legacy path: the whole strip, exactly as the bar drew before 013.
            return $prefix . $this->chipStrip(0, $count);
        }

        // [phlix-console-shell-013] Two-cell margin keeps the wrapped line off
        // the edge; when even the fixed labels eat the screen the chips yield
        // entirely, so the strip can never be the reason the bar overflows.
        $budget = $cols - 2 - Width::string(Ansi::strip($prefix));
        if ($budget <= 0) {
            return $prefix;
        }

        [$from, $to] = $this->windowRange($budget);

        return $prefix . $this->chipStrip($from, $to, $budget);
    }

    /**
     * Widest cursor-centered chip window the budget can pay for.
     *
     * Window contents grow monotonically with the viewport under the
     * ListWindow offset law (each step extends exactly one edge), so a plain
     * scan keeps the widest fitting range. The fallback is the cursor chip
     * alone — chipStrip() truncates it when even that one is oversized.
     *
     * @return array{0:int, 1:int} [from, to) chip index range to draw
     */
    private function windowRange(int $budget): array
    {
        $count = count($this->availableGenres);
        $cursor = max(0, min($this->genreCursor, $count - 1));

        // Prefix sums over [chip width + one joiner] turn the old
        // slice-and-sum scan (O(n²) over viewports) into an O(n) walk
        // [S-shell-032]. A window [offset, last) spans last-offset chips
        // and last-offset-1 joiners, so its cost is exactly
        // $prefix[$last] - $prefix[$offset] - 1 — equal to the old
        // array_sum(array_slice(...)) + (n-1) (pinned by the equality
        // fixture against the legacy implementation).
        $prefix = array_fill(0, $count + 1, 0);
        foreach ($this->availableGenres as $index => $genre) {
            $prefix[$index + 1] = $prefix[$index] + Width::string('[' . $genre . ']') + 1;
        }

        $best = [$cursor, $cursor + 1];

        for ($viewport = 1; $viewport <= $count; $viewport++) {
            $offset = ListWindow::offset($count, $cursor, $viewport);
            $last = min($count, $offset + $viewport);
            $needed = $prefix[$last] - $prefix[$offset] - 1;

            if ($needed <= $budget) {
                $best = [$offset, $last];
            }
        }

        return $best;
    }

    /**
     * Style and join the chips in [from, to). A null budget truncates nothing;
     * a numeric budget is the remaining cell count for a lone oversized chip.
     */
    private function chipStrip(int $from, int $to, ?int $budget = null): string
    {
        $chips = [];
        foreach ($this->availableGenres as $index => $genre) {
            if ($index < $from || $index >= $to) {
                continue;
            }

            $selected = in_array($genre, $this->genres, true);
            $isCursor = $index === $this->genreCursor;
            $chipText = '[' . $genre . ']';

            if ($budget !== null && Width::string($chipText) > $budget) {
                $chipText = Truncate::withEllipsis($chipText, $budget);
            }

            if ($selected && $isCursor) {
                $chips[] = Style::new()->reverse()->bold()->render($chipText);
            } elseif ($selected) {
                $chips[] = Style::new()->reverse()->render($chipText);
            } elseif ($isCursor) {
                $chips[] = Style::new()->bold()->render($chipText);
            } else {
                $chips[] = $chipText;
            }
        }

        return implode(' ', $chips);
    }

    private function segment(int $control, string $label): string
    {
        return $this->active === $control ? Style::new()->reverse()->bold()->render($label) : $label;
    }
}
