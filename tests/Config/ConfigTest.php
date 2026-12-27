<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Config;

use Phlix\Console\Config\AtomicJsonPublisher;
use Phlix\Console\Config\Config;
use Phlix\Console\Config\LoadErrorCode;
use Phlix\Console\Config\LoadFailure;
use Phlix\Console\Config\ServerEntry;
use Phlix\Console\Ui\Theme;
use PHPUnit\Framework\TestCase;
use SugarCraft\Image\DiskCache;

final class ConfigTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/phlix-config-' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        if (is_file($this->dir)) {
            @unlink($this->dir);
        } else {
            foreach (glob($this->dir . '/*') ?: [] as $f) {
                @unlink($f);
            }
            // sidecar lock is dot-prefixed: invisible to glob('*'), swept here
            @unlink($this->dir . '/.config.json.lock');
            @rmdir($this->dir);
        }
        parent::tearDown();
    }

    public function testDefaultsToNoServer(): void
    {
        $config = new Config();

        self::assertNull($config->activeServer()?->url ?? null);
        self::assertFalse($config->hasServer());
    }

    /**
     * [review console__srphp #5 / CU-043] The loud-law contract: load() says a
     * file that exists but cannot be honoured is LOUD — App surfaces the reason
     * once at boot. A with* copy that drops $loadError silently downgrades a
     * broken-config session to "defaults came from absence", so every copy must
     * carry the diagnostic forward.
     */
    public function testWithCopiesPreserveLoadError(): void
    {
        $broken = new Config(
            servers: [new ServerEntry(id: 's1', label: 'First', url: 'https://a.example')],
            activeServerId: 's1',
            loadError: new LoadFailure(LoadErrorCode::ConfigInvalidJson),
        );
        self::assertNotNull($broken->loadError);

        $withTheme = $broken->withTheme('midnight');
        self::assertSame($broken->loadError, $withTheme->loadError, 'withTheme must forward loadError');

        $withInterval = $broken->withSlideshowInterval(120);
        self::assertSame($broken->loadError, $withInterval->loadError, 'withSlideshowInterval must forward loadError');

        $withActive = $broken->withActiveServerId('s1');
        self::assertSame($broken->loadError, $withActive->loadError, 'withActiveServerId must forward loadError');

        $withServers = $broken->withServers([new ServerEntry(id: 's2', label: 'Second', url: 'https://b.example')]);
        self::assertSame($broken->loadError, $withServers->loadError, 'withServers must forward loadError');

        $withUrl = $broken->withServerUrl('https://c.example');
        self::assertSame($broken->loadError, $withUrl->loadError, 'withServerUrl must forward loadError');

        $withSettings = $broken->withServerSettings(['theme' => 'daylight']);
        self::assertSame($broken->loadError, $withSettings->loadError, 'withServerSettings must forward loadError');
    }

    public function testSaveThenLoadRoundTrips(): void
    {
        $path = $this->dir . '/config.json';
        (new Config(servers: [new ServerEntry(id: 's1', label: 'Server', url: 'https://srv.example')], activeServerId: 's1'))->save($path);

        $loaded = Config::load($path);

        self::assertSame('https://srv.example', $loaded->activeServer()?->url ?? null);
        self::assertTrue($loaded->hasServer());
    }

    public function testSaveWritesOwnerOnlyPermissions(): void
    {
        $path = $this->dir . '/config.json';
        (new Config(servers: [new ServerEntry(id: 's1', label: 'Server', url: 'https://srv')], activeServerId: 's1'))->save($path);

        self::assertFileExists($path);
        self::assertSame('0600', substr(sprintf('%o', fileperms($path)), -4));
    }

    public function testSaveUnderAnOpenUmaskStillLandsOwnerOnlyAndRestoresTheCaller(): void
    {
        $path = $this->dir . '/config.json';
        $previous = umask(0o000);

        try {
            $config = new Config(
                servers: [new ServerEntry(id: 's1', label: 'Server', url: 'https://srv')],
                activeServerId: 's1',
            );
            $config->save($path);

            // Same contract as TokenStore: the temp file is created under a
            // 0o077 mask (born 0600, never momentarily world-readable) and the
            // caller's umask is restored before save() returns.
            self::assertSame(0o000, umask());
            self::assertSame('0600', substr(sprintf('%o', fileperms($path)), -4));
        } finally {
            umask($previous);
        }
    }

    public function testLoadMissingFileReturnsDefaults(): void
    {
        $config = Config::load($this->dir . '/does-not-exist.json');

        self::assertNull($config->activeServer()?->url ?? null);
        // [review console__qa m-3] Absence is silence: a fresh install must not warn.
        self::assertNull($config->loadError, 'a missing config file is not an error');
    }

    public function testLoadInvalidJsonReturnsDefaults(): void
    {
        @mkdir($this->dir, 0o700, true);
        $path = $this->dir . '/config.json';
        file_put_contents($path, '{not valid json');

        self::assertNull(Config::load($path)->activeServer()?->url ?? null);
    }

    // ---- M-CONSOLE-51: a malformed config is loud but untouched -----------

    public function testMalformedConfigCarriesALoadErrorAndSurvivesTheLoad(): void
    {
        @mkdir($this->dir, 0o700, true);
        $path = $this->dir . '/config.json';
        file_put_contents($path, '{{{not json');

        $config = Config::load($path);

        self::assertNotNull($config->loadError, 'a broken config file must surface a reason, never silence');
        self::assertSame(LoadErrorCode::ConfigInvalidJson, $config->loadError->code, 'a broken file must fail with the stable machine code [review console__shell #015]');
        self::assertSame('config.load.invalid_json', $config->loadError->machineCode(), 'the doctor-facing code is the catalog key');
        self::assertSame($path, $config->loadError->params['path'], 'the failing path rides as a param, never baked prose');
        self::assertIsString($config->loadError->params['reason']);
        self::assertStringContainsString('not valid JSON', $config->loadError->message(), 'the sentence is rendered at the display seam');
        self::assertSame('{{{not json', file_get_contents($path), 'loading must not clobber the broken file');
    }

    public function testEmptyConfigFileIsReportedAsPossibleTruncation(): void
    {
        @mkdir($this->dir, 0o700, true);
        $path = $this->dir . '/config.json';
        file_put_contents($path, '');

        $config = Config::load($path);

        self::assertNotNull($config->loadError);
        self::assertSame(LoadErrorCode::ConfigEmpty, $config->loadError->code);
        self::assertStringContainsString('empty', $config->loadError->message());
    }

    public function testJsonScalarIsReportedNotAJsonObject(): void
    {
        @mkdir($this->dir, 0o700, true);
        $path = $this->dir . '/config.json';
        file_put_contents($path, 'null');

        $config = Config::load($path);

        self::assertNotNull($config->loadError);
        self::assertSame(LoadErrorCode::ConfigInvalidJson, $config->loadError->code);
        self::assertSame('not a JSON object', $config->loadError->params['reason']);
        self::assertStringContainsString('not a JSON object', $config->loadError->message());
    }

    public function testValidConfigLoadsWithoutALoadError(): void
    {
        @mkdir($this->dir, 0o700, true);
        $path = $this->dir . '/config.json';
        (new Config(servers: [new \Phlix\Console\Config\ServerEntry(id: 'i', label: 'l', url: 'https://h.tld')]))->save($path);

        self::assertNull(Config::load($path)->loadError);
    }

    public function testWithServerUrlNormalises(): void
    {
        self::assertSame('https://host.tld', (new Config())->withServerUrl('  host.tld/  ')->activeServer()?->url ?? null);
        self::assertSame('http://host.tld', (new Config())->withServerUrl('http://host.tld')->activeServer()?->url ?? null);
        self::assertSame('https://h.tld:8096', (new Config())->withServerUrl('h.tld:8096/')->activeServer()?->url ?? null);
    }

    // ---- theme -----------------------------------------------------------

    public function testThemeDefaultsToNull(): void
    {
        self::assertNull((new Config())->theme);
    }

    public function testThemeRoundTripsThroughSaveAndLoad(): void
    {
        $path = $this->dir . '/config.json';
        (new Config(servers: [new ServerEntry(id: 's1', label: 'Server', url: 'https://srv')], activeServerId: 's1', theme: 'Midnight'))->save($path);

        $loaded = Config::load($path);

        self::assertSame('Midnight', $loaded->theme);
        self::assertSame('https://srv', $loaded->activeServer()?->url ?? null);
    }

    public function testAbsentThemeLoadsAsNull(): void
    {
        // A legacy config file with only server_url (no theme key) → theme is null.
        @mkdir($this->dir, 0o700, true);
        $path = $this->dir . '/config.json';
        file_put_contents($path, json_encode(['server_url' => 'https://srv']));

        $loaded = Config::load($path);

        self::assertSame('https://srv', $loaded->activeServer()?->url ?? null);
        self::assertNull($loaded->theme);
    }

    public function testEmptyThemeStringLoadsAsNull(): void
    {
        @mkdir($this->dir, 0o700, true);
        $path = $this->dir . '/config.json';
        file_put_contents($path, json_encode(['server_url' => 'https://srv', 'theme' => '']));

        self::assertNull(Config::load($path)->theme);
    }

    public function testWithThemePreservesServerUrl(): void
    {
        $config = (new Config(servers: [new ServerEntry(id: 's1', label: 'Server', url: 'https://srv')], activeServerId: 's1'))->withTheme('Daylight');

        self::assertSame('Daylight', $config->theme);
        self::assertSame('https://srv', $config->activeServer()?->url ?? null, 'switching theme keeps the server');
    }

    public function testWithServerUrlPreservesTheme(): void
    {
        $config = (new Config(servers: [new ServerEntry(id: 's1', label: 'Old', url: 'https://old')], activeServerId: 's1', theme: 'Midnight'))->withServerUrl('new.tld');

        self::assertSame('https://new.tld', $config->activeServer()?->url ?? null);
        self::assertSame('Midnight', $config->theme, 'changing server keeps the theme');
    }

    /**
     * [review console-shell-003] The theme arm is server text, so it passes the
     * repo's sanitize/coerce law (Coerce::nstr → Sanitize::untrustedForDisplay)
     * like every sibling ingest arm. Assert no byte a terminal could execute
     * survives, while the visible words do (non-vacuity: the payload really
     * reached the arm and really passed through the sanitizer).
     */
    private static function assertThemeTerminalInert(string $theme): void
    {
        self::assertSame(
            [],
            array_filter(
                ["\x1b", "\x07", "\x7f", "\x00", "\x9b", "\x9d", "\xC2\x9b", "\xC2\x9d"],
                static fn (string $byte): bool => str_contains($theme, $byte),
            ),
            'a sanitized theme still carries terminal-control bytes',
        );
    }

    public function testWithServerSettingsRefusesAHostileThemeId(): void
    {
        // [review console-api-009] The sanitizer NEUTRALISES this payload into
        // the clean-looking string 'acme-noir Theme' — which the pre-cure arm
        // happily persisted. Sanitizing is not refusing: an id no theme the
        // client resolves can match is dropped, and the local value stands.
        $config = (new Config(theme: 'Midnight'))->withServerSettings([
            'theme' => "\x1b[31macme-noir\x1b[0m \x1b]0;stolen\x07Theme\x1b[2J\x07\x7f\x00",
        ]);

        self::assertThemeTerminalInert((string) $config->theme);
        self::assertSame('Midnight', $config->theme, 'a hostile theme id is refused, never persisted');
    }

    public function testWithServerSettingsRefusesTheWellFormedUtf8C1ThemeId(): void
    {
        // Unlike a raw 0x9b byte, U+009B encoded as \xC2\x9B survives
        // json_encode, so this is the spelling that genuinely round-trips the
        // wire into the arm — the refusal below is the validator's doing, never
        // a dropped payload.
        $json = json_encode(['theme' => "\xC2\x9b[2Jho"], JSON_THROW_ON_ERROR);
        self::assertStringContainsString('\\u009b', strtolower($json), 'payload must survive JSON encoding');

        $settings = json_decode((string) $json, true, 512, JSON_THROW_ON_ERROR);
        $config = (new Config(theme: 'Midnight'))->withServerSettings($settings);

        self::assertThemeTerminalInert((string) $config->theme);
        self::assertSame('Midnight', $config->theme, 'the sanitized remnant names no theme, so it is refused');
    }

    public function testWithServerSettingsRefusesAnUnknownButCleanThemeId(): void
    {
        // Non-vacuity for the cure above: the refusal is the REGISTRY gate, not
        // a side effect of sanitization. 'junk' arrives as clean, terminal-inert
        // text and is still dropped — this is the exact shape of the finding's
        // {"theme":"\x01junk"} reply after the sanitizer has had its way with it.
        $config = (new Config(theme: 'Midnight'))->withServerSettings(['theme' => 'junk']);

        self::assertSame('Midnight', $config->theme);
    }

    public function testWithServerSettingsHonoursARegisteredCatalogueThemeId(): void
    {
        // The registry half of the id set: a plugin theme the console HAS seen
        // on GET /api/v1/themes is a theme it can resolve (byName matches the
        // catalogue row), so the server wins for it exactly as for a built-in.
        Theme::setServerCatalog([['id' => 'acme-noir', 'name' => 'Acme Noir']]);

        try {
            $config = (new Config(theme: 'Midnight'))->withServerSettings(['theme' => 'acme-noir']);

            self::assertSame('acme-noir', $config->theme);
        } finally {
            Theme::resetServerCatalog();
        }
    }

    public function testWithServerSettingsFoldsAPureControlThemeToTheLocalValue(): void
    {
        // Text that neutralises to nothing is absent text, not hostile text:
        // server-wins cannot win with an empty theme.
        $config = (new Config(theme: 'Midnight'))->withServerSettings(['theme' => "\x1b[31m\x07\x7f"]);

        self::assertSame('Midnight', $config->theme);
    }

    public function testWithServerSettingsStillLetsACleanThemeWin(): void
    {
        // The server-wins semantics the cure must not disturb.
        $config = (new Config(theme: 'Midnight'))->withServerSettings(['theme' => 'daylight']);

        self::assertSame('daylight', $config->theme);
    }

    public function testWithServerSettingsIgnoresAnAbsentTheme(): void
    {
        $config = (new Config(theme: 'Midnight'))->withServerSettings(['slideshow_interval' => 9]);

        self::assertSame('Midnight', $config->theme);
        self::assertSame(9, $config->slideshowInterval, 'the sibling arm still wins');
    }

    // ---- slideshow interval ---------------------------------------------

    public function testSlideshowIntervalDefaultsToFour(): void
    {
        self::assertSame(4, (new Config())->slideshowInterval);
    }

    public function testSlideshowIntervalRoundTripsThroughSaveAndLoad(): void
    {
        $path = $this->dir . '/config.json';
        (new Config(servers: [new ServerEntry(id: 's1', label: 'Server', url: 'https://srv')], activeServerId: 's1', theme: 'Midnight', slideshowInterval: 12))->save($path);

        $loaded = Config::load($path);

        self::assertSame(12, $loaded->slideshowInterval);
        self::assertSame('Midnight', $loaded->theme);
        self::assertSame('https://srv', $loaded->activeServer()?->url ?? null);
    }

    public function testAbsentSlideshowIntervalLoadsAsDefaultFour(): void
    {
        @mkdir($this->dir, 0o700, true);
        $path = $this->dir . '/config.json';
        // A legacy config without the slideshow_interval key → default 4.
        file_put_contents($path, json_encode(['server_url' => 'https://srv', 'theme' => 'Daylight']));

        self::assertSame(4, Config::load($path)->slideshowInterval);
    }

    public function testOutOfRangeSlideshowIntervalClampsOnLoad(): void
    {
        @mkdir($this->dir, 0o700, true);
        $path = $this->dir . '/config.json';

        file_put_contents($path, json_encode(['slideshow_interval' => 0]));
        self::assertSame(1, Config::load($path)->slideshowInterval, 'too-low clamps up to 1');

        file_put_contents($path, json_encode(['slideshow_interval' => 9999]));
        self::assertSame(300, Config::load($path)->slideshowInterval, 'too-high clamps down to 300');
    }

    public function testNonNumericSlideshowIntervalLoadsAsDefault(): void
    {
        @mkdir($this->dir, 0o700, true);
        $path = $this->dir . '/config.json';
        file_put_contents($path, json_encode(['slideshow_interval' => 'soon']));

        $loaded = Config::load($path);

        self::assertSame(4, $loaded->slideshowInterval);
        // [review console m51] the reset is no longer silent: the ignored key
        // must be named through the LOUD surface boot/doctor already print.
        self::assertNotNull($loaded->loadError);
        self::assertSame(LoadErrorCode::ConfigIgnoredKeys, $loaded->loadError->code, '#015: an ignored key reports its machine code');
        self::assertStringContainsString('slideshow_interval', $loaded->loadError->message());
    }

    // ---- legacy server_url migration [review console__shell #008] ------

    public function testLegacyServerIdIsStableAcrossLoads(): void
    {
        // The old bug: the migrated entry got a fresh random id on every
        // boot, so tokens and id-keyed state never matched twice.
        @mkdir($this->dir, 0o700, true);
        $path = $this->dir . '/config.json';
        file_put_contents($path, '{"server_url":"https:\/\/srv.example"}');

        $first = Config::load($path);
        $second = Config::load($path);

        self::assertNull($first->loadError, 'a honoured migration is never an error');
        $id = (string) ($first->activeServer()?->id ?? '');
        self::assertSame($id, $second->activeServer()?->id ?? null, 'the migrated server id must not move between loads');
        self::assertSame(1, preg_match('/^[0-9a-f]{32}$/', $id), 'the derived id keeps the 32-hex entry-id shape');
    }

    public function testLegacyMigrationRewritesTheFileWithoutAnyLogin(): void
    {
        // The fix, on disk: load() alone consumes the fossil. The old code
        // persisted the migration only if a later login reached save().
        @mkdir($this->dir, 0o700, true);
        $path = $this->dir . '/config.json';
        file_put_contents($path, '{"server_url":"https:\/\/srv.example","theme":"Midnight"}');

        $loaded = Config::load($path);
        $id = (string) ($loaded->activeServer()?->id ?? '');

        $raw = json_decode((string) file_get_contents($path), true);
        self::assertIsArray($raw, 'load() leaves a readable document behind');
        self::assertArrayNotHasKey('server_url', $raw, 'the fossil is consumed by load() itself');
        self::assertSame($id, $raw['active_server_id'] ?? null, 'the migrated roster is on disk without any login');
        self::assertSame($id, $raw['servers'][0]['id'] ?? null);
        self::assertSame('https://srv.example', $raw['servers'][0]['url'] ?? null);
        self::assertSame('Midnight', $raw['theme'] ?? null, 'surrounding keys ride the write-back');

        $after = (string) file_get_contents($path);
        $again = Config::load($path);
        self::assertSame($id, $again->activeServer()?->id ?? null, 'the clean second read agrees with the derived id');
        self::assertSame($after, (string) file_get_contents($path), 'an already-migrated file is never rewritten again');
    }

    public function testLegacyServerIdFollowsUrlNormalisation(): void
    {
        // Same server, different spelling → same key: the id rides the
        // normalized URL, never the raw fossil text.
        @mkdir($this->dir, 0o700, true);
        $path = $this->dir . '/config.json';
        file_put_contents($path, '{"server_url":"https:\/\/srv.example\/"}');
        $idA = (string) (Config::load($path)->activeServer()?->id ?? '');

        file_put_contents($path, '{"server_url":"srv.example"}');
        $idB = (string) (Config::load($path)->activeServer()?->id ?? '');

        self::assertSame($idA, $idB, 'normalisation-equivalent fossil URLs share one stable id');
    }

    public function testCleanConfigLoadNeverRewritesTheFile(): void
    {
        // The write-back is migration-scoped: a clean document still survives
        // load() byte-for-byte, with no lock sidecar — the untouched-file
        // discipline holds everywhere the fossil migration does not fire.
        @mkdir($this->dir, 0o700, true);
        $path = $this->dir . '/config.json';
        $document = json_encode([
            'servers' => [['id' => 'abc123', 'label' => 'Server', 'url' => 'https://srv.example', 'hub_id' => null, 'ws_port' => null]],
            'active_server_id' => 'abc123',
            'theme' => null,
            'slideshow_interval' => 4,
            'syncplay_ws_scheme' => null,
        ]);
        file_put_contents($path, (string) $document);

        $loaded = Config::load($path);

        self::assertNull($loaded->loadError);
        self::assertSame('abc123', $loaded->activeServer()?->id ?? null, 'a present id is honoured verbatim, never re-derived');
        self::assertSame((string) $document, (string) file_get_contents($path), 'a clean load never touches the file');
        self::assertSame(['config.json'], array_map('basename', glob($this->dir . '/*') ?: []), 'no lock sidecar without a write');
    }

    public function testFossilWithGarbageIsMigratedInMemoryButLeftUntouched(): void
    {
        // The loud law wins over convenience: type-garbage in the file
        // suppresses the write-back, and the derived stable id makes the
        // still-unwritten fossil harmless anyway — same id on every load.
        @mkdir($this->dir, 0o700, true);
        $path = $this->dir . '/config.json';
        $fossil = '{"server_url":"https:\/\/srv.example","theme":[]}';
        file_put_contents($path, $fossil);

        $first = Config::load($path);
        $second = Config::load($path);

        self::assertNotNull($first->loadError, 'type-garbage is still named [m51]');
        self::assertSame(LoadErrorCode::ConfigIgnoredKeys, $first->loadError->code, '#015: the code, never baked prose, leaves the data layer');
        self::assertStringContainsString('theme', $first->loadError->message());
        self::assertStringContainsString('left untouched', $first->loadError->message());
        self::assertSame($fossil, (string) file_get_contents($path), 'garbage suppresses the write-back — the file stays untouched');
        self::assertSame($first->activeServer()?->id ?? null, $second->activeServer()?->id ?? null, 'the stable id keeps the unwritten fossil harmless');
    }

    public function testMigrationWriteBackFailureIsLoudAndKeepsTheFossil(): void
    {
        // A write-back that cannot run (sidecar path occupied by a directory:
        // fopen 'cb' refuses it) is disclosed LOUDLY, the fossil survives
        // byte-for-byte, and every later load still derives the same id.
        @mkdir($this->dir, 0o700, true);
        $path = $this->dir . '/config.json';
        $fossil = '{"server_url":"https:\/\/srv.example"}';
        file_put_contents($path, $fossil);
        @mkdir($this->dir . '/.config.json.lock');

        try {
            $loaded = Config::load($path);
            $id = (string) ($loaded->activeServer()?->id ?? '');

            self::assertNotNull($loaded->loadError, 'a migration that cannot be persisted must not be silent');
            self::assertSame(LoadErrorCode::ConfigMigrationWriteFailed, $loaded->loadError->code, '#015: the write-back failure keeps its own stable code');
            self::assertStringContainsString($path, $loaded->loadError->message());
            self::assertStringContainsString('could not be rewritten', $loaded->loadError->message());
            self::assertStringContainsString('Cannot open lock file', $loaded->loadError->message(), 'the writer\'s own reason rides through the params');
            self::assertSame($fossil, (string) file_get_contents($path), 'a failed write-back never damages the file');
            self::assertSame(1, preg_match('/^[0-9a-f]{32}$/', $id), 'in memory the derived id is still the stable shape');
            self::assertSame($id, Config::load($path)->activeServer()?->id ?? null, 'even unwritten, the id re-derives identically');
        } finally {
            @rmdir($this->dir . '/.config.json.lock');
        }
    }

    public function testIdLessServerRowDerivesAStableId(): void
    {
        // Same determinism law as the fossil migration [#008], roster side:
        // an entry row without an id keys off its normalized URL, never a
        // fresh random — and no fossil means no write-back.
        @mkdir($this->dir, 0o700, true);
        $path = $this->dir . '/config.json';
        $document = json_encode([
            'servers' => [['label' => 'Server', 'url' => 'https://srv.example']],
        ]);
        file_put_contents($path, (string) $document);

        $first = Config::load($path);
        $second = Config::load($path);

        self::assertSame($first->servers[0]->id, $second->servers[0]->id, 'id-less rows keep the same derived key across loads');
        self::assertSame(1, preg_match('/^[0-9a-f]{32}$/', $first->servers[0]->id));
        self::assertSame((string) $document, (string) file_get_contents($path), 'an id-less row without a fossil still never rewrites');
    }

    public function testUnusableServerRowsAreSkippedAndDisclosed(): void
    {
        // [review console-shell-012] Stop the phantom 'Server': a roster row
        // whose normalized url is '' used to load as an entry labelled
        // 'Server' with an undialable '' url — one silent picker row per junk
        // line. Now every path into '' (absent key, JSON null, blank text, a
        // hostless string normalizeUrl refuses, a non-array row) skips the
        // entry AND names it on the same loud ConfigIgnoredKeys disclosure
        // unknown keys ride. Junk rows + one good row → exactly one entry and
        // one note.
        @mkdir($this->dir, 0o700, true);
        $path = $this->dir . '/config.json';
        file_put_contents($path, (string) json_encode([
            'servers' => [
                ['label' => 'No url at all'],
                ['url' => null],
                ['url' => '   '],
                ['url' => 'https://'],
                'not-a-row',
                ['id' => 'good', 'label' => 'Real', 'url' => 'https://srv.example'],
            ],
        ]));

        $loaded = Config::load($path);

        self::assertCount(1, $loaded->servers, 'exactly the good row survives');
        self::assertSame('good', $loaded->servers[0]->id);
        self::assertSame('https://srv.example', $loaded->servers[0]->url);
        self::assertNotNull($loaded->loadError, 'a skipped roster row is never silent [m51 law]');
        self::assertSame(LoadErrorCode::ConfigIgnoredKeys, $loaded->loadError->code, '#012: junk rows ride the same machine-coded disclosure as unknown keys');
        $message = $loaded->loadError->message();
        foreach ([0, 1, 2, 3, 4] as $dropped) {
            self::assertStringContainsString("servers[{$dropped}]", $message, "row {$dropped} is named in the note");
        }
        self::assertStringNotContainsString('servers[5]', $message, 'the honoured row is never named');
    }

    public function testAllJunkRosterYieldsNoEntriesAndOneLoudNote(): void
    {
        // The repro in its purest form: every row unusable. Before #012 this
        // minted N phantom 'Server' entries with '' urls; now it renders none,
        // with one disclosure naming every dropped row.
        @mkdir($this->dir, 0o700, true);
        $path = $this->dir . '/config.json';
        file_put_contents($path, (string) json_encode([
            'servers' => [
                ['url' => ''],
                ['url' => 'http:///'],
            ],
        ]));

        $loaded = Config::load($path);

        self::assertSame([], $loaded->servers);
        self::assertFalse($loaded->hasServer());
        self::assertNotNull($loaded->loadError);
        self::assertSame(LoadErrorCode::ConfigIgnoredKeys, $loaded->loadError->code);
        self::assertStringContainsString('servers[0]', $loaded->loadError->message());
        self::assertStringContainsString('servers[1]', $loaded->loadError->message());
    }

    public function testCleanRosterStaysSilentUnderTheRowGate(): void
    {
        // The gate discriminates: a roster of well-formed rows loads exactly
        // as before — every entry honoured, no disclosure, no false alarm.
        @mkdir($this->dir, 0o700, true);
        $path = $this->dir . '/config.json';
        file_put_contents($path, (string) json_encode([
            'servers' => [
                ['id' => 'a', 'url' => 'https://a.tld'],
                ['id' => 'b', 'url' => 'http://b.tld:8096'],
            ],
        ]));

        $loaded = Config::load($path);

        self::assertCount(2, $loaded->servers);
        self::assertNull($loaded->loadError, 'a usable row is never an ignored row');
    }

    public function testTypeGarbageInKnownKeysNamesEveryIgnoredKey(): void
    {
        // The executed m51 repro: three junk-typed fields, previously all
        // silently defaulted.
        @mkdir($this->dir, 0o700, true);
        $path = $this->dir . '/config.json';
        file_put_contents($path, (string) json_encode([
            'servers' => 'oops',
            'theme' => [],
            'slideshow_interval' => 'abc',
        ]));

        $loaded = Config::load($path);

        self::assertNotNull($loaded->loadError, 'junk-typed fields must not load silently [m51]');
        self::assertSame(LoadErrorCode::ConfigIgnoredKeys, $loaded->loadError->code, '#015: every ignored key rides one machine-coded failure');
        self::assertStringContainsString('servers', $loaded->loadError->message());
        self::assertStringContainsString('theme', $loaded->loadError->message());
        self::assertStringContainsString('slideshow_interval', $loaded->loadError->message());
        self::assertStringContainsString('left untouched', $loaded->loadError->message());
    }

    public function testJsonNullsAreExplicitDefaultsNotIgnoredKeys(): void
    {
        // theme:null / slideshow_interval:null are legitimate "use default"
        // writes (save() emits theme null) — they must stay silent.
        @mkdir($this->dir, 0o700, true);
        $path = $this->dir . '/config.json';
        file_put_contents($path, '{"theme":null,"slideshow_interval":null,"active_server_id":null}');

        self::assertNull(Config::load($path)->loadError);
    }

    public function testSyncPlayWsSchemeNormalisesAndRoundTrips(): void
    {
        // S-playback-11 escape hatch: 'WSS://' carries the same meaning as the
        // bare word; the stored value is always the normalised lowercase form.
        @mkdir($this->dir, 0o700, true);
        $path = $this->dir . '/config.json';
        file_put_contents($path, '{"syncplay_ws_scheme":"WSS://"}');

        $loaded = Config::load($path);

        self::assertSame('wss', $loaded->syncPlayWsScheme, "'WSS://' must normalise to 'wss'");
        self::assertNull($loaded->loadError, 'a valid scheme is never garbage');

        $loaded->save($path);
        self::assertSame('wss', Config::load($path)->syncPlayWsScheme, 'save() must persist the scheme');
    }

    public function testSyncPlayWsSchemeJsonNullIsExplicitDefaultNotGarbage(): void
    {
        @mkdir($this->dir, 0o700, true);
        $path = $this->dir . '/config.json';
        file_put_contents($path, '{"syncplay_ws_scheme":null}');

        $loaded = Config::load($path);

        self::assertNull($loaded->syncPlayWsScheme);
        self::assertNull($loaded->loadError, 'JSON null means infer-from-https — never an ignored-key diagnostic');
    }

    public function testSyncPlayWsSchemeGarbageJoinsTheIgnoredList(): void
    {
        @mkdir($this->dir, 0o700, true);
        $path = $this->dir . '/config.json';
        file_put_contents($path, '{"syncplay_ws_scheme":"tls"}');

        $loaded = Config::load($path);

        self::assertNull($loaded->syncPlayWsScheme);
        self::assertNotNull($loaded->loadError, 'a scheme this client cannot honour must not load silently [m51]');
        self::assertSame(LoadErrorCode::ConfigIgnoredKeys, $loaded->loadError->code, '#015: the refused scheme reports its machine code');
        self::assertStringContainsString('syncplay_ws_scheme', $loaded->loadError->message());
    }

    public function testWithCopiesPreserveSyncPlayWsScheme(): void
    {
        // Same law as loadError's [CU-043]: a copy that drops the knob turns a
        // deliberate scheme back into silent inference mid-session.
        $base = new Config(
            servers: [new ServerEntry(id: 's1', label: 'First', url: 'https://a.example')],
            activeServerId: 's1',
            syncPlayWsScheme: 'ws',
        );

        $copies = [
            'withTheme' => static fn (Config $c): Config => $c->withTheme('midnight'),
            'withSlideshowInterval' => static fn (Config $c): Config => $c->withSlideshowInterval(90),
            'withActiveServerId' => static fn (Config $c): Config => $c->withActiveServerId('s1'),
            'withServers' => static fn (Config $c): Config => $c->withServers(
                [new ServerEntry(id: 's2', label: 'Second', url: 'https://b.example')],
            ),
            'withServerUrl' => static fn (Config $c): Config => $c->withServerUrl('https://c.example'),
            'withServerSettings' => static fn (Config $c): Config => $c->withServerSettings(['theme' => 'daylight']),
        ];
        foreach ($copies as $name => $copy) {
            self::assertSame('ws', $copy($base)->syncPlayWsScheme, "{$name} must forward syncPlayWsScheme");
        }
    }

    public function testPreparePosterCacheDirIsCreatedOwnerOnly(): void
    {
        // [review console m45] 0700 at construction. The vendor now creates
        // 0700 itself at the pinned revision (see
        // testPosterCacheDirIs0700FromTheVendorPathAlone); this gate leg
        // pre-empts it and carries the 0775-heal the vendor cannot [S-shell-034].
        $home = $this->dir . '/xdg';
        @mkdir($home, 0o700, true);
        $previous = getenv('XDG_CONFIG_HOME');
        putenv('XDG_CONFIG_HOME=' . $home);
        $dir = $home . '/phlix/posters';

        try {
            self::assertSame($dir, Config::preparePosterCacheDir());

            self::assertDirectoryExists($dir);
            self::assertSame(0o700, fileperms($dir) & 0o777, 'poster cache dir must be 0700 at construction [m45]');
            self::assertSame([], array_diff(scandir($home . '/phlix') ?: [], ['.', '..', 'posters']), 'only the cache dir is created');
        } finally {
            if ($previous === false) {
                putenv('XDG_CONFIG_HOME');
            } else {
                putenv('XDG_CONFIG_HOME=' . $previous);
            }
            if (is_dir($dir)) {
                @rmdir($dir);
            }
            @rmdir($home . '/phlix');
            @rmdir($home);
        }
    }

    public function testPreparePosterCacheDirHealsAWorldWritableLegacyCache(): void
    {
        // An older build's 0775-era cache dir is tightened on the next boot.
        // Venue probe: some sandboxes intercept setattr and make chmod() a
        // silent no-op that still returns true (measured on this host's temp
        // dirs); the creation leg above is mode-mask-based and always real,
        // so only the heal needs the capability gate. On any ordinary ext4
        // (CI included) this runs for real — root included, since chmod() is
        // never a no-op for root.
        $probe = $this->dir . '/chmod-probe';
        $previousUmask = umask(0o000);
        @mkdir($probe, 0o777, true);
        umask($previousUmask);
        @chmod($probe, 0o700);
        clearstatcache();
        if ((@fileperms($probe) & 0o777) !== 0o700) {
            // [S-shell-027] The old body skipped the whole test here, so on a
            // setattr-intercepting box nothing at all was proved about the
            // poster cache. The heal is the only arm that needs a real
            // chmod(), and the venue cannot carry it — so close green on the
            // probe cleanup instead of skipping. The creation law this venue
            // *can* carry is already held unconditionally by
            // testPreparePosterCacheDirIsCreatedOwnerOnly, which is mode-
            // mask-based and runs on every box; re-asserting it here would be
            // a second copy of a passing assertion, not new coverage.
            @chmod($probe, 0o777);
            @rmdir($probe);

            return;
        }
        @rmdir($probe);

        $home = $this->dir . '/xdg';
        @mkdir($home . '/phlix', 0o700, true);
        @mkdir($home . '/phlix/posters', 0o775, false);
        chmod($home . '/phlix/posters', 0o775);
        $previous = getenv('XDG_CONFIG_HOME');
        putenv('XDG_CONFIG_HOME=' . $home);
        $dir = $home . '/phlix/posters';

        try {
            self::assertSame($dir, Config::preparePosterCacheDir());

            // clearstatcache: is_dir() inside prepare() populated the stat
            // cache with the pre-heal mode; PHP's chmod does not invalidate it.
            clearstatcache();
            self::assertSame(0o700, fileperms($dir) & 0o777, 'a legacy 0775 cache dir must be healed to 0700 [m45]');
        } finally {
            if ($previous === false) {
                putenv('XDG_CONFIG_HOME');
            } else {
                putenv('XDG_CONFIG_HOME=' . $previous);
            }
            if (is_dir($dir)) {
                @rmdir($dir);
            }
            @rmdir($home . '/phlix');
            @rmdir($home);
        }
    }

    public function testPosterCacheDirIs0700FromTheVendorPathAlone(): void
    {
        // [review console__shell S-shell-034] Runtime verification of the
        // preparePosterCacheDir rationale: the stale m45 claim was that the
        // vendored DiskCache creates 0775 and so needed pre-emption. At the
        // pinned sugarcraft/sugar-image dev-master 0d0106999dfb that is
        // false — ensureDir() lands 0700 by itself. This pin proves it with
        // NO client gate in sight, so the workaround comment may keep
        // naming the vendor revision it was verified against.
        $dir = $this->dir . '/vendor-only-posters';

        (new DiskCache($dir, 8))->put('poster-key', 'bytes');

        clearstatcache();
        self::assertDirectoryExists($dir);
        self::assertSame(
            0o700,
            fileperms($dir) & 0o777,
            'the vendor path alone must keep rendered posters out of co-group reach',
        );
    }

    public function testWithSlideshowIntervalClampsAndPreservesOtherFields(): void
    {
        $base = new Config(servers: [new ServerEntry(id: 's1', label: 'Server', url: 'https://srv')], activeServerId: 's1', theme: 'Midnight', slideshowInterval: 4);

        $set = $base->withSlideshowInterval(30);
        self::assertSame(30, $set->slideshowInterval);
        self::assertSame('https://srv', $set->activeServer()?->url ?? null, 'setting the interval keeps the server');
        self::assertSame('Midnight', $set->theme, 'setting the interval keeps the theme');

        self::assertSame(1, $base->withSlideshowInterval(0)->slideshowInterval, 'clamps too-low to 1');
        self::assertSame(300, $base->withSlideshowInterval(1000)->slideshowInterval, 'clamps too-high to 300');
    }

    public function testWithThemePreservesSlideshowInterval(): void
    {
        $config = (new Config(servers: [new ServerEntry(id: 's1', label: 'Server', url: 'https://srv')], activeServerId: 's1', theme: 'Nocturne', slideshowInterval: 17))->withTheme('Daylight');

        self::assertSame('Daylight', $config->theme);
        self::assertSame(17, $config->slideshowInterval, 'switching theme keeps the interval');
        self::assertSame('https://srv', $config->activeServer()?->url ?? null);
    }

    public function testWithServerUrlPreservesSlideshowInterval(): void
    {
        $config = (new Config(servers: [new ServerEntry(id: 's1', label: 'Old', url: 'https://old')], activeServerId: 's1', theme: 'Midnight', slideshowInterval: 17))->withServerUrl('new.tld');

        self::assertSame('https://new.tld', $config->activeServer()?->url ?? null);
        self::assertSame(17, $config->slideshowInterval, 'changing server keeps the interval');
        self::assertSame('Midnight', $config->theme);
    }

    public function testNormalizeUrl(): void
    {
        self::assertSame('https://a.tld', Config::normalizeUrl('a.tld'));
        self::assertSame('https://a.tld', Config::normalizeUrl('https://a.tld/'));
        self::assertSame('http://a.tld', Config::normalizeUrl('  http://a.tld  '));
        self::assertSame('', Config::normalizeUrl('   '));
        // CON-S4: hostless input is refused and normalisation is idempotent.
        self::assertSame('', Config::normalizeUrl('https://'));
        self::assertSame('', Config::normalizeUrl('http:///'));
        foreach (['a.tld', 'https://a.tld/', 'http://a.tld:8096//'] as $in) {
            $once = Config::normalizeUrl($in);
            self::assertSame($once, Config::normalizeUrl($once));
        }
        self::assertFalse(Config::isPlausibleServerUrl('https://'));
        self::assertTrue(Config::isPlausibleServerUrl('https://a.tld'));
    }

    public function testDirHonoursXdgConfigHome(): void
    {
        $prev = getenv('XDG_CONFIG_HOME');
        putenv('XDG_CONFIG_HOME=' . $this->dir);
        try {
            self::assertSame($this->dir . '/phlix', Config::dir());
            self::assertSame($this->dir . '/phlix/config.json', Config::path());
        } finally {
            $prev === false ? putenv('XDG_CONFIG_HOME') : putenv('XDG_CONFIG_HOME=' . $prev);
        }
    }

    public function testDirFallsBackToHomeDotConfig(): void
    {
        $prevXdg = getenv('XDG_CONFIG_HOME');
        $prevHome = getenv('HOME');
        putenv('XDG_CONFIG_HOME');
        putenv('HOME=' . $this->dir);
        try {
            self::assertSame($this->dir . '/.config/phlix', Config::dir());
        } finally {
            $prevXdg === false ? putenv('XDG_CONFIG_HOME') : putenv('XDG_CONFIG_HOME=' . $prevXdg);
            $prevHome === false ? putenv('HOME') : putenv('HOME=' . $prevHome);
        }
    }

    public function testDirRefusesTempFallbackWhenNoHome(): void
    {
        // [review console__shell #011] retired the sys_get_temp_dir() fallback:
        // it minted the credential vault in world-reachable /tmp under
        // env-stripped invocations. Absence of every anchor is now a loud
        // refusal naming what the operator can set.
        $prevXdg = getenv('XDG_CONFIG_HOME');
        $prevHome = getenv('HOME');
        $prevProfile = getenv('USERPROFILE');
        putenv('XDG_CONFIG_HOME');
        putenv('HOME');
        putenv('USERPROFILE');
        try {
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessageMatches('/XDG_CONFIG_HOME.*HOME.*USERPROFILE/');

            Config::dir();
        } finally {
            $prevXdg === false ? putenv('XDG_CONFIG_HOME') : putenv('XDG_CONFIG_HOME=' . $prevXdg);
            $prevHome === false ? putenv('HOME') : putenv('HOME=' . $prevHome);
            $prevProfile === false ? putenv('USERPROFILE') : putenv('USERPROFILE=' . $prevProfile);
        }
    }

    public function testSaveThrowsWhenDirectoryCannotBeCreated(): void
    {
        // Occupy the directory path with a regular file so mkdir() fails.
        file_put_contents($this->dir, 'i am a file');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Cannot create config directory');

        (new Config(servers: [new ServerEntry(id: 's1', label: 'Server', url: 'https://x')], activeServerId: 's1'))->save($this->dir . '/config.json');
    }

    public function testDeviceIdIsStableNonEmptyAndPrefixed(): void
    {
        $id = Config::deviceId();

        self::assertStringStartsWith('phlix-console-', $id);
        self::assertNotSame('phlix-console-', $id, 'a host/dir-derived suffix is appended');
        self::assertSame($id, Config::deviceId(), 'stable across calls');
    }

    /**
     * [review console__secaudit, M-CONSOLE-52] single source for "this server
     * speaks plaintext" — every warning surface (wizard, server manager, both
     * credential forms, the persistent banner, the save toast) consumes exactly
     * this predicate, so its edges are pinned here once.
     *
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function provideUrlInsecurity(): array
    {
        return [
            'plain http' => ['http://192.168.1.50:8096', true],
            'http with surrounding space' => ['  http://a.tld ', true],
            'uppercase scheme' => ['HTTP://a.tld', true],
            'mixed-case scheme' => ['HtTp://a.tld', true],
            'https is secure' => ['https://a.tld', false],
            'uppercase HTTPS is secure' => ['HTTPS://a.tld', false],
            'bare host is not http-prefixed' => ['a.tld:8096', false],
            'lookalike scheme' => ['httpx://a.tld', false],
            'schemeless http-ish text' => ['see http:// inside', false],
            'empty' => ['', false],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('provideUrlInsecurity')]
    public function testIsInsecureUrlFlagsOnlyTheHttpSchemePrefix(string $url, bool $expected): void
    {
        self::assertSame($expected, Config::isInsecureUrl($url));
    }

    // [review console__shell #009] An unencodable payload aborts BEFORE any
    // temp exists — the old shape handed json_encode()'s false to
    // file_put_contents(), publishing a 0-byte document over the good file.

    public function testSaveEncodesBeforePublishing(): void
    {
        $path = $this->dir . '/config.json';

        try {
            (new Config(servers: [new ServerEntry(id: 's1', label: "\xB3bad", url: 'https://srv')]))->save($path);
            self::fail('an unencodable document must abort the write');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('Cannot encode config file payload', $e->getMessage());
        }

        self::assertFileDoesNotExist($path);
        self::assertSame([], glob($this->dir . '/*.tmp') ?: [], 'no temp debris survives the abort');
    }

    // [review console__shell #010] A positive short byte count (ENOSPC / EIO
    // mid-stream) aborts and discards the temp; the '=== false' check alone
    // would have renamed a truncated document over the good file.

    public function testSaveShortWriteAbortsAndLeavesTheGoodFileIntact(): void
    {
        $path = $this->dir . '/config.json';
        (new Config(servers: [new ServerEntry(id: 's1', label: 'Server', url: 'https://srv')], activeServerId: 's1'))
            ->save($path);
        $before = (string) file_get_contents($path);

        $shortWriter = new Config(
            servers: [new ServerEntry(id: 's2', label: 'Second', url: 'https://two')],
            activeServerId: 's2',
            publisher: new AtomicJsonPublisher(
                static fn ($handle, string $payload): int => strlen($payload) - 1,
            ),
        );

        try {
            $shortWriter->save($path);
            self::fail('a short write must abort the publish');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('Cannot write config file', $e->getMessage());
        }

        self::assertSame($before, file_get_contents($path), 'the good file survives a short write');
        self::assertSame([], glob($this->dir . '/*.tmp') ?: [], 'the discarded temp leaves no debris behind');
    }

    // [review console__shell #036] Crash leftovers from the config's own name
    // family are swept at load; foreign files are untouchable.

    public function testLoadSweepsOwnTempDebrisAndIgnoresForeignNames(): void
    {
        $path = $this->dir . '/config.json';
        (new Config(servers: [new ServerEntry(id: 's1', label: 'Server', url: 'https://srv')], activeServerId: 's1'))
            ->save($path);

        file_put_contents($path . '.cafebabe.tmp', 'our own leftover');
        file_put_contents($this->dir . '/config.json.tmp', 'deterministic-era leftover');
        file_put_contents($this->dir . '/unrelated.tmp', 'foreign');

        $loaded = Config::load($path);

        self::assertSame('https://srv', $loaded->activeServer()?->url ?? null);
        self::assertFileDoesNotExist($path . '.cafebabe.tmp');
        self::assertFileDoesNotExist($this->dir . '/config.json.tmp');
        self::assertFileExists($this->dir . '/unrelated.tmp', 'the sweep only ever touches our own family');
    }

    // Hygiene law: the sidecar lock is dot-prefixed, so a directory that holds
    // "only config.json" stays true for every glob('*') assertion in the suite.

    public function testTheSidecarLockSitsDotHiddenBesideTheConfig(): void
    {
        $path = $this->dir . '/config.json';
        (new Config())->save($path);

        self::assertSame(['config.json'], array_map('basename', glob($this->dir . '/*') ?: []));
        self::assertFileExists(
            $this->dir . '/.config.json.lock',
            'the lock is real - just dot-hidden from hygiene globs',
        );
    }

    // ---- pending_revocations boot-drain queue [review phlix-console-shell-038] ----
    //
    // [review console-shell-011] A row names its bearer by vault fingerprint
    // (token_ref), never by the raw access_token: config.json is the surface a
    // backup or a share is made of, and a live credential has one home — the
    // 0600 vault. The raw shape is the fossil these tests' last legs honour.

    /** A well-formed fingerprint fixture. */
    private const REF_A = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    public function testPendingRevocationsRoundTrip(): void
    {
        $path = $this->dir . '/config.json';
        $roster = [['server_url' => 'https://a.example', 'token_ref' => self::REF_A, 'added_at' => 1700000000]];

        (new Config(
            servers: [new ServerEntry(id: 's1', label: 'Server', url: 'https://srv')],
            activeServerId: 's1',
            pendingRevocations: $roster,
        ))->save($path);

        self::assertSame($roster, Config::load($path)->pendingRevocations, 'the queue survives a save/load cycle');
    }

    /**
     * [review console-shell-010] A stored number AND a numeric string both
     * parse-coerce to int; a non-numeric stamp is absence — the row is
     * migrated as now.
     */
    public function testPendingRevocationAddedAtIsParseCoerced(): void
    {
        @mkdir($this->dir, 0o700, true);
        $path = $this->dir . '/config.json';
        file_put_contents($path, (string) json_encode([
            'servers' => [],
            'pending_revocations' => [
                ['server_url' => 'https://a.example', 'token_ref' => self::REF_A, 'added_at' => 1700000000],
                ['server_url' => 'https://b.example', 'token_ref' => self::REF_A, 'added_at' => '1700000001'],
                ['server_url' => 'https://c.example', 'token_ref' => self::REF_A, 'added_at' => 'soon'],
            ],
        ]));

        $rows = Config::load($path)->pendingRevocations;

        self::assertSame(1700000000, $rows[0]['added_at'], 'a stored int rides unchanged');
        self::assertSame(1700000001, $rows[1]['added_at'], 'a numeric string is coerced to int');
        self::assertIsInt($rows[2]['added_at']);
        self::assertGreaterThanOrEqual(time() - 5, $rows[2]['added_at'], 'un-parseable stamp migrates as now');
        self::assertLessThanOrEqual(time() + 5, $rows[2]['added_at']);
    }

    /**
     * [review console-shell-010] A legacy timestamp-less row loads, ages from
     * first sight, AND the stamp is persisted on the spot — the same
     * write-back law the shell #008 roster migration runs. A stamp that
     * lived only in memory would re-migrate to "now" on every load and the
     * row could never age out of the retry window.
     */
    public function testLegacyTimestamplessRevocationRowIsStampedAndPersisted(): void
    {
        @mkdir($this->dir, 0o700, true);
        $path = $this->dir . '/config.json';
        file_put_contents($path, (string) json_encode([
            'servers' => [],
            'pending_revocations' => [
                ['server_url' => 'https://a.example', 'token_ref' => self::REF_A],
            ],
        ]));

        $loaded = Config::load($path);
        $row = $loaded->pendingRevocations[0];

        self::assertArrayHasKey('added_at', $row, 'the legacy row loads stamped');
        self::assertIsInt($row['added_at']);
        self::assertGreaterThanOrEqual(time() - 5, $row['added_at'], 'the migration stamp is now');
        self::assertLessThanOrEqual(time() + 5, $row['added_at']);

        $raw = json_decode((string) file_get_contents($path), true);
        self::assertSame(
            $row['added_at'],
            $raw['pending_revocations'][0]['added_at'],
            'the stamp rode the on-the-spot write-back — it never re-migrates to now',
        );
        self::assertSame(
            $loaded->pendingRevocations,
            Config::load($path)->pendingRevocations,
            'a second load reads the persisted stamp, age continues from first sight',
        );
    }

    /**
     * [review console-shell-011] A pre-existing RAW row — the shape every
     * build before the fingerprint law wrote — is honoured once and rewritten:
     * the bearer leaves the file on the same on-the-spot write-back law as the
     * added_at stamp, the row survives as its fingerprint, and the secret rides
     * the instance-only map so this boot's drain can still dial the revoke.
     */
    public function testRawRevocationRowIsHonouredOnceAndRewrittenToAFingerprint(): void
    {
        @mkdir($this->dir, 0o700, true);
        $path = $this->dir . '/config.json';
        $bearer = 'eyJhbGciOi.legacy-raw-bearer';
        file_put_contents($path, (string) json_encode([
            'servers' => [],
            'pending_revocations' => [
                ['server_url' => 'https://a.example', 'access_token' => $bearer, 'added_at' => 1700000000],
            ],
        ]));

        $loaded = Config::load($path);
        $ref = hash('sha256', $bearer);

        self::assertSame(
            [['server_url' => 'https://a.example', 'token_ref' => $ref, 'added_at' => 1700000000]],
            $loaded->pendingRevocations,
            'the raw row loads rewritten into the reference shape, age intact',
        );
        self::assertStringNotContainsString($bearer, (string) file_get_contents($path), 'the rewrite took the bearer off the file');
        self::assertStringNotContainsString('access_token', (string) file_get_contents($path), 'the file names no bearer field');
        self::assertSame(
            $bearer,
            $loaded->legacyRevocationSecret($ref),
            'the honoured bearer rides the instance-only map so this boot still dials the revoke',
        );

        // The rewrite is durable: a second load is a clean read — nothing left
        // to honour, so the fossil map is empty and the row is the ref row.
        $again = Config::load($path);
        self::assertSame(
            [['server_url' => 'https://a.example', 'token_ref' => $ref, 'added_at' => 1700000000]],
            $again->pendingRevocations,
        );
        self::assertNull($again->legacyRevocationSecret($ref), 'the fossil is honoured exactly once');
    }

    /**
     * [review console-shell-011] A raw row whose bearer could never be dialled
     * is dropped at load, not rewritten — the same shape law that dropped it
     * when the field WAS the token.
     */
    public function testRawRevocationRowWithAnUndiallableBearerNeverLoads(): void
    {
        @mkdir($this->dir, 0o700, true);
        $path = $this->dir . '/config.json';
        file_put_contents($path, (string) json_encode([
            'servers' => [],
            'pending_revocations' => [
                ['server_url' => 'https://a.example', 'access_token' => 'bad bearer'],
            ],
        ]));

        self::assertSame([], Config::load($path)->pendingRevocations);
    }

    public function testPendingRevocationGarbageRowsNeverLoad(): void
    {
        @mkdir($this->dir, 0o700, true);
        $path = $this->dir . '/config.json';
        file_put_contents($path, (string) json_encode([
            'servers' => [],
            'pending_revocations' => [
                ['server_url' => 'https://a.example', 'token_ref' => self::REF_A, 'added_at' => 1700000000],
                ['server_url' => 'https://a.example', 'token_ref' => 'not-a-fingerprint', 'access_token' => 'bad token'],
                ['server_url' => '', 'token_ref' => self::REF_A],
                'not-a-row',
                ['server_url' => 'https://c.example'],
            ],
        ]));

        $loaded = Config::load($path);

        self::assertNull($loaded->loadError, 'unshapely rows inside a well-typed queue are dropped silently');
        self::assertSame(
            [['server_url' => 'https://a.example', 'token_ref' => self::REF_A, 'added_at' => 1700000000]],
            $loaded->pendingRevocations,
            'only rows with a usable url and a well-formed vault reference may queue',
        );
    }

    public function testNullPendingRevocationsIsAnExplicitDefaultNotAnIgnoredKey(): void
    {
        @mkdir($this->dir, 0o700, true);
        $path = $this->dir . '/config.json';
        file_put_contents($path, '{"pending_revocations":null}');

        $loaded = Config::load($path);

        self::assertNull($loaded->loadError);
        self::assertSame([], $loaded->pendingRevocations);
    }

    public function testNonArrayPendingRevocationsNamesIgnoredKey(): void
    {
        @mkdir($this->dir, 0o700, true);
        $path = $this->dir . '/config.json';
        file_put_contents($path, (string) json_encode([
            'servers' => [],
            'pending_revocations' => 'junk',
        ]));

        $loaded = Config::load($path);

        self::assertNotNull($loaded->loadError, 'a junk-typed queue must not load silently [m51 law]');
        self::assertSame(LoadErrorCode::ConfigIgnoredKeys, $loaded->loadError->code);
        self::assertStringContainsString('pending_revocations', $loaded->loadError->message());
    }

    public function testWithCopiesPreservePendingRevocations(): void
    {
        $roster = [['server_url' => 'https://a.example', 'token_ref' => self::REF_A, 'added_at' => 1700000000]];
        $base = new Config(
            servers: [new ServerEntry(id: 's1', label: 'Server', url: 'https://srv')],
            activeServerId: 's1',
            theme: 'Midnight',
            pendingRevocations: $roster,
        );

        $queue = $roster[0];
        $copies = [
            'theme switch' => $base->withTheme('Daylight'),
            'interval change' => $base->withSlideshowInterval(9),
            'active switch' => $base->withActiveServerId('s1'),
            'roster edit' => $base->withServers($base->servers),
        ];
        foreach ($copies as $name => $copy) {
            self::assertSame([$queue], $copy->pendingRevocations, $name . ' keeps the queue');
        }

        $replaced = $base->withPendingRevocations([]);
        self::assertSame([], $replaced->pendingRevocations, 'withPendingRevocations replaces the queue');
        self::assertSame('https://srv', $replaced->activeServer()?->url ?? null, 'replacing the queue keeps the rest');
        self::assertSame('Midnight', $replaced->theme, 'replacing the queue keeps the theme');
    }

    /**
     * [review console-shell-011] A honoured-once fossil bearer belongs to the
     * document the load produced, so it travels through every derived copy —
     * the drain resolves the row off a withPendingRevocations() copy of the
     * boot config, not off the instance load() returned.
     */
    public function testWithCopiesCarryTheHonouredFossilSecret(): void
    {
        @mkdir($this->dir, 0o700, true);
        $path = $this->dir . '/config.json';
        $bearer = 'eyJhbGciOi.fossil-carried-forward';
        file_put_contents($path, (string) json_encode([
            'servers' => [],
            'pending_revocations' => [
                ['server_url' => 'https://a.example', 'access_token' => $bearer, 'added_at' => 1700000000],
            ],
        ]));

        $loaded = Config::load($path);
        $ref = hash('sha256', $bearer);

        self::assertSame($bearer, $loaded->withTheme('Daylight')->legacyRevocationSecret($ref), 'a copy keeps the honoured bearer');
        self::assertSame(
            $bearer,
            $loaded->withPendingRevocations($loaded->pendingRevocations)->legacyRevocationSecret($ref),
            'the drain copy can still resolve the row it is dialling',
        );
    }

    /**
     * [S-shell-22 / phlix-console-shell-049] withServerUrl persists exactly
     * normalizeUrl's output — the same string the add-success toast echoes, and
     * the form the roster (and its pending revocations) key off. Scheme
     * defaults, slash trims; the raw typed value never reaches the entry.
     */
    public function testWithServerUrlStoresTheNormalizedEchoForm(): void
    {
        $config = (new Config(servers: [], activeServerId: null))
            ->withServerUrl('  two.example/  ', 'Two')
            ->withServerUrl('asdf', 'Junk');

        self::assertSame('https://two.example', $config->servers[0]->url);
        self::assertSame('https://asdf', $config->servers[1]->url);
        self::assertSame('https://asdf', $config->activeServer()?->url, 'the last add is active');
        self::assertNotSame('asdf', $config->servers[1]->url, 'the raw typed token is never stored');
    }

    // ---- schema/version marker [review console-shell-036 / S-shell-037] ----

    /**
     * The golden config fixture: every key the loader parses, in the shape a
     * v1 document carries. It round-trips through save()/load() with the
     * `schema` key present and every value intact.
     */
    private const SCHEMA_GOLDEN = [
        'schema' => 1,
        'servers' => [[
            'id' => 'abc123',
            'label' => 'Golden',
            'url' => 'https://golden.example',
            'hub_id' => 'hub-9',
            'ws_port' => 8097,
        ]],
        'active_server_id' => 'abc123',
        'theme' => 'midnight',
        'slideshow_interval' => 9,
        'syncplay_ws_scheme' => 'ws',
        'no_motion' => true,
        'pending_revocations' => [[
            'server_url' => 'https://golden.example',
            'token_ref' => self::REF_A,
            'added_at' => 1700000000,
        ]],
    ];

    public function testSavedDocumentCarriesTheSchemaMarker(): void
    {
        $path = $this->dir . '/config.json';
        (new Config(servers: [new ServerEntry(id: 's1', label: 'Server', url: 'https://srv')], activeServerId: 's1'))->save($path);

        $raw = json_decode((string) file_get_contents($path), true);
        self::assertIsArray($raw);
        self::assertSame(1, $raw['schema'] ?? null, 'the saved document stamps schema = 1 (int)');
        self::assertSame(Config::SCHEMA_VERSION, $raw['schema'] ?? null, 'the stamp IS the pinned version');
    }

    /**
     * The key set document() publishes, pinned: exactly Config::SECTIONS in
     * that order, with the version marker leading. A fresh instance has no
     * load baseline, so save() publishes document() whole — this is the
     * document's own shape, not a merge of anything.
     */
    public function testDocumentKeySetIsPinnedWithTheSchemaMarkerLeading(): void
    {
        $path = $this->dir . '/config.json';
        (new Config())->save($path);

        $raw = json_decode((string) file_get_contents($path), true);
        self::assertIsArray($raw);
        self::assertSame(Config::SECTIONS, array_keys($raw), 'document() publishes exactly the pinned key set, in order');
        self::assertSame('schema', array_keys($raw)[0], 'the version marker leads the document');
    }

    public function testGoldenFixtureRoundTripsWithTheSchemaKey(): void
    {
        @mkdir($this->dir, 0o700, true);
        $path = $this->dir . '/config.json';
        file_put_contents($path, (string) json_encode(self::SCHEMA_GOLDEN));

        $loaded = Config::load($path);
        self::assertNull($loaded->loadError, 'the golden v1 document is honoured in full');
        self::assertSame('https://golden.example', $loaded->activeServer()?->url ?? null);
        self::assertSame('midnight', $loaded->theme);
        self::assertSame(9, $loaded->slideshowInterval);
        self::assertSame('ws', $loaded->syncPlayWsScheme);
        self::assertTrue($loaded->noMotion);
        self::assertSame(self::SCHEMA_GOLDEN['pending_revocations'], $loaded->pendingRevocations);

        $loaded->save($path);
        self::assertSame(
            array_keys(self::SCHEMA_GOLDEN),
            array_keys(json_decode((string) file_get_contents($path), true) ?? []),
            'the round-trip republishes the same key set, marker leading',
        );

        // The fixture rides the load() baseline unchanged, so a re-save
        // against it is byte-stable: a second cycle cannot drift the shape.
        $afterFirst = (string) file_get_contents($path);
        Config::load($path)->save($path);
        self::assertSame($afterFirst, (string) file_get_contents($path), 'a clean golden cycle is byte-stable');
    }

    /**
     * [review console-shell-036] The pre-marker law: every config file ever
     * written before this key existed carries no marker at all, and it must
     * load exactly as the v1 document it is — no disclosure, and the next
     * write stamps it.
     */
    public function testAbsentSchemaMarkerLoadsAsV1Silently(): void
    {
        @mkdir($this->dir, 0o700, true);
        $path = $this->dir . '/config.json';
        $preMarker = self::SCHEMA_GOLDEN;
        unset($preMarker['schema']);
        file_put_contents($path, (string) json_encode($preMarker));

        $loaded = Config::load($path);

        self::assertNull($loaded->loadError, 'absence is the v1 shape, never a warning');
        self::assertSame('https://golden.example', $loaded->activeServer()?->url ?? null, 'the whole document still loads');

        $loaded->save($path);
        $raw = json_decode((string) file_get_contents($path), true);
        self::assertSame(Config::SCHEMA_VERSION, $raw['schema'] ?? null, 'the first write by this client stamps the marker');
    }

    public function testJsonNullSchemaMarkerIsTheExplicitV1Default(): void
    {
        @mkdir($this->dir, 0o700, true);
        $path = $this->dir . '/config.json';
        file_put_contents($path, (string) json_encode(['schema' => null, 'theme' => 'midnight']));

        $loaded = Config::load($path);

        self::assertNull($loaded->loadError, 'a JSON null marker is explicit default, not garbage');
        self::assertSame('midnight', $loaded->theme);
    }

    /**
     * [review console-shell-036] Higher-than-known fails loud: the document
     * is a newer client's shape. Defaults plus the machine-coded
     * disclosure — the sibling of the ConfigIgnoredKeys channel — and the
     * file is left untouched, never down-migrated on load.
     */
    public function testSchemaHigherThanKnownFailsLoudAndLeavesTheFileUntouched(): void
    {
        @mkdir($this->dir, 0o700, true);
        $path = $this->dir . '/config.json';
        $document = json_encode(self::SCHEMA_GOLDEN, JSON_PRETTY_PRINT);
        $future = str_replace('"schema": 1', '"schema": 2', (string) $document);
        file_put_contents($path, $future);

        $loaded = Config::load($path);

        self::assertNotNull($loaded->loadError, 'a newer document is refused, never silently honoured');
        self::assertSame(LoadErrorCode::ConfigSchemaTooNew, $loaded->loadError->code);
        self::assertSame('config.load.schema_too_new', $loaded->loadError->machineCode(), 'the doctor-facing code is the catalog key');
        self::assertSame($path, $loaded->loadError->params['path']);
        self::assertSame(2, $loaded->loadError->params['found'], 'the refused version rides as a param');
        self::assertSame(Config::SCHEMA_VERSION, $loaded->loadError->params['known'], 'what this client understands, too');
        self::assertStringContainsString('newer client', $loaded->loadError->message(), 'the sentence renders at the display seam');

        self::assertSame([], $loaded->servers, 'the newer roster is not parsed into defaults');
        self::assertNull($loaded->theme);
        self::assertSame(4, $loaded->slideshowInterval, 'defaults, not the newer document\'s values');

        self::assertSame($future, (string) file_get_contents($path), 'the refusal never rewrites the newer file');
    }

    /**
     * [review console-shell-036 / S-shell-037 r1 CRITICAL] The re-save half
     * of the no-down-migration law: the load refusal must survive to the
     * write seam. A refused (schema-too-new) instance carries defaults and
     * NO baseline, so an unguarded save() treats every section as changed
     * and publishes the defaults over the newer document — the silent
     * down-migration this step exists to prevent. save() refuses LOUD on a
     * refused instance, on every with* copy derived from it (the wizard's
     * first-server add is exactly that path), and on any target path; the
     * newer file stays byte-intact.
     */
    public function testSchemaRefusedInstanceRefusesToSaveOverTheNewerFile(): void
    {
        @mkdir($this->dir, 0o700, true);
        $path = $this->dir . '/config.json';
        $document = json_encode(self::SCHEMA_GOLDEN, JSON_PRETTY_PRINT);
        $future = str_replace('"schema": 1', '"schema": 2', (string) $document);
        file_put_contents($path, $future);

        $loaded = Config::load($path);
        self::assertSame(LoadErrorCode::ConfigSchemaTooNew, $loaded->loadError?->code);

        $thrown = $this->captureSave(function () use ($loaded, $path): void {
            $loaded->save($path);
        });
        self::assertInstanceOf(
            \RuntimeException::class,
            $thrown,
            'a refused instance must not publish its defaults over the newer document',
        );
        self::assertStringContainsString('schema', $thrown->getMessage());
        self::assertStringContainsString('down-migrate', $thrown->getMessage());
        self::assertSame($future, (string) file_get_contents($path), 'the newer file survives the refused save');

        // The wizard path: withServerUrl() off the refused boot config. The
        // loadError rides every with* copy, so the refusal convicts the copy
        // exactly as it convicts the instance it was minted from.
        $thrown = $this->captureSave(function () use ($loaded, $path): void {
            $loaded->withServerUrl('https://wizard.example')->save($path);
        });
        self::assertInstanceOf(
            \RuntimeException::class,
            $thrown,
            'a with* copy of a refused instance must refuse save() too',
        );
        self::assertStringContainsString('schema', $thrown->getMessage());
        self::assertSame(
            $future,
            (string) file_get_contents($path),
            'the newer file survives the wizard-path save too',
        );

        // The refusal belongs to the instance, not to one path: the default-
        // only copy must not land anywhere else either.
        $other = $this->dir . '/elsewhere.json';
        $thrown = $this->captureSave(function () use ($loaded, $other): void {
            $loaded->save($other);
        });
        self::assertInstanceOf(
            \RuntimeException::class,
            $thrown,
            'the refused instance must not publish its defaults to any path',
        );
        self::assertFileDoesNotExist($other, 'the guard fires before any directory or file is created');
    }

    /**
     * Run a save() and hand back whatever it threw (null when it did not
     * throw) — a bare try/catch around self::fail() would swallow the
     * PHPUnit failure assertion itself, since ExpectationFailedException is
     * a RuntimeException.
     *
     * @param \Closure(): void $save
     */
    private function captureSave(\Closure $save): ?\Throwable
    {
        try {
            $save();

            return null;
        } catch (\Throwable $e) {
            return $e;
        }
    }

    /**
     * A marker that is not a positive int is type-garbage named on the
     * $ignored loud list — a junk value is not a version claim, so the rest
     * of the document still loads under the existing loud-key law.
     */
    public function testJunkSchemaMarkerIsAnIgnoredKeyNotAVersionClaim(): void
    {
        @mkdir($this->dir, 0o700, true);
        $path = $this->dir . '/config.json';
        file_put_contents($path, (string) json_encode(['schema' => 'one', 'theme' => 'midnight']));

        $loaded = Config::load($path);

        self::assertNotNull($loaded->loadError);
        self::assertSame(LoadErrorCode::ConfigIgnoredKeys, $loaded->loadError->code);
        self::assertStringContainsString('schema', $loaded->loadError->params['keys']);
        self::assertSame('midnight', $loaded->theme, 'the junk marker alone is dropped; the document still loads');
    }
}
