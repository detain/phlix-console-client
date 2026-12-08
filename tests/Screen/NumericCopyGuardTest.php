<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Screen;

use PHPUnit\Framework\TestCase;

/**
 * Family-shape pin for numeric validation copy [review console__copywriter m6,
 * M-CONSOLE-13]. The numeric-bound messages carry load-bearing semantics
 * (>0 vs ≥0 vs unbounded — each matches its validator), so the wording must be
 * precise AND uniform: one template per bound, never drift.
 *
 * Derived from the tree (the precedent set by the docs-claim pins): every
 * string literal in src/Screen that talks about whole numbers must be one of
 * the canonical templates; the ≥ glyph stays out of user-facing strings
 * (LANG=C/legacy terminals — the review's glyph note, resolved in favor of
 * ASCII words); and numeric ranges in validation copy use the repo's en-dash
 * convention, never a stray ASCII hyphen (the 'Tag must be 1-100' outlier).
 */
final class NumericCopyGuardTest extends TestCase
{
    /** Every whole-number copy literal allowed in src/Screen, verbatim. */
    private const CANONICAL_TEMPLATES = [
        // >0 bound (isPositiveInt validators).
        'Enter a whole number greater than 0.',
        // ≥0 bound (isNonNegativeInt validators) — ASCII words, no ≥ glyph.
        'Enter a whole number of 0 or more.',
        // ≥0-with-blank bound (isNonNegativeIntOrBlank validators).
        'Enter a whole number of 0 or more, or leave blank.',
        // Unbounded int (schema-derived 'int' type labels).
        'Enter a whole number.',
        // Composite sentences that restate the bounds above.
        'Edit the automatic-backup schedule. Both values must be whole numbers greater than 0.',
        'Edit the series rule. Numeric fields take a whole number of 0 or more; leave a field blank to keep it.',
    ];

    /**
     * [S-admin-31bb, 2026-12] three templates retired from the screens into the
     * catalog with the admin live-tv wave (the rule-edit form's bound copy) —
     * the sanctioned [S-screens-23] 'parental.done' catalog re-anchor: value
     * liveness in en.php satisfies this leg, key=>value pinned below.
     *
     * @var array<string, string> catalog key => canonical template
     */
    private const CATALOG_CARRIED_TEMPLATES = [
        'admin.livetv.err_int' => 'Enter a whole number of 0 or more.',
        'admin.livetv.err_int_or_blank' => 'Enter a whole number of 0 or more, or leave blank.',
        'admin.livetv.form_intro_rule' => 'Edit the series rule. Numeric fields take a whole number of 0 or more; leave a field blank to keep it.',
        'admin.backup.err_positive_int' => 'Enter a whole number greater than 0.',
        'admin.plugin_detail.err_int' => 'Enter a whole number.',
        'admin.backup.schedule_intro' => 'Edit the automatic-backup schedule. Both values must be whole numbers greater than 0.',
    ];

    /**
     * @return list<string> absolute paths of every src/Screen screen
     */
    private function screens(): array
    {
        $paths = glob((string) dirname(__DIR__, 2) . '/src/Screen/*.php');

        self::assertIsArray($paths);
        self::assertNotEmpty($paths, 'guard is vacuous if no screens exist');

        return $paths;
    }

    /**
     * Every T_CONSTANT_ENCAPSED_STRING literal in the given files.
     *
     * @param list<string> $paths
     * @return list<array{file: string, literal: string}>
     */
    private function literalsIn(array $paths): array
    {
        $literals = [];
        foreach ($paths as $path) {
            foreach (token_get_all((string) file_get_contents($path)) as $token) {
                if (is_array($token) && $token[0] === T_CONSTANT_ENCAPSED_STRING) {
                    $literals[] = ['file' => basename($path), 'literal' => $token[1]];
                }
            }
        }

        return $literals;
    }

    public function testWholeNumberCopyIsExactlyTheCanonicalTemplateFamily(): void
    {
        $offenders = [];
        foreach ($this->literalsIn($this->screens()) as $entry) {
            if (preg_match('/whole number/', $entry['literal']) !== 1) {
                continue;
            }

            $unquoted = trim($entry['literal'], "'\"");
            if (!in_array($unquoted, self::CANONICAL_TEMPLATES, true)) {
                $offenders[] = $entry['file'] . ': ' . $unquoted;
            }
        }

        self::assertSame([], $offenders, 'numeric validation wording drifted off the canonical templates [M-CONSOLE-13]');
    }

    public function testTheCanonicalTemplatesAreAllStillLiveInTheScreens(): void
    {
        $present = [];
        foreach ($this->literalsIn($this->screens()) as $entry) {
            $present[] = trim($entry['literal'], "'\"");
        }
        $en = require dirname(__DIR__, 2) . '/resources/lang/en.php';

        foreach (self::CANONICAL_TEMPLATES as $template) {
            $carried = array_search($template, self::CATALOG_CARRIED_TEMPLATES, true);
            if ($carried !== false) {
                // [S-admin-31bb] catalog-carried: the exact key holds the exact
                // canonical value — the template lives, only its carrier moved.
                self::assertSame(
                    $template,
                    $en[$carried] ?? null,
                    "catalog row $carried must keep the canonical numeric template",
                );
                continue;
            }
            self::assertContains($template, $present, 'a canonical numeric template vanished from src/Screen — retire it deliberately, not silently [M-CONSOLE-13]');
        }
    }

    public function testNoGreaterThanOrEqualGlyphInUserFacingScreenStrings(): void
    {
        $offenders = [];
        foreach ($this->literalsIn($this->screens()) as $entry) {
            if (str_contains($entry['literal'], '≥')) {
                $offenders[] = $entry['file'] . ': ' . $entry['literal'];
            }
        }

        self::assertSame([], $offenders, 'the ≥ glyph is out of user-facing strings (ASCII wording) [M-CONSOLE-13]');
    }

    public function testNumericRangesInValidationCopyUseTheEnDashConvention(): void
    {
        $offenders = [];
        foreach ($this->literalsIn($this->screens()) as $entry) {
            if (preg_match('/must be \d+-\d+/', $entry['literal']) === 1) {
                $offenders[] = $entry['file'] . ': ' . $entry['literal'];
            }
        }

        self::assertSame([], $offenders, "range copy mixes ASCII '-' with the repo's en-dash standard [M-CONSOLE-13]");
    }

    /**
     * Count-header arms [S-screens-25, finding phlix-console-screens-008]: the
     * hand-composed plurals that rendered "1 books"/"1 photos"/"1 albums" are
     * migrated to catalog `_one`/`_many` rows. These pins keep the migration
     * honest: the rows inflect, no display line re-composes a count by string
     * concatenation, the five touched screens keep Lang::t keys literal
     * (COPY R-010) and the retired `*_plural` scheme stays dead.
     */
    private static function interpolateCount(string $template, int $count, ?int $position = null): string
    {
        $out = str_replace('{count}', (string) $count, $template);

        return $position === null ? $out : str_replace('{position}', (string) $position, $out);
    }

    public function testCountFamiliesInflectInEnglishCatalog(): void
    {
        $en = require dirname(__DIR__, 2) . '/resources/lang/en.php';
        self::assertIsArray($en);

        $rows = [
            ['books', 'books.count_line_one', 'books.count_line_many',
                '1 book   ·   1/1', '3 books   ·   3/3'],
            ['photos', 'photo_album.count_line_one', 'photo_album.count_line_many',
                '1 photo   ·   1/1', '3 photos   ·   3/3'],
            ['albums', 'photos.album_count_line_one', 'photos.album_count_line_many',
                '1 album   ·   1/1', '3 albums   ·   3/3'],
        ];
        foreach ($rows as [$family, $one, $many, $wantOne, $wantMany]) {
            self::assertNotSame($en[$one], $en[$many], "$family: _one and _many rows must differ");
            self::assertSame($wantOne, self::interpolateCount($en[$one], 1, 1), "$family singular row");
            self::assertSame($wantMany, self::interpolateCount($en[$many], 3, 3), "$family plural row");
        }

        self::assertNotSame($en['album.track_count_one'], $en['album.track_count_many']);
        self::assertSame('1 track', self::interpolateCount($en['album.track_count_one'], 1));
        self::assertSame('3 tracks', self::interpolateCount($en['album.track_count_many'], 3));

        // DetailScreen::childKindLabel shape: '1 ' . <kind noun singular> —
        // the generic item row is the "1 child" case of the finding.
        $kinds = [
            'season' => ['1 season', '12 seasons'],
            'episode' => ['1 episode', '12 episodes'],
            'item' => ['1 item', '12 items'],
        ];
        foreach ($kinds as $kind => [$wantS, $wantP]) {
            self::assertNotSame($en["detail.{$kind}_one"], $en["detail.{$kind}_many"], "$kind child rows");
            self::assertSame($wantS, '1 ' . $en["detail.{$kind}_one"], "$kind child row at one");
            self::assertSame($wantP, '12 ' . $en["detail.{$kind}_many"], "$kind child row at many");
        }
    }

    public function testCountHeadersAreNeverHandComposed(): void
    {
        // "$total . ' books   ·   '" was how "1 books" was born: a variable
        // joined to a lower-case word literal is composition, not a template —
        // tolerated only inside error_log calls (log contexts stay English).
        $offenders = [];
        foreach ($this->screens() as $path) {
            foreach (file((string) $path, FILE_IGNORE_NEW_LINES) as $no => $raw) {
                if (preg_match('/\$[A-Za-z_]\w*\s*\.\s*\' [a-z]/', $raw) === 1 && !str_contains($raw, 'error_log(')) {
                    $offenders[] = basename($path) . ':' . ($no + 1) . ': ' . trim($raw);
                }
            }
        }

        self::assertSame([], $offenders, 'count display copy must route through the catalog, not concatenation [S-screens-25]');
    }

    public function testLangCallKeysStayLiteralInCountHeaderScreens(): void
    {
        // COPY R-010: a Lang::t( call whose argument reaches a double-quoted
        // string is interpolating the key name (was: "detail.$kind").
        $offenders = [];
        foreach (['BooksScreen.php', 'PhotoAlbumScreen.php', 'PhotosScreen.php', 'AlbumScreen.php', 'DetailScreen.php'] as $name) {
            $path = (string) dirname(__DIR__, 2) . '/src/Screen/' . $name;
            self::assertFileExists($path);
            foreach (file($path, FILE_IGNORE_NEW_LINES) as $no => $raw) {
                if (preg_match('/Lang::t\([^)]*"/', $raw) === 1) {
                    $offenders[] = $name . ':' . ($no + 1) . ': ' . trim($raw);
                }
            }
        }

        self::assertSame([], $offenders, 'Lang::t key arguments must be literal catalog keys (COPY R-010) [S-screens-25]');
    }

    public function testThePluralKeySchemeStaysRetired(): void
    {
        $offenders = [];
        $catalogs = glob((string) dirname(__DIR__, 2) . '/resources/lang/*.php');
        self::assertIsArray($catalogs);
        self::assertNotEmpty($catalogs, 'guard is vacuous if no catalogs exist');
        foreach ($catalogs as $path) {
            if (preg_match_all("/'[a-z0-9_.]+_plural'/", (string) file_get_contents($path), $hits) > 0) {
                $offenders[] = basename($path) . ': ' . implode(', ', $hits[0]);
            }
        }
        foreach ($this->screens() as $path) {
            if (str_contains((string) file_get_contents($path), '_plural')) {
                $offenders[] = basename($path);
            }
        }

        self::assertSame([], $offenders, 'the *_plural key scheme must stay retired — every noun counts via _one/_many [S-screens-25]');
    }
}
