<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Screen;

use Phlix\Console\I18n\Lang;
use Phlix\Console\Msg\OpenRegisterMsg;
use Phlix\Console\Msg\RequestQuitMsg;
use Phlix\Console\Msg\SubmitLoginMsg;
use Phlix\Console\Ui\Chrome;
use SugarCraft\Core\Cmd;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Model;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Core\SubscriptionCapable;
use SugarCraft\Forms\Field\Input;
use SugarCraft\Forms\Form;

/**
 * Username + password login form. On submit it emits {@see SubmitLoginMsg}
 * (the App runs the async login) and shows a "signing in" state that ignores
 * further input until the result arrives. Esc quits.
 *
 * As with {@see ServerScreen}, the embedded Form's submit/abort Cmd::quit() is
 * intercepted and replaced with a navigation intent.
 */
final class LoginScreen implements Model, Themed, CapturesSlash, TakesModifierChords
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
        // plaintext credential form must not be silent about it.
        public readonly bool $insecureServer = false,
    ) {
    }

    public static function create(?string $error = null, int $cols = 80, int $rows = 24, bool $insecureServer = false, string $prefillUsername = ''): self
    {
        return new self(self::buildForm($cols, $prefillUsername), $error, false, $cols, $rows, $insecureServer);
    }

    /**
     * Editable window that fits the frame [review console screens-053]: the
     * Chrome content panel is cols-4 cells and each input line carries the
     * 2-cell '> ' prompt plus one cell for the cursor, leaving cols-7 for
     * the value. Without a cap an uncapped value renders in full and the
     * frame silently clips its tail — caret and text alike can sit beyond
     * the visible border.
     */
    private static function inputWidth(int $cols): int
    {
        return max(8, $cols - 7);
    }

    private static function buildForm(int $cols, string $prefillUsername = ''): Form
    {
        $width    = self::inputWidth($cols);
        $username = Input::new('username')->withTitle(Lang::t('auth.field_username'))->withWidth($width);
        if ($prefillUsername !== '') {
            // [review console m49] a failed sign-in must not make the user
            // retype the part they got right — the username is not secret.
            $username = $username->withValue($prefillUsername);
        }

        return Form::new(
            $username->required(),
            Input::new('password')->withTitle(Lang::t('auth.field_password'))->withPassword()->withWidth($width)->required(),
        );
    }

    /**
     * Re-aim the input windows for a new terminal width [review console
     * screens-053] — carried fields keep their typed values and focus; the
     * form frozen mid-sign-in is passed through untouched.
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

        // 's' → go to the registration screen.
        if ($msg instanceof KeyMsg && $msg->type === KeyType::Char && $msg->rune === 's' && !$msg->ctrl) {
            return [$this, Cmd::send(new OpenRegisterMsg())];
        }

        // Freeze input while a login request is in flight.
        if ($this->submitting) {
            return [$this, null];
        }

        /** @var array{0: Form, 1: ?\Closure} $result sugar-forms' Form::update inherits Model's loose `:array` return, so narrow it. */
        $result = $this->form->update($msg);
        [$form, $cmd] = $result;

        if ($form->isAborted()) {
            // Route the abort through the App's quit chokepoint [review
            // console__qa m3]: teardownForExit must run on every quit path.
            return [$this, Cmd::send(new RequestQuitMsg())];
        }

        if ($form->isSubmitted()) {
            $submit = new SubmitLoginMsg($form->getString('username'), $form->getString('password'));

            return [new self($form, null, true, $this->cols, $this->rows, $this->insecureServer), Cmd::send($submit)];
        }

        return [new self($form, $this->error, false, $this->cols, $this->rows, $this->insecureServer), $cmd];
    }

    public function view(): string
    {
        $lines = [Lang::t('auth.signin_heading'), ''];
        // The credential form must say what the transport means [review
        // console__secaudit, M-CONSOLE-52]: on an http server the password
        // typed below crosses the wire unencrypted.
        if ($this->insecureServer) {
            $lines[] = '  ' . Lang::t('auth.insecure_warning');
            $lines[] = '';
        }
        if ($this->submitting) {
            $lines[] = '  ' . Lang::t('auth.signin_progress');
            $lines[] = '';
        } elseif ($this->error !== null) {
            $lines[] = '  ' . Chrome::errorLine($this->error, $this->cols, $this->theme());
            $lines[] = '';
        }
        $body = implode("\n", $lines) . $this->form->view();

        return Chrome::frame(Lang::t('auth.signin_title'), $body, Lang::t('auth.signin_footer'), $this->cols, $this->rows, theme: $this->theme());
    }
}
