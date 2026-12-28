<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console;

use Phlix\Console\Api\Admin\AdminClient;
use Phlix\Console\Api\Admin\AdminClientFactory;
use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\AuthResult;
use Phlix\Console\Api\ServerAuthority;
use Phlix\Console\Api\Cast\CastClient;
use Phlix\Console\Api\Hub\HubClient;
use Phlix\Console\Api\SyncPlay\SyncPlayService;
use Phlix\Console\Async\WorkermanEventBridge;
use Phlix\Console\Api\Dto\Album;
use Phlix\Console\Api\Dto\Audiobook;
use Phlix\Console\Api\Dto\AudiobookChapter;
use Phlix\Console\Api\Dto\AuthUser;
use Phlix\Console\Api\Dto\Library;
use Phlix\Console\Api\Dto\MediaItem;
use Phlix\Console\Api\Dto\PhotoAlbum;
use Phlix\Console\Api\ApiError;
use Phlix\Console\Audio\AudiobookSession;
use Phlix\Console\Audio\MusicSession;
use Phlix\Console\Audio\NowPlayingSession;
use Phlix\Console\Config\Config;
use Phlix\Console\Config\LoadFailure;
use Phlix\Console\Config\ServerEntry;
use Phlix\Console\Config\TokenBundle;
use Phlix\Console\Config\TokenStore;
use Phlix\Console\Download\DownloadService;
use Phlix\Console\I18n\ExceptionSentences;
use Phlix\Console\I18n\Lang;
use Phlix\Console\I18n\Locale;
use Phlix\Console\Media\TrickplayCache;
use Phlix\Console\Msg\AudiobookTickMsg;
use Phlix\Console\Msg\AudioSkipMsg;
use Phlix\Console\Msg\BootResolvedMsg;
use Phlix\Console\Msg\DetailEntityKind;
use Phlix\Console\Msg\DownloadCompleteMsg;
use Phlix\Console\Msg\DownloadFailedMsg;
use Phlix\Console\Msg\GoHomeMsg;
use Phlix\Console\Msg\LibraryKind;
use Phlix\Console\Msg\LoginFailedMsg;
use Phlix\Console\Msg\OpenAdminMsg;
use Phlix\Console\Msg\OpenAdminPluginCatalogMsg;
use Phlix\Console\Msg\OpenAdminPluginDetailMsg;
use Phlix\Console\Msg\OpenAdminSectionMsg;
use Phlix\Console\Msg\OpenAdminUserProfilesMsg;
use Phlix\Console\Msg\OpenAdminParentalControlsMsg;
use Phlix\Console\Msg\LoginDoneMsg;
use Phlix\Console\Msg\NavigateBackMsg;
use Phlix\Console\Msg\OpenLoginMsg;
use Phlix\Console\Msg\OpenRegisterMsg;
use Phlix\Console\Msg\RegisterFailedMsg;
use Phlix\Console\Msg\RegisterSucceededMsg;
use Phlix\Console\Msg\NowPlayingTickMsg;
use Phlix\Console\Msg\OpenAlbumMsg;
use Phlix\Console\Msg\OpenAudiobookMsg;
use Phlix\Console\Msg\OpenAudiobooksMsg;
use Phlix\Console\Msg\OpenBookMsg;
use Phlix\Console\Msg\OpenBooksMsg;
use Phlix\Console\Msg\OpenMusicArtistsMsg;
use Phlix\Console\Msg\OpenMusicAlbumsMsg;
use Phlix\Console\Msg\OpenMusicForArtistMsg;
use Phlix\Console\Msg\OpenDetailMsg;
use Phlix\Console\Msg\OpenLibraryMsg;
use Phlix\Console\Msg\OpenPhotoAlbumMsg;
use Phlix\Console\Msg\OpenPhotoMsg;
use Phlix\Console\Msg\OpenPhotosMsg;
use Phlix\Console\Msg\OpenSearchMsg;
use Phlix\Console\Msg\OpenServersMsg;
use Phlix\Console\Msg\OpenKeyHelpMsg;
use Phlix\Console\Msg\OpenSettingsMsg;
use Phlix\Console\Msg\OpenSharedWithMeMsg;
use Phlix\Console\Msg\OpenInviteLinksMsg;
use Phlix\Console\Msg\OpenFederationSharesMsg;
use Phlix\Console\Msg\OpenDeviceSessionsMsg;
use Phlix\Console\Msg\OpenStatsMsg;
use Phlix\Console\Msg\OpenRecommendationsMsg;
use Phlix\Console\Msg\OpenFavoritesMsg;
use Phlix\Console\Msg\OpenPlaylistsMsg;
use Phlix\Console\Msg\OpenCollectionsMsg;
use Phlix\Console\Msg\OpenWatchHistoryMsg;
use Phlix\Console\Msg\AddServerMsg;
use Phlix\Console\Msg\RemoveServerMsg;
use Phlix\Console\Msg\SwitchServerMsg;
use Phlix\Console\Msg\PaletteLibrariesLoadedMsg;
use Phlix\Console\Msg\PlayAudiobookMsg;
use Phlix\Console\Msg\PlayNextMsg;
use Phlix\Console\Msg\CastRequestedMsg;
use Phlix\Console\Msg\PlayRequestedMsg;
use Phlix\Console\Msg\PlayTrackMsg;
use Phlix\Console\Msg\RequestLogoutMsg;
use Phlix\Console\Msg\RequestQuitMsg;
use Phlix\Console\Msg\SessionExpiredMsg;
use Phlix\Console\Msg\SettingsSavedMsg;
use Phlix\Console\Msg\ShimmerTickMsg;
use Phlix\Console\Msg\ShowToastMsg;
use Phlix\Console\Msg\StopAudioMsg;
use Phlix\Console\Msg\SubmitLoginMsg;
use Phlix\Console\Msg\SubmitRegisterMsg;
use Phlix\Console\Msg\SubmitServerMsg;
use Phlix\Console\Msg\ToastPruneTickMsg;
use Phlix\Console\Msg\ToggleAudioMsg;
use Phlix\Console\Msg\ToggleMetricsMsg;
use Phlix\Console\Msg\TrackResolvedMsg;
use Phlix\Console\Media\PosterLoader;
use Phlix\Console\Media\SiblingsHuntSeed;
use Phlix\Console\Screen\AdminBackupScreen;
use Phlix\Console\Screen\AdminDashboardScreen;
use Phlix\Console\Screen\AdminDlnaScreen;
use Phlix\Console\Screen\AdminFilesystemScreen;
use Phlix\Console\Screen\AdminLibrariesScreen;
use Phlix\Console\Screen\AdminLiveTvScreen;
use Phlix\Console\Screen\AdminLogsScreen;
use Phlix\Console\Screen\AdminMenuScreen;
use Phlix\Console\Screen\AdminMetricsScreen;
use Phlix\Console\Screen\AdminPluginCatalogScreen;
use Phlix\Console\Screen\AdminPluginDetailScreen;
use Phlix\Console\Screen\AdminUserProfilesScreen;
use Phlix\Console\Screen\AdminPluginsScreen;
use Phlix\Console\Screen\AdminPluginUpdateScreen;
use Phlix\Console\Screen\AdminRemoteAccessScreen;
use Phlix\Console\Screen\AdminServerRestartScreen;
use Phlix\Console\Screen\AdminSettingsScreen;
use Phlix\Console\Screen\AdminTranscodingScreen;
use Phlix\Console\Screen\AdminUsersScreen;
use Phlix\Console\Screen\AdminDuplicatesScreen;
use Phlix\Console\Screen\AdminWatchHistoryScreen;
use Phlix\Console\Screen\AdminWebhooksScreen;
use Phlix\Console\Screen\AdminAuthProvidersScreen;
use Phlix\Console\Screen\AlbumScreen;
use Phlix\Console\Screen\AudiobookDetailScreen;
use Phlix\Console\Screen\AudiobooksScreen;
use Phlix\Console\Screen\BookDetailScreen;
use Phlix\Console\Screen\BooksScreen;
use Phlix\Console\Screen\Breadcrumbed;
use Phlix\Console\Screen\CastScreen;
use Phlix\Console\Screen\BrowseScreen;
use Phlix\Console\Screen\DetailScreen;
use Phlix\Console\Screen\InviteLinksScreen;
use Phlix\Console\Screen\LibraryScreen;
use Phlix\Console\Screen\Loadable;
use Phlix\Console\Screen\LoginScreen;
use Phlix\Console\Screen\MusicScreen;
use Phlix\Console\Screen\MusicArtistsScreen;
use Phlix\Console\Screen\ArtistAlbumsScreen;
use Phlix\Console\Screen\RegisterScreen;
use Phlix\Console\Screen\CapturesSlash;
use Phlix\Console\Screen\HostsTextInput;
use Phlix\Console\Screen\PhotoAlbumScreen;
use Phlix\Console\Screen\PhotosScreen;
use Phlix\Console\Screen\PhotoViewerScreen;
use Phlix\Console\Screen\ParentalControlsScreen;
use Phlix\Console\Screen\PlayerScreen;
use Phlix\Console\Screen\SearchScreen;
use Phlix\Console\Screen\ServerScreen;
use Phlix\Console\Screen\ServersScreen;
use Phlix\Console\Screen\SettingsScreen;
use Phlix\Console\Screen\SharedWithMeScreen;
use Phlix\Console\Screen\Shimmering;
use Phlix\Console\Screen\KeyHelpScreen;
use Phlix\Console\Screen\StatsScreen;
use Phlix\Console\Screen\RecommendationsScreen;
use Phlix\Console\Screen\TakesModifierChords;
use Phlix\Console\Screen\WatchHistoryScreen;
use Phlix\Console\Screen\FavoritesScreen;
use Phlix\Console\Screen\FederationSharesScreen;
use Phlix\Console\Screen\DeviceSessionsScreen;
use Phlix\Console\Screen\PlaylistDetailScreen;
use Phlix\Console\Screen\PlaylistsScreen;
use Phlix\Console\Screen\CollectionsScreen;
use Phlix\Console\Screen\Teardownable;
use Phlix\Console\Screen\Themed;
use Phlix\Console\Screen\LineAligned;
use Phlix\Console\Screen\TranslatesAuthErrors;
use Phlix\Console\Store\AudiobooksStore;
use Phlix\Console\Store\AuthStore;
use Phlix\Console\Store\BooksStore;
use Phlix\Console\Store\FacetsStore;
use Phlix\Console\Store\LibrariesStore;
use Phlix\Console\Store\MediaStore;
use Phlix\Console\Store\MusicStore;
use Phlix\Console\Store\MusicArtistsStore;
use Phlix\Console\Store\ArtistAlbumsStore;
use Phlix\Console\Store\PhotosStore;
use Phlix\Console\Store\FavoritesStore;
use Phlix\Console\Ui\Motion;
use Phlix\Console\Ui\Chrome;
use Phlix\Console\Ui\CommandPalette;
use Phlix\Console\Ui\MetricsOverlay;
use Phlix\Console\Ui\NowPlayingBar;
use Phlix\Console\Ui\PaletteAction;
use Phlix\Console\Ui\Theme;
use React\Promise\PromiseInterface;
use SugarCraft\Core\AsyncCmd;
use SugarCraft\Core\Cmd;
use SugarCraft\Core\I18n\T;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Model;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Program;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\PasteMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Core\SubscriptionCapable;
use SugarCraft\Core\Subscriptions;
use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Semaphore;
use SugarCraft\Core\Util\Width;
use SugarCraft\Core\View;
use SugarCraft\Toast\Position;
use SugarCraft\Toast\Toast;

/**
 * Root model: a hand-rolled router over a screen STACK.
 *
 * The authenticated app is a stack of screens (Browse → Library → …) so the
 * user can drill in and back out while each screen keeps its own state — which
 * sugar-core's ScreenStack cannot do (it writes back only the root's model).
 * The auth flow (server wizard / loading / login) is a single-frame stack;
 * logging in replaces the whole stack with Browse. App owns the shared services
 * and runs the async login/restore Cmds. Because Program only calls init() once
 * on the root, the App returns each pushed/replaced screen's focus-init Cmd.
 *
 * @phpstan-type Frame array{route: Route, screen: Model}
 */
final class App implements Model
{
    use SubscriptionCapable;
    use TranslatesAuthErrors;

    /** Seconds a toast stays up before it auto-dismisses. */
    private const TOAST_DURATION = 4.0;

    /**
     * Seconds between shimmer-skeleton animation frames (the band advances one
     * phase per tick). ~0.12s ≈ 8 fps — a smooth sweep without flooding the loop.
     */
    private const SHIMMER_INTERVAL = 0.12;

    /**
     * Rows the boot revocation drain keeps in flight at once [S-shell-033]:
     * revokes are independent best-effort dials, so a slow or unreachable
     * server must not stall the rest of the queue behind it. The cap is
     * disclosed here and in the drain's docblock; the accounting per row is
     * identical to the old sequential chain.
     */
    private const REVOCATION_CONCURRENCY = 4;

    /** The single toast host, floating above whatever screen is on top. */
    private readonly Toast $toast;

    /** The active UI theme, applied to the top screen's chrome just before render. */
    private readonly Theme $theme;

    /**
     * Builds the audio player for a resolved stream URL (music OR audiobook) —
     * injected so tests use a recording fake instead of spawning ffplay/mpv.
     *
     * @var \Closure(string $url, ?int $startMs): \SugarCraft\Video\AudioPlayer
     */
    private readonly \Closure $audioFactory;

    /**
     * The App-shared facets cache. One store instance lives for the whole App
     * (copies forward it), so every LibraryScreen reads through the same
     * library-keyed slots and {@see self::invalidateAllStores()} can wipe them
     * from a single place [phlix-console-api-042].
     */
    private readonly FacetsStore $facets;

    /**
     * The App-shared paged stores and favorites cache. One instance of each
     * lives for the whole App (copies forward it), so re-opening a music /
     * books / audiobooks / photos / artists / favorites screen within the
     * store TTL refetches nothing, and {@see self::invalidateAllStores()}
     * wipes every
     * cache from a single place [phlix-console-api-006]. ArtistAlbumsStore
     * stays per-open: its slot is keyed to one artist, and one App field
     * cannot hold a map of them without copy-forwarding a cache that dies on
     * the next artist anyway.
     */
    private readonly MusicStore $music;

    private readonly BooksStore $books;

    private readonly AudiobooksStore $audiobooks;

    private readonly PhotosStore $photos;

    private readonly MusicArtistsStore $musicArtists;

    private readonly FavoritesStore $favorites;

    /**
     * The Program whose exit signals must tear down model-owned subprocesses
     * ({@see armSignalTeardown()}); null until bin/phlix arms the run. Set once
     * on the boot instance and FORWARDED through every copy: sugar-core
     * dispatches the startup WindowSizeMsg BEFORE calling init(), so the
     * instance whose init() arms the handlers is the resized() copy, never the
     * boot object — an instance property that stopped at the boot frame left
     * armExitSignals() reading null and the whole model-side teardown dead at
     * real runtime (only direct-call unit legs ever exercised it) [review
     * console__shell 024]. The handler reaches the ACTIVE model via the
     * Program itself, so copy-on-write swaps never strand it on a stale frame.
     *
     * @see self::copyDefaults()
     */
    private ?Program $exitSignalProgram = null;

    /**
     * Where a drained exit report is delivered [review console__shell 004].
     * Null on the real run, which routes through {@see $exitSignalProgram}
     * itself — the Program whose loop the report's promise has to ride. The
     * seam exists so a unit leg can RECORD that delivery instead of watching
     * the intent vanish into a loop it never starts (the same "recording fake
     * in tests" shape as {@see withAudioFactory()}).
     *
     * @var ?\Closure(AsyncCmd): void
     */
    private readonly ?\Closure $exitReportDispatcher;

    /**
     * @param list<array{route: Route, screen: Model}> $stack top frame last; empty = the loading state
     * @param bool $toastTicking whether a prune tick is already in flight (so a burst of toasts doesn't stack ticks)
     * @param ?CommandPalette $palette the open command palette overlay, or null when closed
     * @param ?Theme $theme the active theme; null defaults to {@see Theme::nocturne()} (the identity look)
     * @param ?NowPlayingSession $nowPlaying the App-owned playback session (music or audiobook; persists across navigation), or null when nothing plays
     * @param ?(\Closure(string, ?int): \SugarCraft\Video\AudioPlayer) $audioFactory builds the player for a stream URL; null defaults to the production ffplay/mpv factory
     * @param bool $metricsVisible whether the diagnostic metrics / HUD overlay is shown (toggled from the palette; default off)
     * @param int $shimmerPhase the current loading-skeleton animation phase, applied to a {@see Shimmering} top screen each render (advances only while a Loadable top screen is loading)
     * @param bool $shimmerTicking whether the gated shimmer animation tick is already in flight (so any update landing on a loading screen doesn't start a SECOND chain)
     * @param ?FacetsStore $facets the App-shared facets store; null builds one over $api — every copy forwards the same instance so a server switch wipes the library-keyed slots once
     * @param ?MusicStore $music the App-shared album grid store; null builds one over $api [phlix-console-api-006]
     * @param ?BooksStore $books the App-shared books store; null builds one over $api [phlix-console-api-006]
     * @param ?AudiobooksStore $audiobooks the App-shared audiobooks store; null builds one over $api [phlix-console-api-006]
     * @param ?PhotosStore $photos the App-shared photos store; null builds one over $api [phlix-console-api-006]
     * @param ?MusicArtistsStore $musicArtists the App-shared artists store; null builds one over $api [phlix-console-api-006]
     * @param ?FavoritesStore $favorites the App-shared favorites store; null builds one over $api — user-scoped, so {@see goBrowse()} drops its slot on every authenticated entry [phlix-console-api-006]
     * @param ?Program $exitSignalProgram the Program whose exit signals tear model-owned subprocesses down; set by {@see armSignalTeardown()} on the boot instance and forwarded through copies so the instance whose init() arms the handlers still holds it [review console__shell 024]
     * @param ?(\Closure(AsyncCmd): void) $exitReportDispatcher override for where a drained exit report is delivered; null delivers through $exitSignalProgram, and a test injects a recording closure [review console__shell 004]
     */
    public function __construct(
        private readonly Config $config,
        private readonly AuthStore $auth,
        private readonly ApiClient $api,
        private readonly LibrariesStore $libraries,
        private readonly MediaStore $media,
        private readonly PosterLoader $posters,
        private readonly array $stack,
        private readonly ?\Closure $bootCmd = null,
        private readonly int $cols = 80,
        private readonly int $rows = 24,
        ?Toast $toast = null,
        private readonly bool $toastTicking = false,
        private readonly ?CommandPalette $palette = null,
        ?Theme $theme = null,
        private readonly ?NowPlayingSession $nowPlaying = null,
        ?\Closure $audioFactory = null,
        private readonly bool $metricsVisible = false,
        private readonly int $shimmerPhase = 0,
        private readonly bool $shimmerTicking = false,
        ?FacetsStore $facets = null,
        ?MusicStore $music = null,
        ?BooksStore $books = null,
        ?AudiobooksStore $audiobooks = null,
        ?PhotosStore $photos = null,
        ?MusicArtistsStore $musicArtists = null,
        ?FavoritesStore $favorites = null,
        ?Program $exitSignalProgram = null,
        ?\Closure $exitReportDispatcher = null,
    ) {
        $this->toast = $toast ?? self::defaultToast();
        $this->theme = $theme ?? Theme::nocturne();
        $this->audioFactory = $audioFactory ?? MusicSession::productionAudioFactory();
        $this->facets = $facets ?? new FacetsStore($api);
        $this->music = $music ?? new MusicStore($api);
        $this->books = $books ?? new BooksStore($api);
        $this->audiobooks = $audiobooks ?? new AudiobooksStore($api);
        $this->photos = $photos ?? new PhotosStore($api);
        $this->musicArtists = $musicArtists ?? new MusicArtistsStore($api);
        $this->favorites = $favorites ?? new FavoritesStore($api);
        // Mutable (not readonly): armSignalTeardown() re-assigns it once on the
        // boot instance after construction.
        $this->exitSignalProgram = $exitSignalProgram;
        $this->exitReportDispatcher = $exitReportDispatcher;
    }

    private static function defaultToast(): Toast
    {
        return Toast::new()->withPosition(Position::TopRight)->withDuration(self::TOAST_DURATION);
    }

    /**
     * The full set of keys {@see copyWith()} accepts — the constructor's own
     * parameter names, pinned. [CU-042: review console__srphp #4]
     *
     * @var list<string>
     */
    private const COPY_KEYS = [
        'config', 'auth', 'api', 'libraries', 'media', 'posters', 'stack',
        'bootCmd', 'cols', 'rows', 'toast', 'toastTicking', 'palette', 'theme',
        'nowPlaying', 'audioFactory', 'metricsVisible', 'shimmerPhase',
        'shimmerTicking', 'facets', 'music', 'books', 'audiobooks',
        'photos', 'musicArtists', 'favorites', 'exitSignalProgram',
        'exitReportDispatcher',
    ];

    /**
     * [CU-042: review console__srphp #4] The single copy-with seam for derived
     * App instances. Every copy site used to hand-spell the whole 19-positional
     * `new self(...)` list, so inserting a parameter meant touching 13 sites and
     * two same-typed neighbors (the toastTicking/metricsVisible/shimmerPhase
     * bool+int adjacency) could swap silently with the type checker happy.
     *
     * Behavior is the sites' forwarding contract, made explicit: forward ALL
     * of $this, then apply named overrides. bootCmd defaults to null because
     * every copy site discarded the one-shot boot command — except
     * {@see resized()}, which re-supplies $this->bootCmd on the override list
     * (the pre-init WindowSizeMsg law, kept where it belongs). The
     * runtime-only {@see $exitSignalProgram} was never part of any copy site's
     * 19-argument list; [review console__shell 024] rotates that — copies now
     * forward it, because the vendor dispatches WindowSizeMsg before init()
     * and the copy that lands as the live model is the instance whose init()
     * arms the exit handlers: a copy that dropped the reference left the
     * whole model-side signal teardown dead at real runtime.
     *
     * Unknown override keys throw: the seam fails loud on a typo'd copy rather
     * than silently dropping it into the spread.
     *
     * @phpstan-param array{
     *     config?: Config, auth?: AuthStore, api?: ApiClient,
     *     libraries?: LibrariesStore, media?: MediaStore,
     *     posters?: PosterLoader,
     *     stack?: list<array{route: Route, screen: Model}>,
     *     bootCmd?: ?\Closure, cols?: int, rows?: int,
     *     toast?: ?Toast, toastTicking?: bool,
     *     palette?: ?CommandPalette, theme?: ?Theme,
     *     nowPlaying?: ?NowPlayingSession, audioFactory?: ?\Closure,
     *     metricsVisible?: bool, shimmerPhase?: int,
     *     shimmerTicking?: bool, facets?: FacetsStore,
     *     music?: MusicStore, books?: BooksStore,
     *     audiobooks?: AudiobooksStore, photos?: PhotosStore,
     *     musicArtists?: MusicArtistsStore, favorites?: FavoritesStore,
     *     exitSignalProgram?: ?Program,
     *     exitReportDispatcher?: ?\Closure
     * } $overrides
     */
    private function copyWith(array $overrides = []): self
    {
        /** @var array<int, string> $keys */
        $keys = array_keys($overrides);
        foreach ($keys as $key) {
            if (!in_array($key, self::COPY_KEYS, true)) {
                throw new \InvalidArgumentException(
                    'App::copyWith(): unknown override key ' . $key . '.'
                );
            }
        }

        return new self(...array_merge($this->copyDefaults(), $overrides));
    }

    /**
     * The complete constructor-value set forwarded from the current instance.
     *
     * @phpstan-return array{
     *     config: Config, auth: AuthStore, api: ApiClient,
     *     libraries: LibrariesStore, media: MediaStore,
     *     posters: PosterLoader,
     *     stack: list<array{route: Route, screen: Model}>,
     *     bootCmd: null, cols: int, rows: int,
     *     toast: Toast, toastTicking: bool,
     *     palette: ?CommandPalette, theme: Theme,
     *     nowPlaying: ?NowPlayingSession, audioFactory: \Closure,
     *     metricsVisible: bool, shimmerPhase: int,
     *     shimmerTicking: bool, facets: FacetsStore,
     *     music: MusicStore, books: BooksStore,
     *     audiobooks: AudiobooksStore, photos: PhotosStore,
     *     musicArtists: MusicArtistsStore, favorites: FavoritesStore
     * }
     */
    private function copyDefaults(): array
    {
        return [
            'config' => $this->config,
            'auth' => $this->auth,
            'api' => $this->api,
            'libraries' => $this->libraries,
            'media' => $this->media,
            'posters' => $this->posters,
            'stack' => $this->stack,
            'bootCmd' => null,
            'cols' => $this->cols,
            'rows' => $this->rows,
            'toast' => $this->toast,
            'toastTicking' => $this->toastTicking,
            'palette' => $this->palette,
            'theme' => $this->theme,
            'nowPlaying' => $this->nowPlaying,
            'audioFactory' => $this->audioFactory,
            'metricsVisible' => $this->metricsVisible,
            'shimmerPhase' => $this->shimmerPhase,
            'shimmerTicking' => $this->shimmerTicking,
            'facets' => $this->facets,
            'music' => $this->music,
            'books' => $this->books,
            'audiobooks' => $this->audiobooks,
            'photos' => $this->photos,
            'musicArtists' => $this->musicArtists,
            'favorites' => $this->favorites,
            // [review console__shell 024] forwarded, not reset: the boot
            // instance's armSignalTeardown() reference must reach the copy
            // whose init() installs the exit handlers (the vendor dispatches
            // WindowSizeMsg before init(), so init never runs on the boot
            // frame itself).
            'exitSignalProgram' => $this->exitSignalProgram,
            // [review console__shell 004] forwarded like the Program: the copy
            // that answers a quit is never the instance the seam was set on.
            'exitReportDispatcher' => $this->exitReportDispatcher,
        ];
    }

    /**
     * Pick the entry screen from persisted config.
     *
     * @param ?(\Closure(string, ?int): \SugarCraft\Video\AudioPlayer) $audioFactory the music-player factory (a recording fake in tests); null = the production ffplay/mpv factory
     */
    public static function boot(
        Config $config,
        AuthStore $auth,
        ApiClient $api,
        LibrariesStore $libraries,
        MediaStore $media,
        PosterLoader $posters,
        ?\Closure $audioFactory = null,
    ): self {
        // PHP diagnostics (the SyncPlay service, the hub relay, the Workerman
        // bridge and ExceptionSentences all log through error_log()) must land
        // in the app's own log dir before the TUI claims the terminal — the
        // default CLI sink is stderr, i.e. onto the alternate-screen canvas
        // [phlix-console-playback-030].
        self::redirectErrorLogOffTty();

        // Detect and set the terminal locale from $LANG / $LC_ALL / $LC_MESSAGES.
        // Locale::current() resolves the raw environment value onto a catalog
        // shipped in resources/lang/ (es, fr, de, it, pt-br, ja — else en),
        // which affects all Lang::t() calls throughout the app.
        T::setLocale(Locale::current());

        // A crash mid-download leaves a 0600 '<name>.tmp.<hex>' fragment no
        // later operation ever claims. At boot nothing of ours is in flight, so
        // stale fragments are reclaimed here — sweep only inside its own mint
        // shape, never finals, never young fragments [phlix-console-playback-025].
        DownloadService::sweepInterruptedTemporaries();

        // The persisted theme name (if any) maps to a preset; an absent / unknown
        // name falls back to Nocturne (the identity look) via Theme::byName().
        $theme = Theme::byName((string) ($config->theme ?? ''));
        // [S-shell-10 user-visible leg, finding 014] A non-empty miss is
        // disclosed exactly at the apply point: the 'theme.plugin_only' line
        // rides the boot warning (joined into the ONE same-frame toast per
        // [review console__shell #047]). The render verdict is never changed.
        $themeDisclosure = Theme::fallbackDisclosure();

        if (!$config->hasServer()) {
            $screen = ServerScreen::create();

            // [review console__shell #021] On the has-server path the local-file
            // warnings ride BootResolvedMsg; this wizard path never emits that
            // message, so a corrupt-but-present config used to vanish silently.
            // Surface the config's load failure on the wizard's own boot
            // command instead. The token store is deliberately not force-read
            // here — the first restore routes through BootResolvedMsg, where the
            // joined toast covers it.
            $loadWarning = self::appendedToast(
                self::joinedLoadWarning($config->loadError),
                $themeDisclosure,
            );
            $bootCmd = $loadWarning !== null
                ? Cmd::batch($screen->init(), Cmd::send($loadWarning))
                : $screen->init();

            return new self($config, $auth, $api, $libraries, $media, $posters, [['route' => Route::ServerSetup, 'screen' => $screen]], $bootCmd, theme: $theme, audioFactory: $audioFactory);
        }

        // [review phlix-console-shell-038] A previous run may have queued
        // server-side revocations whose local delete succeeded but whose
        // revoke never confirmed. Drain the queue after the normal restore;
        // still-pending rows are surfaced by count, never silently dropped.
        $bootCmd = self::restoreCmd($auth, $api, $config);
        if ($config->pendingRevocations !== []) {
            $bootCmd = Cmd::batch($bootCmd, self::pendingRevocationsCmd($api, $config));
        }
        if ($themeDisclosure !== null) {
            // The disclosure is a synchronous send; the restore/revocation legs
            // above are promises that settle in later frames, so the same-frame
            // toast-stacking law is not engaged.
            $bootCmd = Cmd::batch(Cmd::send(ShowToastMsg::warning($themeDisclosure)), $bootCmd);
        }

        return new self(
            $config,
            $auth,
            $api,
            $libraries,
            $media,
            $posters,
            [],
            $bootCmd,
            theme: $theme,
            audioFactory: $audioFactory,
        );
    }

    /** The off-tty error log's filename inside the app log dir. */
    private const ERROR_LOG_FILE = 'phlix-error.log';

    /**
     * The error log's file mode: diagnostics carry exception text, request
     * fragments and home paths, so the file is owner-only like the vault.
     * PHP's first error_log() append would create it 0666 & ~umask — world
     * readable under the stock 022 — which is why the file is claimed here
     * instead [review console-shell-021].
     */
    private const ERROR_LOG_FILE_MODE = 0o600;

    /**
     * Error-log size cap in bytes when PHLIX_ERROR_LOG_MAX_BYTES is unset or
     * unusable: 1 MiB, disclosed in docs/clients/console.md.
     */
    private const DEFAULT_ERROR_LOG_MAX_BYTES = 1_048_576;

    /**
     * Point PHP's error_log sink at a private, size-bounded file under the app
     * config dir.
     *
     * error_log() is the sanctioned diagnostics surface in this app; with the
     * default CLI sink that stream is stderr, which {@see Program} renders on
     * — a stray warning would splice text into the alternate-screen TUI
     * [phlix-console-playback-030]. Redirecting the sink once at boot sends
     * every later diagnostic to disk instead.
     *
     * Same custody idiom as {@see Config::preparePosterCacheDir()}: 0700 at
     * construction, heal-on-existing, silent-success when the path cannot be
     * honoured — a missed redirect must never block boot, stderr remains the
     * fallback. Silent-success is not muteness: since [review console__shell
     * #022] each @-arm reports its own failure through the sink, so a boot
     * that lost its redirect leaves a trace instead of a mystery.
     * Honouring that promise since [review console__shell #011] requires the
     * catch below: Config::dir() may REFUSE to resolve, and logs are not
     * credentials — the vault refusal stands at the real doors.
     *
     * The two custodies the directory alone did not carry [review
     * console-shell-021]: the FILE is minted 0600 here rather than left to the
     * first append, and its growth is bounded — error_log() only ever appends,
     * so a chatty session could otherwise fill the disk unasked. The bound is
     * PHLIX_ERROR_LOG_MAX_BYTES (default 1 MiB), enforced on boot by
     * truncate-on-exceed rotation.
     */
    private static function redirectErrorLogOffTty(): void
    {
        try {
            $dir = Config::dir() . '/logs';
            if (!is_dir($dir)) {
                // A concurrent boot can win the race, which is why a false
                // return is only a failure when the directory still is not
                // there.
                if (!@mkdir($dir, 0o700, true) && !is_dir($dir)) {
                    error_log('phlix-console: could not create the log directory: ' . $dir);
                }
            }
            if (!is_dir($dir)) {
                return;
            }
            if (!@chmod($dir, 0o700)) {
                error_log('phlix-console: could not tighten the log directory to 0700: ' . $dir);
            }

            $file = $dir . '/' . self::ERROR_LOG_FILE;

            // Cap the log BEFORE the sink moves: an oversized leftover is
            // rotated while error_log() still points at its old target, so the
            // rotation's own failure trace cannot land in the file it is
            // rewriting.
            self::rotateOversizedErrorLog($file);

            // ...and only then claim the file, so the chmod covers the bytes
            // the rotation just wrote as well as a fresh creation.
            self::claimPrivateErrorLogFile($file);

            ini_set('error_log', $file);
        } catch (\Throwable) {
            return;
        }
    }

    /**
     * Create the error log when it is not there yet and pin it to 0600,
     * whether it is brand new or a leftover from an earlier release
     * (heal-on-existing, the same custody idiom as its directory). A file
     * minted here is 0600 AT BIRTH — the umask covers the open-to-chmod
     * window a plain fopen would leave (0666 & ~umask is world-readable under
     * the stock 022).
     *
     * 'ab' never truncates what is already there. chmod-by-path, not fchmod:
     * this estate's PHP build has no fchmod (measured function_exists false).
     */
    private static function claimPrivateErrorLogFile(string $file): void
    {
        $previousUmask = umask(0o177);
        $handle = @fopen($file, 'ab');
        umask($previousUmask);
        if ($handle === false) {
            error_log('phlix-console: could not create the error log file: ' . $file);

            return;
        }
        fclose($handle);

        if (!@chmod($file, self::ERROR_LOG_FILE_MODE)) {
            error_log('phlix-console: could not tighten the error log to 0600: ' . $file);
        }
    }

    /**
     * Truncate-on-exceed rotation, run on boot: a log past the cap keeps its
     * newest lines — the ones whoever opens the file came for — under a banner
     * naming the cut, and the result never exceeds the cap.
     */
    private static function rotateOversizedErrorLog(string $file): void
    {
        clearstatcache(true, $file);
        if (!is_file($file)) {
            return;
        }

        $size = @filesize($file);
        $max = self::errorLogMaxBytes();
        if ($size === false || $size <= $max) {
            return;
        }

        $banner = 'phlix-console: error log rotated on boot, newest bytes kept (cap '
            . 'PHLIX_ERROR_LOG_MAX_BYTES=' . $max . ")\n";
        $tailBudget = $max - strlen($banner);
        $kept = $banner
            . ($tailBudget > 0 ? self::readErrorLogTail($file, $tailBudget) : '');
        if (strlen($kept) > $max) {
            // A cap smaller than any banner: the bound still holds, the
            // disclosure does not.
            $kept = (string) substr($kept, 0, $max);
        }

        if (@file_put_contents($file, $kept) === false) {
            error_log('phlix-console: could not rotate the oversized error log: ' . $file);

            return;
        }
    }

    /**
     * The last $bytes of $file, cut forward to the first complete line so the
     * surviving log never opens mid-line. Empty when the read is refused: a
     * refused tail is a banner-only rotation, never an unbounded log.
     *
     * @param positive-int $bytes
     */
    private static function readErrorLogTail(string $file, int $bytes): string
    {
        $handle = @fopen($file, 'rb');
        if ($handle === false) {
            return '';
        }

        $tail = '';
        try {
            if (fseek($handle, -$bytes, SEEK_END) === 0) {
                $read = fread($handle, $bytes);
                $tail = is_string($read) ? $read : '';
            }
        } finally {
            fclose($handle);
        }

        if ($tail === '') {
            return '';
        }

        $newline = strpos($tail, "\n");

        return $newline === false ? $tail : (string) substr($tail, $newline + 1);
    }

    /**
     * The error-log size cap in bytes: PHLIX_ERROR_LOG_MAX_BYTES when it parses
     * as a positive integer, else the default. getenv() is the one true
     * process-environment read (the idiom of PosterLoader::concurrencyLimit());
     * a junk value is not a licence for an unbounded log, so it falls back.
     */
    private static function errorLogMaxBytes(): int
    {
        $env = getenv('PHLIX_ERROR_LOG_MAX_BYTES');
        if ($env === false || $env === '') {
            return self::DEFAULT_ERROR_LOG_MAX_BYTES;
        }

        $parsed = filter_var($env, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return $parsed !== false ? $parsed : self::DEFAULT_ERROR_LOG_MAX_BYTES;
    }

    /**
     * Config path for user-facing diagnostic labels [review console__shell
     * #011]: the vault trust gate can refuse resolution, so Config::path()
     * may throw even inside a catch arm — and the label must never kill the
     * very toast designed to report that refusal. Falls back to the law,
     * not to a path.
     */
    private static function safeConfigPathLabel(): string
    {
        try {
            return Config::path();
        } catch (\Throwable) {
            return 'a config directory refused by its trust gate';
        }
    }

    public function init(): ?\Closure
    {
        $this->armExitSignals();

        return $this->bootCmd;
    }

    /**
     * Relay the top frame's subscription declarations, replacing the
     * {@see SubscriptionCapable} null default.
     *
     * The Program consults subscriptions on its ACTIVE model and re-runs the
     * reconcile after every update cycle, but {@see Program::activeModel()}
     * only unwraps a {@see ScreenStackCapable} root and its collection walk
     * descends only into {@see Composite}, {@see Panes} and
     * {@see RootModelWithScreenStack} children. This root is a hand-rolled
     * stack implementing plain {@see Model} — none of those — so a screen
     * pushed here could never arm a subscription: its declaration was read by
     * nobody and the arm was structurally dead [review console-admin-030 r1].
     * Forwarding the top frame is what makes the vendor's route reach this
     * app's screens, and it keeps the reconcile's cancellation law intact: pop
     * the screen (or have it drop its own arm) and the declaration disappears
     * from this set, so the live timer is cancelled on the next cycle.
     *
     * Only the top frame is relayed — the screen underneath is not rendered
     * and must not keep ticking. No screen here composes children, so nothing
     * below the top frame is lost by not walking further.
     */
    public function subscriptions(): ?Subscriptions
    {
        return $this->topScreen()?->subscriptions();
    }

    /**
     * Let the real run arm model-side teardown on exit signals. Must be called
     * between Program construction and run() (bin/phlix does); the handlers are
     * installed from {@see init()} because Program::run() installs its own
     * signal arms BEFORE the first init dispatch — re-arming there is what
     * makes ours the last pcntl_signal() word.
     */
    public function armSignalTeardown(Program $program): void
    {
        $this->exitSignalProgram = $program;
    }

    /**
     * The model-side teardown every quit path shares. First every in-flight
     * download is cancelled [console-playback-009] — the response stream is
     * destroyed and its '.tmp.<hex>' unlinked through the service's own
     * fail-closed funnel, so a quit mid-transfer never strands a live socket
     * or a half-written fragment on the way out. Then the exit reports
     * drain (see {@see drainExitReports()}); then EVERY {@see Teardownable}
     * frame on the stack (a player's ffmpeg/ffplay subprocesses) and the
     * App-owned now-playing audio (ffplay/mpv) stop before the process leaves.
     * The walk is whole-stack, not top-only [review console__qa C2]: the palette
     * pushes its target screen ON TOP of the player, so a player is routinely
     * buried at quit time and a top-only tear leaked its subprocesses on every
     * quit path. Concrete teardowns self-guard against double fire
     * ({@see PlayerScreen::teardown()} / the session twins), so any quit path
     * may call this freely — frames that already tore down on pop accept the
     * repeat as a no-op. [review console__shell 046/S-shell-13] teardown is
     * failure-COLLECTING, never failure-propagating: one broken Teardownable
     * must not skip the frames behind it in the walk nor the terminal restore
     * ahead of it, so {@see releaseTeardownables()} gathers each throw and
     * {@see reportTeardownFailures()} reports the batch once through the
     * sanctioned error_log sink. The exit arms stay byte-safe because of this
     * method's total function (see armExitSignals()'s finally-kill belt).
     */
    public function teardownForExit(): void
    {
        $failures = [];

        // Cancel in-flight downloads BEFORE anything else [console-playback-009]:
        // each handle's cancel() drives the service's own fail-closed funnel
        // (idle timer off, file handle closed, '.tmp.<hex>' unlinked, response
        // stream destroyed), and settled downloads are already out of the
        // registry, so a completed file is never disturbed here. No try/catch
        // leg: the sweep is total by construction — every arm it runs is
        // @-guarded or lands inside react's own canceller try/catch, which
        // swallows into an already-settled promise — so it cannot skip the
        // legs behind it the way a throwing screen frame could.
        DownloadService::cancelInFlightDownloads();

        try {
            $this->drainExitReports();
        } catch (\Throwable $e) {
            $failures[] = 'exit-report drain: ' . $e::class . ': ' . $e->getMessage();
        }

        $this->releaseTeardownables($failures);
        self::reportTeardownFailures('exit', $failures);
    }

    /**
     * Emit the final watch reports BEFORE anything is torn down [review
     * console__playback 067]: the signal/Ctrl-C/quit-command arms used to stop
     * subprocesses only, so the server kept the watch session open and the last
     * throttle interval's progress died with the process, while the player's own
     * Esc arm (and the audiobook pause arm) DID persist. Every stack frame that
     * can still report is drained — a live {@see PlayerScreen} fires its exit
     * batch (final progress heartbeat + session end, positions read from the
     * player that is still running) — and an {@see AudiobookSession} still
     * playing saves its position exactly like the pause arm does. Screens
     * already torn down answer with no commands, so quit paths that already
     * flushed through the Esc arm never double-report here.
     *
     * Invoking a report Cmd is only HALF the intent [review console__shell
     * 004]: every exit report is a {@see Cmd::promise()} factory, so the
     * invocation issues the request AND returns a fresh {@see AsyncCmd} — the
     * handle the vendor's Program dispatch arms on the loop (settle →
     * dispatch, reject → ExceptionMsg, timeout). Discarding that return
     * [the shape this drainer shipped] threw away the second half: the
     * teardown intent never reached the dispatcher, so on every quit path the
     * report's arms (including its error surfacing) died unattached. Each
     * factory result is now delivered through {@see deliverExitReport()} —
     * enqueued on the Program before {@see Program::kill()} runs on the
     * signal arm, or into the recording seam on a unit leg. Delivery stays
     * best-effort — the loop is winding down — but "best-effort" now means
     * "handed to the dispatcher and the loop decides", not "dropped on the
     * floor".
     */
    private function drainExitReports(): void
    {
        foreach ($this->stack as $frame) {
            $screen = $frame['screen'];
            if ($screen instanceof PlayerScreen) {
                foreach ($screen->exitReportCmds() as $cmd) {
                    $this->deliverExitReport($cmd());
                }
            }
        }

        $nowPlaying = $this->nowPlaying;
        if ($nowPlaying instanceof AudiobookSession) {
            $this->deliverExitReport(($this->reportProgressCmd($nowPlaying))());
        }
    }

    /**
     * Hand one drained exit report to the dispatcher instead of dropping it
     * [review console__shell 004]. A report Cmd factory returns an
     * {@see AsyncCmd} (the vendor's sentinel Msg); anything else — a Cmd the
     * screens later compose differently — is already spent by its own
     * invocation and is passed on untouched. The live run delivers through
     * {@see Program::send()}, the vendor's public front door: its AsyncCmd
     * arm attaches the promise on the loop (generation-guarded, so a
     * settlement after releaseRuntime() is the vendor's own silent no-op)
     * when the loop still runs, and buffers it as pending otherwise. The
     * {@see $exitReportDispatcher} seam overrides that for a unit leg which
     * must RECORD the delivery instead of watching it enter a loop the test
     * never starts.
     */
    private function deliverExitReport(mixed $report): void
    {
        if (!$report instanceof AsyncCmd) {
            return;
        }

        $dispatcher = $this->exitReportDispatcher;
        if ($dispatcher !== null) {
            $dispatcher($report);

            return;
        }

        $this->exitSignalProgram?->send($report);
    }

    /**
     * Re-arm SIGINT/SIGTERM/SIGHUP (and SIGQUIT) so a signal-driven exit tears
     * the model's
     * subprocesses down before the loop unwinds. The vendor arms route straight
     * to a private stopProgram() (running=false + loop->stop()), and its
     * QuitMsg dispatch arm consumes quit BEFORE {@see update()} — so on
     * `pkill phlix` / a closed terminal the player children were orphaned
     * [review M1: SIGTERM/SIGHUP exit bypasses model teardown]. The handler
     * reads {@see Program::model()} LIVE (copy-on-write keeps screens shared,
     * App frames swapped) and stops via the public {@see Program::kill()},
     * whose body is the same two assignments as the vendor's stopProgram, so
     * run()'s finally still performs the full terminal teardown. Deleting the
     * re-arm outright [review console__shell 007] is NOT viable on this
     * vendor: sugar-core owns no stop-path cleanup hook (its stopProgram and
     * QuitMsg arms are just running=false + loop->stop(), and run()'s finally
     * restores only the TERMINAL), so the model-side subprocess teardown and
     * the SIGQUIT arm would both simply disappear. The 007 residue — no error
     * handling before kill() — is cured per 046: the teardown runs inside a
     * try and kill() rides the finally, so an unexpected throw can never
     * short-circuit the stop and orphan children on a stranded raw terminal.
     * [review console__shell 024] rotates the exit code: the unwind-to-0 the
     * M1 arms produced made a SIGTERMed phlix indistinguishable from a clean
     * quit to every shell and supervisor. After kill(), when the signal
     * interrupted a live run(), the handler restores the terminal ITSELF
     * (the vendor's public releaseTerminal() — teardown + synchronous flush,
     * the same pair run()'s finally pairs, idempotent on its latch) and then
     * re-arms the default disposition and re-raises, so the process DIES by
     * the original signal: 130 for INT, 143 for TERM, 129 for HUP, 131 for
     * QUIT. The restore must ride in the handler because the re-raise kills
     * the process inside it and run()'s finally never unwinds. Cooperative
     * exits (Esc, the Ctrl-C keymap arm, QuitMsg) never enter this handler
     * and still exit 0. The re-raise is inert outside a live run() — a
     * signal number of 0 (the unit legs invoke the closure directly) or an
     * already-stopped loop skips it — and on a posix_kill-less PHAR the
     * kill() belt alone still unwinds to a restored-terminal exit.
     */
    private function armExitSignals(): void
    {
        $program = $this->exitSignalProgram;
        // ext-pcntl is composer-enforced (soft only in PHAR) [CON-S13]: a
        // source install cannot lack it, but a PHAR skips composer's platform
        // check, so this guard is what lets a pcntl-less PHAR boot (minus the
        // teardown). It is not a licence to drop the composer require —
        // RuntimeRequirementsDocsTest pins every pcntl call guarded.
        if ($program === null || !function_exists('pcntl_signal')) {
            return;
        }

        $handler = static function (int $signo = 0) use ($program): void {
            // [review console__shell 024] snapshot whether run() is in
            // flight BEFORE anything stops it: only a signal that interrupted
            // a live loop dies by the signal. wait() answers "already
            // stopped", so its negation is the live-run test — and a direct
            // closure call from a unit leg (signo 0, no loop) must never
            // re-raise inside the test process.
            $inRun = !$program->wait();
            // [review console__shell 046] teardownForExit() is total by design
            // (it collects and reports), so this catch is the outer belt for
            // anything unforeseen around it; the finally is the law — kill()
            // runs no matter what the teardown did or failed to do.
            try {
                $model = $program->model();
                if ($model instanceof App) {
                    $model->teardownForExit();
                }
            } catch (\Throwable $e) {
                error_log('phlix-console: exit teardown aborted with ' . $e::class . ': ' . $e->getMessage());
            } finally {
                $program->kill();
                if ($inRun && $signo > 0) {
                    // [review console__shell 024] restore the terminal first
                    // — the re-raise below kills this process at handler
                    // return, so run()'s finally is never reached and this
                    // releaseTerminal() call is the ONLY restore on the
                    // signal path. teardownTerminal() is latched, so if
                    // posix_kill is missing the later unwind re-enters it as
                    // a byte-safe no-op. Then hand the signal back to its
                    // default disposition and re-raise: the kernel-side
                    // sigaction change applies to the pending self-kill, and
                    // the process dies 128+N like any signal-terminated one.
                    $program->releaseTerminal();
                    pcntl_signal($signo, SIG_DFL);
                    // is_int() belt: getmypid() answers false only in
                    // pathological builds, and posix_kill(0, …) would signal
                    // the whole process group — never take that risk.
                    $pid = getmypid();
                    if (function_exists('posix_kill') && is_int($pid)) {
                        posix_kill($pid, $signo);
                    }
                }
            }
        };

        pcntl_signal(SIGINT, $handler);
        if (defined('SIGTERM')) {
            pcntl_signal(SIGTERM, $handler);
        }
        if (defined('SIGHUP')) {
            pcntl_signal(SIGHUP, $handler);
        }
        // [review m38] Ctrl-\ (SIGQUIT) rides the same class the M1 arms cured
        // for TERM/HUP: the vendor never arms it, and its default disposition
        // exits without run()'s finally — leaving raw mode, a hidden cursor and
        // the alt-screen stranded. Arming our handler routes QUIT through the
        // teardown-then-kill path, so the terminal comes back restored.
        if (defined('SIGQUIT')) {
            pcntl_signal(SIGQUIT, $handler);
        }
    }

    public function update(Msg $msg): array
    {
        if ($msg instanceof KeyMsg && $this->isInterrupt($msg)) {
            // A global Ctrl-C quit must still tear down a screen holding external
            // resources (the player's ffmpeg/ffplay subprocesses) so they don't leak.
            $this->teardownForExit();

            return [$this, Cmd::quit()];
        }

        // A SINGLE chokepoint: whatever the dispatch lands on, if the resulting top
        // screen is a still-loading Loadable, arm the shimmer animation (once). This
        // is how a transition INTO a loading grid (OpenLibrary/Search/…) — or any
        // update that leaves a loading screen on top — starts the skeleton sweep.
        return $this->maybeArmShimmer($this->dispatch($msg));
    }

    /**
     * The per-Msg router. Returns `[nextApp, ?Cmd]`; {@see update()} runs the
     * result through {@see maybeArmShimmer()} so a loading top screen animates.
     *
     * @return array{App, ?\Closure}
     */
    private function dispatch(Msg $msg): array
    {
        if ($msg instanceof WindowSizeMsg) {
            return $this->resized($msg->cols, $msg->rows);
        }

        // [review m40] Symmetry with the paste law: pasteAsKeys strips the
        // \p{C} rune category, but the vendor InputReader surfaces bytes it
        // does not decode as control KEYS — 0x00, 0x1C-0x1F, 0x7F — as plain
        // Char KeyMsgs (ctrl:false), which passed every M-CONSOLE-65 gate and
        // rendered raw into text surfaces (proven: `› <1C><00><1F>` in the
        // palette filter row). The vendor cannot be patched (vendor-patches
        // policy), so the guard lives at the one choke point all Char
        // consumers route through: control bytes are filtered out of a typed
        // rune exactly as they are out of a pasted one, and a keystroke whose
        // content vanishes is dropped.
        if ($msg instanceof KeyMsg && $msg->type === KeyType::Char && preg_match('/\p{C}/u', $msg->rune) === 1) {
            $printable = preg_replace('/\p{C}/u', '', $msg->rune) ?? '';
            if ($printable === '') {
                return [$this, null];
            }
            $msg = new KeyMsg(KeyType::Char, $printable, alt: $msg->alt, ctrl: $msg->ctrl, shift: $msg->shift);
        }

        // A bracketed paste arrives as ONE PasteMsg (sugar-core InputReader.php:124)
        // while every text surface in this app — palette, Search, FilterBar, the
        // SyncPlay room name, the sugar-forms fields — consumes only Char/Space
        // KeyMsgs, so an untranslated PasteMsg is a silent no-op [review
        // console__tuispec M44]. Replay it as the same key sequence the terminal
        // emits for the identical characters typed.
        if ($msg instanceof PasteMsg) {
            return [$this, self::pasteAsKeys($msg->content)];
        }

        // While the command palette is open it captures all keystrokes (it is a
        // modal); non-key messages (async results, ticks) still flow through.
        if ($this->palette !== null && $msg instanceof KeyMsg) {
            return $this->handlePaletteKey($this->palette, $msg);
        }
        // [CON-3] Modifier-chord choke — run AHEAD of the palette/search gates
        // [phlix-console-shell-024]: screen key arms match on the rune alone
        // (`y` confirms, `q` quits), and a terminal reports Ctrl-Y / Alt-Q with
        // that same rune — so no gate may consume a raw chord either. Sitting
        // below the gates, an Alt+':' / Alt+'/' chord opened the palette/search
        // through the gates' rune-only match before the choke ever ran; the
        // predicates now reject alt as well (parity with the `?` gate,
        // [phlix-console-shell-029]) and this placement makes the class
        // structurally impossible. Ctrl-C never reaches here (the interrupt arm
        // in update() runs first); Ctrl-K is the one chord these gates
        // legitimately consume, exempted only while the palette is available —
        // logged out it is choked, or delivered to an opted-in screen, exactly
        // as it was when this arm sat below the gates.
        if (
            $msg instanceof KeyMsg && $this->isModifierChord($msg)
            && !($this->isPaletteToggle($msg) && $this->paletteAndSearchAvailable())
            && !$this->topTakesModifierChords()
        ) {
            return [$this, null];
        }

        // The palette + global search are meaningless before login (every action
        // needs a session), and on the pre-login auth forms `:`/`/` are literal
        // characters of a server URL / credentials. So all three triggers are
        // GATED on an authenticated session: while logged out the keys fall
        // through to the top screen (the form) and type normally.
        if ($this->paletteAndSearchAvailable()) {
            // Ctrl-K opens the palette from any screen; `:` also opens it, unless
            // the top screen captures text (where `:` should type).
            if ($msg instanceof KeyMsg && ($this->isPaletteToggle($msg) || $this->isColonPaletteOpen($msg))) {
                return $this->openPalette();
            }
            // `/` opens global search, unless the top screen captures it (a screen
            // with its own filter, or the player where a search overlay would
            // orphan playback).
            if ($msg instanceof KeyMsg && $this->isSearchKey($msg)) {
                return $this->openSearch();
            }
            // `?` opens the key reference [CON-17] under the same capture rule
            // as `/` (a typed field keeps its `?`); never stacked on itself.
            if ($msg instanceof KeyMsg && $this->isKeyHelpKey($msg)) {
                return $this->openKeyHelp();
            }
        }

        if ($msg instanceof BootResolvedMsg) {
            // When the server-persisted settings were fetched during restore, apply
            // them before routing so Browse renders with the correct theme/interval.
            if ($msg->user !== null && $msg->mergedConfig !== null) {
                $next = $this->withConfig($msg->mergedConfig)->goBrowse($msg->user);
            } else {
                $next = $msg->user !== null ? $this->goBrowse($msg->user) : $this->goLogin(null);
            }

            // [review console__shell #047] A config file — or token file — that
            // exists but could not be honoured warns at boot: once, and without
            // ever clobbering it [review console__qa m-3; CON-36 for the token
            // file]. Both failures JOIN into one toast: two warnings dispatched
            // in the same frame land in the same toast slot and the second
            // overwrites the first. Surfaced on EVERY resolved boot — a restore
            // failure's own toast must not mute the local-file law
            // [review console__shell #021].
            $loadWarning = self::joinedLoadWarning($this->config->loadError, $this->auth->tokenLoadError());

            // Surface any toast accumulated during the boot sequence (e.g., a
            // merge or fetch failure that was silently degraded to local config).
            if ($msg->toast !== null) {
                return [$next[0], Cmd::batch($next[1], Cmd::send($msg->toast), $loadWarning !== null ? Cmd::send($loadWarning) : null)];
            }

            if ($loadWarning !== null) {
                return [$next[0], Cmd::batch($next[1], Cmd::send($loadWarning))];
            }

            return $next;
        }
        // [review console__srphp, M-CONSOLE-59] the per-Msg delegate ladder is
        // folded into self::msgHandlers(): one exact-class lookup replaces the
        // 63 `if ($msg instanceof ...)` arms this used to carry. What remains
        // above is real control flow (window/paste/boot + the KeyMsg gates),
        // what follows is the top-screen fallback.
        $handler = self::msgHandlers()[$msg::class] ?? null;
        if ($handler !== null) {
            return $handler($this, $msg);
        }

        // [review console-screens-012] A terminal download Msg belongs to the
        // DetailScreen that OWNS the media id, not to whatever frame happens to
        // be on top: press 'd', cover the screen, and the completion that lands
        // while covered must still release the buried frame's busy marker — the
        // top-screen-only routing dropped it, so 'd' stayed dead-keyed on
        // re-entry and the stale progress row kept rendering. Route by id
        // through the stack; a terminal no frame owns (the owner was popped for
        // good) keeps the fallback, where no arm consumes it.
        if ($msg instanceof DownloadCompleteMsg || $msg instanceof DownloadFailedMsg) {
            $routed = $this->routeDownloadTerminal($msg);
            if ($routed !== null) {
                return $routed;
            }
        }

        // Anything else (keys, focus, async results) → the active (top) screen.
        $top = $this->topScreen();
        if ($top !== null) {
            [$screen, $cmd] = $top->update($msg);

            return [$this->withTopScreen($screen), $cmd];
        }

        return [$this, null];
    }

    /**
         * [review console__srphp, M-CONSOLE-59] the per-Msg delegate ladder, folded.
         *
         * One entry per message class replaces the ~66 near-identical
         * `if ($msg instanceof ...)` arms {@see self::dispatch()} used to carry: what
         * remains in the ladder is only real control flow (the WindowSize, Paste and
         * BootResolved bespoke arms, the palette/search KeyMsg gates, the top-screen
         * fallback). Keys are EXACT classes — every folded Msg is final with zero
         * subclasses in the estate, so class-string lookup reproduces the instanceof
         * chain arm-for-arm. The assert() bodies are type narrowing for the analyser
         * (free at runtime with zend.assertions=-1); closures live in App scope, so
         * the private handlers stay private. Memoized in a static: built once.
         *
         * @return array<class-string<Msg>, \Closure(App, Msg): array{App, ?\Closure}>
         */
    private static function msgHandlers(): array
    {
        /** @var array<class-string<Msg>, \Closure(App, Msg): array{App, ?\Closure}>|null $handlers */
        static $handlers = null;

        if ($handlers !== null) {
            return $handlers;
        }

        $requestLogout = static fn (App $app, Msg $msg): array => $app->requestLogout();
        return $handlers = [
        SubmitServerMsg::class => static function (App $app, Msg $msg): array {
            assert($msg instanceof SubmitServerMsg);

            return $app->onServerSubmitted($msg->url);
        },
            SubmitLoginMsg::class => static function (App $app, Msg $msg): array {
                assert($msg instanceof SubmitLoginMsg);

                return $app->onLoginSubmitted($msg->username, $msg->password);
            },
            LoginDoneMsg::class => static function (App $app, Msg $msg): array {
                assert($msg instanceof LoginDoneMsg);

                return $app->goBrowse($msg->user);
            },
            LoginFailedMsg::class => static function (App $app, Msg $msg): array {
                assert($msg instanceof LoginFailedMsg);

                return $app->goLogin($msg->reason, prefillUsername: $msg->username);
            },
            OpenRegisterMsg::class => static function (App $app, Msg $msg): array {
                assert($msg instanceof OpenRegisterMsg);

                return $app->goRegister(null);
            },
            OpenLoginMsg::class => static function (App $app, Msg $msg): array {
                assert($msg instanceof OpenLoginMsg);

                return $app->goLogin(null);
            },
            SubmitRegisterMsg::class => static function (App $app, Msg $msg): array {
                assert($msg instanceof SubmitRegisterMsg);

                return $app->onRegisterSubmitted($msg->username, $msg->email, $msg->password);
            },
            RegisterSucceededMsg::class => static function (App $app, Msg $msg): array {
                assert($msg instanceof RegisterSucceededMsg);

                return $app->goBrowse($msg->user);
            },
            RegisterFailedMsg::class => static function (App $app, Msg $msg): array {
                assert($msg instanceof RegisterFailedMsg);

                return $app->goRegister($msg->reason);
            },
            SessionExpiredMsg::class => static function (App $app, Msg $msg): array {
                assert($msg instanceof SessionExpiredMsg);

                return $app->goLogin($msg->reason);
            },
            OpenLibraryMsg::class => static function (App $app, Msg $msg): array {
                assert($msg instanceof OpenLibraryMsg);

                return $app->openLibrary($msg->libraryId, $msg->name, $msg->kind, $msg->itemCount);
            },
            OpenAlbumMsg::class => static function (App $app, Msg $msg): array {
                assert($msg instanceof OpenAlbumMsg);

                return $app->openAlbum($msg->album);
            },
            OpenMusicArtistsMsg::class => static fn (App $app, Msg $msg): array => $app->openMusicArtists(),
            OpenMusicAlbumsMsg::class => static fn (App $app, Msg $msg): array => $app->openMusicAlbums(),
            OpenMusicForArtistMsg::class => static function (App $app, Msg $msg): array {
                assert($msg instanceof OpenMusicForArtistMsg);

                return $app->openMusicForArtist($msg->artistName);
            },
            OpenBookMsg::class => static function (App $app, Msg $msg): array {
                assert($msg instanceof OpenBookMsg);

                return $app->openBook($msg->mediaId, $msg->title);
            },
            OpenAudiobookMsg::class => static function (App $app, Msg $msg): array {
                assert($msg instanceof OpenAudiobookMsg);

                return $app->openAudiobook($msg->mediaId, $msg->title);
            },
            OpenPhotoAlbumMsg::class => static function (App $app, Msg $msg): array {
                assert($msg instanceof OpenPhotoAlbumMsg);

                return $app->openPhotoAlbum($msg->album);
            },
            OpenPhotoMsg::class => static function (App $app, Msg $msg): array {
                assert($msg instanceof OpenPhotoMsg);

                return $app->openPhoto($msg->album, $msg->index);
            },
            OpenPhotosMsg::class => static fn (App $app, Msg $msg): array => $app->openPhotos(),
            OpenBooksMsg::class => static fn (App $app, Msg $msg): array => $app->openBooks(),
            OpenAudiobooksMsg::class => static fn (App $app, Msg $msg): array => $app->openAudiobooks(),
            OpenDetailMsg::class => static function (App $app, Msg $msg): array {
                assert($msg instanceof OpenDetailMsg);

                // A playlist/collection id is not a media id: the kind routes
                // the push to the membership screen fed by
                // GET /api/v1/collections/{id} [S-console-once-14]. The match
                // is total over DetailEntityKind [S-msg-007] — every case is
                // named, so a container id can never fall through to the
                // media-detail fetch behind a silent default.
                return match ($msg->kind) {
                    DetailEntityKind::Playlist,
                    DetailEntityKind::Collection => $app->openPlaylistDetail($msg->mediaId, $msg->name),
                    DetailEntityKind::Media => $app->openDetail($msg->mediaId, $msg->name),
                };
            },
            OpenSearchMsg::class => static fn (App $app, Msg $msg): array => $app->openSearch(),
            OpenKeyHelpMsg::class => static fn (App $app, Msg $msg): array => $app->openKeyHelp(),
            OpenSettingsMsg::class => static fn (App $app, Msg $msg): array => $app->openSettings(),
            OpenStatsMsg::class => static fn (App $app, Msg $msg): array => $app->openStats(),
            OpenRecommendationsMsg::class => static fn (App $app, Msg $msg): array => $app->openRecommendations(),
            OpenWatchHistoryMsg::class => static fn (App $app, Msg $msg): array => $app->openWatchHistory(),
            OpenFavoritesMsg::class => static fn (App $app, Msg $msg): array => $app->openFavorites(),
            OpenPlaylistsMsg::class => static fn (App $app, Msg $msg): array => $app->openPlaylists(),
            OpenCollectionsMsg::class => static fn (App $app, Msg $msg): array => $app->openCollections(),
            OpenServersMsg::class => static fn (App $app, Msg $msg): array => $app->openServers(),
            OpenSharedWithMeMsg::class => static fn (App $app, Msg $msg): array => $app->openSharedWithMe(),
            OpenInviteLinksMsg::class => static fn (App $app, Msg $msg): array => $app->openInviteLinks(),
            OpenFederationSharesMsg::class => static fn (App $app, Msg $msg): array => $app->openFederationShares(),
            OpenDeviceSessionsMsg::class => static fn (App $app, Msg $msg): array => $app->openDeviceSessions(),
            SwitchServerMsg::class => static function (App $app, Msg $msg): array {
                assert($msg instanceof SwitchServerMsg);

                return $app->onServerSwitch($msg->serverId);
            },
            AddServerMsg::class => static function (App $app, Msg $msg): array {
                assert($msg instanceof AddServerMsg);

                return $app->onServerAdd($msg->url, $msg->label, $msg->hubId);
            },
            RemoveServerMsg::class => static function (App $app, Msg $msg): array {
                assert($msg instanceof RemoveServerMsg);

                return $app->onServerRemove($msg->serverId);
            },
            OpenAdminMsg::class => static fn (App $app, Msg $msg): array => $app->openAdmin(),
            OpenAdminSectionMsg::class => static function (App $app, Msg $msg): array {
                assert($msg instanceof OpenAdminSectionMsg);

                return $app->openAdminSection($msg->section);
            },
            OpenAdminPluginDetailMsg::class => static function (App $app, Msg $msg): array {
                assert($msg instanceof OpenAdminPluginDetailMsg);

                return $app->openPluginDetail($msg->name);
            },
            OpenAdminUserProfilesMsg::class => static function (App $app, Msg $msg): array {
                assert($msg instanceof OpenAdminUserProfilesMsg);

                return $app->openUserProfiles($msg->userId, $msg->userLabel);
            },
            OpenAdminParentalControlsMsg::class => static function (App $app, Msg $msg): array {
                assert($msg instanceof OpenAdminParentalControlsMsg);

                return $app->openParentalControls($msg->profileId, $msg->profileName);
            },
            OpenAdminPluginCatalogMsg::class => static fn (App $app, Msg $msg): array => $app->openPluginCatalog(),
            SettingsSavedMsg::class => static function (App $app, Msg $msg): array {
                assert($msg instanceof SettingsSavedMsg);

                return $app->saveSettings($msg->themeId, $msg->slideshowInterval);
            },
            PlayTrackMsg::class => static function (App $app, Msg $msg): array {
                assert($msg instanceof PlayTrackMsg);

                return $app->playTrack($msg->album, $msg->index);
            },
            TrackResolvedMsg::class => static function (App $app, Msg $msg): array {
                assert($msg instanceof TrackResolvedMsg);

                return $app->onTrackResolved($msg->album, $msg->index, $msg->url);
            },
            NowPlayingTickMsg::class => static function (App $app, Msg $msg): array {
                assert($msg instanceof NowPlayingTickMsg);

                return $app->onNowPlayingTick($msg->epoch);
            },
            ToggleAudioMsg::class => static fn (App $app, Msg $msg): array => $app->toggleAudio(),
            AudioSkipMsg::class => static function (App $app, Msg $msg): array {
                assert($msg instanceof AudioSkipMsg);

                return $app->skipAudio($msg->delta);
            },
            StopAudioMsg::class => static fn (App $app, Msg $msg): array => $app->stopAudio(),
            ToggleMetricsMsg::class => static fn (App $app, Msg $msg): array => [$app->withMetricsVisible(!$app->metricsVisible), null],
            PlayAudiobookMsg::class => static function (App $app, Msg $msg): array {
                assert($msg instanceof PlayAudiobookMsg);

                return $app->playAudiobook($msg->audiobook, $msg->chapters, $msg->startMs);
            },
            AudiobookTickMsg::class => static function (App $app, Msg $msg): array {
                assert($msg instanceof AudiobookTickMsg);

                return $app->onAudiobookTick($msg->epoch);
            },
            PlayRequestedMsg::class => static function (App $app, Msg $msg): array {
                assert($msg instanceof PlayRequestedMsg);

                return $app->openPlayer($msg->item);
            },
            CastRequestedMsg::class => static function (App $app, Msg $msg): array {
                assert($msg instanceof CastRequestedMsg);

                return $app->openCast($msg->item);
            },
            PlayNextMsg::class => static function (App $app, Msg $msg): array {
                // Replace the current player frame with the next episode's (binge
                // without growing the stack): pop the ended player (tears it down)
                // then push a fresh one beneath the same detail. The seed hands
                // the fresh player where the leaving hunt resolved, so its own
                // hunt opens there instead of re-walking the season from zero
                // [S-playback-022, finding console-playback-028].
                assert($msg instanceof PlayNextMsg);

                return $app->popScreen()->openPlayer($msg->item, $msg->seed);
            },
            NavigateBackMsg::class => static fn (App $app, Msg $msg): array => [$app->popScreen(), null],
            GoHomeMsg::class => static fn (App $app, Msg $msg): array => $app->goHome(),
            RequestLogoutMsg::class => $requestLogout,
            RequestQuitMsg::class => static fn (App $app, Msg $msg): array => $app->requestQuit(),
            PaletteLibrariesLoadedMsg::class => static function (App $app, Msg $msg): array {
                assert($msg instanceof PaletteLibrariesLoadedMsg);

                return $app->onPaletteLibraries($msg->libraries);
            },
            ShowToastMsg::class => static function (App $app, Msg $msg): array {
                assert($msg instanceof ShowToastMsg);

                return $app->showToast($msg);
            },
            ToastPruneTickMsg::class => static fn (App $app, Msg $msg): array => $app->onToastTick(),
            ShimmerTickMsg::class => static fn (App $app, Msg $msg): array => $app->onShimmerTick(),
        ];
    }

    public function view(): string|View
    {
        $view = $this->baseView();
        // A graphics-mode player frame carries its pixel blob on one OPAQUE first
        // line: newline-indexed compositing (the HUD splice, the bar's bottom-row
        // splice, the palette canvas) would sever the DCS/APC payload mid-blob or
        // replace the whole frame. The screen opts out via {@see LineAligned};
        // boxes then ride absolute cursor moves ({@see \Phlix\Console\Ui\Graft}),
        // and the vendor toast compositor — which splits lines and cannot be told
        // otherwise — is skipped while such a frame is on top.
        $topScreen = $this->topScreen();
        $opaqueFrame = $topScreen instanceof LineAligned && !$topScreen->isLineAligned();
        // An http:// active server is the user's choice, but the credential
        // exposure must not be a one-shot toast they can scroll away from: the
        // banner rides the top border of every ordinary frame [review
        // console__secaudit, M-CONSOLE-52]. Graphics frames opt out (their line
        // zero is a pixel payload, like every other newline-indexed splice).
        if (!$opaqueFrame && $this->insecureActiveServer()) {
            $view = $this->withInsecureBanner($view);
        }
        // The diagnostic HUD sits in the top-left UNDER everything else: drawn over
        // the base but before the now-playing bar + the modals.
        if ($this->metricsVisible) {
            $view = MetricsOverlay::render(
                $view,
                $this->metricsLines(),
                $this->cols,
                $this->rows,
                $this->theme,
                $opaqueFrame,
            );
        }
        // The App owns the playback audio (music OR audiobook), so a persistent
        // now-playing bar is composited onto the bottom row of every screen
        // (replacing the chrome's last line) — playback stays visible as the user
        // navigates. It is drawn AFTER the HUD so the bar always wins the bottom
        // row even on a very short terminal where the (taller) HUD reaches it. The
        // palette + toasts then layer ON TOP of both.
        if ($this->nowPlaying !== null) {
            $view = $this->compositeNowPlayingBar($view, $this->nowPlaying, $opaqueFrame);
        }
        // The command palette dims + centers its box over the screen; toasts then
        // float over everything (palette included).
        if ($this->palette !== null) {
            $view = $this->palette->render($view, $opaqueFrame);
        }

        // Toast anchor [finding phlix-console-shell-029]: the SyncPlay room box
        // is spliced into the TOP-RIGHT corner of the player frame, so an alert
        // anchored at the same corner paints over the room name, member count
        // and sync status a party host must keep reading. While the top screen
        // occupies that corner, the toast host drops to the vertical middle of
        // the same right rail — clear of the overlay above it, of the top-left
        // HUD, and of the centred palette box.
        $toastHost = $topScreen instanceof PlayerScreen && $topScreen->syncPlayRoomName() !== null
            ? $this->toast->withPosition(Position::MiddleRight)
            : $this->toast;

        // The toast layer is a no-op (returns the background unchanged) when nothing
        // is queued. On an opaque graphics frame it is skipped outright: sugar-toast
        // splices its boxes into newline-indexed rows (its own splitLines canvas),
        // which would cut through the blob payload — the vendor offers no graft
        // path, so queued toasts wait out the graphics frame rather than corrupt it.
        $frame = $opaqueFrame
            ? $view
            : $this->compositeToasts($view, $toastHost);

        // In a pixel-graphics mode the poster cells carry overlay markers; hand
        // the loader's image layer to the runtime so it paints the blobs on top
        // (an empty layer — inline modes — leaves the frame a plain string).
        $images = $this->posters->imageLayer();

        return $images === [] ? $frame : new View($frame, images: $images);
    }

    /**
     * Replace the bottom row of $view with $nowPlaying's bar, ANSI-safe. The
     * chrome renders exactly $rows lines, so the last line is the status row; we
     * swap just that one line and leave every line above untouched (a precise,
     * non-corrupting line-replace — overlays composite over the result).
     * `explode("\n", …)` always yields at least one element, so the last-line
     * index is always valid.
     *
     * On an opaque graphics frame ($opaqueFrame) there is no addressable bottom
     * LINE — the frame's single line holds the blob plus the player's
     * absolute-move chrome, and replacing it would erase the video. The bar is
     * instead written onto the LAST SCREEN ROW with an absolute cursor move +
     * line erase (the graphicsChrome idiom); it emits after the chrome's own
     * status write, so the bar still wins the bottom row.
     */
    private function compositeNowPlayingBar(string $view, NowPlayingSession $nowPlaying, bool $opaqueFrame = false): string
    {
        $bar = NowPlayingBar::render($nowPlaying, max(1, $this->cols), $this->theme);

        if ($opaqueFrame) {
            return $view . Ansi::cursorTo(max(1, $this->rows), 1) . Ansi::eraseLine() . $bar;
        }

        $lines = explode("\n", $view);
        $lines[count($lines) - 1] = $bar;

        return implode("\n", $lines);
    }

    /**
     * Rows the standard {@see Chrome::frame()} layout spends on chrome above and
     * below its content panel: outer border + header + spacing gap + panel border
     * = 4 per edge (the same "kept in sync with frame()'s layout" law as
     * {@see Chrome::CHROME_HEIGHT}).
     */
    private const TOAST_CHROME_ROWS = 4;

    /** Columns the same layout spends on each rail: outer border + panel border. */
    private const TOAST_CHROME_COLS = 2;

    /**
     * Composite the toast layer onto the frame [finding CONSOLE-SCREENS-QA-004,
     * S-screens-037]. sugar-toast anchors its boxes to the canvas it is handed,
     * so handing it the whole frame made a top-anchored alert paint straight over
     * the outer border — the `╭───╮` row (and, under an http server, the
     * `auth.insecure_warning` banner spliced into it by {@see
     * withInsecureBanner()}) plus the `│ Phlix · …` header, with the box's own
     * rail landing on the panel's `│` column. On a frame carrying the standard
     * chrome geometry the boxes are now anchored to the CONTENT INTERIOR instead:
     * the panel's body rectangle is lifted out row by row with the cell-aware
     * {@see Width::takeAnsi()}/{@see Width::dropAnsi()} slicers (the same seam
     * sugar-style's Canvas pastes overlays through), handed to the vendor as a
     * canvas of its own — so the vendor's placement, fold-to-fit and SGR handling
     * stay in charge — and spliced back between the rails it came from. Every
     * chrome row and rail therefore keeps its bytes. A frame the shape check does
     * not recognise (a bespoke layout, the now-playing bar replacing the bottom
     * row) keeps the stock full-canvas composite byte-for-byte rather than being
     * force-inset.
     */
    private function compositeToasts(string $view, Toast $toastHost): string
    {
        // Empty or fully-expired queue: Toast::View is a no-op, and skipping the
        // splice keeps a toast-free frame's bytes exactly as they were.
        if (!$toastHost->hasActiveAlert()) {
            return $view;
        }

        $interior = $this->contentInterior($view);
        if ($interior === null) {
            return $toastHost->View($view, max(1, $this->cols), max(1, $this->rows));
        }

        [$x, $y, $w, $h] = [$interior['x'], $interior['y'], $interior['w'], $interior['h']];
        $lines = explode("\n", $view);

        // Lift the body columns out of each interior row (the real screen content,
        // so the alert still floats over it) and composite the vendor onto that
        // pane-sized canvas.
        $pane = [];
        for ($r = 0; $r < $h; $r++) {
            $body = Width::takeAnsi($lines[$y + $r], $x + $w);
            $pane[] = Width::dropAnsi($body, $x);
        }
        $composited = explode("\n", $toastHost->View(implode("\n", $pane), $w, $h));

        // Splice each composited body row back between the rails it was lifted
        // from: the left rails up to column $x, the (exactly $w-cell) body, then
        // the right rails from column $x + $w — so the box can never overwrite a
        // border cell, and the row width is preserved even where a wide glyph
        // straddles the pane's edge.
        for ($r = 0; $r < $h; $r++) {
            $line = $lines[$y + $r];
            $body = Width::padRight(Width::truncateAnsi($composited[$r] ?? '', $w), $w);
            $lines[$y + $r] = Width::takeAnsi($line, $x) . $body . Width::dropAnsi($line, $x + $w);
        }

        return implode("\n", $lines);
    }

    /**
     * The content panel's body rectangle inside this frame, or null when the
     * frame is not standard chrome. Detected by shape, never assumed — the same
     * arm-aware border read {@see withInsecureBanner()} uses: the outer border row
     * opens and closes with the arm's corner runes, and the content panel's own
     * border sits one cell in on row {@see TOAST_CHROME_ROWS} - 1 (mirrored at the
     * bottom). Each recognised edge yields its inset; the recognised panel border
     * is what fixes the body's columns (one cell of outer border + one of panel
     * rail per side). Anything else — a screen drawing its own layout, the
     * too-small notice, a bar replacing the last row — reports the edge as plain
     * canvas, and a frame with nothing recognised at all falls back to the stock
     * composite.
     *
     * @return ?array{x:int,y:int,w:int,h:int}
     */
    private function contentInterior(string $view): ?array
    {
        $border = Theme::frameBorder();
        $lines = explode("\n", $view);
        $n = count($lines);
        if ($n < self::TOAST_CHROME_ROWS * 2 + 1) {
            return null;
        }

        $outerTop = str_starts_with($lines[0], $border->topLeft)
            && str_ends_with($lines[0], $border->topRight);
        $outerBottom = str_starts_with($lines[$n - 1], $border->bottomLeft)
            && str_ends_with($lines[$n - 1], $border->bottomRight);
        $panelTop = str_starts_with($lines[self::TOAST_CHROME_ROWS - 1], $border->left . $border->topLeft)
            && str_ends_with($lines[self::TOAST_CHROME_ROWS - 1], $border->topRight . $border->right);
        $panelBottom = str_starts_with($lines[$n - self::TOAST_CHROME_ROWS], $border->left . $border->bottomLeft)
            && str_ends_with($lines[$n - self::TOAST_CHROME_ROWS], $border->bottomRight . $border->right);

        $y = $outerTop && $panelTop ? self::TOAST_CHROME_ROWS : 0;
        $bottom = $outerBottom && $panelBottom ? self::TOAST_CHROME_ROWS : 0;
        if ($y === 0 && $bottom === 0) {
            return null;
        }

        $w = max(1, $this->cols) - 2 * self::TOAST_CHROME_COLS;
        if ($w < 1) {
            // Degenerate width: the pane has no body columns to anchor into.
            return null;
        }
        // The height needs no floor: the row-count guard above leaves $n at least
        // 2 * TOAST_CHROME_ROWS + 1, and the insets sum to at most 2 * that, so
        // $h = $n - $y - $bottom is always at least one row.
        $h = $n - $y - $bottom;

        return ['x' => self::TOAST_CHROME_COLS, 'y' => $y, 'w' => $w, 'h' => $h];
    }

    /**
     * The diagnostic HUD's `Label  value` lines — runtime metrics + current app
     * state, all read straight off the live App + PHP (no counters / no timing).
     * The labels are padded to a common width so the values line up.
     *
     * @return list<string>
     */
    private function metricsLines(): array
    {
        $mem = memory_get_usage(true) / 1048576;
        $peak = memory_get_peak_usage(true) / 1048576;

        $topFrame = $this->topFrame();
        $route = $topFrame !== null ? $topFrame['route']->name : '—';

        return [
            self::metric('Mem', sprintf('%.1f / %.1f MB', $mem, $peak)),
            self::metric('Term', $this->cols . '×' . $this->rows),
            self::metric('Route', $route),
            self::metric('Depth', (string) count($this->stack)),
            self::metric('Theme', $this->theme->name),
            self::metric('Audio', $this->audioMetric()),
        ];
    }

    /** The `Audio` HUD value: `idle`, or `music|audiobook: <title>` (+ paused). */
    private function audioMetric(): string
    {
        $np = $this->nowPlaying;
        if ($np === null) {
            return 'idle';
        }

        $kind = $np instanceof AudiobookSession ? 'audiobook' : 'music';
        $suffix = $np->paused() ? ' (paused)' : '';

        return $kind . ': ' . $np->title() . $suffix;
    }

    /**
     * One padded `Label  value` HUD row: the label column is a fixed 7 cells so
     * the values line up and even the widest label (5 chars) keeps a 2-space gap.
     */
    private static function metric(string $label, string $value): string
    {
        return str_pad($label, 7) . $value;
    }

    private function baseView(): string
    {
        $top = $this->topScreen();
        if ($top !== null) {
            // Apply the active theme then the breadcrumb trail (both known only to
            // the App) transiently, just before the top screen renders its chrome —
            // each is a clone-mutate that leaves the stacked screen untouched. Under
            // Nocturne withTheme() is a render no-op, so the frame is unchanged.
            $rendered = $top;
            if ($rendered instanceof Themed) {
                $rendered = $rendered->withTheme($this->theme);
            }
            if ($rendered instanceof Breadcrumbed) {
                $rendered = $rendered->withCrumbs($this->breadcrumbTrail());
            }
            // The shimmer phase reaches a loading screen the same transient way: the
            // App owns the animation clock, so it hands the current phase to a
            // Shimmering top screen just before it renders its skeleton body.
            if ($rendered instanceof Shimmering) {
                $rendered = $rendered->withShimmerPhase($this->shimmerPhase);
            }

            /** @var string $body Phlix screens always render a string body */
            $body = $rendered->view();

            return $body;
        }

        // Loading: no active screen.
        return Chrome::frame(Lang::t('boot.connecting'), "\n  " . Lang::t('boot.connecting_body'), '', $this->cols, $this->rows, theme: $this->theme);
    }

    /**
     * The breadcrumb labels of the stacked breadcrumbed frames, root-first
     * (Home › Movies › The Matrix › Season 1 › …).
     *
     * @return list<string>
     */
    private function breadcrumbTrail(): array
    {
        $trail = [];
        foreach ($this->stack as $frame) {
            $screen = $frame['screen'];
            if ($screen instanceof Breadcrumbed) {
                $trail[] = $screen->crumbLabel();
            }
        }

        return $trail;
    }

    // ---- toasts --------------------------------------------------------

    /** @return array{App, ?\Closure} */
    private function showToast(ShowToastMsg $msg): array
    {
        $toast = $this->toast->alert($msg->type, $msg->message);
        // A burst of toasts shares one prune loop: only arm a tick if none is
        // already in flight (the pending tick reschedules from the full queue).
        $cmd = $this->toastTicking ? null : $this->toastTickCmd($toast);

        return [$this->withToast($toast, true), $cmd];
    }

    /** @return array{App, ?\Closure} */
    private function onToastTick(): array
    {
        $toast = $this->toast->pruneExpired();
        if ($toast->secondsUntilNextExpiry() !== null) {
            return [$this->withToast($toast, true), $this->toastTickCmd($toast)];
        }

        // Nothing left to expire — stop the loop (a later toast re-arms it).
        return [$this->withToast($toast, false), null];
    }

    private function toastTickCmd(Toast $toast): \Closure
    {
        // An active queue always reports an expiry (every toast is added with the
        // host's default duration); TOAST_DURATION is a defensive fallback only.
        $delay = $toast->secondsUntilNextExpiry() ?? self::TOAST_DURATION;

        return Cmd::tick($delay, static fn (): Msg => new ToastPruneTickMsg());
    }

    private function withToast(Toast $toast, bool $ticking): self
    {
        return $this->copyWith([
            'toast' => $toast,
            'toastTicking' => $ticking,
        ]);
    }

    // ---- shimmer (loading-skeleton animation) --------------------------
    //
    // The loading grids show an animated shimmer skeleton driven by a phase the
    // App advances on a tick. The tick is GATED — armed only while a Loadable top
    // screen is loading, stopped the moment it isn't — and SINGLE-CHAIN: a
    // $shimmerTicking flag (mirroring $toastTicking) means a burst of updates on a
    // loading screen can never start a second heartbeat. The pattern is the toast
    // prune tick relocated to the loading-skeleton animation.

    /** Wrap-around modulus for the phase counter (keeps it a small bounded int). */
    private const SHIMMER_PHASE_MODULUS = 100_000;

    /** Whether the top screen is a {@see Loadable} that is still loading. */
    private function topIsLoading(): bool
    {
        $top = $this->topScreen();

        return $top instanceof Loadable && $top->isLoading();
    }

    private function insecureActiveServer(): bool
    {
        $url = $this->config->activeServer()?->url;

        return $url !== null && Config::isInsecureUrl($url);
    }

    /**
     * Splice the `auth.insecure_warning` catalog sentence into the rendered
     * frame's top border — rebuilding that rule at the same display width so
     * every screen keeps its chrome. The border is no longer hard-coded
     * rounded: it reads {@see Theme::frameBorder()}, the same border set
     * Chrome::frame() hands the vendor, so an ASCII terminal keeps its banner
     * on a '+---+' frame instead of losing it to a shape check that only the
     * Unicode arm passes [review console-once-017 r1, major]. Frames that do
     * not open with the arm's own border rune (a bespoke layout) are left
     * untouched rather than mangled; the entry-screen warnings and the
     * save-time toast still cover the choice.
     */
    private function withInsecureBanner(string $view): string
    {
        $border = Theme::frameBorder();
        $lines = explode("\n", $view);
        if ($lines[0] === '' || !str_starts_with($lines[0], $border->topLeft)) {
            return $view;
        }

        $cols = max(1, $this->cols);
        $label = Width::truncate(Lang::t('auth.insecure_warning'), max(4, $cols - 6));
        $dashes = $cols - 4 - Width::string($label);
        if ($dashes < 1) {
            return $view; // Degenerate width: the shape check above already saved the frame.
        }

        $lines[0] = $border->topLeft . ' ' . $label . ' ' . str_repeat($border->top, $dashes) . $border->topRight;

        return implode("\n", $lines);
    }

    /**
     * If the update is about to leave a still-loading Loadable on top and no
     * shimmer tick is in flight, flip $shimmerTicking on and BATCH a shimmer tick
     * onto the outgoing Cmd (never dropping it). Otherwise the pair passes through
     * unchanged — so a tick can't start twice (single chain) and never runs while
     * nothing is loading (gated). Called at the single {@see update()} chokepoint.
     *
     * @param array{App, ?\Closure} $result the [app, cmd] the dispatch produced
     * @return array{App, ?\Closure}
     */
    private function maybeArmShimmer(array $result): array
    {
        [$app, $cmd] = $result;
        if (!$app->topIsLoading() || $app->shimmerTicking || !Motion::enabled($app->config->noMotion)) {
            return $result;
        }

        $armed = $app->withShimmer($app->shimmerPhase, true);
        $tick = self::shimmerTickCmd();

        return [$armed, $cmd === null ? $tick : Cmd::batch($cmd, $tick)];
    }

    /**
     * One shimmer frame: advance the phase, then re-arm WHILE a Loadable top
     * screen is still loading (keeping $shimmerTicking true) or STOP otherwise
     * (clear $shimmerTicking, no re-arm — a later transition into a loading screen
     * re-arms via {@see maybeArmShimmer()}). Mirrors {@see onToastTick()}.
     *
     * @return array{App, ?\Closure}
     */
    private function onShimmerTick(): array
    {
        $phase = ($this->shimmerPhase + 1) % self::SHIMMER_PHASE_MODULUS;

        if ($this->topIsLoading()) {
            return [$this->withShimmer($phase, true), self::shimmerTickCmd()];
        }

        return [$this->withShimmer($phase, false), null];
    }

    private static function shimmerTickCmd(): \Closure
    {
        return Cmd::tick(self::SHIMMER_INTERVAL, static fn (): Msg => new ShimmerTickMsg());
    }

    /** A copy carrying the shimmer animation $phase + whether its tick is in flight. */
    private function withShimmer(int $phase, bool $ticking): self
    {
        return $this->copyWith([
            'shimmerPhase' => $phase,
            'shimmerTicking' => $ticking,
        ]);
    }

    // ---- command palette -----------------------------------------------

    /**
     * Whether the command palette and global search are available — i.e. an
     * authenticated session exists. They are gated on this because every palette
     * action needs a session, and on the pre-login auth screens (server URL /
     * login) the `:`/`/` keys are literal characters the user must be able to
     * type. The {@see AuthStore} user is null on the ServerSetup + Login screens
     * and set after login/restore (cleared on logout) — exactly the "logged in"
     * signal, the same one the Admin palette gate already reads.
     */
    private function paletteAndSearchAvailable(): bool
    {
        return $this->auth->currentUser() !== null;
    }

    private function isModifierChord(KeyMsg $msg): bool
    {
        return ($msg->type === KeyType::Char || $msg->type === KeyType::Space)
            && ($msg->ctrl || $msg->alt);
    }

    /**
     * Does the top screen legitimately consume ctrl/alt-modified text keys
     * (a typed-buffer screen that opted in, or a field currently edited)?
     */
    private function topTakesModifierChords(): bool
    {
        $top = $this->topScreen();
        if ($top instanceof TakesModifierChords) {
            return true;
        }

        return $top instanceof HostsTextInput && $top->isEditingText();
    }

    private function isPaletteToggle(KeyMsg $msg): bool
    {
        return $msg->type === KeyType::Char && $msg->rune === 'k' && $msg->ctrl;
    }

    private function isColonPaletteOpen(KeyMsg $msg): bool
    {
        // Alt is rejected for parity with the `?` gate [phlix-console-shell-029]:
        // a terminal reports Alt-':' with the bare rune, and a chord must not
        // pop the palette.
        return $msg->type === KeyType::Char
            && $msg->rune === ':'
            && !$msg->ctrl
            && !$msg->alt
            && !$this->topCapturesPrintables();
    }

    /**
     * Do the top screen's own keys own `/` and `:` right now [review
     * console__a11y, CU-007]? Either the whole screen is marked
     * {@see CapturesSlash} (its own filter/search, or the player, where an
     * overlay would orphan playback), or the screen hosts a focused text
     * {@see HostsTextInput} input — while a field is being typed into, the
     * printable characters belong to the field, not to a global overlay.
     */
    private function topCapturesPrintables(): bool
    {
        $top = $this->topScreen();
        if ($top instanceof CapturesSlash) {
            return true;
        }

        return $top instanceof HostsTextInput && $top->isEditingText();
    }

    /** @return array{App, ?\Closure} */
    private function openPalette(): array
    {
        $palette = CommandPalette::open($this->staticActions(), $this->cols, $this->rows);

        // Augment with a "Go to <library>" action per library once they load.
        return [$this->withPalette($palette), $this->fetchPaletteLibraries()];
    }

    /** @return array{App, ?\Closure} */
    private function handlePaletteKey(CommandPalette $palette, KeyMsg $msg): array
    {
        if ($this->isPaletteToggle($msg) || $msg->type === KeyType::Escape) {
            return [$this->withPalette(null), null];
        }
        if ($msg->type === KeyType::Enter) {
            $action = $palette->selectedAction();
            $closed = $this->withPalette(null);

            return $action !== null ? [$closed, Cmd::send($action->msg)] : [$closed, null];
        }
        if ($msg->type === KeyType::Up) {
            return [$this->withPalette($palette->up()), null];
        }
        if ($msg->type === KeyType::Down) {
            return [$this->withPalette($palette->down()), null];
        }
        // Paging keys scroll the palette list instead of being swallowed
        // [finding phlix-console-shell-029]: the box shows a windowed slice of
        // the actions, so PageUp/PageDown jump one window and Home/End jump to
        // the ends — the same movement law the grid screens already honour.
        if ($msg->type === KeyType::PageUp) {
            return [$this->withPalette($palette->pageUp()), null];
        }
        if ($msg->type === KeyType::PageDown) {
            return [$this->withPalette($palette->pageDown()), null];
        }
        if ($msg->type === KeyType::Home) {
            return [$this->withPalette($palette->first()), null];
        }
        if ($msg->type === KeyType::End) {
            return [$this->withPalette($palette->last()), null];
        }
        if ($msg->type === KeyType::Backspace) {
            return [$this->withPalette($palette->backspace()), null];
        }
        // Modifier-free typing only [review console__tuispec, M-CONSOLE-65]:
        // ctrl/alt combos carry commands, not text — the rune the terminal
        // reports under a modifier must not land in the filter buffer.
        if ($msg->type === KeyType::Space && !$msg->ctrl && !$msg->alt) {
            return [$this->withPalette($palette->type(' ')), null];
        }
        if ($msg->type === KeyType::Char && $msg->rune !== '' && !$msg->ctrl && !$msg->alt) {
            return [$this->withPalette($palette->type($msg->rune)), null];
        }

        // Any other key is swallowed — the palette is modal while open.
        return [$this, null];
    }

    /** @return list<PaletteAction> */
    private function staticActions(): array
    {
        $actions = [
            new PaletteAction(Lang::t('palette.search'), new OpenSearchMsg()),
            new PaletteAction(Lang::t('palette.home'), new GoHomeMsg()),
            new PaletteAction(Lang::t('palette.settings'), new OpenSettingsMsg()),
            new PaletteAction(Lang::t('palette.keys'), new OpenKeyHelpMsg()),
            new PaletteAction(Lang::t('palette.watch_history'), new OpenWatchHistoryMsg()),
            new PaletteAction(Lang::t('palette.favorites'), new OpenFavoritesMsg()),
            new PaletteAction(Lang::t('palette.photos'), new OpenPhotosMsg()),
            new PaletteAction(Lang::t('palette.books'), new OpenBooksMsg()),
            new PaletteAction(Lang::t('palette.audiobooks'), new OpenAudiobooksMsg()),
            new PaletteAction(Lang::t('palette.music_artists'), new OpenMusicArtistsMsg()),
            new PaletteAction(Lang::t('palette.music_albums'), new OpenMusicAlbumsMsg()),
            new PaletteAction(Lang::t('palette.recommendations'), new OpenRecommendationsMsg()),
            new PaletteAction(Lang::t('palette.playlists'), new OpenPlaylistsMsg()),
            new PaletteAction(Lang::t('palette.collections'), new OpenCollectionsMsg()),
            new PaletteAction(Lang::t('palette.servers'), new OpenServersMsg()),
            new PaletteAction(Lang::t('palette.shared_with_me'), new OpenSharedWithMeMsg()),
            new PaletteAction(Lang::t('palette.invite_links'), new OpenInviteLinksMsg()),
            new PaletteAction(Lang::t('palette.federation_shares'), new OpenFederationSharesMsg()),
            new PaletteAction(Lang::t('palette.device_sessions'), new OpenDeviceSessionsMsg()),
            // The metrics / HUD overlay is toggled from the palette (no global key,
            // so no conflict); the label flips with the current visibility.
            new PaletteAction(
                $this->metricsVisible ? Lang::t('palette.hide_metrics') : Lang::t('palette.show_metrics'),
                new ToggleMetricsMsg()
            ),
        ];
        // The admin-only screens are offered ONLY to an admin user — the gate is
        // the restored/current user's is_admin flag. A non-admin (or logged-out)
        // palette never sees them. [review console__enduser #3, CU-021] Stats
        // joined Admin here: its data comes from /api/v1/admin/stats/* through
        // AdminClient, so advertising it to every member promised a screen their
        // account could never load (a guaranteed error toast).
        if ($this->auth->currentUser()?->isAdmin === true) {
            $actions[] = new PaletteAction(Lang::t('palette.stats'), new OpenStatsMsg());
            $actions[] = new PaletteAction(Lang::t('palette.admin'), new OpenAdminMsg());
        }
        // Playback controls are universal (no key conflict) — surfaced in the
        // palette only while a session (music or audiobook) is playing, so they
        // reach the App-owned audio from any screen.
        if ($this->nowPlaying !== null) {
            $actions[] = new PaletteAction(
                $this->nowPlaying->paused() ? Lang::t('palette.resume_playback') : Lang::t('palette.pause_playback'),
                new ToggleAudioMsg(),
            );
            $actions[] = new PaletteAction(Lang::t('palette.stop_playback'), new StopAudioMsg());
            // Next / previous track ride the same seam as the album screen's
            // n / p keys: an AudioSkipMsg of ±1. MUSIC-only — skipAudio is a
            // no-op for an audiobook session, so the actions follow the seam.
            if ($this->nowPlaying instanceof MusicSession) {
                $actions[] = new PaletteAction(Lang::t('palette.next_track'), new AudioSkipMsg(1));
                $actions[] = new PaletteAction(Lang::t('palette.prev_track'), new AudioSkipMsg(-1));
            }
        }
        $actions[] = new PaletteAction(Lang::t('palette.sign_out'), new RequestLogoutMsg());
        $actions[] = new PaletteAction(Lang::t('palette.quit'), new RequestQuitMsg());

        return $actions;
    }

    private function isKeyHelpKey(KeyMsg $msg): bool
    {
        return $msg->type === KeyType::Char
            && $msg->rune === '?'
            && !$msg->ctrl
            && !$msg->alt
            && !$this->topCapturesPrintables()
            && !($this->topScreen() instanceof KeyHelpScreen);
    }

    /** @return array{App, ?\Closure} */
    private function openKeyHelp(): array
    {
        if ($this->topScreen() instanceof KeyHelpScreen) {
            return [$this, null];
        }

        return [$this->push(Route::KeyHelp, new KeyHelpScreen($this->cols, $this->rows)), null];
    }

    private function isSearchKey(KeyMsg $msg): bool
    {
        // Alt is rejected for parity with the `?` gate [phlix-console-shell-029]:
        // Alt-'/' reports the bare rune and must not open global search.
        return $msg->type === KeyType::Char
            && $msg->rune === '/'
            && !$msg->ctrl
            && !$msg->alt
            && !$this->topCapturesPrintables();
    }

    /**
     * Cap on characters replayed per PasteMsg — not per physical paste. The
     * framework chunker splits anything larger than its 1MiB paste buffer
     * (InputReader MAX_PASTE_BYTES, InputReader.php:57, surfaced by
     * surfaceOversizePaste at :467) into several PasteMsgs, so a hostile
     * multi-megabyte clipboard replays at most this many keys per chunk: the
     * total stays proportional to the paste, each dispatch bounded. Legit
     * text-surface pastes (URLs, tokens, queries) never reach one chunk's
     * cap; the tail of each chunk that does is dropped.
     */
    private const MAX_PASTE_REPLAY_KEYS = 4096;

    /**
     * Translate a bracketed-paste payload into the KeyMsg stream an identical
     * typed input produces.
     *
     * Line endings are FLATTENED (never replayed as Enter — a clipboard blob
     * ending in \n must not submit a half-filled form), tabs dropped (never a
     * focus jump), and every remaining control/invisible format char (bidi
     * overrides, zero-width) stripped — secrets and URLs must not carry them
     * silently. The space rune becomes KeyType::Space, mirroring exactly what
     * InputReader emits for a typed 0x20 (InputReader.php:499); everything
     * else printable is KeyType::Char. Consequence: paste behavior is key-
     * for-key identical to typing, including every capture gate — '/' and ':'
     * search/palette hijacks skip screens implementing CapturesSlash (the
     * ServerScreen/ServersScreen/Login/Register/Search/Library/Player/
     * Recommendations surfaces) and screens whose focused field is being typed
     * into ({@see HostsTextInput}), so pasting "https://…" into the server
     * field types it char-by-char into the field.
     */
    private static function pasteAsKeys(string $content): ?\Closure
    {
        // Byte-level pass first: the framework's default sanitizer keeps
        // \t \n \r (Sanitize::untrusted), and str_replace needs no /u.
        $flat = str_replace(["\r\n", "\n", "\r", "\t"], '', $content);
        if (preg_match('//u', $flat) !== 1) {
            // Malformed UTF-8 makes every /u pattern fail to null — repair to
            // U+FFFD placeholders before the Unicode sweep (fail-closed, never
            // fall back to the hostile bytes).
            $flat = mb_convert_encoding($flat, 'UTF-8', 'UTF-8');
        }
        $printable = preg_replace('/\p{C}/u', '', $flat) ?? '';
        // Slice FIRST, split second [S-shell-032]: mb_substr counts
        // codepoints (encoding pinned per the console__shell-035 law), so
        // the full mb_str_split runs only on the ≤ MAX_PASTE_REPLAY_KEYS
        // prefix the replay can actually use — a hostile 1 MiB chunk no
        // longer mints a million-rune array to throw away.
        $runes = mb_str_split(mb_substr($printable, 0, self::MAX_PASTE_REPLAY_KEYS, 'UTF-8'), 1, 'UTF-8');

        $cmds = [];
        foreach ($runes as $rune) {
            $cmds[] = Cmd::send($rune === ' '
                ? new KeyMsg(KeyType::Space, rune: ' ')
                : new KeyMsg(KeyType::Char, rune: $rune));
        }

        return $cmds === [] ? null : Cmd::batch(...$cmds);
    }

    private function fetchPaletteLibraries(): \Closure
    {
        return Cmd::promise(fn () => $this->libraries->all()->then(
            static fn (array $libraries): Msg => new PaletteLibrariesLoadedMsg($libraries),
            // A rejection is never silent [finding phlix-console-shell-029]:
            // the reason goes to the error log and the user gets exactly ONE
            // toast naming it (the static actions stay in place — the palette
            // itself keeps working, so this is a notice, not a refusal).
            static function (\Throwable $e): Msg {
                error_log('phlix-console: palette libraries fetch failed: ' . $e->getMessage());

                return ShowToastMsg::error(Lang::t('palette.libraries_failed'));
            },
        ));
    }

    /**
     * @param list<Library> $libraries
     * @return array{App, ?\Closure}
     */
    private function onPaletteLibraries(array $libraries): array
    {
        if ($this->palette === null) {
            return [$this, null]; // the palette was closed before the fetch resolved
        }

        $actions = [];
        foreach ($libraries as $library) {
            $actions[] = new PaletteAction(Lang::t('palette.go_to', ['name' => $library->name]), new OpenLibraryMsg($library->id, $library->name, LibraryKind::fromWire($library->type), $library->itemCount));
        }
        foreach ($this->staticActions() as $action) {
            $actions[] = $action;
        }

        return [$this->withPalette($this->palette->withActions($actions)), null];
    }

    private function withPalette(?CommandPalette $palette): self
    {
        return $this->copyWith([
            'palette' => $palette,
        ]);
    }

    // ---- transitions ---------------------------------------------------

    /**
     * Persist the chosen server and hand the session over to it.
     *
     * Every returned model carries $newConfig [review console__srphp, CU-003] —
     * the same instance that was written to disk. withStack() alone copies the
     * OLD $this->config, which kept the first-setup session on a roster-less
     * view: the insecure-server banner never fired, and the next saveSettings
     * derived from the stale config and rewrote config.json with the roster
     * emptied. The sibling mutators (onServerAdd / onServerRemove /
     * saveSettings) already re-install their saved Config; this now matches.
     *
     * @return array{App, ?\Closure}
     */
    private function onServerSubmitted(string $url): array
    {
        $url = Config::normalizeUrl($url);
        if ($url === '') {
            return $this->goServerSetup(Lang::t('server.url_prompt'));
        }

        // Pre-seeded so the catch arm keeps the last known-good config when the
        // mutation itself throws; a pure save failure still carries the choice.
        $newConfig = $this->config;
        try {
            $newConfig = $this->config->withServerUrl($url);
            $newConfig->save();
        } catch (\Throwable $e) {
            $toast = ShowToastMsg::warning(ExceptionSentences::contextOnly(
                Lang::t('server.save_url_failed'),
                $e,
                'save server URL to ' . self::safeConfigPathLabel(),
            ));
            $this->api->setBaseUrl($url);
            // The (id, URL) pair moves together [review console__secaudit #1 /
            // CU-004]: bind the auth store to the roster entry this config just
            // selected (or reselected), so restore() keys persistence to it.
            $this->auth->setCurrentServer($newConfig->activeServerId);

            return [$this->withStack([])->withConfig($newConfig), Cmd::batch(Cmd::send($toast), self::restoreCmd($this->auth, $this->api, $newConfig))];
        }
        $this->api->setBaseUrl($url);
        $this->auth->setCurrentServer($newConfig->activeServerId);
        $restore = self::restoreCmd($this->auth, $this->api, $newConfig);

        // Saving an http:// server stays possible but never silent [review
        // console__secaudit, M-CONSOLE-52]: name the exposure at the moment of
        // the choice, and the persistent banner in view() keeps naming it.
        // A TLS server keeps the plain restore Cmd untouched.
        if (!Config::isInsecureUrl($url)) {
            return [$this->withStack([])->withConfig($newConfig), $restore];
        }

        return [$this->withStack([])->withConfig($newConfig), Cmd::batch($restore, Cmd::send(ShowToastMsg::warning(
            Lang::t('auth.insecure_warning'),
        )))];
    }

    /** @return array{App, ?\Closure} */
    private function goServerSetup(?string $error): array
    {
        $screen = ServerScreen::create($error, $this->cols, $this->rows);

        return [$this->replace(Route::ServerSetup, $screen), $screen->init()];
    }

    /** @return array{App, ?\Closure} */
    private function onLoginSubmitted(string $username, string $password): array
    {
        $cmd = Cmd::promise(fn () => $this->auth->login($username, $password)->then(
            static fn (AuthUser $user): Msg => new LoginDoneMsg($user),
            fn (\Throwable $error): Msg => new LoginFailedMsg($this->friendlyError($error), $username),
        ));

        // The LoginScreen already shows its "signing in" state.
        return [$this, $cmd];
    }

    /** @return array{App, ?\Closure} */
    private function goBrowse(AuthUser $user, ?Config $config = null): array
    {
        $config ??= $this->config;
        // Authenticated re-entry is an actor boundary: every authenticated
        // entry passes through here (boot restore, login, register), so the
        // WHOLE App-held store family is swept before the App-shared caches
        // are handed to BrowseScreen — a fresh login must never serve a row
        // the previous actor had cached, not just the favorites list
        // [review console-api-010]. Repeat opens inside one session still
        // ride the TTL: this runs only on auth transitions, never on
        // navigation [phlix-console-api-006].
        $this->invalidateAllStores();
        $screen = new BrowseScreen(
            $user,
            $this->libraries,
            $this->media,
            $this->favorites,
            $this->posters,
            $this->api->baseUrl(),
            cols: $this->cols,
            rows: $this->rows,
        );

        return [$this->replace(Route::Browse, $screen, $config), $screen->init()];
    }

    /** @return array{App, ?\Closure} */
    private function goLogin(?string $error, ?Config $config = null, string $prefillUsername = ''): array
    {
        $config ??= $this->config;
        // [review console-shell-013] No insecureServer argument: the App's
        // withInsecureBanner() splice in view() is the single owner of the
        // persistent auth.insecure_warning on every ordinary frame, so the
        // login screen must not paint the sentence a second time.
        $screen = LoginScreen::create(
            $error,
            $this->cols,
            $this->rows,
            prefillUsername: $prefillUsername,
        );

        return [$this->replace(Route::Login, $screen, $config), $screen->init()];
    }

    /** @return array{App, ?\Closure} */
    private function goRegister(?string $error): array
    {
        $active = $this->config->activeServer();
        $screen = RegisterScreen::create(
            $error,
            $this->cols,
            $this->rows,
            insecureServer: $active !== null && Config::isInsecureUrl($active->url),
        );

        return [$this->replace(Route::Register, $screen), $screen->init()];
    }

    /** @return array{App, ?\Closure} */
    private function onRegisterSubmitted(string $username, string $email, string $password): array
    {
        $cmd = Cmd::promise(fn () => $this->api->register($username, $email, $password)->then(
            static fn (AuthResult $result): Msg => new RegisterSucceededMsg($result->user),
            function (\Throwable $error): Msg {
                // Security: never echo the password in any error message.
                // Map server errors to user-friendly messages.
                $reason = $error instanceof ApiError
                    ? match (true) {
                        // Username already taken (409 Conflict)
                        $error->statusCode === 409 => Lang::t('auth.register_taken'),
                        // [S-shell-22 / phlix-console-shell-050] Read the structured wire code,
                        // not the prose. The current server answers approval-mode registration
                        // with 202 {status:'pending'} (ApiClient::register surfaces it as a
                        // 202-status ApiError) and disabled self-service with 403
                        // {code:'auth.signups_disabled'}; the auth.account_* family rides the
                        // same envelope. Server copy is English server-side, so the code is the
                        // localizable signal — the old 'approval' sniff stays as fallback only.
                        $error->statusCode === 202
                            && ($error->body['status'] ?? null) === 'pending' => Lang::t('auth.register_pending'),
                        $error->statusCode === 403 => match ($error->body['code'] ?? null) {
                            'auth.account_pending' => Lang::t('auth.register_pending'),
                            'auth.signups_disabled',
                            'auth.account_disabled' => Lang::t('auth.register_disabled'),
                            default => stripos($error->getMessage(), 'approval') !== false
                                ? Lang::t('auth.register_pending')
                                : Lang::t('auth.register_disabled'),
                        },
                        // Password too weak — server message contains "password" hint
                        $error->statusCode === 400 && stripos($error->getMessage(), 'password') !== false
                            => Lang::t('auth.register_weak_password'),
                        default => ExceptionSentences::sentence($error, 'auth.register'),
                    }
                    : Lang::t('auth.register_failed');

                return new RegisterFailedMsg($reason);
            },
        ));

        // The RegisterScreen already shows its "creating account" state.
        return [$this, $cmd];
    }

    /**
     * Pop the stack back to its root (the browse home).
     *
     * @return array{App, ?\Closure}
     */
    private function goHome(): array
    {
        $app = $this;
        while ($app->stackDepth() > 1) {
            $app = $app->popScreen();
        }

        return [$app, null];
    }

    /**
     * Sweep every cache the App holds as a property: the library/media/facets
     * stores plus the paged-store family and favorites. Three callers share
     * this one belt — {@see onServerSwitch()} (a page fetched from the old
     * server must never render on the new one [phlix-console-api-006]),
     * {@see requestLogout()} and {@see goBrowse()} (an actor change must
     * never serve the previous user's rows [review console-api-010]).
     */
    private function invalidateAllStores(): void
    {
        $this->libraries->invalidate();
        $this->media->invalidate();
        $this->facets->invalidate();
        $this->music->invalidate();
        $this->books->invalidate();
        $this->audiobooks->invalidate();
        $this->photos->invalidate();
        $this->musicArtists->invalidate();
        $this->favorites->invalidate();
    }

    /** @return array{App, ?\Closure} */
    private function requestLogout(): array
    {
        // Server-side teardown first, while the bearer is still live: the
        // server now ships a real logout (and the hub its JSON twin), and a
        // local-only drop left every minted JWT valid until its expiry window
        // [review console__secaudit #2 / CU-004]. The revoke REQUEST is issued
        // before the local drop because the Authorization header is captured
        // from the live client token at send time.
        $bundle = $this->api->token();
        $row = $bundle === null ? null : self::revocationRow($this->api->baseUrl(), $bundle->accessToken);
        try {
            $revoke = $bundle === null ? null : $this->api->logoutAt($this->api->baseUrl(), $bundle);
        } catch (\Throwable $e) {
            $revoke = \React\Promise\reject($e);
        }

        // Local teardown is unconditional — a dead server must never strand
        // the session here. Drop the stored token so the next launch shows
        // login, then go there.
        $this->auth->logout();

        // The bearer is not the only actor-scoped state: every App-held cache
        // goes with it, so no row fetched for this user can render after the
        // next one signs in [review console-api-010]. goBrowse() sweeps again
        // on re-entry, so the belt survives even a reordered logout path.
        $this->invalidateAllStores();

        // [review phlix-console-shell-038] Queue the revoke BEFORE the local
        // drop is allowed to stand: if this run dies (or the server is
        // unreachable) before confirming, the next boot drains the queue
        // instead of silently leaving the bearer live with no record.
        $config = $this->config;
        if ($row !== null) {
            // $row is null whenever $bundle is — the bearer is in hand here.
            self::persistQueuedRevocation($row, $bundle->accessToken);
            $config = $config->withPendingRevocations(
                self::revocationQueueRow($config->pendingRevocations, $row['server_url'], $row['token_ref']),
            );
        }

        [$app, $init] = $this->goLogin(null, $config);
        if ($revoke === null) {
            return [$app, $init];
        }

        // Failure is disclosed, never silent: the user IS signed out locally;
        // the server-side session rides its token expiry until it can be
        // revoked.
        return [$app, Cmd::batch($init, Cmd::promise(
            static fn (): PromiseInterface => $revoke->then(
                static function (array $_) use ($row): ?Msg {
                    // Confirmed gone: take the row off the queue [038].
                    if ($row !== null) {
                        self::settleQueuedRevocations([$row]);
                    }

                    return null;
                },
                static function (\Throwable $e) use ($row): Msg {
                    self::finishQueuedRevocation($row, $e);

                    return ShowToastMsg::warning(Lang::t('auth.signout_revoke_failed'));
                },
            ),
        ))];
    }

    /** @return array{App, ?\Closure} */
    private function requestQuit(): array
    {
        // Mirror the Ctrl-C path: tear down a Teardownable top screen (the
        // player's ffmpeg/ffplay) before quitting so nothing leaks.
        $this->teardownForExit();

        return [$this, Cmd::quit()];
    }

    /** @return array{App, ?\Closure} */
    private function openLibrary(string $libraryId, string $name, LibraryKind $kind = LibraryKind::Unknown, int $itemCount = 0): array
    {
        // Library kind decides the screen [S-msg-007]: the match is TOTAL
        // over LibraryKind — every case routes explicitly and the unknown
        // type takes its own logged arm, so nothing falls through to the
        // poster grid in silence anymore. Music gets the album list; book
        // the lazy-cover grid; audiobook and photo their stores; movie /
        // series / video the virtualized poster grid.
        return match ($kind) {
            LibraryKind::Music => $this->pushMusicLibrary(),
            LibraryKind::Book => $this->pushBookLibrary($libraryId, $name, $itemCount),
            LibraryKind::Audiobook => $this->pushAudiobookLibrary($libraryId, $name),
            LibraryKind::Photo => $this->pushPhotoLibrary($libraryId, $name),
            LibraryKind::Movie,
            LibraryKind::Series,
            LibraryKind::Video => $this->pushPosterGridLibrary($libraryId, $name),
            LibraryKind::Unknown => $this->pushUnknownLibrary($libraryId, $name),
        };
    }

    /** @return array{App, ?\Closure} */
    private function pushMusicLibrary(): array
    {
        $screen = new MusicScreen($this->music, cols: $this->cols, rows: $this->rows);

        return [$this->push(Route::Music, $screen), $screen->init()];
    }

    /** @return array{App, ?\Closure} */
    private function pushBookLibrary(string $libraryId, string $name, int $itemCount): array
    {
        // The App-held BooksStore (no per-open construction) lets a re-open
        // within the TTL ride the cache; the library's item count seeds the
        // grid total (the /books endpoint sends none).
        $screen = new BooksScreen(
            $this->books,
            $this->posters,
            $this->api->baseUrl(),
            $libraryId,
            $name,
            $itemCount,
            cols: $this->cols,
            rows: $this->rows,
        );

        return [$this->push(Route::Books, $screen), $screen->init()];
    }

    /** @return array{App, ?\Closure} */
    private function pushAudiobookLibrary(string $libraryId, string $name): array
    {
        // The App-held AudiobooksStore (no per-open construction, like
        // BooksStore); the screen pages lazily, fetching one
        // viewport-plus-overscan window via AudiobooksStore::ensureRange()
        // and extending it on scroll.
        $screen = new AudiobooksScreen(
            $this->audiobooks,
            $libraryId,
            $name,
            cols: $this->cols,
            rows: $this->rows,
        );

        return [$this->push(Route::Audiobooks, $screen), $screen->init()];
    }

    /** @return array{App, ?\Closure} */
    private function pushPhotoLibrary(string $libraryId, string $name): array
    {
        // The App-held PhotosStore (no per-open construction, like
        // BooksStore); the store fetches every album (each with its photos and
        // signed thumbnails) in one call, so the screen needs no item count.
        $screen = new PhotosScreen(
            $this->photos,
            $this->posters,
            $this->api->baseUrl(),
            $libraryId,
            $name,
            cols: $this->cols,
            rows: $this->rows,
        );

        return [$this->push(Route::Photos, $screen), $screen->init()];
    }

    /** @return array{App, ?\Closure} */
    private function pushPosterGridLibrary(string $libraryId, string $name): array
    {
        $screen = new LibraryScreen(
            $libraryId,
            $name,
            $this->media,
            $this->facets,
            $this->posters,
            $this->api->baseUrl(),
            cols: $this->cols,
            rows: $this->rows,
        );

        return [$this->push(Route::Library, $screen), $screen->init()];
    }

    /** @return array{App, ?\Closure} */
    private function pushUnknownLibrary(string $libraryId, string $name): array
    {
        // An unrecognised server type never routes dark [S-msg-007]: this
        // explicit arm logs the surprise, then opens the generic poster
        // grid — LibraryScreen pages media by library id whatever the type
        // claims — so browsing fails open, visibly, where the old chain
        // failed open in silence.
        LibraryKind::logUnknownOpen($libraryId);

        return $this->pushPosterGridLibrary($libraryId, $name);
    }

    /** @return array{App, ?\Closure} */
    private function openAlbum(Album $album): array
    {
        // The AlbumScreen is now a pure list that EMITS play/control Msgs; the
        // App owns the music audio (MusicSession), so the screen needs no store /
        // base URL / audio factory.
        $screen = new AlbumScreen($album, cols: $this->cols, rows: $this->rows);

        return [$this->push(Route::Album, $screen), $screen->init()];
    }

    /** @return array{App, ?\Closure} */
    private function openMusicArtists(): array
    {
        $screen = new MusicArtistsScreen(
            $this->musicArtists,
            cols: $this->cols,
            rows: $this->rows,
        );

        return [$this->push(Route::MusicArtists, $screen), $screen->init()];
    }

    /** @return array{App, ?\Closure} */
    private function openMusicForArtist(string $artistName): array
    {
        // ArtistAlbumsStore stays per-open: its cache is bound to one artist,
        // so an App field could not serve a second artist without holding a
        // map that a server switch would have to sweep anyway — the store's
        // TTL window keeps repeat visits to the SAME artist cheap [006].
        $screen = new ArtistAlbumsScreen(
            new ArtistAlbumsStore($this->api, $artistName),
            $artistName,
            cols: $this->cols,
            rows: $this->rows,
        );

        return [$this->push(Route::MusicArtistAlbums, $screen), $screen->init()];
    }

    /** @return array{App, ?\Closure} */
    private function openBook(string $id, string $title): array
    {
        // The App-held BooksStore (shared with BooksScreen, so the grid page a
        // row came from is already cached) — the detail fetches the signed
        // cover/download URLs the grid's list rows lack.
        $screen = new BookDetailScreen(
            $this->books,
            $this->posters,
            $this->api->baseUrl(),
            $id,
            $title,
            cols: $this->cols,
            rows: $this->rows,
        );

        return [$this->push(Route::BookDetail, $screen), $screen->init()];
    }

    /** @return array{App, ?\Closure} */
    private function openAudiobook(string $id, string $title): array
    {
        // The App-held AudiobooksStore (shared with AudiobooksScreen, so the
        // list page is already cached) — the detail fetches the chapter list
        // and the signed stream URL the list lacks.
        // The screen is now a pure chapter list that EMITS play/control Msgs; the
        // App owns the audiobook audio (AudiobookSession), so the screen needs no
        // base URL / audio factory and is no longer Teardownable.
        $screen = new AudiobookDetailScreen(
            $this->audiobooks,
            $id,
            $title,
            cols: $this->cols,
            rows: $this->rows,
        );

        return [$this->push(Route::AudiobookDetail, $screen), $screen->init()];
    }

    /** @return array{App, ?\Closure} */
    private function openPhotoAlbum(PhotoAlbum $album): array
    {
        // The album carries its photos (each with a signed thumbnail), so the
        // screen builds its grid from them with no further fetch.
        $screen = new PhotoAlbumScreen(
            $album,
            $this->posters,
            $this->api->baseUrl(),
            cols: $this->cols,
            rows: $this->rows,
        );

        return [$this->push(Route::PhotoAlbum, $screen), $screen->init()];
    }

    /** @return array{App, ?\Closure} */
    private function openPhoto(PhotoAlbum $album, int $index): array
    {
        // The App-held PhotosStore (shared with PhotosScreen, like
        // BookDetailScreen's books store) — the viewer fetches each photo's
        // EXIF off its detail;
        // the album already carries the signed `full_url`s for the images.
        $screen = new PhotoViewerScreen(
            $album,
            $index,
            $this->photos,
            $this->posters,
            $this->api->baseUrl(),
            cols: $this->cols,
            rows: $this->rows,
            slideInterval: (float) $this->config->slideshowInterval,
        );

        return [$this->push(Route::PhotoViewer, $screen), $screen->init()];
    }

    /** @return array{App, ?\Closure} */
    private function openPhotos(): array
    {
        // Look for a cached photo library to get its id and name. The
        // LibrariesStore is pre-loaded by the browse home, so cached()
        // returns immediately without a new fetch.
        $libraryId = '';
        $name = Lang::t('palette.photos');
        $libraries = $this->libraries->cached();
        if ($libraries !== null) {
            foreach ($libraries as $library) {
                if ($library->type === 'photo') {
                    $libraryId = $library->id;
                    $name = $library->name;

                    break;
                }
            }
        }

        $screen = new PhotosScreen(
            $this->photos,
            $this->posters,
            $this->api->baseUrl(),
            $libraryId,
            $name,
            cols: $this->cols,
            rows: $this->rows,
        );

        return [$this->push(Route::Photos, $screen), $screen->init()];
    }

    /**
     * Open the Books grid, mirroring the 'book' arm of {@see openLibrary()}.
     * Look for a cached book library to get its id and count; the
     * LibrariesStore is pre-loaded by the browse home, so cached() returns
     * immediately without a new fetch. Books requests are library-scoped
     * with no all-library fallback (BooksScreen takes a required library
     * id), so with no book library the action fails loud with a toast
     * instead of pushing a grid that would load empty. Ships the palette
     * destination the README promises [phlix-console-once-027], scope
     * fallback made honest after the r1 review [S-console-once-20 r2].
     *
     * @return array{App, ?\Closure}
     */
    private function openBooks(): array
    {
        $libraryId = null;
        $name = '';
        $itemCount = 0;
        $libraries = $this->libraries->cached();
        if ($libraries !== null) {
            foreach ($libraries as $library) {
                if ($library->type === 'book') {
                    $libraryId = $library->id;
                    $name = $library->name;
                    $itemCount = $library->itemCount;

                    break;
                }
            }
        }

        if ($libraryId === null) {
            return [$this, Cmd::send(ShowToastMsg::error(Lang::t('palette.no_books')))];
        }

        $screen = new BooksScreen(
            $this->books,
            $this->posters,
            $this->api->baseUrl(),
            $libraryId,
            $name,
            $itemCount,
            cols: $this->cols,
            rows: $this->rows,
        );

        return [$this->push(Route::Books, $screen), $screen->init()];
    }

    /**
     * Open the Audiobooks list, mirroring the 'audiobook' arm of
     * {@see openLibrary()}. Look for a cached audiobook library to get its
     * id and name; the LibrariesStore is pre-loaded by the browse home, so
     * cached() returns immediately without a new fetch. With no cached
     * audiobook library the id stays null, which AudiobooksScreen (and
     * ApiClient) treat as the whole-server scope, and the header falls
     * back to the localized palette label. Ships the palette destination
     * the README promises [phlix-console-once-027], scope fallback made
     * honest after the r1 review [S-console-once-20 r2].
     *
     * @return array{App, ?\Closure}
     */
    private function openAudiobooks(): array
    {
        $libraryId = null;
        $name = Lang::t('palette.audiobooks');
        $libraries = $this->libraries->cached();
        if ($libraries !== null) {
            foreach ($libraries as $library) {
                if ($library->type === 'audiobook') {
                    $libraryId = $library->id;
                    $name = $library->name;

                    break;
                }
            }
        }

        $screen = new AudiobooksScreen(
            $this->audiobooks,
            $libraryId,
            $name,
            cols: $this->cols,
            rows: $this->rows,
        );

        return [$this->push(Route::Audiobooks, $screen), $screen->init()];
    }

    /**
     * Open the Music album list — the same screen the 'music' arm of
     * {@see openLibrary()} builds; the album store is not library-scoped,
     * so no LibrariesStore read is needed. Ships the palette destination
     * the README promises [phlix-console-once-027].
     *
     * @return array{App, ?\Closure}
     */
    private function openMusicAlbums(): array
    {
        $screen = new MusicScreen($this->music, cols: $this->cols, rows: $this->rows);

        return [$this->push(Route::Music, $screen), $screen->init()];
    }

    /** @return array{App, ?\Closure} */
    private function openDetail(string $id, string $name): array
    {
        $screen = new DetailScreen(
            $id,
            $name,
            $this->media,
            $this->favorites,
            $this->posters,
            $this->api->baseUrl(),
            cols: $this->cols,
            rows: $this->rows,
        );

        return [$this->push(Route::Detail, $screen), $screen->init()];
    }

    /** @return array{App, ?\Closure} */
    private function openSearch(): array
    {
        $screen = new SearchScreen(
            $this->media,
            $this->posters,
            $this->api->baseUrl(),
            cols: $this->cols,
            rows: $this->rows,
        );

        return [$this->push(Route::Search, $screen), $screen->init()];
    }

    /** @return array{App, ?\Closure} */
    private function openSettings(): array
    {
        $screen = SettingsScreen::create(
            $this->auth,
            $this->config,
            $this->cols,
            $this->rows,
            api: $this->api,
        );

        return [$this->push(Route::Settings, $screen), $screen->init()];
    }

    /** @return array{App, ?\Closure} */
    private function openStats(): array
    {
        // Server statistics come from the admin stats API via AdminMetricsClient [CU-021:
        // review console__enduser #3] — the palette only offers this screen to admin
        // accounts, mirroring the Admin action's is_admin gate. Defense in depth
        // [phlix-console-admin-022]: the handler re-checks that gate, so a forced
        // OpenStatsMsg cannot mount the screen for a non-admin either; the same
        // honest sentence StatsScreen shows on a server-side 403 explains the refusal.
        if ($this->auth->currentUser()?->isAdmin !== true) {
            return [$this, Cmd::send(ShowToastMsg::warning(Lang::t('stats.admin_required')))];
        }

        $screen = new StatsScreen(AdminClientFactory::metrics($this->api), $this->cols, $this->rows);

        return [$this->push(Route::Stats, $screen), $screen->init()];
    }

    /** @return array{App, ?\Closure} */
    private function openRecommendations(): array
    {
        $screen = new RecommendationsScreen($this->api, $this->cols, $this->rows);

        return [$this->push(Route::Recommendations, $screen), $screen->init()];
    }

    /** @return array{App, ?\Closure} */
    private function openWatchHistory(): array
    {
        $screen = new WatchHistoryScreen($this->api, $this->cols, $this->rows);

        return [$this->push(Route::WatchHistory, $screen), $screen->init()];
    }

    /** @return array{App, ?\Closure} */
    private function openFavorites(): array
    {
        $screen = new FavoritesScreen($this->favorites, $this->cols, $this->rows);

        return [$this->push(Route::Favorites, $screen), $screen->init()];
    }

    /** @return array{App, ?\Closure} */
    private function openPlaylists(): array
    {
        $screen = new PlaylistsScreen($this->api, $this->cols, $this->rows);

        return [$this->push(Route::Playlists, $screen), $screen->init()];
    }

    /** @return array{App, ?\Closure} */
    private function openCollections(): array
    {
        $screen = new CollectionsScreen($this->api, $this->cols, $this->rows);

        return [$this->push(Route::Collections, $screen), $screen->init()];
    }

    /**
     * Push the playlist membership screen — the list of titles inside one
     * playlist/collection with the real add/remove keys [S-console-once-14].
     *
     * @return array{App, ?\Closure}
     */
    private function openPlaylistDetail(string $id, string $name): array
    {
        $screen = new PlaylistDetailScreen($this->api, $id, $name, $this->cols, $this->rows);

        return [$this->push(Route::PlaylistDetail, $screen), $screen->init()];
    }

    /**
     * Open (or refresh) the Servers screen. OpenServersMsg carries a dual
     * identity: NAVIGATION (palette action, SettingsScreen 's') and REFRESH
     * ('h' on the screen itself, and the add-server form submit, whose batched
     * OpenServersMsg re-renders the list from the just-saved config). When the
     * top frame is already Route::Servers, the rebuild swaps that frame's
     * screen IN PLACE — {@see self::push()} has no same-route replace, so the
     * old shape grew the stack one frame per add and per 'h', burying a stale
     * frame (the 'h' arm's loading screen) under each fresh one and costing
     * one extra Esc per refresh [review riders W15, R-CONSOLE-15]. ServersScreen
     * holds no external resources (not {@see Teardownable}), so the swap needs
     * no release — the PlayNext arm's pop-then-push (:644) exists only for the
     * player's subprocess teardown, not for the stack arithmetic.
     *
     * @return array{App, ?\Closure}
     */
    private function openServers(): array
    {
        $screen = ServersScreen::create(
            $this->config->servers,
            $this->config->activeServerId,
            $this->cols,
            $this->rows,
        );

        $next = ($this->topFrame()['route'] ?? null) === Route::Servers
            ? $this->withTopScreen($screen)
            : $this->push(Route::Servers, $screen);

        return [$next, $screen->init()];
    }

    /** @return array{App, ?\Closure} */
    private function openSharedWithMe(): array
    {
        // The screen renders a Chrome::frame — it needs the live geometry
        // [review console__uxdesign C1: the first cut constructed it with the
        // 80x24 ctor defaults, so the frame sized itself to a stale guess].
        $screen = new SharedWithMeScreen(new HubClient($this->api), cols: $this->cols, rows: $this->rows);

        return [$this->push(Route::SharedWithMe, $screen), $screen->init()];
    }

    /** @return array{App, ?\Closure} */
    private function openInviteLinks(): array
    {
        $screen = new InviteLinksScreen(new HubClient($this->api), cols: $this->cols, rows: $this->rows);

        return [$this->push(Route::InviteLinks, $screen), $screen->init()];
    }

    /** @return array{App, ?\Closure} */
    private function openFederationShares(): array
    {
        // CU-006 [review console__uxdesign C2]: the screen now fetches the real
        // outgoing-share list and renders a Chrome::frame — it needs the hub
        // client and the live geometry, exactly like its two hub siblings.
        $screen = new FederationSharesScreen(new HubClient($this->api), cols: $this->cols, rows: $this->rows);

        return [$this->push(Route::FederationShares, $screen), $screen->init()];
    }

    /** @return array{App, ?\Closure} */
    private function openDeviceSessions(): array
    {
        // [phlix-console-once-025] Sessions are SERVER facts (the token family
        // roster), so this screen takes the ApiClient directly — no hub client.
        $screen = new DeviceSessionsScreen($this->api, cols: $this->cols, rows: $this->rows);

        return [$this->push(Route::DeviceSessions, $screen), $screen->init()];
    }

    /**
     * Switch to a different server: update config active id, swap the ApiClient
     * token to that server's stored token, invalidate ALL caches, and return to browse.
     *
     * @return array{App, ?\Closure}
     */
    private function onServerSwitch(string $serverId): array
    {
        $server = null;
        foreach ($this->config->servers as $s) {
            if ($s->id === $serverId) {
                $server = $s;
                break;
            }
        }

        if ($server === null) {
            // Refusal only: the stack the user is standing on survives [finding
            // console-shell-030]. Clearing it here pushed the App onto no screen
            // at all — a typo'd or stale server id blanked the whole session.
            $toast = ShowToastMsg::warning(Lang::t('servers.not_found', ['server_id' => $serverId]));

            return [$this, Cmd::send($toast)];
        }

        // Persist the active server id
        $newConfig = $this->config->withActiveServerId($serverId);
        try {
            $newConfig->save();
        } catch (\Throwable $e) {
            $toast = ShowToastMsg::warning(ExceptionSentences::contextOnly(Lang::t('servers.select_save_failed'), $e));

            return [$this, Cmd::send($toast)];
        }

        // Invalidate every store App holds as a property so fresh data is
        // fetched: a page fetched from the old server must never render on
        // the new one [phlix-console-api-006]. Same single sweep the logout
        // and re-entry paths run [review console-api-010].
        $this->invalidateAllStores();

        // Move the client and the auth store to the new server TOGETHER — the
        // (id, URL) pair is what the per-server token keying hangs off
        // [review console__secaudit #1 / CU-004]. The previous shape read a
        // throwaway TokenStore whose per-server lookup could never hit (the
        // keyed writer had no callers), then restore() re-loaded the single
        // legacy slot — shipping the PREVIOUS server's bearer to the new
        // host's origin, and wiping the shared slot on rejection.
        $this->api->setBaseUrl($server->url);
        $this->auth->setCurrentServer($serverId);

        // Clear the in-memory auth user so no stale identity renders while
        // the new server's own bundle is resolved.
        $this->auth->clearUser();

        // restore() resolves the new server's keyed bundle (or honours the
        // legacy migration feed once), holds NO bearer when the server has no
        // stored bundle, and never issues a request with a foreign one.
        // BootResolvedMsg drives goBrowse or goLogin based on the result; the
        // saved $newConfig rides the model so the active selection (and the
        // active-removal guard below it) is never stale [review console__srphp,
        // CU-003 sibling].
        return [$this->withConfig($newConfig), Cmd::promise(
            fn () => $this->auth->restore()->then(
                static fn (?AuthUser $user): Msg => new BootResolvedMsg($user),
                // The same belt restoreCmd carries: restore() is contractually
                // non-rejecting; guard anyway so an unexpected throw becomes
                // "show login", never a crashed program. Without it the switch
                // promise rejects and Cmd::promise dispatches ExceptionMsg —
                // the user stranded mid-switch with a raw error toast
                // [finding console-shell-006].
                static fn (\Throwable $e): Msg => new BootResolvedMsg(null),
            ),
        )];
    }

    /**
     * Add a new server to the config. The manual form always passes a null
     * hubId; the hub_id slot serves a future hub import that is not wired
     * today [review riders W14, R-CONSOLE-14].
     *
     * @return array{App, ?\Closure}
     */
    private function onServerAdd(string $url, string $label, ?string $hubId): array
    {
        try {
            $newConfig = $this->config->withServerUrl($url, $label);
            // Preserve hub_id if provided — and stamp it by SERVER ID, never by
            // end()-position [finding console-shell-025]. withServerUrl() makes
            // the entry it just appended the active server, so activeServerId
            // names the row to rewrite. The old match compared object identity
            // against end($servers), so two equal rows stamped the wrong one
            // and a roster whose tail was not the new entry stamped nothing.
            if ($hubId !== null) {
                $newServerId = $newConfig->activeServerId;
                $serversWithHubId = [];
                foreach ($newConfig->servers as $s) {
                    if ($s->id === $newServerId) {
                        $s = new ServerEntry(
                            id: $s->id,
                            label: $s->label,
                            url: $s->url,
                            hubId: $hubId,
                            wsPort: $s->wsPort,
                        );
                    }
                    $serversWithHubId[] = $s;
                }
                $newConfig = $newConfig->withServers($serversWithHubId);
            }
            $newConfig->save();

            // [S-shell-22 / phlix-console-shell-049] Echo the stored (normalized)
            // URL in the add-success toast: what was typed may differ from what was
            // persisted ('host.tld/' saves as https://host.tld), and the roster hangs
            // auth off exactly this string. The reachability probe is deferred — the
            // add path never re-points the API client at the new origin, so no async
            // seam exists to probe without racing the active-server switch.
            $entry = $newConfig->activeServer();

            return [$this->withConfig($newConfig), Cmd::send(ShowToastMsg::info(
                Lang::t('servers.added', ['url' => $entry !== null ? $entry->url : $url]),
            ))];
        } catch (\Throwable $e) {
            $toast = ShowToastMsg::warning(ExceptionSentences::contextOnly(Lang::t('servers.add_failed'), $e));

            return [$this, Cmd::send($toast)];
        }
    }

    /**
     * Remove a server from the config — and with it, the credentials that
     * server minted [review console__secaudit #2 / CU-004]: the stored bundle
     * is dropped (ONLY that server's entry) and its origin is asked,
     * best-effort, to end the session before the local state disappears.
     *
     * @return array{App, ?\Closure}
     */
    private function onServerRemove(string $serverId): array
    {
        // Don't remove the active server
        if ($serverId === $this->config->activeServerId) {
            $toast = ShowToastMsg::warning(Lang::t('servers.remove_active_refused'));

            return [$this, Cmd::send($toast)];
        }

        $removed = null;
        foreach ($this->config->servers as $s) {
            if ($s->id === $serverId) {
                $removed = $s;
                break;
            }
        }

        $newServers = array_values(array_filter(
            $this->config->servers,
            static fn (ServerEntry $s): bool => $s->id !== $serverId,
        ));

        try {
            $newConfig = $this->config->withServers($newServers);
            $newConfig->save();
        } catch (\Throwable $e) {
            $toast = ShowToastMsg::warning(ExceptionSentences::contextOnly(Lang::t('servers.remove_failed'), $e));

            return [$this, Cmd::send($toast)];
        }

        // The roster entry is gone — forget the token it minted. detach
        // returns the bundle (before dropping it) so the revoke below can
        // carry it; a server whose tokens live only in the unattributed
        // legacy slot has no keyed entry to revoke, and the slot stays for
        // its true owner's own migration.
        $bundle = $this->auth->detachServerToken($serverId);

        // [review phlix-console-shell-038] Queue the revoke before attempting
        // it: if this run dies or the server is unreachable, the next boot
        // drains the queue instead of silently leaving the bearer live with
        // no record. No bundle, nothing to revoke, nothing queued.
        $row = $removed !== null && $bundle !== null && $bundle->accessToken !== ''
            ? self::revocationRow($removed->url, $bundle->accessToken)
            : null;
        if ($row !== null) {
            self::persistQueuedRevocation($row, $bundle->accessToken);
            $newConfig = $newConfig->withPendingRevocations(
                self::revocationQueueRow($newConfig->pendingRevocations, $row['server_url'], $row['token_ref']),
            );
        }

        $toast = ShowToastMsg::info(Lang::t('servers.removed'));
        if ($removed === null || $bundle === null) {
            return [$this->withConfig($newConfig), Cmd::send($toast)];
        }

        return [$this->withConfig($newConfig), Cmd::batch(Cmd::send($toast), Cmd::promise(
            fn (): PromiseInterface => $this->api->logoutAt($removed->url, $bundle)->then(
                static function (array $_) use ($row): ?Msg {
                    if ($row !== null) {
                        self::settleQueuedRevocations([$row]);
                    }

                    return null;
                },
                static function (\Throwable $e) use ($row): Msg {
                    self::finishQueuedRevocation($row, $e);

                    return ShowToastMsg::warning(Lang::t('auth.signout_revoke_failed'));
                },
            ),
        ))];
    }

    /**
     * One queue row for [review phlix-console-shell-038]: the normalised URL
     * to dial plus the VAULT FINGERPRINT naming the bearer to revoke [review
     * console-shell-011], stamped with the queue time the boot drain ages it
     * from [review console-shell-010]. The raw secret never enters the row —
     * it rides {@see TokenStore::parkRevocation()} into the 0600 vault, so a
     * config.json (or its backup) discloses WHICH token is owed a revoke
     * without handing out the token itself. Tokens are never queued in a
     * shape the row law rejects (same pattern load() enforces).
     *
     * @return array{server_url:string,token_ref:string,added_at:int}
     */
    private static function revocationRow(string $url, string $accessToken): array
    {
        return [
            'server_url' => Config::normalizeUrl($url),
            'token_ref' => TokenStore::fingerprint($accessToken),
            'added_at' => time(),
        ];
    }

    /**
     * The vault the revocation queue parks its secrets in [review
     * console-shell-011]. Resolved lazily through {@see TokenStore::default()}
     * so every caller honours the same fail-closed custody gate the sign-in
     * path runs through; a test redirects XDG_CONFIG_HOME and the vault
     * follows.
     */
    private static function revocationVault(): TokenStore
    {
        return TokenStore::default();
    }

    /**
     * Park the bearer a queue row names [review console-shell-011] before the
     * row itself is written: a row whose secret never reached the vault is
     * still queued (the owed revoke stays on the record), and the boot drain
     * discloses it as lost rather than dialling nothing in silence. A vault
     * that cannot be written is therefore logged, never fatal — the local
     * drop must not hinge on it [038].
     */
    private static function parkQueuedRevocationSecret(string $accessToken): void
    {
        try {
            self::revocationVault()->parkRevocation($accessToken);
        } catch (\Throwable $e) {
            error_log('phlix-console: could not park the revocation secret: ' . $e->getMessage());
        }
    }

    /**
     * Append $row to $roster, deduplicated on (server_url, token_ref).
     * A dedup hit returns the roster untouched — the row keeps the added_at
     * it was FIRST queued with, so a re-queued revoke ages from its original
     * sight, not from the retry [review console-shell-010].
     *
     * @param list<array{server_url:string,token_ref:string,added_at:int}> $roster
     *
     * @return list<array{server_url:string,token_ref:string,added_at:int}>
     */
    private static function revocationQueueRow(array $roster, string $url, string $tokenRef): array
    {
        foreach ($roster as $row) {
            if ($row['server_url'] === $url && $row['token_ref'] === $tokenRef) {
                return $roster;
            }
        }

        $roster[] = ['server_url' => $url, 'token_ref' => $tokenRef, 'added_at' => time()];

        return $roster;
    }

    /**
     * Queue one revocation for a boot-drain retry, re-reading the config so
     * the row is appended to the CURRENT roster (a whole-document save of a
     * stale in-memory copy would clobber keys a live UI action just wrote).
     * Best-effort: the in-memory queue already carries the row; a failed
     * write only loses the retry, never the local drop [038]. The bearer is
     * parked in the vault FIRST [review console-shell-011] so a row that
     * lands on disk always has a secret behind it.
     *
     * @param array{server_url:string,token_ref:string,added_at:int} $row
     */
    private static function persistQueuedRevocation(array $row, string $accessToken): void
    {
        self::parkQueuedRevocationSecret($accessToken);

        try {
            $fresh = Config::load();
            $fresh->withPendingRevocations(
                self::revocationQueueRow($fresh->pendingRevocations, $row['server_url'], $row['token_ref']),
            )->save();
        } catch (\Throwable $e) {
            error_log('phlix-console: could not queue revocation retry: ' . $e->getMessage());
        }
    }

    /**
     * Drop confirmed rows from the on-disk queue — and, from the boot drain,
     * the rows past the disclosed retry window [review console-shell-010] and
     * the rows whose bearer the vault can no longer name [review
     * console-shell-011], which leave without a dial — and persist the
     * remainder [038]. Every row that leaves the queue also has its parked
     * secret retired, so the vault never hoards a bearer nothing will dial
     * again. Returns the still-pending count, or -1 when the queue could not
     * be written (a broken disk must not block the boot command — the rows
     * stay queued and the retry is honest).
     *
     * @param list<array{server_url:string,token_ref:string,added_at:int}> $confirmed
     * @param list<array{server_url:string,token_ref:string,added_at:int}> $expired
     * @param list<array{server_url:string,token_ref:string,added_at:int}> $lost
     */
    private static function settleQueuedRevocations(array $confirmed, array $expired = [], array $lost = []): int
    {
        try {
            $fresh = Config::load();
            $dropped = array_merge($confirmed, $expired, $lost);
            $remaining = $dropped === [] ? $fresh->pendingRevocations : array_values(array_filter(
                $fresh->pendingRevocations,
                static function (array $row) use ($dropped): bool {
                    foreach ($dropped as $done) {
                        if (
                            $done['server_url'] === $row['server_url']
                            && $done['token_ref'] === $row['token_ref']
                        ) {
                            return false;
                        }
                    }

                    return true;
                },
            ));
            if ($dropped !== [] && count($remaining) !== count($fresh->pendingRevocations)) {
                $fresh->withPendingRevocations($remaining)->save();
                self::retireParkedSecrets($dropped, $remaining);
            }

            return count($remaining);
        } catch (\Throwable $e) {
            error_log('phlix-console: could not settle the revocation queue: ' . $e->getMessage());

            return -1;
        }
    }

    /**
     * Retire the vault secrets behind rows that just left the queue [review
     * console-shell-011] — but only the refs no still-pending row names, so
     * two rows sharing one bearer (the same token queued against two URLs)
     * cannot have their secret dropped while one revoke is still owed.
     * Best-effort: a vault write failure loses a parked secret's cleanup, not
     * the settled queue.
     *
     * @param list<array{server_url:string,token_ref:string,added_at:int}> $dropped
     * @param list<array{server_url:string,token_ref:string,added_at:int}> $remaining
     */
    private static function retireParkedSecrets(array $dropped, array $remaining): void
    {
        $pending = array_column($remaining, 'token_ref');
        $refs = array_values(array_unique(array_filter(
            array_column($dropped, 'token_ref'),
            static fn (string $ref): bool => !in_array($ref, $pending, true),
        )));
        if ($refs === []) {
            return;
        }

        try {
            self::revocationVault()->dropRevocations($refs);
        } catch (\Throwable $e) {
            error_log('phlix-console: could not retire parked revocation secrets: ' . $e->getMessage());
        }
    }

    /**
     * Close out one revoke from a live flow [038]: a confirmed revoke (or a
     * bearer the server already considers dead) settles the queue row; any
     * other failure leaves it queued for the boot drain. The disclosure
     * message stays exactly the pre-#038 one — the count surfacing is the
     * boot drain's job, not this toast's.
     *
     * @param array{server_url:string,token_ref:string,added_at:int}|null $row
     */
    private static function finishQueuedRevocation(?array $row, \Throwable $error): void
    {
        if ($row === null) {
            return;
        }

        if ($error instanceof ApiError && ($error->statusCode === 401 || $error->statusCode === 403)) {
            self::settleQueuedRevocations([$row]);
        }
    }

    /**
     * Open the admin area's section index (the menu). The {@see AdminMenuScreen}
     * is the scaffolding every later admin surface hangs off; it needs no store,
     * so it is pushed with no fetch.
     *
     * Defense in depth [phlix-console-admin-022]: the palette only ever offers
     * the Admin action to an {@see AuthUser} whose is_admin flag is set, but the
     * handler re-checks that flag — a forced OpenAdminMsg is refused with a
     * warning toast and the shell is never mounted.
     *
     * @return array{App, ?\Closure}
     */
    private function openAdmin(): array
    {
        if ($this->auth->currentUser()?->isAdmin !== true) {
            return [$this, Cmd::send(ShowToastMsg::warning(Lang::t('admin.gate_refusal')))];
        }

        // The gate above just proved the flag, so the menu mounts with its
        // role-filtered listing populated [finding console-admin-052].
        $screen = new AdminMenuScreen($this->cols, $this->rows, isAdmin: true);

        return [$this->push(Route::Admin, $screen), $screen->init()];
    }

    /**
     * Open one admin section (from the menu). Each wired section pushes its screen
     * with an {@see AdminClient} (or, post S-admin-21 split, a per-domain sub-client)
     * minted by {@see AdminClientFactory} from the shared {@see ApiClient} (the
     * App holds no AdminClient field — the paged stores moved to App fields
     * [phlix-console-api-006]; the admin client is a write-side proxy with no
     * cache to share, so it stays built per-open). The menu only emits wired
     * sections, so a route reaching here unmapped is a programming error: it
     * throws naming the route [finding console-shell-032] — the old silent no-op
     * made a forced OpenAdminSectionMsg indistinguishable from a dead key.
     *
     * Defense in depth [phlix-console-admin-022]: like {@see self::openAdmin()},
     * the handler re-checks the is_admin flag the menu's producer is gated on, so
     * a forced OpenAdminSectionMsg mounts no admin screen for a non-admin.
     *
     * @return array{App, ?\Closure}
     */
    private function openAdminSection(Route $section): array
    {
        if ($this->auth->currentUser()?->isAdmin !== true) {
            return [$this, Cmd::send(ShowToastMsg::warning(Lang::t('admin.gate_refusal')))];
        }

        // One named lookup in place of twenty sequential arms [finding console-shell-032].
        // The aggregate client still serves the un-split domains and is built once per
        // open; the S-admin-21 sub-clients are built per-arm from the same ApiClient.
        // [finding console-admin-042] Every arm goes through AdminClientFactory so the
        // per-request deadline default is configured at the one construction seam.
        $client = AdminClientFactory::client($this->api);

        $screen = match ($section) {
            Route::AdminDashboard => new AdminDashboardScreen(AdminClientFactory::dashboard($this->api), $this->cols, $this->rows),
            Route::AdminUsers => new AdminUsersScreen(AdminClientFactory::users($this->api), $this->cols, $this->rows),
            Route::AdminPlugins => new AdminPluginsScreen(AdminClientFactory::plugins($this->api), $this->cols, $this->rows),
            Route::AdminPluginUpdate => new AdminPluginUpdateScreen(AdminClientFactory::plugins($this->api)),
            Route::AdminLogs => new AdminLogsScreen(AdminClientFactory::dashboard($this->api), $this->cols, $this->rows),
            Route::AdminBackup => new AdminBackupScreen(AdminClientFactory::backups($this->api), $this->cols, $this->rows),
            Route::AdminSettings => new AdminSettingsScreen(AdminClientFactory::serverSettings($this->api), $this->cols, $this->rows),
            Route::AdminTranscoding => new AdminTranscodingScreen(AdminClientFactory::transcoding($this->api), $this->cols, $this->rows),
            Route::AdminLibraries => new AdminLibrariesScreen(AdminClientFactory::libraries($this->api), $this->libraries, $this->media, $this->cols, $this->rows),
            Route::AdminDlna => new AdminDlnaScreen(AdminClientFactory::dlna($this->api), $this->cols, $this->rows),
            Route::AdminRemote => new AdminRemoteAccessScreen(AdminClientFactory::remoteAccess($this->api), AdminClientFactory::hub($this->api), $this->cols, $this->rows),
            Route::AdminLiveTv => new AdminLiveTvScreen(AdminClientFactory::liveTv($this->api), $this->cols, $this->rows),
            Route::AdminParentalControls => new ParentalControlsScreen(AdminClientFactory::parental($this->api), '0', '', $this->cols, $this->rows),
            Route::AdminMetrics => new AdminMetricsScreen(AdminClientFactory::metrics($this->api), $this->cols, $this->rows),
            Route::AdminWatchHistory => new AdminWatchHistoryScreen(AdminClientFactory::watchHistory($this->api), $this->cols, $this->rows),
            Route::AdminWebhooks => new AdminWebhooksScreen(AdminClientFactory::webhooks($this->api), $this->cols, $this->rows),
            Route::AdminDuplicates => new AdminDuplicatesScreen(AdminClientFactory::libraries($this->api), '', $this->cols, $this->rows),
            Route::AdminAuthProviders => new AdminAuthProvidersScreen(AdminClientFactory::authProviders($this->api), $this->cols, $this->rows),
            Route::AdminServerRestart => new AdminServerRestartScreen($client, $this->cols, $this->rows),
            Route::AdminFilesystem => new AdminFilesystemScreen($client, $this->cols, $this->rows),
            default => throw new \RuntimeException(sprintf('No admin screen is wired for section %s.', $section->name)),
        };

        return [$this->push($section, $screen), $screen->init()];
    }

    /**
     * Open a plugin's detail + settings editor (emitted by the AdminPluginsScreen
     * `D` key). The AdminClient is built locally from the shared ApiClient (the App
     * holds no AdminClient field — the BooksStore-built-locally pattern), so no
     * constructor wiring is needed.
     *
     * Defense in depth [phlix-console-admin-022]: like {@see self::openAdmin()},
     * the handler re-checks the is_admin flag the admin surfaces are gated on, so
     * a forced OpenAdminPluginDetailMsg mounts no admin screen for a non-admin.
     *
     * @return array{App, ?\Closure}
     */
    private function openPluginDetail(string $name): array
    {
        if ($this->auth->currentUser()?->isAdmin !== true) {
            return [$this, Cmd::send(ShowToastMsg::warning(Lang::t('admin.gate_refusal')))];
        }

        $screen = new AdminPluginDetailScreen(AdminClientFactory::plugins($this->api), $name, $this->cols, $this->rows);

        return [$this->push(Route::AdminPluginDetail, $screen), $screen->init()];
    }

    /**
     * Open a user's viewer-profiles management (emitted by the AdminUsersScreen `P`
     * key). The AdminClient is built locally from the shared ApiClient (the App
     * holds no AdminClient field — the BooksStore-built-locally pattern), so no
     * constructor wiring is needed.
     *
     * Defense in depth [phlix-console-admin-022]: like {@see self::openAdmin()},
     * the handler re-checks the is_admin flag the admin surfaces are gated on, so
     * a forced OpenAdminUserProfilesMsg mounts no admin screen for a non-admin.
     *
     * @return array{App, ?\Closure}
     */
    private function openUserProfiles(string $userId, string $userLabel): array
    {
        if ($this->auth->currentUser()?->isAdmin !== true) {
            return [$this, Cmd::send(ShowToastMsg::warning(Lang::t('admin.gate_refusal')))];
        }

        $screen = new AdminUserProfilesScreen(AdminClientFactory::userProfiles($this->api), $userId, $userLabel, $this->cols, $this->rows);

        return [$this->push(Route::AdminUserProfiles, $screen), $screen->init()];
    }

    /**
     * Open the parental controls for a selected profile (emitted by the
     * AdminUserProfilesScreen `C` key). The AdminClient is built locally from
     * the shared ApiClient (the App holds no AdminClient field).
     *
     * Defense in depth [phlix-console-admin-022]: like {@see self::openAdmin()},
     * the handler re-checks the is_admin flag the admin surfaces are gated on, so
     * a forced OpenAdminParentalControlsMsg mounts no admin screen for a non-admin.
     *
     * @return array{App, ?\Closure}
     */
    private function openParentalControls(string $profileId, string $profileName): array
    {
        if ($this->auth->currentUser()?->isAdmin !== true) {
            return [$this, Cmd::send(ShowToastMsg::warning(Lang::t('admin.gate_refusal')))];
        }

        $screen = new ParentalControlsScreen(AdminClientFactory::parental($this->api), $profileId, $profileName, $this->cols, $this->rows);

        return [$this->push(Route::AdminParentalControls, $screen), $screen->init()];
    }

    /**
     * Open the plugin catalog browser (emitted by the AdminPluginsScreen `C` key).
     * The AdminClient is built locally from the shared ApiClient (the App holds no
     * AdminClient field — the BooksStore-built-locally pattern), so no constructor
     * wiring is needed.
     *
     * Defense in depth [phlix-console-admin-022]: like {@see self::openAdmin()},
     * the handler re-checks the is_admin flag the admin surfaces are gated on, so
     * a forced OpenAdminPluginCatalogMsg mounts no admin screen for a non-admin.
     *
     * @return array{App, ?\Closure}
     */
    private function openPluginCatalog(): array
    {
        if ($this->auth->currentUser()?->isAdmin !== true) {
            return [$this, Cmd::send(ShowToastMsg::warning(Lang::t('admin.gate_refusal')))];
        }

        $screen = new AdminPluginCatalogScreen(AdminClientFactory::plugins($this->api), $this->cols, $this->rows);

        return [$this->push(Route::AdminPluginCatalog, $screen), $screen->init()];
    }

    /**
     * Apply a settings change: persist the new theme + slideshow interval
     * locally (throws on I/O failure), then sync to the server (a failure is
     * reported via toast). The local write rules THIS session only — there is
     * no last-write-wins reconcile: the timestamp law that would need one is
     * owner-blocked on a server API change (the settings GET carries no
     * timestamp) [S-shell-010], so the shipped law stands: the next SUCCESSFUL
     * boot merge is server-wins — {@see Config::withServerSettings()}
     * re-applies the server's copy over the local file and restoresCmd
     * persists it — and a theme this PUT failed to deliver is LOST on that
     * boot, newest local value notwithstanding. Only a boot whose settings
     * fetch FAILS keeps the local theme. Both arms are pinned by
     * tests/Config/ConfigBootThemeLawTest.php. Switch the live theme and pop
     * the Settings frame so the user returns to the screen they opened it
     * from. The theme applies LIVE because {@see baseView()}
     * re-applies $this->theme each render; the new interval flows into future
     * {@see openPhoto()} pushes via $this->config.
     *
     * The picker hands us the theme's WIRE VALUE: the canonical lowercase id of
     * a built-in or server-catalogue theme (the server's strict theme validation
     * only ever accepts that form), or — the never-clobber arm from
     * SettingsScreen — a server plugin slug the catalogue could not show,
     * preserved verbatim. Unknown slugs ride untouched into both the local
     * config and the PUT: they are never silently rewritten to 'nocturne' over
     * the user's server-side choice. The local render degrades to Nocturne for
     * such a slug; Theme's fallback recorder holds the id and the
     * 'theme.plugin_only' disclosure rides the apply — a one-line warning
     * toast alongside whichever outcome this save dispatches, joined into the
     * same-frame toast per [review console__shell #047]
     * [S-shell-10 user-visible leg, finding 014].
     * [phlix-console-once-026, S-console-once-19]
     *
     * @return array{App, ?\Closure}
     */
    private function saveSettings(string $themeId, int $slideshowInterval): array
    {
        $newTheme = Theme::byName($themeId);
        // [S-shell-10 user-visible leg] Read the disclosure immediately after
        // the apply's own byName(): the recorder is a PROCESS-GLOBAL slot
        // (every byName() anywhere overwrites it), not per-call state, so
        // reading it here is what binds it to this apply
        // [finding console-shell-025].
        $themeDisclosure = Theme::fallbackDisclosure();
        $newConfig = $this->config->withTheme($themeId)->withSlideshowInterval($slideshowInterval);

        // Always persist locally first — the user's change must not be lost even if
        // the server is unreachable. Config::save() throws on I/O failure, which
        // is the only recoverable error here (bad permissions are caught below).
        try {
            $newConfig->save();
        } catch (\Throwable $e) {
            $toast = ShowToastMsg::warning(ExceptionSentences::contextOnly(
                Lang::t('settings.save_failed'),
                $e,
                'save settings to ' . self::safeConfigPathLabel(),
            ));

            // Pop the Settings frame, then apply the new config + theme to that copy.
            return [
                $this->popScreen()->withConfig($newConfig)->withTheme($newTheme),
                Cmd::send(self::appendedToast($toast, $themeDisclosure)),
            ];
        }

        // Best-effort sync to the server: fire the PUT and toast on failure.
        // The local write above is NOT a durable source of truth [S-shell-010]:
        // no reconcile exists — the next successful boot merge is server-wins
        // (Config::withServerSettings + restoreCmd's save), so a theme this
        // PUT failed to deliver is overwritten by the server's stale copy on
        // that boot; only a boot whose fetch fails keeps the local value.
        // Both arms pinned by tests/Config/ConfigBootThemeLawTest.php.
        // Capture $newConfig (not $this) so we send the exact values that were
        // saved — its theme is the wire value from the picker (see above): a
        // canonical id, or an unknown server slug riding verbatim so the save
        // never overwrites it.
        $api = $this->api;
        // A Cmd must return ?Msg or an AsyncCmd (Cmd::promise) — the Program never
        // drives a Generator — so the PUT rides Cmd::promise and a failure
        // resolves to the warning toast Msg.
        // The wire payload carries `theme` only. The photo slideshow interval is
        // a device-local Config value: the server's updateSettings allowlist has
        // no column for it, so sending it was a phantom — silently dropped
        // server-side (phlix-console-once-032). The interval still persists
        // locally above and flows into future photo slideshows via $newConfig.
        $serverCmd = Cmd::promise(static fn () => $api->putUserSettings([
            'theme' => $newConfig->theme,
        ])->then(
            static fn (mixed $_): ?Msg => null,
            static fn (\Throwable $e): Msg => ShowToastMsg::warning(
                ExceptionSentences::contextOnly(Lang::t('settings.sync_failed'), $e)
            ),
        ));

        // Pop the Settings frame, then apply the new config + theme to that copy.
        return [
            $this->popScreen()->withConfig($newConfig)->withTheme($newTheme),
            $themeDisclosure === null
                ? $serverCmd
                : Cmd::batch(Cmd::send(ShowToastMsg::warning($themeDisclosure)), $serverCmd),
        ];
    }

    // ---- music audio (App-owned session) -------------------------------
    //
    // The music audio lives on the App (not the AlbumScreen) so playback
    // persists across navigation, shown by the NowPlayingBar. The epoch
    // discipline is relocated VERBATIM from the old AlbumScreen: every (re)start
    // of the heartbeat bumps {@see MusicSession::epoch()} so a tick from a
    // superseded chain is dropped as stale — never two heartbeats at once.


    /**
     * Start playing track $index of $album: resolve its signed stream URL
     * ({@see MediaStore::item}), then → {@see TrackResolvedMsg} which spawns the
     * player. An out-of-range index is a no-op. The current session's heartbeat
     * is superseded (epoch bumped) exactly once, when the new track RESOLVES
     * [finding console-shell-031]: bumping before the fetch froze the outgoing
     * heartbeat on every failed switch, leaving a silent, un-advancing bar.
     *
     * @return array{App, ?\Closure}
     */
    private function playTrack(Album $album, int $index): array
    {
        $track = $album->tracks[$index] ?? null;
        if ($track === null) {
            return [$this, null];
        }

        return [$this, $this->fetchTrackCmd($album, $index, $track->id)];
    }

    /**
     * Resolve track $index's signed stream URL via the detail endpoint, then →
     * {@see TrackResolvedMsg}. A missing/empty URL or a non-auth error becomes an
     * error toast (current playback untouched); an auth failure surfaces as a
     * session expiry. Mirrors the old AlbumScreen::fetchStreamCmd + resolveUrl.
     */
    private function fetchTrackCmd(Album $album, int $index, string $trackId): \Closure
    {
        return Cmd::promise(fn (): PromiseInterface => $this->media->item($trackId)->then(
            function (MediaItem $item) use ($album, $index): Msg {
                $url = $item->streamUrl;
                if ($url === null || $url === '') {
                    return ShowToastMsg::error(Lang::t('audio.play_track_failed'));
                }

                // Media-authority gate [M-CONSOLE-55]: a signed URL pointing at
                // a foreign host must never reach the audio player.
                $resolved = $this->resolveMediaUrl($url);
                if ($resolved === '') {
                    return ShowToastMsg::error(Lang::t('audio.play_track_failed'));
                }

                return new TrackResolvedMsg($album, $index, $resolved);
            },
            static fn (\Throwable $e): Msg => self::expiredOr($e, ShowToastMsg::error(Lang::t('audio.play_track_failed'))),
        ));
    }

    /**
     * The stream URL resolved — stop any current player, spawn the new one, open
     * (or replace) the App's now-playing session, and arm the 1-second heartbeat
     * under a fresh epoch. Mirrors the old AlbumScreen::onAudioStarted.
     *
     * @return array{App, ?\Closure}
     */
    private function onTrackResolved(Album $album, int $index, string $url): array
    {
        $prevEpoch = $this->nowPlaying?->epoch() ?? 0;
        $this->nowPlaying?->teardown();

        $player = ($this->audioFactory)($url, null);
        $player->start();

        // Backend-availability gate [S-playback-32 / phlix-console-playback-009]:
        // a box with neither ffplay nor mpv no-ops start() while hasStarted()
        // latches true regardless — isPlaying() is the ONLY honest liveness
        // signal. Refuse to arm a playhead that could only ever lie.
        if (!$player->isPlaying()) {
            $player->stop();

            return [$this->withNowPlaying(null), Cmd::send(ShowToastMsg::error(Lang::t('audio.no_backend')))];
        }

        $epoch = $prevEpoch + 1;
        $nowPlaying = new MusicSession($player, $album, $index, paused: false, positionSecs: 0, epoch: $epoch);

        return [$this->withNowPlaying($nowPlaying), $this->nowPlayingTickCmd($epoch)];
    }

    /**
     * One playback second elapsed: advance the estimated position and re-arm the
     * tick. At/after the track's known duration, auto-advance to the next track
     * (re-resolve + play, bumping the epoch) or stop at the last one. A tick from
     * a superseded heartbeat — or while nothing plays / paused — is dropped.
     * Once the audio companion is no longer playing, the clock FREEZES at the
     * last alive position and the failure is surfaced [S-playback-32].
     * Mirrors the old AlbumScreen::onAudioTick EXACTLY.
     *
     * @return array{App, ?\Closure}
     */
    private function onNowPlayingTick(int $epoch): array
    {
        $np = $this->nowPlaying;
        // MUSIC-only: an AudiobookSession ticks via AudiobookTickMsg, never this
        // one (the two heartbeats never cross-fire).
        if (!$np instanceof MusicSession || $epoch !== $np->epoch() || $np->paused()) {
            return [$this, null];
        }

        // Mid-life liveness gate [S-playback-32 / phlix-console-playback-040]: the
        // companion can exit moments after spawning. isPlaying() is the real
        // proc_get_status truth — on death, reap the zombie, FREEZE the clock at
        // the last alive position (no advance, no re-arm) and surface it. The bar
        // stays resumable: toggleAudio respawns a fresh companion.
        if (!$np->player()->isPlaying()) {
            $np->teardown();

            return [$this->withNowPlaying($np), Cmd::send(ShowToastMsg::error(Lang::t('audio.died')))];
        }

        // The session's own tick advances it [review console__playback 070]:
        // music derives the new position from hrtime deltas since its last
        // (re)anchor, so a stalled loop CATCHES the playhead up instead of
        // drifting it one nominal second per synthetic tick.
        $advanced = $np->ticked();

        $duration = $np->durationSecs();
        if ($duration !== null && $advanced->positionSecs() >= $duration) {
            // Track finished — advance to the next, or stop at the end.
            $nextIndex = $np->trackIndex() + 1;
            if ($nextIndex < count($np->album()->tracks)) {
                return $this->playTrack($np->album(), $nextIndex);
            }
            $np->teardown();

            return [$this->withNowPlaying(null), null];
        }

        // Continue the SAME generation (no epoch bump here).
        return [$this->withNowPlaying($advanced), $this->nowPlayingTickCmd($epoch)];
    }

    /**
     * Toggle pause/resume on the active session — works for BOTH a music track and
     * an audiobook via the {@see NowPlayingSession} interface. Bumps the epoch
     * either way: pausing invalidates the in-flight tick (no re-arm); resuming
     * starts a fresh heartbeat no leftover tick can double, re-armed with the
     * RIGHT tick Msg for the session kind (music vs audiobook never cross-fire).
     * Mirrors the old AlbumScreen/AudiobookDetailScreen togglePause.
     *
     * @return array{App, ?\Closure}
     */
    private function toggleAudio(): array
    {
        $np = $this->nowPlaying;
        if ($np === null) {
            return [$this, null];
        }

        $epoch = $np->epoch() + 1;
        if (!$np->paused()) {
            $np->player()->pause();
            $paused = $np->withPaused(true)->withEpoch($epoch);

            // An audiobook persists its position the moment you pause, so a
            // pause-then-quit resumes exactly where you stopped (music has no
            // progress endpoint, so it just holds).
            $cmd = $paused instanceof AudiobookSession ? $this->reportProgressCmd($paused) : null;

            return [$this->withNowPlaying($paused), $cmd];
        }

        $np->player()->resume();

        // Re-arm the heartbeat dedicated to this session kind.
        $tick = $np instanceof AudiobookSession
            ? $this->audiobookTickCmd($epoch)
            : $this->nowPlayingTickCmd($epoch);

        return [$this->withNowPlaying($np->withPaused(false)->withEpoch($epoch)), $tick];
    }

    /**
     * Move the session to the track $delta away (next/prev), if in range — the
     * resolve→onTrackResolved chain bumps the epoch, superseding the current
     * heartbeat (a stale fetch outcome leaves it running). A no-op when nothing
     * plays or the move runs off an end.
     *
     * @return array{App, ?\Closure}
     */
    private function skipAudio(int $delta): array
    {
        $np = $this->nowPlaying;
        // MUSIC-only: an audiobook seeks via PlayAudiobookMsg (Enter on a chapter),
        // never AudioSkip.
        if (!$np instanceof MusicSession) {
            return [$this, null];
        }
        $target = $np->trackIndex() + $delta;
        if ($target < 0 || $target >= count($np->album()->tracks)) {
            return [$this, null];
        }

        return $this->playTrack($np->album(), $target);
    }

    /**
     * Stop + clear the active session (tears the player down; bar disappears).
     *
     * @return array{App, ?\Closure}
     */
    private function stopAudio(): array
    {
        $nowPlaying = $this->nowPlaying;
        // The stop arm persists too, like the pause arm already does [review
        // console__playback 067]: the position held at stop is the one the
        // throttle has not necessarily reported. Music has no progress
        // endpoint, so its branch stays a plain stop (null command).
        $save = $nowPlaying instanceof AudiobookSession ? $this->reportProgressCmd($nowPlaying) : null;
        $nowPlaying?->teardown();

        return [$this->withNowPlaying(null), $save];
    }

    private function nowPlayingTickCmd(int $epoch): \Closure
    {
        return Cmd::tick(1.0, static fn (): Msg => new NowPlayingTickMsg($epoch));
    }

    // ---- audiobook audio (App-owned session) ---------------------------
    //
    // The audiobook audio lives on the App (not the AudiobookDetailScreen) so
    // playback persists across navigation, shown by the same NowPlayingBar. An
    // audiobook is ONE signed stream; chapters are seek markers. Its heartbeat is
    // a DEDICATED AudiobookTickMsg (never the music NowPlayingTickMsg) under the
    // same epoch discipline relocated VERBATIM from AudiobookDetailScreen.

    /**
     * Play (or seek) $audiobook at $startMs (a chapter start, or a resume
     * position): stop any existing session, spawn the player over the ONE signed
     * stream URL (already on the Msg — SYNCHRONOUS, no fetch, exactly like the old
     * AudiobookDetailScreen::playFrom), open the App's now-playing session, and arm
     * the audiobook heartbeat under a fresh epoch. A missing/empty stream URL
     * surfaces an error toast and plays nothing.
     *
     * @param list<AudiobookChapter> $chapters
     * @return array{App, ?\Closure}
     */
    private function playAudiobook(Audiobook $audiobook, array $chapters, int $startMs): array
    {
        if ($audiobook->streamUrl === null || $audiobook->streamUrl === '') {
            return [$this, Cmd::send(ShowToastMsg::error(Lang::t('audio.play_audiobook_failed')))];
        }

        // Media-authority gate [M-CONSOLE-55]: same law as the track path.
        $mediaUrl = $this->resolveMediaUrl($audiobook->streamUrl);
        if ($mediaUrl === '') {
            return [$this, Cmd::send(ShowToastMsg::error(Lang::t('audio.play_audiobook_failed')))];
        }

        $prevEpoch = $this->nowPlaying?->epoch() ?? 0;
        $this->nowPlaying?->teardown();

        $player = ($this->audioFactory)($mediaUrl, $startMs);
        $player->start();

        // Backend-availability gate [S-playback-32 / phlix-console-playback-009]:
        // same law as the track path — no honest companion, no playhead, and
        // (audiobook-specific) never a progress POST behind a dead start.
        if (!$player->isPlaying()) {
            $player->stop();

            return [$this->withNowPlaying(null), Cmd::send(ShowToastMsg::error(Lang::t('audio.no_backend')))];
        }

        $epoch = $prevEpoch + 1;
        // The exit-notice cell is minted HERE, at the site that owns the
        // companion, and handed to the session [owner item 72, step
        // S-screens-022 fix r1]: the constructor documents $childExitSeam as
        // the shared cell, but this construction omitted the argument, so the
        // session minted a private one the App could never reach and the
        // notice only ever settled through childExitCode()'s fallback
        // observation. One cell now spans the play → clone chain the App
        // drives, which is the shape the accessor at childExitSeam() promises
        // for the vendor's $onExit argument.
        $childExitSeam = AudiobookSession::freshChildExitSeam();

        $session = new AudiobookSession(
            $player,
            $audiobook,
            $chapters,
            positionMs: $startMs,
            paused: false,
            epoch: $epoch,
            ticksSinceReport: 0,
            childExitSeam: $childExitSeam,
        );

        return [$this->withNowPlaying($session), $this->audiobookTickCmd($epoch)];
    }

    /**
     * One playback second elapsed during an audiobook: advance the estimated
     * position (+1000ms) and re-arm the tick. At/after the audiobook's known
     * duration the book finishes (stop + a FINAL ~100% progress report); every
     * ~10 ticks a throttled progress save fires. A tick from a superseded
     * heartbeat — or while nothing plays / not an AudiobookSession / paused — is
     * dropped. Once the companion dies, the clock FREEZES at the death point and
     * no position past it is ever saved [S-playback-32].
     *
     * @return array{App, ?\Closure}
     */
    private function onAudiobookTick(int $epoch): array
    {
        $session = $this->nowPlaying;
        // AUDIOBOOK-only: a MusicSession ticks via NowPlayingTickMsg, never this
        // one (the two heartbeats never cross-fire).
        if (!$session instanceof AudiobookSession || $epoch !== $session->epoch() || $session->paused()) {
            return [$this, null];
        }

        // Mid-life liveness gate [S-playback-32 / phlix-console-playback-040]:
        // freeze at the death point and NEVER advance/save past it — a POSTed
        // position the audio never reached would strand the next resume ahead of
        // what was actually heard. The bar stays resumable via toggleAudio.
        if (!$session->player()->isPlaying()) {
            $session->teardown();

            return [$this->withNowPlaying($session), Cmd::send(ShowToastMsg::error(Lang::t('audio.died')))];
        }

        $next = $session->ticked();

        if ($next->endReached()) {
            // The book finished — stop and fire a final report at ~100%.
            $report = $this->reportProgressCmd($next);
            $next->teardown();

            return [$this->withNowPlaying(null), $report];
        }

        $cmds = [$this->audiobookTickCmd($epoch)];
        if ($next->shouldReport()) {
            // Throttled ~10s save: keep the heartbeat going AND persist progress.
            $next = $next->withReported();
            $cmds[] = $this->reportProgressCmd($next);
        }

        return [$this->withNowPlaying($next), Cmd::batch(...$cmds)];
    }

    /**
     * Persist an audiobook session's position fire-and-forget: a failed save
     * NEVER disrupts playback (both arms swallow to null). The write rides the
     * App-held AudiobooksStore (saveProgress caches nothing, so it is inert to
     * the shared slots). The report reads the SESSION's current chapter / completed
     * chapters / percent.
     */
    private function reportProgressCmd(AudiobookSession $session): \Closure
    {
        $store = $this->audiobooks;

        return Cmd::promise(static fn (): PromiseInterface => $store->saveProgress(
            $session->audiobookId(),
            $session->positionMs(),
            $session->currentChapterIndex(),
            $session->completedChapterIndices(),
            $session->percentComplete(),
        )->then(static fn (): ?Msg => null, static fn (): ?Msg => null));
    }

    private function audiobookTickCmd(int $epoch): \Closure
    {
        return Cmd::tick(1.0, static fn (): Msg => new AudiobookTickMsg($epoch));
    }

    /** Resolve a (possibly relative) URL against the server base; absolute/empty pass through. */
    private function resolveUrl(string $url): string
    {
        if ($url === '' || preg_match('#^https?://#i', $url) === 1) {
            return $url; // empty, or already absolute (signed URLs are absolute)
        }

        return rtrim($this->api->baseUrl(), '/') . '/' . ltrim($url, '/');
    }

    /**
     * resolveUrl() plus the media-authority gate [M-CONSOLE-55] — the App-side
     * twin of {@see \Phlix\Console\Screen\ResolvesUrls::resolveMediaUrl()}.
     * A foreign-host URL resolves to '' (the caller's existing empty-URL error
     * arm surfaces it).
     */
    private function resolveMediaUrl(string $url): string
    {
        $resolved = $this->resolveUrl($url);
        if ($resolved === '') {
            return '';
        }

        // Only http(s) targets carry the arbitrary-host fetch risk this gate
        // exists for; a resolved local path (dev/selftest clips) has no host
        // to pin.
        if (preg_match('#^https?://#i', $resolved) !== 1) {
            return $resolved;
        }

        return ServerAuthority::trusted($this->api->baseUrl(), $resolved) ? $resolved : '';
    }

    /** @return array{App, ?\Closure} */
    private function openPlayer(MediaItem $item, ?SiblingsHuntSeed $siblingHuntSeed = null): array
    {
        // The interactive Program drives the React global loop (same instance
        // Program::run() pumps by default), so the service's reconnect ladder
        // and time-sync ping actually fire; the WS port follows the active
        // server entry (null = SyncPlayService::DEFAULT_WS_PORT, :8097 — the
        // dedicated phlix-server WS worker, never the :8096 HTTP base port).
        //
        // Workerman's AsyncTcpConnection resolves its event loop from
        // Worker::$globalEvent at connect() time, which the `watch` command
        // installs as a Select but interactive `run` never did — every join
        // silently TypeErrored. Bridge the React loop in exactly once, here,
        // before the service can dial; idempotent, and it never clobbers a
        // pump already installed (the run/watch paths are disjoint commands).
        WorkermanEventBridge::installOnce(\React\EventLoop\Loop::get());

        $syncPlayService = new SyncPlayService(
            $this->api,
            \React\EventLoop\Loop::get(),
            wsPort: $this->config->activeServer()?->wsPort,
            wsSchemeOverride: $this->config->syncPlayWsScheme,
        );
        $trickplayCache = TrickplayCache::forProduction($this->api);

        $screen = new PlayerScreen(
            $item,
            $this->api->baseUrl(),
            $this->api,
            // Open the player in the same render mode the poster grid is using, at
            // the terminal's detected cell pixel size so graphics modes decode at
            // full resolution.
            PlayerScreen::productionFactory($this->posters->protocol(), $this->posters->cellSize()),
            $syncPlayService,
            cols: $this->cols,
            rows: $this->rows,
            trickplayCache: $trickplayCache,
            // Trickplay tiles are only worth fetching where a consumer exists:
            // the app's single terminal-capability answer is the poster
            // mosaic's render mode (the same verdict the line above opens the
            // video in), and pixel graphics — not inline cell text — is what
            // can compose the sprite strip [review console-playback-040,
            // S-playback-033].
            graphicsCapable: !$this->posters->isInline(),
            // The advance memo, when this player was swapped in by one: its
            // first sibling hunt opens at the seeded page instead of walking
            // the season from zero [S-playback-022].
            siblingHuntSeed: $siblingHuntSeed,
        );

        return [$this->push(Route::Player, $screen), $screen->init()];
    }

    /**
     * Open the "Cast to…" screen for an item with a signed stream. The
     * {@see CastClient} is built locally from the shared ApiClient (the App holds
     * no CastClient field).
     *
     * @return array{App, ?\Closure}
     */
    private function openCast(MediaItem $item): array
    {
        $screen = new CastScreen(
            new CastClient($this->api),
            $item,
            $this->api->baseUrl(),
            cols: $this->cols,
            rows: $this->rows,
        );

        return [$this->push(Route::Cast, $screen), $screen->init()];
    }

    // ---- helpers -------------------------------------------------------

    /**
     * [review console__shell #047] Join the boot-time load failures into ONE
     * warning toast. Two warnings dispatched in one frame land in the same
     * toast slot and the second overwrites the first, so a user with both a
     * broken config AND a broken token file used to see exactly one message
     * by luck of ordering. One failure renders its own sentence; several
     * render the count, the first sentence and a pointer to `phlix doctor`,
     * which prints the full list with machine codes.
     */
    private static function joinedLoadWarning(?LoadFailure ...$failures): ?ShowToastMsg
    {
        $messages = [];
        foreach ($failures as $failure) {
            if ($failure !== null) {
                $messages[] = $failure->message();
            }
        }

        if ($messages === []) {
            return null;
        }

        if (count($messages) === 1) {
            return ShowToastMsg::warning($messages[0]);
        }

        return ShowToastMsg::warning(Lang::t('boot.load_errors', [
            'count' => count($messages),
            'first' => $messages[0],
        ]));
    }

    /**
     * Join a one-line sentence into a warning toast (or mint the toast when
     * there is none): two warnings dispatched in the same frame land in the
     * same toast slot and the second would clobber the first
     * [review console__shell #047], so same-frame disclosures arrive through
     * here. A null/blank line is a no-op; the joined message keeps the
     * warning type and stacks the sentences one per line (the toast host
     * breaks paragraphs on newlines). [S-shell-10 user-visible leg]
     *
     * @return ($toast is null ? ?ShowToastMsg : ShowToastMsg)
     */
    private static function appendedToast(?ShowToastMsg $toast, ?string $line): ?ShowToastMsg
    {
        if ($line === null || $line === '') {
            return $toast;
        }

        return $toast === null
            ? ShowToastMsg::warning($line)
            : new ShowToastMsg($toast->type, $toast->message . "\n" . $line);
    }

    /**
     * Boot drain for the [review phlix-console-shell-038] queue: dials each
     * queued server revoke through a bounded parallel gather — at most
     * {@see REVOCATION_CONCURRENCY} rows in flight, the rest queued behind
     * them — settles the confirmed rows on disk, and surfaces the still-pending
     * count as a warning toast so a bearer that outlived its local record is
     * never silently forgotten. Rows whose bearer the server already rejects
     * (401/403) count as confirmed; every other failure stays queued for the
     * next boot. [review console-shell-010] Rows older than the disclosed
     * {@see Config::REVOCATION_MAX_AGE_DAYS}-day window are never dialled:
     * they drop from the queue with their own localized warning, so a server
     * that is permanently gone cannot strand its bearer's row forever.
     * [review console-shell-011] The queue row names its bearer by vault
     * fingerprint, so every dial first resolves the live secret: from the
     * vault, or — for a raw fossil row load() honoured once — from the config
     * instance itself (and that secret is parked in the vault before the dial,
     * so a retryable fossil row survives its rewrite into the reference
     * shape). A row whose secret neither the vault nor the honoured fossil can
     * name is dropped from the queue with its own localized warning: the
     * revoke is un-diallable by definition, and re-dialling nothing every
     * boot would only strand the row forever.
     * Per-row accounting is unchanged from the old ->then chain: every error
     * is captured INSIDE the gather task (Semaphore::map mirrors
     * Promise\all() error semantics, so a rejection escaping $fn would abort
     * the batch and lose the other rows' results). All three disclosures
     * render from the catalog, and the age-out and lost-secret lines stack
     * onto the pending-count warning through {@see self::appendedToast()} so
     * two same-frame toasts never clobber each other [review console__shell
     * #047].
     */
    private static function pendingRevocationsCmd(ApiClient $api, Config $config): \Closure
    {
        return Cmd::promise(static function () use ($api, $config): PromiseInterface {
            /** @var list<array{server_url:string,token_ref:string,added_at:int}> $confirmed */
            $confirmed = [];
            // [review console-shell-010] The age split runs BEFORE any dial:
            // a row past the window is dropped with a warning, never retried.
            $maxAgeSeconds = Config::REVOCATION_MAX_AGE_DAYS * 86400;
            $now = time();
            /** @var list<array{server_url:string,token_ref:string,added_at:int}> $expired */
            $expired = [];
            // [review console-shell-011] Rows whose bearer the vault cannot
            // name: dropped with their own warning, never dialled, never
            // retried — the secret is gone, so there is nothing to revoke.
            /** @var list<array{server_url:string,token_ref:string,added_at:int}> $lost */
            $lost = [];
            $vault = self::revocationVault();
            $dialable = [];
            /** @var array<string, string> server_url|token_ref => resolved bearer */
            $secrets = [];
            foreach ($config->pendingRevocations as $row) {
                if ($now - $row['added_at'] > $maxAgeSeconds) {
                    $expired[] = $row;
                    continue;
                }

                $secret = $config->legacyRevocationSecret($row['token_ref'])
                    ?? $vault->revocationSecret($row['token_ref']);
                if ($secret === null) {
                    $lost[] = $row;
                    continue;
                }

                // A fossil secret lives only in this instance's memory; park
                // it now so a row that fails retryably below is still diallable
                // on the next boot [review console-shell-011].
                if ($config->legacyRevocationSecret($row['token_ref']) !== null) {
                    try {
                        $vault->parkRevocation($secret);
                    } catch (\Throwable $e) {
                        error_log('phlix-console: could not park the revocation secret: ' . $e->getMessage());
                    }
                }

                $secrets[$row['server_url'] . '|' . $row['token_ref']] = $secret;
                $dialable[] = $row;
            }
            $gather = Semaphore::new(self::REVOCATION_CONCURRENCY);

            return $gather->map(
                $dialable,
                static function (array $row) use ($api, &$confirmed, $secrets): PromiseInterface {
                    // Resolved before the gather: every dialable row has its
                    // secret in the map the split built. The empty-string arm
                    // is the belt — an un-resolved bearer could never be
                    // dialled, so the row stays queued rather than screaming
                    // an empty Authorization at the server.
                    $secret = $secrets[$row['server_url'] . '|' . $row['token_ref']] ?? '';
                    if ($secret === '') {
                        return \React\Promise\resolve(null);
                    }

                    try {
                        $bundle = new TokenBundle($secret, '');
                    } catch (\InvalidArgumentException) {
                        // Unreachable via Config::load's shape filter; belt.
                        return \React\Promise\resolve(null);
                    }

                    return $api->logoutAt($row['server_url'], $bundle)->then(
                        static function (array $_) use ($row, &$confirmed): null {
                            $confirmed[] = $row;

                            return null;
                        },
                        static function (\Throwable $e) use ($row, &$confirmed): null {
                            if ($e instanceof ApiError && ($e->statusCode === 401 || $e->statusCode === 403)) {
                                $confirmed[] = $row;
                            }

                            return null;
                        },
                    );
                },
            )->then(static function () use ($config, &$confirmed, $expired, $lost): ?Msg {
                $remaining = self::settleQueuedRevocations($confirmed, $expired, $lost);
                if ($remaining === -1) {
                    // Queue write is broken: fall back to the in-memory view
                    // minus what this run settled (confirmed rows were tried,
                    // expired rows are gone by law, lost rows cannot be
                    // dialled — none of them retries).
                    $remaining = max(
                        count($config->pendingRevocations) - count($confirmed) - count($expired) - count($lost),
                        0,
                    );
                }

                $toast = null;
                if ($remaining === 1) {
                    $toast = ShowToastMsg::warning(
                        Lang::t('boot.revocation_pending_one'),
                    );
                } elseif ($remaining > 1) {
                    $toast = ShowToastMsg::warning(
                        Lang::t('boot.revocation_pending_many', ['count' => $remaining]),
                    );
                }

                if ($expired !== []) {
                    $ageLine = count($expired) === 1
                        ? Lang::t('boot.revocation_expired_one', ['days' => Config::REVOCATION_MAX_AGE_DAYS])
                        : Lang::t(
                            'boot.revocation_expired_many',
                            ['count' => count($expired), 'days' => Config::REVOCATION_MAX_AGE_DAYS],
                        );
                    $toast = self::appendedToast($toast, $ageLine);
                }

                if ($lost !== []) {
                    // [review console-shell-011] The vault entry is gone: the
                    // revoke cannot be dialled at all, and the row leaves the
                    // queue with a disclosure rather than stranding a bearer
                    // the client can no longer name.
                    $lostLine = count($lost) === 1
                        ? Lang::t('boot.revocation_lost_one')
                        : Lang::t('boot.revocation_lost_many', ['count' => count($lost)]);
                    $toast = self::appendedToast($toast, $lostLine);
                }

                return $toast;
            });
        });
    }

    /**
     * A Cmd that validates any stored token and, if restored, fetches and
     * merges the server-persisted user settings over local defaults before
     * reporting the result. If merging fails (unavailable config path or
     * corrupted data), the local config is used and a toast is shown so the
     * app is never blocked on the server.
     */
    private static function restoreCmd(AuthStore $auth, ApiClient $api, Config $config): \Closure
    {
        return Cmd::promise(static fn (): PromiseInterface => $auth->restore()->then(
            static function (?AuthUser $user) use ($api, $config): PromiseInterface {
                if ($user === null) {
                    return \React\Promise\resolve(new BootResolvedMsg(null));
                }

                // Fetch server settings and merge; a failure falls back to local config
                // and a toast is shown so the user knows the server values were ignored.
                return $api->getUserSettings()->then(
                    static function (array $serverSettings) use ($user, $config): BootResolvedMsg {
                        try {
                            $mergedConfig = $config->withServerSettings($serverSettings);
                            // The legacy roster migration already persisted at
                            // boot inside Config::load() [review console__shell
                            // #008]; this save carries the settings merge over it.
                            $mergedConfig->save();

                            return new BootResolvedMsg($user, $mergedConfig);
                        } catch (\Throwable $e) {
                            // Config path is unavailable or corrupted; keep local defaults
                            // and surface a toast so the user understands why server values
                            // were ignored.
                            $toast = ShowToastMsg::warning(
                                ExceptionSentences::contextOnly(Lang::t('boot.settings_merge_failed'), $e),
                            );

                            return new BootResolvedMsg($user, $config, $toast);
                        }
                    },
                    static function (\Throwable $e) use ($user, $config): BootResolvedMsg {
                        // Network/fetch failure → fall back to local config and warn.
                        $toast = ShowToastMsg::warning(
                            ExceptionSentences::contextOnly(Lang::t('boot.settings_fetch_failed'), $e),
                        );

                        return new BootResolvedMsg($user, $config, $toast);
                    },
                );
            },
            // restore() is contractually non-rejecting; guard anyway so an
            // unexpected throw becomes "show login", never a crashed program.
            static fn (\Throwable $e): Msg => new BootResolvedMsg(null),
        ));
    }

    private function friendlyError(\Throwable $error): string
    {
        // The sign-in generic rides the catalog like every other
        // user-facing sentence [review console__copywriter #5 / CU-012];
        // the inline literal here was its last producer.
        return ExceptionSentences::sentence($error, 'login', Lang::t('auth.signin_failed'));
    }

    private function isInterrupt(KeyMsg $msg): bool
    {
        return $msg->type === KeyType::Char && $msg->rune === 'c' && $msg->ctrl;
    }

    // ---- stack ---------------------------------------------------------

    /** @return array{route: Route, screen: Model}|null */
    private function topFrame(): ?array
    {
        return $this->stack === [] ? null : $this->stack[count($this->stack) - 1];
    }

    private function topScreen(): ?Model
    {
        return $this->topFrame()['screen'] ?? null;
    }

    /**
     * Replace the whole stack with a single frame (auth transitions).
     *
     * @param Route  $route
     * @param Model  $screen
     * @param Config $config optional config for the replacement App; defaults to $this->config
     */
    private function replace(Route $route, Model $screen, ?Config $config = null): self
    {
        $config ??= $this->config;

        // The whole current stack is discarded — release any screen's external
        // resources first (e.g. a player's ffmpeg/ffplay) AND the App-owned audio
        // session (the now-playing music/audiobook), so a SessionExpired or logout
        // mid-playback can't leak an ffplay/mpv subprocess or strand the
        // now-playing bar on the login screen. (Audio is App-owned since it became
        // persistent across navigation, so tearing down the frames is not enough.)
        // [review console__shell 054] same single delegation the exit arms share;
        // a throw here is collected and reported, it never aborts the transition.
        $failures = [];
        $this->releaseTeardownables($failures);
        self::reportTeardownFailures('stack replace', $failures);

        // Build the replacement App directly with the given config, bypassing the
        // chain of $this->method()->... which would always use $this->config.
        return $this->copyWith([
            'config' => $config,
            'stack' => [['route' => $route, 'screen' => $screen]],
            'nowPlaying' => null,
        ]);
    }

    /**
     * Deliver a terminal download Msg to the stacked DetailScreen whose media
     * id it names [review console-screens-012]. The scan runs top-down so an
     * owner that IS the top frame keeps the exact delivery shape the fallback
     * used to hand it; a buried owner is the case the fallback stranded.
     * Returns null when no frame owns the id, leaving the top-screen fallback
     * to swallow the terminal as before.
     *
     * @param DownloadCompleteMsg|DownloadFailedMsg $msg
     *
     * @return null|array{App, ?\Closure}
     */
    private function routeDownloadTerminal(Msg $msg): ?array
    {
        $stack = $this->stack;
        for ($i = count($stack) - 1; $i >= 0; $i--) {
            $screen = $stack[$i]['screen'];
            if (!$screen instanceof DetailScreen || $screen->mediaId() !== $msg->mediaId) {
                continue;
            }

            [$next, $cmd] = $screen->update($msg);
            $stack[$i] = ['route' => $stack[$i]['route'], 'screen' => $next];

            return [$this->withStack($stack), $cmd];
        }

        return null;
    }

    /** Push a frame on top (drill-in). */
    private function push(Route $route, Model $screen): self
    {
        $stack = $this->stack;
        $stack[] = ['route' => $route, 'screen' => $screen];

        return $this->withStack($stack);
    }

    /** Pop the top frame, revealing the one beneath (never empties below 1). */
    private function popScreen(): self
    {
        if (count($this->stack) <= 1) {
            return $this;
        }

        $stack = $this->stack;
        $popped = array_pop($stack);
        // Popping permanently discards the frame (drilling back up), so release
        // its resources (idempotent — a PlayerScreen also self-tears-down on Esc).
        if ($popped['screen'] instanceof Teardownable) {
            $popped['screen']->teardown();
        }

        // [review console-screens-012] Re-show release: a covered DetailScreen
        // lost its tick chain the moment its heartbeat's mounted screen stopped
        // being the top, so a still-busy frame comes back with 'd' dead-keyed
        // and a frozen progress row. Clear that state on reveal; idempotent —
        // a frame whose terminal already landed (routed here by id) returns
        // itself untouched.
        $top = count($stack) - 1;
        $revealed = $stack[$top]['screen'];
        if ($revealed instanceof DetailScreen) {
            $stack[$top] = ['route' => $stack[$top]['route'], 'screen' => $revealed->releasedAfterCover()];
        }

        return $this->withStack($stack);
    }

    /**
     * [review console__shell 054/S-shell-13] THE one Teardownable walk every
     * exit-shaped path shares: the quit arms reach it through
     * {@see teardownForExit()} and {@see replace()} calls it directly, so the
     * app keeps a single shutdown order for screen-held resources instead of
     * duplicated per-caller traversals. sugar-core's stop lifecycle owns only
     * the terminal (run()'s finally), and its stop path exposes no cleanup
     * hook to host this registry in, so the walk — with the interface,
     * {@see Teardownable}, unchanged — stays App-side by necessity.
     * Failures are COLLECTED into $failures rather than thrown (finding 046):
     * one broken teardown must not strand the resources behind it in the
     * walk, and a buried frame is just as load-bearing as the top one
     * (console__qa C2).
     *
     * @param list<string> $failures
     */
    private function releaseTeardownables(array &$failures): void
    {
        foreach ($this->stack as $frame) {
            $screen = $frame['screen'];
            if (!$screen instanceof Teardownable) {
                continue;
            }

            try {
                $screen->teardown();
            } catch (\Throwable $e) {
                $failures[] = $screen::class . '::teardown(): ' . $e->getMessage();
            }
        }

        // The App owns the music audio now, so leaving stops ffplay/mpv too.
        $nowPlaying = $this->nowPlaying;
        if ($nowPlaying !== null) {
            try {
                $nowPlaying->teardown();
            } catch (\Throwable $e) {
                $failures[] = $nowPlaying::class . '::teardown(): ' . $e->getMessage();
            }
        }
    }

    /**
     * Report a collected teardown batch once, after every resource had its
     * turn. error_log() is the sanctioned diagnostics surface — boot points it
     * at the app's own log file ({@see redirectErrorLogOffTty()}), so the
     * report never splices text onto the TUI canvas [phlix-console-playback-030].
     *
     * @param list<string> $failures
     */
    private static function reportTeardownFailures(string $path, array $failures): void
    {
        if ($failures === []) {
            return;
        }

        error_log(
            'phlix-console: ' . $path . ' teardown reported ' . count($failures)
            . ' failure(s): ' . implode('; ', $failures)
        );
    }

    private function withTopScreen(Model $screen): self
    {
        if ($this->stack === []) {
            return $this;
        }

        $stack = $this->stack;
        $top = count($stack) - 1;
        $stack[$top] = ['route' => $stack[$top]['route'], 'screen' => $screen];

        return $this->withStack($stack);
    }

    /**
     * @param list<array{route: Route, screen: Model}> $stack
     */
    private function withStack(array $stack): self
    {
        return $this->copyWith([
            'stack' => $stack,
        ]);
    }

    /**
     * Re-flow every frame to the new size so a popped-to screen is already sized,
     * threading back any Cmd a frame emits (e.g. a grid that grew must fetch the
     * newly-revealed cells — dropping that Cmd would leave them skeletoned until
     * the next keypress).
     *
     * @return array{App, ?\Closure}
     */
    private function resized(int $cols, int $rows): array
    {
        $msg = new WindowSizeMsg($cols, $rows);
        $stack = [];
        $cmds = [];
        foreach ($this->stack as $frame) {
            [$screen, $cmd] = $frame['screen']->update($msg);
            $stack[] = ['route' => $frame['route'], 'screen' => $screen];
            if ($cmd !== null) {
                $cmds[] = $cmd;
            }
        }

        // Preserve $this->bootCmd: sugar-core dispatches the startup WindowSizeMsg
        // BEFORE calling init(), so a resize that lands first must NOT drop the
        // one-shot boot Cmd (token-restore) — else init() returns null, the
        // restore never runs, and the app hangs forever on "Connecting…".
        $app = $this->copyWith([
            'stack' => $stack,
            'bootCmd' => $this->bootCmd,
            'cols' => $cols,
            'rows' => $rows,
            'palette' => $this->palette?->resizedTo($cols, $rows),
        ]);

        return [$app, $cmds === [] ? null : Cmd::batch(...$cmds)];
    }

    // ---- accessors (for tests) ----------------------------------------

    public function route(): Route
    {
        return $this->topFrame()['route'] ?? Route::Loading;
    }

    public function screen(): ?Model
    {
        return $this->topScreen();
    }

    public function stackDepth(): int
    {
        return count($this->stack);
    }

    public function toast(): Toast
    {
        return $this->toast;
    }

    public function palette(): ?CommandPalette
    {
        return $this->palette;
    }

    /** The active UI theme (Nocturne by default). */
    public function theme(): Theme
    {
        return $this->theme;
    }

    /** The current client config (server URL, theme name, slideshow interval). */
    public function config(): Config
    {
        return $this->config;
    }

    /** The App's active playback session (music or audiobook), or null when nothing is playing. */
    public function nowPlaying(): ?NowPlayingSession
    {
        return $this->nowPlaying;
    }

    /** The current loading-skeleton animation phase (advances while a Loadable top screen loads). */
    public function shimmerPhase(): int
    {
        return $this->shimmerPhase;
    }

    /** Whether a gated shimmer animation tick is currently in flight (the single-chain guard). */
    public function isShimmerTicking(): bool
    {
        return $this->shimmerTicking;
    }

    /**
     * A copy switched to $theme (T2 uses this to apply a live theme change). The
     * theme is applied transiently to the top screen on the next render, so the
     * stacked screens need no rebuild.
     */
    public function withTheme(Theme $theme): self
    {
        return $this->copyWith([
            'theme' => $theme,
        ]);
    }

    /**
     * A copy carrying $config (Settings save persists the new theme wire id +
     * slideshow interval here so future {@see openPhoto()} pushes pick it up).
     * Every other field is preserved.
     */
    public function withConfig(Config $config): self
    {
        return $this->copyWith([
            'config' => $config,
        ]);
    }

    /**
     * A copy carrying the App's active playback session $nowPlaying (music or
     * audiobook, or null to clear it). Every other field is preserved. Internal:
     * audio transitions route through here so the now-playing bar follows the
     * session.
     */
    private function withNowPlaying(?NowPlayingSession $nowPlaying): self
    {
        return $this->copyWith([
            'nowPlaying' => $nowPlaying,
        ]);
    }

    /**
     * A copy whose music-player factory is $audioFactory (a recording fake in
     * tests). Every other field is preserved. The test seam for the App's
     * audio session (so AppTest can capture stream URLs without spawning ffplay).
     *
     * @param \Closure(string, ?int): \SugarCraft\Video\AudioPlayer $audioFactory
     */
    public function withAudioFactory(\Closure $audioFactory): self
    {
        return $this->copyWith([
            'audioFactory' => $audioFactory,
        ]);
    }

    /**
     * A copy whose drained exit reports are delivered to $dispatcher (a
     * recording closure in tests) instead of to the Program [review
     * console__shell 004]. Every other field is preserved — the seam is
     * threaded through copyDefaults() like the runtime-only Program, so the
     * copy that answers the quit is the copy that records.
     *
     * @param \Closure(AsyncCmd): void $dispatcher
     */
    public function withExitReportDispatcher(\Closure $dispatcher): self
    {
        return $this->copyWith([
            'exitReportDispatcher' => $dispatcher,
        ]);
    }

    /**
     * A copy with the metrics / HUD overlay toggled (or set explicitly). Every
     * other field is preserved — the flag persists across navigation because it
     * is threaded through every {@see withStack}/push/pop copy.
     */
    private function withMetricsVisible(bool $metricsVisible): self
    {
        return $this->copyWith([
            'metricsVisible' => $metricsVisible,
        ]);
    }
}
