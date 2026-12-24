<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Unit\Screen;

use PHPUnit\Framework\TestCase;

/**
 * [S-screens-014] route-literal census guard: no file under src/Screen/ may
 * carry a `/api/v1/...` string literal in executable code.
 *
 * A screen that spells a route is a screen that owns a wire contract: the
 * server renames a rail and the breakage hides in whichever of a dozen
 * screens typed the path by hand, invisible to the src/Api/ clients the
 * vendored route manifest actually covers. The estate idiom is a typed seam
 * on ApiClient (`recommendations()`, `nextUp()`, `mostWatched()`, …): the
 * literal lives in exactly one file, rides the `send()` deadline ladder, and
 * is tuple-exact against `tests/Unit/Api/ServerRouteManifestGateTest.php`.
 * The seat's acceptance names the `$api->send(...)` call sites; this census
 * is the stronger form — a route literal anywhere in a screen is a seam that
 * was never minted — and after S-screens-014 the send-site count is zero
 * because the whole literal count is.
 *
 * Comments and docblocks are exempt: `RecommendationsScreen`'s class docblock
 * documents that it fetches GET /api/v1/me/recommendations, and that prose is
 * the point of the seam, not a violation of it. The scan is token-level, so
 * it cannot be fooled the way a line grep is.
 */
final class ScreensNeverCarryRouteLiteralsTest extends TestCase
{
    /**
     * Measured census of src/Screen/*.php at this landing: 96. The floor is a
     * non-vacuity pin — if the glob breaks or the screens are relocated out
     * from under the guard, the empty-scan assertion above would pass on
     * nothing, exactly the failure mode every other estate census pins against.
     */
    private const MIN_SCREEN_FILES = 90;

    public function testNoScreenFileCarriesAnApiRouteLiteral(): void
    {
        $files = glob(\dirname(__DIR__, 3) . '/src/Screen/*.php');
        self::assertIsArray($files, 'src/Screen/ discovery resolved');
        self::assertGreaterThanOrEqual(
            self::MIN_SCREEN_FILES,
            count($files),
            'the screen census collapsed — the guard would pass vacuously',
        );

        $violations = [];
        foreach ($files as $file) {
            foreach (token_get_all((string) file_get_contents($file)) as $token) {
                if (
                    is_array($token)
                    && $token[0] === T_CONSTANT_ENCAPSED_STRING
                    && str_contains($token[1], '/api/v1')
                ) {
                    $violations[] = basename($file) . ':' . $token[2] . ' ' . $token[1];
                }
            }
        }

        self::assertSame(
            [],
            $violations,
            'src/Screen files spell a server route by hand — put a typed seam on ApiClient '
            . 'so the literal is covered by the route manifest gate: ' . implode(', ', $violations),
        );
    }

    public function testTheScannerConvictsAPlantedRouteLiteral(): void
    {
        // Non-vacuity control: the same token rule, run over a snippet that
        // mimics the pre-S-screens-014 RecommendationsScreen load, must find
        // the literal — otherwise a scanner change could silently empty the
        // census above while the real files still carry routes.
        $planted = <<<'PHP'
            <?php
            /* /api/v1/in_a_block_comment is exempt */
            // /api/v1/in_a_line_comment is exempt
            return $api->send('GET', '/api/v1/me/recommendations', ['limit' => 20]);
            PHP;

        $found = [];
        foreach (token_get_all($planted) as $token) {
            if (
                is_array($token)
                && $token[0] === T_CONSTANT_ENCAPSED_STRING
                && str_contains($token[1], '/api/v1')
            ) {
                $found[] = $token[1];
            }
        }

        self::assertSame(
            ["'/api/v1/me/recommendations'"],
            $found,
            'the planted send-site literal must convict and the two comment literals must not',
        );
    }
}
