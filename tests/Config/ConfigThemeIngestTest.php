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
use Phlix\Console\Tests\Support\PromiseHarness;
use Phlix\Console\Ui\Theme;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use SugarCraft\Image\Mosaic;

/**
 * End-to-end proof for [review console-shell-003] and [review console-api-009]:
 * a crafted theme id arriving in a fake `GET /api/v1/users/me/settings`
 * payload must be refused through the REAL boot merge —
 * {@see App::restoreCmd()}'s getUserSettings → withServerSettings + save()
 * leg — so hostile bytes never persist to config.json AND a clean-looking
 * hostile slug (the sanitizer's neutralised remnant) is dropped before the
 * merge, not pinned into the 0600 file as a theme that reloads forever.
 *
 * restoreCmd is the documented save path (its whole job is to merge server
 * settings over local defaults and persist them); driving it directly, the same
 * way AppBootRevocationDrainTest drives its private boot helper, keeps the
 * assertion on the seam the finding names without booting a TUI.
 */
final class ConfigThemeIngestTest extends TestCase
{
    use PromiseHarness;

    private string $dir;
    private string|false $prevXdg;

    /** SGR + OSC-title + erase + DEL + NUL wrapped around a visible slug. */
    private const HOSTILE_THEME = "\x1b[31macme-noir\x1b[0m \x1b]0;stolen\x07Theme\x1b[2J\x07\x7f\x00";

    /** Bytes no terminal may ever execute, checked against raw file bytes. */
    private const INERT_BYTES = ["\x1b", "\x07", "\x7f", "\x00", "\x9b", "\x9d", "\xC2\x9b", "\xC2\x9d"];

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

        $resolved = $this->hAwait($async->promise);
        self::assertInstanceOf(BootResolvedMsg::class, $resolved);
        self::assertNotNull($resolved->user, 'the fake me() must restore a session for the merge to run');

        return $resolved;
    }

    public function testCraftedThemeIdIsRefusedAndNeverPersisted(): void
    {
        $resolved = $this->runRestore(['theme' => self::HOSTILE_THEME]);

        $merged = $resolved->mergedConfig;
        self::assertInstanceOf(Config::class, $merged);
        // [review console-api-009] The pre-cure arm sanitized the payload into
        // the clean-looking slug 'acme-noir Theme' and persisted it; the cure
        // refuses it outright — the sanitizer's remnant names no theme this
        // client resolves, so the local value stands.
        self::assertSame('Midnight', $merged->theme, 'a hostile theme id is refused, never merged');

        // The real sink: restoreCmd persists the merged config through save().
        // json_encode escapes C0 as \uXXXX but leaves DEL verbatim and rejects
        // malformed UTF-8, so a raw payload would poison or silently empty the
        // file — the file must carry ONLY the local theme.
        $path = Config::path();
        $rawBytes = (string) file_get_contents($path);
        $raw = json_decode($rawBytes, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('Midnight', $raw['theme'] ?? null, 'config.json carries the local theme');
        foreach (self::INERT_BYTES as $byte) {
            self::assertStringNotContainsString($byte, $rawBytes, 'config file bytes carry a terminal-control byte');
        }
        self::assertStringNotContainsString('acme-noir', $rawBytes, 'the refused slug never reaches the file');
    }

    public function testTheAcceptancePayloadIsRefusedEndToEnd(): void
    {
        // The seat's acceptance shape, verbatim: a server answering
        // {"theme":"\x01junk"} must be refused/dropped BEFORE Config::save.
        // The ingest sanitizer strips \x01 to the clean string 'junk' — which
        // is exactly why neutralising alone was not the cure: 'junk' names no
        // theme, so the persist gate drops it and the file is never touched by
        // the hostile value.
        $resolved = $this->runRestore(['theme' => "\x01junk"]);

        self::assertInstanceOf(Config::class, $resolved->mergedConfig);
        self::assertSame('Midnight', $resolved->mergedConfig?->theme);

        $path = Config::path();
        $rawBytes = (string) file_get_contents($path);
        $raw = json_decode($rawBytes, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('Midnight', $raw['theme'] ?? null);
        self::assertStringNotContainsString('junk', $rawBytes, 'the hostile slug is refused before persist');
        foreach (self::INERT_BYTES as $byte) {
            self::assertStringNotContainsString($byte, $rawBytes);
        }
    }

    public function testARefusedThemeCannotNameItselfIntoTheDisclosureSink(): void
    {
        $resolved = $this->runRestore(['theme' => self::HOSTILE_THEME]);
        $theme = (string) $resolved->mergedConfig?->theme;

        // [review console-api-009] The renderer sink the shell-003 cure guarded
        // (Theme::byName records a raw-trimmed miss for fallbackDisclosure(),
        // which Lang::t interpolates) is now unreachable FROM THE MERGE: the
        // refused payload never persists, so applying the merged theme resolves
        // the known local id and records no fallback at all.
        Theme::byName($theme);

        self::assertNull(Theme::fallbackDisclosure(), 'a refused hostile id names itself nowhere');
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
