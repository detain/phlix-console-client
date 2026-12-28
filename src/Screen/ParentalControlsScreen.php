<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Screen;

use Phlix\Console\Api\Admin\AdminParentalClient;
use Phlix\Console\Api\Dto\Admin\Parental\AccessSchedule;
use Phlix\Console\Api\Dto\Admin\Parental\ProfileStreamLimit;
use Phlix\Console\Api\Dto\Admin\Parental\ProfileTag;
use Phlix\Console\I18n\ExceptionSentences;
use Phlix\Console\I18n\Lang;
use Phlix\Console\Msg\NavigateBackMsg;
use Phlix\Console\Msg\ParentalActionDoneMsg;
use Phlix\Console\Msg\ParentalSchedulesLoadedMsg;
use Phlix\Console\Msg\ParentalStreamLimitsLoadedMsg;
use Phlix\Console\Msg\ParentalTagsLoadedMsg;
use Phlix\Console\Msg\ShowToastMsg;
use Phlix\Console\Ui\Chrome;
use Phlix\Console\Ui\ConfirmGate;
use Phlix\Console\Ui\Skeleton;
use Phlix\Console\Ui\Table;
use React\Promise\PromiseInterface;
use SugarCraft\Core\Cmd;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Core\SubscriptionCapable;
use SugarCraft\Forms\Field\Input;
use SugarCraft\Forms\Field\Select;
use SugarCraft\Forms\Form;

/**
 * The admin parental controls surface for ONE profile, pushed from the
 * AdminUserProfilesScreen (`C` on a selected profile): a screen with THREE
 * tabbed sections — Schedules · Tags · Stream Limits — driven by per-section
 * actions and arrow-key navigation.
 *
 * Arrow keys (←/→) or Tab/Shift-Tab cycle the active section. Each section
 * carries its own loading/error state and is fetched lazily on first view.
 *
 * Schedules section:
 *   `c` opens a create form (name + start/end time + day picker + active toggle).
 *   `E` opens a pre-filled edit form for the selected schedule.
 *   `x` arms an inline (y/n) delete confirm.
 *
 * Tags section:
 *   `c` opens a create form (tag name + type select: blocked/allowed).
 *   `x` arms an inline (y/n) delete confirm for the selected tag.
 *
 * Stream Limits section:
 *   Displays current limits and `u` opens an update form (max concurrent streams +
 *   optional max total bandwidth).
 *
 * `r` refreshes the active section. `Esc` / `q` → NavigateBack.
 *
 * Every form intercepts sugar-forms' own quit (abort → cancel / submit →
 * validate then act) so it never exits the app. On success the server
 * message is toasted and the list refetched; on failure the server
 * `error` is toasted and the list is left unchanged; an auth failure
 * surfaces a session expiry.
 */
final class ParentalControlsScreen implements Breadcrumbed, Themed, HostsTextInput, Loadable, Shimmering
{
    use SubscriptionCapable;
    use ThemedScreen;
    use ShimmeringScreen;
    use ResizesTo;
    use TranslatesAuthErrors;
    use HostsConfirmGate;

    /** Confirmable actions that arm an inline (y/n) prompt before firing. */
    private const ACTION_DELETE_SCHEDULE = 'delete-schedule';
    private const ACTION_DELETE_TAG = 'delete-tag';

    /** The three parental control sections. */
    private const SECTIONS = ['schedules', 'tags', 'streamLimits'];

    /** @var list<AccessSchedule>|null null = not yet fetched. */
    private ?array $schedules = null;
    /** @var list<ProfileTag>|null */
    private ?array $tags = null;
    /** @var ProfileStreamLimit|null */
    private ?ProfileStreamLimit $streamLimits = null;

    private string $section = 'schedules';
    private bool $schedulesLoaded = false;
    private bool $tagsLoaded = false;
    private bool $streamLimitsLoaded = false;

    /** @var array<string, string> per-section fetch error. */
    private array $errors = [];
    /** @var array<string, int> per-section selection index. */
    private array $selected = [];

    /** A fetch / action is in flight (mutating input is ignored while busy). */
    private bool $busy = false;

    /** The embedded create/edit form while open, else null. */
    private ?Form $form = null;

    /** The item being edited (null while creating or with no form open). */
    private AccessSchedule|ProfileTag|null $editing = null;

    /** A client-side validation note shown above an open form, or null. */
    private ?string $formError = null;

    /** @var list<string> */
    private array $crumbs = [];

    public function __construct(
        private readonly AdminParentalClient $admin,
        private readonly string $profileId,
        private readonly string $profileName,
        private int $cols = 80,
        private int $rows = 24,
    ) {
    }

    public function init(): \Closure
    {
        return $this->fetchCmd($this->section);
    }

    // ---- fetch ---------------------------------------------------------

    /** Build the fetch command for one section, mapped to a toast on failure. */
    private function fetchCmd(string $section): \Closure
    {
        $loadFailed = Lang::t('parental.load_failed');
        $admin = $this->admin;
        $profileId = $this->profileId;

        $doFetch = static function () use ($section, $loadFailed, $admin, $profileId): PromiseInterface {
            $promise = match ($section) {
                'schedules' => $admin->profileSchedules($profileId)->then(
                    static fn (array $rows): Msg => new ParentalSchedulesLoadedMsg($rows),
                ),
                'tags' => $admin->profileTags($profileId)->then(
                    static fn (array $rows): Msg => new ParentalTagsLoadedMsg($rows),
                ),
                'streamLimits' => $admin->profileStreamLimits($profileId)->then(
                    static fn (ProfileStreamLimit $limit): Msg => new ParentalStreamLimitsLoadedMsg($limit),
                ),
                default => throw new \InvalidArgumentException("Unknown section: {$section}"),
            };

            return $promise->then(
                static fn (Msg $msg): Msg => $msg,
                static function (\Throwable $e) use ($loadFailed): Msg {
                    if (self::isSessionExpired($e)) {
                        return self::sessionExpired();
                    }
                    $msg = ExceptionSentences::sentence($e, 'parental controls load', $loadFailed);

                    return ShowToastMsg::error($msg);
                },
            );
        };

        return Cmd::promise($doFetch);
    }

    /**
     * Map an action promise to the shared done/failed flow.
     *
     * @param PromiseInterface<mixed> $promise
     * @return array{self, ?\Closure}
     */
    private function actionCmd(PromiseInterface $promise, string $fallback): array
    {
        return [$this, Cmd::promise(static fn (): PromiseInterface => $promise->then(
            static fn (mixed $message): Msg => new ParentalActionDoneMsg(is_string($message) ? ($message === '' ? $fallback : $message) : $fallback),
            static fn (\Throwable $e): Msg => self::expiredOr(
                $e,
                ShowToastMsg::error(ExceptionSentences::sentence($e, 'parental controls action', Lang::t('parental.update_failed')))
            ),
        ))];
    }

    // ---- update --------------------------------------------------------

    /** @return array{self, ?\Closure} */
    public function update(Msg $msg): array
    {
        if ($msg instanceof WindowSizeMsg) {
            return [$this->resizedTo($msg->cols, $msg->rows), null];
        }
        if ($this->form !== null) {
            return $this->updateForm($msg, $this->form);
        }
        if ($msg instanceof KeyMsg) {
            return $this->handleKey($msg);
        }
        if ($msg instanceof ParentalSchedulesLoadedMsg) {
            return [$this->withSchedules($msg->schedules), null];
        }
        if ($msg instanceof ParentalTagsLoadedMsg) {
            return [$this->withTags($msg->tags), null];
        }
        if ($msg instanceof ParentalStreamLimitsLoadedMsg) {
            return [$this->withStreamLimits($msg->limit), null];
        }
        if ($msg instanceof ParentalActionDoneMsg) {
            return $this->onActionDone($msg);
        }
        if ($msg instanceof ShowToastMsg) {
            return [$this, Cmd::send($msg)];
        }

        return [$this, null];
    }

    /**
     * [review console__a11y, CU-007] While the embedded form focuses a text
     * field, printable keys belong to the field: the App's global `/`/`:` gate
     * asks this through {@see HostsTextInput} instead of hijacking them.
     */
    public function isEditingText(): bool
    {
        return $this->form?->focusedField() instanceof Input;
    }

    public function view(): string
    {
        if ($this->form !== null) {
            $title = $this->section === 'streamLimits'
                ? Lang::t('parental.crumb_edit', ['section' => $this->sectionLabel('streamLimits')])
                : ($this->editing !== null
                    ? Lang::t('parental.crumb_edit', ['section' => $this->sectionLabel($this->section)])
                    : Lang::t('parental.crumb_create', ['section' => $this->sectionLabel($this->section)]));

            return Chrome::frame($title, $this->formBody($this->form), Lang::t('parental.form_hint'), $this->cols, $this->rows, $this->crumbs, $this->theme());
        }

        return Chrome::frame(
            Lang::t('parental.crumb_main', ['profile' => $this->profileName]),
            $this->body(),
            Lang::t('parental.hint'),
            $this->cols,
            $this->rows,
            $this->crumbs,
            $this->theme(),
        );
    }

    /**
     * [phlix-console-client__screens::S-screens-063] Loadable parity: true
     * exactly while the VISIBLE section renders its skeleton body — the one
     * loading state the App's shimmer ticker keys off. A section that failed
     * is not loading (its body is the error panel, the LoadState law), and a
     * form or an idle section never ticks.
     */
    public function isLoading(): bool
    {
        if ($this->form !== null) {
            return false;
        }

        return match ($this->section) {
            'schedules' => !$this->schedulesLoaded && !isset($this->errors['schedules']),
            'tags' => !$this->tagsLoaded && !isset($this->errors['tags']),
            'streamLimits' => !$this->streamLimitsLoaded && !isset($this->errors['streamLimits']),
            default => false,
        };
    }

    // ---- input ---------------------------------------------------------

    /** @return array{self, ?\Closure} */
    private function handleKey(KeyMsg $msg): array
    {
        // An armed confirm captures y/n/Esc before anything else.
        if ($this->pending !== null) {
            $handled = $this->pending->handleKey(
                $msg,
                onFire: fn (ConfirmGate $gate): array => $this->fireGate($gate),
                onCancel: fn (): array => [$this->cancelPending(), null],
                onTyped: static fn (): never => throw new \LogicException('ParentalControlsScreen: a y/n gate never types'),
            );

            return $handled ?? [$this, null];
        }

        if ($msg->type === KeyType::Escape || ($msg->type === KeyType::Char && $msg->rune === 'q')) {
            return [$this, Cmd::send(new NavigateBackMsg())];
        }
        if ($msg->type === KeyType::Left || ($msg->type === KeyType::Char && $msg->rune === "\t" && !$msg->shift && $this->form === null)) {
            [$next, $cmd] = $this->moveSection(-1);
            if ($cmd !== null) {
                $cmd();
            }

            return [$next, null];
        }
        if ($msg->type === KeyType::Right || ($msg->type === KeyType::Char && $msg->rune === "\t" && $msg->shift && $this->form === null)) {
            [$next, $cmd] = $this->moveSection(1);
            if ($cmd !== null) {
                $cmd();
            }

            return [$next, null];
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

        if ($this->busy) {
            return [$this, null];
        }

        if ($rune === 'c') {
            return [$this->openCreate(), null];
        }

        if ($rune === 'u' && $this->section === 'streamLimits') {
            return [$this->openStreamLimitsEdit(), null];
        }

        // Edit only works for schedules (E key)
        if ($rune === 'E' && $this->section === 'schedules') {
            $item = $this->selectedItem();

            return $item instanceof AccessSchedule
                ? [$this->openEdit($item), null]
                : [$this, null];
        }

        // Delete works for schedules and tags
        if ($rune === 'x') {
            $item = $this->selectedItem();

            return match ($this->section) {
                'schedules' => $item instanceof AccessSchedule
                    ? [$this->arm(self::ACTION_DELETE_SCHEDULE, $item->id), null]
                    : [$this, null],
                'tags' => $item instanceof ProfileTag
                    ? [$this->arm(self::ACTION_DELETE_TAG, $item->id), null]
                    : [$this, null],
                default => [$this, null],
            };
        }

        return [$this, null];
    }

    /**
     * Answer to the armed delete confirm: `y` issues the stored mutation with
     * the id captured at arm time, `n`/Esc dismisses without a request.
     *
     * @return array{self, ?\Closure}
     */
    private function fireGate(ConfirmGate $gate): array
    {
        $id = $gate->payload;
        if (!is_int($id)) {
            throw new \LogicException('ParentalControlsScreen: a delete gate must carry an int id payload.');
        }

        return match ($gate->label) {
            self::ACTION_DELETE_SCHEDULE => [$this->working(), $this->actionCmd(
                $this->admin->deleteProfileSchedule($this->profileId, $id),
                Lang::t('parental.toast_schedule_deleted'),
            )[1]],
            self::ACTION_DELETE_TAG => [$this->working(), $this->actionCmd(
                $this->admin->deleteProfileTag($this->profileId, $id),
                Lang::t('parental.toast_tag_removed'),
            )[1]],
            default => throw new \LogicException("ParentalControlsScreen: no gate for action '{$gate->label}'"),
        };
    }

    // ---- form ----------------------------------------------------------

    /**
     * Drive the embedded create / edit form.
     *
     * @return array{self, ?\Closure}
     */
    private function updateForm(Msg $msg, Form $form): array
    {
        /** @var array{0: Form, 1: ?\Closure} $result */
        $result = $form->update($msg);
        [$next, $cmd] = $result;

        if ($next->isAborted()) {
            return [$this->closeForm(), null];
        }
        if ($next->isSubmitted()) {
            return match ($this->section) {
                'schedules' => $this->editing instanceof AccessSchedule
                    ? $this->submitScheduleEdit($next, $this->editing)
                    : $this->submitScheduleCreate($next),
                'tags' => $this->submitTagCreate($next),
                'streamLimits' => $this->submitStreamLimitsUpdate($next),
                default => [$this, null],
            };
        }

        return [$this->withForm($next, $this->editing), $cmd];
    }

    /** @return array{self, ?\Closure} */
    private function submitScheduleCreate(Form $form): array
    {
        $name = trim($form->getString('name'));
        $startTime = trim($form->getString('startTime'));
        $endTime = trim($form->getString('endTime'));
        $daysRaw = $form->getString('daysOfWeek');
        [$days, $unknownDays] = self::parseDaysFromForm($form);
        $isActive = $form->getBool('isActive');

        $error = self::validateSchedule($name, $startTime, $endTime, $days, $unknownDays);
        if ($error !== null) {
            return [$this->reopenCreate($name, $startTime, $endTime, $daysRaw, $isActive, $error), null];
        }

        return [$this->closeForm()->working(), $this->actionCmd(
            $this->admin->createProfileSchedule($this->profileId, $name, $startTime, $endTime, $days, $isActive),
            Lang::t('parental.toast_schedule_created'),
        )[1]];
    }

    /** @return array{self, ?\Closure} */
    private function submitScheduleEdit(Form $form, AccessSchedule $original): array
    {
        $name = trim($form->getString('name'));
        $startTime = trim($form->getString('startTime'));
        $endTime = trim($form->getString('endTime'));
        $daysRaw = $form->getString('daysOfWeek');
        [$days, $unknownDays] = self::parseDaysFromForm($form);
        $isActive = $form->getBool('isActive');

        $error = self::validateSchedule($name, $startTime, $endTime, $days, $unknownDays);
        if ($error !== null) {
            return [$this->reopenEdit($original, $name, $startTime, $endTime, $daysRaw, $isActive, $error), null];
        }

        // The server has no PUT for a schedule, so an edit creates the replacement first
        // and only deletes the original once the new row exists: a failed create leaves the
        // original schedule untouched. A delete that fails after the create succeeded is
        // disclosed in the toast - the refetch then shows both rows for the user to prune.
        $admin = $this->admin;
        $profileId = $this->profileId;
        $promise = $admin->createProfileSchedule($profileId, $name, $startTime, $endTime, $days, $isActive)
            ->then(
                static fn (): PromiseInterface => $admin->deleteProfileSchedule($profileId, $original->id)
                    ->then(
                        static fn (): ?string => null,
                        static function (\Throwable $e): string {
                            error_log('parental schedule delete-after-create failed: ' . $e->getMessage());

                            return Lang::t('parental.toast_saved_delete_failed', [
                                'ok' => Lang::t('parental.toast_saved_delete_failed_ok'),
                                'failed' => Lang::t('parental.toast_saved_delete_failed_failed'),
                            ]);
                        },
                    ),
            );

        return [$this->closeForm()->working(), $this->actionCmd($promise, Lang::t('parental.toast_schedule_updated'))[1]];
    }

    /** @return array{self, ?\Closure} */
    private function submitTagCreate(Form $form): array
    {
        $tag = trim($form->getString('tag'));
        $tagType = $form->getString('tagType');

        // [S-screens-058 r1 cure] this gate mirrors the LIVE SERVER contract, not
        // a display budget: ProfileTagController::createForProfile answers
        // strlen($tag) > 100 with a 400 (phlix-server/src/Server/Http/Controllers/
        // ProfileTagController.php:151), so the client must bill BYTES too — the
        // cell budget the r1 landing tried here let a 60-rune 'é' tag (120 bytes,
        // 60 cells) through to that 400, turning the inline parental.err_tag_length
        // error into a raw API failure. DisplayCells belongs to display sites only.
        if ($tag === '' || strlen($tag) > 100) {
            return [$this->reopenTagCreate($tag, $tagType, Lang::t('parental.err_tag_length')), null];
        }
        if ($tagType !== ProfileTag::TYPE_BLOCKED && $tagType !== ProfileTag::TYPE_ALLOWED) {
            return [$this->reopenTagCreate($tag, $tagType, Lang::t('parental.err_tag_type')), null];
        }

        return [$this->closeForm()->working(), $this->actionCmd(
            $this->admin->addProfileTag($this->profileId, $tag, $tagType),
            Lang::t('parental.toast_tag_added'),
        )[1]];
    }

    /** @return array{self, ?\Closure} */
    private function submitStreamLimitsUpdate(Form $form): array
    {
        $maxStreams = $form->getInt('maxConcurrentStreams');

        if ($maxStreams < 1) {
            $fresh = self::buildStreamLimitsForm($this->streamLimits);

            return [$this->withForm($fresh, null), Cmd::batch(
                Cmd::send(ShowToastMsg::error(Lang::t('parental.err_min_streams'))),
                $fresh->init(),
            )];
        }

        $maxBandwidth = null;
        $bwRaw = $form->getString('maxTotalBandwidthKbps');
        if ($bwRaw !== '' && is_numeric($bwRaw)) {
            $maxBandwidth = (int) $bwRaw;
            if ($maxBandwidth < 1) {
                $maxBandwidth = null;
            }
        }

        return [$this->closeForm()->working(), $this->actionCmd(
            $this->admin->updateProfileStreamLimits($this->profileId, $maxStreams, $maxBandwidth),
            Lang::t('parental.toast_limits_updated'),
        )[1]];
    }

    // ---- form builders -------------------------------------------------

    private static function buildScheduleForm(?AccessSchedule $schedule = null): Form
    {
        $startTime = $schedule->startTime ?? '08:00:00';
        $endTime = $schedule->endTime ?? '22:00:00';
        $daysOfWeek = $schedule->daysOfWeek ?? ['mon', 'tue', 'wed', 'thu', 'fri'];

        return Form::new(
            Input::new('name')
                ->withTitle(Lang::t('parental.field_name'))
                ->withValue($schedule->name ?? '')
                ->withPlaceholder(Lang::t('parental.ph_name')),
            Input::new('startTime')
                ->withTitle(Lang::t('parental.field_start_time'))
                ->withValue($startTime),
            Input::new('endTime')
                ->withTitle(Lang::t('parental.field_end_time'))
                ->withValue($endTime),
            Input::new('daysOfWeek')
                ->withTitle(Lang::t('parental.field_days_full'))
                ->withValue(implode(',', $daysOfWeek)),
            Select::new('isActive')
                ->withTitle(Lang::t('parental.field_active'))
                ->withOptions(Lang::t('parental.yes'), Lang::t('parental.no'))
                ->withSelectedIndex(($schedule->isActive ?? true) ? 0 : 1),
        );
    }

    private static function buildTagForm(): Form
    {
        return Form::new(
            Input::new('tag')
                ->withTitle(Lang::t('parental.field_tag_name'))
                ->withPlaceholder(Lang::t('parental.ph_tag_name')),
            Select::new('tagType')
                ->withTitle(Lang::t('parental.field_tag_type'))
                ->withOptions('blocked', 'allowed')
                ->withSelectedIndex(0),
        );
    }

    private static function buildStreamLimitsForm(?ProfileStreamLimit $limit = null): Form
    {
        return Form::new(
            Input::new('maxConcurrentStreams')
                ->withTitle(Lang::t('parental.field_max_streams'))
                ->withValue((string) ($limit->maxConcurrentStreams ?? 1)),
            Input::new('maxTotalBandwidthKbps')
                ->withTitle(Lang::t('parental.field_max_bandwidth'))
                ->withValue($limit?->maxTotalBandwidthKbps !== null ? (string) $limit->maxTotalBandwidthKbps : ''),
        );
    }

    /**
     * Split the raw comma list into accepted day tokens and rejected ones - an
     * unrecognised entry is reported back to the caller, never silently dropped.
     *
     * @return array{0: list<string>, 1: list<string>}
     */
    private static function parseDaysFromForm(Form $form): array
    {
        $raw = $form->getString('daysOfWeek');
        $parts = array_map('trim', explode(',', $raw));
        $validDays = ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'];

        $days = [];
        $unknown = [];
        foreach ($parts as $part) {
            if ($part === '') {
                continue;
            }
            $lower = strtolower($part);
            if (in_array($lower, $validDays, true)) {
                $days[] = $lower;
            } else {
                $unknown[] = $part;
            }
        }

        return [$days, $unknown];
    }

    /**
     * @param list<string> $days
     * @param list<string> $unknownDays
     */
    private static function validateSchedule(string $name, string $startTime, string $endTime, array $days, array $unknownDays): ?string
    {
        if ($name === '') {
            return Lang::t('parental.err_name_required');
        }
        // [S-screens-058 r1 cure] a STORAGE limit, not a terminal-fit budget:
        // access_schedules.name is VARCHAR(100) under utf8mb4 (100 characters)
        // and AccessScheduleController enforces no length at all, so the
        // codepoint count is the server's unit — the cell math the r1 landing
        // tried here refused a server-legal 60-glyph CJK name (60 codepoints,
        // 120 cells) that the old mb_strlen gate accepted and the column stores.
        if (mb_strlen($name) > 100) {
            return Lang::t('parental.err_name_length');
        }
        $startError = self::validateTime($startTime, Lang::t('parental.label_start'));
        if ($startError !== null) {
            return $startError;
        }
        $endError = self::validateTime($endTime, Lang::t('parental.label_end'));
        if ($endError !== null) {
            return $endError;
        }
        if ($unknownDays !== []) {
            return Lang::t('parental.err_unknown_day', ['days' => implode(', ', $unknownDays)]);
        }
        if ($days === []) {
            return Lang::t('parental.err_days_required');
        }

        return null;
    }

    private static function validateTime(string $time, string $label): ?string
    {
        if (!preg_match('/^([0-9]{1,2}):([0-9]{2})(?::([0-9]{2}))?$/', $time, $matches)) {
            return Lang::t('parental.err_time_format', ['label' => $label]);
        }

        $hour = (int) $matches[1];
        $minute = (int) $matches[2];
        $second = ($matches[3] ?? '') === '' ? null : (int) $matches[3];

        if ($hour > 23 || $minute > 59 || ($second !== null && $second > 59)) {
            return Lang::t('parental.err_time_range', ['label' => $label]);
        }

        return null;
    }

    // ---- post-action ---------------------------------------------------

    /** @return array{self, ?\Closure} */
    private function onActionDone(ParentalActionDoneMsg $msg): array
    {
        $toast = ShowToastMsg::success($msg->reason === '' ? Lang::t('parental.done') : $msg->reason);

        return [$this->working(), Cmd::batch(Cmd::send($toast), $this->fetchCmd($this->section))];
    }

    /** @return array{self, ?\Closure} */
    private function refresh(): array
    {
        $next = clone $this;
        $next->errors[$this->section] = '';
        $next->pending = null;

        return [$next, $next->fetchCmd($this->section)];
    }

    // ---- clone-mutate copies -------------------------------------------

    /**
     * @param list<AccessSchedule> $schedules
     */
    private function withSchedules(array $schedules): self
    {
        $next = clone $this;
        $next->schedules = $schedules;
        $next->schedulesLoaded = true;
        $next->busy = false;
        $next->errors['schedules'] = '';
        $next->pending = null;
        $next->selected['schedules'] = $schedules === [] ? 0 : min($this->selected['schedules'] ?? 0, count($schedules) - 1);

        return $next;
    }

    /**
     * @param list<ProfileTag> $tags
     */
    private function withTags(array $tags): self
    {
        $next = clone $this;
        $next->tags = $tags;
        $next->tagsLoaded = true;
        $next->busy = false;
        $next->errors['tags'] = '';
        $next->pending = null;
        $next->selected['tags'] = $tags === [] ? 0 : min($this->selected['tags'] ?? 0, count($tags) - 1);

        return $next;
    }

    private function withStreamLimits(ProfileStreamLimit $limit): self
    {
        $next = clone $this;
        $next->streamLimits = $limit;
        $next->streamLimitsLoaded = true;
        $next->busy = false;
        $next->errors['streamLimits'] = '';
        $next->pending = null;

        return $next;
    }

    /** @return array{self, ?\Closure} */
    private function withSection(string $section): array
    {
        $next = clone $this;
        $next->section = $section;

        // Lazily fetch data when switching to an unloaded section
        $loaded = match ($section) {
            'schedules' => $next->schedulesLoaded,
            'tags' => $next->tagsLoaded,
            'streamLimits' => $next->streamLimitsLoaded,
            default => true,
        };

        if (!$loaded) {
            return [$next, $next->fetchCmd($section)];
        }

        return [$next, null];
    }

    /** Enter the busy (in-flight) state, clearing any armed confirm. */
    private function working(): self
    {
        $next = clone $this;
        $next->pending = null;
        $next->busy = true;

        return $next;
    }

    private function arm(string $action, int $id): self
    {
        // The question is composed once at arm time [phlix-console-admin-024]:
        // the armed gate captures every key, so the selection cannot move
        // before the answer — the label the old renderer resolved each frame
        // is exactly the item that was selected here. The catalog sentences
        // carry their own (y/n) suffix, so the status line renders the gate's
        // stored question rather than prompt() (which would double the suffix).
        $item = $this->selectedItem();
        $label = $item !== null ? match (true) {
            $item instanceof AccessSchedule => "'{$item->name}'",
            default => "'{$item->tag}'",
        } : Lang::t('parental.this_item');
        $question = $action === self::ACTION_DELETE_SCHEDULE
            ? Lang::t('parental.confirm_delete_schedule', ['label' => $label])
            : Lang::t('parental.confirm_remove_tag', ['label' => $label]);

        $next = clone $this;
        $next->pending = ConfirmGate::yesNo($action, $question, $id);

        return $next;
    }

    // ---- form open / close / reopen ------------------------------------

    private function openCreate(): self
    {
        return match ($this->section) {
            'schedules' => $this->withForm(self::buildScheduleForm(), null),
            'tags' => $this->withForm(self::buildTagForm(), null),
            'streamLimits' => $this->withForm(self::buildStreamLimitsForm($this->streamLimits), null),
            default => $this,
        };
    }

    private function openEdit(AccessSchedule $schedule): self
    {
        return $this->withForm(self::buildScheduleForm($schedule), $schedule);
    }

    private function openStreamLimitsEdit(): self
    {
        return $this->withForm(self::buildStreamLimitsForm($this->streamLimits), null);
    }

    private function reopenCreate(string $name, string $startTime, string $endTime, string $daysRaw, bool $isActive, string $error): self
    {
        $form = Form::new(
            Input::new('name')->withTitle(Lang::t('parental.field_name'))->withValue($name),
            Input::new('startTime')->withTitle(Lang::t('parental.field_start_time'))->withValue($startTime),
            Input::new('endTime')->withTitle(Lang::t('parental.field_end_time'))->withValue($endTime),
            Input::new('daysOfWeek')->withTitle(Lang::t('parental.field_days'))->withValue($daysRaw),
            Select::new('isActive')->withTitle(Lang::t('parental.field_active'))->withOptions(Lang::t('parental.yes'), Lang::t('parental.no'))->withSelectedIndex($isActive ? 0 : 1),
        );
        $next = $this->withForm($form, null);
        $next->formError = $error;

        return $next;
    }

    private function reopenEdit(AccessSchedule $schedule, string $name, string $startTime, string $endTime, string $daysRaw, bool $isActive, string $error): self
    {
        $form = Form::new(
            Input::new('name')->withTitle(Lang::t('parental.field_name'))->withValue($name),
            Input::new('startTime')->withTitle(Lang::t('parental.field_start_time'))->withValue($startTime),
            Input::new('endTime')->withTitle(Lang::t('parental.field_end_time'))->withValue($endTime),
            Input::new('daysOfWeek')->withTitle(Lang::t('parental.field_days'))->withValue($daysRaw),
            Select::new('isActive')->withTitle(Lang::t('parental.field_active'))->withOptions(Lang::t('parental.yes'), Lang::t('parental.no'))->withSelectedIndex($isActive ? 0 : 1),
        );
        $next = $this->withForm($form, $schedule);
        $next->formError = $error;

        return $next;
    }

    private function reopenTagCreate(string $tag, string $tagType, string $error): self
    {
        $form = Form::new(
            Input::new('tag')->withTitle(Lang::t('parental.field_tag_name'))->withValue($tag),
            Select::new('tagType')->withTitle(Lang::t('parental.field_tag_type'))->withOptions('blocked', 'allowed')
                ->withSelectedIndex($tagType === ProfileTag::TYPE_ALLOWED ? 1 : 0),
        );
        $next = $this->withForm($form, null);
        $next->formError = $error;

        return $next;
    }

    private function closeForm(): self
    {
        return $this->withForm(null, null);
    }

    private function withForm(?Form $form, AccessSchedule|ProfileTag|null $editing): self
    {
        $next = clone $this;
        $next->form = $form;
        $next->editing = $form === null ? null : $editing;
        $next->formError = null;
        $next->pending = null;

        return $next;
    }

    /** @return array{self, ?\Closure} */
    private function moveSection(int $delta): array
    {
        $idx = array_search($this->section, self::SECTIONS, true);
        if ($idx === false) {
            return [$this, null];
        }
        $count = count(self::SECTIONS);
        $newIdx = max(0, min($count - 1, $idx + $delta));
        if ($newIdx === $idx) {
            return [$this, null];
        }

        return $this->withSection(self::SECTIONS[$newIdx]);
    }

    private function moveSelection(int $delta): self
    {
        $items = $this->currentItems();
        $count = is_array($items) ? count($items) : 0;
        if ($count === 0) {
            return $this;
        }
        $currentKey = $this->section;
        $current = $this->selected[$currentKey] ?? 0;
        $selected = max(0, min($count - 1, $current + $delta));
        if ($selected === $current) {
            return $this;
        }
        $next = clone $this;
        $next->selected[$currentKey] = (int) $selected;

        return $next;
    }

    // ---- rendering -----------------------------------------------------

    private function body(): string
    {
        $lines = [];

        // Section tabs
        $lines[] = $this->sectionTabs();
        $lines[] = '';

        // Active section content
        $lines[] = match ($this->section) {
            'schedules' => $this->schedulesBody(),
            'tags' => $this->tagsBody(),
            'streamLimits' => $this->streamLimitsBody(),
            default => '',
        };

        $lines[] = '';
        $lines[] = $this->statusLine();

        return implode("\n", $lines);
    }

    private function sectionTabs(): string
    {
        $tabs = [];
        foreach (self::SECTIONS as $section) {
            $label = $this->sectionLabel($section);
            $hint = $this->sectionHint($section);
            $prefix = $section === $this->section ? '▶ ' : '  ';

            $tabs[] = $prefix . $label . '   [' . $hint . ']';
        }

        return '  ' . implode('   ', $tabs);
    }

    /**
     * Section display label. Keys spelled literally so the i18n coverage
     * guard sees them at the call site.
     */
    private function sectionLabel(string $section): string
    {
        return match ($section) {
            'tags' => Lang::t('parental.section_tags'),
            'streamLimits' => Lang::t('parental.section_stream_limits'),
            default => Lang::t('parental.section_schedules'),
        };
    }

    /** Per-section action hint (same literal-key law as sectionLabel()). */
    private function sectionHint(string $section): string
    {
        return match ($section) {
            'tags' => Lang::t('parental.hint_tags'),
            'streamLimits' => Lang::t('parental.hint_stream_limits'),
            default => Lang::t('parental.hint_schedules'),
        };
    }

    private function schedulesBody(): string
    {
        if (!$this->schedulesLoaded && !isset($this->errors['schedules'])) {
            // [phlix-console-client__screens::S-screens-063] the bare 'Loading
            // …' row rides the one loading idiom now: caption + skeleton bars,
            // the same preamble the tabbed body's table budget reserves.
            return '  ' . Lang::t('parental.loading_schedules') . "\n\n" . Skeleton::bars($this->cols - 4, Chrome::skeletonHeight($this->rows, Chrome::SKELETON_LEAD_TABBED), $this->shimmerPhase(), $this->theme());
        }
        if (isset($this->errors['schedules']) && $this->errors['schedules'] !== '') {
            return "\n  " . Chrome::errorLine($this->errors['schedules'], $this->cols, $this->theme()) . "\n\n  " . Lang::t('parental.press_r_retry');
        }
        if ($this->schedules === null || $this->schedules === []) {
            return "\n  " . Lang::t('parental.no_schedules') . "\n";
        }

        $rows = [];
        foreach ($this->schedules as $schedule) {
            $rows[] = [
                $schedule->name,
                $schedule->startTime . ' - ' . $schedule->endTime,
                implode(', ', $schedule->daysOfWeek),
                $schedule->isActive ? '✓' : '–',
            ];
        }

        $table = Table::render([
            ['title' => Lang::t('parental.field_name'), 'width' => 0],
            ['title' => Lang::t('parental.table_time'), 'width' => 14],
            ['title' => Lang::t('parental.field_days'), 'width' => 14],
            ['title' => Lang::t('parental.field_active'), 'width' => 8],
        ], $rows, $this->selected['schedules'] ?? 0, $this->cols - 4, $this->viewportRows());

        return $table;
    }

    private function tagsBody(): string
    {
        if (!$this->tagsLoaded && !isset($this->errors['tags'])) {
            return '  ' . Lang::t('parental.loading_tags') . "\n\n" . Skeleton::bars($this->cols - 4, Chrome::skeletonHeight($this->rows, Chrome::SKELETON_LEAD_TABBED), $this->shimmerPhase(), $this->theme());
        }
        if (isset($this->errors['tags']) && $this->errors['tags'] !== '') {
            return "\n  " . Chrome::errorLine($this->errors['tags'], $this->cols, $this->theme()) . "\n\n  " . Lang::t('parental.press_r_retry');
        }
        if ($this->tags === null || $this->tags === []) {
            return "\n  " . Lang::t('parental.no_tags') . "\n";
        }

        $rows = [];
        foreach ($this->tags as $tag) {
            $rows[] = [
                $tag->tag,
                $tag->tagType,
            ];
        }

        $table = Table::render([
            ['title' => Lang::t('parental.col_tag'), 'width' => 0],
            ['title' => Lang::t('parental.col_type'), 'width' => 10],
        ], $rows, $this->selected['tags'] ?? 0, $this->cols - 4, $this->viewportRows());

        return $table;
    }

    private function streamLimitsBody(): string
    {
        if (!$this->streamLimitsLoaded && !isset($this->errors['streamLimits'])) {
            return '  ' . Lang::t('parental.loading_stream_limits') . "\n\n" . Skeleton::bars($this->cols - 4, Chrome::skeletonHeight($this->rows, Chrome::SKELETON_LEAD_TABBED), $this->shimmerPhase(), $this->theme());
        }
        if (isset($this->errors['streamLimits']) && $this->errors['streamLimits'] !== '') {
            return "\n  " . Chrome::errorLine($this->errors['streamLimits'], $this->cols, $this->theme()) . "\n\n  " . Lang::t('parental.press_r_retry');
        }

        $limit = $this->streamLimits;
        $maxStreams = $limit->maxConcurrentStreams ?? Lang::t('parental.not_set');
        $maxBandwidth = $limit?->maxTotalBandwidthKbps;

        $lines = [
            '  ' . Lang::t('parental.current_limits'),
            '',
            '  ' . Lang::t('parental.max_streams_value', ['value' => $maxStreams]),
        ];
        if ($maxBandwidth !== null) {
            $lines[] = '  ' . Lang::t('parental.max_bandwidth_value', ['value' => $maxBandwidth]);
        } else {
            $lines[] = '  ' . Lang::t('parental.max_bandwidth_unset');
        }
        $lines[] = '';
        $lines[] = '  ' . Lang::t('parental.press_u_update');

        return implode("\n", $lines);
    }

    private function statusLine(): string
    {
        if ($this->pending !== null) {
            return '  ' . $this->pending->question;
        }
        if ($this->busy) {
            return '  ' . Lang::t('parental.working');
        }

        return '  ' . $this->sectionHint($this->section) . '      ' . Lang::t('parental.hint_refresh');
    }

    private function formBody(Form $form): string
    {
            $intro = $this->section === 'streamLimits'
                ? Lang::t('parental.intro_limits_edit')
                : ($this->editing !== null
                    ? match (true) {
                        $this->editing instanceof AccessSchedule => Lang::t('parental.intro_edit_schedule', ['label' => $this->editing->name]),
                        default => Lang::t('parental.intro_edit_tag', ['label' => $this->editing->tag]),
                    }
                    : Lang::t('parental.intro_create', ['kind' => match ($this->section) {
                        'schedules' => Lang::t('parental.kind_schedule'),
                        'tags' => Lang::t('parental.kind_tag'),
                        default => Lang::t('parental.kind_item'),
                    }]));

        $lines = [$intro];
        if ($this->formError !== null) {
            $lines[] = '! ' . $this->formError;
        }
        $lines[] = '';

        return implode("\n", $lines) . $form->view();
    }

    private function viewportRows(): int
    {
        return max(1, Chrome::bodyHeight($this->rows) - 8);
    }

    /** @return list<AccessSchedule>|list<ProfileTag>|ProfileStreamLimit|null */
    private function currentItems(): array|ProfileStreamLimit|null
    {
        return match ($this->section) {
            'schedules' => $this->schedules ?? [],
            'tags' => $this->tags ?? [],
            'streamLimits' => $this->streamLimits,
            default => [],
        };
    }

    /** @return AccessSchedule|ProfileTag|null */
    private function selectedItem(): AccessSchedule|ProfileTag|null
    {
        $key = $this->section;
        $idx = $this->selected[$key] ?? 0;

        return match ($this->section) {
            'schedules' => ($this->schedules !== null) ? ($this->schedules[$idx] ?? null) : null,
            'tags' => ($this->tags !== null) ? ($this->tags[$idx] ?? null) : null,
            default => null,
        };
    }

    // ---- breadcrumb ----------------------------------------------------

    public function crumbLabel(): string
    {
        return Lang::t('adminmenu.parental');
    }

    public function withCrumbs(array $trail): static
    {
        $next = clone $this;
        $next->crumbs = $trail;

        return $next;
    }
}
