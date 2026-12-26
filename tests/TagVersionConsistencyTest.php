<?php

/**
 * Behavior test for the tag-vs-version consistency gate [review
 * phlix-console-once-003, step S-cononce-003].
 *
 * The release-tag job extracted the phar's PHLIX_VERSION stamp by iterating
 * the phar ROOT — `foreach (new Phar(...) as $file)` comparing
 * $file->getFilename() to 'bin/phlix'. A root-level Phar iteration only ever
 * yields top-level entries: the `bin` DIRECTORY (filename 'bin'), never the
 * nested 'bin/phlix' FILE. The comparison could not match, the stamp stayed
 * 'not-found', and the gate rejected every correctly tagged build — the first
 * real tag would never have passed. The parse now lives in
 * scripts/phar-version.php, which reads the entry directly through the
 * phar:// stream wrapper; the workflow step calls it as a CLI.
 *
 * The red-first leg below replays the OLD foreach shape against a fabricated
 * phar whose bin/phlix carries a stamp: it must come back 'not-found', which
 * is exactly the defect. The green legs prove the helper CLI parses the same
 * fabricated phar to its version.
 */

declare(strict_types=1);

namespace Phlix\Console\Tests;

use Phar;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class TagVersionConsistencyTest extends TestCase
{
    private const HELPER = __DIR__ . '/../scripts/phar-version.php';

    private string $fabricatedPhar = '';

    protected function tearDown(): void
    {
        if ($this->fabricatedPhar !== '') {
            @unlink($this->fabricatedPhar);
            $this->fabricatedPhar = '';
        }
    }

    public function testAFabricatedPharStampParsesToItsVersion(): void
    {
        $phar = $this->fabricatePhar('9.9.9', withBinPhlix: true);

        $result = $this->runHelper($phar);

        self::assertSame(
            0,
            $result['exitCode'],
            'the helper must exit 0 — build.yml owns the comparison and its own exit code.'
        );
        self::assertSame('9.9.9', trim($result['stdout']));
    }

    public function testAPharWithoutTheEntryReportsNotFound(): void
    {
        $phar = $this->fabricatePhar('9.9.9', withBinPhlix: false);

        $result = $this->runHelper($phar);

        self::assertSame(0, $result['exitCode']);
        self::assertSame('not-found', trim($result['stdout']));
    }

    public function testTheOldRootIterationCouldNeverFindTheNestedEntry(): void
    {
        // Red-first proof of console-once-003: the OLD logic, replayed against
        // the same fabricated phar, never sees bin/phlix. If this assertion
        // ever flips to 'found', the build layout stopped nesting the
        // entrypoint and this step's diagnosis needs re-deriving.
        $phar = $this->fabricatePhar('9.9.9', withBinPhlix: true);

        $version = 'not-found';
        foreach (new Phar($phar) as $file) {
            if ($file->getFilename() === 'bin/phlix') {
                $version = 'found';
                break;
            }
        }

        self::assertSame(
            'not-found',
            $version,
            'a root-level Phar iteration matched the nested bin/phlix — the '
            . 'console-once-003 premise no longer holds; re-derive this gate.'
        );
    }

    public function testTheWorkflowStepCallsTheHelperAndNotTheOldIteration(): void
    {
        $yml = file_get_contents(dirname(__DIR__) . '/.github/workflows/build.yml');
        if (!is_string($yml)) {
            throw new RuntimeException('Unreadable .github/workflows/build.yml — run from the repository root.');
        }

        $check = strpos($yml, '- name: Tag-vs-version consistency check');
        $publish = strpos($yml, '- name: Publish release');
        self::assertNotFalse($check, 'the consistency step must keep its name; guard tests pin it.');
        self::assertNotFalse($publish);

        $body = substr($yml, $check, $publish - $check);
        self::assertStringContainsString(
            'php scripts/phar-version.php artifacts/phlix.phar',
            $body,
            'the step must read the stamp through the extracted helper, not an inline re-derivation.'
        );
        self::assertStringNotContainsString(
            'foreach (',
            $body,
            'the step body must not replay the root-iteration shape that made console-once-003 fatal.'
        );
    }

    /**
     * Build a throwaway phar whose root holds a bin/ DIRECTORY containing
     * phlix (the box layout: main entry nested under bin/), stamped $version.
     */
    private function fabricatePhar(string $version, bool $withBinPhlix): string
    {
        $previous = ini_get('phar.readonly');
        if (ini_set('phar.readonly', '0') === false || ini_get('phar.readonly') !== '0') {
            self::markTestSkipped('phar.readonly cannot be disabled in this SAPI; cannot fabricate a phar.');
        }

        $path = sys_get_temp_dir() . '/phlix-once-003-' . bin2hex(random_bytes(6)) . '.phar';
        @unlink($path);

        try {
            $phar = new Phar($path);
            $phar->startBuffering();
            if ($withBinPhlix) {
                $phar->addFromString('bin/phlix', "<?php\nconst PHLIX_VERSION = '{$version}';\n");
            }
            $phar->addFromString('src/Other.php', "<?php\n");
            $phar->setStub("#!/usr/bin/env php<?php __HALT_COMPILER();");
            $phar->stopBuffering();
        } finally {
            if (is_string($previous)) {
                ini_set('phar.readonly', $previous);
            }
        }

        $this->fabricatedPhar = $path;

        return $path;
    }

    /**
     * Run scripts/phar-version.php as the workflow does.
     *
     * @return array{exitCode: int, stdout: string, stderr: string}
     */
    private function runHelper(string $pharPath): array
    {
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $process = proc_open([PHP_BINARY, self::HELPER, $pharPath], $descriptors, $pipes);
        if (!is_resource($process)) {
            throw new RuntimeException('Failed to run ' . self::HELPER);
        }

        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);

        return ['exitCode' => $exitCode, 'stdout' => $stdout, 'stderr' => $stderr];
    }
}
