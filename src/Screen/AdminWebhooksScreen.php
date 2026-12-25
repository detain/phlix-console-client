<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Screen;

use Phlix\Console\Api\Admin\AdminWebhooksClient;
use Phlix\Console\Api\Dto\Admin\WebhookSubscription;
use Phlix\Console\I18n\Lang;
use Phlix\Console\Msg\AdminWebhooksFailedMsg;
use Phlix\Console\Msg\AdminWebhooksLoadedMsg;
use Phlix\Console\Msg\NavigateBackMsg;
use Phlix\Console\Msg\ShowToastMsg;
use Phlix\Console\Ui\Chrome;
use Phlix\Console\Ui\ConfirmGate;
use Phlix\Console\Ui\EmbeddedForm;
use Phlix\Console\Ui\Skeleton;
use Phlix\Console\Ui\Table;
use Phlix\Console\Ui\Truncate;
use SugarCraft\Core\Cmd;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Core\SubscriptionCapable;
use SugarCraft\Forms\Field\Input;
use SugarCraft\Forms\Form;

/**
 * The admin webhooks management screen: a scrollable list of webhook
 * subscriptions with their URL, events, and enabled status, each row a
 * parsed {@see WebhookSubscription}.
 *
 * `n` opens the inline add form (URL + comma-separated events — the server
 * format-validates and SSRF-guards the URL: non-http(s) or private/loopback
 * targets are refused and surface as the failure line below, while public
 * cleartext http:// is accepted and delivered as-is), `x` arms a y/n confirm
 * for the selected subscription, `r` refetches; Esc/q go
 * back. A fetch failure shows a line plus a retry hint; an auth failure
 * surfaces a session expiry. On a successful create or delete the list
 * refetches in place and the updated rows are the confirmation — the same
 * no-toast shape the auth-providers toggle uses; a mutation failure replaces
 * the table with the failure line exactly like a failed load.
 *
 * The client is injected (built locally by the App from its shared ApiClient, so
 * the App holds no AdminClient god-client field — the sub-client is local too).
 * Stable collaborators are readonly; the loaded data + flags are private mutable
 * view state set via clone-mutate (the established screen idiom).
 */
final class AdminWebhooksScreen implements Breadcrumbed, Themed, HostsTextInput, Loadable, Shimmering
{
    use SubscriptionCapable;
    use ThemedScreen;
    use ShimmeringScreen;
    use ResizesTo;
    use SelectsPrevious;
    use TranslatesAuthErrors;
    use LoadState;
    use RetriesFailedLoad;
    use HostsConfirmGate;
    use EmbeddedForm;

    private const HINT = 'n  add      x  delete      r  refresh      q/Esc  back';
    private const ADD_HINT = '↵  add      Esc  cancel';

    /**
     * Field bounds mirroring the server's storage [review console-admin-051]:
     * `webhook_subscriptions.url` is VARCHAR(2048) (phlix-server migration
     * 018), and the events field — a comma list of catalog event names, the
     * whole server catalog of which fits a small fraction of this width —
     * rides the same POST body, so it is bounded at the same row width. The
     * server's own checks (filter_var + SSRF guard) cap neither, so without
     * these an oversized paste round-trips through the form and request body
     * unbounded. `withCharLimit` clamps every buffer write (keystroke, paste
     * burst and pre-fill alike); `maxlength` is the validator belt on the
     * submit path.
     */
    private const MAX_URL_CHARS = 2048;
    private const MAX_EVENTS_CHARS = 2048;

    /**
     * Subscription rows arrive parsed: the {@see WebhookSubscription} boundary
     * has already applied the terminal-sanitize law, masked any secret, and
     * resolved the wire's `is_active` flag, so every read here is a typed
     * property access with no per-key guards.
     *
     * @var list<WebhookSubscription>
     */
    private array $webhooks = [];
    private int $selectedIndex = 0;
    /** @var list<string> */
    private array $crumbs = [];
    private ?Form $createForm = null;
    /** True while a create/delete request (or its refetch) is in flight. */
    private bool $mutating = false;

    /**
     * The live fetch attempt token [phlix-console-admin-023]: every mutation
     * dispatch retires the previous token, so an in-flight list refetch issued
     * before the mutation lands tagged with a stale token and is dropped
     * instead of clearing the mutating flag mid-write.
     */
    private int $fetchSeq = 0;

    public function __construct(
        private readonly AdminWebhooksClient $admin,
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
        // Tag the arrival with the attempt token live at issue time
        // [phlix-console-admin-023]: a list fetch issued before a later
        // mutation carries a retired token and drops on arrival, so it can
        // never clear the mutating flag mid-write.
        $seq = $this->fetchSeq;

        return Cmd::promise(fn (): \React\Promise\PromiseInterface => $this->admin->webhooks()
            ->then(
                static fn (array $webhooks): AdminWebhooksLoadedMsg => new AdminWebhooksLoadedMsg($webhooks, $seq),
                static function (\Throwable $e) use ($seq): Msg {
                    return self::expiredOr($e, new AdminWebhooksFailedMsg(Lang::t('admin.webhooks.load_failed'), $seq));
                },
            ));
    }

    /** @return array{self, ?\Closure} */
    public function update(Msg $msg): array
    {
        if ($msg instanceof WindowSizeMsg) {
            return [$this->resizedTo($msg->cols, $msg->rows), null];
        }
        // An open embedded form captures all keys.
        if ($this->createForm !== null) {
            return $this->updateForm($msg, $this->createForm);
        }
        if ($msg instanceof KeyMsg) {
            return $this->handleKey($msg);
        }
        if ($msg instanceof AdminWebhooksLoadedMsg) {
            // Attempt token [phlix-console-admin-023]: the list refresh is not
            // the mutation's end — an arrival issued under a retired fetch
            // generation drops here, so `mutating` clears only on the
            // mutation's own settle (the refetch its rail chains, tagged live).
            if ($msg->seq !== $this->fetchSeq) {
                return [$this, null];
            }
            $next = clone $this;
            $next->webhooks = $msg->webhooks;
            $next->loading = false;
            $next->error = null;
            $next->mutating = false;
            $next->selectedIndex = 0;

            return [$next, null];
        }
        if ($msg instanceof AdminWebhooksFailedMsg) {
            // Same belt on the failure leg: a stale attempt's failure may not
            // idle a live mutation's busy arm.
            if ($msg->seq !== $this->fetchSeq) {
                return [$this, null];
            }

            return [$this->withFailed($msg->message), null];
        }

        return [$this, null];
    }

    /**
     * The add form — the one embedded surface the {@see EmbeddedForm} concern drives and the `/`/`:` gate must watch.
     *
     * @return list<?Form>
     */
    protected function embeddedForms(): array
    {
        return [$this->createForm];
    }

    public function view(): string
    {
        if ($this->createForm !== null) {
            return Chrome::frame(Lang::t('admin.webhooks.title_add'), $this->addBody($this->createForm), self::ADD_HINT, $this->cols, $this->rows, $this->crumbs, $this->theme());
        }

        return Chrome::frame(
            Lang::t('admin.webhooks.title'),
            $this->body(),
            self::HINT . Table::positionIndicator(count($this->webhooks), $this->selectedIndex),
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
        // An armed delete confirm captures y/n/Esc before anything else —
        // the question is answered or dismissed, never bypassed by other keys.
        if ($this->pending !== null) {
            $handled = $this->pending->handleKey(
                $msg,
                onFire: fn (ConfirmGate $gate): array => $this->fireGate($gate),
                onCancel: fn (): array => [$this->cancelPending(), null],
                onTyped: static fn (): never => throw new \LogicException('AdminWebhooksScreen: a y/n gate never types'),
            );

            return $handled ?? [$this, null];
        }
        if ($msg->type === KeyType::Escape || ($msg->type === KeyType::Char && $msg->rune === 'q')) {
            return [$this, Cmd::send(new NavigateBackMsg())];
        }
        if ($msg->type === KeyType::Char && $msg->rune === 'r') {
            // A refetch over a mutation in flight is refused [phlix-console-admin-023]:
            // its arrival used to clear `mutating` while the write was still
            // outstanding. The trait's loading latch covers the load leg.
            if ($this->mutating) {
                return [$this, null];
            }

            return $this->retryLoad();
        }
        if ($msg->type === KeyType::Char && $msg->rune === 'n') {
            if ($this->loading || $this->mutating || $this->error !== null) {
                return [$this, null];
            }

            return [$this->openAdd(), null];
        }
        if ($msg->type === KeyType::Char && $msg->rune === 'x') {
            return $this->armDelete();
        }
        if ($msg->type === KeyType::Up || ($msg->type === KeyType::Char && $msg->rune === 'k')) {
            return $this->selectPrev();
        }
        if ($msg->type === KeyType::Down || ($msg->type === KeyType::Char && $msg->rune === 'j')) {
            return $this->selectNext();
        }

        return [$this, null];
    }

    // ---- selection -----------------------------------------------------

    /** @return array{self, ?\Closure} */
    private function selectNext(): array
    {
        if ($this->selectedIndex < count($this->webhooks) - 1) {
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

    // ---- add form (embedded sugar-forms) -------------------------------

    /**
     * Drive the embedded add form. sugar-forms' Form returns Cmd::quit() on
     * submit/abort; we intercept that — a submit creates the subscription, an
     * abort cancels without any request.
     *
     * @return array{self, ?\Closure}
     */
    private function updateForm(Msg $msg, Form $form): array
    {
        [$state, $next, $cmd] = $this->updateEmbeddedForm($msg, $form);

        if ($state === 'abort') {
            return [$this->withCreateForm(null), null];
        }

        if ($state === 'submit') {
            $url = trim($next->getString('url'));
            $events = self::parseEvents($next->getString('events'));

            if (!AdminWebhooksClient::isTransportOperatorUrl($url)) {
                // Local refusal: the shared belt rejects a URL that is not a
                // web transport at all before any request is sent — the same
                // shape as the plugins rail (S-cadmin-011). The form reopens
                // fresh with the warning toasted; nothing left the client.
                $fresh = self::buildCreateForm();

                return [$this->withCreateForm($fresh), Cmd::batch(
                    Cmd::send(ShowToastMsg::error(AdminWebhooksClient::INVALID_URL_WARNING)),
                    $fresh->init(),
                )];
            }

            $closing = $this->withCreateForm(null);
            $closing->mutating = true;
            // The mutation retires the previous fetch attempt
            // [phlix-console-admin-023]: a list refetch already in flight is
            // now stale, and only THIS mutation's own settle (the refetch its
            // rail chains, tagged with the live token) ends the busy state.
            $closing->fetchSeq = $this->fetchSeq + 1;
            $seq = $closing->fetchSeq;

            if (!AdminWebhooksClient::isSecureOperatorUrl($url)) {
                // http:// is sendable here — the server accepts and delivers
                // cleartext webhook targets as-is — so the belt warns and sends
                // rather than refusing (S-cadmin-011).
                return [$closing, Cmd::batch(
                    Cmd::send(ShowToastMsg::warning(AdminWebhooksClient::PLAINTEXT_URL_WARNING)),
                    $this->createCmd($url, $events, $seq),
                )];
            }

            return [$closing, $this->createCmd($url, $events, $seq)];
        }

        return [$this->withCreateForm($next), $cmd];
    }

    /**
     * Split the comma-separated events field into the trimmed non-empty list
     * the POST body wants; order and values pass through untouched otherwise.
     *
     * @return list<string>
     */
    private static function parseEvents(string $raw): array
    {
        $parts = array_map(static fn (string $part): string => trim($part), explode(',', $raw));

        return array_values(array_filter($parts, static fn (string $part): bool => $part !== ''));
    }

    private static function buildCreateForm(): Form
    {
        return Form::new(
            Input::new('url')
                ->withTitle(Lang::t('admin.webhooks.field_url'))
                ->withPlaceholder('https://example.com/hook')
                ->withCharLimit(self::MAX_URL_CHARS)
                ->maxlength(self::MAX_URL_CHARS)
                ->required(),
            Input::new('events')
                ->withTitle(Lang::t('admin.webhooks.field_events'))
                ->withPlaceholder(Lang::t('admin.webhooks.placeholder_events'))
                ->withCharLimit(self::MAX_EVENTS_CHARS)
                ->maxlength(self::MAX_EVENTS_CHARS),
        );
    }

    private function openAdd(): self
    {
        return $this->withCreateForm(self::buildCreateForm());
    }

    private function withCreateForm(?Form $form): self
    {
        $next = clone $this;
        $next->createForm = $form;
        $next->pending = null;

        return $next;
    }

    // ---- delete (armed y/n confirm) --------------------------------------

    /** @return array{self, ?\Closure} */
    private function armDelete(): array
    {
        // Busy gate: while the list is loading, a mutation is in flight, or the
        // table is replaced by a failure line, 'x' is ignored — a double press
        // must not start a second request from the same stale snapshot.
        if ($this->loading || $this->mutating || $this->error !== null) {
            return [$this, null];
        }

        $webhook = $this->webhooks[$this->selectedIndex] ?? null;
        if ($webhook === null) {
            return [$this, null];
        }

        $next = clone $this;
        $next->pending = ConfirmGate::yesNo(
            'delete',
            Lang::t('admin.webhooks.confirm_delete', ['name' => $webhook->url]),
            $webhook->id,
        );

        return [$next, null];
    }

    /**
     * Answer to the armed delete confirm: `y` fires the DELETE, `n`/Esc
     * dismisses the question without any request.
     *
     * @return array{self, ?\Closure}
     */
    private function fireGate(ConfirmGate $gate): array
    {
        $id = $gate->payload;
        if (!is_string($id)) {
            throw new \LogicException('AdminWebhooksScreen: a delete gate must carry a string id payload.');
        }

        $next = clone $this;
        $next->mutating = true;
        $next->pending = null;
        // The delete retires the previous fetch attempt
        // [phlix-console-admin-023]: only this mutation's own settle ends the
        // busy state — a refetch issued before it drops on arrival.
        $next->fetchSeq = $this->fetchSeq + 1;

        return [$next, $this->deleteCmd($id, $next->fetchSeq)];
    }

    // ---- mutation rails (refetch-in-place on success) -------------------

    /**
     * The create rail: POST, then the list refetch IN THE SAME attempt — the
     * chained arrival carries the mutation's token, so it is the mutation's own
     * settle that ends the busy state [phlix-console-admin-023].
     *
     * @param list<string> $events
     */
    private function createCmd(string $url, array $events, int $seq): \Closure
    {
        return Cmd::promise(fn (): \React\Promise\PromiseInterface => $this->admin->createWebhook($url, $events)
            ->then(fn (string $message): \React\Promise\PromiseInterface => $this->admin->webhooks())
            ->then(
                static fn (array $list): Msg => new AdminWebhooksLoadedMsg($list, $seq),
                static function (\Throwable $e) use ($seq): Msg {
                    return self::expiredOr($e, new AdminWebhooksFailedMsg(Lang::t('admin.webhooks.update_failed'), $seq));
                },
            ));
    }

    /** The delete rail: DELETE, then the list refetch tagged as the mutation's own settle. */
    private function deleteCmd(string $id, int $seq): \Closure
    {
        return Cmd::promise(fn (): \React\Promise\PromiseInterface => $this->admin->deleteWebhook($id)
            ->then(fn (): \React\Promise\PromiseInterface => $this->admin->webhooks())
            ->then(
                static fn (array $list): Msg => new AdminWebhooksLoadedMsg($list, $seq),
                static function (\Throwable $e) use ($seq): Msg {
                    return self::expiredOr($e, new AdminWebhooksFailedMsg(Lang::t('admin.webhooks.update_failed'), $seq));
                },
            ));
    }

    // ---- error -----------------------------------------------------------

    /**
     * The failed-state transition: a load or mutation failure records the
     * sentence, ends the wait, and idles every busy arm (form, gate, mutating)
     * so `r` can start again from a clean panel.
     */
    private function withFailed(string $reason): self
    {
        $next = clone $this;
        $next->error = $reason;
        $next->loading = false;
        $next->mutating = false;
        $next->pending = null;
        $next->createForm = null;

        return $next;
    }

    // ---- rendering -----------------------------------------------------

    private function body(): string
    {
        if ($this->loading) {
            return "\n\n  " . Lang::t('admin.webhooks.loading') . "\n\n" . Skeleton::bars($this->cols - 4, Chrome::skeletonHeight($this->rows), $this->shimmerPhase(), $this->theme());
        }
        if ($this->error !== null) {
            return "\n\n  " . Chrome::errorLine($this->error, $this->cols, $this->theme()) . "\n  " . Lang::t('admin.chrome.retry_hint');
        }
        if ($this->webhooks === []) {
            return "\n\n  " . Lang::t('admin.webhooks.empty');
        }

        return "\n" . $this->renderTable();
    }

    /**
     * The table, plus the status line beneath it when there is one to show.
     * With no status note the rendering is byte-identical to the bare table;
     * when a note is present the data window yields its two rows to it.
     */
    private function renderTable(): string
    {
        $status = $this->statusLine();
        $table = Table::render(
            [
                ['title' => 'URL', 'width' => 0],
                ['title' => Lang::t('admin.webhooks.col_events'), 'width' => 20],
                ['title' => Lang::t('admin.webhooks.col_enabled'), 'width' => 8],
            ],
            $this->tableRows(),
            $this->selectedIndex,
            $this->cols - 4,
            $this->viewportRows($status !== ''),
        );

        return $status === '' ? $table : $table . "\n\n" . $status;
    }

    private function viewportRows(bool $hasStatus): int
    {
        // The body holds a blank line, then the table (header + rule = 2 extra
        // rows); when a status note is present it adds a blank line + the note
        // (2 more). Window the data rows to the body height less that chrome so
        // the selected row is never clipped.
        return max(1, Chrome::bodyHeight($this->rows) - ($hasStatus ? 5 : 3));
    }

    /**
     * The line under the table: the armed delete confirm prompt, else the
     * in-flight mutation note, else nothing (no trailing rows).
     */
    private function statusLine(): string
    {
        // [review console-admin-026] the armed prompt carries a server-supplied
        // webhook URL, so its length is unbounded — clamped at build time (the
        // empty arm stays empty: clampLine fits '').
        if ($this->pending !== null) {
            return Chrome::clampLine('  ' . $this->pending->prompt(), $this->cols);
        }
        if ($this->mutating) {
            return Chrome::clampLine('  ' . Lang::t('admin.chrome.working'), $this->cols);
        }

        return '';
    }

    /** @return list<array{string}> */
    private function tableRows(): array
    {
        $rows = [];
        foreach ($this->webhooks as $webhook) {
            $url = $webhook->url !== '' ? $webhook->url : '—';
            $events = $this->formatEvents($webhook->events);
            // The wire flag is `is_active` (resolved by the DTO): the old raw
            // read looked for a non-existent 'enabled' key and always said No.
            $enabled = $webhook->active ? Lang::t('admin.chrome.yes') : Lang::t('admin.chrome.no');

            $rows[] = [
                Truncate::withEllipsis($url, $this->cols - 40),
                $events,
                $enabled,
            ];
        }

        return $rows;
    }

    /** @param list<string> $events */
    private function formatEvents(array $events): string
    {
        if ($events === []) {
            return '—';
        }

        $labels = array_slice($events, 0, 3);
        $suffix = count($events) > 3 ? ' …' : '';

        return implode(', ', $labels) . $suffix;
    }

    private function addBody(Form $form): string
    {
        $lines = [Lang::t('admin.webhooks.create_intro'), ''];

        return implode("\n", $lines) . $form->view();
    }

    // ---- breadcrumb ----------------------------------------------------

    public function crumbLabel(): string
    {
        return Lang::t('adminmenu.webhooks');
    }

    /** @param list<string> $trail */
    public function withCrumbs(array $trail): static
    {
        $next = clone $this;
        $next->crumbs = $trail;

        return $next;
    }

    // ---- accessors -----------------------------------------------------

    /** @return list<WebhookSubscription> */
    public function webhooks(): array
    {
        return $this->webhooks;
    }

    public function selectedIndex(): int
    {
        return $this->selectedIndex;
    }

    /** Whether the embedded add form is currently open (test seam). */
    public function isAdding(): bool
    {
        return $this->createForm !== null;
    }

    /** Whether a create/delete request (or its refetch) is in flight (test seam). */
    public function isBusy(): bool
    {
        return $this->mutating;
    }
}
