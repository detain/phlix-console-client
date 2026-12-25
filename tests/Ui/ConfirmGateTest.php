<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Ui;

use Phlix\Console\Ui\ConfirmGate;
use Phlix\Console\Ui\DisplayCells;
use PHPUnit\Framework\TestCase;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Util\Ansi;

/**
 * The single confirm state machine [review phlix-console-admin-024]: every
 * law the three absorbed dialects carried is pinned here against the one
 * implementation — prompts byte-for-byte, budgets under both cap laws,
 * modifier chords, backspace, mismatch policies, and the fail-loud posture.
 */
final class ConfirmGateTest extends TestCase
{
    /** @param list<mixed> $calls */
    private static function recorder(array &$calls): array
    {
        return [
            \Closure::fromCallable(function (mixed $gate) use (&$calls) {
                $calls[] = ['fire', $gate];
            }),
            \Closure::fromCallable(function () use (&$calls) {
                $calls[] = ['cancel', null];
            }),
            \Closure::fromCallable(function (mixed $gate) use (&$calls) {
                $calls[] = ['typed', $gate];
            }),
            \Closure::fromCallable(function (mixed $gate) use (&$calls) {
                $calls[] = ['mismatch', $gate];
            }),
        ];
    }

    // ---- prompts: byte-identity with the absorbed dialects ----------------

    public function testYesNoPromptCarriesTheConsequenceSentenceAndSuffix(): void
    {
        $gate = ConfirmGate::yesNo('delete', "Delete 'nightly'? The backup file is deleted for good.", 'b-1');

        self::assertSame(
            "Delete 'nightly'? The backup file is deleted for good. (y/n)",
            $gate->prompt()
        );
    }

    public function testTypedAutoFirePromptIsByteIdenticalToTheAbsorbedRestoreDialect(): void
    {
        // The old BackupPendingAction restore prompt, exactly — bold span in
        // place, ': {typed}' echo tail, single-quoted fixed word [CU-030].
        $gate = ConfirmGate::typedAutoFire(
            'restore',
            "Restore 'nightly'? This OVERWRITES current data.",
            'b-1',
            'restore',
            codepointBudget: 7,
        );

        self::assertSame(
            "Restore 'nightly'? This OVERWRITES current data. Type \e[1m'restore'\e[0m to confirm: ",
            $gate->prompt(),
        );
        self::assertSame(
            "Restore 'nightly'? This OVERWRITES current data. Type \e[1m'restore'\e[0m to confirm: res",
            $gate->withTyped('r')->withTyped('e')->withTyped('s')->prompt(),
        );
    }

    public function testEnterSubmitInstructionSaysPressEnterAndAutoFireDoesNot(): void
    {
        // [CU-030] the Enter prose only ever appears where Enter is required.
        $enter = ConfirmGate::typedEnter('restart', 'This will interrupt all active streams.', null, 'restart', codepointBudget: 10);
        $auto = ConfirmGate::typedAutoFire('merge', 'The duplicates will be deleted.', 'm1', 'merge');

        self::assertSame("Type \e[1m'restart'\e[0m and press Enter to confirm", $enter->instruction());
        self::assertSame("Type \e[1m'merge'\e[0m to confirm", $auto->instruction());
        self::assertStringContainsString("and press Enter to confirm", Ansi::strip($enter->prompt()));
        self::assertStringNotContainsString('press Enter', Ansi::strip($auto->prompt()));
    }

    public function testMismatchSentenceNamesTheExpectedToken(): void
    {
        // [review phlix-console-admin-029] the refusal echoes WHAT was wanted.
        $gate = ConfirmGate::typedEnter('update', 'Plugin updates can destroy settings.', null, 'update', codepointBudget: 6);

        self::assertSame("That didn't match 'update'. Nothing was done.", $gate->mismatchSentence());
    }

    // ---- budgets: both pinned cap laws -------------------------------------

    public function testCodepointBudgetFreezesThePrefixLikeTheRestoreCap(): void
    {
        // M-CONSOLE-67: the restore buffer caps at 7 CODEPOINTS — six CJK
        // runes plus one more fit, an eighth rune is refused.
        $gate = ConfirmGate::typedAutoFire('restore', "Restore 'x'?", 'b-1', 'restore', codepointBudget: 7);
        $grown = $gate;
        foreach (['上', '海', '猫', '空', '茶', '水', '品'] as $rune) {
            $grown = $grown->withTyped($rune);
        }

        self::assertSame('上海猫空茶水品', $grown->typed);
        self::assertSame('上海猫空茶水品', $grown->withTyped('猫')->typed, 'the eighth rune is refused, the buffer never corrupts');
    }

    public function testCellBudgetBillsDisplayCellsOfTheFixedWord(): void
    {
        // [review console__screens-055] the merge gate's 5-cell word budget:
        // one thumbs-up costs 2 cells; the exact word still lands.
        $gate = ConfirmGate::typedAutoFire('merge', 'The duplicates will be deleted.', 'm1', 'merge');

        self::assertLessThanOrEqual(
            DisplayCells::string('merge'),
            DisplayCells::string($gate->withTyped('m')->withTyped("\u{1F44D}")->typed),
            'one wide rune fits inside the 5-cell budget'
        );

        $mer = $gate->withTyped('m')->withTyped('e')->withTyped('r');
        self::assertSame('mer' . "\u{82B1}", $mer->withTyped("\u{82B1}")->typed, '3 + 2 cells exactly fill the budget');
        self::assertSame($mer->withTyped("\u{82B1}")->typed, $mer->withTyped("\u{82B1}")->withTyped('x')->typed, 'any overshoot freezes the prefix');

        $exact = $gate;
        foreach (str_split('merge') as $rune) {
            $exact = $exact->withTyped($rune);
        }
        self::assertTrue($exact->isConfirmed(), 'the cap never cuts below the target word');
    }

    public function testAGateWhoseBudgetCannotFitItsWordFailsLoud(): void
    {
        $this->expectException(\LogicException::class);

        ConfirmGate::typedAutoFire('merge', 'q', 'm1', 'merge', codepointBudget: 4);
    }

    // ---- isConfirmed belt --------------------------------------------------

    public function testTheEmptyBufferNeverConfirmsEvenForASingleLetterWord(): void
    {
        // [review phlix-console-admin-004] the belt that killed the
        // self-confirming gate: typed '' must never equal a word match.
        $gate = ConfirmGate::typedAutoFire('x', 'q', 'p', 'a');

        self::assertFalse($gate->isConfirmed());
        self::assertTrue($gate->withTyped('a')->isConfirmed());
    }

    // ---- handleKey: y/n dialect ---------------------------------------------

    public function testYesNoFiresOnYAndCancelsOnNOrEscape(): void
    {
        $gate = ConfirmGate::yesNo('delete', 'Delete it?', 'id-1');
        $calls = [];
        [$fire, $cancel, $typed] = self::recorder($calls);

        $gate->handleKey(new KeyMsg(KeyType::Char, 'y'), $fire, $cancel, $typed);
        $gate->handleKey(new KeyMsg(KeyType::Char, 'n'), $fire, $cancel, $typed);
        $gate->handleKey(new KeyMsg(KeyType::Escape), $fire, $cancel, $typed);

        self::assertSame(['fire', 'cancel', 'cancel'], array_column($calls, 0));
        self::assertSame($gate, $calls[0][1], 'the fired gate carries the payload');
    }

    public function testYesNoIgnoresStrayKeysUnderTheSingleStrayPolicy(): void
    {
        // [S-cadmin-009] one stray policy for every (y/n) gate: a key that is
        // neither y nor n/Esc is ignored — the gate stays armed and no request
        // is ever issued on a stray. The per-screen cancelOnStray dial is gone.
        $calls = [];
        [$fire, $cancel, $typed] = self::recorder($calls);

        $gate = ConfirmGate::yesNo('delete', 'Delete it?', 'id-1');
        self::assertNull($gate->handleKey(new KeyMsg(KeyType::Char, 'x'), $fire, $cancel, $typed));
        self::assertNull($gate->handleKey(new KeyMsg(KeyType::Down), $fire, $cancel, $typed));
        self::assertSame([], $calls, 'a stray key never fires and never cancels — the gate lingers armed');

        // …and the gate still answers y/n/Esc after the stray.
        $gate->handleKey(new KeyMsg(KeyType::Char, 'y'), $fire, $cancel, $typed);
        self::assertSame([['fire', $gate]], $calls);
    }

    // ---- handleKey: typed auto-fire dialect ----------------------------------

    public function testAutoFireGateTypesAccumulatesAndFiresOnTheExactWord(): void
    {
        $gate = ConfirmGate::typedAutoFire('merge', 'Merge them?', 'm1', 'merge');
        $calls = [];
        [$fire, $cancel, $typed] = self::recorder($calls);

        foreach (['m', 'e', 'r', 'g'] as $rune) {
            $gate->handleKey(new KeyMsg(KeyType::Char, $rune), $fire, $cancel, $typed);
            $gate = end($calls)[1]; // keep typing into the routed buffer
        }

        self::assertSame('merg', $gate->typed, 'the prefix grows one rune at a time');
        self::assertSame(['typed', 'typed', 'typed', 'typed'], array_column($calls, 0));

        $calls = [];
        $gate->handleKey(new KeyMsg(KeyType::Char, 'e'), $fire, $cancel, $typed);
        self::assertSame('fire', $calls[0][0], 'the completing keystroke fires immediately — no Enter');
        self::assertSame('merge', $calls[0][1]->typed, 'the fire closure receives the confirming buffer');
    }

    public function testAutoFireRoutesTypedGrowthThroughOnTypedAndFiresOnceComplete(): void
    {
        $calls = [];
        [$fire, $cancel, $typed] = self::recorder($calls);
        $gate = ConfirmGate::typedAutoFire('merge', 'Merge them?', 'm1', 'go');

        $gate->handleKey(new KeyMsg(KeyType::Char, 'g'), $fire, $cancel, $typed);
        self::assertSame('typed', $calls[0][0]);
        self::assertSame('g', $calls[0][1]->typed, 'a partial keystroke routes the grown gate to onTyped');

        $calls = [];
        $gate->withTyped('g')->handleKey(new KeyMsg(KeyType::Char, 'o'), $fire, $cancel, $typed);
        self::assertSame('fire', $calls[0][0]);
        self::assertSame('go', $calls[0][1]->typed, 'the completing keystroke fires with the confirming buffer');
    }

    public function testAutoFireIgnoresEscapelessStraysAndModifierChords(): void
    {
        $gate = ConfirmGate::typedAutoFire('merge', 'Merge them?', 'm1', 'merge');
        $calls = [];
        [$fire, $cancel, $typed] = self::recorder($calls);

        self::assertNull($gate->handleKey(new KeyMsg(KeyType::Char, 'm', ctrl: true), $fire, $cancel, $typed));
        self::assertNull($gate->handleKey(new KeyMsg(KeyType::Char, 'm', alt: true), $fire, $cancel, $typed));
        self::assertNull($gate->handleKey(new KeyMsg(KeyType::Down), $fire, $cancel, $typed));
        self::assertSame([], $calls, 'ctrl/alt chords never type into the buffer [M-CONSOLE-65]');

        $gate->handleKey(new KeyMsg(KeyType::Escape), $fire, $cancel, $typed);
        self::assertSame('cancel', $calls[0][0]);
    }

    public function testBackspaceEditsEveryTypedGateUnderTheSinglePolicy(): void
    {
        // [S-cadmin-009] one backspace policy: every MODE_TYPED gate edits its
        // buffer — the old allowsBackspace dial (restore stranded a mistype,
        // merge corrected it) is gone [review phlix-console-admin-050].
        $calls = [];
        [$fire, $cancel, $typed] = self::recorder($calls);

        $restore = ConfirmGate::typedAutoFire('restore', 'Restore it?', 'b-1', 'restore', codepointBudget: 7);
        $restore->handleKey(new KeyMsg(KeyType::Backspace), $fire, $cancel, $typed);
        self::assertSame('typed', $calls[0][0], 'even the budget-pinned restore gate edits');
        self::assertSame('', $calls[0][1]->typed, 'backspace on the empty buffer is a no-op edit');

        $calls = [];
        $restore->withTyped('mx')->handleKey(new KeyMsg(KeyType::Backspace), $fire, $cancel, $typed);
        self::assertSame('m', $calls[0][1]->typed, 'one press cuts one codepoint [review phlix-console-admin-050]');

        $calls = [];
        $restore->withTyped('mer' . "\u{82B1}")->handleKey(new KeyMsg(KeyType::Backspace), $fire, $cancel, $typed);
        self::assertSame('mer', $calls[0][1]->typed, 'a wide rune leaves as the whole cluster the operator sees');

        // Enter-submit gates edit too — the restart/update posture.
        $calls = [];
        [$fire, $cancel, $typed, $mismatch] = self::recorder($calls);
        ConfirmGate::typedEnter('restart', 'q', null, 'restart', codepointBudget: 10)
            ->handleKey(new KeyMsg(KeyType::Backspace), $fire, $cancel, $typed, $mismatch);
        self::assertSame('typed', $calls[0][0], 'an Enter-submit gate corrects a mistype without submitting');

        // Modifier chords are commands, never text [M-CONSOLE-65].
        $calls = [];
        self::assertNull($restore->handleKey(new KeyMsg(KeyType::Backspace, ctrl: true), $fire, $cancel, $typed));
        self::assertNull($restore->handleKey(new KeyMsg(KeyType::Backspace, alt: true), $fire, $cancel, $typed));
        self::assertSame([], $calls);
    }

    // ---- handleKey: Enter-submit dialect -------------------------------------

    public function testEnterSubmitFiresOnTheExactWordAndRoutesMismatchesCleared(): void
    {
        $calls = [];
        [$fire, $cancel, $typed, $mismatch] = self::recorder($calls);
        $gate = ConfirmGate::typedEnter('restart', 'This will interrupt all active streams.', 'restart-payload', 'restart', codepointBudget: 10);

        $ready = $gate;
        foreach (str_split('restart') as $rune) {
            $ready = $ready->withTyped($rune);
        }
        $ready->handleKey(new KeyMsg(KeyType::Enter), $fire, $cancel, $typed, $mismatch);
        self::assertSame('fire', $calls[0][0], 'Enter with the exact word fires');
        self::assertSame('restart', $calls[0][1]->typed);

        $calls = [];
        $typo = $gate->withTyped('restarx');
        $typo->handleKey(new KeyMsg(KeyType::Enter), $fire, $cancel, $typed, $mismatch);
        self::assertSame('mismatch', $calls[0][0]);
        self::assertSame('', $calls[0][1]->typed, 'the mismatch arrives with a cleared buffer; the arm policy belongs to the screen');
        self::assertSame('restart-payload', $calls[0][1]->payload, 'clearing keeps label/payload — only the buffer resets');
    }

    public function testAnEnterSubmitGateWithoutAMismatchPolicyFailsLoud(): void
    {
        $gate = ConfirmGate::typedEnter('update', 'q', 'p', 'update', codepointBudget: 6);

        $this->expectException(\LogicException::class);

        $gate->handleKey(new KeyMsg(KeyType::Enter), static fn () => null, static fn () => null, static fn () => null);
    }

    public function testTypedEscapeCancelsBothTypedSubmodes(): void
    {
        $calls = [];
        [$fire, $cancel, $typed, $mismatch] = self::recorder($calls);

        ConfirmGate::typedAutoFire('a', 'q', 'p', 'w')
            ->handleKey(new KeyMsg(KeyType::Escape), $fire, $cancel, $typed);
        ConfirmGate::typedEnter('b', 'q', 'p', 'w')
            ->handleKey(new KeyMsg(KeyType::Escape), $fire, $cancel, $typed, $mismatch);

        self::assertSame(['cancel', 'cancel'], array_column($calls, 0));
    }

    // ---- illegal states ------------------------------------------------------

    public function testATypedGateCannotBeArmedWithoutAFixedWord(): void
    {
        $this->expectException(\LogicException::class);

        ConfirmGate::typedAutoFire('merge', 'q', 'p', '');
    }

    public function testAYesNoGateCarriesNoTypedState(): void
    {
        $this->expectException(\LogicException::class);

        new ConfirmGate(
            mode: ConfirmGate::MODE_YESNO,
            label: 'delete',
            question: 'q',
            payload: null,
            word: 'delete',
        );
    }

    public function testAnUnknownModeFailsLoud(): void
    {
        $this->expectException(\LogicException::class);

        new ConfirmGate(mode: 'smash-or-pass', label: 'x', question: 'q', payload: null);
    }

    public function testImmutableBufferGrowthNeverMutatesTheOriginal(): void
    {
        // Law of atomic predictability: the frozen gate keeps its own prefix.
        $gate = ConfirmGate::typedAutoFire('merge', 'q', 'p', 'merge');
        $next = $gate->withTyped('m');

        self::assertSame('', $gate->typed);
        self::assertSame('m', $next->typed);
        self::assertNotSame($gate, $next);
    }
}
