<?php

declare(strict_types=1);

namespace Phlix\Console\Tests;

use Phlix\Console\Capabilities;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Image\TermDb;
use SugarCraft\Image\TermInfo;

final class CapabilitiesTest extends TestCase
{
    /**
     * The env vars the vendor chain table reads — pinned to a known state per
     * test so the snapshot is hermetic [shell-044]. Kept in lockstep with
     * TermDb::ENV_KEYS by the tripwire below: if the vendor adds or drops a
     * key and this list lags, the tripwire goes loud-red instead of the
     * provider quietly reading a contaminated environment.
     *
     * @var list<string>
     */
    private const TABLE_ENV_KEYS = [
        'TERM',
        'TERM_PROGRAM',
        'TERM_PROGRAM_VERSION',
        'TMUX',
        'LC_TERMINAL',
        'KITTY_WINDOW_ID',
        'KITTY_PID',
        'XTERM_VERSION',
        'KONSOLE_VERSION',
        'VTE_VERSION',
        'MLTERM',
        'GHOSTTY_BIN_DIR',
        'WEZTERM_EXECUTABLE',
        'TERMINAL_NAME',
        'ComSpec',
    ];

    /**
     * The env vars the color-profile side (SugarCraft\ColorProfile) reads on
     * top of the table — also pinned, so no ambient color override (a CI box
     * exporting FORCE_COLOR, a developer shell exporting NO_COLOR) can move
     * a color expectation [shell-044].
     *
     * @var list<string>
     */
    private const COLOR_ENV_KEYS = [
        'CLICOLOR_FORCE',
        'FORCE_COLOR',
        'NO_COLOR',
        'CLICOLOR',
        'COLORTERM',
        'WT_SESSION',
        'GOOGLE_CLOUD_SHELL',
        'STY',
    ];

    /** @var array<string, string|false> */
    private array $envRestore = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach ([self::TABLE_ENV_KEYS, self::COLOR_ENV_KEYS] as $group) {
            foreach ($group as $name) {
                $this->envRestore[$name] = getenv($name);
                putenv($name);
            }
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->envRestore as $name => $value) {
            putenv($value === false ? $name : $name . '=' . $value);
        }
        $this->envRestore = [];
        parent::tearDown();
    }

    /**
     * [shell-044] The hermetic list above must track the vendor's public
     * ENV_KEYS. This is the loud-red drift tripwire for that promise.
     */
    public function testTheTableKeyListStillEqualsTheVendorPublicConst(): void
    {
        self::assertSame(TermDb::ENV_KEYS, self::TABLE_ENV_KEYS);
    }

    public function testDetectReturnsAllKeys(): void
    {
        $d = (new Capabilities())->detect();

        foreach (['protocol', 'sixel', 'kitty', 'iterm2', 'halfblock', 'colorProfile', 'term', 'tmux'] as $key) {
            self::assertArrayHasKey($key, $d);
        }
        self::assertIsString($d['protocol']);
        self::assertNotSame('', $d['protocol']);
        self::assertIsBool($d['halfblock']);
    }

    public function testReportMentionsProtocolAndProtocolList(): void
    {
        $report = (new Capabilities())->report();

        self::assertStringContainsString('Render protocol', $report);
        self::assertStringContainsString('Supported image protocols', $report);
        self::assertStringContainsString('halfblock', $report);
    }

    /**
     * [review console__tuispec #1 / CU-053] The DEFAULT survey must be the
     * quiet env snapshot — the retired live probe (DA1/XTWINOPS query bytes +
     * non-canonical tty flips, CONSOLIDATED M17) may never run on a default
     * path again.
     */
    public function testDefaultReportIsTheEnvSnapshot(): void
    {
        putenv('TERM_PROGRAM=ghostty');

        $d = (new Capabilities())->detectFromEnv();
        self::assertSame('kitty', $d['protocol'], 'the env table must speak before any query would');
        self::assertTrue($d['kitty']);

        $report = (new Capabilities())->report();
        self::assertStringContainsString('Protocol source : environment', $report);
        self::assertStringNotContainsString('live DA1/XTWINOPS query', $report);
    }

    public function testLiveReportLabelsTheProbeArm(): void
    {
        $report = (new Capabilities())->report(liveProbe: true);

        // The non-tty phpunit venue keeps the live arm quiet, but the label
        // must tell the truth about which stage produced the numbers.
        self::assertStringContainsString('Protocol source : live DA1/XTWINOPS query', $report);
    }

    /**
     * Every expectation below is hand-derived from the vendor table rows in
     * vendor/sugarcraft/sugar-image/src/TermDb.php (row name, claims list,
     * env rules and gates) — not from what Capabilities computes.
     *
     * @return array<string, array{array<string,string>, string, bool, bool, bool, bool}>
     */
    public static function envTableProvider(): array
    {
        return [
            // tuples are (env, protocol, sixel, kitty, iterm2, tmux)
            // kitty/ghostty/wezterm rows claim KITTY; iterm/mintty rows claim ITERM2
            // (mintty also lists SIXEL, but the vendor precedence reports the lead claim only);
            // foot/mlterm rows claim SIXEL; the xterm SIXEL row survives only when its
            // ISSET XTERM_VERSION gate matches; alacritty and plain xterm rows claim nothing.
            'ghostty is kitty-family' => [['TERM_PROGRAM' => 'ghostty'], 'kitty', false, true, false, false],
            'wezterm is kitty-family' => [['TERM_PROGRAM' => 'WezTerm'], 'kitty', false, true, false, false],
            'kitty window id wins' => [['KITTY_WINDOW_ID' => '7'], 'kitty', false, true, false, false],
            'xterm-kitty term' => [['TERM' => 'xterm-kitty'], 'kitty', false, true, false, false],
            'ghostty via term' => [['TERM' => 'xterm-ghostty'], 'kitty', false, true, false, false],
            'kitty window id empty is refused' => [['KITTY_WINDOW_ID' => ''], 'halfblock', false, false, false, false],
            'warp is kitty-family' => [['TERM_PROGRAM' => 'WarpTerminal'], 'kitty', false, true, false, false],
            'iterm.app' => [['TERM_PROGRAM' => 'iTerm.app'], 'iterm2', false, false, true, false],
            'lc_terminal iterm2' => [['LC_TERMINAL' => 'iTerm2'], 'iterm2', false, false, true, false],
            'mintty speaks iterm2' => [['TERM_PROGRAM' => 'mintty'], 'iterm2', false, false, true, false],
            'rio speaks iterm2' => [['TERM_PROGRAM' => 'rio'], 'iterm2', false, false, true, false],
            'foot-direct sixel' => [['TERM' => 'foot-direct'], 'sixel', true, false, false, false],
            'mlterm sixel' => [['TERM' => 'mlterm-256color'], 'sixel', true, false, false, false],
            'xterm with version sixel' => [
                ['TERM' => 'xterm-256color', 'XTERM_VERSION' => 'XWindow system (version 391)'],
                'sixel', true, false, false, false,
            ],
            'plain xterm no hints' => [['TERM' => 'xterm'], 'halfblock', false, false, false, false],
            'alacritty is known-nothing' => [['TERM' => 'alacritty'], 'halfblock', false, false, false, false],
            // konsole: base row claims nothing; the SIXEL row carries a VER_GE 220370 gate.
            'konsole below the gate is color-only' => [
                ['KONSOLE_VERSION' => '220300'],
                'halfblock', false, false, false, false,
            ],
            'konsole from 22.03.70 claims sixel' => [
                ['KONSOLE_VERSION' => '220401'],
                'sixel', true, false, false, false,
            ],
            // tmux: base MUX row claims nothing; the 3.4 MUX row needs
            // TERM_PROGRAM=tmux AND a VER_GE 3.4 gate, and then claims SIXEL natively.
            'tmux 3.4 pane speaks native sixel' => [
                ['TMUX' => '/tmp/tmux-1000/default,123,0', 'TERM_PROGRAM' => 'tmux', 'TERM_PROGRAM_VERSION' => '3.4'],
                'sixel', true, false, false, true,
            ],
            'older tmux is passthrough only' => [
                ['TMUX' => '/tmp/tmux-0/default,1,0'],
                'halfblock', false, false, false, true,
            ],
            'empty tmux socket is refused' => [['TMUX' => ''], 'halfblock', false, false, false, false],
            'bare env falls back' => [[], 'halfblock', false, false, false, false],
        ];
    }

    /**
     * The snapshot must report exactly what the vendor chain table says for
     * these environments, under the vendor's Kitty → iTerm2 → Sixel
     * precedence [shell-003].
     *
     * @param array<string,string> $env
     */
    #[DataProvider('envTableProvider')]
    public function testEnvSnapshotFollowsTheVendorChain(
        array $env,
        string $protocol,
        bool $sixel,
        bool $kitty,
        bool $iterm2,
        bool $tmux
    ): void {
        foreach ($env as $name => $value) {
            putenv($name . '=' . $value); // '' leaves the key set-but-empty on purpose
        }

        $d = (new Capabilities())->detectFromEnv();

        self::assertSame($protocol, $d['protocol']);
        self::assertSame($sixel, $d['sixel']);
        self::assertSame($kitty, $d['kitty']);
        self::assertSame($iterm2, $d['iterm2']);
        self::assertSame($tmux, $d['tmux']);
        self::assertTrue($d['halfblock'], 'the half-block fallback is always available');
    }

    /**
     * [shell-042] Windows Terminal advertises itself through WT_SESSION, a
     * key the frozen six-var mirror never read. The color side honors it —
     * the chain table (correctly) knows WT claims no graphics protocol.
     */
    public function testWindowsTerminalSessionIsRecognized(): void
    {
        putenv('WT_SESSION=6f2f2c0b-c0de-4b62-a7f9-0c997b5d1c0f');

        $d = (new Capabilities())->detectFromEnv();

        self::assertSame('TrueColor', $d['colorProfile'], 'WT_SESSION advertises a truecolor host to the color side');
        self::assertSame('halfblock', $d['protocol'], 'WT itself claims no graphics protocol in the chain table');
    }

    public function testEnvSnapshotSeesTmuxWithoutQuerying(): void
    {
        putenv('TMUX=/tmp/tmux-1000/default,123,0');
        putenv('TERM=screen');

        $d = (new Capabilities())->detectFromEnv();

        self::assertTrue($d['tmux']);
        self::assertSame('halfblock', $d['protocol'], 'tmux alone advertises no graphics protocol');
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function controlledKeyAndValueProvider(): array
    {
        $cases = [];
        foreach (TermDb::ENV_KEYS as $key) {
            // A set-but-empty advertisement and a present one, each on a bare
            // environment — the two states the old getenv()!==false mirror
            // conflated.
            $cases[$key . ' advertised'] = [$key, '1'];
            $cases[$key . ' empty'] = [$key, ''];
        }

        return $cases;
    }

    /**
     * [shell-003] Guard against Capabilities re-growing a private inference
     * mirror: for every key the public table reads — present and empty — the
     * snapshot must agree key-for-key with what {@see TermDb::matchChain()}
     * concludes from the same single-key environment, derived here through
     * the public API alone.
     */
    #[DataProvider('controlledKeyAndValueProvider')]
    public function testSnapshotEqualsPublicChainDerivationPerKey(string $key, string $value): void
    {
        putenv($key . '=' . $value); // '' leaves the key set-but-empty on purpose

        $d = (new Capabilities())->detectFromEnv();

        $info = TermDb::matchChain([$key => $value]);
        $kitty = $info->supports(TermInfo::PROTOCOL_KITTY);
        $iterm2 = !$kitty && $info->supports(TermInfo::PROTOCOL_ITERM2);
        $sixel = !$kitty && !$iterm2 && $info->supports(TermInfo::PROTOCOL_SIXEL);

        self::assertSame($kitty ? 'kitty' : ($iterm2 ? 'iterm2' : ($sixel ? 'sixel' : 'halfblock')), $d['protocol']);
        self::assertSame($kitty, $d['kitty']);
        self::assertSame($iterm2, $d['iterm2']);
        self::assertSame($sixel, $d['sixel']);
        self::assertSame($info->passthroughMode() === TermInfo::PASSTHROUGH_TMUX, $d['tmux']);
        self::assertSame($key === 'TERM' ? $value : '', $d['term']);
    }
}
