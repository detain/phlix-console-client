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
use Phlix\Console\Msg\InviteLinkCreatedMsg;
use Phlix\Console\Msg\InviteLinkRevokedMsg;
use Phlix\Console\Msg\InviteLinksFailedMsg;
use Phlix\Console\Msg\InviteLinksLoadedMsg;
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

use function React\Promise\resolve;

/**
 * Lists the invite links the current user created on the hub
 * (`GET /api/v1/me/invite-links`): `c` mints one for the hub's single
 * registered server (see {@see createCmd()} — zero or several servers stop
 * with a clear message instead of a guessed target), `r` revokes the selected
 * link, `↑`/`↓` move the cursor.
 *
 * [review console__uxdesign C1, console__srphp M1] The first cut shipped
 * `view()` returning '' — the palette frame vanished into a blank terminal —
 * discarded the payload and the failure sentence, and FABRICATED an empty
 * `{id,code,url}` link out of the create call instead of the row the server
 * returns. It now renders the canonical {@see Chrome::frame} loading/error/
 * empty/list body, parses the create response at the boundary, mutates through
 * clones, and re-reads the list from the hub after every mutation (the server
 * owns the truth of which links remain).
 *
 * The screen implements the canonical {@see Themed}/{@see Breadcrumbed}
 * contracts — the dead `Phlix\Console\SugarCraft\Screen` twin interfaces it
 * once carried are retired [review console__srphp m3], which is what re-hooks
 * it into {@see \Phlix\Console\App::baseView()}'s theme/breadcrumb gates.
 */
final class InviteLinksScreen implements Model, Breadcrumbed, Themed, Loadable, Shimmering
{
    use SubscriptionCapable;
    use ThemedScreen;
    use ShimmeringScreen;
    use ResizesTo;
    use SelectsNext;
    use SelectsPrevious;
    use RetriesFailedLoad;
    use HubListWindow;

    /**
     * The all-live bar composed from the house vocabulary constants — the 057
     * census forbids a static revoke-advert literal in this file because the
     * key is inert in the loading and gated frames; {@see hintBar()}
     * advertises it only where armed [S-screens-21b].
     */
    private const HINT = Help::BACK_DUAL . Help::ENTRY_GAP . '↑↓  navigate'
        . Help::ENTRY_GAP . 'c  create' . Help::ENTRY_GAP . Help::REVOKE;
    /** Failed-load hint: names only keys the error state arms [CON-44]; both back keys are armed there [S-screens-21]. */
    private const ERROR_HINT = Help::RETRY . Help::ENTRY_GAP . Help::BACK_DUAL;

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
     * revoke, mirroring the {@see PlaylistPendingAction} donor. The state lives
     * inline — this screen is a clone-mutate model and the gate is screen-local.
     * Null means disarmed; the row snapshot (id + display label) is taken at
     * arm time so the prompt always names what will actually be revoked.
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

        if ($msg instanceof InviteLinksLoadedMsg) {
            $next = clone $this;
            $next->items = $msg->links;
            // [S-screens-34/phlix-console-screens-029] Sole write of the row
            // data: a re-read advances the memo version, so the next frame
            // rebuilds the visible window once and ticks build nothing.
            $next->rowsVersion++;
            $next->loading = false;
            $next->error = null;
            // A re-read may have shrunk the list (a revoked link leaves it);
            // keep the cursor on a row that still exists.
            $next->selectedIndex = max(0, min($this->selectedIndex, count($next->items) - 1));

            return [$next, null];
        }

        if ($msg instanceof InviteLinksFailedMsg) {
            $next = clone $this;
            $next->error = $msg->reason;
            $next->loading = false;

            return [$next, null];
        }

        if ($msg instanceof InviteLinkCreatedMsg) {
            // The 201 row crossed the boundary parsed; the toast says what
            // happened and the re-read shows the server's own list.
            return [
                $this->pending(),
                Cmd::batch(
                    Cmd::send(ShowToastMsg::success(Lang::t('invite_links.created'))),
                    $this->fetchCmd(),
                ),
            ];
        }

        if ($msg instanceof InviteLinkRevokedMsg) {
            return [
                $this->pending(),
                Cmd::batch(
                    Cmd::send(ShowToastMsg::success(Lang::t('invite_links.revoked'))),
                    $this->fetchCmd(),
                ),
            ];
        }

        return [$this, null];
    }

    public function view(): string
    {
        return Chrome::frame(
            Lang::t('palette.invite_links'),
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
     * the keyboard (Escape disarms, typing feeds the confirm word), a failed
     * load arms retry plus the back pair, and the revoke key appears only
     * over a loaded, non-empty list. Create is armed in every other frame —
     * an empty list explicitly invites it.
     */
    private function hintBar(): string
    {
        if ($this->pendingRevoke !== null) {
            return Help::bar([['key' => 'Esc', 'label' => 'cancel']]);
        }

        if ($this->error !== null) {
            return self::ERROR_HINT;
        }

        [$allLive, $live] = Help::segments([
            [Help::BACK_DUAL, true],
            ['↑↓  navigate', count($this->items) >= 2],
            ['c  create', true],
            [Help::REVOKE, $this->items !== [] && !$this->loading],
        ]);

        if ($allLive) {
            return self::HINT;
        }

        return $live;
    }

    public function crumbLabel(): string
    {
        return Lang::t('palette.invite_links');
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
        // KeyMsg carries rune '' for it, so the old rune-match arm never fired.
        if (
            $msg->type === KeyType::Escape
            || ($msg->type === KeyType::Char && ($msg->rune === 'q' || $msg->rune === 'Q'))
        ) {
            return [$this, Cmd::send(new NavigateBackMsg())];
        }

        // 'r' retries a failed load [CON-44]: the error hint publishes it and the
        // failed-list message promised it, so the arm must exist. Inert otherwise;
        // modifier chords stay inert [M-CONSOLE-65]. In the healthy state 'r' stays
        // the revoke key — an error frame has no list to revoke against.
        if (
            $this->error !== null
            && $msg->type === KeyType::Char
            && ($msg->rune === 'r' || $msg->rune === 'R')
            && !$msg->ctrl
            && !$msg->alt
        ) {
            return $this->retryLoad();
        }

        if ($msg->type === KeyType::Up || ($msg->type === KeyType::Char && $msg->rune === 'k')) {
            return $this->selectPrev();
        }

        if ($msg->type === KeyType::Down || ($msg->type === KeyType::Char && $msg->rune === 'j')) {
            return $this->selectNext();
        }

        if ($msg->type === KeyType::Char && $msg->rune === 'c') {
            return [$this, $this->createCmd()];
        }

        // [phlix-console-screens-006] 'r' ARMS the typed-confirm gate instead of
        // firing the irreversible DELETE on a single keystroke; the network call
        // now happens only after the operator types 'revoke' (executeRevoke()).
        if ($msg->type === KeyType::Char && $msg->rune === 'r') {
            return $this->armRevoke();
        }

        return [$this, null];
    }

    // ---- mutations ---------------------------------------------------------

    /**
     * Create a link against the hub's REAL contract [review w01L2console C1]:
     * the create endpoint requires `server_id` (400 `missing_server_id`
     * without it) — the first cut sent a fabricated `{label}` body and died on
     * every call. No per-invite server picker ships today, so the hub roster
     * decides: exactly one server is unambiguously THE target; zero or several
     * are a fail-loud stop, never a guessed id (the web portal's dropdown
     * remains the multi-server path). The created row crosses the boundary
     * parsed and rides the Msg [review console__uxdesign C1].
     */
    private function createCmd(): \Closure
    {
        $promise = $this->hub->servers()->then(
            fn (array $servers): PromiseInterface => $this->createForServer($servers),
            static fn (\Throwable $e): Msg => new InviteLinksFailedMsg(
                ExceptionSentences::sentence($e, 'invite-links-screen'),
            ),
        );

        return Cmd::promise(static fn (): PromiseInterface => $promise);
    }

    /**
     * @param list<array<string, mixed>> $servers hub ServerInfoDto rows
     * @return PromiseInterface<Msg>
     */
    private function createForServer(array $servers): PromiseInterface
    {
        if ($servers === []) {
            return resolve(new InviteLinksFailedMsg(
                Lang::t('invite_links.no_servers_pair'),
            ));
        }

        if (count($servers) > 1) {
            return resolve(new InviteLinksFailedMsg(
                Lang::t('invite_links.multi_server_hub', ['count' => count($servers)]),
            ));
        }

        $serverId = Coerce::str($servers[0]['serverId'] ?? '');
        if ($serverId === '') {
            return resolve(new InviteLinksFailedMsg(
                Lang::t('invite_links.no_server_id'),
            ));
        }

        $promise = $this->hub->createInvite($serverId)
            ->then(
                static fn (array $link): Msg => new InviteLinkCreatedMsg($link),
                static fn (\Throwable $e): Msg => new InviteLinksFailedMsg(
                    ExceptionSentences::sentence($e, 'invite-links-screen'),
                ),
            );

        return $promise;
    }

    /**
     * [phlix-console-screens-006] Arm the typed-confirm gate for the selected
     * row. Busy guard first: while a load/re-read mutation is in flight
     * (`$this->loading`) the irreversible action is inert — this is the pin the
     * donor test calls the in-flight guard. Row snapshot is taken here so the
     * prompt, the DELETE and the typed word all bind to the same row even if
     * keys arrive out of order.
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

        return [$this->withPendingRevoke(['id' => $id, 'label' => Coerce::str($item['url'] ?? $id)], ''), null];
    }

    /**
     * Keyboard while the gate is armed. Escape cancels (with a toast, like the
     * donor's DELETE_CONFIRM_CANCELLED); modifier-free typing appends to the
     * buffer under the donor's frozen-prefix cap — a key repeat overshooting
     * 'revoke' keeps the buffer exactly where it was and never extends it.
     *
     * @return array{self, ?\Closure}
     */
    private function handleRevokeConfirmKey(KeyMsg $msg): array
    {
        if ($msg->type === KeyType::Escape) {
            return [$this->withPendingRevoke(null, ''), Cmd::send(ShowToastMsg::info(Lang::t('invite_links.revoke_cancelled')))];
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
     * closed) BEFORE firing the DELETE, then ride the same message ladder the
     * pre-gate path used — InviteLinkRevokedMsg toasts + re-reads, a rejection
     * lands on InviteLinksFailedMsg.
     *
     * @return array{self, ?\Closure}
     */
    private function executeRevoke(): array
    {
        $id = (string) ($this->pendingRevoke['id'] ?? '');
        $next = $this->pending();
        $next->pendingRevoke = null;
        $next->pendingRevokeTyped = '';

        $promise = $this->hub->revokeInvite($id)
            ->then(
                static fn (): Msg => new InviteLinkRevokedMsg(),
                static fn (\Throwable $e): Msg => new InviteLinksFailedMsg(
                    ExceptionSentences::sentence($e, 'invite-links-screen'),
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
            return "\n\n  " . Lang::t('invite_links.loading') . "\n\n" . Skeleton::bars($this->cols - 4, Chrome::skeletonHeight($this->rows), $this->shimmerPhase(), $this->theme());
        }

        if ($this->error !== null) {
            return "\n\n  " . Chrome::errorLine($this->error, $this->cols, $this->theme());
        }

        if ($this->items === []) {
            return "\n\n  " . Lang::t('invite_links.empty') . "\n"
                . Lang::t('invite_links.empty_notice');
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
            $prompt = "\n\n  ⚠ " . Lang::t('pending.invite_link_revoke', ['name' => $this->pendingRevoke['label']]) . "\n"
                . "  " . Lang::t('pending.cannot_undo') . "\n"
                . "  " . Lang::t('confirm.type', ['word' => "'" . self::revokeWord() . "'"]) . ": {$this->pendingRevokeTyped}\n";

            return $prompt . implode("\n", $lines);
        }

        return "\n\n" . implode("\n", $lines);
    }

    /** @param array<string, mixed> $item */
    private function renderRow(array $item): string
    {
        $url = Coerce::str($item['url'] ?? $item['id'] ?? '');
        $permission = Coerce::str($item['permission'] ?? '');
        $uses = Coerce::nint($item['use_count'] ?? null);
        $maxUses = Coerce::nint($item['max_uses'] ?? null);

        $detail = [];
        if ($permission !== '') {
            $detail[] = $permission;
        }
        if ($uses !== null && $maxUses !== null) {
            $detail[] = Lang::t('invite_links.uses_count', ['uses' => $uses, 'max_uses' => $maxUses]);
        }
        $suffix = $detail === [] ? '' : '  (' . implode(', ', $detail) . ')';

        return Width::truncate($url . $suffix, $this->cols - 10);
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

    // ---- fetch (M-CONSOLE-36: ride the OUTER loop via Cmd::promise) --------

    /**
     * The hub fetch as an AsyncCmd closure. M-CONSOLE-36 law: NEVER call
     * Loop::get()->run() here — Program::scheduleCmd() invokes this closure
     * INSIDE the already-running global loop, whose shared StreamSelectLoop has
     * no re-entry guard (the nested drain's stop() kills the app pump).
     */
    private function fetchCmd(): \Closure
    {
        $promise = $this->hub->inviteLinks()->then(
            static fn (array $links): Msg => new InviteLinksLoadedMsg($links),
            static fn (\Throwable $e): Msg => new InviteLinksFailedMsg(
                ExceptionSentences::sentence($e, 'invite-links-screen'),
            ),
        );

        return Cmd::promise(static fn (): PromiseInterface => $promise);
    }
}
