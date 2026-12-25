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
use Phlix\Console\Media\PosterLoader;
use Phlix\Console\Msg\BootResolvedMsg;
use Phlix\Console\Store\AuthStore;
use Phlix\Console\Store\LibrariesStore;
use Phlix\Console\Store\MediaStore;
use Phlix\Console\Tests\Api\FakeTransport;
use Phlix\Console\Tests\Support\AwaitPromise;
use Phlix\Console\Ui\Theme;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use SugarCraft\Image\Mosaic;

/**
 * End-to-end proof for [review console-shell-003]: a crafted control-byte theme
 * id arriving in a fake `GET /api/v1/users/me/settings` payload must land
 * sanitized through the REAL boot merge — {@see App::restoreCmd()}'s
 * withServerSettings + save() leg — so hostile bytes never persist to
 * config.json, and the {@see Theme::fallbackDisclosure()} that names an unknown
 * id renders no raw control sequences.
 *
 * restoreCmd is the documented save path (its whole job is to merge server
 * settings over local defaults and persist them); driving it directly, the same
 * way AppBootRevocationDrainTest drives its private boot helper, keeps the
 * assertion on the seam the finding names without booting a TUI.
 */
final class ConfigThemeIngestTest extends TestCase
{
    use AwaitPromise;

    private string $dir;
    private string|false $prevXdg;

    /** SGR + OSC-title + erase + DEL + NUL wrapped around a visible slug. */
    private const HOSTILE_THEME = "\x1b[31macme-noir\x1b[0m \x1b]0;stolen\x07Theme\x1b[2J\x07\x7f\x00";

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/phlix-theme-ingest-' . bin2hex(random_bytes(6));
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
     * Drive restoreCmd against a transport that answers me() then the settings
     * GET, and return the resolved BootResolvedMsg.
     */
    private function runRestore(array $settingsBody): BootResolvedMsg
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
            ]])
            ->json(200, $settingsBody);

        $api = new ApiClient('https://srv', $transport);
        $auth = new AuthStore($api, TokenStore::default(), 's1');
        $config = new Config(
            servers: [new ServerEntry(id: 's1', label: 'Server', url: 'https://srv')],
            activeServerId: 's1',
            theme: 'Midnight',
        );

        $restore = (new ReflectionMethod(App::class, 'restoreCmd'))->invoke(null, $auth, $api, $config);
        self::assertInstanceOf(\Closure::class, $restore);

        $async = $restore();
        self::assertInstanceOf(\SugarCraft\Core\AsyncCmd::class, $async);

        $resolved = $this->await($async->promise);
        self::assertInstanceOf(BootResolvedMsg::class, $resolved);
        self::assertNotNull($resolved->user, 'the fake me() must restore a session for the merge to run');

        return $resolved;
    }

    public function testCraftedThemeIdLandsSanitizedInPersistedConfig(): void
    {
        $resolved = $this->runRestore(['theme' => self::HOSTILE_THEME]);

        $merged = $resolved->mergedConfig;
        self::assertInstanceOf(Config::class, $merged);
        self::assertSame('acme-noir Theme', $merged->theme, 'the visible slug survives; the escapes do not');

        // The real sink: restoreCmd persists the merged config through save().
        // json_encode escapes C0 as \uXXXX but leaves DEL verbatim and rejects
        // malformed UTF-8, so a raw payload would poison or silently empty the
        // file — the sanitized value is what must be on disk.
        $raw = json_decode((string) file_get_contents(Config::path()), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('acme-noir Theme', $raw['theme'] ?? null, 'config.json carries the sanitized theme');
        self::assertStringNotContainsString("\x1b", (string) file_get_contents(Config::path()));
    }

    public function testFallbackDisclosureRendersNoRawControlBytes(): void
    {
        $resolved = $this->runRestore(['theme' => self::HOSTILE_THEME]);
        $theme = (string) $resolved->mergedConfig?->theme;

        // The persisted theme is an unknown id, so applying it records the miss
        // and fallbackDisclosure() interpolates it into the localized line —
        // the exact sink the finding names. With the id sanitized at ingest, the
        // rendered note is terminal-inert while still naming what the server sent.
        Theme::byName($theme);
        $disclosure = Theme::fallbackDisclosure();

        self::assertNotNull($disclosure, 'an unknown theme records a disclosure');
        self::assertStringContainsString('acme-noir Theme', (string) $disclosure);
        self::assertSame(
            [],
            array_filter(
                ["\x1b", "\x07", "\x7f", "\x00", "\x9b", "\x9d", "\xC2\x9b", "\xC2\x9d"],
                static fn (string $byte): bool => str_contains((string) $disclosure, $byte),
            ),
            'the disclosure line still carries terminal-control bytes',
        );
    }

    public function testAPureControlThemeKeepsTheLocalValueOnDisk(): void
    {
        $resolved = $this->runRestore(['theme' => "\x1b[31m\x07\x7f"]);

        self::assertSame(
            'Midnight',
            $resolved->mergedConfig?->theme,
            'a payload that neutralises to nothing is absent text',
        );

        $raw = json_decode((string) file_get_contents(Config::path()), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('Midnight', $raw['theme'] ?? null);
    }
}
