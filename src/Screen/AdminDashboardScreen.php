<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Screen;

use Phlix\Console\Api\Admin\AdminDashboardClient;
use Phlix\Console\Api\Dto\Admin\AdminDashboard;
use Phlix\Console\I18n\Lang;
use Phlix\Console\Msg\AdminDashboardFailedMsg;
use Phlix\Console\Msg\AdminDashboardLoadedMsg;
use Phlix\Console\Msg\NavigateBackMsg;
use Phlix\Console\Ui\Bytes;
use Phlix\Console\Ui\Chrome;
use Phlix\Console\Ui\Panel;
use SugarCraft\Core\Cmd;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Core\SubscriptionCapable;

/**
 * The admin Dashboard: read-only panels rendered from one fan-out fetch
 * ({@see AdminDashboardClient::dashboard()} → {@see AdminDashboard}) — Now Playing,
 * Storage (humanized bytes per type + total), Top Users, Top Media, and Recent
 * Activity. `r` refetches; Esc/q go back. A fetch failure shows a line plus a
 * retry hint; an auth failure surfaces a session expiry. A single panel whose
 * fan-out leg failed renders a per-panel unavailable line while the other panels
 * still show ([phlix-console-admin-044]).
 *
 * The stacked panels share a row budget derived from {@see Chrome::bodyHeight()}
 * — the exact number of body lines the frame shows at the current height — so
 * nothing hides below the fold: a panel the budget cannot fully serve keeps its
 * last line for an explicit '+N more' marker ([phlix-console-admin-025]).
 *
 * The client is injected (built locally by the App from its shared ApiClient, so
 * the App holds no AdminDashboardClient field). Stable collaborators are readonly; the
 * loaded data + flags are private mutable view state set via clone-mutate (the
 * established screen idiom). The panel mirrors {@see StatsScreen}'s read-only
 * style.
 */
final class AdminDashboardScreen implements Breadcrumbed, Themed
{
    use SubscriptionCapable;
    use ThemedScreen;
    use ResizesTo;
    use TranslatesAuthErrors;
    use LoadState;
    use RetriesFailedLoad;

    private const HINT = 'r  refresh      q/Esc  back';

    /**
     * How many leaderboard / activity rows each panel shows at full height —
     * the data cap per panel. The shared row budget in {@see fitPanels()} may
     * cut a panel below this at short terminals, and rows beyond this cap are
     * disclosed by the '+N more' marker.
     */
    private const PANEL_ROWS = 5;

    private ?AdminDashboard $dashboard = null;
    /** @var list<string> */
    private array $crumbs = [];

    public function __construct(
        private readonly AdminDashboardClient $admin,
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
        return Cmd::promise(fn () => $this->admin->dashboard()->then(
            static fn (AdminDashboard $dashboard): Msg => new AdminDashboardLoadedMsg($dashboard),
            static fn (\Throwable $e): Msg => self::expiredOr($e, new AdminDashboardFailedMsg(Lang::t('admin.dashboard.load_failed'))),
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
        if ($msg instanceof AdminDashboardLoadedMsg) {
            return [$this->withDashboard($msg->dashboard), null];
        }
        if ($msg instanceof AdminDashboardFailedMsg) {
            return [$this->withError($msg->message), null];
        }

        return [$this, null];
    }

    public function view(): string
    {
        return Chrome::frame(Lang::t('admin.dashboard.title'), $this->body(), self::HINT, $this->cols, $this->rows, $this->crumbs, $this->theme());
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
        // A loaded screen always carries a dashboard (the loaded flag and the DTO
        // are set together); the null check keeps the "still loading" copy and the
        // initial state on the same branch.
        $dashboard = $this->dashboard;
        if ($this->loading || $dashboard === null) {
            return "\n  " . Lang::t('admin.dashboard.loading');
        }

        $panels = [
            $this->nowPlayingPanel($dashboard),
            $this->storagePanel($dashboard),
            $this->topUsersPanel($dashboard),
            $this->topMediaPanel($dashboard),
            $this->activityPanel($dashboard),
        ];

        return $this->fitPanels($panels);
    }

    /**
     * [phlix-console-admin-025] Fit the stacked panels into the body the frame
     * actually shows. The budget is derived from {@see Chrome::bodyHeight()}
     * (the exact number of body lines {@see Chrome::frame()} displays at
     * $this->rows), not PANEL_ROWS math alone: every panel spends a title line
     * plus a blank separator (2 fixed lines, counted up front), and what is
     * left over is shared out round-robin over the panels' data lines. A panel
     * the share cannot fully serve keeps its last shared line for an explicit
     * '+N more' marker, so hidden rows are disclosed instead of sitting below
     * the fold; a panel starved to zero lines still shows its title.
     *
     * @param list<array{title: string, rows: list<string>, extra: int}> $panels
     */
    private function fitPanels(array $panels): string
    {
        $count = count($panels);
        $available = max(0, Chrome::bodyHeight($this->rows) - 2 * $count);

        // What each panel would spend: every data line, plus the marker line a
        // capped panel (extra > 0) needs to disclose the rows it holds back.
        /** @var list<int> $demand */
        $demand = [];
        foreach ($panels as $panel) {
            $demand[] = count($panel['rows']) + ($panel['extra'] > 0 ? 1 : 0);
        }

        // One line per panel first (a marker alone is still a disclosure), then
        // round-robin the rest to panels that can still use one.
        /** @var list<int> $quota */
        $quota = [];
        for ($i = 0; $i < $count; $i++) {
            $take = $available > 0 ? 1 : 0;
            $quota[] = $take;
            $available -= $take;
        }
        while ($available > 0) {
            $grew = false;
            for ($i = 0; $i < $count && $available > 0; $i++) {
                if ($quota[$i] < $demand[$i]) {
                    $quota[$i]++;
                    $available--;
                    $grew = true;
                }
            }
            if (!$grew) {
                break;
            }
        }

        $sections = [];
        for ($i = 0; $i < $count; $i++) {
            $sections[] = $this->renderFittedPanel($panels[$i], $quota[$i], $demand[$i]);
        }

        return "\n" . implode("\n\n", $sections);
    }

    /**
     * One fitted section: all data lines (plus the cap marker, if any) when
     * the quota covers the demand; otherwise the data lines the quota leaves
     * after its marker line, and the marker counts every row held back.
     *
     * @param array{title: string, rows: list<string>, extra: int} $panel
     */
    private function renderFittedPanel(array $panel, int $quota, int $demand): string
    {
        if ($quota === 0) {
            // Starved terminal: the title line (already counted in the 2-line
            // per-panel overhead) is all that fits.
            return '  ' . $panel['title'];
        }

        if ($quota >= $demand) {
            $rows = $panel['rows'];
            if ($panel['extra'] > 0) {
                $rows[] = Lang::t('admin.dashboard.more_rows', ['count' => $panel['extra']]);
            }

            return Panel::titled($panel['title'], $rows);
        }

        $shown = $quota - 1; // the panel's last shared line is the marker
        $hidden = $panel['extra'] + (count($panel['rows']) - $shown);
        $rows = array_slice($panel['rows'], 0, $shown);
        $rows[] = Lang::t('admin.dashboard.more_rows', ['count' => $hidden]);

        return Panel::titled($panel['title'], $rows);
    }

    /**
     * [phlix-console-admin-044] a panel whose fan-out leg failed renders its
     * title with an unavailable line instead of data — the other panels are
     * unaffected because the client records failed legs per-panel.
     *
     * @return array{title: string, rows: list<string>, extra: int}
     */
    private function unavailablePanel(string $titleKey): array
    {
        return $this->panel($titleKey, [Lang::t('admin.dashboard.panel_unavailable')]);
    }

    /**
     * A panel's shape for the shared row budget: its title, the data lines it
     * shows at full height, and $extra rows that exist beyond those lines
     * (disclosed by the '+N more' marker, not silently dropped).
     *
     * @param list<string> $rows
     *
     * @return array{title: string, rows: list<string>, extra: int}
     */
    private function panel(string $titleKey, array $rows, int $extra = 0): array
    {
        return ['title' => Lang::t($titleKey), 'rows' => $rows, 'extra' => $extra];
    }

    /** @return array{title: string, rows: list<string>, extra: int} */
    private function nowPlayingPanel(AdminDashboard $dashboard): array
    {
        if (in_array('nowPlaying', $dashboard->unavailable, true)) {
            return $this->unavailablePanel('admin.dashboard.panel_now_playing');
        }
        if ($dashboard->nowPlaying === []) {
            return $this->panel('admin.dashboard.panel_now_playing', [Lang::t('admin.dashboard.empty_now_playing')]);
        }

        $lines = [];
        foreach ($dashboard->nowPlaying as $session) {
            $pct = (int) round($session->progressPercent);
            $lines[] = $session->watcherLabel() . ' — ' . $session->titleLabel() . ' (' . $pct . '%)';
        }

        return $this->panel('admin.dashboard.panel_now_playing', $lines);
    }

    /** @return array{title: string, rows: list<string>, extra: int} */
    private function storagePanel(AdminDashboard $dashboard): array
    {
        if (in_array('storage', $dashboard->unavailable, true)) {
            return $this->unavailablePanel('admin.dashboard.panel_storage');
        }
        $storage = $dashboard->storage;
        $lines = [
            Lang::t('admin.dashboard.storage_movies') . Bytes::human($storage->movieBytes),
            Lang::t('admin.dashboard.storage_series') . Bytes::human($storage->seriesBytes),
            Lang::t('admin.dashboard.storage_music') . Bytes::human($storage->musicBytes),
            Lang::t('admin.dashboard.storage_photos') . Bytes::human($storage->photoBytes),
            Lang::t('admin.dashboard.storage_transcode_cache') . Bytes::human($storage->transcodeCacheBytes),
            Lang::t('admin.dashboard.storage_total') . Bytes::human($storage->totalBytes()),
        ];

        return $this->panel('admin.dashboard.panel_storage', $lines);
    }

    /** @return array{title: string, rows: list<string>, extra: int} */
    private function topUsersPanel(AdminDashboard $dashboard): array
    {
        if (in_array('topUsers', $dashboard->unavailable, true)) {
            return $this->unavailablePanel('admin.dashboard.panel_top_users');
        }
        if ($dashboard->topUsers === []) {
            return $this->panel('admin.dashboard.panel_top_users', [Lang::t('admin.dashboard.empty_top_users')]);
        }

        $lines = [];
        foreach (array_slice($dashboard->topUsers, 0, self::PANEL_ROWS) as $user) {
            $lines[] = $user->label() . ' — ' . Lang::t($user->playCount === 1 ? 'admin.dashboard.plays_one' : 'admin.dashboard.plays_many', ['count' => $user->playCount]);
        }

        return $this->panel('admin.dashboard.panel_top_users', $lines, max(0, count($dashboard->topUsers) - self::PANEL_ROWS));
    }

    /** @return array{title: string, rows: list<string>, extra: int} */
    private function topMediaPanel(AdminDashboard $dashboard): array
    {
        if (in_array('topMedia', $dashboard->unavailable, true)) {
            return $this->unavailablePanel('admin.dashboard.panel_top_media');
        }
        if ($dashboard->topMedia === []) {
            return $this->panel('admin.dashboard.panel_top_media', [Lang::t('admin.dashboard.empty_top_media')]);
        }

        $lines = [];
        foreach (array_slice($dashboard->topMedia, 0, self::PANEL_ROWS) as $item) {
            $lines[] = $item->label() . ' — ' . Lang::t($item->playCount === 1 ? 'admin.dashboard.plays_one' : 'admin.dashboard.plays_many', ['count' => $item->playCount]);
        }

        return $this->panel('admin.dashboard.panel_top_media', $lines, max(0, count($dashboard->topMedia) - self::PANEL_ROWS));
    }

    /** @return array{title: string, rows: list<string>, extra: int} */
    private function activityPanel(AdminDashboard $dashboard): array
    {
        if (in_array('activity', $dashboard->unavailable, true)) {
            return $this->unavailablePanel('admin.dashboard.panel_recent_activity');
        }
        if ($dashboard->activity === []) {
            return $this->panel('admin.dashboard.panel_recent_activity', [Lang::t('admin.dashboard.empty_recent_activity')]);
        }

        $lines = [];
        foreach (array_slice($dashboard->activity, 0, self::PANEL_ROWS) as $entry) {
            $lines[] = $entry->occurredAt . '  ' . $entry->actorLabel() . '  ' . $entry->eventType;
        }

        return $this->panel('admin.dashboard.panel_recent_activity', $lines, max(0, count($dashboard->activity) - self::PANEL_ROWS));
    }

    // ---- immutable copies (clone-mutate) -------------------------------

    private function withDashboard(AdminDashboard $dashboard): self
    {
        $next = clone $this;
        $next->dashboard = $dashboard;
        $next->loading = false;
        $next->error = null;

        return $next;
    }

    // ---- breadcrumb ----------------------------------------------------

    public function crumbLabel(): string
    {
        return Lang::t('adminmenu.dashboard');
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

    public function dashboard(): ?AdminDashboard
    {
        return $this->dashboard;
    }
}
