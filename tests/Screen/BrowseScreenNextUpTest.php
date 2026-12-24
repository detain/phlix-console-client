<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Screen;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\Dto\AuthUser;
use Phlix\Console\Api\Dto\MediaItem;
use Phlix\Console\I18n\Lang;
use Phlix\Console\Media\PosterLoader;
use Phlix\Console\Msg\LibrariesLoadedMsg;
use Phlix\Console\Msg\NextUpFailedMsg;
use Phlix\Console\Msg\NextUpLoadedMsg;
use Phlix\Console\Screen\BrowseScreen;
use Phlix\Console\Store\FavoritesStore;
use Phlix\Console\Store\LibrariesStore;
use Phlix\Console\Store\MediaStore;
use Phlix\Console\Tests\Api\FakeTransport;
use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use React\Promise\PromiseInterface;
use SugarCraft\Core\AsyncCmd;
use SugarCraft\Core\BatchMsg;
use SugarCraft\Core\Msg;
use SugarCraft\Image\Mosaic;

/**
 * Red-path and emission coverage for the next-up rail carriers [S-msg-17,
 * phlix-console-msg-014]: NextUpLoadedMsg and NextUpFailedMsg previously had
 * zero behavior tests. These pin the three handler arms (empty renders no
 * rail, populated builds the "up-next" rail, failure clears a seeded rail)
 * and both fetch arms (the init batch's next-up leg emits Loaded on resolve
 * and Failed on reject, carrying the browse.load_failed sentence).
 */
final class BrowseScreenNextUpTest extends TestCase
{
    protected function setUp(): void
    {
        \SugarCraft\Core\I18n\T::reset();
    }

    protected function tearDown(): void
    {
        \SugarCraft\Core\I18n\T::reset();
    }

    private function screenWith(FakeTransport $transport): BrowseScreen
    {
        $api = new ApiClient('https://srv', $transport);

        return new BrowseScreen(
            AuthUser::fromArray(['id' => 'u', 'username' => 'joe', 'display_name' => 'Joe Huss']),
            new LibrariesStore($api),
            new MediaStore($api),
            new FavoritesStore($api),
            new PosterLoader(Mosaic::halfBlock()),
            'https://srv',
            cols: 120,
            rows: 40,
        );
    }

    /** @return list<MediaItem> */
    private function items(string ...$ids): array
    {
        $items = [];
        foreach ($ids as $id) {
            $items[] = MediaItem::fromArray([
                'id' => $id,
                'name' => 'Item ' . $id,
                'type' => 'movie',
                'poster_url' => null,
            ]);
        }

        return $items;
    }

    public function testAnEmptyNextUpResultRendersNoRail(): void
    {
        $screen = $this->screenWith(new FakeTransport());

        [$next, $cmd] = $screen->update(new NextUpLoadedMsg([]));

        self::assertSame($screen, $next, 'an empty next-up list must not rebuild the screen');
        self::assertNull($cmd, 'no rail means no poster batch either');
        self::assertNotContains('up-next', $screen->railIds());
    }

    public function testAPopulatedNextUpResultBuildsTheUpNextRail(): void
    {
        $screen = $this->screenWith(new FakeTransport());

        [$next, $cmd] = $screen->update(new NextUpLoadedMsg($this->items('n1')));

        self::assertNotSame($screen, $next, 'the rail is carried on a cloned screen');
        self::assertNull($cmd, 'poster-less cards schedule no poster loads');
        self::assertSame(['up-next'], $next->railIds());
        self::assertCount(1, $next->rail('up-next')?->cards ?? []);
    }

    public function testANextUpFailureClearsASeededRail(): void
    {
        $screen = $this->screenWith(new FakeTransport());
        [$seeded] = $screen->update(new NextUpLoadedMsg($this->items('n1')));
        self::assertSame(['up-next'], $seeded->railIds(), 'precondition: the rail exists');

        [$next, $cmd] = $seeded->update(new NextUpFailedMsg('could not load'));

        self::assertNull($cmd, 'the failure arm only rewrites state');
        self::assertSame([], $next->railIds(), 'a failed next-up fetch must drop the stale rail');
        self::assertNull($next->rail('up-next'));
    }

    public function testTheInitBatchEmitsTheLoadedCarrierForTheNextUpLeg(): void
    {
        $transport = (new FakeTransport())
            ->json(200, ['items' => []])                                   // continue-watching
            ->json(200, ['items' => []])                                   // most-watched
            ->json(200, ['items' => [['id' => 'n1', 'name' => 'Next One', 'type' => 'movie', 'poster_url' => null]]]) // next-up
            ->json(200, ['libraries' => []]);                              // libraries

        $screen = $this->screenWith($transport);
        $msgs = $this->runBatch($screen->init());

        $carriers = array_values(array_filter(
            $msgs,
            static fn (Msg $m): bool => $m instanceof NextUpLoadedMsg,
        ));
        self::assertCount(1, $carriers, 'exactly one loaded carrier for the next-up leg');
        self::assertCount(1, $carriers[0]->items);

        foreach ($msgs as $msg) {
            [$screen] = $screen->update($msg);
        }
        self::assertSame(['up-next'], $screen->railIds(), 'feeding the batch lands the rail');
    }

    public function testTheInitBatchEmitsTheFailedCarrierWhenTheNextUpLegDies(): void
    {
        $transport = (new FakeTransport())
            ->json(200, ['items' => []])                                   // continue-watching
            ->json(200, ['items' => []])                                   // most-watched
            ->fail(new \RuntimeException('up-next exploded'))             // next-up
            ->json(200, ['libraries' => []]);                              // libraries

        $screen = $this->screenWith($transport);
        $msgs = $this->runBatch($screen->init());

        $carriers = array_values(array_filter(
            $msgs,
            static fn (Msg $m): bool => $m instanceof NextUpFailedMsg,
        ));
        self::assertCount(1, $carriers, 'the reject arm must emit the failed carrier');
        self::assertSame(
            Lang::t('browse.load_failed', ['section' => Lang::t('browse.rail_up_next')]),
            $carriers[0]->reason,
            'the failure carries the browse.load_failed sentence for the up-next rail',
        );

        [$next] = $screen->update($carriers[0]);
        self::assertNotContains('up-next', $next->railIds(), 'a failed leg leaves no rail behind');
    }

    // ---- helpers (same shape as BrowseScreenTest's) ---------------------

    /**
     * Run a Cmd::batch (or single Cmd), resolving async children, and collect
     * the non-null Msgs they produce.
     *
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
            return $this->await($result->promise);
        }

        return $result instanceof Msg ? $result : null;
    }

    private function await(PromiseInterface $promise, float $timeout = 5.0): mixed
    {
        $state = ['done' => false, 'value' => null, 'error' => null];
        $timer = null;
        // Cancelling the safety timer on settle is essential: otherwise the
        // loop's stream_select stays blocked on that far-future timer for the
        // whole timeout after stop() when there's no other stream activity.
        $settle = static function () use (&$timer): void {
            if ($timer !== null) {
                Loop::cancelTimer($timer);
                $timer = null;
            }
            Loop::stop();
        };
        $promise->then(
            function ($v) use (&$state, $settle): void {
                $state['value'] = $v;
                $state['done'] = true;
                $settle();
            },
            function ($e) use (&$state, $settle): void {
                $state['error'] = $e;
                $state['done'] = true;
                $settle();
            },
        );

        if (!$state['done']) {
            $timer = Loop::addTimer($timeout, static fn () => Loop::stop());
            Loop::run();
            if ($timer !== null) {
                Loop::cancelTimer($timer);
            }
        }

        if (!$state['done']) {
            throw new \RuntimeException('cmd did not settle in time');
        }
        if ($state['error'] !== null) {
            throw $state['error'];
        }

        return $state['value'];
    }
}
