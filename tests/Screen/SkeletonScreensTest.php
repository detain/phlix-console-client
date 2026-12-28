<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Screen;

use Phlix\Console\Api\Admin\AdminLibrariesClient;
use Phlix\Console\Api\Admin\AdminAuthProvidersClient;
use Phlix\Console\Api\Admin\AdminParentalClient;
use Phlix\Console\Api\Admin\AdminWatchHistoryClient;
use Phlix\Console\Api\Admin\AdminWebhooksClient;
use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\Dto\AuthUser;
use Phlix\Console\Api\Hub\HubClient;
use Phlix\Console\Media\PosterLoader;
use Phlix\Console\Screen\AdminAuthProvidersScreen;
use Phlix\Console\Screen\AdminDuplicatesScreen;
use Phlix\Console\Screen\AdminWatchHistoryScreen;
use Phlix\Console\Screen\AdminWebhooksScreen;
use Phlix\Console\Screen\BrowseScreen;
use Phlix\Console\Screen\FavoritesScreen;
use Phlix\Console\Screen\FederationSharesScreen;
use Phlix\Console\Screen\InviteLinksScreen;
use Phlix\Console\Screen\ParentalControlsScreen;
use Phlix\Console\Screen\PlaylistsScreen;
use Phlix\Console\Screen\RecommendationsScreen;
use Phlix\Console\Screen\Shimmering;
use Phlix\Console\Screen\SharedWithMeScreen;
use Phlix\Console\Screen\WatchHistoryScreen;
use Phlix\Console\Store\FavoritesStore;
use Phlix\Console\Store\LibrariesStore;
use Phlix\Console\Store\MediaStore;
use Phlix\Console\Tests\Api\FakeTransport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Core\Model;
use SugarCraft\Core\Util\Ansi;
use SugarCraft\Image\Mosaic;

/**
 * [CON-S11] the thirteen screens that swapped their bare "Loading…" line for the
 * animated skeleton each render it while loading AND report isLoading() — the
 * App's shimmer ticker keys off both. A fresh screen (pre-data) is loading.
 *
 * S-screens-063 grew the family from eleven to thirteen: BrowseScreen and
 * ParentalControlsScreen — the two loading rows the finding counted as bare
 * text — now ride the same idiom, and their pins sit here so a re-fall to a
 * lone caption line reddens instead of drifting back quietly.
 */
final class SkeletonScreensTest extends TestCase
{
    /** @return array<string, array{\Closure(): Model}> */
    public static function screens(): array
    {
        $api = static fn (): ApiClient => new ApiClient('https://srv', new FakeTransport());

        return [
            'favorites' => [static fn (): Model => new FavoritesScreen(new FavoritesStore($api()), 80, 24)],
            'watch history' => [static fn (): Model => new WatchHistoryScreen($api(), 80, 24)],
            'playlists' => [static fn (): Model => new PlaylistsScreen($api(), 80, 24)],
            'shared with me' => [static fn (): Model => new SharedWithMeScreen(new HubClient($api()), 80, 24)],
            'federation shares' => [static fn (): Model => new FederationSharesScreen(new HubClient($api()), 80, 24)],
            'invite links' => [static fn (): Model => new InviteLinksScreen(new HubClient($api()), 80, 24)],
            'recommendations' => [static fn (): Model => new RecommendationsScreen($api(), 80, 24)],
            'admin watch history' => [static fn (): Model => new AdminWatchHistoryScreen(new AdminWatchHistoryClient($api()), 80, 24)],
            'admin webhooks' => [static fn (): Model => new AdminWebhooksScreen(new AdminWebhooksClient($api()), 80, 24)],
            'admin duplicates' => [static fn (): Model => new AdminDuplicatesScreen(new AdminLibrariesClient($api()), 'lib1', 80, 24)],
            'admin auth providers' => [static fn (): Model => new AdminAuthProvidersScreen(new AdminAuthProvidersClient($api()), 80, 24)],
            // [S-screens-063] browse home: the cold-boot/refresh window rides
            // the skeleton now instead of a lone caption line.
            'browse' => [static function () use ($api): Model {
                return new BrowseScreen(
                    AuthUser::fromArray(['id' => 'u', 'username' => 'joe', 'display_name' => 'Joe Huss']),
                    new LibrariesStore($api()),
                    new MediaStore($api()),
                    new FavoritesStore($api()),
                    new PosterLoader(Mosaic::halfBlock()),
                    'https://srv',
                    80,
                    24,
                );
            }],
            // [S-screens-063] the tabbed admin screen: same convergence.
            'parental controls' => [static fn (): Model => new ParentalControlsScreen(new AdminParentalClient($api()), 'p1', 'Kid', 80, 24)],
        ];
    }

    /** @param \Closure(): Model $make */
    #[DataProvider('screens')]
    public function testLoadingScreenRendersTheSkeletonAndReportsLoading(\Closure $make): void
    {
        $screen = $make();

        self::assertInstanceOf(Shimmering::class, $screen, 'the App can drive its shimmer phase');
        self::assertTrue($screen->isLoading(), 'a screen with no data yet reports isLoading()');

        $view = Ansi::strip($screen->view());
        self::assertMatchesRegularExpression('/[░▒▓]{8,}/u', $view, 'the loading body carries the skeleton bars');
    }
}
