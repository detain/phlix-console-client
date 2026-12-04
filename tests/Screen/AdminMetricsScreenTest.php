<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Screen;

use Phlix\Console\Api\Admin\AdminMetricsClient;
use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\Dto\Admin\ConnectionStat;
use Phlix\Console\Api\Dto\Admin\MetricBucket;
use Phlix\Console\Api\Dto\Admin\MetricsSnapshot;
use Phlix\Console\Api\Dto\Admin\RouteStat;
use Phlix\Console\Config\TokenBundle;
use Phlix\Console\Msg\AdminMetricsLoadedMsg;
use Phlix\Console\Screen\AdminMetricsScreen;
use Phlix\Console\Tests\Api\FakeTransport;
use PHPUnit\Framework\TestCase;
use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Width;

/**
 * S-admin-22 — the metrics screen renders parsed DTOs.
 *
 * Laws pinned here: every server value crosses the Coerce sanitize boundary at
 * parse, so terminal control bytes can never reach the frame (drift arm); the
 * history bucket label is the SERVER-authored minute, never a host-local
 * re-formatting of it; and every composed panel line fits the frame content
 * budget even when the server sends CJK or pathological-length values.
 */
final class AdminMetricsScreenTest extends TestCase
{
    private function adminClient(): AdminMetricsClient
    {
        $api = new ApiClient('https://srv', new FakeTransport());
        $api->setToken(new TokenBundle('access-1', 'refresh-1', 'Bearer', time() + 3600));

        return new AdminMetricsClient($api);
    }

    private function loadedWith(MetricsSnapshot $snapshot, AdminMetricsLoadedMsg $msg, int $cols = 80): AdminMetricsScreen
    {
        $screen = new AdminMetricsScreen($this->adminClient(), $cols, 24);
        [$next] = $screen->update($msg);

        self::assertInstanceOf(AdminMetricsScreen::class, $next);
        self::assertEquals($snapshot, $next->snapshot(), 'the loaded snapshot is stored whole (readonly DTO value semantics)');

        return $next;
    }

    public function testSnapshotValuesRenderWithoutPerKeyGuards(): void
    {
        $snapshot = MetricsSnapshot::fromArray([
            'bytes_in_per_sec' => 1500.0,
            'bytes_out_per_sec' => 6789.0,
            'active_connections' => 3,
            'requests_per_sec' => 12.0,
            'error_rate' => 0.5,
            'p50_ms' => 5.0,
            'p95_ms' => 18.75,
            'p99_ms' => 40.0,
        ]);

        $view = Ansi::strip($this->loadedWith($snapshot, new AdminMetricsLoadedMsg($snapshot, [], [], []))->view());

        self::assertStringContainsString('Bytes in/sec    1,500', $view);
        self::assertStringContainsString('Active conns    3', $view);
        self::assertStringContainsString('Latency p95     19ms', $view);
    }

    public function testHistoryBucketRendersTheServerMinuteNotAHostLocalShift(): void
    {
        // The live bucket is FROM_UNIXTIME server-clock text. The old screen
        // probed is_numeric() and fell through to date('H:i', 0) — a host-local
        // garbage value. The DTO reads the authored minute positionally.
        $bucket = MetricBucket::fromArray([
            'bucket' => '2026-12-01 10:00:00',
            'requests' => 3,
            'errors' => 1,
            'p95_ms' => 12,
        ]);

        $view = Ansi::strip($this->loadedWith(
            MetricsSnapshot::zero(),
            new AdminMetricsLoadedMsg(MetricsSnapshot::zero(), [$bucket], [], []),
        )->view());

        self::assertStringContainsString('10:00  req:3  err:1  p95:12ms', $view);
        self::assertStringNotContainsString('07:00', $view, 'no host-local rebase of the server minute');
    }

    public function testControlBytesInServerValuesNeverReachTheFrame(): void
    {
        // Drift arm: real ESC/CSI bytes in user_id and remote_ip. Coerce kills
        // them at DTO parse — before any composition — so the frame can never
        // paint the injected sequence.
        $conn = ConnectionStat::fromArray([
            'id' => 'c-1',
            'kind' => "web\e[31msocket",
            'user_id' => "jo\e[31me",
            'remote_ip' => "\e]0;evil-prompt-title\a10.0.0.5",
            'opened_at' => 0,
        ]);

        $view = $this->loadedWith(
            MetricsSnapshot::zero(),
            new AdminMetricsLoadedMsg(MetricsSnapshot::zero(), [], [$conn], []),
        )->view();

        self::assertStringContainsString('websocket  user:joe', Ansi::strip($view));
        self::assertStringNotContainsString("\e[31m", $view, 'the injected red never survives parse');
        self::assertStringNotContainsString('evil-prompt-title', $view, 'the OSC title payload never survives parse');
    }

    public function testCjkAndOverlongValuesClampToTheFrameBudget(): void
    {
        $cols = 60;
        $conn = ConnectionStat::fromArray([
            'id' => str_repeat('x', 200),
            'kind' => '怪物映画の非常に長いタイトルがありますね本当に',
            'userId' => 'x',
            'user_id' => str_repeat('あ', 80),
            'remote_ip' => str_repeat('10.0.0.55555;', 40),
        ]);
        $route = RouteStat::fromArray([
            'route' => '/api/v1/メディア/' . str_repeat('セグメント', 30),
            'method' => 'GET',
            'request_count' => 90,
            'p95_ms' => 4.0,
        ]);

        $view = $this->loadedWith(
            MetricsSnapshot::zero(),
            new AdminMetricsLoadedMsg(MetricsSnapshot::zero(), [], [$conn], [$route]),
            $cols,
        )->view();

        // Chrome pads every frame line to exactly `cols` — the terminal law.
        // The clamp's job is that composed panel text (with its title/line
        // indentation) never breaks that: an overlong value would push the
        // line past cols and shatter the right border. Pathological CJK and
        // 200-cell values must still land inside; the ellipsis announces
        // every cut.
        foreach (explode("\n", Ansi::strip($view)) as $line) {
            self::assertLessThanOrEqual(
                $cols,
                Width::string($line),
                'no rendered line overflows the terminal width: ' . $line,
            );
        }

        self::assertStringContainsString('…', Ansi::strip($view), 'clamped rows announce the cut');
    }

    public function testEmptyListsRenderTheHonestPlaceholders(): void
    {
        $view = Ansi::strip($this->loadedWith(
            MetricsSnapshot::zero(),
            new AdminMetricsLoadedMsg(MetricsSnapshot::zero(), [], [], []),
        )->view());

        self::assertStringContainsString('No history data.', $view);
        self::assertStringContainsString('No active connections.', $view);
        self::assertStringContainsString('No route data.', $view);
    }
}
