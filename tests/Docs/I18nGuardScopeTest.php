<?php

/**
 * Pins the i18n hardcoded-string guard's scope against reality (review
 * phlix-console-screens-032): the guard once scanned a hand-maintained
 * 4-file list while docs/i18n.md advertised "a 3-file allowlist" and the
 * whole converted screen group shipped outside it — the ledger and the
 * enforcement drifted apart in both directions, silently.
 *
 * Two laws:
 *
 * 1. The guard's $files list equals the derived non-admin census EXACTLY:
 *    every non-admin src/Screen/*.php plus the two hand-converted src/Ui
 *    files (FilterBar, KeyReference). New screens are born inside the guard —
 *    extending it is deliberate work, not an omission. [S-admin-31] added the
 *    paired law for the admin group: $adminFiles holds migrated Admin*
 *    screens only, every entry is in the derived admin census, and the two
 *    lists stay disjoint — the S-admin-31 chain grows $adminFiles screen by
 *    screen while docs/i18n.md states the measured pending-admin flag counts.
 *    [S-shell-19] added a third group, $coreFiles: converted NON-screen core
 *    files (src/App.php) pulled into the net so display prose cannot hide
 *    outside every screen census; its entries must exist like the other
 *    groups' and its ratchet keeps face the same basename/reason laws.
 *    [S-playback-43] added a fourth group, $playbackFiles: the playback fleet
 *    (SyncPlay/Cast/Audio/Download service classes, the SyncPlay wire-error
 *    mapper, and the converted playback src/Ui widgets) behind the already
 *    census-pinned screens. It is pinned EXACT-equal to its derived census —
 *    new files under the playback roots are born inside the guard, which is
 *    the finding's answer to "the pinned list itself is the SPOF".
 * 2. Every $ratchetKeeps entry names a guard-listed file, and every kept
 *    value carries a non-empty reason. Keeps ratchet the guard down only
 *    with an explicit disclosure, and the guard itself fails on stale
 *    keeps (no longer matching any live literal) so the ledger cannot rot.
 *
 * The guard's own detection surface is pinned too: it must scan BOTH
 * quote forms and interpolated fragments — the single-quote-only filter
 * was how double-quoted display prose escaped the net for a whole era.
 * And [S-playback-046] the guard's EMITTED file/keep pair is pinned
 * against the dated snapshot in docs/i18n.md, so the census prose cannot
 * stale silently again the way "240 keeps / 118-file" did.
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Docs;

use PHPUnit\Framework\TestCase;
use RuntimeException;

final class I18nGuardScopeTest extends TestCase
{
    private const GUARD = 'scripts/check-i18n-hardcoded.php';

    /** src/Ui files converted by hand and kept in scope by name. */
    private const UI_ANCHORS = ['src/Ui/FilterBar.php', 'src/Ui/KeyReference.php'];

    /** Playback roots scanned wholesale, plus hand-pinned playback files outside them. */
    private const PLAYBACK_ROOTS = ['src/Api/SyncPlay', 'src/Api/Cast', 'src/Audio', 'src/Download'];
    private const PLAYBACK_ANCHORS = [
        'src/I18n/SyncPlayErrors.php',
        'src/Ui/SyncPlayModal.php',
        'src/Ui/SyncPlayOverlay.php',
        'src/Ui/AudioTrackList.php',
    ];

    /**
     * [S-playback-046] The guard run the dated snapshot in docs/i18n.md
     * names (2026-12-25): the pair the guard prints and both doc figures
     * must equal. Rotate deliberately with every scope/keep change.
     */
    private const PINNED_GUARD_FILES = 120;
    private const PINNED_GUARD_KEEPS = 257;

    public function testGuardFileListEqualsTheDerivedNonAdminScreenCensus(): void
    {
        self::assertSame(
            self::census(),
            self::guardFiles(),
            'the i18n guard file list drifted from the non-admin screen census — '
            . 'update scripts/check-i18n-hardcoded.php deliberately (new screens belong '
            . 'in the guard; removed ones leave only with the file itself).'
        );
    }

    public function testAdminScreensEnterGuardScopeOnlyViaTheAdminGroup(): void
    {
        foreach (self::guardFiles() as $file) {
            self::assertStringNotContainsString(
                'Screen/Admin',
                $file,
                'admin screens enter the guard through $adminFiles (their conversion-wave list) — '
                . 'pulling one into the non-admin $files census breaks both pins.'
            );
        }

        $admin = self::adminGuardFiles();
        self::assertNotEmpty(
            $admin,
            'the admin guard group is empty — the S-admin-31 chain pulls migrated Admin* '
            . 'screens into scope; a converted screen must never sit outside the net.'
        );

        $census = self::adminCensus();
        foreach ($admin as $file) {
            self::assertContains(
                $file,
                $census,
                "the admin guard group lists $file but it is not an Admin* src/Screen file on disk — "
                . 'update scripts/check-i18n-hardcoded.php deliberately with the rename/delete.'
            );
        }
    }

    /**
     * [S-shell-19] Third group: non-screen core files pinned one by one.
     * App.php's display prose is catalog-converted and the shell enters the
     * net through $coreFiles so it cannot sit outside both screen censuses;
     * additions are deliberate and its ratchet keeps face the same basename
     * and reason laws tested below.
     */
    public function testCoreFilesEnterGuardScopeOnlyViaTheCoreGroup(): void
    {
        $core = self::coreGuardFiles();
        self::assertNotEmpty(
            $core,
            'the core guard group is empty — [S-shell-19] pulled src/App.php into scope with '
            . 'the App shell display-prose conversion; core files must not fall outside the net.'
        );

        foreach (array_merge(self::guardFiles(), self::adminGuardFiles()) as $file) {
            self::assertNotContains(
                $file,
                $core,
                'the core guard group duplicates a screen file — a file belongs to exactly one group.'
            );
        }

        foreach ($core as $file) {
            self::assertStringNotContainsString(
                'src/Screen/',
                $file,
                '$coreFiles is for NON-screen core files — screens belong in the census-pinned groups.'
            );
        }
    }

    /**
     * [S-playback-43] Fourth group: the playback fleet behind the screens.
     * The guard's $playbackFiles list equals the derived playback census
     * EXACTLY (every .php under the four playback roots plus the named
     * anchors), so a new SyncPlay/Cast/Audio/Download file is born inside
     * the net — the pinned roster can no longer lag the group it protects.
     */
    public function testPlaybackFilesEnterGuardScopeOnlyViaThePlaybackCensus(): void
    {
        self::assertSame(
            self::playbackCensus(),
            self::playbackGuardFiles(),
            'the playback guard group drifted from the derived playback census — '
            . 'update scripts/check-i18n-hardcoded.php deliberately (new playback files '
            . 'are born in the guard; removed ones leave only with the file itself).'
        );

        $playback = self::playbackGuardFiles();
        self::assertNotEmpty($playback, 'the playback guard group is empty — [S-playback-43] enrolled the fleet.');

        foreach (array_merge(self::guardFiles(), self::adminGuardFiles(), self::coreGuardFiles()) as $file) {
            self::assertNotContains(
                $file,
                $playback,
                'the playback guard group duplicates a file from another group — a file belongs to exactly one group.'
            );
        }

        foreach ($playback as $file) {
            self::assertStringNotContainsString(
                'src/Screen/',
                $file,
                '$playbackFiles is for the NON-screen playback fleet — screens belong in the census-pinned groups.'
            );
        }
    }

    public function testEveryGuardListedFileExists(): void
    {
        foreach ([...self::guardFiles(), ...self::adminGuardFiles(), ...self::coreGuardFiles(), ...self::playbackGuardFiles()] as $file) {
            self::assertFileExists(self::repoRoot() . '/' . $file, "guard lists $file but it is gone");
        }
    }

    public function testGuardScansBothQuoteFormsAndInterpolatedFragments(): void
    {
        $source = self::guardSource();

        self::assertStringContainsString(
            'T_ENCAPSED_AND_WHITESPACE',
            $source,
            'the guard no longer scans interpolated (double-quoted) string fragments — '
            . 'that surface shipped display prose the single-quote-only era never saw.'
        );
        self::assertStringNotContainsString(
            "\$raw[0] !== \"'\"",
            $source,
            'the single-quote-only filter is back; the guard must scan both quote forms.'
        );
    }

    public function testEveryRatchetKeepNamesAGuardedListedFile(): void
    {
        $listed = array_map('basename', [...self::guardFiles(), ...self::adminGuardFiles(), ...self::coreGuardFiles(), ...self::playbackGuardFiles()]);

        foreach (self::keeps() as $file => $entries) {
            self::assertContains(
                $file,
                $listed,
                "ratchet keep for $file names a file outside the guard's scope — "
                . 'the keep ledger and the scan scope must move together.'
            );
        }
    }

    public function testEveryRatchetKeepCarriesAReason(): void
    {
        foreach (self::keeps() as $file => $entries) {
            self::assertNotEmpty($entries, "keep block for $file is empty — delete it.");
            foreach ($entries as $value => $reason) {
                self::assertNotSame('', $value, "empty keep value in $file");
                self::assertIsString($reason);
                self::assertNotSame(
                    '',
                    trim((string) $reason),
                    "keep '" . $value . "' in $file has no disclosure reason — "
                    . 'every ratcheted literal needs a stated why.'
                );
            }
        }
    }

    public function testTheRatchetKeepsBlockIsNotVacuous(): void
    {
        $total = 0;
        foreach (self::keeps() as $entries) {
            $total += count($entries);
        }
        self::assertGreaterThan(
            0,
            $total,
            'the guard carries no ratchet keeps at all — if the converted screens really '
            . 'went to zero disclosed literals, drop the block and say so in docs/i18n.md.'
        );
    }

    /**
     * [S-playback-046, console-playback-056] The guard's EMITTED counts are
     * pinned: docs/i18n.md carries a dated, forward-only snapshot of the
     * guard run, and this test executes the guard and reddens when its
     * printed file/keep pair moves, or when the doc prose rotates to a
     * different pair. The drift this closes: the finding measured the prose
     * claiming "240 keeps / 118-file" against a live 120/247, the S-cononce-013
     * rotation moved the prose to 120/251 without a pin, and S-playback-045
     * then added four keeps (live 255) leaving the doc at 251 again — a
     * snapshot with no pin re-stales within one wave.
     */
    public function testGuardEmittedCountsMatchThePinnedSnapshotAndDocs(): void
    {
        exec(
            escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(self::repoRoot() . '/' . self::GUARD) . ' 2>&1',
            $lines,
            $status
        );
        $output = implode("\n", $lines);
        self::assertSame(
            0,
            $status,
            "the i18n guard is failing at this tip, so it emits no counts to pin:\n" . $output
        );

        self::assertSame(
            1,
            preg_match('/\((\d+) files, (\d+) disclosed ratchet keeps\)/', $output, $m),
            'the guard no longer prints a "(N files, M disclosed ratchet keeps)" summary — '
            . 'update this pin, the guard and the dated totals in docs/i18n.md together.'
        );
        self::assertSame(
            self::PINNED_GUARD_FILES,
            (int) $m[1],
            'the guard now scans ' . $m[1] . ' files but the pin says ' . self::PINNED_GUARD_FILES
            . ' — a scope change must rotate PINNED_GUARD_FILES and both dated docs/i18n.md totals '
            . 'in the same commit (see the "Regenerate after scope changes" note).'
        );
        self::assertSame(
            self::PINNED_GUARD_KEEPS,
            (int) $m[2],
            'the guard now emits ' . $m[2] . ' disclosed keeps but the pin says ' . self::PINNED_GUARD_KEEPS
            . ' — enroll/retire work must rotate PINNED_GUARD_KEEPS and both dated docs/i18n.md '
            . 'totals (and the run date) in the same commit.'
        );

        $docs = file_get_contents(self::repoRoot() . '/docs/i18n.md');
        self::assertIsString($docs, 'docs/i18n.md is unreadable — the pinned census snapshot lives there.');
        self::assertStringContainsString(
            sprintf('%d files / %d disclosed keeps', self::PINNED_GUARD_FILES, self::PINNED_GUARD_KEEPS),
            $docs,
            'the Converted Files scope sentence drifted from the guard run this test pins — '
            . 'rotate the dated figures in docs/i18n.md to the live pair.'
        );
        self::assertStringContainsString(
            sprintf(
                'emits %d disclosed keeps over the %d-file scope',
                self::PINNED_GUARD_KEEPS,
                self::PINNED_GUARD_FILES
            ),
            $docs,
            'the Guard Keeps ledger row drifted from the guard run this test pins — '
            . 'rotate the dated figures in docs/i18n.md to the live pair; both doc spots must '
            . 'name the same run.'
        );
    }

    /** @return list<string> repo-relative paths, sorted */
    private static function census(): array
    {
        $files = [];
        foreach (glob(self::repoRoot() . '/src/Screen/*.php') ?: [] as $path) {
            if (preg_match('/^Admin/', basename($path)) === 1) {
                continue;
            }
            $files[] = 'src/Screen/' . basename($path);
        }
        foreach (self::UI_ANCHORS as $ui) {
            $files[] = $ui;
        }
        sort($files);

        return $files;
    }

    /** @return list<string> guard $files entries, sorted */
    private static function guardFiles(): array
    {
        $files = self::depth1Strings('$files');
        if ($files === []) {
            throw new RuntimeException('could not parse a $files list from ' . self::GUARD);
        }
        if (count(array_unique($files)) !== count($files)) {
            throw new RuntimeException('guard $files list contains duplicates');
        }
        sort($files);

        return $files;
    }

    /** @return list<string> derived Admin* src/Screen census, sorted */
    private static function adminCensus(): array
    {
        $files = [];
        foreach (glob(self::repoRoot() . '/src/Screen/Admin*.php') ?: [] as $path) {
            $files[] = 'src/Screen/' . basename($path);
        }
        sort($files);

        return $files;
    }

    /** @return list<string> guard $adminFiles entries, sorted */
    private static function adminGuardFiles(): array
    {
        $files = self::depth1Strings('$adminFiles');
        if ($files === []) {
            throw new RuntimeException('could not parse a $adminFiles list from ' . self::GUARD);
        }
        if (count(array_unique($files)) !== count($files)) {
            throw new RuntimeException('guard $adminFiles list contains duplicates');
        }
        sort($files);

        return $files;
    }

    /** @return list<string> guard $coreFiles entries, sorted */
    private static function coreGuardFiles(): array
    {
        $files = self::depth1Strings('$coreFiles');
        if (count(array_unique($files)) !== count($files)) {
            throw new RuntimeException('guard $coreFiles list contains duplicates');
        }
        sort($files);

        return $files;
    }

    /** @return list<string> derived playback census (roots + anchors), sorted */
    private static function playbackCensus(): array
    {
        $files = [];
        foreach (self::PLAYBACK_ROOTS as $root) {
            foreach (glob(self::repoRoot() . '/' . $root . '/*.php') ?: [] as $path) {
                $files[] = $root . '/' . basename($path);
            }
        }
        foreach (self::PLAYBACK_ANCHORS as $anchor) {
            $files[] = $anchor;
        }
        sort($files);

        return $files;
    }

    /** @return list<string> guard $playbackFiles entries, sorted */
    private static function playbackGuardFiles(): array
    {
        $files = self::depth1Strings('$playbackFiles');
        if ($files === []) {
            throw new RuntimeException('could not parse a $playbackFiles list from ' . self::GUARD);
        }
        if (count(array_unique($files)) !== count($files)) {
            throw new RuntimeException('guard $playbackFiles list contains duplicates');
        }
        sort($files);

        return $files;
    }

    /** @return array<string, array<string, string>> basename => [value => reason] */
    private static function keeps(): array
    {
        $tokens = token_get_all(self::guardSource());
        $start = self::assignmentStart($tokens, '$ratchetKeeps');
        $keeps = [];
        $depth = 0;
        $pendingFile = null;

        for ($i = $start; $i < count($tokens); $i++) {
            $token = $tokens[$i];
            if ($token === '[') {
                $depth++;
                continue;
            }
            if ($token === ']') {
                $depth--;
                if ($depth === 0) {
                    break;
                }
                if ($depth === 1) {
                    $pendingFile = null;
                }
                continue;
            }
            if ($depth === 1 && is_array($token) && $token[0] === T_CONSTANT_ENCAPSED_STRING) {
                $next = self::nextMeaningful($tokens, $i);
                if (is_array($next) && $next[0] === T_DOUBLE_ARROW) {
                    $pendingFile = self::decode($token[1]);
                    $keeps[$pendingFile] ??= [];
                }
                continue;
            }
            if ($depth === 2 && $pendingFile !== null && is_array($token) && $token[0] === T_CONSTANT_ENCAPSED_STRING) {
                $arrow = self::nextMeaningfulIndex($tokens, $i);
                if ($arrow !== null && is_array($tokens[$arrow]) && $tokens[$arrow][0] === T_DOUBLE_ARROW) {
                    $value = self::decode($token[1]);
                    $reasonIndex = self::nextMeaningfulIndex($tokens, $arrow);
                    $keeps[$pendingFile][$value] = $reasonIndex !== null
                        && is_array($tokens[$reasonIndex])
                        && $tokens[$reasonIndex][0] === T_CONSTANT_ENCAPSED_STRING
                        ? self::decode($tokens[$reasonIndex][1]) : '';
                }
            }
        }

        if ($keeps === []) {
            throw new RuntimeException('could not parse a $ratchetKeeps map from ' . self::GUARD);
        }

        return $keeps;
    }

    /** @return list<string> depth-1 string literals of a $varName = [ ... ]; block */
    private static function depth1Strings(string $varName): array
    {
        $tokens = token_get_all(self::guardSource());
        $start = self::assignmentStart($tokens, $varName);
        $out = [];
        $depth = 0;

        for ($i = $start; $i < count($tokens); $i++) {
            $token = $tokens[$i];
            if ($token === '[') {
                $depth++;
                continue;
            }
            if ($token === ']') {
                if (--$depth === 0) {
                    break;
                }
                continue;
            }
            if ($depth === 1 && is_array($token) && $token[0] === T_CONSTANT_ENCAPSED_STRING) {
                $out[] = self::decode($token[1]);
            }
        }

        return $out;
    }

    /** @param array<int, array{int,string,int}|string> $tokens @return int index just after `=` */
    private static function assignmentStart(array $tokens, string $varName): int
    {
        foreach ($tokens as $i => $token) {
            if (is_array($token) && $token[0] === T_VARIABLE && $token[1] === $varName) {
                for ($j = $i + 1; $j < count($tokens); $j++) {
                    if ($tokens[$j] === '=') {
                        return $j + 1;
                    }
                }
            }
        }
        throw new RuntimeException("$varName not found in " . self::GUARD);
    }

    /** @param array<int, array{int,string,int}|string> $tokens */
    private static function nextMeaningful(array $tokens, int $from): array|string|null
    {
        $index = self::nextMeaningfulIndex($tokens, $from);
        return $index === null ? null : $tokens[$index];
    }

    /** @param array<int, array{int,string,int}|string> $tokens @return int|null */
    private static function nextMeaningfulIndex(array $tokens, int $from): ?int
    {
        for ($i = $from + 1; $i < count($tokens); $i++) {
            if (is_array($tokens[$i]) && $tokens[$i][0] === T_WHITESPACE) {
                continue;
            }
            return $i;
        }
        return null;
    }

    /** Decode a literal's token text the way the guard does. */
    private static function decode(string $raw): string
    {
        return stripcslashes(substr($raw, 1, -1));
    }

    private static function guardSource(): string
    {
        $source = file_get_contents(self::repoRoot() . '/' . self::GUARD);
        if ($source === false) {
            throw new RuntimeException('cannot read ' . self::GUARD);
        }
        return $source;
    }

    private static function repoRoot(): string
    {
        return dirname(__DIR__, 2);
    }
}
