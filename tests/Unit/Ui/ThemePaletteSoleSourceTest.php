<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Unit\Ui;

use InvalidArgumentException;
use Phlix\Console\Ui\RatingBadge;
use Phlix\Console\Ui\RecommendationCard;
use Phlix\Console\Ui\Theme;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * M-CONSOLE-48 — the Theme palette is the SOLE colour source in src/.
 *
 * Four widgets used to hardcode truecolor hexes (`#ffffff` card titles
 * included), rendering identically under every theme and illegibly on light
 * terminals, bypassing both the Theme token system and the resolveProfile()
 * capability path. The cure routes every widget colour through
 * {@see Theme::widgetStyle()} / {@see Theme::avatarStyle()}; this pin keeps
 * the bypass class permanently dead:
 *
 *  1. CENSUS (red-on-parent: 14 hits at 65a31fa): no `#rrggbb` colour literal
 *     and no raw `38;2` truecolor sequence anywhere in src/ outside
 *     src/Ui/Theme.php — the palette tables are the single legal home.
 *  2. NOCTURNE GOLDENS: routing must not restyle the default theme. Every
 *     escape below was captured VERBATIM off the pre-fix tree (php -r against
 *     65a31fa) — bold-before-colour emission order, SGR `1;7` cursor merge,
 *     faint-before-bg avatar chip, byte for byte. ONE disclosed golden move
 *     (CON-23): the badge colour rotated `38;2;0;102;204` (#0066cc, 3.77:1 on
 *     #000000) → `38;2;95;175;255` (#5fafff, 9.06:1) for dark-field AA; the
 *     bold-before-colour shape around it is unchanged.
 *  3. DAYLIGHT LEGIBILITY: none of the six illegible-on-light emissions
 *     (white title, gold star, dark-blue badge, light-blue badge, salmon
 *     danger, saturated avatar field) may appear under the light-terminal
 *     theme. The light-blue `#5fafff` is the Nocturne/Midnight badge lift
 *     (CON-23) and measures 2.32:1 on white.
 *  4. TOTAL COVERAGE + FAIL-LOUD: every preset resolves every role (both
 *     attribute modes) and the whole avatar ramp; an unknown role, a
 *     palette-less theme id, or a negative slot throws at the boundary.
 *
 * This file governs COLOUR VALUES (sections 1-4) and, since [S-shell-10],
 * the built-in id VOCABULARY (section 5) plus the unknown-id fallback
 * disclosure (finding 014). The vocabulary is triple-copied across the
 * estate — phlix-server's BuiltInThemes::IDS, the phlix-ui presets, and
 * Theme::all() here — and mirrored cross-repo by phlix-tokens'
 * themes-vocabulary test ([S-tokens-19], finding phlix-tokens-014); the
 * hexes above deliberately mirror the browser palette for terminal surfaces
 * rather than copy it. Adding or renaming a preset id here without the
 * other lists now reddens BOTH this tripwire and that cross-repo pin.
 */
final class ThemePaletteSoleSourceTest extends TestCase
{
    /** The palette home — the only src/ file allowed to carry colour hexes. */
    private const ALLOWLIST = 'src/Ui/Theme.php';

    /**
     * These pins speak about the BUILT-IN trio; they must run in the
     * catalogue-empty world no matter which test set it last. [S-console-once-19]
     */
    protected function setUp(): void
    {
        Theme::resetServerCatalog();
    }

    protected function tearDown(): void
    {
        Theme::resetServerCatalog();
    }

    // ---- 1. census --------------------------------------------------------

    public function testNoColourHexLiteralExistsInSrcOutsideTheThemePalette(): void
    {
        $root = dirname(__DIR__, 3) . '/src';
        $offenders = [];

        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root));
        foreach ($files as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $relative = str_replace(dirname(__DIR__, 3) . '/', '', $file->getPathname());
            if ($relative === self::ALLOWLIST) {
                continue;
            }

            $code = (string) file_get_contents($file->getPathname());

            // Colour literals reach the widgets in every shape the parent
            // tree proved: inline fg('#ffcc00'), and array palettes assigned
            // later into ->bg($color) (the DetailScreen avatar form). The
            // literal census catches both; a raw-escape scan catches anyone
            // writing 38;2 by hand.
            if (preg_match_all('/([\'"])#(?:[0-9a-fA-F]{6}|[0-9a-fA-F]{3})\1/', $code, $m) === false) {
                self::fail('preg failure on ' . $relative);
            }
            foreach ($m[0] as $hit) {
                $offenders[] = $relative . ': ' . $hit;
            }
            if (str_contains($code, '38;2')) {
                $offenders[] = $relative . ': raw 38;2 truecolor sequence';
            }
        }

        self::assertSame([], $offenders, implode("\n", $offenders));
    }

    // ---- 2. nocturne byte-goldens (captured verbatim off 65a31fa) ---------

    public function testNocturneStarBadgeAndTitleEmitTheHistoricalBytes(): void
    {
        $nocturne = Theme::nocturne();

        self::assertSame("\e[1m\e[38;2;255;204;0mQ\e[0m", $nocturne->widgetStyle(Theme::ROLE_STAR)->render('Q'));
        self::assertSame(
            "\e[1;7m\e[38;2;255;204;0mQ\e[0m",
            $nocturne->widgetStyle(Theme::ROLE_STAR, reversed: true)->render('Q')
        );
        // CON-23 disclosed move: was 38;2;0;102;204 (#0066cc).
        self::assertSame("\e[1m\e[38;2;95;175;255mQ\e[0m", $nocturne->widgetStyle(Theme::ROLE_BADGE)->render('Q'));
        self::assertSame("\e[38;2;255;255;255mQ\e[0m", $nocturne->widgetStyle(Theme::ROLE_TITLE)->render('Q'));
        self::assertSame("\e[1m\e[38;2;255;102;102mQ\e[0m", $nocturne->widgetStyle(Theme::ROLE_DANGER)->render('Q'));
        self::assertSame(
            "\e[1;7m\e[38;2;255;102;102mQ\e[0m",
            $nocturne->widgetStyle(Theme::ROLE_DANGER, reversed: true)->render('Q')
        );
    }

    public function testNocturneAvatarChipKeepsTheFaintBeforeBackgroundEmissionAndRampOrder(): void
    {
        $nocturne = Theme::nocturne();

        // Parent shape was Style::new()->faint()->bg('#ff0000'):
        self::assertSame("\e[2m\e[48;2;255;0;0m AB \e[0m", $nocturne->avatarStyle(0)->render(' AB '));
        // crc32 slotting wrapped over the historical six-hue order:
        $expected = [
            '48;2;255;0;0m',
            '48;2;0;255;0m',
            '48;2;255;255;0m',
            '48;2;0;0;255m',
            '48;2;255;0;255m',
            '48;2;0;255;255m',
        ];
        foreach ($expected as $slot => $sgr) {
            self::assertStringContainsString("\e[" . $sgr, $nocturne->avatarStyle($slot)->render('X'));
            self::assertStringContainsString(
                "\e[" . $sgr,
                $nocturne->avatarStyle($slot + 12)->render('X'),
                'ramp wraps over six hues'
            );
        }
    }

    public function testNocturneRecommendationCardIsByteIdenticalToThePreThemeTree(): void
    {
        $card = RecommendationCard::fromArray(['id' => 'x', 'title' => 'The Matrix', 'year' => 1999, 'score' => 0.87]);

        self::assertSame(
            "\e[1m\e[38;2;255;204;0m★ \e[0m"
            . "\e[38;2;255;255;255mThe Matrix                                        \e[0m\n"
            . "  \e[2m1999\e[0m"
            // CON-23 disclosed move: badge was 38;2;0;102;204 (#0066cc).
            . "  \e[1m\e[38;2;95;175;255mBecause You Watched\e[0m"
            . "  \e[1m\e[38;2;255;204;0m87% match\e[0m",
            $card->render(Theme::nocturne())
        );
    }

    public function testNocturneRatingBadgeIsByteIdenticalToThePreThemeTree(): void
    {
        self::assertSame(
            "\e[1m\e[38;2;255;204;0m★★★\e[0m\e[1m\e[38;2;255;204;0m½\e[0m\e[2m☆\e[0m  7.5/10",
            (new RatingBadge(7.5))->render(Theme::nocturne())
        );
    }

    // ---- 3. daylight legibility --------------------------------------------

    public function testDaylightEmitsNoneOfTheHexesThatAreIllegibleOnLightTerminals(): void
    {
        $daylight = Theme::daylight();
        $forbidden = [
            '38;2;255;255;255', '38;2;255;204;0', '38;2;0;102;204',
            '38;2;95;175;255', '38;2;255;102;102', '48;2;255;255;0',
        ];

        foreach ([Theme::ROLE_STAR, Theme::ROLE_BADGE, Theme::ROLE_TITLE, Theme::ROLE_DANGER] as $role) {
            foreach ([false, true] as $reversed) {
                $rendered = $daylight->widgetStyle($role, reversed: $reversed)->render('X');
                foreach ($forbidden as $sgr) {
                    self::assertStringNotContainsString("\e[" . $sgr, $rendered, "daylight {$role} still emits {$sgr}");
                }
            }
        }
        for ($slot = 0; $slot < 6; $slot++) {
            $rendered = $daylight->avatarStyle($slot)->render('AB');
            $darkField = [
                '48;2;255;0;0',
                '48;2;0;255;0',
                '48;2;255;255;0',
                '48;2;0;0;255',
                '48;2;255;0;255',
                '48;2;0;255;255',
            ];
            foreach ($darkField as $sgr) {
                self::assertStringNotContainsString(
                    "\e[" . $sgr,
                    $rendered,
                    "daylight avatar {$slot} keeps the dark-field field colour"
                );
            }
        }
    }

    public function testDaylightTitleHonestlyDegradesToTheTerminalDefault(): void
    {
        // No hex at all under a null role — the text keeps its field contrast
        // by carrying no SGR whatsoever.
        self::assertSame('Title', Theme::daylight()->widgetStyle(Theme::ROLE_TITLE)->render('Title'));
    }

    // ---- 4. coverage + fail-loud --------------------------------------------

    public function testEveryPresetResolvesEveryRoleAndEveryAvatarSlot(): void
    {
        foreach (Theme::all() as $theme) {
            foreach ([Theme::ROLE_STAR, Theme::ROLE_BADGE, Theme::ROLE_TITLE, Theme::ROLE_DANGER] as $role) {
                foreach ([false, true] as $reversed) {
                    self::assertIsString(
                        $theme->widgetStyle($role, reversed: $reversed)->render('X'),
                        "{$theme->id}/{$role}"
                    );
                }
            }
            for ($slot = 0; $slot < 12; $slot++) {
                self::assertIsString($theme->avatarStyle($slot)->render('AB'), "{$theme->id}/avatar-{$slot}");
            }
        }
    }

    public function testUnknownRoleUnknownPaletteAndNegativeSlotFailLoud(): void
    {
        $this->expectException(InvalidArgumentException::class);
        // US spelling — these exception sentences surface via logs and could
        // leak into a generic toast; the estate voice is 'color' [review
        // console__writer #17 / CU-041].
        $this->expectExceptionMessage('Unknown widget color role \'sparkle\'');
        Theme::nocturne()->widgetStyle('sparkle');
    }

    public function testThemeWithoutAPaletteFailsLoudRatherThanGuessing(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Theme 'custom' has no widget palette");
        (new Theme('Custom', 'custom', '#abcdef', '#123456'))->widgetStyle(Theme::ROLE_STAR);
    }

    public function testNegativeAvatarSlotFailsLoud(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Avatar slot -1 must be non-negative');
        Theme::nocturne()->avatarStyle(-1);
    }

    // ---- 5. built-in id tripwire + fallback disclosure (S-shell-10) -------

    /**
     * [finding 056, console leg] The built-in theme vocabulary is copied at
     * three sites in the estate: phlix-server's BuiltInThemes::IDS (what
     * UserRepository::validateThemeId accepts, plugin slugs aside), the
     * phlix-ui preset list, and Theme::all() here — mirrored cross-repo by
     * phlix-tokens' themes-vocabulary test. This pin makes LOCAL drift loud
     * (silent fallback — finding 014 — was hiding it). It deliberately does
     * NOT invent a new source of truth: the upstream rider (orchestrator
     * row) publishes the list through phlix-shared/contracts, and when that
     * lands this literal, Theme::all() and the siblings swap to the shared
     * constant together.
     */
    public function testTheBuiltInPresetIdListMatchesTheEstateVocabulary(): void
    {
        self::assertSame(
            ['nocturne', 'daylight', 'midnight'],
            array_map(static fn (Theme $t): string => $t->id, Theme::all()),
            'console preset ids drifted from the estate built-in vocabulary (server BuiltInThemes::IDS / ui presets)'
        );
        self::assertSame(
            ['Nocturne', 'Daylight', 'Midnight'],
            array_map(static fn (Theme $t): string => $t->name, Theme::all()),
            'console preset names drifted from the picker-canonical display names'
        );
    }

    public function testUnknownThemeIdResolvesToNocturneWithAPluginOnlyDisclosure(): void
    {
        // A server-legal plugin theme slug ('emerald-abyss' — finding 014's
        // exact scenario): the theme verdict is unchanged Nocturne, but the
        // miss is recorded and disclosable in every locale.
        $theme = Theme::byName('emerald-abyss');

        self::assertSame('nocturne', $theme->id, 'the never-crash fallback stays Nocturne');
        self::assertSame('emerald-abyss', Theme::lastFallbackId());

        $line = Theme::fallbackDisclosure();
        self::assertIsString($line);
        self::assertNotSame('', $line);
        self::assertStringContainsString('emerald-abyss', $line, 'the disclosure must name the id');
        self::assertStringNotContainsString('{id}', $line, 'the {id} token must interpolate');
    }

    public function testKnownThemeIdLeavesNoDisclosure(): void
    {
        Theme::byName('emerald-abyss'); // arm the recorder first

        $theme = Theme::byName('Midnight');

        self::assertSame('midnight', $theme->id);
        self::assertNull(Theme::lastFallbackId(), 'a match must clear a previous miss');
        self::assertNull(Theme::fallbackDisclosure());
    }

    public function testUnsetThemeFallsBackQuietly(): void
    {
        Theme::byName('emerald-abyss'); // arm the recorder first

        $theme = Theme::byName('   ');

        self::assertSame('nocturne', $theme->id);
        self::assertNull(Theme::lastFallbackId(), 'a never-chosen theme is not an unknown plugin id');
        self::assertNull(Theme::fallbackDisclosure());
    }
}
