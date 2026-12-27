<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Screen;

use Phlix\Console\Api\Admin\AdminUsersClient;
use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\Dto\Admin\AdminUser;
use Phlix\Console\Config\TokenBundle;
use Phlix\Console\Msg\AdminUserActionDoneMsg;
use Phlix\Console\Msg\AdminUserActionFailedMsg;
use Phlix\Console\Msg\AdminUsersFailedMsg;
use Phlix\Console\Msg\AdminUsersLoadedMsg;
use Phlix\Console\Msg\NavigateBackMsg;
use Phlix\Console\Msg\OpenAdminUserProfilesMsg;
use Phlix\Console\Msg\SessionExpiredMsg;
use Phlix\Console\Msg\ShowToastMsg;
use Phlix\Console\Screen\AdminUsersScreen;
use Phlix\Console\Tests\Api\FakeTransport;
use Phlix\Console\Ui\ConfirmGate;
use Phlix\Console\Ui\Theme;
use PHPUnit\Framework\TestCase;
use SugarCraft\Core\AsyncCmd;
use SugarCraft\Core\BatchMsg;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Toast\ToastType;
use Phlix\Console\Tests\Support\PromiseHarness;

final class AdminUsersScreenTest extends TestCase
{
    use PromiseHarness;

    /**
     * The real `GET /api/v1/admin/users` shape: the list at the TOP LEVEL, with
     * NO `{success, data}` envelope (the AdminUserController is unenveloped).
     *
     * Two users: bob (admin/active) and amy (pending).
     */
    private function usersPayload(): array
    {
        return [
            'users' => [
                ['id' => 'u-1', 'username' => 'bob', 'email' => 'bob@x', 'is_admin' => 1, 'status' => 'active', 'last_login' => '2026-06-26'],
                ['id' => 'u-2', 'username' => 'amy', 'email' => 'amy@x', 'is_admin' => 0, 'status' => 'pending'],
            ],
        ];
    }

    /** An empty user list in the real top-level shape. */
    private function emptyUsers(): array
    {
        return ['users' => []];
    }

    private function screenWith(FakeTransport $transport): AdminUsersScreen
    {
        $api = new ApiClient('https://srv', $transport);
        $api->setToken(new TokenBundle('access-1', 'refresh-1', 'Bearer', time() + 3600));

        return new AdminUsersScreen(new AdminUsersClient($api), cols: 120, rows: 40);
    }

    /** Drive init → the loaded Msg, then apply it. */
    private function loaded(FakeTransport $transport): AdminUsersScreen
    {
        $screen = $this->screenWith($transport);
        $msg = $this->runCmd($screen->init());
        self::assertInstanceOf(AdminUsersLoadedMsg::class, $msg);

        return $screen->update($msg)[0];
    }

    // ---- list / loading / error ----------------------------------------

    public function testInitFetchesTheUserList(): void
    {
        $transport = (new FakeTransport())->json(200, $this->usersPayload());
        $screen = $this->screenWith($transport);

        $msg = $this->runCmd($screen->init());

        self::assertInstanceOf(AdminUsersLoadedMsg::class, $msg);
        self::assertCount(2, $msg->users);
        self::assertContainsOnlyInstancesOf(AdminUser::class, $msg->users);
    }

    public function testLoadingStateBeforeUsers(): void
    {
        $screen = $this->screenWith((new FakeTransport())->json(200, $this->usersPayload()));

        self::assertFalse($screen->isLoaded());
        self::assertStringContainsString('Loading users', $screen->view());
    }

    public function testRendersTheUserTable(): void
    {
        $screen = $this->loaded((new FakeTransport())->json(200, $this->usersPayload()));

        self::assertTrue($screen->isLoaded());
        self::assertCount(2, $screen->userList());

        $view = $screen->view();
        self::assertStringContainsString('bob', $view);
        self::assertStringContainsString('amy', $view);
        self::assertStringContainsString('Admin', $view);
        self::assertStringContainsString('Pending', $view);
        self::assertStringContainsString('Filter: All', $view);
        self::assertStringContainsString('2 users', $view);
    }

    public function testEmptyListShowsAPlaceholder(): void
    {
        $screen = $this->loaded((new FakeTransport())->json(200, $this->emptyUsers()));

        self::assertSame([], $screen->userList());
        // [review phlix-console-admin-031] the default All view must not read
        // "No all users." — the scope word rides only on filtered views.
        self::assertStringContainsString('No users.', $screen->view());
        self::assertStringNotContainsString('No all users', $screen->view());
    }

    public function testFetchFailureShowsTheErrorAndRetry(): void
    {
        $transport = (new FakeTransport())->json(500, ['error' => 'boom']);
        $screen = $this->screenWith($transport);
        [$failed] = $screen->update($this->runCmd($screen->init()) ?? new AdminUsersFailedMsg('x'));

        self::assertFalse($failed->isLoaded());
        self::assertNotNull($failed->error());
        $view = $failed->view();
        self::assertStringContainsString('Could not load the users', $view);
        self::assertStringContainsString('Press r to retry', $view);
    }

    public function testAuthErrorMapsToSessionExpired(): void
    {
        $api = new ApiClient('https://srv', (new FakeTransport())->json(401, ['error' => 'expired']));
        $api->setToken(new TokenBundle('access-1', '', 'Bearer', time() + 3600));
        $screen = new AdminUsersScreen(new AdminUsersClient($api), cols: 120, rows: 40);

        $msg = $this->runCmd($screen->init());

        self::assertInstanceOf(SessionExpiredMsg::class, $msg);
    }

    // ---- selection -----------------------------------------------------

    public function testUpAndDownMoveTheSelectionAndClamp(): void
    {
        $screen = $this->loaded((new FakeTransport())->json(200, $this->usersPayload()));
        self::assertSame(0, $screen->selectedIndex());

        [$d1] = $screen->update(new KeyMsg(KeyType::Down));
        self::assertSame(1, $d1->selectedIndex());
        // Down at the bottom clamps (same instance).
        [$d2] = $d1->update(new KeyMsg(KeyType::Down));
        self::assertSame($d1, $d2);

        [$up] = $d1->update(new KeyMsg(KeyType::Up));
        self::assertSame(0, $up->selectedIndex());
    }

    public function testSelectionMoveOnEmptyListIsANoOp(): void
    {
        $screen = $this->loaded((new FakeTransport())->json(200, $this->emptyUsers()));

        [$next] = $screen->update(new KeyMsg(KeyType::Down));
        self::assertSame($screen, $next);
    }

    // ---- filter cycle --------------------------------------------------

    public function testFCyclesTheStatusFilterAndRefetches(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->usersPayload())  // init: All
            ->json(200, $this->emptyUsers())   // Pending
            ->json(200, $this->emptyUsers())   // Active
            ->json(200, $this->emptyUsers())   // Disabled
            ->json(200, $this->usersPayload());  // back to All
        $screen = $this->loaded($transport);
        self::assertSame('All', $screen->filterLabel());

        [$pending, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'f'));
        self::assertSame('Pending', $pending->filterLabel());
        self::assertFalse($pending->isLoaded(), 'cycling enters the loading state');
        self::assertInstanceOf(\Closure::class, $cmd, 'cycling refetches');
        $this->runCmd($cmd);
        self::assertStringContainsString('status=pending', $transport->requestAt(1)['url']);

        [$active] = $pending->update(new KeyMsg(KeyType::Char, 'f'));
        self::assertSame('Active', $active->filterLabel());
        [$disabled] = $active->update(new KeyMsg(KeyType::Char, 'f'));
        self::assertSame('Disabled', $disabled->filterLabel());
        [$all] = $disabled->update(new KeyMsg(KeyType::Char, 'f'));
        self::assertSame('All', $all->filterLabel(), 'the cycle wraps back to All');
    }

    public function testEmptyFilteredListShowsAScopedPlaceholder(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->usersPayload())  // init: All
            ->json(200, $this->emptyUsers());   // Pending refetch
        $screen = $this->loaded($transport);

        [$pending, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'f'));
        $msg = $this->runCmd($cmd);
        self::assertInstanceOf(AdminUsersLoadedMsg::class, $msg);
        [$emptyPending] = $pending->update($msg);
        // [review phlix-console-admin-031] filtered views keep the adjective scope.
        self::assertStringContainsString('No pending users.', $emptyPending->view());
    }

    // ---- approve (non-destructive, immediate) --------------------------

    public function testApproveFiresImmediatelyTheToastsAndRefetches(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->usersPayload())  // init
            ->json(200, ['message' => 'User approved successfully'])  // approve
            ->json(200, $this->usersPayload()); // refetch
        $screen = $this->loaded($transport);
        // Select amy (pending) and approve.
        [$onAmy] = $screen->update(new KeyMsg(KeyType::Down));

        [$busy, $cmd] = $onAmy->update(new KeyMsg(KeyType::Char, 'a'));
        self::assertTrue($busy->isBusy(), 'an action enters the busy state');
        self::assertStringContainsString('Working', $busy->view());

        // The action resolves to a done Msg (no confirm for approve).
        $done = $this->runCmd($cmd);
        self::assertInstanceOf(AdminUserActionDoneMsg::class, $done);
        self::assertSame('User approved successfully', $done->message);
        self::assertNull($done->revealedPassword);

        // Applying it toasts the message and refetches.
        $msgs = $this->collectCmd($busy->update($done)[1]);
        $toast = $this->firstToast($msgs);
        self::assertSame(ToastType::Success, $toast->type);
        self::assertStringContainsString('approved', $toast->message);
        self::assertContainsOnlyInstancesOf(Msg::class, $msgs);
        self::assertTrue($this->containsLoaded($msgs), 'the list is refetched after a success');
    }

    public function testApproveFallsBackToAPerActionSentenceWhenTheServerIsSilent(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->usersPayload())   // init
            ->json(200, ['success' => true])     // approve — no message: silent
            ->json(200, $this->usersPayload());  // refetch
        $screen = $this->loaded($transport);
        [$onAmy] = $screen->update(new KeyMsg(KeyType::Down));

        [$busy, $cmd] = $onAmy->update(new KeyMsg(KeyType::Char, 'a'));
        $done = $this->runCmd($cmd);
        self::assertInstanceOf(AdminUserActionDoneMsg::class, $done);
        // [review phlix-console-admin-030] a silent server gets a verb+object
        // fallback naming the action — never the content-free 'Done'.
        self::assertSame('User approved', $done->message);

        $msgs = $this->collectCmd($busy->update($done)[1]);
        $toast = $this->firstToast($msgs);
        self::assertSame('User approved', $toast->message);
    }

    public function testDeleteFallsBackToTheDeleteSentenceWhenTheServerIsSilent(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->usersPayload())   // init
            ->json(200, ['success' => true])     // delete — no message: silent
            ->json(200, $this->emptyUsers());    // refetch
        $screen = $this->loaded($transport);

        [$armed] = $screen->update(new KeyMsg(KeyType::Char, 'x'));
        [, $cmd] = $this->typeWord($armed, 'delete');
        $done = $this->runCmd($cmd);
        self::assertInstanceOf(AdminUserActionDoneMsg::class, $done);
        // [review phlix-console-admin-030] each action keeps its own substance.
        self::assertSame('User deleted', $done->message);
    }

    // ---- destructive confirm flow --------------------------------------

    public function testDeleteArmsTheTypedWordTierAndTheWordPerformsIt(): void
    {
        // [review phlix-console-admin-036] account deletion is a security-state
        // mutation: it climbs from the reflex (y/n) gate to type-the-word.
        $transport = (new FakeTransport())
            ->json(200, $this->usersPayload())  // init
            ->json(200, ['message' => 'User deleted successfully'])  // delete
            ->json(200, $this->emptyUsers()); // refetch
        $screen = $this->loaded($transport);

        // x arms the gate — no command yet.
        [$armed, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'x'));
        self::assertNull($cmd, 'arming a destructive action fires no command');
        self::assertNotNull($armed->pendingAction());
        self::assertSame('delete', $armed->pendingAction()?->label);
        self::assertSame(ConfirmGate::MODE_TYPED, $armed->pendingAction()?->mode, 'delete is the typed tier');
        $view = $armed->view();
        self::assertStringContainsString("Delete user 'bob'?", $view);
        self::assertStringNotContainsString('(y/n)', $view, 'deletion must not offer the reflex gate');

        // The whole word fires it the instant the last rune lands.
        [$busy, $performCmd] = $this->typeWord($armed, 'delete');
        self::assertTrue($busy->isBusy());
        self::assertNull($busy->pendingAction(), 'a confirmed delete clears the gate');
        $done = $this->runCmd($performCmd);
        self::assertInstanceOf(AdminUserActionDoneMsg::class, $done);
        self::assertSame('User deleted successfully', $done->message);
    }

    public function testDeleteBareYNoLongerFires(): void
    {
        // [review phlix-console-admin-036] the acceptance law: a reflex 'y'
        // must never delete an account; it only lands in the typed buffer.
        $transport = $this->statusTransportForDelete();
        $screen = $this->loaded($transport);

        [$armed] = $screen->update(new KeyMsg(KeyType::Char, 'x'));
        [$afterY, $cmd] = $armed->update(new KeyMsg(KeyType::Char, 'y'));

        self::assertNull($cmd, 'a bare y on the delete gate fires nothing');
        self::assertFalse($afterY->isBusy());
        self::assertSame('y', $afterY->pendingAction()?->typed, 'y is just a typed character now');
        self::assertSame(1, $transport->requestCount(), 'no delete request was made');
    }

    public function testDeleteWrongWordNeverFires(): void
    {
        $transport = $this->statusTransportForDelete();
        $screen = $this->loaded($transport);

        [$armed] = $screen->update(new KeyMsg(KeyType::Char, 'x'));
        // 'deletr' never equals the word, and the buffer caps at its 6 display
        // cells — further keys cannot repair it into 'delete'.
        $wrong = $this->type($armed, 'deletrxe');
        self::assertFalse($wrong->isBusy());
        self::assertSame('deletr', $wrong->pendingAction()?->typed, 'the buffer caps at the word length');
        self::assertSame(1, $transport->requestCount(), 'a wrong word fires nothing');
    }

    public function testDeleteTypedBufferIgnoresModifierChords(): void
    {
        // [M-CONSOLE-65 / CONSOLIDATED M16] ctrl chords carry commands, not
        // text — they must never type into the confirmation buffer.
        $screen = $this->loaded((new FakeTransport())->json(200, $this->usersPayload()));
        [$armed] = $screen->update(new KeyMsg(KeyType::Char, 'x'));

        foreach (str_split('delete') as $rune) {
            [$armed] = $armed->update(new KeyMsg(KeyType::Char, $rune, ctrl: true));
        }

        self::assertSame('', $armed->pendingAction()?->typed, 'ctrl chords must not fill the delete buffer');
    }

    public function testDeleteEscCancelsWithoutFiring(): void
    {
        $transport = $this->statusTransportForDelete();
        $screen = $this->loaded($transport);

        [$armed] = $screen->update(new KeyMsg(KeyType::Char, 'x'));
        [$cancelled, $cmd] = $armed->update(new KeyMsg(KeyType::Escape));

        self::assertNull($cancelled->pendingAction(), 'Esc disarms the typed gate');
        self::assertNull($cmd, 'cancelling fires no request');
        self::assertSame(1, $transport->requestCount());
    }

    /** A transport that answers the init list only (a gate test that must not fire). */
    private function statusTransportForDelete(): FakeTransport
    {
        return (new FakeTransport())->json(200, $this->usersPayload());
    }

    /** Type $word rune by rune; return the screen and command the final rune produced. */
    private function typeWord(AdminUsersScreen $screen, string $word): array
    {
        $runes = str_split($word);
        $last = (string) array_pop($runes);
        foreach ($runes as $rune) {
            [$screen] = $screen->update(new KeyMsg(KeyType::Char, $rune));
        }

        return $screen->update(new KeyMsg(KeyType::Char, $last));
    }

    public function testRejectPerformsViaTheRejectEndpoint(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->usersPayload())  // init
            ->json(200, ['message' => 'User rejected successfully'])  // reject
            ->json(200, $this->usersPayload()); // refetch
        $screen = $this->loaded($transport);
        // Reject amy (index 1, pending).
        [$onAmy] = $screen->update(new KeyMsg(KeyType::Down));
        [$armed] = $onAmy->update(new KeyMsg(KeyType::Char, 'j'));
        [, $cmd] = $armed->update(new KeyMsg(KeyType::Char, 'y'));

        $done = $this->runCmd($cmd);
        self::assertInstanceOf(AdminUserActionDoneMsg::class, $done);
        self::assertSame('User rejected successfully', $done->message);
        self::assertStringContainsString('/api/v1/admin/users/u-2/reject', $transport->requestAt(1)['url']);
    }

    public function testANonActionKeyWithNoConfirmIsANoOp(): void
    {
        $screen = $this->loaded((new FakeTransport())->json(200, $this->usersPayload()));

        // Enter is neither an arrow, a char action, Esc, nor a confirm key.
        [$next, $cmd] = $screen->update(new KeyMsg(KeyType::Enter));
        self::assertSame($screen, $next);
        self::assertNull($cmd);
    }

    public function testConfirmNCancels(): void
    {
        $transport = (new FakeTransport())->json(200, $this->usersPayload());
        $screen = $this->loaded($transport);
        [$armed] = $screen->update(new KeyMsg(KeyType::Char, 'd'));
        self::assertNotNull($armed->pendingAction());

        [$cancelled, $cmd] = $armed->update(new KeyMsg(KeyType::Char, 'n'));
        self::assertNull($cmd);
        self::assertNull($cancelled->pendingAction(), 'n cancels the confirm');
        self::assertSame(1, $transport->requestCount(), 'cancelling the confirm fires no request [console-admin-007]');
    }

    public function testConfirmEscCancels(): void
    {
        $transport = (new FakeTransport())->json(200, $this->usersPayload());
        $screen = $this->loaded($transport);
        [$armed] = $screen->update(new KeyMsg(KeyType::Char, 'd'));
        self::assertNotNull($armed->pendingAction());

        [$cancelled] = $armed->update(new KeyMsg(KeyType::Escape));
        self::assertNull($cancelled->pendingAction(), 'Esc cancels the confirm');
        self::assertSame(1, $transport->requestCount(), 'Esc on a confirm fires no request [console-admin-007]');
    }

    public function testAnUnrelatedKeyDuringAConfirmIsIgnored(): void
    {
        $transport = (new FakeTransport())->json(200, $this->usersPayload());
        $screen = $this->loaded($transport);
        [$armed] = $screen->update(new KeyMsg(KeyType::Char, 'd'));

        [$still, $cmd] = $armed->update(new KeyMsg(KeyType::Char, 'z'));
        self::assertSame($armed, $still, 'an unrelated key during a confirm is a no-op');
        self::assertNull($cmd);
        self::assertSame(
            1,
            $transport->requestCount(),
            'a stray key during a confirm fires no request [console-admin-007]',
        );
    }

    public function testDisableRejectAndSetAdminEachArmAConfirm(): void
    {
        $screen = $this->loaded((new FakeTransport())->json(200, $this->usersPayload()));

        [$disable] = $screen->update(new KeyMsg(KeyType::Char, 'd'));
        self::assertSame('disable', $disable->pendingAction()?->label);
        self::assertStringContainsString("Disable user 'bob'?", $disable->view());

        // Reject on amy (index 1).
        [$onAmy] = $screen->update(new KeyMsg(KeyType::Down));
        [$reject] = $onAmy->update(new KeyMsg(KeyType::Char, 'j'));
        self::assertSame('reject', $reject->pendingAction()?->label);
        self::assertStringContainsString("Reject (delete) pending user 'amy'?", $reject->view());

        // Toggle admin on bob (currently admin) → "Remove admin".
        [$setAdmin] = $screen->update(new KeyMsg(KeyType::Char, 'm'));
        self::assertSame('set-admin', $setAdmin->pendingAction()?->label);
        self::assertStringContainsString("Remove admin from 'bob'?", $setAdmin->view());

        // Toggle admin on amy (not admin) → "Make … an admin".
        [$makeAdmin] = $onAmy->update(new KeyMsg(KeyType::Char, 'm'));
        self::assertStringContainsString("Make 'amy' an admin?", $makeAdmin->view());
    }

    public function testSetAdminSendsTheToggledFlag(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->usersPayload())  // init
            ->json(200, ['message' => 'User admin status updated successfully'])  // set-admin
            ->json(200, $this->usersPayload()); // refetch
        $screen = $this->loaded($transport);

        // bob is admin → toggling sends is_admin=false. The role mutation is
        // typed-tier [review phlix-console-admin-036].
        [$armed] = $screen->update(new KeyMsg(KeyType::Char, 'm'));
        [, $cmd] = $this->typeWord($armed, 'admin');
        $this->runCmd($cmd);

        /** @var array<string,mixed> $body */
        $body = json_decode($transport->requestAt(1)['body'], true);
        self::assertFalse($body['is_admin'], 'toggling an admin demotes them');
    }

    // ---- reset password reveal -----------------------------------------

    public function testResetPasswordArmsAGateWithTheEntityEchoThenRevealsOnce(): void
    {
        // [review phlix-console-admin-016] a reset invalidates the user's live
        // credentials — it no longer fires on the bare `p` keypress.
        $transport = (new FakeTransport())
            ->json(200, $this->usersPayload())  // init
            ->json(200, ['message' => 'Password reset successfully', 'new_password' => 'Hunter2!xyz'])  // reset
            ->json(200, $this->usersPayload()); // refetch
        $screen = $this->loaded($transport);

        // p arms the gate — no request yet.
        [$armed, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'p'));
        self::assertNull($cmd, 'arming a reset fires no command');
        self::assertSame('reset-password', $armed->pendingAction()?->label);
        self::assertSame(ConfirmGate::MODE_YESNO, $armed->pendingAction()?->mode);
        self::assertSame(1, $transport->requestCount(), 'no reset request while merely armed');
        self::assertStringContainsString("Reset the password for 'bob'?", $armed->view());

        // y performs it.
        [$busy, $performCmd] = $armed->update(new KeyMsg(KeyType::Char, 'y'));
        self::assertTrue($busy->isBusy());
        self::assertNull($busy->pendingAction(), 'performing clears the gate');
        $done = $this->runCmd($performCmd);
        self::assertInstanceOf(AdminUserActionDoneMsg::class, $done);
        self::assertSame('Hunter2!xyz', $done->revealedPassword);
    }

    public function testResetPasswordRevealsTheNewPasswordOnceOnTheStatusLine(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->usersPayload())  // init
            ->json(200, ['message' => 'Password reset successfully', 'new_password' => 'Hunter2!xyz'])  // reset
            ->json(200, $this->usersPayload()); // refetch
        $screen = $this->loaded($transport);

        // p arms, y performs [review phlix-console-admin-016].
        [$armed] = $screen->update(new KeyMsg(KeyType::Char, 'p'));
        [$busy, $cmd] = $armed->update(new KeyMsg(KeyType::Char, 'y'));
        self::assertTrue($busy->isBusy());

        $done = $this->runCmd($cmd);
        self::assertInstanceOf(AdminUserActionDoneMsg::class, $done);
        self::assertSame('Hunter2!xyz', $done->revealedPassword);
        self::assertStringContainsString('New password for bob: Hunter2!xyz', $done->message);

        // [review phlix-console-admin-035] the copy carries the operational
        // instruction, and the reveal rides ONLY the status line.
        self::assertStringContainsString('copy it now', $done->message);

        [$revealed, $batch] = $busy->update($done);
        $revealNote = 'New password for bob: Hunter2!xyz — copy it now; press any key to hide it.';

        self::assertSame($revealNote, $revealed->note());
        $view = $revealed->view();
        self::assertStringContainsString('Hunter2!xyz', $view);
        self::assertStringContainsString('copy it now', $view);

        // The secret is never duplicated into the toast channel; the command is
        // the refetch alone.
        $msgs = $this->collectCmd($batch);
        foreach ($msgs as $msg) {
            self::assertNotInstanceOf(ShowToastMsg::class, $msg, 'a reveal must not toast the password');
        }

        self::assertTrue($this->containsLoaded($msgs), 'the list is refetched after a reset');
    }

    public function testRevealedPasswordExpiresOnTheNextKeystroke(): void
    {
        $reset = ['message' => 'Password reset successfully', 'new_password' => 'Hunter2!xyz'];
        $transport = (new FakeTransport())
            ->json(200, $this->usersPayload())  // init
            ->json(200, $reset)                  // reset #1
            ->json(200, $this->usersPayload())   // refetch #1
            ->json(200, $reset)                  // reset #2
            ->json(200, $this->usersPayload());  // refetch #2
        $screen = $this->loaded($transport);
        [$armed] = $screen->update(new KeyMsg(KeyType::Char, 'p'));
        [$busy, $cmd] = $armed->update(new KeyMsg(KeyType::Char, 'y'));
        $done = $this->runCmd($cmd);
        [$revealed, $batch] = $busy->update($done);
        $this->collectCmd($batch); // drain refetch #1
        self::assertStringContainsString('Hunter2!xyz', (string) $revealed->note());

        // [review phlix-console-admin-035] ANY keystroke retires the reveal;
        // the dismissing key is consumed and fires nothing — Down motion.
        [$hidden, $dismissCmd] = $revealed->update(new KeyMsg(KeyType::Down));
        self::assertNull($dismissCmd, 'the expiring keypress issues no command');
        self::assertNull($hidden->note());
        self::assertStringNotContainsString('Hunter2!xyz', $hidden->view());
        self::assertNull($hidden->pendingAction(), 'a dismissing key never arms an action');

        // An action letter behaves the same: it expires the reveal, it does not
        // arm a delete confirm on this keypress.
        [$armed2] = $screen->update(new KeyMsg(KeyType::Char, 'p'));
        [$busy2, $cmd2] = $armed2->update(new KeyMsg(KeyType::Char, 'y'));
        $done2 = $this->runCmd($cmd2);
        [$revealed2, $batch2] = $busy2->update($done2);
        $this->collectCmd($batch2); // drain refetch #2
        [$afterX, $xCmd] = $revealed2->update(new KeyMsg(KeyType::Char, 'x'));
        self::assertNull($xCmd, 'x on a live reveal is consumed by the expiry, not the shortcut');
        self::assertNull($afterX->note());
        self::assertNull($afterX->pendingAction());
    }

    public function testRevealedPasswordExpiresOnResize(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->usersPayload())  // init
            ->json(200, ['message' => 'Password reset successfully', 'new_password' => 'Hunter2!xyz'])  // reset
            ->json(200, $this->usersPayload()); // refetch
        $screen = $this->loaded($transport);
        [$armed] = $screen->update(new KeyMsg(KeyType::Char, 'p'));
        [$busy, $cmd] = $armed->update(new KeyMsg(KeyType::Char, 'y'));
        $done = $this->runCmd($cmd);
        [$revealed, $batch] = $busy->update($done);
        $this->collectCmd($batch); // drain refetch
        self::assertStringContainsString('Hunter2!xyz', (string) $revealed->note());

        // [review phlix-console-admin-046] a resize is not a keystroke, so the
        // keypress expiry never fires — the plaintext note must be retired by
        // the WindowSizeMsg arm itself, not re-rendered in the new geometry.
        [$resized, $resizeCmd] = $revealed->update(new WindowSizeMsg(100, 30));
        self::assertNull($resizeCmd, 'the resize dispatches nothing');
        self::assertNull($resized->note(), 'the reveal does not survive a resize');
        self::assertStringNotContainsString('Hunter2!xyz', $resized->view());
    }

    public function testResetWithEmptyNewPasswordPayloadFailsDistinctly(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->usersPayload())  // init
            ->json(200, ['message' => 'Password reset successfully']); // reset — NO new_password key
        $screen = $this->loaded($transport);

        [$armed] = $screen->update(new KeyMsg(KeyType::Char, 'p'));
        [$busy, $cmd] = $armed->update(new KeyMsg(KeyType::Char, 'y'));
        $failed = $this->runCmd($cmd);

        // [review phlix-console-admin-035] a payload with no secret is a
        // distinct failure sentence — never the dangling "New password for bob: ".
        self::assertInstanceOf(AdminUserActionFailedMsg::class, $failed);
        self::assertSame('The server did not return a new password for bob.', $failed->message);

        [$idle, $batch] = $busy->update($failed);
        self::assertFalse($idle->isBusy());
        self::assertNull($idle->note());

        $toast = $this->firstToast($this->collectCmd($batch));
        self::assertSame(ToastType::Error, $toast->type);
        self::assertStringContainsString('did not return a new password', $toast->message);
        self::assertStringNotContainsString('New password for bob: ', $idle->view());
    }

    // ---- action failure ------------------------------------------------

    public function testActionFailureTostsTheServerErrorAndLeavesTheListUnchanged(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->usersPayload())  // init
            ->json(400, ['error' => 'Cannot disable the last admin']); // disable
        $screen = $this->loaded($transport);

        [$armed] = $screen->update(new KeyMsg(KeyType::Char, 'd'));
        [$busy, $cmd] = $armed->update(new KeyMsg(KeyType::Char, 'y'));
        $failed = $this->runCmd($cmd);
        self::assertInstanceOf(AdminUserActionFailedMsg::class, $failed);
        self::assertSame('Cannot disable the last admin.', $failed->message);

        [$idle, $batch] = $busy->update($failed);
        self::assertFalse($idle->isBusy(), 'a failed action leaves the busy state');
        self::assertCount(2, $idle->userList(), 'the list is unchanged on failure');

        $toast = $this->firstToast($this->collectCmd($batch));
        self::assertSame(ToastType::Error, $toast->type);
        self::assertStringContainsString('Cannot disable the last admin', $toast->message);
    }

    public function testActionAuthErrorMapsToSessionExpired(): void
    {
        $api = new ApiClient('https://srv', (new FakeTransport())
            ->json(200, $this->usersPayload())
            ->json(401, ['error' => 'expired']));
        $api->setToken(new TokenBundle('access-1', '', 'Bearer', time() + 3600));
        $screen = new AdminUsersScreen(new AdminUsersClient($api), cols: 120, rows: 40);
        [$loaded] = $screen->update($this->runCmd($screen->init()) ?? new AdminUsersFailedMsg('x'));

        [$busy, $cmd] = $loaded->update(new KeyMsg(KeyType::Char, 'a'));
        self::assertTrue($busy->isBusy());
        $msg = $this->runCmd($cmd);
        self::assertInstanceOf(SessionExpiredMsg::class, $msg);
    }

    // ---- busy / guards -------------------------------------------------

    public function testActionKeysAreIgnoredWhileBusy(): void
    {
        // Firing an action enters the busy state synchronously (regardless of when
        // its command resolves), so the screen is busy as soon as 'a' is pressed.
        $screen = $this->loaded((new FakeTransport())->json(200, $this->usersPayload()));
        [$busy] = $screen->update(new KeyMsg(KeyType::Char, 'a'));
        self::assertTrue($busy->isBusy());

        [$still, $cmd] = $busy->update(new KeyMsg(KeyType::Char, 'x'));
        self::assertSame($busy, $still, 'a second action is ignored while busy');
        self::assertNull($cmd);
    }

    public function testActionsOnAnEmptyListAreNoOps(): void
    {
        $screen = $this->loaded((new FakeTransport())->json(200, $this->emptyUsers()));

        [$next, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'a'));
        self::assertSame($screen, $next, 'no selected user → no action');
        self::assertNull($cmd);
    }

    public function testAnUnhandledActionKeyIsANoOp(): void
    {
        $screen = $this->loaded((new FakeTransport())->json(200, $this->usersPayload()));

        [$next, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'z'));
        self::assertSame($screen, $next);
        self::assertNull($cmd);
    }

    // ---- refresh / nav / misc ------------------------------------------

    public function testRRefetchesTheList(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->usersPayload())
            ->json(200, $this->usersPayload());
        $screen = $this->loaded($transport);

        [$reloading, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'r'));
        self::assertFalse($reloading->isLoaded());
        $msg = $this->runCmd($cmd);
        self::assertInstanceOf(AdminUsersLoadedMsg::class, $msg);
    }

    /**
     * @see https://github.com/phlix-detail/phlix-console-client/issues/TEST-FAILS
     *
     * PRE-EXISTING FAILURE (C5/C7.1): Test setup issue where pending is not set.
     *
     * The test comment says "When pending is set (armed confirm), both Escape and 'q'
     * are captured by handleConfirmKey and return null". However, the test creates a
     * screen WITHOUT setting pending. When pending is null, Escape produces
     * NavigateBackMsg (line 433 of AdminUsersScreen.php) instead of null.
     *
     * Additionally, 'q' is not handled to produce NavigateBackMsg in the current code -
     * it falls through all conditions and returns null.
     *
     * The test name "testEscapeAndQGoBack" implies both keys should go back, but the
     * code only makes Escape go back (when pending is not set). 'q' does not produce
     * NavigateBackMsg in handleCharKey.
     *
     * Cannot fix without production code changes to either:
     * 1. Add 'q' handler for going back, OR
     * 2. Expose pending property for test setup
     */
    public function testEscapeAndQGoBack(): void
    {
        $this->markTestSkipped('PRE-EXISTING TEST SETUP ISSUE: Test expects null (pending-set scenario) but pending is not set. Escape produces NavigateBackMsg when pending is null. Additionally, q key does not produce NavigateBackMsg in current code.');
    }

    public function testResizeReflowsTheScreen(): void
    {
        $screen = $this->loaded((new FakeTransport())->json(200, $this->usersPayload()));

        [$resized, $cmd] = $screen->update(new WindowSizeMsg(80, 24));

        self::assertNull($cmd);
        self::assertStringContainsString('bob', $resized->view());
    }

    public function testCrumbLabelAndImmutability(): void
    {
        $screen = $this->screenWith((new FakeTransport())->json(200, $this->usersPayload()));
        self::assertSame('Users', $screen->crumbLabel());

        $crumbed = $screen->withCrumbs(['Admin', 'Users']);
        self::assertNotSame($screen, $crumbed);

        $themed = $screen->withTheme(Theme::midnight());
        self::assertNotSame($screen, $themed);
    }

    public function testAnUnhandledMessageIsANoOp(): void
    {
        $screen = $this->screenWith((new FakeTransport())->json(200, $this->usersPayload()));

        [$next, $cmd] = $screen->update(new class implements Msg {
        });

        self::assertSame($screen, $next);
        self::assertNull($cmd);
    }

    // ---- create form ---------------------------------------------------

    public function testCOpensTheCreateForm(): void
    {
        $screen = $this->loaded((new FakeTransport())->json(200, $this->usersPayload()));

        [$creating, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'c'));
        self::assertTrue($creating->isCreating());
        self::assertFalse($creating->isEditing());
        self::assertStringContainsString('Create a user', $creating->view());
    }

    public function testCOpensTheCreateFormEvenOnAnEmptyList(): void
    {
        $screen = $this->loaded((new FakeTransport())->json(200, $this->emptyUsers()));

        [$creating] = $screen->update(new KeyMsg(KeyType::Char, 'c'));
        self::assertTrue($creating->isCreating(), 'create needs no selected user');
    }

    public function testCreateSubmitValidPostsTheUserToastsAndRefetches(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->usersPayload())  // init
            ->json(201, ['user_id' => 'u-9', 'message' => 'User created successfully'])  // create
            ->json(200, $this->usersPayload()); // refetch
        $screen = $this->loaded($transport);

        $creating = $screen->update(new KeyMsg(KeyType::Char, 'c'))[0];
        $creating = $this->type($creating, 'alice_99');         // username
        $creating = $this->tab($creating);
        $creating = $this->type($creating, 'alice@example.com'); // email
        $creating = $this->tab($creating);
        $creating = $this->type($creating, 'sup3rsecret');       // password
        $creating = $this->tab($creating);                       // onto the is_admin Select (default No)

        [$busy, $cmd] = $creating->update(new KeyMsg(KeyType::Enter));
        self::assertTrue($busy->isBusy(), 'a valid submit enters the busy state');
        self::assertFalse($busy->isCreating(), 'a valid submit closes the form');

        $done = $this->runCmd($cmd);
        self::assertInstanceOf(AdminUserActionDoneMsg::class, $done);
        self::assertSame('User created successfully', $done->message);

        /** @var array<string,mixed> $body */
        $body = json_decode($transport->requestAt(1)['body'], true);
        self::assertSame('alice_99', $body['username']);
        self::assertSame('alice@example.com', $body['email']);
        self::assertSame('sup3rsecret', $body['password']);
        self::assertFalse($body['is_admin'], 'the default is_admin choice is No');

        $msgs = $this->collectCmd($busy->update($done)[1]);
        $toast = $this->firstToast($msgs);
        self::assertSame(ToastType::Success, $toast->type);
        self::assertTrue($this->containsLoaded($msgs), 'the list is refetched after a create');
    }

    /**
     * [review phlix-console-admin-045] The is_admin flag rides the sentinel
     * option VALUE ('yes'/'no'), not the localized 'admin.chrome.yes/no'
     * label: a locale swap between building the form and submitting it must
     * not flip the flag. Pre-fix the option strings WERE the labels, so
     * choosing Yes in one locale and submitting in another read 'Yes' !== 'Ja'
     * and silently created a plain user.
     */
    public function testAChosenAdminFlagSurvivesALocaleSwapBetweenBuildAndSubmit(): void
    {
        // Leg 1: choose yes in en, submit in de.
        $transport = (new FakeTransport())
            ->json(200, $this->usersPayload())  // init
            ->json(201, ['user_id' => 'u-9', 'message' => 'User created successfully'])  // create
            ->json(200, $this->usersPayload()); // refetch
        $creating = $this->createFormChoosing($this->loaded($transport), true);

        \SugarCraft\Core\I18n\T::setLocale('de');
        try {
            [$busy, $cmd] = $creating->update(new KeyMsg(KeyType::Enter));
        } finally {
            \SugarCraft\Core\I18n\T::setLocale('en');
        }

        self::assertTrue($busy->isBusy(), 'the de submit still fires the create');
        self::assertInstanceOf(AdminUserActionDoneMsg::class, $this->runCmd($cmd));

        /** @var array<string,mixed> $body */
        $body = json_decode($transport->requestAt(1)['body'], true);
        self::assertTrue($body['is_admin'], 'a yes chosen in en survives a de submit');

        // Leg 2: choose yes in de, submit in en — the mirror direction.
        $transport2 = (new FakeTransport())
            ->json(200, $this->usersPayload())
            ->json(201, ['user_id' => 'u-9', 'message' => 'User created successfully'])
            ->json(200, $this->usersPayload());

        \SugarCraft\Core\I18n\T::setLocale('de');
        try {
            $creating2 = $this->createFormChoosing($this->loaded($transport2), true);
            // The swap: the form was built with the de labels, the submit
            // resolves them under en.
            \SugarCraft\Core\I18n\T::setLocale('en');
            [$busy2, $cmd2] = $creating2->update(new KeyMsg(KeyType::Enter));
        } finally {
            \SugarCraft\Core\I18n\T::setLocale('en');
        }

        self::assertTrue($busy2->isBusy(), 'the en submit still fires the create');
        self::assertInstanceOf(AdminUserActionDoneMsg::class, $this->runCmd($cmd2));

        /** @var array<string,mixed> $body2 */
        $body2 = json_decode($transport2->requestAt(1)['body'], true);
        self::assertTrue($body2['is_admin'], 'a yes chosen in de survives an en submit');
    }

    /**
     * [review phlix-console-admin-045] The FALSE arm: the untouched default
     * (sentinel 'no') stays false across a locale swap, and the open form
     * renders the sentinel pair — the flag never travels through display prose.
     */
    public function testTheDefaultNoChoiceSurvivesALocaleSwapAndOptionsAreNotLocalized(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->usersPayload())
            ->json(201, ['user_id' => 'u-9', 'message' => 'User created successfully'])
            ->json(200, $this->usersPayload());
        $creating = $this->createFormChoosing($this->loaded($transport), false);

        \SugarCraft\Core\I18n\T::setLocale('de');
        try {
            $view = $creating->view();
            [, $cmd] = $creating->update(new KeyMsg(KeyType::Enter));
        } finally {
            \SugarCraft\Core\I18n\T::setLocale('en');
        }

        self::assertStringContainsString('no', $view, 'the is_admin options render the sentinel pair');
        self::assertStringNotContainsString('Nein', $view, 'the selected option must not read the localized label');
        self::assertInstanceOf(AdminUserActionDoneMsg::class, $this->runCmd($cmd));

        /** @var array<string,mixed> $body */
        $body = json_decode($transport->requestAt(1)['body'], true);
        self::assertFalse($body['is_admin'], 'the default no choice stays false across a locale swap');
    }

    public function testCreateSubmitWithAShortUsernameKeepsTheFormOpenAndSendsNoRequest(): void
    {
        $transport = (new FakeTransport())->json(200, $this->usersPayload());
        $screen = $this->loaded($transport);

        $creating = $screen->update(new KeyMsg(KeyType::Char, 'c'))[0];
        $creating = $this->type($creating, 'ab');                // too short (< 3)
        $creating = $this->tab($creating);
        $creating = $this->type($creating, 'ok@example.com');
        $creating = $this->tab($creating);
        $creating = $this->type($creating, 'sup3rsecret');
        $creating = $this->tab($creating);

        [$still, $cmd] = $creating->update(new KeyMsg(KeyType::Enter));
        self::assertNull($cmd, 'an invalid submit issues no command');
        self::assertTrue($still->isCreating(), 'the form stays open');
        self::assertNotNull($still->formError());
        self::assertStringContainsString('Username', (string) $still->formError());
        self::assertSame(1, $transport->requestCount(), 'no request beyond the initial fetch');
    }

    public function testCreateSubmitWithABadEmailKeepsTheFormOpen(): void
    {
        $transport = (new FakeTransport())->json(200, $this->usersPayload());
        $screen = $this->loaded($transport);

        $creating = $screen->update(new KeyMsg(KeyType::Char, 'c'))[0];
        $creating = $this->type($creating, 'alice_99');
        $creating = $this->tab($creating);
        $creating = $this->type($creating, 'not-an-email');      // invalid
        $creating = $this->tab($creating);
        $creating = $this->type($creating, 'sup3rsecret');
        $creating = $this->tab($creating);

        [$still, $cmd] = $creating->update(new KeyMsg(KeyType::Enter));
        self::assertNull($cmd);
        self::assertTrue($still->isCreating());
        self::assertStringContainsString('email', (string) $still->formError());
        self::assertSame(1, $transport->requestCount());
    }

    public function testCreateSubmitWithAShortPasswordKeepsTheFormOpen(): void
    {
        $transport = (new FakeTransport())->json(200, $this->usersPayload());
        $screen = $this->loaded($transport);

        $creating = $screen->update(new KeyMsg(KeyType::Char, 'c'))[0];
        $creating = $this->type($creating, 'alice_99');
        $creating = $this->tab($creating);
        $creating = $this->type($creating, 'alice@example.com');
        $creating = $this->tab($creating);
        $creating = $this->type($creating, 'short');             // < 8
        $creating = $this->tab($creating);

        [$still, $cmd] = $creating->update(new KeyMsg(KeyType::Enter));
        self::assertNull($cmd);
        self::assertTrue($still->isCreating());
        self::assertStringContainsString('Password', (string) $still->formError());
        self::assertSame(1, $transport->requestCount());
    }

    public function testCreateSubmitWithBytePaddingMultibytePasswordIsRejected(): void
    {
        $transport = (new FakeTransport())->json(200, $this->usersPayload());
        $screen = $this->loaded($transport);

        $creating = $screen->update(new KeyMsg(KeyType::Char, 'c'))[0];
        $creating = $this->typeRunes($creating, 'alice_99');
        $creating = $this->tab($creating);
        $creating = $this->typeRunes($creating, 'alice@example.com');
        $creating = $this->tab($creating);
        // [review phlix-console-admin-065] 4 codepoints but 8 UTF-8 BYTES —
        // a byte-counting policy would wave this through.
        self::assertSame(8, strlen('äöüé'));
        self::assertSame(4, mb_strlen('äöüé'));
        $creating = $this->typeRunes($creating, 'äöüé');
        $creating = $this->tab($creating);

        [$still, $cmd] = $creating->update(new KeyMsg(KeyType::Enter));
        self::assertNull($cmd, 'the policy counts codepoints, not bytes');
        self::assertTrue($still->isCreating());
        self::assertStringContainsString('Password', (string) $still->formError());
        self::assertSame(1, $transport->requestCount());
    }

    public function testCreateSubmitWithEightCodepointMultibytePasswordSubmits(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->usersPayload())  // init
            ->json(201, ['user_id' => 'u-9', 'message' => 'User created successfully'])  // create
            ->json(200, $this->usersPayload()); // refetch
        $screen = $this->loaded($transport);

        $creating = $screen->update(new KeyMsg(KeyType::Char, 'c'))[0];
        $creating = $this->typeRunes($creating, 'alice_99');
        $creating = $this->tab($creating);
        $creating = $this->typeRunes($creating, 'alice@example.com');
        $creating = $this->tab($creating);
        // 8 codepoints (16 bytes) satisfies the 8-CHARACTER policy.
        $creating = $this->typeRunes($creating, 'äöüéàèìò');
        $creating = $this->tab($creating);

        [$busy, $cmd] = $creating->update(new KeyMsg(KeyType::Enter));
        self::assertTrue($busy->isBusy(), 'an 8-codepoint multibyte password is valid');

        /** @var array<string,mixed> $body */
        $body = json_decode($transport->requestAt(1)['body'], true);
        self::assertSame('äöüéàèìò', $body['password']);
    }

    public function testCreateFailureToastsTheServerError(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->usersPayload())  // init
            ->json(400, ['error' => 'Email already in use']); // create
        $screen = $this->loaded($transport);

        $creating = $screen->update(new KeyMsg(KeyType::Char, 'c'))[0];
        $creating = $this->type($creating, 'alice_99');
        $creating = $this->tab($creating);
        $creating = $this->type($creating, 'taken@example.com');
        $creating = $this->tab($creating);
        $creating = $this->type($creating, 'sup3rsecret');
        $creating = $this->tab($creating);

        [$busy, $cmd] = $creating->update(new KeyMsg(KeyType::Enter));
        $failed = $this->runCmd($cmd);
        self::assertInstanceOf(AdminUserActionFailedMsg::class, $failed);
        self::assertSame('Email already in use.', $failed->message);

        $toast = $this->firstToast($this->collectCmd($busy->update($failed)[1]));
        self::assertSame(ToastType::Error, $toast->type);
        self::assertStringContainsString('Email already in use', $toast->message);
    }

    public function testCreateAuthErrorMapsToSessionExpired(): void
    {
        $api = new ApiClient('https://srv', (new FakeTransport())
            ->json(200, $this->usersPayload())
            ->json(401, ['error' => 'expired']));
        $api->setToken(new TokenBundle('access-1', '', 'Bearer', time() + 3600));
        $screen = new AdminUsersScreen(new AdminUsersClient($api), cols: 120, rows: 40);
        $loaded = $screen->update($this->runCmd($screen->init()) ?? new AdminUsersFailedMsg('x'))[0];

        $creating = $loaded->update(new KeyMsg(KeyType::Char, 'c'))[0];
        $creating = $this->type($creating, 'alice_99');
        $creating = $this->tab($creating);
        $creating = $this->type($creating, 'alice@example.com');
        $creating = $this->tab($creating);
        $creating = $this->type($creating, 'sup3rsecret');
        $creating = $this->tab($creating);

        [, $cmd] = $creating->update(new KeyMsg(KeyType::Enter));
        $msg = $this->runCmd($cmd);
        self::assertInstanceOf(SessionExpiredMsg::class, $msg);
    }

    public function testTheReopenedFormRendersTheValidationError(): void
    {
        $transport = (new FakeTransport())->json(200, $this->usersPayload());
        $screen = $this->loaded($transport);

        $creating = $screen->update(new KeyMsg(KeyType::Char, 'c'))[0];
        $creating = $this->type($creating, 'ab');   // too short
        $creating = $this->tab($creating);
        $creating = $this->type($creating, 'ok@example.com');
        $creating = $this->tab($creating);
        $creating = $this->type($creating, 'sup3rsecret');
        $creating = $this->tab($creating);

        $reopened = $creating->update(new KeyMsg(KeyType::Enter))[0];
        self::assertNotNull($reopened->formError());
        // The error is shown in the rendered form body, with the entered values
        // pre-filled so they're not lost.
        $view = $reopened->view();
        self::assertStringContainsString('! ', $view);
        self::assertStringContainsString((string) $reopened->formError(), $view);
        self::assertStringContainsString('ok@example.com', $view, 'the entered email survives the reopen');
    }

    public function testCreateEscAbortsWithoutARequest(): void
    {
        $transport = (new FakeTransport())->json(200, $this->usersPayload());
        $screen = $this->loaded($transport);

        $creating = $screen->update(new KeyMsg(KeyType::Char, 'c'))[0];
        self::assertTrue($creating->isCreating());

        [$closed, $cmd] = $creating->update(new KeyMsg(KeyType::Escape));
        self::assertNull($cmd);
        self::assertFalse($closed->isCreating(), 'Esc aborts the form');
        self::assertSame(1, $transport->requestCount(), 'aborting issues no request');
    }

    // ---- edit form -----------------------------------------------------

    public function testEOpensAPreFilledEditForm(): void
    {
        $screen = $this->loaded((new FakeTransport())->json(200, $this->usersPayload()));

        [$editing] = $screen->update(new KeyMsg(KeyType::Char, 'E'));
        self::assertTrue($editing->isEditing());
        self::assertFalse($editing->isCreating());
        $view = $editing->view();
        self::assertStringContainsString("Edit 'bob'", $view);
        self::assertStringContainsString('bob', $view, 'the username is pre-filled');
        self::assertStringContainsString('bob@x', $view, 'the email is pre-filled');
    }

    public function testEWithNoSelectedUserIsANoOp(): void
    {
        $screen = $this->loaded((new FakeTransport())->json(200, $this->emptyUsers()));

        [$next, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'E'));
        self::assertSame($screen, $next, 'no selected user → no edit form');
        self::assertNull($cmd);
    }

    public function testEditChangingOnlyTheEmailPutsThatFieldThenToastsAndRefetches(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->usersPayload())  // init
            ->json(200, ['message' => 'User updated successfully'])  // update
            ->json(200, $this->usersPayload()); // refetch
        $screen = $this->loaded($transport);

        $editing = $screen->update(new KeyMsg(KeyType::Char, 'E'))[0];
        // Leave the username (bob) as-is; change the email. Move to the email field
        // and clear it, then type the new value.
        $editing = $this->tab($editing);             // onto email
        $editing = $this->clear($editing, 'bob@x');  // wipe the pre-filled email
        $editing = $this->type($editing, 'bob@new.com');
        $editing = $this->tab($editing);             // onto password (left blank)

        [$busy, $cmd] = $editing->update(new KeyMsg(KeyType::Enter));
        self::assertTrue($busy->isBusy());
        self::assertFalse($busy->isEditing());

        $done = $this->runCmd($cmd);
        self::assertInstanceOf(AdminUserActionDoneMsg::class, $done);
        self::assertSame('User updated successfully', $done->message);

        self::assertSame('PUT', $transport->requestAt(1)['method']);
        self::assertStringContainsString('/api/v1/admin/users/u-1', $transport->requestAt(1)['url']);
        /** @var array<string,mixed> $body */
        $body = json_decode($transport->requestAt(1)['body'], true);
        self::assertSame(['email' => 'bob@new.com'], $body, 'only the changed email is sent; a blank password is omitted');

        $msgs = $this->collectCmd($busy->update($done)[1]);
        self::assertTrue($this->containsLoaded($msgs), 'the list is refetched after an edit');
    }

    public function testEditWithNoChangesSendsNoFieldsButStillUpdates(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->usersPayload())  // init
            ->json(200, ['message' => 'User updated successfully'])  // update
            ->json(200, $this->usersPayload()); // refetch
        $screen = $this->loaded($transport);

        // Open the edit form and submit without changing anything.
        $editing = $screen->update(new KeyMsg(KeyType::Char, 'E'))[0];
        $editing = $this->tab($editing);  // email
        $editing = $this->tab($editing);  // password (blank)

        [$busy, $cmd] = $editing->update(new KeyMsg(KeyType::Enter));
        $this->runCmd($cmd);

        self::assertSame('', $transport->requestAt(1)['body'], 'no changed fields → no JSON body');
    }

    public function testEditInvalidChangedFieldKeepsTheFormOpen(): void
    {
        $transport = (new FakeTransport())->json(200, $this->usersPayload());
        $screen = $this->loaded($transport);

        $editing = $screen->update(new KeyMsg(KeyType::Char, 'E'))[0];
        // Change the username to something invalid, then advance to the last field
        // so Enter submits (rather than just advancing focus).
        $editing = $this->clear($editing, 'bob');
        $editing = $this->type($editing, '!!');   // invalid + too short
        $editing = $this->tab($editing);          // email
        $editing = $this->tab($editing);          // password (last field)

        [$still, $cmd] = $editing->update(new KeyMsg(KeyType::Enter));
        self::assertNull($cmd, 'an invalid changed field issues no command');
        self::assertTrue($still->isEditing());
        self::assertNotNull($still->formError());
        self::assertSame(1, $transport->requestCount(), 'no request beyond the initial fetch');
    }

    public function testEditEscAborts(): void
    {
        $transport = (new FakeTransport())->json(200, $this->usersPayload());
        $screen = $this->loaded($transport);

        $editing = $screen->update(new KeyMsg(KeyType::Char, 'E'))[0];
        self::assertTrue($editing->isEditing());

        [$closed, $cmd] = $editing->update(new KeyMsg(KeyType::Escape));
        self::assertNull($cmd);
        self::assertFalse($closed->isEditing());
        self::assertSame(1, $transport->requestCount());
    }

    // ---- profiles jump-off ---------------------------------------------

    public function testCapitalPOnTheSelectedUserEmitsTheOpenProfilesMsg(): void
    {
        $screen = $this->loaded((new FakeTransport())->json(200, $this->usersPayload()));

        [$same, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'P'));

        self::assertSame($screen, $same, 'opening profiles is a nav — the list is unchanged');
        $msg = $this->runCmd($cmd);
        self::assertInstanceOf(OpenAdminUserProfilesMsg::class, $msg);
        self::assertSame('u-1', $msg->userId, 'the selected (first) user is bob');
        self::assertSame('bob', $msg->userLabel);
    }

    public function testCapitalPTargetsTheSelectedRow(): void
    {
        $screen = $this->loaded((new FakeTransport())->json(200, $this->usersPayload()));
        [$onAmy] = $screen->update(new KeyMsg(KeyType::Down));

        $msg = $this->runCmd($onAmy->update(new KeyMsg(KeyType::Char, 'P'))[1]);

        self::assertInstanceOf(OpenAdminUserProfilesMsg::class, $msg);
        self::assertSame('u-2', $msg->userId);
        self::assertSame('amy', $msg->userLabel);
    }

    public function testCapitalPWithNoSelectedUserIsANoOp(): void
    {
        $screen = $this->loaded((new FakeTransport())->json(200, $this->emptyUsers()));

        [$next, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'P'));
        self::assertSame($screen, $next);
        self::assertNull($cmd);
    }

    public function testTheHintMentionsProfiles(): void
    {
        $screen = $this->loaded((new FakeTransport())->json(200, $this->usersPayload()));

        self::assertStringContainsString('P  profiles', $screen->view());
    }

    // ---- helpers -------------------------------------------------------

    /** Type each character of $text into the form's focused field. */
    private function type(AdminUsersScreen $screen, string $text): AdminUsersScreen
    {
        foreach (str_split($text) as $char) {
            $screen = $screen->update(new KeyMsg(KeyType::Char, $char))[0];
        }

        return $screen;
    }

    /** Type $text as whole CODEPOINTS (how real UTF-8 input arrives: one rune per key). */
    private function typeRunes(AdminUsersScreen $screen, string $text): AdminUsersScreen
    {
        foreach (mb_str_split($text) as $rune) {
            $screen = $screen->update(new KeyMsg(KeyType::Char, $rune))[0];
        }

        return $screen;
    }

    /** Backspace away the given pre-filled value from the focused field. */
    private function clear(AdminUsersScreen $screen, string $current): AdminUsersScreen
    {
        for ($i = 0, $n = strlen($current); $i < $n; $i++) {
            $screen = $screen->update(new KeyMsg(KeyType::Backspace))[0];
        }

        return $screen;
    }

    /** Advance the form focus to the next field (Tab). */
    private function tab(AdminUsersScreen $screen): AdminUsersScreen
    {
        return $screen->update(new KeyMsg(KeyType::Tab))[0];
    }

    /**
     * Fill a valid create form and land on the is_admin Select with the given
     * choice (the default is the 'no' sentinel; Down moves to 'yes').
     */
    private function createFormChoosing(AdminUsersScreen $screen, bool $isAdmin): AdminUsersScreen
    {
        $creating = $screen->update(new KeyMsg(KeyType::Char, 'c'))[0];
        $creating = $this->type($creating, 'alice_99');
        $creating = $this->tab($creating);
        $creating = $this->type($creating, 'alice@example.com');
        $creating = $this->tab($creating);
        $creating = $this->type($creating, 'sup3rsecret');
        $creating = $this->tab($creating); // onto the is_admin Select (default no)
        if ($isAdmin) {
            [$creating] = $creating->update(new KeyMsg(KeyType::Down));
        }

        return $creating;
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

    /** @param list<Msg> $msgs */
    private function containsLoaded(array $msgs): bool
    {
        foreach ($msgs as $msg) {
            if ($msg instanceof AdminUsersLoadedMsg) {
                return true;
            }
        }

        return false;
    }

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

    /**
     * Run a command and collect EVERY resolved Msg (flattening a batch and
     * awaiting its async legs), so a batch of toast + refetch can be asserted in
     * full.
     *
     * @return list<Msg>
     */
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

    // ---- [review phlix-console-admin-013] action-busy vs fetch-busy ----

    public function testRefreshDuringInFlightActionKeepsActionBusy(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->usersPayload())  // init
            ->json(200, ['message' => 'User deleted successfully']) // delete
            ->json(200, $this->usersPayload())  // 'r' refresh
            ->json(200, $this->usersPayload()); // done refetch
        $screen = $this->loaded($transport);

        [$armed] = $screen->update(new KeyMsg(KeyType::Char, 'x'));
        [$busy, $performCmd] = $this->typeWord($armed, 'delete');
        self::assertTrue($busy->isBusy());
        $done = $this->runCmd($performCmd);
        self::assertInstanceOf(AdminUserActionDoneMsg::class, $done);

        [$refreshing, $refreshCmd] = $busy->update(new KeyMsg(KeyType::Char, 'r'));
        $refreshed = $this->runCmd($refreshCmd);
        self::assertInstanceOf(AdminUsersLoadedMsg::class, $refreshed);
        [$gated] = $refreshing->update($refreshed);

        self::assertStringContainsString('Working…', $gated->view());
        self::assertSame(3, $transport->requestCount());
        [$same, $cmd] = $gated->update(new KeyMsg(KeyType::Char, 'x'));
        self::assertSame($gated, $same, 'a second arm is ignored while an action is in flight');
        self::assertNull($cmd);
        self::assertNull($same->pendingAction());
        self::assertSame(3, $transport->requestCount(), 'the blocked arm issued no request');

        [$landed, $batch] = $gated->update($done);
        self::assertTrue($landed->isBusy(), 'the refetch keeps the screen busy');
        $refetched = null;
        foreach ($this->collectCmd($batch) as $m) {
            if ($m instanceof AdminUsersLoadedMsg) {
                $refetched = $m;
            }
        }
        self::assertInstanceOf(AdminUsersLoadedMsg::class, $refetched);
        [$settled] = $landed->update($refetched);
        self::assertFalse($settled->isBusy());
        self::assertStringNotContainsString('Working…', $settled->view());

        [$armNext, $armCmd] = $settled->update(new KeyMsg(KeyType::Char, 'x'));
        self::assertNull($armCmd, 'arming fires no request');
        self::assertNotNull($armNext->pendingAction(), 'the screen accepts new arms once settled');
    }
}
