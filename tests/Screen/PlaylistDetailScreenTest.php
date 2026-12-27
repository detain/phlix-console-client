<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Screen;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\ApiError;
use Phlix\Console\Api\Dto\MediaItem;
use Phlix\Console\Msg\CollectionsLoadedMsg;
use Phlix\Console\Msg\DetailEntityKind;
use Phlix\Console\Msg\OpenDetailMsg;
use Phlix\Console\Msg\PlaylistDetailFailedMsg;
use Phlix\Console\Msg\PlaylistDetailLoadedMsg;
use Phlix\Console\Msg\PlaylistsLoadedMsg;
use Phlix\Console\Screen\CollectionsScreen;
use Phlix\Console\Screen\PlaylistDetailScreen;
use Phlix\Console\Screen\PlaylistsScreen;
use Phlix\Console\Tests\Api\FakeTransport;
use PHPUnit\Framework\TestCase;
use SugarCraft\Core\AsyncCmd;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Util\Ansi;
use Phlix\Console\Tests\Support\PromiseHarness;

/**
 * The playlist membership screen and the Enter-routing that reaches it.
 *
 * Pins [S-console-once-14]: Enter on a playlist row carries kind
 * DetailEntityKind::Playlist
 * (App routes it to PlaylistDetailScreen, not media detail); the screen is
 * fed by GET /api/v1/collections/{id}; 'r' fires the real membership DELETE
 * and re-reads the members; failures surface the load/remove sentences the
 * error hint arms.
 */
final class PlaylistDetailScreenTest extends TestCase
{
    use PromiseHarness;

    public function testEnterOnAPlaylistRowCarriesThePlaylistKind(): void
    {
        $transport = new FakeTransport();
        $screen = $this->loadedListScreen(new PlaylistsScreen(new ApiClient('https://srv', $transport)), PlaylistsLoadedMsg::class, [
            ['id' => 'p1', 'name' => 'Alpha', 'type' => 'playlist'],
            ['id' => 'p2', 'name' => 'Bravo', 'type' => 'playlist'],
        ]);

        [$next, $cmd] = $screen->update(new KeyMsg(KeyType::Enter));

        self::assertNotNull($cmd, 'Enter on a loaded row dispatches the open');
        $msg = $cmd();
        self::assertInstanceOf(OpenDetailMsg::class, $msg);
        self::assertSame(DetailEntityKind::Playlist, $msg->kind, 'a playlist row routes to the playlist membership screen, not media detail');
        self::assertSame('p1', $msg->mediaId);
    }

    public function testEnterOnACollectionRowCarriesTheCollectionKind(): void
    {
        $transport = new FakeTransport();
        $screen = $this->loadedListScreen(new CollectionsScreen(new ApiClient('https://srv', $transport)), CollectionsLoadedMsg::class, [
            ['id' => 'c1', 'name' => 'Alpha', 'type' => 'collection'],
        ]);

        [$next, $cmd] = $screen->update(new KeyMsg(KeyType::Enter));

        self::assertNotNull($cmd);
        $msg = $cmd();
        self::assertInstanceOf(OpenDetailMsg::class, $msg);
        self::assertSame(DetailEntityKind::Collection, $msg->kind);
        self::assertSame('c1', $msg->mediaId);
    }

    public function testTheMembershipScreenIsFedByTheCollectionDetailEndpoint(): void
    {
        $transport = (new FakeTransport())
            ->json(200, ['items' => [
                ['id' => 'm1', 'name' => 'Alpha', 'type' => 'movie'],
                ['id' => 'm2', 'name' => 'Bravo', 'type' => 'movie'],
            ]]);

        $screen = new PlaylistDetailScreen($this->api($transport), 'p1', 'Road Trip', 80, 24);
        $msg = $this->runBatch($screen->init())[0];
        self::assertInstanceOf(PlaylistDetailLoadedMsg::class, $msg);
        self::assertStringContainsString('/api/v1/collections/p1', $transport->requestAt(0)['url']);

        [$loaded] = $screen->update($msg);
        self::assertSame(['Alpha', 'Bravo'], array_map(static fn(MediaItem $i): string => $i->name, $loaded->items()));
        self::assertFalse($loaded->isLoading());
    }

    public function testRFiresTheRealMembershipDeleteAndReReadsTheMembers(): void
    {
        $transport = (new FakeTransport())
            ->json(200, ['items' => [
                ['id' => 'm1', 'name' => 'Alpha', 'type' => 'movie'],
                ['id' => 'm2', 'name' => 'Bravo', 'type' => 'movie'],
            ]])
            ->json(200, ['message' => 'removed'])
            ->json(200, ['items' => [
                ['id' => 'm1', 'name' => 'Alpha', 'type' => 'movie'],
            ]]);

        $screen = new PlaylistDetailScreen($this->api($transport), 'p1', 'Road Trip', 80, 24);
        [$screen] = $screen->update($this->runBatch($screen->init())[0]);

        [$screen] = $screen->update(new KeyMsg(KeyType::Down));
        [$inFlight, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'r'));

        self::assertTrue($inFlight->isLoading(), 'the removal re-reads the members: the screen works until truth lands');
        $command = $cmd();
        self::assertInstanceOf(AsyncCmd::class, $command, 'a legal dispatchable command message, never a raw promise [S-admin-01]');

        $reload = $this->hAwait($command->promise);
        self::assertInstanceOf(PlaylistDetailLoadedMsg::class, $reload);

        [$final] = $inFlight->update($reload);
        self::assertSame(['Alpha'], array_map(static fn(MediaItem $i): string => $i->name, $final->items()));

        self::assertSame(3, $transport->requestCount());
        self::assertSame('DELETE', $transport->requestAt(1)['method']);
        self::assertStringContainsString('/api/v1/collections/p1/items/m2', $transport->requestAt(1)['url']);
        self::assertSame('GET', $transport->requestAt(2)['method']);
    }

    public function testAFailedLoadShowsTheErrorTheHintArmsAndRRetries(): void
    {
        $transport = (new FakeTransport())
            ->fail(new ApiError('Server exploded', 500))
            ->json(200, ['items' => [['id' => 'm1', 'name' => 'Alpha', 'type' => 'movie']]]);

        $screen = new PlaylistDetailScreen($this->api($transport), 'p1', 'Road Trip', 80, 24);
        $msg = $this->runBatch($screen->init())[0];
        self::assertInstanceOf(PlaylistDetailFailedMsg::class, $msg);

        [$screen] = $screen->update($msg);
        self::assertSame('Could not load the playlist.', $screen->error());
        $view = Ansi::strip($screen->view());
        self::assertStringContainsString('Could not load the playlist.', $view);
        self::assertStringContainsString('r  retry', $view, 'the error hint publishes the retry it arms [CON-44]');

        [$retrying, $retry] = $screen->update(new KeyMsg(KeyType::Char, 'r'));
        self::assertTrue($retrying->isLoading());
        self::assertNull($retrying->error());
        self::assertInstanceOf(PlaylistDetailLoadedMsg::class, $this->hAwait($retry()->promise));
        self::assertSame(2, $transport->requestCount());
    }

    public function testAFailedRemovalKeepsTheListAndNamesTheServerSentence(): void
    {
        $transport = (new FakeTransport())
            ->json(200, ['items' => [
                ['id' => 'm1', 'name' => 'Alpha', 'type' => 'movie'],
                ['id' => 'm2', 'name' => 'Bravo', 'type' => 'movie'],
            ]])
            ->fail(new ApiError('Forbidden', 403));

        $screen = new PlaylistDetailScreen($this->api($transport), 'p1', 'Road Trip', 80, 24);
        [$screen] = $screen->update($this->runBatch($screen->init())[0]);

        [$inFlight, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'r'));
        $failed = $this->hAwait($cmd()->promise);
        self::assertInstanceOf(PlaylistDetailFailedMsg::class, $failed);

        [$after] = $inFlight->update($failed);
        self::assertSame('Remove failed: Forbidden.', $after->error());
        self::assertCount(2, $after->items(), 'a refused removal leaves the last truth on screen');
        self::assertFalse($after->isLoading());
    }

    public function testAnEmptyPlaylistSaysSo(): void
    {
        $transport = (new FakeTransport())->json(200, ['items' => []]);

        $screen = new PlaylistDetailScreen($this->api($transport), 'p1', 'Road Trip', 80, 24);
        [$screen] = $screen->update($this->runBatch($screen->init())[0]);

        self::assertStringContainsString('This playlist is empty.', Ansi::strip($screen->view()));
    }

    // ---- harness -------------------------------------------------------

    /**
     * @param class-string<Msg> $loadedClass
     * @param list<array{id: string, name: string, type: string}> $rows
     */
    private function loadedListScreen(PlaylistsScreen|CollectionsScreen $screen, string $loadedClass, array $rows): PlaylistsScreen|CollectionsScreen
    {
        $items = array_map(static fn(array $row): MediaItem => MediaItem::fromArray($row), $rows);
        [$next] = $screen->update(new $loadedClass($items));

        return $next;
    }

    private function api(FakeTransport $transport): ApiClient
    {
        return new ApiClient('https://srv', $transport);
    }

    /** @return list<Msg> */
    private function runBatch(?\Closure $cmd): array
    {
        if ($cmd === null) {
            return [];
        }

        $result = $cmd();
        self::assertInstanceOf(AsyncCmd::class, $result, 'the mount is a legal dispatchable command message');

        $msg = $this->hAwait($result->promise);
        if ($msg instanceof \Throwable) {
            throw $msg;
        }
        self::assertInstanceOf(Msg::class, $msg, 'the settled promise carries a Msg');

        return [$msg];
    }
}
