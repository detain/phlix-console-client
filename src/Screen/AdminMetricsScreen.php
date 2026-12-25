<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Screen;

use Phlix\Console\Api\Admin\AdminMetricsClient;
use Phlix\Console\Api\Dto\Admin\ConnectionStat;
use Phlix\Console\Api\Dto\Admin\MetricBucket;
use Phlix\Console\Api\Dto\Admin\MetricsSnapshot;
use Phlix\Console\Api\Dto\Admin\RouteStat;
use Phlix\Console\I18n\Lang;
use Phlix\Console\Msg\AdminMetricsFailedMsg;
use Phlix\Console\Msg\AdminMetricsLoadedMsg;
use Phlix\Console\Msg\NavigateBackMsg;
use Phlix\Console\Ui\Chrome;
use Phlix\Console\Ui\Panel;
use SugarCraft\Core\Cmd;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Core\SubscriptionCapable;
use SugarCraft\Core\Util\Width;

/**
 * The admin Metrics & Traffic screen: read-only panels showing server metrics
 * from the four {@see MetricsController} endpoints (snapshot, history, connections,
 * routes), fetched together through the per-leg-tolerant all() fan-out
 * ([finding console-admin-002]): a failed rail settles to the empty list its
 * panel already renders as an honest placeholder while the surviving rails
 * still show their data; only the snapshot — the screen's spine — failing
 * ends the load as a failure. `r` refetches; Esc/q go back. A fetch failure
 * shows a line plus a retry hint; an auth failure on ANY leg surfaces a
 * session expiry once every leg has settled.
 *
 * Every row arrives as a parsed DTO (S-admin-22): the snapshot is a typed
 * {@see MetricsSnapshot}, the series rows {@see MetricBucket}s carrying a
 * timezone-honest {@see MetricBucket::clockLabel()}, the live connections
 * {@see ConnectionStat}s with terminal-control-neutralised strings, and the
 * route table {@see RouteStat}s. The panels therefore render values without
 * per-key guards, and every composed line is clamped to the frame's content
 * budget so no server-authored string can push a row past the border.
 *
 * The client is injected (built locally by the App from its shared ApiClient, so
 * the App holds no AdminClient god-client field — the sub-client is local too).
 * Stable collaborators are readonly; the
 * loaded data + flags are private mutable view state set via clone-mutate (the
 * established screen idiom).
 */
final class AdminMetricsScreen implements Breadcrumbed, Themed
{
    use SubscriptionCapable;
    use ThemedScreen;
    use ResizesTo;
    use TranslatesAuthErrors;
    use LoadState;
    use RetriesFailedLoad;

    // Glyph hint bar — house-wide hint-bar keep class (docs-parsing/reflection
    // law); disclosed in scripts/check-i18n-hardcoded.php ratchet keeps.
    private const HINT = 'r  refresh      q/Esc  back';

    private ?MetricsSnapshot $snapshot = null;
    /** @var list<MetricBucket> */
    private array $history = [];
    /** @var list<ConnectionStat> */
    private array $connections = [];
    /** @var list<RouteStat> */
    private array $routes = [];
    /** @var list<string> */
    private array $crumbs = [];

    public function __construct(
        private readonly AdminMetricsClient $admin,
        private int $cols = 80,
        private int $rows = 24,
    ) {
    }

    public function init(): \Closure
    {
        return $this->fetchCmd();
    }

    private function fetchCmd(): \Closure
    {
        // [finding console-admin-002] the four rails are fetched together
        // through the client's per-leg-tolerant fan-out (the dashboard
        // idiom): a failed rail settles to the empty list its panel already
        // renders as an honest placeholder; only the snapshot — the screen's
        // spine — failing, or an auth failure on any leg, ends the load. The
        // client re-throws the AuthError after every leg settles, so this
        // reject arm stays the screen layer's single expiry choke point.
        return Cmd::promise(fn () => $this->admin->metricsAll()->then(
            /**
             * @param array{
             *     snapshot: MetricsSnapshot,
             *     history: list<MetricBucket>,
             *     connections: list<ConnectionStat>,
             *     routes: list<RouteStat>,
             * } $metrics
             */
            static fn (array $metrics): Msg => new AdminMetricsLoadedMsg(
                $metrics['snapshot'],
                $metrics['history'],
                $metrics['connections'],
                $metrics['routes'],
            ),
            static fn (\Throwable $e): Msg => self::expiredOr($e, new AdminMetricsFailedMsg(Lang::t('admin.metrics.load_failed'))),
        ));
    }

    /** @return array{self, ?\Closure} */
    public function update(Msg $msg): array
    {
        if ($msg instanceof WindowSizeMsg) {
            return [$this->resizedTo($msg->cols, $msg->rows), null];
        }
        if ($msg instanceof KeyMsg) {
            return $this->handleKey($msg);
        }
        if ($msg instanceof AdminMetricsLoadedMsg) {
            return [$this->withMetrics($msg->snapshot, $msg->history, $msg->connections, $msg->routes), null];
        }
        if ($msg instanceof AdminMetricsFailedMsg) {
            return [$this->withError($msg->message), null];
        }

        return [$this, null];
    }

    public function view(): string
    {
        return Chrome::frame(Lang::t('admin.metrics.title'), $this->body(), self::HINT, $this->cols, $this->rows, $this->crumbs, $this->theme());
    }

    // ---- input ---------------------------------------------------------

    /** @return array{self, ?\Closure} */
    private function handleKey(KeyMsg $msg): array
    {
        if ($msg->type === KeyType::Escape || ($msg->type === KeyType::Char && $msg->rune === 'q')) {
            return [$this, Cmd::send(new NavigateBackMsg())];
        }
        if ($msg->type === KeyType::Char && $msg->rune === 'r') {
            return $this->retryLoad();
        }

        return [$this, null];
    }

    // ---- rendering -----------------------------------------------------

    private function body(): string
    {
        if ($this->error !== null) {
            return "\n  " . Chrome::errorLine($this->error, $this->cols, $this->theme()) . "\n\n  " . Lang::t('admin.chrome.retry_hint');
        }
        if ($this->loading) {
            return "\n  " . Lang::t('admin.metrics.loading');
        }

        $sections = [
            $this->snapshotPanel(),
            $this->historyPanel(),
            $this->connectionsPanel(),
            $this->routesPanel(),
        ];

        return "\n" . implode("\n\n", array_filter($sections));
    }

    private function snapshotPanel(): string
    {
        $snapshot = $this->snapshot;
        if ($snapshot === null) {
            return '';
        }

        $lines = [
            $this->clampLine(Lang::t('admin.metrics.label_bytes_in') . $this->formatFloat($snapshot->bytesInPerSec)),
            $this->clampLine(Lang::t('admin.metrics.label_bytes_out') . $this->formatFloat($snapshot->bytesOutPerSec)),
            $this->clampLine(Lang::t('admin.metrics.label_active_conns') . $snapshot->activeConnections),
            $this->clampLine(Lang::t('admin.metrics.label_requests') . $this->formatFloat($snapshot->requestsPerSec)),
            $this->clampLine(Lang::t('admin.metrics.label_error_rate') . $this->formatFloat($snapshot->errorRate) . '%'),
            $this->clampLine(Lang::t('admin.metrics.label_latency_p50') . $this->formatMs($snapshot->p50Ms)),
            $this->clampLine(Lang::t('admin.metrics.label_latency_p95') . $this->formatMs($snapshot->p95Ms)),
            $this->clampLine(Lang::t('admin.metrics.label_latency_p99') . $this->formatMs($snapshot->p99Ms)),
        ];

        return Panel::titled(Lang::t('admin.metrics.panel_snapshot'), $lines);
    }

    private function historyPanel(): string
    {
        if ($this->history === []) {
            return Panel::titled(Lang::t('admin.metrics.panel_history'), [Lang::t('admin.metrics.empty_history')]);
        }

        $lines = [];
        foreach (array_slice($this->history, 0, 8) as $bucket) {
            // The bucket label is the SERVER's clock minute rendered by the DTO
            // (datetime strings verbatim, legacy epochs on a documented UTC basis
            // via gmdate) — never date(), which would rebase it into host-local.
            $time = $bucket->clockLabel();
            $req = $bucket->requests;
            $err = $bucket->errors;
            $lines[] = $this->clampLine("{$time}  req:{$req}  err:{$err}  p95:" . $this->formatMs($bucket->p95Ms));
        }

        return Panel::titled(Lang::t('admin.metrics.panel_history_recent'), $lines);
    }

    private function connectionsPanel(): string
    {
        if ($this->connections === []) {
            return Panel::titled(Lang::t('admin.metrics.panel_connections'), [Lang::t('admin.metrics.empty_connections')]);
        }

        $lines = [];
        foreach (array_slice($this->connections, 0, 10) as $conn) {
            // Strings arrive sanitized (Coerce::str law in ConnectionStat); an
            // empty field renders the same placeholder the old is_string guards used.
            $kind = $conn->kind !== '' ? $conn->kind : '?';
            $user = $conn->userId !== '' ? $conn->userId : 'anon';
            $ip = $conn->remoteIp !== '' ? $conn->remoteIp : '?';
            $lines[] = $this->clampLine("{$kind}  user:{$user}  ip:{$ip}");
        }

        return Panel::titled(Lang::t('admin.metrics.panel_connections'), $lines);
    }

    private function routesPanel(): string
    {
        if ($this->routes === []) {
            return Panel::titled(Lang::t('admin.metrics.panel_routes'), [Lang::t('admin.metrics.empty_routes')]);
        }

        $lines = [];
        foreach (array_slice($this->routes, 0, 10) as $route) {
            $method = $route->method !== '' ? $route->method : '?';
            $path = $route->route !== '' ? $route->route : '/?';
            $count = $route->requestCount;
            // One clipping convention estate-wide (M-CONSOLE-74): cell-aware
            // middle truncation keeps BOTH ends of the route grapheme-safe —
            // the old byte cut ('...' . substr(-27)) corrupted non-ASCII
            // paths and hid the head the operator scans for.
            if (Width::string($path) > 30) {
                $path = Width::truncateMiddle($path, 30);
            }
            $lines[] = $this->clampLine("{$method} {$path}  {$count}  p95:" . $this->formatMs($route->p95Ms));
        }

        return Panel::titled(Lang::t('admin.metrics.panel_routes'), $lines);
    }

    private function formatFloat(float $value): string
    {
        if ($value >= 1000) {
            return number_format($value, 0);
        }
        if ($value >= 1) {
            return number_format($value, 1);
        }

        return number_format($value, 2);
    }

    private function formatMs(float $value): string
    {
        if ($value >= 1000) {
            return number_format($value / 1000, 1) . 's';
        }

        return number_format($value, 0) . 'ms';
    }

    /**
     * Fit one composed panel line to the frame budget: Chrome gives the body
     * cols-4 cells, and Panel::titled bills four spaces of indent per line —
     * the line itself gets cols-8. Width::truncate strips any residual control
     * sequences and ends a cut line with the house '…'.
     */
    private function clampLine(string $line): string
    {
        return Width::truncate($line, max(1, $this->cols - 8));
    }

    // ---- immutable copies (clone-mutate) -------------------------------

    /**
     * @param list<MetricBucket>   $history
     * @param list<ConnectionStat> $connections
     * @param list<RouteStat>      $routes
     */
    private function withMetrics(MetricsSnapshot $snapshot, array $history, array $connections, array $routes): self
    {
        $next = clone $this;
        $next->snapshot = $snapshot;
        $next->history = $history;
        $next->connections = $connections;
        $next->routes = $routes;
        $next->loading = false;
        $next->error = null;

        return $next;
    }

    // ---- breadcrumb ----------------------------------------------------

    public function crumbLabel(): string
    {
        return Lang::t('adminmenu.metrics');
    }

    public function withCrumbs(array $trail): static
    {
        $next = clone $this;
        $next->crumbs = $trail;

        return $next;
    }

    // ---- accessors (for tests) ----------------------------------------

    public function isLoaded(): bool
    {
        return !$this->loading;
    }

    public function snapshot(): ?MetricsSnapshot
    {
        return $this->snapshot;
    }
}
