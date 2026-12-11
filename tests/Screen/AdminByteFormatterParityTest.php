<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Screen;

use Phlix\Console\Api\Admin\AdminBackupsClient;
use Phlix\Console\Api\Admin\AdminDashboardClient;
use Phlix\Console\Api\ApiClient;
use Phlix\Console\Config\TokenBundle;
use Phlix\Console\Msg\AdminBackupsLoadedMsg;
use Phlix\Console\Screen\AdminBackupScreen;
use Phlix\Console\Screen\AdminDashboardScreen;
use Phlix\Console\Tests\Api\FakeTransport;
use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use SugarCraft\Core\AsyncCmd;
use SugarCraft\Core\BatchMsg;
use SugarCraft\Core\Msg;

/**
 * [S-admin-20 acceptance] One byte count, one render — across screens.
 *
 * Before the purge, the admin screens carried private byte ladders that had
 * drifted apart: AdminFilesystemScreen's copy stopped at TiB while the
 * Dashboard/Backup/LiveTv copies reached PiB, and every copy mixed
 * number_format's thousands comma into the renders. All four are now folded
 * onto {@see \Phlix\Console\Ui\Bytes::human()}, which delegates to
 * sugar-core's Format::iecBytes — this test pins the cross-screen equality
 * at exactly the scales where the copies used to disagree.
 *
 * Wire note (register finding): the Filesystem rail's ladder was already
 * unreachable on the wire since the S405 directories-only parse (the client
 * hard-codes type='dir', size=0 for every entry), so the live divergence pair
 * pinned here is Dashboard x Backup — both of which render REAL wire sizes.
 * Filesystem's fold-away is proven statically by the extinction test.
 */
final class AdminByteFormatterParityTest extends TestCase
{
    /** 1 PiB — the magnitude where the retired ladders disagreed on the unit cap. */
    private const PIB = 1125899906842624;

    public function testDashboardAndBackupRenderTheSamePiBCountIdentically(): void
    {
        $backupView = $this->backupViewWithSizeBytes(self::PIB);
        $dashboardView = $this->dashboardViewWithStorage(self::PIB);

        self::assertContains('1.0 PiB', $this->cells($backupView), 'Backup reaches the PiB rung');
        self::assertContains('1.0 PiB', $this->cells($dashboardView), 'Dashboard reaches the PiB rung');

        // The retired divergence signature: the TiB-stopping ladder printed
        // `1,024.0 TiB` for this count. No TiB rung and no comma may appear
        // in a view whose largest render is PiB.
        self::assertStringNotContainsString('TiB', $backupView);
        self::assertStringNotContainsString('TiB', $dashboardView);
        self::assertStringNotContainsString('1,024.0', $backupView);
        self::assertStringNotContainsString('1,024.0', $dashboardView);
    }

    /**
     * A second shared magnitude (comma-free sub-step render): the old
     * comma-riding ladders printed `1,023.9 KiB`-class strings at some scales;
     * the delegated formatter never emits a thousands separator.
     */
    public function testSubStepCountCarriesNoThousandsCommaAnywhere(): void
    {
        $bytes = 1048499; // 1023.9248 KiB — rounds below the promotion gate

        $backupView = $this->backupViewWithSizeBytes($bytes);
        $dashboardView = $this->dashboardViewWithStorage($bytes);

        self::assertStringContainsString('1023.9 KiB', $backupView);
        self::assertStringContainsString('1023.9 KiB', $dashboardView);
        self::assertStringNotContainsString('1,023.9', $backupView);
        self::assertStringNotContainsString('1,023.9', $dashboardView);
    }

    /**
     * Extinction witness: none of the four folded screens still carries a
     * private ladder — no unit-list literal, no thousands-comma formatter
     * call, and AdminFilesystemScreen keeps no size method at all. The
     * byte-rendering vocabulary now lives in exactly one place per file.
     */
    public function testTheFoldedScreensCarryNoPrivateByteLadderResidue(): void
    {
        $root = dirname(__DIR__, 2) . '/src/Screen/';
        foreach (['AdminDashboardScreen.php', 'AdminBackupScreen.php', 'AdminLiveTvScreen.php'] as $file) {
            $source = file_get_contents($root . $file);
            self::assertIsString($source, $file . ' readable');
            self::assertStringNotContainsString("'KiB'", $source, $file . ' keeps no unit ladder');
            self::assertStringNotContainsString('number_format', $source, $file . ' keeps no comma formatter');
            self::assertStringNotContainsString('humanBytes', $source, $file . ' keeps no private copy');
        }

        $filesystem = (string) file_get_contents($root . 'AdminFilesystemScreen.php');
        self::assertStringNotContainsString("'TiB'", $filesystem, 'the TiB-stopping ladder is gone');
        self::assertStringNotContainsString('formatSize', $filesystem, 'Filesystem keeps no size method');

        // And the house seam is exactly one delegation wide, so a future
        // re-fork inside Bytes itself would have to pass this pin.
        $bytes = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Ui/Bytes.php');
        self::assertStringNotContainsString('number_format', $bytes, 'Bytes delegates, it does not reimplement');
        self::assertStringContainsString('Format::iecBytes', $bytes, 'Bytes delegates to sugar-core');
    }

    // ---- screen harnesses (same shapes as the per-screen suites) ---------

    /**
     * Drive the Backup screen with one listed backup whose size_bytes is the
     * given count (the `GET .../list` envelope from AdminBackupScreenTest).
     */
    private function backupViewWithSizeBytes(int $bytes): string
    {
        $transport = (new FakeTransport())
            ->json(200, ['success' => true, 'count' => 1, 'data' => [
                ['id' => 'b-1', 'label' => 'nightly', 'size_bytes' => $bytes, 'is_s3' => 0, 'created_at' => '2026-06-26 12:00:00'],
            ]])
            ->json(200, ['success' => true, 'data' => [
                'auto_backup_interval_days' => 7,
                'retention_count' => 5,
                'next_scheduled_backup_iso' => '2030-01-01T00:00:00+00:00',
            ]]);

        $screen = new AdminBackupScreen(new AdminBackupsClient($this->authedApi($transport)), cols: 120, rows: 40);
        $msg = $this->runCmd($screen->init());
        self::assertInstanceOf(AdminBackupsLoadedMsg::class, $msg);
        [$screen] = $screen->update($msg);

        return $screen->view();
    }

    /**
     * Drive the Dashboard screen with a storage leg whose movie_bytes is the
     * given count.
     */
    private function dashboardViewWithStorage(int $bytes): string
    {
        $envelope = static fn (mixed $data): array => ['success' => true, 'data' => $data];

        $transport = (new FakeTransport())
            ->json(200, $envelope([]))
            ->json(200, $envelope([]))
            ->json(200, $envelope([]))
            ->json(200, $envelope([
                'movie_bytes' => $bytes,
                'series_bytes' => 0,
                'music_bytes' => 0,
                'photo_bytes' => 0,
                'transcode_cache_bytes' => 0,
            ]))
            ->json(200, $envelope([]));

        $screen = new AdminDashboardScreen(new AdminDashboardClient($this->authedApi($transport)), cols: 120, rows: 50);
        $msg = $this->runCmd($screen->init());
        self::assertInstanceOf(Msg::class, $msg);
        [$screen] = $screen->update($msg);

        return $screen->view();
    }

    private function authedApi(FakeTransport $transport): ApiClient
    {
        $api = new ApiClient('https://srv', $transport);
        $api->setToken(new TokenBundle('access-1', 'refresh-1', 'Bearer', time() + 3600));

        return $api;
    }

    /**
     * Every rendered byte cell (number + unit) in a view, so the two screens
     * are compared on exact strings, not fuzzy substrings.
     *
     * @return list<string>
     */
    private function cells(string $view): array
    {
        preg_match_all('/\d[\d.]* ?(?:B|KiB|MiB|GiB|TiB|PiB)(?![\w.])/', $view, $m);

        return $m[0];
    }

    private function runCmd(?\Closure $cmd): ?Msg
    {
        if ($cmd === null) {
            return null;
        }
        $result = $cmd();
        if ($result instanceof BatchMsg) {
            foreach ($result->cmds as $child) {
                $msg = $this->runCmd($child);
                if ($msg !== null) {
                    return $msg;
                }
            }

            return null;
        }
        if ($result instanceof AsyncCmd) {
            $resolved = null;
            $result->promise->then(static function (Msg $msg) use (&$resolved): void {
                $resolved = $msg;
            });
            Loop::run();

            self::assertInstanceOf(Msg::class, $resolved);

            return $resolved;
        }

        return $result instanceof Msg ? $result : null;
    }
}
