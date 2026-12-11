<?php

/**
 * M-CONSOLE-04 (review console__a11y item 5) + [S-shell-09] + [PLATE row 11] —
 * the colour verdict is the vendor sugar-colorprofile DetectionChain run ONCE
 * and cached in Theme::detection(): NO_COLOR, CLICOLOR, CLICOLOR_FORCE and
 * FORCE_COLOR ride the canonical ladder, TERM=dumb stays suppression at the
 * chain's own step 5, and — since the vendor CP-10 floor adopted with this
 * lane's sugarcraft refresh — an uninformative TERM name (unset, empty,
 * 'unknown', or any unfamiliar family) answers the colorless rung from the
 * ladder itself: the console keeps NO add-on. The run-gate stays a separate
 * law (Theme::basicTerminal refuses only the NAMED-basic 'dumb'/'unknown'):
 * a colorless-but-decorated stream still boots.
 *
 * PHX_TERMINAL overrides TERM for the whole detection (colour + run-gate arm)
 * and Theme::forceColor() pins chain step 1 — both are asserted here because
 * both flow through the single cached verdict.
 *
 * The tests manipulate the process environment with putenv — the house env
 * doctrine's one true read — and clear every ladder-relevant variable in
 * setUp so ambient COLORTERM/FORCE_COLOR (a developer tmux session must not
 * decide an assertion) can never bleed in; Theme::resetDetection() drops the cached
 * verdict whenever the map moves, and tearDown restores both env and cache.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Ui;

use Phlix\Console\Ui\Theme;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ThemeColorSuppressionTest extends TestCase
{
    /**
     * Every variable the chain ladder (or the console's PHX_TERMINAL knob)
     * consults — the hermetic set this file owns.
     */
    private const LADDER_VARS = [
        'CLICOLOR_FORCE',
        'FORCE_COLOR',
        'NO_COLOR',
        'CLICOLOR',
        'TERM',
        'COLORTERM',
        'TERM_PROGRAM',
        'WT_SESSION',
        'GOOGLE_CLOUD_SHELL',
        'TMUX',
        'STY',
        'PHX_TERMINAL',
    ];

    /** @var array<string, string|false> */
    private array $savedEnv = [];

    protected function setUp(): void
    {
        foreach (self::LADDER_VARS as $variable) {
            $this->setEnv($variable, null);
        }

        Theme::resetDetection();
    }

    protected function tearDown(): void
    {
        foreach ($this->savedEnv as $variable => $value) {
            if ($value === false) {
                putenv($variable);
            } else {
                putenv("{$variable}={$value}");
            }
        }

        $this->savedEnv = [];
        Theme::resetDetection();
    }

    private function setEnv(string $variable, ?string $value): void
    {
        if (!array_key_exists($variable, $this->savedEnv)) {
            $this->savedEnv[$variable] = getenv($variable);
        }

        if ($value === null) {
            putenv($variable);
        } else {
            putenv("{$variable}={$value}");
        }

        // The cached chain verdict must never serve a stale environment.
        Theme::resetDetection();
    }

    /** @return iterable<string,array{Theme}> */
    public static function colouredThemeProvider(): iterable
    {
        yield 'daylight' => [Theme::daylight()];
        yield 'midnight' => [Theme::midnight()];
    }

    // ---- clean environment: colour is emitted (positive control) ------

    #[DataProvider('colouredThemeProvider')]
    public function testWithoutSuppressionTheEmittersCarryColour(Theme $theme): void
    {
        $this->setEnv('TERM', 'xterm-256color');

        self::assertFalse(Theme::colorSuppressed());
        self::assertNotNull($theme->brandStyle()->getForeground(), 'brand keeps its accent');
        self::assertNotNull($theme->statusStyle()->getForeground(), 'status keeps its muted');
        self::assertNotNull($theme->widgetStyle(Theme::ROLE_STAR)->getForeground(), 'stars keep their gold');
        self::assertNotNull($theme->avatarStyle(0)->getBackground(), 'avatars keep their field');
    }

    // ---- NO_COLOR: presence disables (chain step 3) --------------------

    #[DataProvider('colouredThemeProvider')]
    public function testNoColorRendersChromeAsThePlainIdentity(Theme $theme): void
    {
        $this->setEnv('NO_COLOR', '1');
        $this->setEnv('TERM', 'xterm-256color');

        self::assertTrue(Theme::colorSuppressed());
        self::assertSame(' Phlix ', $theme->brandStyle()->render(' Phlix '), 'brand: zero SGR');
        self::assertSame(' a hint', $theme->statusStyle()->render(' a hint'), 'status: zero SGR');
    }

    #[DataProvider('colouredThemeProvider')]
    public function testNoColorKeepsWidgetAttributesAndDropsColours(Theme $theme): void
    {
        $this->setEnv('NO_COLOR', '1');
        $this->setEnv('TERM', 'xterm-256color');

        $star = $theme->widgetStyle(Theme::ROLE_STAR);
        self::assertTrue($star->isBold(), 'emphasis survives suppression');
        self::assertNull($star->getForeground(), 'gold drops out');

        $cursor = $theme->widgetStyle(Theme::ROLE_TITLE, reversed: true);
        self::assertTrue($cursor->isReverse(), 'selection stays visible without colour');

        $avatar = $theme->avatarStyle(2);
        self::assertTrue($avatar->isFaint(), 'the dimmed-initials attribute survives');
        self::assertNull($avatar->getBackground(), 'the coloured field drops out');
    }

    public function testAnyNonEmptyNoColorValueDisablesIncludingZero(): void
    {
        $this->setEnv('NO_COLOR', '0');
        $this->setEnv('TERM', 'xterm-256color');

        self::assertTrue(
            Theme::colorSuppressed(),
            'no-color.org: the VALUE is irrelevant — a literal "0" still disables'
        );
    }

    public function testEmptyNoColorValueDoesNotDisable(): void
    {
        $this->setEnv('NO_COLOR', '');
        $this->setEnv('TERM', 'xterm-256color');

        self::assertFalse(
            Theme::colorSuppressed(),
            'an empty NO_COLOR is the spec\'s explicit no-op'
        );
    }

    public function testNoColorSuppressesEvenWithNoTermAtAll(): void
    {
        // [S-shell-09] step 3 outranks the 043 unset-TERM degrade: the
        // explicit no-colour request is honoured whatever TERM (not) says.
        $this->setEnv('NO_COLOR', '1');

        self::assertTrue(Theme::colorSuppressed());
        self::assertSame('env:NO_COLOR', Theme::colorSuppressionReason());
    }

    // ---- the CLICOLOR family the chain gains (finding 025) -------------

    public function testClicolorZeroSuppressesColour(): void
    {
        $this->setEnv('CLICOLOR', '0');
        $this->setEnv('TERM', 'xterm-256color');

        self::assertTrue(Theme::colorSuppressed(), 'CLICOLOR=0 is the BSD "no colour please"');
        self::assertSame('env:CLICOLOR=0', Theme::colorSuppressionReason());
    }

    public function testClicolorForceBeatsNoColorAndDumb(): void
    {
        // Chain step 1 overrides everything: "always NoTTY unless
        // CLICOLOR_FORCE=1" is the documented upstream rule.
        $this->setEnv('CLICOLOR_FORCE', '1');
        $this->setEnv('NO_COLOR', '1');
        $this->setEnv('TERM', 'dumb');

        self::assertFalse(Theme::colorSuppressed());
        self::assertSame('env:CLICOLOR_FORCE', Theme::detection()->source());
    }

    public function testForceColorNumericLevelsMapViaTheChain(): void
    {
        $this->setEnv('TERM', 'xterm-256color');

        $this->setEnv('FORCE_COLOR', '2');
        self::assertFalse(Theme::colorSuppressed(), 'FORCE_COLOR=2 → ansi256, colour keeps');

        $this->setEnv('FORCE_COLOR', '0');
        self::assertTrue(Theme::colorSuppressed(), 'FORCE_COLOR=0 is the pipenv "colour off"');
        self::assertSame('env:FORCE_COLOR', Theme::colorSuppressionReason());
    }

    // ---- TERM=dumb: the classic line-mode terminal (chain step 5) -----

    public function testDumbTermSuppressesColour(): void
    {
        $this->setEnv('TERM', 'dumb');

        self::assertTrue(Theme::colorSuppressed());
        self::assertTrue(Theme::basicTerminal(), 'dumb still cannot address a screen');

        $theme = Theme::midnight();
        self::assertNull($theme->brandStyle()->getForeground());
        self::assertNull($theme->widgetStyle(Theme::ROLE_DANGER)->getForeground());
    }

    public function testDumbTermStaysSuppressedAgainstAmbientTruecolorClaims(): void
    {
        // Step 5 is checked BEFORE COLORTERM by the vendor ladder — a dumb
        // terminal outranks a smuggled 24-bit advertisement.
        $this->setEnv('TERM', 'dumb');
        $this->setEnv('COLORTERM', 'truecolor');

        self::assertTrue(Theme::colorSuppressed());
        self::assertSame('env:TERM=dumb', Theme::colorSuppressionReason());
    }

    // ---- uninformative TERM → the vendor CP-10 colorless floor ----------
    //
    // CP-10 (sugar-colorprofile-101) moved the ladder's step-14 default from
    // ansi to ascii: an unfamiliar family no longer over-detects 16-color
    // support. This retired BOTH console-era positions at once — the pre-043
    // "assume basic" suppression AND the S-shell-09 "safe ANSI fallback keeps
    // colour" degrade: the chain now answers colorless for unset/empty/'x'
    // names, while the run-gate (Theme::basicTerminal, keyed on the NAMED
    // basic terms) keeps them bootable — colorless-but-decorated is not
    // escape garbage.

    public function testUnsetTermFloorsColorlessButStaysBootable(): void
    {
        // setUp already cleared TERM — the hermetic unset arm.
        self::assertTrue(
            Theme::colorSuppressed(),
            'TERM unset rides the CP-10 colorless floor (source fallback:default)'
        );
        self::assertSame('fallback:default', Theme::colorSuppressionReason());
        self::assertFalse(Theme::basicTerminal(), 'unset TERM still does not refuse `phlix run`');
        self::assertNull(Theme::midnight()->brandStyle()->getForeground(), 'the floor drops colour');
    }

    public function testEmptyTermFloorsColorlessButStaysBootable(): void
    {
        $this->setEnv('TERM', '');

        self::assertTrue(Theme::colorSuppressed(), 'TERM= rides the same colorless floor');
        self::assertSame('fallback:default', Theme::colorSuppressionReason());
        self::assertFalse(Theme::basicTerminal());
    }

    public function testUnknownTermSuppressesColourOnTheChainItself(): void
    {
        $this->setEnv('TERM', 'unknown');

        self::assertTrue(
            Theme::colorSuppressed(),
            "ncurses' own fallback name is floored by the chain (the console add-on is retired)"
        );
        self::assertTrue(Theme::basicTerminal(), "'unknown' still cannot address a screen");
        self::assertSame('fallback:default', Theme::colorSuppressionReason());
    }

    public function testOrdinaryTermsDoNotTriggerTheDumbArm(): void
    {
        // Only the CP-10 KNOWN families stay colour-bearing on their bare
        // name; anything else rides the floor leg tested just above.
        foreach (['xterm-256color', 'screen-256color', 'vt220'] as $term) {
            $this->setEnv('TERM', $term);
            self::assertFalse(Theme::colorSuppressed(), "TERM={$term} must keep colour");
            self::assertFalse(Theme::basicTerminal(), "TERM={$term} may address a screen");
        }
    }

    public function testUnfamiliarTermNamesFloorColorlessWithoutRefusingTheRun(): void
    {
        foreach (['alacritty', 'dumb-ish'] as $term) {
            $this->setEnv('TERM', $term);
            self::assertTrue(Theme::colorSuppressed(), "TERM={$term} is outside the known families — colorless floor");
            self::assertSame('fallback:default', Theme::colorSuppressionReason(), "TERM={$term} floors, it is not suppressed by a named leg");
            self::assertFalse(Theme::basicTerminal(), "TERM={$term} may still address a screen (decorated output survives)");
        }
    }

    // ---- PHX_TERMINAL: the console override knob (finding 043) ---------

    public function testPhxTerminalOverridesADumbTermForBothArms(): void
    {
        $this->setEnv('TERM', 'dumb');
        $this->setEnv('PHX_TERMINAL', 'xterm-256color');

        self::assertFalse(Theme::colorSuppressed(), 'the override rehabilitates colour');
        self::assertFalse(Theme::basicTerminal(), 'and lifts the run refusal — one shared verdict');
        self::assertSame('xterm-256color', Theme::detection()->term());
    }

    public function testPhxTerminalCanImposeBasicityOnACapableTerm(): void
    {
        $this->setEnv('TERM', 'xterm-256color');
        $this->setEnv('PHX_TERMINAL', 'dumb');

        self::assertTrue(Theme::colorSuppressed());
        self::assertTrue(Theme::basicTerminal());
        self::assertSame('env:TERM=dumb', Theme::colorSuppressionReason());
    }

    // ---- Theme::forceColor: the --force-color in-process seam ----------

    public function testForceColorSeamPinsChainStepOne(): void
    {
        $this->setEnv('NO_COLOR', '1');
        $this->setEnv('TERM', 'dumb');

        self::assertTrue(Theme::colorSuppressed());

        Theme::forceColor();
        self::assertFalse(Theme::colorSuppressed(), '--force-color outranks the ladder');
        self::assertSame('env:CLICOLOR_FORCE', Theme::detection()->source());
    }

    public function testForceColorDoesNotMutateTheRealEnvironment(): void
    {
        // Subprocesses must inherit the honest picture: the seam is a map
        // injection into the cached detection, never a putenv.
        Theme::forceColor();

        self::assertFalse(getenv('CLICOLOR_FORCE'), 'the flag lives in Theme, not in env');
    }

    // ---- detection is cached once (finding 025) -------------------------

    public function testDetectionIsResolvedOnceAndShared(): void
    {
        $this->setEnv('TERM', 'xterm-256color');

        $first = Theme::detection();
        putenv('TERM=dumb'); // deliberately bypassing setEnv: no reset
        self::assertSame($first, Theme::detection(), 'one verdict per process until resetDetection');

        Theme::resetDetection();
        self::assertNotSame($first, Theme::detection(), 'resetDetection re-resolves from the moved env');
    }

    // ---- Nocturne stays the identity under suppression too -------------

    public function testNocturneIsUnaffectedBecauseItNeverCarriedColour(): void
    {
        $this->setEnv('NO_COLOR', '1');

        self::assertSame(' Phlix ', Theme::nocturne()->brandStyle()->render(' Phlix '));
    }
}
