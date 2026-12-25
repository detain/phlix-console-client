<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Screen;

use Phlix\Console\Screen\LoginScreen;
use Phlix\Console\Screen\RegisterScreen;
use Phlix\Console\Screen\ServerScreen;
use PHPUnit\Framework\TestCase;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Model;
use SugarCraft\Core\Msg\KeyMsg;

/**
 * [review console screens-038 / -040] The required-field timing law: a
 * '! Value is required' row is a verdict about what the user LEFT undone or
 * what they TRIED to submit — never a shout at an empty box they have not
 * visited, and never a row that repaints mid-edit while the caret is still
 * in the field. The belt is the vendored sugar-forms capability
 * (`Field\Input::validateOn(ValidateOn::Blur)`, ordered BEFORE `required()`
 * so the attach reads the deferred timing): the Field-level chain runs on
 * blur() and on the submit gate's revalidate(), not per keystroke.
 *
 * Red on the parent shape: clearing a field painted the row immediately
 * (per-keystroke validation under the None default), while Tab away from a
 * never-touched empty field painted NOTHING — blur only runs the deferred
 * chain when the timing says Blur. Both halves are pinned below.
 */
final class RequiredErrorsTimingTest extends TestCase
{
    private const ROW = '! Value is required';

    private function type(Model $model, string $text): Model
    {
        foreach (mb_str_split($text) as $ch) {
            [$model] = $model->update(new KeyMsg(KeyType::Char, $ch));
        }

        return $model;
    }

    private function clear(Model $model, int $chars): Model
    {
        for ($i = 0; $i < $chars; $i++) {
            [$model] = $model->update(new KeyMsg(KeyType::Backspace));
        }

        return $model;
    }

    /** @return int count of inline required rows in the frame */
    private function requiredRows(string $view): int
    {
        return substr_count($view, self::ROW);
    }

    public function testFirstPaintOfEveryAuthScreenShowsNoRequiredRows(): void
    {
        // The acceptance's first clause: an untouched empty field is not an
        // error the user has earned yet — zero rows on frame one.
        self::assertSame(0, $this->requiredRows(LoginScreen::create()->view()), 'LoginScreen first paint');
        self::assertSame(0, $this->requiredRows(RegisterScreen::create()->view()), 'RegisterScreen first paint');
        self::assertSame(0, $this->requiredRows(ServerScreen::create()->view()), 'ServerScreen first paint');
    }

    public function testFailedSignInPrefillPaintsNoRequiredRows(): void
    {
        // [review console m49] carry arm: the pre-filled username is a real
        // value, and the untouched empty password still earns no row.
        $screen = LoginScreen::create('Invalid username or password.', 80, 24, 'alice');

        self::assertSame(0, $this->requiredRows($screen->view()));
        self::assertSame('alice', $screen->form->getString('username'), 'the carried username is the submitted value');
    }

    public function testClearingAFieldMidEditPaintsNoRequiredRowWhileFocused(): void
    {
        // The belt's own face: the row is deferred to blur/submit, so typing
        // and deleting never paints it at the caret. (Red on the parent:
        // per-keystroke validation showed 'Value is required' the moment the
        // last character was erased.)
        $screen = $this->clear($this->type(LoginScreen::create(), 'abc'), 3);

        self::assertSame(
            0,
            $this->requiredRows($screen->view()),
            'mid-edit clear stays quiet while the caret is in the field'
        );
    }

    public function testBlurThenEmptySurfacesTheRequiredRowOnLogin(): void
    {
        $screen = $this->clear($this->type(LoginScreen::create(), 'abc'), 3);

        [$screen] = $screen->update(new KeyMsg(KeyType::Tab)); // blur username → password

        self::assertInstanceOf(LoginScreen::class, $screen);
        self::assertSame(1, $this->requiredRows($screen->view()), 'leaving the emptied field posts its verdict');
    }

    public function testBlurThenEmptySurfacesTheRequiredRowOnRegister(): void
    {
        $screen = $this->clear($this->type(RegisterScreen::create(), 'al'), 2);

        [$screen] = $screen->update(new KeyMsg(KeyType::Tab)); // blur username → email

        self::assertInstanceOf(RegisterScreen::class, $screen);
        self::assertSame(1, $this->requiredRows($screen->view()));
    }

    public function testSubmitWithEmptyFieldsSurfacesEveryRequiredRowOnLogin(): void
    {
        // Enter past the last field is the submit gate: revalidate() is
        // unconditional, so both empty fields answer.
        $screen = LoginScreen::create();
        [$screen] = $screen->update(new KeyMsg(KeyType::Tab)); // username → password
        [$screen] = $screen->update(new KeyMsg(KeyType::Enter));

        self::assertInstanceOf(LoginScreen::class, $screen);
        self::assertFalse($screen->submitting, 'an empty form never submits');
        self::assertSame(2, $this->requiredRows($screen->view()));
    }

    public function testSubmitWithEmptyFieldsSurfacesEveryRequiredRowOnRegister(): void
    {
        $screen = RegisterScreen::create();
        [$screen] = $screen->update(new KeyMsg(KeyType::Tab)); // username → email
        [$screen] = $screen->update(new KeyMsg(KeyType::Tab)); // email → password
        [$screen] = $screen->update(new KeyMsg(KeyType::Enter));

        self::assertInstanceOf(RegisterScreen::class, $screen);
        self::assertFalse($screen->submitting);
        self::assertSame(3, $this->requiredRows($screen->view()));
    }

    public function testServerScreenSubmitWithEmptyStillRefuses(): void
    {
        // The wizard is a one-field form: Tab cannot blur it (there is
        // nowhere to go) and Enter-empty is answered by the screen's own
        // belt — the same refusal sentence the shape gate gives.
        $screen = ServerScreen::create();

        [$next, $cmd] = $screen->update(new KeyMsg(KeyType::Enter));

        self::assertInstanceOf(ServerScreen::class, $next);
        self::assertNotNull($next->error, 'the empty submit still earns its refusal');
        self::assertStringContainsString('Enter a valid server URL', $next->view());
        if ($cmd !== null) {
            self::assertNotInstanceOf(\Phlix\Console\Msg\SubmitServerMsg::class, $cmd());
        }
    }
}
