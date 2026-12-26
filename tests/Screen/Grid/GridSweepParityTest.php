<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Screen\Grid;

use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Source-level parity pins for the GridSweep extraction
 * [phlix-console-screens-012]: the grid protocol bookkeeping (card geometry
 * literals, the requested-window field, the generation field, the
 * initial-window helper) must exist once, in src/Screen/GridSweep.php — and the
 * converged screens must route through it instead of re-spelling it.
 *
 * The PENDING roster is the honest shrink list: each part deletes its rows from
 * the list as the screen converges. With part 17c (Search) landed the list is
 * empty — this file is the estate-wide proof that CARD_WIDTH lives in exactly
 * one place. A screen returns to PENDING only if it regrows hand-copied
 * protocol, and the geometry-confined test will not let it hide.
 */
final class GridSweepParityTest extends TestCase
{
    /** @var list<string> screens whose protocol now lives in GridSweep */
    private const CONVERGED = ['BooksScreen', 'BrowseScreen', 'DetailScreen', 'LibraryScreen', 'PhotoAlbumScreen', 'PhotosScreen', 'SearchScreen'];

    /** @var list<string> still-copied protocol — emptied as 17c landed */
    private const PENDING = [];

    /** @return array<string, string> */
    private function sources(): array
    {
        $dir = dirname(__DIR__, 3) . '/src/Screen';
        $out = [];
        foreach ([...self::CONVERGED, ...self::PENDING, 'GridSweep'] as $name) {
            $path = $dir . '/' . $name . '.php';
            $src = file_get_contents($path);
            if ($src === false) {
                throw new RuntimeException('cannot read ' . $path);
            }
            $out[$name] = $src;
        }

        return $out;
    }

    public function testConvergedScreensSpellNoProtocolState(): void
    {
        $forbidden = [
            'CARD_WIDTH = 14',
            'POSTER_WIDTH = 14',
            'private int $generation',
            'private array $childRequested',
            'private array $requestedRange',
            'private array $digestByIndex',
            'private array $childDigestByIndex',
            'private array $digestByCardId',
            'function initialWindowEnd',
            'function windowEnd(',
        ];
        foreach ($this->sources() as $name => $src) {
            if (!in_array($name, self::CONVERGED, true)) {
                continue;
            }
            foreach ($forbidden as $needle) {
                self::assertStringNotContainsString($needle, $src, "$name still hand-spells '$needle'");
            }
            foreach (['$grid->needsFetch(', 'indicesNeedingPoster(self::OVERSCAN'] as $needle) {
                self::assertStringNotContainsString($needle, $src, "$name bypasses the planner with '$needle'");
            }
        }
    }

    public function testConvergedScreensRouteThroughThePlanner(): void
    {
        foreach ($this->sources() as $name => $src) {
            if (!in_array($name, self::CONVERGED, true)) {
                continue;
            }
            self::assertStringContainsString('GridSweep::', $src, "$name must use the planner");
        }
    }

    public function testGeometryLiteralConfinedToPlannerAndPendingRoster(): void
    {
        $dir = dirname(__DIR__, 3) . '/src/Screen';
        $carriers = [];
        foreach ((new \GlobIterator($dir . '/*.php')) as $file) {
            if (str_contains((string) file_get_contents($file->getPathname()), 'CARD_WIDTH = 14')) {
                $carriers[] = $file->getBasename('.php');
            }
        }
        sort($carriers);
        $expected = ['GridSweep', ...self::PENDING];
        sort($expected);
        self::assertSame(
            $expected,
            $carriers,
            'CARD_WIDTH=14 may exist only in GridSweep and the documented PENDING shrink list (rotate the roster down as parts 17b/17c converge)',
        );
    }

    public function testPlannerIsTheSoleDeclaration(): void
    {
        $src = $this->sources()['GridSweep'];
        self::assertSame(1, substr_count($src, 'CARD_WIDTH = 14'));
        // [S-screens-029] the sweep's epoch is the shared Ticket (the raw int
        // field left with the unification); the pin follows the shape.
        self::assertSame(1, preg_match_all('/private readonly Ticket \$ticket/', $src));
        self::assertSame(0, preg_match_all('/private readonly int \$generation/', $src));
        self::assertSame(1, preg_match_all('/private readonly array \$requestedRange/', $src));
    }
}
