<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Screen;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Media\PosterLoader;
use Phlix\Console\Msg\DetailLoadedMsg;
use Phlix\Console\Msg\PlaylistChoicesLoadedMsg;
use Phlix\Console\Msg\ShowToastMsg;
use Phlix\Console\Screen\DetailScreen;
use Phlix\Console\Store\FavoritesStore;
use Phlix\Console\Store\MediaStore;
use Phlix\Console\Tests\Api\FakeTransport;
use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use React\Promise\PromiseInterface;
use SugarCraft\Core\AsyncCmd;
use SugarCraft\Core\BatchMsg;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Image\Mosaic;

/**
 * The media detail screen's 'a' add-to-playlist picker [S-console-once-14].
 *
 * These tests pin the wire: 'a' reads the user's lists with
 * GET /api/v1/collections, the picker renders them, and Enter fires the
 * real POST /api/v1/collections/{id}/items/{media_id} membership call.
 */
final class DetailScreenAddToPlaylistTest extends TestCase
{
    private FakeTransport $transport;

    public function test_add_opens_the_picker_and_enter_fires_the_real_membership_call(): void
    {
        $detail = $this->loadedDetail();

        $this->transport->json(200, [
            'collections' => [
                ['id' => 'p1', 'name' => 'Road Trip', 'library_id' => 'l1'],
                ['id' => 'p2', 'name' => 'Best Of', 'library_id' => 'l1'],
            ],
        ]);
        $this->transport->json(200, ['message' => 'added']);

        [$awaiting, $cmd] = $detail->update(new KeyMsg(KeyType::Char, 'a'));
        $msg = $this->runBatch($cmd)[0] ?? null;
        self::assertInstanceOf(PlaylistChoicesLoadedMsg::class, $msg);
        self::assertCount(2, $msg->playlists);

        [$picker] = $awaiting->update($msg);
        $view = $picker->view();
        self::assertStringContainsString('Road Trip', $view, 'the picker lists the first playlist');
        self::assertStringContainsString('Best Of', $view, 'the picker lists the second playlist');
        self::assertSame('GET', $this->transport->requestAt(1)['method']);
        self::assertStringContainsString('/api/v1/collections', $this->transport->requestAt(1)['url']);

        [$closed, $add] = $picker->update(new KeyMsg(KeyType::Enter));
        $toast = $this->runBatch($add)[0] ?? null;
        self::assertInstanceOf(ShowToastMsg::class, $toast, 'a successful add surfaces a toast');
        self::assertSame('POST', $this->transport->requestAt(2)['method']);
        self::assertStringContainsString('/api/v1/collections/p1/items/m1', $this->transport->requestAt(2)['url']);

        self::assertStringNotContainsString('Road Trip', $closed->view(), 'the picker closes after the add is dispatched');
    }

    public function test_escape_closes_the_picker_without_any_membership_call(): void
    {
        $detail = $this->loadedDetail();

        $this->transport->json(200, [
            'collections' => [
                ['id' => 'p1', 'name' => 'Road Trip', 'library_id' => 'l1'],
            ],
        ]);

        [$awaiting, $cmd] = $detail->update(new KeyMsg(KeyType::Char, 'a'));
        $msg = $this->runBatch($cmd)[0] ?? null;
        self::assertInstanceOf(PlaylistChoicesLoadedMsg::class, $msg);

        [$picker] = $awaiting->update($msg);
        self::assertStringContainsString('Road Trip', $picker->view());

        [$closed] = $picker->update(new KeyMsg(KeyType::Escape));
        self::assertStringNotContainsString('Road Trip', $closed->view(), 'Escape dismisses the picker');
        self::assertSame(2, $this->transport->requestCount(), 'cancelling never touches the membership routes');
    }

    public function test_an_empty_playlist_list_notices_instead_of_opening_a_picker(): void
    {
        $detail = $this->loadedDetail();

        $this->transport->json(200, ['collections' => []]);

        [$awaiting, $cmd] = $detail->update(new KeyMsg(KeyType::Char, 'a'));
        $msg = $this->runBatch($cmd)[0] ?? null;
        self::assertInstanceOf(PlaylistChoicesLoadedMsg::class, $msg);
        self::assertSame([], $msg->playlists);

        [$screen, $notice] = $awaiting->update($msg);
        self::assertNotNull($notice, 'the empty list produces the create-one notice');
        self::assertInstanceOf(ShowToastMsg::class, $notice());
        self::assertStringNotContainsString('choose one', $screen->view(), 'no picker renders without a single list');
    }

    // ---- harness (mirrors DetailScreenTest) -------------------------------------------------

    private function loadedDetail(): DetailScreen
    {
        $this->transport = (new FakeTransport())->json(200, $this->detailResponse());
        $api = new ApiClient('https://srv', $this->transport);
        $screen = new DetailScreen(
            'm1',
            'The Matrix',
            new MediaStore($api),
            new FavoritesStore($api),
            new PosterLoader(Mosaic::halfBlock()),
            $api->baseUrl(),
            cols: 120,
            rows: 40,
        );

        $msg = $this->runBatch($screen->init())[0];
        self::assertInstanceOf(DetailLoadedMsg::class, $msg);

        return $screen->update($msg)[0];
    }

    /**
     * @param array<string, mixed> $overrides
     *
     * @return array{item: array<string, mixed>}
     */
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
            'crew' => [
                ['name' => 'The Wachowskis', 'job' => 'Director', 'profile_url' => null],
            ],
            'cast' => [
                ['name' => 'Keanu Reeves', 'role' => 'Neo', 'profile_url' => null],
                ['name' => 'Laurence Fishburne', 'role' => 'Morpheus', 'profile_url' => null],
            ],
            'overview' => 'A hacker discovers the shocking truth about his reality.',
            'poster_url' => 'https://p/m1.jpg',
            'stream_url' => 'https://srv/media/m1/stream?sig=x',
        ], $overrides)];
    }

    /** @return list<Msg> */
    private function runBatch(?\Closure $cmd): array
    {
        if ($cmd === null) {
            return [];
        }

        $result = $cmd();

        if ($result instanceof BatchMsg) {
            $msgs = [];
            foreach ($result->cmds as $child) {
                $msg = $this->runCmd($child);
                if ($msg !== null) {
                    $msgs[] = $msg;
                }
            }

            return $msgs;
        }

        if ($result instanceof AsyncCmd) {
            $msg = $this->await($result->promise);

            return $msg instanceof Msg ? [$msg] : [];
        }

        return $result instanceof Msg ? [$result] : [];
    }

    private function runCmd(\Closure $cmd): ?Msg
    {
        $result = $cmd();
        if ($result instanceof BatchMsg) {
            foreach ($result->cmds as $child) {
                $msg = $this->runCmd($child);
                if ($msg !== null) {
                    return $msg;
                }
            }

            return null;
        }
        if ($result instanceof AsyncCmd) {
            $msg = $this->await($result->promise);
            if ($msg instanceof BatchMsg) {
                foreach ($msg->cmds as $child) {
                    $innerMsg = $this->runCmd($child);
                    if ($innerMsg !== null) {
                        return $innerMsg;
                    }
                }

                return null;
            }

            return $msg;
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
