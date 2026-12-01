<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\App;
use Phlix\Console\Config\Config;
use Phlix\Console\Config\ServerEntry;
use Phlix\Console\Config\TokenStore;
use Phlix\Console\Media\PosterLoader;
use Phlix\Console\Route;
use Phlix\Console\Screen\TakesModifierChords;
use Phlix\Console\Store\AuthStore;
use Phlix\Console\Store\LibrariesStore;
use Phlix\Console\Store\MediaStore;
use Phlix\Console\Tests\Api\FakeTransport;
use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use React\Promise\PromiseInterface;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Model;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Image\Mosaic;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * CON-3: a ctrl/alt-held Char key must never reach a screen's rune-only key
 * arms (Ctrl-Y must not confirm a destructive prompt) unless the top screen
 * opted in via {@see TakesModifierChords}. Mutation probe: drop the choke in
 * App::dispatch and testCtrlYNeverReachesAConfirmArm goes red.
 *
 * S-shell-11 [phlix-console-shell-024, phlix-console-shell-029] moved the
 * choke AHEAD of the palette/search/key-help gates and gave the ':' and '/'
 * predicates the same !alt parity the '?' gate always had. These pins hold
 * both halves: an Alt+':', Alt+'/' or Alt+'?' opens nothing and reaches
 * nothing on a plain screen; the chords that legitimately pass (Ctrl-K while
 * the palette is available, chords aimed at an opted-in screen) still behave;
 * and logged-out Ctrl-K semantics are undisturbed by the relocation.
 */
final class AppModifierChordChokeTest extends TestCase
{
    private string $dir;
    private string|false $prevXdg;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/phlix-chord-' . bin2hex(random_bytes(6));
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

    private function app(Model $screen): App
    {
        $api = new ApiClient('https://srv', new FakeTransport());

        return new App(
            new Config(servers: [new ServerEntry(id: 's1', label: 'S', url: 'https://srv')], activeServerId: 's1'),
            new AuthStore($api, TokenStore::default()),
            $api,
            new LibrariesStore($api),
            new MediaStore($api),
            new PosterLoader(Mosaic::halfBlock()),
            [['route' => Route::Browse, 'screen' => $screen]],
        );
    }

    /**
     * Same stack, authenticated session — the gate
     * App::paletteAndSearchAvailable() reads (AppPasteTest idiom).
     */
    private function loggedInApp(Model $screen): App
    {
        $transport = (new FakeTransport())->json(200, [
            'access_token' => 'a', 'refresh_token' => 'r', 'token_type' => 'Bearer', 'expires_in' => 3600,
            'user' => ['id' => 'u1', 'username' => 'root', 'is_admin' => 0, 'status' => 'active'],
        ]);
        $api = new ApiClient('https://srv', $transport);
        $auth = new AuthStore($api, TokenStore::default());
        $this->await($auth->login('root', 'secret'));

        return new App(
            new Config(servers: [new ServerEntry(id: 's1', label: 'S', url: 'https://srv')], activeServerId: 's1'),
            $auth,
            $api,
            new LibrariesStore($api),
            new MediaStore($api),
            new PosterLoader(Mosaic::halfBlock()),
            [['route' => Route::Browse, 'screen' => $screen]],
        );
    }

    /** Settle a promise on the shared event loop (AppTest::await idiom). */
    private function await(PromiseInterface $promise, float $timeout = 2.0): mixed
    {
        $state = ['done' => false, 'value' => null, 'error' => null];
        $promise->then(
            function ($v) use (&$state): void {
                $state['value'] = $v;
                $state['done'] = true;
                Loop::stop();
            },
            function ($e) use (&$state): void {
                $state['error'] = $e;
                $state['done'] = true;
                Loop::stop();
            },
        );

        if ($state['done']) {
            Loop::futureTick(static fn () => Loop::stop());
            Loop::run();
        } else {
            $timer = Loop::addTimer($timeout, static fn () => Loop::stop());
            Loop::run();
            Loop::cancelTimer($timer);
        }

        if ($state['error'] !== null) {
            throw $state['error'];
        }

        return $state['value'];
    }

    /** @return list<array{string, bool, bool}> */
    public static function chords(): array
    {
        return [['y', true, false], ['y', false, true], ['q', true, false], ['q', false, true], ['n', true, true]];
    }

    #[DataProvider('chords')]
    public function testChordNeverReachesAConfirmArm(string $rune, bool $ctrl, bool $alt): void
    {
        $screen = new ChordProbeScreen();
        $app = $this->app($screen);
        $app->update(new KeyMsg(KeyType::Char, $rune, alt: $alt, ctrl: $ctrl));
        self::assertSame(0, $screen->seen, 'modifier chord leaked to a rune-only key arm');
    }

    public function testPlainKeyStillDispatches(): void
    {
        $screen = new ChordProbeScreen();
        $this->app($screen)->update(new KeyMsg(KeyType::Char, 'y'));
        self::assertSame(1, $screen->seen);
    }

    /**
     * The HostsTextInput arm of the choke [CON-S2]: while a hosted form is
     * focused on a text field the screen types, so chords reach it; once the
     * field is not being edited the same chord is choked again.
     */
    public function testHostsTextInputScreenReceivesChordsOnlyWhileEditingText(): void
    {
        $screen = new ChordProbeHostsInputScreen();

        $screen->editing = true;
        $this->app($screen)->update(new KeyMsg(KeyType::Char, 'u', ctrl: true));
        self::assertSame(1, $screen->seen, 'a chord reaches a screen that is editing text');

        $screen->editing = false;
        $this->app($screen)->update(new KeyMsg(KeyType::Char, 'u', ctrl: true));
        self::assertSame(1, $screen->seen, 'the choke holds once the field is not being edited');
    }

    /**
     * ServersScreen's 'h' refresh arm guards !alt as well as !ctrl [CON-S2]:
     * Alt+h must not refresh the list the way a plain 'h' does.
     */
    public function testServersScreenHRefreshIgnoresAltChord(): void
    {
        $screen = new \Phlix\Console\Screen\ServersScreen(
            [new ServerEntry(id: 's1', label: 'S', url: 'https://srv')],
            's1',
        );

        [, $plainCmd] = $screen->update(new KeyMsg(KeyType::Char, 'h'));
        self::assertNotNull($plainCmd, 'plain h refreshes the list');

        [$next, $altCmd] = $screen->update(new KeyMsg(KeyType::Char, 'h', alt: true));
        self::assertNull($altCmd, 'alt+h must not trigger the refresh');
        self::assertSame($screen, $next);
    }

    public function testOptedInTypedBufferScreenReceivesChords(): void
    {
        $screen = new ChordProbeTypedScreen();
        $this->app($screen)->update(new KeyMsg(KeyType::Char, 'u', ctrl: true));
        self::assertSame(1, $screen->seen);
    }

    /**
     * The ordering matrix [phlix-console-shell-024]: a logged-in app whose top
     * screen captures nothing must drop every gate-rune chord at the choke —
     * no overlay opens AND the screen never sees the key. Before the move the
     * gates ran first and Alt+':' / Alt+'/' opened the palette/search through
     * their rune-only match.
     *
     * @return list<array{string, bool, bool}>
     */
    public static function gateChords(): array
    {
        return [
            [':', false, true],
            [':', true, false],
            ['/', false, true],
            ['/', true, false],
            ['?', false, true],
            ['?', true, false],
            ['k', false, true], // Alt-K: only Ctrl-K is the palette toggle
        ];
    }

    #[DataProvider('gateChords')]
    public function testGateRuneChordsAreDroppedAheadOfTheGates(string $rune, bool $ctrl, bool $alt): void
    {
        $screen = new ChordProbeScreen();
        [$next] = $this->loggedInApp($screen)->update(new KeyMsg(KeyType::Char, $rune, alt: $alt, ctrl: $ctrl));

        self::assertSame(0, $screen->seen, 'a chord must not reach the screen beneath the gates');
        self::assertNull($next->palette(), 'a chord must not open the palette through a gate');
        self::assertSame(Route::Browse, $next->route(), 'a chord must not open search or key-help through a gate');
    }

    /** Positive controls: the unmodified gate keys and the exempt Ctrl-K still work. */
    public function testPlainGateKeysAndCtrlKStillWorkOnALoggedInApp(): void
    {
        [$viaColon] = $this->loggedInApp(new ChordProbeScreen())->update(new KeyMsg(KeyType::Char, ':'));
        self::assertNotNull($viaColon->palette(), 'plain colon still opens the palette');

        [$viaSlash] = $this->loggedInApp(new ChordProbeScreen())->update(new KeyMsg(KeyType::Char, '/'));
        self::assertSame(Route::Search, $viaSlash->route(), 'plain slash still opens global search');

        [$viaHelp] = $this->loggedInApp(new ChordProbeScreen())->update(new KeyMsg(KeyType::Char, '?'));
        self::assertSame(Route::KeyHelp, $viaHelp->route(), 'plain question still opens the key reference');

        [$viaCtrlK] = $this->loggedInApp(new ChordProbeScreen())->update(new KeyMsg(KeyType::Char, 'k', ctrl: true));
        self::assertNotNull($viaCtrlK->palette(), 'the Ctrl-K exemption still opens the palette');
    }

    /**
     * The predicate teeth [phlix-console-shell-029]: when the chord legally
     * passes the choke (an opted-in typed screen), the gates themselves must
     * still reject the alt-held rune — parity with the '?' gate — so the key
     * lands in the screen instead of popping an overlay beneath the user.
     */
    public function testOptedInTypedScreenKeepsAltGateRunesFromOpeningOverlays(): void
    {
        $colonScreen = new ChordProbeTypedScreen();
        [$afterColon] = $this->loggedInApp($colonScreen)->update(new KeyMsg(KeyType::Char, ':', alt: true));
        self::assertSame(1, $colonScreen->seen, 'the opted-in screen receives the chord');
        self::assertNull($afterColon->palette(), 'Alt+: must not pop the palette even for an opted-in screen');

        $slashScreen = new ChordProbeTypedScreen();
        [$afterSlash] = $this->loggedInApp($slashScreen)->update(new KeyMsg(KeyType::Char, '/', alt: true));
        self::assertSame(1, $slashScreen->seen);
        self::assertSame(Route::Browse, $afterSlash->route(), 'Alt+/ must not open global search');

        $helpScreen = new ChordProbeTypedScreen();
        [$afterHelp] = $this->loggedInApp($helpScreen)->update(new KeyMsg(KeyType::Char, '?', alt: true));
        self::assertSame(1, $helpScreen->seen);
        self::assertSame(Route::Browse, $afterHelp->route(), 'Alt+? must not open the key reference');
    }

    /**
     * Same law through the HostsTextInput arm: while a hosted field is being
     * edited the chord belongs to the field, never to a global overlay.
     */
    public function testEditingTextScreenReceivesAltGateRunesWithoutOpeningOverlays(): void
    {
        $colonScreen = new ChordProbeHostsInputScreen();
        $colonScreen->editing = true;
        [$afterColon] = $this->loggedInApp($colonScreen)->update(new KeyMsg(KeyType::Char, ':', alt: true));
        self::assertSame(1, $colonScreen->seen, 'the focused field receives the chord');
        self::assertNull($afterColon->palette(), 'Alt+: on a focused field must not open the palette');

        $slashScreen = new ChordProbeHostsInputScreen();
        $slashScreen->editing = true;
        [$afterSlash] = $this->loggedInApp($slashScreen)->update(new KeyMsg(KeyType::Char, '/', alt: true));
        self::assertSame(1, $slashScreen->seen);
        self::assertSame(Route::Browse, $afterSlash->route(), 'Alt+/ on a focused field must not open search');
    }

    /**
     * The relocation must not disturb the logged-out shape: Ctrl-K opens
     * nothing without a session, and an opted-in screen still receives the
     * chord (it fell through the same way when the choke sat below the gates).
     */
    public function testLoggedOutCtrlKIsChokedOrDeliveredNeverBoth(): void
    {
        $plainScreen = new ChordProbeScreen();
        [$afterPlain] = $this->app($plainScreen)->update(new KeyMsg(KeyType::Char, 'k', ctrl: true));
        self::assertSame(0, $plainScreen->seen, 'logged out, Ctrl-K is choked on a plain screen');
        self::assertNull($afterPlain->palette(), 'logged out, Ctrl-K opens nothing');

        $typedScreen = new ChordProbeHostsInputScreen();
        $typedScreen->editing = true;
        [$afterTyped] = $this->app($typedScreen)->update(new KeyMsg(KeyType::Char, 'k', ctrl: true));
        self::assertSame(1, $typedScreen->seen, 'an opted-in screen still receives Ctrl-K');
        self::assertNull($afterTyped->palette(), 'and still no palette without a session');
    }
}

/** Counts every KeyMsg it receives. */
class ChordProbeScreen implements Model
{
    public int $seen = 0;

    public function init(): ?\Closure
    {
        return null;
    }

    public function update(Msg $msg): array
    {
        if ($msg instanceof KeyMsg) {
            $this->seen++;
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

final class ChordProbeHostsInputScreen extends ChordProbeScreen implements \Phlix\Console\Screen\HostsTextInput
{
    public bool $editing = false;

    public function isEditingText(): bool
    {
        return $this->editing;
    }
}

final class ChordProbeTypedScreen extends ChordProbeScreen implements TakesModifierChords
{
}
