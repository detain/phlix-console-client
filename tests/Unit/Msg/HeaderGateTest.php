<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Unit\Msg;

use PHPUnit\Framework\TestCase;

/**
 * Header-presence gate for the message catalogue [phlix-console-msg-018].
 *
 * 203/205 non-admin src/Msg files carried the house copyright/license block
 * while two opened `<?php` straight into `declare` — a norm deviation that
 * only the third count (TUI R-010, PHP R-011, CONV R-005) caught, because no
 * gate watched for it. InitMsg.php was since deleted by its own ruling; this
 * pin now restores StatsLoadedMsg.php and makes the omission unreproducible:
 * every non-admin src/Msg/*.php must show `@copyright` and `@license MIT`
 * within its first 12 lines.
 *
 * Shape notes:
 *  - the window is twelve lines, not "the first comment": the block sits at
 *    lines 3-6 in every conforming file today, so a header pushed below the
 *    namespace/use prologue still convicts (the deviation being prevented is
 *    absence, not placement, but the bounded window keeps the rule cheap).
 *  - `@license   MIT` is aligned with three spaces in the house block (the
 *    phpDoc tag-column convention every sibling file follows), so the license
 *    arm matches `@license` plus whitespace plus `MIT` — pinning a single
 *    space would read every conforming file as an offender (the conforming
 *    set grows with the catalogue; today it is all of them).
 *  - Admin* files are out of this gate's scope: finding 018 was raised inside
 *    the non-admin msg review group, and the admin catalogue is owned by the
 *    admin lanes' file set. They carry the block today (80/80), but this pin
 *    deliberately does not couple the non-admin contract to their churn.
 *  - both censuses are asserted non-empty before anything is checked, so a
 *    drifted glob or wrong venue reddens loudly instead of passing vacuous.
 */
final class HeaderGateTest extends TestCase
{
    /** How many opening lines must contain the header tokens. */
    private const HEADER_WINDOW_LINES = 12;

    public static function testEveryNonAdminMsgFileCarriesTheCopyrightAndLicenseHeader(): void
    {
        $offenders = [];

        foreach (self::nonAdminMsgFiles() as $path) {
            $head = self::firstLines($path, self::HEADER_WINDOW_LINES);

            if (!str_contains($head, '@copyright')) {
                $offenders[] = basename($path) . ' has no @copyright within its first '
                    . self::HEADER_WINDOW_LINES . ' lines';
                continue;
            }

            if (!preg_match('/@license\s+MIT/', $head)) {
                $offenders[] = basename($path) . ' has no @license MIT within its first '
                    . self::HEADER_WINDOW_LINES . ' lines';
            }
        }

        self::assertSame(
            [],
            $offenders,
            'every non-admin src/Msg file carries the house header block — an added or stripped '
            . 'message file must open with `@copyright 2026 Joe Huss` + `@license MIT` like its '
            . 'siblings [phlix-console-msg-018]'
        );
    }

    /**
     * The gate's own scoping contract: the enumerated set is non-empty and the
     * Admin* exclusion is a real, populated partition (if either empties, the
     * pattern or the venue drifted and test 1 above would pass vacuously).
     */
    public static function testTheEnumerationsCoverRealPopulatedSets(): void
    {
        $nonAdmin = self::nonAdminMsgFiles();
        self::assertGreaterThan(
            0,
            count($nonAdmin),
            'no non-admin src/Msg files enumerated — the gate must run against a populated catalogue'
        );

        $admin = glob(self::repoRoot() . '/src/Msg/Admin*.php');
        self::assertIsArray($admin);
        self::assertGreaterThan(
            0,
            count($admin),
            'the Admin* exclusion matches nothing — either the admin catalogue was renamed away '
            . 'or this gate is running in the wrong venue'
        );
    }

    /**
     * @return list<string> every src/Msg/*.php path except the Admin* family, sorted
     */
    private static function nonAdminMsgFiles(): array
    {
        $files = glob(self::repoRoot() . '/src/Msg/*.php');
        self::assertIsArray($files, 'src/Msg is not enumerable — wrong venue');

        $kept = [];
        foreach ($files as $path) {
            if (str_starts_with(basename($path), 'Admin')) {
                continue;
            }
            $kept[] = $path;
        }
        sort($kept);

        return $kept;
    }

    private static function repoRoot(): string
    {
        return dirname(__DIR__, 3);
    }

    private static function firstLines(string $path, int $count): string
    {
        $lines = file($path);
        self::assertIsArray($lines, "unreadable file {$path}");

        return implode('', array_slice($lines, 0, $count));
    }
}
