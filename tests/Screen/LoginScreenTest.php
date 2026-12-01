<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Screen;

use Phlix\Console\Msg\SubmitLoginMsg;
use Phlix\Console\Screen\CapturesSlash;
use Phlix\Console\Screen\LoginScreen;
use Phlix\Console\Screen\RegisterScreen;
use PHPUnit\Framework\TestCase;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Model;
use SugarCraft\Core\Msg\KeyMsg;
use Phlix\Console\Msg\RequestQuitMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Core\Util\Width;

final class LoginScreenTest extends TestCase
{
    private function type(Model $model, string $text): Model
    {
        foreach (mb_str_split($text) as $ch) {
            [$model] = $model->update(new KeyMsg(KeyType::Char, $ch));
        }

        return $model;
    }

    private function fillAndSubmit(): array
    {
        $screen = $this->type(LoginScreen::create(), 'joe');
        [$screen] = $screen->update(new KeyMsg(KeyType::Tab));   // → password
        $screen = $this->type($screen, 'secret');

        return $screen->update(new KeyMsg(KeyType::Enter));      // submit
    }

    public function testCapturesSlashSoTheAppNeverHijacksColonOrSlash(): void
    {
        // Belt-and-suspenders to the auth gate: `:`/`/` are typed into the
        // credentials, never stolen by the palette / global search.
        self::assertInstanceOf(CapturesSlash::class, LoginScreen::create());
    }

    public function testTypingColonAndSlashIntoTheUsernameReachesTheInput(): void
    {
        $screen = $this->type(LoginScreen::create(), 'a:b/c');
        [$screen] = $screen->update(new KeyMsg(KeyType::Tab));   // → password
        $screen = $this->type($screen, 'secret');

        [, $cmd] = $screen->update(new KeyMsg(KeyType::Enter));

        self::assertInstanceOf(\Closure::class, $cmd);
        $msg = $cmd();
        self::assertInstanceOf(SubmitLoginMsg::class, $msg);
        self::assertSame('a:b/c', $msg->username, 'the `:` and `/` typed into the form');
    }

    public function testSubmitEmitsLoginMsgAndEntersSubmittingState(): void
    {
        [$screen, $cmd] = $this->fillAndSubmit();

        self::assertInstanceOf(\Closure::class, $cmd);
        $msg = $cmd();
        self::assertInstanceOf(SubmitLoginMsg::class, $msg);
        self::assertSame('joe', $msg->username);
        self::assertSame('ecret', $msg->password);

        self::assertInstanceOf(LoginScreen::class, $screen);
        self::assertTrue($screen->submitting);
    }

    public function testSubmittingStateIgnoresFurtherInput(): void
    {
        [$screen] = $this->fillAndSubmit();

        [$next, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'x'));

        self::assertSame($screen, $next, 'input is frozen while signing in');
        self::assertNull($cmd);
    }

    public function testEscQuits(): void
    {
        [, $cmd] = LoginScreen::create()->update(new KeyMsg(KeyType::Escape));

        // CU-001 [review console__qa m3]: abort/quit routes through the App's
        // RequestQuitMsg chokepoint, never the bare teardown-skipping QuitMsg.
        self::assertInstanceOf(RequestQuitMsg::class, $cmd());
    }

    public function testResizeUpdatesDimensions(): void
    {
        [$next] = LoginScreen::create()->update(new WindowSizeMsg(100, 30));
        self::assertInstanceOf(LoginScreen::class, $next);

        self::assertSame(100, $next->cols);
        self::assertSame(30, $next->rows);
    }

    public function testSubmittingViewShowsProgress(): void
    {
        [$screen] = $this->fillAndSubmit();

        self::assertTrue($screen->submitting);
        self::assertStringContainsString('Signing in', $screen->view());
    }

    public function testViewRendersErrorWhenPresent(): void
    {
        $view = LoginScreen::create('Invalid username or password.')->view();

        self::assertStringContainsString('Sign in', $view);
        self::assertStringContainsString('Invalid username or password.', $view);
    }

    /**
     * [review console screens-053] On a 42-col terminal the uncapped sugar-forms
     * input renders the whole value and the Chrome frame silently clips its
     * tail — text and caret alike — past the right border. Pin: every form
     * line at 42 cols fits the frame's content budget (cols - 4). Red on the
     * parent: the value lines measured 42 and 43 cells against the 38-cell
     * budget (probe on the uncapped fields).
     */
    public function testNarrowTerminalFormRowsFitTheFrameBudget(): void
    {
        $screen = $this->type(LoginScreen::create(cols: 42, rows: 24), str_repeat('x', 40));
        [$screen] = $screen->update(new KeyMsg(KeyType::Tab));   // → password
        $screen = $this->type($screen, str_repeat('y', 40));
        self::assertInstanceOf(LoginScreen::class, $screen);

        foreach (explode("\n", $screen->form->view()) as $line) {
            self::assertLessThanOrEqual(38, Width::string($line), "form line escapes the 42-col frame: {$line}");
        }
    }

    /**
     * [review console screens-053] A live resize to 42 cols must re-aim the
     * input windows: lines back inside the budget, typed text intact, and the
     * caret still on the field the user was editing.
     */
    public function testNarrowResizeReaimsTheInputWindows(): void
    {
        $screen = $this->type(LoginScreen::create(cols: 80, rows: 24), str_repeat('x', 60));
        [$screen] = $screen->update(new KeyMsg(KeyType::Tab));   // → password
        $screen = $this->type($screen, str_repeat('y', 60));
        self::assertInstanceOf(LoginScreen::class, $screen);

        [$next] = $screen->update(new WindowSizeMsg(42, 24));
        self::assertInstanceOf(LoginScreen::class, $next);

        foreach (explode("\n", $next->form->view()) as $line) {
            self::assertLessThanOrEqual(38, Width::string($line), "after resize to 42 cols: {$line}");
        }

        self::assertSame(str_repeat('x', 60), $next->form->getString('username'), 'a resize must not drop typed text');
        $focused = $next->form->focusedField();
        self::assertNotNull($focused);
        self::assertSame('password', $focused->key(), 'the caret stays on the field being edited');
    }

    /** [review console screens-053] Same law for the registration form. */
    public function testRegisterNarrowTerminalFormRowsFitTheFrameBudget(): void
    {
        $screen = $this->type(RegisterScreen::create(cols: 42, rows: 24), str_repeat('u', 40));
        [$screen] = $screen->update(new KeyMsg(KeyType::Tab));   // → email
        $screen = $this->type($screen, str_repeat('m', 40));
        [$screen] = $screen->update(new KeyMsg(KeyType::Tab));   // → password
        $screen = $this->type($screen, str_repeat('p', 40));
        self::assertInstanceOf(RegisterScreen::class, $screen);

        foreach (explode("\n", $screen->form->view()) as $line) {
            self::assertLessThanOrEqual(38, Width::string($line), "form line escapes the 42-col frame: {$line}");
        }
    }
}
