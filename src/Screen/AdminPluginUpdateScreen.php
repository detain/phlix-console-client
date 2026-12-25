<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Screen;

use Phlix\Console\Api\Admin\AdminPluginsClient;
use Phlix\Console\I18n\ExceptionSentences;
use Phlix\Console\I18n\Lang;
use Phlix\Console\Msg\AdminPluginUpdateActionDoneMsg;
use Phlix\Console\Msg\AdminPluginUpdateActionFailedMsg;
use Phlix\Console\Msg\AdminPluginUpdateFailedMsg;
use Phlix\Console\Msg\AdminPluginUpdateLoadedMsg;
use Phlix\Console\Msg\NavigateBackMsg;
use Phlix\Console\Msg\ShowToastMsg;
use Phlix\Console\Ui\Chrome;
use Phlix\Console\Ui\ConfirmGate;
use Phlix\Console\Ui\Skeleton;
use SugarCraft\Core\Cmd;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Core\SubscriptionCapable;
use SugarCraft\Style\Style;

/**
 * The admin Plugin Updates surface: shows available plugin updates, lets the
 * admin toggle auto-update, choose the catalog channel from the two the
 * server accepts (`stable` | `dev` — PUT /api/v1/admin/plugins/catalog/
 * channel), and apply updates after an "update" confirmation.
 *
 * `c` arms an inline picker instead of firing a request [review
 * console__a11y, CU-008]: pressing it used to PUT the ALREADY-LOADED channel
 * back — theater dressed as a control. The choice (s/d) is what ships;
 * Escape cancels in place.
 *
 * `a` re-reads the server before it writes [review console-admin-013]: the
 * PUT ships the flip of the FRESH `auto_update` reading, never of the loaded
 * snapshot, and the done arm's refetch re-pins the list to the server value.
 *
 * A failed apply (or load) no longer hides the list forever [review
 * phlix-console-admin-007]: the error renders ABOVE whatever list is loaded,
 * a successful refetch clears it, and `r` refetches from any non-modal state.
 * An action in flight sets the busy flag [review phlix-console-admin-007]:
 * u/a/c are ignored until it lands, so a second Enter cannot re-dispatch
 * applyPluginUpdates. While the first fetch is outstanding the loading body
 * shimmers a skeleton like the sibling admin screens
 * [review phlix-console-admin-052].
 *
 * The client is injected (built locally by the App from its shared ApiClient,
 * so the App holds no AdminClient field). Stable collaborators are readonly;
 * the loaded updates and mutable view state are set via clone-mutate (the
 * established screen idiom).
 */
final class AdminPluginUpdateScreen implements Breadcrumbed, Themed, Loadable, Shimmering
{
    use SubscriptionCapable;
    use ThemedScreen;
    use ResizesTo;
    use ShimmeringScreen;
    use TranslatesAuthErrors;
    use HostsConfirmGate;

    // Glyph hint bar — house-wide hint-bar keep class (docs-parsing/reflection
    // law); disclosed in scripts/check-i18n-hardcoded.php ratchet keeps. The
    // rejected-word line names the expected token, not the instruction repeated
    // back as an error [review phlix-console-admin-029]; it now rides the
    // admin.plugin_update.* catalog keys with the quoted word as the {word}
    // parameter, keeping the fixed app token [review phlix-console-admin-004].
    private const HINT = 'a  toggle auto-update   c  set channel   u  apply updates   r  refresh   Esc  back';

    /** The two channels the server's channel endpoint accepts. */
    private const CHANNEL_STABLE = 'stable';
    private const CHANNEL_DEV = 'dev';

    /** @var list<array{name:string,current_version:string,latest_version:string}> */
    private array $updates = [];
    private bool $loaded = false;
    private ?string $error = null;

    /** A fetch / action is in flight (input that mutates is ignored while busy). */
    private bool $busy = false;

    /**
     * The live fetch attempt token [phlix-console-admin-023]: every dispatch
     * that can settle the busy flag retires the previous token, so an
     * in-flight refetch issued before a mutation lands tagged with a stale
     * token and is dropped instead of clearing busy mid-write.
     */
    private int $fetchSeq = 0;
    private bool $autoUpdate = false;
    private string $channel = 'stable';
    private ?string $pendingChannel = null;

    /**
     * The inline hint flashed while the typed confirm gate is armed [review
     * console-admin-028]: a mistyped Enter is a LOCAL typo, so the refusal
     * rides here, under the gate — never in the error banner, whose `r`
     * retry affordance belongs to request failures.
     */
    private ?string $pendingHint = null;

    /** @var list<string> */
    private array $crumbs = [];

    public function __construct(
        private readonly AdminPluginsClient $admin,
        private int $cols = 80,
        private int $rows = 24,
    ) {
    }

    public function init(): \Closure
    {
        return $this->fetchCmd();
    }

    // ---- fetch ---------------------------------------------------------

    private function fetchCmd(): \Closure
    {
        // Tag the arrival with the attempt token live at issue time
        // [phlix-console-admin-023]: a fetch issued before a later mutation
        // carries a retired token and is dropped on arrival, so it can never
        // clear the busy flag mid-write.
        $seq = $this->fetchSeq;

        return Cmd::promise(function () use ($seq): \React\Promise\PromiseInterface {
            return \React\Promise\all([
                $this->admin->pluginUpdates(),
                $this->admin->pluginAutoUpdate(),
                $this->admin->pluginCatalogChannel(),
            ])->then(
                /** @param array<int, mixed> $results */
                static function (array $results) use ($seq): Msg {
                    /** @var list<array{name:string,current_version:string,latest_version:string}> $updates */
                    $updates = $results[0];
                    /** @var bool $autoUpdate */
                    $autoUpdate = $results[1];
                    /** @var string $channel */
                    $channel = $results[2];

                    return new AdminPluginUpdateLoadedMsg($channel, $autoUpdate, $updates, $seq);
                },
                static fn (\Throwable $e): Msg => self::expiredOr($e, new AdminPluginUpdateFailedMsg(Lang::t('admin.plugin_update.load_failed'), $seq)),
            );
        });
    }

    // ---- update --------------------------------------------------------

    /** @return array{self, ?\Closure} */
    public function update(Msg $msg): array
    {
        if ($msg instanceof WindowSizeMsg) {
            return [$this->resizedTo($msg->cols, $msg->rows), null];
        }
        if ($msg instanceof KeyMsg) {
            return $this->handleKey($msg);
        }
        if ($msg instanceof AdminPluginUpdateLoadedMsg) {
            // Attempt token [phlix-console-admin-023]: an arrival issued under
            // a retired fetch generation is a stale refetch — it must not
            // clear the busy flag a live mutation set, nor repaint the list
            // over the mutation's own settle.
            if ($msg->seq !== $this->fetchSeq) {
                return [$this, null];
            }

            return [$this->withUpdates($msg), null];
        }
        if ($msg instanceof AdminPluginUpdateFailedMsg) {
            // Same belt on the failure leg: a stale attempt's failure may not
            // idle a live mutation's busy flag.
            if ($msg->seq !== $this->fetchSeq) {
                return [$this, null];
            }

            return [$this->idle()->withError($msg->message), null];
        }
        if ($msg instanceof AdminPluginUpdateActionDoneMsg) {
            // Stay busy across the refetch: the fresh list clears it (withUpdates),
            // so the toast + reload window never accepts a second mutating key.
            return [$this->working(), Cmd::batch(
                Cmd::send(ShowToastMsg::success($msg->message)),
                $this->fetchCmd(),
            )];
        }
        if ($msg instanceof AdminPluginUpdateActionFailedMsg) {
            // The list survives the failure; the error renders above it
            // [review phlix-console-admin-007].
            return [$this->idle()->withError($msg->message), Cmd::send(ShowToastMsg::error($msg->message))];
        }

        return [$this, null];
    }

    // ---- key handling -------------------------------------------------

    /** @return array{self, ?\Closure} */
    private function handleKey(KeyMsg $msg): array
    {
        // The channel picker is modal while armed — Escape cancels it in
        // place, so this arm outranks the back-nav below [CU-008].
        if ($this->pendingChannel !== null) {
            return $this->handleChannelKey($msg);
        }

        // The typed-confirm is modal too and outranks back-nav (the
        // PlaylistsScreen family's ordering): named keys belong to the
        // confirm while it is armed. [CU-008 fold] The old arms compared
        // $msg->string() against 'Escape'/'Enter' — KeyType's values are
        // LOWERCASE, so every named key here was dead: after typing the
        // confirm word the screen dead-locked (Enter never applied, Escape
        // never cancelled, q was capped out of the buffer).
        if ($this->pending !== null) {
            $handled = $this->pending->handleKey(
                $msg,
                onFire: fn (): array => $this->doApplyUpdates(),
                onCancel: fn (): array => [$this->withPending(null)->withPendingHint(null), null],
                onTyped: fn (ConfirmGate $next): array => [$this->withPending($next)->withPendingHint(null), null],
                onMismatch: fn (ConfirmGate $cleared): array => [
                    // [review console-admin-028] a mistyped 'update' is a LOCAL
                    // typo, not a network failure: the gate stays armed with its
                    // buffer cleared and the refusal flashes inline under it.
                    // The old posture pushed the typo into withError() and
                    // discarded the gate, so the banner blamed the server and
                    // offered `r` — a retry with nothing to retry.
                    $this->withPending($cleared)->withPendingHint(
                        Lang::t('admin.plugin_update.mismatch', ['word' => "'update'"]),
                    ),
                    null,
                ],
            );

            return $handled ?? [$this, null];
        }

        if ($msg->type === KeyType::Escape || $msg->string() === 'q') {
            return [$this, Cmd::send(new NavigateBackMsg())];
        }

        // A fetch or action in flight ignores mutating input [review phlix-console-admin-010]:
        // doApplyUpdates clears the confirm gate synchronously, so a re-arm plus a second Enter
        // could otherwise re-dispatch applyPluginUpdates, and 'a'/'c' would
        // PUT mid-apply. The `r` arm sits BELOW this guard [phlix-console-admin-023]:
        // a refetch dispatched over a mutation in flight used to land first and
        // clear busy mid-write — no new attempt may be issued while one owns
        // the busy flag.
        if ($this->busy) {
            return [$this, null];
        }

        // `r` refetches from any non-modal IDLE state — including a failed load or a
        // failed apply — like the sibling admin surfaces [review phlix-console-admin-007].
        if ($msg->type === KeyType::Char && !$msg->ctrl && !$msg->alt && $msg->rune === 'r') {
            // The fetch is issued from the RETIRING state, so its arrival
            // carries the live token [phlix-console-admin-023]: the bump
            // strands an earlier refetch still in flight, and this one lands.
            $next = $this->reloading();

            return [$next, $next->fetchCmd()];
        }

        $key = $msg->string();

        if ($key === 'u') {
            return [$this->armApply(), null];
        }

        if ($key === 'a') {
            return [$this->retiringFetch(), $this->toggleAutoUpdateCmd()];
        }

        if ($key === 'c') {
            return [$this->withPendingChannel('armed'), null];
        }

        return [$this, null];
    }

    /**
     * The two-option channel picker: `s` ships stable, `d` ships dev, Escape
     * cancels — every other key is swallowed while the picker is open.
     *
     * @return array{self, ?\Closure}
     */
    private function handleChannelKey(KeyMsg $msg): array
    {
        if ($msg->type === KeyType::Escape) {
            return [$this->withPendingChannel(null), null];
        }

        // Modifier-free selection only [CONSOLIDATED M16 doctrine]: ctrl/alt
        // chords carry commands, never channel choices.
        if ($msg->type !== KeyType::Char || $msg->ctrl || $msg->alt || $msg->rune === '') {
            return [$this, null];
        }

        $channel = match ($msg->rune) {
            's' => self::CHANNEL_STABLE,
            'd' => self::CHANNEL_DEV,
            default => null,
        };
        if ($channel === null) {
            return [$this, null];
        }

        return [$this->withPendingChannel(null)->retiringFetch(), $this->setChannelCmd($channel)];
    }

    // ---- actions ------------------------------------------------------

    /**
     * Apply now: the gate has already verified the typed word.
     *
     * [review phlix-console-admin-024] the Enter/Escape/Char arms this screen
     * hand-rolled (the CU-008 fold that taught it to see named keys at all, the
     * M-CONSOLE-65 modifier guard, the six-codepoint cap) now live in the
     * ConfirmGate state machine; the screen keeps only its fire policy and the
     * UPDATE_MISMATCH disclosure.
     *
     * @return array{self, ?\Closure}
     */
    private function doApplyUpdates(): array
    {
        return [
            $this->withPending(null)->withPendingHint(null)->retiringFetch(),
            $this->applyUpdatesCmd(),
        ];
    }

    private function applyUpdatesCmd(): \Closure
    {
        return Cmd::promise(function (): \React\Promise\PromiseInterface {
            return $this->admin->applyPluginUpdates()->then(
                // [review phlix-console-admin-030] server prose rides first; the
                // curated sentence carries the action only when it is silent.
                fn (string $server): Msg => new AdminPluginUpdateActionDoneMsg($server !== '' ? $server : Lang::t('admin.plugin_update.applied')),
                static fn (\Throwable $e): Msg => self::expiredOr(
                    $e,
                    // [review phlix-console-admin-030] verb+object context: the
                    // shared bare 'Failed' could not tell this action from the
                    // auto-update toggle or the channel switch.
                    new AdminPluginUpdateActionFailedMsg(ExceptionSentences::composed(Lang::t('admin.plugin_update.apply_failed'), $e, 'admin-plugin-update'))
                ),
            );
        });
    }

    private function toggleAutoUpdateCmd(): \Closure
    {
        return Cmd::promise(function (): \React\Promise\PromiseInterface {
            // [review console-admin-013] the PUT ships the flip of the FRESH
            // server reading — never of the loaded snapshot — so a concurrent
            // admin's change cannot make this key ship the wrong bool. The
            // done handler's refetch (AdminPluginUpdateActionDoneMsg arm) is
            // the post-write re-read that pins the server value.
            //
            // The failure mapper rides BOTH arms: React's then() pair handles
            // only the promise it is attached to, so a PUT rejection
            // propagating through the chain needs its handler on the inner
            // promise, and a pre-read GET rejection needs one outside.
            $failed = static fn (\Throwable $e): Msg => self::expiredOr(
                $e,
                // [review console-admin-030] verb+object context (was bare 'Failed').
                new AdminPluginUpdateActionFailedMsg(ExceptionSentences::composed(Lang::t('admin.plugin_update.toggle_failed'), $e, 'admin-plugin-update'))
            );

            return $this->admin->pluginAutoUpdate()->then(
                fn (bool $current): \React\Promise\PromiseInterface => $this->admin->setPluginAutoUpdate(!$current)->then(
                    // The curated state names the value that SHIPPED (the
                    // flip of the fresh reading), not of the snapshot.
                    fn (string $server): Msg => new AdminPluginUpdateActionDoneMsg(
                        $server !== ''
                            ? $server
                            : ($current ? Lang::t('admin.plugin_update.auto_off') : Lang::t('admin.plugin_update.auto_on')),
                    ),
                    $failed,
                ),
                $failed,
            );
        });
    }

    private function setChannelCmd(string $channel): \Closure
    {
        return Cmd::promise(function () use ($channel): \React\Promise\PromiseInterface {
            return $this->admin->setPluginCatalogChannel($channel)->then(
                // [review phlix-console-admin-030] server prose first, curated derivation on silence.
                fn (string $server): Msg => new AdminPluginUpdateActionDoneMsg($server !== '' ? $server : Lang::t('admin.plugin_update.channel_set', ['channel' => $channel])),
                static fn (\Throwable $e): Msg => self::expiredOr(
                    $e,
                    // [review phlix-console-admin-030] per-action verb+object context, like the
                    // estate's 'Delete failed'/'Merge failed' voice — not a bare 'Failed'.
                    new AdminPluginUpdateActionFailedMsg(ExceptionSentences::composed(Lang::t('admin.plugin_update.channel_failed'), $e, 'admin-plugin-update'))
                ),
            );
        });
    }

    // ---- clone-mutate -------------------------------------------------

    private function withUpdates(AdminPluginUpdateLoadedMsg $msg): self
    {
        $next = clone $this;
        $next->updates = $msg->updates;
        $next->autoUpdate = $msg->autoUpdate;
        $next->channel = $msg->channel;
        $next->loaded = true;
        // A landed fetch supersedes any earlier error and the in-flight flag
        // [review phlix-console-admin-007]: the stale banner must not outlive
        // the data that proves it wrong.
        $next->error = null;
        $next->busy = false;

        return $next;
    }

    private function withError(string $error): self
    {
        $next = clone $this;
        $next->error = $error;

        return $next;
    }

    private function withPendingChannel(?string $pending): self
    {
        $next = clone $this;
        $next->pendingChannel = $pending;

        return $next;
    }

    /** Swap the inline confirm-gate hint (mistype refusal) in or out. */
    private function withPendingHint(?string $hint): self
    {
        $next = clone $this;
        $next->pendingHint = $hint;

        return $next;
    }

    private function armApply(): self
    {
        // The typed-confirm gate: word 'update' [review phlix-console-admin-004
        // fixed app text], Enter-submit posture, six-codepoint cap
        // [M-CONSOLE-67] — the old hand-rolled `mb_strlen(typed) < 6` budget.
        return $this->withPending(ConfirmGate::typedEnter(
            'update',
            Lang::t('admin.plugin_update.consequence'),
            null,
            'update',
            codepointBudget: 6,
        ))->withPendingHint(null);
    }

    private function idle(): self
    {
        $next = clone $this;
        $next->busy = false;

        return $next;
    }

    /** Enter the busy (in-flight) state [review phlix-console-admin-010]. */
    private function working(): self
    {
        $next = clone $this;
        $next->busy = true;

        return $next;
    }

    /**
     * Enter busy AND retire the previous fetch attempt [phlix-console-admin-023]:
     * a mutation dispatch must strand any refetch already in flight, so its
     * later arrival cannot clear the busy flag this write set.
     */
    private function retiringFetch(): self
    {
        $next = clone $this;
        $next->busy = true;
        $next->fetchSeq = $this->fetchSeq + 1;

        return $next;
    }

    /** `r` from any non-modal state: refetch, dropping a stale error. */
    private function reloading(): self
    {
        $next = clone $this;
        $next->busy = true;
        $next->error = null;
        // The new attempt retires the previous token [phlix-console-admin-023]:
        // an earlier fetch still in flight is now stale and drops on arrival.
        $next->fetchSeq = $this->fetchSeq + 1;

        return $next;
    }

    // ---- Loadable ------------------------------------------------------

    /** True exactly while the body renders the loading skeleton. */
    public function isLoading(): bool
    {
        return !$this->loaded && $this->error === null;
    }

    /** The live fetch attempt token (test seam) [phlix-console-admin-023]. */
    public function fetchSeq(): int
    {
        return $this->fetchSeq;
    }

    // ---- Breadcrumbed --------------------------------------------------

    public function crumbLabel(): string
    {
        return Lang::t('adminmenu.plugin_updates');
    }

    /** @param list<string> $trail */
    public function withCrumbs(array $trail): static
    {
        $next = clone $this;
        $next->crumbs = $trail;

        return $next;
    }

    // ---- Themed --------------------------------------------------------

    public function view(): string
    {
        return Chrome::frame(Lang::t('admin.plugin_update.title'), $this->body(), self::HINT, $this->cols, $this->rows, $this->crumbs, $this->theme());
    }

    // ---- render --------------------------------------------------------

    private function body(): string
    {
        $out = '';

        // Error and data coexist [review phlix-console-admin-007]: the banner
        // renders ABOVE whatever list is loaded, never instead of it — after a
        // failed apply the still-valid list is exactly what the admin needs.
        if ($this->error !== null) {
            $out .= "  " . Chrome::errorLine($this->error, $this->cols, $this->theme()) . "\n  " . Lang::t('admin.chrome.retry_hint') . "\n\n";
        }

        if ($this->loaded) {
            if ($this->updates === []) {
                $out .= '  ' . Lang::t('admin.plugin_update.empty') . "\n\n";
            } else {
                $out .= '  ' . Lang::t('admin.plugin_update.available_header') . "\n\n";
                foreach ($this->updates as $update) {
                    $name = $update['name'];
                    $current = $update['current_version'];
                    $latest = $update['latest_version'];
                    // [review console-admin-026 / UXD-009] name + version pair
                    // is catalog wire text with no static bound — clamped at
                    // build time so a long plugin id can never wrap the row
                    // into a body row the list has no budget for.
                    $out .= Chrome::clampLine("  {$name}: {$current} → {$latest}", $this->cols) . "\n";
                }
                $out .= "\n";
            }
        } elseif ($this->error === null) {
            // First fetch outstanding: shimmer skeleton like the sibling admin
            // surfaces [review phlix-console-admin-052]. While the confirm
            // gate is armed the modal owns the frame [S-cadmin-017 posture]:
            // the caption stays, the bars yield — otherwise a 24-row terminal
            // buries the armed question (and its inline mismatch hint
            // [review console-admin-028]) below the fold.
            $out .= '  ' . Lang::t('admin.plugin_update.loading') . "\n\n";
            if ($this->pending === null) {
                $out .= Skeleton::bars(
                    $this->cols - 4,
                    Chrome::skeletonHeight($this->rows),
                    $this->shimmerPhase(),
                    $this->theme()
                ) . "\n\n";
            }
        }

        // Render honesty [review phlix-console-admin-027]: until the snapshot
        // lands (and after a failed load) this screen never learned the
        // auto-update flag or the channel, so the status segments carry the
        // estate's unknown glyph — asserting the property defaults as data
        // would be the UI claiming state it cannot know.
        $auto = $this->loaded ? ($this->autoUpdate ? 'ON' : 'OFF') : '—';
        $channelView = $this->loaded ? $this->channel : '—';
        $status = Lang::t('admin.plugin_update.status_auto_update') . $auto . Lang::t('admin.plugin_update.status_channel') . $channelView;
        // [review console-admin-026] the channel leg is wire text, so this
        // composed status line has no static bound — clamped at build time.
        $out .= Chrome::clampLine("  {$status}", $this->cols) . "\n";

        if ($this->busy) {
            $out .= "\n  " . Lang::t('admin.chrome.working') . "\n";
        }

        if ($this->pendingChannel !== null) {
            $out .= "\n" . Lang::t('admin.plugin_update.channel_picker', [
                'stable' => self::CHANNEL_STABLE,
                'dev' => self::CHANNEL_DEV,
                'channel' => $this->channel,
            ]) . "\n";
        }

        if ($this->pending !== null) {
            $out .= "  ⚠ " . Lang::t('admin.plugin_update.consequence') . "\n\n";
            // Bold the confirm word at render time [review phlix-console-admin-054];
            // the instruction is built from the catalog key with the quoted word
            // as the {key} parameter so the fixed app token stays in every
            // locale [review phlix-console-admin-004, S-admin-31b].
            $instruction = Lang::t('admin.plugin_update.confirm', ['key' => Style::new()->bold()->render("'update'")]);
            // The live typed echo rides the end of this composed line, so the
            // whole line is clamped at build time [review console-admin-026].
            $out .= Chrome::clampLine("  {$instruction}: " . $this->pending->typed, $this->cols) . "\n";
            // The mistype refusal is an inline hint under the armed gate, not
            // the error banner [review console-admin-028]: the gate owns this
            // frame, so its line clamps the same way (locale prose is un-
            // bounded) and stays dim so it reads as guidance, not a failure.
            if ($this->pendingHint !== null) {
                $out .= Chrome::clampLine('  ' . Style::new()->dim()->render($this->pendingHint), $this->cols) . "\n";
            }
        }

        return $out;
    }
}
