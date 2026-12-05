<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Ui;

use Closure;
use SugarCraft\Core\Msg;
use SugarCraft\Forms\Field\Input;
use SugarCraft\Forms\Form;

/**
 * Single-source for the embedded sugar-forms drive skeleton
 * [fix phlix-console-admin-023].
 *
 * Ten admin screens hand-carried the same quit-interception loop: drive
 * {@see Form::update()}, discard the Cmd::quit() that sugar-forms bubbles
 * on abort (Esc / Ctrl-C) or submit — the App owns the command and must not
 * tear the screen down — run the screen's own submit handler on
 * isSubmitted(), and rebuild the form through the screen's with*Form() on
 * every other message, including the Enter-validation-rejected arm that
 * keeps the form open and forwards its cursor command untouched. The CU-007
 * printable-key gate then re-spelled the same focus question
 * (`isEditingText()`) once per screen against its form properties.
 *
 * This trait collapses both halves: {@see updateEmbeddedForm()} is the
 * skeleton, {@see isEditingText()} answers the focus question once against
 * the {@see embeddedForms()} seam. The screens keep only their specific
 * arms — which state to enter on abort, what submit does, how to rebuild.
 *
 * INTERIM BY DESIGN. The long-term home for this skeleton is sugar-forms
 * itself: the upstream ask on sugarcraft/sugar-forms is to expose the
 * resolution hooks (Form::onSubmit() / Form::onAbort(), or an embedded()
 * view) so quit-interception lives beside the command that bubbles it. The
 * console only vendors that library, so the seam is flagged here, not
 * blocked on it — once it lands, embeddedForms()/updateEmbeddedForm() peel
 * into the vendor and the screens' state-branches collapse onto it.
 *
 * Census note for {@see \Phlix\Console\Tests\Unit\Screen\ScreenConcernSingleSourceTest}:
 * the trait file lives in src/Ui/, outside the src/Screen/ census, exactly
 * like the S-admin-18b precedent (Ui/ConfirmGate absorbed the gate copies'
 * withTyped bodies the same way). The accessor shape this concern uses is
 * the one already blessed inside src/Screen (S-admin-09's TracksActionBusy
 * actionBusy() accessor, LoadState's flag accessors); pinning an identical
 * accessor cohort is the guard's rotation law, not a drift to hand-vary.
 */
trait EmbeddedForm
{
    /**
     * The forms this screen currently embeds, in focus order; null for a
     * session that is closed. The seam {@see isEditingText()} reads — it
     * mirrors what each screen's drive loop already knows locally.
     *
     * @return list<?Form>
     */
    abstract protected function embeddedForms(): array;

    /**
     * [review console__a11y, CU-007] While an embedded form focuses a text
     * field, printable keys belong to the field, not to the App's `/`
     * search / `:` command gate. Screens declare the law through
     * {@see \Phlix\Console\Screen\HostsTextInput}; the App checks it before
     * capturing either shortcut.
     */
    public function isEditingText(): bool
    {
        foreach ($this->embeddedForms() as $form) {
            if ($form !== null && $form->focusedField() instanceof Input) {
                return true;
            }
        }

        return false;
    }

    /**
     * Drive one tick of an embedded sugar-form and sort the three outcomes
     * the screens kept re-spelling by hand.
     *
     * sugar-forms bubbles Cmd::quit() when the user aborts or submits; the
     * screen owns the app command, so the quit is intercepted here and the
     * state branch is returned instead. An Enter that validation rejected is
     * neither abort nor submit — that is the rebuild-on-invalid arm, whose
     * command (cursor blink, animations) is forwarded untouched while the
     * screen keeps the form open.
     *
     * @return array{0: 'abort'|'submit'|'editing', 1: Form, 2: ?Closure}
     *               the outcome tag, the next form state, and the command to
     *               run (null once the form resolved — the screens supply
     *               their own command for that arm)
     */
    private function updateEmbeddedForm(Msg $msg, Form $form): array
    {
        /** @var array{0: Form, 1: ?\Closure} $result sugar-forms' Form::update returns Model's loose `:array`; narrow it. */
        $result = $form->update($msg);
        [$next, $cmd] = $result;

        if ($next->isAborted()) {
            return ['abort', $next, null];
        }

        if ($next->isSubmitted()) {
            return ['submit', $next, null];
        }

        return ['editing', $next, $cmd];
    }
}
