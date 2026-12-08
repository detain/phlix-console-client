<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Screen;

use Phlix\Console\Msg\OpenLoginMsg;
use Phlix\Console\Msg\SubmitRegisterMsg;
use Phlix\Console\Screen\RegisterScreen;
use PHPUnit\Framework\TestCase;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Model;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;

/**
 * [review console screens-045] The create-account state machine had zero
 * coverage: no test file drove SubmitRegisterMsg at all (only the insecure-
 * banner arm was exercised elsewhere). These are the three arms of
 * RegisterScreen::update(): submit (emit the msg and enter the in-flight
 * freeze), freeze (further input is inert until the App settles the request),
 * abort (Esc returns to login instead of quitting, replacing the embedded
 * form's own Cmd::quit with a navigation intent), plus the resize law that
 * the form frozen mid-signup passes through untouched.
 */
final class RegisterScreenTest extends TestCase
{
    private function type(Model $model, string $text): Model
    {
        foreach (mb_str_split($text) as $ch) {
            [$model] = $model->update(new KeyMsg(KeyType::Char, $ch));
        }

        return $model;
    }

    /** Fill username → email → password (Tab between fields) and press Enter. */
    private function fillAndSubmit(): array
    {
        $screen = $this->type(RegisterScreen::create(), 'alice');
        [$screen] = $screen->update(new KeyMsg(KeyType::Tab));   // → email
        $screen = $this->type($screen, 'alice@example.test');
        [$screen] = $screen->update(new KeyMsg(KeyType::Tab));   // → password
        $screen = $this->type($screen, 'hunter2');

        return $screen->update(new KeyMsg(KeyType::Enter));      // submit
    }

    public function testSubmitEmitsRegisterMsgWithTheTypedValues(): void
    {
        [$screen, $cmd] = $this->fillAndSubmit();

        self::assertInstanceOf(\Closure::class, $cmd, 'a completed form submits on Enter');
        $msg = $cmd();
        self::assertInstanceOf(SubmitRegisterMsg::class, $msg);
        self::assertSame('alice', $msg->username);
        self::assertSame('alice@example.test', $msg->email);
        self::assertSame('hunter2', $msg->password, 'the password field keeps every typed character');

        self::assertInstanceOf(RegisterScreen::class, $screen);
        self::assertTrue($screen->submitting, 'submitting the form arms the in-flight freeze');
    }

    public function testSubmittingStateIgnoresFurtherInput(): void
    {
        [$frozen] = $this->fillAndSubmit();
        self::assertTrue($frozen->submitting);

        [$next, $cmd] = $frozen->update(new KeyMsg(KeyType::Char, 'x'));
        self::assertSame($frozen, $next, 'input is frozen while the registration request is in flight');
        self::assertNull($cmd, 'no second SubmitRegisterMsg can ride out of the frozen state');

        [, $enter] = $frozen->update(new KeyMsg(KeyType::Enter));
        self::assertNull($enter, 're-pressing Enter cannot double-submit');

        [, $esc] = $frozen->update(new KeyMsg(KeyType::Escape));
        self::assertNull($esc, 'the frozen form cannot abort to login behind the App');
    }

    public function testEscapeAbortsToLoginInsteadOfQuitting(): void
    {
        $screen = $this->type(RegisterScreen::create(), 'al');

        [$next, $cmd] = $screen->update(new KeyMsg(KeyType::Escape));

        self::assertNotNull($cmd, 'the embedded form quit is intercepted');
        self::assertInstanceOf(OpenLoginMsg::class, $cmd(), 'Esc returns to login, never quits the app');
        self::assertInstanceOf(RegisterScreen::class, $next);
        self::assertFalse($next->submitting, 'an aborted form is not a submitted one');
    }

    public function testEnterWithEmptyRequiredFieldsDoesNotSubmit(): void
    {
        $screen = $this->type(RegisterScreen::create(), 'alice');

        [$next, $cmd] = $screen->update(new KeyMsg(KeyType::Enter));

        self::assertInstanceOf(RegisterScreen::class, $next);
        self::assertFalse($next->submitting, 'an incomplete form surfaces field errors instead of submitting');
        self::assertNotInstanceOf(
            SubmitRegisterMsg::class,
            $cmd === null ? new \stdClass() : $cmd(),
            'no registration request leaves a half-filled form'
        );
    }

    public function testSubmittingResizePassesTheFrozenFormThrough(): void
    {
        [$frozen] = $this->fillAndSubmit();

        [$next, $cmd] = $frozen->update(new WindowSizeMsg(42, 24));

        self::assertInstanceOf(RegisterScreen::class, $next);
        self::assertSame(42, $next->cols);
        self::assertSame(24, $next->rows);
        self::assertNull($cmd);
        self::assertSame($frozen->form, $next->form, 'the form frozen mid-signup is re-aimed never, passed through untouched');
        self::assertTrue($next->submitting, 'the freeze survives the resize');
    }

    public function testLiveResizeKeepsTypedValuesAndFocus(): void
    {
        $screen = $this->type(RegisterScreen::create(cols: 80), 'alice');
        [$screen] = $screen->update(new KeyMsg(KeyType::Tab));   // → email
        $screen = $this->type($screen, 'a@b.test');

        [$next] = $screen->update(new WindowSizeMsg(42, 24));
        self::assertInstanceOf(RegisterScreen::class, $next);

        self::assertSame('alice', $next->form->getString('username'), 'a resize must not drop typed text');
        self::assertSame('a@b.test', $next->form->getString('email'));
        $focused = $next->form->focusedField();
        self::assertNotNull($focused);
        self::assertSame('email', $focused->key(), 'the caret stays on the field being edited');
    }

    public function testSubmittingViewDisclosesThePendingState(): void
    {
        [$frozen] = $this->fillAndSubmit();

        self::assertStringContainsString(
            'Creating account',
            $frozen->view(),
            'the frozen screen says so instead of looking dead'
        );
    }
}
