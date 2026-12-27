<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Ui;

use PHPUnit\Framework\TestCase;
use Phlix\Console\Ui\Help;
use SugarCraft\Style\Bar\HelpBar;

/**
 * Pins for the single hint-bar composer [S-screens-21]: house-format
 * rendering through the vendored HelpBar donor and the generalized
 * segment-composition contract absorbed from BrowseScreen::hintSegments().
 */
final class HelpTest extends TestCase
{
    public function testBarRendersThroughTheVendorHelpBarInHouseFormat(): void
    {
        $bar = Help::bar([
            ['key' => 'q/Esc', 'label' => 'back'],
            ['key' => '↑↓', 'label' => 'navigate'],
        ]);

        self::assertSame('q/Esc  back      ↑↓  navigate', $bar);
    }

    public function testBarEquatesTheDonorDirectlyForTheCanonicalCancelSpelling(): void
    {
        // The composer must stay a faithful HelpBar specialization, not a
        // parallel implementation [phlix-console-screens-013].
        $donor = (new HelpBar([['key' => 'Esc', 'label' => 'cancel']], Help::KEY_GAP, Help::ENTRY_GAP))->render();

        self::assertSame($donor, Help::bar([['key' => 'Esc', 'label' => 'cancel']]));
        self::assertSame('Esc  cancel', $donor);
        self::assertSame(Help::cancel(), $donor);
    }

    public function testGapsMatchTheHouseChromeContract(): void
    {
        // Chrome::fitHint drops hints on whitespace runs; the entry gap is the
        // six-space house separator and the key/label gap two spaces.
        self::assertSame('  ', Help::KEY_GAP);
        self::assertSame('      ', Help::ENTRY_GAP);
    }

    public function testEmptyEntriesRenderEmptyBar(): void
    {
        self::assertSame('', Help::bar([]));
    }

    public function testSegmentsJoinLiveLabelsAndFlagAllLive(): void
    {
        [$allLive, $live] = Help::segments([
            ['a  one', true],
            ['b  two', true],
        ]);

        self::assertTrue($allLive);
        self::assertSame('a  one      b  two', $live);

        [$allLive, $live] = Help::segments([
            ['a  one', true],
            ['b  two', false],
            ['c  three', true],
        ]);

        self::assertFalse($allLive);
        self::assertSame('a  one      c  three', $live);
    }

    public function testSegmentsPreserveOrderAndDropEveryDeadSegment(): void
    {
        [$allLive, $live] = Help::segments([
            ['x  dead', false],
            ['a  first', true],
            ['y  dead', false],
            ['b  second', true],
            ['z  dead', false],
        ]);

        self::assertFalse($allLive);
        self::assertSame('a  first      b  second', $live);
    }

    public function testAllLiveJoinEqualsTheCanonicalBackRow(): void
    {
        [$allLive, $live] = Help::segments([
            [Help::backDual(), true],
            ['↑↓  navigate', true],
            ['↵  open', true],
            ['d  delete', true],
            ['n  new', true],
        ]);

        self::assertTrue($allLive);
        // Byte-identity contract with the Collections/Playlists HINT literals
        // that the docs census parses from source.
        self::assertSame('q/Esc  back      ↑↓  navigate      ↵  open      d  delete      n  new', $live);
    }

    public function testVocabularyAccessorsObeyTheSpellingLaw(): void
    {
        // [S-shell-014] the house vocabulary rode frozen constants until the
        // words moved into the catalogs — the accessors resolve through
        // Lang::t, so en must render byte-identically to the retired
        // constants. Slash order is fixed ('q/Esc'), the colon form is
        // extinct, and the hint Enter glyph is ↵ [phlix-console-screens-036].
        self::assertSame('q/Esc  back', Help::backDual());
        self::assertSame('Esc  back', Help::back());
        self::assertSame('Esc  cancel', Help::cancel());
        self::assertSame('↵', Help::ENTER);
        self::assertSame('r  revoke', Help::revoke());
        self::assertSame('r  refresh', Help::refresh());
        self::assertStringNotContainsString(':', Help::back() . Help::backDual() . Help::cancel() . Help::revoke() . Help::refresh());
    }

    public function testVocabularyWordsFollowTheLocale(): void
    {
        // The point of the catalog routing [S-shell-014]: a non-English
        // locale must see its own affordance words while the key glyphs and
        // the house two-space gap stay put. Expectations are derived from the
        // catalogs themselves, never restated here, so rotating a value in
        // resources/lang rotates this pin.
        foreach (['de', 'ja'] as $locale) {
            $catalog = require \dirname(__DIR__, 2) . '/resources/lang/' . $locale . '.php';
            \Phlix\Console\I18n\Lang::t('help.back'); // registers the real catalog directory
            \SugarCraft\Core\I18n\T::setLocale($locale);

            self::assertSame($catalog['help.back'], Help::back(), "$locale: back word");
            self::assertSame($catalog['help.back_dual'], Help::backDual(), "$locale: dual back word");
            self::assertSame($catalog['help.cancel'], Help::cancel(), "$locale: cancel word");
            self::assertSame($catalog['help.revoke'], Help::revoke(), "$locale: revoke word");
            self::assertSame($catalog['help.retry'], Help::retry(), "$locale: retry word");
            self::assertSame($catalog['help.refresh'], Help::refresh(), "$locale: refresh word");

            // The glyph + two-space house format survives the translation:
            // each segment opens with its key token, untranslated.
            foreach (['help.back' => 'Esc', 'help.back_dual' => 'q/Esc', 'help.cancel' => 'Esc', 'help.revoke' => 'r', 'help.retry' => 'r', 'help.refresh' => 'r'] as $key => $glyph) {
                self::assertStringStartsWith(
                    $glyph . '  ',
                    $catalog[$key],
                    "$locale: $key must open with the bound glyph '$glyph' + two spaces (review #7 law)."
                );
            }

            \SugarCraft\Core\I18n\T::reset();
        }

        \Phlix\Console\I18n\Lang::t('help.back'); // re-arm the default state for later legs
    }

    public function testComposedAdminBarIsByteIdenticalToTheRetiredLiteral(): void
    {
        // [finding console-admin-055] AdminMetricsScreen's hand-spaced HINT
        // literal retired in favour of this composition — the bar's rendered
        // output never rotated with the cure, and [S-shell-014] the constant
        // join became the accessor join without moving a byte in en.
        $composed = Help::refresh() . Help::ENTRY_GAP . Help::backDual();

        self::assertSame('r  refresh      q/Esc  back', $composed);
        self::assertSame(
            Help::bar([
                ['key' => 'r', 'label' => 'refresh'],
                ['key' => 'q/Esc', 'label' => 'back'],
            ]),
            $composed,
            'the accessor join and the composer must agree on one spelling',
        );
    }
}
