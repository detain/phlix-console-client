<?php

/**
 * [phlix-console-screens-054, S-screens-20] — the glyph arm next to the
 * colour arm: one ASCII fallback source table (Theme::GLYPH_FALLBACKS), a
 * positive-evidence locale verdict (LC_ALL -> LC_CTYPE -> LANG; 'C'/'POSIX'
 * or an explicitly named non-UTF-8 codeset suppress, absence and bare
 * language tags keep Unicode — the 043 colour symmetry), and the single
 * consumption point in the hint composer (Chrome::frame / fitHint's elision
 * gap). Screens keep their Unicode HINT constants byte-ident for the docs
 * census; only the composed hint falls back.
 *
 * Like ThemeColorSuppressionTest, this file owns its environment: every
 * glyph-relevant variable is cleared in setUp and restored verbatim in
 * tearDown, Theme::resetGlyphs() drops the cached verdict whenever the map
 * moves, and the composer arms pin their locale with the PHX_GLYPHS knob so
 * the assertions are hermetic on any runner's ambient LANG.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Ui;

use Phlix\Console\Ui\Chrome;
use Phlix\Console\Ui\Help;
use Phlix\Console\Ui\Theme;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Core\Util\Width;

final class ThemeGlyphFallbackTest extends TestCase
{
    /** The four literals finding 054 names, plus the restart arrow. */
    private const FINDING_VOCABULARY = ['⏎', '↺', '░', '♥', '▶'];

    /**
     * Every variable the glyph ladder (or the PHX_GLYPHS knob) consults —
     * the hermetic set this file owns.
     */
    private const GLYPH_VARS = ['LC_ALL', 'LC_CTYPE', 'LANG', 'PHX_GLYPHS'];

    /** @var array<string, string|false> */
    private array $savedEnv = [];

    protected function setUp(): void
    {
        foreach (self::GLYPH_VARS as $variable) {
            $this->setEnv($variable, null);
        }

        Theme::resetGlyphs();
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
        Theme::resetGlyphs();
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

        // The cached verdict must never serve a stale environment.
        Theme::resetGlyphs();
    }

    // ---- the source table itself -----------------------------------------

    public function testTheTableCoversTheFindingsFullVocabulary(): void
    {
        foreach (self::FINDING_VOCABULARY as $glyph) {
            self::assertArrayHasKey($glyph, Theme::GLYPH_FALLBACKS, "fallback for {$glyph}");
        }

        // The census also found the navigation arrows, the middle dot, the
        // en dash and the ellipsis (Chrome's own elision marker) in hint
        // text; the table covers them too. The multiplication sign joined
        // at [review console-shell-035]: Chrome's collapsed too-small size
        // notice spells it, and the one line a shrunken terminal is
        // guaranteed to read is chrome vocabulary like any other.
        foreach (['↑', '↓', '←', '→', '·', '–', '…', '×'] as $glyph) {
            self::assertArrayHasKey($glyph, Theme::GLYPH_FALLBACKS, "fallback for {$glyph}");
        }

        // Absolute census of the table (measure-from-red law: rotate ONLY
        // from a measured change to this vocabulary, never silently).
        // 13 since phlix-console-screens-069 keyed both Enter marks: the
        // swept hint-bar glyph U+21B5 and the legacy U+23CE the catalogs
        // and widgets still carry. 14 since S-shell-036 keyed the size
        // notice's U+00D7.
        self::assertCount(14, Theme::GLYPH_FALLBACKS);
    }

    public function testEverySubstituteIsPurePrintableAscii(): void
    {
        foreach (Theme::GLYPH_FALLBACKS as $glyph => $ascii) {
            self::assertSame(
                1,
                preg_match('/[\x80-\xFF]/', $glyph),
                "the key for '{$ascii}' must itself be a non-ASCII glyph"
                . ' (the table is the fallback HOME, not the fallback)'
            );
            self::assertSame(
                1,
                preg_match('/^[\x20-\x7E]+$/', $ascii),
                "the substitute for the glyph must be non-empty pure ASCII"
            );
            self::assertNotSame($glyph, $ascii);
        }
    }

    /**
     * Executable form of the step's manual grep: the ⏎/↺/░/♥/▶ literals
     * appear nowhere in the two files this step wires — the table spells
     * its keys as \u escapes, the composer spells no glyph at all, and the
     * hint path reaches them only through GLYPH_FALLBACKS.
     */
    public function testTheWiredFilesCarryNoScatteredGlyphLiterals(): void
    {
        foreach (['/../../src/Ui/Theme.php', '/../../src/Ui/Chrome.php'] as $relative) {
            $source = (string) file_get_contents(__DIR__ . $relative);
            foreach (self::FINDING_VOCABULARY as $glyph) {
                self::assertStringNotContainsString($glyph, $source);
            }
        }
    }

    // ---- the verdict: positive evidence only ------------------------------

    /** @return iterable<string, array{string}> */
    public static function nonUnicodeLocales(): iterable
    {
        yield 'C' => ['C'];
        yield 'POSIX' => ['POSIX'];
        yield 'lowercased posix' => ['Posix'];
        yield 'iso-8859-1 codeset' => ['en_US.ISO-8859-1'];
        yield 'iso88591 with modifier' => ['de_DE.iso88591@euro'];
        yield 'euc codeset' => ['ja_JP.eucJP'];
    }

    /** @return iterable<string, array{string}> */
    public static function unicodeLocales(): iterable
    {
        yield 'UTF-8 dashed' => ['en_US.UTF-8'];
        yield 'utf8 glued' => ['en_US.utf8'];
        yield 'C.UTF-8' => ['C.UTF-8'];
        yield 'bare charset' => ['UTF-8'];
        yield 'uppercase charset' => ['en_US.UTF8'];
        yield 'bare language tag (no codeset claim)' => ['de_DE'];
        yield 'bare language' => ['en'];
        yield 'modifier only' => ['en_US.UTF-8@euro'];
    }

    #[DataProvider('nonUnicodeLocales')]
    public function testPositiveNonUnicodeEvidenceSuppresses(string $locale): void
    {
        $this->setEnv('LANG', $locale);
        self::assertTrue(Theme::glyphsSuppressed(), "LANG={$locale}");
    }

    #[DataProvider('unicodeLocales')]
    public function testUnicodeClaimsKeepTheGlyphs(string $locale): void
    {
        $this->setEnv('LANG', $locale);
        self::assertFalse(Theme::glyphsSuppressed(), "LANG={$locale}");
    }

    public function testSilenceKeepsTheGlyphsLikeTheColourArmDoes(): void
    {
        // 043 symmetry: absence of information is never a suppression
        // signal — an ASCII-by-default verdict would rewrite the chrome of
        // every UTF-8 terminal whose login never exported a locale.
        self::assertFalse(Theme::glyphsSuppressed());
    }

    public function testTheChainIsPosixPrecedenceNotAUnion(): void
    {
        $this->setEnv('LC_ALL', 'C');
        $this->setEnv('LANG', 'en_US.UTF-8');
        self::assertTrue(Theme::glyphsSuppressed(), 'LC_ALL=C wins over a UTF-8 LANG');

        $this->setEnv('LC_ALL', '');
        self::assertFalse(Theme::glyphsSuppressed(), 'an empty LC_ALL means unset — LANG decides');

        $this->setEnv('LC_CTYPE', 'C');
        self::assertTrue(Theme::glyphsSuppressed(), 'LC_CTYPE outranks LANG (charset chain)');

        $this->setEnv('LC_CTYPE', 'C.UTF-8');
        self::assertFalse(Theme::glyphsSuppressed(), 'C.UTF-8 is a UTF-8 locale, not the C locale');
    }

    public function testTheOwnerKnobOverridesTheChain(): void
    {
        $this->setEnv('LANG', 'en_US.UTF-8');
        $this->setEnv('PHX_GLYPHS', 'ascii');
        self::assertTrue(Theme::glyphsSuppressed(), 'PHX_GLYPHS=ascii forces the fallbacks');

        $this->setEnv('PHX_GLYPHS', 'unicode');
        $this->setEnv('LANG', 'C');
        self::assertFalse(Theme::glyphsSuppressed(), 'PHX_GLYPHS=unicode pins the full glyphs');

        $this->setEnv('PHX_GLYPHS', 'anything-else');
        self::assertTrue(Theme::glyphsSuppressed(), 'an unknown knob value is ignored — the chain decides');
    }

    public function testTheVerdictIsCachedUntilTheSeamDropsIt(): void
    {
        $this->setEnv('LANG', 'C');
        self::assertTrue(Theme::glyphsSuppressed(), 'first read caches');

        // Change the environment WITHOUT the setEnv seam's cache drop —
        // savedEnv already carries LANG's pristine value from setUp, so
        // tearDown still restores the runner's real locale.
        putenv('LANG=en_US.UTF-8');
        self::assertTrue(Theme::glyphsSuppressed(), 'the cached verdict is served without re-reading');

        Theme::resetGlyphs();
        self::assertFalse(Theme::glyphsSuppressed(), 'the seam re-reads');
    }

    // ---- the substitution itself -------------------------------------------

    public function testGlyphTextIsIdentityWhileUnicodeIsAvailable(): void
    {
        $this->setEnv('LANG', 'en_US.UTF-8');
        $hint = '↵  open      ♥  favorite';
        self::assertSame($hint, Theme::glyphText($hint));
        self::assertSame('', Theme::glyphText(''));
    }

    #[DataProvider('glyphFallbackPairs')]
    public function testEachMappedGlyphFallsBackToItsAsciiForm(string $glyph, string $ascii): void
    {
        $this->setEnv('PHX_GLYPHS', 'ascii');
        self::assertSame($ascii, Theme::glyphText($glyph));
        self::assertSame($ascii . $ascii, Theme::glyphText($glyph . $glyph), 'runs of the glyph substitute wholly');
    }

    /** @return iterable<string, array{string, string}> */
    public static function glyphFallbackPairs(): iterable
    {
        foreach (Theme::GLYPH_FALLBACKS as $glyph => $ascii) {
            yield bin2hex($glyph) => [$glyph, $ascii];
        }
    }

    public function testARealHintBarLandsFullyAsciiUnderSuppression(): void
    {
        $this->setEnv('PHX_GLYPHS', 'ascii');

        // The Collections/Playlists house bar verbatim (the S-screens-21b
        // era spelling, Enter mark swept to ↵ at phlix-console-screens-069):
        // every glyph falls back, every ASCII token survives.
        self::assertSame(
            'q/Esc  back      ^v  navigate      Enter  open      d  delete      n  new',
            Theme::glyphText('q/Esc  back      ↑↓  navigate      ↵  open      d  delete      n  new')
        );
        self::assertSame(
            0,
            preg_match('/[\x80-\xFF]/', Theme::glyphText(Help::bar([
                ['key' => '↵', 'label' => 'open'],
                ['key' => 'q/Esc', 'label' => 'back'],
            ]))),
            'a composer-built bar leaves no non-ASCII byte under suppression'
        );
    }

    // ---- the composer consumption (Chrome) ---------------------------------

    public function testFrameMapsTheHintAtCompositionOnly(): void
    {
        $this->setEnv('PHX_GLYPHS', 'ascii');

        $hint = Help::bar([
            ['key' => '↵', 'label' => 'open'],
            ['key' => 'Esc', 'label' => 'back'],
        ]);
        $frame = Chrome::frame('Movies', 'body', $hint, 80, 20);

        self::assertStringContainsString('Enter  open', $frame, 'the status line carries the ASCII form');
        self::assertStringNotContainsString('↵', $frame, 'no raw hint glyph reaches an ASCII terminal');
    }

    public function testFrameIsByteIdenticalOnUnicodeTerminals(): void
    {
        $this->setEnv('PHX_GLYPHS', 'unicode');

        $hint = '↵  open      ♥  favorite      q/Esc  back';
        $frame = Chrome::frame('Movies', 'body', $hint, 80, 20);

        self::assertStringContainsString($hint, $frame, 'the arm is pure identity when Unicode is available');
    }

    public function testTheCollapsedSizeNoticePrintsItsDigitsInAsciiUnderSuppression(): void
    {
        // [review console-shell-035] the too-small notice is the ONE line a
        // shrunken terminal is guaranteed to read, and both its arms spell
        // the size with U+00D7 — on a plain ANSI terminal the multiplication
        // sign garbles exactly where the geometry fact must be legible. The
        // notice falls back through the table like the hint does: identity
        // on a Unicode locale, 'x' on a plain one.
        $this->setEnv('PHX_GLYPHS', 'ascii');

        $out = Chrome::frame('Movies', 'body', 'hint', 12, 4);

        self::assertStringContainsString('12x4<20x9', $out, 'the degrade frame prints COLSxROWS');
        self::assertStringNotContainsString('×', $out, 'no raw U+00D7 reaches a no-Unicode terminal');

        $this->setEnv('PHX_GLYPHS', 'unicode');
        $out = Chrome::frame('Movies', 'body', 'hint', 12, 4);

        self::assertStringContainsString('12×4<20×9', $out, 'a Unicode frame keeps the real sign byte-exact');
    }

    public function testTheSentenceArmOfTheNoticeFallsBackToo(): void
    {
        // Wider sub-floor frames keep the catalog sentence, which spells
        // × inside the interpolation — the choke point in tooSmallNotice
        // maps it after interpolation, so the same table covers both arms.
        $this->setEnv('PHX_GLYPHS', 'ascii');

        $out = Chrome::frame('Movies', 'body', 'hint', 40, 6);

        self::assertStringNotContainsString('×', $out, 'the interpolated sentence loses U+00D7 as well');
        self::assertStringContainsString('40x6', $out, 'the digits survive the substitution');
    }

    public function testFitHintByteIdentityContractIsUntouched(): void
    {
        // Substitution is the COMPOSER's job (frame maps before fitting);
        // fitHint must keep its own law: a hint that already fits returns
        // byte-identical, EVEN when the map would change it.
        $this->setEnv('PHX_GLYPHS', 'ascii');
        $hint = '↵  open';
        self::assertSame($hint, Chrome::fitHint($hint, 80));

        $this->setEnv('PHX_GLYPHS', 'unicode');
        self::assertSame($hint, Chrome::fitHint($hint, 80));
    }

    public function testTheElisionMarkerFollowsTheMap(): void
    {
        $this->setEnv('PHX_GLYPHS', 'ascii');

        $long = 'type to search      ↑↓←→  move      ↵  open      Esc  back';
        $fitted = Chrome::fitHint($long, 40);

        self::assertStringNotContainsString('…', $fitted, 'the omission signal itself is ASCII here');
        self::assertStringContainsString(' ... ', $fitted, 'the gap keeps its spaces');
        self::assertLessThanOrEqual(38, Width::string($fitted), 'the budget is measured from the joined string');
    }

    public function testAnAsciiWidenedHintStillRespectsTheSafetyKeyLaw(): void
    {
        // The M-CONSOLE-45 reason the map must run BEFORE the fit in
        // frame(): '↵  open' widens to 'Enter  open' — fitting first would
        // clip cells that no longer exist. The composed frame must keep the
        // tail key and stay inside the leaf.
        $this->setEnv('PHX_GLYPHS', 'ascii');

        $frame = Chrome::frame('Movies', 'body', '↵  open      ↑↓  navigate      Esc  back', 30, 20);

        self::assertStringContainsString('Esc  back', $frame, 'the tail safety key survives the widened fit');

        foreach (explode("\n", $frame) as $line) {
            if (str_contains($line, 'Esc  back')) {
                self::assertLessThanOrEqual(30, Width::string($line), 'the status line never exceeds the frame');
            }
        }
    }

    public function testTheAsciiFormsAreLocaleNeutralByConstruction(): void
    {
        // Nothing here consults Lang::t — the fallback strings are table
        // data, so every catalog keeps rendering its own prose (pin the
        // one constant the map's Enter fallback mirrors, so a Help::ENTER
        // rename cannot silently desync the ASCII spelling from the glyph
        // it substitutes).
        self::assertSame('↵', Help::ENTER);
        self::assertSame('Enter', Theme::GLYPH_FALLBACKS[Help::ENTER]);
    }
}
