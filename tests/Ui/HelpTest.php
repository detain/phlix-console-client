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
        self::assertSame(Help::CANCEL, $donor);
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
            [Help::BACK_DUAL, true],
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

    public function testVocabularyConstantsObeyTheSpellingLaw(): void
    {
        // Slash order is fixed ('q/Esc'), the colon form is extinct, and the
        // hint Enter glyph is ↵ [phlix-console-screens-036].
        self::assertSame('q/Esc  back', Help::BACK_DUAL);
        self::assertSame('Esc  back', Help::BACK);
        self::assertSame('Esc  cancel', Help::CANCEL);
        self::assertSame('↵', Help::ENTER);
        self::assertSame('r  revoke', Help::REVOKE);
        self::assertSame('r  refresh', Help::REFRESH);
        self::assertStringNotContainsString(':', Help::BACK . Help::BACK_DUAL . Help::CANCEL . Help::REVOKE . Help::REFRESH);
    }

    public function testComposedAdminBarIsByteIdenticalToTheRetiredLiteral(): void
    {
        // [finding console-admin-055] AdminMetricsScreen's hand-spaced HINT
        // literal retired in favour of this composition — the join must print
        // the same bytes the screen rendered before, so the bar's rendered
        // output never rotated with the cure.
        $composed = Help::REFRESH . Help::ENTRY_GAP . Help::BACK_DUAL;

        self::assertSame('r  refresh      q/Esc  back', $composed);
        self::assertSame(
            Help::bar([
                ['key' => 'r', 'label' => 'refresh'],
                ['key' => 'q/Esc', 'label' => 'back'],
            ]),
            $composed,
            'the constant join and the composer must agree on one spelling',
        );
    }
}
