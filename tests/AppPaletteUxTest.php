<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\Dto\MediaItem;
use Phlix\Console\Api\Dto\SyncPlaySession;
use Phlix\Console\Api\SyncPlay\SyncPlayService;
use Phlix\Console\App;
use Phlix\Console\Config\Config;
use Phlix\Console\Config\ServerEntry;
use Phlix\Console\Config\TokenStore;
use Phlix\Console\Media\PosterLoader;
use Phlix\Console\Msg\ShowToastMsg;
use Phlix\Console\Route;
use Phlix\Console\Screen\Loadable;
use Phlix\Console\Screen\PlayerScreen;
use Phlix\Console\Screen\Shimmering;
use Phlix\Console\Store\AuthStore;
use Phlix\Console\Store\LibrariesStore;
use Phlix\Console\Store\MediaStore;
use Phlix\Console\Tests\Api\FakeTransport;
use PHPUnit\Framework\TestCase;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Model;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Subscriptions;
use SugarCraft\Image\Mosaic;
use SugarCraft\Toast\Position;
use SugarCraft\Toast\Toast;
use SugarCraft\Toast\ToastType;
use Phlix\Console\Tests\Support\PromiseHarness;

/**
 * The S-shell-029 UX polish bundle, App-level legs:
 *
 * 1. PageUp/PageDown/Home/End scroll the palette selection while it is open
 *    (they used to fall into the modal swallow arm) [finding
 *    phlix-console-shell-029].
 * 2. A rejected palette libraries fetch logs the reason and surfaces exactly
 *    ONE error toast (it used to resolve to null — fully silent).
 * 3. The config-file `no_motion` knob is honored at the App's shimmer gate
 *    alongside the NO_MOTION/PHLIX_NO_ANIMATION env pair.
 * 4. While a SyncPlay room box occupies the player's top-right corner, the
 *    toast host anchors clear of it (frame test on the composed view).
 */
final class AppPaletteUxTest extends TestCase
{
    use PromiseHarness;

    private string $dir;
    private string|false $prevXdg;

    protected function setUp(): void
    {
        parent::setUp();
        \SugarCraft\Core\I18n\T::reset();
        $this->dir = sys_get_temp_dir() . '/phlix-shell029-' . bin2hex(random_bytes(6));
        // The dir is created here, not as a side effect of the login's token
        // persist: the shared harness skips the loop when a promise settles
        // synchronously (the AuthStore flush-pending law), so the persist's
        // futureTick never runs during these legs — and the palette-rejection
        // leg's error_log target must exist regardless.
        @mkdir($this->dir, 0777, true);
        // Redirect config + token persistence into a temp dir (the logged-in
        // helper performs a real AuthStore::login, which writes a token file).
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

    // ---- helpers --------------------------------------------------------

    /**
     * A logged-in App over one plain frame (the palette gate
     * App::paletteAndSearchAvailable() reads `auth->currentUser()`).
     *
     * @param list<array{route: Route, screen: Model}> $stack
     */
    private function loggedInApp(array $stack, bool $noMotion = false, ?Toast $toast = null): App
    {
        $transport = (new FakeTransport())->json(200, [
            'access_token' => 'a', 'refresh_token' => 'r', 'token_type' => 'Bearer', 'expires_in' => 3600,
            'user' => ['id' => 'u1', 'username' => 'root', 'is_admin' => 0, 'status' => 'active'],
        ]);
        $api = new ApiClient('https://srv', $transport);
        $auth = new AuthStore($api, TokenStore::default());
        $this->hResolve($auth->login('root', 'secret'));

        return new App(
            new Config(
                servers: [new ServerEntry(id: 's1', label: 'S', url: 'https://srv')],
                activeServerId: 's1',
                noMotion: $noMotion,
            ),
            $auth,
            $api,
            new LibrariesStore($api),
            new MediaStore($api),
            new PosterLoader(Mosaic::halfBlock()),
            $stack,
            toast: $toast,
        );
    }

    /** @return list<Msg> every Msg the (possibly async/batched) Cmd produces */
    private function runCmdMsgs(?\Closure $cmd): array
    {
        if ($cmd === null) {
            return [];
        }
        $result = $cmd();
        if ($result instanceof \SugarCraft\Core\BatchMsg) {
            $msgs = [];
            foreach ($result->cmds as $child) {
                foreach ($this->runCmdMsgs($child) as $m) {
                    $msgs[] = $m;
                }
            }

            return $msgs;
        }
        if ($result instanceof \SugarCraft\Core\AsyncCmd) {
            $msg = $this->hResolve($result->promise);

            return $msg instanceof Msg ? [$msg] : [];
        }

        return $result instanceof Msg ? [$result] : [];
    }

    private function ctrlK(): KeyMsg
    {
        return new KeyMsg(KeyType::Char, 'k', ctrl: true);
    }

    /** The row index of the first frame line containing $needle. */
    private function lineOf(string $frame, string $needle): int
    {
        foreach (explode("\n", $frame) as $i => $line) {
            if (str_contains($line, $needle)) {
                return $i;
            }
        }

        return -1;
    }

    // ---- 1. palette paging keys -------------------------------------------

    /**
     * [finding phlix-console-shell-029] The paging keys must map to selection
     * movement, not swallow: the 22 static actions paint a 12-row box (10
     * item rows) on a 24-row terminal, so PageDown lands on the 11th action.
     */
    public function testPalettePagingKeysMoveTheSelection(): void
    {
        $app = $this->loggedInApp([['route' => Route::Browse, 'screen' => new PlainScreen()]]);
        [$open] = $app->update($this->ctrlK());
        self::assertNotNull($open->palette());

        [$paged] = $open->update(new KeyMsg(KeyType::PageDown));
        self::assertSame(
            'Music Albums',
            $paged->palette()?->selectedAction()?->label,
            'PageDown jumps one painted page (row 11), the palette stays open',
        );

        [$back] = $paged->update(new KeyMsg(KeyType::PageUp));
        self::assertSame('Search', $back->palette()?->selectedAction()?->label, 'PageUp is the inverse');

        [$end] = $open->update(new KeyMsg(KeyType::End));
        self::assertSame('Quit', $end->palette()?->selectedAction()?->label, 'End jumps to the last action');

        [$home] = $end->update(new KeyMsg(KeyType::Home));
        self::assertSame('Search', $home->palette()?->selectedAction()?->label, 'Home jumps to the first action');
    }

    // ---- 2. palette fetch rejection is visible ---------------------------

    /**
     * [finding phlix-console-shell-029] A rejected libraries fetch used to
     * resolve to null — fully silent. It now logs the reason once and ships
     * exactly one error toast naming it. The rejection here is FakeTransport's
     * over-drain (no scripted libraries response), which rejects the request.
     */
    public function testAPaletteFetchRejectionLogsAndToastsOnce(): void
    {
        $app = $this->loggedInApp([['route' => Route::Browse, 'screen' => new PlainScreen()]]);
        [, $cmd] = $app->update($this->ctrlK());
        self::assertNotNull($cmd, 'opening fires the libraries fetch');

        $logFile = $this->dir . '/errlog';
        $previous = ini_get('error_log');
        ini_set('error_log', $logFile);
        try {
            $msgs = $this->runCmdMsgs($cmd);
        } finally {
            ini_set('error_log', is_string($previous) ? $previous : '');
        }

        $toasts = array_values(array_filter($msgs, static fn (Msg $m): bool => $m instanceof ShowToastMsg));
        self::assertCount(1, $toasts, 'the rejection surfaces exactly ONE toast (never one per retry leg)');
        $toast = $toasts[0];
        self::assertInstanceOf(ShowToastMsg::class, $toast);
        self::assertSame(ToastType::Error, $toast->type, 'a fetch failure is an error toast');
        self::assertSame('Could not load the libraries for the palette.', $toast->message);

        $logged = (string) @file_get_contents($logFile);
        self::assertSame(
            1,
            substr_count($logged, 'phlix-console: palette libraries fetch failed:'),
            'the reason is logged exactly once alongside the toast',
        );
    }

    // ---- 3. the config-file Motion knob -----------------------------------

    /**
     * [finding phlix-console-shell-029] The App's shimmer gate honors the
     * persisted `no_motion` value alongside the env pair: a loading top screen
     * arms the shimmer tick when the knob is false and never arms it when the
     * config file says no_motion.
     */
    public function testTheMotionConfigKnobStopsTheShimmerArm(): void
    {
        $stack = [['route' => Route::Browse, 'screen' => new LoadingScreen()]];

        $animate = $this->loggedInApp($stack);
        [$armed] = $animate->update(new KeyMsg(KeyType::Char, 'x'));
        self::assertTrue($armed->isShimmerTicking(), 'without the knob a loading screen arms the shimmer');

        $frozen = $this->loggedInApp($stack, noMotion: true);
        [$still] = $frozen->update(new KeyMsg(KeyType::Char, 'x'));
        self::assertFalse($still->isShimmerTicking(), 'no_motion: true in the config file freezes the shimmer');
    }

    // ---- 4. toast anchor vs the SyncPlay overlay --------------------------

    /**
     * [finding phlix-console-shell-029] The room box splices into the
     * top-right corner of the player frame; while it is present the toast must
     * anchor clear of it (the right rail's vertical middle), not paint over
     * the room name. Without a room the default top-right anchor is unchanged.
     */
    public function testTheToastAnchorsClearOfTheSyncPlayRoomBox(): void
    {
        $toast = fn (): Toast => Toast::new()
            ->withPosition(Position::TopRight)
            ->alert(ToastType::Info, 'ANCHOR_PROBE', microtime(true) + 60.0);

        // In a room: mirror what onSyncPlayJoined + the service session carry.
        $screen = $this->playerScreen();
        $roomName = new \ReflectionProperty(PlayerScreen::class, 'syncPlayRoomName');
        $roomName->setAccessible(true);
        $roomName->setValue($screen, 'Movie Night');
        $members = new \ReflectionProperty(PlayerScreen::class, 'syncPlayMemberCount');
        $members->setAccessible(true);
        $members->setValue($screen, 3);
        $serviceProp = new \ReflectionProperty(PlayerScreen::class, 'syncPlayService');
        $serviceProp->setAccessible(true);
        /** @var SyncPlayService $service */
        $service = $serviceProp->getValue($screen);
        $session = new \ReflectionProperty(SyncPlayService::class, 'session');
        $session->setAccessible(true);
        $session->setValue($service, new SyncPlaySession('r1', 'https://srv'));

        $frame = $this->loggedInApp([['route' => Route::Player, 'screen' => $screen]], toast: $toast())->view();
        self::assertIsString($frame);
        $roomIdx = $this->lineOf((string) $frame, 'Movie Night');
        $toastIdx = $this->lineOf((string) $frame, 'ANCHOR_PROBE');
        self::assertGreaterThanOrEqual(0, $roomIdx, 'the room box is on the frame');
        self::assertGreaterThanOrEqual(0, $toastIdx, 'the toast is on the frame');
        self::assertGreaterThan($roomIdx, $toastIdx, 'the toast anchors BELOW the top-right room box, never over it');

        // No room: the default top-right anchor keeps the top of the right rail.
        // [S-screens-037] the rail it keeps is now the CONTENT PANE's: the toast
        // is anchored inside the chrome, so its message row rides the pane's
        // second row (the panel border is row 3, the box's own top border row 4)
        // instead of the frame's outer `╭───╮` row. The contrast this leg owns is
        // TOP-of-rail versus the MiddleRight drop an in-room player gets, so it
        // pins the ordering rather than a border-crossing row number.
        $plain = $this->loggedInApp(
            [['route' => Route::Player, 'screen' => $this->playerScreen()]],
            toast: $toast(),
        )->view();
        self::assertGreaterThanOrEqual(
            4,
            $this->lineOf((string) $plain, 'ANCHOR_PROBE'),
            'the solo anchor sits inside the content pane, never across the chrome',
        );
        self::assertLessThan(
            $toastIdx,
            $this->lineOf((string) $plain, 'ANCHOR_PROBE'),
            'solo playback keeps the stock TOP-right anchor (the room case drops it to the middle)',
        );
    }

    private function playerScreen(): PlayerScreen
    {
        $item = MediaItem::fromArray([
            'id' => 'm1',
            'name' => 'Test Movie',
            'type' => 'movie',
            'stream_url' => 'https://srv/media/m1/stream?exp=1&sig=abc',
        ]);
        $api = new ApiClient('https://srv', new FakeTransport());
        $factory = static fn (string $u, int $c, int $r): \SugarCraft\Video\Player => throw new \RuntimeException('unused');

        return new PlayerScreen($item, 'https://srv', $api, $factory, new SyncPlayService($api), cols: 80, rows: 24);
    }
}

/** A plain non-capturing Model for palette legs. */
final class PlainScreen implements Model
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

/** A {@see Loadable}+{@see Shimmering} screen that is permanently loading. */
final class LoadingScreen implements Loadable, Shimmering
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

    public function isLoading(): bool
    {
        return true;
    }

    public function withShimmerPhase(int $phase): static
    {
        return $this;
    }
}
