<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Ui;

use Closure;
use Phlix\Console\Ui\EmbeddedForm;
use PHPUnit\Framework\TestCase;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Forms\Field\Input;
use SugarCraft\Forms\Field\Select;
use SugarCraft\Forms\Form;

/**
 * [fix phlix-console-admin-023] The EmbeddedForm concern's two laws, pinned
 * on a real sugar-forms model rather than through a screen harness.
 *
 *  1. Quit interception: Esc resolves the form to aborted with
 *     Cmd::quit(); the concern maps that arm to a null command so a screen
 *     closing its embedded form never bubbles sugar-forms' quit to the App
 *     (which would tear down the whole program). Enter on a valid last
 *     field resolves to submitted the same way — the state carries, the
 *     quit never does.
 *  2. Rebuild-on-invalid: Enter on a required field that is still empty
 *     does NOT resolve — the state stays 'editing', the rebuilt model
 *     carries the surfaced error, and the focus-move command is forwarded
 *     so the cursor lands on the erroring field.
 *
 * The `/`/`:` gate answer (CU-007) rides the same seam: isEditingText()
 * reads every slot of embeddedForms(), so a focused Input anywhere in the
 * screen's embedded surfaces reports true, and Select/Toggle focus or a
 * closed (null) form report false.
 */
final class EmbeddedFormTest extends TestCase
{
    public function testAFocusedInputMakesTheScreenReportEditingText(): void
    {
        $host = new EmbeddedFormTestHost();
        $host->open(Form::new(Input::new('url')->withTitle('URL')->required()));

        self::assertTrue($host->isEditingText(), 'printable keys belong to a focused text field [CU-007]');
    }

    public function testAClosedFormSlotIsNotEditingText(): void
    {
        $host = new EmbeddedFormTestHost();
        $host->open(null);

        self::assertFalse($host->isEditingText(), 'no embedded form means the shortcuts belong to the App');
    }

    public function testASelectOnlyFormIsNotEditingText(): void
    {
        $host = new EmbeddedFormTestHost();
        $host->open(Form::new(Select::new('mode')->withTitle('Mode')->withOptions('none', 'auto')));

        self::assertFalse($host->isEditingText(), 'a Select eats arrows, not printables — the gate stays live');
    }

    public function testTheSecondEmbeddedSlotDrivesTheAnswerToo(): void
    {
        $host = new EmbeddedFormTestHost();
        $host->open(
            Form::new(Select::new('mode')->withTitle('Mode')->withOptions('none', 'auto')),
            Form::new(Input::new('label')->withTitle('Label')),
        );

        self::assertTrue($host->isEditingText(), 'any focused Input in the catalog answers true (the Backup/Profiles multi-slot law)');
    }

    public function testEscapeResolvesToAbortAndSwallowsTheQuitCommand(): void
    {
        $host = new EmbeddedFormTestHost();
        $form = Form::new(Input::new('url')->withTitle('URL')->required());

        [$state, $next, $cmd] = $host->drive(new KeyMsg(KeyType::Escape), $form);

        self::assertSame('abort', $state);
        self::assertInstanceOf(Form::class, $next);
        self::assertTrue($next->isAborted(), 'Esc resolves the sugar-forms model as it always did');
        self::assertNull($cmd, 'the quit bubble is intercepted — the screen keeps driving');
    }

    public function testSubmitResolvesToSubmitAndSwallowsTheQuitCommand(): void
    {
        $host = new EmbeddedFormTestHost();
        $form = Form::new(Input::new('url')->withTitle('URL')->withValue('https://example.test/x'));

        [$state, $next, $cmd] = $host->drive(new KeyMsg(KeyType::Enter), $form);

        self::assertSame('submit', $state);
        self::assertInstanceOf(Form::class, $next);
        self::assertTrue($next->isSubmitted(), 'a valid last field resolves the form as it always did');
        self::assertNull($cmd, 'the quit bubble is intercepted on the submit arm too');
    }

    public function testAnInvalidSubmitOnTheFocusedFieldStillStaysEditing(): void
    {
        $host = new EmbeddedFormTestHost();
        $form = Form::new(Input::new('url')->withTitle('URL')->required());

        [$state, $next, $cmd] = $host->drive(new KeyMsg(KeyType::Enter), $form);

        self::assertSame('editing', $state);
        self::assertInstanceOf(Form::class, $next);
        self::assertFalse($next->isSubmitted(), 'the required validator gates the submit — the form rebuilds with its error, and the error already sits under the cursor so there is nowhere to send it');
        self::assertNull($cmd);
    }

    public function testAnInvalidSubmitHandsTheCursorToTheErroringField(): void
    {
        $host = new EmbeddedFormTestHost();
        $form = Form::new(
            Input::new('url')->withTitle('URL')->required(),
            Input::new('note')->withTitle('Note'),
        );

        // Enter is only a submit on the LAST interactive field; on the first
        // of two it just advances focus — the rebuild case starts there.
        [$state, $onNote] = $host->drive(new KeyMsg(KeyType::Enter), $form);
        self::assertSame('editing', $state);

        [$gated, $rebuilt, $cmd] = $host->drive(new KeyMsg(KeyType::Enter), $onNote);

        self::assertSame('editing', $gated);
        self::assertInstanceOf(Form::class, $rebuilt);
        self::assertFalse($rebuilt->isSubmitted(), 'the empty required URL holds the submit open at the last group');
        self::assertInstanceOf(Closure::class, $cmd, 'the blur/focus command rides along so the cursor lands on the erroring field');
    }

    public function testAnUnresolvedKeyStaysEditingAndForwardsItsCommand(): void
    {
        $host = new EmbeddedFormTestHost();
        $form = Form::new(Input::new('url')->withTitle('URL')->required());

        [$state, $next, $cmd] = $host->drive(new KeyMsg(KeyType::Char, 'x'), $form);

        self::assertSame('editing', $state);
        self::assertInstanceOf(Form::class, $next);
        self::assertFalse($next->isAborted());
        self::assertFalse($next->isSubmitted());
        self::assertIsNullableClosure($cmd);
    }

    private function assertIsNullableClosure(mixed $cmd): void
    {
        self::assertTrue($cmd === null || $cmd instanceof Closure, 'unresolved keys forward whatever command the field asks for');
    }
}

/**
 * Fixture host: the minimal screen shape the concern drives for — an
 * embedded-form catalog plus a public door onto the trait's private
 * skeleton, exactly the seam the admin screens stand on.
 */
final class EmbeddedFormTestHost
{
    use EmbeddedForm;

    private ?Form $first = null;

    private ?Form $second = null;

    public function open(?Form $first, ?Form $second = null): void
    {
        $this->first = $first;
        $this->second = $second;
    }

    /**
     * @return list<?Form>
     */
    protected function embeddedForms(): array
    {
        return [$this->first, $this->second];
    }

    /**
     * @return array{0: 'abort'|'submit'|'editing', 1: Form, 2: ?Closure}
     */
    public function drive(Msg $msg, Form $form): array
    {
        return $this->updateEmbeddedForm($msg, $form);
    }
}
