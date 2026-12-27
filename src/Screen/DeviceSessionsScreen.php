<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Screen;

use Phlix\Console\I18n\Lang;
use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\Dto\Coerce;
use Phlix\Console\I18n\ExceptionSentences;
use Phlix\Console\Msg\DeviceSessionRevokedMsg;
use Phlix\Console\Msg\DeviceSessionsFailedMsg;
use Phlix\Console\Msg\DeviceSessionsLoadedMsg;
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
 * Lists the caller's live sign-in sessions (`GET /api/v1/auth/sessions` — the
 * server's session family for the token in use): `↑`/`↓` move the cursor, `r`
 * arms the typed-confirm revoke gate for the selected device, and the DELETE
 * fires only after the operator types `revoke`. [phlix-console-once-025]
 *
 * The server marks the family the caller authenticated with (`current`);
 * revoking it IS lawful — the bearer dies on the caller's next request — so
 * the row is labelled honestly and the action is NOT client-side restricted
 * (the server owns the verdict). Rows are parsed at the
 * {@see ApiClient::authSessions()} boundary, so the render path trusts their
 * shape; after every revocation the screen re-reads the server's list rather
 * than guessing which rows remain.
 *
 * Mirrors the {@see InviteLinksScreen} family anatomy (canonical Chrome frame,
 * clone-mutate model, {@see HubListWindow} memoisation) minus the create path:
 * sessions are server facts, nothing here mints one.
 */
final class DeviceSessionsScreen implements Model, Breadcrumbed, Themed, Loadable, Shimmering
{
    use SubscriptionCapable;
    use ThemedScreen;
    use ShimmeringScreen;
    use ResizesTo;
    use SelectsNext;
    use SelectsPrevious;
    use RetriesFailedLoad;
    use HubListWindow;
    use TranslatesAuthErrors;

    /**
     * The all-live bar composed from the house vocabulary constants — same law
     * as the donor family: the revoke advert is inert in loading and gated
     * frames, so {@see hintBar()} composes it only where armed.
     */
    private const HINT = Help::BACK_DUAL . Help::ENTRY_GAP . '↑↓  navigate'
        . Help::ENTRY_GAP . Help::REVOKE;
    /** Failed-load hint: names only keys the error state arms [CON-44]; both back keys are armed there [S-screens-21]. */
    private const ERROR_HINT = Help::RETRY . Help::ENTRY_GAP . Help::BACK_DUAL;

    /**
     * Confirm word for the irreversible revoke gate — the donor
     * {@see InviteLinksScreen} typed cap, resolved from the catalog so the
     * instruction the user reads and the bytes the gate accepts cannot drift
     * apart [review console-screens-050]; the word is Latin key text typed on
     * any locale, so every catalog mirrors the same token.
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
     * Typed-confirm gate for the irreversible `r` revoke (donor shape). Null
     * means disarmed; the row snapshot (id + display label) is taken at arm
     * time so the prompt always names what will actually be revoked.
     *
     * @var ?array{id: string, label: string}
     */
    private ?array $pendingRevoke = null;

    /** Characters typed into the gate since it armed (donor caps at 6). */
    private string $pendingRevokeTyped = '';

    public function __construct(
        private readonly ApiClient $api,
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

        if ($msg instanceof DeviceSessionsLoadedMsg) {
            $next = clone $this;
            $next->items = $msg->sessions;
            // Sole write of the row data: a re-read advances the memo version,
            // so the next frame rebuilds the visible window once and ticks
            // build nothing [S-screens-34].
            $next->rowsVersion++;
            $next->loading = false;
            $next->error = null;
            // A re-read may have shrunk the list (a revoked session leaves
            // it); keep the cursor on a row that still exists.
            $next->selectedIndex = max(0, min($this->selectedIndex, count($next->items) - 1));

            return [$next, null];
        }

        if ($msg instanceof DeviceSessionsFailedMsg) {
            $next = clone $this;
            $next->error = $msg->reason;
            $next->loading = false;

            return [$next, null];
        }

        if ($msg instanceof DeviceSessionRevokedMsg) {
            // The 204 says the row is gone; the server's own re-read says
            // which rows remain.
            return [
                $this->pending(),
                Cmd::batch(
                    Cmd::send(ShowToastMsg::success(Lang::t('device_sessions.revoked'))),
                    $this->fetchCmd(),
                ),
            ];
        }

        return [$this, null];
    }

    public function view(): string
    {
        return Chrome::frame(
            Lang::t('palette.device_sessions'),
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
     * load arms retry plus the back pair, and the revoke key appears only over
     * a loaded, non-empty list.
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
            [Help::REVOKE, $this->items !== [] && !$this->loading],
        ]);

        if ($allLive) {
            return self::HINT;
        }

        return $live;
    }

    public function crumbLabel(): string
    {
        return Lang::t('palette.device_sessions');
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
        // While the revoke gate is armed it keeps the keyboard: Escape disarms
        // (it must NOT navigate back), modifier-free typing feeds the confirm
        // word, everything else is inert (donor law).
        if ($this->pendingRevoke !== null) {
            return $this->handleRevokeConfirmKey($msg);
        }

        // Escape is keyed by TYPE — the vendored KeyMsg carries rune '' for it.
        if (
            $msg->type === KeyType::Escape
            || ($msg->type === KeyType::Char && ($msg->rune === 'q' || $msg->rune === 'Q'))
        ) {
            return [$this, Cmd::send(new NavigateBackMsg())];
        }

        // 'r' retries a failed load [CON-44]; in the healthy state 'r' stays
        // the revoke key — an error frame has no list to revoke against.
        // Modifier chords stay inert [M-CONSOLE-65].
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

        if ($msg->type === KeyType::Char && $msg->rune === 'r') {
            return $this->armRevoke();
        }

        return [$this, null];
    }

    // ---- mutations ---------------------------------------------------------

    /**
     * Arm the typed-confirm gate for the selected row. Busy guard first: while
     * a load/re-read mutation is in flight (`$this->loading`) the irreversible
     * action is inert. Row snapshot is taken here so the prompt and the DELETE
     * bind to the same row even if keys arrive out of order.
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

        return [$this->withPendingRevoke(['id' => $id, 'label' => $this->displayLabel($item)], ''), null];
    }

    /**
     * Keyboard while the gate is armed. Escape cancels (with a toast, donor
     * law); modifier-free typing appends to the buffer under the donor's
     * frozen-prefix cap — a key repeat overshooting 'revoke' keeps the buffer
     * exactly where it was and never extends it.
     *
     * @return array{self, ?\Closure}
     */
    private function handleRevokeConfirmKey(KeyMsg $msg): array
    {
        if ($msg->type === KeyType::Escape) {
            return [$this->withPendingRevoke(null, ''), Cmd::send(ShowToastMsg::info(Lang::t('device_sessions.revoke_cancelled')))];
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
     * closed) BEFORE firing the DELETE, then ride the message ladder —
     * DeviceSessionRevokedMsg toasts + re-reads, a rejection lands on
     * DeviceSessionsFailedMsg with the honest sentence (a 404 "Session not
     * found" carries the server's own words) unless the choke point reads it
     * as a spent session — then the load arm escalates to expiry and the App
     * routes back to login instead of a dead error panel [S-screens-004].
     *
     * @return array{self, ?\Closure}
     */
    private function executeRevoke(): array
    {
        $id = (string) ($this->pendingRevoke['id'] ?? '');
        $next = $this->pending();
        $next->pendingRevoke = null;
        $next->pendingRevokeTyped = '';

        $promise = $this->api->revokeAuthSession($id)
            ->then(
                static fn (): Msg => new DeviceSessionRevokedMsg(),
                static fn (\Throwable $e): Msg => self::expiredOr($e, new DeviceSessionsFailedMsg(
                    ExceptionSentences::sentence($e, 'device-sessions-screen'),
                )),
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
            return "\n\n  " . Lang::t('device_sessions.loading') . "\n\n" . Skeleton::bars($this->cols - 4, Chrome::skeletonHeight($this->rows), $this->shimmerPhase(), $this->theme());
        }

        if ($this->error !== null) {
            return "\n\n  " . Chrome::errorLine($this->error, $this->cols, $this->theme());
        }

        if ($this->items === []) {
            return "\n\n  " . Lang::t('device_sessions.empty') . "\n"
                . Lang::t('device_sessions.empty_notice');
        }

        $lines = $this->windowedRowLines($this->pendingRevoke === null ? 2 : 5);

        // Armed gate: donor-shaped prompt header, the list still visible
        // behind it — the cancel affordance rides the composed bar (house
        // form), not an in-body footer [S-screens-21b]. The gate owns five
        // real body lines and the window pays for them [S-screens-34].
        if ($this->pendingRevoke !== null) {
            $prompt = "\n\n  ⚠ " . Lang::t('pending.device_session_revoke', ['name' => $this->pendingRevoke['label']]) . "\n"
                . "  " . Lang::t('pending.cannot_undo') . "\n"
                . "  " . Lang::t('confirm.type', ['word' => "'" . self::revokeWord() . "'"]) . ": {$this->pendingRevokeTyped}\n";

            return $prompt . implode("\n", $lines);
        }

        return "\n\n" . implode("\n", $lines);
    }

    /** @param array<string, mixed> $item */
    private function renderRow(array $item): string
    {
        $label = $this->displayLabel($item);

        $detail = [];
        if (Coerce::bool($item['current'] ?? null)) {
            $detail[] = Lang::t('device_sessions.current_mark');
        }
        $lastUsed = Coerce::nstr($item['last_used_at'] ?? null);
        if ($lastUsed !== null) {
            $detail[] = Lang::t('device_sessions.last_used', ['at' => $lastUsed]);
        } else {
            $created = Coerce::nstr($item['created_at'] ?? null);
            if ($created !== null) {
                $detail[] = Lang::t('device_sessions.signed_in', ['at' => $created]);
            }
        }
        $suffix = $detail === [] ? '' : '  (' . implode(', ', $detail) . ')';

        return Width::truncate($label . $suffix, $this->cols - 10);
    }

    /**
     * The row's spoken name: the device label the server has, falling back
     * through the device type to the id — a session is always addressable by
     * something (rows reach here already boundary-parsed).
     *
     * @param array<string, mixed> $item
     */
    private function displayLabel(array $item): string
    {
        return Coerce::str($item['device_name'] ?? '')
            ?: (Coerce::str($item['device_type'] ?? '') ?: Coerce::str($item['id'] ?? ''));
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
     * The server fetch as an AsyncCmd closure. M-CONSOLE-36 law: NEVER call
     * Loop::get()->run() here — Program::scheduleCmd() invokes this closure
     * INSIDE the already-running global loop, whose shared StreamSelectLoop has
     * no re-entry guard (the nested drain's stop() kills the app pump).
     */
    private function fetchCmd(): \Closure
    {
        $promise = $this->api->authSessions()->then(
            static fn (array $sessions): Msg => new DeviceSessionsLoadedMsg($sessions),
            static fn (\Throwable $e): Msg => self::expiredOr($e, new DeviceSessionsFailedMsg(
                ExceptionSentences::sentence($e, 'device-sessions-screen'),
            )),
        );

        return Cmd::promise(static fn (): PromiseInterface => $promise);
    }
}
