<?php

declare(strict_types=1);

namespace Phlix\Console\Tests;

use Phlix\Console\Capabilities;
use Phlix\Console\I18n\Lang;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Core\I18n\T;
use SugarCraft\Core\Util\Width;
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
     * [shell-041] A tmux 3.4 pane's native-sixel claim describes the OUTER
     * terminal — tmux forwards the sequences only with allow-passthrough on,
     * which nothing here verified. The report must say so on every claimed
     * graphics answer, and the half-block fallback (plain text to tmux) must
     * stay unqualified.
     */
    public function testTmuxQualifiesGraphicsClaimsInReport(): void
    {
        putenv('TMUX=/tmp/tmux-1000/default,123,0');
        putenv('TERM_PROGRAM=tmux');
        putenv('TERM_PROGRAM_VERSION=3.4');

        $report = (new Capabilities())->report();

        self::assertStringContainsString('Inside tmux     : yes', $report);
        self::assertStringContainsString(
            'Render protocol : sixel (reported; tmux passthrough unverified)',
            $report
        );
        self::assertStringContainsString(
            'sixel     : yes (reported; tmux passthrough unverified)',
            $report
        );
        //  Line-end anchored (report lines are "\n"-joined): the bare prefix
        //  form also accepted a qualified 'no (…)' answer and was toothless.
        self::assertStringContainsString("\n    kitty     : no\n", $report, 'a no answer needs no qualification');
        self::assertStringContainsString("\n    iterm2    : no\n", $report);
        //  Sweeps all three graphics 'no' lines in one stroke.
        self::assertStringNotContainsString(': no (', $report, 'qualification must never attach to a no answer');
        self::assertStringContainsString(
            'halfblock : yes',
            $report,
            'the in-cell fallback is tmux-independent and stays plain'
        );
        self::assertStringNotContainsString('halfblock : yes (', $report);
    }

    /**
     * [shell-041] Both-side pin for the Render protocol line's half-block
     * exemption: a tmux pane older than the vendor table's 3.4 sixel row
     * falls through to the half-block protocol — plain text that tmux
     * always forwards — so the line must be present and must stay plain.
     */
    public function testHalfblockRenderProtocolStaysUnqualifiedInTmux(): void
    {
        putenv('TERM_PROGRAM=tmux');
        putenv('TERM_PROGRAM_VERSION=3.3');
        putenv('TERM=xterm');

        $d = (new Capabilities())->detectFromEnv();
        self::assertTrue($d['tmux'], 'TERM_PROGRAM=tmux is recognised without a socket path [shell-042 law]');
        self::assertSame('halfblock', $d['protocol'], 'tmux 3.3 predates the sixel-claiming vendor row');

        $report = (new Capabilities())->report();
        self::assertStringContainsString("\n  Render protocol : halfblock\n", $report);
        self::assertStringNotContainsString('halfblock (reported', $report, 'the fallback needs no qualification');
    }

    /**
     * [shell-041] Control for the arm above: the same native-sixel claim on
     * a bare (non-tmux) terminal is the terminal's own answer and must NOT
     * carry the qualification.
     */
    public function testReportOutsideTmuxCarriesNoQualification(): void
    {
        putenv('TERM=foot-direct');

        $report = (new Capabilities())->report();

        self::assertStringContainsString('Render protocol : sixel', $report);
        self::assertStringContainsString('sixel     : yes', $report);
        self::assertStringNotContainsString('tmux passthrough unverified', $report);
    }

    /**
     * [shell-040] report() echoes TERM verbatim — an escape-sequence-bearing
     * value would otherwise paint arbitrary control content into the doctor
     * surface. The \p{C} machinery keeps the printable residue and drops the
     * control bytes; a wholly non-printable value is labelled, never echoed.
     */
    public function testTermValueIsSanitizedInReport(): void
    {
        putenv("TERM=\x1b[31mscreen-\x07xterm");

        $report = (new Capabilities())->report();

        self::assertStringNotContainsString("\x1b", $report, 'ESC must never reach the output');
        self::assertStringNotContainsString("\x07", $report, 'BEL must never reach the output');
        self::assertStringContainsString('TERM            : [31mscreen-xterm', $report);

        putenv("TERM=\x01\x02\x1b");

        $stripped = (new Capabilities())->report();

        self::assertStringContainsString('TERM            : (non-printable)', $stripped);
    }

    /**
     * [shell-040] The shared helper's contract, pinned directly: plain text
     * passes untouched, every C0/C1/DEL (including the UTF-8-encoded C1 form)
     * vanishes, line terminators are flattened at the byte level, and
     * malformed UTF-8 fails CLOSED — the result is always well-formed and
     * control-free, never the original hostile bytes.
     */
    public function testSanitizePrintableMechanism(): void
    {
        self::assertSame('plain value', Capabilities::sanitizePrintable('plain value'));
        self::assertSame('xterm-256color', Capabilities::sanitizePrintable('xterm-256color'));
        self::assertSame('', Capabilities::sanitizePrintable("\x1b\x07\x00\x1f\x7f"));
        self::assertSame('ab', Capabilities::sanitizePrintable("a\r\nb\t\x0b\x0c"));
        self::assertSame('x', Capabilities::sanitizePrintable("x\u{009B}"), 'UTF-8-encoded CSI is \p{C} too');

        $broken = Capabilities::sanitizePrintable("\xff\xfe\x1b");
        self::assertSame(1, preg_match('//u', $broken), 'repair output is well-formed UTF-8');
        self::assertSame(0, preg_match('/\p{C}/u', $broken), 'no control codepoint survives the repair');
        self::assertStringNotContainsString("\xff", $broken, 'the hostile bytes themselves never come back');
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
     * snapshot must agree with what {@see TermDb::matchChain()} concludes from
     * the same single-key environment, read through the public API alone.
     *
     * [S-shell-027] The agreement is stated as the SHAPE the snapshot must
     * have, never as the ordering that produces it. The old body copied
     * detectFromEnv()'s `!$kitty && …` masking chain into the test, so a
     * reordering of the vendor precedence stayed green: a mirror of production
     * cannot convict production of drifting. Which claim wins is pinned by
     * calling production against a hand-written expectation instead —
     * {@see testPrecedenceIsPinnedThroughTheProductionResolver()} — and the
     * one ordering fact provable per key (the lead claim is never masked) is
     * asserted on its own below.
     */
    #[DataProvider('controlledKeyAndValueProvider')]
    public function testSnapshotEqualsPublicChainDerivationPerKey(string $key, string $value): void
    {
        putenv($key . '=' . $value); // '' leaves the key set-but-empty on purpose

        $d = (new Capabilities())->detectFromEnv();

        $info = TermDb::matchChain([$key => $value]);

        // What the table claims, as a SET. The vendor's protocol list is
        // enumerated here and never indexed: taking $claims[0] would be the
        // precedence mirror this body used to be.
        $claims = array_values(array_filter(
            TermInfo::PROTOCOLS,
            static fn (string $protocol): bool => $info->supports($protocol),
        ));

        $flags = array_filter([
            TermInfo::PROTOCOL_KITTY  => $d['kitty'],
            TermInfo::PROTOCOL_ITERM2 => $d['iterm2'],
            TermInfo::PROTOCOL_SIXEL  => $d['sixel'],
        ]);

        self::assertLessThanOrEqual(1, count($flags), 'the graphics flags stay mutually exclusive');
        self::assertSame(
            (string) (array_key_first($flags) ?? 'halfblock'),
            $d['protocol'],
            'the single protocol label must name the one flag the resolver set',
        );
        self::assertSame(
            $claims === [],
            $flags === [],
            'a claim the table carries is never dropped to the fallback, and a fallback is never invented',
        );
        self::assertSame(
            $info->supports(TermInfo::PROTOCOL_KITTY),
            $d['kitty'],
            'the lead claim is never masked — the only per-key guard on Kitty holding first place',
        );
        self::assertSame($info->passthroughMode() === TermInfo::PASSTHROUGH_TMUX, $d['tmux']);
        self::assertSame($key === 'TERM' ? $value : '', $d['term']);
    }

    /**
     * The environments whose chain carries MORE THAN ONE protocol claim — the
     * only ones where an ordering can actually bite. Hand-derived from the
     * vendor rows: mintty and rio carry [iTerm2, Sixel] on one TERM row, and a
     * kitty TERM inside a tmux ≥ 3.4 pane merges the TERM row's [Kitty] with
     * the MUX row's native [Sixel] (matchChain() unions claims across the
     * chain, TermDb::mergeClaims()).
     *
     * Kitty against iTerm2 bites across rows rather than within one: no
     * single row claims both, but detectOfType() unions the claims of EVERY
     * matching row of a type (vendor/sugarcraft/sugar-image/src/TermDb.php:514),
     * so a TERM=xterm-kitty under TERM_PROGRAM=iTerm.app co-matches the Kitty
     * and the iTerm2 rows and the chain carries [Kitty, iTerm2] — the fourth
     * row pins that arm through the production resolver.
     *
     * @return array<string, array{array<string,string>, string}>
     */
    public static function overlappingClaimEnvProvider(): array
    {
        return [
            // tuples are (env, expected winner)
            'mintty claims iterm2 + sixel' => [['TERM' => 'mintty'], 'iterm2'],
            'rio claims iterm2 + sixel' => [['TERM_PROGRAM' => 'rio'], 'iterm2'],
            'kitty inside tmux 3.4 claims kitty + sixel' => [[
                'TERM' => 'xterm-kitty',
                'TERM_PROGRAM' => 'tmux',
                'TERM_PROGRAM_VERSION' => '3.4',
                'TMUX' => '/tmp/tmux-1000/default,123,0',
            ], 'kitty'],
            'kitty TERM under iTerm.app claims kitty + iterm2' => [[
                'TERM' => 'xterm-kitty',
                'TERM_PROGRAM' => 'iTerm.app',
            ], 'kitty'],
        ];
    }

    /**
     * [S-shell-027] The precedence, pinned by calling the production resolver
     * and comparing against a literal: swap two arms of the Kitty → iTerm2 →
     * Sixel chain in Capabilities::detectFromEnv() and the row that stops
     * winning goes red here, not silently in the doctor output.
     *
     * @param array<string,string> $env
     */
    #[DataProvider('overlappingClaimEnvProvider')]
    public function testPrecedenceIsPinnedThroughTheProductionResolver(array $env, string $winner): void
    {
        foreach ($env as $name => $value) {
            putenv($name . '=' . $value);
        }

        $info = TermDb::matchChain($env);
        self::assertGreaterThan(
            1,
            count(array_filter(TermInfo::PROTOCOLS, static fn (string $protocol): bool => $info->supports($protocol))),
            'the staged chain must carry more than one claim, or this row pins no ordering',
        );

        $d = (new Capabilities())->detectFromEnv();

        self::assertSame($winner, $d['protocol'], 'the winner is production\'s to choose; this row is the pin');
    }

    /**
     * [S-shell-015] The two closing sentences under the capability table are
     * prose a member reads by default, so they left the diagnostic-surface
     * exemption [S-shell-21] and ride the catalog whole-sentence. The en
     * control pins the rotation byte-for-byte: the wrapped catalog value
     * renders exactly the five-line block the hand-set English carried
     * before routing (T::reset() lands on the default 'en' locale).
     */
    public function testClosingSentencesRenderTheHandsetEnglishLayout(): void
    {
        T::reset();
        Lang::t('doctor.survey_only'); // registers the real catalog directory

        $report = (new Capabilities())->report();

        self::assertStringContainsString(
            "  Capability survey only — `phlix run`/`phlix poster` render with\n"
            . "  the universal half-block cell mode unless you pass --mode.\n"
            . "  Pass --probe to run the live terminal query (it writes escape\n"
            . "  sequences to this terminal; env-only inference misdetects inside\n"
            . "  tmux and on generic terminals).",
            $report
        );
    }

    /**
     * [S-shell-015] Every shipped non-en locale renders the closing sentences
     * from its own catalog: the expectation is derived from the catalog file
     * itself through the same whole-sentence wrap law the report applies, and
     * the baked-in English must be gone — a report still carrying its own
     * strings would fail both arms here, in every locale at once.
     */
    public function testClosingSentencesRotateThroughEveryShippedLocale(): void
    {
        foreach (['es', 'fr', 'de', 'it', 'pt-br', 'ja'] as $locale) {
            /** @var array<string,string> $catalog */
            $catalog = require __DIR__ . '/../resources/lang/' . $locale . '.php';

            T::reset();
            T::setLocale($locale);

            $report = (new Capabilities())->report();

            $survey = '  ' . str_replace("\n", "\n  ", Width::wrap($catalog['doctor.survey_only'], 64));
            $probe = '  ' . str_replace("\n", "\n  ", Width::wrap($catalog['doctor.probe_hint'], 64));

            self::assertStringContainsString(
                $survey . "\n" . $probe,
                $report,
                "$locale: closing sentences did not resolve through the catalog"
            );
            self::assertStringNotContainsString(
                'Capability survey only',
                $report,
                "$locale: the report still carries baked-in English"
            );
        }

        T::reset();
    }
}
