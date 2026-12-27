<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Screen\Detail;

use Phlix\Console\Api\Dto\SubtitleSearchCandidate;
use Phlix\Console\I18n\Lang;
use Phlix\Console\Ui\Chrome;
use Phlix\Console\Ui\ListWindow;
use Phlix\Console\Ui\Theme;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Util\Width;

/**
 * The picker seam of {@see \Phlix\Console\Screen\DetailScreen} [step
 * S-screens-022]: the two overlay lists the detail screen arms from a keypress
 * — the 'a' add-to-playlist picker and the 'u' subtitle candidate picker —
 * as one immutable state machine owning their open/closed flag, cursor index,
 * ↑/↓-and-j/k clamped movement, Esc dismiss and Enter commit, plus the frames
 * they paint.
 *
 * Before the extraction the screen hand-carried four loose fields
 * ($playlistChoices/$playlistChoice/$subtitleCandidates/$subtitleCandidate)
 * and the same walk in six arms; the movement clamp was spelled twice, once
 * per picker — the drift the seat's finding names. It exists once here
 * ({@see movedIndex()}).
 *
 * The seam owns SELECTION, never transport: Enter hands the chosen row back to
 * the screen through {@see selectedPlaylist()}/{@see selectedSubtitleCandidate()}
 * and the screen builds the command (the API promises and their toasts stay in
 * the file that owns the wire call sites), so the state machine is unit-testable
 * with no API, no event loop and no transport fakes.
 *
 * The frames keep the [S-screens-024] label law byte-identically: the "  "
 * body indent and the 2-cell '▶ ' cursor are composed OUTSIDE the
 * Width::truncate cut, the budget is cols-8 against the cols-4 content
 * interior [S-screens-006], and the run windows around the cursor through
 * ListWindow so a list longer than the panel never walks into clipped rows.
 */
final class DetailPickers
{
    /**
     * [S-screens-024] Body rows the open pickers spend before their list:
     * the "\n\n" lead costs 2, the title + blank line cost 2. The candidate
     * run windows into what the panel has left (ListWindow idiom).
     */
    private const LEAD_ROWS = 4;

    /** @var ?list<array{id: string, name: string, library_id?: string}> Playlists offered by the 'a' picker (null = closed). */
    private ?array $playlistChoices = null;

    private int $playlistChoice = 0;

    /** @var ?list<SubtitleSearchCandidate> Candidates offered by the 'u' picker (null = closed). */
    private ?array $subtitleCandidates = null;

    private int $subtitleCandidate = 0;

    /** Whether the add-to-playlist picker captures the keyboard. */
    public function isPlaylistPickerOpen(): bool
    {
        return $this->playlistChoices !== null;
    }

    /** Whether the subtitle candidate picker captures the keyboard. */
    public function isSubtitlePickerOpen(): bool
    {
        return $this->subtitleCandidates !== null;
    }

    /**
     * The 'a' round-trip resolved with choices: open the picker at the top row.
     *
     * @param list<array{id: string, name: string, library_id?: string}> $playlists
     */
    public function openPlaylistPicker(array $playlists): self
    {
        $next = clone $this;
        $next->playlistChoices = $playlists;
        $next->playlistChoice = 0;

        return $next;
    }

    /**
     * The 'u' round-trip resolved with candidates: open the picker at the top row.
     *
     * @param list<SubtitleSearchCandidate> $candidates
     */
    public function openSubtitlePicker(array $candidates): self
    {
        $next = clone $this;
        $next->subtitleCandidates = $candidates;
        $next->subtitleCandidate = 0;

        return $next;
    }

    /** Esc / Enter on the playlist picker: close it and rewind the cursor. */
    public function dismissPlaylistPicker(): self
    {
        $next = clone $this;
        $next->playlistChoices = null;
        $next->playlistChoice = 0;

        return $next;
    }

    /** Esc / Enter on the subtitle picker: close it and rewind the cursor. */
    public function dismissSubtitlePicker(): self
    {
        $next = clone $this;
        $next->subtitleCandidates = null;
        $next->subtitleCandidate = 0;

        return $next;
    }

    /** Step the open playlist picker's cursor (↑/↓ or j/k); any other key is inert. */
    public function movePlaylistPicker(KeyMsg $msg): self
    {
        $moved = $this->movedIndex($msg, $this->playlistChoice, count((array) $this->playlistChoices));
        if ($moved === null) {
            return $this;
        }

        $next = clone $this;
        $next->playlistChoice = $moved;

        return $next;
    }

    /** Step the open subtitle picker's cursor (↑/↓ or j/k); any other key is inert. */
    public function moveSubtitlePicker(KeyMsg $msg): self
    {
        $moved = $this->movedIndex($msg, $this->subtitleCandidate, count((array) $this->subtitleCandidates));
        if ($moved === null) {
            return $this;
        }

        $next = clone $this;
        $next->subtitleCandidate = $moved;

        return $next;
    }

    /**
     * The one cursor law both pickers share: Up/k steps back to the top,
     * Down/j steps to the last row, clamped at both ends (never a wrap — the
     * lists are short and the cursor must show the walk).
     *
     * @return null|int the new index, or null when the key is not a move
     */
    private function movedIndex(KeyMsg $msg, int $current, int $count): ?int
    {
        if ($msg->type === KeyType::Up || ($msg->type === KeyType::Char && $msg->rune === 'k')) {
            return max(0, $current - 1);
        }

        if ($msg->type === KeyType::Down || ($msg->type === KeyType::Char && $msg->rune === 'j')) {
            return min(max(0, $count - 1), $current + 1);
        }

        return null;
    }

    /**
     * The playlist row under the picker's cursor (Enter's choice), or null
     * when the row is gone.
     *
     * @return ?array{id: string, name: string, library_id?: string}
     */
    public function selectedPlaylist(): ?array
    {
        if ($this->playlistChoices === null) {
            return null;
        }

        return $this->playlistChoices[$this->playlistChoice] ?? null;
    }

    /** The subtitle candidate under the picker's cursor (Enter's choice), or null when the row is gone. */
    public function selectedSubtitleCandidate(): ?SubtitleSearchCandidate
    {
        if ($this->subtitleCandidates === null) {
            return null;
        }

        return $this->subtitleCandidates[$this->subtitleCandidate] ?? null;
    }

    /**
     * The open add-to-playlist picker's frame: title, blank, the windowed
     * run with its ▶ cursor, through the shared Chrome law.
     *
     * @param list<string> $crumbs
     */
    public function renderPlaylistPicker(string $title, array $crumbs, Theme $theme, int $cols, int $rows): string
    {
        $choices = (array) $this->playlistChoices;
        $viewport = max(1, Chrome::bodyHeight($rows) - self::LEAD_ROWS);
        $offset = ListWindow::offset(count($choices), $this->playlistChoice, $viewport);

        $lines = [Lang::t('detail.playlist_picker_title'), ''];
        foreach (array_slice($choices, $offset, $viewport, true) as $index => $playlist) {
            $prefix = $index === $this->playlistChoice ? '▶ ' : '  ';
            $label = $playlist['name'] !== '' ? $playlist['name'] : $playlist['id'];
            // [S-screens-024] cols-8: the "  " indent and the '▶ ' cursor are
            // composed outside this cut against the cols-4 interior; the run
            // windows around the cursor like the subtitle picker.
            $lines[] = $prefix . Width::truncate($label, max(1, $cols - 8));
        }

        return Chrome::frame(
            $title,
            "\n\n  " . implode("\n  ", $lines),
            Lang::t('detail.playlist_picker_hint'),
            $cols,
            $rows,
            $crumbs,
            $theme,
        );
    }

    /**
     * The open subtitle candidate picker's frame, same windowing law.
     *
     * @param list<string> $crumbs
     */
    public function renderSubtitlePicker(string $title, array $crumbs, Theme $theme, int $cols, int $rows): string
    {
        $candidates = (array) $this->subtitleCandidates;
        $viewport = max(1, Chrome::bodyHeight($rows) - self::LEAD_ROWS);
        $offset = ListWindow::offset(count($candidates), $this->subtitleCandidate, $viewport);

        $lines = [Lang::t('detail.subtitle_picker_title'), ''];
        foreach (array_slice($candidates, $offset, $viewport, true) as $index => $candidate) {
            $prefix = $index === $this->subtitleCandidate ? '▶ ' : '  ';
            // [S-screens-024] The composed row pays the "  " body indent and
            // the 2-cell cursor OUTSIDE this cut, so the label budget is
            // cols-8 against the cols-4 content interior [S-screens-006 law];
            // the old cols-4 budget composed cols-2 cells into the leaf,
            // which word-wrapped the cursor row. The run windows around the
            // cursor (ListWindow idiom) so a candidate list longer than the
            // panel never walks into clipped rows.
            $lines[] = $prefix . Width::truncate($this->subtitleCandidateLabel($candidate), max(1, $cols - 8));
        }

        return Chrome::frame(
            $title,
            "\n\n  " . implode("\n  ", $lines),
            Lang::t('detail.subtitle_picker_hint'),
            $cols,
            $rows,
            $crumbs,
            $theme,
        );
    }

    /**
     * Human label for one search candidate: the provider's file name when it
     * knows one, else the language (format in parentheses when declared).
     */
    public function subtitleCandidateLabel(SubtitleSearchCandidate $candidate): string
    {
        if ($candidate->name !== '') {
            return $candidate->name;
        }

        return $candidate->format !== '' ? $candidate->language . ' (' . $candidate->format . ')' : $candidate->language;
    }
}
