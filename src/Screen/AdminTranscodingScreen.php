<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Screen;

use Phlix\Console\Api\Admin\AdminTranscodingClient;
use Phlix\Console\Api\Dto\Admin\ToneMappingSettings;
use Phlix\Console\Api\Dto\Admin\TranscodingAccelerators;
use Phlix\Console\I18n\ExceptionSentences;
use Phlix\Console\I18n\Lang;
use Phlix\Console\Msg\NavigateBackMsg;
use Phlix\Console\Msg\ShowToastMsg;
use Phlix\Console\Msg\TranscodingLoadedMsg;
use Phlix\Console\Msg\TranscodingFailedMsg;
use Phlix\Console\Msg\TranscodingActionDoneMsg;
use Phlix\Console\Msg\TranscodingActionFailedMsg;
use Phlix\Console\Ui\Chrome;
use Phlix\Console\Ui\EmbeddedForm;
use Phlix\Console\Ui\Table;
use SugarCraft\Core\Cmd;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Core\SubscriptionCapable;
use SugarCraft\Forms\Field\Select;
use SugarCraft\Forms\Field\Toggle;
use SugarCraft\Forms\Form;

/**
 * The admin Transcoding surface: displays hardware-accelerator introspection
 * and HDR tone-mapping settings. The accelerators panel is read-only;
 * tone-mapping is editable via the same type-based form pattern as
 * {@see AdminSettingsScreen}.
 *
 * The screen fetches both panels concurrently on init; the tone-mapping
 * form POSTs on submit and refetches on success.
 */
final class AdminTranscodingScreen implements Breadcrumbed, Themed
{
    use SubscriptionCapable;
    use ThemedScreen;
    use ResizesTo;
    use TranslatesAuthErrors;
    use BusyRotationStates;
    use EmbeddedForm;

    private const HINT = '↑↓  select      e/↵  edit tone-mapping      r  refresh      q/Esc  back';
    private const EDIT_HINT = '↵  save      Esc  cancel';
    private const TONE_MAPPING_SECTION = 0;

    private ?TranscodingAccelerators $accelerators = null;
    private ?ToneMappingSettings $toneMapping = null;

    /** 0 = tone-mapping, 1 = accelerators */
    private int $selected = 0;

    /** @var list<string> */
    private array $crumbs = [];

    /** The embedded edit form while tone-mapping input is open, else null. */
    private ?Form $editForm = null;

    public function __construct(
        private readonly AdminTranscodingClient $admin,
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
        return Cmd::promise(function (): \React\Promise\PromiseInterface {
            return \React\Promise\all([
                $this->admin->transcodingAccelerators(),
                $this->admin->transcodingToneMapping(),
            ])->then(
                /** @param array<int, mixed> $results */
                static function (array $results): Msg {
                    /** @var TranscodingAccelerators $accel */
                    $accel = $results[0];
                    /** @var ToneMappingSettings $tone */
                    $tone = $results[1];

                    return new TranscodingLoadedMsg($accel, $tone);
                },
                static fn (\Throwable $e): Msg => self::expiredOr($e, new TranscodingFailedMsg(Lang::t('admin.transcoding.load_failed'))),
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
        if ($this->editForm !== null) {
            return $this->updateEdit($msg);
        }
        if ($msg instanceof KeyMsg) {
            return $this->handleKey($msg);
        }
        if ($msg instanceof TranscodingLoadedMsg) {
            return [$this->withData($msg->accelerators, $msg->toneMapping), null];
        }
        if ($msg instanceof TranscodingFailedMsg) {
            return [$this->withError($msg->reason), null];
        }
        if ($msg instanceof TranscodingActionDoneMsg) {
            return [$this->idle(), Cmd::batch(Cmd::send(ShowToastMsg::success($msg->reason)), $this->fetchCmd())];
        }
        if ($msg instanceof TranscodingActionFailedMsg) {
            return [$this->idle(), Cmd::send(ShowToastMsg::error($msg->reason))];
        }

        return [$this, null];
    }

    public function view(): string
    {
        if ($this->editForm !== null) {
            return Chrome::frame(
                Lang::t('admin.transcoding.title_edit'),
                $this->editBody(),
                self::EDIT_HINT,
                $this->cols,
                $this->rows,
                $this->crumbs,
                $this->theme(),
            );
        }

        return Chrome::frame(
            Lang::t('admin.transcoding.title'),
            $this->body(),
            self::HINT . Table::positionIndicator($this->loaded ? 2 : 0, $this->selected),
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
        // Modifier-free keys only [review console__tuispec, M-CONSOLE-65 / CONSOLIDATED M16]:
        // the terminal reports the printable rune under ctrl/alt too, and those
        // combos carry commands (or belong to the terminal), not this screen's
        // plain-letter shortcuts.
        $plainChar = $msg->type === KeyType::Char && !$msg->ctrl && !$msg->alt;
        if ($msg->type === KeyType::Escape || ($plainChar && $msg->rune === 'q')) {
            return [$this, Cmd::send(new NavigateBackMsg())];
        }
        if ($msg->type === KeyType::Up) {
            return [$this->moveSelection(-1), null];
        }
        if ($msg->type === KeyType::Down) {
            return [$this->moveSelection(1), null];
        }
        if ($plainChar && $msg->rune === 'r') {
            return $this->refresh();
        }
        if ($this->busy) {
            return [$this, null];
        }
        if ($msg->type === KeyType::Enter || ($plainChar && $msg->rune === 'e')) {
            return $this->beginEdit();
        }

        return [$this, null];
    }

    /**
     * Begin editing tone-mapping: open the value input form.
     *
     * @return array{self, ?\Closure}
     */
    private function beginEdit(): array
    {
        if ($this->selected !== self::TONE_MAPPING_SECTION) {
            return [$this, null];
        }

        return [$this->openEdit(), null];
    }

    // ---- value-edit form -----------------------------------------------

    /** @return array{self, ?\Closure} */
    private function updateEdit(Msg $msg): array
    {
        $form = $this->editForm;
        assert($form !== null);
        [$state, $next, $cmd] = $this->updateEmbeddedForm($msg, $form);

        if ($state === 'abort') {
            return [$this->closeEdit(), null];
        }

        if ($state === 'submit') {
            return $this->submitEdit($next);
        }

        return [$this->withEditForm($next), $cmd];
    }

    /**
     * The value-edit form — the embedded surface the {@see EmbeddedForm} concern drives.
     *
     * @return list<?Form>
     */
    protected function embeddedForms(): array
    {
        return [$this->editForm];
    }

    /**
     * Submit the tone-mapping form: extract the two fields and PUT.
     *
     * @return array{self, ?\Closure}
     */
    private function submitEdit(Form $form): array
    {
        $mode = $form->getString('tone_mapping_mode');
        $preferHdrRaw = $form->getString('prefer_hdr_output');
        $preferHdr = $preferHdrRaw === Lang::t('admin.chrome.yes');

        return [
            $this->closeEdit()->working(),
            $this->actionCmd(fn (): \React\Promise\PromiseInterface => $this->admin->updateToneMapping($mode, $preferHdr)),
        ];
    }

    private static function buildEditForm(ToneMappingSettings $settings): Form
    {
        return Form::new(
            Select::new('tone_mapping_mode')
                ->withTitle(Lang::t('admin.transcoding.field_mode'))
                ->withOptions('none', 'zscale', 'libplacebo')
                ->withSelected($settings->toneMappingMode),
            Select::new('prefer_hdr_output')
                ->withTitle(Lang::t('admin.transcoding.field_prefer_hdr'))
                ->withOptions(Lang::t('admin.chrome.no'), Lang::t('admin.chrome.yes'))
                ->withSelected($settings->preferHdrOutput ? Lang::t('admin.chrome.yes') : Lang::t('admin.chrome.no')),
        );
    }

    // ---- post-action ---------------------------------------------------

    /**
     * Fire the tone-mapping PUT and resolve the done/failed message. The
     * mutation fires only when the command is dispatched.
     *
     * @param \Closure(): \React\Promise\PromiseInterface<ToneMappingSettings> $mutation
     * @return \Closure
     */
    private function actionCmd(\Closure $mutation): \Closure
    {
        return Cmd::promise(static fn () => $mutation()->then(
            static function (ToneMappingSettings $s): Msg {
                return new TranscodingActionDoneMsg(Lang::t('admin.transcoding.toast_updated'));
            },
            static fn (\Throwable $e): Msg => self::expiredOr(
                $e,
                new TranscodingActionFailedMsg(ExceptionSentences::sentence($e, 'admin-transcoding-screen'))
            ),
        ));
    }

    /** @return array{self, ?\Closure} */
    private function refresh(): array
    {
        $next = clone $this;
        $next->loaded = false;
        $next->error = null;

        return [$next, $next->fetchCmd()];
    }

    // ---- clone-mutate copies -------------------------------------------

    private function withData(TranscodingAccelerators $accelerators, ToneMappingSettings $toneMapping): self
    {
        $next = clone $this;
        $next->accelerators = $accelerators;
        $next->toneMapping = $toneMapping;
        $next->loaded = true;
        $next->busy = false;
        $next->error = null;

        return $next;
    }

    /** Enter the busy (in-flight) state. */
    private function working(): self
    {
        $next = clone $this;
        $next->busy = true;

        return $next;
    }

    /** Leave the busy state (after a failed action). */
    private function idle(): self
    {
        $next = clone $this;
        $next->busy = false;

        return $next;
    }

    private function openEdit(): self
    {
        if ($this->toneMapping === null) {
            return $this;
        }

        return $this->withEditForm(self::buildEditForm($this->toneMapping));
    }

    private function closeEdit(): self
    {
        $next = clone $this;
        $next->editForm = null;

        return $next;
    }

    private function withEditForm(Form $form): self
    {
        $next = clone $this;
        $next->editForm = $form;

        return $next;
    }

    private function moveSelection(int $delta): self
    {
        $count = 2;
        $selected = max(0, min($count - 1, $this->selected + $delta));
        if ($selected === $this->selected) {
            return $this;
        }
        $next = clone $this;
        $next->selected = $selected;

        return $next;
    }

    // ---- rendering -----------------------------------------------------

    private function body(): string
    {
        if (!$this->loaded && $this->error === null) {
            return "\n  " . Lang::t('admin.transcoding.loading');
        }
        if ($this->error !== null) {
            return "\n  " . Chrome::errorLine($this->error, $this->cols, $this->theme()) . "\n\n  " . Lang::t('admin.chrome.retry_hint');
        }

        $sections = [];

        // Tone-mapping section
        $tm = $this->toneMapping;
        $sections[] = [
            Lang::t('admin.transcoding.section_tone_mapping'),
            $tm !== null
                ? Lang::t('admin.transcoding.label_mode') . $tm->toneMappingMode . Lang::t('admin.transcoding.label_prefer_hdr') . ($tm->preferHdrOutput ? Lang::t('admin.chrome.yes') : Lang::t('admin.chrome.no'))
                : '—',
        ];

        // Accelerators section
        $acc = $this->accelerators;
        $accelLines = [];
        if ($acc !== null) {
            // [review console-admin-026] these composed lines ride the table's
            // flex value cell, and sugar-table clips every cell it is fed to
            // the column width (Column::clipToWidth — "Hosts do not need to
            // call it: View() clips everything you feed it") — that clip IS
            // the build-time clamp for them; a second clamp here would stack
            // a second ellipsis on the table's. The raw status line below
            // bypasses the table, so it pays the clamp.
            $accelLines[] = Lang::t('admin.transcoding.label_ffmpeg') . $acc->ffmpegVersion;
            if ($acc->preferredAccelerator !== null) {
                $accelLines[] = Lang::t('admin.transcoding.label_preferred') . $acc->preferredAccelerator;
            }
            foreach ($acc->accelerators as $a) {
                $hw = $a->isHardware ? 'HW' : 'SW';
                $encoders = implode(', ', $a->encoders);
                $accelLines[] = "{$a->name} [{$hw}] — {$encoders}";
            }
        } else {
            $accelLines[] = '—';
        }
        $sections[] = [Lang::t('admin.transcoding.section_accelerators'), implode("\n" . str_repeat(' ', 24), $accelLines)];

        return "\n" . Table::render([
            ['title' => Lang::t('admin.transcoding.col_panel'), 'width' => 22],
            ['title' => Lang::t('admin.transcoding.col_value'), 'width' => 0],
        ], $sections, $this->selected, $this->cols - 4, $this->viewportRows()) . "\n\n" . $this->statusLine();
    }

    private function editBody(): string
    {
        if ($this->editForm === null) {
            return '';
        }

        return $this->editForm->view();
    }

    private function statusLine(): string
    {
        // [review console-admin-026] raw body line under the table: clamped at
        // build time so a long locale hint can never wrap and steal a row.
        if ($this->busy) {
            return Chrome::clampLine('  ' . Lang::t('admin.chrome.working'), $this->cols);
        }

        return Chrome::clampLine(
            $this->selected === self::TONE_MAPPING_SECTION
                ? Lang::t('admin.transcoding.hint_edit_tone')
                : Lang::t('admin.transcoding.hint_accel_readonly'),
            $this->cols
        );
    }

    private function viewportRows(): int
    {
        return max(1, Chrome::bodyHeight($this->rows) - 4);
    }

    // ---- breadcrumb ----------------------------------------------------

    public function crumbLabel(): string
    {
        return Lang::t('adminmenu.transcoding');
    }

    public function withCrumbs(array $trail): static
    {
        $next = clone $this;
        $next->crumbs = $trail;

        return $next;
    }
}
