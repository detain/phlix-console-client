<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Screen;

use Phlix\Console\Api\Admin\AdminLibrariesClient;
use Phlix\Console\Api\Dto\Admin\DuplicateGroup;
use Phlix\Console\Api\Dto\Admin\DuplicateItem;
use Phlix\Console\Api\Dto\Admin\MergeResult;
use Phlix\Console\I18n\ExceptionSentences;
use Phlix\Console\I18n\Lang;
use Phlix\Console\Msg\AdminDuplicatesFailedMsg;
use Phlix\Console\Msg\AdminDuplicatesLoadedMsg;
use Phlix\Console\Msg\AdminMergeDoneMsg;
use Phlix\Console\Msg\AdminMergeFailedMsg;
use Phlix\Console\Msg\NavigateBackMsg;
use Phlix\Console\Msg\ShowToastMsg;
use Phlix\Console\Ui\Chrome;
use Phlix\Console\Ui\ConfirmGate;
use Phlix\Console\Ui\Skeleton;
use Phlix\Console\Ui\Table;
use Phlix\Console\Ui\Truncate;
use SugarCraft\Core\Cmd;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Core\SubscriptionCapable;

/**
 * The admin duplicate-groups surface: a scrollable list of duplicate groups
 * for a selected library. Each group shows the canonical item and how many
 * duplicates it has.
 *
 * `Enter` opens the group to show all duplicate items and arm a merge with
 * typed confirmation. `r` refetches; Esc/q go back. A fetch failure shows a
 * line plus a retry hint; an auth failure surfaces a session expiry.
 *
 * The client is injected (built locally by the App from its shared ApiClient, so
 * the App holds no AdminClient field). Stable collaborators are readonly; the
 * loaded data + flags are private mutable view state set via clone-mutate (the
 * established screen idiom).
 */
final class AdminDuplicatesScreen implements Breadcrumbed, Themed, Loadable, Shimmering
{
    use SubscriptionCapable;
    use ThemedScreen;
    use ShimmeringScreen;
    use ResizesTo;
    use SelectsPrevious;
    use TranslatesAuthErrors;
    use LoadState;
    use RetriesFailedLoad;

    private const HINT = '↵  view      r  refresh      q/Esc  back';
    private const GROUP_HINT = 'm  arm-merge      Esc  close';

    /** @var list<DuplicateGroup> */
    private array $groups = [];
    private int $selectedIndex = 0;
    /** @var list<string> */
    private array $crumbs = [];

    /** Whether the group detail sub-view is open. */
    private bool $groupOpen = false;

    /** The index of the group being examined in the detail sub-view. */
    private int $groupIndex = 0;

    /** An armed merge awaiting typed confirmation, or null. */
    private ?ConfirmGate $pendingMerge = null;

    /**
     * A merge (or its post-merge refetch) is in flight [phlix-console-admin-008]:
     * the second merge, 'm' and 'r' are all refused until the settle lands, so
     * a re-merge can never be armed over a list the server may have deleted.
     */
    private bool $merging = false;

    /**
     * The last merge failure, rendered in-screen [phlix-console-admin-008] —
     * the transient toast alone left the stale list looking live between it and
     * the next refetch. Cleared by the next successful arrival.
     */
    private ?string $mergeError = null;

    /**
     * The live fetch attempt token [phlix-console-admin-025]: bumped when a
     * merge is dispatched, so an in-flight refetch issued before the merge
     * arrives tagged with a superseded token and cannot clear the merge-busy
     * flag (or repaint the pre-merge list).
     */
    private int $fetchSeq = 0;

    /** The group id the cursor lands on after a post-merge refetch, or null [phlix-console-admin-024]. */
    private ?string $preserveKey = null;

    /** The slot the merged group held — the fallback when even the preserved id is gone. */
    private int $preserveIndex = 0;

    public function __construct(
        private readonly AdminLibrariesClient $admin,
        private readonly string $libraryId,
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
        $libraryId = $this->libraryId;
        // Tag the arrival with the attempt token live at issue time
        // [phlix-console-admin-025]: a fetch dispatched before a merge keeps
        // the old token and is dropped on arrival once the merge bumped it.
        $seq = $this->fetchSeq;

        return Cmd::promise(fn (): \React\Promise\PromiseInterface => $this->admin->duplicates($libraryId)
            ->then(
                static fn (array $groups) => new AdminDuplicatesLoadedMsg($libraryId, $groups, $seq),
                static fn (\Throwable $e): Msg => self::expiredOr($e, new AdminDuplicatesFailedMsg(Lang::t('admin.duplicates.load_failed'), $seq)),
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
        if ($msg instanceof AdminDuplicatesLoadedMsg) {
            // Attempt token [phlix-console-admin-025]: an arrival issued under
            // a superseded fetch generation (a refetch dispatched before a
            // merge that lands after it) is dropped whole — it must neither
            // clear the merge-busy flag nor repaint the pre-merge list.
            if ($msg->seq !== $this->fetchSeq) {
                return [$this, null];
            }
            $next = clone $this;
            $next->groups = $msg->groups;
            $next->loading = false;
            $next->error = null;
            $next->merging = false;
            $next->mergeError = null;
            $next->selectedIndex = $this->restoredSelection($msg->groups);
            $next->preserveKey = null;
            $next->preserveIndex = 0;
            $next->groupOpen = false;
            $next->pendingMerge = null;

            return [$next, null];
        }
        if ($msg instanceof AdminDuplicatesFailedMsg) {
            // Same belt on the failure leg [phlix-console-admin-025]: a stale
            // refetch's failure must not idle a live merge's busy arm. The
            // live failure ends the wait and idles the merge arm, so 'r' can
            // start again from the error panel.
            if ($msg->seq !== $this->fetchSeq) {
                return [$this, null];
            }
            $failed = $this->withError($msg->message);
            $failed->merging = false;

            return [$failed, null];
        }
        if ($msg instanceof AdminMergeFailedMsg) {
            // The merge settled with a rejection [phlix-console-admin-008]:
            // the wait is over (m/r unlocked), but the sentence stays on the
            // body above the surviving list — the transient toast alone left
            // the stale list rendered as live. The toast still rides along.
            $next = clone $this;
            $next->merging = false;
            $next->mergeError = $msg->message;

            return [$next, Cmd::send(ShowToastMsg::error($msg->message))];
        }
        if ($msg instanceof AdminMergeDoneMsg) {
            // Success refetches the groups [phlix-console-admin-047]: the merge
            // deleted duplicate rows server-side, so the stale list must not
            // stay selectable for a re-merge of dead ids. The batched
            // toast-then-fetch is the house pattern (AdminDlnaScreen). The
            // cursor's group id rides along to the arrival [phlix-console-admin-024]:
            // a merge deletes duplicate rows but leaves the canonical item, so
            // the same group survives the refetch, and jumping to 0 dropped the
            // operator's place in a long list after every merge.
            return [$this->armPostMergePreservation(), Cmd::batch(
                Cmd::send(ShowToastMsg::success(Lang::t('admin.duplicates.merge_complete', ['moved' => $msg->moved, 'deleted' => $msg->deleted]))),
                $this->fetchCmd(),
            )];
        }

        return [$this, null];
    }

    public function view(): string
    {
        if ($this->groupOpen) {
            return Chrome::frame(
                Lang::t('admin.duplicates.title_group'),
                $this->groupBody(),
                self::GROUP_HINT,
                $this->cols,
                $this->rows,
                $this->crumbs,
                $this->theme(),
            );
        }

        return Chrome::frame(
            Lang::t('admin.duplicates.title'),
            $this->body(),
            self::HINT . Table::positionIndicator(count($this->groups), $this->selectedIndex),
            $this->cols,
            $this->rows,
            $this->crumbs,
            $this->theme(),
        );
    }

    // ---- input ---------------------------------------------------------

    /** @return array{self, ?\Closure} */
    private function handleKey(KeyMsg $msg): array
    {
        // Armed merge captures all input through the shared gate; the
        // auto-fire dialect fires the moment the buffer spells the word.
        if ($this->pendingMerge !== null) {
            $handled = $this->pendingMerge->handleKey(
                $msg,
                onFire: fn (ConfirmGate $gate): array => [$this->working(), $this->mergeCmd($gate)],
                onCancel: fn (): array => [$this->cancelMerge(), null],
                onTyped: fn (ConfirmGate $next): array => [$this->withPendingMerge($next), null],
            );

            return $handled ?? [$this, null];
        }
        // Group sub-view captures input before main list
        if ($this->groupOpen) {
            return $this->handleGroupKey($msg);
        }

        if ($msg->type === KeyType::Escape || ($msg->type === KeyType::Char && $msg->rune === 'q')) {
            return [$this, Cmd::send(new NavigateBackMsg())];
        }
        if ($msg->type === KeyType::Char && $msg->rune === 'r') {
            // A refetch over a merge in flight would repaint the list from a
            // server state the merge is mid-changing, and its arrival used to
            // clear the busy flag [phlix-console-admin-008]: refused until the
            // merge settles.
            if ($this->merging) {
                return [$this, null];
            }
            // A manual refresh is a deliberate full reload: the cursor goes to
            // the top, so any half-armed post-merge preservation dies here and
            // its arrival cannot silently re-jump the operator to an old id.
            $clear = clone $this;
            $clear->preserveKey = null;
            $clear->preserveIndex = 0;

            return $clear->retryLoad();
        }
        if ($msg->type === KeyType::Enter) {
            return $this->openGroup();
        }
        if ($msg->type === KeyType::Up || ($msg->type === KeyType::Char && $msg->rune === 'k')) {
            return $this->selectPrev();
        }
        if ($msg->type === KeyType::Down || ($msg->type === KeyType::Char && $msg->rune === 'j')) {
            return $this->selectNext();
        }

        return [$this, null];
    }

    /** @return array{self, ?\Closure} */
    private function handleGroupKey(KeyMsg $msg): array
    {
        if ($msg->type === KeyType::Escape) {
            return [$this->closingGroup(), null];
        }
        if ($msg->type === KeyType::Char && $msg->rune === 'm') {
            // No second merge over a merge in flight [phlix-console-admin-008]:
            // the list the arm would target may already be deleted server-side.
            if ($this->merging) {
                return [$this, null];
            }

            return $this->armMerge();
        }

        return [$this, null];
    }

    // ---- merge command -------------------------------------------------

    /**
     * @param ConfirmGate $gate the armed merge gate
     */
    private function mergeCmd(ConfirmGate $gate): \Closure
    {
        // Belt the payload back to its arm-time shape: the gate is generic,
        // so the merge operands ride as a composite token and must arrive
        // exactly as armMerge packed them. Anything else is a programmer
        // error, caught loudly rather than merged wrongly.
        $target = $gate->payload;
        if (!is_array($target)) {
            throw new \LogicException('AdminDuplicatesScreen: a merge gate must carry a merge-target payload.');
        }
        $primaryId = $target['primary_id'] ?? null;
        $duplicateIds = $target['duplicate_ids'] ?? null;
        if (!is_string($primaryId) || !is_array($duplicateIds)) {
            throw new \LogicException('AdminDuplicatesScreen: a merge gate must carry a string id and an id list.');
        }
        /** @var list<string> $ids */
        $ids = [];
        foreach ($duplicateIds as $id) {
            if (!is_string($id)) {
                throw new \LogicException('AdminDuplicatesScreen: merge gate duplicate ids must be strings.');
            }
            $ids[] = $id;
        }

        return Cmd::promise(fn (): \React\Promise\PromiseInterface => $this->admin->merge($primaryId, $ids)
            ->then(
                // S-cadmin-042: the rail resolves the MergeResult DTO, so the
                // counters are typed fields, not hand-indexed array keys.
                static fn (MergeResult $result): Msg => new AdminMergeDoneMsg($result->moved, $result->deleted),
                // A rejected merge settles the busy arm through the screen's
                // own failure Msg [phlix-console-admin-008] — the handler
                // keeps the toast AND records the sentence in-panel, so the
                // stale list is never rendered as live between toasts.
                static fn (\Throwable $e): Msg => self::expiredOr(
                    $e,
                    new AdminMergeFailedMsg(ExceptionSentences::composed(Lang::t('admin.duplicates.merge_failed'), $e, 'admin-duplicates'))
                ),
            ));
    }

    // ---- selection -----------------------------------------------------

    /** @return array{self, ?\Closure} */
    private function selectNext(): array
    {
        if ($this->selectedIndex < count($this->groups) - 1) {
            return [$this->withSelectedIndex($this->selectedIndex + 1), null];
        }

        return [$this, null];
    }

    private function withSelectedIndex(int $index): self
    {
        $next = clone $this;
        $next->selectedIndex = $index;

        return $next;
    }

    /**
     * Record where the cursor sits so the post-merge refetch can land back on
     * it [phlix-console-admin-024]. The group id is the anchor; the current
     * slot is the fallback when even that id is gone.
     */
    private function armPostMergePreservation(): self
    {
        $next = clone $this;
        $anchor = $this->groups[$this->selectedIndex] ?? null;
        $next->preserveKey = $anchor === null ? '' : $anchor->canonicalKey;
        $next->preserveIndex = $this->selectedIndex;

        return $next;
    }

    /**
     * Where the cursor lands when a group list arrives. A refetch armed by a
     * merge keeps the operator's place: the merged group's canonical item
     * survives the dedupe sweep, so its id is looked up in the fresh list; an
     * id that really vanished falls back to the slot it held, clamped into the
     * surviving range (FavoritesScreen::withRemoved shape) — never 0. Every
     * other arrival (init, a manual 'r') lands at the top as before.
     *
     * @param list<DuplicateGroup> $groups
     */
    private function restoredSelection(array $groups): int
    {
        if ($this->preserveKey === null) {
            return 0;
        }
        if ($this->preserveKey !== '') {
            foreach ($groups as $i => $group) {
                if ($group->canonicalKey === $this->preserveKey) {
                    return $i;
                }
            }
        }
        $count = count($groups);

        return $count === 0 ? 0 : min($this->preserveIndex, $count - 1);
    }

    // ---- group sub-view ------------------------------------------------

    /** @return array{self, ?\Closure} */
    private function openGroup(): array
    {
        // The sub-view is the doorway to 'm', so it stays shut while a merge
        // is in flight [phlix-console-admin-008] — over a list the server may
        // already have rewritten.
        if ($this->groups === [] || $this->merging) {
            return [$this, null];
        }

        return [$this->openingGroup(), null];
    }

    private function openingGroup(): self
    {
        $next = clone $this;
        $next->groupOpen = true;
        $next->groupIndex = $this->selectedIndex;
        $next->pendingMerge = null;

        return $next;
    }

    private function closingGroup(): self
    {
        $next = clone $this;
        $next->groupOpen = false;
        $next->pendingMerge = null;

        return $next;
    }

    private function selectedGroup(): ?DuplicateGroup
    {
        return $this->groups[$this->groupIndex] ?? null;
    }

    /**
     * How many duplicate rows the group sub-view may draw [phlix-console-admin-006].
     *
     * The sub-view's fixed lines are the leading blank, the canonical/type/count
     * block (3) and its trailing blank, then the blank + arm hint — 7 rows before
     * the list. An armed gate adds its blank + question (2 more), and the '+N
     * more' marker the window can produce costs 1. Everything else is the list's
     * budget; the row math only holds because {@see groupBody()} clamps the armed
     * question to one row, so a long sentence can never steal the fold back.
     */
    private function duplicateRowsBudget(): int
    {
        $armed = $this->pendingMerge === null ? 0 : 2;

        return max(1, Chrome::bodyHeight($this->rows) - 8 - $armed);
    }

    /**
     * Window the duplicate list to the rows the frame can show above the fold,
     * returning the rows to draw and the count left hidden [phlix-console-admin-006].
     *
     * @param list<DuplicateItem> $duplicates
     *
     * @return array{list<DuplicateItem>, int}
     */
    private function windowDuplicates(array $duplicates): array
    {
        $limit = $this->duplicateRowsBudget();
        if (count($duplicates) <= $limit) {
            return [$duplicates, 0];
        }

        return [array_slice($duplicates, 0, $limit), count($duplicates) - $limit];
    }

    // ---- merge ---------------------------------------------------------

    /** @return array{self, ?\Closure} */
    private function armMerge(): array
    {
        $group = $this->selectedGroup();
        if ($group === null) {
            return [$this, null];
        }
        // Typed at the boundary (S-admin-22c): the DTO guarantees sanitized
        // strings and a name that already fell back to its id (Coerce::nstr
        // on the raw value, the exact law the pre-DTO armMerge adopted), so
        // the armed gate needs no per-key archaeology here.
        $primaryId = $group->primary->id;
        $primaryName = $group->primary->name;
        $duplicateIds = $group->duplicateIds();

        // Refuse to arm on a degenerate group [phlix-console-admin-004]: an
        // item with no honest id cannot be a merge target, and an empty
        // duplicate list arms a "merge" that deletes nothing — the gate
        // would only train the operator to wave through confirmations.
        if ($primaryId === '' || $duplicateIds === []) {
            return [$this, null];
        }
        // No fabricated Library [phlix-console-admin-046]: the gate is keyed
        // by ids alone, so the value object the old arm invented purely to
        // satisfy the constructor is gone with it. The prompt is composed
        // once at arm time [phlix-console-admin-024]: the label/item halves
        // (review phlix-console-admin-050 kept them language-resolved at
        // render; the operands are immutable, so arm-time spelling is the
        // same bytes) plus the fixed-word auto-fire (word 'merge', buffer
        // capped by the gate at the display width of the word itself).
        // isConfirmed compares against the fixed app word, so an empty or
        // untypeable primary name can never arm a self-confirming gate
        // [phlix-console-admin-004].
        $count = count($duplicateIds);
        $item = $primaryName === '' ? Lang::t('pending.this_item') : "'{$primaryName}'";
        $label = $count === 1 ? Lang::t('pending.item_one') : Lang::t('library.items_many', ['count' => $count]);
        $gate = ConfirmGate::typedAutoFire(
            'merge',
            Lang::t('admin.duplicates.confirm_merge', ['label' => $label, 'item' => $item]),
            ['primary_id' => $primaryId, 'duplicate_ids' => $duplicateIds],
            'merge',
            allowsBackspace: true, // one mistype must not leave Esc as the only way out [phlix-console-admin-050]; modifier-free only — chords are commands, not text (M-CONSOLE-65)
        );

        return [$this->withPendingMerge($gate), null];
    }

    private function withPendingMerge(ConfirmGate $gate): self
    {
        $next = clone $this;
        $next->pendingMerge = $gate;

        return $next;
    }

    private function cancelMerge(): self
    {
        $next = clone $this;
        $next->pendingMerge = null;

        return $next;
    }

    private function working(): self
    {
        $next = clone $this;
        $next->pendingMerge = null;
        $next->groupOpen = false;
        // The merge is now in flight [phlix-console-admin-008] and every
        // refetch issued before this instant is stale [phlix-console-admin-025]:
        // bump the attempt token so those arrivals are dropped, never allowed
        // to clear the busy flag mid-write.
        $next->merging = true;
        $next->mergeError = null;
        $next->fetchSeq = $this->fetchSeq + 1;

        return $next;
    }

    // ---- rendering -----------------------------------------------------

    private function body(): string
    {
        if ($this->loading) {
            return "\n\n  " . Lang::t('admin.duplicates.loading') . "\n\n" . Skeleton::bars($this->cols - 4, Chrome::skeletonHeight($this->rows), $this->shimmerPhase(), $this->theme());
        }
        if ($this->error !== null) {
            return "\n\n  " . Chrome::errorLine($this->error, $this->cols, $this->theme()) . "\n  " . Lang::t('admin.chrome.retry_hint');
        }

        // The merge state stays visible in-panel [phlix-console-admin-008]: a
        // rejected merge used to land only in a transient toast, leaving the
        // stale list rendered as live until the next refetch. The note costs
        // the table two body rows (line + blank), which the window yields.
        $status = $this->mergeStatusLine();
        $prefix = $status === '' ? '' : "\n" . $status . "\n";

        if ($this->groups === []) {
            return $prefix . "\n\n  " . Lang::t('admin.duplicates.empty');
        }

        return $prefix . "\n" . Table::render(
            [
                ['title' => Lang::t('admin.duplicates.col_canonical'), 'width' => 0],
                ['title' => Lang::t('admin.duplicates.col_type'), 'width' => 12],
                ['title' => Lang::t('admin.duplicates.col_duplicates'), 'width' => 11, 'align' => 'right'],
            ],
            $this->tableRows(),
            $this->selectedIndex,
            $this->cols - 4,
            $status === '' ? $this->viewportRows() : max(1, $this->viewportRows() - 2),
        );
    }

    /**
     * The in-panel merge note: the last merge failure styled as a danger
     * line, else the working note while a merge is in flight, else nothing
     * [phlix-console-admin-008].
     */
    private function mergeStatusLine(): string
    {
        if ($this->mergeError !== null) {
            return '  ' . Chrome::errorLine($this->mergeError, $this->cols, $this->theme());
        }
        if ($this->merging) {
            return Chrome::clampLine('  ' . Lang::t('admin.chrome.working'), $this->cols);
        }

        return '';
    }

    private function viewportRows(): int
    {
        // The body holds a blank line, then the table (header + rule = 2 extra
        // rows). Window the data rows to the body height less that chrome so the
        // selected row is never clipped.
        return max(1, Chrome::bodyHeight($this->rows) - 3);
    }

    /** @return list<array{string}> */
    private function tableRows(): array
    {
        $rows = [];
        foreach ($this->groups as $group) {
            $primaryName = $group->primary->name;
            if ($primaryName === '') {
                $primaryName = '(unknown)';
            }
            $type = $group->type !== '' ? $group->type : '—';
            $dupCount = count($group->duplicates);
            $dupLabel = $dupCount === 1 ? Lang::t('admin.duplicates.items_one') : Lang::t('admin.duplicates.items_many', ['count' => $dupCount]);

            $rows[] = [
                Truncate::withEllipsis($primaryName, $this->cols - 32),
                $type,
                $dupLabel,
            ];
        }

        return $rows;
    }

    private function groupBody(): string
    {
        $group = $this->selectedGroup();
        if ($group === null) {
            return "\n\n  " . Lang::t('admin.duplicates.group_not_found');
        }

        $primaryName = $group->primary->name;
        if ($primaryName === '') {
            $primaryName = '(unknown)';
        }
        $duplicates = $group->duplicates;
        $dupCount = count($duplicates);
        $dupLabel = $dupCount === 1 ? Lang::t('admin.duplicates.duplicates_one') : Lang::t('admin.duplicates.duplicates_many', ['count' => $dupCount]);
        $type = $group->type !== '' ? $group->type : '—';

        $lines = [];
        $lines[] = Lang::t('admin.duplicates.label_canonical') . $primaryName;
        $lines[] = Lang::t('admin.duplicates.label_type') . $type;
        $lines[] = "  {$dupLabel}";
        $lines[] = '';

        if ($duplicates !== []) {
            // Plain rows, not a Table [phlix-console-admin-049]: nothing in
            // this sub-view is selectable (only 'm' acts), and Table clamps
            // a selected=-1 to 0, painting a false reverse-video highlight
            // on the first duplicate. The whole-class selectable:false cure
            // is routed upstream; the caller stops lying to the API here.
            // Row-windowed [phlix-console-admin-006]: an unbounded stack of
            // duplicate names pushed the tail of the body — the arm hint and,
            // once 'm' armed the merge gate, its question — below the fold, so
            // the gate captured every key while the operator could not see what
            // they were confirming. The list now spends only the rows the frame
            // leaves after its fixed lines (and the armed prompt's own two),
            // and rows that do not fit collapse into one '+N more' marker; the
            // count line above already carries the full total.
            [$shown, $hidden] = $this->windowDuplicates($duplicates);
            foreach ($shown as $dup) {
                $dupName = $dup->name;
                if ($dupName === '') {
                    $dupName = '(unknown)';
                }
                $lines[] = '    ' . Truncate::withEllipsis($dupName, $this->cols - 8);
            }
            if ($hidden > 0) {
                $lines[] = '    ' . Lang::t('admin.duplicates.more_duplicates', ['count' => $hidden]);
            }
        }

        $lines[] = '';
        $lines[] = Lang::t('admin.duplicates.hint_arm_merge');

        // Show merge confirmation prompt if armed. Clamped to the body width
        // [phlix-console-admin-006] — the same law AdminUsersScreen and the
        // other gate screens pay — so the question is exactly ONE row: the
        // window math in duplicateRowsBudget() reserves two lines for it, and
        // an unclamped sentence that wrapped would take a third and push the
        // question back over the fold it was windowed to stay under.
        if ($this->pendingMerge !== null) {
            $lines[] = '';
            $lines[] = Chrome::clampLine('  ' . $this->pendingMerge->prompt(), $this->cols);
        }

        return "\n" . implode("\n", $lines);
    }

    // ---- breadcrumb ----------------------------------------------------

    public function crumbLabel(): string
    {
        return Lang::t('adminmenu.duplicates');
    }

    /** @param list<string> $trail */
    public function withCrumbs(array $trail): static
    {
        $next = clone $this;
        $next->crumbs = $trail;

        return $next;
    }

    // ---- accessors -----------------------------------------------------

    /** @return list<DuplicateGroup> */
    public function groups(): array
    {
        return $this->groups;
    }

    public function selectedIndex(): int
    {
        return $this->selectedIndex;
    }

    /** Whether a merge (or its post-merge refetch) is in flight (test seam) [phlix-console-admin-008]. */
    public function isMerging(): bool
    {
        return $this->merging;
    }
}
