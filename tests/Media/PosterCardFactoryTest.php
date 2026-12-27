<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Media;

use Phlix\Console\Api\Dto\MediaItem;
use Phlix\Console\Media\PosterCardFactory;
use Phlix\Console\Screen\GridSweep;
use PHPUnit\Framework\TestCase;
use SugarCraft\Core\Util\Width;
use SugarCraft\Gallery\PosterCard;
use SugarCraft\Gallery\PosterGrid;

final class PosterCardFactoryTest extends TestCase
{
    private function item(): MediaItem
    {
        return MediaItem::fromArray([
            'id' => 'm1',
            'name' => 'The Matrix',
            'type' => 'movie',
            'poster_url' => 'https://p/1.jpg',
        ]);
    }

    public function testMapsMediaItemToGalleryCard(): void
    {
        $card = PosterCardFactory::fromMediaItem($this->item());

        self::assertInstanceOf(PosterCard::class, $card);
        self::assertSame('m1', $card->id);
        self::assertSame('The Matrix', $card->title);
        self::assertSame('https://p/1.jpg', $card->posterUrl);
        self::assertNull($card->progress);
    }

    public function testCarriesProgressWhenGiven(): void
    {
        $card = PosterCardFactory::fromMediaItem($this->item(), 0.42);

        self::assertSame(0.42, $card->progress);
    }

    private function resumeItem(int $positionTicks, int $durationTicks): MediaItem
    {
        // A library/detail-grid row shaped the way the server sends one: the
        // ticks ride the nested user_data block (S-api-033).
        return MediaItem::fromArray([
            'id' => 'm1',
            'name' => 'The Matrix',
            'type' => 'movie',
            'poster_url' => 'https://p/1.jpg',
            'user_data' => ['position_ticks' => $positionTicks, 'duration_ticks' => $durationTicks],
        ]);
    }

    public function testResumeDataFillsTheProgressBarWithoutAnExplicitRatio(): void
    {
        // [console-once-049] A card built straight from a list row — the
        // LibraryScreen/DetailScreen shape, which passes no $progress — must
        // show the continue-watching bar from the parsed ticks.
        $card = PosterCardFactory::fromMediaItem($this->resumeItem(90, 300));

        self::assertSame(0.3, $card->progress);
    }

    public function testAnItemWithoutResumeDataCarriesNoBar(): void
    {
        $card = PosterCardFactory::fromMediaItem($this->item());

        self::assertNull($card->progress, 'no ticks means no progress row, not an empty one');
    }

    public function testUnusableResumeTicksCarryNoBar(): void
    {
        // A zero/absent position is "not started", and a missing duration makes
        // the ratio meaningless — both render the bare card, like no data at all.
        self::assertNull(PosterCardFactory::fromMediaItem($this->resumeItem(0, 300))->progress);
        self::assertNull(PosterCardFactory::fromMediaItem($this->resumeItem(90, 0))->progress);
    }

    public function testAnExplicitRatioOutranksTheItemsOwnResumeData(): void
    {
        // The BrowseScreen continue-watching rail hands the factory its own
        // ratio; that caller stays authoritative.
        $card = PosterCardFactory::fromMediaItem($this->resumeItem(90, 300), 0.75);

        self::assertSame(0.75, $card->progress);
    }

    public function testResumeProgressIsClampedToOne(): void
    {
        // A position past the duration (a stale hint) reads as finished, never
        // as a bar that overflows its width.
        self::assertSame(1.0, $this->resumeItem(400, 300)->resumeProgress());
    }

    public function testRenderedCardDrawsTheBarAndTheGridKeepsItsHeight(): void
    {
        $width = GridSweep::CARD_WIDTH;
        $height = GridSweep::POSTER_HEIGHT;

        $withResume = PosterCardFactory::fromMediaItem($this->resumeItem(90, 300))->render(false, $width, $height);
        $withoutResume = PosterCardFactory::fromMediaItem($this->item())->render(false, $width, $height);

        $withResumeLines = explode("\n", $withResume);
        $bar = end($withResumeLines);
        self::assertStringContainsString('▓', $bar, 'the resume card paints a filled progress run');
        self::assertStringContainsString('(30%)', $bar, 'the bar spells out the fraction');
        self::assertSame($width, Width::string($bar));

        // No layout shift when the data is absent: the card body is one line
        // shorter, and the grid box pads the reserved row so both cells stay
        // the same height side by side.
        $withoutResumeLines = explode("\n", $withoutResume);
        self::assertCount(count($withoutResumeLines) + 1, $withResumeLines);
        self::assertStringNotContainsString('▓', $withoutResume);

        $grid = PosterGrid::new($width, $height)->withViewport(120, 40);
        $boxedResume = $grid->withItems([0 => PosterCardFactory::fromMediaItem($this->resumeItem(90, 300))]);
        $boxedPlain = $grid->withItems([0 => PosterCardFactory::fromMediaItem($this->item())]);
        self::assertSame(
            $boxedResume->cellHeight(),
            $boxedPlain->cellHeight(),
            'the grid reserves the progress row either way',
        );
        self::assertSame(
            substr_count($boxedResume->render(), "\n"),
            substr_count($boxedPlain->render(), "\n"),
            'a resume card and a plain card in the same grid render the same number of rows',
        );
    }
}
