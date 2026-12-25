<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Ui;

use Phlix\Console\I18n\Lang;
use Phlix\Console\Ui\Theme;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Core\Util\Ansi;

final class ThemeTest extends TestCase
{
    /**
     * The server-catalogue seam is process-global; every theme test starts in
     * the built-in-only world so the trio pins stay true. [S-console-once-19]
     */
    protected function setUp(): void
    {
        Theme::resetServerCatalog();
    }

    protected function tearDown(): void
    {
        Theme::resetServerCatalog();
    }

    // ---- server theme catalogue [phlix-console-once-026, S-console-once-19] --

    public function testServerCatalogMergesOntoTheBuiltInTrioInServerOrder(): void
    {
        Theme::setServerCatalog([
            ['id' => 'acme-noir', 'name' => 'Acme Noir'],
            ['id' => 'midnight', 'name' => 'Midnight (server dup)'],
            ['id' => 'basalt', 'name' => 'Basalt'],
        ]);

        $themes = Theme::all();
        self::assertSame(
            ['nocturne', 'daylight', 'midnight', 'acme-noir', 'basalt'],
            array_map(static fn (Theme $t): string => $t->id, $themes),
            'built-ins keep their order and identity; catalogue rows ride after them, deduped by id',
        );
        self::assertSame('Midnight', $themes[2]->name, 'the built-in row is never renamed by a server duplicate');
    }

    public function testByNameResolvesACatalogueEntryAndForcesThePluginOnlyDisclosure(): void
    {
        // [S-shell-020, finding console-shell-020] The row resolves (the wire
        // round-trip law stands), but it is a GHOST: no palette this client can
        // render. Selecting it must force the plugin-only disclosure, not the
        // silent Nocturne no-op the old code shipped.
        Theme::setServerCatalog([['id' => 'acme-noir', 'name' => 'Acme Noir']]);

        $theme = Theme::byName('acme-noir');
        self::assertSame('Acme Noir', $theme->name);
        self::assertSame('acme-noir', $theme->id);
        self::assertTrue($theme->isCatalogRow, 'the merged row carries the ghost marker');
        self::assertSame('acme-noir', Theme::lastFallbackId(), 'a recognised catalogue ghost row IS a plugin-only theme — the disclosure must name it');

        $disclosure = Theme::fallbackDisclosure();
        self::assertIsString($disclosure);
        self::assertStringContainsString('acme-noir', $disclosure);
    }

    public function testBuiltInRowsNeverCarryTheGhostMarker(): void
    {
        // The disclosure arm binds to catalogue rows ONLY: a built-in match
        // still clears the recorder (the S-shell-10 law, re-pinned here with a
        // catalogue armed so the two row-classes cannot be confused).
        Theme::setServerCatalog([['id' => 'acme-noir', 'name' => 'Acme Noir']]);

        foreach (Theme::all() as $theme) {
            if ($theme->isCatalogRow) {
                continue;
            }
            Theme::byName($theme->id);
            self::assertNull(Theme::lastFallbackId(), "built-in {$theme->id} must never disclose");
        }
    }

    public function testPickerLabelsMarkGhostRowsDisabledAndLeaveBuiltInsBare(): void
    {
        // [S-shell-020] The picker-visible half of the cure: the built-in trio
        // keeps its exact display bytes; a catalogue row gains the localized
        // disabled marker.
        foreach (Theme::all() as $theme) {
            self::assertSame($theme->name, $theme->pickerLabel(), 'built-in picker labels are unchanged bytes');
        }

        Theme::setServerCatalog([['id' => 'acme-noir', 'name' => 'Acme Noir']]);
        $ghost = Theme::byName('acme-noir');
        self::assertSame(
            Lang::t('theme.picker_disabled', ['name' => 'Acme Noir']),
            $ghost->pickerLabel(),
            'the ghost row label names it disabled',
        );
        self::assertStringContainsString('Acme Noir', $ghost->pickerLabel(), 'and still shows the theme name');
    }

    public function testACatalogueThemeResolvesTheNocturneWidgetPalette(): void
    {
        Theme::setServerCatalog([['id' => 'acme-noir', 'name' => 'Acme Noir']]);

        $theme = Theme::byName('acme-noir');
        // Recognized plugin themes borrow Nocturne's palette (safe default-deny
        // colors) instead of crashing the widgets — byte-identical to nocturne.
        self::assertSame(
            Theme::nocturne()->widgetStyle(Theme::ROLE_STAR)->render('Q'),
            $theme->widgetStyle(Theme::ROLE_STAR)->render('Q'),
        );
        self::assertSame(
            Theme::nocturne()->avatarStyle(3)->render('AB'),
            $theme->avatarStyle(3)->render('AB'),
        );
    }

    public function testSetServerCatalogDropsIdlessRowsAndNamesRowsFromTheId(): void
    {
        Theme::setServerCatalog([
            ['name' => 'Ghost No Id'],
            ['id' => 'Zed-Theme ', 'name' => '  '],
        ]);

        self::assertSame(
            [['id' => 'zed-theme', 'name' => 'zed-theme']],
            Theme::serverCatalogEntries(),
            'ids normalize (trim+lowercase), idless rows are dropped, a blank name degrades to the id',
        );
    }

    public function testResetServerCatalogTrimsTheListBackToTheTrio(): void
    {
        Theme::setServerCatalog([['id' => 'acme-noir', 'name' => 'Acme Noir']]);
        self::assertCount(4, Theme::all());

        Theme::resetServerCatalog();
        self::assertCount(3, Theme::all(), 'the seam is reversible — the built-in world is restorable');
    }

    /** Strip SGR colour escapes so the visible text can be compared. */
    private static function stripAnsi(string $s): string
    {
        return Ansi::strip($s);
    }

    // ---- Nocturne is the identity (zero SGR) ---------------------------

    public function testNocturneBrandStyleRendersTextUnchanged(): void
    {
        $out = Theme::nocturne()->brandStyle()->render(' Phlix ');

        self::assertSame(' Phlix ', $out, 'Nocturne adds no SGR to the brand');
        self::assertStringNotContainsString("\e[", $out);
    }

    public function testNocturneStatusStyleRendersTextUnchanged(): void
    {
        $out = Theme::nocturne()->statusStyle()->render(' a hint');

        self::assertSame(' a hint', $out, 'Nocturne adds no SGR to the status');
        self::assertStringNotContainsString("\e[", $out);
    }

    public function testNocturneCarriesNoColourTokens(): void
    {
        $nocturne = Theme::nocturne();

        self::assertSame('Nocturne', $nocturne->name);
        self::assertNull($nocturne->accent);
        self::assertNull($nocturne->muted);
    }

    // ---- coloured themes emit SGR but preserve the text ----------------

    /** @return iterable<string,array{Theme}> */
    public static function colouredThemeProvider(): iterable
    {
        yield 'daylight' => [Theme::daylight()];
        yield 'midnight' => [Theme::midnight()];
    }

    #[DataProvider('colouredThemeProvider')]
    public function testColouredBrandStyleEmitsSgrAroundTheText(Theme $theme): void
    {
        $out = $theme->brandStyle()->render(' Phlix ');

        self::assertStringContainsString("\e[", $out, 'a coloured accent emits an SGR escape');
        self::assertSame(' Phlix ', self::stripAnsi($out), 'the brand text survives once the SGR is stripped');
    }

    #[DataProvider('colouredThemeProvider')]
    public function testColouredStatusStyleEmitsSgrAroundTheText(Theme $theme): void
    {
        $out = $theme->statusStyle()->render(' a hint');

        self::assertStringContainsString("\e[", $out);
        self::assertSame(' a hint', self::stripAnsi($out));
    }

    #[DataProvider('colouredThemeProvider')]
    public function testColouredThemesCarryBothColourTokens(Theme $theme): void
    {
        self::assertNotNull($theme->accent);
        self::assertNotNull($theme->muted);
    }

    // ---- registry --------------------------------------------------------

    public function testAllReturnsTheThreePresetsInPickerOrder(): void
    {
        $all = Theme::all();

        self::assertCount(3, $all);
        self::assertSame(['Nocturne', 'Daylight', 'Midnight'], array_map(static fn (Theme $t): string => $t->name, $all));
    }

    // ---- wire id (the server law) ----------------------------------------

    public function testTheWireIdsAreExactlyTheServerCanonicalList(): void
    {
        // phlix-server's BuiltInThemes::IDS — PUT /api/v1/users/me/settings
        // validates theme against these exact lowercase strings (or an enabled
        // plugin theme slug); a display name answers 400. If the server ever
        // renames an id, this pin is the client's alert to move with it.
        self::assertSame(
            ['nocturne', 'daylight', 'midnight'],
            array_map(static fn (Theme $t): string => $t->id, Theme::all()),
        );
    }

    public function testTheWireIdIsAlwaysTheLowercaseDisplayName(): void
    {
        // The picker renders names; the wire carries ids. Both must exist and
        // differ — name stays capitalised (UI untouched), id is pure lowercase.
        foreach (Theme::all() as $theme) {
            self::assertSame(strtolower($theme->name), $theme->id);
            self::assertNotSame($theme->name, $theme->id, 'display names keep their capitalisation');
        }
    }

    /** @return iterable<string,array{string,string}> */
    public static function byNameProvider(): iterable
    {
        yield 'exact nocturne'  => ['Nocturne', 'Nocturne'];
        yield 'exact daylight'  => ['Daylight', 'Daylight'];
        yield 'exact midnight'  => ['Midnight', 'Midnight'];
        yield 'lowercase'       => ['midnight', 'Midnight'];
        yield 'wire id nocturne' => ['nocturne', 'Nocturne'];
        yield 'wire id daylight' => ['daylight', 'Daylight'];
        yield 'uppercase'       => ['DAYLIGHT', 'Daylight'];
        yield 'mixed + spaces'  => ['  NoCtUrNe  ', 'Nocturne'];
        yield 'unknown→nocturne' => ['does-not-exist', 'Nocturne'];
        yield 'fossil phlix-dark→nocturne' => ['phlix-dark', 'Nocturne'];
        yield 'empty→nocturne'  => ['', 'Nocturne'];
    }

    #[DataProvider('byNameProvider')]
    public function testByNameIsCaseInsensitiveAndFallsBackToNocturne(string $input, string $expectedName): void
    {
        self::assertSame($expectedName, Theme::byName($input)->name);
    }

    public function testPresetsAreReadonlyValueObjects(): void
    {
        // A second call returns an equal preset (the factories are pure).
        self::assertEquals(Theme::midnight(), Theme::midnight());
        self::assertSame('#5fafff', Theme::midnight()->accent);
        self::assertSame('#005f87', Theme::daylight()->accent);
    }
}
