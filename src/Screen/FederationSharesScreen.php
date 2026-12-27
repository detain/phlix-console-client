<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Screen;

use Phlix\Console\I18n\Lang;
use Phlix\Console\Api\Dto\Coerce;
use Phlix\Console\Api\Hub\HubClient;
use Phlix\Console\I18n\ExceptionSentences;
use Phlix\Console\Msg\FederationShareActionDoneMsg;
use Phlix\Console\Msg\FederationSharesFailedMsg;
use Phlix\Console\Msg\FederationSharesOutgoingLoadedMsg;
use Phlix\Console\Msg\NavigateBackMsg;
use Phlix\Console\Msg\ShowToastMsg;
use Phlix\Console\Ui\Chrome;
use Phlix\Console\Ui\Help;
use Phlix\Console\Ui\Skeleton;
use React\Promise\PromiseInterface;
use SugarCraft\Core\Cmd;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Model;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Core\SubscriptionCapable;
use SugarCraft\Core\Util\Width;

/**
 * Lists the OUTGOING federation library shares — libraries this account's hub
 * has shared with other federation peers (hub `GET
 * /api/v1/me/federation/library-shares/outgoing`, the controller's top-level
 * `outgoing_shares` rows keyed by `id`) — and lets you revoke them: `r`
 * removes the selected share (hub `DELETE …/outgoing/{id}`, success is a body-
 * less 204), `↑`/`↓` (or `j`/`k`) move the cursor, `q`/`Esc` leaves.
 *
 * CU-006 [review console__uxdesign C2, console__docmaint m4] is the cure of
 * the original shape: body() returned '' (a Chrome frame with an empty
 * interior), update() returned [$this, null] for EVERY message — including the
 * Escape NavigateBackMsg needed — so the palette-reachable screen was a modal
 * dead end whose only exit was knowing Ctrl-K → Home existed, and the
 * hardcoded 80x24 geometry ignored WindowSizeMsg. It now renders the canonical
 * {@see Chrome::frame} loading/error/empty/list body, mutates through clones,
 * routes Escape by KEY TYPE (the vendored KeyMsg carries rune '' for Escape),
 * and re-reads the list from the hub after every revoke — the hub owns which
 * shares remain active.
 *
 * The wire read itself is the second cure: the typed client once parsed a
 * stale `$body['outgoing']` key the hub never sends (truth:
 * `outgoing_shares`), so even a rendering list would have stayed forever
 * empty — the body-blind class the createInvite CRIT died of.
 *
 * The screen implements the canonical {@see Model}/{@see Themed}/
 * {@see Breadcrumbed} contracts like its two hub siblings; the `pending()` /
 * hub-frame ctor cohorts it now shares with them stay a named follow-up debt
 * for a concern extraction (see ScreenConcernSingleSourceTest).
 */
final class FederationSharesScreen implements Model, Breadcrumbed, Themed, Loadable, Shimmering
{
    use SubscriptionCapable;
    use ThemedScreen;
    use ShimmeringScreen;
    use ResizesTo;
    use SelectsNext;
    use SelectsPrevious;
    use HubListWindow;

    /**
     * The all-live bar (a list of at least two shares) composed from the house
     * vocabulary constants — the 057 census forbids a static revoke-advert
     * literal in this file because the key is inert in the empty, loading and
     * gated frames; {@see hintBar()} advertises it only where armed.
     */
    private const HINT = Help::BACK_DUAL . Help::ENTRY_GAP . '↑↓  navigate' . Help::ENTRY_GAP . Help::REVOKE;

    /**
     * [phlix-console-screens-006] Confirm word for the revoke gate — resolved
     * from the catalog so the instruction the user reads and the bytes the
     * gate accepts cannot drift apart [review console-screens-050]; the word is
     * Latin key text typed on any locale, so every catalog mirrors the same
     * token. Donor {@see PlaylistPendingAction} typing cap.
     */
    private static function revokeWord(): string
    {
        return Lang::t('confirm.word.revoke');
    }

    /** @var list<array<string, mixed>> */
    private array $items = [];

    private int $selectedIndex = 0;

    private bool $loading = true;

    private ?string $error = null;

    /** @var list<string> */
    private array $crumbs = [];

    /**
     * [phlix-console-screens-006] Typed-confirm gate for the irreversible `r`
     * revoke, mirroring the {@see PlaylistPendingAction} donor (inline state —
     * clone-mutate model, screen-local gate). Row snapshot at arm time so the
     * prompt names exactly the share that will be removed.
     *
     * @var ?array{id: string, label: string}
     */
    private ?array $pendingRevoke = null;

    /** Characters typed into the gate since it armed (donor caps at 6). */
    private string $pendingRevokeTyped = '';

    public function __construct(
        private readonly HubClient $hub,
        private int $cols = 80,
        private int $rows = 24,
    ) {
    }

    public function init(): \Closure
    {
        return $this->fetchCmd();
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

        if ($msg instanceof FederationSharesOutgoingLoadedMsg) {
            $next = clone $this;
            $next->items = $msg->shares;
            // [S-screens-34/phlix-console-screens-029] Sole write of the row
            // data: a re-read advances the memo version, so the next frame
            // rebuilds the visible window once and ticks build nothing.
            $next->rowsVersion++;
            $next->loading = false;
            $next->error = null;
            // A re-read after a revoke shrinks the list; keep the cursor on a
            // row that still exists.
            $next->selectedIndex = max(0, min($this->selectedIndex, count($next->items) - 1));

            return [$next, null];
        }

        if ($msg instanceof FederationSharesFailedMsg) {
            $next = clone $this;
            $next->error = $msg->reason;
            $next->loading = false;

            return [$next, null];
        }

        if ($msg instanceof FederationShareActionDoneMsg) {
            // The revoke landed server-side: say so, then re-read the shares
            // from the hub — never hand-patch the list locally.
            return [
                $this->pending(),
                Cmd::batch(
                    Cmd::send(ShowToastMsg::success($this->actionSentence($msg->reason))),
                    $this->fetchCmd(),
                ),
            ];
        }

        return [$this, null];
    }

    public function view(): string
    {
        return Chrome::frame(
            Lang::t('palette.federation_shares'),
            $this->body(),
            $this->hintBar(),
            $this->cols,
            $this->rows,
            $this->crumbs,
            $this->theme(),
        );
    }

    /**
     * The bar names ONLY affordances the current state arms
     * [phlix-console-screens-057, S-screens-21b]: the revoke gate captures
     * the keyboard (Escape disarms — it must not pop — and typing feeds the
     * confirm word), a failed load arms retry plus the back pair, and the
     * revoke key appears only over a loaded, non-empty list.
     */
    private function hintBar(): string
    {
        if ($this->pendingRevoke !== null) {
            return Help::bar([['key' => 'Esc', 'label' => 'cancel']]);
        }

        if ($this->error !== null) {
            return Lang::t('federation_shares.error_hint');
        }

        [$allLive, $live] = Help::segments([
            [Help::BACK_DUAL, true],
            ['↑↓  navigate', count($this->items) >= 2],
            [Help::REVOKE, $this->items !== [] && !$this->loading],
        ]);

        if ($allLive) {
            return self::HINT;
        }

        return $live;
    }

    public function crumbLabel(): string
    {
        return Lang::t('palette.federation_shares');
    }

    /** @param list<string> $trail */
    public function withCrumbs(array $trail): static
    {
        $next = clone $this;
        $next->crumbs = $trail;

        return $next;
    }

    /** @return list<array<string, mixed>> */
    public function items(): array
    {
        return $this->items;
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

    public function withSelectedIndex(int $index): self
    {
        $next = clone $this;
        $next->selectedIndex = $index;

        return $next;
    }

    // ---- keyboard ----------------------------------------------------------

    /** @return array{self, ?\Closure} */
    private function handleKey(KeyMsg $msg): array
    {
        // [phlix-console-screens-006] While the revoke gate is armed it keeps the
        // keyboard: Escape disarms (it must NOT navigate back), modifier-free
        // typing feeds the confirm word, everything else is inert. Mirrors the
        // PlaylistsScreen donor, which routes handleKey to the gate FIRST.
        if ($this->pendingRevoke !== null) {
            return $this->handleRevokeConfirmKey($msg);
        }

        // [review console__docmaint m4] Escape is keyed by TYPE — the vendored
        // KeyMsg carries rune '' for it, so a rune-match arm could never fire
        // (and the original update() swallowed BOTH arms entirely).
        if (
            $msg->type === KeyType::Escape
            || ($msg->type === KeyType::Char && ($msg->rune === 'q' || $msg->rune === 'Q'))
        ) {
            return [$this, Cmd::send(new NavigateBackMsg())];
        }

        if ($msg->type === KeyType::Up || ($msg->type === KeyType::Char && $msg->rune === 'k')) {
            return $this->selectPrev();
        }

        if ($msg->type === KeyType::Down || ($msg->type === KeyType::Char && $msg->rune === 'j')) {
            return $this->selectNext();
        }

        if ($this->error !== null && $msg->type === KeyType::Char && $msg->rune === 'r') {
            // Failed load: 'r' is the retry the error hint publishes [CON-44].
            return [$this->pending(), $this->fetchCmd()];
        }

        // [phlix-console-screens-006] 'r' ARMS the typed-confirm gate instead of
        // firing the irreversible DELETE on a single keystroke.
        if ($msg->type === KeyType::Char && $msg->rune === 'r') {
            return $this->armRevoke();
        }

        return [$this, null];
    }

    /**
     * [phlix-console-screens-006] Arm the typed-confirm gate for the selected
     * share. Busy guard first: while a load/re-read is in flight the
     * irreversible action is inert. The verb stays addressed by the row's `id`
     * — the exact key hub getOutgoingShares emits for every row.
     *
     * @return array{self, ?\Closure}
     */
    private function armRevoke(): array
    {
        if ($this->loading) {
            return [$this, null];
        }

        if ($this->selectedIndex < 0 || $this->selectedIndex >= count($this->items)) {
            return [$this, null];
        }

        $item = $this->items[$this->selectedIndex];
        $id = Coerce::str($item['id'] ?? '');
        if ($id === '') {
            return [$this, null];
        }

        $label = Coerce::str($item['library_name'] ?? $item['library_id'] ?? $id);

        return [$this->withPendingRevoke(['id' => $id, 'label' => $label], ''), null];
    }

    /**
     * Keyboard while the gate is armed: Escape disarms (it must NOT navigate
     * back), modifier-free typing feeds the confirm word under the donor's
     * frozen-prefix cap, everything else is inert.
     *
     * @return array{self, ?\Closure}
     */
    private function handleRevokeConfirmKey(KeyMsg $msg): array
    {
        if ($msg->type === KeyType::Escape) {
            return [$this->withPendingRevoke(null, ''), Cmd::send(ShowToastMsg::info(Lang::t('federation_shares.revoke_cancelled')))];
        }

        if ($msg->type !== KeyType::Char || $msg->rune === '' || $msg->ctrl || $msg->alt) {
            return [$this, null];
        }

        $next = $this->pendingRevokeTyped . $msg->rune;
        $word = self::revokeWord();
        if (mb_strlen($next, 'UTF-8') > mb_strlen($word, 'UTF-8')) {
            $next = $this->pendingRevokeTyped;
        }

        if ($next !== $word) {
            return [$this->withPendingRevoke($this->pendingRevoke, $next), null];
        }

        return $this->executeRevoke();
    }

    /**
     * The confirmed revoke: flip to the in-flight frame (spinner up, gate
     * closed) BEFORE firing the DELETE; the promise resolves to the same
     * FederationShareActionDoneMsg('revoked') the pre-gate path emitted. Hub
     * truth: success is 204 with NO body, so the screen supplies its sentence.
     *
     * @return array{self, ?\Closure}
     */
    private function executeRevoke(): array
    {
        $id = (string) ($this->pendingRevoke['id'] ?? '');
        $next = $this->pending();
        $next->pendingRevoke = null;
        $next->pendingRevokeTyped = '';

        $promise = $this->hub->removeShare($id)->then(
            static fn (): Msg => new FederationShareActionDoneMsg('revoked'),
            static fn (\Throwable $e): Msg => new FederationSharesFailedMsg(
                ExceptionSentences::sentence($e, 'federation-shares-screen'),
            ),
        );

        return [$next, Cmd::promise(static fn (): PromiseInterface => $promise)];
    }

    /**
     * @param ?array{id: string, label: string} $pending
     */
    private function withPendingRevoke(?array $pending, string $typed): self
    {
        $next = clone $this;
        $next->pendingRevoke = $pending;
        $next->pendingRevokeTyped = $typed;

        return $next;
    }

    // ---- rendering ---------------------------------------------------------

    private function body(): string
    {
        if ($this->loading) {
            return "\n\n  " . Lang::t('federation_shares.loading') . "\n\n" . Skeleton::bars($this->cols - 4, Chrome::skeletonHeight($this->rows), $this->shimmerPhase(), $this->theme());
        }

        if ($this->error !== null) {
            return "\n\n  " . Chrome::errorLine($this->error, $this->cols, $this->theme());
        }

        if ($this->items === []) {
            return "\n\n  " . Lang::t('federation_shares.empty') . "\n"
                . Lang::t('federation_shares.empty_notice');
        }

        $lines = $this->windowedRowLines($this->pendingRevoke === null ? 2 : 5);

        // [phlix-console-screens-006] Armed gate: donor-shaped prompt header,
        // the list still visible behind it — the cancel affordance rides the
        // composed bar (house form), not an in-body footer [S-screens-21b].
        // Each physical line is short enough that Chrome::frame never wraps mid-prompt.
        // [S-screens-34] The separator was missing, so the window's first row
        // welded onto the confirm line and overflowed the content width; the
        // gate now owns five real body lines and the window pays for them.
        if ($this->pendingRevoke !== null) {
            $prompt = "\n\n  ⚠ " . Lang::t('pending.federation_share_revoke', ['name' => $this->pendingRevoke['label']]) . "\n"
                . "  " . Lang::t('pending.cannot_undo') . "\n"
                . "  " . Lang::t('confirm.type', ['word' => "'" . self::revokeWord() . "'"]) . ": {$this->pendingRevokeTyped}\n";

            return $prompt . implode("\n", $lines);
        }

        return "\n\n" . implode("\n", $lines);
    }

    /** @param array<string, mixed> $item */
    private function renderRow(array $item): string
    {
        $name = Coerce::str($item['library_name'] ?? $item['library_id'] ?? $item['id'] ?? '');
        $peer = Coerce::str($item['peer_id'] ?? '');
        $permission = Coerce::str($item['permission'] ?? '');
        $status = Coerce::str($item['status'] ?? '');

        $detail = [];
        if ($peer !== '') {
            $detail[] = Lang::t('federation_shares.shared_to', ['peer' => $peer]);
        }
        if ($permission !== '') {
            $detail[] = $permission;
        }
        if ($status !== '') {
            $detail[] = $status;
        }
        $suffix = $detail === [] ? '' : '  (' . implode(', ', $detail) . ')';

        return Width::truncate($name . $suffix, $this->cols - 10);
    }

    /**
     * Clone into the in-flight state a re-read arms: spinner up, last error
     * cleared, stale rows still behind it (the Loaded/Failed arms settle it).
     */
    private function pending(): self
    {
        $next = clone $this;
        $next->loading = true;
        $next->error = null;

        return $next;
    }

    private function actionSentence(string $action): string
    {
        return match ($action) {
            'revoked' => Lang::t('federation_shares.revoked'),
            default => Lang::t('federation_shares.done'),
        };
    }

    // ---- fetch (M-CONSOLE-36: ride the OUTER loop via Cmd::promise) --------

    /**
     * The hub fetch as an AsyncCmd closure. M-CONSOLE-36 law: NEVER call
     * Loop::get()->run() here — Program::scheduleCmd() invokes this closure
     * INSIDE the already-running global loop, whose shared StreamSelectLoop has
     * no re-entry guard (the nested drain's stop() kills the app pump).
     */
    private function fetchCmd(): \Closure
    {
        $promise = $this->hub->federationSharesOutgoing()->then(
            static fn (array $items): Msg => new FederationSharesOutgoingLoadedMsg($items),
            static fn (\Throwable $e): Msg => new FederationSharesFailedMsg(
                ExceptionSentences::sentence($e, 'federation-shares-screen'),
            ),
        );

        return Cmd::promise(static fn (): PromiseInterface => $promise);
    }
}
