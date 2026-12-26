<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Ui;

use Phlix\Console\Api\Dto\SyncPlayGroup;
use Phlix\Console\I18n\Lang;
use SugarCraft\Panels\SugarPanels;
use SugarCraft\Style\Style;
use SugarCraft\Overlay\Position;
use SugarCraft\Overlay\Veil;
use SugarCraft\Core\Util\Width;

/**
 * The SyncPlay room creation/join modal. A multi-section form that allows:
 *   - Viewing the list of public rooms
 *   - Creating a new room
 *   - Joining an existing room
 *
 * Uses sugar-overlay's composite() for a dimmed backdrop and sugar-panels's
 * bordered box for the form. Immutable (clone-mutate).
 *
 * Modal states:
 *   0 = initial (show rooms list + create option)
 *   1 = room name input for creation
 *   2 = joining room (loading)
 *   3 = error state
 */
final class SyncPlayModal
{
    private const MAX_WIDTH = 50;
    private const MIN_WIDTH = 30;
    private const BACKDROP_DIM = 40;
    private const MAX_ROOMS_SHOWN = 8;

    /**
     * [S-shell-20 · shell-052] the product brand stays a parameter, never a
     * literal baked into a translated string: every modal title renders
     * Lang::t('syncplay.modal_title', brand: self::BRAND).
     */
    private const BRAND = 'SyncPlay';

    private function __construct(
        private int $state,
        private int $cursor,
        private int $winWidth,
        private int $winHeight,
        private ?string $roomName,
        private bool $isPublic,
        /** @var list<SyncPlayGroup> */
        private array $rooms,
        private ?string $error,
        /** @internal Read by the opaque-frame graft path (see {@see Graft::centered}). */
        private int $_cols,
        /** @internal */
        private int $_rows,
    ) {
    }

    /**
     * Open the modal in initial state, optionally pre-loaded with public rooms.
     *
     * @param list<SyncPlayGroup> $rooms
     */
    public static function open(array $rooms, int $cols, int $rows): self
    {
        [$w, $h] = self::calculateDims($cols, $rows, count($rooms) + 2);

        return new self(
            0,
            0,
            $w,
            $h,
            null,
            true,
            $rooms,
            null,
            $cols,
            $rows,
        );
    }

    // ---- State transitions ---------------------------------------------

    /** Move cursor up in the rooms list. */
    public function up(): self
    {
        if ($this->state !== 0) {
            return $this;
        }

        $maxCursor = $this->visibleMaxCursor();
        $next = clone $this;
        $next->cursor = max(0, min($maxCursor, $this->cursor - 1));

        return $next;
    }

    /** Move cursor down in the rooms list. */
    public function down(): self
    {
        if ($this->state !== 0) {
            return $this;
        }

        $maxCursor = $this->visibleMaxCursor();
        $next = clone $this;
        $next->cursor = min($maxCursor, max(0, $this->cursor + 1));

        return $next;
    }

    /**
     * Highest cursor the rooms list can ever draw (phlix-console-shell-012).
     *
     * renderRoomsList() draws room rows only for the first MAX_ROOMS_SHOWN
     * groups, so both movers clamp here instead of at count+1: past the
     * window the user would select — or rest the cursor on — a room the
     * screen never showed (rooms beyond the cap exist only as '+N more').
     */
    private function visibleMaxCursor(): int
    {
        return min(count($this->rooms), self::MAX_ROOMS_SHOWN);
    }

    /**
     * Select the current item (room to join, or enter room creation).
     *
     * @return array{self, ?string} (modal, roomId to join or 'create' for new room)
     */
    public function select(): array
    {
        if ($this->state === 1) {
            // In room name input - confirm creation
            if ($this->roomName !== null && trim($this->roomName) !== '') {
                return [$this, 'create'];
            }

            return [$this, null];
        }

        if ($this->state !== 0) {
            return [$this, null];
        }

        if ($this->cursor === 0) {
            // "Create new room" selected → enter room name input state
            $next = clone $this;
            $next->state = 1;
            $next->roomName = '';

            return [$next, null];
        }

        // A room was selected — but only ever one inside the drawn window.
        $index = $this->cursor - 1;
        if ($index >= 0 && $index < $this->visibleMaxCursor()) {
            /** @var SyncPlayGroup */
            $room = $this->rooms[$index];

            return [$this, $room->id];
        }

        return [$this, null];
    }

    /**
     * Append a character to the room name being typed.
     */
    public function appendChar(string $char): self
    {
        if ($this->state !== 1) {
            return $this;
        }

        $next = clone $this;
        $next->roomName = ($this->roomName ?? '') . $char;

        return $next;
    }

    /**
     * Remove the last character from the room name.
     *
     * The cut is one Unicode codepoint (mb_substr), never one byte: a
     * byte-wise substr() on a UTF-8 name (accents, emoji) orphaned a partial
     * sequence and rendered as a mojibake tail. Granularity is deliberately
     * codepoint, not grapheme cluster — a base character followed by
     * combining marks (or a ZWJ emoji sequence) sheds one mark per keystroke.
     * That granularity is deliberate house idiom, not a capability limit:
     * composer.json DOES require ext-intl, so IntlBreakIterator was available
     * [review console__devops #3 / CU-058 cures the false "composer.json does
     * not require" claim this comment used to carry]. The rule is spelled out
     * with an explicit 'UTF-8' here and in FilterBar's backspace
     * [review console__shell-035]; SearchScreen's box deliberately diverges
     * the other way, cutting whole visible clusters via DisplayCells::backspace
     * [review console__screens-031]. One deletion rule per text surface, each
     * stated where it runs — not the single cross-surface law this comment
     * used to (falsely) claim.
     */
    public function backspace(): self
    {
        if ($this->state !== 1) {
            return $this;
        }

        $next = clone $this;
        $next->roomName = $this->roomName !== null && $this->roomName !== ''
            ? mb_substr($this->roomName, 0, -1, 'UTF-8')
            : '';

        return $next;
    }

    /** Toggle public/private for room creation. */
    public function togglePublic(): self
    {
        if ($this->state !== 1) {
            return $this;
        }

        $next = clone $this;
        $next->isPublic = !$this->isPublic;

        return $next;
    }

    /** Go back from room creation to room list. */
    public function cancel(): self
    {
        if ($this->state !== 1) {
            return $this;
        }

        $next = clone $this;
        $next->state = 0;
        $next->roomName = null;

        return $next;
    }

    /** Enter loading state when joining. */
    public function joining(): self
    {
        $next = clone $this;
        $next->state = 2;

        return $next;
    }

    /** Set an error state. */
    public function withError(string $error): self
    {
        $next = clone $this;
        $next->state = 3;
        $next->error = $error;

        return $next;
    }

    // ---- Rendering -----------------------------------------------------

    /**
     * Render the modal overlaying the given background.
     *
     * @param bool $opaqueFrame true when $background's first line is an opaque
     *                          pixel-graphics blob (see {@see \Phlix\Console\Screen\LineAligned})
     */
    public function render(string $background, bool $opaqueFrame = false): string
    {
        $box = match ($this->state) {
            1 => $this->renderCreateForm(),
            2 => $this->renderLoading(),
            3 => $this->renderError(),
            default => $this->renderRoomsList(),
        };

        if ($opaqueFrame) {
            // Graft the same box at the same CENTER anchor with absolute cursor
            // moves — the blob line must not be line-spliced.
            return Graft::centered($background, $box, $this->_cols, $this->_rows);
        }

        return Veil::new()
            ->withBackdrop(self::BACKDROP_DIM)
            ->composite($box, $background, Position::CENTER, Position::CENTER);
    }

    /** @return array{width:int, height:int} */
    public function dims(): array
    {
        return ['width' => $this->winWidth, 'height' => $this->winHeight];
    }

    /**
     * Recalculate dimensions for new terminal size.
     */
    public function resizedTo(int $cols, int $rows): self
    {
        [$w, $h] = self::calculateDims($cols, $rows, count($this->rooms) + 2);

        $next = clone $this;
        $next->winWidth = $w;
        $next->winHeight = $h;
        $next->_cols = $cols;
        $next->_rows = $rows;

        return $next;
    }

    /**
     * Indent $text and ellipsise it to the panel interior. At MIN_WIDTH the
     * longest localized strings (de) are wider than the box: they used to
     * wrap or clip mid-word, so every row is fitted to the cells it owns
     * (border 2 + indent + 1 margin) instead [CON-S18].
     */
    private function fit(string $text, int $indent = 2): string
    {
        return str_repeat(' ', $indent) . Truncate::withEllipsis($text, $this->winWidth - 2 - $indent - 1);
    }

    /** Panel-title variant: the title sits between two spaces on the top border. */
    private function fitTitle(string $title): string
    {
        return Truncate::withEllipsis($title, $this->winWidth - 6);
    }

    private function renderRoomsList(): string
    {
        $lines = [];

        // Header
        $lines[] = Style::new()->bold()->render($this->fit(Lang::t('syncplay.modal_title', ['brand' => self::BRAND])));

        // Public groups section. Every group-noun line routes through the
        // syncplay.modal_* catalog keys so the modal speaks the same glossary
        // term as the syncplay.* error lines (en 'watch group'; CON-19/CON-28).
        $lines[] = '';
        $lines[] = $this->fit(Lang::t('syncplay.modal_public_groups'));

        $roomCount = count($this->rooms);
        $maxItems = $this->visibleMaxCursor();

        if ($roomCount === 0) {
            $lines[] = $this->fit(Lang::t('syncplay.modal_none'), 4);
        } else {
            for ($i = 0; $i < $maxItems; $i++) {
                $room = $this->rooms[$i];
                $listIndex = $i + 1; // 0 is "Create new room"
                $isSelected = $this->cursor === $listIndex;
                $label = $this->fit(sprintf(
                    '%s  %s (%d)',
                    $isSelected ? '▶' : ' ',
                    $room->name,
                    $room->memberCount,
                ));
                $lines[] = $isSelected
                    ? Style::new()->reverse()->render($label)
                    : $label;
            }

            if ($roomCount > self::MAX_ROOMS_SHOWN) {
                $lines[] = $this->fit(Lang::t('syncplay.modal_more', ['count' => $roomCount - self::MAX_ROOMS_SHOWN]), 4);
            }
        }

        // Create new room option
        $listIndex = 0;
        $isSelected = $this->cursor === $listIndex;
        $label = $this->fit(Lang::t('syncplay.modal_create_new'));
        $lines[] = $isSelected
            ? Style::new()->reverse()->render($label)
            : $label;

        $lines[] = '';
        $lines[] = $this->fit(Lang::t('syncplay.modal_hint_list'));

        $body = implode("\n", $lines);

        return PanelRender::render(
            SugarPanels::new()
                ->leaf($body)
                ->withBorder(true)
                ->withBorderStyle(Theme::frameBorder())
                ->withPadding(0)
                ->withTitle(' ' . Lang::t('syncplay.modal_title', ['brand' => self::BRAND]) . ' '),
            $this->winWidth,
            $this->winHeight,
        );
    }

    private function renderCreateForm(): string
    {
        $lines = [];

        $createTitle = Lang::t('syncplay.modal_create_title');
        $lines[] = Style::new()->bold()->render($this->fit($createTitle));
        $lines[] = '';

        // Room name input — display head gets the panel-fit budget (the
        // blind-typing trap: a long paste pushed the caret past the border
        // clip). Field STATE stays uncapped — the server owns the real
        // limit — only the rendered echo is ellipsised, house input-display
        // law (cf. SearchScreen's query line).
        $nameBudget = max(1, $this->winWidth - 12); // border(2) + '  Name: '(8) + caret(1) + margin(1)
        $nameDisplay = Truncate::withEllipsis($this->roomName ?? '', $nameBudget) . '█';
        $nameLabel = '  ' . Lang::t('syncplay.modal_name_label') . ' ' . $nameDisplay;
        $lines[] = Style::new()->reverse()->render($nameDisplay === '█' ? '  ' . Lang::t('syncplay.modal_name_label') . ' █' : $nameLabel);

        $lines[] = '';

        // Public/private toggle
        $pubLabel = $this->isPublic ? '◉ ' . Lang::t('syncplay.modal_public') : '○ ' . Lang::t('syncplay.modal_private');
        $lines[] = $this->fit('[P] ' . $pubLabel);

        $lines[] = '';
        $lines[] = $this->fit(Lang::t('syncplay.modal_hint_create'));
        $lines[] = $this->fit(Lang::t('syncplay.modal_hint_cancel'));

        $body = implode("\n", $lines);

        return PanelRender::render(
            SugarPanels::new()
                ->leaf($body)
                ->withBorder(true)
                ->withBorderStyle(Theme::frameBorder())
                ->withPadding(0)
                ->withTitle(' ' . $this->fitTitle($createTitle) . ' '),
            $this->winWidth,
            $this->winHeight,
        );
    }

    private function renderLoading(): string
    {
        $lines = [];
        $lines[] = '';
        $lines[] = $this->fit(Lang::t('syncplay.modal_joining'));
        $lines[] = '';

        $body = implode("\n", $lines);

        return PanelRender::render(
            SugarPanels::new()
                ->leaf($body)
                ->withBorder(true)
                ->withBorderStyle(Theme::frameBorder())
                ->withPadding(0)
                ->withTitle(' ' . Lang::t('syncplay.modal_title', ['brand' => self::BRAND]) . ' '),
            $this->winWidth,
            $this->winHeight,
        );
    }

    private function renderError(): string
    {
        $lines = [];
        $lines[] = Style::new()->bold()->render($this->fit(Lang::t('syncplay.modal_error_title')));
        $lines[] = '';
        // The error is the one row that carries information, so it wraps
        // (word boundaries) rather than ellipsising.
        foreach (explode("\n", Width::wrap($this->error ?? Lang::t('syncplay.modal_error_default'), $this->winWidth - 5)) as $row) {
            $lines[] = '  ' . $row;
        }
        $lines[] = '';
        $lines[] = $this->fit(Lang::t('syncplay.modal_press_key'));

        $body = implode("\n", $lines);

        return PanelRender::render(
            SugarPanels::new()
                ->leaf($body)
                ->withBorder(true)
                ->withBorderStyle(Theme::frameBorder())
                ->withPadding(0)
                ->withTitle(' ' . Lang::t('syncplay.modal_title', ['brand' => self::BRAND]) . ' '),
            $this->winWidth,
            $this->winHeight,
        );
    }

    /**
     * @return array{int, int} [winWidth, winHeight]
     */
    private static function calculateDims(int $cols, int $rows, int $itemCount): array
    {
        // [phlix-console-shell-034] Overlay-fit clamp: the MIN_WIDTH floor may
        // never push the box past the screen edge on narrow terminals.
        $w = min(max(self::MIN_WIDTH, min($cols - 8, self::MAX_WIDTH)), max(1, $cols - 2));
        // Account for header, separator, footer
        $contentLines = 3 + min($itemCount, self::MAX_ROOMS_SHOWN) + 4;
        $h = max(6, min($rows - 4, $contentLines + 2));

        return [$w, $h];
    }

    // ---- accessors -----------------------------------------------------

    public function state(): int
    {
        return $this->state;
    }

    public function cursor(): int
    {
        return $this->cursor;
    }

    public function roomName(): ?string
    {
        return $this->roomName;
    }

    public function isPublic(): bool
    {
        return $this->isPublic;
    }

    public function error(): ?string
    {
        return $this->error;
    }

    /** @return list<SyncPlayGroup> */
    public function rooms(): array
    {
        return $this->rooms;
    }
}
