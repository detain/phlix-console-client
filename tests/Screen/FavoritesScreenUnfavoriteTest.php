<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Screen;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\ApiError;
use Phlix\Console\Api\AuthError;
use Phlix\Console\Api\Dto\MediaItem;
use Phlix\Console\Msg\FavoriteRemoveDoneMsg;
use Phlix\Console\Msg\FavoriteRemoveFailedMsg;
use Phlix\Console\Msg\FavoritesLoadedMsg;
use Phlix\Console\Msg\SessionExpiredMsg;
use Phlix\Console\Screen\FavoritesScreen;
use Phlix\Console\Store\FavoritesStore;
use Phlix\Console\Tests\Api\FakeTransport;
use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use React\Promise\PromiseInterface;
use SugarCraft\Core\AsyncCmd;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Util\Ansi;

/**
 * [S-console-once-21] Screen-level pins for the favorites list's unfavorite
 * key: `f` toggles the row under the cursor off via the SAME endpoint the
 * detail screen uses (DELETE /api/v1/media/{id}/favorite), so the hint line
 * `f  unfavorite` is now a published affordance instead of prose the list
 * could not honor. Removal filters the row, clamps the cursor, and
 * invalidates the shared store so every other surface re-reads.
 */
final class FavoritesScreenUnfavoriteTest extends TestCase
{
    /** @param list<string> $ids */
    private function rows(array $ids): array
    {
        return array_map(
            static fn (string $id): MediaItem => MediaItem::fromArray(['id' => $id, 'name' => 'Item ' . $id, 'type' => 'movie']),
            $ids,
        );
    }

    private function store(FakeTransport $transport): FavoritesStore
    {
        return new FavoritesStore(new ApiClient('https://srv', $transport));
    }

    /** @param list<string> $ids */
    private function loaded(FakeTransport $transport, array $ids = ['fav-1', 'fav-2', 'fav-3']): FavoritesScreen
    {
        [$screen] = (new FavoritesScreen($this->store($transport), 80, 24))->update(new FavoritesLoadedMsg($this->rows($ids)));
        self::assertInstanceOf(FavoritesScreen::class, $screen);
        self::assertFalse($screen->isLoading());

        return $screen;
    }

    public function testHintLinePublishesTheUnfavoriteKey(): void
    {
        $view = Ansi::strip($this->loaded(new FakeTransport())->view());

        self::assertStringContainsString('f  unfavorite', $view);
    }

    public function testFIssuesDeleteAgainstTheSelectedItemId(): void
    {
        $transport = (new FakeTransport())->json(200, ['message' => 'Favorite removed.']);
        $screen = $this->loaded($transport)->withSelectedIndex(1);

        [$same, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'f'));
        self::assertNotNull($cmd, 'f on a settled, selected row dispatches');

        $command = $cmd();
        self::assertInstanceOf(AsyncCmd::class, $command, 'a legal dispatchable command (S-admin-01 class)');
        $msg = $this->await($command->promise);
        self::assertInstanceOf(FavoriteRemoveDoneMsg::class, $msg);

        self::assertSame('DELETE', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/media/fav-2/favorite', $transport->requestAt(0)['url'], 'the CURSOR row id is the target, not row 0');

        [$after] = $same->update($msg);
        self::assertSame(['fav-1', 'fav-3'], array_map(static fn (MediaItem $i): string => $i->id, $after->items()));
        self::assertSame(1, $after->selectedIndex(), 'the cursor clamps into the surviving range');
    }

    public function testUnfavoriteInvalidatesTheSharedStore(): void
    {
        $transport = (new FakeTransport())
            ->json(200, ['items' => [['id' => 'fav-1', 'name' => 'A', 'type' => 'movie'], ['id' => 'fav-2', 'name' => 'B', 'type' => 'movie']]])
            ->json(200, ['message' => 'Favorite removed.'])
            ->json(200, ['items' => [['id' => 'fav-2', 'name' => 'B', 'type' => 'movie']]]);
        $store = $this->store($transport);
        $this->await($store->page()->then(static fn ($page): string => 'settled'));
        self::assertSame(1, $transport->requestCount(), 'the store page is cached');

        [$screen] = (new FavoritesScreen($store, 80, 24))->update(new FavoritesLoadedMsg($this->rows(['fav-1', 'fav-2'])));
        self::assertInstanceOf(FavoritesScreen::class, $screen);

        [, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'f'));
        $msg = $this->await($cmd()->promise);
        self::assertInstanceOf(FavoriteRemoveDoneMsg::class, $msg);
        [$after] = $screen->update($msg);
        self::assertCount(1, $after->items());

        // The cached page was dropped: the next read re-issues a GET instead
        // of replaying the stale cache. Without invalidate() this stays at 2.
        $this->await($store->page()->then(static fn ($page): string => 'settled'));
        self::assertSame(3, $transport->requestCount(), 'invalidate forced a fresh fetch - other surfaces will not see the removed row from cache');
        $this->await($store->page()->then(static fn ($page): string => 'settled'));
        self::assertSame(3, $transport->requestCount(), 'and the re-read result is itself cached (one GET per generation)');
    }

    public function testRemovingTheLastRowLeavesAnEmptyList(): void
    {
        $transport = (new FakeTransport())->json(200, ['message' => 'Favorite removed.']);
        $screen = $this->loaded($transport, ['fav-9']);

        [$same, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'f'));
        $msg = $this->await($cmd()->promise);

        [$after] = $same->update($msg);
        self::assertSame([], $after->items());
        self::assertSame(0, $after->selectedIndex());
        self::assertStringContainsString('press F to add it here', Ansi::strip($after->view()), 'the empty state is the documented favorite flow');
    }

    public function testFOnEmptyListIsInert(): void
    {
        $transport = new FakeTransport();
        $screen = $this->loaded($transport, []);

        [, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'f'));
        self::assertNull($cmd);
        self::assertSame(0, $transport->requestCount());
    }

    public function testShiftFFollowsTheDetailScreensCaseTolerance(): void
    {
        $transport = (new FakeTransport())->json(200, ['message' => 'Favorite removed.']);
        $screen = $this->loaded($transport);

        [, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'F'));
        self::assertNotNull($cmd, 'both cases are accepted (the rail already honors l/L and a/A)');
        $this->await($cmd()->promise);
        self::assertSame(1, $transport->requestCount());
    }

    public function testAFailedUnfavoriteShowsTheSentenceAndKeepsTheRows(): void
    {
        $transport = (new FakeTransport())->fail(new ApiError('Server exploded', 500));
        $screen = $this->loaded($transport)->withSelectedIndex(2);

        [$same, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'f'));
        $msg = $this->await($cmd()->promise);
        self::assertInstanceOf(FavoriteRemoveFailedMsg::class, $msg);

        [$failed] = $same->update($msg);
        self::assertSame('Could not remove the favorite.', $failed->error());
        self::assertCount(3, $failed->items(), 'a rejected toggle loses nothing locally');
        self::assertStringContainsString('r  retry', Ansi::strip($failed->view()));
    }

    public function testAuthFailureEscalatesToSessionExpired(): void
    {
        $transport = (new FakeTransport())->fail(new AuthError('gone'));
        $screen = $this->loaded($transport);

        [, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'f'));
        $msg = $this->await($cmd()->promise);
        self::assertInstanceOf(SessionExpiredMsg::class, $msg);
    }

    private function await(PromiseInterface $promise, float $timeout = 5.0): mixed
    {
        $state = ['done' => false, 'value' => null];
        $timer = null;
        $settle = static function () use (&$timer): void {
            if ($timer !== null) {
                Loop::cancelTimer($timer);
                $timer = null;
            }
            Loop::stop();
        };
        $promise->then(
            static function ($v) use (&$state, $settle): void {
                $state['value'] = $v;
                $state['done'] = true;
                $settle();
            },
            static function (\Throwable $e) use (&$state, $settle): void {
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

        $this->assertTrue($state['done'], 'the promise settled within the timeout');

        return $state['value'];
    }
}
