<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Unit;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\App;
use Phlix\Console\Config\Config;
use Phlix\Console\Config\ServerEntry;
use Phlix\Console\Config\TokenStore;
use Phlix\Console\Media\PosterLoader;
use Phlix\Console\Msg\NavigateBackMsg;
use Phlix\Console\Msg\OpenCollectionsMsg;
use Phlix\Console\Msg\OpenDeviceSessionsMsg;
use Phlix\Console\Msg\OpenFederationSharesMsg;
use Phlix\Console\Msg\OpenFavoritesMsg;
use Phlix\Console\Msg\OpenInviteLinksMsg;
use Phlix\Console\Msg\OpenMusicArtistsMsg;
use Phlix\Console\Msg\OpenMusicForArtistMsg;
use Phlix\Console\Msg\OpenRegisterMsg;
use Phlix\Console\Msg\OpenSharedWithMeMsg;
use Phlix\Console\Route;
use Phlix\Console\Screen\ArtistAlbumsScreen;
use Phlix\Console\Screen\CollectionsScreen;
use Phlix\Console\Screen\DeviceSessionsScreen;
use Phlix\Console\Screen\FavoritesScreen;
use Phlix\Console\Screen\FederationSharesScreen;
use Phlix\Console\Screen\InviteLinksScreen;
use Phlix\Console\Screen\MusicArtistsScreen;
use Phlix\Console\Screen\RegisterScreen;
use Phlix\Console\Screen\SharedWithMeScreen;
use Phlix\Console\Store\AuthStore;
use Phlix\Console\Store\LibrariesStore;
use Phlix\Console\Store\MediaStore;
use Phlix\Console\Tests\Api\FakeTransport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use SugarCraft\Core\Model;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Subscriptions;
use SugarCraft\Image\Mosaic;

/**
 * [review console__srphp, M-CONSOLE-59] the dispatch delegate ladder was folded
 * into App::msgHandlers(), one map entry per message class. The full AppTest
 * suite already proves the routing is behavior-identical arm-for-arm; this guard
 * pins the STRUCTURE so the ladder cannot creep back:
 *
 *  1. the map is real: keys are Msg class names, values are 2-parameter closures;
 *  2. the conditional arms deliberately stay OUT of the map (KeyMsg subclasses
 *     exist in the vendor tree, and the palette/boot gates are control flow);
 *  3. no folded arm was resurrected as an `instanceof` branch in dispatch().
 *
 * [finding console-shell-018, S-shell-14] the structural guard alone left eight
 * deep-link arms (the palette/navigate-away openers) with zero dispatch-through
 * coverage — a mis-keyed or swapped handler could keep every existing test
 * green. The parameterized arm test below exercises each of the eight by
 * dispatching its real Msg through App::update() and asserting the expected
 * screen push AND the stack semantics post-S-shell-12: the seven drill-in arms
 * push one frame and leave the standing screen underneath, while the register
 * arm travels the auth replace() path and lands on a one-frame stack.
 */
final class AppDispatchMapTest extends TestCase
{
    private string $dir;
    private string|false $prevXdg;

    protected function setUp(): void
    {
        parent::setUp();
        // The harness constructs TokenStore::default() (like the AppTest /
        // ServerSwitchInvalidationTest precedents); keep any config side effect
        // out of the real home.
        $this->dir = sys_get_temp_dir() . '/phlix-dispatchmap-' . bin2hex(random_bytes(6));
        $this->prevXdg = getenv('XDG_CONFIG_HOME');
        putenv('XDG_CONFIG_HOME=' . $this->dir);
    }

    protected function tearDown(): void
    {
        $this->prevXdg === false ? putenv('XDG_CONFIG_HOME') : putenv('XDG_CONFIG_HOME=' . $this->prevXdg);
        foreach (glob($this->dir . '/phlix/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->dir . '/phlix');
        @rmdir($this->dir);
        parent::tearDown();
    }
    /**
     * @return array<class-string<Msg>, \Closure>
     */
    private static function handlers(): array
    {
        $method = new ReflectionMethod(App::class, 'msgHandlers');
        $method->setAccessible(true);

        /** @var array<class-string<Msg>, \Closure> $handlers */
        $handlers = $method->invoke(null);

        return $handlers;
    }

    public function testTheHandlerMapIsBuiltFromRealMsgClasses(): void
    {
        $handlers = self::handlers();

        self::assertGreaterThanOrEqual(60, count($handlers), 'the ladder had 63 delegate arms — the map must carry them');

        foreach ($handlers as $class => $handler) {
            self::assertTrue(class_exists($class), "map key {$class} must resolve to a real class");
            self::assertContains(Msg::class, class_implements($class) ?: [], "map key {$class} must implement Msg");
            self::assertInstanceOf(\Closure::class, $handler);
            self::assertSame(2, (new \ReflectionFunction($handler))->getNumberOfParameters(), "{$class} handler takes (App, Msg)");
        }
    }

    public function testTheConditionalArmsStayOutOfTheExactClassMap(): void
    {
        $handlers = self::handlers();

        // KeyMsg has vendor subclasses and every key arm is conditional; the
        // window/paste/boot arms carry control flow. None may be keyed by class.
        foreach ([KeyMsg::class, \SugarCraft\Core\Msg\WindowSizeMsg::class, \SugarCraft\Core\Msg\PasteMsg::class, \Phlix\Console\Msg\BootResolvedMsg::class] as $kept) {
            self::assertArrayNotHasKey($kept, $handlers, "{$kept} must stay a ladder arm — its dispatch is conditional");
        }
    }

    public function testNoFoldedDelegateArmWasResurrectedInTheLadder(): void
    {
        $lines = file(dirname(__DIR__, 2) . '/src/App.php');
        $method = new ReflectionMethod(App::class, 'dispatch');
        $ladder = implode('', array_slice($lines, (int) $method->getStartLine() - 1, (int) $method->getEndLine() - (int) $method->getStartLine() + 1));

        foreach (array_keys(self::handlers()) as $class) {
            $short = substr($class, (int) strrpos($class, '\\') + 1);
            self::assertStringNotContainsString(
                '$msg instanceof ' . $short,
                $ladder,
                "{$short} is mapped — an instanceof arm in dispatch() would double-route it",
            );
        }
    }

    public function testTheMapIsMemoizedAcrossCalls(): void
    {
        self::assertSame(self::handlers(), self::handlers(), 'the static memo must hand back the identical build');
    }

    /**
     * The eight deep-link arms the finding names — each row dispatches the real
     * Msg and pins (route, screen class, stack semantics). The flag selects the
     * post-S-shell-12 stack law: push arms add one frame over the standing
     * screen; the register arm travels replace() and owns a one-frame stack.
     *
     * @return array<string, array{0: Msg, 1: Route, 2: class-string<Model>, 3: bool}>
     */
    public static function deepLinkArms(): array
    {
        return [
            'favorites' => [new OpenFavoritesMsg(), Route::Favorites, FavoritesScreen::class, true],
            'collections' => [new OpenCollectionsMsg(), Route::Collections, CollectionsScreen::class, true],
            'sharedWithMe' => [new OpenSharedWithMeMsg(), Route::SharedWithMe, SharedWithMeScreen::class, true],
            'inviteLinks' => [new OpenInviteLinksMsg(), Route::InviteLinks, InviteLinksScreen::class, true],
            'federationShares' => [
                new OpenFederationSharesMsg(), Route::FederationShares, FederationSharesScreen::class, true,
            ],
            // [phlix-console-once-025, S-console-once-18] the ninth arm: the
            // palette/Settings 'd' opener added by the sign-in devices wave.
            'deviceSessions' => [
                new OpenDeviceSessionsMsg(), Route::DeviceSessions, DeviceSessionsScreen::class, true,
            ],
            'musicArtists' => [new OpenMusicArtistsMsg(), Route::MusicArtists, MusicArtistsScreen::class, true],
            'register' => [new OpenRegisterMsg(), Route::Register, RegisterScreen::class, false],
            'musicArtistAlbums' => [
                new OpenMusicForArtistMsg('The Beatles'), Route::MusicArtistAlbums, ArtistAlbumsScreen::class, true,
            ],
        ];
    }

    #[DataProvider('deepLinkArms')]
    public function testEachDeepLinkArmDispatchesToItsExpectedScreen(
        Msg $msg,
        Route $route,
        string $screenClass,
        bool $pushes,
    ): void {
        $handlers = self::handlers();
        $class = $msg::class;
        self::assertArrayHasKey($class, $handlers, $class . ' must stay a mapped arm (map completeness)');

        $standing = new DispatchProbeScreen();
        $app = $this->appOnBrowse($standing);
        self::assertSame(1, $app->stackDepth(), 'precondition — the harness stands on one Browse frame');

        [$next, $cmd] = $app->update($msg);

        self::assertSame($route, $next->route(), $class . ' must land on its own route');
        self::assertInstanceOf($screenClass, $next->screen(), $class . ' must push its own screen');

        if ($pushes) {
            self::assertSame(2, $next->stackDepth(), $class . ' is a drill-in: exactly one frame added');
            self::assertInstanceOf(\Closure::class, $cmd, $class . "'s screen fetches on enter");
            [$back] = $next->update(new NavigateBackMsg());
            self::assertSame($standing, $back->screen(), 'the standing screen survives underneath the pushed arm');
        } else {
            self::assertSame(1, $next->stackDepth(), $class . ' travels the auth replace() path: a one-frame stack');
        }
    }

    /**
     * Every arm in the dispatch map must keep a real behavioral call site
     * under tests/ — either `new <Key>(` anywhere (the DataProvider arms)
     * or `->update(<Key>` (the direct-dispatch arms, including factory
     * statics like ShowToastMsg::error()). [finding phlix-console-msg-013,
     * S-msg-16] The guard names the key so a future rename or unrouting
     * fails loudly at the missing coverage rather than silently.
     */
    public function testEveryMappedArmHasADispatchCallSiteUnderTests(): void
    {
        $root = dirname(__DIR__, 2) . '/tests';
        $source = '';
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
        );
        foreach ($files as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $source .= file_get_contents($file->getPathname());
            }
        }
        self::assertNotSame('', $source, 'the dispatch-coverage guard must find test sources to scan');

        foreach (array_keys(self::handlers()) as $class) {
            $short = substr((string) $class, (int) strrpos((string) $class, '\\') + 1);
            $pattern = '/(?:new\s+|->update\(\s*)(?:\\\\?[A-Za-z0-9_\\\\]*\\\\)?' . $short . '\b/';
            self::assertSame(
                1,
                preg_match($pattern, $source),
                $short . ' is mapped in App but has no dispatch call site under tests/ (S-msg-16 coverage guard)',
            );
        }
    }

    /**
     * An App on a single-frame stack (the Browse-shaped standing state) built
     * the ServerSwitchInvalidationTest way — direct construction, no boot()
     * side effects, so only the dispatch under test runs. FakeTransport is
     * never invoked: every arm's init() command is asserted to EXIST but is
     * deliberately not executed.
     */
    private function appOnBrowse(Model $standing): App
    {
        $api = new ApiClient('https://srv', new FakeTransport());

        return new App(
            new Config(servers: [new ServerEntry(id: 's1', label: 'Server', url: 'https://srv')], activeServerId: 's1'),
            new AuthStore($api, TokenStore::default()),
            $api,
            new LibrariesStore($api),
            new MediaStore($api),
            new PosterLoader(Mosaic::halfBlock()),
            [['route' => Route::Browse, 'screen' => $standing]],
        );
    }
}

/**
 * A neutral standing-screen double so the arm test can prove the push arms
 * leave the frame underneath intact (the register arm discards it by design —
 * replace() is the auth-transition stack law).
 */
final class DispatchProbeScreen implements Model
{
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

    public function subscriptions(): ?Subscriptions
    {
        return null;
    }
}
