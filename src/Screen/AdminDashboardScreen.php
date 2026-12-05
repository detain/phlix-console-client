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

    /** How many leaderboard / activity rows each panel shows. */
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

        $sections = [
            $this->nowPlayingPanel($dashboard),
            $this->storagePanel($dashboard),
            $this->topUsersPanel($dashboard),
            $this->topMediaPanel($dashboard),
            $this->activityPanel($dashboard),
        ];

        return "\n" . implode("\n\n", $sections);
    }

    /**
     * [phlix-console-admin-044] a panel whose fan-out leg failed renders its
     * title with an unavailable line instead of data — the other panels are
     * unaffected because the client records failed legs per-panel.
     */
    private function unavailablePanel(string $titleKey): string
    {
        return Panel::titled(Lang::t($titleKey), [Lang::t('admin.dashboard.panel_unavailable')]);
    }

    private function nowPlayingPanel(AdminDashboard $dashboard): string
    {
        if (in_array('nowPlaying', $dashboard->unavailable, true)) {
            return $this->unavailablePanel('admin.dashboard.panel_now_playing');
        }
        if ($dashboard->nowPlaying === []) {
            return Panel::titled(Lang::t('admin.dashboard.panel_now_playing'), [Lang::t('admin.dashboard.empty_now_playing')]);
        }

        $lines = [];
        foreach ($dashboard->nowPlaying as $session) {
            $pct = (int) round($session->progressPercent);
            $lines[] = $session->watcherLabel() . ' — ' . $session->titleLabel() . ' (' . $pct . '%)';
        }

        return Panel::titled(Lang::t('admin.dashboard.panel_now_playing'), $lines);
    }

    private function storagePanel(AdminDashboard $dashboard): string
    {
        if (in_array('storage', $dashboard->unavailable, true)) {
            return $this->unavailablePanel('admin.dashboard.panel_storage');
        }
        $storage = $dashboard->storage;
        $lines = [
            Lang::t('admin.dashboard.storage_movies') . self::humanBytes($storage->movieBytes),
            Lang::t('admin.dashboard.storage_series') . self::humanBytes($storage->seriesBytes),
            Lang::t('admin.dashboard.storage_music') . self::humanBytes($storage->musicBytes),
            Lang::t('admin.dashboard.storage_photos') . self::humanBytes($storage->photoBytes),
            Lang::t('admin.dashboard.storage_transcode_cache') . self::humanBytes($storage->transcodeCacheBytes),
            Lang::t('admin.dashboard.storage_total') . self::humanBytes($storage->totalBytes()),
        ];

        return Panel::titled(Lang::t('admin.dashboard.panel_storage'), $lines);
    }

    private function topUsersPanel(AdminDashboard $dashboard): string
    {
        if (in_array('topUsers', $dashboard->unavailable, true)) {
            return $this->unavailablePanel('admin.dashboard.panel_top_users');
        }
        if ($dashboard->topUsers === []) {
            return Panel::titled(Lang::t('admin.dashboard.panel_top_users'), [Lang::t('admin.dashboard.empty_top_users')]);
        }

        $lines = [];
        foreach (array_slice($dashboard->topUsers, 0, self::PANEL_ROWS) as $user) {
            $lines[] = $user->label() . ' — ' . Lang::t($user->playCount === 1 ? 'admin.dashboard.plays_one' : 'admin.dashboard.plays_many', ['count' => $user->playCount]);
        }

        return Panel::titled(Lang::t('admin.dashboard.panel_top_users'), $lines);
    }

    private function topMediaPanel(AdminDashboard $dashboard): string
    {
        if (in_array('topMedia', $dashboard->unavailable, true)) {
            return $this->unavailablePanel('admin.dashboard.panel_top_media');
        }
        if ($dashboard->topMedia === []) {
            return Panel::titled(Lang::t('admin.dashboard.panel_top_media'), [Lang::t('admin.dashboard.empty_top_media')]);
        }

        $lines = [];
        foreach (array_slice($dashboard->topMedia, 0, self::PANEL_ROWS) as $item) {
            $lines[] = $item->label() . ' — ' . Lang::t($item->playCount === 1 ? 'admin.dashboard.plays_one' : 'admin.dashboard.plays_many', ['count' => $item->playCount]);
        }

        return Panel::titled(Lang::t('admin.dashboard.panel_top_media'), $lines);
    }

    private function activityPanel(AdminDashboard $dashboard): string
    {
        if (in_array('activity', $dashboard->unavailable, true)) {
            return $this->unavailablePanel('admin.dashboard.panel_recent_activity');
        }
        if ($dashboard->activity === []) {
            return Panel::titled(Lang::t('admin.dashboard.panel_recent_activity'), [Lang::t('admin.dashboard.empty_recent_activity')]);
        }

        $lines = [];
        foreach (array_slice($dashboard->activity, 0, self::PANEL_ROWS) as $entry) {
            $lines[] = $entry->occurredAt . '  ' . $entry->actorLabel() . '  ' . $entry->eventType;
        }

        return Panel::titled(Lang::t('admin.dashboard.panel_recent_activity'), $lines);
    }

    /**
     * Humanize a byte count to a KiB/MiB/GiB/… string (binary 1024 steps),
     * rounded to one decimal above bytes. A negative count clamps to "0 B".
     */
    private static function humanBytes(int $bytes): string
    {
        if ($bytes <= 0) {
            return '0 B';
        }

        $units = ['B', 'KiB', 'MiB', 'GiB', 'TiB', 'PiB'];
        $size = (float) $bytes;
        $unit = 0;
        while ($size >= 1024.0 && $unit < count($units) - 1) {
            $size /= 1024.0;
            ++$unit;
        }

        return $unit === 0
            ? $bytes . ' B'
            : number_format($size, 1) . ' ' . $units[$unit];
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
