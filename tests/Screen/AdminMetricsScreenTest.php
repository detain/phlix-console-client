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
use Phlix\Console\Msg\AdminMetricsFailedMsg;
use Phlix\Console\Msg\AdminMetricsLoadedMsg;
use Phlix\Console\Msg\SessionExpiredMsg;
use Phlix\Console\Screen\AdminMetricsScreen;
use Phlix\Console\Tests\Api\FakeTransport;
use Phlix\Console\Tests\Support\PromiseHarness;
use PHPUnit\Framework\TestCase;
use SugarCraft\Core\AsyncCmd;
use SugarCraft\Core\BatchMsg;
use SugarCraft\Core\Msg;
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
    use PromiseHarness;

    /** Wrap a `data` payload in the MetricsController `{success, data}` envelope. */
    private function envelope(mixed $data): array
    {
        return ['success' => true, 'data' => $data];
    }

    private function screenWith(FakeTransport $transport): AdminMetricsScreen
    {
        $api = new ApiClient('https://srv', $transport);
        $api->setToken(new TokenBundle('access-1', 'refresh-1', 'Bearer', time() + 3600));

        return new AdminMetricsScreen(new AdminMetricsClient($api), 80, 24);
    }

    /** Drive init() → the loaded/failed Msg through the command. */
    private function runCmd(\Closure $cmd): ?Msg
    {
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
            $msg = $this->hAwait($result->promise);
            if ($msg instanceof \Throwable) {
                throw $msg;
            }

            return $msg instanceof Msg ? $msg : null;
        }

        return $result instanceof Msg ? $result : null;
    }

    /** The canned snapshot body every fan-out test shares. */
    private function snapshotBody(): array
    {
        return [
            'bytes_in_per_sec' => 1500.0,
            'bytes_out_per_sec' => 6789.0,
            'active_connections' => 3,
            'requests_per_sec' => 12.0,
            'error_rate' => 0.5,
            'p50_ms' => 5.0,
            'p95_ms' => 18.75,
            'p99_ms' => 40.0,
        ];
    }

    // ---- [finding console-admin-002] the fetch fans out to all four rails ----

    public function testInitFansOutToAllFourMetricsEndpoints(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->envelope($this->snapshotBody()))
            ->json(200, $this->envelope([
                ['bucket' => '2026-12-01 10:00:00', 'requests' => 3, 'errors' => 1, 'p95_ms' => 12],
            ]))
            ->json(200, $this->envelope([
                ['id' => 'c-1', 'kind' => 'websocket', 'user_id' => 'joe', 'remote_ip' => '10.0.0.5', 'opened_at' => 0],
            ]))
            ->json(200, $this->envelope([
                ['route' => '/api/v1/media', 'method' => 'GET', 'request_count' => 90, 'p95_ms' => 4.0],
            ]));

        $msg = $this->runCmd($this->screenWith($transport)->init());

        self::assertInstanceOf(AdminMetricsLoadedMsg::class, $msg);
        self::assertSame(4, $transport->requestCount(), 'all four rails are fetched, not just the snapshot');
        $urls = array_column($transport->requests, 'url');
        foreach (['/snapshot', '/history', '/connections', '/routes'] as $rail) {
            $dialled = array_filter(
                $urls,
                static fn (string $url): bool => str_contains($url, '/api/v1/admin/metrics' . $rail),
            );
            self::assertNotEmpty($dialled, 'the ' . $rail . ' rail is dialed');
        }
    }

    public function testFanOutRendersRealDataInEveryPanel(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->envelope($this->snapshotBody()))
            ->json(200, $this->envelope([
                ['bucket' => '2026-12-01 10:00:00', 'requests' => 3, 'errors' => 1, 'p95_ms' => 12],
            ]))
            ->json(200, $this->envelope([
                ['id' => 'c-1', 'kind' => 'websocket', 'user_id' => 'joe', 'remote_ip' => '10.0.0.5', 'opened_at' => 0],
            ]))
            ->json(200, $this->envelope([
                ['route' => '/api/v1/media', 'method' => 'GET', 'request_count' => 90, 'p95_ms' => 4.0],
            ]));

        $screen = $this->screenWith($transport);
        $msg = $this->runCmd($screen->init());
        self::assertInstanceOf(AdminMetricsLoadedMsg::class, $msg);
        [$loaded] = $screen->update($msg);

        $view = Ansi::strip($loaded->view());

        self::assertStringContainsString('Bytes in/sec    1,500', $view, 'snapshot panel renders wire data');
        self::assertStringContainsString('10:00  req:3  err:1  p95:12ms', $view, 'history renders the wire bucket');
        self::assertStringContainsString('websocket  user:joe  ip:10.0.0.5', $view, 'connections render the wire row');
        self::assertStringContainsString('GET /api/v1/media  90  p95:4ms', $view, 'routes panel renders the wire row');
        self::assertStringNotContainsString('No history data.', $view, 'the placeholder yields to real rows');
        self::assertStringNotContainsString('No active connections.', $view);
        self::assertStringNotContainsString('No route data.', $view);
    }

    public function testADeadRailSettlesToItsPlaceholderWhileTheRestRenders(): void
    {
        // Per-leg tolerance (the dashboard idiom): the connections rail 500s;
        // the other three still render and the dead one shows its honest
        // empty placeholder — the screen never dies for one leg.
        $transport = (new FakeTransport())
            ->json(200, $this->envelope($this->snapshotBody()))
            ->json(200, $this->envelope([
                ['bucket' => '2026-12-01 10:00:00', 'requests' => 3, 'errors' => 1, 'p95_ms' => 12],
            ]))
            ->json(500, ['error' => 'boom'])
            ->json(200, $this->envelope([
                ['route' => '/api/v1/media', 'method' => 'GET', 'request_count' => 90, 'p95_ms' => 4.0],
            ]));

        $screen = $this->screenWith($transport);
        $msg = $this->runCmd($screen->init());
        self::assertInstanceOf(AdminMetricsLoadedMsg::class, $msg, 'a single dead leg does not sink the load');
        [$loaded] = $screen->update($msg);

        $view = Ansi::strip($loaded->view());

        self::assertStringContainsString('No active connections.', $view, 'the dead rail renders its placeholder');
        self::assertStringContainsString('10:00  req:3', $view, 'the surviving rails still render');
        self::assertStringContainsString('GET /api/v1/media', $view);
        self::assertNull($loaded->error());
    }

    public function testASnapshotFailureIsTheLoadFailure(): void
    {
        // The snapshot is the screen's spine: its leg failing (while the other
        // three answer) is the error + retry path, not a half-rendered frame.
        $transport = (new FakeTransport())
            ->json(500, ['error' => 'boom'])
            ->json(200, $this->envelope([]))
            ->json(200, $this->envelope([]))
            ->json(200, $this->envelope([]));

        $screen = $this->screenWith($transport);
        $msg = $this->runCmd($screen->init());

        self::assertInstanceOf(AdminMetricsFailedMsg::class, $msg);
    }

    public function testAnAuthErrorOnAnyLegSurfacesSessionExpired(): void
    {
        // Session expiry stays global: the history leg 401s (no refresh token
        // queued by the caller's token bundle... it is present, so force the
        // AuthError with a bare token) and the join classifies it.
        $transport = (new FakeTransport())
            ->json(200, $this->envelope($this->snapshotBody()))
            ->json(401, ['error' => 'expired'])
            ->json(200, $this->envelope([]))
            ->json(200, $this->envelope([]));

        $api = new ApiClient('https://srv', $transport);
        $api->setToken(new TokenBundle('access-1', '', 'Bearer', time() + 3600));
        $screen = new AdminMetricsScreen(new AdminMetricsClient($api), 80, 24);

        $msg = $this->runCmd($screen->init());

        self::assertInstanceOf(SessionExpiredMsg::class, $msg);
        self::assertSame(4, $transport->requestCount(), 'every leg settles before the join classifies the expiry');
    }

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
