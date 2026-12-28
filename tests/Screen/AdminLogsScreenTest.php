<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Screen;

use Phlix\Console\Api\Admin\AdminDashboardClient;
use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\Dto\Admin\LogFile;
use Phlix\Console\Api\Dto\Admin\LogTail;
use Phlix\Console\Config\TokenBundle;
use Phlix\Console\Msg\AdminLogFailedMsg;
use Phlix\Console\Msg\AdminLogFilesLoadedMsg;
use Phlix\Console\Msg\AdminLogsFollowRetryMsg;
use Phlix\Console\Msg\AdminLogsFollowTickMsg;
use Phlix\Console\Msg\AdminLogTailLoadedMsg;
use Phlix\Console\Msg\NavigateBackMsg;
use Phlix\Console\Msg\SessionExpiredMsg;
use Phlix\Console\Screen\AdminLogsScreen;
use Phlix\Console\Tests\Api\FakeTransport;
use Phlix\Console\Ui\Theme;
use PHPUnit\Framework\TestCase;
use SugarCraft\Core\AsyncCmd;
use SugarCraft\Core\BatchMsg;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Core\TickRequest;
use Phlix\Console\Tests\Support\PromiseHarness;

final class AdminLogsScreenTest extends TestCase
{
    use PromiseHarness;

    private function fileListPayload(): array
    {
        // LogController returns a TOP-LEVEL shape (no `{success, data}` envelope).
        return [
            'files' => [
                ['name' => 'app.log', 'size' => 4096, 'modified_at' => '2026-06-26T12:00:00-04:00'],
                ['name' => 'error.log', 'size' => 128, 'modified_at' => '2026-06-25T09:00:00-04:00'],
            ],
        ];
    }

    private function tailPayload(): array
    {
        return [
            'file' => 'app.log',
            'lines' => array_map(static fn (int $n): string => "log line {$n}", range(1, 60)),
            'truncated' => true,
        ];
    }

    private function allTailPayload(): array
    {
        return [
            'files' => ['app.log', 'error.log'],
            'lines' => ['app.log    started', 'error.log  oops'],
            'truncated' => false,
        ];
    }

    private function screenWith(FakeTransport $transport): AdminLogsScreen
    {
        $api = new ApiClient('https://srv', $transport);
        $api->setToken(new TokenBundle('access-1', 'refresh-1', 'Bearer', time() + 3600));

        return new AdminLogsScreen(new AdminDashboardClient($api), cols: 120, rows: 40);
    }

    /** Drive init → the loaded/failed Msg, then apply it. */
    private function withFiles(FakeTransport $transport): AdminLogsScreen
    {
        $screen = $this->screenWith($transport);
        $msg = $this->runCmd($screen->init());
        self::assertNotNull($msg);

        return $screen->update($msg)[0];
    }

    public function testInitFetchesTheFileList(): void
    {
        $transport = (new FakeTransport())->json(200, $this->fileListPayload());
        $screen = $this->screenWith($transport);

        $msg = $this->runCmd($screen->init());

        self::assertInstanceOf(AdminLogFilesLoadedMsg::class, $msg);
        self::assertCount(2, $msg->files);
        self::assertContainsOnlyInstancesOf(LogFile::class, $msg->files);
    }

    public function testLoadingStateBeforeFiles(): void
    {
        $screen = $this->screenWith((new FakeTransport())->json(200, $this->fileListPayload()));

        self::assertFalse($screen->filesLoaded());
        self::assertStringContainsString('Loading logs', $screen->view());
    }

    public function testRendersTheFileListWithTheAllLogsEntry(): void
    {
        $screen = $this->withFiles((new FakeTransport())->json(200, $this->fileListPayload()));

        self::assertTrue($screen->filesLoaded());
        self::assertCount(2, $screen->fileList());

        $view = $screen->view();
        self::assertStringContainsString('All logs (merged)', $view);
        self::assertStringContainsString('app.log', $view);
        self::assertStringContainsString('error.log', $view);
        self::assertStringContainsString('Select a log to tail it', $view);
    }

    public function testListFetchFailureShowsTheErrorAndRetry(): void
    {
        $screen = $this->withFiles((new FakeTransport())->json(500, ['error' => 'boom']));

        self::assertFalse($screen->filesLoaded());
        self::assertNotNull($screen->error());
        $view = $screen->view();
        self::assertStringContainsString('Could not load the log files', $view);
        self::assertStringContainsString('Press r to retry', $view);
    }

    public function testDownAndUpMoveTheSelectionAndClamp(): void
    {
        $screen = $this->withFiles((new FakeTransport())->json(200, $this->fileListPayload()));
        self::assertSame(0, $screen->selectedIndex());

        // 1 "all logs" + 2 files = 3 entries.
        [$d1] = $screen->update(new KeyMsg(KeyType::Down));
        self::assertSame(1, $d1->selectedIndex());
        [$d2] = $d1->update(new KeyMsg(KeyType::Down));
        self::assertSame(2, $d2->selectedIndex());
        // Down at the bottom clamps (same instance).
        [$d3] = $d2->update(new KeyMsg(KeyType::Down));
        self::assertSame(2, $d3->selectedIndex());

        [$up] = $d3->update(new KeyMsg(KeyType::Up));
        self::assertSame(1, $up->selectedIndex());
    }

    public function testEnterOnAFileTailsItIntoTheViewport(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->fileListPayload())
            ->json(200, $this->tailPayload());
        $screen = $this->withFiles($transport);

        // Move to app.log (index 1) and open it.
        [$onApp] = $screen->update(new KeyMsg(KeyType::Down));
        [$tailing, $cmd] = $onApp->update(new KeyMsg(KeyType::Enter));

        self::assertTrue($tailing->isTailing(), 'Enter enters the loading state');
        self::assertTrue($tailing->viewerFocused(), 'focus moves to the viewport');
        self::assertStringContainsString('Loading…', $tailing->view());

        $msg = $this->runCmd($cmd);
        self::assertInstanceOf(AdminLogTailLoadedMsg::class, $msg);

        [$loaded] = $tailing->update($msg);
        self::assertFalse($loaded->isTailing());
        self::assertNotNull($loaded->tail());
        $view = $loaded->view();
        self::assertStringContainsString('log line 1', $view);
        self::assertStringContainsString('truncated — older lines omitted', $view);
    }

    public function testEnterOnAllLogsCallsTailAll(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->fileListPayload())
            ->json(200, $this->allTailPayload());
        $screen = $this->withFiles($transport);

        // Index 0 is "All logs (merged)".
        [$tailing, $cmd] = $screen->update(new KeyMsg(KeyType::Enter));
        $msg = $this->runCmd($cmd);
        self::assertInstanceOf(AdminLogTailLoadedMsg::class, $msg);

        [$loaded] = $tailing->update($msg);
        self::assertNull($loaded->tail()?->file);
        self::assertStringContainsString('/api/v1/admin/logs/tail-all', $transport->requestAt(1)['url']);
        $view = $loaded->view();
        self::assertStringContainsString('started', $view);
    }

    public function testTailFetchFailureShowsTheErrorInTheViewport(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->fileListPayload())
            ->json(500, ['error' => 'read-fail']);
        $screen = $this->withFiles($transport);

        [$tailing, $cmd] = $screen->update(new KeyMsg(KeyType::Enter));
        $msg = $this->runCmd($cmd);
        self::assertInstanceOf(AdminLogFailedMsg::class, $msg);

        [$failed] = $tailing->update($msg);
        self::assertSame('Could not read the log.', $failed->error());
        $view = $failed->view();
        self::assertStringContainsString('Could not read the log', $view);
        self::assertStringContainsString('Press r to retry', $view);
    }

    public function testTabAndArrowsSwitchFocus(): void
    {
        $screen = $this->withFiles((new FakeTransport())->json(200, $this->fileListPayload()));
        self::assertFalse($screen->viewerFocused());

        [$tab] = $screen->update(new KeyMsg(KeyType::Tab));
        self::assertTrue($tab->viewerFocused());

        [$back] = $tab->update(new KeyMsg(KeyType::Tab));
        self::assertFalse($back->viewerFocused());

        [$right] = $screen->update(new KeyMsg(KeyType::Right));
        self::assertTrue($right->viewerFocused());
        // Right while already on the viewer is a no-op (same instance).
        [$stillRight] = $right->update(new KeyMsg(KeyType::Right));
        self::assertSame($right, $stillRight);

        [$left] = $right->update(new KeyMsg(KeyType::Left));
        self::assertFalse($left->viewerFocused());
    }

    public function testViewportScrollsWithArrowsAndPaging(): void
    {
        $screen = $this->loadedTail();
        // Focus the viewport.
        [$viewer] = $screen->update(new KeyMsg(KeyType::Tab));
        self::assertTrue($viewer->viewerFocused());
        self::assertSame(0, $viewer->scrollOffset());

        [$down] = $viewer->update(new KeyMsg(KeyType::Down));
        self::assertSame(1, $down->scrollOffset());

        [$up] = $down->update(new KeyMsg(KeyType::Up));
        self::assertSame(0, $up->scrollOffset());
        // Up at the top is clamped (same instance).
        [$stillTop] = $up->update(new KeyMsg(KeyType::Up));
        self::assertSame($up, $stillTop);

        [$paged] = $viewer->update(new KeyMsg(KeyType::PageDown));
        self::assertGreaterThan(1, $paged->scrollOffset());

        [$end] = $viewer->update(new KeyMsg(KeyType::End));
        self::assertSame($end->scrollOffset(), $end->scrollOffset());
        self::assertGreaterThan(0, $end->scrollOffset(), 'End jumps to the last window');

        [$home] = $end->update(new KeyMsg(KeyType::Home));
        self::assertSame(0, $home->scrollOffset());
    }

    public function testRRefetchesTheActiveTail(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->fileListPayload())
            ->json(200, $this->tailPayload())
            ->json(200, $this->tailPayload());
        $screen = $this->withFiles($transport);
        [$tailing, $cmd] = $screen->update(new KeyMsg(KeyType::Enter));
        [$loaded] = $tailing->update($this->runCmd($cmd) ?? new AdminLogFailedMsg('x'));

        [$reloading, $rcmd] = $loaded->update(new KeyMsg(KeyType::Char, 'r'));
        self::assertTrue($reloading->isTailing());
        $msg = $this->runCmd($rcmd);
        self::assertInstanceOf(AdminLogTailLoadedMsg::class, $msg);
    }

    public function testRRefetchesTheFileListWhenNothingIsTailed(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->fileListPayload())
            ->json(200, $this->fileListPayload());
        $screen = $this->withFiles($transport);

        [$reloading, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'r'));
        self::assertFalse($reloading->filesLoaded());
        $msg = $this->runCmd($cmd);
        self::assertInstanceOf(AdminLogFilesLoadedMsg::class, $msg);
    }

    public function testAuthErrorMapsToSessionExpired(): void
    {
        $api = new ApiClient('https://srv', (new FakeTransport())->json(401, ['error' => 'expired']));
        $api->setToken(new TokenBundle('access-1', '', 'Bearer', time() + 3600));
        $screen = new AdminLogsScreen(new AdminDashboardClient($api), cols: 120, rows: 40);

        $msg = $this->runCmd($screen->init());

        self::assertInstanceOf(SessionExpiredMsg::class, $msg);
    }

    public function testEscapeAndQGoBack(): void
    {
        $screen = $this->withFiles((new FakeTransport())->json(200, $this->fileListPayload()));

        [, $escCmd] = $screen->update(new KeyMsg(KeyType::Escape));
        self::assertInstanceOf(NavigateBackMsg::class, $this->runCmd($escCmd));

        [, $qCmd] = $screen->update(new KeyMsg(KeyType::Char, 'q'));
        self::assertInstanceOf(NavigateBackMsg::class, $this->runCmd($qCmd));
    }

    public function testEmptyTailRendersAPlaceholder(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->fileListPayload())
            ->json(200, ['file' => 'app.log', 'lines' => [], 'truncated' => false]);
        $screen = $this->withFiles($transport);

        [$tailing, $cmd] = $screen->update(new KeyMsg(KeyType::Down));
        [$tailing2, $cmd2] = $tailing->update(new KeyMsg(KeyType::Enter));
        [$loaded] = $tailing2->update($this->runCmd($cmd2) ?? new AdminLogFailedMsg('x'));

        self::assertStringContainsString('(empty)', $loaded->view());
    }

    public function testEnterOnAFileWithAnEmptyNameFallsBackToTheFileList(): void
    {
        // A defensive guard: a file row with no name re-fetches the list rather
        // than tailing an empty path.
        $transport = (new FakeTransport())
            ->json(200, ['files' => [['name' => '', 'size' => 0, 'modified_at' => 'x']]])
            ->json(200, $this->fileListPayload());
        $screen = $this->withFiles($transport);

        [$tailing, $cmd] = $screen->update(new KeyMsg(KeyType::Down)); // index 1 = the empty-name file
        [, $cmd] = $tailing->update(new KeyMsg(KeyType::Enter));

        $msg = $this->runCmd($cmd);
        self::assertInstanceOf(AdminLogFilesLoadedMsg::class, $msg);
    }

    public function testScrollingTheViewportWithNoTailIsANoOp(): void
    {
        $screen = $this->withFiles((new FakeTransport())->json(200, $this->fileListPayload()));
        [$viewer] = $screen->update(new KeyMsg(KeyType::Tab));
        self::assertTrue($viewer->viewerFocused());

        // No tail loaded yet → maxScroll is 0, so End/Down keep the offset at 0.
        [$end] = $viewer->update(new KeyMsg(KeyType::End));
        self::assertSame(0, $end->scrollOffset());
        [$down] = $viewer->update(new KeyMsg(KeyType::Down));
        self::assertSame($viewer, $down, 'a clamped scroll returns the same instance');
    }

    public function testAnUnhandledKeyOnTheListIsANoOp(): void
    {
        $screen = $this->withFiles((new FakeTransport())->json(200, $this->fileListPayload()));

        [$next, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'z'));

        self::assertSame($screen, $next);
        self::assertNull($cmd);
    }

    public function testAnUnhandledKeyOnTheViewerIsANoOp(): void
    {
        $screen = $this->loadedTail();
        [$viewer] = $screen->update(new KeyMsg(KeyType::Tab));

        [$next, $cmd] = $viewer->update(new KeyMsg(KeyType::Char, 'z'));

        self::assertSame($viewer, $next);
        self::assertNull($cmd);
    }

    public function testResizeReflowsTheScreen(): void
    {
        $screen = $this->withFiles((new FakeTransport())->json(200, $this->fileListPayload()));

        [$resized, $cmd] = $screen->update(new WindowSizeMsg(80, 24));

        self::assertNull($cmd);
        self::assertStringContainsString('All logs', $resized->view());
    }

    public function testCrumbLabelAndImmutability(): void
    {
        $screen = $this->screenWith((new FakeTransport())->json(200, $this->fileListPayload()));
        self::assertSame('Logs', $screen->crumbLabel());

        $crumbed = $screen->withCrumbs(['Admin', 'Logs']);
        self::assertNotSame($screen, $crumbed);

        $themed = $screen->withTheme(Theme::midnight());
        self::assertNotSame($screen, $themed);
    }

    public function testAnUnhandledMessageIsANoOp(): void
    {
        $screen = $this->screenWith((new FakeTransport())->json(200, $this->fileListPayload()));

        [$next, $cmd] = $screen->update(new class implements Msg {
        });

        self::assertSame($screen, $next);
        self::assertNull($cmd);
    }

    // ---- helpers -------------------------------------------------------

    /** A screen with the file list loaded and app.log tailed (60 lines, truncated). */
    private function screenAt(FakeTransport $transport, int $rows): AdminLogsScreen
    {
        $api = new ApiClient('https://srv', $transport);
        $api->setToken(new TokenBundle('access-1', 'refresh-1', 'Bearer', time() + 3600));

        return new AdminLogsScreen(new AdminDashboardClient($api), cols: 120, rows: $rows);
    }

    public function testFollowKeyArmsAnImmediateRefetchAndARepeatTick(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->fileListPayload())
            ->json(200, $this->allTailPayload());
        $screen = $this->withFiles($transport);

        [$following, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'f'));
        self::assertTrue($following->isFollowing());
        self::assertSame(1, $following->followEpoch());
        self::assertTrue($following->viewerFocused());

        $batch = $cmd();
        self::assertInstanceOf(BatchMsg::class, $batch);
        self::assertCount(2, $batch->cmds);

        // Pressing 'f' fetches the active selection immediately …
        $loaded = $this->runCmd($batch->cmds[0]);
        self::assertInstanceOf(AdminLogTailLoadedMsg::class, $loaded);
        [$armed] = $following->update($loaded);
        self::assertNotNull($armed->tail());

        // … and arms a repeating tick under the new epoch [finding 051].
        $tick = ($batch->cmds[1])();
        self::assertInstanceOf(TickRequest::class, $tick);
        self::assertSame(2.0, $tick->seconds);
        $produced = ($tick->produce)();
        self::assertInstanceOf(AdminLogsFollowTickMsg::class, $produced);
        self::assertSame(1, $produced->epoch);
    }

    public function testFollowTickRefetchesAndRearmsAndPinsTheEnd(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->fileListPayload())
            ->json(200, $this->tailPayload())
            ->json(200, $this->tailPayload());
        $screen = $this->withFiles($transport);

        [$following, $armCmd] = $screen->update(new KeyMsg(KeyType::Char, 'f'));
        $loaded = $this->runCmd($armCmd()->cmds[0]);
        self::assertInstanceOf(AdminLogTailLoadedMsg::class, $loaded);
        [$armed] = $following->update($loaded);

        // Following pins the viewport to the end of the tail, not the top.
        self::assertGreaterThan(0, $armed->scrollOffset());

        // [phlix-console-admin-022] The tick dispatches ONLY the fetch — the
        // next tick is no longer armed beside it at batch-build time.
        [$same, $cmd] = $armed->update(new AdminLogsFollowTickMsg($armed->followEpoch()));
        self::assertSame($armed, $same);
        $dispatched = $cmd();
        self::assertNotInstanceOf(BatchMsg::class, $dispatched, 'the tick is a lone fetch, not a fetch+tick batch');
        self::assertInstanceOf(AsyncCmd::class, $dispatched);

        // The re-arm happens in the fetch's SETTLE path: when the tagged
        // arrival lands (the libraries idiom), the screen arms the next tick.
        $reloaded = $this->hAwait($dispatched->promise);
        self::assertInstanceOf(AdminLogTailLoadedMsg::class, $reloaded);
        self::assertSame($armed->followEpoch(), $reloaded->epoch, 'the arrival carries the poll epoch');
        [$settled, $tickCmd] = $armed->update($reloaded);
        self::assertNotNull($tickCmd, 'the settle arms the next tick');

        $tick = $tickCmd();
        self::assertInstanceOf(TickRequest::class, $tick);
        $produced = ($tick->produce)();
        self::assertInstanceOf(AdminLogsFollowTickMsg::class, $produced);
        self::assertSame($armed->followEpoch(), $produced->epoch);
    }

    public function testAFailedFollowPollKeepsTheViewAndRearmsTheChain(): void
    {
        // [phlix-console-admin-022] Best-effort still means best-effort: the
        // failure keeps the last-good view but settles the chain, so the next
        // tick re-arms on the failure path too — a null settle would strand
        // follow on one dropped request.
        $transport = (new FakeTransport())
            ->json(200, $this->fileListPayload())
            ->json(200, $this->tailPayload())
            ->json(500, ['error' => 'boom']);
        $screen = $this->withFiles($transport);

        [$following, $armCmd] = $screen->update(new KeyMsg(KeyType::Char, 'f'));
        $loaded = $this->runCmd($armCmd()->cmds[0]);
        [$armed] = $following->update($loaded);
        $before = $armed->tail();
        self::assertNotNull($before);

        [, $cmd] = $armed->update(new AdminLogsFollowTickMsg($armed->followEpoch()));
        $failed = $this->runCmd($cmd);
        self::assertInstanceOf(AdminLogsFollowRetryMsg::class, $failed);

        [$kept, $tickCmd] = $armed->update($failed);
        self::assertNotNull($tickCmd, 'the failure settles the chain: the tick re-arms');
        self::assertSame($before, $kept->tail(), 'the last-good view survives the failed poll');
    }

    public function testAManualTailNeverRearmsTheFollowChain(): void
    {
        // The epoch tag separates the arms: an untagged (epoch 0) arrival is a
        // user-driven tail and must not arm a tick even while follow is on.
        $transport = (new FakeTransport())
            ->json(200, $this->fileListPayload())
            ->json(200, $this->tailPayload());
        $screen = $this->withFiles($transport);

        [$following, $armCmd] = $screen->update(new KeyMsg(KeyType::Char, 'f'));
        $loaded = $this->runCmd($armCmd()->cmds[0]);
        self::assertInstanceOf(AdminLogTailLoadedMsg::class, $loaded);
        self::assertSame(0, $loaded->epoch, 'the toggle-time tail is untagged');

        [$settled, $tickCmd] = $following->update($loaded);
        self::assertNull($tickCmd, 'a manual tail settles without arming a chain');
    }

    public function testStaleFollowTickIsInert(): void
    {
        $screen = $this->withFiles((new FakeTransport())->json(200, $this->fileListPayload()));
        [$following, ] = $screen->update(new KeyMsg(KeyType::Char, 'f'));

        // A tick armed under a superseded epoch dies with the chain [051].
        [$same, $cmd] = $following->update(new AdminLogsFollowTickMsg($following->followEpoch() + 99));
        self::assertSame($following, $same);
        self::assertNull($cmd);
    }

    public function testEscapeStopsFollowBeforeNavigatingBack(): void
    {
        $screen = $this->withFiles((new FakeTransport())->json(200, $this->fileListPayload()));
        [$following, ] = $screen->update(new KeyMsg(KeyType::Char, 'f'));
        self::assertTrue($following->isFollowing());

        [$stopped, $cmd] = $following->update(new KeyMsg(KeyType::Escape));
        self::assertFalse($stopped->isFollowing());
        self::assertSame(2, $stopped->followEpoch());
        self::assertNull($cmd, 'the first Esc while following only stops follow');

        [, $back] = $stopped->update(new KeyMsg(KeyType::Escape));
        self::assertInstanceOf(NavigateBackMsg::class, $this->runCmd($back));

        // 'f' is a toggle; turning it off also bumps the epoch, invalidating
        // any tick armed under the live epoch.
        [$offAgain, $toggleCmd] = $following->update(new KeyMsg(KeyType::Char, 'f'));
        self::assertFalse($offAgain->isFollowing());
        self::assertSame(2, $offAgain->followEpoch());
        self::assertNull($toggleCmd);
    }

    public function testTheViewportScrubbsControlBytesBeforeRendering(): void
    {
        $screen = $this->withFiles((new FakeTransport())->json(200, $this->fileListPayload()));

        // A LogTail built through the public constructor bypasses the fromArray
        // belt; the screen boundary must scrub it anyway [finding 019].
        $tail = new LogTail('app.log', [], ["al\x07ert\x08", "ok\x7fkeep"], false);
        [$viewed] = $screen->update(new AdminLogTailLoadedMsg($tail));
        $view = $viewed->view();

        self::assertStringNotContainsString("\x07", $view);
        self::assertStringNotContainsString("\x08", $view);
        self::assertStringNotContainsString("\x7f", $view);
        self::assertStringContainsString('alert', $view);
        self::assertStringContainsString('okkeep', $view);
    }

    public function testTheViewportStripsC1AndKeepsMultibyteText(): void
    {
        $screen = $this->withFiles((new FakeTransport())->json(200, $this->fileListPayload()));

        // [S-admin-13b, r1 INFO decision row] Public construction hands the
        // screen lines the wire Coerce never saw; a UTF-8 mode terminal decodes
        // \xc2\x9b to CSI, so the display belt must strip the pair (and a raw
        // stray C1 byte) — while the same belt leaves real multibyte text,
        // continuation bytes inside the 80-9F window included, legible.
        $tail = new LogTail('app.log', [], [
            "re\xc2\x9b[31mcSI",
            "\xc3\x9cber \xe2\x82\xac \xf0\x9d\x84\x9e \xe3\x81\x82 raw\x9bdone",
        ], false);
        [$viewed] = $screen->update(new AdminLogTailLoadedMsg($tail));
        $view = $viewed->view();

        self::assertStringNotContainsString("\xc2\x9b", $view);
        self::assertStringNotContainsString("\x9b", $view, 'no C1 of either form reaches the frame');
        self::assertStringContainsString('re[31mcSI', $view);
        self::assertStringContainsString('Über', $view);
        self::assertStringContainsString('€', $view);
        self::assertStringContainsString('𝄞', $view);
        self::assertStringContainsString('あ', $view);
        self::assertStringContainsString('rawdone', $view);
    }

    public function testTheViewportStripsOverlongC1Forms(): void
    {
        $screen = $this->withFiles((new FakeTransport())->json(200, $this->fileListPayload()));

        // [S-admin-13b fix1, review r1 MAJOR] The same belt reached through the
        // public LogTail constructor — the exposed face the review convicted:
        // overlong C1 encodings (E0 82 9B / F0 80 82 9B = non-canonical CSI)
        // must lose their 80-9F bytes at the frame, and the new exact shelter
        // must still let well-formed boundary glyphs render legibly.
        $tail = new LogTail('app.log', [], [
            "ov\xe0\x82\x9b[31mlong",
            "ok\xf0\x80\x82\x9b done",
            "bnd \xe0\xa0\x80 \xed\x9f\xbf \xf0\x90\x80\x80 \xf4\x8f\xbf\xbf kept",
        ], false);
        [$viewed] = $screen->update(new AdminLogTailLoadedMsg($tail));
        $view = $viewed->view();

        foreach (["\x9b", "\xe0\x82\x9b", "\xf0\x80\x82\x9b", "\xf0\x80"] as $bait) {
            self::assertStringNotContainsString($bait, $view, 'overlong C1 never reaches the frame');
        }
        self::assertStringContainsString('long', $view);
        self::assertStringContainsString(' done', $view);
        self::assertStringContainsString("\xe0\xa0\x80", $view);     // U+0800
        self::assertStringContainsString("\xed\x9f\xbf", $view);     // U+D7FF
        self::assertStringContainsString("\xf0\x90\x80\x80", $view); // U+10000
        self::assertStringContainsString("\xf4\x8f\xbf\xbf", $view); // U+10FFFF
    }

    public function testTheFileListScrubbsControlBytesBeforeRendering(): void
    {
        $screen = $this->screenWith((new FakeTransport())->json(200, $this->fileListPayload()));
        [$listed] = $screen->update(new AdminLogFilesLoadedMsg([
            new LogFile("we\x07ird.log", 10, '2026-06-26T12:00:00-04:00'),
        ]));
        $view = $listed->view();

        self::assertStringNotContainsString("\x07", $view);
        self::assertStringContainsString('weird.log', $view);
    }

    public function testMultiLineEntriesPageAsPhysicalRows(): void
    {
        $screen = $this->withFiles((new FakeTransport())->json(200, $this->fileListPayload()));

        // Three entries, five physical rows: the readout counts rows so paging
        // and the position tail stay in sync [finding 037].
        $tail = new LogTail('app.log', [], ["stack-a\nstack-b\nstack-c", 'log one', 'log two'], false);
        [$viewed] = $screen->update(new AdminLogTailLoadedMsg($tail));
        $view = $viewed->view();

        self::assertStringContainsString('1-5 / 5', $view);
        self::assertStringContainsString('stack-b', $view);
        self::assertStringContainsString('stack-c', $view);
    }

    public function testTailRowsAreMemoizedOnArrivalAndReadByTheDrawPath(): void
    {
        $screen = $this->withFiles((new FakeTransport())->json(200, $this->fileListPayload()));

        // Two entries, four physical rows. The flatten + belt sweep must run
        // once when the tail loads, not again on every frame [finding 059].
        $tail = new LogTail('app.log', [], ["stack-a\nstack-b", "stack-c\nstack-d"], false);
        [$viewed] = $screen->update(new AdminLogTailLoadedMsg($tail));

        $cache = new \ReflectionProperty(AdminLogsScreen::class, 'tailRowCache');

        // Computed on arrival: the cached slice already holds the flattened
        // rows (continuations hang-indented) before any frame was drawn.
        self::assertSame(['stack-a', '  stack-b', 'stack-c', '  stack-d'], $cache->getValue($viewed));

        // The draw path reads the cache: swap the slice for a sentinel and the
        // frame paints the sentinel — a per-frame recompute would ignore the
        // cache and re-emit the tail's real rows.
        $cache->setValue($viewed, ['memo-probe-row']);
        $probe = $viewed->view();
        self::assertStringContainsString('memo-probe-row', $probe);
        self::assertStringNotContainsString('stack-a', $probe);

        // Counter/render: with the real slice back, the position readout
        // counts the cached rows and repeated draws agree.
        $cache->setValue($viewed, ['stack-a', '  stack-b', 'stack-c', '  stack-d']);
        $first = $viewed->view();
        self::assertSame($first, $viewed->view());
        self::assertStringContainsString('1-4 / 4', $first);
    }

    public function testTheFileListWindowsAroundTheSelection(): void
    {
        $files = [];
        foreach (range(1, 41) as $n) {
            $files[] = [
                'name' => sprintf('app-%02d.log', $n),
                'size' => 10,
                'modified_at' => '2026-06-26T12:00:00-04:00',
            ];
        }
        $screen = $this->screenAt((new FakeTransport())->json(200, ['files' => $files]), 24);
        $msg = $this->runCmd($screen->init());
        self::assertNotNull($msg);
        [$listed] = $screen->update($msg);

        $selected = $listed;
        for ($i = 0; $i < 30; $i++) {
            [$selected, ] = $selected->update(new KeyMsg(KeyType::Down));
        }
        self::assertSame(30, $selected->selectedIndex());

        $view = $selected->view();

        // 1 "all logs" + 41 files: the pane is windowed around the selection
        // with a position tail; entries outside the window are not drawn at
        // all [finding 018].
        self::assertMatchesRegularExpression('/\b\d+-\d+\/42\b/', $view);
        self::assertStringContainsString('app-30.log', $view);
        self::assertStringNotContainsString('app-01.log', $view);
        self::assertStringNotContainsString('app-41.log', $view);
        self::assertLessThan(42, substr_count($view, '.log'));
    }

    private function loadedTail(): AdminLogsScreen
    {
        $transport = (new FakeTransport())
            ->json(200, $this->fileListPayload())
            ->json(200, $this->tailPayload());
        $screen = $this->withFiles($transport);
        [$onApp] = $screen->update(new KeyMsg(KeyType::Down));
        [$tailing, $cmd] = $onApp->update(new KeyMsg(KeyType::Enter));
        $msg = $this->runCmd($cmd);
        self::assertInstanceOf(AdminLogTailLoadedMsg::class, $msg);

        // Re-focus the list so callers start from a known focus (the tail sets
        // focus to the viewer; toggle back).
        [$loaded] = $tailing->update($msg);
        [$listFocused] = $loaded->update(new KeyMsg(KeyType::Left));

        return $listFocused;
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
