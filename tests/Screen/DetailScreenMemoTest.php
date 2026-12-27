<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Screen;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\Dto\MediaItem;
use Phlix\Console\Api\Dto\MediaRatings;
use Phlix\Console\Api\Dto\Rating;
use Phlix\Console\I18n\Lang;
use Phlix\Console\Media\PosterLoader;
use Phlix\Console\Msg\DetailLoadedMsg;
use Phlix\Console\Msg\DownloadTickMsg;
use Phlix\Console\Msg\FavoriteToggleDoneMsg;
use Phlix\Console\Msg\LikeToggleDoneMsg;
use Phlix\Console\Msg\RatingsLoadedMsg;
use Phlix\Console\Msg\SimilarLoadedMsg;
use Phlix\Console\Msg\WatchedToggleDoneMsg;
use Phlix\Console\Screen\DetailScreen;
use Phlix\Console\Store\FavoritesStore;
use Phlix\Console\Store\MediaStore;
use Phlix\Console\Tests\Api\FakeTransport;
use Phlix\Console\Tests\Support\PromiseHarness;
use Phlix\Console\Ui\Theme;
use PHPUnit\Framework\TestCase;
use SugarCraft\Core\AsyncCmd;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Image\Mosaic;

/**
 * [step S-screens-017 / finding console-screens-019] DetailScreen's leaf
 * metadata column is memoized with the RowMemoized idiom: view() runs every
 * frame, and an unchanged frame must recompose ZERO rows (the built-once
 * rowBuildCount() pin), while every mutation the column paints — watch/like/
 * rating/favorite changes, a scroll, a cursor move on the similar rail, the
 * play notice, a download tick, a resize, a re-theme — invalidates the memo
 * so the next frame rebuilds exactly once.
 */
final class DetailScreenMemoTest extends TestCase
{
    use PromiseHarness;

    private ?FakeTransport $transport = null;

    private function screenWith(FakeTransport $transport, string $base = 'https://srv', int $cols = 120, int $rows = 40): DetailScreen
    {
        $this->transport = $transport;
        $api = new ApiClient($base, $transport);

        return new DetailScreen(
            'm1',
            'The Matrix',
            new MediaStore($api),
            new FavoritesStore($api),
            new PosterLoader(Mosaic::halfBlock()),
            $api->baseUrl(),
            cols: $cols,
            rows: $rows,
        );
    }

    /** The `{ "item": { … } }` detail envelope, with sensible movie defaults. */
    private function detailResponse(array $overrides = []): array
    {
        return ['item' => array_merge([
            'id' => 'm1',
            'name' => 'The Matrix',
            'type' => 'movie',
            'year' => 1999,
            'rating' => 'R',
            'runtime' => 136,
            'genres' => ['Action', 'Sci-Fi'],
            'overview' => 'A hacker discovers the shocking truth about his reality.',
            'poster_url' => null,
            'stream_url' => 'https://srv/media/m1/stream?sig=x',
        ], $overrides)];
    }

    /** Load a leaf item into the screen (init → DetailLoadedMsg → update). */
    private function loaded(array $overrides = []): DetailScreen
    {
        $transport = (new FakeTransport())->json(200, $this->detailResponse($overrides));
        $screen = $this->screenWith($transport);
        $msg = $this->runCmd($screen->init());
        self::assertInstanceOf(DetailLoadedMsg::class, $msg);

        return $screen->update($msg)[0];
    }

    private function runCmd(\Closure $cmd): ?Msg
    {
        $result = $cmd();
        if ($result instanceof AsyncCmd) {
            $msg = $this->hAwait($result->promise);
            if ($msg instanceof \Throwable) {
                throw $msg;
            }

            return $msg instanceof Msg ? $msg : null;
        }

        return $result instanceof Msg ? $result : null;
    }

    // ---- the zero-rebuild pin ------------------------------------------

    public function testRepeatedViewWithNoMutationRecomposesZeroRows(): void
    {
        $loaded = $this->loaded();

        $first = $loaded->view();
        self::assertSame(1, $loaded->rowBuildCount(), 'the first leaf frame builds the column once');

        for ($frame = 0; $frame < 10; $frame++) {
            self::assertSame($first, $loaded->view(), 'a re-frame rides the memo — byte-identical output');
        }

        self::assertSame(1, $loaded->rowBuildCount(), 'ten further frames compose zero metadata rows');
    }

    // ---- invalidation: watch / like / rating / favorite -----------------

    public function testAWatchedChangeInvalidatesTheMemo(): void
    {
        $loaded = $this->loaded();
        $loaded->view();
        $before = $loaded->rowBuildCount();

        // The optimistic press changes what the meta line paints (pending ✓…).
        [$pending] = $loaded->update(new KeyMsg(KeyType::Char, 'w'));
        $pendingView = $pending->view();
        self::assertSame($before + 1, $pending->rowBuildCount(), 'the optimistic flip recomposes once');
        self::assertStringContainsString('✓', $pendingView, 'the watched marker renders');

        // The server echo changes it again (settled ✓, no pending trail).
        [$settled] = $pending->update(new WatchedToggleDoneMsg('m1', true));
        $settledView = $settled->view();
        self::assertSame(
            $pending->rowBuildCount() + 1,
            $settled->rowBuildCount(),
            'the authoritative echo recomposes once',
        );
        self::assertNotSame($pendingView, $settledView, 'the settled line differs from the pending one');

        // And after the echo, re-frames are free again.
        $builds = $settled->rowBuildCount();
        $settled->view();
        $settled->view();
        self::assertSame($builds, $settled->rowBuildCount(), 'post-change re-frames build nothing');
    }

    public function testALikeChangeInvalidatesTheMemo(): void
    {
        $loaded = $this->loaded();
        $loaded->view();
        $before = $loaded->rowBuildCount();

        [$pending] = $loaded->update(new KeyMsg(KeyType::Char, 'l'));
        $pending->view();
        self::assertSame($before + 1, $pending->rowBuildCount(), 'the optimistic like recomposes once');
        self::assertStringContainsString('👍', $pending->view());

        [$settled] = $pending->update(new LikeToggleDoneMsg('m1', 2));
        $settled->view();
        self::assertSame($pending->rowBuildCount() + 1, $settled->rowBuildCount(), 'the like echo recomposes once');
    }

    public function testARatingLandingInvalidatesTheMemo(): void
    {
        $loaded = $this->loaded();
        $loaded->view();
        $before = $loaded->rowBuildCount();

        $ratings = new MediaRatings(
            itemId: 'm1',
            ratings: [new Rating(id: 7, mediaItemId: 'm1', source: 'tmdb', type: 'average', score: 8.1, votes: 10)],
            aggregateScore: null,
        );
        [$withRating] = $loaded->update(new RatingsLoadedMsg($ratings));
        $view = $withRating->view();

        self::assertSame($before + 1, $withRating->rowBuildCount(), 'the badge landing recomposes once');
        self::assertStringContainsString('8.1/10', $view, 'the TMDB badge renders in the metadata column');
    }

    public function testAFavoriteChangeInvalidatesTheMemo(): void
    {
        $loaded = $this->loaded();
        $loaded->view();
        $before = $loaded->rowBuildCount();

        [$pending] = $loaded->update(new KeyMsg(KeyType::Char, 'f'));
        $pending->view();
        self::assertSame($before + 1, $pending->rowBuildCount(), 'the optimistic favorite recomposes once');
        self::assertStringContainsString('♥', $pending->view());

        [$settled] = $pending->update(new FavoriteToggleDoneMsg('m1', true));
        $settled->view();
        self::assertSame($pending->rowBuildCount() + 1, $settled->rowBuildCount(), 'the favorite echo recomposes once');
    }

    // ---- invalidation: the other column inputs --------------------------

    public function testASynopsisScrollInvalidatesTheMemo(): void
    {
        // Long enough that the rendered rows exceed the viewport even after
        // the header block is paid for — a short overview clamps at 0 and the
        // press is a no-op, which is not what this arm is pinning. The unique
        // first line matters too: a pure repeated-word overview wraps into
        // byte-identical rows, so a one-row scroll would move nothing.
        $loaded = $this->loaded(['overview' => 'MARKER-ONE ' . str_repeat('word ', 2000)]);
        $top = $loaded->view();
        self::assertStringContainsString('MARKER-ONE', $top, 'the first frame shows the synopsis from the top');

        [$down] = $loaded->update(new KeyMsg(KeyType::Down));
        $scrolled = $down->view();

        self::assertSame($loaded->rowBuildCount() + 1, $down->rowBuildCount(), 'the scroll recomposes once');
        self::assertNotSame($top, $scrolled, 'the window actually moved');
        self::assertStringNotContainsString('MARKER-ONE', $scrolled, 'the first line scrolled off the top');

        $builds = $down->rowBuildCount();
        $down->view();
        self::assertSame($builds, $down->rowBuildCount(), 'the scrolled position then rides the memo');
    }

    public function testASimilarRailCursorMoveInvalidatesTheMemo(): void
    {
        $similar = [
            MediaItem::fromArray(['id' => 'x1', 'name' => 'First Similar', 'type' => 'movie']),
            MediaItem::fromArray(['id' => 'x2', 'name' => 'Second Similar', 'type' => 'movie']),
        ];
        [$withRail] = $this->loaded()->update(new SimilarLoadedMsg('m1', $similar));
        $withRail->view();
        $before = $withRail->rowBuildCount();

        [$moved] = $withRail->update(new KeyMsg(KeyType::Left));
        $view = $moved->view();

        self::assertSame($before + 1, $moved->rowBuildCount(), 'the ▶ cursor rides INSIDE the column, so its move rebuilds');
        self::assertStringContainsString('Second Similar', $view, 'the wrapped cursor landed on the last item');
    }

    public function testThePlayNoticeInvalidatesTheMemo(): void
    {
        $loaded = $this->loaded(['stream_url' => null]);
        $loaded->view();
        $before = $loaded->rowBuildCount();

        [$notice] = $loaded->update(new KeyMsg(KeyType::Char, 'p'));
        $view = $notice->view();

        self::assertSame($before + 1, $notice->rowBuildCount(), 'the notice line is part of the column');
        self::assertStringContainsString('no playable source', $view);
    }

    public function testADownloadTickInvalidatesTheMemo(): void
    {
        [$busy] = $this->loaded()->update(new KeyMsg(KeyType::Char, 'd'));
        $busy->view();
        self::assertStringContainsString('Download in progress', $busy->view());
        $before = $busy->rowBuildCount();

        // The heartbeat samples the live counter; the sampled bytes ride the
        // actions line, so the tick must recompose exactly once.
        $busy->downloadProgress()->report(1024, 4096);
        [$ticked] = $busy->update(new DownloadTickMsg('m1', $busy->downloadEpoch()));
        $view = $ticked->view();

        self::assertSame($before + 1, $ticked->rowBuildCount(), 'a sampled tick recomposes once');
        self::assertStringContainsString('Downloading', $view, 'the progress line replaced the bare busy marker');
    }

    public function testAResizeInvalidatesTheMemo(): void
    {
        $loaded = $this->loaded();
        $loaded->view();
        $before = $loaded->rowBuildCount();

        [$resized] = $loaded->update(new WindowSizeMsg(90, 30));
        $resized->view();

        self::assertSame($before + 1, $resized->rowBuildCount(), 'the clone carries the warm memo but the width moved — rebuild once');

        $builds = $resized->rowBuildCount();
        $resized->view();
        self::assertSame($builds, $resized->rowBuildCount(), 'the new geometry then rides the memo');
    }

    public function testAReThemeInvalidatesTheMemo(): void
    {
        $loaded = $this->loaded();
        $loaded->view();
        $before = $loaded->rowBuildCount();

        $restyled = $loaded->withTheme(Theme::daylight());
        $restyled->view();

        self::assertSame($before + 1, $restyled->rowBuildCount(), 'the theme id rides the key — a re-theme recomposes once');
    }

    // ---- non-leaf frames never build the column -------------------------

    public function testAContainerScreenBuildsNoMetadataColumn(): void
    {
        [$loaded] = (function (): array {
            $screen = $this->screenWith((new FakeTransport())->json(200, $this->detailResponse(['type' => 'series'])));
            $msg = $this->runCmd($screen->init());

            return $screen->update($msg);
        })();

        $loaded->view();
        $loaded->view();

        self::assertTrue($loaded->isContainer());
        self::assertSame(0, $loaded->rowBuildCount(), 'the grid path never enters the metadata memo');
    }

    public function testTheCatalogStillResolvesTheActionsHint(): void
    {
        // Guard for the memo key's only catalog-adjacent input: the actions
        // line is composed inside the memo, so its text must still appear
        // byte-identical on a warm re-frame after a cold first build.
        $loaded = $this->loaded();
        $first = $loaded->view();
        $second = $loaded->view();

        self::assertStringContainsString(Lang::t('detail.actions_hint'), $first);
        self::assertSame($first, $second);
    }
}
