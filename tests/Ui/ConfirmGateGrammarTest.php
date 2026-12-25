<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

/**
 * The confirm-gate grammar law [S-cadmin-009 / review console-admin-014].
 *
 * One grammar, mechanically enforced across src/Screen:
 *  1. PRECEDENCE — while a gate is armed it owns the keys: every gate screen
 *     must consult its pending slot BEFORE its back-nav (Esc/q) binding, so
 *     the gate's cancel arm is the path, not a belt. Drift pinned: the
 *     restart screen used to consume Escape/q even while armed.
 *  2. NO HAND-ROLLED y/n ARMS — no admin screen may compare `rune === 'y'`
 *     outside Ui/ConfirmGate. Drift pinned: the plugin-catalog screen used to
 *     re-implement the state machine twice.
 *  3. ONE STRAY/BACKSPACE POLICY — the per-screen `cancelOnStray` and
 *     `allowsBackspace` dials are gone from src/: a stray key is ignored (the
 *     gate stays armed, no request), and every typed gate edits its buffer
 *     with Backspace.
 *  4. GATE COVERAGE (TEST-003 census) — every destructive admin rail call
 *     site must sit on a method reachable ONLY through a gate fire path (the
 *     `onFire:` closures). A new mutation dispatched without arming a gate
 *     first reddens this suite.
 *
 * Doctrine, per DiagnosticsCurlGuardTest: the census is DERIVED from the code
 * (token_get_all over src/Screen), never restated from prose; the floors keep
 * a silently-broken walk from passing by vacuity.
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Ui;

use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ConfirmGateGrammarTest extends TestCase
{
    /**
     * Destructive-rail verbs [console-admin-014/015/016/036 family]: a client
     * call whose method name contains one of these severs data or access.
     * `disable` is deliberately NOT in the list: enable/disable is the
     * state-transition toggle rail the review family ruled defensible
     * (console-admin-015); the tunnel-severing rails among them
     * (relay/port-forward disable, user disable, auth-provider disable) are
     * gated by their own rows and stay gated — dropping the verb only
     * narrows this scanner's coverage, never widens an exception.
     */
    private const DESTRUCTIVE_VERB_RE = '~\$this->(?:admin|hub|client)->[a-zA-Z_]*'
        . '(?:delete|remove|uninstall|unenroll|release|reset|merge|restart|prune|revoke)[a-zA-Z_]*\(~i';

    /** Sites the walk must find at minimum — a silent parse break reddens. */
    private const DESTRUCTIVE_SITE_FLOOR = 15;

    // ---- law 1: precedence — the armed gate owns the keys -------------------

    public function testEveryGateScreenConsultsTheArmedGateBeforeBackNav(): void
    {
        $offenders = [];
        foreach (self::gateScreenFiles() as $file) {
            $lines = self::readLines($file);

            $guardLine = null;
            $navLine = null;
            foreach ($lines as $i => $line) {
                $lineNo = $i + 1;
                if ($guardLine === null && preg_match('~pending[A-Za-z]*\s*!==\s*null~', $line) === 1) {
                    $guardLine = $lineNo;
                }
                if ($navLine === null && str_contains($line, 'new NavigateBackMsg')) {
                    $navLine = $lineNo;
                }
            }

            // A screen that never navigates back carries no precedence risk.
            if ($navLine === null || $guardLine === null) {
                continue;
            }
            if ($navLine < $guardLine) {
                $offenders[] = basename($file) . ": back-nav at :{$navLine} runs before "
                    . "the armed-gate check at :{$guardLine}";
            }
        }

        self::assertSame(
            [],
            $offenders,
            'armed-key precedence violated [S-cadmin-009] — while a gate is armed it owns the keys, '
            . 'so the pending-gate check must come BEFORE the Esc/q back-nav: ' . implode('; ', $offenders),
        );
    }

    // ---- law 2: no hand-rolled y/n arms outside the gate ---------------------

    public function testNoAdminScreenHandRollsAYnConfirmArm(): void
    {
        $offenders = [];
        foreach (self::adminScreenFiles() as $file) {
            foreach (self::readLines($file) as $i => $line) {
                if (preg_match("~rune\s*===\s*'y'~", $line) === 1 && !self::isCommentLine($line)) {
                    $offenders[] = basename($file) . ':' . ($i + 1);
                }
            }
        }

        self::assertSame(
            [],
            $offenders,
            "hand-rolled `rune === 'y'` confirm arms [console-admin-014] — arm a ConfirmGate "
            . '(yesNo/typedAutoFire/typedEnter) and route keys through handleKey(): ' . implode(', ', $offenders),
        );
    }

    // ---- law 3: one stray/backspace policy, no per-screen dials -------------

    public function testTheStrayAndBackspaceDialsAreGone(): void
    {
        $offenders = [];
        $files = array_merge(
            self::phpFilesUnder(self::srcDir() . '/Screen'),
            [self::srcDir() . '/Ui/ConfirmGate.php'],
        );
        foreach ($files as $file) {
            foreach (self::readLines($file) as $i => $line) {
                if (preg_match('~cancelOnStray|allowsBackspace~', $line) === 1 && !self::isCommentLine($line)) {
                    $offenders[] = basename($file) . ':' . ($i + 1);
                }
            }
        }

        self::assertSame(
            [],
            $offenders,
            'the per-screen stray/backspace dials are retired [S-cadmin-009]: one stray policy '
            . '(a stray key is ignored, the gate stays armed) and one backspace policy '
            . '(every typed gate edits) live in Ui/ConfirmGate itself',
        );
    }

    // ---- law 4: destructive rails are reachable only through the gate -------

    public function testEveryDestructiveAdminRailIsReachableOnlyThroughTheGateFirePath(): void
    {
        $sites = [];
        $ungated = [];
        foreach (self::adminScreenFiles() as $file) {
            $methods = self::methodMap($file);
            self::assertNotEmpty($methods, basename($file) . ': the token walk parsed no methods');

            $roots = self::gateFireRoots($file);
            $edges = self::callEdges($methods, $file);
            $reachable = self::reachableFrom(array_keys($methods), $roots, $edges);

            foreach (self::readLines($file) as $i => $line) {
                if (preg_match(self::DESTRUCTIVE_VERB_RE, $line) !== 1) {
                    continue;
                }
                $lineNo = $i + 1;
                $sites[] = basename($file) . ':' . $lineNo;

                $owner = null;
                foreach ($methods as $name => $span) {
                    if ($span[0] <= $lineNo && $lineNo <= $span[1]) {
                        $owner = $name;
                        break;
                    }
                }
                if ($owner === null || !in_array($owner, $reachable, true)) {
                    $ungated[] = basename($file) . ':' . $lineNo
                        . ' (' . ($owner === null ? 'top-level' : "\$this->{$owner}()")
                        . ' is not reachable from any onFire: closure)';
                }
            }
        }

        self::assertGreaterThanOrEqual(
            self::DESTRUCTIVE_SITE_FLOOR,
            count($sites),
            'the destructive-rail census collapsed below ' . self::DESTRUCTIVE_SITE_FLOOR
            . ' sites (seen: ' . count($sites) . ') — the walk broke or the rails moved shape; '
            . 'adjust the census deliberately, never by accident',
        );

        self::assertSame(
            [],
            $ungated,
            'a destructive admin rail is reachable WITHOUT a pending confirm gate [TEST-003 census, '
            . 'console-admin-014] — arm a ConfirmGate and dispatch the mutation from its fire path: '
            . implode('; ', $ungated),
        );
    }

    public function testEveryGateScreenCarriesAFireRoot(): void
    {
        $vacuous = [];
        foreach (self::gateScreenFiles() as $file) {
            if (self::gateFireRoots($file) === []) {
                $vacuous[] = basename($file);
            }
        }

        self::assertSame(
            [],
            $vacuous,
            'gate screens whose handleKey() call carries no `onFire:` closure — the fire-path census '
            . 'would pass by vacuity: ' . implode(', ', $vacuous),
        );
    }

    // ---- walk helpers --------------------------------------------------------

    /**
     * Named methods of a screen file: name => [firstLine, lastLine].
     *
     * @return array<string, array{0: int, 1: int}>
     */
    private static function methodMap(string $path): array
    {
        $src = file_get_contents($path);
        if ($src === false) {
            throw new RuntimeException('unreadable ' . $path);
        }
        $tokens = token_get_all($src);
        $methods = [];
        $count = count($tokens);
        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            if (!is_array($token) || $token[0] !== T_FUNCTION) {
                continue;
            }
            // Named function only — skip closures (next non-whitespace is '(').
            $j = $i + 1;
            while ($j < $count && is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) {
                $j++;
            }
            if ($j >= $count || !is_array($tokens[$j]) || $tokens[$j][0] !== T_STRING) {
                continue;
            }
            $name = $tokens[$j][1];
            $declLine = $tokens[$j][2];

            // Body span: from the first '{' after the name to its match.
            $k = $j;
            while ($k < $count && !self::isBraceOpener($tokens[$k])) {
                $k++;
            }
            if ($k >= $count) {
                continue; // no body found — never treat the whole file as its span
            }
            $depth = 0;
            $end = $k;
            $curLine = $declLine;
            for (; $end < $count; $end++) {
                if (is_array($tokens[$end])) {
                    $curLine = $tokens[$end][2];
                }
                if (self::isBraceOpener($tokens[$end])) {
                    $depth++;
                } elseif ($tokens[$end] === '}') {
                    $depth--;
                    if ($depth === 0) {
                        break;
                    }
                }
            }
            // The closing '}' is a scalar token; its line is the line of the
            // token that follows it (the newline whitespace starts there).
            $after = $end + 1;
            $endLine = $after < $count && is_array($tokens[$after]) ? $tokens[$after][2] : $curLine;
            // Keep the first definition if a name somehow repeats.
            $methods[$name] ??= [$declLine, $endLine];
        }

        return $methods;
    }

    /** A '{' block opener, including string-interpolation braces ("{$x}"). */
    private static function isBraceOpener(mixed $token): bool
    {
        if ($token === '{') {
            return true;
        }

        return is_array($token)
            && in_array($token[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true);
    }

    /**
     * Method names referenced from a screen's `onFire:` closure arguments —
     * the gate's fire roots. The window runs from each `onFire:` to the next
     * `onCancel:` (the named-argument order every call site uses), so only
     * fire-path calls seed the graph.
     *
     * @return list<string>
     */
    private static function gateFireRoots(string $path): array
    {
        $src = file_get_contents($path);
        if ($src === false) {
            throw new RuntimeException('unreadable ' . $path);
        }
        $roots = [];
        $offset = 0;
        while (($pos = strpos($src, 'onFire:', $offset)) !== false) {
            $end = strpos($src, 'onCancel:', $pos);
            $window = substr($src, $pos, $end === false ? 400 : min($end - $pos, 400));
            if (preg_match_all('~\$this->([a-zA-Z_]+)\(~', $window, $m) > 0) {
                /** @var array<int, string> $found */
                $found = $m[1];
                foreach ($found as $name) {
                    $roots[] = $name;
                }
            }
            $offset = $pos + 7;
        }

        return array_values(array_unique($roots));
    }

    /**
     * `$this->X(` call edges inside each named method's line span.
     *
     * @param array<string, array{0: int, 1: int}> $methods
     *
     * @return array<string, list<string>>
     */
    private static function callEdges(array $methods, string $path): array
    {
        $lines = self::readLines($path);
        $edges = [];
        foreach ($methods as $name => [$start, $end]) {
            $found = [];
            for ($i = $start - 1; $i < min($end, count($lines)); $i++) {
                if (preg_match_all('~\$this->([a-zA-Z_]+)\(~', $lines[$i], $m) > 0) {
                    /** @var array<int, string> $calls */
                    $calls = $m[1];
                    foreach ($calls as $call) {
                        $found[$call] = true;
                    }
                }
            }
            $edges[$name] = array_keys($found);
        }

        return $edges;
    }

    /**
     * Transitive closure of the call graph from the fire roots.
     *
     * @param list<string>                $known named methods of the file
     * @param list<string>                $roots
     * @param array<string, list<string>> $edges
     *
     * @return list<string>
     */
    private static function reachableFrom(array $known, array $roots, array $edges): array
    {
        $seen = [];
        $queue = $roots;
        while ($queue !== []) {
            $name = (string) array_shift($queue);
            if (isset($seen[$name]) || !in_array($name, $known, true)) {
                continue;
            }
            $seen[$name] = true;
            foreach ($edges[$name] ?? [] as $edge) {
                $queue[] = $edge;
            }
        }

        return array_keys($seen);
    }

    /** @return list<string> every gate-hosting screen file under src/Screen */
    private static function gateScreenFiles(): array
    {
        $files = [];
        foreach (glob(self::srcDir() . '/Screen/*.php') ?: [] as $file) {
            $src = (string) file_get_contents($file);
            if (str_contains($src, 'ConfirmGate::') || str_contains($src, 'use HostsConfirmGate')) {
                $files[] = $file;
            }
        }
        self::assertNotEmpty($files, 'the gate-screen walk found no gate screens — the walk broke');

        return $files;
    }

    /** @return list<string> every admin screen file under src/Screen */
    private static function adminScreenFiles(): array
    {
        $files = glob(self::srcDir() . '/Screen/Admin*.php') ?: [];
        self::assertNotEmpty($files, 'the admin-screen walk found nothing — src/Screen moved shape');

        return $files;
    }

    /** @return list<string> */
    private static function phpFilesUnder(string $dir): array
    {
        $it = new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS);
        $files = [];
        foreach ($it as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }
        sort($files);

        return $files;
    }

    /** @return list<string> */
    private static function readLines(string $path): array
    {
        $lines = file($path);
        if ($lines === false) {
            throw new RuntimeException('unreadable ' . $path);
        }

        return $lines;
    }

    private static function isCommentLine(string $line): bool
    {
        $t = ltrim($line);

        return str_starts_with($t, '*') || str_starts_with($t, '//') || str_starts_with($t, '/*');
    }

    private static function srcDir(): string
    {
        return dirname(__DIR__, 2) . '/src';
    }
}
