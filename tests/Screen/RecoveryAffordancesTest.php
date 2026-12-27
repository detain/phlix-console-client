<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Screen;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\Dto\AuthUser;
use Phlix\Console\Api\Hub\HubClient;
use Phlix\Console\Media\PosterLoader;
use Phlix\Console\Msg\BooksFailedMsg;
use Phlix\Console\Msg\CollectionsFailedMsg;
use Phlix\Console\Msg\FederationSharesFailedMsg;
use Phlix\Console\Msg\InviteLinksFailedMsg;
use Phlix\Console\Msg\LibrariesFailedMsg;
use Phlix\Console\Msg\MediaRangeLoadedMsg;
use Phlix\Console\Msg\MusicFailedMsg;
use Phlix\Console\Msg\NavigateBackMsg;
use Phlix\Console\Msg\PhotosFailedMsg;
use Phlix\Console\Msg\SharedWithMeFailedMsg;
use Phlix\Console\Screen\BooksScreen;
use Phlix\Console\Screen\BrowseScreen;
use Phlix\Console\Screen\CollectionsScreen;
use Phlix\Console\Screen\FederationSharesScreen;
use Phlix\Console\Screen\InviteLinksScreen;
use Phlix\Console\Screen\LibraryScreen;
use Phlix\Console\Screen\MusicScreen;
use Phlix\Console\Screen\PhotosScreen;
use Phlix\Console\Screen\SharedWithMeScreen;
use Phlix\Console\Store\BooksStore;
use Phlix\Console\Store\FacetsStore;
use Phlix\Console\Store\LibrariesStore;
use Phlix\Console\Store\MediaRange;
use Phlix\Console\Store\MediaStore;
use Phlix\Console\Store\MusicStore;
use Phlix\Console\Store\PhotosStore;
use SugarCraft\Image\Mosaic;
use Phlix\Console\Screen\FavoritesScreen;
use Phlix\Console\Screen\PlaylistsScreen;
use Phlix\Console\Screen\RecommendationsScreen;
use Phlix\Console\Screen\WatchHistoryScreen;
use Phlix\Console\Store\FavoritesStore;
use Phlix\Console\Tests\Api\FakeTransport;
use PHPUnit\Framework\TestCase;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;

/**
 * CON-44 / CON-78 tripwire: a hint row published over a failed load names a
 * key the handler really arms. Each failed-load frame says "r  retry" and
 * pressing 'r' clears the error and returns a re-fetch command; the favorites
 * empty state tells the truth about where F works.
 */
final class RecoveryAffordancesTest extends TestCase
{
    private function api(): ApiClient
    {
        return new ApiClient('https://srv', new FakeTransport());
    }

    /** @return iterable<string, array{object}> */
    public static function failedScreens(): iterable
    {
        $api = new ApiClient('https://srv', new FakeTransport());

        yield 'favorites' => [(new FavoritesScreen(new FavoritesStore($api)))->withError('boom')];
        yield 'history' => [(new WatchHistoryScreen($api))->withError('boom')];
        yield 'playlists' => [(new PlaylistsScreen($api))->withError('boom')];
        yield 'recommendations' => [(new RecommendationsScreen($api))->withError('boom')];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('failedScreens')]
    public function testErrorHintNamesArmedRetryKey(object $screen): void
    {
        $this->assertStringContainsString('r  retry', $screen->view());

        [$next, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'r'));

        $this->assertNotNull($cmd, "'r' over a failed load must re-fetch");
        $this->assertNull($next->error());
    }

    /**
     * The other eight screens that publish a retry/refresh hint over a failed
     * load [CON-S28]: each is driven into the error state through its real
     * failure Msg, its frame names the key, and the key re-fetches. The paged
     * gallery/table trio (photos/collections/invite-links) joined with
     * screens-020 — their error frames used to be dead ends.
     *
     * The fourth column says whether the pressed key must LEAVE the failed
     * frame [S-screens-11 r1]: for every screen but browse the published hint
     * belongs to the error-state footer only, so after a fired retry the next
     * view must no longer carry it — teeth against a competing handler
     * absorbing the key (CollectionsScreen's legacy 'r' toast used to let the
     * arm-removal mutation survive this census). Browse is the honest
     * exception: its "R  refresh" row is focus- and state-independent by law
     * [CU-049] and the refresh re-fetches in place, so there its evidence is
     * the batched command plus the state rebuild the body asserts for all.
     *
     * @return iterable<string, array{object, string, string, bool}>
     */
    public static function failedByMessage(): iterable
    {
        $api = new ApiClient('https://srv', new FakeTransport());
        $hub = new HubClient($api);
        $boom = 'boom';

        [$fed] = (new FederationSharesScreen($hub))->update(new FederationSharesFailedMsg($boom));
        yield 'federation shares' => [$fed, 'r  retry', 'r', true];

        [$shared] = (new SharedWithMeScreen($hub))->update(new SharedWithMeFailedMsg($boom));
        yield 'shared with me' => [$shared, 'r  retry', 'r', true];

        [$music] = (new MusicScreen(new MusicStore($api)))->update(new MusicFailedMsg($boom));
        yield 'music' => [$music, 'r  retry', 'r', true];

        [$photos] = (new PhotosScreen(
            new PhotosStore($api),
            new PosterLoader(Mosaic::halfBlock()),
            'https://srv',
            'lib-photos',
            'Photos',
        ))->update(new PhotosFailedMsg($boom));
        yield 'photos' => [$photos, 'r  retry', 'r', true];

        [$collections] = (new CollectionsScreen($api))->update(new CollectionsFailedMsg($boom));
        yield 'collections' => [$collections, 'r  retry', 'r', true];

        [$invites] = (new InviteLinksScreen($hub))->update(new InviteLinksFailedMsg($boom));
        yield 'invite links' => [$invites, 'r  retry', 'r', true];

        [$books] = (new BooksScreen(
            new BooksStore($api),
            new PosterLoader(Mosaic::halfBlock()),
            'https://srv',
            'lib1',
            'Books',
            0,
        ))->update(new BooksFailedMsg($boom));
        yield 'books' => [$books, 'r  retry', 'r', true];

        $browse = new BrowseScreen(
            AuthUser::fromArray(['id' => 'u', 'username' => 'joe']),
            new LibrariesStore($api),
            new MediaStore($api),
            new FavoritesStore($api),
            new PosterLoader(Mosaic::halfBlock()),
            'https://srv',
        );
        [$browse] = $browse->update(new LibrariesFailedMsg($boom));
        yield 'browse' => [$browse, 'R  refresh', 'R', false];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('failedByMessage')]
    public function testMessageDrivenErrorHintNamesArmedKey(object $screen, string $hint, string $key, bool $errorFrameClears): void
    {
        $this->assertStringContainsString($hint, $screen->view());

        [$next, $cmd] = $screen->update(new KeyMsg(KeyType::Char, $key));

        $this->assertNotNull($cmd, "'{$key}' over a failed load must re-fetch");
        // A fired retry rebuilds the state; an absorbed keypress is handled by
        // a competing arm returning this screen untouched [S-screens-11 r1].
        $this->assertNotSame($screen, $next, "'{$key}' must leave the failed-load state, not be absorbed by another handler");
        if ($errorFrameClears) {
            $this->assertStringNotContainsString($hint, $next->view(), "'{$key}' must exit the error frame that published '{$hint}'");
        }
    }

    public function testFavoritesEmptyStateNamesWhereFWorks(): void
    {
        $screen = new FavoritesScreen(new FavoritesStore($this->api()));
        [$loaded] = $screen->update(new \Phlix\Console\Msg\FavoritesLoadedMsg([]));

        $this->assertStringContainsString('Open an item and press F', $loaded->view());
    }

    /**
     * [phlix-console-client__screens::S-screens-064] The library grid's empty
     * state used to be a dead end: 'No items' named no next action. The
     * guidance line names R (refresh) and Esc (back to the library list), and
     * this pins the RecoveryAffordances law on both legs — a named key must
     * be an armed one, so the test fires them for real.
     */
    public function testLibraryEmptyStateNamesTheArmedNextActions(): void
    {
        $api = new ApiClient('https://srv', new FakeTransport());
        $screen = new LibraryScreen(
            'lib-a',
            'Movies',
            new MediaStore($api),
            new FacetsStore($api),
            new PosterLoader(Mosaic::halfBlock()),
            'https://srv',
        );

        // The start sweep's generation is 0 — the message arrives tagged to it.
        [$empty] = $screen->update(new MediaRangeLoadedMsg(new MediaRange([], 0), 0));

        $view = $empty->view();
        $this->assertStringContainsString('No items', $view);
        $this->assertStringContainsString('Press R to refresh', $view, 'the empty state names the refresh action');
        $this->assertStringContainsString('Esc to choose another one', $view, 'the empty state names the way back');

        [, $refresh] = $empty->update(new KeyMsg(KeyType::Char, 'R'));
        $this->assertNotNull($refresh, "'R' must re-fetch, not just be named");

        [, $back] = $empty->update(new KeyMsg(KeyType::Escape));
        $this->assertInstanceOf(
            NavigateBackMsg::class,
            $back?->__invoke(),
            "'Esc' must pop the screen, not just be named",
        );
    }
}
