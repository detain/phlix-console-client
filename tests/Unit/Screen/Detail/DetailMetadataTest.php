<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Unit\Screen\Detail;

use Phlix\Console\Api\Dto\CastMember;
use Phlix\Console\Api\Dto\MediaItem;
use Phlix\Console\Api\Dto\MediaRatings;
use Phlix\Console\Api\Dto\Rating;
use Phlix\Console\I18n\Lang;
use Phlix\Console\Screen\Detail\DetailMetadata;
use Phlix\Console\Screen\Detail\DownloadState;
use Phlix\Console\Ui\Theme;
use PHPUnit\Framework\TestCase;

/**
 * The metadata seam [step S-screens-022] tested on its own: the leaf
 * column's state (reaction flags and their revert slots, the ratings and
 * the optimistic-set math, the play notice, the similar rail, the synopsis
 * scroll) and the renderers that compose it, without a screen, a poster
 * loader or a transport. The DetailScreen suite covers the same laws
 * end-to-end through update(); this file pins them at the seam itself.
 */
final class DetailMetadataTest extends TestCase
{
    private const WIDTH = 60;
    private const BODY_ROWS = 30;

    private function metadata(): DetailMetadata
    {
        return new DetailMetadata('m1');
    }

    private function item(array $overrides = []): MediaItem
    {
        return new MediaItem(
            id: 'm1',
            name: $overrides['name'] ?? 'Blade Runner',
            sortTitle: '',
            type: $overrides['type'] ?? 'movie',
            path: null,
            posterUrl: null,
            posterSrcset: null,
            genres: $overrides['genres'] ?? ['Sci-Fi'],
            year: $overrides['year'] ?? 1982,
            rating: null,
            runtime: $overrides['runtime'] ?? 117,
            duration: null,
            overview: $overrides['overview'] ?? 'A blade runner must pursue replicants.',
            cast: $overrides['cast'] ?? null,
            crew: $overrides['crew'] ?? null,
            parentId: null,
            seasonNumber: $overrides['seasonNumber'] ?? null,
            episodeNumber: $overrides['episodeNumber'] ?? null,
            episodeTitle: $overrides['episodeTitle'] ?? null,
            streamUrl: null,
            createdAt: null,
            updatedAt: null,
        );
    }

    private function similar(int $count): array
    {
        $items = [];
        for ($i = 1; $i <= $count; $i++) {
            $items[] = new MediaItem(
                id: "s{$i}",
                name: sprintf('Similar %02d', $i),
                sortTitle: '',
                type: 'movie',
                path: null,
                posterUrl: null,
                posterSrcset: null,
                genres: [],
                year: 2000 + $i,
                rating: null,
                runtime: null,
                duration: null,
                overview: null,
                cast: null,
                crew: null,
                parentId: 'm1',
                seasonNumber: null,
                episodeNumber: null,
                episodeTitle: null,
                streamUrl: null,
                createdAt: null,
                updatedAt: null,
            );
        }

        return $items;
    }

    // ---- reaction state ----------------------------------------------------

    public function testAFreshSeamHasNoFlagsAndNoPendingSlots(): void
    {
        $meta = $this->metadata();

        self::assertNull($meta->isFavorited());
        self::assertNull($meta->favoriteRevert());
        self::assertNull($meta->isWatched());
        self::assertNull($meta->watchedRevert());
        self::assertNull($meta->likeLevel());
        self::assertNull($meta->likeRevert());
        self::assertNull($meta->ratings());
        self::assertNull($meta->previousRatings());
        self::assertFalse($meta->showsPlayNotice());
        self::assertFalse($meta->hasSimilar());
        self::assertSame(0, $meta->synopsisScroll());
    }

    public function testWithersAreImmutableAndIndependent(): void
    {
        $meta = $this->metadata();
        $flipped = $meta->withFavorite(true, false);

        self::assertNull($meta->isFavorited(), 'the original frame is untouched');
        self::assertTrue($flipped->isFavorited());
        self::assertFalse($flipped->favoriteRevert(), 'the revert slot holds the PRE value [review console__screens-024]');

        // A stacked watched press cannot clobber the favorite slot.
        $stacked = $flipped->withWatched(true, false);
        self::assertTrue($stacked->isFavorited(), 'the favorite flip survives the watched press');
        self::assertFalse($stacked->favoriteRevert());
    }

    public function testServerStateSupersedesInFlightSlots(): void
    {
        $pending = $this->metadata()
            ->withFavorite(true, false)
            ->withWatched(true, false)
            ->withLike(2, 0);

        $loaded = $pending->withServerState(false, true, -2);

        self::assertFalse($loaded->isFavorited(), 'the fresh load wins over the optimistic flip');
        self::assertTrue($loaded->isWatched());
        self::assertSame(-2, $loaded->likeLevel());
        self::assertNull($loaded->favoriteRevert(), 'every in-flight slot drops so a late result cannot overwrite the truth');
        self::assertNull($loaded->watchedRevert());
        self::assertNull($loaded->likeRevert());
    }

    // ---- ratings math --------------------------------------------------------

    public function testRatedOptimisticallyMintsAUserRatingOnTheMediaId(): void
    {
        $meta = $this->metadata()->ratedOptimistically(4);

        self::assertSame(4.0, $meta->ratings()?->userRating()?->score, 'the score lands optimistically');
        self::assertSame('m1', $meta->ratings()?->itemId, 'the seam stamps its own media id');
    }

    public function testRatedOptimisticallyReplacesAPreviousUserRating(): void
    {
        $meta = $this->metadata()->ratedOptimistically(4)->ratedOptimistically(7);

        $userRatings = array_values(array_filter(
            $meta->ratings()->ratings,
            static fn (Rating $r): bool => $r->source === 'user',
        ));
        self::assertCount(1, $userRatings, 'a re-set replaces, never stacks');
        self::assertSame(7.0, $userRatings[0]->score);
    }

    public function testClearedUserRatingDropsTheSlotAndKeepsTheSources(): void
    {
        $ratings = new MediaRatings('m1', [
            new Rating(id: 1, mediaItemId: 'm1', source: 'tmdb', type: 'average', score: 8.1, votes: 10),
            new Rating(id: 7, mediaItemId: 'm1', source: 'user', type: 'user', score: 6.0, votes: null),
        ], 8.1);

        $cleared = $this->metadata()->withRatings($ratings)->clearedUserRating();

        self::assertNull($cleared->ratings()?->userRating(), 'the user slot is gone');
        self::assertCount(1, $cleared->ratings()->ratings, 'the tmdb source rides on');
        self::assertSame(8.1, $cleared->ratings()->aggregateScore, 'the aggregate carries forward');

        $again = $cleared->clearedUserRating();
        self::assertSame($cleared, $again, 'clearing nothing returns the same frame');
    }

    public function testPreviousRatingsSnapshotRoundTrips(): void
    {
        $ratings = new MediaRatings('m1', [], null);
        $meta = $this->metadata()->withRatings($ratings);

        $armed = $meta->withPreviousRatings($meta->ratings());
        self::assertNotNull($armed->previousRatings());

        $settled = $armed->withPreviousRatings(null);
        self::assertNull($settled->previousRatings(), 'the confirm arm releases the slot');
        self::assertNotNull($settled->ratings(), 'and never touches the displayed ratings');
    }

    // ---- similar rail ----------------------------------------------------

    public function testTheSimilarCursorWrapsAtBothEnds(): void
    {
        $meta = $this->metadata()->withSimilar($this->similar(3));

        self::assertSame('s1', $meta->selectedSimilar()?->id);
        self::assertSame('s2', $meta->movedSimilar(1)->selectedSimilar()?->id);
        self::assertSame('s3', $meta->movedSimilar(-1)->selectedSimilar()?->id, 'left at the head wraps to the tail');
        self::assertSame('s3', $meta->movedSimilar(1)->movedSimilar(1)->selectedSimilar()?->id);
        self::assertSame('s1', $meta->movedSimilar(1)->movedSimilar(1)->movedSimilar(1)->selectedSimilar()?->id, 'right at the tail wraps to the head');
    }

    public function testASimilarLandingRewindsTheCursor(): void
    {
        $moved = $this->metadata()->withSimilar($this->similar(3))->movedSimilar(1);
        $reloaded = $moved->withSimilar($this->similar(2));

        self::assertSame('s1', $reloaded->selectedSimilar()?->id, 'a fresh rail starts at the top');
    }

    public function testAnEmptyRailSelectsNothingAndMovesNowhere(): void
    {
        $meta = $this->metadata();

        self::assertFalse($meta->hasSimilar());
        self::assertNull($meta->selectedSimilar());
        self::assertSame($meta, $meta->movedSimilar(1), 'a move over no rail is inert');
    }

    // ---- rendering -----------------------------------------------------------

    public function testTheColumnRendersTheHeaderSynopsisAndActionsLine(): void
    {
        $column = $this->metadata()->column(
            $this->item(),
            self::WIDTH,
            self::BODY_ROWS,
            Theme::nocturne(),
            DownloadState::idle('m1'),
        );

        self::assertStringContainsString('Blade Runner', $column, 'the title leads');
        self::assertStringContainsString('1982', $column, 'the year rides the meta line');
        self::assertStringContainsString('1h 57m', $column, 'the runtime is human');
        self::assertStringContainsString('A blade runner must pursue replicants.', $column, 'the synopsis paints');
        self::assertStringContainsString(Lang::t('detail.actions_hint'), $column, 'an idle chain shows the hint');
    }

    public function testTheActionsLineCarriesOneLiveNoticeAtATime(): void
    {
        $theme = Theme::nocturne();
        $item = $this->item();

        $busy = DownloadState::idle('m1')->launch();
        $column = $this->metadata()->column($item, self::WIDTH, self::BODY_ROWS, $theme, $busy);
        self::assertStringContainsString(Lang::t('detail.download_busy'), $column, 'the in-flight chain speaks [review console-screens-023]');

        $refused = $this->metadata()->withPlayNotice(true);
        $column = $refused->column($item, self::WIDTH, self::BODY_ROWS, $theme, $busy);
        self::assertStringContainsString(Lang::t('detail.play_notice'), $column, 'a refused play outranks the download marker');
        self::assertTrue($refused->showsPlayNotice());
    }

    public function testTheMetaLineTrailsPendingGlyphs(): void
    {
        $theme = Theme::nocturne();
        $item = $this->item();

        $idle = $this->metadata()->withServerState(true, true, 2);
        self::assertStringContainsString('♥', $idle->metaLine($item, self::WIDTH, $theme));
        self::assertStringContainsString('✓', $idle->metaLine($item, self::WIDTH, $theme));
        self::assertStringContainsString('👍', $idle->metaLine($item, self::WIDTH, $theme));
        self::assertStringNotContainsString('…', $idle->metaLine($item, self::WIDTH, $theme), 'confirmed flags trail nothing');

        $pending = $this->metadata()->withFavorite(true, false);
        self::assertStringContainsString('♥…', $pending->metaLine($item, self::WIDTH, $theme), 'an in-flight toggle trails the pending marker [review console__screens-024]');
    }

    public function testTheMetaLineRendersEpisodeStamps(): void
    {
        $line = $this->metadata()->metaLine(
            $this->item(['type' => 'episode', 'seasonNumber' => 1, 'episodeNumber' => 2, 'episodeTitle' => 'The Test', 'year' => null, 'runtime' => null]),
            self::WIDTH,
            Theme::nocturne(),
        );

        self::assertStringContainsString('S01E02', $line, 'the episode stamp replaces the bare type');
        self::assertStringContainsString('The Test', $line);
    }

    public function testTheCastBlockBillsTheChipAndCapsAtEight(): void
    {
        $cast = [];
        for ($i = 1; $i <= 10; $i++) {
            $cast[] = new CastMember("Cast Member {$i}", 'Role', null);
        }

        $lines = $this->metadata()->appendCastLines([], $this->item(['cast' => $cast]), self::WIDTH, Theme::nocturne());

        self::assertStringContainsString(Lang::t('detail.cast_label'), implode("\n", $lines));
        self::assertStringContainsString('Cast Member 8', implode("\n", $lines));
        self::assertStringNotContainsString('Cast Member 9', implode("\n", $lines), 'the block shows at most eight');
        $plain = (string) preg_replace('/\e\[[0-9;]*m/', '', implode("\n", $lines));
        self::assertStringContainsString(Lang::t('detail.more_cast', ['count' => 2]), $plain, 'the remainder counts itself');
    }

    public function testInitialsFoldToTwoCellsAcrossScripts(): void
    {
        $meta = $this->metadata();

        self::assertSame('RL', $meta->initials('Luke Robinson'));
        self::assertSame('MA', $meta->initials('Madonna'));
        self::assertSame('太花', $meta->initials('花佐 太郎'), 'CJK names keep CJK initials — the last part leads [review console__screens-052]');
        self::assertSame('DJ', $meta->initials('  John  Doe  '), 'surrounding whitespace is ignored; the last part leads');
    }

    public function testTheSynopsisScrollClampsAtTheLastPage(): void
    {
        $long = str_repeat('It rains. ', 200);
        $item = $this->item(['overview' => $long]);
        $meta = $this->metadata();

        $max = $meta->synopsisMaxScroll($item, self::WIDTH, self::BODY_ROWS, Theme::nocturne());
        self::assertGreaterThan(0, $max, 'a long synopsis is scrollable');

        $topped = $meta->withSynopsisScroll($max + 50);
        $column = $topped->column($item, self::WIDTH, self::BODY_ROWS, Theme::nocturne(), DownloadState::idle('m1'));
        self::assertStringNotContainsString('no_synopsis', $column);

        $blank = $this->metadata()->synopsisMaxScroll($this->item(['overview' => null]), self::WIDTH, self::BODY_ROWS, Theme::nocturne());
        self::assertSame(0, $blank, 'an item with no overview has no scroll room');
    }

    public function testTheRailSectionPaintsInsideTheColumn(): void
    {
        $column = $this->metadata()
            ->withSimilar($this->similar(2))
            ->column($this->item(), self::WIDTH, self::BODY_ROWS, Theme::nocturne(), DownloadState::idle('m1'));

        self::assertStringContainsString(Lang::t('detail.more_like_this'), $column);
        self::assertMatchesRegularExpression('/▶[^\n]*Similar 01/', $column, 'the rail cursor rides the selected row');
    }
}
