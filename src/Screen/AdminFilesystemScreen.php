<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Screen;

use Phlix\Console\Api\Admin\AdminClient;
use Phlix\Console\Api\AuthError;
use Phlix\Console\I18n\Lang;
use Phlix\Console\Msg\AdminFilesystemFailedMsg;
use Phlix\Console\Msg\AdminFilesystemLoadedMsg;
use Phlix\Console\Msg\NavigateBackMsg;
use Phlix\Console\Msg\SessionExpiredMsg;
use Phlix\Console\Ui\Chrome;
use Phlix\Console\Ui\Table;
use SugarCraft\Core\Cmd;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Core\SubscriptionCapable;
use SugarCraft\Core\Util\Width;
use SugarCraft\Style\Style;

/**
 * The admin Filesystem Browser: a navigable listing of the server's configured
 * browse roots and their subdirectories (`GET /api/v1/admin/fs/browse`).
 *
 * Opens on the ROOTS view: an empty-path request makes the server list its
 * configured browse roots (its `data.path` is null in that view; the screen
 * shows its own '/' header until the first real directory is entered). The
 * rail serves DIRECTORIES ONLY — it never returns files or the
 * `type`/`size`/`modified` metadata the pre-S405 client parsed, so every row
 * is mapped dir-only client-side. Jail semantics are the server's: outside
 * roots 403, unknown paths 404, non-directories 400 — all centralised into
 * failures by the client's decode seam.
 *
 * Up-navigation (←) walks the LOCAL pathHistory, not the wire's `parent`: the
 * response does carry a `parent` (null when the directory IS a root), but it
 * is deliberately not plumbed through — the history stack already mirrors the
 * operator's own navigation. The local '/' the roots view shows is a screen-side
 * SENTINEL, never a wire path: re-fetching the roots view (via `r`, or ← back
 * onto it) goes out as the same no-param request the screen opened with, since
 * the server jails a literal '/' against its configured roots (403) unless '/'
 * is itself an allowed root.
 *
 * `r` refetches the current directory; Esc/q goes back.
 *
 * Navigation fetches are serialized in two layers. INPUT: Enter and ← are
 * ignored while a fetch this screen dispatched is in flight ($busy), so a
 * second navigation can never stack onto an unanswered one; `r` stays live
 * because it refetches the path already shown. RESPONSE: every loaded message
 * carries the path its request asked for, and update() DROPS any response
 * whose path is not the path the screen shows now — the per-request supersede
 * the remote-access screen applies to its pairing attempt, keyed by the browse
 * path here because that is the request's whole identity. A response that
 * outlived its dispatch (a promise from a previous screen open, or one that
 * landed after a failure released the busy flag early) therefore cannot stamp
 * stale entries under a newer currentPath.
 *
 * Honesty of the flags: `loaded` means "the entries rendered below are the
 * ones for the path in the header". A FAILED fetch keeps loaded=false — the
 * error branch shows the failure with "Press r to retry" and Enter cannot act
 * on a hidden list; it never masquerades as a loaded view.
 *
 * The client is injected (built locally by the App from its shared ApiClient, so
 * the App holds no AdminClient field). Stable collaborators are readonly; the
 * loaded data + flags are private mutable view state set via clone-mutate (the
 * established screen idiom) — the clone is mutated, never the live screen.
 */
final class AdminFilesystemScreen implements Breadcrumbed, Themed
{
    use SubscriptionCapable;
    use ThemedScreen;
    use ResizesTo;

    private const SESSION_EXPIRED_KEY = 'auth.session_expired';
    private const LIST_FAILED = 'Could not load the filesystem.';
    private const HINT = '↑↓  select      ⏎  enter dir      ←  parent      r  refresh      q/Esc  back';

    /** @var list<array{name:string,path:string,type:string,size:int,modified:string}> */
    private array $entries = [];
    private bool $loaded = false;
    /**
     * A directory fetch this screen dispatched is in flight. Set by the
     * navigations that change the path (Enter/←) and by the `r` refetch;
     * released when a response for the shown path resolves either way. Enter
     * and ← are ignored while it is set (the response-side supersede in
     * update() is the second layer for responses that outlive their dispatch).
     */
    private bool $busy = false;
    private ?string $error = null;
    private string $currentPath = '/';
    /** @var list<string> */
    private array $pathHistory = [];
    private int $selected = 0;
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
        return $this->fetchCmd(null);
    }

    /**
     * @param string|null $path The path to browse, or null for the roots view.
     *
     * The screen's '/' roots-view SENTINEL is normalized away here, at this
     * single choke point, and never rides the wire: the server jails a literal
     * '/' against its configured browse roots (403) unless '/' is itself an
     * allowed root, so refreshing or navigating back into the roots view must
     * re-send the NO-PARAM request — the server's documented empty-path roots
     * response. This is safe in every deployment: even a jail that includes
     * '/' answers the empty-path request with the same roots list.
     *
     * The path the request asked for rides back in the loaded message and is
     * the request's identity for the supersede check in update().
     */
    private function fetchCmd(?string $path): \Closure
    {
        $requestPath = ($path === null || $path === '/') ? null : $path;

        return Cmd::promise(fn () => $this->admin->browseFilesystem($requestPath)->then(
            /**
             * @param list<array{name:string,path:string,type:string,size:int,modified:string}> $entries
             * @return AdminFilesystemLoadedMsg
             */
            function (array $entries) use ($path): Msg {
                return new AdminFilesystemLoadedMsg($entries, $path ?? '/');
            },
            static fn (\Throwable $e): Msg => $e instanceof AuthError
                ? new SessionExpiredMsg(Lang::t(self::SESSION_EXPIRED_KEY))
                : new AdminFilesystemFailedMsg(self::LIST_FAILED),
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
        if ($msg instanceof AdminFilesystemLoadedMsg) {
            if ($msg->currentPath !== $this->currentPath) {
                // Supersede (per-request identity): this response belongs to a
                // different directory than the one shown now — an abandoned
                // fetch, or one from a previous open of this screen. Applying
                // it would stamp stale entries under the live currentPath; the
                // fetch for the live path is still in flight and will land.
                return [$this, null];
            }

            return [$this->withEntries($msg->entries), null];
        }
        if ($msg instanceof AdminFilesystemFailedMsg) {
            return [$this->withError($msg->message), null];
        }

        return [$this, null];
    }

    public function view(): string
    {
        return Chrome::frame('Admin · Filesystem', $this->body(), self::HINT . Table::positionIndicator(count($this->entries), $this->selected), $this->cols, $this->rows, $this->crumbs, $this->theme());
    }

    // ---- input ---------------------------------------------------------

    /** @return array{self, ?\Closure} */
    private function handleKey(KeyMsg $msg): array
    {
        if ($msg->type === KeyType::Escape || ($msg->type === KeyType::Char && $msg->rune === 'q')) {
            return [$this, Cmd::send(new NavigateBackMsg())];
        }
        if ($msg->type === KeyType::Char && $msg->rune === 'r') {
            return [$this->reloading(), $this->fetchCmd($this->currentPath)];
        }
        if ($msg->type === KeyType::Up) {
            return [$this->moveSelection(-1), null];
        }
        if ($msg->type === KeyType::Down) {
            return [$this->moveSelection(1), null];
        }
        if ($msg->type === KeyType::Left) {
            return $this->navigateUp();
        }
        if ($msg->type === KeyType::Enter) {
            return $this->navigateInto();
        }

        return [$this, null];
    }

    /** @return array{self, ?\Closure} */
    private function navigateInto(): array
    {
        if (!$this->loaded) {
            // Either a navigation fetch is still in flight (stacking a second
            // one onto an unanswered request is the interleaving this screen
            // refuses) or the error branch is up and the list is not shown —
            // Enter must never act on a hidden entry list.
            return [$this, null];
        }
        if ($this->entries === []) {
            return [$this, null];
        }

        $selected = $this->selected;
        if ($selected < 0 || $selected >= count($this->entries)) {
            return [$this, null];
        }

        $entry = $this->entries[$selected];
        if ($entry['type'] !== 'dir') {
            return [$this, null];
        }

        // Save current path to history for back navigation
        $next = clone $this;
        $next->pathHistory[] = $this->currentPath;
        $next->currentPath = $entry['path'];
        $next->selected = 0;
        $next->loaded = false;
        $next->busy = true;

        return [$next, $this->fetchCmd($entry['path'])];
    }

    /** @return array{self, ?\Closure} */
    private function navigateUp(): array
    {
        if ($this->busy) {
            // A fetch is in flight for the path shown now; popping the history
            // underneath it would interleave two navigations. (After a FAILED
            // fetch the flag is released, so ← stays the escape route out of a
            // directory whose refetch errored.)
            return [$this, null];
        }
        if ($this->pathHistory === []) {
            // At root, navigate to parent is a no-op
            return [$this, null];
        }

        // Clone-then-mutate: pop the CLONE's history, never the live screen's.
        $next = clone $this;
        $previousPath = array_pop($next->pathHistory);
        $next->currentPath = $previousPath;
        $next->selected = 0;
        $next->loaded = false;
        $next->busy = true;
        $next->error = null;

        return [$next, $this->fetchCmd($previousPath)];
    }

    // ---- rendering -----------------------------------------------------

    private function body(): string
    {
        if ($this->error !== null && !$this->loaded) {
            return "\n  " . Chrome::errorLine($this->error, $this->cols, $this->theme()) . "\n\n  Press r to retry.";
        }
        if (!$this->loaded) {
            return "\n  Loading filesystem…";
        }
        if ($this->entries === []) {
            return "\n  " . Width::truncate('(empty directory)', $this->cols - 4);
        }

        $bodyHeight = Chrome::bodyHeight($this->rows);
        $maxVisible = max(1, $bodyHeight - 2);
        $start = max(0, min($this->selected - (int) floor($maxVisible / 2), count($this->entries) - $maxVisible));
        $visibleEntries = array_slice($this->entries, $start, $maxVisible);

        $accent = Style::new()->bold();
        $dim = Style::new()->dim();
        $out = [];

        // Header with current path
        $pathDisplay = Width::truncate($this->currentPath, $this->cols - 4);
        $out[] = '  ' . $dim->render($pathDisplay);
        $out[] = '';

        foreach ($visibleEntries as $i => $entry) {
            $globalIndex = $start + $i;
            $isSelected = $globalIndex === $this->selected;
            $prefix = $isSelected ? '› ' : '  ';

            $name = $entry['name'];
            if ($entry['type'] === 'dir') {
                $name .= '/';
                $name = $accent->render($name);
            } else {
                $name .= '  ' . $this->formatSize($entry['size']);
            }

            $line = $prefix . Width::truncate($name, $this->cols - 6);
            if ($isSelected) {
                $line = $accent->render($line);
            }

            $out[] = '  ' . $line;
        }

        return "\n" . implode("\n", $out);
    }

    private function formatSize(int $bytes): string
    {
        if ($bytes <= 0) {
            return '0 B';
        }

        $units = ['B', 'KiB', 'MiB', 'GiB', 'TiB'];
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

    /**
     * Apply a browse response for the path the screen already shows (update()
     * checked the supersede), so the entries match the header path by
     * construction. currentPath is deliberately untouched: it already equals
     * the path this response was fetched for.
     *
     * @param list<array{name:string,path:string,type:string,size:int,modified:string}> $entries
     */
    private function withEntries(array $entries): self
    {
        $next = clone $this;
        $next->entries = $entries;
        $next->loaded = true;
        $next->busy = false;
        $next->error = null;
        $next->selected = 0;

        return $next;
    }

    /**
     * A failed fetch is NOT a loaded view: loaded stays false so the body
     * renders the error with the retry hint and Enter cannot act on a hidden
     * list. The busy flag releases so `r` (and ← back through the history) can
     * fire; a straggler response for the shown path can still land afterwards.
     */
    private function withError(string $error): self
    {
        $next = clone $this;
        $next->error = $error;
        $next->loaded = false;
        $next->busy = false;

        return $next;
    }

    /** A copy back in the loading state (a manual `r` refetch). */
    private function reloading(): self
    {
        $next = clone $this;
        $next->loaded = false;
        $next->error = null;
        $next->busy = true;

        return $next;
    }

    private function moveSelection(int $delta): self
    {
        $count = count($this->entries);
        if ($count === 0) {
            return $this;
        }
        $selected = max(0, min($count - 1, $this->selected + $delta));
        if ($selected === $this->selected) {
            return $this;
        }
        $next = clone $this;
        $next->selected = $selected;

        return $next;
    }

    // ---- breadcrumb ----------------------------------------------------

    public function crumbLabel(): string
    {
        return 'Filesystem';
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

    public function isBusy(): bool
    {
        return $this->busy;
    }

    public function error(): ?string
    {
        return $this->error;
    }

    public function selectedIndex(): int
    {
        return $this->selected;
    }

    public function currentPath(): string
    {
        return $this->currentPath;
    }

    /**
     * @return list<array{name:string,path:string,type:string,size:int,modified:string}>
     */
    public function entries(): array
    {
        return $this->entries;
    }
}
