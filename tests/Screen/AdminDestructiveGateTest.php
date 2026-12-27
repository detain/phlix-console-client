<?php

/**
 * The cross-screen destructive-gate contract [phlix-console-admin-021].
 *
 * Every mutating rail behind an admin confirmation gate obeys one law: the
 * HTTP request happens ONLY when the accepted command is dispatched — arming
 * fires nothing, rejecting fires nothing, and only the exact accepted gesture
 * (y, the typed word, or Enter on the matching buffer, per screen) produces
 * the single expected rail call. This file pins that law uniformly across the
 * four gate-shaped admin screens (server restart, library actions, duplicate
 * merge, auth-provider disable) so a future screen cannot grow a gate that
 * mutates on the arm keypress.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Screen;

use Phlix\Console\Api\Admin\AdminClient;
use Phlix\Console\Api\Admin\AdminLibrariesClient;
use Phlix\Console\Api\Admin\AdminAuthProvidersClient;
use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\Dto\Admin\AuthProviderState;
use Phlix\Console\Api\Dto\Admin\DuplicateGroup;
use Phlix\Console\Api\Dto\Admin\DuplicateItem;
use Phlix\Console\Api\Dto\Library;
use Phlix\Console\Msg\AdminAuthProvidersLoadedMsg;
use Phlix\Console\Msg\AdminDuplicatesLoadedMsg;
use Phlix\Console\Msg\AdminLibrariesLoadedMsg;
use Phlix\Console\Msg\AdminLibraryActionDoneMsg;
use Phlix\Console\Msg\AdminMergeDoneMsg;
use Phlix\Console\Msg\AdminServerRestartDoneMsg;
use Phlix\Console\Msg\ShowToastMsg;
use Phlix\Console\Screen\AdminAuthProvidersScreen;
use Phlix\Console\Screen\AdminDuplicatesScreen;
use Phlix\Console\Screen\AdminLibrariesScreen;
use Phlix\Console\Screen\AdminServerRestartScreen;
use Phlix\Console\Store\LibrariesStore;
use Phlix\Console\Store\MediaStore;
use Phlix\Console\Tests\Api\FakeTransport;
use Phlix\Console\Ui\ConfirmGate;
use PHPUnit\Framework\TestCase;
use SugarCraft\Core\AsyncCmd;
use SugarCraft\Core\BatchMsg;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Util\Ansi;
use SugarCraft\Toast\ToastType;
use Phlix\Console\Tests\Support\PromiseHarness;

final class AdminDestructiveGateTest extends TestCase
{
    use PromiseHarness;

    // ---- shared driving helpers (ported from AdminBackupScreenTest) ----

    /** @return array{AdminLibrariesClient, FakeTransport} */
    private function librariesWith(FakeTransport $transport): array
    {
        $api = new ApiClient('https://srv', $transport);
        $api->setToken(new \Phlix\Console\Config\TokenBundle('access-1', 'refresh-1', 'Bearer', time() + 3600));

        return [new AdminLibrariesClient($api), $transport];
    }

    private function key(string $rune): KeyMsg
    {
        return new KeyMsg(KeyType::Char, $rune);
    }

    private function libraries(): array
    {
        return [
            Library::fromArray(['id' => 'lib-1', 'name' => 'Movies', 'type' => 'movie', 'item_count' => 42]),
            Library::fromArray(['id' => 'lib-2', 'name' => 'Shows', 'type' => 'series', 'item_count' => 7]),
        ];
    }

    private function librariesScreen(FakeTransport $transport): AdminLibrariesScreen
    {
        $api = new ApiClient('https://srv', $transport);
        $api->setToken(new \Phlix\Console\Config\TokenBundle('access-1', 'refresh-1', 'Bearer', time() + 3600));

        return new AdminLibrariesScreen(
            new AdminLibrariesClient($api),
            new LibrariesStore($api),
            new MediaStore($api),
            cols: 120,
            rows: 40,
        );
    }

    /** Load the libraries screen from direct Msg injection: the gate starts with ZERO requests. */
    private function librariesLoaded(FakeTransport $transport): AdminLibrariesScreen
    {
        $screen = $this->librariesScreen($transport);

        /** @var AdminLibrariesScreen $ready */
        [$ready] = $screen->update(new AdminLibrariesLoadedMsg($this->libraries()));

        return $ready;
    }

    private function pendingLibraryAction(AdminLibrariesScreen $screen): ?ConfirmGate
    {
        // [S-admin-18c] the library arms share the screen's single gate slot.
        return $screen->pendingAction();
    }

    private function pendingMerge(AdminDuplicatesScreen $screen): ?ConfirmGate
    {
        return (function (): ?ConfirmGate {
            return $this->pendingMerge;
        })->call($screen);
    }

    // ---- command runners ----

    private function runCmd(?\Closure $cmd): ?Msg
    {
        if ($cmd === null) {
            return null;
        }
        $result = $cmd();
        if ($result instanceof BatchMsg) {
            foreach ($result->cmds as $child) {
                $msg = $this->runCmd($child);
                if ($msg !== null) {
                    return $msg;
                }
            }

            return null;
        }
        if ($result instanceof AsyncCmd) {
            $msg = $this->hAwait($result->promise);
            if ($msg instanceof \Throwable) {
                throw $msg;
            }

            return $msg instanceof Msg ? $msg : null;
        }

        return $result instanceof Msg ? $result : null;
    }

    /** @return list<Msg> */
    private function collectCmd(?\Closure $cmd): array
    {
        if ($cmd === null) {
            return [];
        }
        $result = $cmd();
        if ($result instanceof BatchMsg) {
            $out = [];
            foreach ($result->cmds as $child) {
                foreach ($this->collectCmd($child) as $msg) {
                    $out[] = $msg;
                }
            }

            return $out;
        }
        if ($result instanceof AsyncCmd) {
            $msg = $this->hAwait($result->promise);
            if ($msg instanceof \Throwable) {
                throw $msg;
            }

            return $msg instanceof Msg ? [$msg] : [];
        }

        return $result instanceof Msg ? [$result] : [];
    }

    private function firstToast(array $msgs): ShowToastMsg
    {
        foreach ($msgs as $msg) {
            if ($msg instanceof ShowToastMsg) {
                return $msg;
            }
        }

        self::fail('expected a ShowToastMsg in the batch');
    }

    // ---- server restart: typed 'restart' + Enter ------------------------

    public function testRestartArmShowsTheInstructionAndFiresNothing(): void
    {
        $transport = new FakeTransport();
        $screen = new AdminServerRestartScreen(new AdminClient(new ApiClient('https://srv', $transport)));

        [$armed, $cmd] = $screen->update($this->key('r'));

        self::assertNull($cmd, 'arming the restart gate dispatches no command');
        self::assertTrue($armed->isConfirming());
        self::assertStringContainsString("Type 'restart' and press Enter to confirm", Ansi::strip($armed->view()));
        self::assertSame(0, $transport->requestCount(), 'arming must never touch the restart rail');
    }

    public function testRestartEscapeCancelsWithoutTouchingTheRail(): void
    {
        $transport = new FakeTransport();
        $screen = new AdminServerRestartScreen(new AdminClient(new ApiClient('https://srv', $transport)));

        [$armed] = $screen->update($this->key('r'));
        [$typed] = $armed->update($this->key('res'));
        [$after, $cmd] = $typed->update(new KeyMsg(KeyType::Escape));

        // [S-cadmin-009 precedence law] while a gate is armed it owns the keys:
        // Escape routes to the gate's cancel arm — the gate disarms, the screen
        // stays put, and the restart rail is never touched. (The old posture
        // let the back-nav consume Escape first, making the gate's cancel a
        // belt, not a path; that drift was console-admin-014.)
        self::assertNull($cmd, 'the armed-gate Escape cancels the gate, not the screen');
        self::assertFalse($after->isConfirming(), 'the gate is disarmed');
        self::assertFalse($after->isRestarting(), 'and nothing restarted');
        self::assertSame(0, $transport->requestCount(), 'Esc answers the gate with a zero-rail cancel');

        // …and once disarmed, the screen's own bindings own the keys again.
        [, $navCmd] = $after->update(new KeyMsg(KeyType::Escape));
        self::assertInstanceOf(\Phlix\Console\Msg\NavigateBackMsg::class, $this->runCmd($navCmd));
        self::assertSame(0, $transport->requestCount(), 'the back-nav still touches no rail');
    }

    public function testRestartWrongWordToastsAndNeverTouchesTheRail(): void
    {
        $transport = new FakeTransport();
        $screen = new AdminServerRestartScreen(new AdminClient(new ApiClient('https://srv', $transport)));

        [$armed] = $screen->update($this->key('r'));
        $typed = $armed;
        foreach (str_split('shut') as $rune) {
            [$typed] = $typed->update($this->key($rune));
        }
        [$after, $cmd] = $typed->update(new KeyMsg(KeyType::Enter));

        self::assertNotNull($cmd, 'a mismatch is answered immediately with a toast');
        $toast = $this->runCmd($cmd);
        self::assertInstanceOf(ShowToastMsg::class, $toast);
        self::assertSame(ToastType::Error, $toast->type);
        self::assertStringContainsString("'restart'", $toast->message);
        self::assertSame(0, $transport->requestCount(), 'a wrong word must never reach the restart rail');
        self::assertFalse($after->isRestarting());
    }

    public function testRestartAcceptTypesTheWordAndFiresExactlyOnePost(): void
    {
        $transport = (new FakeTransport())->json(200, ['success' => true, 'message' => 'Restart signal sent']);
        $screen = new AdminServerRestartScreen(new AdminClient(new ApiClient('https://srv', $transport)));

        [$armed] = $screen->update($this->key('r'));
        $typed = $armed;
        foreach (str_split('restart') as $rune) {
            [$typed] = $typed->update($this->key($rune));
        }
        /** @var AdminServerRestartScreen $busy */
        [$busy, $cmd] = $typed->update(new KeyMsg(KeyType::Enter));

        self::assertTrue($busy->isRestarting());
        $done = $this->runCmd($cmd);
        self::assertInstanceOf(AdminServerRestartDoneMsg::class, $done);
        self::assertSame('Restart signal sent', $done->message);
        self::assertSame(1, $transport->requestCount(), 'the accepted restart is exactly one request');
        self::assertSame('POST', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/admin/restart', $transport->requestAt(0)['url']);
    }

    // ---- library delete: y/n arm on 'd' ---------------------------------

    public function testLibraryDeleteArmPromptsAndFiresNothing(): void
    {
        $transport = new FakeTransport();
        $screen = $this->librariesLoaded($transport);

        [$armed, $cmd] = $screen->update($this->key('d'));

        self::assertNull($cmd, 'arming the delete confirm dispatches no command');
        self::assertNotNull($this->pendingLibraryAction($armed));
        self::assertSame('delete', $this->pendingLibraryAction($armed)?->label);
        self::assertStringContainsString(
            "Delete library 'Movies'? This removes the library and ALL its items. (y/n)",
            Ansi::strip($armed->view()),
        );
        self::assertSame(0, $transport->requestCount(), 'arming must never issue the DELETE');
    }

    public function testLibraryDeleteRejectLeavesZeroRequests(): void
    {
        $transport = new FakeTransport();
        $screen = $this->librariesLoaded($transport);

        [$armed] = $screen->update($this->key('d'));
        /** @var AdminLibrariesScreen $cancelled */
        [$cancelled, $cmd] = $armed->update($this->key('n'));

        self::assertNull($cmd);
        self::assertNull($this->pendingLibraryAction($cancelled), 'n dismisses the armed delete');
        self::assertSame(0, $transport->requestCount());

        // Esc must answer the same question identically.
        [$armedAgain] = $cancelled->update($this->key('d'));
        [, $escCmd] = $armedAgain->update(new KeyMsg(KeyType::Escape));
        self::assertNull($escCmd);
        self::assertSame(0, $transport->requestCount(), 'Esc likewise fires no rail');
    }

    public function testLibraryDeleteAcceptFiresTheDeleteOnceThenRefreshesStatus(): void
    {
        $transport = (new FakeTransport())
            ->json(200, ['message' => 'Library deleted'])      // DELETE .../libraries/lib-1
            ->json(200, ['scan_status' => null]);              // post-done status refresh
        $screen = $this->librariesLoaded($transport);

        [$armed] = $screen->update($this->key('d'));
        /** @var AdminLibrariesScreen $busy */
        [$busy, $cmd] = $armed->update($this->key('y'));

        self::assertTrue($busy->isBusy(), 'the accepted delete moves the screen to busy');
        $done = $this->runCmd($cmd);
        self::assertInstanceOf(AdminLibraryActionDoneMsg::class, $done);

        [$idle, $batch] = $busy->update($done);
        $msgs = $this->collectCmd($batch);
        self::assertSame('Library deleted', $this->firstToast($msgs)->message);
        self::assertFalse($idle->isBusy());

        self::assertSame(2, $transport->requestCount(), 'the DELETE fires once, then only the status read');
        self::assertSame('DELETE', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/libraries/lib-1', $transport->requestAt(0)['url']);
        self::assertStringContainsString('/scan-status', $transport->requestAt(1)['url']);
    }

    // ---- library maintenance arms: prune / clear-* ----------------------

    public function testMaintenanceArmsEachPromptWithTheirOwnVerb(): void
    {
        $transport = new FakeTransport();
        $screen = $this->librariesLoaded($transport);

        [$prune] = $screen->update($this->key('p'));
        self::assertStringContainsString("Prune library 'Movies'? This removes items whose files are gone. (y/n)", Ansi::strip($prune->view()));

        [$clearMeta] = $screen->update($this->key('M'));
        self::assertStringContainsString("Clear metadata for library 'Movies'? Metadata will be re-fetched on next scan. (y/n)", Ansi::strip($clearMeta->view()));

        [$clearArt] = $screen->update($this->key('A'));
        self::assertStringContainsString("Clear artwork cache for library 'Movies'? Artwork will be re-downloaded on next match. (y/n)", Ansi::strip($clearArt->view()));

        self::assertSame(0, $transport->requestCount(), 'no maintenance arm may issue its POST');
    }

    public function testClearMetadataAcceptFiresTheClearMetadataRail(): void
    {
        $transport = (new FakeTransport())
            ->json(200, ['message' => 'Metadata clear queued'])
            ->json(200, ['scan_status' => null]);
        $screen = $this->librariesLoaded($transport);

        [$armed] = $screen->update($this->key('M'));
        /** @var AdminLibrariesScreen $busy */
        [$busy, $cmd] = $armed->update($this->key('y'));
        $done = $this->runCmd($cmd);
        self::assertInstanceOf(AdminLibraryActionDoneMsg::class, $done);

        // The done-Msg draws its toast and re-reads the scan status.
        [, $batch] = $busy->update($done);
        $this->collectCmd($batch);

        self::assertSame(2, $transport->requestCount());
        self::assertSame('POST', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/libraries/lib-1/clear-metadata', $transport->requestAt(0)['url']);
    }

    // ---- library delete-all: typed 'delete' gate (no Enter) -------------

    public function testDeleteAllTypedGateFiresMidWordExactlyOnce(): void
    {
        $transport = (new FakeTransport())
            ->json(200, ['message' => 'All items deleted'])
            ->json(200, ['scan_status' => null]);
        $screen = $this->librariesLoaded($transport);

        [$armed, $armCmd] = $screen->update($this->key('D'));
        self::assertNull($armCmd);
        self::assertStringContainsString("DELETE ALL ITEMS in library 'Movies'?", Ansi::strip($armed->view()));
        self::assertStringContainsString("Type 'delete' to confirm:", Ansi::strip($armed->view()));

        // A partial word must never mutate: feed 'delet' — still armed, still silent.
        $partial = $armed;
        foreach (str_split('delet') as $rune) {
            [$partial, $cmd] = $partial->update($this->key($rune));
            self::assertNull($cmd, 'an incomplete typed word fires no command');
        }
        self::assertSame(0, $transport->requestCount(), 'the gate is silent until the word completes');

        // The final 'e' completes the word — the command is returned at that press.
        /** @var AdminLibrariesScreen $busy */
        [$busy, $fire] = $partial->update($this->key('e'));
        self::assertNotNull($fire, 'completing the word returns the deferred mutation');
        $done = $this->runCmd($fire);
        self::assertInstanceOf(AdminLibraryActionDoneMsg::class, $done);

        // The done-Msg draws its toast and re-reads the scan status.
        [, $batch] = $busy->update($done);
        $this->collectCmd($batch);

        self::assertSame(2, $transport->requestCount());
        self::assertSame('POST', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/libraries/lib-1/delete-all', $transport->requestAt(0)['url']);
        self::assertStringContainsString('confirm=true', $transport->requestAt(0)['url']);
    }

    public function testDeleteAllEscapeCancelsMidWordWithoutMutation(): void
    {
        $transport = new FakeTransport();
        $screen = $this->librariesLoaded($transport);

        [$armed] = $screen->update($this->key('D'));
        $typed = $armed;
        foreach (str_split('del') as $rune) {
            [$typed] = $typed->update($this->key($rune));
        }
        /** @var AdminLibrariesScreen $cancelled */
        [$cancelled, $cmd] = $typed->update(new KeyMsg(KeyType::Escape));

        self::assertNull($cmd);
        self::assertNull($this->pendingLibraryAction($cancelled), 'Esc dismisses the armed delete-all');
        self::assertSame(0, $transport->requestCount());
    }

    // ---- duplicate merge: typed 'merge' gate + degenerate refusal -------

    private function duplicatesScreen(FakeTransport $transport, array $groups): AdminDuplicatesScreen
    {
        [$admin] = $this->librariesWith($transport);
        $screen = new AdminDuplicatesScreen($admin, 'l1', 100, 30);
        /** @var AdminDuplicatesScreen $ready */
        [$ready] = $screen->update(new AdminDuplicatesLoadedMsg('l1', $groups));

        return $ready;
    }

    public function testMergeArmPromptsAndFiresNothing(): void
    {
        $transport = new FakeTransport();
        $group = new DuplicateGroup('k', 'movie', 'l1', new DuplicateItem('m1', 'Big'), [
            new DuplicateItem('m2', 'd1'),
            new DuplicateItem('m3', 'd2'),
        ]);
        $screen = $this->duplicatesScreen($transport, [$group]);

        [$open] = $screen->update(new KeyMsg(KeyType::Enter));
        [$armed, $cmd] = $open->update($this->key('m'));

        self::assertNull($cmd);
        self::assertNotNull($this->pendingMerge($armed));
        self::assertStringContainsString(
            "Merge 2 items into 'Big'? The duplicates will be deleted. Type 'merge' to confirm:",
            Ansi::strip($armed->view()),
        );
        self::assertSame(0, $transport->requestCount(), 'arming a merge must never issue the POST');
    }

    public function testMergeEscapeCancelsMidWordWithoutMutation(): void
    {
        $transport = new FakeTransport();
        $group = new DuplicateGroup('k', 'movie', 'l1', new DuplicateItem('m1', 'Big'), [new DuplicateItem('m2', 'd1')]);
        $screen = $this->duplicatesScreen($transport, [$group]);

        [$open] = $screen->update(new KeyMsg(KeyType::Enter));
        [$armed] = $open->update($this->key('m'));
        $typed = $armed;
        foreach (str_split('merg') as $rune) {
            [$typed, $cmd] = $typed->update($this->key($rune));
            self::assertNull($cmd, 'an incomplete merge word fires nothing');
        }
        /** @var AdminDuplicatesScreen $cancelled */
        [$cancelled, $escCmd] = $typed->update(new KeyMsg(KeyType::Escape));

        self::assertNull($escCmd);
        self::assertNull($this->pendingMerge($cancelled));
        self::assertSame(0, $transport->requestCount());
    }

    public function testMergeAcceptFiresOnceThenRefetchesTheGroups(): void
    {
        $transport = (new FakeTransport())
            ->json(200, ['moved' => 2, 'deleted' => 2])  // POST /media/merge
            ->json(200, ['groups' => []]);              // post-done refetch
        $group = new DuplicateGroup('k', 'movie', 'l1', new DuplicateItem('m1', 'Big'), [
            new DuplicateItem('m2', 'd1'),
            new DuplicateItem('m3', 'd2'),
        ]);
        $screen = $this->duplicatesScreen($transport, [$group]);

        [$open] = $screen->update(new KeyMsg(KeyType::Enter));
        [$armed] = $open->update($this->key('m'));

        // isConfirmed fires on the completed word itself (no Enter in this
        // family): the command arrives on the final 'e', never before.
        $typed = $armed;
        foreach (str_split('merg') as $rune) {
            [$typed, $cmd] = $typed->update($this->key($rune));
            self::assertNull($cmd, 'an incomplete merge word fires no command');
        }
        self::assertSame(0, $transport->requestCount(), 'the gate is silent until the word completes');
        /** @var AdminDuplicatesScreen $busy */
        [$busy, $fire] = $typed->update($this->key('e'));
        self::assertNotNull($fire, 'completing the word returns the deferred mutation');
        self::assertNull($this->pendingMerge($busy), 'the completed word leaves no pending action');

        $done = $this->runCmd($fire);
        self::assertInstanceOf(AdminMergeDoneMsg::class, $done);

        self::assertSame(1, $transport->requestCount());
        self::assertSame('POST', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/admin/media/merge', $transport->requestAt(0)['url']);
        $body = json_decode($transport->requestAt(0)['body'], true);
        self::assertSame(['primary_id' => 'm1', 'duplicate_ids' => ['m2', 'm3']], $body);

        // The done-Msg refetches the list so dead ids cannot be re-armed.
        [, $batch] = $busy->update($done);
        $msgs = $this->collectCmd($batch);
        self::assertSame('Merge complete: 2 moved, 2 deleted', $this->firstToast($msgs)->message);
        self::assertSame(2, $transport->requestCount());
    }

    public function testDegenerateGroupRefusesToArm(): void
    {
        $transport = new FakeTransport();
        // A group with an empty primary id cannot arm a gate at all.
        $noId = new DuplicateGroup('k', 'movie', 'l1', new DuplicateItem('', 'Big'), [new DuplicateItem('m2', 'd')]);
        $screen = $this->duplicatesScreen($transport, [$noId]);

        [$open] = $screen->update(new KeyMsg(KeyType::Enter));
        [$after, $cmd] = $open->update($this->key('m'));

        self::assertNull($cmd);
        self::assertNull($this->pendingMerge($after), 'a degenerate group never arms the destructive gate');
        self::assertSame(0, $transport->requestCount());
    }

    // ---- auth providers: enable direct, disable gated -------------------

    private function providersScreen(FakeTransport $transport, array $providers): AdminAuthProvidersScreen
    {
        $api = new ApiClient('https://srv', $transport);
        $api->setToken(new \Phlix\Console\Config\TokenBundle('access-1', 'refresh-1', 'Bearer', time() + 3600));
        $screen = new AdminAuthProvidersScreen(new AdminAuthProvidersClient($api), 100, 30);
        /** @var AdminAuthProvidersScreen $ready */
        [$ready] = $screen->update(new AdminAuthProvidersLoadedMsg($providers));

        return $ready;
    }

    public function testDisableArmPromptsAndFiresNothing(): void
    {
        $transport = new FakeTransport();
        $screen = $this->providersScreen($transport, [
            new AuthProviderState('oidc', true, true, true),
            new AuthProviderState('github', false, false, false),
        ]);

        [$armed, $cmd] = $screen->update($this->key('e'));

        self::assertNull($cmd, 'arming the disable confirm dispatches no command');
        self::assertSame('oidc', $armed->pendingDisable());
        self::assertStringContainsString("Disable 'oidc'? This can lock out provider sign-in. (y/n)", Ansi::strip($armed->view()));
        self::assertSame(0, $transport->requestCount(), 'arming must never issue the disable POST');
    }

    public function testDisableRejectLeavesZeroRequests(): void
    {
        $transport = new FakeTransport();
        $screen = $this->providersScreen($transport, [new AuthProviderState('oidc', true, true, true)]);

        [$armed] = $screen->update($this->key('e'));
        /** @var AdminAuthProvidersScreen $cancelled */
        [$cancelled, $cmd] = $armed->update($this->key('n'));

        self::assertNull($cmd);
        self::assertNull($cancelled->pendingDisable(), 'n dismisses the armed disable');
        self::assertSame(0, $transport->requestCount());
    }

    public function testDisableAcceptFiresTheDisableRailThenRefetches(): void
    {
        $transport = (new FakeTransport())
            ->json(200, ['success' => true])                      // POST .../oidc/disable
            ->json(200, ['providers' => []]);                     // refetch after toggle
        $screen = $this->providersScreen($transport, [new AuthProviderState('oidc', true, true, true)]);

        [$armed] = $screen->update($this->key('e'));
        /** @var AdminAuthProvidersScreen $busy */
        [$busy, $cmd] = $armed->update($this->key('y'));

        self::assertTrue($busy->isToggling());
        $toggled = $this->runCmd($cmd);
        self::assertInstanceOf(\Phlix\Console\Msg\AdminAuthProvidersToggledMsg::class, $toggled);

        [$settled, $refetch] = $busy->update($toggled);
        $this->runCmd($refetch);

        self::assertSame(2, $transport->requestCount(), 'the disable is one POST plus the authoritative re-read');
        self::assertSame('POST', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/admin/auth-providers/oidc/disable', $transport->requestAt(0)['url']);
        self::assertSame('GET', $transport->requestAt(1)['method']);
    }

    public function testEnableIsNotGatedAndFiresDirectlyOnTheToggleKey(): void
    {
        $transport = (new FakeTransport())
            ->json(200, ['success' => true])                      // POST .../github/enable
            ->json(200, ['providers' => []]);
        $screen = $this->providersScreen($transport, [
            new AuthProviderState('oidc', true, true, true),
            new AuthProviderState('github', false, false, false),
        ]);

        // Move selection to the disabled provider, then 'e'.
        [$moved] = $screen->update($this->key('j'));
        /** @var AdminAuthProvidersScreen $busy */
        [$busy, $cmd] = $moved->update($this->key('e'));

        self::assertNull($busy->pendingDisable(), 'enabling arms no confirm — only the disable half of the toggle is gated');
        self::assertNotNull($cmd, 'the enable fires immediately');
        $toggled = $this->runCmd($cmd);
        self::assertInstanceOf(\Phlix\Console\Msg\AdminAuthProvidersToggledMsg::class, $toggled);
        [, $refetch] = $busy->update($toggled);
        $this->runCmd($refetch);

        self::assertSame(2, $transport->requestCount());
        self::assertSame('POST', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/admin/auth-providers/github/enable', $transport->requestAt(0)['url']);
    }
}
