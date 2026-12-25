<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Api\Dto\Admin;

use Phlix\Console\Api\Dto\Admin\ServerSetting;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use RuntimeException;

/**
 * DTO-level belt + drift-pin coverage (review console-admin-003).
 *
 * Laws, each reddening on its own drift class:
 * 1. INTEGRITY — the vendored fixture is byte-identical to the one cut into
 *    this repo (md5 of the artifact). Mutating any byte of the fixture
 *    reddens here.
 * 2. EQUALITY — the fixture's fragment list and the client belt constant
 *    (ServerSetting::SECRET_NAME_FRAGMENTS) are the SAME SET. Either side
 *    moving alone reddens here.
 * 3. SERVER-SOURCE — when the phlix-server checkout is reachable next to this
 *    repo (the estate machine), the live SettingsMasker SSOT still parses to
 *    exactly the fixture fragments — the drift detector that catches the
 *    server moving before anyone re-vendors. Skipped on standalone CI where
 *    the server tree is absent.
 * 4. BEHAVIOR — the key-name leg convicts the four shapes the old 3-marker
 *    belt let through (access_key, api_key, passwd, apikey) and the wire leg
 *    (the server's secretStatus flag) convicts a key whose name is clean.
 */
final class ServerSettingTest extends TestCase
{
    private const GATE_ID = 's-cadmin-004-secret-belt-drift-v1';

    private const FIXTURE_PATH = __DIR__ . '/../../../fixtures/settings-masker-fragments.json';

    /** Byte identity of the vendored SettingsMasker fragment artifact. */
    private const EXPECTED_MD5 = '82635bc9fa737ee94197801910b8760f';

    /** Server SSOT path, estate-relative (law 3; skipped when absent). */
    private const SERVER_SSOT_PATH = __DIR__ . '/../../../../../phlix-server/src/Plugins/SettingsMasker.php';
    public function testRendersABoolValue(): void
    {
        $on = ServerSetting::fromParts('feature', true, 'bool', true);
        self::assertSame('true', $on->displayValue);
        self::assertTrue($on->isBool());
        self::assertTrue($on->boolValue());
        self::assertTrue($on->overridden);

        $off = ServerSetting::fromParts('feature', false, 'bool', false);
        self::assertSame('false', $off->displayValue);
        self::assertFalse($off->boolValue());
        self::assertFalse($off->overridden);
    }

    public function testRendersAnIntValue(): void
    {
        $setting = ServerSetting::fromParts('port', 8096, 'int', false);

        self::assertSame('port', $setting->key);
        self::assertSame('8096', $setting->displayValue);
        self::assertSame('int', $setting->type);
        self::assertFalse($setting->isBool());
    }

    public function testRendersAFloatValue(): void
    {
        $setting = ServerSetting::fromParts('ratio', 1.5, 'float', false);

        self::assertSame('1.5', $setting->displayValue);
    }

    public function testRendersAStringValue(): void
    {
        $setting = ServerSetting::fromParts('name', 'Phlix', 'string', false);

        self::assertSame('Phlix', $setting->displayValue);
    }

    public function testRendersAJsonArrayValueCompactly(): void
    {
        $setting = ServerSetting::fromParts('hosts', ['a', 'b'], 'json', true);

        self::assertSame('["a","b"]', $setting->displayValue);
    }

    public function testRendersAJsonObjectValueCompactly(): void
    {
        $setting = ServerSetting::fromParts('opts', ['x' => 1], 'json', false);

        self::assertSame('{"x":1}', $setting->displayValue);
    }

    public function testRendersNullAsEmpty(): void
    {
        $setting = ServerSetting::fromParts('missing', null, 'string', false);

        self::assertSame('', $setting->displayValue);
    }

    public function testBoolValueIsFalseWhenNotTheLiteralTrue(): void
    {
        // A non-bool display value never reads as a true bool.
        $setting = ServerSetting::fromParts('weird', '1', 'bool', false);

        self::assertSame('1', $setting->displayValue);
        self::assertFalse($setting->boolValue());
    }

    // ── belt behavior (review console-admin-003) ───────────────────────

    /**
     * The key-name leg convicts the shapes the old 3-marker belt
     * ['secret','token','password'] let through unmasked — the real server
     * keys named in the finding (config/arr.php access_key/api_key, lastfm
     * api_key) plus the passwd/apikey variants of the server fragment list.
     * Red-on-parent: each of these rendered its true value on the table.
     */
    public function testTheNameLegConvictsTheWidenedFragmentShapes(): void
    {
        $shapes = [
            'access_key' => 'AKIA-plaintext',
            'api_key' => 'lastfm-plaintext',
            'apikey' => 'camel-plaintext',
            'passwd' => 'legacy-plaintext',
            'plugin.lastfm.api_key' => 'nested-plaintext',
            'SMTP_PASSWD' => 'case-plaintext',
            'credential_store' => 'cred-plaintext',
            'ssh.private_key' => 'pem-plaintext',
        ];

        foreach ($shapes as $key => $value) {
            $setting = ServerSetting::fromParts($key, $value, 'string', false);
            self::assertTrue($setting->secretNamed, self::GATE_ID . ": key '$key' must read as secret-named");
            self::assertSame(ServerSetting::MASK, $setting->maskedDisplay(), self::GATE_ID . ": '$key' must render masked");
        }
    }

    /** The wire leg: the server's secretStatus flag convicts a clean-named key. */
    public function testTheWireFlagLegConvictsACleanNamedKey(): void
    {
        $setting = ServerSetting::fromParts('vendor.handle', 'hunter2', 'string', false, true);

        self::assertTrue($setting->secretNamed);
        self::assertSame(ServerSetting::MASK, $setting->maskedDisplay());
    }

    /** The wire leg never gates the edit path: the true value survives. */
    public function testTheWireFlagLeavesTheTrueDisplayValueForTheEdit(): void
    {
        $setting = ServerSetting::fromParts('vendor.handle', 'hunter2', 'string', false, true);

        self::assertSame('hunter2', $setting->displayValue);
    }

    /** An unset secret keeps an empty displayValue so the screen's em-dash arm fires. */
    public function testAnUnsetSecretNamedKeyKeepsAnEmptyDisplayValue(): void
    {
        // Mirrors the server posture where an unset secret is shown as unset,
        // not masked: AdminSettingsScreen renders '—' from the empty
        // displayValue before consulting maskedDisplay().
        $setting = ServerSetting::fromParts('api_key', '', 'string', false, true);

        self::assertTrue($setting->secretNamed);
        self::assertSame('', $setting->displayValue);
    }

    /** Non-vacuity: an ordinary key stays clean under the widened belt. */
    public function testTheWidenedBeltDoesNotConvictOrdinaryNames(): void
    {
        foreach (['url', 'username', 'client_id', 'redirect_uri', 'verbose', 'public_flag', 'port'] as $key) {
            $setting = ServerSetting::fromParts($key, 'value', 'string', false);
            self::assertFalse($setting->secretNamed, self::GATE_ID . ": ordinary key '$key' must stay unmasked");
            self::assertSame('value', $setting->maskedDisplay());
        }
    }

    // ── blank-to-keep policy (review console-admin-017, S-cadmin-007) ───

    /**
     * The shared helper is the ONE blank-to-keep decision both editor screens
     * route through: a secret field keeps its stored value on a blank submit
     * AND on a submit still carrying the display mask, while a non-secret field
     * may always be cleared to blank (a legitimate edit, not a no-op).
     */
    public function testBlankKeepsStoredSecretOnlyForASecretField(): void
    {
        self::assertTrue(ServerSetting::blankKeepsStoredSecret(true, ''), 'a blank secret submit keeps the stored value');
        self::assertTrue(ServerSetting::blankKeepsStoredSecret(true, ServerSetting::MASK), 'the display mask is never PUT back');
        self::assertFalse(ServerSetting::blankKeepsStoredSecret(true, 'brand-new-value'), 'a retyped secret is a real write');
        self::assertFalse(ServerSetting::blankKeepsStoredSecret(false, ''), 'an ordinary field may be cleared');
        self::assertFalse(ServerSetting::blankKeepsStoredSecret(false, ServerSetting::MASK), 'only a secret field reads the mask as keep');
    }

    /**
     * Census law (review console-admin-032): the repo defines EXACTLY ONE
     * secret display mask constant. Four vocabularies used to coexist
     * (AdminRailHelpers::SECRET_MASK '********', ServerSetting::MASK,
     * AdminPluginDetailScreen::SECRET_MASK and WebhookSubscription::MASKED_SECRET);
     * a second one minted anywhere in src/ reddens here.
     */
    public function testTheRepoCarriesExactlyOneSecretMaskConstant(): void
    {
        $srcDir = dirname(__DIR__, 4) . '/src';
        $found = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($srcDir, \FilesystemIterator::SKIP_DOTS));
        /** @var \SplFileInfo $file */
        foreach ($iterator as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $relative = (string) substr($file->getPathname(), strlen($srcDir) + 1);
            preg_match_all('/const[ \t]+(\w*MASK\w*)[ \t]*=/i', (string) file_get_contents($file->getPathname()), $m);
            foreach ($m[1] as $name) {
                $found[] = $relative . '::' . $name;
            }
        }

        self::assertSame(
            ['Api/Dto/Admin/ServerSetting.php::MASK'],
            $found,
            self::GATE_ID . ': a second secret-mask constant appeared — every hidden secret must render the one ServerSetting::MASK glyph'
        );
    }

    // ── drift-pin laws ─────────────────────────────────────────────────

    /** Law 1: the vendored fixture is byte-identical to the cut it was made at. */
    public function testVendoredFragmentFixtureIsByteIdentical(): void
    {
        self::assertFileExists(self::FIXTURE_PATH, self::GATE_ID . ': the vendored SettingsMasker fixture is missing');
        $raw = (string) file_get_contents(self::FIXTURE_PATH);
        self::assertSame(
            self::EXPECTED_MD5,
            md5($raw),
            self::GATE_ID . ': tests/fixtures/settings-masker-fragments.json drifted from its cut '
            . '(re-vendor from the server SSOT and update the client constant in one sweep)'
        );
    }

    /** Law 2: the client belt constant equals the fixture fragment set exactly. */
    public function testClientFragmentsEqualTheVendoredSsot(): void
    {
        $fixture = self::fixtureFragments();
        $client = self::clientFragments();
        sort($fixture);
        sort($client);

        self::assertSame(
            $fixture,
            $client,
            self::GATE_ID . ': ServerSetting::SECRET_NAME_FRAGMENTS no longer equals the vendored server SSOT — '
            . 'missing: [' . implode(', ', array_diff($fixture, $client))
            . '] extra: [' . implode(', ', array_diff($client, $fixture)) . ']'
        );
    }

    /**
     * Law 3: when the phlix-server tree is reachable (estate machine), the
     * LIVE SettingsMasker SSOT still parses to exactly the fixture fragments.
     * This is the drift detector that reddens the moment the server moves,
     * before anyone re-vendors.
     */
    public function testLiveServerSsotStillMatchesTheFixture(): void
    {
        if (!is_file(self::SERVER_SSOT_PATH)) {
            self::markTestSkipped(self::GATE_ID . ': phlix-server tree not reachable beside this repo (standalone CI)');
        }

        $src = (string) file_get_contents(self::SERVER_SSOT_PATH);
        if (preg_match('/private const SECRET_NAME_FRAGMENTS = \[(.*?)\];/s', $src, $m) !== 1) {
            throw new RuntimeException(self::GATE_ID . ': SECRET_NAME_FRAGMENTS is gone from the server SettingsMasker — re-derive the drift pin');
        }
        preg_match_all("/'([a-z_]+)'/", $m[1], $f);
        $live = $f[1];
        $fixture = self::fixtureFragments();
        sort($live);
        sort($fixture);

        self::assertSame(
            $fixture,
            $live,
            self::GATE_ID . ': the live server SSOT moved — re-vendor the fixture and widen the client belt in one sweep'
        );
    }

    /**
     * @return list<string>
     */
    private static function fixtureFragments(): array
    {
        $decoded = json_decode((string) file_get_contents(self::FIXTURE_PATH), true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($decoded) || !isset($decoded['fragments']) || !is_array($decoded['fragments'])) {
            throw new RuntimeException(self::GATE_ID . ': the fragment fixture is malformed.');
        }
        /** @var list<string> $fragments */
        $fragments = $decoded['fragments'];

        return $fragments;
    }

    /** @return list<string> the client belt constant, read through reflection. */
    private static function clientFragments(): array
    {
        $reflection = new ReflectionClass(ServerSetting::class);
        $fragments = $reflection->getConstant('SECRET_NAME_FRAGMENTS');
        if (!is_array($fragments)) {
            throw new RuntimeException(self::GATE_ID . ': ServerSetting::SECRET_NAME_FRAGMENTS is gone or not an array.');
        }
        /** @var list<string> $fragments */
        return $fragments;
    }
}
