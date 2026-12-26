<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Screen;

use PHPUnit\Framework\TestCase;

/**
 * Tripwire for started promises reaching actionCmd() [review console__admin-012,
 * S-admin-08]. The admin screens dispatch mutations through actionCmd(...),
 * which wraps the work in Cmd::promise(fn () => ...) so the HTTP call fires
 * only when the command reaches the reducer. When a call site passed an
 * ALREADY-STARTED promise — '$this->admin->deleteProfile($id)' built as the
 * argument, or a '$promise' variable built a line earlier — the mutation
 * executed during key handling, before the command was ever dispatched: no
 * reducer, no replay safety, and a request fired even if the state transition
 * declined it.
 *
 * The law: actionCmd()'s first argument is a deferred callable
 * (\Closure(): PromiseInterface), never a promise value. The guard scans every
 * screen for the eager shapes — a '$this->admin->...' call, a
 * deletePromise()/createPromise() helper call, or a bare '$promise' variable
 * appearing directly inside the actionCmd( argument list — and fails loud with
 * file:line for each hit.
 *
 * Known debt (out of this step's scope, ratchet-pinned by exact count):
 * CastScreen and ParentalControlsScreen still carry started-promise sites and
 * promise-typed actionCmd definitions. Their counts are pinned, not waived —
 * adding a site reddens the guard, and curing one requires shrinking the pin
 * in the same commit (retire deliberately, not silently).
 */
final class DeferredMutationGuardTest extends TestCase
{
    /**
     * Files whose remaining eager sites are known debt, pinned by exact count.
     * CastScreen reads 2 (was 3): the explicit `x` stop site was cured
     * deliberately by [phlix-console-client__playback::S-playback-034 /
     * finding console-playback-054], whose settle-only stop dispatches through
     * a deferred Cmd::promise arm (stopCmd()) instead of handing a
     * started promise to actionCmd().
     */
    private const KNOWN_OUT_OF_SCOPE = [
        'CastScreen.php' => 2,
        'ParentalControlsScreen.php' => 6,
    ];

    /** actionCmd( argument list opening with a started-promise shape. */
    private const EAGER_ARG_PATTERN = '/->actionCmd\(\s*'
        . '(\$this->admin->|\$this->(?:delete|create)Promise\(|\$promise\b)/';

    /** actionCmd() definition whose first parameter accepts a promise value. */
    private const EAGER_DEF_PATTERN =
        '/function\s+actionCmd\(\s*(?:\\\\+)?(?:React\\\\+Promise\\\\+)?PromiseInterface\s+\$/';

    /**
     * @return list<string> absolute paths of every src/Screen screen
     */
    private function screens(): array
    {
        $paths = glob((string) dirname(__DIR__, 2) . '/src/Screen/*.php');

        self::assertIsArray($paths);
        self::assertNotEmpty($paths, 'guard is vacuous if no screens exist');

        return $paths;
    }

    /**
     * 'File.php:LINE: fragment' for every eager actionCmd argument site.
     *
     * @param list<string> $paths
     * @return array<string, list<string>> basename => sites
     */
    private function eagerArgumentSites(array $paths): array
    {
        $byFile = [];

        foreach ($paths as $path) {
            $source = (string) file_get_contents($path);
            $flags = PREG_SET_ORDER | PREG_OFFSET_CAPTURE;
            if (preg_match_all(self::EAGER_ARG_PATTERN, $source, $matches, $flags) === false) {
                continue;
            }

            foreach ($matches as $match) {
                $offset = $match[1][1];
                $line = substr_count(substr($source, 0, $offset), "\n") + 1;
                $byFile[basename($path)][] = basename($path) . ':' . $line . ': ' . $match[1][0];
            }
        }

        return $byFile;
    }

    public function testNoAdminScreenPassesAStartedPromiseToActionCmd(): void
    {
        $offenders = [];
        $seenCounts = [];

        foreach ($this->eagerArgumentSites($this->screens()) as $file => $sites) {
            $seenCounts[$file] = count($sites);

            if (($seenCounts[$file] ?? 0) === (self::KNOWN_OUT_OF_SCOPE[$file] ?? null)) {
                continue;
            }

            foreach ($sites as $site) {
                $offenders[] = $site;
            }
        }

        self::assertSame(
            [],
            $offenders,
            'actionCmd() received an already-started promise — the mutation fires at key-press, not at '
                . 'dispatch [S-admin-08]; wrap it in a deferred callable (AdminDuplicatesScreen is the exemplar)'
        );
    }

    public function testTheKnownOutOfScopeDebtHasNotSilentlyChanged(): void
    {
        $counts = array_map(
            static fn (array $sites): int => count($sites),
            $this->eagerArgumentSites($this->screens())
        );

        foreach (self::KNOWN_OUT_OF_SCOPE as $file => $expected) {
            $actual = $counts[$file] ?? 0;
            self::assertSame(
                $expected,
                $actual,
                $file . ' carries ' . $actual . ' eager actionCmd() sites but the pin reads ' . $expected
                    . ' — CastScreen/ParentalControlsScreen debt is retired deliberately in its own step [S-admin-08]'
            );
        }
    }

    public function testDeferredScreensDoNotDefineAPromiseTypedActionCmd(): void
    {
        $offenders = [];

        foreach ($this->screens() as $path) {
            if (isset(self::KNOWN_OUT_OF_SCOPE[basename($path)])) {
                continue;
            }

            $source = (string) file_get_contents($path);
            if (preg_match(self::EAGER_DEF_PATTERN, $source, $match) === 1) {
                $line = substr_count(substr($source, 0, (int) strpos($source, $match[0])), "\n") + 1;
                $offenders[] = basename($path) . ':' . $line . ': ' . $match[0];
            }
        }

        self::assertSame(
            [],
            $offenders,
            'a deferred screen re-declared actionCmd(PromiseInterface $promise) — the signature is the law: '
                . 'first parameter is \Closure(): PromiseInterface [S-admin-08]'
        );
    }
}
