<?php

/**
 * M-CONSOLE-67 (review console__tuispec): the two typed-confirm input caps
 * must count CODEPOINTS, not bytes, so multibyte users get the same field
 * length Latin users get — the law {@see ConfirmGate} now enforces for the
 * whole family (`mb_strlen($next, 'UTF-8')` against a codepoint budget).
 *
 * CU-030 (review console__writer): all typed-confirm prompts quote the magic
 * word with single quotes; Enter-prose only appears where Enter is required.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Screen;

use Phlix\Console\Api\Admin\AdminClient;
use Phlix\Console\Api\Admin\AdminPluginsClient;
use Phlix\Console\Api\Admin\AdminBackupsClient;
use Phlix\Console\Api\Admin\AdminLibrariesClient;
use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\Dto\Admin\Backup;
use Phlix\Console\Api\Dto\Admin\BackupSchedule;
use Phlix\Console\Api\Dto\Admin\DuplicateGroup;
use Phlix\Console\Api\Dto\Admin\DuplicateItem;
use Phlix\Console\Api\Dto\Library;
use Phlix\Console\Msg\AdminBackupsLoadedMsg;
use Phlix\Console\Msg\AdminDuplicatesLoadedMsg;
use Phlix\Console\Msg\AdminLibrariesLoadedMsg;
use Phlix\Console\Screen\AdminBackupScreen;
use Phlix\Console\Screen\AdminDuplicatesScreen;
use Phlix\Console\Screen\AdminLibrariesScreen;
use Phlix\Console\Screen\AdminPluginUpdateScreen;
use Phlix\Console\Screen\AdminServerRestartScreen;
use Phlix\Console\Store\LibrariesStore;
use Phlix\Console\Store\MediaStore;
use Phlix\Console\Tests\Api\FakeTransport;
use Phlix\Console\Tests\Support\VirtualTimeLoop;
use Phlix\Console\Ui\ConfirmGate;
use PHPUnit\Framework\TestCase;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Model;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Program;
use SugarCraft\Core\ProgramOptions;
use SugarCraft\Core\Util\Ansi;

final class AdminTypedConfirmInputTest extends TestCase
{
    /** Six 3-byte CJK runes: bytes would cap the fields long before codepoints do. */
    private const RUNES = ['上', '海', '猫', '空', '茶', '水'];

    /** The restore gate exactly as AdminBackupScreen arms it, live [review console-admin-007]. */
    private function restoreGate(): ConfirmGate
    {
        $gate = $this->armedRestoreScreen()->pendingAction();
        self::assertInstanceOf(ConfirmGate::class, $gate, 'R must arm the restore gate');

        return $gate;
    }

    /** The duplicate-merge gate exactly as AdminDuplicatesScreen arms it, live [review console-admin-007]. */
    private function mergeGate(): ConfirmGate
    {
        $screen = new AdminDuplicatesScreen(
            new AdminLibrariesClient(new ApiClient('https://srv', new FakeTransport())),
            'l1',
            120,
            40,
        );
        [$loaded] = $screen->update(new AdminDuplicatesLoadedMsg('l1', [
            new DuplicateGroup('k', 'movie', 'l1', new DuplicateItem('m1', 'Film A'), [new DuplicateItem('m2', 'dup')]),
        ]));
        [$opened] = $loaded->update(new KeyMsg(KeyType::Enter));
        [$armed] = $opened->update(new KeyMsg(KeyType::Char, 'm'));

        $gate = (function (): ?ConfirmGate {
            return $this->pendingMerge;
        })->call($armed);
        self::assertInstanceOf(ConfirmGate::class, $gate, 'm on an open group must arm the merge gate');

        return $gate;
    }

    /** The delete-all gate exactly as AdminLibrariesScreen arms it, live [review console-admin-007]. */
    private function deleteAllGate(): ConfirmGate
    {
        $api = new ApiClient('https://srv', new FakeTransport());
        $screen = new AdminLibrariesScreen(
            new AdminLibrariesClient($api),
            new LibrariesStore($api),
            new MediaStore($api),
            cols: 120,
            rows: 40,
        );
        [$loaded] = $screen->update(
            new AdminLibrariesLoadedMsg([Library::fromArray(['id' => 'l1', 'name' => 'Films'])]),
        );
        [$armed] = $loaded->update(new KeyMsg(KeyType::Char, 'D'));

        $gate = $armed->pendingAction();
        self::assertInstanceOf(ConfirmGate::class, $gate, 'D must arm the delete-all gate');

        return $gate;
    }

    private function adminClient(): AdminClient
    {
        return new AdminClient(new ApiClient('https://srv', new FakeTransport()));
    }

    private function pluginsClient(): AdminPluginsClient
    {
        return new AdminPluginsClient(new ApiClient('https://srv', new FakeTransport()));
    }

    private function backupClient(): AdminBackupsClient
    {
        return new AdminBackupsClient(new ApiClient('https://srv', new FakeTransport()));
    }

    /** Read the live confirm buffer off a screen's armed gate [review phlix-console-admin-024]. */
    private function typed(object $screen): string
    {
        return (function (): string {
            return $this->pending?->typed ?? '';
        })->call($screen);
    }

    public function testTheRestartConfirmFieldCountsCodepointsNotBytes(): void
    {
        $screen = new AdminServerRestartScreen($this->adminClient());

        // 'r' arms the typed-confirm mode ("Type 'restart' and press Enter to confirm").
        [$screen] = $screen->update(new KeyMsg(KeyType::Char, 'r'));

        foreach (self::RUNES as $rune) {
            [$screen] = $screen->update(new KeyMsg(KeyType::Char, $rune));
        }

        // Cap is 10: byte math (strlen) stopped at 4 runes (12 bytes ≥ 10);
        // the codepoint law keeps all six.
        self::assertSame('上海猫空茶水', $this->typed($screen));
    }

    public function testTheUpdateConfirmFieldCountsCodepointsNotBytes(): void
    {
        $screen = new AdminPluginUpdateScreen($this->pluginsClient());

        // 'u' arms the pending-apply typed-confirm ("Type 'update' and press Enter to confirm").
        [$screen] = $screen->update(new KeyMsg(KeyType::Char, 'u'));

        $firstFour = array_slice(self::RUNES, 0, 4);
        foreach ($firstFour as $rune) {
            [$screen] = $screen->update(new KeyMsg(KeyType::Char, $rune));
        }

        // Cap is 6: byte math stopped at 2 runes (6 bytes ≥ 6);
        // the codepoint law keeps all four.
        self::assertSame('上海猫空', $this->typed($screen));
    }

    public function testLatinTypingStillRespectsTheCodepointCap(): void
    {
        $screen = new AdminServerRestartScreen($this->adminClient());
        [$screen] = $screen->update(new KeyMsg(KeyType::Char, 'r'));

        foreach (['r', 'e', 's', 't', 'a', 'r', 't'] as $rune) {
            [$screen] = $screen->update(new KeyMsg(KeyType::Char, $rune));
        }

        // 7 Latin chars — well inside the 10-codepoint cap; the word survives.
        self::assertSame('restart', $this->typed($screen));
    }

    // [review console__writer #4/#5, CU-030 — supersedes the M-CONSOLE-14 two-
    // family law recorded below] Every typed-confirm prompt now quotes the
    // magic word with single quotes — the form the *PendingAction family always
    // used; the admin screens joined it. Enter-prose tracks the real gate: the
    // two admin screens demand Enter (their ConfirmGate submits on it) and
    // say so; the auto-fire gates fire the instant the buffer matches and say
    // nothing about Enter.
    //
    // [original M-CONSOLE-14 law, historical] The double-quoted typed-confirm
    // family (the two admin screens) said "Type \"x\" to confirm" in one place
    // and "Type \"x\" and press Enter to confirm" in another — the same screen
    // contradicted itself; that round unified within the family only, and
    // CU-030 unified across both.

    public function testTheTypedConfirmPromptsQuoteTheMagicWordWithSingleQuotes(): void
    {
        // [review phlix-console-admin-054] The confirm word now carries a bold
        // Style span, so the old source-adjacency scanner cannot see the quoted
        // token inline any more — it would scan escape bytes, not grammar. The
        // law itself is unchanged and now pinned where it actually lives: the
        // runtime prompt. ANSI strips, the quoted adjacency restores, and every
        // family member is checked explicitly instead of globbed.
        $restart = new AdminServerRestartScreen($this->adminClient());
        [$restart] = $restart->update(new KeyMsg(KeyType::Char, 'r'));

        // The update body stacks the list above the armed block; at the 80x24
        // default the vertical budget clips the instruction line out of the
        // frame (pre-existing render posture), so the grammar is pinned where
        // the block is fully on screen.
        $update = new AdminPluginUpdateScreen($this->pluginsClient(), cols: 120, rows: 40);
        [$update] = $update->update(new KeyMsg(KeyType::Char, 'u'));

        $prompts = [
            'merge' => ($this->mergeGate())->prompt(),
            'delete' => ($this->deleteAllGate())->prompt(),
            'restore' => ($this->restoreGate())->prompt(),
            'restart' => $restart->view(),
            'update' => $update->view(),
        ];

        foreach ($prompts as $word => $raw) {
            self::assertMatchesRegularExpression(
                "/Type '{$word}'( and press Enter)? to confirm/u",
                Ansi::strip($raw),
                "typed-confirm prompts must quote the magic word with single quotes [CU-030]"
            );
            self::assertStringContainsString(
                "\e[1m'{$word}'\e[0m",
                $raw,
                "the confirm word must be bolded [review phlix-console-admin-054]"
            );
        }
    }

    public function testTheConsequenceSentencePrecedesTheConfirmInstruction(): void
    {
        // [review phlix-console-admin-020] Canonical typed-confirm grammar:
        // consequence first, then the instruction, then the live echo — an
        // operator reads WHY before they are asked to type. Positions are taken
        // on the stripped prompt so the bold spans cannot shift the order.
        $cases = [
            ['The duplicates will be deleted', "Type 'merge'"],
            ['Every item is deleted', "Type 'delete'"],
            ['This OVERWRITES current data', "Type 'restore'"],
            ['This will interrupt all active streams', "Type 'restart'"],
            ['Plugin updates can destroy settings', "Type 'update'"],
        ];

        $restart = new AdminServerRestartScreen($this->adminClient());
        [$restart] = $restart->update(new KeyMsg(KeyType::Char, 'r'));

        $update = new AdminPluginUpdateScreen($this->pluginsClient(), cols: 120, rows: 40);
        [$update] = $update->update(new KeyMsg(KeyType::Char, 'u'));

        $texts = [
            Ansi::strip(($this->mergeGate())->prompt()),
            Ansi::strip(($this->deleteAllGate())->prompt()),
            Ansi::strip(($this->restoreGate())->prompt()),
            Ansi::strip($restart->view()),
            Ansi::strip($update->view()),
        ];

        foreach ($cases as $i => [$consequence, $instruction]) {
            $text = $texts[$i];
            $why = strpos($text, $consequence);
            $how = strpos($text, $instruction);

            self::assertNotFalse($why, "the prompt must state the consequence '{$consequence}' [phlix-console-admin-020]");
            self::assertNotFalse($how, "the prompt must carry the instruction '{$instruction}'");
            self::assertLessThan($how, $why, 'the consequence sentence must precede the confirm instruction [phlix-console-admin-020]');
        }
    }

    public function testTheConfirmTemplateIsActuallyLiveInTheAdminScreens(): void
    {
        $restart = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Screen/AdminServerRestartScreen.php');
        $update = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Screen/AdminPluginUpdateScreen.php');
        $en = require dirname(__DIR__, 2) . '/resources/lang/en.php';

        // [S-admin-31b] The confirm/mismatch sentences are catalog-routed now:
        // the law this test guards — the template is actually LIVE, served from
        // ONE source, never an inline repeat — moves from const-literals in the
        // screen file to the key wiring in the screen plus the catalog row.
        // The runtime grammar itself stays pinned by
        // testTypedSentenceStaysTheSoleConfirmationPromptSource (EN byte-ident).
        self::assertStringContainsString("Lang::t('admin.restart.confirm'", $restart);
        self::assertStringContainsString("Lang::t('admin.plugin_update.confirm'", $update);
        self::assertSame("Type {key} and press Enter to confirm", $en['admin.restart.confirm']);
        self::assertSame("Type {key} and press Enter to confirm", $en['admin.plugin_update.confirm']);

        // [review console__writer #5] Single-source service: render and
        // wrong-word toast share the catalog keys; no duplicated literal.
        // [review phlix-console-admin-029] The wrong-word arm no longer echoes
        // the instruction: it names the word that didn't match. Both screens
        // serve their mistype feedback from the catalog, never an inline repeat
        // of the prompt sentence.
        self::assertStringContainsString("Lang::t('admin.restart.mismatch'", $restart);
        self::assertStringContainsString("Lang::t('admin.plugin_update.mismatch'", $update);
        self::assertSame("That didn't match {word}. Nothing was done.", $en['admin.restart.mismatch']);
        self::assertSame("That didn't match {word}. Nothing was done.", $en['admin.plugin_update.mismatch']);
        self::assertStringNotContainsString("Type 'restart' and press Enter", $restart, 'the instruction must not sit inline in the screen anymore');
        self::assertStringNotContainsString("Type 'update' and press Enter", $update, 'the instruction must not sit inline in the screen anymore');
    }

    public function testMistypingTheUpdateWordSurfacesTheMismatchSentence(): void
    {
        // [review phlix-console-admin-029] Behavioral proof for the update
        // screen: a rejected word must surface "That didn't match 'update'" —
        // naming the expected token and stating nothing was done — instead of
        // re-rendering the instruction as an error.
        $screen = new AdminPluginUpdateScreen($this->pluginsClient());
        [$screen] = $screen->update(new KeyMsg(KeyType::Char, 'u'));

        foreach (str_split('wrong') as $rune) {
            [$screen] = $screen->update(new KeyMsg(KeyType::Char, $rune));
        }
        [$screen] = $screen->update(new KeyMsg(KeyType::Enter));

        $view = Ansi::strip($screen->view());
        self::assertStringContainsString("That didn't match 'update'. Nothing was done.", $view);
        self::assertSame('', $this->typed($screen), 'the rejected word must not linger in the buffer');
    }

    // [CONSOLIDATED M16] The InputReader decodes Ctrl+letter as a Char carrying
    // the letter's rune plus ctrl:true. Unguarded append arms turned such chords
    // (and alt chords) into confirmation text — a destructive command one
    // accidental keystroke-combination away. The buffers must stay empty.

    public function testCtrlChordsNeverTypeIntoTheRestartConfirmation(): void
    {
        $screen = new AdminServerRestartScreen($this->adminClient());
        [$screen] = $screen->update(new KeyMsg(KeyType::Char, 'r'));

        foreach (str_split('restart') as $rune) {
            [$screen] = $screen->update(new KeyMsg(KeyType::Char, $rune, ctrl: true));
        }

        self::assertSame('', $this->typed($screen), 'ctrl+letter chords must not fill the restart confirm buffer');
    }

    public function testAltChordsNeverTypeIntoTheUpdateConfirmation(): void
    {
        $screen = new AdminPluginUpdateScreen($this->pluginsClient());
        [$screen] = $screen->update(new KeyMsg(KeyType::Char, 'u'));

        foreach (str_split('update') as $rune) {
            [$screen] = $screen->update(new KeyMsg(KeyType::Char, $rune, alt: true));
        }

        self::assertSame('', $this->typed($screen), 'alt+letter chords must not fill the update confirm buffer');
    }

    // ---- accept/reject through a real Program [phlix-console-admin-001] ----
    //
    // The typed-confirm gate above hands update() a Cmd on acceptance. Until
    // the S-admin-01 cure that Cmd was a bare closure returning a raw
    // PromiseInterface; Program::scheduleCmd does `dispatch($cmd())` with a
    // `dispatch(Msg $msg)` parameter under strict_types, so confirming the
    // restart TypeError'd inside the future-tick queue and killed the client —
    // no test drove this Cmd through the Program, so the suite stayed green on
    // the crashing path. These two tests run the WHOLE flow through a real
    // Program (scheduleCmd -> AsyncCmd -> promise -> dispatch), the CON-S6
    // idiom, and fail with exactly that TypeError if the wrap is removed.

    public function testAcceptedRestartTravelsThroughARealProgramWithoutTypeErrors(): void
    {
        $transport = (new FakeTransport())->json(200, ['success' => true, 'message' => 'Restart signal sent']);
        $final = $this->runRestartThroughProgram($transport, 'restart');

        self::assertSame(1, $transport->requestCount(), 'the accepted restart fired exactly one API call');
        self::assertSame('POST', $transport->lastRequest()['method']);
        self::assertStringContainsString('/api/v1/admin/restart', $transport->lastRequest()['url']);

        $view = Ansi::strip($final->view());
        self::assertStringContainsString('The restart was accepted', $view, 'the ack must surface through the Program as operator-outcome copy [phlix-console-admin-055]');
        self::assertStringNotContainsString('cycling', $view);
    }

    public function testRejectedRestartNeverTouchesTheRailThroughARealProgram(): void
    {
        $transport = (new FakeTransport())->json(200, ['success' => true, 'message' => 'Restart signal sent']);
        $final = $this->runRestartThroughProgram($transport, 'restarx');

        self::assertSame(0, $transport->requestCount(), 'a wrong confirmation word must never touch the restart rail');
        self::assertStringContainsString("Type 'restart'", Ansi::strip($final->view()), 'the gate stays armed after a rejected word');
    }

    /**
     * Drive 'r', type $word, Enter through a real Program and return the final
     * model (CON-S6 harness: virtual-time pump + select()able socket-pair input
     * + memory-stream output). [console-admin-038] The quit arm runs on the
     * test clock, so the 0.3s is an ordering bound, never a wall-clock sleep.
     */
    private function runRestartThroughProgram(FakeTransport $transport, string $word): Model
    {
        $screen = new AdminServerRestartScreen($this->adminClientWith($transport));

        $loop = new VirtualTimeLoop();
        // select()able input (a memory stream is not): one end of a socket pair.
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP)
            ?: throw new \RuntimeException('socket pair unavailable');
        $program = new Program($screen, new ProgramOptions(
            input: $pair[0],
            output: fopen('php://memory', 'r+') ?: throw new \RuntimeException('memory stream unavailable'),
            loop: $loop,
            windowSize: ['cols' => 100, 'rows' => 30],
        ));

        $program->send(new KeyMsg(KeyType::Char, 'r'));
        foreach (str_split($word) as $rune) {
            $program->send(new KeyMsg(KeyType::Char, $rune));
        }
        $program->send(new KeyMsg(KeyType::Enter));
        $loop->addTimer(0.3, static fn () => $program->quit());

        try {
            $final = $program->run();
        } finally {
            fclose($pair[0]);
            fclose($pair[1]);
        }

        return $final;
    }

    private function adminClientWith(FakeTransport $transport): AdminClient
    {
        return new AdminClient(new ApiClient('https://srv', $transport));
    }

    // ---- the backup restore typed buffer [phlix-console-admin-009] ------
    //
    // Restore moved from a reflex y/n gate to the family typed-word law: the
    // buffer grows on plain runes only, caps at len('restore') = 7 CODEPOINTS,
    // and the word fires the moment it matches. Same codepoint law as the two
    // admin screens above, now extended to the pending-action family seat this
    // screen adopted.

    /** A loaded backup screen with the destructive restore confirm armed. */
    private function armedRestoreScreen(): AdminBackupScreen
    {
        $screen = new AdminBackupScreen($this->backupClient(), cols: 120, rows: 40);
        [$loaded] = $screen->update(new AdminBackupsLoadedMsg(
            [new Backup('b-1', 'nightly', '2026-06-26 12:00:00', 1048576, false)],
            new BackupSchedule(7, 5, null),
        ));
        [$armed] = $loaded->update(new KeyMsg(KeyType::Char, 'R'));

        return $armed;
    }

    public function testTheRestoreConfirmBufferCountsCodepointsNotBytes(): void
    {
        $screen = $this->armedRestoreScreen();

        // Six 3-byte runes: byte math (strlen >= 7) would have stopped at 3;
        // the codepoint cap keeps all six.
        foreach (self::RUNES as $rune) {
            [$screen] = $screen->update(new KeyMsg(KeyType::Char, $rune));
        }
        // A seventh codepoint exactly fills the cap; an eighth is refused.
        [$screen] = $screen->update(new KeyMsg(KeyType::Char, '品'));
        [$screen] = $screen->update(new KeyMsg(KeyType::Char, '猫'));

        self::assertSame('上海猫空茶水品', $screen->pendingAction()?->typed);
        // [review phlix-console-admin-054] 'restore' carries a bold span, so the
        // adjacency is checked on the stripped view.
        self::assertStringContainsString("Type 'restore' to confirm: 上海猫空茶水品", Ansi::strip($screen->view()));
    }

    public function testChordsNeverTypeIntoTheRestoreConfirmation(): void
    {
        // Both modifier families in one pass: ctrl chords (M16 idiom) and alt
        // chords must never feed the destructive buffer.
        $screen = $this->armedRestoreScreen();

        foreach (str_split('restore') as $rune) {
            [$screen] = $screen->update(new KeyMsg(KeyType::Char, $rune, ctrl: true));
        }
        foreach (str_split('restore') as $rune) {
            [$screen] = $screen->update(new KeyMsg(KeyType::Char, $rune, alt: true));
        }

        self::assertSame('', $screen->pendingAction()?->typed, 'modifier chords must not fill the restore confirm buffer');
    }
}
