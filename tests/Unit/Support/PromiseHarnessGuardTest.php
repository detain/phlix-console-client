<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Unit\Support;

use FilesystemIterator;
use Phlix\Console\Tests\Support\PromiseHarness;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\TestCase;
use React\Promise\Deferred;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

/**
 * [S-screens-005] single-source guard for the shared promise harness.
 *
 * The await() helper was copy-pasted 108 times across tests/ and the copies
 * drifted into ~20 shapes; the dominant ones returned NULL when a promise
 * never settled, so a hung promise surfaced as a confusing type/null error
 * far from the hang (or passed outright). S-api-013 retired the whole family
 * into tests/Support/PromiseHarness.php — one runner that fails the test with
 * the timeout it tripped. That sweep is the estate's largest test-side
 * consolidation, and it is exactly the kind of cure that decays: PHP lets a
 * class re-declare a trait method, and the class copy silently SHADOWS the
 * shared body, so the next private await() variant can reintroduce the
 * null-on-timeout shape without touching the harness or reddening a single
 * existing test.
 *
 * Two pins, one law:
 *  1. The harness body is hashed method by method (visibility + signature +
 *     body tokens, comments and whitespace stripped — the same normalization
 *     ScreenConcernSingleSourceTest pins families with) and pinned. A
 *     deliberate change to the settle/timeout law rotates the pins from a
 *     measured walker run, never by hand.
 *  2. No other file under tests/ may define a member of the family — the
 *     retired names await()/awaitPromise() and the live harness names. Any
 *     definition is a private variant: in a class that uses the trait it
 *     shadows the shared body, and in one that does not it is a copy that
 *     starts drifting the day it lands.
 *
 * AdminDeadlineTest's runLoop() is the sanctioned sibling: it drives the loop
 * for a bounded spin a leg deliberately asserts against, not a promise to its
 * settle, so it is not a family member and stays out of the convict list.
 */
final class PromiseHarnessGuardTest extends TestCase
{
    use PromiseHarness;

    /**
     * The retired family names plus every member the shared harness owns.
     *
     * @var list<string>
     */
    private const FAMILY = [
        'await',
        'awaitPromise',
        'hAwait',
        'hResolve',
        'hReject',
        'hOutcome',
        'hMsg',
        'runUntilSettled',
        'timeoutReason',
    ];

    /**
     * Measured 12-hex body keys of the seven shared members at this landing.
     * Rotate from a measured walker red; do not hand-edit hashes.
     *
     * @var array<string, string>
     */
    private const PINNED = [
        'hAwait' => 'hAwait:237799464e59',
        'hResolve' => 'hResolve:f3a2b37ce79c',
        'hReject' => 'hReject:cb1bf716ca60',
        'hOutcome' => 'hOutcome:2e7f211d72eb',
        'hMsg' => 'hMsg:e4f26504ba94',
        'runUntilSettled' => 'runUntilSettled:c46c14f097ba',
        'timeoutReason' => 'timeoutReason:5ac5a57a45a4',
    ];

    /**
     * Non-vacuity floor for the tests/ walk (500 scannable .php files beside
     * this landing): a broken scan must convict, not pass on an empty list.
     */
    private const MIN_TEST_FILES = 450;

    public function testTheSharedHarnessBodyHashIsPinned(): void
    {
        $path = self::harnessPath();
        self::assertFileExists($path, 'the shared promise harness vanished — the suite lost its await()');

        self::assertSame(
            self::PINNED,
            self::methodKeys($path),
            'tests/Support/PromiseHarness.php drifted from its pinned body — a hung promise must fail '
            . 'the test with the timeout it tripped, never return a silent null; fold the change in '
            . 'deliberately and rotate the pins from a measured walker run, or restore the shared body',
        );
    }

    public function testNoTestFileDefinesAPrivateAwaitVariant(): void
    {
        $files = self::testFiles();
        self::assertGreaterThanOrEqual(
            self::MIN_TEST_FILES,
            count($files),
            'the tests/ census collapsed — the guard would pass vacuously',
        );

        $root = dirname(__DIR__, 3) . '/';
        $violations = [];
        foreach ($files as $file) {
            foreach (self::methodKeys($file) as $name => $key) {
                if (in_array($name, self::FAMILY, true)) {
                    $violations[] = str_replace($root, '', $file) . ' defines ' . $name . '() [' . $key . ']';
                }
            }
        }

        self::assertSame(
            [],
            $violations,
            'a tests/ file re-declares a harness family member — a class copy silently shadows the '
            . 'trait body and revives the null-on-timeout drift class S-api-013 retired: '
            . implode(', ', $violations),
        );
    }

    public function testTheScannerConvictsAPlantedPrivateAwaitCopy(): void
    {
        // Non-vacuity control: the same token walk over a snippet mimicking a
        // pre-S-api-013 copy must find both private members — otherwise a
        // scanner change could silently empty the census above while real
        // copies came back.
        $planted = <<<'PHP'
            <?php
            class DriftedCopy
            {
                private function await($promise, float $timeout = 2.0)
                {
                    return null;
                }

                private function hResolve($promise)
                {
                    return null;
                }
            }
            PHP;

        self::assertSame(
            ['await', 'hResolve'],
            array_keys(self::keysFromTokens(token_get_all($planted))),
            'the planted private copies must convict on both family names',
        );
    }

    public function testAPlantedRejectionSurfacesLoudlyNotAsASilentNull(): void
    {
        // The seat's acceptance clause, behaviourally: a planted rejecting
        // future fails the test instead of returning a silent null.
        $reason = new RuntimeException('planted-rejection');

        // hAwait: the rejection Throwable is RETURNED, never swallowed into null.
        $deferred = new Deferred();
        $deferred->reject($reason);
        self::assertSame($reason, $this->hAwait($deferred->promise()));

        // hResolve: the rejection is THROWN so the call site's try/catch and
        // expectException keep working.
        $deferred = new Deferred();
        $deferred->reject($reason);
        $thrown = null;
        try {
            $this->hResolve($deferred->promise());
        } catch (RuntimeException $e) {
            $thrown = $e;
        }
        self::assertSame($reason, $thrown, 'hResolve must throw the planted rejection, not return null');

        // hReject: hands the Throwable back directly.
        $deferred = new Deferred();
        $deferred->reject($reason);
        self::assertSame($reason, $this->hReject($deferred->promise()));
    }

    public function testANeverSettlingPromiseFailsTheTestInsteadOfNullingOut(): void
    {
        $deferred = new Deferred();
        $failure = null;
        try {
            $this->hAwait($deferred->promise(), 0.2);
        } catch (AssertionFailedError $e) {
            $failure = $e;
        }

        self::assertNotNull(
            $failure,
            'a never-settling promise must redden the test — the retired copies returned null here',
        );
        self::assertStringContainsString('never settled', $failure->getMessage());
    }

    private static function harnessPath(): string
    {
        return dirname(__DIR__, 3) . '/tests/Support/PromiseHarness.php';
    }

    /**
     * Every .php file under tests/, sorted, minus the harness itself.
     *
     * @return list<string>
     */
    private static function testFiles(): array
    {
        $dir = dirname(__DIR__, 2);
        if (!is_dir($dir)) {
            throw new RuntimeException('harness guard expects ' . $dir);
        }
        $it = new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS);
        $files = [];
        foreach (new RecursiveIteratorIterator($it) as $f) {
            if ($f->isFile() && $f->getExtension() === 'php' && $f->getPathname() !== self::harnessPath()) {
                $files[] = $f->getPathname();
            }
        }
        sort($files);

        return $files;
    }

    /**
     * @return array<string, string> method name => name:12-hex body key, file order
     */
    private static function methodKeys(string $path): array
    {
        return self::keysFromTokens(token_get_all((string) file_get_contents($path)));
    }

    /**
     * Named-method census of a token stream: every `function name(` with a
     * body, keyed name => name . ':' . 12-hex md5 over (visibility +
     * signature + body) tokens with whitespace and comments stripped — the
     * normalization ScreenConcernSingleSourceTest uses. Anonymous closures
     * have no name token and are skipped.
     *
     * @param list<array{int, string, int}|string> $tokens
     *
     * @return array<string, string>
     */
    private static function keysFromTokens(array $tokens): array
    {
        $keys = [];
        $n = count($tokens);
        for ($i = 0; $i < $n; $i++) {
            $t = $tokens[$i];
            if (!is_array($t) || $t[0] !== T_FUNCTION) {
                continue;
            }
            $name = null;
            $nameIdx = null;
            for ($j = $i + 1; $j < $n; $j++) {
                if (is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) {
                    continue;
                }
                if (is_array($tokens[$j]) && $tokens[$j][0] === T_STRING) {
                    $name = $tokens[$j][1];
                    $nameIdx = $j;
                }
                break;
            }
            if ($name === null) {
                continue;
            }
            $brace = null;
            for ($j = $nameIdx + 1; $j < $n; $j++) {
                if ($tokens[$j] === '{') {
                    $brace = $j;
                    break;
                }
                if ($tokens[$j] === ';') {
                    break;
                }
            }
            if ($brace === null) {
                continue;
            }
            $depth = 0;
            $end = null;
            for ($j = $brace; $j < $n; $j++) {
                $tk = $tokens[$j];
                if ($tk === '{') {
                    $depth++;
                } elseif ($tk === '}') {
                    $depth--;
                    if ($depth === 0) {
                        $end = $j;
                        break;
                    }
                }
            }
            $bodyN = self::normTokens($tokens, $brace + 1, (int) $end);
            $sigN = self::normTokens($tokens, $i, $brace);
            $vis = '';
            for ($j = $i - 1; $j >= 0; $j--) {
                $tk = $tokens[$j];
                if (is_array($tk) && $tk[0] === T_WHITESPACE) {
                    continue;
                }
                if (is_array($tk) && in_array($tk[0], [T_PRIVATE, T_PUBLIC, T_PROTECTED, T_STATIC, T_FINAL, T_ABSTRACT], true)) {
                    $vis = strtolower($tk[1]) . ' ' . $vis;
                    continue;
                }
                break;
            }
            $keys[$name] = $name . ':' . substr(md5($vis . $sigN . $bodyN), 0, 12);
        }

        return $keys;
    }

    /**
     * @param list<array{int, string, int}|string> $tokens
     */
    private static function normTokens(array $tokens, int $from, int $to): string
    {
        $out = '';
        for ($j = $from; $j < $to; $j++) {
            $tk = $tokens[$j];
            if (is_array($tk) && in_array($tk[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $out .= is_array($tk) ? $tk[1] : $tk;
        }

        return $out;
    }
}
