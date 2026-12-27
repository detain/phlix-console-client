<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Unit\Screen\Detail;

use Phlix\Console\Api\Dto\SubtitleSearchCandidate;
use Phlix\Console\Screen\Detail\DetailPickers;
use PHPUnit\Framework\TestCase;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;

/**
 * The picker seam [step S-screens-022] tested on its own: the 'a' playlist
 * and 'u' subtitle overlay lists as a pure state machine — open, clamped
 * cursor movement, dismiss, selection — with no API client, no promises and
 * no transport. The Enter legs that fire the real membership/download calls
 * deliberately live on the DetailScreen (see its own suite); this file owns
 * the selection law the seat's finding names: the cursor clamp existed
 * twice, once per picker, and drifted.
 */
final class DetailPickersTest extends TestCase
{
    private const COLS = 80;
    private const ROWS = 24;

    /** @param list<array{id: string, name: string}> $playlists */
    private function openPlaylistPicker(array $playlists): DetailPickers
    {
        return (new DetailPickers())->openPlaylistPicker($playlists);
    }

    /** @return list<array{id: string, name: string}> */
    private function playlists(int $count): array
    {
        $rows = [];
        for ($i = 1; $i <= $count; $i++) {
            $rows[] = ['id' => "p{$i}", 'name' => "Playlist {$i}"];
        }

        return $rows;
    }

    private function candidate(string $language, string $name = '', string $format = ''): SubtitleSearchCandidate
    {
        return new SubtitleSearchCandidate(
            provider: 'opensubtitles',
            downloadId: 'd-' . $language,
            language: $language,
            name: $name,
            format: $format,
            releaseName: null,
            hearingImpaired: false,
        );
    }

    public function testAFreshSeamHasBothPickersClosed(): void
    {
        $pickers = new DetailPickers();

        self::assertFalse($pickers->isPlaylistPickerOpen());
        self::assertFalse($pickers->isSubtitlePickerOpen());
        self::assertNull($pickers->selectedPlaylist(), 'a closed picker selects nothing');
        self::assertNull($pickers->selectedSubtitleCandidate());
    }

    public function testOpeningThePlaylistPickerStartsAtTheTopRow(): void
    {
        $pickers = $this->openPlaylistPicker($this->playlists(3));

        self::assertTrue($pickers->isPlaylistPickerOpen());
        self::assertSame('p1', $pickers->selectedPlaylist()['id'], 'the cursor lands on the first row [S-console-once-14]');
    }

    public function testMovementIsClampedAtBothEndsNeverWrapping(): void
    {
        $pickers = $this->openPlaylistPicker($this->playlists(3));

        [$pickers] = [
            $pickers->movePlaylistPicker(new KeyMsg(KeyType::Up)),
        ];
        self::assertSame('p1', $pickers->selectedPlaylist()['id'], 'up at the top stays put — the clamp does not wrap');

        $down = new KeyMsg(KeyType::Down);
        $pickers = $pickers->movePlaylistPicker($down)->movePlaylistPicker($down)->movePlaylistPicker($down);
        self::assertSame('p3', $pickers->selectedPlaylist()['id'], 'down walks to the last row');

        $pickers = $pickers->movePlaylistPicker($down);
        self::assertSame('p3', $pickers->selectedPlaylist()['id'], 'down at the bottom stays put');
    }

    public function testJkSpellTheSameWalkAsTheArrows(): void
    {
        $pickers = $this->openPlaylistPicker($this->playlists(3));

        $moved = $pickers->movePlaylistPicker(new KeyMsg(KeyType::Char, 'j'));
        self::assertSame('p2', $moved->selectedPlaylist()['id'], 'j steps down');
        $moved = $moved->movePlaylistPicker(new KeyMsg(KeyType::Char, 'k'));
        self::assertSame('p1', $moved->selectedPlaylist()['id'], 'k steps back up');

        $foreign = $moved->movePlaylistPicker(new KeyMsg(KeyType::Char, 'x'));
        self::assertSame($moved, $foreign, 'any other key is inert while the picker is open');
    }

    public function testTheSubtitlePickerWalksUnderTheSameClampLaw(): void
    {
        $pickers = (new DetailPickers())->openSubtitlePicker([
            $this->candidate('eng'),
            $this->candidate('spa'),
        ]);

        self::assertTrue($pickers->isSubtitlePickerOpen());
        self::assertSame('eng', $pickers->selectedSubtitleCandidate()->language);

        $moved = $pickers
            ->moveSubtitlePicker(new KeyMsg(KeyType::Char, 'j'))
            ->moveSubtitlePicker(new KeyMsg(KeyType::Char, 'j'));
        self::assertSame('spa', $moved->selectedSubtitleCandidate()->language, 'the second down clamps at the last row');

        // The two pickers are independent slots: moving one never steps the other.
        $both = $pickers->openPlaylistPicker($this->playlists(2));
        self::assertSame('eng', $both->selectedSubtitleCandidate()->language, 'opening the playlist picker leaves the subtitle cursor alone');
    }

    public function testDismissClosesAndRewindsTheCursor(): void
    {
        $pickers = $this->openPlaylistPicker($this->playlists(3))
            ->movePlaylistPicker(new KeyMsg(KeyType::Down));

        $closed = $pickers->dismissPlaylistPicker();
        self::assertFalse($closed->isPlaylistPickerOpen());
        self::assertNull($closed->selectedPlaylist());

        // Re-opening lands at the top, not at the stale row.
        $reopened = $closed->openPlaylistPicker($this->playlists(3));
        self::assertSame('p1', $reopened->selectedPlaylist()['id']);
    }

    public function testSelectionGoesNullWhenTheRowUnderTheCursorIsGone(): void
    {
        $pickers = $this->openPlaylistPicker($this->playlists(1))->movePlaylistPicker(new KeyMsg(KeyType::Down));
        self::assertSame('p1', $pickers->selectedPlaylist()['id'], 'a one-row list clamps to its only row');

        $emptied = (new DetailPickers())->openPlaylistPicker([]);
        self::assertTrue($emptied->isPlaylistPickerOpen());
        self::assertNull($emptied->selectedPlaylist(), 'an empty list selects nothing — Enter is inert, not fatal');
    }

    public function testThePlaylistFrameCarriesTheCursorAndLabels(): void
    {
        $pickers = $this->openPlaylistPicker($this->playlists(3))
            ->movePlaylistPicker(new KeyMsg(KeyType::Down));

        $frame = $pickers->renderPlaylistPicker('The Matrix', [], \Phlix\Console\Ui\Theme::nocturne(), self::COLS, self::ROWS);

        self::assertStringContainsString('Playlist 2', $frame);
        self::assertMatchesRegularExpression('/▶[^\n]*Playlist 2/', $frame, 'the ▶ rides the selected row');
        self::assertStringNotContainsString('▶ Playlist 1', $frame, 'unselected rows carry the two-space indent instead');
    }

    public function testTheSubtitleFrameLabelsCandidatesByFormat(): void
    {
        $pickers = (new DetailPickers())->openSubtitlePicker([
            $this->candidate('eng', 'Movie.en.srt'),
            $this->candidate('spa', '', 'srt'),
            $this->candidate('fra'),
        ]);

        $frame = $pickers->renderSubtitlePicker('The Matrix', [], \Phlix\Console\Ui\Theme::nocturne(), self::COLS, self::ROWS);

        self::assertStringContainsString('Movie.en.srt', $frame, 'a declared name wins');
        self::assertStringContainsString('spa (srt)', $frame, 'no name: language with format in parentheses');
        self::assertStringContainsString('fra', $frame, 'no format either: the bare language');
    }

    public function testTheSubtitleCandidateLabelLawIsPublic(): void
    {
        $pickers = new DetailPickers();

        self::assertSame('Movie.en.srt', $pickers->subtitleCandidateLabel($this->candidate('eng', 'Movie.en.srt')));
        self::assertSame('spa (srt)', $pickers->subtitleCandidateLabel($this->candidate('spa', '', 'srt')));
        self::assertSame('fra', $pickers->subtitleCandidateLabel($this->candidate('fra')));
    }

    public function testAListLongerThanThePanelWindowsAroundTheCursor(): void
    {
        $many = [];
        for ($i = 1; $i <= 40; $i++) {
            $many[] = ['id' => "p{$i}", 'name' => sprintf('Playlist %02d', $i)];
        }

        $pickers = $this->openPlaylistPicker($many);
        $down = new KeyMsg(KeyType::Down);
        for ($i = 0; $i < 30; $i++) {
            $pickers = $pickers->movePlaylistPicker($down);
        }

        $frame = $pickers->renderPlaylistPicker('The Matrix', [], \Phlix\Console\Ui\Theme::nocturne(), self::COLS, self::ROWS);
        self::assertMatchesRegularExpression('/▶[^\n]*Playlist 31/', $frame, 'the cursor row stays visible');
        self::assertStringNotContainsString('Playlist 01', $frame, 'the run walked off the top instead of clipping the cursor');
    }
}
