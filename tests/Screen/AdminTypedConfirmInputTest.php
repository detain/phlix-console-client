<?php

/**
 * M-CONSOLE-67 (review console__tuispec): the two typed-confirm input caps
 * must count CODEPOINTS, not bytes, so multibyte users get the same field
 * length Latin users get — the law the sibling *PendingAction helpers already
 * ship (`mb_strlen($next, 'UTF-8')`).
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
use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\Dto\Admin\Backup;
use Phlix\Console\Api\Dto\Admin\BackupSchedule;
use Phlix\Console\Msg\AdminBackupsLoadedMsg;
use Phlix\Console\Screen\AdminBackupScreen;
use Phlix\Console\Screen\AdminPluginUpdateScreen;
use Phlix\Console\Screen\AdminServerRestartScreen;
use Phlix\Console\Tests\Api\FakeTransport;
use PHPUnit\Framework\TestCase;
use React\EventLoop\StreamSelectLoop;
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

    private function adminClient(): AdminClient
    {
        return new AdminClient(new ApiClient('https://srv', new FakeTransport()));
    }

    /** Read the private typed buffer of a screen (same reflection idiom as the metrics pin). */
    private function typed(object $screen): string
    {
        return (function (): string {
            return $this->typed;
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
        $screen = new AdminPluginUpdateScreen($this->adminClient());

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
    // two admin screens demand Enter (their handleConfirmKey submits on it) and
    // say so; the pending actions fire the instant the buffer matches and say
    // nothing about Enter.
    //
    // [original M-CONSOLE-14 law, historical] The double-quoted typed-confirm
    // family (the two admin screens) said "Type \"x\" to confirm" in one place
    // and "Type \"x\" and press Enter to confirm" in another — the same screen
    // contradicted itself; that round unified within the family only, and
    // CU-030 unified across both.

    public function testTheTypedConfirmPromptsQuoteTheMagicWordWithSingleQuotes(): void
    {
        $offenders = [];
        $found = 0;
        $paths = glob(dirname(__DIR__, 2) . '/src/Screen/*.php');
        self::assertIsArray($paths);

        foreach ($paths as $path) {
            $code = (string) file_get_contents($path);
            if (preg_match_all('/Type (.{0,30}?)to confirm/u', $code, $hits) < 1) {
                continue;
            }

            foreach ($hits[1] as $word) {
                $found++;

                if (preg_match("/^'[^'\\n]{0,24}'( and press Enter)?$/u", trim($word)) !== 1) {
                    $offenders[] = basename($path) . ': Type ' . $word . 'to confirm';
                }
            }
        }

        // Anti-vacuous floor: the eight shipped prompt literals must stay found.
        self::assertGreaterThanOrEqual(8, $found, 'the typed-confirm scan stopped seeing the family it guards [CU-030]');
        self::assertSame([], $offenders, 'typed-confirm prompts must quote the magic word with single quotes [CU-030]');
    }

    public function testTheConfirmTemplateIsActuallyLiveInTheAdminScreens(): void
    {
        $restart = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Screen/AdminServerRestartScreen.php');
        $update = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Screen/AdminPluginUpdateScreen.php');

        self::assertStringContainsString("Type 'restart' and press Enter to confirm", $restart);
        self::assertStringContainsString("Type 'update' and press Enter to confirm", $update);

        // [review console__writer #5] The restart screen serves both its render
        // and its wrong-word toast from the single const — no duplicated literal.
        self::assertStringContainsString('ShowToastMsg::error(self::RESTART_CONFIRM', $restart);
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
        $screen = new AdminPluginUpdateScreen($this->adminClient());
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
     * model (CON-S6 harness: StreamSelectLoop + select()able socket-pair input
     * + memory-stream output).
     */
    private function runRestartThroughProgram(FakeTransport $transport, string $word): Model
    {
        $screen = new AdminServerRestartScreen($this->adminClientWith($transport));

        $loop = new StreamSelectLoop();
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

        $final = $program->run();
        fclose($pair[0]);
        fclose($pair[1]);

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
        $screen = new AdminBackupScreen($this->adminClient(), cols: 120, rows: 40);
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
        self::assertStringContainsString("Type 'restore' to confirm: 上海猫空茶水品", $screen->view());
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
