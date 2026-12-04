<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Screen;

use Phlix\Console\Api\Admin\AdminClient;
use Phlix\Console\Api\AuthError;
use Phlix\Console\Api\Dto\Admin\ConnectionStat;
use Phlix\Console\Api\Dto\Admin\MetricBucket;
use Phlix\Console\Api\Dto\Admin\MetricsSnapshot;
use Phlix\Console\Api\Dto\Admin\RouteStat;
use Phlix\Console\I18n\Lang;
use Phlix\Console\Msg\AdminMetricsFailedMsg;
use Phlix\Console\Msg\AdminMetricsLoadedMsg;
use Phlix\Console\Msg\NavigateBackMsg;
use Phlix\Console\Msg\SessionExpiredMsg;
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
 * routes). `r` refetches; Esc/q go back. A fetch failure shows a line plus a
 * retry hint; an auth failure surfaces a session expiry.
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
 * the App holds no AdminClient field). Stable collaborators are readonly; the
 * loaded data + flags are private mutable view state set via clone-mutate (the
 * established screen idiom).
 */
final class AdminMetricsScreen implements Breadcrumbed, Themed
{
    use SubscriptionCapable;
    use ThemedScreen;
    use ResizesTo;

    private const SESSION_EXPIRED_KEY = 'auth.session_expired';
    private const LOAD_FAILED = 'Could not load the metrics.';
    private const HINT = 'r  refresh      q/Esc  back';

    private ?MetricsSnapshot $snapshot = null;
    /** @var list<MetricBucket> */
    private array $history = [];
    /** @var list<ConnectionStat> */
    private array $connections = [];
    /** @var list<RouteStat> */
    private array $routes = [];
    private bool $loaded = false;
    private ?string $error = null;
    /** @var list<string> */
    private array $crumbs = [];

    public function __construct(
        private readonly AdminClient $admin,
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
        return Cmd::promise(fn () => $this->admin->metricsSnapshot()->then(
            static fn (MetricsSnapshot $snapshot): Msg => new AdminMetricsLoadedMsg($snapshot, [], [], []),
            static fn (\Throwable $e): Msg => $e instanceof AuthError
                ? new SessionExpiredMsg(Lang::t(self::SESSION_EXPIRED_KEY))
                : new AdminMetricsFailedMsg(self::LOAD_FAILED),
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
        return Chrome::frame('Admin · Metrics', $this->body(), self::HINT, $this->cols, $this->rows, $this->crumbs, $this->theme());
    }

    // ---- input ---------------------------------------------------------

    /** @return array{self, ?\Closure} */
    private function handleKey(KeyMsg $msg): array
    {
        if ($msg->type === KeyType::Escape || ($msg->type === KeyType::Char && $msg->rune === 'q')) {
            return [$this, Cmd::send(new NavigateBackMsg())];
        }
        if ($msg->type === KeyType::Char && $msg->rune === 'r') {
            return [$this->reloading(), $this->fetchCmd()];
        }

        return [$this, null];
    }

    // ---- rendering -----------------------------------------------------

    private function body(): string
    {
        if ($this->error !== null) {
            return "\n  " . Chrome::errorLine($this->error, $this->cols, $this->theme()) . "\n\n  Press r to retry.";
        }
        if (!$this->loaded) {
            return "\n  Loading metrics…";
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
            $this->clampLine('Bytes in/sec    ' . $this->formatFloat($snapshot->bytesInPerSec)),
            $this->clampLine('Bytes out/sec   ' . $this->formatFloat($snapshot->bytesOutPerSec)),
            $this->clampLine('Active conns    ' . $snapshot->activeConnections),
            $this->clampLine('Requests/sec    ' . $this->formatFloat($snapshot->requestsPerSec)),
            $this->clampLine('Error rate      ' . $this->formatFloat($snapshot->errorRate) . '%'),
            $this->clampLine('Latency p50     ' . $this->formatMs($snapshot->p50Ms)),
            $this->clampLine('Latency p95     ' . $this->formatMs($snapshot->p95Ms)),
            $this->clampLine('Latency p99     ' . $this->formatMs($snapshot->p99Ms)),
        ];

        return Panel::titled('Snapshot', $lines);
    }

    private function historyPanel(): string
    {
        if ($this->history === []) {
            return Panel::titled('History', ['No history data.']);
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

        return Panel::titled('History (recent)', $lines);
    }

    private function connectionsPanel(): string
    {
        if ($this->connections === []) {
            return Panel::titled('Live Connections', ['No active connections.']);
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

        return Panel::titled('Live Connections', $lines);
    }

    private function routesPanel(): string
    {
        if ($this->routes === []) {
            return Panel::titled('Top Routes', ['No route data.']);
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

        return Panel::titled('Top Routes', $lines);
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
        $next->loaded = true;
        $next->error = null;

        return $next;
    }

    private function withError(string $error): self
    {
        $next = clone $this;
        $next->error = $error;
        $next->loaded = true;

        return $next;
    }

    /** A copy back in the loading state (a manual `r` refetch). */
    private function reloading(): self
    {
        $next = clone $this;
        $next->loaded = false;
        $next->error = null;

        return $next;
    }

    // ---- breadcrumb ----------------------------------------------------

    public function crumbLabel(): string
    {
        return 'Metrics';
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
        return $this->loaded;
    }

    public function error(): ?string
    {
        return $this->error;
    }

    public function snapshot(): ?MetricsSnapshot
    {
        return $this->snapshot;
    }
}
