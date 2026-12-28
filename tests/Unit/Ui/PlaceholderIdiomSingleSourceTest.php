<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Unit\Ui;

use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

/**
 * [phlix-console-client__screens::S-screens-063] the ONE loading/placeholder
 * idiom, pinned structurally. The ruled law is
 * `.claude/rules/loading-placeholder-idiom.md`: "art loading" speaks through
 * {@see \Phlix\Console\Ui\Skeleton} and nothing else — the animated BODY arm
 * (`bars()`, a loading screen's content pane) and the static IMAGE-SLOT arm
 * (`block()`, the rectangle a poster/hero/photo will fill).
 *
 * The finding counted four coexisting dialects (a hand-rolled spinner class,
 * per-screen `str_repeat('░')` blocks, bare `Loading …` captions, the shimmer
 * skeleton). Three legs closed under this step; the fourth (the spinner seam
 * itself) had already been pruned — `src/Screen/Spinner.php` exists in no
 * commit of this repository, so the zero-dead-seams half of the acceptance is
 * asserted rather than re-done.
 *
 * Four pins, fail-loud over the token stream so a docblock that merely SPEAKS
 * of a call is not a call site (the sibling shape of
 * {@see SkeletonHeightSingleSourceTest}):
 *
 *  1. NO hand-rolled placeholder block: no `str_repeat` of the skeleton's base
 *     glyph anywhere under src/Screen — the glyph + faint style live once in
 *     Skeleton::block(). (The CellBar/Scrubber progress bars legitimately own
 *     their own ░/█ fill and are out of this law's scope.)
 *  2. BLOCK CENSUS: the image-slot arm's consumers are exactly the three
 *     slots measured at the fold (DetailScreen hero, BookDetailScreen hero,
 *     PhotoViewerScreen image). A new slot is a deliberate addition, re-pinned
 *     from the measured state.
 *  3. HOST LAW: every src/Screen class that draws the body arm implements BOTH
 *     Loadable and Shimmering — the App's gated ticker keys the animation off
 *     isLoading() and hands the phase through withShimmerPhase(), so a bars()
 *     host that reports neither renders a frozen skeleton and lies about the
 *     load.
 *  4. NO SPINNER REGROWTH: the dead seam stays dead.
 */
final class PlaceholderIdiomSingleSourceTest extends TestCase
{
    /** The shimmer's dim base glyph — the placeholder block's only legal source. */
    private const BASE_GLYPH = '░';

    /**
     * Basenames of the `Skeleton::block()` consumers, measured at the fold.
     *
     * @var list<string>
     */
    private const BLOCK_SITES = [
        'BookDetailScreen.php',
        'DetailScreen.php',
        'PhotoViewerScreen.php',
    ];

    public function testNoScreenHandRollsAPlaceholderBlock(): void
    {
        $offenders = [];
        foreach (self::screenSources() as $path) {
            $src = (string) file_get_contents($path);
            if (str_contains($src, "str_repeat('" . self::BASE_GLYPH . "'")) {
                $offenders[] = basename($path);
            }
        }

        self::assertSame(
            [],
            $offenders,
            'a dim placeholder block must draw through Skeleton::block() — the glyph, the faint '
            . 'style and the row math live once there [phlix-console-client__screens::S-screens-063]: '
            . implode(', ', $offenders),
        );
    }

    public function testTheImageSlotArmHasExactlyThePinnedConsumers(): void
    {
        $seen = [];
        foreach (self::screenSources() as $path) {
            if (self::callsStaticMethod((string) file_get_contents($path), 'Skeleton', 'block') !== []) {
                $seen[] = basename($path);
            }
        }
        sort($seen);

        $expected = self::BLOCK_SITES;
        sort($expected);

        self::assertSame(
            $expected,
            $seen,
            'the Skeleton::block() census drifted — a new image slot is legal but must be re-pinned '
            . 'here from the measured state, never left unpinned: ' . implode(', ', $seen),
        );
    }

    public function testEveryBodyArmHostIsAShimmerHost(): void
    {
        $offenders = [];
        foreach (self::screenSources() as $path) {
            $src = (string) file_get_contents($path);
            if (self::callsStaticMethod($src, 'Skeleton', 'bars') === []) {
                continue;
            }

            $implements = self::implementsList($src);
            if ($implements === null) {
                continue; // not a class declaration (the ShimmeringScreen trait's docblock)
            }
            foreach (['Loadable', 'Shimmering'] as $required) {
                if (!in_array($required, $implements, true)) {
                    $offenders[] = basename($path) . ' (bars() host without ' . $required . ')';
                }
            }
        }

        self::assertSame(
            [],
            $offenders,
            'a screen that renders the loading skeleton must be a shimmer host: implements Loadable '
            . '(the App ticks only while isLoading()) and Shimmering (the App owns the phase) '
            . '[phlix-console-client__screens::S-screens-063]: ' . implode(', ', $offenders),
        );
    }

    public function testTheSpinnerSeamStaysDead(): void
    {
        // Finding console-screens-065 billed src/Screen/Spinner.php as a dead
        // seam. It is not in the tree at this tip and never entered the
        // history; the acceptance "Spinner wired or deleted (zero dead seams)"
        // is already true, and this pin stops a re-introduction from passing
        // as a new idea.
        self::assertFileDoesNotExist(
            dirname(__DIR__, 3) . '/src/Screen/Spinner.php',
            'the placeholder idiom is Skeleton — a hand-rolled spinner class is the dead seam this step ruled out',
        );
    }

    /**
     * Every PHP file under src/Screen.
     *
     * @return list<string>
     */
    private static function screenSources(): array
    {
        $dir = dirname(__DIR__, 3) . '/src/Screen';
        if (!is_dir($dir)) {
            throw new RuntimeException('placeholder-idiom guard expects ' . $dir);
        }

        $files = [];
        $it = new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS);
        foreach (new RecursiveIteratorIterator($it) as $f) {
            if ($f->isFile() && $f->getExtension() === 'php') {
                $files[] = $f->getPathname();
            }
        }
        sort($files);
        if ($files === []) {
            throw new RuntimeException('src/Screen discovery broke — the guard would pass vacuously');
        }

        return $files;
    }

    /**
     * Line numbers of every `Class::method(` call outside comments.
     *
     * @return list<int>
     */
    private static function callsStaticMethod(string $source, string $class, string $method): array
    {
        $tokens = token_get_all($source);
        $n = count($tokens);
        $lines = [];

        for ($i = 0; $i < $n; $i++) {
            $t = $tokens[$i];
            if (!is_array($t) || $t[0] !== T_STRING || $t[1] !== $method) {
                continue;
            }

            $prev = self::prevSignificant($tokens, $i);
            if ($prev === null || !is_array($prev) || $prev[0] !== T_DOUBLE_COLON) {
                continue;
            }
            $owner = self::prevSignificant($tokens, $i - 1);
            if ($owner === null || $owner[0] !== T_STRING || $owner[1] !== $class) {
                continue;
            }

            $open = self::nextSignificant($tokens, $i);
            if ($open === null || $open !== '(') {
                continue; // a constant/reference, not a call
            }

            $lines[] = (int) $t[2];
        }

        return $lines;
    }

    /**
     * The class' `implements` list, or null when the file declares no class.
     *
     * @return list<string>|null
     */
    private static function implementsList(string $source): ?array
    {
        $tokens = token_get_all($source);
        $n = count($tokens);

        for ($i = 0; $i < $n; $i++) {
            if (is_array($tokens[$i]) && $tokens[$i][0] === T_CLASS) {
                // Skip `::class` / `Foo::class` constants.
                $prev = self::prevSignificant($tokens, $i);
                if ($prev !== null && is_array($prev) && $prev[0] === T_DOUBLE_COLON) {
                    continue;
                }

                for ($j = $i + 1; $j < $n; $j++) {
                    if (is_array($tokens[$j]) && $tokens[$j][0] === T_IMPLEMENTS) {
                        $names = [];
                        $depth = 0;
                        for ($k = $j + 1; $k < $n; $k++) {
                            $tk = $tokens[$k];
                            if ($tk === '{' && $depth === 0) {
                                break;
                            }
                            if ($tk === '(') {
                                $depth++;
                            } elseif ($tk === ')') {
                                $depth--;
                            }
                            if (is_array($tk) && $tk[0] === T_STRING) {
                                $names[] = $tk[1];
                            }
                        }

                        return $names;
                    }
                    if ($tokens[$j] === '{') {
                        return []; // a class with no implements clause
                    }
                }

                return [];
            }
        }

        return null;
    }

    /**
     * @param array<array{0: mixed}|string> $tokens
     * @return array{0: mixed}|string|null
     */
    private static function prevSignificant(array $tokens, int $from): array|string|null
    {
        for ($j = $from - 1; $j >= 0; $j--) {
            if (is_array($tokens[$j]) && in_array($tokens[$j][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            return $tokens[$j];
        }

        return null;
    }

    /**
     * @param array<array{0: mixed}|string> $tokens
     * @return array{0: mixed}|string|null
     */
    private static function nextSignificant(array $tokens, int $from): array|string|null
    {
        for ($j = $from + 1; $j < count($tokens); $j++) {
            if (is_array($tokens[$j]) && in_array($tokens[$j][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            return $tokens[$j];
        }

        return null;
    }
}
