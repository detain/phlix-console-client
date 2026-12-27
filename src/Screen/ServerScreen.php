<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Screen;

use Phlix\Console\Config\Config;
use Phlix\Console\I18n\Lang;
use Phlix\Console\Msg\RequestQuitMsg;
use Phlix\Console\Msg\SubmitServerMsg;
use Phlix\Console\Ui\Chrome;
use SugarCraft\Core\Cmd;
use SugarCraft\Core\Model;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\SubscriptionCapable;
use SugarCraft\Forms\Field\Input;
use SugarCraft\Forms\Form;
use SugarCraft\Forms\TextInput\ValidateOn;

/**
 * First-run wizard: a one-field sugar-forms form asking for the Phlix server
 * URL. On submit it emits {@see SubmitServerMsg} (the App persists + proceeds);
 * Esc quits.
 *
 * The embedded Form returns Cmd::quit() on submit/abort (it's built to run as a
 * standalone Program); this screen intercepts that and substitutes its own
 * navigation intent so the app doesn't exit.
 */
final class ServerScreen implements Model, Themed, CapturesSlash, TakesModifierChords
{
    use SubscriptionCapable;
    use ThemedScreen;

    /**
     * The last raw-literal home of the empty-URL sentence, kept only for the
     * App submit chokepoint's belt guard. The wizard and the ServersScreen
     * add-form now speak the catalog key `server.invalid_url` — the shipped
     * imperative the shape gate already used [review console__screens-033 /
     * S-screens-22; the voice law of console__writer #10 + #15 / CU-035 +
     * CU-039 moves into the catalog value with the adoption].
     * UserSentenceSingleSourceTest pins this literal at exactly one src/ home
     * until the App belt adopts the key in turn.
     */
    public const EMPTY_URL_ERROR = 'Enter a server URL.';

    public function __construct(
        public readonly Form $form,
        public readonly ?string $error = null,
        public readonly int $cols = 80,
        public readonly int $rows = 24,
    ) {
    }

    public static function create(?string $error = null, int $cols = 80, int $rows = 24): self
    {
        return new self(self::buildForm($cols), $error, $cols, $rows);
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
        // chain runs on blur/submit, never per keystroke — the submit gate
        // (revalidate) is unconditional, so an empty submit still surfaces
        // the row; clearing the field mid-edit no longer paints it while the
        // caret is still in it. First paint stays clean (attach never
        // evaluates).
        return Form::new(
            Input::new('server')
                ->withTitle(Lang::t('server.field_title'))
                ->withPlaceholder('https://host:8096')
                ->withWidth($width)
                ->validateOn(ValidateOn::Blur)
                ->required(),
        );
    }

    /**
     * Re-aim the input window for a new terminal width [review console
     * screens-041 / S-screens-039] — the wizard used to keep the form it was
     * built with, so a resize left the value window frozen at the old width
     * and its tail spilled across the frame border. The carried field keeps
     * its typed value and the caret keeps its focus.
     */
    private function resizedForm(int $cols): Form
    {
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
            return [new self($this->resizedForm($msg->cols), $this->error, $msg->cols, $msg->rows), null];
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
            $url = Config::normalizeUrl($form->getString('server'));
            if ($url === '') {
                $fresh = self::buildForm($this->cols);
                return [new self($fresh, Lang::t('server.invalid_url'), $this->cols, $this->rows), $fresh->init()];
            }

            // Shape gate [review console__qa m-2, M-CONSOLE-50]: a URL that
            // cannot exist must not be persisted + advanced past — the wizard
            // would announce "Connecting…" and land on Login for a host that is
            // structurally impossible (5k chars, emoji, spaces). Reachability
            // stays a sign-in-time concern (that failure UX is already fast and
            // clear); this gate only enforces the shape law at the boundary.
            if (!Config::isPlausibleServerUrl($url)) {
                return [
                    new self($form, Lang::t('server.invalid_url'), $this->cols, $this->rows),
                    null,
                ];
            }

            return [new self($form, null, $this->cols, $this->rows), Cmd::send(new SubmitServerMsg($url))];
        }

        // When Enter is pressed on an empty required field, isSubmitted() is false
        // because the form hasn't received any input yet. Catch this case to show
        // the validation error rather than silently ignoring the submit attempt.
        if ($msg instanceof KeyMsg && $msg->type === KeyType::Enter && trim($form->getString('server')) === '') {
            $fresh = self::buildForm($this->cols);
            return [new self($fresh, Lang::t('server.invalid_url'), $this->cols, $this->rows), $fresh->init()];
        }

        return [new self($form, $this->error, $this->cols, $this->rows), $cmd];
    }

    public function view(): string
    {
        $lines = [Lang::t('server.heading'), ''];
        if ($this->error !== null) {
            $lines[] = '  ' . Chrome::errorLine($this->error, $this->cols, $this->theme());
            $lines[] = '';
        }
        // Live insecure warning [review console__secaudit, M-CONSOLE-52]: an
        // explicitly typed http:// URL is accepted (LAN/dev reality) but the
        // form says out loud what it means for the credentials about to move.
        $typed = Config::normalizeUrl($this->form->getString('server'));
        if ($typed !== '' && Config::isInsecureUrl($typed)) {
            $lines[] = '  ' . Lang::t('server.insecure_typed');
            $lines[] = '';
        }
        $body = implode("\n", $lines) . $this->form->view();

        return Chrome::frame(Lang::t('server.title'), $body, Lang::t('server.footer'), $this->cols, $this->rows, theme: $this->theme());
    }
}
