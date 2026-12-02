<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Screen;

use Phlix\Console\Api\Admin\AdminClient;
use Phlix\Console\Api\AuthError;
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
use Phlix\Console\Msg\SessionExpiredMsg;
use Phlix\Console\Msg\ShowToastMsg;
use Phlix\Console\Ui\Chrome;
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
final class ParentalControlsScreen implements Breadcrumbed, Themed, HostsTextInput
{
    use SubscriptionCapable;
    use ThemedScreen;
    use ResizesTo;

    private const SESSION_EXPIRED_KEY = 'auth.session_expired';
    private const LOAD_FAILED = 'Could not load the parental controls.';
    private const HINT = '←→/Tab  section      ↑↓  select      c  create      E  edit      x  delete      u  update-limits      r  refresh      Esc  back';
    private const FORM_HINT = 'Enter  save      Esc  cancel';

    /** @var array<string, string> per-section action hints */
    private const SECTION_HINTS = [
        'schedules' => 'c  create      E  edit      x  delete',
        'tags' => 'c  create      x  delete',
        'streamLimits' => 'u  update-limits',
    ];

    /** Confirmable actions that arm an inline (y/n) prompt before firing. */
    private const ACTION_DELETE_SCHEDULE = 'delete-schedule';
    private const ACTION_DELETE_TAG = 'delete-tag';

    /** The three parental control sections. */
    private const SECTIONS = ['schedules', 'tags', 'streamLimits'];
    private const SECTION_LABELS = [
        'schedules' => 'Schedules',
        'tags' => 'Tags',
        'streamLimits' => 'Stream Limits',
    ];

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

    /** An armed confirmation (delete), or null when none is pending. */
    private ?string $pendingAction = null;
    private ?int $pendingId = null;

    /** The embedded create/edit form while open, else null. */
    private ?Form $form = null;

    /** The item being edited (null while creating or with no form open). */
    private AccessSchedule|ProfileTag|null $editing = null;

    /** A client-side validation note shown above an open form, or null. */
    private ?string $formError = null;

    /** @var list<string> */
    private array $crumbs = [];

    public function __construct(
        private readonly AdminClient $admin,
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
        $loadFailed = self::LOAD_FAILED;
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
                    if ($e instanceof AuthError) {
                        return new SessionExpiredMsg(Lang::t(self::SESSION_EXPIRED_KEY));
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
            static fn (\Throwable $e): Msg => $e instanceof AuthError
                ? new SessionExpiredMsg(Lang::t(self::SESSION_EXPIRED_KEY))
                : ShowToastMsg::error(ExceptionSentences::sentence($e, 'parental controls action', 'Could not update parental controls.')),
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
                ? 'Admin · Parental Controls · Stream Limits · Edit'
                : ($this->editing !== null
                    ? 'Admin · Parental Controls · ' . self::SECTION_LABELS[$this->section] . ' · Edit'
                    : 'Admin · Parental Controls · ' . self::SECTION_LABELS[$this->section] . ' · Create');

            return Chrome::frame($title, $this->formBody($this->form), self::FORM_HINT, $this->cols, $this->rows, $this->crumbs, $this->theme());
        }

        return Chrome::frame(
            'Admin · Parental Controls · ' . $this->profileName,
            $this->body(),
            self::HINT,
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
        // An armed confirm captures y/n/Esc before anything else.
        if ($this->pendingAction !== null && $this->pendingId !== null) {
            return $this->handleConfirmKey($msg);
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

    /** @return array{self, ?\Closure} */
    private function handleConfirmKey(KeyMsg $msg): array
    {
        if ($msg->type === KeyType::Char && $msg->rune === 'y') {
            return match ($this->pendingAction) {
                self::ACTION_DELETE_SCHEDULE => [$this->working(), $this->actionCmd(
                    $this->admin->deleteProfileSchedule($this->profileId, $this->pendingId ?? 0),
                    'Schedule deleted',
                )[1]],
                self::ACTION_DELETE_TAG => [$this->working(), $this->actionCmd(
                    $this->admin->deleteProfileTag($this->profileId, $this->pendingId ?? 0),
                    'Tag removed',
                )[1]],
                default => [$this, null],
            };
        }
        if ($msg->type === KeyType::Escape || ($msg->type === KeyType::Char && $msg->rune === 'n')) {
            return [$this->cancelPending(), null];
        }

        return [$this, null];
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
            'Schedule created',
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

                            return 'Schedule saved, but the previous schedule could not be removed - delete the duplicate.';
                        },
                    ),
            );

        return [$this->closeForm()->working(), $this->actionCmd($promise, 'Schedule updated')[1]];
    }

    /** @return array{self, ?\Closure} */
    private function submitTagCreate(Form $form): array
    {
        $tag = trim($form->getString('tag'));
        $tagType = $form->getString('tagType');

        if ($tag === '' || strlen($tag) > 100) {
            return [$this->reopenTagCreate($tag, $tagType, 'Tag must be 1–100 characters.'), null];
        }
        if ($tagType !== ProfileTag::TYPE_BLOCKED && $tagType !== ProfileTag::TYPE_ALLOWED) {
            return [$this->reopenTagCreate($tag, $tagType, 'Type must be blocked or allowed.'), null];
        }

        return [$this->closeForm()->working(), $this->actionCmd(
            $this->admin->addProfileTag($this->profileId, $tag, $tagType),
            'Tag added',
        )[1]];
    }

    /** @return array{self, ?\Closure} */
    private function submitStreamLimitsUpdate(Form $form): array
    {
        $maxStreams = $form->getInt('maxConcurrentStreams');

        if ($maxStreams < 1) {
            $fresh = self::buildStreamLimitsForm($this->streamLimits);

            return [$this->withForm($fresh, null), Cmd::batch(
                Cmd::send(ShowToastMsg::error('Max concurrent streams must be at least 1.')),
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
            'Stream limits updated',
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
                ->withTitle('Name')
                ->withValue($schedule->name ?? '')
                ->withPlaceholder('e.g. Weekday Evenings'),
            Input::new('startTime')
                ->withTitle('Start time (HH:MM:SS)')
                ->withValue($startTime),
            Input::new('endTime')
                ->withTitle('End time (HH:MM:SS)')
                ->withValue($endTime),
            Input::new('daysOfWeek')
                ->withTitle('Days (comma-separated: mon,tue,wed,thu,fri,sat,sun)')
                ->withValue(implode(',', $daysOfWeek)),
            Select::new('isActive')
                ->withTitle('Active')
                ->withOptions('Yes', 'No')
                ->withSelectedIndex(($schedule->isActive ?? true) ? 0 : 1),
        );
    }

    private static function buildTagForm(): Form
    {
        return Form::new(
            Input::new('tag')
                ->withTitle('Tag name')
                ->withPlaceholder('e.g. kids, restricted, work'),
            Select::new('tagType')
                ->withTitle('Tag type')
                ->withOptions('blocked', 'allowed')
                ->withSelectedIndex(0),
        );
    }

    private static function buildStreamLimitsForm(?ProfileStreamLimit $limit = null): Form
    {
        return Form::new(
            Input::new('maxConcurrentStreams')
                ->withTitle('Max concurrent streams')
                ->withValue((string) ($limit->maxConcurrentStreams ?? 1)),
            Input::new('maxTotalBandwidthKbps')
                ->withTitle('Max total bandwidth (Kbps, optional)')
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
            return 'Name is required.';
        }
        if (mb_strlen($name) > 100) {
            return 'Name must be 100 characters or less.';
        }
        $startError = self::validateTime($startTime, 'start');
        if ($startError !== null) {
            return $startError;
        }
        $endError = self::validateTime($endTime, 'end');
        if ($endError !== null) {
            return $endError;
        }
        if ($unknownDays !== []) {
            return 'Unknown day: ' . implode(', ', $unknownDays) . '. Use mon,tue,wed,thu,fri,sat,sun.';
        }
        if ($days === []) {
            return 'At least one day is required.';
        }

        return null;
    }

    private static function validateTime(string $time, string $label): ?string
    {
        if (!preg_match('/^([0-9]{1,2}):([0-9]{2})(?::([0-9]{2}))?$/', $time, $matches)) {
            return 'Invalid ' . $label . ' time format. Use HH:MM or HH:MM:SS.';
        }

        $hour = (int) $matches[1];
        $minute = (int) $matches[2];
        $second = ($matches[3] ?? '') === '' ? null : (int) $matches[3];

        if ($hour > 23 || $minute > 59 || ($second !== null && $second > 59)) {
            return 'Invalid ' . $label . ' time. Use a time within a single day (HH:MM:SS).';
        }

        return null;
    }

    // ---- post-action ---------------------------------------------------

    /** @return array{self, ?\Closure} */
    private function onActionDone(ParentalActionDoneMsg $msg): array
    {
        $toast = ShowToastMsg::success($msg->message === '' ? 'Done' : $msg->message);

        return [$this->working(), Cmd::batch(Cmd::send($toast), $this->fetchCmd($this->section))];
    }

    /** @return array{self, ?\Closure} */
    private function refresh(): array
    {
        $next = clone $this;
        $next->errors[$this->section] = '';
        $next->pendingAction = null;
        $next->pendingId = null;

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
        $next->pendingAction = null;
        $next->pendingId = null;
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
        $next->pendingAction = null;
        $next->pendingId = null;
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
        $next->pendingAction = null;
        $next->pendingId = null;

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
        $next->busy = true;
        $next->pendingAction = null;
        $next->pendingId = null;

        return $next;
    }

    private function arm(string $action, int $id): self
    {
        $next = clone $this;
        $next->pendingAction = $action;
        $next->pendingId = $id;

        return $next;
    }

    private function cancelPending(): self
    {
        $next = clone $this;
        $next->pendingAction = null;
        $next->pendingId = null;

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
            Input::new('name')->withTitle('Name')->withValue($name),
            Input::new('startTime')->withTitle('Start time (HH:MM:SS)')->withValue($startTime),
            Input::new('endTime')->withTitle('End time (HH:MM:SS)')->withValue($endTime),
            Input::new('daysOfWeek')->withTitle('Days')->withValue($daysRaw),
            Select::new('isActive')->withTitle('Active')->withOptions('Yes', 'No')->withSelectedIndex($isActive ? 0 : 1),
        );
        $next = $this->withForm($form, null);
        $next->formError = $error;

        return $next;
    }

    private function reopenEdit(AccessSchedule $schedule, string $name, string $startTime, string $endTime, string $daysRaw, bool $isActive, string $error): self
    {
        $form = Form::new(
            Input::new('name')->withTitle('Name')->withValue($name),
            Input::new('startTime')->withTitle('Start time (HH:MM:SS)')->withValue($startTime),
            Input::new('endTime')->withTitle('End time (HH:MM:SS)')->withValue($endTime),
            Input::new('daysOfWeek')->withTitle('Days')->withValue($daysRaw),
            Select::new('isActive')->withTitle('Active')->withOptions('Yes', 'No')->withSelectedIndex($isActive ? 0 : 1),
        );
        $next = $this->withForm($form, $schedule);
        $next->formError = $error;

        return $next;
    }

    private function reopenTagCreate(string $tag, string $tagType, string $error): self
    {
        $form = Form::new(
            Input::new('tag')->withTitle('Tag name')->withValue($tag),
            Select::new('tagType')->withTitle('Tag type')->withOptions('blocked', 'allowed')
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
        $next->pendingAction = null;
        $next->pendingId = null;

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
            $label = self::SECTION_LABELS[$section];
            $hint = self::SECTION_HINTS[$section];
            $prefix = $section === $this->section ? '▶ ' : '  ';

            $tabs[] = $prefix . $label . '   [' . $hint . ']';
        }

        return '  ' . implode('   ', $tabs);
    }

    private function schedulesBody(): string
    {
        if (!$this->schedulesLoaded && !isset($this->errors['schedules'])) {
            return "  Loading schedules…";
        }
        if (isset($this->errors['schedules']) && $this->errors['schedules'] !== '') {
            return "\n  " . Chrome::errorLine($this->errors['schedules'], $this->cols, $this->theme()) . "\n\n  Press r to retry.";
        }
        if ($this->schedules === null || $this->schedules === []) {
            return "\n  No access schedules yet.\n";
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
            ['title' => 'Name', 'width' => 0],
            ['title' => 'Time', 'width' => 14],
            ['title' => 'Days', 'width' => 14],
            ['title' => 'Active', 'width' => 8],
        ], $rows, $this->selected['schedules'] ?? 0, $this->cols - 4, $this->viewportRows());

        return $table;
    }

    private function tagsBody(): string
    {
        if (!$this->tagsLoaded && !isset($this->errors['tags'])) {
            return "  Loading tags…";
        }
        if (isset($this->errors['tags']) && $this->errors['tags'] !== '') {
            return "\n  " . Chrome::errorLine($this->errors['tags'], $this->cols, $this->theme()) . "\n\n  Press r to retry.";
        }
        if ($this->tags === null || $this->tags === []) {
            return "\n  No tags yet.\n";
        }

        $rows = [];
        foreach ($this->tags as $tag) {
            $rows[] = [
                $tag->tag,
                $tag->tagType,
            ];
        }

        $table = Table::render([
            ['title' => 'Tag', 'width' => 0],
            ['title' => 'Type', 'width' => 10],
        ], $rows, $this->selected['tags'] ?? 0, $this->cols - 4, $this->viewportRows());

        return $table;
    }

    private function streamLimitsBody(): string
    {
        if (!$this->streamLimitsLoaded && !isset($this->errors['streamLimits'])) {
            return "  Loading stream limits…";
        }
        if (isset($this->errors['streamLimits']) && $this->errors['streamLimits'] !== '') {
            return "\n  " . Chrome::errorLine($this->errors['streamLimits'], $this->cols, $this->theme()) . "\n\n  Press r to retry.";
        }

        $limit = $this->streamLimits;
        $maxStreams = $limit->maxConcurrentStreams ?? 'Not set';
        $maxBandwidth = $limit?->maxTotalBandwidthKbps;

        $lines = [
            "  Current stream limits:",
            '',
            "  Max concurrent streams: {$maxStreams}",
        ];
        if ($maxBandwidth !== null) {
            $lines[] = "  Max total bandwidth: {$maxBandwidth} Kbps";
        } else {
            $lines[] = '  Max total bandwidth: Not set';
        }
        $lines[] = '';
        $lines[] = '  Press u to update limits.';

        return implode("\n", $lines);
    }

    private function statusLine(): string
    {
        if ($this->pendingAction !== null && $this->pendingId !== null) {
            $item = $this->selectedItem();
            $label = $item !== null ? match (true) {
                $item instanceof AccessSchedule => "'{$item->name}'",
                default => "'{$item->tag}'",
            } : 'this item';

            return $this->pendingAction === self::ACTION_DELETE_SCHEDULE
                ? "  Delete schedule {$label}? (y/n)"
                : "  Remove tag {$label}? (y/n)";
        }
        if ($this->busy) {
            return '  Working…';
        }

        return '  ' . self::SECTION_HINTS[$this->section] . '      r  refresh';
    }

    private function formBody(Form $form): string
    {
            $intro = $this->section === 'streamLimits'
                ? 'Update stream limits for this profile.'
                : ($this->editing !== null
                    ? match (true) {
                        $this->editing instanceof AccessSchedule => "Edit schedule '{$this->editing->name}'.",
                        default => "Edit tag '{$this->editing->tag}'.",
                    }
                    : 'Create a new ' . match ($this->section) {
                        'schedules' => 'access schedule',
                        'tags' => 'tag',
                        default => 'item',
                    } . ' for this profile.');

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
        return 'Parental Controls';
    }

    public function withCrumbs(array $trail): static
    {
        $next = clone $this;
        $next->crumbs = $trail;

        return $next;
    }
}
