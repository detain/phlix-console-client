<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Screen;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\Dto\MediaItem;
use Phlix\Console\I18n\Lang;
use Phlix\Console\Media\SiblingsHuntSeed;
use Phlix\Console\Msg\ShowToastMsg;
use Phlix\Console\Msg\SiblingsLoadedMsg;
use Phlix\Console\Screen\PlayerScreen;
use Phlix\Console\Tests\Api\FakeTransport;
use Phlix\Console\Tests\Support\FakeDecoder;
use PHPUnit\Framework\TestCase;
use SugarCraft\Core\AsyncCmd;
use SugarCraft\Core\BatchMsg;
use SugarCraft\Core\Msg;
use SugarCraft\Toast\ToastType;
use SugarCraft\Video\Decode\RgbFrame;
use SugarCraft\Video\Player;
use Phlix\Console\Tests\Support\PromiseHarness;

/**
 * Handler and emission coverage for SiblingsLoadedMsg [S-msg-17,
 * phlix-console-msg-014].
 *
 * The carrier previously had zero behavior tests. These pin the handler arms
 * (a located window stores the list and index with no command; the
 * locate-failed window additionally toasts the player.episode_locate_failed
 * sentence) and the real emission path: an episode item's init batch must
 * query the season page through the media endpoint and resolve the
 * three-slot sibling window around the current episode.
 */
final class PlayerScreenSiblingsTest extends TestCase
{
    use PromiseHarness;

    protected function setUp(): void
    {
        \SugarCraft\Core\I18n\T::reset();
    }

    protected function tearDown(): void
    {
        \SugarCraft\Core\I18n\T::reset();
    }

    public function testALocatedSiblingWindowStoresStateWithoutDispatching(): void
    {
        $screen = $this->screen();
        $siblings = [$this->episode('e1'), $this->episode('e2')];

        [$next, $cmd] = $screen->update(new SiblingsLoadedMsg('m1', $siblings, 1));

        self::assertNull($cmd, 'a located window is a pure state transition');
        self::assertSame($siblings, self::prop($next, 'siblings'));
        self::assertSame(1, self::prop($next, 'currentIndex'));
        self::assertNull(self::prop($screen, 'siblings'), 'the original screen is never mutated');
        self::assertSame(-1, self::prop($screen, 'currentIndex'), 'the original keeps its sentinel index');
    }

    public function testTheLocateFailedWindowStoresAndToastsTheFailure(): void
    {
        $screen = $this->screen();

        [$next, $cmd] = $screen->update(new SiblingsLoadedMsg('m1', [], -1));

        self::assertInstanceOf(\Closure::class, $cmd, 'the exhausted season must surface to the user');
        self::assertSame([], self::prop($next, 'siblings'));
        self::assertSame(-1, self::prop($next, 'currentIndex'));

        $msgs = $this->runBatch($cmd);
        self::assertCount(1, $msgs);
        self::assertInstanceOf(ShowToastMsg::class, $msgs[0]);
        self::assertSame(ToastType::Error, $msgs[0]->type);
        self::assertSame(Lang::t('player.episode_locate_failed'), $msgs[0]->message);
    }

    public function testTheInitBatchEmitsTheSiblingWindowForAnEpisodeItem(): void
    {
        $transport = (new FakeTransport())
            ->json(200, [
                'item_id' => 'e1',
                'intro_marker' => null,
                'outro_marker' => null,
                'chapters' => [],
                'skip_button_spec' => null,
            ])                                                     // markers leg
            ->json(200, ['items' => []])                            // resume leg
            ->json(200, ['playback_info' => ['audio_tracks' => [], 'subtitle_tracks' => []]]) // tracks leg
            ->json(200, [
                'items' => [$this->episodeRow('e1', 'Ep 1'), $this->episodeRow('e2', 'Ep 2')],
                'total' => 2,
                'limit' => 100,
                'offset' => 0,
            ]);                                                    // season page leg

        $screen = $this->screen($transport, episode: true);
        $msgs = $this->runBatch($screen->init());

        $carriers = array_values(array_filter(
            $msgs,
            static fn (Msg $m): bool => $m instanceof SiblingsLoadedMsg,
        ));
        self::assertCount(1, $carriers, 'exactly one sibling window from the init batch');
        self::assertCount(2, $carriers[0]->siblings);
        self::assertSame(0, $carriers[0]->currentIndex, 'the current episode is first in a season-start window');
        self::assertSame(0, $carriers[0]->pageOffset, 'the window states the season page it resolved on');
        self::assertSame(0, $carriers[0]->pageIndex, 'and the index within that page');

        [$next] = $screen->update($carriers[0]);
        self::assertSame(0, self::prop($next, 'currentIndex'));
        self::assertContains('e1', array_map(static fn (MediaItem $i): string => $i->id, self::prop($next, 'siblings')));

        self::assertSame(4, $transport->requestCount(), 'the season page ride costs one season query');
    }

    // ---- mediaId stamp + guard [review console-msg-009] ------------------

    /**
     * The producer law: the init batch's sibling hunt stamps the window with
     * the episode it walked for, so the arm can tell its own season from a
     * late answer about an episode the player left.
     */
    public function testTheSiblingHuntStampsTheWindowWithTheEpisodeItWalkedFor(): void
    {
        $transport = (new FakeTransport())
            ->json(200, [
                'item_id' => 'e1',
                'intro_marker' => null,
                'outro_marker' => null,
                'chapters' => [],
                'skip_button_spec' => null,
            ])                                                     // markers leg
            ->json(200, ['items' => []])                            // resume leg
            ->json(200, ['playback_info' => ['audio_tracks' => [], 'subtitle_tracks' => []]]) // tracks leg
            ->json(200, [
                'items' => [$this->episodeRow('e1', 'Ep 1'), $this->episodeRow('e2', 'Ep 2')],
                'total' => 2,
                'limit' => 100,
                'offset' => 0,
            ]);                                                    // season page leg

        $screen = $this->screen($transport, episode: true);
        $msgs = $this->runBatch($screen->init());

        $carriers = array_values(array_filter(
            $msgs,
            static fn (Msg $m): bool => $m instanceof SiblingsLoadedMsg,
        ));
        self::assertCount(1, $carriers);
        self::assertSame('e1', $carriers[0]->mediaId, 'the window names the episode the hunt was run for');
    }

    /**
     * The guard law: a player drops a season window hunted for a different
     * episode — the advanced-player shape the App routes to the TOP screen.
     */
    public function testASiblingWindowForAnotherEpisodeIsDropped(): void
    {
        $screen = $this->screen();

        [$next, $cmd] = $screen->update(new SiblingsLoadedMsg('someone-else', [$this->episode('e1')], 0));

        self::assertSame($screen, $next, 'a stray window never mutates the receiver');
        self::assertNull($cmd, 'and never toasts');
        self::assertNull(self::prop($next, 'siblings'), 'the up-next queue stays unwritten');
        self::assertSame(-1, self::prop($next, 'currentIndex'));

        [$fed] = $screen->update(new SiblingsLoadedMsg('m1', [$this->episode('e1')], 0));
        self::assertNotNull(self::prop($fed, 'siblings'), 'the guard is not a blanket drop');
    }

    /**
     * The acceptance shape: the viewer advances (PlayNextMsg swaps in a new
     * player) while the previous episode's sibling hunt is still in flight;
     * the late window must leave the NEW player's season row untouched.
     */
    public function testASiblingWindowResolvingAfterAnAdvanceLeavesTheNewPlayerUntouched(): void
    {
        // The advance has already swapped in a fresh player for e2, and e2's
        // own hunt has already landed its window.
        $newScreen = $this->screen(null, episode: true, id: 'e2');
        $own = new SiblingsLoadedMsg('e2', [$this->episode('e2')], 0);
        [$newScreen] = $newScreen->update($own);
        self::assertNotNull(self::prop($newScreen, 'siblings'), 'precondition: the new player holds e2\'s row');

        // The old player (e1) ran its hunt; the settled window is stamped e1.
        $stray = new SiblingsLoadedMsg('e1', [$this->episode('e1'), $this->episode('e2')], 0);

        [$next, $cmd] = $newScreen->update($stray);

        self::assertSame($newScreen, $next, 'the new player is not painted with the old hunt\'s window');
        self::assertNull($cmd, 'and no locate-failure toast rides the drop');
        self::assertSame($own->siblings, self::prop($next, 'siblings'), 'the new player\'s season row is untouched');
        self::assertSame(0, self::prop($next, 'currentIndex'));
    }

    // ---- helpers --------------------------------------------------------

    private function screen(?FakeTransport $transport = null, bool $episode = false, string $id = 'e1'): PlayerScreen
    {
        $transport ??= new FakeTransport();
        $api = new ApiClient('https://srv', $transport);

        $row = $episode
            ? $this->episodeRow($id, 'Ep ' . substr($id, -1))
            : ['id' => 'm1', 'name' => 'The Matrix', 'type' => 'movie', 'stream_url' => 'https://srv/media/m1/stream?exp=1&sig=abc'];

        $decoder = new FakeDecoder($this->frames());
        $factory = static fn (string $url, int $c, int $r): Player => Player::fromDecoder(
            $decoder,
            fps: 24.0,
            totalFrames: 2400,
            cellsW: $c,
            cellsH: $r,
            videoPath: '/fake',
            paused: true,
        );

        return new PlayerScreen(
            MediaItem::fromArray($row),
            'https://srv',
            $api,
            $factory,
            new \Phlix\Console\Api\SyncPlay\SyncPlayService($api),
            cols: 80,
            rows: 24,
        );
    }

    /** @return array<string, mixed> */
    private function episodeRow(string $id, string $name): array
    {
        return [
            'id' => $id,
            'name' => $name,
            'type' => 'episode',
            'parent_id' => 's0',
            'stream_url' => 'https://srv/media/' . $id . '/stream?exp=1&sig=abc',
        ];
    }

    private function episode(string $id): MediaItem
    {
        return MediaItem::fromArray($this->episodeRow($id, 'Ep ' . substr($id, -1)));
    }

    /** @return mixed */
    private static function prop(PlayerScreen $screen, string $name): mixed
    {
        return (new \ReflectionProperty(PlayerScreen::class, $name))->getValue($screen);
    }

    /** @return list<RgbFrame> */
    private function frames(int $count = 60): array
    {
        $frames = [];
        for ($i = 0; $i < $count; $i++) {
            $frames[] = new RgbFrame(str_repeat("\x20\x30\x40", 64), 8, 8);
        }

        return $frames;
    }

    /**
     * @return list<Msg>
     */
    private function runBatch(?\Closure $cmd): array
    {
        if ($cmd === null) {
            return [];
        }

        $result = $cmd();
        $children = $result instanceof BatchMsg ? $result->cmds : [$cmd];

        $msgs = [];
        foreach ($children as $child) {
            $msg = $this->runCmd($child);
            if ($msg !== null) {
                $msgs[] = $msg;
            }
        }

        return $msgs;
    }

    private function runCmd(\Closure $cmd): ?Msg
    {
        $result = $cmd();
        if ($result instanceof AsyncCmd) {
            $msg = $this->hAwait($result->promise);
            if ($msg instanceof \Throwable) {
                throw $msg;
            }

            return $msg;
        }

        return $result instanceof Msg ? $result : null;
    }
}
