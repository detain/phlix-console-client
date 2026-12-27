<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Screen;

use Phlix\Console\Api\Admin\AdminWatchHistoryClient;
use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\Dto\Admin\WatchHistoryEntry;
use Phlix\Console\Config\TokenBundle;
use Phlix\Console\Msg\AdminWatchHistoryFailedMsg;
use Phlix\Console\Msg\AdminWatchHistoryLoadedMsg;
use Phlix\Console\Msg\NavigateBackMsg;
use Phlix\Console\Screen\AdminWatchHistoryScreen;
use Phlix\Console\Tests\Api\FakeTransport;
use Phlix\Console\Tests\Support\PromiseHarness;
use PHPUnit\Framework\TestCase;
use SugarCraft\Core\AsyncCmd;
use SugarCraft\Core\BatchMsg;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;

/**
 * The dedicated suite for the admin cross-user watch-history screen
 * [console-admin-019].
 *
 * Every other admin screen in `src/Screen/` has one of these; this screen had
 * only the cross-cutting suites that visit it in passing
 * ({@see AdminAuthErrorArmTest} for its 401 arm, {@see AdminTableViewportTest}
 * for its window, {@see AdminTruncationWidthTest} for its media cell). What
 * nothing pinned was the screen's own contract: that `init()` fetches the page
 * and lands on the loaded carrier, that a failure renders its sentence plus the
 * retry hint, and — the hole that let the 029 crash through — how the progress
 * cell is drawn. The two forked bar renderers this row used to carry diverged
 * in width AND in clamping, so a `progress_percent` of 120 from a buggy
 * producer turned into a negative `str_repeat()` count and a draw-time
 * ValueError that took the whole frame down. The pins below drive the hostile
 * value through the real wire path, end to end, and assert the frame paints.
 */
final class AdminWatchHistoryScreenTest extends TestCase
{
    use PromiseHarness;

    private const LOAD_FAILED = 'Could not load the watch history.';

    private const RETRY_HINT = 'Press r to retry.';

    private const TITLE = 'Admin · Watch History';

    // ---- load / fail ---------------------------------------------------

    public function testInitFetchesTheCrossUserPageAndLandsOnTheLoadedCarrier(): void
    {
        $transport = (new FakeTransport())->json(200, $this->envelope([
            $this->row('wh-1', 'Dune', 50.0, 'playing', '2026-12-01 09:00:00'),
        ]));
        $screen = $this->screenWith($transport);

        $msg = $this->runCmd($screen->init());

        self::assertInstanceOf(AdminWatchHistoryLoadedMsg::class, $msg);
        self::assertCount(1, $msg->entries);
        self::assertContainsOnlyInstancesOf(WatchHistoryEntry::class, $msg->entries);
        self::assertSame('alice', $msg->entries[0]->username);
        self::assertStringContainsString('/api/v1/admin/watch-history', $transport->requestAt(0)['url']);
        self::assertStringContainsString(
            'limit=50',
            $transport->requestAt(0)['url'],
            'the screen asks for its own page size',
        );
    }

    public function testTheFrameIsTheLoadingSkeletonUntilTheFirstLoadLands(): void
    {
        $screen = $this->screenWith((new FakeTransport())->json(200, $this->envelope([])));

        self::assertTrue($screen->isLoading());
        self::assertNull($screen->error());
        $view = $screen->view();
        self::assertStringContainsString(self::TITLE, $view);
        self::assertStringContainsString('Loading watch history', $view);
    }

    public function testTheLoadedFrameRendersEveryColumnOfTheRow(): void
    {
        $screen = $this->loadedScreen([
            $this->row('wh-1', 'Dune', 50.0, 'playing', '2026-12-01 09:00:00'),
        ]);

        self::assertFalse($screen->isLoading());
        self::assertCount(1, $screen->entries());

        $view = $screen->view();
        foreach (['User', 'Profile', 'Media', 'Progress', 'Status', 'Last Watched'] as $heading) {
            self::assertStringContainsString($heading, $view, "the {$heading} column header must be painted");
        }
        self::assertStringContainsString('alice', $view);
        self::assertStringContainsString('Home', $view);
        self::assertStringContainsString('Dune', $view);
        self::assertStringContainsString('[███░░░]', $view);
        self::assertStringContainsString('▶', $view);
        self::assertStringContainsString('2026-12-01 09:00:00', $view);
    }

    public function testAnEmptyListRendersThePlaceholder(): void
    {
        $screen = $this->loadedScreen([]);

        self::assertSame([], $screen->entries());
        self::assertFalse($screen->isLoading());
        self::assertStringContainsString('No watch history found.', $screen->view());
    }

    public function testAFailedFetchRendersTheSentenceAndTheRetryHint(): void
    {
        $transport = (new FakeTransport())->fail(new \RuntimeException('socket died'));
        $screen = $this->screenWith($transport);

        $msg = $this->runCmd($screen->init());

        self::assertInstanceOf(
            AdminWatchHistoryFailedMsg::class,
            $msg,
            'a transport failure lands on the failure carrier',
        );
        self::assertSame(self::LOAD_FAILED, $msg->message);

        [$failed, $cmd] = $screen->update($msg);
        self::assertNull($cmd);
        self::assertFalse($failed->isLoading(), 'a failed load is never also a waiting load');
        self::assertSame(self::LOAD_FAILED, $failed->error());
        $view = $failed->view();
        self::assertStringContainsString(self::LOAD_FAILED, $view);
        self::assertStringContainsString(self::RETRY_HINT, $view);
    }

    public function testTheFailureCarrierReplacesTheLoadedRowsWithTheErrorPanel(): void
    {
        $screen = $this->loadedScreen([
            $this->row('wh-1', 'Dune', 50.0, 'playing', '2026-12-01 09:00:00'),
        ]);

        [$failed, $cmd] = $screen->update(new AdminWatchHistoryFailedMsg('boom'));
        self::assertNull($cmd);
        self::assertSame('boom', $failed->error());

        $view = $failed->view();
        self::assertStringContainsString('boom', $view);
        self::assertStringNotContainsString('Dune', $view, 'the error panel wins over stale rows');
    }

    // ---- progress render -----------------------------------------------

    public function testTheProgressCellIsTheSharedSixCellBar(): void
    {
        $screen = $this->loadedScreen([
            $this->row('wh-1', 'Zero', 0.0, 'watching', '2026-12-01 09:00:00'),
            $this->row('wh-2', 'Half', 50.0, 'watching', '2026-12-01 09:00:00'),
            $this->row('wh-3', 'Whole', 100.0, 'completed', '2026-12-01 09:00:00'),
        ]);

        $view = $screen->view();
        self::assertStringContainsString('[░░░░░░]', $view);
        self::assertStringContainsString('[███░░░]', $view);
        self::assertStringContainsString('[██████]', $view);
    }

    public function testAWirePercentAboveOneHundredRendersAFullBarInsteadOfCrashing(): void
    {
        // The 029 repro driven through the real wire path: the server hands
        // `progress_percent` over unscaled and unvalidated, and the row this
        // screen used to build turned 120 into 7 filled cells out of 6 — a
        // negative empty-count for str_repeat() and a ValueError at draw time.
        $transport = (new FakeTransport())->json(200, $this->envelope([
            $this->row('wh-1', 'Dune', 120, 'playing', '2026-12-01 09:00:00'),
        ]));
        $screen = $this->screenWith($transport);

        $msg = $this->runCmd($screen->init());
        self::assertInstanceOf(AdminWatchHistoryLoadedMsg::class, $msg);
        self::assertSame(
            100.0,
            $msg->entries[0]->progressPercent,
            'the percent is clamped at the DTO source, so no consumer has to survive it',
        );

        [$loaded] = $screen->update($msg);
        self::assertStringContainsString('[██████]', $loaded->view(), 'an overflowing wire percent draws full');
    }

    public function testAWireNegativePercentRendersAnEmptyBar(): void
    {
        $transport = (new FakeTransport())->json(200, $this->envelope([
            $this->row('wh-1', 'Dune', -5, 'watching', '2026-12-01 09:00:00'),
        ]));
        $screen = $this->screenWith($transport);

        $msg = $this->runCmd($screen->init());
        self::assertInstanceOf(AdminWatchHistoryLoadedMsg::class, $msg);
        self::assertSame(0.0, $msg->entries[0]->progressPercent);

        [$loaded] = $screen->update($msg);
        self::assertStringContainsString('[░░░░░░]', $loaded->view());
    }

    public function testTheRendererClampsEvenAHostileValueThatSkipsTheDto(): void
    {
        // The DTO clamp is the first belt; the shared bar is the second. A row
        // built in-process (never through fromArray()) must still paint.
        $entry = new WatchHistoryEntry(
            id: 'wh-1',
            mediaItemId: 'm-1',
            mediaName: 'Dune',
            mediaType: 'movie',
            libraryId: 'l-1',
            userId: 'u-1',
            username: 'alice',
            displayName: 'Alice',
            profileName: 'Home',
            lastWatchedAt: '2026-12-01 09:00:00',
            completedAt: '',
            progressPercent: 120.0,
            playbackStatus: 'playing',
        );

        $screen = $this->screenWith(new FakeTransport());
        [$loaded, $cmd] = $screen->update(new AdminWatchHistoryLoadedMsg([$entry]));

        self::assertNull($cmd);
        self::assertStringContainsString('[██████]', $loaded->view());
    }

    // ---- status + timestamp columns --------------------------------------

    public function testTheStatusColumnMapsEachPlaybackStateToItsSymbol(): void
    {
        $screen = $this->loadedScreen([
            $this->row('wh-1', 'Done', 100.0, 'completed', '2026-12-01 09:00:00'),
            $this->row('wh-2', 'Live', 50.0, 'playing', '2026-12-01 09:00:00'),
            $this->row('wh-3', 'Held', 50.0, 'paused', '2026-12-01 09:00:00'),
            $this->row('wh-4', 'Open', 10.0, 'watching', '2026-12-01 09:00:00'),
        ]);

        $view = $screen->view();
        self::assertStringContainsString('✓', $view);
        self::assertStringContainsString('▶', $view);
        self::assertStringContainsString('⏸', $view);
        self::assertStringContainsString('○', $view);
    }

    public function testTheLastWatchedColumnNormalisesTheWireTimestamp(): void
    {
        $screen = $this->loadedScreen([
            $this->row('wh-1', 'Iso', 50.0, 'playing', '2026-10-28T12:00:00+00:00'),
            $this->row('wh-2', 'Blank', 50.0, 'watching', ''),
            $this->row('wh-3', 'Junk', 50.0, 'watching', 'not-a-real-time'),
        ]);

        $view = $screen->view();
        self::assertStringContainsString(
            '2026-10-28 12:00:00',
            $view,
            'an ISO instant is rendered in the column format',
        );
        self::assertStringContainsString('—', $view, 'an absent timestamp is an em dash, not an empty cell');
        self::assertStringContainsString(
            'not-a-real-time',
            $view,
            'unparseable server text is echoed rather than dropped',
        );
    }

    // ---- selection -----------------------------------------------------

    public function testDownAndUpMoveTheSelectionAndClampAtBothEnds(): void
    {
        $screen = $this->loadedScreen([
            $this->row('wh-1', 'One', 10.0, 'watching', '2026-12-01 09:00:00'),
            $this->row('wh-2', 'Two', 20.0, 'watching', '2026-12-01 09:00:00'),
            $this->row('wh-3', 'Three', 30.0, 'watching', '2026-12-01 09:00:00'),
        ]);
        self::assertSame(0, $screen->selectedIndex());

        [$d1] = $screen->update(new KeyMsg(KeyType::Down));
        self::assertSame(1, $d1->selectedIndex());
        [$d2] = $d1->update(new KeyMsg(KeyType::Char, 'j'));
        self::assertSame(2, $d2->selectedIndex());
        [$d3] = $d2->update(new KeyMsg(KeyType::Char, 'j'));
        self::assertSame($d2, $d3, 'down at the last row clamps');

        [$u1] = $d2->update(new KeyMsg(KeyType::Char, 'k'));
        self::assertSame(1, $u1->selectedIndex());
        [$u2] = $screen->update(new KeyMsg(KeyType::Up));
        self::assertSame($screen, $u2, 'up at the first row clamps');
    }

    public function testThePositionTailTracksTheSelectionOverTheRowCount(): void
    {
        $screen = $this->loadedScreen([
            $this->row('wh-1', 'One', 10.0, 'watching', '2026-12-01 09:00:00'),
            $this->row('wh-2', 'Two', 20.0, 'watching', '2026-12-01 09:00:00'),
            $this->row('wh-3', 'Three', 30.0, 'watching', '2026-12-01 09:00:00'),
        ]);

        self::assertStringContainsString('1/3', $screen->view());
        [$moved] = $screen->update(new KeyMsg(KeyType::Down));
        self::assertStringContainsString('2/3', $moved->view());
    }

    public function testARefetchResetsTheSelectionToTheTopOfTheList(): void
    {
        $screen = $this->loadedScreen([
            $this->row('wh-1', 'One', 10.0, 'watching', '2026-12-01 09:00:00'),
            $this->row('wh-2', 'Two', 20.0, 'watching', '2026-12-01 09:00:00'),
        ]);
        [$moved] = $screen->update(new KeyMsg(KeyType::Down));
        self::assertSame(1, $moved->selectedIndex());

        [$reloaded] = $moved->update(new AdminWatchHistoryLoadedMsg([
            $this->row('wh-1', 'One', 10.0, 'watching', '2026-12-01 09:00:00'),
        ]));
        self::assertSame(0, $reloaded->selectedIndex());
    }

    public function testSelectionKeysOnAnEmptyListAreNoOps(): void
    {
        $screen = $this->loadedScreen([]);

        [$next, $cmd] = $screen->update(new KeyMsg(KeyType::Down));
        self::assertSame($screen, $next);
        self::assertNull($cmd);
    }

    // ---- refresh / filter ----------------------------------------------

    public function testRRefetchesAndClearsTheFailedState(): void
    {
        $transport = (new FakeTransport())
            ->json(500, ['error' => 'boom'])
            ->json(200, $this->envelope([$this->row('wh-1', 'Dune', 50.0, 'playing', '2026-12-01 09:00:00')]));
        $screen = $this->screenWith($transport);

        $failed = $this->runCmd($screen->init());
        self::assertInstanceOf(AdminWatchHistoryFailedMsg::class, $failed);
        [$errored] = $screen->update($failed);

        [$reloading, $cmd] = $errored->update(new KeyMsg(KeyType::Char, 'r'));
        self::assertNotNull($cmd);
        self::assertTrue($reloading->isLoading(), 'a retry is a wait, not a stale error panel');
        self::assertNull($reloading->error());
        self::assertStringNotContainsString(self::RETRY_HINT, $reloading->view());

        $msg = $this->runCmd($cmd);
        self::assertInstanceOf(AdminWatchHistoryLoadedMsg::class, $msg);
        [$loaded] = $reloading->update($msg);
        self::assertStringContainsString('Dune', $loaded->view());
        self::assertSame(2, $transport->requestCount());
    }

    public function testUArmsTheUserFilterWithoutARequestAndTheRefetchStaysUnfiltered(): void
    {
        $transport = (new FakeTransport())->json(200, $this->envelope([
            $this->row('wh-1', 'Dune', 50.0, 'playing', '2026-12-01 09:00:00'),
        ]));
        $screen = $this->screenWith($transport);
        $msg = $this->runCmd($screen->init());
        self::assertInstanceOf(AdminWatchHistoryLoadedMsg::class, $msg);
        [$loaded] = $screen->update($msg);
        self::assertSame(1, $transport->requestCount());

        [$filtering, $cmd] = $loaded->update(new KeyMsg(KeyType::Char, 'u'));
        self::assertNull($cmd, 'arming the filter issues no request');
        self::assertNotSame($loaded, $filtering, 'the filter context is a clone-mutate transition');
        self::assertSame(1, $transport->requestCount());

        // No userId has been written yet (the form clears the context on the
        // next load), so the refetch this state permits must be the whole page.
        $transport->json(200, $this->envelope([]));
        [, $refetch] = $filtering->update(new KeyMsg(KeyType::Char, 'r'));
        self::assertNotNull($refetch);
        self::assertInstanceOf(AdminWatchHistoryLoadedMsg::class, $this->runCmd($refetch));
        self::assertStringNotContainsString(
            'userId=',
            $transport->requestAt(1)['url'],
            'a blank filter sends no userId',
        );
    }

    // ---- navigation / misc ---------------------------------------------

    public function testEscAndQNavigateBack(): void
    {
        $screen = $this->loadedScreen([]);

        [, $escCmd] = $screen->update(new KeyMsg(KeyType::Escape));
        self::assertInstanceOf(NavigateBackMsg::class, $this->runCmd($escCmd));

        [, $qCmd] = $screen->update(new KeyMsg(KeyType::Char, 'q'));
        self::assertInstanceOf(NavigateBackMsg::class, $this->runCmd($qCmd));
    }

    public function testAnUnboundKeyAndAnUnrelatedMsgAreNoOps(): void
    {
        $screen = $this->loadedScreen([]);

        [$key, $keyCmd] = $screen->update(new KeyMsg(KeyType::Char, 'z'));
        self::assertSame($screen, $key);
        self::assertNull($keyCmd);

        [$msg, $msgCmd] = $screen->update(new class implements Msg {
        });
        self::assertSame($screen, $msg);
        self::assertNull($msgCmd);
    }

    public function testResizeReflowsTheFrameWithoutLosingTheRows(): void
    {
        $screen = $this->loadedScreen([
            $this->row('wh-1', 'Dune', 50.0, 'playing', '2026-12-01 09:00:00'),
        ]);

        [$resized, $cmd] = $screen->update(new WindowSizeMsg(90, 20));
        self::assertNull($cmd);
        $view = $resized->view();
        self::assertStringContainsString(self::TITLE, $view);
        self::assertStringContainsString('Dune', $view);
        self::assertStringContainsString('[███░░░]', $view);
    }

    public function testTheCrumbLabelAndPageSizeArePinned(): void
    {
        $screen = $this->loadedScreen([]);

        self::assertSame('Watch History', $screen->crumbLabel());
        self::assertSame(50, $screen->pageSize());

        $withCrumbs = $screen->withCrumbs(['Admin', 'Watch History']);
        self::assertNotSame($screen, $withCrumbs, 'the trail is a clone-mutate, not a mutation');
        self::assertStringContainsString(self::TITLE, $screen->view(), 'without a trail the header is the bare title');
        self::assertStringContainsString('Admin', $withCrumbs->view(), 'the trail replaces the header label');
    }

    // ---- harness -------------------------------------------------------

    private function screenWith(FakeTransport $transport): AdminWatchHistoryScreen
    {
        $api = new ApiClient('https://srv', $transport);
        $api->setToken(new TokenBundle('access-1', 'refresh-1', 'Bearer', time() + 3600));

        return new AdminWatchHistoryScreen(new AdminWatchHistoryClient($api), cols: 120, rows: 40);
    }

    /**
     * A screen already showing $rows, driven through the real carrier so the
     * view state is the one the fetch path produces.
     *
     * @param list<array<string, mixed>> $rows
     */
    private function loadedScreen(array $rows, ?FakeTransport $transport = null): AdminWatchHistoryScreen
    {
        $screen = $this->screenWith($transport ?? new FakeTransport());
        [$loaded] = $screen->update(new AdminWatchHistoryLoadedMsg(
            array_map(static fn (array $row): WatchHistoryEntry => WatchHistoryEntry::fromArray($row), $rows),
        ));

        return $loaded;
    }

    /**
     * The controller's `{success, data, count}` envelope; ApiClient::decode()
     * strips it, so the client closure receives the row list.
     *
     * @param list<array<string, mixed>> $rows
     * @return array<string, mixed>
     */
    private function envelope(array $rows): array
    {
        return ['success' => true, 'data' => $rows, 'count' => count($rows)];
    }

    /**
     * One raw wire row, exactly as `GET /api/v1/admin/watch-history` emits it.
     *
     * @return array<string, mixed>
     */
    private function row(string $id, string $mediaName, float|int $percent, string $status, string $lastWatched): array
    {
        return [
            'id' => $id,
            'media_item_id' => 'm-' . $id,
            'media_name' => $mediaName,
            'media_type' => 'movie',
            'library_id' => 'l-1',
            'user_id' => 'u-1',
            'username' => 'alice',
            'display_name' => 'Alice',
            'profile_name' => 'Home',
            'last_watched_at' => $lastWatched,
            'completed_at' => '',
            'progress_percent' => $percent,
            'playback_status' => $status,
        ];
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
}
