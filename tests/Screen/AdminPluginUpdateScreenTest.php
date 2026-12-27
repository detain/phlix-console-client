<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Screen;

use Phlix\Console\Api\Admin\AdminPluginsClient;
use Phlix\Console\Api\Admin\AdminServerSettingsClient;
use Phlix\Console\Api\ApiClient;
use Phlix\Console\Msg\AdminPluginUpdateActionDoneMsg;
use Phlix\Console\Msg\AdminPluginUpdateActionFailedMsg;
use Phlix\Console\Msg\AdminPluginUpdateFailedMsg;
use Phlix\Console\Msg\AdminPluginUpdateLoadedMsg;
use Phlix\Console\Screen\AdminPluginUpdateScreen;
use Phlix\Console\Screen\AdminSettingsScreen;
use Phlix\Console\Tests\Api\FakeTransport;
use PHPUnit\Framework\TestCase;
use SugarCraft\Core\AsyncCmd;
use SugarCraft\Core\BatchMsg;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use Phlix\Console\Tests\Support\PromiseHarness;

/**
 * [review phlix-console-admin-007] A failed load or apply no longer hides the
 * list forever: the error renders ABOVE whatever is loaded, a successful
 * refetch clears it, and `r` refetches from any non-modal state.
 * [review phlix-console-admin-010] An action in flight sets the busy flag, so
 * a second Enter cannot re-dispatch applyPluginUpdates and 'a'/'c' cannot PUT
 * mid-apply. [review phlix-console-admin-052] Both admin loading bodies draw
 * the sibling Skeleton::bars placeholder instead of a static line.
 */
final class AdminPluginUpdateScreenTest extends TestCase
{
    use PromiseHarness;

    /** @return list<array{name:string,current_version:string,latest_version:string}> */
    private static function updateRow(): array
    {
        return [['name' => 'trakt', 'current_version' => '1.0', 'latest_version' => '1.1']];
    }

    private static function loadedMsg(int $seq = 0): AdminPluginUpdateLoadedMsg
    {
        return new AdminPluginUpdateLoadedMsg('stable', false, self::updateRow(), $seq);
    }

    /** A screen already showing the one-row update list (channel stable, auto off). */
    private function loadedScreen(FakeTransport $transport): AdminPluginUpdateScreen
    {
        $screen = new AdminPluginUpdateScreen(new AdminPluginsClient(new ApiClient('https://srv', $transport)));

        [$loaded] = $screen->update(self::loadedMsg());

        return $loaded;
    }

    public function testAFailedApplyRendersItsErrorAboveTheLoadedList(): void
    {
        $screen = $this->loadedScreen(new FakeTransport());

        [$failed] = $screen->update(new AdminPluginUpdateActionFailedMsg('Failed: boom'));
        $view = $failed->view();

        self::assertStringContainsString(
            'boom',
            $view,
            'the apply error surfaces on the body, not only as a toast',
        );
        self::assertStringContainsString('trakt', $view, 'coexistence: the loaded list survives the failed apply');
        self::assertStringContainsString(
            'Press r to retry',
            $view,
            'the retry affordance the sibling admin screens carry',
        );
    }

    public function testASuccessfulRefetchClearsTheStaleError(): void
    {
        $screen = $this->loadedScreen(new FakeTransport());

        [$failed] = $screen->update(new AdminPluginUpdateActionFailedMsg('Failed: boom'));
        [$refetched] = $failed->update(self::loadedMsg());
        $view = $refetched->view();

        self::assertStringNotContainsString('boom', $view, 'withUpdates clears the error (phlix-console-admin-007)');
        self::assertStringNotContainsString('Press r to retry', $view);
        self::assertStringContainsString('trakt', $view);
    }

    public function testRRefetchesAndClearsTheError(): void
    {
        $transport = (new FakeTransport())
            ->json(200, ['updates' => self::updateRow()])
            ->json(200, ['auto_update' => false])
            ->json(200, ['channel' => 'stable']);
        $screen = $this->loadedScreen($transport);

        [$failed] = $screen->update(new AdminPluginUpdateActionFailedMsg('Failed: boom'));
        [$retrying, $cmd] = $failed->update(new KeyMsg(KeyType::Char, 'r'));

        self::assertNotNull($cmd, 'r dispatches the refetch from any non-modal state');
        $this->dispatch($cmd);

        self::assertSame(3, $transport->requestCount(), 'the refetch re-runs the three-way load');
        self::assertStringNotContainsString(
            'boom',
            $retrying->view(),
            'r clears the error while the fetch is outstanding',
        );
    }

    public function testAFailedLoadOnAFreshScreenShowsTheErrorWithoutTheSkeleton(): void
    {
        $screen = new AdminPluginUpdateScreen(new AdminPluginsClient(new ApiClient('https://srv', new FakeTransport())));

        [$failed] = $screen->update(new AdminPluginUpdateFailedMsg('Could not load the plugin updates.'));
        $view = $failed->view();

        self::assertStringContainsString('Could not load', $view);
        self::assertStringContainsString('Press r to retry', $view);
        self::assertStringNotContainsString('░', $view, 'the skeleton belongs to the loading body, not the error body');
        self::assertFalse($failed->isLoading(), 'an error body is not a loading body');
    }

    public function testTheApplyStaysBusyAcrossTheRefetchSoKeysCannotRedispatch(): void
    {
        $transport = (new FakeTransport())->json(200, ['message' => 'applied']);
        $screen = $this->loadedScreen($transport);

        [$armed] = $screen->update(new KeyMsg(KeyType::Char, 'u'));
        foreach (str_split('update') as $rune) {
            [$armed] = $armed->update(new KeyMsg(KeyType::Char, $rune));
        }

        [$applied, $applyCmd] = $armed->update(new KeyMsg(KeyType::Enter));
        self::assertNotNull($applyCmd);
        self::assertStringContainsString('Working', $applied->view(), 'dispatching the apply enters busy');
        $this->dispatch($applyCmd);
        self::assertSame(1, $transport->requestCount(), 'Enter ships exactly one apply');

        [$busy] = $applied->update(new AdminPluginUpdateActionDoneMsg('Plugin updates applied'));
        self::assertStringNotContainsString(
            'press Enter to confirm',
            $busy->view(),
            'the modal is gone before the refetch lands',
        );
        self::assertStringContainsString('Working', $busy->view(), 'the in-flight note renders while the refetch runs');

        [, $afterA] = $busy->update(new KeyMsg(KeyType::Char, 'a'));
        self::assertNull($afterA, 'a toggle PUT mid-apply is ignored (phlix-console-admin-010)');
        [$afterU] = $busy->update(new KeyMsg(KeyType::Char, 'u'));
        self::assertStringNotContainsString('press Enter to confirm', $afterU->view(), 'u cannot re-arm mid-apply');
        self::assertSame(1, $transport->requestCount(), 'still exactly one dispatched request');

        // [phlix-console-admin-023] the landing refetch carries the live
        // attempt token (the apply retired the previous one); tagged live, it
        // clears busy.
        [$idle] = $busy->update(self::loadedMsg($busy->fetchSeq()));
        self::assertStringNotContainsString('Working', $idle->view(), 'the landing refetch clears busy');
        [$reArmed] = $idle->update(new KeyMsg(KeyType::Char, 'u'));
        self::assertStringContainsString('press Enter to confirm', $reArmed->view(), 'u arms again once idle');
    }

    public function testTheFirstFetchBodyShimmersTheSkeleton(): void
    {
        $screen = new AdminPluginUpdateScreen(new AdminPluginsClient(new ApiClient('https://srv', new FakeTransport())));
        $view = $screen->view();

        self::assertTrue($screen->isLoading(), 'the screen reports loading exactly while it renders that body');
        self::assertStringContainsString('Loading plugin updates', $view);
        self::assertStringContainsString('░', $view, 'the sibling Skeleton::bars placeholder, not a static line');

        [$loaded] = $screen->update(self::loadedMsg());
        self::assertFalse($loaded->isLoading(), 'the tick stops once the table is up');
    }

    public function testPreLoadedStatusShowsDashesNotPropertyDefaults(): void
    {
        $screen = new AdminPluginUpdateScreen(new AdminPluginsClient(new ApiClient('https://srv', new FakeTransport())));

        // [review phlix-console-admin-027] render honesty: while the first fetch
        // is outstanding the screen never learned the auto-update flag or the
        // channel, so the status segments must carry the unknown glyph — not
        // the property defaults dressed up as data.
        $view = $screen->view();
        self::assertStringContainsString('Auto-update: —   Channel: —', $view, 'pre-load status is honest about knowing nothing');
        self::assertStringNotContainsString('Auto-update: OFF', $view, 'the default flag must not render as a real reading');
        self::assertStringNotContainsString('Channel: stable', $view, 'the default channel must not render as a real reading');

        // A failed load is still a not-learned state: the dashes stay.
        [$failed] = $screen->update(new AdminPluginUpdateFailedMsg('Could not load the plugin updates.'));
        self::assertStringContainsString('Auto-update: —   Channel: —', $failed->view(), 'the error body is no more honest than the loading one was');

        // Once the snapshot lands, the real values replace the dashes.
        [$loaded] = $screen->update(self::loadedMsg());
        self::assertStringContainsString('Auto-update: OFF   Channel: stable', $loaded->view(), 'the loaded snapshot carries the learned values');
    }

    public function testTheHintAdvertisesRefresh(): void
    {
        $screen = new AdminPluginUpdateScreen(new AdminPluginsClient(new ApiClient('https://srv', new FakeTransport())));

        self::assertStringContainsString('r  refresh', $screen->view(), 'the key is useless unless it is advertised');
    }

    public function testApplyFailureCarriesItsOwnVerbObjectContext(): void
    {
        // [review phlix-console-admin-030] the three actions must not share a
        // bare 'Failed' — each names itself in the toast.
        $transport = (new FakeTransport())->json(500, ['error' => 'disk full']);
        $screen = $this->loadedScreen($transport);

        [$armed] = $screen->update(new KeyMsg(KeyType::Char, 'u'));
        foreach (str_split('update') as $rune) {
            [$armed] = $armed->update(new KeyMsg(KeyType::Char, $rune));
        }
        [, $applyCmd] = $armed->update(new KeyMsg(KeyType::Enter));

        $msg = $this->dispatch($applyCmd);
        self::assertInstanceOf(AdminPluginUpdateActionFailedMsg::class, $msg);
        self::assertStringStartsWith('Plugin update failed to apply', $msg->message);
    }

    public function testAutoUpdateToggleFailureCarriesItsOwnVerbObjectContext(): void
    {
        $transport = (new FakeTransport())
            ->json(200, ['auto_update' => false])   // pre-read [review console-admin-013]
            ->json(500, ['error' => 'disk full']);  // PUT
        $screen = $this->loadedScreen($transport);

        [, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'a'));
        self::assertNotNull($cmd);

        $msg = $this->dispatch($cmd);
        self::assertInstanceOf(AdminPluginUpdateActionFailedMsg::class, $msg);
        self::assertStringStartsWith('Auto-update toggle failed', $msg->message);
        self::assertSame(2, $transport->requestCount(), 'the failure is the PUT, after the pre-read GET');
    }

    public function testAutoUpdateToggleShipsTheFlipOfTheFreshServerReadingNotTheSnapshot(): void
    {
        // [review console-admin-013] lost-update scenario: the loaded snapshot
        // says auto-update is OFF, but a concurrent admin already turned it ON.
        // Flipping the snapshot would PUT false — re-writing the value the
        // other admin just set. Flipping the FRESH reading PUTs true.
        $transport = (new FakeTransport())
            ->json(200, ['auto_update' => true])    // pre-read: the server moved to ON
            ->json(200, ['message' => 'ok'])         // PUT
            ->json(200, ['updates' => []])           // done-arm refetch (three-way)
            ->json(200, ['auto_update' => true])
            ->json(200, ['channel' => 'stable']);
        // Snapshot says OFF (loadedMsg carries autoUpdate=false).
        $screen = $this->loadedScreen($transport);

        [$busy, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'a'));
        self::assertStringContainsString('Working', $busy->view(), 'the toggle enters busy');

        $msg = $this->dispatch($cmd);
        self::assertInstanceOf(AdminPluginUpdateActionDoneMsg::class, $msg);

        // The first rail is the pre-read GET; the PUT ships the flip of THAT
        // reading. Fresh reading is ON, so the desired next state is OFF —
        // flipping the stale snapshot would have PUT ON again instead.
        self::assertSame('GET', $transport->requests[0]['method'], 'the toggle re-reads before it writes');
        self::assertStringEndsWith('/api/v1/admin/plugins/auto-update', $transport->requests[0]['url']);
        self::assertSame('PUT', $transport->requests[1]['method']);
        self::assertSame(
            ['auto_update' => false],
            json_decode($transport->requests[1]['body'], true),
            'the PUT ships the flip of the fresh reading, not of the snapshot',
        );

        // The post-write re-read: the Done arm refetches the whole snapshot,
        // pinning the server value rather than a client guess.
        [, $batch] = $busy->update($msg);
        $refetched = null;
        foreach ($this->collectAll($batch) as $m) {
            if ($m instanceof AdminPluginUpdateLoadedMsg) {
                $refetched = $m;
            }
        }
        self::assertInstanceOf(AdminPluginUpdateLoadedMsg::class, $refetched, 'the write is followed by a re-read');
        self::assertSame(5, $transport->requestCount(), 'pre-read, PUT, then the three-way refetch');
    }

    /** @return list<Msg> */
    private function collectAll(?\Closure $cmd): array
    {
        if ($cmd === null) {
            return [];
        }
        $result = $cmd();
        if ($result instanceof BatchMsg) {
            $out = [];
            foreach ($result->cmds as $child) {
                foreach ($this->collectAll($child) as $msg) {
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

    public function testChannelSwitchFailureCarriesItsOwnVerbObjectContext(): void
    {
        $transport = (new FakeTransport())->json(500, ['error' => 'disk full']);
        $screen = $this->loadedScreen($transport);

        [$armed] = $screen->update(new KeyMsg(KeyType::Char, 'c'));
        [, $cmd] = $armed->update(new KeyMsg(KeyType::Char, 'd'));
        self::assertNotNull($cmd);

        $msg = $this->dispatch($cmd);
        self::assertInstanceOf(AdminPluginUpdateActionFailedMsg::class, $msg);
        self::assertStringStartsWith('Update channel set failed', $msg->message);
    }

    public function testTheServerApplyMessageSurvivesIntoTheDoneMessage(): void
    {
        // [review phlix-console-admin-030] curated prose is the silent-server
        // fallback only — the server's own sentence rides to the toast.
        $transport = (new FakeTransport())->json(200, ['message' => 'Applied 3 updates']);
        $screen = $this->loadedScreen($transport);

        [$armed] = $screen->update(new KeyMsg(KeyType::Char, 'u'));
        foreach (str_split('update') as $rune) {
            [$armed] = $armed->update(new KeyMsg(KeyType::Char, $rune));
        }
        [, $applyCmd] = $armed->update(new KeyMsg(KeyType::Enter));

        $msg = $this->dispatch($applyCmd);
        self::assertInstanceOf(AdminPluginUpdateActionDoneMsg::class, $msg);
        self::assertSame('Applied 3 updates', $msg->message);
    }

    public function testTheSettingsLoadingBodyShimmersToo(): void
    {
        $screen = new AdminSettingsScreen(new AdminServerSettingsClient(new ApiClient('https://srv', new FakeTransport())));
        $view = $screen->view();

        self::assertTrue($screen->isLoading());
        self::assertStringContainsString(
            'Loading settings',
            $view,
            'the established phrase survives the skeleton swap',
        );
        self::assertStringContainsString(
            '░',
            $view,
            'phlix-console-admin-052: AdminSettingsScreen:458 was a static line',
        );
    }

    public function testAMistypedConfirmKeepsTheGateArmedAndFlashesAnInlineHint(): void
    {
        $screen = $this->loadedScreen(new FakeTransport());

        [$armed] = $screen->update(new KeyMsg(KeyType::Char, 'u'));
        foreach (str_split('updat') as $rune) {
            [$armed] = $armed->update(new KeyMsg(KeyType::Char, $rune));
        }
        // One wrong letter, then submit: 'updatx' is a local typo, not a
        // network failure [review console-admin-028].
        [$armed] = $armed->update(new KeyMsg(KeyType::Char, 'x'));
        [$mismatched] = $armed->update(new KeyMsg(KeyType::Enter));

        $view = $mismatched->view();
        self::assertNotNull($mismatched->pendingAction(), 'the gate survives the mismatch');
        self::assertSame('', $mismatched->pendingAction()->typed, 'the buffer starts fresh for the next attempt');
        self::assertStringContainsString(
            "That didn't match 'update'. Nothing was done.",
            $view,
            'the refusal rides the inline hint under the armed gate',
        );
        self::assertStringContainsString('press Enter to confirm', $view, 'the confirm frame is still on screen');
        self::assertStringNotContainsString(
            'Press r to retry',
            $view,
            'a local typo must not borrow the network-error banner and its retry affordance',
        );

        // Retyping clears the flash, and Escape still cancels from there.
        [$retyped] = $mismatched->update(new KeyMsg(KeyType::Char, 'u'));
        self::assertStringNotContainsString("That didn't match", $retyped->view(), 'the hint is stale once typing resumes');
        [$cancelled] = $mismatched->update(new KeyMsg(KeyType::Escape));
        self::assertNull($cancelled->pendingAction(), 'Escape still disarms the flashed gate');
        self::assertStringNotContainsString("That didn't match", $cancelled->view(), 'the hint leaves with the gate');
    }

    private function dispatch(\Closure $cmd): ?Msg
    {
        $result = $cmd();
        if ($result instanceof AsyncCmd) {
            $msg = $this->hAwait($result->promise);
            if ($msg instanceof \Throwable) {
                throw $msg;
            }

            return $msg;
        }

        return $result instanceof Msg ? $result : null;
    }
}
