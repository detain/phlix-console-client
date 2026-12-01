<?php

/**
 * phlix-console-admin-001 (critical): confirming a server restart handed the
 * Program a bare closure whose return value was a raw PromiseInterface. The
 * runtime does `$msg = $cmd(); dispatch($msg)` with `dispatch(Msg $msg)` under
 * strict_types, so the Promise was passed as a Msg and TypeError'd inside the
 * future-tick queue — killing the process at the exact moment the operator
 * confirmed the most sensitive admin action. These pins keep the Cmd in the
 * `Cmd::promise(...)`/AsyncCmd shape (the same class as the repo's own note at
 * AdminRemoteAccessScreen.php) and pin the operator-outcome copy
 * [phlix-console-admin-055].
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Screen;

use Phlix\Console\Api\Admin\AdminClient;
use Phlix\Console\Api\ApiClient;
use Phlix\Console\Msg\AdminServerRestartDoneMsg;
use Phlix\Console\Msg\AdminServerRestartFailedMsg;
use Phlix\Console\Screen\AdminServerRestartScreen;
use Phlix\Console\Tests\Api\FakeTransport;
use PHPUnit\Framework\TestCase;
use React\Promise\PromiseInterface;
use SugarCraft\Core\AsyncCmd;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Util\Ansi;

final class AdminServerRestartScreenTest extends TestCase
{
    private function screen(FakeTransport $transport): AdminServerRestartScreen
    {
        return new AdminServerRestartScreen(new AdminClient(new ApiClient('https://srv', $transport)));
    }

    /**
     * Press 'r', type $word, press Enter — the full typed-confirm gate.
     *
     * @return array{AdminServerRestartScreen, ?\Closure}
     */
    private function confirm(AdminServerRestartScreen $screen, string $word): array
    {
        [$screen] = $screen->update(new KeyMsg(KeyType::Char, 'r'));
        foreach (str_split($word) as $rune) {
            [$screen] = $screen->update(new KeyMsg(KeyType::Char, $rune));
        }

        /** @var array{AdminServerRestartScreen, ?\Closure} */
        return $screen->update(new KeyMsg(KeyType::Enter));
    }

    private function settle(PromiseInterface $promise): mixed
    {
        $settled = null;
        $promise->then(static function (mixed $msg) use (&$settled): void {
            $settled = $msg;
        });

        return $settled;
    }

    /**
     * The dispatch-shape regression: invoking the Cmd returned by the accepted
     * restart must produce an AsyncCmd (which IS a Msg) — never the raw
     * promise. A bare PromiseInterface here is the phlix-console-admin-001
     * crash; Program::dispatch(Msg) typeErrors on it.
     */
    public function testTheConfirmedRestartCmdYieldsAnAsyncCmdNeverABarePromise(): void
    {
        $transport = (new FakeTransport())->json(200, ['success' => true, 'message' => 'Restart signal sent']);

        [, $cmd] = $this->confirm($this->screen($transport), 'restart');

        self::assertInstanceOf(\Closure::class, $cmd, 'the accepted restart must return an effect Cmd');

        $result = $cmd();

        self::assertNotInstanceOf(
            PromiseInterface::class,
            $result,
            'the Cmd must never hand the Program a raw promise — it is dispatched as a Msg [phlix-console-admin-001]',
        );
        self::assertInstanceOf(AsyncCmd::class, $result, 'the async restart must ride the Program as a Cmd::promise/AsyncCmd');
        self::assertInstanceOf(Msg::class, $result, 'what update() hands the Program must satisfy dispatch(Msg)');
    }

    public function testTheRestartPromiseSettlesOnADoneMsgCarryingTheServerAck(): void
    {
        $transport = (new FakeTransport())->json(200, ['success' => true, 'message' => 'Restart signal sent']);

        [, $cmd] = $this->confirm($this->screen($transport), 'restart');

        $async = $cmd();
        self::assertInstanceOf(AsyncCmd::class, $async);

        $settled = $this->settle($async->promise);

        self::assertInstanceOf(AdminServerRestartDoneMsg::class, $settled);
        self::assertSame('Restart signal sent', $settled->message);
    }

    public function testTheRestartPromiseSettlesOnAFailedMsgWhenTheServerRefuses(): void
    {
        $transport = (new FakeTransport())->json(500, ['success' => false, 'error' => 'restart_failed', 'message' => 'Restart failed']);

        [, $cmd] = $this->confirm($this->screen($transport), 'restart');

        $settled = $this->settle($cmd()->promise);

        self::assertInstanceOf(AdminServerRestartFailedMsg::class, $settled, 'the reject arm must resolve to a Msg, not reject the AsyncCmd promise');
    }


    public function testTheWrongWordArmsNoRequestAndKeepsTheConfirmGate(): void
    {
        $transport = (new FakeTransport())->json(200, ['success' => true, 'message' => 'Restart signal sent']);
        $screen = $this->screen($transport);

        [, $cmd] = $this->confirm($screen, 'restarx');

        self::assertSame(0, $transport->requestCount(), 'a wrong confirmation word must never touch the restart rail');
        self::assertInstanceOf(Msg::class, $cmd(), 'the reject arm is a synchronous toast Cmd, not an async one');
    }

    /**
     * phlix-console-admin-055: the observed success copy must speak operator
     * outcomes, not implementation ("workers cycling", "the master itself
     * never stopped").
     */
    public function testTheSuccessCopySpeaksOperatorOutcomesNotWorkerMechanics(): void
    {
        $transport = (new FakeTransport())->json(200, ['success' => true, 'message' => 'Restart signal sent']);

        [$screen, $cmd] = $this->confirm($this->screen($transport), 'restart');
        [$done] = $screen->update($this->settle($cmd()->promise));

        self::assertInstanceOf(AdminServerRestartScreen::class, $done);
        $view = Ansi::strip($done->view());

        self::assertStringContainsString('Restart signal sent', $view, 'the server ack is still shown');
        self::assertStringContainsString('The restart was accepted', $view);
        self::assertStringNotContainsString('cycling', $view, 'implementation copy ("workers cycling") must stay out [phlix-console-admin-055]');
        self::assertStringNotContainsString('master itself never stopped', $view);
        self::assertStringNotContainsString('re-forks the workers', $view);
    }

    /**
     * Source-level pin against regrowth of the bug class: restartCmd() must
     * keep its Cmd::promise wrapper and must not return a bare
     * PromiseInterface closure again.
     */
    public function testRestartCmdStaysWrappedInCmdPromiseAtTheSourceLevel(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Screen/AdminServerRestartScreen.php');

        $start = strpos($source, 'private function restartCmd');
        self::assertIsInt($start, 'restartCmd() must exist');
        $end = strpos($source, 'public function update', $start);
        self::assertIsInt($end);
        $body = substr($source, $start, $end - $start);

        self::assertStringContainsString('Cmd::promise(', $body, 'the restart Cmd must ride the AsyncCmd rail');
        self::assertSame(
            0,
            preg_match('/return\s+function\s*\(\s*\)\s*:\s*[^\n{]*PromiseInterface/', $body),
            'a closure returning a bare PromiseInterface is the phlix-console-admin-001 crash class',
        );
    }
}
