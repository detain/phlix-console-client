<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Config;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\App;
use Phlix\Console\Config\Config;
use Phlix\Console\Config\ServerEntry;
use Phlix\Console\Config\TokenStore;
use Phlix\Console\Msg\BootResolvedMsg;
use Phlix\Console\Store\AuthStore;
use Phlix\Console\Tests\Api\FakeTransport;
use Phlix\Console\Tests\Support\PromiseHarness;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * Pins for [phlix-console-client__shell::S-shell-010]: the saveSettings
 * docblock used to claim the local write "is the source of truth" and that the
 * next boot "reconciles the user's most recently saved values". Neither is
 * true: there is no timestamp and no last-write-wins reconcile (the timestamp
 * law is owner-blocked on a server API change), so the shipped law is
 * server-wins-on-boot. These tests drive the REAL boot seam —
 * {@see App::restoreCmd()}'s getUserSettings arms — from the exact state a
 * failed saveSettings sync leaves behind: the newest theme is on disk locally,
 * the server still holds the older copy.
 *
 * The docblock's two claims each get their leg:
 *  - a SUCCESSFUL boot fetch overwrites the newest local theme with the
 *    server's stale copy, in memory AND in the persisted file (the loss the
 *    rewritten docblock now states);
 *  - a FAILED boot fetch keeps the newest local theme, in memory AND in the
 *    file, with the warning toast the user sees instead.
 */
final class ConfigBootThemeLawTest extends TestCase
{
    use PromiseHarness;

    private string $dir;
    private string|false $prevXdg;

    /** The newest LOCAL value: what a saveSettings whose PUT sync failed leaves on disk. */
    private const NEWEST_LOCAL_THEME = 'daylight';

    /** The server's older copy: what the next successful boot merge re-applies over it. */
    private const STALE_SERVER_THEME = 'Midnight';

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/phlix-boot-theme-law-' . bin2hex(random_bytes(6));
        $this->prevXdg = getenv('XDG_CONFIG_HOME');
        putenv('XDG_CONFIG_HOME=' . $this->dir);
        @mkdir(Config::dir(), 0o700, true);
    }

    protected function tearDown(): void
    {
        $this->prevXdg === false ? putenv('XDG_CONFIG_HOME') : putenv('XDG_CONFIG_HOME=' . $this->prevXdg);
        foreach (glob($this->dir . '/phlix/*') ?: [] as $f) {
            @unlink($f);
        }
        @unlink($this->dir . '/phlix/.config.json.lock');
        @rmdir($this->dir . '/phlix');
        @rmdir($this->dir);
        parent::tearDown();
    }

    /**
     * The disk state a failed sync leaves: the newest theme saved locally,
     * exactly as saveSettings persists it before firing the PUT.
     */
    private function localConfigWithNewestTheme(): Config
    {
        $config = new Config(
            servers: [new ServerEntry(id: 's1', label: 'Server', url: 'https://srv')],
            activeServerId: 's1',
            theme: self::NEWEST_LOCAL_THEME,
        );
        $config->save();

        return $config;
    }

    /**
     * Drive restoreCmd with me() restored and the settings GET scripted by
     * the caller through $arm (which gets the me()-primed transport and queues
     * its settings response or failure), returning the resolved
     * BootResolvedMsg.
     */
    private function runBoot(callable $arm, Config $config): BootResolvedMsg
    {
        // Seed a keyed bundle for s1 so restore() finds a token, calls me(),
        // and only then fetches + merges the server settings.
        file_put_contents(
            TokenStore::default()->path(),
            (string) json_encode(['by_server' => ['s1' => [
                'access_token' => 'tok-s1',
                'refresh_token' => '',
                'token_type' => 'Bearer',
                'expires_at' => null,
            ]]]),
        );

        $transport = (new FakeTransport())
            ->json(200, ['user' => [
                'id' => 'u1',
                'username' => 'tester',
                'email' => 't@example.test',
                'display_name' => 'Tester',
                'is_admin' => false,
                'status' => 'active',
            ]]);

        $arm($transport);

        $api = new ApiClient('https://srv', $transport);
        $auth = new AuthStore($api, TokenStore::default(), 's1');

        $restore = (new ReflectionMethod(App::class, 'restoreCmd'))->invoke(null, $auth, $api, $config);
        self::assertInstanceOf(\Closure::class, $restore);

        $async = $restore();
        self::assertInstanceOf(\SugarCraft\Core\AsyncCmd::class, $async);

        $resolved = $this->hAwait($async->promise);
        self::assertInstanceOf(BootResolvedMsg::class, $resolved);
        self::assertNotNull($resolved->user, 'the fake me() must restore a session for the boot merge to run');

        return $resolved;
    }

    public function testASuccessfulBootMergeIsServerWinsAndLosesTheNewestLocalTheme(): void
    {
        // The loss the rewritten docblock states: saveSettings' PUT failed,
        // the newest theme lives only in the local file, then the NEXT boot's
        // settings GET succeeds and answers with the server's older copy.
        // Server-wins — there is no timestamp to reconcile against.
        $config = $this->localConfigWithNewestTheme();
        $resolved = $this->runBoot(
            static fn (FakeTransport $t): FakeTransport => $t->json(200, ['theme' => self::STALE_SERVER_THEME]),
            $config,
        );

        self::assertSame(
            self::STALE_SERVER_THEME,
            $resolved->mergedConfig?->theme,
            'a successful boot merge is server-wins: the newest local theme is overwritten, not reconciled',
        );

        // The persisted sink: restoreCmd saves the merged config, so the loss
        // is not just this session's memory — the file the next boot reads
        // already carries the server's stale copy.
        $raw = json_decode((string) file_get_contents(Config::path()), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(
            self::STALE_SERVER_THEME,
            $raw['theme'] ?? null,
            'config.json on disk lost the newest local theme to the server copy',
        );
        self::assertNull($resolved->toast, 'the server-wins arm boots silently — the loss is unannounced');
    }

    public function testAFailedBootFetchKeepsTheNewestLocalTheme(): void
    {
        // The keep leg of the same law: only a boot whose settings FETCH
        // fails preserves the newest local theme — in memory, on disk, and
        // with the warning toast the docblock's "a failure is reported via
        // toast" clause promises.
        $config = $this->localConfigWithNewestTheme();
        $resolved = $this->runBoot(
            static fn (FakeTransport $t): FakeTransport => $t->fail(new \RuntimeException('server down')),
            $config,
        );

        self::assertSame(
            self::NEWEST_LOCAL_THEME,
            $resolved->mergedConfig?->theme,
            'a failed settings fetch falls back to the local config — newest theme kept',
        );

        $raw = json_decode((string) file_get_contents(Config::path()), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(
            self::NEWEST_LOCAL_THEME,
            $raw['theme'] ?? null,
            'the local file still carries the newest theme after a failed boot fetch',
        );
        self::assertNotNull($resolved->toast, 'the fallback is surfaced to the user, never silent');
    }
}
