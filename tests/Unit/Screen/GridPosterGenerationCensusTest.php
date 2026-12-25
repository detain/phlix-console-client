<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Unit\Screen;

use Phlix\Console\Msg\GridPosterLoadedMsg;
use PHPUnit\Framework\TestCase;

/**
 * [S-msg-008 / phlix-console-msg-008] generation-tag census for
 * `new GridPosterLoadedMsg(...)` call sites in src/.
 *
 * The carrier's `$generation` is the supersession tag: a screen mid-supersession
 * (a new query applied while a poster load was in flight) refuses stale art by
 * comparing it against its live sweep generation [phlix-console-screens-025].
 * While the parameter was `?int $generation = null` the tag could be left out —
 * and the consumer's "no tag means current" reading made that omission FAIL
 * OPEN: an untagged poster painted the new query's card and its digest poisoned
 * the ImageLayer keep-set. Three of the five producers were in exactly that
 * state when the finding was raised (Books, Photos, PhotoAlbum).
 *
 * Two arms, because the cure has two halves:
 *  1. the type law — the carrier's `$generation` is a REQUIRED, non-nullable
 *     int, so a construction that omits it is an ArgumentCountError rather than
 *     a silently-null tag (the carrier cannot drift back to optional);
 *  2. the call-site census — every `new GridPosterLoadedMsg(` under src/ passes
 *     a third positional argument that is a generation expression (it names the
 *     generation, and is not the `null` literal). This is the arm that convicts
 *     the pre-S-msg-008 Books/Photos/PhotoAlbum form, which did compile: it
 *     passed four arguments with the tag defaulted and `imageId` in the third
 *     slot, so a bare argument-count check would miss it — the tag SLOT must
 *     itself carry a generation.
 *
 * The scan is token-level (matching the ScreensNeverCarryRouteLiteralsTest
 * idiom): it walks the argument list of each construction, splitting on
 * top-level commas only, so a nested `fn () => ...` or array literal cannot
 * fake an argument count. Comments and docblocks are exempt because the scan
 * reads code tokens, not lines.
 */
final class GridPosterGenerationCensusTest extends TestCase
{
    /**
     * Measured census of `new GridPosterLoadedMsg(` sites in src/ at this
     * landing: 5 (LibraryScreen, SearchScreen, BooksScreen, PhotosScreen,
     * PhotoAlbumScreen). The floor is a non-vacuity pin — if the carrier is
     * renamed away or the producers move out from under the scan, the empty
     * census would otherwise pass on nothing.
     */
    private const MIN_PRODUCER_SITES = 5;

    public function testTheCarrierGenerationParameterIsRequiredAndNonNullable(): void
    {
        $parameter = (new \ReflectionClass(GridPosterLoadedMsg::class))->getConstructor()?->getParameters();
        self::assertNotNull($parameter, 'GridPosterLoadedMsg has a constructor to inspect');

        $generation = null;
        foreach ($parameter as $p) {
            if ($p->getName() === 'generation') {
                $generation = $p;
                break;
            }
        }
        self::assertNotNull($generation, 'the carrier declares a $generation parameter');

        self::assertFalse(
            $generation->isOptional(),
            'a poster dispatched inside a generation-tracking screen cannot omit its tag — '
                . '$generation must be a required parameter [phlix-console-msg-008]'
        );
        self::assertTrue(
            $generation->getType() instanceof \ReflectionNamedType && !$generation->getType()->allowsNull(),
            '$generation must be a non-nullable int: a null tag is the fail-open reading the '
                . 'finding raised [phlix-console-msg-008]'
        );
    }

    public function testEverySrcProducerPassesALiveGeneration(): void
    {
        $sites = self::scanSites(self::srcFiles());

        self::assertGreaterThanOrEqual(
            self::MIN_PRODUCER_SITES,
            count($sites),
            'the producer census collapsed — the guard would pass vacuously',
        );

        $untagged = [];
        foreach ($sites as $site) {
            $tag = $site['generationArg'];
            if ($tag === null) {
                $untagged[] = $site['label'] . ' (passed ' . $site['argCount'] . ' args — the tag slot is empty)';
            } elseif ($tag === 'null') {
                $untagged[] = $site['label'] . ' (passes the null literal as its generation)';
            } elseif (!self::isGenerationExpr($tag)) {
                $untagged[] = $site['label'] . " (tag slot is `{$tag}`, not a generation)";
            }
        }

        self::assertSame(
            [],
            $untagged,
            'a GridPosterLoadedMsg producer dispatches without a live generation tag — the consumer '
                . 'treats an untagged poster as current, so the stale cover lands on the new query\'s '
                . 'card and poisons the keep-set: capture $this->sweep->generation() at dispatch time '
                . 'and pass it as the third argument [phlix-console-msg-008]: ' . implode('; ', $untagged)
        );
    }

    /** The tag slot carries a generation expression when it names the generation. */
    private static function isGenerationExpr(string $arg): bool
    {
        return stripos($arg, 'generation') !== false;
    }

    public function testTheScannerConvictsAPlantedUntaggedConstruction(): void
    {
        // Non-vacuity control: the same token rule, run over a snippet that
        // mimics the pre-S-msg-008 BooksScreen form (four args, defaulted tag)
        // and an explicit-null form, must convict both and pass the tagged
        // form — otherwise a scanner change could silently empty the census
        // above while real producers still omit the tag.
        $planted = <<<'PHP'
            <?php
            // new GridPosterLoadedMsg(0, 'x', 1, 'd') in a comment is exempt
            $a = new GridPosterLoadedMsg($index, $result->marker, $result->imageId, $result->digest);
            $b = new GridPosterLoadedMsg($index, $result->marker, null, $result->imageId, $result->digest);
            $c = new GridPosterLoadedMsg($index, $result->marker, $generation, $result->imageId, $result->digest);
            $d = new GridPosterLoadedMsg(
                $index,
                $result->marker,
                $generation,
            );
            PHP;

        $sites = self::scanSitesString($planted, 'planted.php');

        self::assertCount(4, $sites, 'the scan sees all four planted constructions');
        self::assertSame(
            '$result->imageId',
            $sites[0]['generationArg'],
            'the four-arg pre-S-msg-008 form must land imageId in the tag slot (no generation)',
        );
        self::assertFalse(
            self::isGenerationExpr((string) $sites[0]['generationArg']),
            'the planted untagged form must convict: its tag slot names no generation'
        );
        self::assertSame('null', $sites[1]['generationArg'], 'an explicit null tag must convict');
        self::assertTrue(self::isGenerationExpr((string) $sites[2]['generationArg']), 'the inline tagged form must pass');
        self::assertTrue(self::isGenerationExpr((string) $sites[3]['generationArg']), 'the multi-line tagged form must pass');
    }

    /**
     * @return list<string> every PHP file under src/, recursively
     */
    private static function srcFiles(): array
    {
        $files = [];
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(dirname(__DIR__, 3) . '/src', \FilesystemIterator::SKIP_DOTS),
        );
        foreach ($it as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }
        sort($files);
        self::assertNotEmpty($files, 'src/ is not enumerable — wrong venue');

        return $files;
    }

    /**
     * @param list<string> $paths
     * @return list<array{label: string, argCount: int, generationArg: ?string}>
     */
    private static function scanSites(array $paths): array
    {
        $sites = [];
        foreach ($paths as $path) {
            $contents = file_get_contents($path);
            self::assertIsString($contents, "unreadable file {$path}");
            foreach (self::scanSitesString($contents, basename($path)) as $site) {
                $sites[] = $site;
            }
        }

        return $sites;
    }

    /**
     * Token-walk a source string and report every `new GridPosterLoadedMsg(`
     * construction: its line, its top-level argument count, and the trimmed
     * text of its third argument (the generation slot) or null when the call
     * passes fewer than three arguments.
     *
     * @return list<array{label: string, argCount: int, generationArg: ?string}>
     */
    private static function scanSitesString(string $source, string $label): array
    {
        $sites = [];
        $tokens = token_get_all($source);
        $count = count($tokens);

        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            if (!is_array($token) || $token[0] !== T_NEW) {
                continue;
            }

            // Next meaningful token must be the class-name T_STRING we care about.
            $name = null;
            for ($j = $i + 1; $j < $count; $j++) {
                $peek = $tokens[$j];
                if (is_array($peek) && $peek[0] === T_WHITESPACE) {
                    continue;
                }
                $name = is_array($peek) ? (string) $peek[1] : (string) $peek;
                $namePos = $j;
                break;
            }
            if ($name !== 'GridPosterLoadedMsg') {
                continue;
            }

            // Next meaningful token after the name must be '('.
            $open = null;
            for ($j = $namePos + 1; $j < $count; $j++) {
                $peek = $tokens[$j];
                if (is_array($peek) && $peek[0] === T_WHITESPACE) {
                    continue;
                }
                if ($peek === '(') {
                    $open = $j;
                }
                break;
            }
            self::assertNotNull($open, "{$label}: `new GridPosterLoadedMsg` without an argument list");

            [$args, $argCount] = self::readArgs($tokens, $open, $count);
            $line = is_array($tokens[$i]) ? $tokens[$i][2] : 0;

            $sites[] = [
                'label' => $label . ':' . $line,
                'argCount' => $argCount,
                'generationArg' => $argCount >= 3 ? $args[2] : null,
            ];
        }

        return $sites;
    }

    /**
     * Collect the top-level argument texts of the call whose '(' sits at $open.
     * Nested parens/brackets/braces increase the depth so their commas are not
     * argument separators.
     *
     * @param array<int, array{int, string, int}|string> $tokens
     * @return array{0: list<string>, 1: int} argument texts (trimmed) and the
     *             top-level argument count (0 for an empty list)
     */
    private static function readArgs(array $tokens, int $open, int $count): array
    {
        $args = [];
        $current = '';
        $depth = 0;

        for ($j = $open + 1; $j < $count; $j++) {
            $token = $tokens[$j];
            $text = is_array($token) ? $token[1] : $token;

            if ($depth === 0 && $text === ')') {
                break;
            }
            if ($text === '(' || $text === '[' || $text === '{') {
                $depth++;
            } elseif ($text === ')' || $text === ']' || $text === '}') {
                $depth--;
            }

            if ($depth === 0 && $text === ',') {
                $args[] = trim($current);
                $current = '';
                continue;
            }

            // Keep only what is needed to recognise the tag slot; whitespace
            // collapses, code tokens concatenate.
            if (is_array($token) && $token[0] === T_WHITESPACE) {
                if ($current !== '' && !str_ends_with($current, ' ')) {
                    $current .= ' ';
                }
                continue;
            }
            $current .= $text;
        }

        $last = trim($current);
        if ($last !== '') {
            $args[] = $last;
        }

        return [$args, count($args)];
    }
}
