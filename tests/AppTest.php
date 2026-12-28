<?php

declare(strict_types=1);

namespace Phlix\Console\Tests;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\Dto\Album;
use Phlix\Console\Api\Dto\Audiobook;
use Phlix\Console\Api\Dto\AudiobookChapter;
use Phlix\Console\Api\Dto\AuthUser;
use Phlix\Console\Api\Dto\Library;
use Phlix\Console\Api\Dto\MediaItem;
use Phlix\Console\Api\Dto\PhotoAlbum;
use Phlix\Console\App;
use Phlix\Console\Api\SyncPlay\SyncPlayService;
use Phlix\Console\Async\WorkermanEventBridge;
use Phlix\Console\Audio\NowPlayingSession;
use Phlix\Console\I18n\Lang;
use SugarCraft\Video\AudioPlayer;
use Phlix\Console\Config\Config;
use Phlix\Console\Config\LoadErrorCode;
use Phlix\Console\Config\LoadFailure;
use Phlix\Console\Config\ServerEntry;
use Phlix\Console\Config\TokenBundle;
use Phlix\Console\Config\TokenStore;
use Phlix\Console\Audio\AudiobookSession;
use Phlix\Console\Audio\MusicSession;
use Phlix\Console\Msg\AddServerMsg;
use Phlix\Console\Msg\AudiobookTickMsg;
use Phlix\Console\Media\PosterLoader;
use Phlix\Console\Msg\AudioSkipMsg;
use Phlix\Console\Msg\BootResolvedMsg;
use Phlix\Console\Msg\DetailLoadedMsg;
use Phlix\Console\Msg\FavoriteToggleDoneMsg;
use Phlix\Console\Msg\GoHomeMsg;
use Phlix\Console\Msg\LibraryKind;
use Phlix\Console\Msg\LibrariesLoadedMsg;
use Phlix\Console\Msg\LoginFailedMsg;
use Phlix\Console\Msg\LoginDoneMsg;
use Phlix\Console\Msg\MediaRangeLoadedMsg;
use Phlix\Console\Msg\NavigateBackMsg;
use Phlix\Console\Msg\NowPlayingTickMsg;
use Phlix\Console\Msg\OpenAdminMsg;
use Phlix\Console\Msg\OpenAdminParentalControlsMsg;
use Phlix\Console\Msg\OpenAdminPluginCatalogMsg;
use Phlix\Console\Msg\OpenAdminPluginDetailMsg;
use Phlix\Console\Msg\OpenAdminUserProfilesMsg;
use Phlix\Console\Msg\OpenAdminSectionMsg;
use Phlix\Console\Msg\OpenAlbumMsg;
use Phlix\Console\Msg\OpenAudiobookMsg;
use Phlix\Console\Msg\OpenAudiobooksMsg;
use Phlix\Console\Msg\OpenBookMsg;
use Phlix\Console\Msg\OpenBooksMsg;
use Phlix\Console\Msg\OpenDetailMsg;
use Phlix\Console\Msg\OpenKeyHelpMsg;
use Phlix\Console\Msg\OpenLoginMsg;
use Phlix\Console\Msg\OpenMusicAlbumsMsg;
use Phlix\Console\Msg\OpenPhotosMsg;
use Phlix\Console\Msg\OpenPlaylistsMsg;
use Phlix\Console\Msg\OpenRecommendationsMsg;
use Phlix\Console\Msg\OpenWatchHistoryMsg;
use Phlix\Console\Msg\OpenFavoritesMsg;
use Phlix\Console\Msg\OpenLibraryMsg;
use Phlix\Console\Msg\OpenPhotoAlbumMsg;
use Phlix\Console\Msg\OpenPhotoMsg;
use Phlix\Console\Msg\OpenSearchMsg;
use Phlix\Console\Msg\OpenServersMsg;
use Phlix\Console\Msg\OpenSettingsMsg;
use Phlix\Console\Msg\OpenStatsMsg;
use Phlix\Console\Msg\PaletteLibrariesLoadedMsg;
use Phlix\Console\Msg\PlayAudiobookMsg;
use Phlix\Console\Msg\PlayNextMsg;
use Phlix\Console\Msg\CastRequestedMsg;
use Phlix\Console\Msg\PlayRequestedMsg;
use Phlix\Console\Msg\PlayTrackMsg;
use Phlix\Console\Msg\RegisterFailedMsg;
use Phlix\Console\Msg\RegisterSucceededMsg;
use Phlix\Console\Msg\RemoveServerMsg;
use Phlix\Console\Msg\RequestLogoutMsg;
use Phlix\Console\Msg\RequestQuitMsg;
use Phlix\Console\Msg\SessionExpiredMsg;
use Phlix\Console\Msg\SessionStartedMsg;
use Phlix\Console\Msg\SettingsSavedMsg;
use Phlix\Console\Msg\ShowToastMsg;
use Phlix\Console\Msg\StopAudioMsg;
use Phlix\Console\Msg\SubmitLoginMsg;
use Phlix\Console\Msg\SubmitRegisterMsg;
use Phlix\Console\Msg\SubmitServerMsg;
use Phlix\Console\Msg\ToastPruneTickMsg;
use Phlix\Console\Msg\ToggleAudioMsg;
use Phlix\Console\Msg\ToggleMetricsMsg;
use Phlix\Console\Msg\TrackResolvedMsg;
use Phlix\Console\Route;
use Phlix\Console\Screen\AdminBackupScreen;
use Phlix\Console\Screen\AdminLibrariesScreen;
use Phlix\Console\Screen\AdminLiveTvScreen;
use Phlix\Console\Screen\AdminDashboardScreen;
use Phlix\Console\Screen\AdminDlnaScreen;
use Phlix\Console\Screen\AdminRemoteAccessScreen;
use Phlix\Console\Screen\AdminLogsScreen;
use Phlix\Console\Screen\AdminMenuScreen;
use Phlix\Console\Screen\AdminPluginCatalogScreen;
use Phlix\Console\Screen\AdminPluginDetailScreen;
use Phlix\Console\Screen\AdminUserProfilesScreen;
use Phlix\Console\Screen\AdminPluginsScreen;
use Phlix\Console\Screen\AdminSettingsScreen;
use Phlix\Console\Screen\AdminUsersScreen;
use Phlix\Console\Screen\AlbumScreen;
use Phlix\Console\Screen\AudiobookDetailScreen;
use Phlix\Console\Screen\AudiobooksScreen;
use Phlix\Console\Screen\BookDetailScreen;
use Phlix\Console\Screen\BooksScreen;
use Phlix\Console\Screen\BrowseScreen;
use Phlix\Console\Screen\CapturesSlash;
use Phlix\Console\Screen\HostsTextInput;
use Phlix\Console\Screen\DetailScreen;
use Phlix\Console\Screen\LibraryScreen;
use Phlix\Console\Screen\KeyHelpScreen;
use Phlix\Console\Screen\LoginScreen;
use Phlix\Console\Screen\MusicScreen;
use Phlix\Console\Screen\PhotoAlbumScreen;
use Phlix\Console\Screen\PhotosScreen;
use Phlix\Console\Screen\PhotoViewerScreen;
use Phlix\Console\Screen\CastScreen;
use Phlix\Console\Screen\PlayerScreen;
use Phlix\Console\Screen\PlaylistsScreen;
use Phlix\Console\Screen\RecommendationsScreen;
use Phlix\Console\Screen\RegisterScreen;
use Phlix\Console\Screen\ParentalControlsScreen;
use Phlix\Console\Screen\SearchScreen;
use Phlix\Console\Screen\ServerScreen;
use Phlix\Console\Screen\ServersScreen;
use Phlix\Console\Screen\SettingsScreen;
use Phlix\Console\Screen\StatsScreen;
use Phlix\Console\Screen\WatchHistoryScreen;
use Phlix\Console\Screen\Teardownable;
use Phlix\Console\Store\AuthStore;
use Phlix\Console\Store\FavoritesStore;
use Phlix\Console\Store\LibrariesStore;
use Phlix\Console\Store\MediaRange;
use Phlix\Console\Store\AudiobooksStore;
use Phlix\Console\Store\MediaStore;
use Phlix\Console\Tests\Api\FakeTransport;
use Phlix\Console\Tests\Support\FakeDecoder;
use Phlix\Console\Tests\Video\FakeAudioPlayer;
use Phlix\Console\Ui\Theme;
use PHPUnit\Framework\TestCase;
use React\EventLoop\StreamSelectLoop;
use SugarCraft\Core\AsyncCmd;
use SugarCraft\Core\BatchMsg;
use SugarCraft\Image\Mosaic;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Model;
use SugarCraft\Core\Program;
use SugarCraft\Core\ProgramOptions;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\QuitMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Toast\Position;
use SugarCraft\Toast\Toast;
use SugarCraft\Toast\ToastType;
use SugarCraft\Video\Decode\RgbFrame;
use SugarCraft\Video\Player;
use Workerman\Timer;
use Workerman\Worker;
use Phlix\Console\Tests\Support\PromiseHarness;

final class AppTest extends TestCase
{
    use PromiseHarness;

    private string $dir;
    private string|false $prevXdg;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/phlix-app-' . bin2hex(random_bytes(6));
        // Redirect config + token persistence into a temp dir.
        $this->prevXdg = getenv('XDG_CONFIG_HOME');
        putenv('XDG_CONFIG_HOME=' . $this->dir);
    }

    protected function tearDown(): void
    {
        $this->prevXdg === false ? putenv('XDG_CONFIG_HOME') : putenv('XDG_CONFIG_HOME=' . $this->prevXdg);
        // boot() may have created the error-log dir [phlix-console-playback-030];
        // clear it before the top-level sweep so the scratch dir fully vanishes.
        foreach (glob($this->dir . '/phlix/logs/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->dir . '/phlix/logs');
        foreach (glob($this->dir . '/phlix/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->dir . '/phlix');
        @rmdir($this->dir);
        parent::tearDown();
    }

    /** @return array{App, AuthStore, ApiClient} */
    private function makeApp(?string $server, FakeTransport $transport): array
    {
        $config = $server === null
            ? new Config(servers: [], activeServerId: null)
            : new Config(servers: [new ServerEntry(id: 's1', label: 'Server', url: $server)], activeServerId: 's1');
        $api = new ApiClient($server ?? '', $transport);
        $auth = new AuthStore($api, TokenStore::default());
        $libraries = new LibrariesStore($api);
        $media = new MediaStore($api);
        $posters = new PosterLoader(Mosaic::halfBlock());

        return [App::boot($config, $auth, $api, $libraries, $media, $posters), $auth, $api];
    }

    /**
     * Build an App directly over a hand-made screen stack (so a Teardownable spy
     * can be placed where a real player would be).
     *
     * When $loggedIn is true the shared AuthStore is seeded with a logged-in user
     * (over a FakeTransport) so the palette + global search are available — the
     * gate {@see App::paletteAndSearchAvailable()} reads `auth->currentUser()`.
     *
     * @param list<array{route: Route, screen: Model}> $stack
     */
    private function appWithStack(array $stack, ?Toast $toast = null, bool $loggedIn = false): App
    {
        $api = new ApiClient('https://srv', new FakeTransport());

        return new App(
            new Config(servers: [new ServerEntry(id: 's1', label: 'Server', url: 'https://srv')], activeServerId: 's1'),
            $loggedIn ? $this->loggedInAuthStore() : new AuthStore($api, TokenStore::default()),
            $api,
            new LibrariesStore($api),
            new MediaStore($api),
            new PosterLoader(Mosaic::halfBlock()),
            $stack,
            toast: $toast,
        );
    }

    /**
     * An App over a hand-made stack carrying a NowPlayingSession too
     * (the Ctrl-C/signal shared-teardown tests; the interface stays a mock
     * so the session's stop bookkeeping can be counted exactly).
     *
     * @param list<array{route: Route, screen: Model}> $stack
     */
    private function appWithNowPlaying(array $stack, NowPlayingSession $nowPlaying): App
    {
        $api = new ApiClient('https://srv', new FakeTransport());

        return new App(
            new Config(servers: [new ServerEntry(id: 's1', label: 'Server', url: 'https://srv')], activeServerId: 's1'),
            new AuthStore($api, TokenStore::default()),
            $api,
            new LibrariesStore($api),
            new MediaStore($api),
            new PosterLoader(Mosaic::halfBlock()),
            $stack,
            nowPlaying: $nowPlaying,
        );
    }

    /**
     * An AuthStore with a logged-in user (over its own login transport), so
     * `currentUser()` is non-null — the {@see App::paletteAndSearchAvailable()}
     * gate. The App reads the AuthStore only for `currentUser()`/`logout()`, so
     * this store's private ApiClient need not be the App's media ApiClient.
     */
    private function loggedInAuthStore(): AuthStore
    {
        $transport = (new FakeTransport())->json(200, [
            'access_token' => 'a', 'refresh_token' => 'r', 'token_type' => 'Bearer', 'expires_in' => 3600,
            'user' => ['id' => 'u1', 'username' => 'root', 'is_admin' => 0, 'status' => 'active'],
        ]);
        $auth = new AuthStore(new ApiClient('https://srv', $transport), TokenStore::default());
        $this->hResolve($auth->login('root', 'secret'));

        return $auth;
    }

    /** A toast pre-loaded with one alert at the given absolute expiry. */
    private function toastExpiringAt(string $message, float $expiresAt, ToastType $type = ToastType::Info): Toast
    {
        return Toast::new()->withPosition(Position::TopRight)->alert($type, $message, $expiresAt);
    }

    public function testFirstRunShowsServerWizard(): void
    {
        [$app] = $this->makeApp(null, new FakeTransport());

        self::assertSame(Route::ServerSetup, $app->route());
        self::assertInstanceOf(ServerScreen::class, $app->screen());
        self::assertInstanceOf(\Closure::class, $app->init(), 'boot returns the wizard focus Cmd');
    }

    public function testBootWithServerButNoTokenLoadsThenShowsLogin(): void
    {
        [$app] = $this->makeApp('https://srv', new FakeTransport());
        self::assertSame(Route::Loading, $app->route());

        // init() restore Cmd resolves null (no stored token).
        $resolved = $this->runCmd($app->init());
        self::assertInstanceOf(BootResolvedMsg::class, $resolved);
        self::assertNull($resolved->user);

        [$next] = $app->update($resolved);
        self::assertSame(Route::Login, $next->route());
        self::assertInstanceOf(LoginScreen::class, $next->screen());
    }

    // [phlix-console-playback-030] PHP diagnostics ride the error_log() sink
    // (SyncPlay/relay/bridge/ExceptionSentences); with the default CLI sink
    // that stream is stderr — onto the alternate-screen TUI canvas. boot()
    // must redirect it into the app's own log dir.

    public function testBootRedirectsTheErrorLogSinkOffTheTty(): void
    {
        $previous = ini_get('error_log');
        try {
            $this->makeApp('https://srv', new FakeTransport());

            $sink = ini_get('error_log');
            self::assertIsString($sink, 'boot() must point error_log at a file');
            self::assertStringStartsWith($this->dir . '/phlix/logs/', $sink, 'the sink lives in the app log dir');
            self::assertSame('phlix-error.log', basename($sink));
            self::assertDirectoryExists($this->dir . '/phlix/logs');
        } finally {
            if ($previous === false) {
                ini_restore('error_log');
            } else {
                ini_set('error_log', (string) $previous);
            }
        }
    }

    // A broken config dir must not block the redirect's host: boot() stays
    // silent there and the default sink survives untouched.

    public function testBootLeavesTheErrorLogSinkAloneWhenTheLogDirCannotBeBuilt(): void
    {
        $previous = ini_get('error_log');
        @mkdir($this->dir, 0o700, true);
        file_put_contents($this->dir . '/phlix', 'i am a file, not a dir');
        try {
            $this->makeApp('https://srv', new FakeTransport());

            self::assertStringNotContainsString(
                $this->dir . '/phlix/logs/',
                (string) ini_get('error_log'),
                'an unhonourable log path must never steal the sink (stderr stays the fallback)',
            );
        } finally {
            @unlink($this->dir . '/phlix');
            if ($previous === false) {
                ini_restore('error_log');
            } else {
                ini_set('error_log', (string) $previous);
            }
        }
    }

    // [review console__qa m-3, M-CONSOLE-51] A config file that exists but
    // cannot be honoured is surfaced once at boot — never silently swallowed.

    public function testBootWarnsWhenTheLocalConfigCouldNotBeHonoured(): void
    {
        $config = new Config(
            servers: [new ServerEntry(id: 's1', label: 'Server', url: 'https://srv')],
            activeServerId: 's1',
            loadError: new LoadFailure(LoadErrorCode::ConfigInvalidJson, ['path' => '/tmp/x/config.json', 'reason' => 'Syntax error']),
        );
        $api = new ApiClient('https://srv', new FakeTransport());
        $app = App::boot($config, new AuthStore($api, TokenStore::default()), $api, new LibrariesStore($api), new MediaStore($api), new PosterLoader(Mosaic::halfBlock()));

        $resolved = $this->runCmd($app->init());
        self::assertInstanceOf(BootResolvedMsg::class, $resolved);
        self::assertNull($resolved->toast);

        [, $cmd] = $app->update($resolved);

        $result = $cmd !== null ? $cmd() : null;
        self::assertInstanceOf(BatchMsg::class, $result, 'route command and the warning travel together');

        $msgs = array_map(static fn (\Closure $c): ?Msg => $c(), $result->cmds);
        $toast = null;
        foreach ($msgs as $child) {
            if ($child instanceof ShowToastMsg) {
                $toast = $child;
            }
        }

        self::assertNotNull($toast, 'the load error must reach the user as a boot toast');
        self::assertStringContainsString('not valid JSON', (string) $toast->message);
    }

    // [CON-36] A token file that exists but cannot be honoured signs the user
    // out — and says so at boot, instead of a silent drop to Login.

    public function testBootWarnsWhenTheTokenFileCouldNotBeHonoured(): void
    {
        @mkdir($this->dir . '/phlix', 0o700, true);
        file_put_contents(TokenStore::default()->path(), '{"by_server": {"s1": ');
        [$app] = $this->makeApp('https://srv', new FakeTransport());

        $resolved = $this->runCmd($app->init());
        self::assertInstanceOf(BootResolvedMsg::class, $resolved);
        self::assertNull($resolved->user);

        [$next, $cmd] = $app->update($resolved);
        self::assertSame(Route::Login, $next->route());

        $result = $cmd !== null ? $cmd() : null;
        self::assertInstanceOf(BatchMsg::class, $result, 'route command and the warning travel together');

        $toast = null;
        foreach ($result->cmds as $c) {
            $child = $c();
            if ($child instanceof ShowToastMsg) {
                $toast = $child;
            }
        }

        self::assertNotNull($toast, 'a corrupted token file must reach the user as a boot toast');
        self::assertStringContainsString('Token file', (string) $toast->message);
        self::assertStringContainsString('not valid JSON', (string) $toast->message);
    }

    // [review console__shell #021] The setup-wizard boot path never emits
    // BootResolvedMsg — a corrupt-but-present config would vanish silently on
    // the way in. The wizard's own boot must surface it.

    public function testBootSurfacesConfigLoadErrorOnTheWizardPath(): void
    {
        $config = new Config(loadError: new LoadFailure(LoadErrorCode::ConfigEmpty, ['path' => '/tmp/x/config.json']));
        $api = new ApiClient('', new FakeTransport());
        $app = App::boot($config, new AuthStore($api, TokenStore::default()), $api, new LibrariesStore($api), new MediaStore($api), new PosterLoader(Mosaic::halfBlock()));

        $bootCmd = $app->init();
        self::assertNotNull($bootCmd, 'the wizard boot carries its own command');
        $result = $bootCmd();
        self::assertInstanceOf(BatchMsg::class, $result, 'the wizard init and the warning travel together');

        $toasts = [];
        foreach ($result->cmds as $c) {
            $child = $c();
            if ($child instanceof ShowToastMsg) {
                $toasts[] = $child;
            }
        }

        self::assertCount(1, $toasts, 'exactly one warning toast rides the wizard boot');
        self::assertStringContainsString('is empty', (string) $toasts[0]->message, 'the config sentence reaches the wizard user');
    }

    // [review console__shell #047] Two boot-time load failures join into ONE
    // toast (count + the first sentence + the doctor pointer) — same-frame
    // warnings used to overwrite each other in the band.

    public function testBootJoinsConfigAndTokenWarningsIntoOneToast(): void
    {
        @mkdir($this->dir . '/phlix', 0o700, true);
        file_put_contents(TokenStore::default()->path(), '{"by_server": {"s1": ');
        $config = new Config(
            servers: [new ServerEntry(id: 's1', label: 'Server', url: 'https://srv')],
            activeServerId: 's1',
            loadError: new LoadFailure(LoadErrorCode::ConfigInvalidJson, ['path' => '/tmp/x/config.json', 'reason' => 'Syntax error']),
        );
        $api = new ApiClient('https://srv', new FakeTransport());
        $app = App::boot($config, new AuthStore($api, TokenStore::default()), $api, new LibrariesStore($api), new MediaStore($api), new PosterLoader(Mosaic::halfBlock()));

        $resolved = $this->runCmd($app->init());
        self::assertInstanceOf(BootResolvedMsg::class, $resolved);

        [, $cmd] = $app->update($resolved);
        $result = $cmd !== null ? $cmd() : null;
        self::assertInstanceOf(BatchMsg::class, $result);

        $toasts = [];
        foreach ($result->cmds as $c) {
            $child = $c();
            if ($child instanceof ShowToastMsg) {
                $toasts[] = $child;
            }
        }

        self::assertCount(1, $toasts, 'config and token failures join into a single toast');
        $message = (string) $toasts[0]->message;
        self::assertStringContainsString('2 problems were found', $message, 'the join names the count');
        self::assertStringContainsString('Config file at', $message, 'the config sentence leads as the first');
        self::assertStringContainsString('phlix doctor', $message, 'and points at the full-detail surface');
    }
    public function testBootWithValidTokenGoesToBrowse(): void
    {
        TokenStore::default()->save(new TokenBundle('stored', 'refresh', 'Bearer', null));
        [$app] = $this->makeApp('https://srv', (new FakeTransport())->json(200, ['user' => ['id' => 'u1', 'username' => 'joe']]));

        $resolved = $this->runCmd($app->init());
        self::assertInstanceOf(BootResolvedMsg::class, $resolved);
        self::assertSame('joe', $resolved->user?->username);

        [$next] = $app->update($resolved);
        self::assertSame(Route::Browse, $next->route());
        self::assertInstanceOf(BrowseScreen::class, $next->screen());
    }

    public function testBootCmdSurvivesTheStartupResizeAndStillRestores(): void
    {
        // Regression: sugar-core dispatches the startup WindowSizeMsg BEFORE it
        // calls init(). resized() used to drop the one-shot boot Cmd, so init()
        // returned null, the token-restore never ran, and the app hung forever
        // on "Connecting to your Phlix server…". The resize must preserve it.
        TokenStore::default()->save(new TokenBundle('stored', 'refresh', 'Bearer', null));
        [$app] = $this->makeApp('https://srv', (new FakeTransport())->json(200, ['user' => ['id' => 'u1', 'username' => 'joe']]));

        // The Program dispatches WindowSizeMsg first, THEN calls init().
        [$resized] = $app->update(new WindowSizeMsg(120, 40));
        self::assertInstanceOf(\Closure::class, $resized->init(), 'boot Cmd must survive the startup resize');

        $resolved = $this->runCmd($resized->init());
        self::assertInstanceOf(BootResolvedMsg::class, $resolved);
        self::assertSame('joe', $resolved->user?->username);
    }

    public function testServerSubmittedPersistsConfigAndPointsClient(): void
    {
        [$app, , $api] = $this->makeApp(null, new FakeTransport());

        [$next, $cmd] = $app->update(new SubmitServerMsg('https://chosen.tld'));

        self::assertSame(Route::Loading, $next->route());
        self::assertSame('https://chosen.tld', $api->baseUrl());
        self::assertSame('https://chosen.tld', Config::load()->activeServer()?->url, 'config persisted to disk');
        // The follow-up Cmd is the restore (no token → null).
        self::assertInstanceOf(BootResolvedMsg::class, $this->runCmd($cmd));
    }

    /**
     * [review console__srphp, CU-003] disk truth alone was not enough: the
     * returned model kept the PRE-submit (empty) Config, so the whole
     * first-setup session ran blind to its own server — the insecure banner
     * never fired and the next saveSettings rewrote config.json with the
     * roster emptied. The live model must carry the saved instance.
     */
    public function testServerSubmittedInstallsTheSavedConfigOnTheLiveModel(): void
    {
        [$app] = $this->makeApp(null, new FakeTransport());

        [$next] = $app->update(new SubmitServerMsg('https://chosen.tld'));

        self::assertSame('https://chosen.tld', $next->config()->activeServer()?->url, 'the returned model carries the saved server, never the stale pre-submit config');
        self::assertSame(
            array_map(static fn (ServerEntry $s): string => $s->url, Config::load()->servers),
            array_map(static fn (ServerEntry $s): string => $s->url, $next->config()->servers),
            'live and disk agree on the roster — a later save cannot clobber an emptied one',
        );
    }

    /**
     * [review console__srphp, CU-003] the http:// warning banner predicate
     * reads $this->config->activeServer(); a stale live roster silenced it
     * for the exact session that just chose an insecure server.
     */
    public function testHttpSubmitKeepsTheNewServerLiveSoTheBannerCanFireFirstSession(): void
    {
        [$app] = $this->makeApp(null, new FakeTransport());

        [$next] = $app->update(new SubmitServerMsg('http://lab.local:8096'));

        $active = $next->config()->activeServer();
        self::assertNotNull($active, 'the insecure choice must be visible to the live model');
        self::assertTrue(Config::isInsecureUrl($active->url), 'the banner reads the live config — a stale roster means silent http');
    }

    /**
     * [review console__srphp, CU-003] the save-failure arm carries the
     * in-memory choice too: the API already points at the submitted server,
     * so a stale live config would both silence the banner and set up the
     * same roster clobber on the next successful save.
     */
    public function testServerSubmitSurvivingAFailedSaveStillCarriesTheNewConfig(): void
    {
        [$app, , $api] = $this->makeApp(null, new FakeTransport());

        // A regular file where the config DIRECTORY would live: save() throws.
        if (!is_dir($this->dir)) {
            mkdir($this->dir, 0o700, true);
        }
        $blocker = $this->dir . '/blocker';
        file_put_contents($blocker, '');
        putenv('XDG_CONFIG_HOME=' . $blocker);

        try {
            [$next, $cmd] = $app->update(new SubmitServerMsg('https://chosen.tld'));

            self::assertSame('https://chosen.tld', $api->baseUrl(), 'the client still points at the chosen server');
            self::assertNotNull($cmd, 'the failure toast rides the restore');
            self::assertSame(
                'https://chosen.tld',
                $next->config()->activeServer()?->url,
                'the live model keeps the chosen server instead of the roster-less old config',
            );
        } finally {
            putenv('XDG_CONFIG_HOME=' . $this->dir);
            @unlink($blocker);
        }
    }

    /**
     * [review console__secaudit, M-CONSOLE-52] saving an http:// server stays
     * possible but never silent: the restore Cmd rides together with a warning
     * toast naming the credential exposure. The https arm above pins that the
     * plain Cmd shape (no batch) is untouched for TLS servers.
     */
    public function testSubmittingAnHttpServerWarnsWithAToastAlongsideTheRestore(): void
    {
        [$app, , $api] = $this->makeApp(null, new FakeTransport());

        [, $cmd] = $app->update(new SubmitServerMsg('http://lab.local:8096'));

        $result = $cmd !== null ? $cmd() : null;
        self::assertInstanceOf(BatchMsg::class, $result, 'the restore and the security warning travel together');
        self::assertSame('http://lab.local:8096', $api->baseUrl(), 'the save itself is not refused');

        $toast = null;
        foreach ($result->cmds as $child) {
            $msg = $child();
            if ($msg instanceof ShowToastMsg) {
                $toast = $msg;
            }
        }

        self::assertNotNull($toast, 'the exposure must reach the user as a toast');
        self::assertStringContainsString('insecure connection', (string) $toast->message);
    }

    /**
     * [review console__secaudit, M-CONSOLE-52] the persistent banner rides the
     * frame's top border while the ACTIVE server is http — and only then.
     */
    public function testBannerRidesTheTopBorderWhileTheActiveServerIsHttp(): void
    {
        [$insecure] = $this->makeApp('http://lab.local:8096', new FakeTransport());

        // [console-once-017 r1] the frame border is now arm-aware (rounded on
        // a Unicode terminal, '+---+' on a plain one), so the pin reads the
        // arm's OWN top-left rune rather than a hard-coded ╭ — it proves the
        // banner rides the border on either terminal, not just the ambient one.
        $corner = Theme::frameBorder()->topLeft;
        self::assertStringStartsWith(
            $corner . ' ⚠ This server uses an insecure connection',
            $insecure->view(),
            'the top border carries the warning'
        );

        [$secure] = $this->makeApp('https://good.tld', new FakeTransport());

        $view = $secure->view();
        self::assertStringStartsWith($corner, $view, 'the frame is still framed');
        self::assertStringNotContainsString('insecure connection', $view, 'TLS gets no banner');
    }

    /**
     * [review console-shell-013] Acceptance: boot an insecure server (unit
     * frame render, no live TTY) and the auth.insecure_warning sentence must
     * occur EXACTLY ONCE in the composed screen — the App's
     * withInsecureBanner() top-border splice is the single owning layer.
     * Before this step LoginScreen also painted the sentence into its body,
     * so the composed http login frame carried it twice.
     */
    public function testInsecureWarningOccursExactlyOnceOnTheComposedLoginFrame(): void
    {
        [$app] = $this->makeApp('http://lab.local:8096', new FakeTransport());
        $resolved = $this->runCmd($app->init());
        self::assertInstanceOf(BootResolvedMsg::class, $resolved);

        [$next] = $app->update($resolved);
        self::assertSame(Route::Login, $next->route(), 'the composed frame under test is the login screen');

        $view = $next->view();
        // Count the sentence's stable leading clause: every layer that paints
        // auth.insecure_warning renders it, and the banner's width truncation
        // never reaches this far.
        $clause = 'This server uses an insecure connection';
        self::assertStringStartsWith(
            Theme::frameBorder()->topLeft . ' ⚠ ' . $clause,
            $view,
            'the single occurrence rides the top border'
        );
        self::assertSame(1, substr_count($view, $clause), 'the warning renders exactly once — the banner layer owns it');
    }

    public function testEmptyServerSubmissionReturnsToWizardWithError(): void
    {
        [$app] = $this->makeApp(null, new FakeTransport());

        [$next, $cmd] = $app->update(new SubmitServerMsg('   '));

        self::assertSame(Route::ServerSetup, $next->route());
        $screen = $next->screen();
        self::assertInstanceOf(ServerScreen::class, $screen);
        self::assertNotNull($screen->error);
        self::assertInstanceOf(\Closure::class, $cmd, 'wizard is re-focused');
    }

    public function testLoginSubmittedRunsLoginAndSucceeds(): void
    {
        [$app] = $this->makeApp('https://srv', (new FakeTransport())->json(200, [
            'access_token' => 'a', 'refresh_token' => 'r', 'token_type' => 'Bearer', 'expires_in' => 3600,
            'user' => ['id' => 'u1', 'username' => 'joe'],
        ]));

        [, $cmd] = $app->update(new SubmitLoginMsg('joe', 'pw'));
        $result = $this->runCmd($cmd);

        self::assertInstanceOf(LoginDoneMsg::class, $result);
        self::assertSame('joe', $result->user->username);
    }

    public function testLoginSubmittedSurfacesInvalidCredentials(): void
    {
        [$app] = $this->makeApp('https://srv', (new FakeTransport())->json(401, ['error' => 'Invalid username or password']));

        [, $cmd] = $app->update(new SubmitLoginMsg('joe', 'bad'));
        $result = $this->runCmd($cmd);

        self::assertInstanceOf(LoginFailedMsg::class, $result);
        // The envelope carries no `code`, so this is the codeless wire arm of
        // ExceptionSentences: server prose, sentence-terminated at the display
        // boundary [review console-screens-008]. With a code beside it the same
        // 401 renders its catalog line instead — pinned in
        // tests/I18n/ExceptionSentencesTest.php [review console-screens-007].
        self::assertSame('Invalid username or password.', $result->reason);
    }

    public function testFailedLoginCarriesTheTypedUsernameBackToTheForm(): void
    {
        // [review m49] a mistyped password must not make the user retype the
        // part they got right — the username travels with the failure and
        // pre-fills the rebuilt form; only the password is discarded.
        [$app] = $this->makeApp('https://srv', (new FakeTransport())->json(401, ['error' => 'Invalid username or password']));

        [, $cmd] = $app->update(new SubmitLoginMsg('joe', 'bad'));
        $result = $this->runCmd($cmd);

        self::assertInstanceOf(LoginFailedMsg::class, $result);
        self::assertSame('joe', $result->username, 'the failure msg carries the typed username');

        [$next] = $app->update($result);
        $screen = $next->screen();
        self::assertInstanceOf(LoginScreen::class, $screen);
        self::assertSame('joe', $screen->form->getString('username'), 'the rebuilt form is pre-filled');
        self::assertSame('', $screen->form->getString('password'), '... and only the password starts empty');
    }

    public function testLoginRebuiltWithoutAFailedAttemptStaysEmpty(): void
    {
        // The pre-fill must not leak into fresh login surfaces: sessions
        // expired and cold opens rebuild the empty form (default '').
        [$app] = $this->makeApp('https://srv', new FakeTransport());

        [$next] = $app->update(new LoginFailedMsg('Your session expired.'));

        self::assertSame('', $next->screen()->form->getString('username'));
    }

    public function testLoginSubmittedSurfacesNetworkErrorFriendly(): void
    {
        [$app] = $this->makeApp('https://srv', (new FakeTransport())->fail(new \RuntimeException('refused')));

        [, $cmd] = $app->update(new SubmitLoginMsg('joe', 'pw'));
        $result = $this->runCmd($cmd);

        self::assertInstanceOf(LoginFailedMsg::class, $result);
        self::assertStringContainsString('Could not reach the server', $result->reason);
    }

    public function testLoginSubmittedNeverSurfacesTransportInternals(): void
    {
        // review console__copywriter M11 mutation pin: reverting the
        // ApiClient NetworkError source fix (raw prose appended to the
        // message) or the friendlyError delegation reddens this test.
        $hostile = "cURL error 7: Failed to connect to 192.168.1.50 port 8097 /home/deploy/.netrc SQLSTATE[HY000]";
        [$app] = $this->makeApp('https://srv', (new FakeTransport())->fail(new \RuntimeException($hostile)));

        [, $cmd] = $app->update(new SubmitLoginMsg('joe', 'pw'));
        $result = $this->runCmd($cmd);

        self::assertInstanceOf(LoginFailedMsg::class, $result);
        self::assertSame('Could not reach the server. Check the URL and your connection.', $result->reason);
        foreach (['cURL error', '192.168.1.50', '/home/deploy', 'SQLSTATE'] as $token) {
            self::assertStringNotContainsString($token, $result->reason, "internal detail {$token} leaked into the login headline");
        }
    }

    public function testFriendlyErrorNeverEchoesUnknownThrowableInternals(): void
    {
        // M11 mutation pin for the ladder itself: reverting friendlyError()
        // to the pre-fix verbatim getMessage() echo reddens this test —
        // a non-API throw (DTO mapping TypeError, JSON parse prose) reaches
        // the login headline with raw internals under the old shape.
        [$app] = $this->makeApp('https://srv', new FakeTransport());
        $method = new \ReflectionMethod(App::class, 'friendlyError');

        $text = $method->invoke($app, new \RuntimeException('SQLSTATE[HY000] [1045] /home/deploy/.phlix/keys.json'));

        self::assertSame('Could not sign in. Please try again.', $text);
    }

    public function testLoginSucceededRoutesToBrowse(): void
    {
        [$app] = $this->makeApp('https://srv', new FakeTransport());
        $user = AuthUser::fromArray(['id' => 'u1', 'username' => 'joe']);

        [$next, $cmd] = $app->update(new LoginDoneMsg($user));

        self::assertSame(Route::Browse, $next->route());
        self::assertInstanceOf(BrowseScreen::class, $next->screen());
        self::assertInstanceOf(\Closure::class, $cmd, 'browse loads its data on enter');
    }

    public function testLoginFailedReturnsToLoginWithError(): void
    {
        [$app] = $this->makeApp('https://srv', new FakeTransport());

        [$next] = $app->update(new LoginFailedMsg('Account is pending approval'));

        self::assertSame(Route::Login, $next->route());
        $screen = $next->screen();
        self::assertInstanceOf(LoginScreen::class, $screen);
        self::assertSame('Account is pending approval', $screen->error);
    }

    public function testSessionExpiredReturnsToLogin(): void
    {
        [$app] = $this->makeApp('https://srv', new FakeTransport());

        [$next] = $app->update(new SessionExpiredMsg('Your session expired. Please sign in again.'));

        self::assertSame(Route::Login, $next->route());
        $screen = $next->screen();
        self::assertInstanceOf(LoginScreen::class, $screen);
        self::assertSame('Your session expired. Please sign in again.', $screen->error);
    }

    private function browsing(?FakeTransport $transport = null): App
    {
        // Log in through the real AuthStore path (over a login transport) so
        // `currentUser()` is populated — the App's palette + global search are
        // gated on it ({@see App::paletteAndSearchAvailable()}).
        $transport ??= (new FakeTransport())->json(200, [
            'access_token' => 'a', 'refresh_token' => 'r', 'token_type' => 'Bearer', 'expires_in' => 3600,
            'user' => ['id' => 'u1', 'username' => 'joe', 'is_admin' => 0, 'status' => 'active'],
        ]);
        [$app, $auth] = $this->makeApp('https://srv', $transport);
        $this->hResolve($auth->login('joe', 'secret'));
        [$browse] = $app->update(new LoginDoneMsg($auth->currentUser() ?? AuthUser::fromArray([])));

        return $browse;
    }

    /**
     * Settle a fresh browse home: one library answered, so the screen is no
     * longer in its loading body. [phlix-console-client__screens::S-screens-063]
     * made BrowseScreen a Loadable shimmer host — the honest base for a test
     * that wants a NON-loading top screen has to feed that answer, exactly as
     * the live app does when the libraries leg lands.
     *
     * A shimmer chain already in flight from the loading landing is drained the
     * same way the runtime drains it: one ShimmerTickMsg fires, finds nothing
     * loading, and clears the flag (the single-chain law means a later push
     * cannot arm a second one while it is still up). The drain advances the
     * phase by one, which is why the phase pins below read relatively.
     *
     * @param list<Library> $libraries
     */
    private function settleBrowse(App $app, array $libraries = []): App
    {
        if ($libraries === []) {
            $libraries = [Library::fromArray(['id' => 'lib-a', 'name' => 'Movies', 'type' => 'movie'])];
        }
        [$settled] = $app->update(new LibrariesLoadedMsg($libraries));
        self::assertFalse($settled->screen()?->isLoading(), 'the settled browse home is not loading');

        if ($settled->isShimmerTicking()) {
            [$settled] = $settled->update(new \Phlix\Console\Msg\ShimmerTickMsg());
            self::assertFalse($settled->isShimmerTicking(), 'the in-flight tick stops on a settled top screen');
        }

        return $settled;
    }

    public function testOpenLibraryPushesLibraryScreen(): void
    {
        $browse = $this->browsing();
        self::assertSame(1, $browse->stackDepth());

        [$lib, $cmd] = $browse->update(new OpenLibraryMsg('lib-a', 'Movies'));

        self::assertSame(Route::Library, $lib->route());
        self::assertInstanceOf(LibraryScreen::class, $lib->screen());
        self::assertSame(2, $lib->stackDepth(), 'library is pushed onto Browse');
        self::assertInstanceOf(\Closure::class, $cmd, 'the library loads its first window on push');
    }

    public function testOpenAMusicLibraryPushesTheMusicScreen(): void
    {
        $browse = $this->browsing();

        [$music, $cmd] = $browse->update(new OpenLibraryMsg('lib-music', 'Tunes', LibraryKind::Music));

        self::assertSame(Route::Music, $music->route());
        self::assertInstanceOf(MusicScreen::class, $music->screen());
        self::assertSame(2, $music->stackDepth(), 'music is pushed onto Browse');
        self::assertInstanceOf(\Closure::class, $cmd, 'the music screen fetches its albums on push');
    }

    public function testReopeningAMusicLibraryWithinTheTtlRefetchesNothing(): void
    {
        // The paging stores are App-held now [phlix-console-api-006]: leaving
        // a music screen and re-opening it within the TTL rides the same
        // cache — no second /music/albums request.
        $transport = (new FakeTransport())
            ->json(200, [
                'access_token' => 'a', 'refresh_token' => 'r', 'token_type' => 'Bearer', 'expires_in' => 3600,
                'user' => ['id' => 'u1', 'username' => 'joe', 'is_admin' => 0, 'status' => 'active'],
            ])
            ->json(200, [
                'albums' => [[
                    'name' => 'Abbey Road', 'artist' => 'The Beatles', 'year' => 1969, 'track_count' => 1,
                    'tracks' => [['id' => 't1', 'name' => 'x', 'metadata' => ['title' => 'Come Together', 'duration_secs' => 259]]],
                ]],
                'total' => 1, 'limit' => 100, 'offset' => 0,
            ]);
        [$app, $auth] = $this->makeApp('https://srv', $transport);
        $this->hResolve($auth->login('joe', 'secret'));
        [$browse] = $app->update(new LoginDoneMsg($auth->currentUser() ?? AuthUser::fromArray([])));

        [$music, $cmd] = $browse->update(new OpenLibraryMsg('lib-music', 'Tunes', LibraryKind::Music));
        $this->drainBatchCmds($cmd);
        $afterFirst = $transport->requestCount();
        self::assertGreaterThan(1, $afterFirst, 'precondition: the first open fetched the album page');

        [$back] = $music->update(new NavigateBackMsg());
        [$again, $cmd2] = $back->update(new OpenLibraryMsg('lib-music', 'Tunes', LibraryKind::Music));
        $this->drainBatchCmds($cmd2);

        self::assertSame(Route::Music, $again->route(), 'sanity: the re-open pushed the screen again');
        self::assertSame($afterFirst, $transport->requestCount(), 'the re-open rides the App-held store cache — zero refetches');
    }

    public function testReopeningFavoritesWithinTheTtlRefetchesNothing(): void
    {
        // Favorites is App-held too, but goBrowse() (every authenticated entry)
        // drops its slot so a later user never sees an earlier one's list.
        $transport = (new FakeTransport())
            ->json(200, [
                'access_token' => 'a', 'refresh_token' => 'r', 'token_type' => 'Bearer', 'expires_in' => 3600,
                'user' => ['id' => 'u1', 'username' => 'joe', 'is_admin' => 0, 'status' => 'active'],
            ])
            ->json(200, ['items' => [['id' => 'm1', 'name' => 'Movie One', 'type' => 'movie']], 'total' => 1, 'limit' => 100, 'offset' => 0]);
        [$app, $auth] = $this->makeApp('https://srv', $transport);
        $this->hResolve($auth->login('joe', 'secret'));
        [$browse] = $app->update(new LoginDoneMsg($auth->currentUser() ?? AuthUser::fromArray([])));

        [$favorites, $cmd] = $browse->update(new OpenFavoritesMsg());
        $this->drainBatchCmds($cmd);
        $afterFirst = $transport->requestCount();
        self::assertGreaterThan(1, $afterFirst, 'precondition: the first favorites open fetched');

        [$back] = $favorites->update(new NavigateBackMsg());
        [$again, $cmd2] = $back->update(new OpenFavoritesMsg());
        $this->drainBatchCmds($cmd2);

        self::assertSame($afterFirst, $transport->requestCount(), 'the re-open rides the App-held favorites cache');
    }

    public function testAFavoriteToggleFromDetailRefetchesTheFavoritesList(): void
    {
        // [S-api-09 r1] Favorites is App-held now, so a favorite write from the
        // detail screen must bust the shared cache: re-opening Favorites right
        // after the toggle refetches instead of serving the pre-toggle list
        // until the 60s TTL lapses. The FavoriteToggleDoneMsg arm mirrors the
        // WatchedToggleDoneMsg arm's invalidation (the failed arm keeps the cache:
        // the server state did not change).
        $transport = (new FakeTransport())
            ->json(200, [
                'access_token' => 'a', 'refresh_token' => 'r', 'token_type' => 'Bearer', 'expires_in' => 3600,
                'user' => ['id' => 'u1', 'username' => 'joe', 'is_admin' => 0, 'status' => 'active'],
            ])
            ->json(200, ['items' => [], 'total' => 0, 'limit' => 100, 'offset' => 0])
            ->json(200, ['item' => ['id' => 'm2', 'name' => 'Movie Two', 'type' => 'movie', 'is_favorite' => false]])
            ->json(200, ['ok' => true])
            ->json(200, [
                'items' => [['id' => 'm2', 'name' => 'Movie Two', 'type' => 'movie', 'is_favorite' => true]],
                'total' => 1, 'limit' => 100, 'offset' => 0,
            ]);
        [$app, $auth] = $this->makeApp('https://srv', $transport);
        $this->hResolve($auth->login('joe', 'secret'));
        [$browse] = $app->update(new LoginDoneMsg($auth->currentUser() ?? AuthUser::fromArray([])));

        // Only /favorites requests are counted, so the detail item fetch and the
        // toggle POST cannot skew the pin.
        $favoritesFetches = static function () use ($transport): int {
            return count(array_filter(
                $transport->requests,
                static fn (array $r): bool => str_contains($r['url'], '/api/v1/users/me/favorites'),
            ));
        };

        // Open Favorites (fetch #1), back out, open the detail (item fetch).
        [$favorites, $cmd] = $browse->update(new OpenFavoritesMsg());
        $this->drainBatchCmds($cmd);
        self::assertSame(1, $favoritesFetches(), 'precondition: the first favorites open fetched');

        [$back] = $favorites->update(new NavigateBackMsg());
        [$detail, $cmd] = $back->update(new OpenDetailMsg('m2', 'Movie Two'));
        $loaded = null;
        foreach ($this->runCmdMsgs($cmd) as $msg) {
            if ($msg instanceof DetailLoadedMsg) {
                $loaded = $msg;
            }
        }
        self::assertInstanceOf(DetailLoadedMsg::class, $loaded, 'precondition: the detail fetched its item');
        [$detail] = $detail->update($loaded);

        // 'f' adds the favorite; the success result lands back on the detail screen.
        [$toggled, $cmd] = $detail->update(new KeyMsg(KeyType::Char, 'f'));
        $result = null;
        foreach ($this->runCmdMsgs($cmd) as $msg) {
            if ($msg instanceof FavoriteToggleDoneMsg) {
                $result = $msg;
            }
        }
        self::assertInstanceOf(FavoriteToggleDoneMsg::class, $result, 'precondition: the toggle POST resolved');
        [$settled] = $toggled->update($result);

        // Re-open Favorites inside the TTL: the toggle busted the cache, so the
        // list refetches (red at 0997077: the shared cache served the stale page).
        [$browse2] = $settled->update(new NavigateBackMsg());
        [, $cmd] = $browse2->update(new OpenFavoritesMsg());
        $this->drainBatchCmds($cmd);

        self::assertSame(
            2,
            $favoritesFetches(),
            'a favorite toggle from the detail invalidates the App-held favorites cache — the re-open refetches',
        );
    }

    public function testANonMusicLibraryStillPushesTheLibraryScreen(): void
    {
        $browse = $this->browsing();

        [$lib] = $browse->update(new OpenLibraryMsg('lib-a', 'Movies', LibraryKind::Movie));

        self::assertSame(Route::Library, $lib->route());
        self::assertInstanceOf(LibraryScreen::class, $lib->screen());
    }

    public function testOpenABookLibraryPushesTheBooksScreenWithItemCountAsTheGridTotal(): void
    {
        $browse = $this->browsing();

        [$books, $cmd] = $browse->update(new OpenLibraryMsg('lib-books', 'Reads', LibraryKind::Book, 42));

        self::assertSame(Route::Books, $books->route());
        $screen = $books->screen();
        self::assertInstanceOf(BooksScreen::class, $screen);
        self::assertSame(2, $books->stackDepth(), 'books is pushed onto Browse');
        self::assertSame(42, $screen->grid()->total(), 'the library item count seeds the grid total');
        self::assertInstanceOf(\Closure::class, $cmd, 'the books screen fetches its first window on push');
    }

    public function testOpenBookMsgPushesTheBookDetailScreen(): void
    {
        $browse = $this->browsing();

        [$detail, $cmd] = $browse->update(new OpenBookMsg('b1', 'Dune'));

        self::assertSame(Route::BookDetail, $detail->route());
        self::assertInstanceOf(BookDetailScreen::class, $detail->screen());
        self::assertSame(2, $detail->stackDepth(), 'the book detail is pushed on top, not replaced');
        self::assertInstanceOf(\Closure::class, $cmd, 'the book detail fetches its book on push');
    }

    public function testOpenLibraryMsgCarriesTheItemCountToTheBooksScreen(): void
    {
        // The end-to-end thread: a book-typed OpenLibraryMsg with a non-zero item
        // count surfaces as the BooksScreen grid total.
        [$books] = $this->browsing()->update(new OpenLibraryMsg('lib-books', 'Reads', LibraryKind::Book, 7));

        $screen = $books->screen();
        self::assertInstanceOf(BooksScreen::class, $screen);
        self::assertSame(7, $screen->grid()->total());
    }

    public function testOpenAnAudiobookLibraryPushesTheAudiobooksScreen(): void
    {
        $browse = $this->browsing();

        [$audiobooks, $cmd] = $browse->update(new OpenLibraryMsg('lib-ab', 'Listens', LibraryKind::Audiobook));

        self::assertSame(Route::Audiobooks, $audiobooks->route());
        self::assertInstanceOf(AudiobooksScreen::class, $audiobooks->screen());
        self::assertSame(2, $audiobooks->stackDepth(), 'audiobooks is pushed onto Browse');
        self::assertInstanceOf(\Closure::class, $cmd, 'the audiobooks screen fetches its list on push');
    }

    public function testANonAudiobookLibraryStillRoutesAsBefore(): void
    {
        $browse = $this->browsing();

        [$lib] = $browse->update(new OpenLibraryMsg('lib-a', 'Movies', LibraryKind::Movie));

        self::assertSame(Route::Library, $lib->route());
        self::assertInstanceOf(LibraryScreen::class, $lib->screen());
    }

    public function testOpenAudiobookMsgPushesTheAudiobookDetailScreen(): void
    {
        $browse = $this->browsing();

        [$detail, $cmd] = $browse->update(new OpenAudiobookMsg('ab1', 'Dune'));

        self::assertSame(Route::AudiobookDetail, $detail->route());
        self::assertInstanceOf(AudiobookDetailScreen::class, $detail->screen());
        self::assertSame(2, $detail->stackDepth(), 'the audiobook detail is pushed on top, not replaced');
        self::assertInstanceOf(\Closure::class, $cmd, 'the audiobook detail fetches its detail + chapters + progress on push');

        // The App owns the audiobook audio now, so the detail screen is a pure
        // chapter list — it is NOT Teardownable (leaving it does not stop playback).
        self::assertNotInstanceOf(Teardownable::class, $detail->screen());
    }

    public function testOpenAudiobookScreenIsNotTeardownableAndDoesNotStopAudioOnLeave(): void
    {
        // The AudiobookDetailScreen no longer owns audio — popping it must NOT tear
        // anything down (the App owns the AudiobookSession). Proven by the persist
        // test below; here we just confirm the pushed screen is not Teardownable.
        [$detail] = $this->browsing()->update(new OpenAudiobookMsg('ab1', 'Dune'));

        self::assertInstanceOf(AudiobookDetailScreen::class, $detail->screen());
        self::assertNotInstanceOf(Teardownable::class, $detail->screen());
    }

    public function testOpenAPhotoLibraryPushesThePhotosScreen(): void
    {
        $browse = $this->browsing();

        [$photos, $cmd] = $browse->update(new OpenLibraryMsg('lib-photos', 'Snaps', LibraryKind::Photo));

        self::assertSame(Route::Photos, $photos->route());
        self::assertInstanceOf(PhotosScreen::class, $photos->screen());
        self::assertSame(2, $photos->stackDepth(), 'photos is pushed onto Browse');
        self::assertInstanceOf(\Closure::class, $cmd, 'the photos screen fetches its albums on push');
    }

    public function testANonPhotoLibraryStillRoutesAsBefore(): void
    {
        $browse = $this->browsing();

        [$lib] = $browse->update(new OpenLibraryMsg('lib-a', 'Movies', LibraryKind::Movie));

        self::assertSame(Route::Library, $lib->route());
        self::assertInstanceOf(LibraryScreen::class, $lib->screen());
    }

    public function testOpenPhotoAlbumMsgPushesThePhotoAlbumScreen(): void
    {
        $browse = $this->browsing();
        $album = PhotoAlbum::fromArray([
            'id' => 'a0',
            'date' => '2026-06-23',
            'photo_count' => 1,
            'photos' => [['id' => 'p0', 'name' => 'p0.jpg', 'thumbnail_url' => 'https://srv/t.png']],
        ]);

        [$albumScreen, $cmd] = $browse->update(new OpenPhotoAlbumMsg($album));

        self::assertSame(Route::PhotoAlbum, $albumScreen->route());
        $screen = $albumScreen->screen();
        self::assertInstanceOf(PhotoAlbumScreen::class, $screen);
        self::assertSame(2, $albumScreen->stackDepth(), 'the album is pushed on top, not replaced');
        self::assertSame(1, $screen->grid()->total(), 'the album photos seed the grid');
        // The album carries its photos (each with a signed thumbnail), so init
        // loads the visible thumbnails directly.
        self::assertInstanceOf(\Closure::class, $cmd, 'the album loads its visible thumbnails on push');
    }

    public function testOpenPhotoMsgPushesThePhotoViewerScreen(): void
    {
        $browse = $this->browsing();
        $album = PhotoAlbum::fromArray([
            'id' => 'a0',
            'date' => '2026-06-23',
            'photo_count' => 2,
            'photos' => [
                ['id' => 'p0', 'name' => 'p0.jpg', 'thumbnail_url' => 'https://srv/t0.png', 'full_url' => 'https://srv/f0.png'],
                ['id' => 'p1', 'name' => 'p1.jpg', 'thumbnail_url' => 'https://srv/t1.png', 'full_url' => 'https://srv/f1.png'],
            ],
        ]);

        [$viewer, $cmd] = $browse->update(new OpenPhotoMsg($album, 1));

        self::assertSame(Route::PhotoViewer, $viewer->route());
        $screen = $viewer->screen();
        self::assertInstanceOf(PhotoViewerScreen::class, $screen);
        self::assertSame(2, $viewer->stackDepth(), 'the viewer is pushed on top, not replaced');
        self::assertSame(1, $screen->index(), 'the viewer opens at the requested index');
        // The photo carries a signed full_url to fetch, so init returns a load
        // Cmd (the EXIF detail is lazy [phlix-console-screens-020] and rides the
        // first panel open, not the push).
        self::assertInstanceOf(\Closure::class, $cmd, 'the viewer loads the photo image on push');
    }

    public function testOpenAlbumPushesTheAlbumScreen(): void
    {
        $browse = $this->browsing();
        $album = Album::fromArray([
            'name' => 'Abbey Road',
            'artist' => 'The Beatles',
            'year' => 1969,
            'track_count' => 1,
            'tracks' => [['id' => 't1', 'metadata' => ['title' => 'Come Together']]],
        ]);

        [$albumScreen, $cmd] = $browse->update(new OpenAlbumMsg($album));

        self::assertSame(Route::Album, $albumScreen->route());
        self::assertInstanceOf(AlbumScreen::class, $albumScreen->screen());
        self::assertSame(2, $albumScreen->stackDepth(), 'the album is pushed on top, not replaced');
        self::assertNull($cmd, 'the album carries its tracks, so there is nothing to fetch');

        // The AlbumScreen is a pure list now (the App owns the music audio), so it
        // is NOT Teardownable — leaving it does not stop playback.
        self::assertNotInstanceOf(Teardownable::class, $albumScreen->screen());
    }

    public function testOpenDetailPushesDetailScreen(): void
    {
        $browse = $this->browsing();

        [$detail, $cmd] = $browse->update(new OpenDetailMsg('m1', 'The Matrix'));

        self::assertSame(Route::Detail, $detail->route());
        self::assertInstanceOf(DetailScreen::class, $detail->screen());
        self::assertSame(2, $detail->stackDepth(), 'detail is pushed onto Browse');
        self::assertInstanceOf(\Closure::class, $cmd, 'the detail fetches its item on push');
    }

    public function testPlayRequestPushesThePlayerScreen(): void
    {
        $browse = $this->browsing();
        $item = MediaItem::fromArray([
            'id' => 'm1',
            'name' => 'The Matrix',
            'type' => 'movie',
            'stream_url' => 'https://srv/media/m1/stream?sig=x',
        ]);

        [$player, $cmd] = $browse->update(new PlayRequestedMsg($item));

        self::assertSame(Route::Player, $player->route());
        self::assertInstanceOf(PlayerScreen::class, $player->screen());
        self::assertSame(2, $player->stackDepth(), 'player is pushed onto Browse');
        // The build Cmd is returned but intentionally NOT invoked here — running it
        // would spawn real ffmpeg. The player's own tests drive it with a fake factory.
        self::assertInstanceOf(\Closure::class, $cmd);
    }

    public function testOpeningThePlayerInstallsTheWorkermanBridgeExactlyOnce(): void
    {
        // Interactive boot law (event-loop bridge lane): opening the player —
        // the only SyncPlayService construction site — must arm Workerman's
        // global pump (and the Timer facade riding it) before any dial is
        // possible, and a second player open must reuse, never stack.
        $globalEventBefore = Worker::$globalEvent;
        $timerEvent = new \ReflectionProperty(Timer::class, 'event');
        $timerEventBefore = $timerEvent->getValue();
        Worker::$globalEvent = null;
        $timerEvent->setValue(null, null);

        try {
            $browse = $this->browsing();
            $item = MediaItem::fromArray([
                'id' => 'm1',
                'name' => 'The Matrix',
                'type' => 'movie',
                'stream_url' => 'https://srv/media/m1/stream?sig=x',
            ]);

            [$player] = $browse->update(new PlayRequestedMsg($item));

            self::assertInstanceOf(WorkermanEventBridge::class, Worker::$globalEvent);
            self::assertSame(
                Worker::$globalEvent,
                $timerEvent->getValue(),
                'Timer::add must route through the installed bridge',
            );
            $first = Worker::$globalEvent;

            // Second player open from the same pre-player state: idempotent.
            [$playerAgain] = $browse->update(new PlayRequestedMsg($item));
            self::assertSame($first, Worker::$globalEvent, 'a second boot never stacks bridges');
            self::assertInstanceOf(PlayerScreen::class, $playerAgain->screen());
        } finally {
            Worker::$globalEvent = $globalEventBefore;
            $timerEvent->setValue(null, $timerEventBefore);
        }
    }

    public function testCastRequestPushesTheCastScreen(): void
    {
        $browse = $this->browsing();
        $item = MediaItem::fromArray([
            'id' => 'm1',
            'name' => 'The Matrix',
            'type' => 'movie',
            'stream_url' => 'https://srv/media/m1/stream?sig=x',
        ]);

        [$cast, $cmd] = $browse->update(new CastRequestedMsg($item));

        self::assertSame(Route::Cast, $cast->route());
        self::assertInstanceOf(CastScreen::class, $cast->screen());
        self::assertSame(2, $cast->stackDepth(), 'cast is pushed onto Browse');
        // The discovery fetch is returned (and intentionally not invoked here).
        self::assertInstanceOf(\Closure::class, $cmd);
    }

    public function testCtrlCQuitsWithThePlayerOnTop(): void
    {
        $item = MediaItem::fromArray([
            'id' => 'm1',
            'name' => 'The Matrix',
            'type' => 'movie',
            'stream_url' => 'https://srv/media/m1/stream?sig=x',
        ]);
        [$player] = $this->browsing()->update(new PlayRequestedMsg($item));

        // The App tears down a Teardownable top screen before quitting; on a
        // not-yet-ready player that teardown is a safe no-op, and it still quits.
        [, $cmd] = $player->update(new KeyMsg(KeyType::Char, 'c', ctrl: true));

        self::assertInstanceOf(QuitMsg::class, $cmd?->__invoke());
    }

    public function testTeardownForExitStopsTeardownableTopAndNowPlayingTogether(): void
    {
        // [review M1] the shared quit-path teardown: top screen + App audio, in
        // one call every quit arm can use. Repeat safety comes from the
        // concrete teardowns' own tornDown guards (PlayerScreen / the two
        // session classes) — the spy counts raw calls, the mock sees one
        // per invocation of this method.
        $screen = new SpyTeardownScreen();
        $session = $this->createMock(NowPlayingSession::class);
        $session->expects(self::once())->method('teardown');
        $app = $this->appWithNowPlaying([
            ['route' => Route::Player, 'screen' => $screen],
        ], $session);

        $app->teardownForExit();

        self::assertSame(1, $screen->teardownCalls);
    }

    public function testTeardownForExitWalksTheWholeStack(): void
    {
        // [review console__qa C2] the palette pushes its target ON TOP of the
        // player, so at quit time the Teardownable frame is routinely buried,
        // not on top. A top-only tear leaked the buried player's ffmpeg/ffplay
        // on every quit path; the walk must reach every frame. Concrete
        // teardowns self-guard, and the spy counts raw calls, so 1 = reached
        // (parent: the buried spy got 0 — red-on-parent).
        $buried = new SpyTeardownScreen();
        $bottom = new SpyTeardownScreen();
        $top = new SpyTeardownScreen();
        $app = $this->appWithStack([
            ['route' => Route::Browse, 'screen' => $bottom],
            ['route' => Route::Player, 'screen' => $buried],
            ['route' => Route::Settings, 'screen' => $top],
        ]);

        $app->teardownForExit();

        self::assertSame(1, $buried->teardownCalls, 'the buried player is torn down, not leaked');
        self::assertSame(1, $bottom->teardownCalls);
        self::assertSame(1, $top->teardownCalls);
    }

    public function testCtrlCQuitTearsDownABuriedPlayer(): void
    {
        // The same law through the keyboard quit arm: Ctrl-C reaches every
        // frame via teardownForExit before the QuitMsg leaves.
        $buried = new SpyTeardownScreen();
        $app = $this->appWithStack([
            ['route' => Route::Browse, 'screen' => new SpyTeardownScreen()],
            ['route' => Route::Player, 'screen' => $buried],
            ['route' => Route::Settings, 'screen' => new SpyTeardownScreen()],
        ]);

        [, $cmd] = $app->update(new KeyMsg(KeyType::Char, 'c', ctrl: true));

        self::assertInstanceOf(QuitMsg::class, $cmd?->__invoke());
        self::assertSame(1, $buried->teardownCalls);
    }

    public function testArmSignalTeardownInstallsModelTearingHandlersOnInit(): void
    {
        // [review M1] `pkill phlix` / a closed terminal must tear the model's
        // subprocesses down BEFORE the loop unwinds: the arms installed from
        // init() read the Program's live model and kill() through it.
        if (!function_exists('pcntl_signal')) {
            self::markTestSkipped('pcntl not available');
        }

        $screen = new SpyTeardownScreen();
        $app = $this->appWithStack([
            ['route' => Route::Player, 'screen' => $screen],
        ]);
        $program = new Program($app, new ProgramOptions(
            input: fopen('php://memory', 'r+') ?: throw new \RuntimeException('memory stream unavailable'),
            output: fopen('php://memory', 'r+') ?: throw new \RuntimeException('memory stream unavailable'),
            loop: new StreamSelectLoop(),
        ));

        $prev = [
            SIGINT => pcntl_signal_get_handler(SIGINT),
            SIGTERM => pcntl_signal_get_handler(SIGTERM),
            SIGHUP => pcntl_signal_get_handler(SIGHUP),
        ];
        if (defined('SIGQUIT')) {
            $prev[SIGQUIT] = pcntl_signal_get_handler(SIGQUIT);
        }
        try {
            $app->armSignalTeardown($program);
            self::assertNull($app->init(), 'arming changes nothing but the handlers; the boot Cmd stays as built');

            $handler = pcntl_signal_get_handler(SIGTERM);
            self::assertInstanceOf(\Closure::class, $handler, 'the exit arms carry our handler after init()');

            if (defined('SIGQUIT')) {
                // [review m38] Ctrl-\ must reach the same teardown path — the
                // vendor arms no QUIT handler and its default leaves the
                // terminal in raw mode with the cursor hidden.
                self::assertInstanceOf(
                    \Closure::class,
                    pcntl_signal_get_handler(SIGQUIT),
                    'SIGQUIT joins the model-tearing exit arms'
                );
            }

            $handler();

            self::assertSame(1, $screen->teardownCalls, 'the signal path tears the model down first');
            self::assertTrue($program->wait());
        } finally {
            foreach ($prev as $signo => $previous) {
                if (is_array($previous) || $previous instanceof \Closure) {
                    pcntl_signal($signo, $previous);
                } else {
                    pcntl_signal($signo, is_int($previous) ? $previous : SIG_DFL);
                }
            }
        }
    }

    /**
     * A real PlayerScreen driven to autoplay WITH an open watch session — the
     * PlayerScreenTest::readyWithSession() drive re-homed here so the App's exit
     * drain can be proven against the screen's actual exit Cmds [S-playback-33].
     * The transport queue carries exactly the four init legs (markers, resume,
     * audio-tracks, create session); returns the frame the App would hold.
     */
    private function playerScreenWithLiveSession(FakeTransport $transport): PlayerScreen
    {
        $item = MediaItem::fromArray([
            'id' => 'm1',
            'name' => 'The Matrix',
            'type' => 'movie',
            'stream_url' => 'https://srv/media/m1/stream?exp=1&sig=abc',
        ]);
        $frames = [];
        for ($i = 0; $i < 60; $i++) {
            $frames[] = new RgbFrame(str_repeat("\x20\x30\x40", 64), 8, 8);
        }

        $decoder = new FakeDecoder($frames);
        $factory = static fn (string $url, int $c, int $r): Player => Player::fromDecoder(
            $decoder,
            fps: 24.0,
            totalFrames: 2400,
            cellsW: $c,
            cellsH: $r,
            videoPath: '/fake',
            paused: true,
        );
        $api = new ApiClient('https://srv', $transport);
        $screen = new PlayerScreen($item, 'https://srv', $api, $factory, new SyncPlayService($api), cols: 80, rows: 24);

        $cur = $screen;
        foreach ($this->runCmdMsgs($screen->init()) as $msg) {
            [$cur, $cmd] = $cur->update($msg);
            foreach ($this->runCmdMsgs($cmd) as $sub) {
                [$cur] = $cur->update($sub);
            }
        }

        self::assertSame(4, $transport->requestCount(), 'init consumed markers, resume, audio-tracks, session');
        self::assertInstanceOf(PlayerScreen::class, $cur);
        self::assertTrue($cur->isReady(), 'the drive reached autoplay with a live player');

        return $cur;
    }

    public function testSignalQuitDrivesThePlayersFinalExitReportBeforeTeardown(): void
    {
        // [review console__playback 067] The final report batch only existed on the
        // screen's own Esc arm; a signal quit tore the subprocesses down and LEFT
        // the watch session open on the server, dropping the last progress
        // heartbeat. The SIGQUIT handler must drain the live player's exit Cmds
        // (heartbeat POST + session-end DELETE) before anything stops.
        if (!function_exists('pcntl_signal')) {
            self::markTestSkipped('ext-pcntl is not available');
        }

        $markers = [
            'item_id' => 'm1',
            'intro_marker' => ['start_seconds' => 5.0, 'end_seconds' => 30.0],
            'outro_marker' => ['start_seconds' => 90.0, 'end_seconds' => 100.0],
            'chapters' => [
                ['start_seconds' => 0.0, 'end_seconds' => 50.0, 'title' => 'Part 1'],
                ['start_seconds' => 50.0, 'end_seconds' => 100.0, 'title' => 'Part 2'],
            ],
            'skip_button_spec' => [
                'skip_intro_start' => 5.0,
                'skip_intro_end' => 30.0,
                'skip_outro_start' => 90.0,
                'skip_outro_end' => 100.0,
            ],
        ];
        $playback = [
            'playback_info' => [
                'id' => 'm1',
                'name' => 'The Matrix',
                'type' => 'movie',
                'media_sources' => [
                    ['id' => 'default', 'container' => 'mkv', 'path' => '/media/m1.mkv', 'direct_play' => true],
                ],
                'markers' => [
                    'skip_intro_start' => 5.0,
                    'skip_intro_end' => 30.0,
                    'skip_outro_start' => 90.0,
                    'skip_outro_end' => 100.0,
                ],
                'audio_tracks' => [],
                'subtitle_tracks' => [],
            ],
        ];
        $transport = (new FakeTransport())
            ->json(200, $markers)          // 1: markers (init)
            ->json(200, ['items' => []])   // 2: resume (init)
            ->json(200, $playback)          // 3: audio tracks (init)
            ->json(201, ['session_id' => 'sess-9']) // 4: createSession
            ->json(200, ['ok' => true])     // 5: exit drain — final progress POST
            ->json(200, []);                // 6: exit drain — session-end DELETE
        $screen = $this->playerScreenWithLiveSession($transport);
        $app = $this->appWithStack([['route' => Route::Player, 'screen' => $screen]]);
        $program = new Program($app, new ProgramOptions(
            input: fopen('php://memory', 'r+') ?: throw new \RuntimeException('memory stream unavailable'),
            output: fopen('php://memory', 'r+') ?: throw new \RuntimeException('memory stream unavailable'),
            loop: new StreamSelectLoop(),
        ));

        $prev = [SIGINT => pcntl_signal_get_handler(SIGINT)];
        if (!defined('SIGQUIT')) {
            self::markTestSkipped('SIGQUIT is not defined on this platform');
        }

        $prev[SIGQUIT] = pcntl_signal_get_handler(SIGQUIT);
        try {
            $app->armSignalTeardown($program);
            self::assertNull($app->init(), 'init arms the exit handler');

            $handler = pcntl_signal_get_handler(SIGQUIT);
            self::assertInstanceOf(\Closure::class, $handler);
            $handler();

            self::assertSame(
                6,
                $transport->requestCount(),
                'the signal quit drains the player exit report before teardown',
            );
            $progress = $transport->requestAt(4);
            self::assertSame('POST', $progress['method']);
            self::assertStringContainsString('/api/v1/sessions/sess-9/progress', $progress['url']);
            self::assertStringContainsString('position_ticks', $progress['body']);
            $end = $transport->lastRequest();
            self::assertSame('DELETE', $end['method'], 'the watch session is ended, not left open');
            self::assertStringContainsString('/api/v1/sessions/sess-9', $end['url']);
            self::assertTrue($program->wait());
        } finally {
            foreach ($prev as $signo => $previous) {
                if (is_array($previous) || $previous instanceof \Closure) {
                    pcntl_signal($signo, $previous);
                } else {
                    pcntl_signal($signo, is_int($previous) ? $previous : SIG_DFL);
                }
            }
        }
    }

    public function testQuitArmPersistsTheAudiobookPositionItHadReached(): void
    {
        // [review console__playback 067] The pause arm saved progress but the quit
        // arms did not, so whatever the 10-tick throttle had not reported died with
        // the process. teardownForExit drains the audiobook save (still at the
        // position it reached) BEFORE stopping the player.
        $transport = (new FakeTransport())->json(200, ['progress' => []]);
        $playing = $this->startAudiobook($this->audiobookApp($transport));

        $epoch = $this->abEpochOf($playing);
        [$playing] = $playing->update(new AudiobookTickMsg($epoch));
        [$playing] = $playing->update(new AudiobookTickMsg($epoch));
        self::assertInstanceOf(App::class, $playing);
        self::assertSame(2_000, $this->abPositionOf($playing), 'two heartbeats advanced two seconds');
        self::assertSame(0, $transport->requestCount(), 'the 10-tick throttle has not reported yet');

        $playing->teardownForExit();

        self::assertSame(1, $transport->requestCount(), 'the quit drain saved the position');
        self::assertStringContainsString('/api/v1/audiobooks/ab1/progress', $transport->lastRequest()['url']);
        self::assertStringContainsString('"position_ms":2000', $transport->lastRequest()['body']);
        self::assertSame(1, $this->lastAbPlayer?->stopCalls, 'the quit still stops the player');
    }

    public function testExitDrainAttachesThePlayerReportCmdsToTheDispatcher(): void
    {
        // [review console__shell 004] Every exit report is a Cmd::promise
        // factory: invoking it issues the request AND returns a fresh
        // AsyncCmd — the handle the Program dispatch arms on the loop. The
        // drainer used to drop that return value, so the teardown intent
        // never reached a dispatcher. The recording seam proves delivery: a
        // mutation that drops the attach (invoking the Cmd without handing
        // the result on) reddens exactly the attached-count legs below.
        $markers = [
            'item_id' => 'm1',
            'intro_marker' => ['start_seconds' => 5.0, 'end_seconds' => 30.0],
            'outro_marker' => ['start_seconds' => 90.0, 'end_seconds' => 100.0],
            'chapters' => [],
            'skip_button_spec' => [
                'skip_intro_start' => 5.0,
                'skip_intro_end' => 30.0,
                'skip_outro_start' => 90.0,
                'skip_outro_end' => 100.0,
            ],
        ];
        $playback = [
            'playback_info' => [
                'id' => 'm1',
                'name' => 'The Matrix',
                'type' => 'movie',
                'media_sources' => [
                    ['id' => 'default', 'container' => 'mkv', 'path' => '/media/m1.mkv', 'direct_play' => true],
                ],
                'markers' => [
                    'skip_intro_start' => 5.0,
                    'skip_intro_end' => 30.0,
                    'skip_outro_start' => 90.0,
                    'skip_outro_end' => 100.0,
                ],
                'audio_tracks' => [],
                'subtitle_tracks' => [],
            ],
        ];
        $transport = (new FakeTransport())
            ->json(200, $markers)                  // 1: markers (init)
            ->json(200, ['items' => []])           // 2: resume (init)
            ->json(200, $playback)                  // 3: audio tracks (init)
            ->json(201, ['session_id' => 'sess-9']) // 4: createSession
            ->json(200, ['ok' => true])             // 5: exit drain — final progress POST
            ->json(200, []);                        // 6: exit drain — session-end DELETE
        $screen = $this->playerScreenWithLiveSession($transport);

        /** @var list<AsyncCmd> $attached */
        $attached = [];
        $app = $this
            ->appWithStack([['route' => Route::Player, 'screen' => $screen]])
            ->withExitReportDispatcher(static function (AsyncCmd $report) use (&$attached): void {
                $attached[] = $report;
            });

        $app->teardownForExit();

        self::assertCount(2, $attached, 'both exit reports reach the dispatcher, not the floor');
        self::assertSame(6, $transport->requestCount(), 'the attached reports issued their requests on the quit path');
        $progress = $transport->requestAt(4);
        self::assertSame('POST', $progress['method']);
        self::assertStringContainsString('/api/v1/sessions/sess-9/progress', $progress['url']);
        self::assertSame('DELETE', $transport->lastRequest()['method'], 'the session-end intent is drained too');
        // The attached handles are the real thing: awaiting each settles the
        // report's own promise chain (the vendor arms would ride this loop).
        self::assertNull($this->hResolve($attached[0]->promise), 'the progress report resolves with no Msg');
        self::assertNull($this->hResolve($attached[1]->promise), 'the session end resolves with no Msg');
    }

    public function testExitDrainAttachesTheAudiobookSaveCmdToTheDispatcher(): void
    {
        // The same law on the App's own exit report: the audiobook position
        // save is a Cmd::promise factory too, and its AsyncCmd must reach the
        // dispatcher before the loop dies — not be discarded at the invoke.
        $transport = (new FakeTransport())->json(200, ['progress' => []]);
        $playing = $this->startAudiobook($this->audiobookApp($transport));

        $epoch = $this->abEpochOf($playing);
        [$playing] = $playing->update(new AudiobookTickMsg($epoch));
        [$playing] = $playing->update(new AudiobookTickMsg($epoch));
        self::assertInstanceOf(App::class, $playing);

        /** @var list<AsyncCmd> $attached */
        $attached = [];
        $playing
            ->withExitReportDispatcher(static function (AsyncCmd $report) use (&$attached): void {
                $attached[] = $report;
            })
            ->teardownForExit();

        self::assertCount(1, $attached, 'the quit-path audiobook save reaches the dispatcher');
        self::assertSame(1, $transport->requestCount(), 'the save issued its request');
        self::assertStringContainsString('"position_ms":2000', $transport->lastRequest()['body']);
        self::assertNull($this->hResolve($attached[0]->promise), 'the save resolves with no Msg');
    }

    public function testTheMusicPlayheadFollowsRealTimeNotTickCounts(): void
    {
        // [review console__playback 070] positionSecs advanced +1 per SYNTHETIC
        // heartbeat, so a stalled loop drifted the bar behind the audio it showed.
        // With the hrtime anchor a five-second-late wake moves the playhead five
        // seconds, a healthy chain still lands exactly +1 per tick (the floor), and
        // a paused chain carries no anchor at all — floor-only, gap never counts.
        $stalled = 0;
        $stalledClock = static function () use (&$stalled): int {
            $stalled += 5_000_000_000;

            return $stalled;
        };
        $session = new MusicSession(
            new FakeAudioPlayer(self::AB_STREAM),
            $this->audioAlbum(),
            0,
            paused: false,
            positionSecs: 0,
            epoch: 1,
            positionClock: $stalledClock,
        );

        $positions = [];
        $current = $session;
        for ($i = 0; $i < 3; $i++) {
            $current = $current->ticked();
            $positions[] = $current->positionSecs();
        }

        self::assertSame([5, 10, 15], $positions, 'a five-second-stalled loop catches the playhead up to real time');

        $steady = 0;
        $steadyClock = static function () use (&$steady): int {
            $steady += 1_000_000_000;

            return $steady;
        };
        $healthy = new MusicSession(
            new FakeAudioPlayer(self::AB_STREAM),
            $this->audioAlbum(),
            0,
            paused: false,
            positionSecs: 0,
            epoch: 1,
            positionClock: $steadyClock,
        );
        $healthyPositions = [];
        $current = $healthy;
        for ($i = 0; $i < 3; $i++) {
            $current = $current->ticked();
            $healthyPositions[] = $current->positionSecs();
        }

        self::assertSame([1, 2, 3], $healthyPositions, 'a healthy 1 Hz chain still lands exactly +1 per tick');

        $parked = new MusicSession(
            new FakeAudioPlayer(self::AB_STREAM),
            $this->audioAlbum(),
            0,
            paused: true,
            positionSecs: 7,
            epoch: 1,
            positionClock: $steadyClock,
        );
        self::assertSame(8, $parked->ticked()->positionSecs(), 'a paused chain advances by the floor alone');
    }

    public function testNavigateBackTearsDownAPoppedPlayer(): void
    {
        $player = new SpyTeardownScreen();
        $app = $this->appWithStack([
            ['route' => Route::Browse, 'screen' => new SpyTeardownScreen()],
            ['route' => Route::Player, 'screen' => $player],
        ]);

        $app->update(new NavigateBackMsg());

        self::assertSame(1, $player->teardownCalls, 'popping the player releases its subprocesses');
    }

    public function testSessionExpiredMidPlaybackTearsDownThePlayer(): void
    {
        // A stack-replacing transition (session expiry / logout) must not leak a
        // live player's ffmpeg — every discarded Teardownable frame is torn down.
        $player = new SpyTeardownScreen();
        $app = $this->appWithStack([
            ['route' => Route::Browse, 'screen' => new SpyTeardownScreen()],
            ['route' => Route::Player, 'screen' => $player],
        ]);

        [$next] = $app->update(new SessionExpiredMsg('expired'));

        self::assertSame(1, $player->teardownCalls, 'replacing the stack tears the player down');
        self::assertSame(Route::Login, $next->route());
    }

    public function testPlayNextReplacesTheTopPlayerFrame(): void
    {
        // [Detail, Player] → PlayNext → [Detail, Player(next)] — replaced, not grown.
        $oldPlayer = new SpyTeardownScreen();
        $app = $this->appWithStack([
            ['route' => Route::Detail, 'screen' => new SpyTeardownScreen()],
            ['route' => Route::Player, 'screen' => $oldPlayer],
        ]);
        $next = MediaItem::fromArray(['id' => 'ep2', 'name' => 'Ep 2', 'type' => 'episode', 'stream_url' => 'https://srv/s?sig=x']);

        [$app2, $cmd] = $app->update(new PlayNextMsg($next));

        self::assertSame(2, $app2->stackDepth(), 'frame count unchanged');
        self::assertSame(Route::Player, $app2->route());
        self::assertInstanceOf(PlayerScreen::class, $app2->screen());
        self::assertSame(1, $oldPlayer->teardownCalls, 'the finished player is torn down');
        self::assertInstanceOf(\Closure::class, $cmd, 'the next player builds on push');
    }

    public function testOpenServersFromAnotherRouteStillPushesTheServersFrame(): void
    {
        // Navigation identity (palette action, SettingsScreen 's'): Servers is
        // NOT the top frame, so OpenServersMsg pushes — the law the refresh
        // cure below must not disturb.
        $app = $this->browsing();

        [$servers, $cmd] = $app->update(new OpenServersMsg());

        self::assertSame(2, $servers->stackDepth(), 'first open pushes onto Browse');
        self::assertSame(Route::Servers, $servers->route());
        self::assertInstanceOf(ServersScreen::class, $servers->screen());
        self::assertNull($cmd, 'the list renders from the saved config — no fetch command');
    }

    public function testRefreshOnTheServersRouteReplacesTheTopFrameWithoutGrowing(): void
    {
        // R-CONSOLE-15: OpenServersMsg is also the REFRESH verb ('h', the
        // add-server form submit). At the parent every such refresh pushed a
        // second Servers frame — the stack grew one frame per add and per 'h',
        // and each extra frame cost one more Esc to climb out of.
        $app = $this->browsing()->update(new OpenServersMsg())[0];

        [$refreshed, $cmd] = $app->update(new OpenServersMsg());

        self::assertSame(2, $refreshed->stackDepth(), 'a refresh on Servers swaps, never grows');
        self::assertSame(Route::Servers, $refreshed->route());
        self::assertInstanceOf(ServersScreen::class, $refreshed->screen());
        self::assertNotSame($app->screen(), $refreshed->screen(), 'the swap installs a freshly built screen');
        self::assertNull($cmd);
    }

    public function testHRefreshLoadingFrameIsReplacedNotBuried(): void
    {
        // The exact post-'h' shape: ServersScreen swapped itself for its
        // loading model (top frame still Route::Servers) and emitted
        // OpenServersMsg. At the parent the rebuild pushed ON TOP of the
        // loading frame, permanently burying it; now it lands in its place.
        $loading = ServersScreen::create([], null)->update(
            new KeyMsg(KeyType::Char, 'h'),
        )[0];
        self::assertInstanceOf(ServersScreen::class, $loading);
        self::assertTrue($loading->loading, 'the h arm leaves a loading screen on top');

        $app = $this->appWithStack([
            ['route' => Route::Browse, 'screen' => new SpyTeardownScreen()],
            ['route' => Route::Servers, 'screen' => $loading],
        ]);

        [$next] = $app->update(new OpenServersMsg());

        self::assertSame(
            2,
            $next->stackDepth(),
            'one Esc from the refreshed list is back to Browse, not to a stuck loading frame',
        );
        $screen = $next->screen();
        self::assertInstanceOf(ServersScreen::class, $screen);
        self::assertFalse($screen->loading, 'the loading frame is gone — the swap replaced it');
        self::assertCount(1, $screen->servers, 'the rebuild reads the App config (the s1 entry appWithStack carries)');
    }

    public function testRepeatedRefreshesNeverGrowTheStack(): void
    {
        // One add per form-submit means the defect used to compound: hammer
        // the refresh and the stack grew without bound. Pin the ceiling.
        $app = $this->browsing()->update(new OpenServersMsg())[0];

        for ($i = 0; $i < 5; $i++) {
            [$app] = $app->update(new OpenServersMsg());
            self::assertSame(2, $app->stackDepth(), "refresh #{$i} stays at depth 2");
        }

        [$back] = $app->update(new NavigateBackMsg());
        self::assertSame(1, $back->stackDepth(), 'one Esc after repeated refreshes is one Esc');
    }

    public function testDetailCanBePushedOntoALibraryAndPoppedBack(): void
    {
        // Browse → Library → Detail, then back out one frame at a time.
        [$lib] = $this->browsing()->update(new OpenLibraryMsg('lib-a', 'Movies'));
        [$detail] = $lib->update(new OpenDetailMsg('m1', 'The Matrix'));
        self::assertSame(3, $detail->stackDepth());
        self::assertSame(Route::Detail, $detail->route());

        [$back] = $detail->update(new NavigateBackMsg());
        self::assertSame(Route::Library, $back->route(), 'popping detail reveals the library beneath');
        self::assertInstanceOf(LibraryScreen::class, $back->screen());
    }

    public function testBreadcrumbTrailIsRenderedInTheHeader(): void
    {
        // Browse → Movies → (a still-loading) detail; the header shows the path.
        [$lib] = $this->browsing()->update(new OpenLibraryMsg('lib-a', 'Movies'));
        [$detail] = $lib->update(new OpenDetailMsg('m1', 'The Matrix'));

        $view = $detail->view();
        self::assertStringContainsString('Home', $view);
        self::assertStringContainsString('Movies', $view);
        self::assertStringContainsString('The Matrix', $view);
        self::assertStringContainsString('›', $view, 'the trail is joined with breadcrumb separators');
    }

    public function testLibraryHeaderShowsTheTrailToIt(): void
    {
        [$lib] = $this->browsing()->update(new OpenLibraryMsg('lib-a', 'Movies'));

        $view = $lib->view();
        self::assertStringContainsString('Home', $view);
        self::assertStringContainsString('Movies', $view);
        self::assertStringContainsString('›', $view);
    }

    public function testBrowseHomeShowsAHomeCrumbButNoSeparator(): void
    {
        $view = $this->browsing()->view();

        self::assertStringContainsString('Home', $view);
        self::assertStringNotContainsString('›', $view, 'a single-frame stack has nothing to separate');
    }

    public function testAuthScreensHaveNoBreadcrumb(): void
    {
        // The loading state (no screen) and the login screen carry no trail.
        [$app] = $this->makeApp('https://srv', new FakeTransport());

        self::assertStringNotContainsString('›', $app->view());
    }

    public function testNestedDetailsStackForSeriesSeasonEpisode(): void
    {
        // Browse → series → season → episode, each a pushed DetailScreen.
        [$series] = $this->browsing()->update(new OpenDetailMsg('series-1', 'My Show'));
        [$season] = $series->update(new OpenDetailMsg('season-1', 'Season 1'));
        [$episode] = $season->update(new OpenDetailMsg('ep-1', 'S01E01'));

        self::assertSame(4, $episode->stackDepth());
        self::assertSame(Route::Detail, $episode->route());

        // Backing out reveals each parent in turn.
        [$backToSeason] = $episode->update(new NavigateBackMsg());
        self::assertSame(3, $backToSeason->stackDepth());
        self::assertInstanceOf(DetailScreen::class, $backToSeason->screen());
    }

    public function testNavigateBackPopsToBrowse(): void
    {
        [$lib] = $this->browsing()->update(new OpenLibraryMsg('lib-a', 'Movies'));
        self::assertSame(2, $lib->stackDepth());

        [$back] = $lib->update(new NavigateBackMsg());

        self::assertSame(1, $back->stackDepth());
        self::assertSame(Route::Browse, $back->route());
        self::assertInstanceOf(BrowseScreen::class, $back->screen());
    }

    public function testNavigateBackAtTheHomeScreenIsANoOp(): void
    {
        [$back] = $this->browsing()->update(new NavigateBackMsg());

        self::assertSame(1, $back->stackDepth(), 'cannot pop below the home screen');
        self::assertSame(Route::Browse, $back->route());
    }

    public function testWindowSizeReflowsEveryStackedFrame(): void
    {
        [$lib] = $this->browsing()->update(new OpenLibraryMsg('lib-a', 'Movies'));
        $topBefore = $lib->screen();
        self::assertInstanceOf(LibraryScreen::class, $topBefore);

        [$resized] = $lib->update(new WindowSizeMsg(50, 24));

        self::assertSame(2, $resized->stackDepth(), 'the stack survives a resize');
        $topAfter = $resized->screen();
        self::assertInstanceOf(LibraryScreen::class, $topAfter);
        self::assertLessThan($topBefore->grid()->columns(), $topAfter->grid()->columns(), 'the top frame re-flowed narrower');

        // The Browse frame beneath was also re-flowed and is intact on pop.
        [$back] = $resized->update(new NavigateBackMsg());
        self::assertInstanceOf(BrowseScreen::class, $back->screen());
    }

    public function testWidenResizeThreadsTheTopScreenFetchCmd(): void
    {
        [$lib] = $this->browsing()->update(new OpenLibraryMsg('lib-a', 'Movies'));
        // Simulate the library's first window arriving (total known), so a grown
        // viewport has cells to fetch.
        [$loaded] = $lib->update(new MediaRangeLoadedMsg(new MediaRange([], 200), 0));

        // Growing the viewport exposes cells the library must fetch; the App must
        // thread that Cmd back rather than swallow it.
        [, $cmd] = $loaded->update(new WindowSizeMsg(200, 60));

        self::assertInstanceOf(\Closure::class, $cmd, 'the grid resize-fetch Cmd is threaded through the stack');
    }

    public function testLoadingViewRendersConnecting(): void
    {
        [$app] = $this->makeApp('https://srv', new FakeTransport());

        self::assertSame(Route::Loading, $app->route());
        self::assertNull($app->screen());
        self::assertStringContainsString('Connecting', $app->view());
    }

    public function testCtrlCQuits(): void
    {
        [$app] = $this->makeApp(null, new FakeTransport());

        [, $cmd] = $app->update(new KeyMsg(KeyType::Char, 'c', ctrl: true));

        self::assertInstanceOf(QuitMsg::class, $cmd());
    }

    public function testPlainQIsNotAGlobalQuitOnAForm(): void
    {
        // 'q' must remain typeable in the form, not quit the app.
        [$app] = $this->makeApp(null, new FakeTransport());

        [$next, $cmd] = $app->update(new KeyMsg(KeyType::Char, 'q'));

        self::assertNotInstanceOf(QuitMsg::class, $cmd?->__invoke());
        self::assertInstanceOf(ServerScreen::class, $next->screen(), 'key was delegated to the wizard');
    }

    public function testWindowSizeIsForwardedToScreen(): void
    {
        [$app] = $this->makeApp(null, new FakeTransport());

        [$next] = $app->update(new WindowSizeMsg(133, 44));

        $screen = $next->screen();
        self::assertInstanceOf(ServerScreen::class, $screen);
        self::assertSame(133, $screen->cols);
    }

    /** Invoke a Cmd, awaiting the inner promise when it's async. */
    // ---- toasts --------------------------------------------------------

    public function testShowToastAddsAnAlertAndArmsTheTick(): void
    {
        $app = $this->appWithStack([]);
        self::assertFalse($app->toast()->hasActiveAlert());

        [$next, $cmd] = $app->update(ShowToastMsg::error('Something broke'));

        self::assertTrue($next->toast()->hasActiveAlert(), 'the alert is queued');
        self::assertInstanceOf(\Closure::class, $cmd, 'a prune tick is armed');
    }

    public function testASecondToastWhileTickingDoesNotStackAnotherTick(): void
    {
        [$first] = $this->appWithStack([])->update(ShowToastMsg::error('one'));

        [$second, $cmd] = $first->update(ShowToastMsg::info('two'));

        self::assertNull($cmd, 'the in-flight tick covers the new alert');
        self::assertTrue($second->toast()->hasActiveAlert());
    }

    public function testToastTickPrunesAnExpiredAlertAndStops(): void
    {
        $app = $this->appWithStack([], $this->toastExpiringAt('old', microtime(true) - 10.0));

        [$next, $cmd] = $app->update(new ToastPruneTickMsg());

        self::assertFalse($next->toast()->hasActiveAlert(), 'the expired alert is gone');
        self::assertNull($cmd, 'with nothing left to expire the loop stops');
    }

    public function testToastTickReschedulesWhileAFreshAlertRemains(): void
    {
        $toast = $this->toastExpiringAt('old', microtime(true) - 10.0)
            ->alert(ToastType::Info, 'fresh', microtime(true) + 60.0);
        $app = $this->appWithStack([], $toast);

        [$next, $cmd] = $app->update(new ToastPruneTickMsg());

        self::assertTrue($next->toast()->hasActiveAlert(), 'the fresh alert stays');
        self::assertInstanceOf(\Closure::class, $cmd, 'the tick reschedules for the remaining alert');
    }

    public function testViewCompositesAnActiveToastOverTheScreen(): void
    {
        $stack = [['route' => Route::Login, 'screen' => LoginScreen::create(null, 80, 24)]];
        $app = $this->appWithStack($stack, $this->toastExpiringAt('UPNEXT_TOAST', microtime(true) + 60.0));

        self::assertStringContainsString('UPNEXT_TOAST', $app->view(), 'the toast floats over the login screen');
    }

    public function testViewWithoutToastsIsLeftUnchanged(): void
    {
        $stack = [['route' => Route::Login, 'screen' => LoginScreen::create(null, 80, 24)]];

        $plain = $this->appWithStack($stack)->view();
        $bare = LoginScreen::create(null, 80, 24)->view();

        self::assertSame($bare, $plain, 'an empty toast host is a pure pass-through');
    }

    public function testToastSurvivesAStackReplace(): void
    {
        $app = $this->appWithStack(
            [['route' => Route::Login, 'screen' => LoginScreen::create(null, 80, 24)]],
            $this->toastExpiringAt('keep me', microtime(true) + 60.0),
        );

        [$next] = $app->update(new SessionExpiredMsg('bounce'));

        self::assertSame(Route::Login, $next->route());
        self::assertTrue($next->toast()->hasActiveAlert(), 'the toast queue survives goLogin/replace');
    }

    public function testToastSurvivesAResize(): void
    {
        $app = $this->appWithStack([], $this->toastExpiringAt('keep me', microtime(true) + 60.0));

        [$resized] = $app->update(new WindowSizeMsg(120, 40));

        self::assertTrue($resized->toast()->hasActiveAlert(), 'the toast queue survives a resize');
    }

    // ---- copyWith seam -------------------------------------------------

    /**
     * [CU-042: review console__srphp #4] The copy-with seam fails loud: an
     * override key the constructor does not accept throws instead of sliding
     * silently into the named-argument spread (where PHP itself would raise an
     * unknown-named-argument Error only at run time, and a wrong-shape value
     * would surface far from the typo). New-surface pin — the seam did not
     * exist before the refactor; the mutation proof for its removal is in the
     * lane register (stripping the guard reddens exactly this test).
     */
    public function testCopyWithRejectsAnUnknownOverrideKey(): void
    {
        $app = $this->appWithStack([['route' => Route::Browse, 'screen' => new SpyTeardownScreen()]]);
        $copyWith = new \ReflectionMethod(App::class, 'copyWith');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('unknown override key shimmerTickings');

        $copyWith->invoke($app, ['shimmerTickings' => true]);
    }

    // ---- command palette -----------------------------------------------

    private function ctrlK(): KeyMsg
    {
        return new KeyMsg(KeyType::Char, 'k', ctrl: true);
    }

    /**
     * An App over a single browse-like frame (a teardown spy stands in), with a
     * logged-in user so the palette + global search are available (the
     * {@see App::paletteAndSearchAvailable()} gate).
     */
    private function paletteApp(): App
    {
        return $this->appWithStack([['route' => Route::Browse, 'screen' => new SpyTeardownScreen()]], loggedIn: true);
    }

    public function testCtrlKOpensThePaletteWithStaticActionsAndFetchesLibraries(): void
    {
        $app = $this->paletteApp();
        self::assertNull($app->palette());

        [$next, $cmd] = $app->update($this->ctrlK());

        self::assertNotNull($next->palette());
        self::assertInstanceOf(\Closure::class, $cmd, 'opening fires the libraries fetch');
        $labels = array_map(static fn ($a): string => $a->label, $next->palette()->actions());
        // [CU-021: review console__enduser #3] Stats no longer sits in the unconditional
        // head list — it reads the admin stats API, so it hangs off the is_admin block
        // with Admin (see testThePaletteOffersStatsOnlyToAnAdminUser).
        // [S-console-once-18 / 4507ac3] the devices screen joined the palette
        // navigation block between 'Federation Shares' and the utility arms.
        self::assertSame(['Search', 'Home', 'Settings', 'Keyboard shortcuts', 'Watch History', 'Favorites', 'Photos', 'Books', 'Audiobooks', 'Music Artists', 'Music Albums', 'Recommendations', 'Playlists', 'Collections', 'Servers', 'Shared With Me', 'Invite Links', 'Federation Shares', 'Device Sessions', 'Show metrics', 'Sign out', 'Quit'], $labels);
    }

    public function testCtrlKTogglesThePaletteClosed(): void
    {
        [$open] = $this->paletteApp()->update($this->ctrlK());
        [$closed] = $open->update($this->ctrlK());

        self::assertNull($closed->palette());
    }

    public function testColonOpensThePaletteOnANonCapturingScreen(): void
    {
        $app = $this->appWithStack([['route' => Route::Browse, 'screen' => new SpyTeardownScreen()]], loggedIn: true);

        [$next] = $app->update(new KeyMsg(KeyType::Char, ':'));

        self::assertNotNull($next->palette());
    }

    public function testColonIsDelegatedWhenTheTopScreenCapturesSlash(): void
    {
        $spy = new SlashCapturingScreen();
        $app = $this->appWithStack([['route' => Route::Library, 'screen' => $spy]], loggedIn: true);

        [$next] = $app->update(new KeyMsg(KeyType::Char, ':'));

        self::assertNull($next->palette(), 'a text-capturing screen keeps the : key');
        self::assertSame(1, $spy->keyCalls);
    }

    public function testEscapeClosesThePalette(): void
    {
        [$open] = $this->paletteApp()->update($this->ctrlK());
        [$closed] = $open->update(new KeyMsg(KeyType::Escape));

        self::assertNull($closed->palette());
    }

    public function testPaletteTypingRanksTheMatchingAction(): void
    {
        [$open] = $this->paletteApp()->update($this->ctrlK());

        [$typed] = $open->update(new KeyMsg(KeyType::Char, 'q'));

        self::assertSame('q', $typed->palette()->filterText());
        self::assertSame('Quit', $typed->palette()->visibleLabels()[0]);
    }

    public function testTypedControlBytesAreFilteredLikePastedOnes(): void
    {
        // [review m40] The vendor InputReader hands bytes it does not decode
        // as control keys (0x00, 0x1C-0x1F, 0x7F) through as plain Char
        // keystrokes. The dispatch choke point must show every typed consumer
        // exactly what the paste replay shows: the \p{C} category stripped.
        [$open] = $this->paletteApp()->update($this->ctrlK());

        [$app] = $open->update(new KeyMsg(KeyType::Char, "\x1C"));
        [$app] = $app->update(new KeyMsg(KeyType::Char, "\x00"));
        [$app] = $app->update(new KeyMsg(KeyType::Char, "\x1F"));
        [$app] = $app->update(new KeyMsg(KeyType::Char, "\x7F"));
        self::assertSame('', $app->palette()->filterText(), 'control-only keystrokes type nothing');

        [$app] = $app->update(new KeyMsg(KeyType::Char, "\x00q"));
        self::assertSame('q', $app->palette()->filterText(), 'the printable remnant of a tainted rune survives');
    }

    /**
     * [review console__tuispec, M-CONSOLE-65] ctrl/alt combos carry commands,
     * never text: a modifier-flagged Char/Space must not land in the palette
     * filter even though the terminal still reports a printable rune.
     */
    public function testModifierTypedCharactersDoNotEnterThePaletteFilter(): void
    {
        [$open] = $this->paletteApp()->update($this->ctrlK());

        [$ctrlChar] = $open->update(new KeyMsg(KeyType::Char, 'q', ctrl: true));
        self::assertSame('', $ctrlChar->palette()->filterText(), 'ctrl+q is a command, not text');

        [$altChar] = $open->update(new KeyMsg(KeyType::Char, 'q', alt: true));
        self::assertSame('', $altChar->palette()->filterText(), 'alt+q is a command, not text');

        [$ctrlSpace] = $open->update(new KeyMsg(KeyType::Space, '', alt: false, ctrl: true));
        self::assertSame('', $ctrlSpace->palette()->filterText(), 'ctrl+Space is a command, not text');
    }

    public function testPaletteUpDownMoveTheSelection(): void
    {
        [$open] = $this->paletteApp()->update($this->ctrlK());

        [$down] = $open->update(new KeyMsg(KeyType::Down));
        self::assertSame('Home', $down->palette()->selectedAction()?->label);

        [$up] = $down->update(new KeyMsg(KeyType::Up));
        self::assertSame('Search', $up->palette()->selectedAction()?->label);
    }

    public function testPaletteBackspaceAndSpaceEditTheQuery(): void
    {
        [$open] = $this->paletteApp()->update($this->ctrlK());

        [$typed] = $open->update(new KeyMsg(KeyType::Char, 'q'));
        [$back] = $typed->update(new KeyMsg(KeyType::Backspace));
        self::assertSame('', $back->palette()->filterText());

        [$space] = $open->update(new KeyMsg(KeyType::Space));
        self::assertSame(' ', $space->palette()->filterText());
    }

    public function testPaletteSwallowsUnhandledKeys(): void
    {
        [$open] = $this->paletteApp()->update($this->ctrlK());

        [$next, $cmd] = $open->update(new KeyMsg(KeyType::Tab));

        self::assertNotNull($next->palette(), 'the palette stays open and modal');
        self::assertNull($cmd);
        self::assertSame('', $next->palette()->filterText());
    }

    public function testPaletteEnterDispatchesTheSelectedActionAndCloses(): void
    {
        [$open] = $this->paletteApp()->update($this->ctrlK());
        [$typed] = $open->update(new KeyMsg(KeyType::Char, 'q')); // ranks "Quit"

        [$next, $cmd] = $typed->update(new KeyMsg(KeyType::Enter));

        self::assertNull($next->palette(), 'selecting closes the palette');
        self::assertInstanceOf(RequestQuitMsg::class, $this->runCmd($cmd));
    }

    public function testPaletteEnterWithNoMatchClosesWithoutDispatch(): void
    {
        [$open] = $this->paletteApp()->update($this->ctrlK());
        // none of Home / Sign out / Quit contains a 'z'.
        [$typed] = $open->update(new KeyMsg(KeyType::Char, 'z'));
        self::assertNull($typed->palette()->selectedAction());

        [$next, $cmd] = $typed->update(new KeyMsg(KeyType::Enter));

        self::assertNull($next->palette());
        self::assertNull($cmd);
    }

    public function testPaletteLibrariesAugmentTheRegistryAndOpenALibrary(): void
    {
        [$open] = $this->paletteApp()->update($this->ctrlK());

        $libs = [
            Library::fromArray(['id' => 'lib1', 'name' => 'Movies', 'type' => 'movie']),
            Library::fromArray(['id' => 'lib2', 'name' => 'Music', 'type' => 'music']),
        ];
        [$augmented] = $open->update(new PaletteLibrariesLoadedMsg($libs));

        $labels = array_map(static fn ($a): string => $a->label, $augmented->palette()->actions());
        self::assertContains('Go to Movies', $labels);
        self::assertContains('Go to Music', $labels);

        // Rank "Go to Movies" and select it → OpenLibraryMsg for that library.
        $typed = $augmented;
        foreach (['m', 'o', 'v', 'i', 'e'] as $rune) {
            [$typed] = $typed->update(new KeyMsg(KeyType::Char, $rune));
        }
        [, $cmd] = $typed->update(new KeyMsg(KeyType::Enter));
        $msg = $this->runCmd($cmd);
        self::assertInstanceOf(OpenLibraryMsg::class, $msg);
        self::assertSame('lib1', $msg->libraryId);
        self::assertSame(LibraryKind::Movie, $msg->kind, 'the palette action carries the library kind');
    }

    public function testPaletteGoToAMusicLibraryCarriesTheMusicType(): void
    {
        [$open] = $this->paletteApp()->update($this->ctrlK());
        $libs = [Library::fromArray(['id' => 'lib2', 'name' => 'Music', 'type' => 'music'])];
        [$augmented] = $open->update(new PaletteLibrariesLoadedMsg($libs));

        // Rank "Go to Music" and open it → OpenLibraryMsg with type 'music'.
        $typed = $augmented;
        foreach (['m', 'u', 's', 'i', 'c'] as $rune) {
            [$typed] = $typed->update(new KeyMsg(KeyType::Char, $rune));
        }
        [, $cmd] = $typed->update(new KeyMsg(KeyType::Enter));

        $msg = $this->runCmd($cmd);
        self::assertInstanceOf(OpenLibraryMsg::class, $msg);
        self::assertSame('lib2', $msg->libraryId);
        self::assertSame(LibraryKind::Music, $msg->kind);
    }

    public function testPaletteGoToAnAudiobookLibraryCarriesTheAudiobookType(): void
    {
        [$open] = $this->paletteApp()->update($this->ctrlK());
        $libs = [Library::fromArray(['id' => 'lib-ab', 'name' => 'Listens', 'type' => 'audiobook'])];
        [$augmented] = $open->update(new PaletteLibrariesLoadedMsg($libs));

        $labels = array_map(static fn ($a): string => $a->label, $augmented->palette()->actions());
        self::assertContains('Go to Listens', $labels);

        // Rank "Go to Listens" and open it → OpenLibraryMsg with type 'audiobook'.
        $typed = $augmented;
        foreach (['l', 'i', 's', 't', 'e', 'n', 's'] as $rune) {
            [$typed] = $typed->update(new KeyMsg(KeyType::Char, $rune));
        }
        [, $cmd] = $typed->update(new KeyMsg(KeyType::Enter));

        $msg = $this->runCmd($cmd);
        self::assertInstanceOf(OpenLibraryMsg::class, $msg);
        self::assertSame('lib-ab', $msg->libraryId);
        self::assertSame(LibraryKind::Audiobook, $msg->kind, 'the palette action carries the audiobook kind');
    }

    public function testPaletteGoToAPhotoLibraryCarriesThePhotoType(): void
    {
        [$open] = $this->paletteApp()->update($this->ctrlK());
        $libs = [Library::fromArray(['id' => 'lib-ph', 'name' => 'Snaps', 'type' => 'photo'])];
        [$augmented] = $open->update(new PaletteLibrariesLoadedMsg($libs));

        $labels = array_map(static fn ($a): string => $a->label, $augmented->palette()->actions());
        self::assertContains('Go to Snaps', $labels);

        // Rank "Go to Snaps" and open it → OpenLibraryMsg with type 'photo'.
        $typed = $augmented;
        foreach (['s', 'n', 'a', 'p', 's'] as $rune) {
            [$typed] = $typed->update(new KeyMsg(KeyType::Char, $rune));
        }
        [, $cmd] = $typed->update(new KeyMsg(KeyType::Enter));

        $msg = $this->runCmd($cmd);
        self::assertInstanceOf(OpenLibraryMsg::class, $msg);
        self::assertSame('lib-ph', $msg->libraryId);
        self::assertSame(LibraryKind::Photo, $msg->kind, 'the palette action carries the photo kind');
    }

    public function testPaletteLibrariesIgnoredWhenPaletteClosed(): void
    {
        $app = $this->paletteApp();

        [$next] = $app->update(new PaletteLibrariesLoadedMsg([Library::fromArray(['id' => 'x', 'name' => 'X', 'type' => 'movie'])]));

        self::assertNull($next->palette(), 'a late libraries result is dropped when the palette is closed');
    }

    public function testViewCompositesTheOpenPalette(): void
    {
        $stack = [['route' => Route::Login, 'screen' => LoginScreen::create(null, 80, 24)]];
        [$open] = $this->appWithStack($stack, loggedIn: true)->update($this->ctrlK());

        self::assertStringContainsString('Photos', $open->view(), 'the palette box floats over the screen');
    }

    public function testViewHighlightsThePaletteMatchAfterTyping(): void
    {
        // A non-empty background (LoginScreen) so the palette actually composites.
        $stack = [['route' => Route::Login, 'screen' => LoginScreen::create(null, 80, 24)]];
        [$open] = $this->appWithStack($stack, loggedIn: true)->update($this->ctrlK());
        [$typed] = $open->update(new KeyMsg(KeyType::Char, 'q')); // ranks + highlights 'Quit'

        // The bold-highlighted matched rune ('Q' of 'Quit') survives compositing
        // into the App view (QuickPick.view + sugar-overlay composite are ANSI-aware).
        self::assertStringContainsString("\e[1mQ", $typed->view(), 'the matched rune is highlighted in the composited view');
    }

    public function testGoHomePopsTheStackToItsRoot(): void
    {
        $app = $this->appWithStack([
            ['route' => Route::Browse, 'screen' => new SpyTeardownScreen()],
            ['route' => Route::Library, 'screen' => new SpyTeardownScreen()],
            ['route' => Route::Detail, 'screen' => new SpyTeardownScreen()],
        ]);
        self::assertSame(3, $app->stackDepth());

        [$home] = $app->update(new GoHomeMsg());

        self::assertSame(1, $home->stackDepth());
        self::assertSame(Route::Browse, $home->route());
    }

    public function testRequestQuitTearsDownTheTopScreenAndQuits(): void
    {
        $player = new SpyTeardownScreen();
        $app = $this->appWithStack([['route' => Route::Player, 'screen' => $player]]);

        [, $cmd] = $app->update(new RequestQuitMsg());

        self::assertInstanceOf(QuitMsg::class, $cmd?->__invoke());
        self::assertSame(1, $player->teardownCalls);
    }

    public function testRequestLogoutReturnsToLogin(): void
    {
        $app = $this->appWithStack([['route' => Route::Browse, 'screen' => new SpyTeardownScreen()]]);

        [$next] = $app->update(new RequestLogoutMsg());

        self::assertSame(Route::Login, $next->route());
    }

    /**
     * [S-console-once-20 r3 pin of the r2 cure] Books requests are library-scoped
     * with no all-library fallback, so the Books palette opener with no resolvable
     * book library must fail loud — a localized error toast, no push. Before the
     * cure the opener defaulted the id to '' and pushed a grid that loaded the
     * nonexistent ''-scope empty (ApiClient filters only null ids).
     */
    public function testOpenBooksWithNoBookLibraryToastsAndPushesNothing(): void
    {
        $app = $this->paletteApp();

        [$next, $cmd] = $app->update(new OpenBooksMsg());

        self::assertSame(Route::Browse, $next->route(), 'the empty scope never reaches BooksScreen');
        self::assertSame(1, $next->stackDepth(), 'no grid is pushed without a real library id');
        self::assertNotInstanceOf(BooksScreen::class, $next->screen());
        $toast = $this->runCmd($cmd);
        self::assertInstanceOf(ShowToastMsg::class, $toast, 'the refusal is disclosed, not silent');
        self::assertSame(ToastType::Error, $toast->type);
        self::assertSame(Lang::t('palette.no_books'), $toast->message);
    }

    /**
     * [S-console-once-20 r3 pin of the r2 cure] Audiobooks is NOT library-scoped:
     * with no cached audiobook library the opener passes null — the whole-server
     * scope ApiClient and the screen understand (never the fake '' id) — and the
     * header falls back to the localized palette label instead of hardcoded English.
     */
    public function testOpenAudiobooksWithNoCachedLibraryPushesNullScopeWithLocalizedHeader(): void
    {
        $app = $this->paletteApp();

        [$next, $cmd] = $app->update(new OpenAudiobooksMsg());

        self::assertSame(Route::Audiobooks, $next->route());
        self::assertSame(2, $next->stackDepth(), 'audiobooks is pushed onto Browse');
        $screen = $next->screen();
        self::assertInstanceOf(AudiobooksScreen::class, $screen);
        $libraryId = (new \ReflectionProperty(AudiobooksScreen::class, 'libraryId'))->getValue($screen);
        self::assertNull($libraryId, 'null is the whole-server scope — never the fake "" id');
        self::assertSame(
            Lang::t('palette.audiobooks'),
            $screen->crumbLabel(),
            'the fallback header rides the localized palette label'
        );
        self::assertInstanceOf(\Closure::class, $cmd, 'the screen fetches its first window on push');
    }

    // ---- global search -------------------------------------------------

    public function testSlashOpensGlobalSearchOnANonCapturingScreen(): void
    {
        $app = $this->appWithStack([['route' => Route::Browse, 'screen' => new SpyTeardownScreen()]], loggedIn: true);

        [$next] = $app->update(new KeyMsg(KeyType::Char, '/'));

        self::assertSame(Route::Search, $next->route());
        self::assertInstanceOf(SearchScreen::class, $next->screen());
    }

    public function testSlashIsDelegatedWhenTheTopScreenCapturesIt(): void
    {
        $spy = new SlashCapturingScreen();
        $app = $this->appWithStack([['route' => Route::Library, 'screen' => $spy]], loggedIn: true);

        [$next] = $app->update(new KeyMsg(KeyType::Char, '/'));

        self::assertSame(Route::Library, $next->route(), 'a CapturesSlash screen keeps the / key');
        self::assertSame(1, $spy->keyCalls, 'the key reached the screen');
    }

    /**
     * [review console__a11y, CU-007] while a HostsTextInput screen's focused
     * field is being edited, `/` types into the field — no global search
     * overlay; when focus sits elsewhere on the same screen, `/` is the
     * shortcut again. The colon pair follows below.
     */
    public function testSlashTypesIntoAFocusedInputAndStillShortcutsWhenUnfocused(): void
    {
        $editing = new TextInputCaptureSpy(editable: true);
        [$next] = $this->appWithStack([['route' => Route::Library, 'screen' => $editing]], loggedIn: true)
            ->update(new KeyMsg(KeyType::Char, '/'));
        self::assertSame(Route::Library, $next->route(), 'a focused text field owns the / key');
        self::assertSame(1, $editing->keyCalls);

        $idle = new TextInputCaptureSpy(editable: false);
        [$after] = $this->appWithStack([['route' => Route::Library, 'screen' => $idle]], loggedIn: true)
            ->update(new KeyMsg(KeyType::Char, '/'));
        self::assertSame(Route::Search, $after->route(), 'the shortcut returns when no text field is focused');
        self::assertSame(0, $idle->keyCalls);
    }

    /**
     * [review console__a11y, CU-007] `:` reaches a focused text field instead
     * of popping the palette (JSON values like {"a":1} were untypeable in the
     * admin value editor); the palette still opens when focus is not editing.
     */
    public function testColonTypesIntoAFocusedInputAndStillOpensPaletteWhenUnfocused(): void
    {
        $editing = new TextInputCaptureSpy(editable: true);
        [$next] = $this->appWithStack([['route' => Route::Browse, 'screen' => $editing]], loggedIn: true)
            ->update(new KeyMsg(KeyType::Char, ':'));
        self::assertNull($next->palette(), 'a focused text field owns the : key');
        self::assertSame(1, $editing->keyCalls);

        $idle = new TextInputCaptureSpy(editable: false);
        [$after] = $this->appWithStack([['route' => Route::Browse, 'screen' => $idle]], loggedIn: true)
            ->update(new KeyMsg(KeyType::Char, ':'));
        self::assertNotNull($after->palette(), 'the palette shortcut returns when nothing is being typed');
        self::assertSame(0, $idle->keyCalls);
    }

    public function testOpenSearchMsgPushesTheSearchScreen(): void
    {
        $app = $this->appWithStack([['route' => Route::Browse, 'screen' => new SpyTeardownScreen()]]);

        [$next] = $app->update(new OpenSearchMsg());

        self::assertSame(Route::Search, $next->route());
        self::assertSame(2, $next->stackDepth(), 'search is pushed on top, not replaced');
    }

    public function testPaletteSearchActionDispatchesOpenSearch(): void
    {
        // "Search" is the first (default-selected) palette action.
        [$open] = $this->paletteApp()->update($this->ctrlK());

        [, $cmd] = $open->update(new KeyMsg(KeyType::Enter));

        self::assertInstanceOf(OpenSearchMsg::class, $this->runCmd($cmd));
    }

    private function runCmd(?\Closure $cmd): ?Msg
    {
        if ($cmd === null) {
            return null;
        }

        $result = $cmd();
        if ($result instanceof AsyncCmd) {
            return $this->hResolve($result->promise);
        }

        return $result instanceof Msg ? $result : null;
    }

    /**
     * Run a (possibly batched) Cmd and collect every Msg its children resolve
     * to — the batch-aware sibling of {@see runCmd()}, for tests that need the
     * async result message (runCmd stops at the BatchMsg wrapper itself).
     *
     * @return list<Msg>
     */
    private function runCmdMsgs(?\Closure $cmd): array
    {
        if ($cmd === null) {
            return [];
        }

        $result = $cmd();
        if ($result instanceof BatchMsg) {
            $msgs = [];
            foreach ($result->cmds as $child) {
                foreach ($this->runCmdMsgs($child) as $msg) {
                    $msgs[] = $msg;
                }
            }

            return $msgs;
        }

        if ($result instanceof AsyncCmd) {
            $msg = $this->hResolve($result->promise);

            return $msg instanceof Msg ? [$msg] : [];
        }

        return $result instanceof Msg ? [$result] : [];
    }

    // ---- theme -----------------------------------------------------------

    public function testDefaultAppIsNocturne(): void
    {
        [$app] = $this->makeApp('https://srv', new FakeTransport());

        // A Config with no theme → the App boots Nocturne, and its loading-state
        // view carries no SGR (byte-identical to the pre-theme look).
        self::assertSame('Nocturne', $app->theme()->name);
        self::assertStringNotContainsString("\e[", $app->view(), 'the default app render has zero SGR');
    }

    public function testAppBootsThemeFromConfig(): void
    {
        $config = new Config(servers: [new ServerEntry(id: 's1', label: 'Server', url: 'https://srv')], activeServerId: 's1', theme: 'midnight');
        $api = new ApiClient('https://srv', new FakeTransport());
        $auth = new AuthStore($api, TokenStore::default());
        $app = App::boot($config, $auth, $api, new LibrariesStore($api), new MediaStore($api), new PosterLoader(Mosaic::halfBlock()));

        self::assertSame('Midnight', $app->theme()->name, 'the persisted (case-insensitive) theme name is resolved at boot');
    }

    public function testUnknownConfigThemeFallsBackToNocturne(): void
    {
        $config = new Config(servers: [new ServerEntry(id: 's1', label: 'Server', url: 'https://srv')], activeServerId: 's1', theme: 'no-such-theme');
        $api = new ApiClient('https://srv', new FakeTransport());
        $auth = new AuthStore($api, TokenStore::default());
        $app = App::boot($config, $auth, $api, new LibrariesStore($api), new MediaStore($api), new PosterLoader(Mosaic::halfBlock()));

        self::assertSame('Nocturne', $app->theme()->name);
    }

    public function testAppAppliesItsThemeToTheTopScreenInBaseView(): void
    {
        // A Daylight-themed App renders its (Themed) Browse top screen with the
        // accent-coloured brand — proof baseView() applies the theme transiently.
        $themed = $this->browsing()->withTheme(Theme::daylight());

        self::assertSame('Daylight', $themed->theme()->name);
        self::assertMatchesRegularExpression('/\e\[[0-9;]*m Phlix \e\[0m/', $themed->view(), 'the brand is accent-wrapped');
    }

    public function testWithThemeKeepsTheStackAndIsImmutable(): void
    {
        $browse = $this->browsing();
        $themed = $browse->withTheme(Theme::midnight());

        self::assertNotSame($browse, $themed);
        self::assertSame('Nocturne', $browse->theme()->name, 'the original app is unchanged');
        self::assertSame('Midnight', $themed->theme()->name);
        self::assertSame($browse->stackDepth(), $themed->stackDepth(), 'the screen stack is preserved');
    }

    // ---- settings --------------------------------------------------------

    public function testTheStaticPaletteActionsIncludeSettings(): void
    {
        [$open] = $this->paletteApp()->update($this->ctrlK());

        $labels = array_map(static fn ($a): string => $a->label, $open->palette()->actions());
        self::assertContains('Settings', $labels, 'the command palette offers a Settings action');
    }

    public function testOpenSettingsPushesTheSettingsScreenSeededWithTheCurrentThemeAndInterval(): void
    {
        // A Daylight App whose config carries a non-default slideshow interval.
        $browse = $this->browsing()
            ->withTheme(Theme::daylight())
            ->withConfig((new Config(servers: [new ServerEntry(id: 's1', label: 'Server', url: 'https://srv')], activeServerId: 's1', theme: 'Daylight', slideshowInterval: 9)));

        [$settings, $cmd] = $browse->update(new OpenSettingsMsg());

        self::assertSame(Route::Settings, $settings->route());
        $screen = $settings->screen();
        self::assertInstanceOf(SettingsScreen::class, $screen);
        self::assertSame(2, $settings->stackDepth(), 'settings is pushed onto Browse');
        // The form is seeded with the App's live theme + the config interval.
        self::assertSame('Daylight', $screen->currentTheme);
        self::assertSame(9, $screen->currentInterval);
        self::assertSame('9', $screen->form->getString('slideshow'), 'the interval pre-fills the form');
        // With the App-wired playback-prefs fetch (S-console-once-24) the
        // settings init is now a real Cmd, not the Select-focus null — a
        // fresh closure per call, so identity compare is out; the threaded
        // Cmd presence is what stays pinned here.
        self::assertInstanceOf(\Closure::class, $cmd, 'the App threads the settings init Cmd');
    }

    public function testSettingsSavedAppliesTheThemeLivePersistsAndPopsBack(): void
    {
        // Open settings on top of Browse, then save Midnight @ 12s.
        [$settings] = $this->browsing()->update(new OpenSettingsMsg());
        self::assertSame(2, $settings->stackDepth());

        [$saved, $cmd] = $settings->update(new SettingsSavedMsg('midnight', 12));

        // The theme switches LIVE (the brand renders accent-wrapped now).
        self::assertSame('Midnight', $saved->theme()->name, 'the new theme applies live');
        self::assertMatchesRegularExpression('/\e\[[0-9;]*m Phlix \e\[0m/', $saved->view(), 'the live theme tints the brand');
        // The config carries the canonical wire id + the new interval (the display
        // name stays a UI concern — Theme::byName() re-resolves it at boot).
        self::assertSame('midnight', $saved->config()->theme);
        self::assertSame(12, $saved->config()->slideshowInterval);
        // The settings frame is popped — we are back on Browse.
        self::assertSame(1, $saved->stackDepth(), 'the settings frame is popped');
        self::assertSame(Route::Browse, $saved->route());
        // The server sync command is returned for best-effort background sync.
        self::assertInstanceOf(\Closure::class, $cmd, 'server sync cmd is returned');
        // And it was persisted to disk (hermetic via the temp XDG_CONFIG_HOME).
        $onDisk = Config::load();
        self::assertSame('midnight', $onDisk->theme, 'the canonical theme id was saved');
        self::assertSame(12, $onDisk->slideshowInterval, 'the interval was saved');
    }

    /**
     * The wire law (phlix-server 5072cb18): PUT /api/v1/users/me/settings must
     * carry the canonical lowercase theme id — BuiltInThemes::IDS — never the
     * capitalised display name. A display name on the wire is a hard 400 since
     * the server's strict validateThemeId shipped, so each preset's actual PUT
     * body is asserted here, end-to-end through the transport. [S-console-once-19]
     * SettingsSavedMsg now carries the wire id directly (the picker hands ids);
     * App stores/PUTs it verbatim.
     */
    public function testSettingsSaveSendsTheCanonicalLowercaseThemeIdToTheServer(): void
    {
        foreach (Theme::all() as $theme) {
            // [0] answers the login, [1] the settings PUT.
            $transport = (new FakeTransport())
                ->json(200, [
                    'access_token' => 'a', 'refresh_token' => 'r', 'token_type' => 'Bearer', 'expires_in' => 3600,
                    'user' => ['id' => 'u1', 'username' => 'joe', 'is_admin' => 0, 'status' => 'active'],
                ])
                ->json(200, ['settings' => (object) []]);
            [$app, $auth] = $this->makeApp('https://srv', $transport);
            $this->hResolve($auth->login('joe', 'secret'));
            [$browse] = $app->update(new LoginDoneMsg($auth->currentUser() ?? AuthUser::fromArray([])));
            [$settings] = $browse->update(new OpenSettingsMsg());

            [, $cmd] = $settings->update(new SettingsSavedMsg($theme->id, 10));
            self::assertInstanceOf(\Closure::class, $cmd, "{$theme->id}: server sync cmd is returned");

            // Run the background-sync Cmd: it yields an AsyncCmd wrapping the PUT.
            $async = $cmd();
            self::assertInstanceOf(\SugarCraft\Core\AsyncCmd::class, $async);
            $this->hResolve($async->promise);

            self::assertCount(2, $transport->requests, "{$theme->id}: exactly login + settings PUT");
            $put = $transport->requests[1];
            self::assertSame('PUT', $put['method']);
            self::assertSame('https://srv/api/v1/users/me/settings', $put['url']);

            $body = json_decode($put['body'], true);
            self::assertIsArray($body, "{$theme->id}: PUT body is a JSON object");
            self::assertArrayHasKey('theme', $body);
            self::assertSame($theme->id, $body['theme'], 'the wire carries the canonical lowercase id');
            self::assertSame(strtolower($theme->name), $body['theme'], 'never the capitalised display name');
        }
    }

    /**
     * [S-console-once-19, phlix-console-once-026] The never-clobber law at the
     * App seam: an unknown server theme slug (a plugin theme the catalogue
     * fetch could not see) must survive a settings save VERBATIM — local config
     * and the server PUT both carry it untouched. Silent overwrite with a
     * built-in id is the defect this step cures.
     */
    public function testAnUnknownServerThemeSlugIsSavedAndSyncedVerbatim(): void
    {
        Theme::resetServerCatalog();

        // [0] login, [1] the settings PUT echoing the unknown slug back.
        $transport = (new FakeTransport())
            ->json(200, [
                'access_token' => 'a', 'refresh_token' => 'r', 'token_type' => 'Bearer', 'expires_in' => 3600,
                'user' => ['id' => 'u1', 'username' => 'joe', 'is_admin' => 0, 'status' => 'active'],
            ])
            ->json(200, ['settings' => (object) []]);
        [$app, $auth] = $this->makeApp('https://srv', $transport);
        $this->hResolve($auth->login('joe', 'secret'));
        [$browse] = $app->update(new LoginDoneMsg($auth->currentUser() ?? AuthUser::fromArray([])));
        [$settings] = $browse->update(new OpenSettingsMsg());

        [$saved, $cmd] = $settings->update(new SettingsSavedMsg('acme-noir', 8));
        self::assertInstanceOf(\Closure::class, $cmd, 'server sync cmd is returned');

        // [S-shell-10 user-visible leg] The plugin-only disclosure now rides
        // the same dispatch as the PUT; the batch-aware runner awaits both legs.
        $dispatched = $this->runCmdMsgs($cmd);

        self::assertSame('acme-noir', $saved->config()->theme, 'the unknown slug rides in local config verbatim');

        $put = $transport->requests[1];
        $body = json_decode($put['body'], true);
        self::assertSame('acme-noir', $body['theme'], 'the PUT carries the unknown slug verbatim — never a built-in id');

        // Render degrade stays honest: an unrecognized theme paints Nocturne...
        self::assertSame('Nocturne', $saved->theme()->name, 'rendering degrades to the built-in palette');
        // ...and the disclosure names it.
        self::assertSame('acme-noir', Theme::lastFallbackId(), 'the fallback recorder names the unknown slug');

        $toasts = array_values(array_filter($dispatched, static fn (Msg $m): bool => $m instanceof ShowToastMsg));
        self::assertCount(1, $toasts, 'the save discloses the plugin-only theme once, in one toast');
        self::assertStringContainsString('acme-noir', (string) $toasts[0]->message, 'the disclosure names the unknown id');

        Theme::resetServerCatalog();
    }

    /**
     * [S-shell-10 user-visible leg] The disclosure the mechanism carries is
     * now SURFACED where the theme is applied: a persisted unknown theme id
     * (a server-side plugin slug) still degrades the render to Nocturne, but
     * the boot dispatch names it in a one-line warning toast on BOTH boot
     * arms. Same-frame warnings join into one toast [review console__shell
     * #047]; a blank or built-in id stays silent [S-shell-10 finding 014].
     */
    public function testBootDisclosesAnUnknownPersistedThemeOnTheWizardPath(): void
    {
        Theme::resetServerCatalog();
        $config = new Config(theme: 'acme-noir');
        $api = new ApiClient('', new FakeTransport());
        $app = App::boot($config, new AuthStore($api, TokenStore::default()), $api, new LibrariesStore($api), new MediaStore($api), new PosterLoader(Mosaic::halfBlock()));

        $dispatched = $this->runCmdMsgs($app->init());
        $toasts = array_values(array_filter($dispatched, static fn (Msg $m): bool => $m instanceof ShowToastMsg));

        self::assertCount(1, $toasts, 'the wizard boot surfaces the plugin-only disclosure');
        self::assertStringContainsString('acme-noir', (string) $toasts[0]->message, 'the disclosure names the id');
        self::assertStringContainsString('plugin', strtolower((string) $toasts[0]->message), 'and says why Nocturne renders');
        self::assertSame('Nocturne', $app->theme()->name, 'the render verdict itself still degrades to Nocturne');
        Theme::resetServerCatalog();
    }

    public function testBootDisclosesAnUnknownPersistedThemeAlongsideRestore(): void
    {
        Theme::resetServerCatalog();
        $config = new Config(
            servers: [new ServerEntry(id: 's1', label: 'Server', url: 'https://srv')],
            activeServerId: 's1',
            theme: 'acme-noir',
        );
        $api = new ApiClient('https://srv', new FakeTransport());
        $app = App::boot($config, new AuthStore($api, TokenStore::default()), $api, new LibrariesStore($api), new MediaStore($api), new PosterLoader(Mosaic::halfBlock()));

        $dispatched = $this->runCmdMsgs($app->init());
        $toasts = array_values(array_filter($dispatched, static fn (Msg $m): bool => $m instanceof ShowToastMsg));

        self::assertCount(1, $toasts, 'the has-server boot surfaces exactly one disclosure toast before the restore settles');
        self::assertStringContainsString('acme-noir', (string) $toasts[0]->message);
        Theme::resetServerCatalog();
    }

    public function testBootJoinsThePluginDisclosureIntoTheSingleWizardToast(): void
    {
        Theme::resetServerCatalog();
        $config = new Config(
            theme: 'acme-noir',
            loadError: new LoadFailure(LoadErrorCode::ConfigEmpty, ['path' => '/tmp/x/config.json']),
        );
        $api = new ApiClient('', new FakeTransport());
        $app = App::boot($config, new AuthStore($api, TokenStore::default()), $api, new LibrariesStore($api), new MediaStore($api), new PosterLoader(Mosaic::halfBlock()));

        $dispatched = $this->runCmdMsgs($app->init());
        $toasts = array_values(array_filter($dispatched, static fn (Msg $m): bool => $m instanceof ShowToastMsg));

        self::assertCount(1, $toasts, 'same-frame law: the load warning and the disclosure join into ONE toast');
        self::assertStringContainsString('is empty', (string) $toasts[0]->message, 'the config sentence survives');
        self::assertStringContainsString('acme-noir', (string) $toasts[0]->message, 'the disclosure rides with it');
        Theme::resetServerCatalog();
    }

    public function testBootWithAKnownThemeStaysSilent(): void
    {
        Theme::resetServerCatalog();
        $config = new Config(
            servers: [new ServerEntry(id: 's1', label: 'Server', url: 'https://srv')],
            activeServerId: 's1',
            theme: 'midnight',
        );
        $api = new ApiClient('https://srv', new FakeTransport());
        $app = App::boot($config, new AuthStore($api, TokenStore::default()), $api, new LibrariesStore($api), new MediaStore($api), new PosterLoader(Mosaic::halfBlock()));

        $dispatched = $this->runCmdMsgs($app->init());
        $toasts = array_values(array_filter($dispatched, static fn (Msg $m): bool => $m instanceof ShowToastMsg));

        self::assertCount(0, $toasts, 'a built-in id is not a fallback — the boot stays silent');
        self::assertSame('Midnight', $app->theme()->name);
    }

    /**
     * Server wire truth (phlix-server src/Auth/UserRepository.php updateSettings
     * — the six allowedFields plus the specially-handled theme column; verified
     * against the server tree 2026-12-01): every key the console PUTs to
     * /api/v1/users/me/settings must be one the server will actually persist.
     * The historical slideshow-interval key was a phantom — no server column,
     * silently dropped while the endpoint still answered 200
     * (phlix-console-once-032) — so the payload is pinned to
     * server allowedFields ∪ {theme}, and saveSettings' exact wire shape
     * (theme only; the interval is device-local) is pinned end-to-end.
     */
    public function testSettingsSavePayloadKeysStayWithinTheServerAllowList(): void
    {
        $serverAllowed = [
            'theme', // validated + persisted to user_profiles.active_theme_id
            'max_streams',
            'max_bitrate',
            'preferred_audio_language',
            'preferred_subtitle_language',
            'subtitle_mode',
            'default_content_rating',
        ];

        // [0] answers the login, [1] the settings PUT.
        $transport = (new FakeTransport())
            ->json(200, [
                'access_token' => 'a', 'refresh_token' => 'r', 'token_type' => 'Bearer', 'expires_in' => 3600,
                'user' => ['id' => 'u1', 'username' => 'joe', 'is_admin' => 0, 'status' => 'active'],
            ])
            ->json(200, ['settings' => (object) []]);
        [$app, $auth] = $this->makeApp('https://srv', $transport);
        $this->hResolve($auth->login('joe', 'secret'));
        [$browse] = $app->update(new LoginDoneMsg($auth->currentUser() ?? AuthUser::fromArray([])));
        [$settings] = $browse->update(new OpenSettingsMsg());
        [, $cmd] = $settings->update(new SettingsSavedMsg('midnight', 12));

        $async = $cmd();
        self::assertInstanceOf(\SugarCraft\Core\AsyncCmd::class, $async);
        $this->hResolve($async->promise);

        $put = $transport->requests[1];
        self::assertSame('PUT', $put['method']);
        $body = json_decode((string) $put['body'], true);
        self::assertIsArray($body, 'the settings PUT body is a JSON object');
        foreach (array_keys($body) as $key) {
            self::assertContains($key, $serverAllowed, "settings PUT key '{$key}' is not accepted by the server");
        }
        self::assertSame(['theme'], array_keys($body), 'saveSettings sends theme only — the interval is device-local');
        self::assertSame('midnight', $body['theme']);
    }

    /**
     * CON-2: the server-sync Cmd must be one the Program can drive (an
     * AsyncCmd, never a Generator), and a failed PUT resolves to a warning
     * toast Msg rather than escaping.
     */
    public function testSettingsSaveServerSyncFailureResolvesToAWarningToast(): void
    {
        $transport = (new FakeTransport())
            ->json(200, [
                'access_token' => 'a', 'refresh_token' => 'r', 'token_type' => 'Bearer', 'expires_in' => 3600,
                'user' => ['id' => 'u1', 'username' => 'joe', 'is_admin' => 0, 'status' => 'active'],
            ])
            ->fail(new \RuntimeException('boom'));
        [$app, $auth] = $this->makeApp('https://srv', $transport);
        $this->hResolve($auth->login('joe', 'secret'));
        [$browse] = $app->update(new LoginDoneMsg($auth->currentUser() ?? AuthUser::fromArray([])));
        [$settings] = $browse->update(new OpenSettingsMsg());
        [, $cmd] = $settings->update(new SettingsSavedMsg('midnight', 10));

        $async = $cmd();
        self::assertNotInstanceOf(\Generator::class, $async);
        self::assertInstanceOf(\SugarCraft\Core\AsyncCmd::class, $async);
        $msg = $this->hResolve($async->promise);
        self::assertInstanceOf(\Phlix\Console\Msg\ShowToastMsg::class, $msg);
    }

    /**
     * CON-S6: drive SettingsSavedMsg through a REAL Program (scheduleCmd ->
     * AsyncCmd -> promise -> dispatch), not by calling the Cmd by hand: the
     * PUT must go out and a failed PUT must surface as the warning toast.
     */
    public function testSettingsSavedRunsThroughARealProgramAndSyncsToTheServer(): void
    {
        foreach ([false, true] as $failPut) {
            $transport = (new FakeTransport())->json(200, [
                'access_token' => 'a', 'refresh_token' => 'r', 'token_type' => 'Bearer', 'expires_in' => 3600,
                'user' => ['id' => 'u1', 'username' => 'joe', 'is_admin' => 0, 'status' => 'active'],
            ]);
            $failPut ? $transport->fail(new \RuntimeException('boom')) : $transport->json(200, ['settings' => (object) []]);
            [$app, $auth] = $this->makeApp('https://srv', $transport);
            $this->hResolve($auth->login('joe', 'secret'));
            [$browse] = $app->update(new LoginDoneMsg($auth->currentUser() ?? AuthUser::fromArray([])));
            [$settings] = $browse->update(new OpenSettingsMsg());

            $loop = new StreamSelectLoop();
            // select()able input (a memory stream is not): one end of a socket pair.
            $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP)
                ?: throw new \RuntimeException('socket pair unavailable');
            $program = new Program($settings, new ProgramOptions(
                input: $pair[0],
                output: fopen('php://memory', 'r+') ?: throw new \RuntimeException('memory stream unavailable'),
                loop: $loop,
                windowSize: ['cols' => 100, 'rows' => 30],
            ));
            $program->send(new SettingsSavedMsg('midnight', 10));
            $loop->addTimer(0.3, static fn () => $program->quit());

            $final = $program->run();
            fclose($pair[0]);
            fclose($pair[1]);

            $label = $failPut ? 'failing PUT' : 'ok PUT';
            self::assertCount(2, $transport->requests, "$label: login + the settings PUT went out through the Program");
            self::assertSame('PUT', $transport->requests[1]['method']);
            if ($failPut) {
                // The toast wraps inside its box: look for the clause, not the line.
                self::assertStringContainsString(
                    'Settings saved locally',
                    \SugarCraft\Core\Util\Ansi::strip($final->view()),
                    'the failed PUT surfaced as the warning toast through the Program',
                );
            }
        }
    }

    public function testSettingsSavedKeepsTheServerUrlInThePersistedConfig(): void
    {
        [$settings] = $this->browsing()->update(new OpenSettingsMsg());

        [$saved] = $settings->update(new SettingsSavedMsg('daylight', 20));

        self::assertSame('https://srv', $saved->config()->activeServer()?->url, 'saving settings keeps the server URL');
        self::assertSame('https://srv', Config::load()->activeServer()?->url);
    }

    public function testSettingsSavedAppliesLiveEvenWhenPersistingFails(): void
    {
        // Occupy the config DIRECTORY path with a regular file so Config::save()
        // can't mkdir and throws — saveSettings swallows it (best-effort) and
        // still applies the theme + interval in memory.
        @mkdir($this->dir, 0o700, true);
        file_put_contents($this->dir . '/phlix', 'i am a file, not a dir');

        [$settings] = $this->browsing()->update(new OpenSettingsMsg());
        [$saved, $cmd] = $settings->update(new SettingsSavedMsg('midnight', 15));

        self::assertSame('Midnight', $saved->theme()->name, 'the theme still applies live when the save fails');
        self::assertSame(15, $saved->config()->slideshowInterval, 'the interval still applies in memory');
        self::assertSame(1, $saved->stackDepth(), 'the settings frame is still popped');
        // The server sync command is returned for best-effort background sync.
        self::assertInstanceOf(\Closure::class, $cmd, 'server sync cmd is returned even when local save fails');

        @unlink($this->dir . '/phlix');
    }

    public function testWithConfigIsImmutableAndPreservesTheStack(): void
    {
        $browse = $this->browsing();
        $next = $browse->withConfig(new Config(servers: [new ServerEntry(id: 's1', label: 'Server', url: 'https://srv')], activeServerId: 's1', theme: 'Midnight', slideshowInterval: 30));

        self::assertNotSame($browse, $next);
        self::assertSame(4, $browse->config()->slideshowInterval, 'the original app config is unchanged');
        self::assertSame(30, $next->config()->slideshowInterval);
        self::assertSame($browse->stackDepth(), $next->stackDepth(), 'the screen stack is preserved');
    }

    // ---- stats -----------------------------------------------------------

    // [CU-021: review console__enduser #3] Stats left the unconditional head list for
    // the is_admin block (its data comes from the admin stats API) — the same gate
    // pair the Admin action carries.
    public function testThePaletteOffersStatsOnlyToAnAdminUser(): void
    {
        [$adminApp] = $this->appWithAdminUser(true);
        [$open] = $adminApp->update($this->ctrlK());
        $labels = array_map(static fn ($a): string => $a->label, $open->palette()->actions());
        self::assertContains('Stats', $labels, 'an admin sees the Stats action');
        self::assertSame(
            array_search('Admin', $labels, true) - 1,
            array_search('Stats', $labels, true),
            'Stats parks in the admin block directly before Admin'
        );
    }

    public function testThePaletteHidesStatsFromANonAdminUser(): void
    {
        [$plainApp] = $this->appWithAdminUser(false);
        [$open] = $plainApp->update($this->ctrlK());
        $labels = array_map(static fn ($a): string => $a->label, $open->palette()->actions());
        self::assertNotContains('Stats', $labels, 'a member is never offered a screen their account cannot load');
    }

    // [CON-17] `?` opens the key reference from a signed-in screen; the palette carries it too.
    public function testQuestionMarkOpensTheKeyReferenceAndTheTopKeyClosesIt(): void
    {
        $browse = $this->browsing();
        [$help] = $browse->update(new \SugarCraft\Core\Msg\KeyMsg(\SugarCraft\Core\KeyType::Char, '?'));
        self::assertSame(Route::KeyHelp, $help->route());
        self::assertSame(2, $help->stackDepth());
        self::assertStringContainsString('Keyboard shortcuts', $help->view());

        [$again] = $help->update(new \SugarCraft\Core\Msg\KeyMsg(\SugarCraft\Core\KeyType::Char, '?'));
        self::assertSame(2, $again->stackDepth(), '? never stacks the reference on itself');
    }

    public function testThePaletteOffersKeyboardShortcuts(): void
    {
        [$app] = $this->appWithAdminUser(false);
        [$open] = $app->update($this->ctrlK());
        $labels = array_map(static fn ($a): string => $a->label, $open->palette()->actions());
        self::assertContains('Keyboard shortcuts', $labels);
    }

    public function testOpenStatsPushesTheStatsScreenWithAFetchCmd(): void
    {
        [$browse] = $this->appWithAdminUser(true);
        self::assertSame(1, $browse->stackDepth());

        [$stats, $cmd] = $browse->update(new OpenStatsMsg());

        self::assertSame(Route::Stats, $stats->route());
        self::assertInstanceOf(StatsScreen::class, $stats->screen());
        self::assertSame(2, $stats->stackDepth(), 'stats is pushed onto Browse');
        self::assertInstanceOf(\Closure::class, $cmd, 'the stats screen fetches the libraries on push');
    }

    // ---- admin -----------------------------------------------------------

    /**
     * An App whose AuthStore holds a logged-in user with the given admin flag —
     * the gate the Admin palette action reads. Login flows through the real
     * AuthStore (over a FakeTransport) so `currentUser()` is populated; the App
     * shares that same AuthStore instance.
     *
     * @return array{App, ApiClient}
     */
    private function appWithAdminUser(bool $isAdmin): array
    {
        $transport = (new FakeTransport())->json(200, [
            'access_token' => 'a', 'refresh_token' => 'r', 'token_type' => 'Bearer', 'expires_in' => 3600,
            'user' => ['id' => 'u1', 'username' => 'root', 'is_admin' => $isAdmin ? 1 : 0, 'status' => 'active'],
        ]);
        [$app, $auth, $api] = $this->makeApp('https://srv', $transport);

        // Populate AuthStore::currentUser() via the real login path.
        $this->hResolve($auth->login('root', 'secret'));

        // Move onto Browse so the palette opens over an authed screen.
        [$browse] = $app->update(new LoginDoneMsg($auth->currentUser() ?? AuthUser::fromArray([])));

        return [$browse, $api];
    }

    public function testThePaletteOffersAdminOnlyToAnAdminUser(): void
    {
        [$adminApp] = $this->appWithAdminUser(true);
        [$open] = $adminApp->update($this->ctrlK());
        $labels = array_map(static fn ($a): string => $a->label, $open->palette()->actions());
        self::assertContains('Admin', $labels, 'an admin sees the Admin action');
    }

    public function testThePaletteHidesAdminFromANonAdminUser(): void
    {
        [$plainApp] = $this->appWithAdminUser(false);
        [$open] = $plainApp->update($this->ctrlK());
        $labels = array_map(static fn ($a): string => $a->label, $open->palette()->actions());
        self::assertNotContains('Admin', $labels, 'a non-admin never sees the Admin action');
    }

    // ---- palette / search gated on login -------------------------------
    //
    // Before login (the server-URL + login forms) the palette + global search
    // are unavailable: `:`/`/`/Ctrl-K must fall through to the form so the user
    // can type a URL like `http://host:8096`. The gate is
    // App::paletteAndSearchAvailable() = auth->currentUser() !== null.

    /** A logged-OUT App whose top screen is the server-URL wizard. */
    private function loggedOutServerApp(): App
    {
        return $this->appWithStack([['route' => Route::ServerSetup, 'screen' => ServerScreen::create(null, 80, 24)]]);
    }

    public function testColonDoesNotOpenThePaletteWhenLoggedOut(): void
    {
        [$next] = $this->loggedOutServerApp()->update(new KeyMsg(KeyType::Char, ':'));

        self::assertNull($next->palette(), 'pre-login `:` types into the form, never opens the palette');
        self::assertInstanceOf(ServerScreen::class, $next->screen(), 'the key reached the wizard');
    }

    public function testCtrlKDoesNotOpenThePaletteWhenLoggedOut(): void
    {
        [$next] = $this->loggedOutServerApp()->update($this->ctrlK());

        self::assertNull($next->palette(), 'pre-login Ctrl-K does not open the palette');
        self::assertInstanceOf(ServerScreen::class, $next->screen());
    }

    public function testSlashDoesNotOpenGlobalSearchWhenLoggedOut(): void
    {
        [$next] = $this->loggedOutServerApp()->update(new KeyMsg(KeyType::Char, '/'));

        self::assertNull($next->palette());
        self::assertSame(Route::ServerSetup, $next->route(), 'pre-login `/` types into the form, never opens search');
        self::assertInstanceOf(ServerScreen::class, $next->screen());
    }

    public function testColonAndSlashOpenThePaletteAndSearchOnceLoggedIn(): void
    {
        // Same keys, now WITH a session — the post-login behavior is unchanged.
        $app = $this->appWithStack([['route' => Route::Browse, 'screen' => new SpyTeardownScreen()]], loggedIn: true);

        [$colon] = $app->update(new KeyMsg(KeyType::Char, ':'));
        self::assertNotNull($colon->palette(), 'logged in, `:` opens the palette');

        [$slash] = $app->update(new KeyMsg(KeyType::Char, '/'));
        self::assertSame(Route::Search, $slash->route(), 'logged in, `/` opens global search');
    }

    public function testOpenAdminPushesTheAdminMenuScreen(): void
    {
        [$adminApp] = $this->appWithAdminUser(true);

        [$admin, $cmd] = $adminApp->update(new OpenAdminMsg());

        self::assertSame(Route::Admin, $admin->route());
        self::assertInstanceOf(AdminMenuScreen::class, $admin->screen());
        self::assertSame(2, $admin->stackDepth(), 'the admin menu is pushed onto Browse');
        self::assertNull($cmd, 'the admin menu has no fetch on push');
    }

    // Defense in depth [phlix-console-admin-022]: hiding the Admin/Stats palette
    // actions is the first gate; a FORCED message must still refuse to mount the
    // admin shell (or any section / stats screen) for a non-admin — the handler
    // re-checks the is_admin flag itself, and the refusal is disclosed as a
    // warning toast rather than a silent drop.

    public function testAForcedOpenAdminMsgMountsNoShellForANonAdminUser(): void
    {
        [$plainApp] = $this->appWithAdminUser(false);

        [$next, $cmd] = $plainApp->update(new OpenAdminMsg());

        self::assertSame(1, $next->stackDepth(), 'the admin shell is never mounted for a member');
        self::assertNotInstanceOf(AdminMenuScreen::class, $next->screen());
        $toast = $this->runCmd($cmd);
        self::assertInstanceOf(ShowToastMsg::class, $toast, 'the refusal is disclosed, not silent');
        self::assertSame('The admin area needs an admin account.', $toast->message);
    }

    public function testAForcedOpenAdminSectionMsgIsRefusedForANonAdminUser(): void
    {
        [$plainApp] = $this->appWithAdminUser(false);

        [$next, $cmd] = $plainApp->update(new OpenAdminSectionMsg(Route::AdminDashboard));

        self::assertSame(1, $next->stackDepth(), 'no admin section screen is mounted for a member');
        self::assertNotInstanceOf(AdminDashboardScreen::class, $next->screen());
        $toast = $this->runCmd($cmd);
        self::assertInstanceOf(ShowToastMsg::class, $toast);
        self::assertSame('The admin area needs an admin account.', $toast->message);
    }

    public function testAForcedOpenStatsMsgIsRefusedForANonAdminUser(): void
    {
        [$plainApp] = $this->appWithAdminUser(false);

        [$next, $cmd] = $plainApp->update(new OpenStatsMsg());

        self::assertSame(1, $next->stackDepth(), 'the stats screen needs an admin account');
        self::assertNotInstanceOf(StatsScreen::class, $next->screen());
        $toast = $this->runCmd($cmd);
        self::assertInstanceOf(ShowToastMsg::class, $toast);
        self::assertSame(
            'Server statistics need an admin account.',
            $toast->message,
            'the gate says the same honest sentence the StatsScreen 403 frame says'
        );
    }

    public function testAForcedOpenAdminMsgIsRefusedForALoggedOutSession(): void
    {
        $app = $this->appWithStack([['route' => Route::Browse, 'screen' => new SpyTeardownScreen()]]);

        [$next, $cmd] = $app->update(new OpenAdminMsg());

        self::assertSame(1, $next->stackDepth(), 'no session means no admin shell');
        self::assertInstanceOf(ShowToastMsg::class, $this->runCmd($cmd));
    }

    // The deep-link admin messages ride the same dispatch table from ANY screen,
    // so each of their handlers carries the same is_admin belt [phlix-console-admin-022].

    public function testAForcedOpenAdminPluginDetailMsgIsRefusedForANonAdminUser(): void
    {
        [$plainApp] = $this->appWithAdminUser(false);

        [$next, $cmd] = $plainApp->update(new OpenAdminPluginDetailMsg('trakt'));

        self::assertSame(1, $next->stackDepth(), 'the plugin detail screen is never mounted for a member');
        self::assertNotInstanceOf(AdminPluginDetailScreen::class, $next->screen());
        $toast = $this->runCmd($cmd);
        self::assertInstanceOf(ShowToastMsg::class, $toast, 'the refusal is disclosed, not silent');
        self::assertSame('The admin area needs an admin account.', $toast->message);
    }

    public function testAForcedOpenAdminPluginDetailMsgIsRefusedForALoggedOutSession(): void
    {
        $app = $this->appWithStack([['route' => Route::Browse, 'screen' => new SpyTeardownScreen()]]);

        [$next, $cmd] = $app->update(new OpenAdminPluginDetailMsg('trakt'));

        self::assertSame(1, $next->stackDepth(), 'no session means no plugin detail screen');
        self::assertNotInstanceOf(AdminPluginDetailScreen::class, $next->screen());
        $toast = $this->runCmd($cmd);
        self::assertInstanceOf(ShowToastMsg::class, $toast);
        self::assertSame('The admin area needs an admin account.', $toast->message);
    }

    public function testAForcedOpenAdminUserProfilesMsgIsRefusedForANonAdminUser(): void
    {
        [$plainApp] = $this->appWithAdminUser(false);

        [$next, $cmd] = $plainApp->update(new OpenAdminUserProfilesMsg('u-1', 'bob'));

        self::assertSame(1, $next->stackDepth(), 'the viewer-profiles screen is never mounted for a member');
        self::assertNotInstanceOf(AdminUserProfilesScreen::class, $next->screen());
        $toast = $this->runCmd($cmd);
        self::assertInstanceOf(ShowToastMsg::class, $toast, 'the refusal is disclosed, not silent');
        self::assertSame('The admin area needs an admin account.', $toast->message);
    }

    public function testAForcedOpenAdminUserProfilesMsgIsRefusedForALoggedOutSession(): void
    {
        $app = $this->appWithStack([['route' => Route::Browse, 'screen' => new SpyTeardownScreen()]]);

        [$next, $cmd] = $app->update(new OpenAdminUserProfilesMsg('u-1', 'bob'));

        self::assertSame(1, $next->stackDepth(), 'no session means no viewer-profiles screen');
        self::assertNotInstanceOf(AdminUserProfilesScreen::class, $next->screen());
        $toast = $this->runCmd($cmd);
        self::assertInstanceOf(ShowToastMsg::class, $toast);
        self::assertSame('The admin area needs an admin account.', $toast->message);
    }

    public function testAForcedOpenAdminParentalControlsMsgIsRefusedForANonAdminUser(): void
    {
        [$plainApp] = $this->appWithAdminUser(false);

        [$next, $cmd] = $plainApp->update(new OpenAdminParentalControlsMsg('p-1', 'kids'));

        self::assertSame(1, $next->stackDepth(), 'the parental controls screen is never mounted for a member');
        self::assertNotInstanceOf(ParentalControlsScreen::class, $next->screen());
        $toast = $this->runCmd($cmd);
        self::assertInstanceOf(ShowToastMsg::class, $toast, 'the refusal is disclosed, not silent');
        self::assertSame('The admin area needs an admin account.', $toast->message);
    }

    public function testAForcedOpenAdminParentalControlsMsgIsRefusedForALoggedOutSession(): void
    {
        $app = $this->appWithStack([['route' => Route::Browse, 'screen' => new SpyTeardownScreen()]]);

        [$next, $cmd] = $app->update(new OpenAdminParentalControlsMsg('p-1', 'kids'));

        self::assertSame(1, $next->stackDepth(), 'no session means no parental controls screen');
        self::assertNotInstanceOf(ParentalControlsScreen::class, $next->screen());
        $toast = $this->runCmd($cmd);
        self::assertInstanceOf(ShowToastMsg::class, $toast);
        self::assertSame('The admin area needs an admin account.', $toast->message);
    }

    public function testAForcedOpenAdminPluginCatalogMsgIsRefusedForANonAdminUser(): void
    {
        [$plainApp] = $this->appWithAdminUser(false);

        [$next, $cmd] = $plainApp->update(new OpenAdminPluginCatalogMsg());

        self::assertSame(1, $next->stackDepth(), 'the plugin catalog screen is never mounted for a member');
        self::assertNotInstanceOf(AdminPluginCatalogScreen::class, $next->screen());
        $toast = $this->runCmd($cmd);
        self::assertInstanceOf(ShowToastMsg::class, $toast, 'the refusal is disclosed, not silent');
        self::assertSame('The admin area needs an admin account.', $toast->message);
    }

    public function testAForcedOpenAdminPluginCatalogMsgIsRefusedForALoggedOutSession(): void
    {
        $app = $this->appWithStack([['route' => Route::Browse, 'screen' => new SpyTeardownScreen()]]);

        [$next, $cmd] = $app->update(new OpenAdminPluginCatalogMsg());

        self::assertSame(1, $next->stackDepth(), 'no session means no plugin catalog screen');
        self::assertNotInstanceOf(AdminPluginCatalogScreen::class, $next->screen());
        $toast = $this->runCmd($cmd);
        self::assertInstanceOf(ShowToastMsg::class, $toast);
        self::assertSame('The admin area needs an admin account.', $toast->message);
    }

    public function testOpenAdminSectionDashboardPushesTheDashboardScreenWithAFetch(): void
    {
        [$adminApp] = $this->appWithAdminUser(true);
        [$admin] = $adminApp->update(new OpenAdminMsg());

        [$dashboard, $cmd] = $admin->update(new OpenAdminSectionMsg(Route::AdminDashboard));

        self::assertSame(Route::AdminDashboard, $dashboard->route());
        self::assertInstanceOf(AdminDashboardScreen::class, $dashboard->screen());
        self::assertSame(3, $dashboard->stackDepth(), 'the dashboard is pushed onto the admin menu');
        self::assertInstanceOf(\Closure::class, $cmd, 'the dashboard fetches on push');
    }

    public function testOpenAdminSectionLogsPushesTheLogsScreenWithAFetch(): void
    {
        [$adminApp] = $this->appWithAdminUser(true);
        [$admin] = $adminApp->update(new OpenAdminMsg());

        [$logs, $cmd] = $admin->update(new OpenAdminSectionMsg(Route::AdminLogs));

        self::assertSame(Route::AdminLogs, $logs->route());
        self::assertInstanceOf(AdminLogsScreen::class, $logs->screen());
        self::assertSame(3, $logs->stackDepth(), 'the logs screen is pushed onto the admin menu');
        self::assertInstanceOf(\Closure::class, $cmd, 'the logs screen fetches the file list on push');
    }

    public function testOpenAdminSectionUsersPushesTheUsersScreenWithAFetch(): void
    {
        [$adminApp] = $this->appWithAdminUser(true);
        [$admin] = $adminApp->update(new OpenAdminMsg());

        [$users, $cmd] = $admin->update(new OpenAdminSectionMsg(Route::AdminUsers));

        self::assertSame(Route::AdminUsers, $users->route());
        self::assertInstanceOf(AdminUsersScreen::class, $users->screen());
        self::assertSame(3, $users->stackDepth(), 'the users screen is pushed onto the admin menu');
        self::assertInstanceOf(\Closure::class, $cmd, 'the users screen fetches the list on push');
    }

    public function testOpenAdminSectionPluginsPushesThePluginsScreenWithAFetch(): void
    {
        [$adminApp] = $this->appWithAdminUser(true);
        [$admin] = $adminApp->update(new OpenAdminMsg());

        [$plugins, $cmd] = $admin->update(new OpenAdminSectionMsg(Route::AdminPlugins));

        self::assertSame(Route::AdminPlugins, $plugins->route());
        self::assertInstanceOf(AdminPluginsScreen::class, $plugins->screen());
        self::assertSame(3, $plugins->stackDepth(), 'the plugins screen is pushed onto the admin menu');
        self::assertInstanceOf(\Closure::class, $cmd, 'the plugins screen fetches the list on push');
    }

    public function testOpenAdminPluginDetailPushesThePluginDetailScreenWithAFetch(): void
    {
        [$adminApp] = $this->appWithAdminUser(true);
        [$admin] = $adminApp->update(new OpenAdminMsg());
        [$plugins] = $admin->update(new OpenAdminSectionMsg(Route::AdminPlugins));

        [$detail, $cmd] = $plugins->update(new OpenAdminPluginDetailMsg('trakt'));

        self::assertSame(Route::AdminPluginDetail, $detail->route());
        self::assertInstanceOf(AdminPluginDetailScreen::class, $detail->screen());
        self::assertSame(4, $detail->stackDepth(), 'the detail is pushed onto the plugins screen');
        self::assertInstanceOf(\Closure::class, $cmd, 'the detail fetches on push');
    }

    public function testOpenAdminUserProfilesPushesTheProfilesScreenWithAFetch(): void
    {
        [$adminApp] = $this->appWithAdminUser(true);
        [$admin] = $adminApp->update(new OpenAdminMsg());
        [$users] = $admin->update(new OpenAdminSectionMsg(Route::AdminUsers));

        [$profiles, $cmd] = $users->update(new OpenAdminUserProfilesMsg('u-1', 'bob'));

        self::assertSame(Route::AdminUserProfiles, $profiles->route());
        self::assertInstanceOf(AdminUserProfilesScreen::class, $profiles->screen());
        self::assertSame(4, $profiles->stackDepth(), 'the profiles screen is pushed onto the users screen');
        self::assertInstanceOf(\Closure::class, $cmd, 'the profiles screen fetches on push');
    }

    public function testOpenAdminPluginCatalogPushesTheCatalogScreenWithAFetch(): void
    {
        [$adminApp] = $this->appWithAdminUser(true);
        [$admin] = $adminApp->update(new OpenAdminMsg());
        [$plugins] = $admin->update(new OpenAdminSectionMsg(Route::AdminPlugins));

        [$catalog, $cmd] = $plugins->update(new OpenAdminPluginCatalogMsg());

        self::assertSame(Route::AdminPluginCatalog, $catalog->route());
        self::assertInstanceOf(AdminPluginCatalogScreen::class, $catalog->screen());
        self::assertSame(4, $catalog->stackDepth(), 'the catalog is pushed onto the plugins screen');
        self::assertInstanceOf(\Closure::class, $cmd, 'the catalog fetches on push');
    }

    public function testOpenAdminSectionBackupPushesTheBackupScreenWithAFetch(): void
    {
        [$adminApp] = $this->appWithAdminUser(true);
        [$admin] = $adminApp->update(new OpenAdminMsg());

        [$backup, $cmd] = $admin->update(new OpenAdminSectionMsg(Route::AdminBackup));

        self::assertSame(Route::AdminBackup, $backup->route());
        self::assertInstanceOf(AdminBackupScreen::class, $backup->screen());
        self::assertSame(3, $backup->stackDepth(), 'the backup screen is pushed onto the admin menu');
        self::assertInstanceOf(\Closure::class, $cmd, 'the backup screen fetches the list + schedule on push');
    }

    public function testOpenAdminSectionLibrariesPushesTheLibrariesScreenWithAFetch(): void
    {
        [$adminApp] = $this->appWithAdminUser(true);
        [$admin] = $adminApp->update(new OpenAdminMsg());

        [$libraries, $cmd] = $admin->update(new OpenAdminSectionMsg(Route::AdminLibraries));

        self::assertSame(Route::AdminLibraries, $libraries->route());
        self::assertInstanceOf(AdminLibrariesScreen::class, $libraries->screen());
        self::assertSame(3, $libraries->stackDepth(), 'the libraries screen is pushed onto the admin menu');
        self::assertInstanceOf(\Closure::class, $cmd, 'the libraries screen fetches the list on push');
    }

    public function testOpenAdminSectionSettingsPushesTheSettingsScreenWithAFetch(): void
    {
        [$adminApp] = $this->appWithAdminUser(true);
        [$admin] = $adminApp->update(new OpenAdminMsg());

        [$settings, $cmd] = $admin->update(new OpenAdminSectionMsg(Route::AdminSettings));

        self::assertSame(Route::AdminSettings, $settings->route());
        self::assertInstanceOf(AdminSettingsScreen::class, $settings->screen());
        self::assertSame(3, $settings->stackDepth(), 'the settings screen is pushed onto the admin menu');
        self::assertInstanceOf(\Closure::class, $cmd, 'the settings screen fetches on push');
    }

    public function testOpenAdminSectionDlnaPushesTheDlnaScreenWithAFetch(): void
    {
        [$adminApp] = $this->appWithAdminUser(true);
        [$admin] = $adminApp->update(new OpenAdminMsg());

        [$dlna, $cmd] = $admin->update(new OpenAdminSectionMsg(Route::AdminDlna));

        self::assertSame(Route::AdminDlna, $dlna->route());
        self::assertInstanceOf(AdminDlnaScreen::class, $dlna->screen());
        self::assertSame(3, $dlna->stackDepth(), 'the DLNA screen is pushed onto the admin menu');
        self::assertInstanceOf(\Closure::class, $cmd, 'the DLNA screen fetches the status on push');
    }

    public function testOpenAdminSectionRemotePushesTheRemoteAccessScreenWithAFetch(): void
    {
        [$adminApp] = $this->appWithAdminUser(true);
        [$admin] = $adminApp->update(new OpenAdminMsg());

        [$remote, $cmd] = $admin->update(new OpenAdminSectionMsg(Route::AdminRemote));

        self::assertSame(Route::AdminRemote, $remote->route());
        self::assertInstanceOf(AdminRemoteAccessScreen::class, $remote->screen());
        self::assertSame(3, $remote->stackDepth(), 'the remote-access screen is pushed onto the admin menu');
        self::assertInstanceOf(\Closure::class, $cmd, 'the remote-access screen fetches the statuses on push');
    }

    public function testOpenAdminSectionLiveTvPushesTheLiveTvScreenWithAFetch(): void
    {
        [$adminApp] = $this->appWithAdminUser(true);
        [$admin] = $adminApp->update(new OpenAdminMsg());

        [$livetv, $cmd] = $admin->update(new OpenAdminSectionMsg(Route::AdminLiveTv));

        self::assertSame(Route::AdminLiveTv, $livetv->route());
        self::assertInstanceOf(AdminLiveTvScreen::class, $livetv->screen());
        self::assertSame(3, $livetv->stackDepth(), 'the Live TV screen is pushed onto the admin menu');
        self::assertInstanceOf(\Closure::class, $cmd, 'the Live TV screen fetches the tuners on push');
    }

    public function testOpenAdminSectionForAnUnwiredSectionFailsLoud(): void
    {
        [$adminApp] = $this->appWithAdminUser(true);
        [$admin] = $adminApp->update(new OpenAdminMsg());

        // Route::Admin is not a section destination: a forced OpenAdminSectionMsg
        // reaching the lookup unmapped is a programming error and throws naming the
        // route [finding console-shell-032] — the old silent no-op made it
        // indistinguishable from a dead key.
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Admin');

        $admin->update(new OpenAdminSectionMsg(Route::Admin));
    }

    // ---- music audio (App-owned session) -------------------------------
    //
    // The music audio MOVED from AlbumScreen to the App, so playback persists
    // across navigation, shown by the NowPlayingBar. These tests are the relocated
    // audio suite, driven with a recording FakeAudioPlayer factory (capturing
    // URLs) over a FakeTransport serving /media/{id}.

    private const STREAM = 'https://srv/media/t1/stream?exp=1&sig=abc';

    /** The most recent fake audio player the App's factory produced. */
    private ?FakeAudioPlayer $lastAudioPlayer = null;
    /** Every URL the App's audio factory was handed (in order). @var list<string> */
    private array $audioUrls = [];

    private function audioAlbum(): Album
    {
        return Album::fromArray([
            'name' => 'Abbey Road',
            'artist' => 'The Beatles',
            'year' => 1969,
            'track_count' => 2,
            'tracks' => [
                ['id' => 't1', 'metadata' => ['title' => 'Come Together', 'track_number' => 1, 'duration_secs' => 259]],
                ['id' => 't2', 'metadata' => ['title' => 'Something', 'track_number' => 2, 'duration_secs' => 182]],
            ],
        ]);
    }

    /** A `/media/{id}` detail response carrying a (signed) stream URL. */
    private function itemResponse(?string $streamUrl): array
    {
        return ['item' => ['id' => 't1', 'name' => 'Come Together', 'type' => 'music', 'stream_url' => $streamUrl]];
    }

    /**
     * An App over a single Browse-like frame, wired to a real MediaStore (the
     * given FakeTransport, defaulting to a /media response with a signed URL) and
     * a recording audio factory (capturing URLs, no ffplay). The App owns the
     * music session, so the stack is irrelevant to playback.
     */
    private function audioApp(?FakeTransport $transport = null): App
    {
        $transport ??= (new FakeTransport())->json(200, $this->itemResponse(self::STREAM));
        $api = new ApiClient('https://srv', $transport);
        $factory = function (string $url, ?int $startMs = null): FakeAudioPlayer {
            $this->audioUrls[] = $url;

            return $this->lastAudioPlayer = new FakeAudioPlayer($url);
        };

        $app = new App(
            new Config(servers: [new ServerEntry(id: 's1', label: 'Server', url: 'https://srv')], activeServerId: 's1'),
            $this->loggedInAuthStore(),
            $api,
            new LibrariesStore($api),
            new MediaStore($api),
            new PosterLoader(Mosaic::halfBlock()),
            [['route' => Route::Browse, 'screen' => new SpyTeardownScreen()]],
        );

        return $app->withAudioFactory($factory);
    }

    /** Drive PlayTrack → resolve → TrackResolved and return the now-playing App. */
    private function startPlaying(App $app, ?Album $album = null, int $index = 0): App
    {
        [$app2, $cmd] = $app->update(new PlayTrackMsg($album ?? $this->audioAlbum(), $index));
        $resolved = $this->runCmd($cmd);
        self::assertInstanceOf(TrackResolvedMsg::class, $resolved);
        [$playing] = $app2->update($resolved);

        return $playing;
    }

    public function testPlayTrackResolvesTheUrlSpawnsThePlayerAndShowsTheBar(): void
    {
        $app = $this->audioApp();

        // PlayTrack fetches the signed URL; the resolved Msg spawns the player.
        [$resolving, $cmd] = $app->update(new PlayTrackMsg($this->audioAlbum(), 0));
        $resolved = $this->runCmd($cmd);
        self::assertInstanceOf(TrackResolvedMsg::class, $resolved);
        self::assertSame(0, $resolved->index);
        self::assertSame(self::STREAM, $resolved->url, 'the signed absolute URL is used verbatim');

        [$playing, $tick] = $resolving->update($resolved);

        self::assertNotNull($this->lastAudioPlayer);
        self::assertSame(1, $this->lastAudioPlayer->startCalls, 'the player was started');
        self::assertNotNull($tick, 'the position heartbeat is armed');
        // Cmd::tick returns a TickRequest carrying the producer of the heartbeat Msg.
        $request = $tick();
        self::assertInstanceOf(\SugarCraft\Core\TickRequest::class, $request);
        self::assertInstanceOf(NowPlayingTickMsg::class, ($request->produce)());

        // The now-playing bar appears on the bottom row of the view.
        $view = $playing->view();
        self::assertStringContainsString('▶ Come Together', $view);
        self::assertStringContainsString('Abbey Road · The Beatles', $view);
        self::assertStringContainsString('0:00 / 4:19', $view);
    }

    public function testPlayTrackWithAnOutOfRangeIndexIsANoOp(): void
    {
        $app = $this->audioApp();

        [$same, $cmd] = $app->update(new PlayTrackMsg($this->audioAlbum(), 99));

        self::assertSame($app, $same, 'an out-of-range track index does nothing');
        self::assertNull($cmd, 'no fetch is fired');
        self::assertNull($app->nowPlaying());
    }

    public function testARelativeStreamUrlIsResolvedAgainstTheServerBase(): void
    {
        $app = $this->audioApp((new FakeTransport())->json(200, $this->itemResponse('/media/t1/stream?sig=x')));

        [, $cmd] = $app->update(new PlayTrackMsg($this->audioAlbum(), 0));
        $resolved = $this->runCmd($cmd);

        self::assertInstanceOf(TrackResolvedMsg::class, $resolved);
        self::assertSame('https://srv/media/t1/stream?sig=x', $resolved->url);
    }

    public function testToggleAudioPausesAndResumes(): void
    {
        $playing = $this->startPlaying($this->audioApp());
        self::assertStringContainsString('▶ Come Together', $playing->view());

        // Pause: the glyph flips, the player is paused, the tick stops.
        [$paused, $pauseCmd] = $playing->update(new ToggleAudioMsg());
        self::assertSame(1, $this->lastAudioPlayer?->pauseCalls);
        self::assertNull($pauseCmd, 'pausing stops the heartbeat');
        self::assertStringContainsString('⏸ Come Together', $paused->view());

        // Resume: the player resumes and a fresh heartbeat re-arms.
        [$resumed, $resumeCmd] = $paused->update(new ToggleAudioMsg());
        self::assertSame(1, $this->lastAudioPlayer?->resumeCalls);
        self::assertNotNull($resumeCmd, 'resuming re-arms the heartbeat');
        self::assertStringContainsString('▶ Come Together', $resumed->view());
    }

    public function testToggleAudioWithNothingPlayingIsANoOp(): void
    {
        $app = $this->audioApp();

        [$same, $cmd] = $app->update(new ToggleAudioMsg());

        self::assertSame($app, $same);
        self::assertNull($cmd);
    }

    public function testNowPlayingTickAdvancesTheEstimatedPosition(): void
    {
        $cur = $this->startPlaying($this->audioApp());
        for ($i = 0; $i < 5; $i++) {
            [$cur, $cmd] = $cur->update(new NowPlayingTickMsg($this->epochOf($cur)));
            self::assertNotNull($cmd, 'each playing tick re-arms the next');
        }

        self::assertStringContainsString('0:05 / 4:19', $cur->view(), 'position renders as m:ss');
    }

    public function testATickWhilePausedDoesNotAdvanceOrRearm(): void
    {
        $playing = $this->startPlaying($this->audioApp());
        [$paused] = $playing->update(new ToggleAudioMsg());

        [$same, $cmd] = $paused->update(new NowPlayingTickMsg($this->epochOf($paused)));

        self::assertNull($cmd, 'no re-arm while paused');
        self::assertStringContainsString('0:00 /', $same->view(), 'the position did not advance');
    }

    public function testATickWithNothingPlayingIsANoOp(): void
    {
        $app = $this->audioApp();

        [$same, $cmd] = $app->update(new NowPlayingTickMsg(0));

        self::assertSame($app, $same);
        self::assertNull($cmd);
    }

    public function testAStaleTickFromASupersededGenerationIsDropped(): void
    {
        // Regression (relocated from AlbumScreen): a leftover tick from a previous
        // heartbeat must NOT advance the position or arm a second heartbeat (which
        // would double playback speed + auto-advance early). Reproduced via a
        // pause/resume cycle, which supersedes the running chain.
        $cur = $this->startPlaying($this->audioApp());
        $staleEpoch = $this->epochOf($cur);
        [$cur] = $cur->update(new NowPlayingTickMsg($this->epochOf($cur))); // position 1, same generation

        [$paused] = $cur->update(new ToggleAudioMsg());   // bump epoch, pause
        [$resumed, $arm] = $paused->update(new ToggleAudioMsg()); // bump epoch, resume + new heartbeat
        self::assertNotNull($arm, 'resume arms a fresh heartbeat');
        self::assertNotSame($staleEpoch, $this->epochOf($resumed), 'the generation advanced');

        $beforePos = $this->positionOf($resumed);

        // The leftover tick from the original generation is ignored.
        [$afterStale, $staleCmd] = $resumed->update(new NowPlayingTickMsg($staleEpoch));
        self::assertSame($beforePos, $this->positionOf($afterStale), 'a stale tick does not advance the position');
        self::assertNull($staleCmd, 'a stale tick does not arm a second heartbeat');

        // The live generation's tick still advances exactly once (+1, not +2).
        [$afterLive] = $resumed->update(new NowPlayingTickMsg($this->epochOf($resumed)));
        self::assertSame($beforePos + 1, $this->positionOf($afterLive));
    }

    public function testReachingTheDurationAutoAdvancesToTheNextTrack(): void
    {
        // A 2-second track followed by another, so the tick reaches the duration fast.
        $album = Album::fromArray([
            'name' => 'Short',
            'tracks' => [
                ['id' => 't1', 'metadata' => ['title' => 'One', 'duration_secs' => 2]],
                ['id' => 't2', 'metadata' => ['title' => 'Two', 'duration_secs' => 5]],
            ],
        ]);
        // Two item fetches: the first track (on PlayTrack) then the second (on advance).
        $transport = (new FakeTransport())
            ->json(200, ['item' => ['id' => 't1', 'name' => 'One', 'type' => 'music', 'stream_url' => 'https://srv/s/t1']])
            ->json(200, ['item' => ['id' => 't2', 'name' => 'Two', 'type' => 'music', 'stream_url' => 'https://srv/s/t2']]);
        $cur = $this->startPlaying($this->audioApp($transport), $album, 0);
        $firstPlayer = $this->lastAudioPlayer;
        self::assertStringContainsString('▶ One', $cur->view());

        // Tick to 2s == duration → auto-advance fetch fires.
        [$cur] = $cur->update(new NowPlayingTickMsg($this->epochOf($cur))); // 1
        [$advancing, $advanceCmd] = $cur->update(new NowPlayingTickMsg($this->epochOf($cur))); // 2 == duration → advance
        $next = $this->runCmd($advanceCmd);
        self::assertInstanceOf(TrackResolvedMsg::class, $next, 'reaching the duration starts the next track');
        self::assertSame(1, $next->index);

        [$onTwo] = $advancing->update($next);
        self::assertNotNull($firstPlayer);
        self::assertSame(1, $firstPlayer->stopCalls, 'the previous player was stopped');
        self::assertStringContainsString('▶ Two', $onTwo->view());
        self::assertStringContainsString('0:00 / 0:05', $onTwo->view(), 'position resets on the new track');
    }

    public function testReachingTheDurationOnTheLastTrackStopsPlayback(): void
    {
        $album = Album::fromArray([
            'name' => 'Solo',
            'tracks' => [['id' => 't1', 'metadata' => ['title' => 'Only', 'duration_secs' => 2]]],
        ]);
        $transport = (new FakeTransport())->json(200, ['item' => ['id' => 't1', 'name' => 'Only', 'type' => 'music', 'stream_url' => 'https://srv/s/t1']]);
        $cur = $this->startPlaying($this->audioApp($transport), $album, 0);
        $player = $this->lastAudioPlayer;

        [$cur] = $cur->update(new NowPlayingTickMsg($this->epochOf($cur))); // 1
        [$stopped, $cmd] = $cur->update(new NowPlayingTickMsg($this->epochOf($cur))); // 2 == duration, no next → stop

        self::assertNull($cmd, 'no further tick once stopped');
        self::assertSame(1, $player?->stopCalls);
        // The now-playing bar is gone — there is no glyph left in the view.
        self::assertStringNotContainsString('▶', $stopped->view());
        self::assertStringNotContainsString('⏸', $stopped->view());
    }

    public function testAnUnknownDurationTrackNeverAutoAdvances(): void
    {
        $album = Album::fromArray([
            'name' => 'Live',
            'tracks' => [
                ['id' => 't1', 'metadata' => ['title' => 'Jam']], // no duration_secs
                ['id' => 't2', 'metadata' => ['title' => 'Next', 'duration_secs' => 3]],
            ],
        ]);
        $cur = $this->startPlaying($this->audioApp(), $album, 0);

        for ($i = 0; $i < 50; $i++) {
            [$cur, $cmd] = $cur->update(new NowPlayingTickMsg($this->epochOf($cur)));
            self::assertNotNull($cmd, 'an unknown-duration track keeps ticking');
        }

        self::assertStringContainsString('▶ Jam', $cur->view(), 'still on the first track');
        self::assertStringContainsString('0:50 / —', $cur->view(), 'unknown duration shows a dash');
    }

    public function testAudioSkipNextAndPrevious(): void
    {
        $transport = (new FakeTransport())
            ->json(200, ['item' => ['id' => 't1', 'name' => 'Come Together', 'type' => 'music', 'stream_url' => 'https://srv/s/t1']])
            ->json(200, ['item' => ['id' => 't2', 'name' => 'Something', 'type' => 'music', 'stream_url' => 'https://srv/s/t2']])
            ->json(200, ['item' => ['id' => 't1', 'name' => 'Come Together', 'type' => 'music', 'stream_url' => 'https://srv/s/t1']]);
        $cur = $this->startPlaying($this->audioApp($transport));
        self::assertStringContainsString('▶ Come Together', $cur->view());

        // n → next track.
        [$skipping, $cmd] = $cur->update(new AudioSkipMsg(1));
        $next = $this->runCmd($cmd);
        self::assertInstanceOf(TrackResolvedMsg::class, $next);
        self::assertSame(1, $next->index);
        [$onTwo] = $skipping->update($next);
        self::assertStringContainsString('▶ Something', $onTwo->view());

        // p → previous track.
        [$back, $backCmd] = $onTwo->update(new AudioSkipMsg(-1));
        $prev = $this->runCmd($backCmd);
        self::assertInstanceOf(TrackResolvedMsg::class, $prev);
        self::assertSame(0, $prev->index);
    }

    public function testAudioSkipPastTheEndsIsANoOp(): void
    {
        // Playing the (last) second track: skipping forward is a no-op.
        $cur = $this->startPlaying($this->audioApp(), $this->audioAlbum(), 1);
        self::assertStringContainsString('▶ Something', $cur->view());

        [$same, $cmd] = $cur->update(new AudioSkipMsg(1));
        self::assertSame($cur, $same, 'no next track to skip to');
        self::assertNull($cmd);

        // And from the first track, skipping backward is a no-op too.
        $first = $this->startPlaying($this->audioApp(), $this->audioAlbum(), 0);
        [$same2, $cmd2] = $first->update(new AudioSkipMsg(-1));
        self::assertSame($first, $same2);
        self::assertNull($cmd2);
    }

    public function testAudioSkipWithNothingPlayingIsANoOp(): void
    {
        $app = $this->audioApp();

        [$same, $cmd] = $app->update(new AudioSkipMsg(1));

        self::assertSame($app, $same);
        self::assertNull($cmd);
    }

    public function testStopAudioClearsTheSessionAndStopsThePlayer(): void
    {
        $playing = $this->startPlaying($this->audioApp());
        $player = $this->lastAudioPlayer;
        self::assertStringContainsString('▶ Come Together', $playing->view());

        [$stopped, $cmd] = $playing->update(new StopAudioMsg());

        self::assertNull($cmd);
        self::assertSame(1, $player?->stopCalls, 'stop tears the player down');
        self::assertStringNotContainsString('▶ Come Together', $stopped->view(), 'the bar is gone');
    }

    public function testAMissingStreamUrlSurfacesAToastAndDoesNotDisturbPlayback(): void
    {
        // Already playing the first track; a later failed start must not stop it.
        $transport = (new FakeTransport())
            ->json(200, $this->itemResponse(self::STREAM))      // first play OK
            ->json(200, $this->itemResponse(null));             // second play: no URL
        $playing = $this->startPlaying($this->audioApp($transport));
        $livePlayer = $this->lastAudioPlayer;

        // Try to play a track whose detail has no stream URL.
        [$app2, $cmd] = $playing->update(new PlayTrackMsg($this->audioAlbum(), 1));
        $failMsg = $this->runCmd($cmd);
        self::assertInstanceOf(ShowToastMsg::class, $failMsg);
        self::assertSame(ToastType::Error, $failMsg->type);
        self::assertStringContainsString('Could not play', $failMsg->message);

        // The original track is still playing (its player was never stopped).
        self::assertSame(0, $livePlayer?->stopCalls ?? -1, 'the live player was not stopped');
        self::assertStringContainsString('▶ Come Together', $app2->view());
    }

    public function testAFetchFailureSurfacesAToast(): void
    {
        $app = $this->audioApp((new FakeTransport())->fail(new \RuntimeException('network')));

        [, $cmd] = $app->update(new PlayTrackMsg($this->audioAlbum(), 0));

        $msg = $this->runCmd($cmd);
        self::assertInstanceOf(ShowToastMsg::class, $msg);
        self::assertStringContainsString('Could not play', $msg->message);
    }

    public function testAnAuthErrorBecomesSessionExpired(): void
    {
        $app = $this->audioApp((new FakeTransport())->json(401, ['error' => 'unauthorized']));

        [, $cmd] = $app->update(new PlayTrackMsg($this->audioAlbum(), 0));

        self::assertInstanceOf(SessionExpiredMsg::class, $this->runCmd($cmd));
    }

    public function testAFailedTrackSwitchLeavesTheHeartbeatGenerationAlive(): void
    {
        // [finding console-shell-031] The epoch bump must not happen before the
        // fetch: a switch that then FAILS used to leave the old session at a
        // superseded (dead) generation — a silent, un-advancing bar with no
        // heartbeat re-arm. With the bump deferred to resolve, the outgoing
        // heartbeat survives a failed switch untouched.
        $transport = (new FakeTransport())
            ->json(200, $this->itemResponse(self::STREAM)) // startPlaying's fetch
            ->fail(new \RuntimeException('network'));       // the switch's fetch

        $playing = $this->startPlaying($this->audioApp($transport));
        $epoch = $this->epochOf($playing);

        [$resolving, $cmd] = $playing->update(new PlayTrackMsg($this->audioAlbum(), 1));

        self::assertSame($epoch, $this->epochOf($resolving), 'a switch that is still fetching does not bump the epoch');
        $failMsg = $this->runCmd($cmd);
        self::assertInstanceOf(ShowToastMsg::class, $failMsg);
        self::assertStringContainsString('Could not play', $failMsg->message);

        // The original generation is NOT frozen: its tick still advances and re-arms.
        [$after, $arm] = $resolving->update(new NowPlayingTickMsg($this->epochOf($resolving)));

        self::assertNotNull($arm, 'the surviving heartbeat re-arms — it was never superseded');
        self::assertSame(1, $this->positionOf($after), 'the old track keeps advancing across the failed switch');
        self::assertStringContainsString('Come Together', $after->view(), 'the bar still shows the outgoing track');
    }

    public function testTheHeartbeatEpochBumpsExactlyOnceWhenTheNewTrackResolves(): void
    {
        // The other half of [finding console-shell-031]: on the SUCCESS path the
        // generation still advances exactly once (old + 1), at spawn — the
        // supersession the pre-bump did too early now happens where onTrackResolved
        // already performs it.
        $transport = (new FakeTransport())
            ->json(200, $this->itemResponse(self::STREAM)) // startPlaying's fetch
            ->json(200, $this->itemResponse(self::STREAM)); // the switch's fetch

        $playing = $this->startPlaying($this->audioApp($transport));
        $epoch = $this->epochOf($playing);

        [$resolving, $cmd] = $playing->update(new PlayTrackMsg($this->audioAlbum(), 1));
        $resolved = $this->runCmd($cmd);
        self::assertInstanceOf(TrackResolvedMsg::class, $resolved);

        [$spawned, $arm] = $resolving->update($resolved);

        self::assertSame($epoch + 1, $this->epochOf($spawned), 'the generation advances exactly once, at spawn');
        self::assertNotNull($arm, 'the new track arms its own heartbeat');
    }

    public function testPlayingATrackThenNavigatingAwayKeepsTheAudio(): void
    {
        // THE persist-across-navigation proof: play a track on top of a deeper
        // stack, then NavigateBack — the session (and the bar) survive the pop.
        $api = new ApiClient('https://srv', (new FakeTransport())->json(200, $this->itemResponse(self::STREAM)));
        $factory = function (string $url, ?int $startMs = null): FakeAudioPlayer {
            return $this->lastAudioPlayer = new FakeAudioPlayer($url);
        };
        $app = (new App(
            new Config(servers: [new ServerEntry(id: 's1', label: 'Server', url: 'https://srv')], activeServerId: 's1'),
            new AuthStore($api, TokenStore::default()),
            $api,
            new LibrariesStore($api),
            new MediaStore($api),
            new PosterLoader(Mosaic::halfBlock()),
            [
                ['route' => Route::Browse, 'screen' => new SpyTeardownScreen()],
                ['route' => Route::Album, 'screen' => new AlbumScreen($this->audioAlbum(), cols: 80, rows: 24)],
            ],
        ))->withAudioFactory($factory);

        $playing = $this->startPlaying($app);
        self::assertSame(2, $playing->stackDepth());
        self::assertStringContainsString('▶ Come Together', $playing->view());

        // Leave the album.
        [$back] = $playing->update(new NavigateBackMsg());

        self::assertSame(1, $back->stackDepth(), 'the album frame was popped');
        self::assertSame(Route::Browse, $back->route());
        self::assertSame(0, $this->lastAudioPlayer?->stopCalls, 'leaving the album does NOT stop the audio');
        self::assertStringContainsString('▶ Come Together', $back->view(), 'the now-playing bar persists on the screen beneath');
    }

    public function testCtrlCTearsDownTheActiveAudio(): void
    {
        $playing = $this->startPlaying($this->audioApp());
        $player = $this->lastAudioPlayer;

        [, $cmd] = $playing->update(new KeyMsg(KeyType::Char, 'c', ctrl: true));

        self::assertInstanceOf(QuitMsg::class, $cmd?->__invoke());
        self::assertSame(1, $player?->stopCalls, 'Ctrl-C stops the music (no leaked ffplay)');
    }

    public function testRequestQuitTearsDownTheActiveAudio(): void
    {
        $playing = $this->startPlaying($this->audioApp());
        $player = $this->lastAudioPlayer;

        [, $cmd] = $playing->update(new RequestQuitMsg());

        self::assertInstanceOf(QuitMsg::class, $cmd?->__invoke());
        self::assertSame(1, $player?->stopCalls, 'quitting stops the music');
    }

    public function testLogoutTearsDownAndClearsTheActiveAudio(): void
    {
        $playing = $this->startPlaying($this->audioApp());
        $player = $this->lastAudioPlayer;

        // Logging out ends the session: the App-owned audio must STOP (no leaked
        // ffplay/mpv) and be CLEARED (no now-playing bar stranded on the login screen).
        [$loggedOut] = $playing->update(new RequestLogoutMsg());

        self::assertSame(1, $player?->stopCalls, 'logout stops the music (no leaked ffplay)');
        self::assertNull($loggedOut->nowPlaying(), 'logout clears the now-playing session');
        self::assertSame(Route::Login, $loggedOut->route());
        self::assertStringNotContainsString('▶ Come Together', $loggedOut->view(), 'the now-playing bar is gone from the login screen');
    }

    public function testSessionExpiredTearsDownAndClearsTheActiveAudio(): void
    {
        $playing = $this->startPlaying($this->audioApp());
        $player = $this->lastAudioPlayer;

        // A bounce to login on session-expiry must also stop + clear the audio.
        [$expired] = $playing->update(new SessionExpiredMsg('expired'));

        self::assertSame(1, $player?->stopCalls, 'session-expiry stops the music');
        self::assertNull($expired->nowPlaying(), 'session-expiry clears the now-playing session');
        self::assertSame(Route::Login, $expired->route());
    }

    public function testLogoutTearsDownAndClearsAPlayingAudiobook(): void
    {
        $playing = $this->startAudiobook($this->audiobookApp());
        $player = $this->lastAbPlayer;

        [$loggedOut] = $playing->update(new RequestLogoutMsg());

        self::assertSame(1, $player?->stopCalls, 'logout stops the audiobook');
        self::assertNull($loggedOut->nowPlaying(), 'logout clears the audiobook session');
        // With the session cleared, a stray post-logout tick is inert — no progress
        // POST fires with the dropped token.
        [$same, $cmd] = $loggedOut->update(new AudiobookTickMsg(0));
        self::assertSame($loggedOut, $same);
        self::assertNull($cmd, 'no heartbeat survives logout');
    }

    public function testThePaletteGainsPauseAndStopActionsWhilePlaying(): void
    {
        $playing = $this->startPlaying($this->audioApp());

        [$open] = $playing->update($this->ctrlK());
        $labels = array_map(static fn ($a): string => $a->label, $open->palette()->actions());

        self::assertContains('Pause playback', $labels, 'a playing session adds a Pause action');
        self::assertContains('Stop playback', $labels);
    }

    public function testThePalettePauseActionBecomesResumeWhenPaused(): void
    {
        $playing = $this->startPlaying($this->audioApp());
        [$paused] = $playing->update(new ToggleAudioMsg());

        [$open] = $paused->update($this->ctrlK());
        $labels = array_map(static fn ($a): string => $a->label, $open->palette()->actions());

        self::assertContains('Resume playback', $labels);
        self::assertNotContains('Pause playback', $labels);
    }

    public function testThePaletteHasNoAudioActionsWhenNothingPlays(): void
    {
        [$open] = $this->audioApp()->update($this->ctrlK());

        $labels = array_map(static fn ($a): string => $a->label, $open->palette()->actions());
        self::assertNotContains('Pause playback', $labels);
        self::assertNotContains('Stop playback', $labels);
        self::assertNotContains('Resume playback', $labels);
    }

    public function testThePaletteGainsNextAndPrevTrackActionsWhileMusicPlays(): void
    {
        $playing = $this->startPlaying($this->audioApp());

        [$open] = $playing->update($this->ctrlK());
        $labels = array_map(static fn ($a): string => $a->label, $open->palette()->actions());

        self::assertContains('Next track', $labels, 'a playing music session adds a Next track action');
        self::assertContains('Previous track', $labels);
    }

    public function testThePaletteHasNoTrackActionsForAudiobooksOrWhenIdle(): void
    {
        // skipAudio is MUSIC-only (an audiobook seeks via PlayAudiobookMsg), so
        // the track actions must not promise a skip the seam would swallow.
        [$open] = $this->audioApp()->update($this->ctrlK());
        $labels = array_map(static fn ($a): string => $a->label, $open->palette()->actions());
        self::assertNotContains('Next track', $labels);
        self::assertNotContains('Previous track', $labels);

        $ab = $this->startAudiobook($this->audiobookApp());
        [$abOpen] = $ab->update($this->ctrlK());
        $abLabels = array_map(static fn ($a): string => $a->label, $abOpen->palette()->actions());
        self::assertNotContains('Next track', $abLabels, 'an audiobook session adds no track actions');
        self::assertNotContains('Previous track', $abLabels);
    }

    public function testThePaletteTrackActionsDriveTheSameSkipSeamAsTheAlbumKeys(): void
    {
        $playing = $this->startPlaying($this->audioApp());
        [$open] = $playing->update($this->ctrlK());

        // "next" narrows to the Next track action; Enter sends its message —
        // the same AudioSkipMsg(+1) the album screen's `n` key emits.
        $typed = $open;
        foreach (['n', 'e', 'x', 't'] as $rune) {
            [$typed] = $typed->update(new KeyMsg(KeyType::Char, $rune));
        }
        self::assertSame('Next track', $typed->palette()->selectedAction()?->label);

        [, $cmd] = $typed->update(new KeyMsg(KeyType::Enter));
        $msg = $this->runCmd($cmd);
        self::assertInstanceOf(AudioSkipMsg::class, $msg);
        self::assertSame(1, $msg->delta);

        // "prev" selects the Previous track action: AudioSkipMsg(-1), the `p` key's msg.
        $typed = $open;
        foreach (['p', 'r', 'e', 'v'] as $rune) {
            [$typed] = $typed->update(new KeyMsg(KeyType::Char, $rune));
        }
        self::assertSame('Previous track', $typed->palette()->selectedAction()?->label);

        [, $cmd] = $typed->update(new KeyMsg(KeyType::Enter));
        $msg = $this->runCmd($cmd);
        self::assertInstanceOf(AudioSkipMsg::class, $msg);
        self::assertSame(-1, $msg->delta);
    }

    /**
     * A liveness-aware player double for the backend-availability tests: it models
     * the REAL AudioPlayer contract — start() only yields a playing companion when
     * the box has a backend (ffplay/mpv), and pause() tears the subprocess down,
     * flipping isPlaying() false exactly like a mid-life companion death. Deliberately
     * not FakeAudioPlayer: that double reports alive after a failed start (the very
     * theater this step kills) and the death seam needs honest isPlaying() flips.
     */
    private bool $audioSpawnOk = true;
    /** @var (AudioPlayer&object{startCalls: int, stopCalls: int})|null */
    private $livenessPlayer = null;

    /**
     * An App like audioApp(), but wired to the liveness-aware double (both the
     * music and the audiobook suites run on it — the progress store is App-owned).
     */
    private function livenessApp(?FakeTransport $transport = null, bool $spawnOk = true): App
    {
        $this->audioSpawnOk = $spawnOk;
        $transport ??= (new FakeTransport())->json(200, $this->itemResponse(self::STREAM));
        $api = new ApiClient('https://srv', $transport);
        $factory = function (string $url, ?int $startMs = null): AudioPlayer {
            $this->audioUrls[] = $url;

            return $this->livenessPlayer = new class ($url, $this->audioSpawnOk) extends AudioPlayer {
                public int $startCalls = 0;
                public int $stopCalls = 0;
                private bool $playing = false;

                public function __construct(string $url, private readonly bool $spawnSucceeds)
                {
                    parent::__construct($url);
                }

                public function start(): void
                {
                    $this->startCalls++;
                    $this->playing = $this->playing || $this->spawnSucceeds;
                }

                public function stop(): void
                {
                    $this->stopCalls++;
                    $this->playing = false;
                }

                public function pause(): void
                {
                    // The real pause() TERMINATES the subprocess (proc_get_status
                    // goes false) — a mid-life companion death presents as exactly
                    // this isPlaying() flip, so pause() is the honest kill seam.
                    $this->playing = false;
                }

                public function resume(): void
                {
                    $this->playing = $this->spawnSucceeds;
                }

                public function isPlaying(): bool
                {
                    return $this->playing;
                }
            };
        };

        $app = new App(
            new Config(servers: [new ServerEntry(id: 's1', label: 'Server', url: 'https://srv')], activeServerId: 's1'),
            $this->loggedInAuthStore(),
            $api,
            new LibrariesStore($api),
            new MediaStore($api),
            new PosterLoader(Mosaic::halfBlock()),
            [['route' => Route::Browse, 'screen' => new SpyTeardownScreen()]],
        );

        return $app->withAudioFactory($factory);
    }

    public function testStartingWithoutAnAudioBackendSurfacesALocalizedErrorAndNoPlayhead(): void
    {
        // [S-playback-32 / phlix-console-playback-009] A box with neither ffplay
        // nor mpv: the real AudioPlayer::start() marks itself started ANYWAY, so
        // the App must gate on isPlaying() — never hasStarted() — before showing
        // a playhead that could only ever lie.
        $app = $this->livenessApp(spawnOk: false);

        [$resolving, $cmd] = $app->update(new PlayTrackMsg($this->audioAlbum(), 0));
        $resolved = $this->runCmd($cmd);
        self::assertInstanceOf(TrackResolvedMsg::class, $resolved);

        [$after, $toastCmd] = $resolving->update($resolved);

        self::assertNotNull($this->livenessPlayer);
        self::assertSame(1, $this->livenessPlayer->startCalls, 'a start was attempted');
        self::assertSame(1, $this->livenessPlayer->stopCalls, 'the never-spawned companion was reaped');
        self::assertNull($after->nowPlaying(), 'no fake playhead session survives');
        $toast = $this->runCmd($toastCmd);
        self::assertInstanceOf(ShowToastMsg::class, $toast);
        self::assertSame(ToastType::Error, $toast->type);
        self::assertSame(Lang::t('audio.no_backend'), $toast->message, 'the refusal is localized');
        self::assertStringNotContainsString('▶ Come Together', $after->view(), 'the now-playing bar never appears');
    }

    public function testAMidLifeCompanionDeathFreezesThePlayheadAndSurfacesALocalizedError(): void
    {
        // [S-playback-32 / phlix-console-playback-040] The companion can exit
        // moments after a successful spawn. The heartbeat must notice via
        // isPlaying(), freeze the clock at the LAST alive position, reap the
        // zombie and tell the user — no silently advancing playhead.
        $playing = $this->startPlaying($this->livenessApp());
        $player = $this->livenessPlayer;
        self::assertNotNull($player);

        [$cur] = $playing->update(new NowPlayingTickMsg($this->epochOf($playing)));
        self::assertSame(1, $this->positionOf($cur), 'alive ticks still advance');

        $player->pause(); // the companion dies mid-life: isPlaying() goes false

        [$frozen, $cmd] = $cur->update(new NowPlayingTickMsg($this->epochOf($cur)));

        self::assertSame(1, $this->positionOf($frozen), 'the playhead froze at the last alive position');
        self::assertStringContainsString('0:01 / 4:19', $frozen->view(), 'the bar stays, frozen');
        self::assertSame(1, $player->stopCalls, 'the dead companion is reaped');
        self::assertInstanceOf(MusicSession::class, $frozen->nowPlaying(), 'the session survives frozen, resumable');
        $toast = $this->runCmd($cmd);
        self::assertInstanceOf(ShowToastMsg::class, $toast);
        self::assertSame(ToastType::Error, $toast->type);
        self::assertSame(Lang::t('audio.died'), $toast->message, 'the death is surfaced, not swallowed');
    }

    /** The active session's epoch (read off the now-playing bar via the App view is fragile, so go through a tick probe). */
    private function epochOf(App $app): int
    {
        return $app->nowPlaying()?->epoch() ?? 0;
    }

    private function positionOf(App $app): int
    {
        $session = $app->nowPlaying();

        return $session instanceof MusicSession ? $session->positionSecs() : 0;
    }

    // ---- audiobook audio (App-owned session) ---------------------------
    //
    // The audiobook audio MOVED from AudiobookDetailScreen to the App (T3b), so an
    // audiobook persists across navigation, shown by the same NowPlayingBar.
    // These tests are the relocated audiobook audio suite, driven with a recording
    // FakeAudioPlayer factory (capturing [url, startMs]) over a FakeTransport
    // serving /audiobooks/{id}/progress for the throttled progress POSTs. Play is
    // SYNCHRONOUS — the stream URL rides on the PlayAudiobookMsg (no fetch).

    private const AB_STREAM = 'https://srv/api/v1/audiobooks/ab1/stream?sig=s';

    /** The most recent fake audio player the App's factory produced (audiobook suite). */
    private ?FakeAudioPlayer $lastAbPlayer = null;
    /** Every [url, startMs] the App's audio factory was handed (audiobook suite). @var list<array{0:string,1:?int}> */
    private array $abPlays = [];

    private function audiobook(array $overrides = []): Audiobook
    {
        return Audiobook::fromArray(array_merge([
            'id' => 'ab1',
            'title' => 'Dune',
            'author' => 'Frank Herbert',
            'narrator' => 'Scott Brick',
            'duration_ms' => 75_600_000, // 21:00:00
            'stream_url' => self::AB_STREAM,
        ], $overrides));
    }

    /** Two chapters: [0, 3_600_000) "Beginnings", [3_600_000, 7_200_000) "The Spice". @return list<AudiobookChapter> */
    private function audiobookChapters(): array
    {
        return [
            AudiobookChapter::fromArray(['index' => 0, 'title' => 'Beginnings', 'start_ms' => 0, 'end_ms' => 3_600_000, 'duration_ms' => 3_600_000], 0),
            AudiobookChapter::fromArray(['index' => 1, 'title' => 'The Spice', 'start_ms' => 3_600_000, 'end_ms' => 7_200_000, 'duration_ms' => 3_600_000], 1),
        ];
    }

    /**
     * An App over a single Browse-like frame wired to a recording audio factory.
     * The transport (defaulting to one empty progress response) serves the
     * fire-and-forget progress POSTs the App's AudiobooksStore makes.
     */
    private function audiobookApp(?FakeTransport $transport = null): App
    {
        $transport ??= (new FakeTransport())->json(200, ['progress' => []]);
        $api = new ApiClient('https://srv', $transport);
        $factory = function (string $url, ?int $startMs = null): FakeAudioPlayer {
            $this->abPlays[] = [$url, $startMs];

            return $this->lastAbPlayer = new FakeAudioPlayer($url);
        };

        $app = new App(
            new Config(servers: [new ServerEntry(id: 's1', label: 'Server', url: 'https://srv')], activeServerId: 's1'),
            $this->loggedInAuthStore(),
            $api,
            new LibrariesStore($api),
            new MediaStore($api),
            new PosterLoader(Mosaic::halfBlock()),
            [['route' => Route::Browse, 'screen' => new SpyTeardownScreen()]],
        );

        return $app->withAudioFactory($factory);
    }

    /** Play an audiobook (synchronous) at $startMs and return the now-playing App. */
    private function startAudiobook(App $app, ?Audiobook $book = null, ?array $chapters = null, int $startMs = 0): App
    {
        [$playing, $tick] = $app->update(new PlayAudiobookMsg($book ?? $this->audiobook(), $chapters ?? $this->audiobookChapters(), $startMs));
        self::assertNotNull($tick, 'playing arms the audiobook heartbeat');

        return $playing;
    }

    private function abEpochOf(App $app): int
    {
        return $app->nowPlaying()?->epoch() ?? 0;
    }

    private function abPositionOf(App $app): int
    {
        $session = $app->nowPlaying();

        return $session instanceof AudiobookSession ? $session->positionMs() : -1;
    }

    public function testPlayAudiobookSpawnsThePlayerAtStartMsSynchronouslyAndShowsTheBar(): void
    {
        $app = $this->audiobookApp();

        // Play the second chapter (starts at 1h) → synchronous spawn at 3_600_000ms.
        [$playing, $tick] = $app->update(new PlayAudiobookMsg($this->audiobook(), $this->audiobookChapters(), 3_600_000));

        self::assertCount(1, $this->abPlays, 'the factory was called immediately (no fetch)');
        self::assertSame(self::AB_STREAM, $this->abPlays[0][0], 'the signed absolute URL is used verbatim');
        self::assertSame(3_600_000, $this->abPlays[0][1], 'the player seeks to the chapter start');
        self::assertNotNull($this->lastAbPlayer);
        self::assertSame(1, $this->lastAbPlayer->startCalls, 'the player was started');

        // The heartbeat armed is the DEDICATED audiobook tick.
        self::assertNotNull($tick);
        $request = $tick();
        self::assertInstanceOf(\SugarCraft\Core\TickRequest::class, $request);
        self::assertInstanceOf(AudiobookTickMsg::class, ($request->produce)());

        // The now-playing bar shows the current chapter + the ms clock.
        $view = $playing->view();
        self::assertStringContainsString('▶ The Spice', $view);
        self::assertStringContainsString('1:00:00 / 21:00:00', $view);
        self::assertInstanceOf(AudiobookSession::class, $playing->nowPlaying());
    }

    public function testPlayAudiobookFromZeroOnAChapterlessBook(): void
    {
        $app = $this->audiobookApp();

        [$playing] = $app->update(new PlayAudiobookMsg($this->audiobook(), [], 0));

        self::assertCount(1, $this->abPlays);
        self::assertSame(0, $this->abPlays[0][1], 'from the very start');
        // The bar falls back to the audiobook title (no chapters).
        self::assertStringContainsString('▶ Dune', $playing->view());
    }

    public function testARelativeAudiobookStreamUrlIsResolvedAgainstTheBase(): void
    {
        $app = $this->audiobookApp();

        $app->update(new PlayAudiobookMsg($this->audiobook(['stream_url' => '/api/v1/audiobooks/ab1/stream?sig=x']), $this->audiobookChapters(), 0));

        self::assertSame('https://srv/api/v1/audiobooks/ab1/stream?sig=x', $this->abPlays[0][0]);
    }

    public function testAMissingAudiobookStreamUrlSurfacesAToastAndPlaysNothing(): void
    {
        $app = $this->audiobookApp();

        [$after, $cmd] = $app->update(new PlayAudiobookMsg($this->audiobook(['stream_url' => null]), $this->audiobookChapters(), 0));

        $toast = $cmd?->__invoke();
        self::assertInstanceOf(ShowToastMsg::class, $toast);
        self::assertSame(ToastType::Error, $toast->type);
        self::assertStringContainsString('Could not play', $toast->message);
        self::assertNull($after->nowPlaying(), 'nothing starts playing');
        self::assertCount(0, $this->abPlays, 'the factory is never called');
    }

    public function testToggleAudioPausesAndResumesAnAudiobookReArmingTheAudiobookTick(): void
    {
        $transport = (new FakeTransport())->json(200, ['progress' => []]); // the pause-save POST
        $playing = $this->startAudiobook($this->audiobookApp($transport));
        self::assertStringContainsString('▶ Beginnings', $playing->view());

        // Pause: glyph flips, the player is paused, the heartbeat stops, AND the
        // current position is persisted (so a pause-then-quit resumes exactly here).
        [$paused, $pauseCmd] = $playing->update(new ToggleAudioMsg());
        self::assertSame(1, $this->lastAbPlayer?->pauseCalls);
        self::assertStringContainsString('⏸ Beginnings', $paused->view());
        self::assertNotNull($pauseCmd, 'pausing an audiobook persists its position (fire-and-forget save)');
        $this->runCmd($pauseCmd);
        self::assertSame(1, $transport->requestCount(), 'pause saves progress');
        self::assertStringEndsWith('/api/v1/audiobooks/ab1/progress', $transport->requestAt(0)['url']);

        // Resume: the player resumes and a fresh AUDIOBOOK heartbeat re-arms (no save).
        [$resumed, $resumeCmd] = $paused->update(new ToggleAudioMsg());
        self::assertSame(1, $transport->requestCount(), 'resuming does not POST again');
        self::assertSame(1, $this->lastAbPlayer?->resumeCalls);
        self::assertNotNull($resumeCmd, 'resuming re-arms the heartbeat');
        $request = $resumeCmd();
        self::assertInstanceOf(AudiobookTickMsg::class, ($request->produce)(), 'resume re-arms the AUDIOBOOK tick, not the music one');
        self::assertStringContainsString('▶ Beginnings', $resumed->view());
    }

    public function testAudiobookTickAdvancesThePositionByOneSecond(): void
    {
        $cur = $this->startAudiobook($this->audiobookApp());
        for ($i = 0; $i < 5; $i++) {
            [$cur, $cmd] = $cur->update(new AudiobookTickMsg($this->abEpochOf($cur)));
            self::assertNotNull($cmd, 'each playing tick re-arms the next');
        }

        self::assertSame(5000, $this->abPositionOf($cur), 'five 1-second ticks = 5000ms');
        self::assertStringContainsString('0:05 / 21:00:00', $cur->view(), 'position renders as a clock');
    }

    public function testAnAudiobookTickWhilePausedIsInert(): void
    {
        $playing = $this->startAudiobook($this->audiobookApp());
        [$paused] = $playing->update(new ToggleAudioMsg());

        [$same, $cmd] = $paused->update(new AudiobookTickMsg($this->abEpochOf($paused)));

        self::assertNull($cmd, 'no re-arm while paused');
        self::assertSame(0, $this->abPositionOf($same), 'the position did not advance');
    }

    public function testAnAudiobookTickWithNothingPlayingIsANoOp(): void
    {
        $app = $this->audiobookApp();

        [$same, $cmd] = $app->update(new AudiobookTickMsg(0));

        self::assertSame($app, $same);
        self::assertNull($cmd);
    }

    public function testAStaleAudiobookTickFromASupersededGenerationIsDropped(): void
    {
        // Regression (relocated from AudiobookDetailScreen): a leftover tick from a
        // previous heartbeat must NOT advance the position or arm a second one.
        $cur = $this->startAudiobook($this->audiobookApp());
        $staleEpoch = $this->abEpochOf($cur);
        [$cur] = $cur->update(new AudiobookTickMsg($this->abEpochOf($cur))); // +1000ms, same generation

        [$paused] = $cur->update(new ToggleAudioMsg());          // bump epoch, pause
        [$resumed, $arm] = $paused->update(new ToggleAudioMsg()); // bump epoch, resume + new heartbeat
        self::assertNotNull($arm, 'resume arms a fresh heartbeat');
        self::assertNotSame($staleEpoch, $this->abEpochOf($resumed), 'the generation advanced');

        $beforePos = $this->abPositionOf($resumed);

        // The leftover tick from the original generation is ignored.
        [$afterStale, $staleCmd] = $resumed->update(new AudiobookTickMsg($staleEpoch));
        self::assertSame($beforePos, $this->abPositionOf($afterStale), 'a stale tick does not advance');
        self::assertNull($staleCmd, 'a stale tick does not arm a second heartbeat');

        // The live generation's tick still advances exactly once (+1000ms, not +2000).
        [$afterLive] = $resumed->update(new AudiobookTickMsg($this->abEpochOf($resumed)));
        self::assertSame($beforePos + 1000, $this->abPositionOf($afterLive));
    }

    public function testEveryTenTicksPostsAThrottledProgressSave(): void
    {
        $transport = (new FakeTransport())->json(200, ['progress' => []]); // the throttled save POST
        $cur = $this->startAudiobook($this->audiobookApp($transport));

        // Nine ticks: no save yet (each re-arms only).
        for ($i = 0; $i < 9; $i++) {
            [$cur, $cmd] = $cur->update(new AudiobookTickMsg($this->abEpochOf($cur)));
            self::assertNotNull($cmd);
            self::assertSame(0, $transport->requestCount(), 'no save before the 10th tick');
        }

        // The 10th tick's Cmd is a batch (tick + report) → it POSTs the save.
        [$cur, $tenth] = $cur->update(new AudiobookTickMsg($this->abEpochOf($cur)));
        self::assertSame(10_000, $this->abPositionOf($cur));
        $this->drainBatchCmds($tenth);

        self::assertSame(1, $transport->requestCount(), 'the 10th tick saves progress');
        $post = $transport->requestAt(0);
        self::assertSame('POST', $post['method']);
        self::assertStringEndsWith('/api/v1/audiobooks/ab1/progress', $post['url']);
        $body = json_decode($post['body'], true);
        self::assertSame(10_000, $body['position_ms']);
        self::assertSame(0, $body['current_chapter_index'], '10s in → still chapter 0');
        self::assertSame([], $body['completed_chapters'], 'no chapter finished yet');
        self::assertEqualsWithDelta(10_000 / 75_600_000 * 100, $body['percent_complete'], 0.0001);
    }

    public function testReachingTheDurationStopsAndFiresAFinalReport(): void
    {
        // A tiny audiobook (2-second duration) so the tick reaches the end fast.
        $transport = (new FakeTransport())->json(200, ['progress' => []]); // the final save POST
        $book = $this->audiobook(['duration_ms' => 2000]);
        $chapters = [AudiobookChapter::fromArray(['index' => 0, 'title' => 'Only', 'start_ms' => 0, 'end_ms' => 2000, 'duration_ms' => 2000], 0)];
        $cur = $this->startAudiobook($this->audiobookApp($transport), $book, $chapters, 0);
        $player = $this->lastAbPlayer;

        [$cur, $cmd1] = $cur->update(new AudiobookTickMsg($this->abEpochOf($cur))); // 1000ms
        self::assertNotNull($cmd1);
        [$finished, $finalCmd] = $cur->update(new AudiobookTickMsg($this->abEpochOf($cur))); // 2000ms == duration → finish

        self::assertNull($finished->nowPlaying(), 'the session is cleared at the end');
        self::assertSame(1, $player?->stopCalls, 'the player is stopped');
        self::assertInstanceOf(\Closure::class, $finalCmd, 'a final report fires');
        $this->runCmd($finalCmd);

        $post = $transport->requestAt(0);
        self::assertSame('POST', $post['method']);
        $body = json_decode($post['body'], true);
        self::assertSame(2000, $body['position_ms']);
        self::assertEqualsWithDelta(100.0, $body['percent_complete'], 0.0001, 'a finished book reports ~100%');
        self::assertSame([0], $body['completed_chapters'], 'the only chapter is complete');

        // The bar is gone.
        self::assertStringNotContainsString('▶', $finished->view());
        self::assertStringNotContainsString('⏸', $finished->view());
    }

    public function testResumePlaysAnAudiobookFromASavedPosition(): void
    {
        // A PlayAudiobookMsg at the saved resume position (what the `r` key emits).
        $app = $this->audiobookApp();

        [$playing] = $app->update(new PlayAudiobookMsg($this->audiobook(), $this->audiobookChapters(), 5_400_000));

        self::assertSame(5_400_000, $this->abPlays[0][1], 'resume seeks to the saved position');
        self::assertSame(5_400_000, $this->abPositionOf($playing));
        self::assertStringContainsString('1:30:00 /', $playing->view());
    }

    public function testStopAudioClearsAnAudiobookSessionAndStopsThePlayer(): void
    {
        // The stop arm persists too, exactly like the pause arm already did
        // [review console__playback 067]: the position at stop was the one the
        // throttle had not necessarily reported, and it used to die with the bar.
        $transport = (new FakeTransport())->json(200, ['progress' => []]);
        $playing = $this->startAudiobook($this->audiobookApp($transport));
        $player = $this->lastAbPlayer;
        self::assertStringContainsString('▶ Beginnings', $playing->view());

        [$stopped, $cmd] = $playing->update(new StopAudioMsg());

        self::assertNotNull($cmd, 'the stop arm returns the position save like the pause arm does');
        $this->runCmd($cmd);
        self::assertSame(1, $transport->requestCount(), 'the save POST landed');
        self::assertStringContainsString('/api/v1/audiobooks/ab1/progress', $transport->lastRequest()['url']);
        self::assertSame(1, $player?->stopCalls, 'stop tears the player down');
        self::assertNull($stopped->nowPlaying(), 'the session is cleared');
        self::assertStringNotContainsString('▶ Beginnings', $stopped->view(), 'the bar is gone');
    }

    public function testPlayingAnAudiobookThenNavigatingAwayKeepsTheSession(): void
    {
        // THE persist-across-navigation proof for audiobooks: play on top of a
        // deeper stack (Browse → AudiobookDetail), then NavigateBack — the session
        // (and the bar) survive the pop, and nothing is torn down.
        $api = new ApiClient('https://srv', (new FakeTransport())->json(200, ['progress' => []]));
        $factory = function (string $url, ?int $startMs = null): FakeAudioPlayer {
            return $this->lastAbPlayer = new FakeAudioPlayer($url);
        };
        $app = (new App(
            new Config(servers: [new ServerEntry(id: 's1', label: 'Server', url: 'https://srv')], activeServerId: 's1'),
            new AuthStore($api, TokenStore::default()),
            $api,
            new LibrariesStore($api),
            new MediaStore($api),
            new PosterLoader(Mosaic::halfBlock()),
            [
                ['route' => Route::Browse, 'screen' => new SpyTeardownScreen()],
                ['route' => Route::AudiobookDetail, 'screen' => new AudiobookDetailScreen(new AudiobooksStore($api), 'ab1', 'Dune', cols: 80, rows: 24)],
            ],
        ))->withAudioFactory($factory);

        $playing = $this->startAudiobook($app);
        self::assertSame(2, $playing->stackDepth());
        self::assertStringContainsString('▶ Beginnings', $playing->view());

        // Leave the audiobook detail.
        [$back] = $playing->update(new NavigateBackMsg());

        self::assertSame(1, $back->stackDepth(), 'the audiobook detail frame was popped');
        self::assertSame(Route::Browse, $back->route());
        self::assertSame(0, $this->lastAbPlayer?->stopCalls, 'leaving does NOT stop the audiobook');
        self::assertStringContainsString('▶ Beginnings', $back->view(), 'the now-playing bar persists on the screen beneath');
    }

    public function testCtrlCTearsDownTheActiveAudiobook(): void
    {
        $playing = $this->startAudiobook($this->audiobookApp());
        $player = $this->lastAbPlayer;

        [, $cmd] = $playing->update(new KeyMsg(KeyType::Char, 'c', ctrl: true));

        self::assertInstanceOf(QuitMsg::class, $cmd?->__invoke());
        self::assertSame(1, $player?->stopCalls, 'Ctrl-C stops the audiobook (no leaked ffplay)');
    }

    public function testRequestQuitTearsDownTheActiveAudiobook(): void
    {
        $playing = $this->startAudiobook($this->audiobookApp());
        $player = $this->lastAbPlayer;

        [, $cmd] = $playing->update(new RequestQuitMsg());

        self::assertInstanceOf(QuitMsg::class, $cmd?->__invoke());
        self::assertSame(1, $player?->stopCalls, 'quitting stops the audiobook');
    }

    public function testAMusicTickIsIgnoredByAnAudiobookSession(): void
    {
        // The two tick kinds never cross-fire: a NowPlayingTickMsg must not advance
        // (or disturb) an active audiobook session.
        $playing = $this->startAudiobook($this->audiobookApp());

        [$same, $cmd] = $playing->update(new NowPlayingTickMsg($this->abEpochOf($playing)));

        self::assertNull($cmd, 'a music tick arms nothing on an audiobook');
        self::assertSame(0, $this->abPositionOf($same), 'the audiobook position is untouched');
    }

    public function testAnAudiobookTickIsIgnoredByAMusicSession(): void
    {
        // The mirror: an AudiobookTickMsg must not advance an active music session.
        $playing = $this->startPlaying($this->audioApp());

        [$same, $cmd] = $playing->update(new AudiobookTickMsg($this->epochOf($playing)));

        self::assertNull($cmd, 'an audiobook tick arms nothing on a music session');
        self::assertSame(0, $this->positionOf($same), 'the music position is untouched');
    }

    public function testThePaletteGainsPauseAndStopWhileAnAudiobookPlays(): void
    {
        $playing = $this->startAudiobook($this->audiobookApp());

        [$open] = $playing->update($this->ctrlK());
        $labels = array_map(static fn ($a): string => $a->label, $open->palette()->actions());

        self::assertContains('Pause playback', $labels, 'a playing audiobook adds a Pause action');
        self::assertContains('Stop playback', $labels);
    }

    public function testPlayAudiobookWithoutAnAudioBackendSurfacesALocalizedErrorAndSavesNothing(): void
    {
        // [S-playback-32 / phlix-console-playback-009] The audiobook path shares
        // the law: a never-spawned companion must NOT grow a playhead or POST
        // progress — the failure is a localized toast and nothing else.
        $transport = (new FakeTransport())->json(200, ['progress' => []]);
        $app = $this->livenessApp($transport, spawnOk: false);

        [$after, $cmd] = $app->update(new PlayAudiobookMsg($this->audiobook(), $this->audiobookChapters(), 0));

        self::assertNotNull($this->livenessPlayer);
        self::assertSame(1, $this->livenessPlayer->startCalls, 'a start was attempted');
        self::assertSame(1, $this->livenessPlayer->stopCalls, 'the never-spawned companion was reaped');
        self::assertNull($after->nowPlaying(), 'no frozen-forever audiobook bar');
        $toast = $this->runCmd($cmd);
        self::assertInstanceOf(ShowToastMsg::class, $toast);
        self::assertSame(ToastType::Error, $toast->type);
        self::assertSame(Lang::t('audio.no_backend'), $toast->message);
        self::assertSame(0, $transport->requestCount(), 'a backend refusal never POSTs progress');
    }

    public function testAudiobookCompanionDeathNeverPostsAResumePositionPastTheDeathPoint(): void
    {
        // [S-playback-32 / phlix-console-playback-040] The dangerous half: the
        // throttled save would POST a position the audio never actually reached,
        // stranding the next resume ahead of what was heard. The heartbeat must
        // freeze at the death point and NEVER save past it.
        $transport = (new FakeTransport())->json(200, ['progress' => []]); // a wrong resume POST would land here
        $cur = $this->startAudiobook($this->livenessApp($transport));
        $player = $this->livenessPlayer;
        self::assertNotNull($player);

        // Nine alive seconds (still under the 10-tick save throttle).
        for ($i = 0; $i < 9; $i++) {
            [$cur, $cmd] = $cur->update(new AudiobookTickMsg($this->abEpochOf($cur)));
            self::assertNotNull($cmd);
        }

        $player->pause(); // the companion dies at 9s

        [$frozen, $cmd] = $cur->update(new AudiobookTickMsg($this->abEpochOf($cur))); // the would-be 10th tick

        self::assertSame(9000, $this->abPositionOf($frozen), 'the clock froze at the death point');
        self::assertSame(0, $transport->requestCount(), 'no resume position past the death point is ever POSTed');
        self::assertSame(1, $player->stopCalls, 'the dead companion is reaped');
        self::assertInstanceOf(AudiobookSession::class, $frozen->nowPlaying(), 'the bar stays frozen for a resume');
        $toast = $this->runCmd($cmd);
        self::assertInstanceOf(ShowToastMsg::class, $toast);
        self::assertSame(ToastType::Error, $toast->type);
        self::assertSame(Lang::t('audio.died'), $toast->message);
    }

    public function testPlayAudiobookHandsTheSessionTheAppOwnedExitNoticeCell(): void
    {
        // [owner item 72, step S-screens-022 fix r1] The AudiobookSession
        // constructor documents $childExitSeam as the shared notice cell the
        // vendor's $onExit is wired to, but this construction site omitted the
        // argument, so the session minted a PRIVATE cell the App could never
        // reach and the exit notice only ever settled through childExitCode()'s
        // fallback observation. Pin the hand-off shape at the site that owns
        // the companion: the cell is minted HERE and passed in.
        $app = file_get_contents(dirname(__DIR__) . '/src/App.php');
        self::assertIsString($app);
        $start = strpos($app, 'private function playAudiobook');
        self::assertIsInt($start, 'the session is still built at the playAudiobook site');
        $end = strpos($app, "\n    }", $start);
        self::assertIsInt($end);
        $site = substr($app, $start, $end - $start);

        self::assertStringContainsString('AudiobookSession::freshChildExitSeam()', $site, 'the App mints the notice cell it owns');
        self::assertStringContainsString('childExitSeam: $childExitSeam,', $site, 'the minted cell is handed to the session');
        self::assertLessThan(
            strpos($site, 'new AudiobookSession('),
            strpos($site, 'AudiobookSession::freshChildExitSeam()'),
            'the cell exists before the session is built from it',
        );
    }

    // ---- metrics / HUD overlay -----------------------------------------

    /**
     * A now-playing music App over a REAL, full-height BrowseScreen (not the
     * empty teardown spy) so the HUD (top-left) and the now-playing bar (bottom
     * row) occupy different rows — proving they coexist on a normal terminal.
     */
    private function playingMusicApp(): App
    {
        $transport = (new FakeTransport())->json(200, $this->itemResponse(self::STREAM));
        $api = new ApiClient('https://srv', $transport);
        $factory = function (string $url, ?int $startMs = null): FakeAudioPlayer {
            return $this->lastAudioPlayer = new FakeAudioPlayer($url);
        };
        $browse = new BrowseScreen(
            AuthUser::fromArray(['id' => 'u1', 'username' => 'joe']),
            new LibrariesStore($api),
            new MediaStore($api),
            new FavoritesStore($api),
            new PosterLoader(Mosaic::halfBlock()),
            'https://srv',
            cols: 80,
            rows: 24,
        );
        $app = new App(
            new Config(servers: [new ServerEntry(id: 's1', label: 'Server', url: 'https://srv')], activeServerId: 's1'),
            new AuthStore($api, TokenStore::default()),
            $api,
            new LibrariesStore($api),
            new MediaStore($api),
            new PosterLoader(Mosaic::halfBlock()),
            [['route' => Route::Browse, 'screen' => $browse]],
        );

        // [S-screens-063] the browse home is a Loadable shimmer host while its
        // libraries are in flight; this fixture wants a settled base so
        // PlayTrack's cmd arrives bare rather than batched with a tick.
        return $this->startPlaying($this->settleBrowse($app)->withAudioFactory($factory));
    }

    public function testToggleMetricsFlipsTheVisibilityFlagAndShowsTheHud(): void
    {
        $app = $this->browsing();
        // Hidden by default: none of the HUD labels appear.
        self::assertStringNotContainsString('Mem', $app->view());

        [$on] = $app->update(new ToggleMetricsMsg());

        self::assertNotSame($app, $on, 'toggling returns a new App copy');
        $view = $on->view();
        self::assertStringContainsString('Mem', $view, 'the HUD shows the memory metric');
        self::assertStringContainsString('Route', $view);
        self::assertStringContainsString('Theme', $view);
        self::assertStringContainsString('Audio', $view);
        // The route name of the top (Browse) frame is shown.
        self::assertStringContainsString('Browse', $view);
    }

    public function testToggleMetricsOffHidesTheHudAgain(): void
    {
        [$on] = $this->browsing()->update(new ToggleMetricsMsg());
        self::assertStringContainsString('Mem', $on->view());

        [$off] = $on->update(new ToggleMetricsMsg());

        self::assertStringNotContainsString('Mem', $off->view(), 'a second toggle hides the HUD');
        self::assertStringNotContainsString('Theme  Nocturne', $off->view());
    }

    public function testThePaletteActionLabelFlipsShowHideAndEmitsToggleMetrics(): void
    {
        // Hidden → the palette offers "Show metrics".
        [$open] = $this->browsing()->update($this->ctrlK());
        $labels = array_map(static fn ($a): string => $a->label, $open->palette()->actions());
        self::assertContains('Show metrics', $labels);
        self::assertNotContains('Hide metrics', $labels);

        // Visible → the palette offers "Hide metrics".
        [$shown] = $this->browsing()->update(new ToggleMetricsMsg());
        [$openShown] = $shown->update($this->ctrlK());
        $shownLabels = array_map(static fn ($a): string => $a->label, $openShown->palette()->actions());
        self::assertContains('Hide metrics', $shownLabels);
        self::assertNotContains('Show metrics', $shownLabels);
    }

    public function testThePaletteMetricsActionDispatchesToggleMetrics(): void
    {
        [$open] = $this->browsing()->update($this->ctrlK());
        // Rank the "Show metrics" action, then select it.
        $typed = $open;
        foreach (['s', 'h', 'o', 'w', ' ', 'm', 'e', 't'] as $rune) {
            [$typed] = $typed->update($rune === ' ' ? new KeyMsg(KeyType::Space) : new KeyMsg(KeyType::Char, $rune));
        }
        self::assertSame('Show metrics', $typed->palette()->selectedAction()?->label);

        [, $cmd] = $typed->update(new KeyMsg(KeyType::Enter));

        self::assertInstanceOf(ToggleMetricsMsg::class, $this->runCmd($cmd));
    }

    public function testTheHudShowsTheCurrentRouteAndDepthAfterDrillIn(): void
    {
        // Drill Browse → Library, turn the HUD on: it reflects the live route +
        // stack depth (read off the current App, no counters).
        [$lib] = $this->browsing()->update(new OpenLibraryMsg('lib-a', 'Movies', LibraryKind::Movie));
        [$on] = $lib->update(new ToggleMetricsMsg());

        $view = $on->view();
        self::assertStringContainsString('Library', $view, 'the HUD route is the top frame');
        self::assertStringContainsString('Depth  2', $view, 'the stack depth is shown');
    }

    public function testTheHudReportsTheLiveTheme(): void
    {
        $on = $this->browsing()->withTheme(Theme::midnight());
        [$on] = $on->update(new ToggleMetricsMsg());

        self::assertStringContainsString('Theme  Midnight', $on->view(), 'the HUD names the active theme');
    }

    public function testTheHudAudioLineIsIdleWhenNothingPlays(): void
    {
        [$on] = $this->browsing()->update(new ToggleMetricsMsg());

        self::assertStringContainsString('Audio  idle', $on->view());
    }

    public function testTheHudAudioLineShowsAPlayingMusicTrack(): void
    {
        // A now-playing music session: the Audio line names the track.
        $playing = $this->startPlaying($this->audioApp());
        [$on] = $playing->update(new ToggleMetricsMsg());

        self::assertStringContainsString('Audio  music: Come Together', $on->view());
    }

    public function testTheHudAudioLineShowsAPausedMusicTrack(): void
    {
        $playing = $this->startPlaying($this->audioApp());
        [$paused] = $playing->update(new ToggleAudioMsg());
        [$on] = $paused->update(new ToggleMetricsMsg());

        self::assertStringContainsString('Audio  music: Come Together (paused)', $on->view());
    }

    public function testTheHudAudioLineShowsAPlayingAudiobook(): void
    {
        // A now-playing audiobook session: the Audio line names the chapter and is
        // tagged "audiobook" (not "music").
        $playing = $this->startAudiobook($this->audiobookApp());
        [$on] = $playing->update(new ToggleMetricsMsg());

        self::assertStringContainsString('Audio  audiobook: Beginnings', $on->view());
    }

    public function testTheMetricsFlagSurvivesNavigation(): void
    {
        // Turn the HUD on, then drill in: the flag is threaded through the push
        // copy, so the HUD is still shown on the new screen.
        [$on] = $this->browsing()->update(new ToggleMetricsMsg());
        self::assertStringContainsString('Mem', $on->view());

        [$lib] = $on->update(new OpenLibraryMsg('lib-a', 'Movies', LibraryKind::Movie));

        self::assertStringContainsString('Mem', $lib->view(), 'the HUD survives a drill-in (flag threaded through push)');

        // …and back out (threaded through pop).
        [$back] = $lib->update(new NavigateBackMsg());
        self::assertStringContainsString('Mem', $back->view(), 'the HUD survives a pop');
    }

    public function testTheMetricsFlagSurvivesAResize(): void
    {
        [$on] = $this->browsing()->update(new ToggleMetricsMsg());

        [$resized] = $on->update(new WindowSizeMsg(120, 40));

        $view = $resized->view();
        self::assertStringContainsString('Mem', $view, 'the HUD survives a resize (flag threaded through resized())');
        self::assertStringContainsString('Term   120×40', $view, 'the HUD reflects the new terminal size');
    }

    public function testThePaletteStillCompositesWithTheHudOn(): void
    {
        // With the HUD on AND the palette open, both render (compose order intact:
        // the HUD sits under the palette modal).
        [$on] = $this->browsing()->update(new ToggleMetricsMsg());
        [$open] = $on->update($this->ctrlK());

        $view = $open->view();
        self::assertStringContainsString('Mem', $view, 'the HUD is still drawn');
        self::assertStringContainsString('Photos', $view, 'the palette box floats over the HUD');
    }

    public function testAToastStillCompositesWithTheHudOn(): void
    {
        [$on] = $this->browsing()->update(new ToggleMetricsMsg());
        [$toasted] = $on->update(ShowToastMsg::error('HUD_TOAST_PROOF'));

        // The toast is a modal that floats over the top rows; the HUD's lower
        // rows still show beneath it (compose order intact: HUD under, toast over).
        $view = $toasted->view();
        self::assertStringContainsString('Theme  Nocturne', $view, 'the HUD is still drawn under the toast');
        self::assertStringContainsString('HUD_TOAST_PROOF', $view, 'the toast floats over the HUD');
    }

    public function testTheHudCompositesOverThePlayingNowPlayingBar(): void
    {
        // On a real full-height screen the HUD (top-left, rows 0-7) and the
        // now-playing bar (bottom row) occupy different rows — neither clobbers
        // the other.
        [$on] = $this->playingMusicApp()->update(new ToggleMetricsMsg());

        $view = $on->view();
        self::assertStringContainsString('Mem', $view, 'the HUD is in the top-left');
        self::assertStringContainsString('▶ Come Together', $view, 'the now-playing bar still shows on the bottom row');
        self::assertStringContainsString('Audio  music: Come Together', $view, 'the HUD names the playing track');
    }

    /** Drain a (possibly batched) Cmd, running every child (audiobook progress POSTs are fire-and-forget). */
    private function drainBatchCmds(?\Closure $cmd): void
    {
        if ($cmd === null) {
            return;
        }
        $result = $cmd();
        if ($result instanceof BatchMsg) {
            foreach ($result->cmds as $child) {
                $this->runCmd($child);
            }

            return;
        }
        $this->runCmd($cmd);
    }

    // ---- shimmer (loading-skeleton animation) --------------------------

    /**
     * An App whose top screen is a freshly-pushed (still-loading) LibraryScreen.
     * The OpenLibrary transition runs through update()'s chokepoint, so the
     * shimmer tick is already armed on return.
     *
     * @return array{App, ?\Closure} the [app, cmd] from the OpenLibrary update
     */
    private function loadingLibraryApp(): array
    {
        // Script every dial the transition fires: the login leg, then the
        // pushed LibraryScreen's own first-window fetch and A–Z index — the
        // range leg used to ride the silent-200 default, so the batch looked
        // like it produced a window [review console-admin-007].
        $transport = (new FakeTransport())
            ->json(200, [
                'access_token' => 'a', 'refresh_token' => 'r', 'token_type' => 'Bearer', 'expires_in' => 3600,
                'user' => ['id' => 'u1', 'username' => 'joe', 'is_admin' => 0, 'status' => 'active'],
            ])
            ->json(200, ['items' => [], 'total' => 0, 'limit' => 50, 'offset' => 0])
            ->json(200, ['letters' => [], 'total' => 0]);

        // [S-screens-063] Browse is a Loadable shimmer host now, so the tick
        // chain would already be in flight from the browse landing and the
        // library push could not arm a second one (the one-chain law). Settle
        // the base: this fixture must observe the LIBRARY's first loading
        // landing, which is what these pins are about.
        $browse = $this->settleBrowse($this->browsing($transport));

        return $browse->update(new OpenLibraryMsg('lib-a', 'Movies', LibraryKind::Movie));
    }

    /** Drive a top LibraryScreen to its loaded state by feeding it a range. */
    private function loadLibrary(App $app, int $total = 200): App
    {
        $items = [];
        for ($i = 0; $i < min($total, 24); $i++) {
            $items[$i] = MediaItem::fromArray(['id' => (string) $i, 'name' => "m{$i}", 'type' => 'movie', 'metadata' => ['title' => "M{$i}"]]);
        }
        [$loaded] = $app->update(new MediaRangeLoadedMsg(new MediaRange($items, $total), 0));

        return $loaded;
    }

    /**
     * Run a (possibly batched) Cmd and collect the Msgs its children produce
     * (awaiting any async ones). A bare tick yields no Msg here (its TickRequest
     * is not run).
     *
     * @return list<Msg>
     */
    private function collectBatch(?\Closure $cmd): array
    {
        if ($cmd === null) {
            return [];
        }
        $result = $cmd();
        if ($result instanceof BatchMsg) {
            // Recurse: a batch's children may themselves be batches (init() batches
            // the range + letter-index fetch, then maybeArmShimmer batches THAT with
            // the tick).
            $msgs = [];
            foreach ($result->cmds as $child) {
                foreach ($this->collectBatch($child) as $m) {
                    $msgs[] = $m;
                }
            }

            return $msgs;
        }
        if ($result instanceof AsyncCmd) {
            $msg = $this->hResolve($result->promise);

            return $msg instanceof Msg ? [$msg] : [];
        }

        return $result instanceof Msg ? [$result] : [];
    }

    /** Whether running $cmd ultimately produces a ShimmerTickMsg (through any batch). */
    private function armsShimmerTick(?\Closure $cmd): bool
    {
        if ($cmd === null) {
            return false;
        }

        $result = $cmd();
        if ($result instanceof \SugarCraft\Core\TickRequest) {
            return ($result->produce)() instanceof \Phlix\Console\Msg\ShimmerTickMsg;
        }
        if ($result instanceof BatchMsg) {
            foreach ($result->cmds as $child) {
                if ($this->armsShimmerTick($child)) {
                    return true;
                }
            }
        }

        return false;
    }

    public function testLandingOnALoadingScreenArmsOneShimmerTick(): void
    {
        [$loading, $cmd] = $this->loadingLibraryApp();

        self::assertTrue($loading->screen()?->isLoading() ?? false, 'the pushed library is loading');
        self::assertTrue($loading->isShimmerTicking(), 'the shimmer tick is armed');
        self::assertTrue($this->armsShimmerTick($cmd), 'the returned Cmd carries a ShimmerTickMsg tick (batched with the load Cmd)');
    }

    public function testTheShimmerArmDoesNotDropTheScreensOwnLoadCmd(): void
    {
        // OpenLibrary's own first-window fetch must survive being batched with the
        // shimmer tick — running the batch yields BOTH a range fetch and a tick.
        [, $cmd] = $this->loadingLibraryApp();

        self::assertInstanceOf(\Closure::class, $cmd, 'a Cmd is returned');
        self::assertTrue($this->armsShimmerTick($cmd), 'the shimmer tick is present');
        $produced = $this->collectBatch($cmd);
        $hasRangeFetch = array_filter($produced, static fn (Msg $m): bool => $m instanceof MediaRangeLoadedMsg);
        self::assertNotEmpty($hasRangeFetch, "the library's own window fetch was not dropped");
    }

    public function testAShimmerTickAdvancesThePhaseAndReArmsWhileLoading(): void
    {
        [$loading] = $this->loadingLibraryApp();
        $before = $loading->shimmerPhase();

        [$ticked, $cmd] = $loading->update(new \Phlix\Console\Msg\ShimmerTickMsg());

        self::assertSame($before + 1, $ticked->shimmerPhase(), 'the phase advanced by exactly one');
        self::assertTrue($ticked->isShimmerTicking(), 'still ticking while loading');
        self::assertTrue($this->armsShimmerTick($cmd), 'the tick re-arms itself while loading');
    }

    public function testTheShimmerTickStopsOnceTheScreenIsNoLongerLoading(): void
    {
        [$loading] = $this->loadingLibraryApp();
        $loaded = $this->loadLibrary($loading);
        self::assertFalse($loaded->screen()?->isLoading() ?? true, 'the library finished loading');

        [$stopped, $cmd] = $loaded->update(new \Phlix\Console\Msg\ShimmerTickMsg());

        self::assertFalse($stopped->isShimmerTicking(), 'the tick stops when nothing is loading');
        self::assertFalse($this->armsShimmerTick($cmd), 'no re-arm once loaded');
    }

    public function testOnlyOneShimmerChainRuns(): void
    {
        // A second update while already ticking must NOT arm a second chain.
        [$loading] = $this->loadingLibraryApp();
        self::assertTrue($loading->isShimmerTicking());

        // A no-op key on the still-loading screen routes through the chokepoint
        // again — but the in-flight tick already covers the animation.
        [$again, $cmd] = $loading->update(new KeyMsg(KeyType::Char, 'z'));

        self::assertTrue($again->isShimmerTicking(), 'still a single chain');
        self::assertFalse($this->armsShimmerTick($cmd), 'no SECOND shimmer tick is armed');
    }

    public function testANonLoadingTopScreenNeverArmsAShimmerTick(): void
    {
        // Browse is Loadable since S-screens-063, so the arm cannot ride on the
        // class — it must ride on the STATE: a browse home whose libraries
        // answered is not loading, and an update on it never starts a shimmer.
        $browse = $this->settleBrowse($this->browsing());
        self::assertFalse($browse->isShimmerTicking());

        [$after, $cmd] = $browse->update(new KeyMsg(KeyType::Char, 'z'));

        self::assertFalse($after->isShimmerTicking(), 'a non-loading screen never arms a shimmer');
        self::assertFalse($this->armsShimmerTick($cmd));
    }

    public function testBaseViewAppliesTheShimmerPhaseToTheLoadingBody(): void
    {
        // Advancing the phase changes the loading body's shimmer (the band moves),
        // proving the App threads its phase into the Shimmering top screen's render.
        [$loading] = $this->loadingLibraryApp();

        $atZero = $loading->view();
        [$advanced] = $loading->update(new \Phlix\Console\Msg\ShimmerTickMsg());
        $atOne = $advanced->view();

        self::assertStringContainsString('░', $atZero, 'the loading body shows the skeleton');
        self::assertNotSame($atZero, $atOne, 'the rendered shimmer reflects the advanced phase');
    }

    public function testStoppingDoesNotLeaveAFreeRunningTick(): void
    {
        // After the screen loads, repeated stray ticks keep returning "stopped"
        // with no re-arm — the animation never free-runs.
        [$loading] = $this->loadingLibraryApp();
        $loaded = $this->loadLibrary($loading);

        [$once, $cmd1] = $loaded->update(new \Phlix\Console\Msg\ShimmerTickMsg());
        [$twice, $cmd2] = $once->update(new \Phlix\Console\Msg\ShimmerTickMsg());

        self::assertFalse($once->isShimmerTicking());
        self::assertFalse($twice->isShimmerTicking());
        self::assertFalse($this->armsShimmerTick($cmd1));
        self::assertFalse($this->armsShimmerTick($cmd2));
    }

    // ------------------------------------------------------------------
    // Behavioral dispatch coverage for the App-map arms that had no
    // `$app->update(new XMsg(...))` call site under tests/ [finding
    // phlix-console-msg-013, S-msg-16]. Each case below is the call site
    // the S-msg-16 guard in AppDispatchMapTest requires for its key.
    // ------------------------------------------------------------------

    public function testOpenLoginMsgReturnsToTheLoginScreen(): void
    {
        [$app, $cmd] = $this->browsing()->update(new OpenLoginMsg());

        self::assertSame(Route::Login, $app->route());
        self::assertInstanceOf(LoginScreen::class, $app->screen());
        self::assertSame(1, $app->stackDepth(), 'opening login replaces, it does not stack');
        self::assertInstanceOf(\Closure::class, $cmd, 'the login screen arms an init command');
    }

    public function testSubmitRegisterMsgKeepsTheScreenAndFiresTheRegisterPost(): void
    {
        [$app, $cmd] = $this->browsing()->update(new SubmitRegisterMsg('newbie', 'n@x.test', 'hunter2'));

        self::assertSame(Route::Browse, $app->route(), 'the post is in flight; the screen stays put');
        self::assertInstanceOf(\Closure::class, $cmd);
    }

    public function testRegisterSucceededMsgLandsOnBrowseForTheNewUser(): void
    {
        $user = AuthUser::fromArray(['id' => 'u9', 'username' => 'newbie', 'is_admin' => false, 'status' => 'active']);
        [$app, $cmd] = $this->appWithStack([['route' => Route::Register, 'screen' => new SpyTeardownScreen()]])
            ->update(new RegisterSucceededMsg($user));

        self::assertSame(Route::Browse, $app->route());
        self::assertInstanceOf(BrowseScreen::class, $app->screen());
        self::assertSame(1, $app->stackDepth());
        self::assertInstanceOf(\Closure::class, $cmd, 'browse arms its load command');
    }

    public function testRegisterFailedMsgReturnsToTheRegisterScreenWithTheReason(): void
    {
        [$app, $cmd] = $this->browsing()->update(new RegisterFailedMsg('That username is taken.'));

        self::assertSame(Route::Register, $app->route());
        self::assertInstanceOf(RegisterScreen::class, $app->screen());
        self::assertSame('That username is taken.', $app->screen()->error);
        self::assertInstanceOf(\Closure::class, $cmd, 'the register screen re-arms its init command');
    }

    public function testOpenPhotosMsgPushesThePhotosScreen(): void
    {
        [$app, $cmd] = $this->browsing()->update(new OpenPhotosMsg());

        self::assertSame(Route::Photos, $app->route());
        self::assertInstanceOf(PhotosScreen::class, $app->screen());
        self::assertSame(2, $app->stackDepth());
        self::assertInstanceOf(\Closure::class, $cmd);
    }

    public function testOpenMusicAlbumsMsgPushesTheMusicScreen(): void
    {
        [$app, $cmd] = $this->browsing()->update(new OpenMusicAlbumsMsg());

        self::assertSame(Route::Music, $app->route());
        self::assertInstanceOf(MusicScreen::class, $app->screen());
        self::assertSame(2, $app->stackDepth());
        self::assertInstanceOf(\Closure::class, $cmd);
    }

    public function testOpenKeyHelpMsgPushesTheOverlayAndIsIdempotentAtTheTop(): void
    {
        [$app, $cmd] = $this->browsing()->update(new OpenKeyHelpMsg());

        self::assertSame(Route::KeyHelp, $app->route());
        self::assertInstanceOf(KeyHelpScreen::class, $app->screen());
        self::assertSame(2, $app->stackDepth());
        self::assertNull($cmd);

        [$again, $cmd2] = $app->update(new OpenKeyHelpMsg());
        self::assertSame(2, $again->stackDepth(), 'opening key help from its own top does not stack twice');
        self::assertNull($cmd2);
    }

    public function testOpenRecommendationsMsgPushesTheRecommendationsScreen(): void
    {
        [$app, $cmd] = $this->browsing()->update(new OpenRecommendationsMsg());

        self::assertSame(Route::Recommendations, $app->route());
        self::assertInstanceOf(RecommendationsScreen::class, $app->screen());
        self::assertSame(2, $app->stackDepth());
        self::assertInstanceOf(\Closure::class, $cmd);
    }

    public function testOpenWatchHistoryMsgPushesTheWatchHistoryScreen(): void
    {
        [$app, $cmd] = $this->browsing()->update(new OpenWatchHistoryMsg());

        self::assertSame(Route::WatchHistory, $app->route());
        self::assertInstanceOf(WatchHistoryScreen::class, $app->screen());
        self::assertSame(2, $app->stackDepth());
        self::assertInstanceOf(\Closure::class, $cmd);
    }

    public function testOpenPlaylistsMsgPushesThePlaylistsScreen(): void
    {
        [$app, $cmd] = $this->browsing()->update(new OpenPlaylistsMsg());

        self::assertSame(Route::Playlists, $app->route());
        self::assertInstanceOf(PlaylistsScreen::class, $app->screen());
        self::assertSame(2, $app->stackDepth());
        self::assertInstanceOf(\Closure::class, $cmd);
    }

    public function testAddServerMsgAppendsAndActivatesTheNewServer(): void
    {
        $app = $this->appWithStack([['route' => Route::Browse, 'screen' => new SpyTeardownScreen()]]);
        [$next, $cmd] = $app->update(new AddServerMsg('https://two.example', 'Two'));

        // [S-shell-22 / phlix-console-shell-049] The success arm now answers with
        // an echo toast (golden moved from the silent `assertNull($cmd)`).
        $toast = $this->runCmd($cmd);
        self::assertInstanceOf(ShowToastMsg::class, $toast);
        $config = $next->config();
        self::assertCount(2, $config->servers);
        self::assertSame('https://two.example', $config->activeServer()->url);
    }

    /**
     * [S-shell-22 / phlix-console-shell-049] The success toast echoes the STORED
     * (normalized) URL — what the roster actually persisted — not the raw typed
     * value: 'two.example/' saves as https://two.example and the toast must say
     * the same string the roster hangs auth off.
     */
    public function testAddServerToastEchoesTheNormalizedStoredUrl(): void
    {
        $app = $this->appWithStack([['route' => Route::Browse, 'screen' => new SpyTeardownScreen()]]);
        [$next, $cmd] = $app->update(new AddServerMsg('two.example/', 'Two'));

        $toast = $this->runCmd($cmd);
        self::assertInstanceOf(ShowToastMsg::class, $toast);
        self::assertSame(
            Lang::t('servers.added', ['url' => 'https://two.example']),
            $toast->message,
            'the echo is the catalog sentence over the stored normalized form',
        );
        self::assertSame('https://two.example', $next->config()->activeServer()->url, 'toast and entry agree');
    }

    /**
     * [S-shell-22 / phlix-console-shell-050] Approval-mode registration is the
     * structured 202 {status:'pending'} wire. Before the code-leg it fell to the
     * generic ExceptionSentences arm and rendered raw English server prose; the
     * pin asserts the localized catalog sentence instead.
     */
    public function testRegisterPendingApprovalReadsTheStructuredTwoOhTwo(): void
    {
        [$app] = $this->makeApp('https://srv', (new FakeTransport())->json(202, [
            'status' => 'pending',
            'message' => 'Your account is pending approval.',
            'user' => null,
        ]));

        [, $cmd] = $app->update(new SubmitRegisterMsg('newbie', 'n@x.test', 'hunter2'));
        $msg = $this->runCmd($cmd);

        self::assertInstanceOf(RegisterFailedMsg::class, $msg);
        self::assertSame(Lang::t('auth.register_pending'), $msg->reason, 'the pending arm wins the 202');
        self::assertNotSame('Your account is pending approval.', $msg->reason, 'raw server prose must not leak');
    }

    /**
     * [S-shell-22 / phlix-console-shell-050] A structured code outranks the
     * retired prose sniff: this 403 deliberately carries 'approval' in its
     * English error text (the stripos branch would have mis-routed it to the
     * pending sentence) while its code says signups are disabled.
     */
    public function testRegisterDisabledReadsTheCodeNotTheApprovalProse(): void
    {
        [$app] = $this->makeApp('https://srv', (new FakeTransport())->json(403, [
            'error' => 'Registration requires administrator approval and is disabled.',
            'code' => 'auth.signups_disabled',
        ]));

        [, $cmd] = $app->update(new SubmitRegisterMsg('newbie', 'n@x.test', 'hunter2'));
        $msg = $this->runCmd($cmd);

        self::assertInstanceOf(RegisterFailedMsg::class, $msg);
        self::assertSame(Lang::t('auth.register_disabled'), $msg->reason);
    }

    /**
     * [S-shell-22 / phlix-console-shell-050] The auth.account_* family shares the
     * 403 envelope (server login-side codes); both land on their sentence.
     */
    public function testRegisterAccountFamilyCodesMapByStructure(): void
    {
        $cases = [
            'auth.account_pending' => 'auth.register_pending',
            'auth.account_disabled' => 'auth.register_disabled',
        ];

        foreach ($cases as $wireCode => $expectedKey) {
            [$app] = $this->makeApp('https://srv', (new FakeTransport())->json(403, [
                'error' => 'Some English server sentence.',
                'code' => $wireCode,
            ]));

            [, $cmd] = $app->update(new SubmitRegisterMsg('newbie', 'n@x.test', 'hunter2'));
            $msg = $this->runCmd($cmd);

            self::assertInstanceOf(RegisterFailedMsg::class, $msg);
            self::assertSame(Lang::t($expectedKey), $msg->reason, $wireCode . ' routes by code');
        }
    }

    /**
     * [S-shell-22 / phlix-console-shell-050] Fallback leg kept on purpose: a
     * codeless 403 (legacy server) still sniffs 'approval' prose — present maps
     * to pending, absent maps to disabled.
     */
    public function testRegisterCodelessFourOhThreeKeepsTheProseSniffFallback(): void
    {
        $pairs = [
            'Your account needs approval first.' => 'auth.register_pending',
            'Registration is closed on this server.' => 'auth.register_disabled',
        ];

        foreach ($pairs as $error => $expectedKey) {
            [$app] = $this->makeApp('https://srv', (new FakeTransport())->json(403, ['error' => $error]));

            [, $cmd] = $app->update(new SubmitRegisterMsg('newbie', 'n@x.test', 'hunter2'));
            $msg = $this->runCmd($cmd);

            self::assertInstanceOf(RegisterFailedMsg::class, $msg);
            self::assertSame(Lang::t($expectedKey), $msg->reason, 'fallback for ' . $error);
        }
    }

    public function testRemoveServerMsgRefusesTheActiveServerAndForgetsAnother(): void
    {
        $app = $this->appWithStack([['route' => Route::Browse, 'screen' => new SpyTeardownScreen()]]);
        [$withTwo] = $app->update(new AddServerMsg('https://two.example', 'Two'));
        $activeId = $withTwo->config()->activeServerId;

        [$refused, $cmd] = $withTwo->update(new RemoveServerMsg($activeId));
        $toast = $this->runCmd($cmd);
        self::assertInstanceOf(ShowToastMsg::class, $toast);
        self::assertSame(ServersScreen::CANNOT_REMOVE_ACTIVE, $toast->message);
        self::assertCount(2, $refused->config()->servers, 'the refusal forgets nothing');

        [$removed, $cmd2] = $refused->update(new RemoveServerMsg('s1'));
        $toast2 = $this->runCmd($cmd2);
        self::assertInstanceOf(ShowToastMsg::class, $toast2);
        self::assertSame('Server removed.', $toast2->message);
        self::assertCount(1, $removed->config()->servers);
    }

    public function testTrackResolvedMsgStartsThePlayerAndArmsThePlayhead(): void
    {
        $app = $this->audioApp();
        [$playing, $cmd] = $app->update(new TrackResolvedMsg($this->audioAlbum(), 0, self::STREAM));

        self::assertNotNull($this->lastAudioPlayer);
        self::assertSame(1, $this->lastAudioPlayer->startCalls);
        self::assertInstanceOf(\Closure::class, $cmd);
        self::assertStringContainsString('Come Together', (string) $playing->view());
    }
}

/**
 * A trivial {@see Teardownable} screen that records teardown() calls — stands in
 * for a PlayerScreen so the App's discard-teardown wiring is observable without
 * spawning ffmpeg.
 */
final class SpyTeardownScreen implements Model, Teardownable
{
    public int $teardownCalls = 0;

    public function init(): ?\Closure
    {
        return null;
    }

    public function update(Msg $msg): array
    {
        return [$this, null];
    }

    public function view(): string
    {
        return '';
    }

    public function subscriptions(): ?\SugarCraft\Core\Subscriptions
    {
        return null;
    }

    public function teardown(): void
    {
        $this->teardownCalls++;
    }
}

/**
 * A {@see CapturesSlash} screen that records how many keys it received — used to
 * prove the App delegates `/` to a capturing screen instead of opening search.
 */
final class SlashCapturingScreen implements Model, CapturesSlash
{
    public int $keyCalls = 0;

    public function init(): ?\Closure
    {
        return null;
    }

    public function update(Msg $msg): array
    {
        if ($msg instanceof KeyMsg) {
            $this->keyCalls++;
        }

        return [$this, null];
    }

    public function view(): string
    {
        return '';
    }

    public function subscriptions(): ?\SugarCraft\Core\Subscriptions
    {
        return null;
    }
}

/**
 * A {@see HostsTextInput} screen whose editing state the test controls — used
 * to prove the App's `/` and `:` gates ask the focused-field question
 * [review console__a11y, CU-007] instead of hijacking typed text.
 */
final class TextInputCaptureSpy implements Model, HostsTextInput
{
    public int $keyCalls = 0;

    public function __construct(private readonly bool $editable)
    {
    }

    public function isEditingText(): bool
    {
        return $this->editable;
    }

    public function init(): ?\Closure
    {
        return null;
    }

    public function update(Msg $msg): array
    {
        if ($msg instanceof KeyMsg) {
            $this->keyCalls++;
        }

        return [$this, null];
    }

    public function view(): string
    {
        return '';
    }

    public function subscriptions(): ?\SugarCraft\Core\Subscriptions
    {
        return null;
    }
}
