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
use React\EventLoop\Loop;
use React\Promise\PromiseInterface;
use SugarCraft\Core\AsyncCmd;
use SugarCraft\Core\BatchMsg;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Video\Decode\RgbFrame;
use SugarCraft\Video\Player;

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

        [$next, $cmd] = $screen->update(new TrickplayLoadedMsg($pair));

        self::assertNull($cmd);
        self::assertSame($pair, $next->trickplay());
        self::assertNull($screen->trickplay(), 'the original screen is never mutated');
    }

    public function testFeedingTheFailureMarkerIsAnIdentityTransition(): void
    {
        $screen = $this->readyScreen();

        [$next, $cmd] = $screen->update(new TrickplayFailedMsg());

        self::assertSame($screen, $next);
        self::assertNull($cmd);
    }

    // ---- helpers --------------------------------------------------------

    /** A constructed player screen already fed PlayerReadyMsg (the state a scrub needs). */
    private function readyScreen(?FakeTransport $transport = null): PlayerScreen
    {
        $transport ??= new FakeTransport();
        $api = new ApiClient('https://srv', $transport);

        $item = MediaItem::fromArray([
            'id' => 'm1',
            'name' => 'The Matrix',
            'type' => 'movie',
            'stream_url' => 'https://srv/media/m1/stream?exp=1&sig=abc',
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
            return $this->await($result->promise);
        }

        return $result instanceof Msg ? $result : null;
    }

    private function await(PromiseInterface $promise, float $timeout = 5.0): mixed
    {
        $state = ['done' => false, 'value' => null, 'error' => null];
        $timer = null;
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
