<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Screen;

use Phlix\Console\I18n\Lang;
use Phlix\Console\Msg\NavigateBackMsg;
use Phlix\Console\Msg\OpenAdminSectionMsg;
use Phlix\Console\Route;
use Phlix\Console\Ui\Chrome;
use Phlix\Console\Ui\Table;
use SugarCraft\Core\Cmd;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Core\SubscriptionCapable;

/**
 * The admin area's section index: a borderless {@see Table} listing every admin
 * surface (Dashboard, Users, Server Settings, …, Live TV) so the whole admin
 * structure is visible up front. EVERY surface is now wired and available (Live TV
 * was the last). Cast is NOT an admin section — it ships as a DetailScreen `C`
 * action. ↑/↓ move the selection; Enter on a section emits an
 * {@see OpenAdminSectionMsg} (the App pushes that section's screen); Esc/q go back.
 *
 * Stable collaborators are readonly; the selection is private mutable view state
 * copied via clone-mutate (the established screen idiom). The screen is the
 * scaffolding all later admin surfaces hang off — adding a surface is one
 * {@see SECTIONS} row plus its {@see Route} + screen.
 *
 * Defense in depth [finding console-admin-052]: the real gate is at route entry
 * (the palette offers the Admin action only to an admin, and the App handlers
 * re-check the flag before mounting anything); the listing itself is ALSO
 * role-filtered at build time, so a screen mounted for a non-admin by a direct
 * `:admin...` bind renders zero admin entries.
 */
final class AdminMenuScreen implements Breadcrumbed, Themed
{
    use SubscriptionCapable;
    use ThemedScreen;
    use ResizesTo;

    private const HINT = '↑↓  select      ↵  open      q/Esc  back';
    private const STATUS_WIDTH = 16;

    /**
     * The full admin section set, in display order. Each entry is the section's
     * label catalog key, the {@see Route} to push when selected, and whether it is available
     * (every surface is now wired, so all are available — the keys are kept for a
     * stable section schema and the App's routing).
     *
     * @var list<array{key: string, route: ?Route, available: bool}>
     */
    private const SECTIONS = [
        ['key' => 'adminmenu.dashboard', 'route' => Route::AdminDashboard, 'available' => true],
        ['key' => 'adminmenu.users', 'route' => Route::AdminUsers, 'available' => true],
        ['key' => 'adminmenu.settings', 'route' => Route::AdminSettings, 'available' => true],
        ['key' => 'adminmenu.transcoding', 'route' => Route::AdminTranscoding, 'available' => true],
        ['key' => 'adminmenu.plugins', 'route' => Route::AdminPlugins, 'available' => true],
        ['key' => 'adminmenu.plugin_updates', 'route' => Route::AdminPluginUpdate, 'available' => true],
        ['key' => 'adminmenu.libraries', 'route' => Route::AdminLibraries, 'available' => true],
        ['key' => 'adminmenu.logs', 'route' => Route::AdminLogs, 'available' => true],
        ['key' => 'adminmenu.backup', 'route' => Route::AdminBackup, 'available' => true],
        ['key' => 'adminmenu.dlna', 'route' => Route::AdminDlna, 'available' => true],
        ['key' => 'adminmenu.remote', 'route' => Route::AdminRemote, 'available' => true],
        ['key' => 'adminmenu.live_tv', 'route' => Route::AdminLiveTv, 'available' => true],
        ['key' => 'adminmenu.parental', 'route' => Route::AdminParentalControls, 'available' => true],
        ['key' => 'adminmenu.metrics', 'route' => Route::AdminMetrics, 'available' => true],
        ['key' => 'adminmenu.watch_history', 'route' => Route::AdminWatchHistory, 'available' => true],
        ['key' => 'adminmenu.duplicates', 'route' => Route::AdminDuplicates, 'available' => true],
        ['key' => 'adminmenu.webhooks', 'route' => Route::AdminWebhooks, 'available' => true],
        ['key' => 'adminmenu.auth_providers', 'route' => Route::AdminAuthProviders, 'available' => true],
        ['key' => 'adminmenu.restart', 'route' => Route::AdminServerRestart, 'available' => true],
        ['key' => 'adminmenu.filesystem', 'route' => Route::AdminFilesystem, 'available' => true],
    ];

    /**
     * The section rows visible to this screen's role — {@see SECTIONS} filtered
     * once at build time [finding console-admin-052]; empty for a non-admin.
     *
     * @var list<array{key: string, route: ?Route, available: bool}>
     */
    private readonly array $sections;

    private int $selected = 0;
    /** @var list<string> */
    private array $crumbs = [];

    public function __construct(
        private int $cols = 80,
        private int $rows = 24,
        bool $isAdmin = false,
    ) {
        // Deny by default: a caller that has not established the admin role gets
        // an empty listing; the App passes the live is_admin flag [console-admin-052].
        $this->sections = self::sectionsFor($isAdmin);
    }

    /**
     * The {@see SECTIONS} rows a role may see, filtered once at build time
     * [finding console-admin-052]: the whole set for an admin, none for anyone
     * else. Typed through the declared schema rather than the literal so the
     * nullable `route` arm stays honest for the listing's readers.
     *
     * @return list<array{key: string, route: ?Route, available: bool}>
     */
    private static function sectionsFor(bool $isAdmin): array
    {
        return $isAdmin ? self::SECTIONS : [];
    }

    public function init(): ?\Closure
    {
        return null;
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

        return [$this, null];
    }

    public function view(): string
    {
        return Chrome::frame(Lang::t('admin.chrome.root'), $this->body(), self::HINT . Table::positionIndicator(count($this->sections), $this->selected), $this->cols, $this->rows, $this->crumbs, $this->theme());
    }

    // ---- input ---------------------------------------------------------

    /** @return array{self, ?\Closure} */
    private function handleKey(KeyMsg $msg): array
    {
        if ($msg->type === KeyType::Escape || ($msg->type === KeyType::Char && $msg->rune === 'q')) {
            return [$this, Cmd::send(new NavigateBackMsg())];
        }
        if ($msg->type === KeyType::Enter) {
            return $this->openSelected();
        }
        if ($msg->type === KeyType::Up) {
            return [$this->moveSelection(-1), null];
        }
        if ($msg->type === KeyType::Down) {
            return [$this->moveSelection(1), null];
        }

        return [$this, null];
    }

    /** @return array{self, ?\Closure} */
    private function openSelected(): array
    {
        // With the listing role-filtered [console-admin-052] a non-admin mount has no
        // row to open; Enter is then an honest no-op, never a forced Admin route.
        $section = $this->sections[$this->selected] ?? null;
        if ($section === null) {
            return [$this, null];
        }
        // Every section is wired now; Enter opens the selected one. The `?? Admin`
        // satisfies the nullable schema type — no live row has a null route.
        $route = $section['route'] ?? Route::Admin;

        return [$this, Cmd::send(new OpenAdminSectionMsg($route))];
    }

    private function moveSelection(int $delta): self
    {
        $count = count($this->sections);
        $selected = max(0, min($count - 1, $this->selected + $delta));
        if ($selected === $this->selected) {
            return $this;
        }
        $next = clone $this;
        $next->selected = $selected;

        return $next;
    }

    // ---- rendering -----------------------------------------------------

    private function body(): string
    {
        $rows = [];
        foreach ($this->sections as $section) {
            $rows[] = [Lang::t($section['key']), Lang::t('admin.menu.status_available')];
        }

        return Table::render([
            ['title' => Lang::t('admin.menu.section_header'), 'width' => 0],
            ['title' => Lang::t('admin.menu.status_header'), 'width' => self::STATUS_WIDTH, 'align' => 'right'],
        ], $rows, $this->selected, $this->cols - 4, $this->viewportRows());
    }

    private function viewportRows(): int
    {
        // The content panel fills the frame; window the section rows to the body
        // height less the table's header + separator (2) so the selected row is
        // never clipped.
        return max(1, Chrome::bodyHeight($this->rows) - 2);
    }

    // ---- breadcrumb ----------------------------------------------------

    public function crumbLabel(): string
    {
        return Lang::t('admin.chrome.root');
    }

    public function withCrumbs(array $trail): static
    {
        $next = clone $this;
        $next->crumbs = $trail;

        return $next;
    }

    // ---- accessors (for tests) ----------------------------------------

    public function selectedIndex(): int
    {
        return $this->selected;
    }

    /** The selected section's label (e.g. "Dashboard"); '' when the listing is empty. */
    public function selectedLabel(): string
    {
        $key = $this->sections[$this->selected]['key'] ?? null;

        return $key === null ? '' : Lang::t($key);
    }

    /**
     * The section set visible to this screen's role (label / route / availability),
     * in display order — the full planned set for an admin, none for anyone else
     * [finding console-admin-052].
     *
     * @return list<array{label: string, route: ?Route, available: bool}>
     */
    public function sections(): array
    {
        return array_map(
            static fn (array $s): array => [
                'label' => Lang::t($s['key']),
                'route' => $s['route'],
                'available' => $s['available'],
            ],
            $this->sections,
        );
    }
}
