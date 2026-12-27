<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Screen;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\Dto\MediaItem;
use Phlix\Console\Api\Dto\Trickplay;
use Phlix\Console\Api\SyncPlay\SyncPlayService;
use Phlix\Console\Media\TrickplayCache;
use Phlix\Console\Msg\PlayerReadyMsg;
use Phlix\Console\Msg\TrickplayFailedMsg;
use Phlix\Console\Msg\TrickplayLoadedMsg;
use Phlix\Console\Screen\PlayerScreen;
use Phlix\Console\Tests\Api\FakeTransport;
use Phlix\Console\Tests\Support\FakeDecoder;
use PHPUnit\Framework\TestCase;
use SugarCraft\Core\AsyncCmd;
use SugarCraft\Core\BatchMsg;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Video\Decode\RgbFrame;
use SugarCraft\Video\Player;
use Phlix\Console\Tests\Support\PromiseHarness;

/**
 * Red-path and emission coverage for the trickplay scrub-preview carriers
 * [S-msg-17, phlix-console-msg-014]: TrickplayLoadedMsg and TrickplayFailedMsg
 * previously had zero behavior tests.
 *
 * The law these pins hold: the trickplay fetch is lazy (fired on the FIRST
 * scrub only, never on player init), it is one-shot (a second scrub spends no
 * second request), a loaded pair is stored for the scrubber strip, and a
 * failure is silently absorbed so the player still works without previews.
 */
final class PlayerScreenTrickplayTest extends TestCase
{
    use PromiseHarness;

    public function testTheFirstScrubFiresTheTrickplayFetchAndResolvesThePair(): void
    {
        $transport = (new FakeTransport())->json(200, ['sprite_url' => '/sp.png', 'timeline_url' => '/tl.json']);
        $screen = $this->readyScreen($transport);

        [$scrubbed, $cmd] = $screen->update(new KeyMsg(KeyType::Right));

        self::assertInstanceOf(\Closure::class, $cmd, 'the first scrub must schedule the lazy trickplay fetch');

        $msgs = $this->runBatch($cmd);
        $carriers = array_values(array_filter(
            $msgs,
            static fn (Msg $m): bool => $m instanceof TrickplayLoadedMsg,
        ));
        self::assertCount(1, $carriers);
        self::assertSame('/sp.png', $carriers[0]->trickplay->spriteUrl);
        self::assertSame('/tl.json', $carriers[0]->trickplay->timelineUrl);

        [$fed, $feedCmd] = $scrubbed->update($carriers[0]);
        self::assertNull($feedCmd, 'storing the pair dispatches nothing further');
        self::assertSame($carriers[0]->trickplay, $fed->trickplay());
    }

    public function testTheTrickplayFetchFiresOnlyOnceAcrossRepeatedScrubs(): void
    {
        $transport = (new FakeTransport())->json(200, ['sprite_url' => '/sp.png', 'timeline_url' => '/tl.json']);
        $screen = $this->readyScreen($transport);

        [$next, $cmd] = $screen->update(new KeyMsg(KeyType::Right));
        $msgs = $this->runBatch($cmd);
        [$next] = $next->update($msgs[0]);

        [, $second] = $next->update(new KeyMsg(KeyType::Right));
        self::assertNull($second, 'the attempt latch makes the fetch one-shot');
        self::assertSame(1, $transport->requestCount(), 'the second scrub spends no request');
    }

    public function testATrickplayFailureIsSilentlyAbsorbed(): void
    {
        $transport = (new FakeTransport())->fail(new \RuntimeException('no sprites on this server'));
        $screen = $this->readyScreen($transport);

        [$scrubbed, $cmd] = $screen->update(new KeyMsg(KeyType::Right));
        self::assertInstanceOf(\Closure::class, $cmd, 'the scrub still schedules the fetch that will fail');

        $msgs = $this->runBatch($cmd);
        $carriers = array_values(array_filter(
            $msgs,
            static fn (Msg $m): bool => $m instanceof TrickplayFailedMsg,
        ));
        self::assertCount(1, $carriers, 'the reject arm emits the failed marker');

        [$fed, $feedCmd] = $scrubbed->update($carriers[0]);
        self::assertSame($scrubbed, $fed, 'the failure arm keeps the screen identity');
        self::assertNull($feedCmd, 'a trickplay failure never reaches the user');
        self::assertNull($fed->trickplay(), 'no pair means no strip');
    }

    public function testFeedingATrickplayPairStoresItWithoutDispatching(): void
    {
        $screen = $this->readyScreen();
        $pair = new Trickplay('/sp.png', '/tl.json');

        [$next, $cmd] = $screen->update(new TrickplayLoadedMsg('m1', $pair));

        self::assertNull($cmd);
        self::assertSame($pair, $next->trickplay());
        self::assertNull($screen->trickplay(), 'the original screen is never mutated');
    }

    public function testFeedingTheFailureMarkerIsAnIdentityTransition(): void
    {
        $screen = $this->readyScreen();

        [$next, $cmd] = $screen->update(new TrickplayFailedMsg('m1'));

        self::assertSame($screen, $next);
        self::assertNull($cmd);
    }

    // ---- mediaId stamp + guard [review console-msg-009] ------------------

    /**
     * The producer law: the lazy fetch stamps the item it asked for onto
     * BOTH settled arms, so each carrier names its own item.
     */
    public function testTheTrickplayFetchStampsTheRequestedIdOnBothArms(): void
    {
        $loadedTransport = (new FakeTransport())->json(200, ['sprite_url' => '/sp.png', 'timeline_url' => '/tl.json']);
        $loaded = $this->firstTrickplayMsg($this->scrubAndCollect($loadedTransport));
        self::assertInstanceOf(TrickplayLoadedMsg::class, $loaded);
        self::assertSame('m1', $loaded->mediaId, 'the loaded carrier names the item the fetch asked for');

        $failedTransport = (new FakeTransport())->fail(new \RuntimeException('no sprites'));
        $failed = $this->firstTrickplayMsg($this->scrubAndCollect($failedTransport));
        self::assertInstanceOf(TrickplayFailedMsg::class, $failed);
        self::assertSame('m1', $failed->mediaId, 'the failed carrier names the item whose sprites missed');
    }

    /**
     * The guard law: a player drops a trickplay pair that resolved for a
     * different item — the stacked/advanced-player shape the hero carriers
     * already defend against [S-msg-001].
     */
    public function testATrickplayPairForAnotherItemIsDropped(): void
    {
        $screen = $this->readyScreen();
        $stray = new Trickplay('/other.png', '/other.json');

        [$next, $cmd] = $screen->update(new TrickplayLoadedMsg('someone-else', $stray));

        self::assertSame($screen, $next, 'a stray pair never mutates the receiver');
        self::assertNull($cmd);
        self::assertNull($next->trickplay(), 'the scrubber stays without a strip');

        [$fed] = $screen->update(new TrickplayLoadedMsg('m1', $stray));
        self::assertNotNull($fed->trickplay(), 'the guard is not a blanket drop');
    }

    /**
     * The acceptance shape: the viewer advances (PlayNextMsg swaps in a new
     * player) while the previous item's trickplay fetch is still in flight;
     * the late pair must leave the NEW player's scrubber untouched.
     */
    public function testTrickplayResolvingAfterAnAdvanceLeavesTheNewPlayerUntouched(): void
    {
        // The old player (m1) dispatches its lazy fetch; the promise settles
        // with a pair stamped for m1.
        $transport = (new FakeTransport())->json(200, ['sprite_url' => '/sp.png', 'timeline_url' => '/tl.json']);
        $settled = $this->firstTrickplayMsg($this->scrubAndCollect($transport));
        self::assertInstanceOf(TrickplayLoadedMsg::class, $settled);

        // The advance has already swapped in a fresh player for m2.
        $newScreen = $this->readyScreen(null, 'm2');

        [$next, $cmd] = $newScreen->update($settled);

        self::assertSame($newScreen, $next, 'the new player is not painted with the old item\'s strip');
        self::assertNull($cmd);
        self::assertNull($next->trickplay(), 'the new player\'s scrubber is untouched');
    }

    /**
     * The capability gate [review console-playback-040, S-playback-033]: on a
     * terminal that renders inline cell text there is no consumer for sprite
     * tiles, so scrubbing must spend ZERO requests — no fetch is dispatched,
     * the cache transport is never dialed, and neither settled carrier can
     * ever surface.
     */
    public function testANonCapableTerminalSpendsNoTrickplayRequestAcrossScrubs(): void
    {
        $transport = (new FakeTransport())->json(200, ['sprite_url' => '/sp.png', 'timeline_url' => '/tl.json']);
        $screen = $this->readyScreen($transport, 'm1', graphicsCapable: false);

        $cur = $screen;
        for ($i = 0; $i < 3; $i++) {
            [$cur, $cmd] = $cur->update(new KeyMsg($i % 2 === 0 ? KeyType::Right : KeyType::Left));
            self::assertNull($cmd, 'a scrub on a cell-text terminal dispatches no trickplay fetch');
        }

        self::assertSame(0, $transport->requestCount(), 'the trickplay endpoint is never dialed');
        self::assertNull($cur->trickplay(), 'no pair, so no strip');
    }

    /**
     * The gate is the terminal answer, not a blanket suppression: the same
     * scrub on a graphics-capable terminal dispatches the fetch and spends
     * exactly one request (the law the rest of this file pins).
     */
    public function testTheCapableTerminalStillDispatchesTheFetchTheGateIsNotACoverFor(): void
    {
        $transport = (new FakeTransport())->json(200, ['sprite_url' => '/sp.png', 'timeline_url' => '/tl.json']);
        $screen = $this->readyScreen($transport, 'm1', graphicsCapable: true);

        [, $cmd] = $screen->update(new KeyMsg(KeyType::Right));
        self::assertInstanceOf(\Closure::class, $cmd, 'the capable terminal keeps the lazy fetch');
        $this->runBatch($cmd);
        self::assertSame(1, $transport->requestCount(), 'the one request is the sprite pair');
    }

    // ---- helpers --------------------------------------------------------

    /**
     * Drive the first scrub to its settled message list.
     *
     * @return list<Msg>
     */
    private function scrubAndCollect(FakeTransport $transport): array
    {
        $screen = $this->readyScreen($transport);
        [, $cmd] = $screen->update(new KeyMsg(KeyType::Right));
        self::assertInstanceOf(\Closure::class, $cmd);

        return $this->runBatch($cmd);
    }

    /** @param list<Msg> $msgs */
    private function firstTrickplayMsg(array $msgs): ?Msg
    {
        foreach ($msgs as $msg) {
            if ($msg instanceof TrickplayLoadedMsg || $msg instanceof TrickplayFailedMsg) {
                return $msg;
            }
        }

        self::fail('the scrub fetch settled on neither trickplay arm');
    }

    /**
     * A constructed player screen already fed PlayerReadyMsg (the state a scrub
     * needs). Graphics-capable by default: these pins hold the fetch law as it
     * runs on a terminal that CAN compose sprite tiles; the non-capable gate
     * side is pinned separately [S-playback-033].
     */
    private function readyScreen(
        ?FakeTransport $transport = null,
        string $id = 'm1',
        bool $graphicsCapable = true,
    ): PlayerScreen {
        $transport ??= new FakeTransport();
        $api = new ApiClient('https://srv', $transport);

        $item = MediaItem::fromArray([
            'id' => $id,
            'name' => 'The Matrix',
            'type' => 'movie',
            'stream_url' => 'https://srv/media/' . $id . '/stream?exp=1&sig=abc',
        ]);

        $decoder = new FakeDecoder($this->frames());
        $player = Player::fromDecoder(
            $decoder,
            fps: 24.0,
            totalFrames: 2400,
            cellsW: 80,
            cellsH: 19,
            videoPath: '/fake',
            paused: true,
        );
        $factory = static fn (string $url, int $c, int $r): Player => $player;

        $screen = new PlayerScreen(
            $item,
            'https://srv',
            $api,
            $factory,
            new SyncPlayService($api),
            cols: 80,
            rows: 24,
            trickplayCache: new TrickplayCache($api),
            graphicsCapable: $graphicsCapable,
        );

        [$ready] = $screen->update(new PlayerReadyMsg($player));

        return $ready;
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
