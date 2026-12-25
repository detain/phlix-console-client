<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Screen;

use Phlix\Console\I18n\Lang;
use Phlix\Console\Msg\OpenLoginMsg;
use Phlix\Console\Msg\SubmitRegisterMsg;
use Phlix\Console\Ui\Chrome;
use SugarCraft\Core\Cmd;
use SugarCraft\Core\Model;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Core\SubscriptionCapable;
use SugarCraft\Forms\Field\Input;
use SugarCraft\Forms\Form;
use SugarCraft\Forms\TextInput\ValidateOn;

/**
 * New account registration form. On submit it emits {@see SubmitRegisterMsg}
 * (the App runs the async registration) and shows a "creating account" state
 * that ignores further input until the result arrives. Esc returns to login.
 *
 * As with {@see LoginScreen}, the embedded Form's submit/abort Cmd::quit() is
 * intercepted and replaced with a navigation intent.
 */
final class RegisterScreen implements Model, Themed, CapturesSlash, TakesModifierChords
{
    use SubscriptionCapable;
    use ThemedScreen;

    public function __construct(
        public readonly Form $form,
        public readonly ?string $error = null,
        public readonly bool $submitting = false,
        public readonly int $cols = 80,
        public readonly int $rows = 24,
        // True when the active server URL is plain http [M-CONSOLE-52] — the
        // plaintext registration form must not be silent about it.
        public readonly bool $insecureServer = false,
    ) {
    }

    public static function create(?string $error = null, int $cols = 80, int $rows = 24, bool $insecureServer = false): self
    {
        return new self(self::buildForm($cols), $error, false, $cols, $rows, $insecureServer);
    }

    /**
     * Editable window that fits the frame [review console screens-053]: the
     * Chrome content panel is cols-4 cells and each input line carries the
     * 2-cell '> ' prompt plus one cell for the cursor, leaving cols-7 for
     * the value — an uncapped value would render in full and have its tail
     * (caret included) silently clipped by the frame.
     */
    private static function inputWidth(int $cols): int
    {
        return max(8, $cols - 7);
    }

    private static function buildForm(int $cols): Form
    {
        $width = self::inputWidth($cols);

        // [review console screens-038] sugar-forms timing belt: the required
        // chain runs on blur/submit, never per keystroke, so clearing a field
        // mid-edit cannot paint '! Value is required' while the caret is
        // still in it. First paint stays clean (attach never evaluates).
        return Form::new(
            Input::new('username')->withTitle(Lang::t('auth.field_username'))->withWidth($width)->validateOn(ValidateOn::Blur)->required(),
            Input::new('email')->withTitle(Lang::t('auth.field_email'))->withWidth($width)->validateOn(ValidateOn::Blur)->required(),
            Input::new('password')->withTitle(Lang::t('auth.field_password'))->withPassword()->withWidth($width)->validateOn(ValidateOn::Blur)->required(),
        );
    }

    /**
     * Re-aim the input windows for a new terminal width [review console
     * screens-053] — carried fields keep their typed values and focus; the
     * form frozen mid-signup is passed through untouched.
     */
    private function resizedForm(int $cols): Form
    {
        if ($this->submitting) {
            return $this->form;
        }

        $width   = self::inputWidth($cols);
        $focused = $this->form->focusedField();
        $fields  = [];
        foreach ($this->form->activeFields() as $field) {
            $fields[] = $field instanceof Input ? $field->withWidth($width) : $field;
        }

        $form = Form::new(...$fields);

        return $focused !== null ? $form->withFocus($focused->key()) : $form;
    }

    public function init(): ?\Closure
    {
        return $this->form->init();
    }

    public function update(Msg $msg): array
    {
        if ($msg instanceof WindowSizeMsg) {
            return [new self($this->resizedForm($msg->cols), $this->error, $this->submitting, $msg->cols, $msg->rows, $this->insecureServer), null];
        }

        // Freeze input while a registration request is in flight.
        if ($this->submitting) {
            return [$this, null];
        }

        /** @var array{0: Form, 1: ?\Closure} $result sugar-forms' Form::update inherits Model's loose `:array` return, so narrow it. */
        $result = $this->form->update($msg);
        [$form, $cmd] = $result;

        if ($form->isAborted()) {
            return [$this, Cmd::send(new OpenLoginMsg())];
        }

        if ($form->isSubmitted()) {
            $submit = new SubmitRegisterMsg(
                $form->getString('username'),
                $form->getString('email'),
                $form->getString('password'),
            );

            return [new self($form, null, true, $this->cols, $this->rows, $this->insecureServer), Cmd::send($submit)];
        }

        return [new self($form, $this->error, false, $this->cols, $this->rows, $this->insecureServer), $cmd];
    }

    public function view(): string
    {
        $lines = [Lang::t('auth.signup_heading'), ''];
        // Same law as LoginScreen [review console__secaudit, M-CONSOLE-52]:
        // signup credentials over http are as exposed as login ones.
        if ($this->insecureServer) {
            $lines[] = '  ' . Lang::t('auth.insecure_warning');
            $lines[] = '';
        }
        if ($this->submitting) {
            $lines[] = '  ' . Lang::t('auth.signup_progress');
            $lines[] = '';
        } elseif ($this->error !== null) {
            $lines[] = '  ' . Chrome::errorLine($this->error, $this->cols, $this->theme());
            $lines[] = '';
        }
        $body = implode("\n", $lines) . $this->form->view();

        return Chrome::frame(Lang::t('auth.signup_title'), $body, Lang::t('auth.signup_footer'), $this->cols, $this->rows, theme: $this->theme());
    }
}
