<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Smoke;

use PHPUnit\Framework\TestCase;

/**
 * TTY-free colour-install smoke [phlix-console-client__playback::S-playback-001
 * / finding console-playback-001].
 *
 * The boot expression `Style::setDefaultProfile(Theme::detection()
 * ->toColorProfile()->toCore())` sits at the enum boundary that fataled EVERY
 * interactive launch: toColorProfile() answers the newer SugarCraft\ColorProfile
 * enum while sugar-style's Style still takes the deprecated five-rung
 * Core\Util\ColorProfile (df7838a bridged it with ->toCore(), landed under
 * S-shell-001 for this same finding). The two PTY smokes that guard the boot
 * (BinPhlixTest console-admin-001, this family's BootSmokeTest
 * console-shell-001) both SKIP when a PHP build cannot allocate a pty — so the
 * one guard that must never skip is a direct TTY-free execution of the
 * call-site expression itself: pipes only, no stream_isatty() anywhere in the
 * vector.
 *
 * The expression is EXTRACTED from bin/phlix at run time, not restated here:
 * the child executes exactly what the launcher will execute, so future enum
 * drift at this boundary — a dropped ->toCore(), a retyped setDefaultProfile,
 * a moved call site — reddens CI on any host, TTY or not. One leg per rung the
 * detection chain can answer (colorless floor, basic TERM, 256, truecolor),
 * each in a fresh child so the process-wide Style default stays untouched —
 * the phpunit process keeps the vendor default (TrueColor) and no golden ever
 * moves.
 */
final class ColourInstallSmokeTest extends TestCase
{
    /** Marker the child prints only after the extracted expression returned. */
    private const OK_MARKER = 'PHLIX-COLOUR-INSTALL-OK';

    public function testCallSiteExpressionExecutesTypeFreeOnEveryRung(): void
    {
        $expression = $this->extractInstallExpression();

        $rungs = [
            'colorless floor (no TERM)' => [],
            'basic TERM' => ['TERM' => 'xterm'],
            '256 colours' => ['TERM' => 'xterm-256color'],
            'truecolor' => ['TERM' => 'xterm-256color', 'COLORTERM' => 'truecolor'],
        ];

        foreach ($rungs as $label => $colourEnv) {
            $result = $this->executeInPipedChild($expression, $colourEnv);
            $stream = $result['stdout'] . $result['stderr'];

            $this->assertStringContainsString(
                self::OK_MARKER,
                $result['stdout'],
                "the child must run past the install expression ({$label})",
            );
            $this->assertStringNotContainsString(
                'TypeError',
                $stream,
                "a TypeError at the Style::setDefaultProfile install point is the console-playback-001 fatal ({$label})",
            );
            $this->assertStringNotContainsString(
                'ColorProfile',
                $stream,
                "the enum-boundary fatal names ColorProfile in its message ({$label})",
            );
            $this->assertSame(
                0,
                $result['exitCode'],
                "the TTY-free install probe must exit 0 ({$label})",
            );
        }
    }

    /**
     * The live call-site line, verbatim from bin/phlix. Exactly-one is pinned:
     * a vanished install point is this guard's own regression, and two would
     * make "the call-site expression" ambiguous.
     */
    private function extractInstallExpression(): string
    {
        $src = file_get_contents(dirname(__DIR__, 2) . '/bin/phlix');
        $this->assertIsString($src, 'bin/phlix must be readable from the repo root');

        $matched = preg_match('/^ *Style::setDefaultProfile\([^;]*\);$/m', $src, $m);

        $this->assertSame(
            1,
            $matched,
            'bin/phlix must carry exactly one Style::setDefaultProfile install line [finding console-playback-001]',
        );

        return trim($m[0]);
    }

    /**
     * Run the expression in a fresh `php` child on PIPES only — stdin closed,
     * stdout/stderr captured, no pty anywhere — under a fully replaced,
     * HOME-pinned environment plus this leg's colour knobs. The script mirrors
     * bin/phlix's own imports so the extracted unqualified call resolves
     * against the same classes the launcher binds.
     *
     * @param array<string, string> $colourEnv
     *
     * @return array{exitCode: int, stdout: string, stderr: string}
     */
    private function executeInPipedChild(string $expression, array $colourEnv): array
    {
        $repo = dirname(__DIR__, 2);
        $home = sys_get_temp_dir() . '/phlix-playback001-' . bin2hex(random_bytes(4));
        if (!mkdir($home, 0o700, true) && !is_dir($home)) {
            throw new \RuntimeException("scratch HOME {$home} could not be created");
        }

        $script = strtr(
            <<<'PHP'
<?php
declare(strict_types=1);

require '__AUTOLOAD__';

use Phlix\Console\Ui\Theme;
use SugarCraft\Style\Style;

__EXPRESSION__

echo '__MARKER__' . PHP_EOL;
PHP,
            [
                '__AUTOLOAD__' => $repo . '/vendor/autoload.php',
                '__EXPRESSION__' => $expression,
                '__MARKER__' => self::OK_MARKER,
            ],
        );
        $scriptPath = $home . '/colour-install.php';
        $this->assertGreaterThan(0, file_put_contents($scriptPath, $script));

        try {
            $env = [
                'HOME' => $home,
                'XDG_CONFIG_HOME' => $home . '/.config',
                'PATH' => (string) (getenv('PATH') ?: '/usr/bin:/bin'),
            ] + $colourEnv;

            $process = proc_open(
                [PHP_BINARY, $scriptPath],
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                null,
                $env,
            );
            $this->assertIsResource($process, 'the TTY-free probe child must spawn');

            fclose($pipes[0]);
            $stdout = (string) stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            $stderr = (string) stream_get_contents($pipes[2]);
            fclose($pipes[2]);
            $exitCode = proc_close($process);

            return ['exitCode' => $exitCode, 'stdout' => $stdout, 'stderr' => $stderr];
        } finally {
            exec('rm -rf ' . escapeshellarg($home));
        }
    }
}
