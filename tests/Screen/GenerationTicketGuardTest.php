<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Screen;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Tripwire for the epoch/ticket law [phlix-console-client__screens::S-screens-029,
 * finding console-screens-031].
 *
 * Stale-arrival supersession — drop the answer of a fetch the user has already
 * moved past — was hand-rolled in three dialects: raw int fields bumped with
 * `+ 1` and compared with `===` (PhotoViewerScreen's `$gen`/`$slideEpoch`), a
 * raw int riding inside an ArrayObject bag read through `(int)` casts
 * (StatsScreen's `$fetchState['generation']`), and a private readonly int
 * behind its own isCurrent() spelling (GridSweep's `$generation`). Every
 * re-spelling was a fresh place for the off-by-one or fail-open comparison
 * that lets a superseded arrival paint.
 *
 * The law: async screens carry their epoch as a {@see \Phlix\Console\Screen\Ticket}
 * — the one value object owning next()/holds()/value() — and a raw `int`
 * property whose NAME marks it as a generation/epoch counter may not appear in
 * src/Screen. The guard scans every declaration of that shape and fails loud
 * with file:line for each hit.
 *
 * Known debt (out of this step's Files list, ratchet-pinned by exact count):
 * nine screens still hand-roll their counter (the four `$generation` music/
 * audiobook list screens, the `$pollEpoch`/`$followEpoch`/`$downloadEpoch`/
 * `$mostWatchedGeneration` cadence carriers). Each pin is a count, not a
 * waiver — a NEW raw counter anywhere in src/Screen reddens the guard, and
 * curing a pinned one requires shrinking its count in the same commit. The
 * three dialects this step unified (PhotoViewer, Stats, GridSweep) are absent
 * from the map BY CONSTRUCTION: any regression back to a raw int lands on a
 * zero pin.
 */
final class GenerationTicketGuardTest extends TestCase
{
    /**
     * Files whose remaining raw counters are known debt, pinned by exact count.
     *
     * @var array<string, int>
     */
    private const KNOWN_OUT_OF_SCOPE = [
        'AdminLibrariesScreen.php' => 1,
        'AdminLogsScreen.php' => 1,
        'ArtistAlbumsScreen.php' => 1,
        'AudiobooksScreen.php' => 1,
        'BrowseScreen.php' => 1,
        'CastScreen.php' => 1,
        // [phlix-console-client__screens::S-screens-022]: 1 → 0 — DetailScreen's
        // $downloadEpoch retired with the field itself: the 'd' chain's
        // generation now rides a Ticket inside src/Screen/Detail/DownloadState.php.
        // The row stays at a zero pin so any regression back to a raw int
        // reddens the guard, and the walker is recursive, so a fresh raw
        // counter inside the Detail/ seam is caught too.
        'DetailScreen.php' => 0,
        'MusicArtistsScreen.php' => 1,
        'MusicScreen.php' => 1,
    ];

    /** A property declaration with a raw int type (plain, readonly, or promoted). */
    private const RAW_INT_PROPERTY =
        '/(private|protected|public)\s+(?:readonly\s+)?int\s+\$([A-Za-z_][A-Za-z0-9_]*)/';

    /** Property names the law reads as generation/epoch counters. */
    private const COUNTER_NAME = '/^(?:gen|[A-Za-z0-9_]*generation|[A-Za-z0-9_]*epoch)$/i';

    /**
     * @return list<string> absolute paths of every PHP file under src/Screen
     */
    private function screenFiles(): array
    {
        $dir = (string) dirname(__DIR__, 2) . '/src/Screen';
        $paths = [];
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS));
        foreach ($it as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $paths[] = $file->getPathname();
            }
        }
        sort($paths);
        self::assertNotEmpty($paths, 'guard is vacuous if no screens exist');

        return $paths;
    }

    /**
     * 'File.php:LINE: decl' for every raw-int counter declaration.
     *
     * @param list<string> $paths
     *
     * @return array<string, list<string>> basename => sites
     */
    private function rawCounterSites(array $paths): array
    {
        $byFile = [];

        foreach ($paths as $path) {
            $source = (string) file_get_contents($path);
            if (preg_match_all(self::RAW_INT_PROPERTY, $source, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) === false) {
                continue;
            }

            foreach ($matches as $match) {
                $name = $match[2][0];
                if (preg_match(self::COUNTER_NAME, $name) !== 1) {
                    continue;
                }
                $offset = $match[0][1];
                $line = substr_count(substr($source, 0, $offset), "\n") + 1;
                $byFile[basename($path)][] = basename($path) . ':' . $line . ': ' . trim($match[0][0]);
            }
        }

        return $byFile;
    }

    public function testNoNewRawGenerationCounterIsDeclaredInSrcScreen(): void
    {
        $offenders = [];

        foreach ($this->rawCounterSites($this->screenFiles()) as $file => $sites) {
            if (count($sites) === (self::KNOWN_OUT_OF_SCOPE[$file] ?? 0)) {
                continue;
            }

            foreach ($sites as $site) {
                $offenders[] = $site;
            }
        }

        self::assertSame(
            [],
            $offenders,
            'a src/Screen screen declares a raw int generation/epoch counter — the epoch/ticket law is '
                . 'src/Screen/Ticket.php: hold a Ticket and supersede through next()/holds() '
                . '[phlix-console-client__screens::S-screens-029]'
        );
    }

    public function testTheKnownOutOfScopeDebtHasNotSilentlyChanged(): void
    {
        $counts = array_map(
            static fn (array $sites): int => count($sites),
            $this->rawCounterSites($this->screenFiles())
        );

        foreach (self::KNOWN_OUT_OF_SCOPE as $file => $expected) {
            $actual = $counts[$file] ?? 0;
            self::assertSame(
                $expected,
                $actual,
                $file . ' carries ' . $actual . ' raw generation counters but the pin reads ' . $expected
                    . ' — debt is retired deliberately in its own step, never silently '
                    . '[phlix-console-client__screens::S-screens-029]'
            );
        }
    }

    public function testTheUnifiedScreensNowRouteThroughTheTicket(): void
    {
        $screenDir = (string) dirname(__DIR__, 2) . '/src/Screen';

        foreach (['PhotoViewerScreen.php', 'StatsScreen.php', 'GridSweep.php'] as $file) {
            $source = (string) file_get_contents($screenDir . '/' . $file);
            self::assertStringContainsString(
                'Ticket',
                $source,
                $file . ' no longer composes the epoch/ticket law — the three hand-rolled dialects '
                    . 'must not return [phlix-console-client__screens::S-screens-029]'
            );
        }

        self::assertFileExists($screenDir . '/Ticket.php', 'the single epoch/ticket home vanished');
    }

    public function testTheScannerConvictsAPlantedRawCounter(): void
    {
        // Non-vacuity control: the same name rule, run over a snippet mixing
        // the three convicted shapes (plain, readonly, promoted) with lawful
        // neighbours (a Ticket-typed epoch, unrelated int counters), must
        // convict exactly the planted raw ints — otherwise a scanner change
        // could silently empty the census above while screens regress.
        $planted = <<<'PHP'
            <?php
            class Planted
            {
                private int $gen = 0;
                private int $pollEpoch = 0;
                private int $mostWatchedGeneration = 0;
                private Ticket $slideEpoch;
                private int $agent = 0;
                private int $total = 0;
                public function __construct(
                    private readonly int $generation,
                    private readonly Ticket $ticket,
                ) {
                }
            }
            PHP;

        $convicted = [];
        if (preg_match_all(self::RAW_INT_PROPERTY, $planted, $matches, PREG_SET_ORDER) !== false) {
            foreach ($matches as $match) {
                if (preg_match(self::COUNTER_NAME, $match[2]) === 1) {
                    $convicted[] = $match[2];
                }
            }
        }

        self::assertSame(
            ['gen', 'pollEpoch', 'mostWatchedGeneration', 'generation'],
            $convicted,
            'the planted raw counters must convict and the Ticket-typed / unrelated int names must pass'
        );
    }
}
