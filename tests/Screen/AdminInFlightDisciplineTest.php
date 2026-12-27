<?php

/**
 * S-cadmin-025: in-flight discipline across the admin mutation screens.
 *
 * Pins the four settle/sequence behaviours the step commands:
 *  - [console-admin-008] AdminDuplicatesScreen arms a merge-busy state: the
 *    second merge, 'm', Enter and 'r' are refused while it is pending, and a
 *    rejected merge renders its failure in-panel (not only as a toast).
 *  - [console-admin-023] sequence tokens: a stale refetch (issued before a
 *    mutation) cannot clear the mutation's busy flag on either the plugin
 *    updates or the webhooks screen; 'r' is gated while a mutation owns the
 *    busy state on both.
 *  - [console-admin-041] the RetriesFailedLoad in-flight latch: 'r' while a
 *    load is outstanding dispatches nothing (covered on the trait host that
 *    arms 'r' ungated, AdminDashboardScreen).
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Screen;

use Phlix\Console\Api\Admin\AdminDashboardClient;
use Phlix\Console\Api\Admin\AdminLibrariesClient;
use Phlix\Console\Api\Admin\AdminPluginsClient;
use Phlix\Console\Api\Admin\AdminWebhooksClient;
use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\Dto\Admin\DuplicateGroup;
use Phlix\Console\Api\Dto\Admin\DuplicateItem;
use Phlix\Console\Config\TokenBundle;
use Phlix\Console\Msg\AdminDuplicatesLoadedMsg;
use Phlix\Console\Msg\AdminMergeDoneMsg;
use Phlix\Console\Msg\AdminMergeFailedMsg;
use Phlix\Console\Msg\AdminPluginUpdateLoadedMsg;
use Phlix\Console\Msg\AdminWebhooksLoadedMsg;
use Phlix\Console\Screen\AdminDashboardScreen;
use Phlix\Console\Screen\AdminDuplicatesScreen;
use Phlix\Console\Screen\AdminPluginUpdateScreen;
use Phlix\Console\Screen\AdminWebhooksScreen;
use Phlix\Console\Tests\Api\FakeTransport;
use PHPUnit\Framework\TestCase;
use SugarCraft\Core\AsyncCmd;
use SugarCraft\Core\BatchMsg;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use Phlix\Console\Tests\Support\PromiseHarness;

final class AdminInFlightDisciplineTest extends TestCase
{
    use PromiseHarness;

    // ---- helpers ---------------------------------------------------------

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

    private function key(string $rune): KeyMsg
    {
        return new KeyMsg(KeyType::Char, $rune);
    }

    private function authedApi(FakeTransport $transport): ApiClient
    {
        $api = new ApiClient('https://srv', $transport);
        $api->setToken(new TokenBundle('access-1', '', 'Bearer', time() + 3600));

        return $api;
    }

    // ---- [console-admin-008] duplicates: busy gate + visible failure ----

    private function duplicatesScreen(FakeTransport $transport, array $groups): AdminDuplicatesScreen
    {
        $screen = new AdminDuplicatesScreen(
            new AdminLibrariesClient($this->authedApi($transport)),
            'l1',
            100,
            30,
        );

        [$ready] = $screen->update(new AdminDuplicatesLoadedMsg('l1', $groups));

        /** @var AdminDuplicatesScreen $ready */
        return $ready;
    }

    /** @return array{AdminDuplicatesScreen, ?\Closure} the busy state + the merge command */
    private function fireMerge(AdminDuplicatesScreen $screen): array
    {
        [$opened] = $screen->update(new KeyMsg(KeyType::Enter));
        [$armed] = $opened->update($this->key('m'));
        $typed = $armed;
        foreach (str_split('merge') as $rune) {
            [$typed, $cmd] = $typed->update($this->key($rune));
            if ($cmd !== null) {
                return [$typed, $cmd];
            }
        }

        $this->fail('the merge gate never fired');
    }

    public function testADuplicatesMergeEntersTheBusyStateAndRefusesKeys(): void
    {
        $group = new DuplicateGroup('k', 'movie', 'l1', new DuplicateItem('m1', 'Film A'), [new DuplicateItem('m2', 'd')]);
        $screen = $this->duplicatesScreen(new FakeTransport(), [$group]);

        [$busy, $cmd] = $this->fireMerge($screen);
        self::assertNotNull($cmd);
        self::assertTrue($busy->isMerging(), 'dispatching the merge marks the screen busy');
        self::assertStringContainsString('Working', $busy->view(), 'the in-flight note renders while the merge runs');

        // 'r' refuses to refetch over the in-flight merge.
        [, $refresh] = $busy->update($this->key('r'));
        self::assertNull($refresh, 'a refetch over a merge in flight is refused');

        // Enter cannot reopen a group (the doorway to 'm') mid-merge.
        [$still, $open] = $busy->update(new KeyMsg(KeyType::Enter));
        self::assertNull($open, 'the group sub-view stays shut while a merge is in flight');
        self::assertTrue($still->isMerging());
    }

    public function testARejectedMergeRendersItsFailureInThePanel(): void
    {
        $transport = new FakeTransport();
        $transport->json(403, ['error' => 'nope']);
        $transport->json(200, ['groups' => []]);
        $group = new DuplicateGroup('k', 'movie', 'l1', new DuplicateItem('m1', 'Film A'), [new DuplicateItem('m2', 'd')]);
        $screen = $this->duplicatesScreen($transport, [$group]);

        [$busy, $cmd] = $this->fireMerge($screen);
        $msg = $this->runCmd($cmd);
        self::assertInstanceOf(AdminMergeFailedMsg::class, $msg);

        [$failed, $toast] = $busy->update($msg);
        self::assertFalse($failed->isMerging(), 'the rejection settles the busy arm');
        self::assertStringContainsString('Merge failed', $failed->view(), 'the failure state is visible in-panel, not only in a toast');
        // The surviving list is still rendered under the failure line: the
        // stale rows are marked as such by the note, not silently kept live.
        self::assertStringContainsString('Film A', $failed->view());
        self::assertNotNull($toast, 'the toast still rides along');

        // Unlocked again: 'r' re-dispatches.
        [, $refresh] = $failed->update($this->key('r'));
        self::assertNotNull($refresh, 'after the settle the keys are live again');
        $this->runCmd($refresh);
        self::assertSame(2, $transport->requestCount(), 'the merge POST and the settled refetch are the only requests');
    }

    public function testAStaleRefetchCannotClearTheDuplicatesMergeBusy(): void
    {
        // The attempt-token belt: a fetch issued BEFORE the merge carries the
        // retired token; its arrival must neither repaint the pre-merge list
        // nor idle the merge arm.
        $group = new DuplicateGroup('k', 'movie', 'l1', new DuplicateItem('m1', 'Film A'), [new DuplicateItem('m2', 'd')]);
        $screen = $this->duplicatesScreen(new FakeTransport(), [$group]);

        [$busy] = $this->fireMerge($screen);

        // A stale arrival tagged with the retired generation 0:
        [$held, $cmd] = $busy->update(new AdminDuplicatesLoadedMsg('l1', [$group, $group], 0));
        self::assertNull($cmd);
        self::assertTrue($held->isMerging(), 'a stale refetch cannot clear the merge-busy flag');
        self::assertCount(1, $held->groups(), 'a stale refetch cannot repaint the list');

        // The live post-merge refetch (issued from the busy state, token 1) settles it.
        [$idle] = $busy->update(new AdminDuplicatesLoadedMsg('l1', [], 1));
        self::assertFalse($idle->isMerging(), 'the merge-scoped refetch ends the wait');
    }

    public function testASuccessfulMergeRefetchStaysTaggedLive(): void
    {
        // The post-merge batch's fetch is issued from the busy state, so its
        // arrival carries the live token and settles the wait.
        $transport = new FakeTransport();
        $transport->json(200, ['moved' => 1, 'deleted' => 1]);
        $transport->json(200, ['groups' => []]);
        $group = new DuplicateGroup('k', 'movie', 'l1', new DuplicateItem('m1', 'Film A'), [new DuplicateItem('m2', 'd')]);
        $screen = $this->duplicatesScreen($transport, [$group]);

        [$busy, $cmd] = $this->fireMerge($screen);
        $done = $this->runCmd($cmd);
        self::assertInstanceOf(AdminMergeDoneMsg::class, $done);

        [$refetching, $refetch] = $busy->update($done);
        self::assertTrue($refetching->isMerging(), 'the busy arm holds across the post-merge refetch');
        // The batch is toast-then-fetch: run both legs and keep the list msg.
        $dispatched = $refetch();
        self::assertInstanceOf(BatchMsg::class, $dispatched);
        $landed = null;
        foreach ($dispatched->cmds as $leg) {
            $msg = $this->runCmd($leg);
            if ($msg instanceof AdminDuplicatesLoadedMsg) {
                $landed = $msg;
            }
        }
        self::assertInstanceOf(AdminDuplicatesLoadedMsg::class, $landed);
        self::assertSame(1, $landed->seq, 'the post-merge refetch carries the live token');

        [$idle] = $refetching->update($landed);
        self::assertFalse($idle->isMerging(), 'the tagged arrival settles the merge');
    }

    // ---- [console-admin-023] plugin updates: token + gated r ------------

    /** @return list<array{name:string,current_version:string,latest_version:string}> */
    private function pluginUpdateRow(): array
    {
        return [['name' => 'trakt', 'current_version' => '1.0', 'latest_version' => '1.1']];
    }

    public function testAStalePluginUpdateLoadedCannotClearBusyMidWrite(): void
    {
        $screen = new AdminPluginUpdateScreen(new AdminPluginsClient($this->authedApi(new FakeTransport())));

        // Drive a mutation: 'a' retires the fetch attempt.
        [$busy, $cmd] = $screen->update($this->key('a'));
        self::assertNotNull($cmd);
        self::assertSame(1, $busy->fetchSeq(), 'the toggle retires the previous fetch attempt');

        // A refetch issued before the toggle (token 0) lands mid-write:
        [$held] = $busy->update(new AdminPluginUpdateLoadedMsg('stable', false, $this->pluginUpdateRow(), 0));
        self::assertStringContainsString('Working', $held->view(), 'a stale Loaded must not clear busy mid-write');

        // The mutation's own settle (the done-arm refetch, token 1) does:
        [$idle] = $busy->update(new AdminPluginUpdateLoadedMsg('stable', false, $this->pluginUpdateRow(), 1));
        self::assertStringNotContainsString('Working', $idle->view(), 'the live-token arrival clears busy');
    }

    public function testRIsRefusedWhileAPluginUpdateMutationIsInFlight(): void
    {
        $transport = new FakeTransport();
        $screen = new AdminPluginUpdateScreen(new AdminPluginsClient($this->authedApi($transport)));

        [$busy] = $screen->update($this->key('a'));
        [, $cmd] = $busy->update($this->key('r'));
        self::assertNull($cmd, 'no refetch may be issued over an in-flight mutation');
        self::assertSame(0, $transport->requestCount(), 'the refused r dispatches nothing (the toggle was never run)');
    }

    // ---- [console-admin-023] webhooks: token + gated r ------------------

    private function webhooksEnvelope(array $subscriptions, int $total): array
    {
        return ['success' => true, 'data' => ['subscriptions' => $subscriptions, 'total' => $total]];
    }

    private function webhooksLoaded(FakeTransport $transport): AdminWebhooksScreen
    {
        $screen = new AdminWebhooksScreen(new AdminWebhooksClient($this->authedApi($transport)), cols: 120, rows: 40);
        $msg = $this->runCmd($screen->init());
        self::assertInstanceOf(AdminWebhooksLoadedMsg::class, $msg);

        return $screen->update($msg)[0];
    }

    public function testAStaleWebhooksLoadedCannotClearMutatingMidWrite(): void
    {
        $row = ['id' => 'w-1', 'url' => 'https://one.test/hook', 'events' => ['media.play'], 'is_active' => true];
        $transport = (new FakeTransport())
            ->json(200, $this->webhooksEnvelope([$row], 1))
            ->json(204, []) // the DELETE
            ->json(200, $this->webhooksEnvelope([], 0)); // the mutation's own refetch
        $screen = $this->webhooksLoaded($transport);

        [$armed] = $screen->update($this->key('x'));
        [$busy, $cmd] = $armed->update($this->key('y'));
        self::assertTrue($busy->isBusy(), 'the delete enters the mutating state');

        // A list refetch issued BEFORE the delete (token 0) lands mid-write:
        [$held] = $busy->update(new AdminWebhooksLoadedMsg([], 0));
        self::assertTrue($held->isBusy(), 'the list refresh is not the mutation — a stale arrival keeps busy');

        // The mutation's own settle (the chained refetch, live token) ends it.
        $msg = $this->runCmd($cmd);
        self::assertInstanceOf(AdminWebhooksLoadedMsg::class, $msg);
        self::assertSame(1, $msg->seq, 'the chained refetch carries the mutation token');
        [$idle] = $busy->update($msg);
        self::assertFalse($idle->isBusy(), 'the mutation settles on its own arrival');
    }

    public function testRIsRefusedWhileAWebhookMutationIsInFlight(): void
    {
        $row = ['id' => 'w-1', 'url' => 'https://one.test/hook', 'events' => ['media.play'], 'is_active' => true];
        $transport = (new FakeTransport())
            ->json(200, $this->webhooksEnvelope([$row], 1))
            ->json(204, []);
        $screen = $this->webhooksLoaded($transport);

        [$armed] = $screen->update($this->key('x'));
        [$busy] = $armed->update($this->key('y'));

        [, $cmd] = $busy->update($this->key('r'));
        self::assertNull($cmd, 'a refetch over an in-flight mutation is refused');
    }

    // ---- [console-admin-041] the trait's in-flight latch ----------------

    public function testRetryIsInertWhileALoadIsInFlight(): void
    {
        // AdminDashboardScreen arms 'r' ungated — the latch lives in the
        // trait, so the second press over an outstanding fetch dispatches
        // nothing.
        $transport = new FakeTransport();
        $screen = new AdminDashboardScreen(new AdminDashboardClient($this->authedApi($transport)));

        // The fresh screen is loading (init is dispatched by the host, not by
        // update()); 'r' must not stack a second fan-out.
        [, $cmd] = $screen->update($this->key('r'));
        self::assertNull($cmd, 'retry over an in-flight load is inert');
        self::assertSame(0, $transport->requestCount(), 'the inert latch sends no request');
    }
}
