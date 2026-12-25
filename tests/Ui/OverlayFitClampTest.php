<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Ui;

use Phlix\Console\Api\Dto\Rendition;
use Phlix\Console\Api\Dto\StreamAudioTrack;
use Phlix\Console\Api\Dto\StreamSubtitleTrack;
use Phlix\Console\Msg\GoHomeMsg;
use Phlix\Console\Ui\AudioTrackList;
use Phlix\Console\Ui\CommandPalette;
use Phlix\Console\Ui\PaletteAction;
use Phlix\Console\Ui\QualityMenu;
use Phlix\Console\Ui\SubtitleTrackList;
use Phlix\Console\Ui\Theme;
use Phlix\Console\Ui\UserRatingPicker;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Width;

/**
 * [phlix-console-shell-019] The five fixed-width overlay panels clamped the box
 * at max(MIN_WIDTH, min(cols-8, MAX_WIDTH)) — the MIN_WIDTH floor (24/22/20)
 * pushed the box PAST the screen edge on narrow terminals, exactly the bug
 * SyncPlayModal's overlay-fit clamp (shell-034) already pins. All five now apply
 * min(max(MIN_WIDTH, min(cols-8, MAX_WIDTH)), max(1, cols-2)) verbatim, so at
 * cols=20 every box is at most 18 cells and no frame line overflows.
 */
final class OverlayFitClampTest extends TestCase
{
    private const COLS = 20;
    private const ROWS = 24;

    /**
     * @return array<string, array{string, int, string}> name => [label, winWidth, rendered]
     */
    public static function narrowPanels(): array
    {
        $background = implode("\n", array_fill(0, self::ROWS, str_repeat('x', self::COLS)));

        $palette = CommandPalette::open(
            array_map(
                static fn (string $l): PaletteAction => new PaletteAction($l, new GoHomeMsg()),
                ['Movies', 'Music', 'Books'],
            ),
            self::COLS,
            self::ROWS,
        );

        $audio = AudioTrackList::open(
            [StreamAudioTrack::fromArray([
                'id' => 'a-0',
                'codec' => 'aac',
                'language' => 'en-US',
                'channels' => 2,
                'title' => null,
            ])],
            null,
            self::COLS,
            self::ROWS,
        );

        $subtitles = SubtitleTrackList::open(
            [StreamSubtitleTrack::fromArray([
                'id' => 'ss-1',
                'index' => 0,
                'stream_index' => 1,
                'language' => 'eng',
                'label' => 'eng',
                'codec' => 'subrip',
                'source' => null,
                'hearing_impaired' => true,
                'url' => '/sub/0',
            ])],
            null,
            self::COLS,
            self::ROWS,
        );

        $quality = QualityMenu::open(
            [Rendition::fromArray(['id' => '720p', 'label' => '720p', 'url' => '/hls/j1/media_v720p.m3u8'])],
            null,
            self::COLS,
            self::ROWS,
        );

        $rating = UserRatingPicker::open(null, self::COLS, self::ROWS);

        $ratingFrame = $rating->render($background, Theme::nocturne());

        return [
            'CommandPalette' => ['CommandPalette', self::winWidth($palette), $palette->render($background)],
            'AudioTrackList' => ['AudioTrackList', self::winWidth($audio), $audio->render($background)],
            'SubtitleTrackList' => ['SubtitleTrackList', self::winWidth($subtitles), $subtitles->render($background)],
            'QualityMenu' => ['QualityMenu', self::winWidth($quality), $quality->render($background)],
            'UserRatingPicker' => ['UserRatingPicker', self::winWidth($rating), $ratingFrame],
        ];
    }

    private static function winWidth(object $panel): int
    {
        $property = (new ReflectionClass($panel))->getProperty('winWidth');

        return (int) $property->getValue($panel);
    }

    #[DataProvider('narrowPanels')]
    public function testBoxShrinksToFitTwentyColumns(string $name, int $winWidth, string $rendered): void
    {
        self::assertLessThanOrEqual(
            self::COLS - 2,
            $winWidth,
            "{$name}: the MIN_WIDTH floor used to paint past a 20-col screen; cols-2 is the overlay-fit cap",
        );
    }

    #[DataProvider('narrowPanels')]
    public function testFrameNeverOverflowsTwentyColumns(string $name, int $winWidth, string $rendered): void
    {
        foreach (explode("\n", Ansi::strip($rendered)) as $line) {
            self::assertLessThanOrEqual(self::COLS, Width::string($line), "{$name}: line overflows the terminal");
        }
    }
}
