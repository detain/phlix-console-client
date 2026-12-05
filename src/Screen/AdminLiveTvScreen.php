<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Screen;

use Phlix\Console\Api\Admin\AdminLiveTvClient;
use Phlix\Console\Api\Dto\Admin\Channel;
use Phlix\Console\Api\Dto\Admin\GuideProgram;
use Phlix\Console\Api\Dto\Admin\Recording;
use Phlix\Console\Api\Dto\Admin\SeriesRule;
use Phlix\Console\Api\Dto\Admin\Tuner;
use Phlix\Console\I18n\ExceptionSentences;
use Phlix\Console\I18n\Lang;
use Phlix\Console\Msg\AdminLiveTvActionDoneMsg;
use Phlix\Console\Msg\AdminLiveTvActionFailedMsg;
use Phlix\Console\Msg\AdminLiveTvChannelsLoadedMsg;
use Phlix\Console\Msg\AdminLiveTvFailedMsg;
use Phlix\Console\Msg\AdminLiveTvGuideLoadedMsg;
use Phlix\Console\Msg\AdminLiveTvRecordingsLoadedMsg;
use Phlix\Console\Msg\AdminLiveTvSeriesRulesLoadedMsg;
use Phlix\Console\Msg\AdminLiveTvTunersLoadedMsg;
use Phlix\Console\Msg\NavigateBackMsg;
use Phlix\Console\Msg\ShowToastMsg;
use Phlix\Console\Ui\Chrome;
use Phlix\Console\Ui\ConfirmGate;
use Phlix\Console\Ui\Table;
use Phlix\Console\Ui\Truncate;
use React\Promise\PromiseInterface;
use SugarCraft\Core\Cmd;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Core\SubscriptionCapable;
use SugarCraft\Forms\Field\Input;
use SugarCraft\Forms\Form;

/**
 * The admin Live-TV surface: a single screen with FIVE tabbed sections — Tuners ·
 * Channels · Guide · Recordings · Series Rules — each a windowed {@see Table} with
 * its own simple actions. A tab bar at the top of the body shows the sections with
 * the active one accented; Tab / Shift-Tab (and ←/→) cycle the active section.
 *
 * Lazy per-section fetch + cache: {@see init()} fetches Tuners; switching to a
 * not-yet-loaded section fetches it; each section's list is cached (switching back
 * does not refetch); `r` force-refetches the active section. Each section carries
 * its own loading / empty / error state.
 *
 * Per-section actions act on the active section and a selected row:
 * - Tuners: `s` scan (re-discover → toast "Found N tuners" + refetch), `e` toggle
 *   enabled (PUT + refetch), `E` rename (name input → PUT), `x` delete (y/n).
 * - Channels: `e` toggle enabled (refetch), `E` rename (name input → PUT).
 * - Guide: `g` refresh the EPG (POST → toast "Imported N programs" + refetch), `R`
 *   record the selected program (y/n confirm → createRecording from the program's
 *   channel/start/end/title/program_id), `S` record the whole series (y/n confirm →
 *   createSeriesRule; armed ONLY when the program carries a `series_id`).
 * - Recordings: `x` delete (y/n confirm), `u` toggle an upcoming-only view ↔ all.
 * - Series Rules: `E` edit a rule (a multi-field sugar-forms form — title, priority,
 *   pre/post padding, max-recordings, days-ahead, each numeric field client-validated
 *   as a non-negative int → PUT only the provided fields), `x` delete (y/n confirm).
 *
 * CREATE-from-guide (R / S) and the EDIT forms (rule-edit, tuner/channel rename) use
 * the established sugar-forms quit-intercept + inline-confirm patterns. On success
 * the action toasts and refetches the active section; on failure it toasts the
 * (friendly, per LT1) server message and leaves the list unchanged; an auth failure
 * surfaces a session expiry.
 *
 * The client is injected (built locally by the App from its shared ApiClient, so
 * the App holds no AdminClient field). Stable collaborators are readonly; the
 * active section, per-section caches, selection, busy flag, the pending delete /
 * create confirm, the embedded edit form, and the upcoming-only toggle are private
 * mutable view state set via clone-mutate (the established screen idiom). No live
 * poll.
 *
 * SCOPE (finding phlix-console-once-023): this is the admin MANAGEMENT surface,
 * not a watching one. The Recordings section lists, filters and deletes
 * scheduled recordings ({@see self::recordingAction()} handles only `u` and `x`)
 * but never plays them, and no console caller consumes the server's user-side
 * stream routes (`/livetv/recording/{id}/stream`, `/livetv/timeshift/...` —
 * present in the vendored route manifest, absent from every ApiClient path).
 * Live watching and recording playback live on the server's web portal; a
 * user-side Live TV screen is backlog (docs/dev/client-console.md).
 */
final class AdminLiveTvScreen implements Breadcrumbed, Themed, HostsTextInput
{
    use SubscriptionCapable;
    use ThemedScreen;
    use ResizesTo;
    use TracksActionBusy;
    use TranslatesAuthErrors;
    use HostsConfirmGate;

    private const HINT = 'Tab/←→  section      ↑↓  select      action keys below      r  refresh      q/Esc  back';
    private const FORM_HINT = '⏎  save      Esc  cancel';

    /** The edit-form kinds (which target a form's submit drives). */
    private const EDIT_TUNER = 'tuner';
    private const EDIT_CHANNEL = 'channel';
    private const EDIT_RULE = 'rule';

    /** @var array<value-of<LiveTvSection>, string> per-section action hints. */
    private const SECTION_HINTS = [
        'tuners' => 's  scan      e  toggle-enabled      E  rename      x  delete',
        'channels' => 'e  toggle-enabled      E  rename',
        'guide' => 'g  refresh-guide      R  record      S  record-series',
        'recordings' => 'x  delete      u  upcoming/all',
        'rules' => 'E  edit      x  delete',
    ];

    private LiveTvSection $section = LiveTvSection::Tuners;

    /** @var list<Tuner>|null null = not yet fetched. */
    private ?array $tuners = null;
    /** @var list<Channel>|null */
    private ?array $channels = null;
    /** @var list<GuideProgram>|null */
    private ?array $programs = null;
    /** @var list<Recording>|null */
    private ?array $recordings = null;
    /** @var list<SeriesRule>|null */
    private ?array $rules = null;

    /** @var array<value-of<LiveTvSection>, bool> per-section "a fetch is in flight". */
    private array $loading = [];
    /** @var array<value-of<LiveTvSection>, string> per-section fetch error. */
    private array $errors = [];
    /** @var array<value-of<LiveTvSection>, int> per-section selection index. */
    private array $selected = [];

    /** A fetch is in flight (a dispatched mutation rides `$actionBusy`). */
    private bool $busy = false;

    /** The open edit/rename session (form + its target), else null. */
    private ?LiveTvEditSession $edit = null;

    /** Recordings: show only upcoming when true (the `u` toggle). */
    private bool $upcomingOnly = false;

    /** @var list<string> */
    private array $crumbs = [];

    public function __construct(
        private readonly AdminLiveTvClient $admin,
        private int $cols = 80,
        private int $rows = 24,
    ) {
    }

    public function init(): \Closure
    {
        return $this->fetchCmd($this->section);
    }

    // ---- fetch ---------------------------------------------------------

    /** Build the fetch command for one section, mapped to that section's loaded Msg. */
    private function fetchCmd(LiveTvSection $section): \Closure
    {
        $admin = $this->admin;
        $upcoming = $this->upcomingOnly;

        return Cmd::promise(static fn (): PromiseInterface => self::fetchPromise($admin, $section, $upcoming)->then(
            static fn (Msg $msg): Msg => $msg,
            static fn (\Throwable $e): Msg => self::expiredOr($e, new AdminLiveTvFailedMsg(Lang::t('admin.livetv.load_failed'))),
        ));
    }

    /** @return PromiseInterface<Msg> */
    private static function fetchPromise(AdminLiveTvClient $admin, LiveTvSection $section, bool $upcoming): PromiseInterface
    {
        return match ($section) {
            LiveTvSection::Tuners => $admin->liveTvTuners()->then(
                /** @param list<Tuner> $rows */
                static fn (array $rows): Msg => new AdminLiveTvTunersLoadedMsg($rows),
            ),
            LiveTvSection::Channels => $admin->liveTvChannels()->then(
                /** @param list<Channel> $rows */
                static fn (array $rows): Msg => new AdminLiveTvChannelsLoadedMsg($rows),
            ),
            LiveTvSection::Guide => $admin->liveTvGuide()->then(
                /** @param list<GuideProgram> $rows */
                static fn (array $rows): Msg => new AdminLiveTvGuideLoadedMsg($rows),
            ),
            LiveTvSection::Recordings => ($upcoming ? $admin->upcomingRecordings() : $admin->recordings())->then(
                /** @param list<Recording> $rows */
                static fn (array $rows): Msg => new AdminLiveTvRecordingsLoadedMsg($rows),
            ),
            LiveTvSection::Rules => $admin->seriesRules()->then(
                /** @param list<SeriesRule> $rows */
                static fn (array $rows): Msg => new AdminLiveTvSeriesRulesLoadedMsg($rows),
            ),
        };
    }

    /**
     * Build the command for a fired action: the mutation fires only when the
     * command is dispatched, then maps to a done/failed Msg. [review
     * phlix-console-admin-030] the server's own prose rides first —
     * $fallback (a curated verb+object sentence) is admitted ONLY when the
     * action resolves no text of its own (silent or a non-string DTO).
     *
     * @param \Closure(): PromiseInterface<mixed> $mutation
     */
    private function actionCmd(\Closure $mutation, string $fallback): \Closure
    {
        return Cmd::promise(static fn (): PromiseInterface => $mutation()->then(
            static fn (mixed $resolved): Msg => new AdminLiveTvActionDoneMsg(
                is_string($resolved) && $resolved !== '' ? $resolved : $fallback,
            ),
            static fn (\Throwable $e): Msg => self::expiredOr(
                $e,
                new AdminLiveTvActionFailedMsg(ExceptionSentences::sentence($e, 'admin-live-tv-screen'))),
        ));
    }

    /**
     * [review phlix-console-admin-032] count-aware guide-refresh sentence:
     * exactly one program reads singular, every other count (including 0)
     * plural. Single source for the phrase. [S-admin-31bb] catalog-routed:
     * admin.livetv.imported_one/_many carry the plural arms; {count} rides
     * the interpolation params.
     */
    private static function programsImportedLine(int $count): string
    {
        return $count === 1 ? Lang::t('admin.livetv.imported_one') : Lang::t('admin.livetv.imported_many', ['count' => $count]);
    }

    // ---- update --------------------------------------------------------

    /** @return array{self, ?\Closure} */
    public function update(Msg $msg): array
    {
        if ($msg instanceof WindowSizeMsg) {
            return [$this->resizedTo($msg->cols, $msg->rows), null];
        }
        // An open embedded form captures all keys.
        if ($this->edit !== null) {
            return $this->updateEditForm($msg, $this->edit);
        }
        if ($msg instanceof KeyMsg) {
            return $this->handleKey($msg);
        }
        if ($msg instanceof AdminLiveTvTunersLoadedMsg) {
            $next = $this->loadedInto(LiveTvSection::Tuners, count($msg->tuners));
            $next->tuners = $msg->tuners;

            return [$next, null];
        }
        if ($msg instanceof AdminLiveTvChannelsLoadedMsg) {
            $next = $this->loadedInto(LiveTvSection::Channels, count($msg->channels));
            $next->channels = $msg->channels;

            return [$next, null];
        }
        if ($msg instanceof AdminLiveTvGuideLoadedMsg) {
            $next = $this->loadedInto(LiveTvSection::Guide, count($msg->programs));
            $next->programs = $msg->programs;

            return [$next, null];
        }
        if ($msg instanceof AdminLiveTvRecordingsLoadedMsg) {
            $next = $this->loadedInto(LiveTvSection::Recordings, count($msg->recordings));
            $next->recordings = $msg->recordings;

            return [$next, null];
        }
        if ($msg instanceof AdminLiveTvSeriesRulesLoadedMsg) {
            $next = $this->loadedInto(LiveTvSection::Rules, count($msg->rules));
            $next->rules = $msg->rules;

            return [$next, null];
        }
        if ($msg instanceof AdminLiveTvFailedMsg) {
            return [$this->withError($this->section, $msg->message), null];
        }
        if ($msg instanceof AdminLiveTvActionDoneMsg) {
            return $this->onActionDone($msg);
        }
        if ($msg instanceof AdminLiveTvActionFailedMsg) {
            return [$this->actionSettled(), Cmd::send(ShowToastMsg::error($msg->message))];
        }

        return [$this, null];
    }

    /**
     * [review console__a11y, CU-007] While the open rename/edit session focuses
     * a text field, printable keys belong to the field: the App's global
     * `/`/`:` gate asks this through {@see HostsTextInput}.
     */
    public function isEditingText(): bool
    {
        return $this->edit?->form->focusedField() instanceof Input;
    }

    public function view(): string
    {
        $edit = $this->edit;
        if ($edit !== null) {
            return Chrome::frame(Lang::t('admin.livetv.title') . ' · ' . self::editTitle($edit->kind), self::formBody($edit), self::FORM_HINT, $this->cols, $this->rows, $this->crumbs, $this->theme());
        }

        return Chrome::frame(Lang::t('admin.livetv.title'), $this->body(), self::HINT . Table::positionIndicator($this->currentSectionRows(), $this->selected[$this->section->value] ?? 0), $this->cols, $this->rows, $this->crumbs, $this->theme());
    }

    // ---- input ---------------------------------------------------------

    /** @return array{self, ?\Closure} */
    private function handleKey(KeyMsg $msg): array
    {
        // An armed y/n confirm (delete, or create-from-guide R / S) captures
        // y/n/Esc before anything else; stray keys stay put.
        if ($this->pending !== null) {
            $handled = $this->pending->handleKey(
                $msg,
                onFire: fn (ConfirmGate $gate): array => $this->fire($gate),
                onCancel: fn (): array => [$this->cancelPending(), null],
                onTyped: static fn (): never => throw new \LogicException('AdminLiveTvScreen: a y/n gate never types'),
            );

            return $handled ?? [$this, null];
        }

        if ($msg->type === KeyType::Escape || ($msg->type === KeyType::Char && $msg->rune === 'q')) {
            return [$this, Cmd::send(new NavigateBackMsg())];
        }
        if ($msg->type === KeyType::Tab) {
            return $this->cycleSection($msg->shift ? -1 : 1);
        }
        if ($msg->type === KeyType::Right) {
            return $this->cycleSection(1);
        }
        if ($msg->type === KeyType::Left) {
            return $this->cycleSection(-1);
        }
        if ($msg->type === KeyType::Up) {
            return [$this->moveSelection(-1), null];
        }
        if ($msg->type === KeyType::Down) {
            return [$this->moveSelection(1), null];
        }
        if ($msg->type === KeyType::Char) {
            return $this->handleCharKey($msg->rune);
        }

        return [$this, null];
    }

    /** @return array{self, ?\Closure} */
    private function handleCharKey(string $rune): array
    {
        if ($rune === 'r') {
            return $this->refresh();
        }
        if ($this->busy || $this->actionBusy) {
            return [$this, null];
        }

        return match ($this->section) {
            LiveTvSection::Tuners => $this->tunerAction($rune),
            LiveTvSection::Channels => $this->channelAction($rune),
            LiveTvSection::Guide => $this->guideAction($rune),
            LiveTvSection::Recordings => $this->recordingAction($rune),
            LiveTvSection::Rules => $this->ruleAction($rune),
        };
    }

    /** @return array{self, ?\Closure} */
    private function tunerAction(string $rune): array
    {
        if ($rune === 's') {
            return [$this->working()->withAction(), $this->actionCmd(fn (): PromiseInterface => $this->admin->scanTuners(), Lang::t('admin.livetv.rescanned'))];
        }
        $tuner = $this->selectedTuner();
        if ($tuner === null) {
            return [$this, null];
        }
        if ($rune === 'e') {
            return [$this->working()->withAction(), $this->actionCmd(fn (): PromiseInterface => $this->admin->setTunerEnabled($tuner->id, !$tuner->enabled), $tuner->enabled ? Lang::t('admin.livetv.tuner_disabled') : Lang::t('admin.livetv.tuner_enabled'))];
        }
        if ($rune === 'E') {
            return [$this->openRename(self::EDIT_TUNER, $tuner->id, $tuner->name), null];
        }
        if ($rune === 'x') {
            return [$this->arm($tuner->id, $tuner->name), null];
        }

        return [$this, null];
    }

    /** @return array{self, ?\Closure} */
    private function channelAction(string $rune): array
    {
        $channel = $this->selectedChannel();
        if ($channel === null) {
            return [$this, null];
        }
        if ($rune === 'e') {
            return [$this->working()->withAction(), $this->actionCmd(fn (): PromiseInterface => $this->admin->setChannelEnabled($channel->id, !$channel->enabled), $channel->enabled ? Lang::t('admin.livetv.channel_disabled') : Lang::t('admin.livetv.channel_enabled'))];
        }
        if ($rune === 'E') {
            return [$this->openRename(self::EDIT_CHANNEL, $channel->id, $channel->name), null];
        }

        return [$this, null];
    }

    /** @return array{self, ?\Closure} */
    private function guideAction(string $rune): array
    {
        if ($rune === 'g') {
            return [$this->working()->withAction(), Cmd::promise(fn (): PromiseInterface => $this->admin->refreshGuide()->then(
                static fn (int $count): Msg => new AdminLiveTvActionDoneMsg(self::programsImportedLine($count)),
                static fn (\Throwable $e): Msg => self::expiredOr(
                    $e,
                    new AdminLiveTvActionFailedMsg(ExceptionSentences::sentence($e, 'admin-live-tv-screen'))),
            ))];
        }
        $program = $this->selectedProgram();
        if ($program === null) {
            return [$this, null];
        }
        if ($rune === 'R') {
            return [$this->armCreate(LiveTvPendingCreate::RECORD, $program), null];
        }
        // Record-series is GATED on the program carrying a non-empty series id.
        if ($rune === 'S' && $program->seriesId !== null && $program->seriesId !== '') {
            return [$this->armCreate(LiveTvPendingCreate::SERIES, $program), null];
        }

        return [$this, null];
    }

    /**
     * Recordings are management-only here: `u` flips the upcoming/all view and
     * `x` arms a delete. There is no play arm — the console carries no
     * recording-playback surface (see the class SCOPE note).
     *
     * @return array{self, ?\Closure}
     */
    private function recordingAction(string $rune): array
    {
        if ($rune === 'u') {
            return $this->toggleUpcoming();
        }
        $recording = $this->selectedRecording();
        if ($recording === null) {
            return [$this, null];
        }
        if ($rune === 'x') {
            return [$this->arm($recording->recordingId, $recording->title), null];
        }

        return [$this, null];
    }

    /** @return array{self, ?\Closure} */
    private function ruleAction(string $rune): array
    {
        $rule = $this->selectedRule();
        if ($rule === null) {
            return [$this, null];
        }
        if ($rune === 'E') {
            return [$this->openRuleForm($rule), null];
        }
        if ($rune === 'x') {
            return [$this->arm($rule->ruleId, $rule->title), null];
        }

        return [$this, null];
    }

    /**
     * The confirmed arm: carry out the gate's action. The payload is the
     * screen's operand (a delete id, or the create VO); the label names it.
     *
     * [review phlix-console-admin-024] this replaced per-confirm handler
     * methods that re-implemented the y/n state machine screen by screen.
     *
     * @return array{self, ?\Closure}
     */
    private function fire(ConfirmGate $gate): array
    {
        return match ($gate->label) {
            'delete' => $this->fireDelete($gate),
            LiveTvPendingCreate::RECORD, LiveTvPendingCreate::SERIES => $this->fireCreate($gate),
            default => throw new \LogicException("AdminLiveTvScreen: no fire for gate label '{$gate->label}'."),
        };
    }

    /** @return array{self, ?\Closure} */
    private function fireDelete(ConfirmGate $gate): array
    {
        $id = $gate->payload;
        if (!is_string($id)) {
            throw new \LogicException('AdminLiveTvScreen: a delete gate must carry a string id payload.');
        }

        // [review phlix-console-admin-030] one bare 'Deleted' covered tuner,
        // recording, and series-rule removals; each section now names its
        // object (the delete promise resolves null, so this is the ride).
        $sentence = match ($this->section) {
            LiveTvSection::Tuners => Lang::t('admin.livetv.tuner_deleted'),
            LiveTvSection::Recordings => Lang::t('admin.livetv.recording_deleted'),
            default => Lang::t('admin.livetv.rule_deleted'),
        };

        return [$this->working()->withAction(), $this->actionCmd(fn (): PromiseInterface => $this->deletePromise($id), $sentence)];
    }

    /** @return PromiseInterface<null> */
    private function deletePromise(string $id): PromiseInterface
    {
        return match ($this->section) {
            LiveTvSection::Tuners => $this->admin->deleteTuner($id),
            LiveTvSection::Recordings => $this->admin->deleteRecording($id),
            default => $this->admin->deleteSeriesRule($id),
        };
    }

    /** @return array{self, ?\Closure} */
    private function fireCreate(ConfirmGate $gate): array
    {
        $pending = $gate->payload;
        if (!$pending instanceof LiveTvPendingCreate) {
            throw new \LogicException('AdminLiveTvScreen: a create gate must carry a LiveTvPendingCreate payload.');
        }

        return [$this->working()->withAction(), $this->actionCmd(fn (): PromiseInterface => $this->createPromise($pending), $pending->kind === LiveTvPendingCreate::SERIES ? Lang::t('admin.livetv.rule_created') : Lang::t('admin.livetv.recording_scheduled'))];
    }

    /**
     * The create promise for a confirmed R / S action — a one-off recording from
     * the program's channel/start/end/title/program_id, or a series rule from its
     * series_id + channel_id (the kind is only ever SERIES when the program carried
     * a non-empty series id, asserted by {@see guideAction()}).
     *
     * @return PromiseInterface<string>
     */
    private function createPromise(LiveTvPendingCreate $pending): PromiseInterface
    {
        $program = $pending->program;
        if ($pending->kind === LiveTvPendingCreate::SERIES) {
            return $this->admin->createSeriesRule($program->seriesId ?? '', $program->channelId, $program->title, null, null, null, null, null);
        }

        return $this->admin->createRecording($program->channelId, $program->startTime, $program->endTime, $program->title, $program->programId, null);
    }

    // ---- edit / rename forms (embedded sugar-forms) --------------------

    /**
     * Drive the embedded edit/rename form. sugar-forms' Form returns Cmd::quit()
     * on submit/abort; we intercept that — an abort cancels, a submit pushes only
     * the provided fields (rename → PUT {name}; rule-edit → PUT the changed fields).
     * sugar-forms gates submit on each field's validator, so a submitted form is
     * always valid: an invalid value keeps the form open with an inline error and
     * `isSubmitted()` stays false, so an invalid form never round-trips.
     *
     * @return array{self, ?\Closure}
     */
    private function updateEditForm(Msg $msg, LiveTvEditSession $edit): array
    {
        /** @var array{0: Form, 1: ?\Closure} $result sugar-forms' Form::update returns Model's loose `:array`; narrow it. */
        $result = $edit->form->update($msg);
        [$next, $cmd] = $result;

        if ($next->isAborted()) {
            return [$this->closeForm(), null];
        }
        if ($next->isSubmitted()) {
            return $this->submitEditForm($edit, $next);
        }

        return [$this->withEditForm($edit->withForm($next)), $cmd];
    }

    /**
     * Map a submitted edit form to its PUT command. sugar-forms gates submit on
     * each field's validator, so by the time we get here every field is valid: a
     * rename's name is non-blank, and each rule numeric is blank (→ kept) or a
     * non-negative int (→ sent). An invalid value never reaches this method — the
     * form stays open with an inline error instead.
     *
     * @return array{self, ?\Closure}
     */
    private function submitEditForm(LiveTvEditSession $edit, Form $form): array
    {
        $id = $edit->targetId;

        if ($edit->kind === self::EDIT_RULE) {
            return [$this->closeForm()->working()->withAction(), $this->actionCmd(fn (): PromiseInterface => $this->admin->updateSeriesRule(
                $id,
                self::nonBlank($form->getString('title')),
                self::optionalInt($form->getString('priority')),
                self::optionalInt($form->getString('pre_pad')),
                self::optionalInt($form->getString('post_pad')),
                self::optionalInt($form->getString('max')),
                self::optionalInt($form->getString('days')),
            ), Lang::t('admin.livetv.rule_updated'))];
        }

        $name = trim($form->getString('name'));

        return [$this->closeForm()->working()->withAction(), $this->actionCmd(fn (): PromiseInterface => $edit->kind === self::EDIT_TUNER
            ? $this->admin->renameTuner($id, $name)
            : $this->admin->renameChannel($id, $name), $edit->kind === self::EDIT_TUNER ? Lang::t('admin.livetv.tuner_renamed') : Lang::t('admin.livetv.channel_renamed'))];
    }

    private function buildRenameForm(string $name): Form
    {
        return Form::new(
            Input::new('name')
                ->withTitle(Lang::t('admin.livetv.label_name'))
                ->withValue($name)
                ->validation(static fn (string $v): bool => trim($v) !== '', Lang::t('admin.livetv.err_name')),
        );
    }

    private function buildRuleForm(SeriesRule $rule): Form
    {
        return self::ruleForm(
            $rule->title,
            (string) $rule->priority,
            '',
            '',
            $rule->maxRecordings === null ? '' : (string) $rule->maxRecordings,
            (string) $rule->daysAhead,
        );
    }

    private static function ruleForm(string $title, string $priority, string $prePad, string $postPad, string $max, string $days): Form
    {
        return Form::new(
            Input::new('title')
                ->withTitle(Lang::t('admin.livetv.label_title'))
                ->withValue($title),
            Input::new('priority')
                ->withTitle(Lang::t('admin.livetv.label_priority'))
                ->withValue($priority)
                ->validation(self::isNonNegativeInt(...), Lang::t('admin.livetv.err_int')),
            Input::new('pre_pad')
                ->withTitle(Lang::t('admin.livetv.label_pre_padding'))
                ->withValue($prePad)
                ->withPlaceholder(Lang::t('admin.livetv.placeholder_keep'))
                ->validation(self::isNonNegativeIntOrBlank(...), Lang::t('admin.livetv.err_int_or_blank')),
            Input::new('post_pad')
                ->withTitle(Lang::t('admin.livetv.label_post_padding'))
                ->withValue($postPad)
                ->withPlaceholder(Lang::t('admin.livetv.placeholder_keep'))
                ->validation(self::isNonNegativeIntOrBlank(...), Lang::t('admin.livetv.err_int_or_blank')),
            Input::new('max')
                ->withTitle(Lang::t('admin.livetv.label_max_recordings'))
                ->withValue($max)
                ->withPlaceholder(Lang::t('admin.livetv.placeholder_keep'))
                ->validation(self::isNonNegativeIntOrBlank(...), Lang::t('admin.livetv.err_int_or_blank')),
            Input::new('days')
                ->withTitle(Lang::t('admin.livetv.label_days_ahead'))
                ->withValue($days)
                ->validation(self::isNonNegativeInt(...), Lang::t('admin.livetv.err_int')),
        );
    }

    /** A value (trimmed) is a non-negative whole number. */
    private static function isNonNegativeInt(string $value): bool
    {
        return ctype_digit(trim($value));
    }

    /** A value is blank OR (trimmed) a non-negative whole number. */
    private static function isNonNegativeIntOrBlank(string $value): bool
    {
        return trim($value) === '' || ctype_digit(trim($value));
    }

    /** A trimmed string, or null when blank (an unchanged title is omitted). */
    private static function nonBlank(string $value): ?string
    {
        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }

    /**
     * A form field as a non-negative int, or null when blank/non-digit (omitted).
     * Trims first so a stray-space number (" 5 ") — which passes the trim-based
     * submit guard — is accepted and sent rather than silently dropped.
     */
    private static function optionalInt(string $value): ?int
    {
        $trimmed = trim($value);

        return ctype_digit($trimmed) ? (int) $trimmed : null;
    }

    // ---- action results ------------------------------------------------

    /** @return array{self, ?\Closure} */
    private function onActionDone(AdminLiveTvActionDoneMsg $msg): array
    {
        // Drop the active section's cache and refetch so the change shows.
        $next = $this->actionLanded();
        $next->clearSection($this->section);

        return [$next, Cmd::batch(Cmd::send(ShowToastMsg::success($msg->message)), $next->fetchCmd($this->section))];
    }

    /** @return array{self, ?\Closure} */
    private function refresh(): array
    {
        $next = $this->idle();
        $next->clearSection($this->section);
        $next->loading[$this->section->value] = true;

        return [$next, $next->fetchCmd($this->section)];
    }

    // ---- section switching --------------------------------------------

    /** @return array{self, ?\Closure} */
    private function cycleSection(int $delta): array
    {
        $cases = LiveTvSection::cases();
        $count = count($cases);
        $index = (int) array_search($this->section, $cases, true);
        $target = $cases[(($index + $delta) % $count + $count) % $count];

        $next = clone $this;
        $next->section = $target;
        $next->pending = null;

        // Lazy-fetch the section the first time it is shown.
        if (!$next->isLoaded($target) && !($next->loading[$target->value] ?? false)) {
            $next->loading[$target->value] = true;

            return [$next, $next->fetchCmd($target)];
        }

        return [$next, null];
    }

    // ---- clone-mutate copies -------------------------------------------

    /**
     * Clone with one section's loading/error/busy state cleared and its selection
     * clamped to $count rows. The caller assigns the precisely-typed cache field on
     * the returned clone (keeping each field's element type intact).
     */
    private function loadedInto(LiveTvSection $section, int $count): self
    {
        $next = clone $this;
        unset($next->loading[$section->value], $next->errors[$section->value]);
        $next->busy = false;
        $next->pending = null;
        $next->edit = null;
        $next->selected[$section->value] = $count === 0 ? 0 : min($next->selected[$section->value] ?? 0, $count - 1);

        return $next;
    }

    private function withError(LiveTvSection $section, string $error): self
    {
        $next = clone $this;
        $next->errors[$section->value] = $error;
        unset($next->loading[$section->value]);
        $next->busy = false;
        $next->pending = null;
        $next->edit = null;

        return $next;
    }

    /** Enter the busy (in-flight) state, clearing any armed confirm / open form. */
    private function working(): self
    {
        $next = clone $this;
        $next->busy = true;
        $next->pending = null;
        $next->edit = null;

        return $next;
    }

    /** Leave the busy state (after a failed action) without touching the list. */
    private function idle(): self
    {
        $next = clone $this;
        $next->busy = false;
        $next->pending = null;
        $next->edit = null;

        return $next;
    }

    private function arm(string $id, string $label): self
    {
        // Per-section verb+object+consequence [review phlix-console-admin-020]:
        // the same sentence used to cover a tuner, a recording and a rule.
        $question = match ($this->section) {
            LiveTvSection::Tuners => Lang::t('admin.livetv.confirm_delete_tuner', ['name' => $label]),
            LiveTvSection::Recordings => Lang::t('admin.livetv.confirm_delete_recording', ['name' => $label]),
            default => Lang::t('admin.livetv.confirm_delete_rule', ['name' => $label]),
        };

        $next = clone $this;
        $next->pending = ConfirmGate::yesNo('delete', $question, $id);

        return $next;
    }

    private function armCreate(string $kind, GuideProgram $program): self
    {
        $title = $program->title === '' ? Lang::t('livetv.pending_this_program') : $program->title;
        $question = $kind === LiveTvPendingCreate::SERIES
            ? Lang::t('admin.livetv.confirm_record_series', ['name' => $title])
            : Lang::t('admin.livetv.confirm_record', ['name' => $title]);

        $next = clone $this;
        $next->pending = ConfirmGate::yesNo($kind, $question, new LiveTvPendingCreate($kind, $program));

        return $next;
    }

    private function openRename(string $kind, string $id, string $name): self
    {
        return $this->withEditForm(new LiveTvEditSession($kind, $id, $this->buildRenameForm($name)));
    }

    private function openRuleForm(SeriesRule $rule): self
    {
        return $this->withEditForm(new LiveTvEditSession(self::EDIT_RULE, $rule->ruleId, $this->buildRuleForm($rule)));
    }

    private function withEditForm(LiveTvEditSession $edit): self
    {
        $next = clone $this;
        $next->edit = $edit;
        $next->pending = null;

        return $next;
    }

    private function closeForm(): self
    {
        $next = clone $this;
        $next->edit = null;

        return $next;
    }

    /** @return array{self, ?\Closure} */
    private function toggleUpcoming(): array
    {
        $next = $this->idle();
        $next->upcomingOnly = !$this->upcomingOnly;
        $next->recordings = null;
        $next->selected[LiveTvSection::Recordings->value] = 0;
        $next->loading[LiveTvSection::Recordings->value] = true;

        return [$next, $next->fetchCmd(LiveTvSection::Recordings)];
    }

    private function moveSelection(int $delta): self
    {
        $count = $this->activeCount();
        if ($count === 0) {
            return $this;
        }
        $current = $this->selected[$this->section->value] ?? 0;
        $selected = max(0, min($count - 1, $current + $delta));
        if ($selected === $current) {
            return $this;
        }
        $next = clone $this;
        $next->selected[$this->section->value] = $selected;

        return $next;
    }

    // ---- per-section cache plumbing ------------------------------------

    private function clearSection(LiveTvSection $section): void
    {
        match ($section) {
            LiveTvSection::Tuners => $this->tuners = null,
            LiveTvSection::Channels => $this->channels = null,
            LiveTvSection::Guide => $this->programs = null,
            LiveTvSection::Recordings => $this->recordings = null,
            LiveTvSection::Rules => $this->rules = null,
        };
    }

    private function isLoaded(LiveTvSection $section): bool
    {
        return match ($section) {
            LiveTvSection::Tuners => $this->tuners !== null,
            LiveTvSection::Channels => $this->channels !== null,
            LiveTvSection::Guide => $this->programs !== null,
            LiveTvSection::Recordings => $this->recordings !== null,
            LiveTvSection::Rules => $this->rules !== null,
        };
    }

    private function activeCount(): int
    {
        return match ($this->section) {
            LiveTvSection::Tuners => count($this->tuners ?? []),
            LiveTvSection::Channels => count($this->channels ?? []),
            LiveTvSection::Guide => count($this->programs ?? []),
            LiveTvSection::Recordings => count($this->recordings ?? []),
            LiveTvSection::Rules => count($this->rules ?? []),
        };
    }

    // ---- selected-row accessors ----------------------------------------

    private function selectedTuner(): ?Tuner
    {
        return ($this->tuners ?? [])[$this->selected[LiveTvSection::Tuners->value] ?? 0] ?? null;
    }

    private function selectedChannel(): ?Channel
    {
        return ($this->channels ?? [])[$this->selected[LiveTvSection::Channels->value] ?? 0] ?? null;
    }

    private function selectedProgram(): ?GuideProgram
    {
        return ($this->programs ?? [])[$this->selected[LiveTvSection::Guide->value] ?? 0] ?? null;
    }

    private function selectedRecording(): ?Recording
    {
        return ($this->recordings ?? [])[$this->selected[LiveTvSection::Recordings->value] ?? 0] ?? null;
    }

    private function selectedRule(): ?SeriesRule
    {
        return ($this->rules ?? [])[$this->selected[LiveTvSection::Rules->value] ?? 0] ?? null;
    }

    // ---- rendering -----------------------------------------------------

    private function body(): string
    {
        return "\n" . $this->tabBar() . "\n\n" . $this->sectionBody() . "\n\n" . $this->statusLine();
    }

    /** The section tab bar with the active section accented. */
    private function tabBar(): string
    {
        $parts = [];
        foreach (LiveTvSection::cases() as $case) {
            $label = $case->label();
            $parts[] = $case === $this->section ? "[ {$label} ]" : "  {$label}  ";
        }

        return '  ' . implode('', $parts);
    }

    private function sectionBody(): string
    {
        if (($this->loading[$this->section->value] ?? false) || (!$this->isLoaded($this->section) && !isset($this->errors[$this->section->value]))) {
            return '  ' . Lang::t('admin.livetv.loading');
        }
        if (isset($this->errors[$this->section->value])) {
            return '  ' . Chrome::errorLine($this->errors[$this->section->value], $this->cols, $this->theme()) . "\n\n  " . Lang::t('admin.chrome.retry_hint');
        }

        return match ($this->section) {
            LiveTvSection::Tuners => $this->tunersTable(),
            LiveTvSection::Channels => $this->channelsTable(),
            LiveTvSection::Guide => $this->guideTable(),
            LiveTvSection::Recordings => $this->recordingsTable(),
            LiveTvSection::Rules => $this->rulesTable(),
        };
    }

    private function tunersTable(): string
    {
        $tuners = $this->tuners ?? [];
        if ($tuners === []) {
            return '  ' . Lang::t('admin.livetv.empty_tuners');
        }
        $rows = [];
        foreach ($tuners as $tuner) {
            $rows[] = [$tuner->name, $tuner->type, $tuner->status === '' ? '—' : $tuner->status, $tuner->enabled ? '✓' : '–'];
        }

        return Table::render([
            ['title' => Lang::t('admin.livetv.label_name'), 'width' => 0],
            ['title' => Lang::t('admin.livetv.col_type'), 'width' => 14],
            ['title' => Lang::t('admin.livetv.col_status'), 'width' => 14],
            ['title' => Lang::t('admin.livetv.col_enabled'), 'width' => 8, 'align' => 'right'],
        ], $rows, $this->selected[LiveTvSection::Tuners->value] ?? 0, $this->cols - 4, $this->viewportRows());
    }

    private function channelsTable(): string
    {
        $channels = $this->channels ?? [];
        if ($channels === []) {
            return '  ' . Lang::t('admin.livetv.empty_channels');
        }
        $rows = [];
        foreach ($channels as $channel) {
            $rows[] = [(string) $channel->number, $channel->name, $channel->callsign ?? '—', $channel->enabled ? '✓' : '–'];
        }

        return Table::render([
            ['title' => Lang::t('admin.livetv.col_number'), 'width' => 8],
            ['title' => Lang::t('admin.livetv.label_name'), 'width' => 0],
            ['title' => Lang::t('admin.livetv.col_callsign'), 'width' => 14],
            ['title' => Lang::t('admin.livetv.col_enabled'), 'width' => 8, 'align' => 'right'],
        ], $rows, $this->selected[LiveTvSection::Channels->value] ?? 0, $this->cols - 4, $this->viewportRows());
    }

    private function guideTable(): string
    {
        $programs = $this->programs ?? [];
        if ($programs === []) {
            return '  ' . Lang::t('admin.livetv.empty_guide');
        }
        $rows = [];
        foreach ($programs as $program) {
            $rows[] = [date('H:i', $program->startTime), $this->shortId($program->channelId), $program->title];
        }

        return Table::render([
            ['title' => Lang::t('admin.livetv.col_time'), 'width' => 8],
            ['title' => Lang::t('admin.livetv.col_channel'), 'width' => 12],
            ['title' => Lang::t('admin.livetv.label_title'), 'width' => 0],
        ], $rows, $this->selected[LiveTvSection::Guide->value] ?? 0, $this->cols - 4, $this->viewportRows());
    }

    private function recordingsTable(): string
    {
        $recordings = $this->recordings ?? [];
        if ($recordings === []) {
            return $this->upcomingOnly ? '  ' . Lang::t('admin.livetv.empty_upcoming') : '  ' . Lang::t('admin.livetv.empty_recordings');
        }
        $rows = [];
        foreach ($recordings as $recording) {
            $rows[] = [
                $recording->title,
                $recording->statusLabel(),
                date('m/d H:i', $recording->startTime),
                $recording->storageSize === null ? '—' : self::humanBytes($recording->storageSize),
            ];
        }

        return Table::render([
            ['title' => Lang::t('admin.livetv.label_title'), 'width' => 0],
            ['title' => Lang::t('admin.livetv.col_status'), 'width' => 12],
            ['title' => Lang::t('admin.livetv.col_start'), 'width' => 14],
            ['title' => Lang::t('admin.livetv.col_size'), 'width' => 10, 'align' => 'right'],
        ], $rows, $this->selected[LiveTvSection::Recordings->value] ?? 0, $this->cols - 4, $this->viewportRows());
    }

    private function rulesTable(): string
    {
        $rules = $this->rules ?? [];
        if ($rules === []) {
            return '  ' . Lang::t('admin.livetv.empty_rules');
        }
        $rows = [];
        foreach ($rules as $rule) {
            $rows[] = [$rule->title, (string) $rule->priority, $rule->isActive ? '✓' : '–'];
        }

        return Table::render([
            ['title' => Lang::t('admin.livetv.label_title'), 'width' => 0],
            ['title' => Lang::t('admin.livetv.label_priority'), 'width' => 10, 'align' => 'right'],
            ['title' => Lang::t('admin.livetv.col_active'), 'width' => 8, 'align' => 'right'],
        ], $rows, $this->selected[LiveTvSection::Rules->value] ?? 0, $this->cols - 4, $this->viewportRows());
    }

    /**
     * The status line under the section: the armed delete confirm when one is
     * pending, the busy note while in flight, else the per-section action hint
     * plus the deferred-create note.
     */
    private function statusLine(): string
    {
        if ($this->pending !== null) {
            return '  ' . $this->pending->prompt();
        }
        if ($this->busy || $this->actionBusy) {
            return '  ' . Lang::t('admin.chrome.working');
        }

        $hint = self::SECTION_HINTS[$this->section->value];
        // In the Guide, note when the selected program is not a series (S disabled).
        if ($this->section === LiveTvSection::Guide) {
            $program = $this->selectedProgram();
            if ($program !== null && ($program->seriesId === null || $program->seriesId === '')) {
                return "  {$hint}\n  " . Lang::t('admin.livetv.note_not_series');
            }
        }

        return "  {$hint}";
    }

    /** The form-screen title suffix for the open edit/rename form. */
    private static function editTitle(string $kind): string
    {
        return match ($kind) {
            self::EDIT_TUNER => Lang::t('admin.livetv.rename_tuner'),
            self::EDIT_CHANNEL => Lang::t('admin.livetv.rename_channel'),
            default => Lang::t('admin.livetv.edit_rule'),
        };
    }

    private static function formBody(LiveTvEditSession $edit): string
    {
        $intro = $edit->kind === self::EDIT_RULE
            ? Lang::t('admin.livetv.form_intro_rule')
            : Lang::t('admin.livetv.form_intro_rename');

        return $intro . "\n" . $edit->form->view();
    }

    private function shortId(string $id): string
    {
        return Truncate::withEllipsis($id, 12);
    }

    private function viewportRows(): int
    {
        // The frame body holds the tab bar (blank + bar + blank = 3), the table
        // (header + rule = 2), then a blank + the two-line status. Window the data
        // rows to the body height less those chrome rows.
        return max(1, Chrome::bodyHeight($this->rows) - 8);
    }

    /** The number of data rows in the active section's table (0 while loading). */
    private function currentSectionRows(): int
    {
        return match ($this->section) {
            LiveTvSection::Tuners => count($this->tuners ?? []),
            LiveTvSection::Channels => count($this->channels ?? []),
            LiveTvSection::Guide => count($this->programs ?? []),
            LiveTvSection::Recordings => count($this->recordings ?? []),
            LiveTvSection::Rules => count($this->rules ?? []),
        };
    }

    /**
     * Humanize a byte count to a binary KiB/MiB/GiB string (mirrors the
     * Backup/Dashboard helper — a small local copy avoids a cross-screen dependency).
     */
    private static function humanBytes(int $bytes): string
    {
        if ($bytes <= 0) {
            return '0 B';
        }

        $units = ['B', 'KiB', 'MiB', 'GiB', 'TiB', 'PiB'];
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

    // ---- breadcrumb ----------------------------------------------------

    public function crumbLabel(): string
    {
        return Lang::t('adminmenu.live_tv');
    }

    public function withCrumbs(array $trail): static
    {
        $next = clone $this;
        $next->crumbs = $trail;

        return $next;
    }

    // ---- accessors (for tests) ----------------------------------------

    public function activeSection(): LiveTvSection
    {
        return $this->section;
    }

    /** @return list<Tuner>|null */
    public function tunerList(): ?array
    {
        return $this->tuners;
    }

    /** @return list<Channel>|null */
    public function channelList(): ?array
    {
        return $this->channels;
    }

    /** @return list<GuideProgram>|null */
    public function guideList(): ?array
    {
        return $this->programs;
    }

    /** @return list<Recording>|null */
    public function recordingList(): ?array
    {
        return $this->recordings;
    }

    /** @return list<SeriesRule>|null */
    public function ruleList(): ?array
    {
        return $this->rules;
    }

    public function isSectionLoaded(LiveTvSection $section): bool
    {
        return $this->isLoaded($section);
    }

    public function sectionError(LiveTvSection $section): ?string
    {
        return $this->errors[$section->value] ?? null;
    }

    public function selectedIndex(): int
    {
        return $this->selected[$this->section->value] ?? 0;
    }

    public function isBusy(): bool
    {
        return $this->busy;
    }

    public function pendingDeleteId(): ?string
    {
        $gate = $this->pending;

        return $gate !== null && $gate->label === 'delete' && is_string($gate->payload) ? $gate->payload : null;
    }

    public function pendingCreate(): ?LiveTvPendingCreate
    {
        $gate = $this->pending;

        return $gate !== null && $gate->payload instanceof LiveTvPendingCreate ? $gate->payload : null;
    }

    public function isEditing(): bool
    {
        return $this->edit !== null;
    }

    public function editKind(): ?string
    {
        return $this->edit?->kind;
    }

    public function isUpcomingOnly(): bool
    {
        return $this->upcomingOnly;
    }
}
