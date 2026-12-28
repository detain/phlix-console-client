<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Unit\Msg;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;

/**
 * Token-level catalog scanner for the Msg envelope family (the HOW behind
 * {@see MsgCatalogCrossReferenceTest}; the WHY lives there).
 *
 * Reconstruction rules, deliberately conservative — a token counted in more
 * places than it is used would make the harness blind, so each predicate is
 * the narrowest textual form that the codebase's real call shapes satisfy:
 * - EMITTED: `new X(` / `new \Phlix\Console\Msg\X(` (constructor sites, both
 *   short and fully-qualified) or a real `X::factory(...)` call (anything
 *   after `::` except `class` — ShowToastMsg ships via ::warning() et al.);
 * - HANDLED: `X::class` (the App::msgHandlers() dispatch keys) or
 *   `instanceof X` (the screen arms), in any src file OUTSIDE the carrier's
 *   own file — a class never counts as handled or emitted by itself;
 * - TEST-MENTIONED: code that touches the carrier under tests/ — `new X`,
 *   `->update(X` (both legs reused from the S-msg-16 dispatch-coverage
 *   regex, tests/Unit/AppDispatchMapTest.php), any static access `X::...`
 *   (`X::class` assertions, factory calls) or an `instanceof X` arm — never
 *   an import line or docblock prose [review console-msg-010], and never
 *   inside this harness's own two files (which list every class as data).
 *
 * Word-boundary safety: all 281 carriers end in `Msg`, the patterns anchor
 * with `\b` on the left and require `(`, `::`, `\b` or end-of-token on the
 * right, and the namespace-prefix group can only consume segments ending in
 * a backslash — so `NextUpFailedMsg` can never satisfy a probe for
 * `FailedMsg`-shaped suffixes and imports (`use ...\X;`) never masquerade
 * as emissions.
 *
 * Not a PHPUnit test class (no suffix match); autoloaded via composer's
 * dev PSR-4 map.
 */
final class MsgScanner
{
    /**
     * Every src/Msg class that implements the SugarCraft Msg contract.
     *
     * Reflection-backed on purpose: ShufflePlayMode lives in the same
     * directory but is an enum, and the interface check (not a name band)
     * is what keeps it out of the carrier census.
     *
     * @return list<string> sorted short class names
     */
    public static function carriers(string $msgDir): array
    {
        $names = [];
        foreach (glob($msgDir . '/*.php') ?: [] as $file) {
            $short = basename($file, '.php');
            $fqcn = 'Phlix\\Console\\Msg\\' . $short;
            if (!class_exists($fqcn) && !enum_exists($fqcn)) {
                continue;
            }
            if ((new ReflectionClass($fqcn))->implementsInterface('SugarCraft\\Core\\Msg')) {
                $names[] = $short;
            }
        }
        sort($names);
        return $names;
    }

    /**
     * Every PHP file under a directory, keyed by realpath, contents as value.
     *
     * @return array<string, string>
     */
    public static function phpFiles(string $dir): array
    {
        $files = [];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS)
        );
        foreach ($iterator as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $files[$file->getRealPath()] = (string)file_get_contents($file->getPathname());
            }
        }
        ksort($files);
        return $files;
    }

    /**
     * Per-carrier "some src site constructs it" map (see class header).
     *
     * @param array<string, string> $srcFiles
     * @param string $ownDir src/Msg directory (own-file exclusion anchor)
     * @param list<string> $names
     * @return array<string, bool>
     */
    public static function emittedMap(array $srcFiles, string $ownDir, array $names): array
    {
        $out = [];
        foreach ($names as $name) {
            $pattern = '/\bnew\s+\\\\?(?:[A-Za-z0-9_\\\\]*\\\\)?' . $name . '\s*\('
                . '|\b' . $name . '::(?!class\b)[A-Za-z_]/';
            $out[$name] = self::foundIn($srcFiles, $ownDir . '/' . $name . '.php', $pattern);
        }
        return $out;
    }

    /**
     * Per-carrier "some src site dispatches on it" map (see class header).
     *
     * @param array<string, string> $srcFiles
     * @param string $ownDir src/Msg directory (own-file exclusion anchor)
     * @param list<string> $names
     * @return array<string, bool>
     */
    public static function handledMap(array $srcFiles, string $ownDir, array $names): array
    {
        $out = [];
        foreach ($names as $name) {
            $pattern = '/\b' . $name . '::class\b'
                . '|\binstanceof\s+\\\\?(?:[A-Za-z0-9_\\\\]*\\\\)?' . $name . '\b/';
            $out[$name] = self::foundIn($srcFiles, $ownDir . '/' . $name . '.php', $pattern);
        }
        return $out;
    }

    /**
     * Per-carrier list of the src files OUTSIDE src/Msg that reference the
     * carrier in code — either wiring leg at once: an emission (`new X(` or
     * `X::factory(`) or a dispatch (`X::class`, `instanceof X`).
     *
     * [review console-msg-019] added this map. The Transcode/Transcoding
     * prefix split pin needs to know WHICH consumer owns a carrier, not merely that
     * some consumer exists: the emitted/handled booleans above answer the
     * wiring question and are structurally blind to the domain question. The
     * exclusion is the whole src/Msg tree rather than the carrier's own file
     * (as foundIn does) on purpose — a sibling envelope composing a carrier
     * is not the bounded context that consumes it. Word-boundary safety is
     * the same as the class header documents: imports (`use ...\X;`) and
     * docblock prose never satisfy these patterns.
     *
     * @param array<string, string> $srcFiles
     * @param string $ownDir src/Msg directory (consumer-exclusion anchor)
     * @param list<string> $names
     * @return array<string, list<string>> carrier short name => sorted consumer basenames
     */
    public static function consumerMap(array $srcFiles, string $ownDir, array $names): array
    {
        $out = [];
        $ownPrefix = rtrim($ownDir, '/') . '/';
        foreach ($names as $name) {
            $pattern = '/\bnew\s+\\\\?(?:[A-Za-z0-9_\\\\]*\\\\)?' . $name . '\s*\('
                . '|\b' . $name . '::[A-Za-z_]'
                . '|\binstanceof\s+\\\\?(?:[A-Za-z0-9_\\\\]*\\\\)?' . $name . '\b/';
            $found = [];
            foreach ($srcFiles as $path => $code) {
                if (str_starts_with($path, $ownPrefix)) {
                    continue;
                }
                if (preg_match($pattern, $code) === 1) {
                    $found[] = basename($path);
                }
            }
            sort($found);
            $out[$name] = array_values(array_unique($found));
        }
        return $out;
    }

    /**
     * Per-carrier "test code touches it" map, with the harness's own two
     * files removed so its data tables cannot vouch for themselves.
     *
     * [review console-msg-010] the probe is code patterns, not the bare
     * word: an import line or a docblock sentence used to count as coverage
     * (SessionStartedMsg's only occurrences under tests/ were its import in
     * AppTest.php and a prose mention in PlayerScreenTest.php), which made
     * arm (b) of the gate it feeds decorative. A carrier counts when a test
     * dispatches it (`new X` / `->update(X` — the S-msg-16 legs reused from
     * tests/Unit/AppDispatchMapTest.php), asserts on it statically
     * (`X::class`, a factory call) or arms on it (`instanceof X`).
     *
     * @param array<string, string> $testFiles
     * @param list<string> $names
     * @return array<string, bool>
     */
    public static function mentionedMap(array $testFiles, array $names): array
    {
        $haystack = self::harnessFree($testFiles);
        $out = [];
        foreach ($names as $name) {
            $pattern = '/(?:new\s+|->update\(\s*)(?:\\\\?[A-Za-z0-9_\\\\]*\\\\)?' . $name . '\b'
                . '|\b' . $name . '::(?:class\b|[a-z_])'
                . '|\binstanceof\s+\\\\?(?:[A-Za-z0-9_\\\\]*\\\\)?' . $name . '\b/';
            $found = false;
            foreach ($haystack as $code) {
                if (preg_match($pattern, $code) === 1) {
                    $found = true;
                    break;
                }
            }
            $out[$name] = $found;
        }
        return $out;
    }

    /**
     * Per-carrier "a test dispatches it" map: the S-msg-16 dispatch-site
     * regex (`new X` or `->update(X` with an optional namespace prefix,
     * tests/Unit/AppDispatchMapTest.php:241) run over every test file
     * outside this harness's own two. This is the real-coverage leg of the
     * carrier coverage gate [review console-msg-010]: the producer-side
     * idiom (run the async command, assert what landed) never constructs
     * the carrier itself, so "is an App dispatch key OR has a dispatch
     * site here" is what a carrier must satisfy to call itself tested.
     *
     * @param array<string, string> $testFiles
     * @param list<string> $names
     * @return array<string, bool>
     */
    public static function dispatchedMap(array $testFiles, array $names): array
    {
        $haystack = self::harnessFree($testFiles);
        $out = [];
        foreach ($names as $name) {
            $pattern = '/(?:new\s+|->update\(\s*)(?:\\\\?[A-Za-z0-9_\\\\]*\\\\)?' . $name . '\b/';
            $found = false;
            foreach ($haystack as $code) {
                if (preg_match($pattern, $code) === 1) {
                    $found = true;
                    break;
                }
            }
            $out[$name] = $found;
        }
        return $out;
    }

    /**
     * The test corpus minus this harness's own two files, which list every
     * carrier as data and so must never vouch for themselves.
     *
     * @param array<string, string> $testFiles
     * @return array<string, string>
     */
    private static function harnessFree(array $testFiles): array
    {
        $haystack = [];
        foreach ($testFiles as $path => $code) {
            if (basename($path) === 'MsgCatalogCrossReferenceTest.php' || basename($path) === 'MsgScanner.php') {
                continue;
            }
            $haystack[$path] = $code;
        }
        return $haystack;
    }

    /**
     * Screen/Ui classes imported by each src/Msg file (arm (d) evidence).
     *
     * @param array<string, string> $msgFiles realpath => contents
     * @return array<string, list<string>> basename => sorted FQCN list
     */
    public static function screenUiImports(array $msgFiles): array
    {
        $out = [];
        foreach ($msgFiles as $path => $code) {
            if (
                preg_match_all(
                    '/^use\s+(Phlix\\\\Console\\\\(?:Screen|Ui)\\\\[A-Za-z0-9_\\\\]+)\s*;/m',
                    $code,
                    $matches
                ) > 0
            ) {
                $found = $matches[1];
                sort($found);
                $out[basename($path, '.php')] = $found;
            }
        }
        return $out;
    }

    /**
     * @param array<string, string> $files
     */
    private static function foundIn(array $files, string $ownFile, string $pattern): bool
    {
        foreach ($files as $path => $code) {
            if ($path === $ownFile) {
                continue;
            }
            if (preg_match($pattern, $code) === 1) {
                return true;
            }
        }
        return false;
    }
}
