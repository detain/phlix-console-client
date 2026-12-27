<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Screen;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Config\Config;
use Phlix\Console\Config\ServerEntry;
use Phlix\Console\I18n\Lang;
use Phlix\Console\Msg\AddServerMsg;
use Phlix\Console\Msg\NavigateBackMsg;
use Phlix\Console\Msg\OpenServersMsg;
use Phlix\Console\Msg\RemoveServerMsg;
use Phlix\Console\Msg\ShowToastMsg;
use Phlix\Console\Msg\SwitchServerMsg;
use Phlix\Console\Ui\Chrome;
use Phlix\Console\Ui\Help;
use Phlix\Console\Ui\Theme;
use Phlix\Console\Ui\Truncate;
use React\Promise\PromiseInterface;
use SugarCraft\Core\Cmd;
use SugarCraft\Core\Model;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Core\SubscriptionCapable;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Util\Width;
use SugarCraft\Forms\Field\Input;
use SugarCraft\Forms\Form;
use SugarCraft\Style\Style;

use function trim;

/**
 * Server list screen — shows all configured servers, highlights the active one,
 * and lets the user:
 *   - 'h'   refresh the list from the saved config (transient loading frame
 *           plus OpenServersMsg; App answers by rebuilding the screen —
 *           this key never talks to the hub; ApiClient::myServers()'s only
 *           production consumer is the invite-create path, not this screen)
 *   - 'a'   add a server manually (URL + label, via an inline form that submits
 *           AddServerMsg, then reopens the list from the saved config)
 *   - 'r'   remove the selected server (submits RemoveServerMsg)
 *   - Enter  switch to the selected server (submits SwitchServerMsg)
 *   - Esc    pop back (or cancel the add-server form while it is open)
 *
 * ServerEntry's hub_id is a reserved field for a hub import that is not
 * wired today; nothing on this screen sets it (it survives only in a
 * hand-written config row).
 *
 * Implements {@see CapturesSlash} for the same reason {@see ServerScreen} does:
 * while the add-server form is open the user types URLs full of `:` and `/`,
 * and the App must not hijack those keys into the palette/global search.
 * Ctrl-K still opens the command palette from this screen.
 */
final class ServersScreen implements Model, Themed, CapturesSlash
{
    use SubscriptionCapable;
    use ThemedScreen;

    /**
     * The one refusal sentence for removing the active server, shared by this
     * list's `r` arm and the App removal chokepoint [review console__writer
     * #15 / CU-039].
     */
    public const CANNOT_REMOVE_ACTIVE = 'Cannot remove the active server.';

    /**
     * @param array<ServerEntry> $servers
     * @param ?Form $addForm the inline add-server form, or null in list mode;
     *                       while set, every key routes to {@see handleFormKey()}
     * @param ?array{id: string, label: string, typed: string} $pendingRemove
     *               [phlix-console-screens-006] typed-confirm gate for the
     *               irreversible `r` remove (donor: {@see PlaylistPendingAction});
     *               null means disarmed
     */
    public function __construct(
        public readonly array $servers,
        public readonly ?string $activeServerId,
        public readonly int $selectedIndex = 0,
        public readonly bool $loading = false,
        public readonly ?string $error = null,
        public readonly int $cols = 80,
        public readonly int $rows = 24,
        public readonly ?Form $addForm = null,
        public readonly ?array $pendingRemove = null,
    ) {
    }

    /**
     * [phlix-console-screens-006] Confirm word for the remove gate — resolved
     * from the catalog so the instruction the user reads and the bytes the
     * gate accepts cannot drift apart [review console-screens-050]; the word is
     * Latin key text typed on any locale, so every catalog mirrors the same
     * token. Donor {@see PlaylistPendingAction} typing cap.
     */
    private static function removeWord(): string
    {
        return Lang::t('confirm.word.remove');
    }

    /**
     * @param array<ServerEntry> $servers
     */
    public static function create(
        array $servers,
        ?string $activeServerId,
        int $cols = 80,
        int $rows = 24,
    ): self {
        return new self($servers, $activeServerId, 0, false, null, $cols, $rows);
    }

    public function init(): ?\Closure
    {
        return null;
    }

    public function update(Msg $msg): array
    {
        if ($msg instanceof WindowSizeMsg) {
            return [new self(
                $this->servers,
                $this->activeServerId,
                $this->selectedIndex,
                $this->loading,
                $this->error,
                $msg->cols,
                $msg->rows,
                $this->addForm,
                $this->pendingRemove,
            ), null];
        }

        if ($msg instanceof KeyMsg) {
            return $this->handleKey($msg);
        }

        return [$this, null];
    }

    /** @return array{self, ?\Closure} */
    private function handleKey(KeyMsg $msg): array
    {
        // While the add-server form is open it owns every keystroke —
        // including Esc, which cancels the form instead of popping the screen.
        if ($this->addForm !== null) {
            return $this->handleFormKey($msg, $this->addForm);
        }

        // [phlix-console-screens-006] The remove gate keeps the keyboard while
        // armed (donor order): Escape disarms, typing feeds the confirm word.
        if ($this->pendingRemove !== null) {
            return $this->handleRemoveConfirmKey($msg);
        }

        // Per-family key handlers [step S-screens-05b]: each owns one leaf
        // binding family from the former single chain; key shapes are
        // disjoint, so chain order cannot change behavior.
        return $this->handleNavigationKey($msg)
            ?? $this->handleSwitchKey($msg)
            ?? $this->handleRefreshKey($msg)
            ?? $this->handleAddKey($msg)
            ?? $this->handleRemoveKey($msg)
            ?? [$this, null];
    }

    /**
     * Cursor key family — Escape pops the screen, Up/Down move the list
     * focus (wrap-around both ways). Extracted from the former handleKey()
     * chain [step S-screens-05b].
     *
     * @return null|array{self, ?\Closure}  null when the message is not owned by this family
     */
    private function handleNavigationKey(KeyMsg $msg): ?array
    {
        // Esc → navigate back
        if ($msg->type === KeyType::Escape) {
            return [$this, Cmd::send(new NavigateBackMsg())];
        }

        // Arrow keys navigate the list
        if ($msg->type === KeyType::Up) {
            $newIndex = $this->selectedIndex > 0 ? $this->selectedIndex - 1 : count($this->servers) - 1;

            return [new self(
                $this->servers,
                $this->activeServerId,
                $newIndex,
                $this->loading,
                $this->error,
                $this->cols,
                $this->rows,
            ), null];
        }

        if ($msg->type === KeyType::Down) {
            $newIndex = ($this->selectedIndex + 1) % max(1, count($this->servers));

            return [new self(
                $this->servers,
                $this->activeServerId,
                $newIndex,
                $this->loading,
                $this->error,
                $this->cols,
                $this->rows,
            ), null];
        }

        return null;
    }

    /**
     * Enter family — switch to the selected server: the list stays visible
     * one frame while the batched SwitchServerMsg + NavigateBackMsg pop the
     * screen. Extracted from the former handleKey() chain [step S-screens-05b].
     *
     * @return null|array{self, ?\Closure}  null when the message is not owned by this family
     */
    private function handleSwitchKey(KeyMsg $msg): ?array
    {
        // Enter → switch to selected server
        if ($msg->type === KeyType::Enter) {
            if (isset($this->servers[$this->selectedIndex])) {
                $server = $this->servers[$this->selectedIndex];

                return [new self(
                    $this->servers,
                    $this->activeServerId,
                    $this->selectedIndex,
                    $this->loading,
                    $this->error,
                    $this->cols,
                    $this->rows,
                ), Cmd::batch(
                    Cmd::send(new SwitchServerMsg($server->id)),
                    Cmd::send(new NavigateBackMsg()),
                )];
            }

            return [$this, null];
        }

        return null;
    }

    /**
     * Refresh family ('h') — transient loading frame plus OpenServersMsg; the
     * App rebuilds the screen from the saved config. Extracted from the
     * former handleKey() chain [step S-screens-05b].
     *
     * @return null|array{self, ?\Closure}  null when the message is not owned by this family
     */
    private function handleRefreshKey(KeyMsg $msg): ?array
    {
        // 'h' → refresh the list from the saved config: transient loading
        // frame, then App rebuilds the screen on OpenServersMsg. The old
        // comment promised a hub import via myServers(); that fetch never
        // existed [review riders W14, R-CONSOLE-14].
        if ($msg->type === KeyType::Char && $msg->rune === 'h' && !$msg->ctrl && !$msg->alt) {
            return [new self(
                $this->servers,
                $this->activeServerId,
                $this->selectedIndex,
                true,
                null,
                $this->cols,
                $this->rows,
            ), Cmd::send(new OpenServersMsg())];
        }

        return null;
    }

    /**
     * Add-form family ('a') — open the inline add-server form; the form owns
     * subsequent keys until submit or cancel. Extracted from the former
     * handleKey() chain [step S-screens-05b].
     *
     * @return null|array{self, ?\Closure}  null when the message is not owned by this family
     */
    private function handleAddKey(KeyMsg $msg): ?array
    {
        // 'a' → open the inline add-server form (URL + label). The form owns
        // subsequent keys until submit or cancel; see handleFormKey().
        if ($msg->type === KeyType::Char && $msg->rune === 'a' && !$msg->ctrl) {
            $form = self::buildAddForm();

            return [
                new self(
                    $this->servers,
                    $this->activeServerId,
                    $this->selectedIndex,
                    false,
                    null,
                    $this->cols,
                    $this->rows,
                    $form,
                ),
                $form->init(),
            ];
        }

        return null;
    }

    /**
     * Remove family ('r') — arm the typed-confirm gate. Extracted from the
     * former handleKey() chain [step S-screens-05b]; the gate's keyboard
     * itself already lives in handleRemoveConfirmKey()/armRemove().
     *
     * @return null|array{self, ?\Closure}  null when the message is not owned by this family
     */
    private function handleRemoveKey(KeyMsg $msg): ?array
    {
        // [phlix-console-screens-006] 'r' → ARM the typed-confirm gate for the
        // selected server. Removing a server drops its stored credentials and
        // best-effort revokes the session on the host (App::onServerRemove) —
        // irreversible over the wire, so it no longer fires on one keystroke.
        // Busy guard: while a refresh is in flight the gate cannot arm.
        if ($msg->type === KeyType::Char && $msg->rune === 'r' && !$msg->ctrl) {
            return $this->armRemove();
        }

        return null;
    }

    /**
     * @return array{self, ?\Closure}
     */
    private function armRemove(): array
    {
        if ($this->loading || !isset($this->servers[$this->selectedIndex])) {
            return [$this, null];
        }

        $server = $this->servers[$this->selectedIndex];

        // The active-server refusal stays immediate: it never mutates, so it
        // needs no gate (and pinning it here keeps the pre-existing law).
        if ($server->id === $this->activeServerId) {
            return [new self(
                $this->servers,
                $this->activeServerId,
                $this->selectedIndex,
                false,
                Lang::t('servers.remove_active_refused'),
                $this->cols,
                $this->rows,
            ), null];
        }

        return [new self(
            $this->servers,
            $this->activeServerId,
            $this->selectedIndex,
            $this->loading,
            $this->error,
            $this->cols,
            $this->rows,
            null,
            ['id' => $server->id, 'label' => $server->label, 'typed' => ''],
        ), null];
    }

    /**
     * Keyboard while the remove gate is armed: Escape disarms (never pops the
     * screen), modifier-free typing feeds the confirm word under the donor's
     * frozen-prefix cap, everything else is inert.
     *
     * @return array{self, ?\Closure}
     */
    private function handleRemoveConfirmKey(KeyMsg $msg): array
    {
        $pending = $this->pendingRemove;
        if ($pending === null) {
            return [$this, null];
        }

        if ($msg->type === KeyType::Escape) {
            return [$this->withPendingRemove(null), Cmd::send(ShowToastMsg::info(Lang::t('servers.remove_cancelled')))];
        }

        if ($msg->type !== KeyType::Char || $msg->rune === '' || $msg->ctrl || $msg->alt) {
            return [$this, null];
        }

        $typed = $pending['typed'] . $msg->rune;
        $word = self::removeWord();
        if (mb_strlen($typed, 'UTF-8') > mb_strlen($word, 'UTF-8')) {
            $typed = $pending['typed'];
        }

        if ($typed !== $word) {
            return [$this->withPendingRemove(['id' => $pending['id'], 'label' => $pending['label'], 'typed' => $typed]), null];
        }

        // Confirmed: flip to the in-flight (loading) frame with the gate closed
        // BEFORE dispatching RemoveServerMsg — the donor's working() shape.
        return [new self(
            $this->servers,
            $this->activeServerId,
            $this->selectedIndex,
            true,
            null,
            $this->cols,
            $this->rows,
            null,
            null,
        ), Cmd::send(new RemoveServerMsg($pending['id']))];
    }

    /**
     * @param ?array{id: string, label: string, typed: string} $pending
     */
    private function withPendingRemove(?array $pending): self
    {
        return new self(
            $this->servers,
            $this->activeServerId,
            $this->selectedIndex,
            $this->loading,
            $this->error,
            $this->cols,
            $this->rows,
            null,
            $pending,
        );
    }

    /**
     * The inline add-server form: URL is required, label optional (blank falls
     * back to the URL's host). Submitting sends {@see AddServerMsg} — the App's
     * onServerAdd persists it — followed by {@see OpenServersMsg} so the list
     * re-renders from the saved config. Esc aborts back to list mode.
     *
     * @return array{self, ?\Closure}
     */
    private function handleFormKey(KeyMsg $msg, Form $form): array
    {
        /** @var array{0: Form, 1: ?\Closure} $formResult sugar-forms' Form::update inherits Model's loose `:array` return, so narrow it. */
        $formResult = $form->update($msg);
        [$form, $cmd] = $formResult;

        if ($form->isAborted()) {
            return [$this->listMode(), null];
        }

        if ($form->isSubmitted()) {
            $url = Config::normalizeUrl($form->getString('server_url'));
            if ($url === '' || !Config::isPlausibleServerUrl($url)) {
                return $this->formWithError();
            }

            $label = trim($form->getString('label'));
            if ($label === '') {
                $host = parse_url($url, PHP_URL_HOST);
                $label = is_string($host) && $host !== '' ? $host : Lang::t('servers.row_title');
            }

            return [
                $this->listMode(),
                Cmd::batch(
                    Cmd::send(new AddServerMsg($url, $label)),
                    Cmd::send(new OpenServersMsg()),
                ),
            ];
        }

        // When Enter is pressed on a never-touched required field the form
        // leaves isSubmitted() false (nothing to validate yet). Catch it so the
        // submit attempt surfaces the error instead of silently ignoring keys.
        if ($msg->type === KeyType::Enter && trim($form->getString('server_url')) === '') {
            return $this->formWithError();
        }

        return [
            new self(
                $this->servers,
                $this->activeServerId,
                $this->selectedIndex,
                $this->loading,
                $this->error,
                $this->cols,
                $this->rows,
                $form,
            ),
            $cmd,
        ];
    }

    /** @return array{self, ?\Closure} fresh form (prior input cannot be re-injected cleanly) + its init command */
    private function formWithError(): array
    {
        $fresh = self::buildAddForm();

        return [
            new self(
                $this->servers,
                $this->activeServerId,
                $this->selectedIndex,
                false,
                Lang::t('server.invalid_url'),
                $this->cols,
                $this->rows,
                $fresh,
            ),
            $fresh->init(),
        ];
    }

    /** @return self the same list state with the add form closed */
    private function listMode(): self
    {
        return new self(
            $this->servers,
            $this->activeServerId,
            $this->selectedIndex,
            false,
            null,
            $this->cols,
            $this->rows,
        );
    }

    private static function buildAddForm(): Form
    {
        // Blank-hint idiom law [review console__writer #13, CU-037]: form
        // fields speak the full sentence ('leave blank to …'). The compact
        // 'blank = x' shape is reserved for width-capped TABLE placeholders,
        // where a sentence cannot fit — a full-width form row always can.
        return Form::new(
            Input::new('server_url')
                ->withTitle(Lang::t('servers.field_url'))
                ->withPlaceholder('https://host:8096')
                ->required(),
            Input::new('label')
                ->withTitle(Lang::t('servers.field_label'))
                ->withPlaceholder(Lang::t('servers.field_label_hint')),
        );
    }

    public function view(): string
    {
        // Per-family render handlers [step S-screens-05b]: the form mode and
        // the list mode are disjoint states, each now owned by its method.
        if ($this->addForm !== null) {
            return $this->viewAddForm($this->addForm);
        }

        return $this->viewServerList();
    }

    /**
     * Add-form render family — the framed inline form with its error row and
     * the live insecure warning while typing. Extracted from the former
     * view() monolith [step S-screens-05b]. The form arrives as a parameter
     * (identical value from the dispatcher's non-null guard).
     */
    private function viewAddForm(Form $form): string
    {
        $lines = [Lang::t('servers.add_title'), ''];
        if ($this->error !== null) {
            $lines[] = '  ' . Chrome::errorLine($this->error, $this->cols, $this->theme());
            $lines[] = '';
        }
        // Live insecure warning while typing the URL [review
        // console__secaudit, M-CONSOLE-52] — the same catalog sentence the
        // login/register surfaces speak; this screen's raw two-line copy
        // retired to it [review console__screens-033 / S-screens-22].
        $typed = Config::normalizeUrl($form->getString('server_url'));
        if ($typed !== '' && Config::isInsecureUrl($typed)) {
            $lines[] = '  ' . Lang::t('auth.insecure_warning');
            $lines[] = '';
        }
        $formBody = implode("\n", $lines) . $form->view();

        return Chrome::frame(
            Lang::t('palette.servers'),
            $formBody,
            Lang::t('servers.form_hint'),
            $this->cols,
            $this->rows,
            theme: $this->theme(),
        );
    }

    /**
     * List render family — header, loading/error notes, the server rows, the
     * armed remove-gate footer and the frame. Extracted from the former
     * view() monolith [step S-screens-05b].
     */
    private function viewServerList(): string
    {
        $lines = [Lang::t('palette.servers'), ''];

        if ($this->loading) {
            $lines[] = Lang::t('servers.refreshing');
            $lines[] = '';
        }

        if ($this->error !== null) {
            $lines[] = '  ' . Chrome::errorLine($this->error, $this->cols, $this->theme());
            $lines[] = '';
        }

        if ($this->servers === []) {
            $lines[] = Lang::t('servers.none');
            $lines[] = Lang::t('servers.add_manually');
            $lines[] = '';
        } else {
            foreach ($this->servers as $index => $server) {
                $lines[] = $this->serverListRow($server, $index === $this->selectedIndex);
            }
            $lines[] = '';
        }

        $body = implode("\n", $lines);

        // [phlix-console-screens-006] Armed remove gate — donor-shaped prompt
        // appended under the list; the armed key rides the composed bar (the
        // house cancel form), never a colon footer [S-screens-21b].
        if ($this->pendingRemove !== null) {
            $body .= "\n\n  ⚠ " . Lang::t('pending.server_remove', ['name' => $this->pendingRemove['label']]) . "\n"
                . "  " . Lang::t('confirm.type', ['word' => "'" . self::removeWord() . "'"]) . ": {$this->pendingRemove['typed']}";
        }

        return Chrome::frame(
            Lang::t('palette.servers'),
            $body,
            $this->listHintBar(),
            $this->cols,
            $this->rows,
            theme: $this->theme(),
        );
    }

    /**
     * The servers list bar composes per armed state [phlix-console-screens-057]:
     * the remove gate owns the keyboard (only Escape is armed — typing feeds
     * the confirm word, spelled by the prompt line), an empty list arms no
     * switch and no remove, and a refresh in flight inert the remove key while
     * a still-visible list stays switchable [S-screens-21b].
     */
    private function listHintBar(): string
    {
        if ($this->pendingRemove !== null) {
            return Help::cancel();
        }

        [$allLive, $live] = Help::segments([
            [Help::ENTER . Help::KEY_GAP . 'switch', $this->servers !== []],
            ['a  add', true],
            ['h  refresh', true],
            ['r  remove', $this->servers !== [] && !$this->loading],
            [Help::back(), true],
        ]);

        if ($allLive) {
            return Help::ENTER . Help::KEY_GAP . 'switch' . Help::ENTRY_GAP
                . 'a  add' . Help::ENTRY_GAP . 'h  refresh' . Help::ENTRY_GAP
                . 'r  remove' . Help::ENTRY_GAP . Help::back();
        }

        return $live;
    }

    /**
     * One server row of the list render family — markers, the shared Chrome
     * width budget, and the two-tier focus style. Extracted from the former
     * view() row loop [step S-screens-05b].
     */
    private function serverListRow(ServerEntry $server, bool $isSelected): string
    {
        $prefix = $isSelected ? '>' : ' ';
        $active = $server->id === $this->activeServerId ? Lang::t('servers.badge_active') : '';
        $hub = $server->hubId !== null ? Lang::t('servers.badge_hub') : '';
        // A saved http:// server stays visible as what it is [review
        // console__secaudit, M-CONSOLE-52].
        $insecure = Config::isInsecureUrl($server->url) ? ' ⚠' : '';
        $markers = $active . $hub . $insecure;

        // [review m48] both fields are user data: the label and the
        // URL share the Chrome content-panel budget (cols - 4, the
        // house frame law) with the estate ellipsis — the URL capped
        // at half the free room first, the label taking the rest.
        // A pathological frame (markers alone near the width) gets a
        // whole-line backstop, so the invariant is provable per row.
        $room = max(12, $this->cols - 4);
        $free = max(2, $room - 6 - Width::string($markers)); // '> ' + '  (' + ')'
        $url = Truncate::withEllipsis($server->url, max(1, intdiv($free, 2)));
        $label = Truncate::withEllipsis($server->label, max(1, $free - Width::string($url)));

        $line = sprintf('%s %s%s  (%s)', $prefix, $label, $markers, $url);

        if (Width::string($line) > $room) {
            $line = Truncate::withEllipsis($line, $room);
        }

        // Two-tier focus law (Sidebar/FilterBar/LetterRail/QualityMenu):
        // the cursor row is styled, not just a bare '>' column. This
        // list's cursor always holds focus — the focused arm applies.
        return $isSelected
            ? Style::new()->reverse()->bold()->render($line)
            : $line;
    }
}
