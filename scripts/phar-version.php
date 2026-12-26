<?php

declare(strict_types=1);

/**
 * Read the PHLIX_VERSION stamp out of a built phar's bin/phlix entry.
 *
 * [review phlix-console-once-003, step S-cononce-003]. The release-tag job's
 * "Tag-vs-version consistency check" used to locate the stamp by iterating the
 * phar ROOT — `foreach (new Phar(...) as $file)` compared
 * $file->getFilename() to 'bin/phlix'. A root-level Phar iteration only yields
 * top-level entries: the `bin` DIRECTORY (whose filename is 'bin'), never the
 * nested 'bin/phlix' file. The comparison therefore never matched, the stamp
 * stayed 'not-found', and the gate rejected every correctly tagged build.
 *
 * The fix reads the entry directly through the phar:// stream wrapper and
 * regexes the constant — no root iteration. This file is the single source of
 * truth for that parse: .github/workflows/build.yml invokes the CLI below, and
 * tests/TagVersionConsistencyTest.php exercises phlixPharVersion() against a
 * fabricated bin/phlix content string and proves the old foreach shape was
 * broken on a nested entry.
 *
 * Usage:
 *   php scripts/phar-version.php <path-to-phar>
 *
 * Prints the extracted version, or "not-found" when the entry is missing or
 * carries no PHLIX_VERSION literal. Always exits 0: the caller (build.yml)
 * owns the comparison and its own exit code.
 */

/**
 * Parse the PHLIX_VERSION literal out of a bin/phlix content string.
 *
 * Accepts either quote style and optional surrounding whitespace, matching the
 * constant as bin/phlix declares it (`const PHLIX_VERSION = '1.0.0';`).
 *
 * @return string|null the version, or null when no stamp is present
 */
function phlixPharVersion(string $content): ?string
{
    if (preg_match('/PHLIX_VERSION\s*=\s*[\'"]([^\'"]+)[\'"]/', $content, $m) === 1) {
        return $m[1];
    }

    return null;
}

/**
 * Read the stamp from a phar at $pharPath via the phar:// stream wrapper.
 *
 * Direct entry read — deliberately NOT a root-level Phar iteration, which
 * cannot see the nested bin/phlix (the console-once-003 defect).
 */
function phlixPharVersionFromPhar(string $pharPath): ?string
{
    $content = @file_get_contents('phar://' . $pharPath . '/bin/phlix');
    if ($content === false) {
        return null;
    }

    return phlixPharVersion($content);
}

// CLI entry point only when this file is the running script, so a test that
// require_once()s it for the functions above produces no stray output.
if (PHP_SAPI === 'cli' && isset($argv[0]) && realpath($argv[0]) === realpath(__FILE__)) {
    echo (phlixPharVersionFromPhar($argv[1] ?? '') ?? 'not-found') . PHP_EOL;
}
