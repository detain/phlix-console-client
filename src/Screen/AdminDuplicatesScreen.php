<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Screen;

use Phlix\Console\Api\Admin\AdminClient;
use Phlix\Console\Api\Dto\Admin\DuplicateGroup;
use Phlix\Console\I18n\ExceptionSentences;
use Phlix\Console\I18n\Lang;
use Phlix\Console\Msg\AdminDuplicatesFailedMsg;
use Phlix\Console\Msg\AdminDuplicatesLoadedMsg;
use Phlix\Console\Msg\AdminMergeDoneMsg;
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

    private const LOAD_FAILED = 'Could not load the duplicate groups.';
    private const HINT = '⏎  view      r  refresh      q/Esc  back';
    private const GROUP_HINT = 'm  arm-merge      Esc  close';

    /** @var list<DuplicateGroup> */
    private array $groups = [];
    private bool $loading = true;
    private ?string $error = null;
    private int $selectedIndex = 0;
    /** @var list<string> */
    private array $crumbs = [];

    /** Whether the group detail sub-view is open. */
    private bool $groupOpen = false;

    /** The index of the group being examined in the detail sub-view. */
    private int $groupIndex = 0;

    /** An armed merge awaiting typed confirmation, or null. */
    private ?ConfirmGate $pendingMerge = null;

    public function __construct(
        private readonly AdminClient $admin,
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

        return Cmd::promise(fn (): \React\Promise\PromiseInterface => $this->admin->duplicates($libraryId)
            ->then(
                static fn (array $groups) => new AdminDuplicatesLoadedMsg($libraryId, $groups),
                static fn (\Throwable $e): Msg => self::expiredOr($e, new AdminDuplicatesFailedMsg(self::LOAD_FAILED)),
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
            $next = clone $this;
            $next->groups = $msg->groups;
            $next->loading = false;
            $next->error = null;
            $next->selectedIndex = 0;
            $next->groupOpen = false;
            $next->pendingMerge = null;

            return [$next, null];
        }
        if ($msg instanceof AdminDuplicatesFailedMsg) {
            return [$this->withError($msg->message), null];
        }
        if ($msg instanceof AdminMergeDoneMsg) {
            // Success refetches the groups [phlix-console-admin-047]: the merge
            // deleted duplicate rows server-side, so the stale list must not
            // stay selectable for a re-merge of dead ids. The batched
            // toast-then-fetch is the house pattern (AdminDlnaScreen).
            return [$this, Cmd::batch(
                Cmd::send(ShowToastMsg::success(sprintf('Merge complete: %d moved, %d deleted', $msg->moved, $msg->deleted))),
                $this->fetchCmd(),
            )];
        }

        return [$this, null];
    }

    public function view(): string
    {
        if ($this->groupOpen) {
            return Chrome::frame(
                'Admin · Duplicates · Group',
                $this->groupBody(),
                self::GROUP_HINT,
                $this->cols,
                $this->rows,
                $this->crumbs,
                $this->theme(),
            );
        }

        return Chrome::frame(
            'Admin · Duplicates',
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
            return [$this->reloading(), $this->fetchCmd()];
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
                /** @param array{moved: int, deleted: int} $result */
                static fn (array $result): Msg => new AdminMergeDoneMsg($result['moved'], $result['deleted']),
                static fn (\Throwable $e): Msg => self::expiredOr(
                    $e,
                    ShowToastMsg::error(ExceptionSentences::composed('Merge failed', $e, 'admin-duplicates'))),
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

    // ---- group sub-view ------------------------------------------------

    /** @return array{self, ?\Closure} */
    private function openGroup(): array
    {
        if ($this->groups === []) {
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
            "Merge {$label} into {$item}? The duplicates will be deleted.",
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

        return $next;
    }

    // ---- error ---------------------------------------------------------

    private function withError(string $reason): self
    {
        $next = clone $this;
        $next->error = $reason;
        $next->loading = false;

        return $next;
    }

    private function reloading(): self
    {
        $next = clone $this;
        $next->loading = true;
        $next->error = null;

        return $next;
    }

    // ---- rendering -----------------------------------------------------

    private function body(): string
    {
        if ($this->loading) {
            return "\n\n  Loading duplicate groups…\n\n" . Skeleton::bars($this->cols - 4, max(1, Chrome::bodyHeight($this->rows) - 4), $this->shimmerPhase(), $this->theme());
        }
        if ($this->error !== null) {
            return "\n\n  " . Chrome::errorLine($this->error, $this->cols, $this->theme()) . "\n  Press r to retry.";
        }
        if ($this->groups === []) {
            return "\n\n  No duplicate groups found.";
        }

        return "\n" . Table::render(
            [
                ['title' => 'Canonical', 'width' => 0],
                ['title' => 'Type', 'width' => 12],
                ['title' => 'Duplicates', 'width' => 11, 'align' => 'right'],
            ],
            $this->tableRows(),
            $this->selectedIndex,
            $this->cols - 4,
            $this->viewportRows(),
        );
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
            $dupLabel = $dupCount === 1 ? '1 item' : "{$dupCount} items";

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
            return "\n\n  Group not found.";
        }

        $primaryName = $group->primary->name;
        if ($primaryName === '') {
            $primaryName = '(unknown)';
        }
        $duplicates = $group->duplicates;
        $dupCount = count($duplicates);
        $dupLabel = $dupCount === 1 ? '1 duplicate' : "{$dupCount} duplicates";
        $type = $group->type !== '' ? $group->type : '—';

        $lines = [];
        $lines[] = "  Canonical: {$primaryName}";
        $lines[] = "  Type: {$type}";
        $lines[] = "  {$dupLabel}";
        $lines[] = '';

        if ($duplicates !== []) {
            // Plain rows, not a Table [phlix-console-admin-049]: nothing in
            // this sub-view is selectable (only 'm' acts), and Table clamps
            // a selected=-1 to 0, painting a false reverse-video highlight
            // on the first duplicate. The whole-class selectable:false cure
            // is routed upstream; the caller stops lying to the API here.
            foreach ($duplicates as $dup) {
                $dupName = $dup->name;
                if ($dupName === '') {
                    $dupName = '(unknown)';
                }
                $lines[] = '    ' . Truncate::withEllipsis($dupName, $this->cols - 8);
            }
        }

        $lines[] = '';
        $lines[] = '  Press m to arm merge, Esc to close.';

        // Show merge confirmation prompt if armed
        if ($this->pendingMerge !== null) {
            $lines[] = '';
            $lines[] = '  ' . $this->pendingMerge->prompt();
        }

        return "\n" . implode("\n", $lines);
    }

    // ---- breadcrumb ----------------------------------------------------

    public function crumbLabel(): string
    {
        return 'Duplicates';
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

    public function isLoading(): bool
    {
        return $this->loading;
    }

    public function error(): ?string
    {
        return $this->error;
    }
}
