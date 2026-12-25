<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\I18n;

use Phlix\Console\I18n\Lang;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SugarCraft\Core\I18n\T;

/**
 * Interpolation law [review console__screens-047 / S-screens-045]: a
 * translated string's `{name}` slot is filled by the translator, never by
 * hand. `str_replace('{name}', $v, Lang::t($key))` puts a second, private
 * interpolation rule on top of the catalog's: the catalog is free to reorder,
 * rename or drop its slots for another locale and the hand-rolled replace
 * paints a literal `{name}` (or the wrong value into the wrong slot) straight
 * onto the user's toast. Six sites across the playlist/collection screens did
 * exactly this; all six now pass params to `Lang::t()` and the translator's
 * own `strtr` is the single chokepoint.
 *
 * Three legs:
 *
 *  1. CENSUS — no `str_replace()` call anywhere in `src/` may take a `{…}`
 *     placeholder literal as its search argument, string or array form.
 *     Token-scanned rather than line-scanned, so a call wrapped across lines
 *     cannot hide from the law.
 *  2. PRESENCE — the six migrated sentences must still be rendered by the
 *     files that used to render them. The census is satisfiable by deleting a
 *     toast; this pin is not.
 *  3. BYTE-IDENTITY — for those four keys, `Lang::t($key, ['name' => $v])` is
 *     byte-for-byte what the old `str_replace` produced in en, across
 *     adversarial values (quotes, backslashes, `%`, a literal `{name}`,
 *     multibyte, whitespace). That is the seat's "rendered toasts
 *     byte-identical in en", measured rather than asserted from prose.
 *
 * Leg 1 convicts its own fixture
 * ({@see testTheCensusLegConvictsItsOwnFixture()}): a planted arm in an
 * embedded source must be the only thing the scanner names. A census leg that
 * cannot convict a planted violation is indistinguishable from a blind one —
 * the toast-punctuation scanner was silently blinded for two eras exactly this
 * way [review w12 L1 round-2 Major].
 */
final class TranslatedPlaceholderInterpolationGuardTest extends TestCase
{
    /**
     * The catalog keys the migrated sites interpolate, all of which must
     * still carry a `{name}` slot in en for leg 3 to mean anything.
     *
     * @var list<string>
     */
    private const MIGRATED_KEYS = [
        'playlist.created',
        'playlist.create_submitting',
        'playlist.added',
        'detail.added_to_playlist',
    ];

    /**
     * Screens that carried a hand-rolled site, with the exact param'd calls
     * that replaced them (six across four files).
     *
     * @var array<string, list<string>>
     */
    private const MIGRATED_SITES = [
        'CollectionsScreen.php' => [
            "Lang::t('playlist.created', ['name' => \$msg->name])",
            "Lang::t('playlist.create_submitting', ['name' => \$state->name])",
        ],
        'PlaylistsScreen.php' => [
            "Lang::t('playlist.created', ['name' => \$msg->name])",
            "Lang::t('playlist.create_submitting', ['name' => \$state->name])",
        ],
        'PlaylistDetailScreen.php' => [
            "Lang::t('playlist.added', ['name' => \$msg->name])",
        ],
        'DetailScreen.php' => [
            "Lang::t('detail.added_to_playlist', ['name' => \$label])",
        ],
    ];

    /**
     * Values a playlist/profile name can actually take that break a naive
     * re-implementation: `$` and `\\` (regex-flavoured replacements), `%`
     * (sprintf-flavoured ones), a literal `{name}` (a replacement that
     * rescans its own output), quotes and multibyte (the terminal path).
     *
     * @var list<string>
     */
    private const ADVERSARIAL_VALUES = [
        'Weekend Watchlist',
        '',
        'Quotes "inside" here',
        'Back\\slash and $dollar',
        'Literal {name} inside',
        'Percent 100% sign',
        'Multibyte ✓ — 日本語',
        "Tab\tand\nnewline",
    ];

    protected function setUp(): void
    {
        parent::setUp();

        // T::reset() wipes namespaces, cache and locale together; Lang::t()
        // re-registers on every call, which is its documented recovery
        // contract (see the CU-046 note in Lang::t()).
        T::reset();
    }

    public function testNoSrcCallHandFillsATranslatedPlaceholder(): void
    {
        $root = self::repoRoot();
        $files = self::srcPhpFiles($root);

        self::assertGreaterThan(
            50,
            count($files),
            'the src/ census collapsed — the guard mis-located its venue, not a clean scan',
        );

        $violations = [];
        foreach ($files as $path) {
            foreach (self::braceStrReplaceLines(token_get_all((string) file_get_contents($path))) as $line) {
                $violations[] = basename($path) . ':' . $line;
            }
        }

        self::assertSame(
            [],
            $violations,
            'A str_replace() hand-filled a {…} placeholder onto a translated string. The catalog'
            . ' owns its slots: pass params to Lang::t($key, [...]) instead, so a locale that'
            . ' reorders or renames them still renders [review console__screens-047].'
            . ' Violations: ' . implode(' | ', $violations),
        );
    }

    /**
     * The planted-violation twin of the census leg: two convicting arms and
     * two lawful ones, and the scanner must name exactly the two.
     */
    public function testTheCensusLegConvictsItsOwnFixture(): void
    {
        $fixture = <<<'PHP'
            <?php
            $a = str_replace('{name}', $value, Lang::t('playlist.created'));
            $b = str_replace(['{one}', '{two}'], $values, $template);
            $c = str_replace("\r\n", "\n", $text);
            $d = Lang::t('playlist.created', ['name' => $value]);
            PHP;

        self::assertSame(
            [2, 3],
            self::braceStrReplaceLines(token_get_all($fixture)),
            'the census scanner mis-read its fixture — a blind scanner is a green lie',
        );
    }

    /**
     * Leg 2: every migrated sentence is still rendered, by the file that
     * always rendered it, through the translator's parameter path.
     */
    public function testTheMigratedSitesStillRenderTheirSentences(): void
    {
        $root = self::repoRoot();

        foreach (self::MIGRATED_SITES as $basename => $calls) {
            $path = $root . '/src/Screen/' . $basename;
            self::assertFileExists($path, $basename . ' left src/Screen/ — the pin went stale');

            $source = (string) file_get_contents($path);

            foreach ($calls as $call) {
                self::assertStringContainsString(
                    $call,
                    $source,
                    $basename . ' no longer renders ' . $call
                    . ' — deleting the toast satisfies the census but not this law',
                );
            }

            self::assertSame(
                [],
                self::braceStrReplaceLines(token_get_all($source)),
                $basename . ' picked a hand-rolled {…} str_replace back up',
            );
        }
    }

    /**
     * Leg 3: the migration is render-neutral in en. Both sides are compared
     * byte-for-byte, and each side is separately proven to have filled the
     * slot — a catalog that lost its `{name}` would otherwise make the
     * comparison vacuously true.
     */
    public function testLangTParamsRenderByteIdenticallyToStrReplaceInEn(): void
    {
        foreach (self::MIGRATED_KEYS as $key) {
            $template = Lang::t($key);

            self::assertStringContainsString(
                '{name}',
                $template,
                "en catalog lost the {name} slot for {$key}; this leg can no longer prove equivalence",
            );

            foreach (self::ADVERSARIAL_VALUES as $value) {
                $viaParams = Lang::t($key, ['name' => $value]);
                $viaReplace = str_replace('{name}', $value, $template);

                self::assertSame(
                    $viaReplace,
                    $viaParams,
                    "Lang::t('{$key}', ['name' => ...]) diverged from the retired str_replace render",
                );

                // Anti-vacuity: the slot really was consumed. Only assertable
                // for a value that does not itself carry a `{name}` — the
                // literal-brace arm above must survive the render intact,
                // which is precisely the no-rescan behaviour this leg pins.
                if (!str_contains($value, '{name}')) {
                    self::assertStringNotContainsString(
                        '{name}',
                        $viaParams,
                        "the slot survived unfilled for Lang::t('{$key}')",
                    );
                }

                self::assertStringContainsString($value, $viaParams);
            }
        }
    }

    /**
     * Lines of a token stream where a `str_replace()` call takes a `{…}`
     * placeholder literal as its search argument — string form
     * `str_replace('{name}', …)` or array form `str_replace(['{a}', …], …)`.
     *
     * @param list<array{0: int, 1: string, 2: int}|string> $tokens
     * @return list<int>
     */
    private static function braceStrReplaceLines(array $tokens): array
    {
        $lines = [];
        $count = count($tokens);

        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            if (!is_array($token) || $token[0] !== T_STRING || $token[1] !== 'str_replace') {
                continue;
            }

            $open = self::nextSignificant($tokens, $i + 1);
            if ($open === null || $tokens[$open] !== '(') {
                continue;
            }

            $arg = self::nextSignificant($tokens, $open + 1);
            if ($arg === null) {
                continue;
            }

            $firstElement = $arg;
            if (!is_array($tokens[$arg]) && $tokens[$arg] === '[') {
                $firstElement = self::nextSignificant($tokens, $arg + 1) ?? $arg;
            }

            if (self::isBracePlaceholder($tokens[$firstElement])) {
                $lines[] = $token[2];
            }
        }

        return $lines;
    }

    /**
     * @param list<array{0: int, 1: string, 2: int}|string> $tokens
     */
    private static function nextSignificant(array $tokens, int $from): ?int
    {
        for ($j = $from; $j < count($tokens); $j++) {
            $token = $tokens[$j];
            if (is_array($token) && in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            return $j;
        }

        return null;
    }

    /**
     * A quoted literal whose whole content is one `{…}` slot.
     *
     * @param array{0: int, 1: string, 2: int}|string $token
     */
    private static function isBracePlaceholder(array|string $token): bool
    {
        return is_array($token)
            && $token[0] === T_CONSTANT_ENCAPSED_STRING
            && preg_match('/^\{[^{}]*\}$/', trim($token[1], "'\"")) === 1;
    }

    /**
     * Every PHP file under src/, sorted.
     *
     * @return list<string>
     */
    private static function srcPhpFiles(string $root): array
    {
        $dir = $root . '/src';
        if (!is_dir($dir)) {
            throw new RuntimeException('src/ is missing from ' . $root . ' — wrong venue');
        }

        $walker = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS),
        );

        $paths = [];
        foreach ($walker as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $paths[] = $file->getPathname();
            }
        }

        sort($paths);

        return $paths;
    }

    private static function repoRoot(): string
    {
        $root = dirname(__DIR__, 2);
        if (!is_file($root . '/bin/phlix')) {
            throw new RuntimeException('repo root lookup failed from ' . __DIR__);
        }

        return $root;
    }
}
