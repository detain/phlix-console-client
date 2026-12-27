<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Screen;

use Phlix\Console\Api\Admin\AdminDashboardClient;
use Phlix\Console\Api\ApiClient;
use Phlix\Console\Config\TokenBundle;
use Phlix\Console\Msg\AdminDashboardFailedMsg;
use Phlix\Console\Msg\AdminDashboardLoadedMsg;
use Phlix\Console\Msg\NavigateBackMsg;
use Phlix\Console\Msg\SessionExpiredMsg;
use Phlix\Console\Screen\AdminDashboardScreen;
use Phlix\Console\Tests\Api\FakeTransport;
use Phlix\Console\Ui\Theme;
use PHPUnit\Framework\TestCase;
use SugarCraft\Core\AsyncCmd;
use SugarCraft\Core\BatchMsg;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;
use Phlix\Console\Tests\Support\PromiseHarness;

final class AdminDashboardScreenTest extends TestCase
{
    use PromiseHarness;

    private function envelope(mixed $data): array
    {
        return ['success' => true, 'data' => $data, 'count' => is_array($data) ? count($data) : 1];
    }

    /** A transport scripted with all five dashboard envelopes (some populated). */
    private function populatedTransport(): FakeTransport
    {
        return (new FakeTransport())
            ->json(200, $this->envelope([
                ['stream_id' => 'st-1', 'username' => 'joe', 'media_title' => 'Heat', 'progress_percent' => 42.4],
            ]))
            ->json(200, $this->envelope([
                ['user_id' => 'u-1', 'username' => 'joe', 'play_count' => 12],
                ['user_id' => 'u-2', 'username' => 'amy', 'play_count' => 1],
            ]))
            ->json(200, $this->envelope([
                ['media_item_id' => 'm-1', 'title' => 'Heat', 'play_count' => 7],
            ]))
            ->json(200, $this->envelope([
                'movie_bytes' => 1073741824, 'series_bytes' => 0, 'music_bytes' => 1024,
                'photo_bytes' => 512, 'transcode_cache_bytes' => 1048576,
            ]))
            ->json(200, $this->envelope([
                ['id' => 'a-1', 'event_type' => 'login', 'username' => 'joe', 'occurred_at' => '2026-06-26 12:00:00'],
            ]));
    }

    private function emptyTransport(): FakeTransport
    {
        return (new FakeTransport())
            ->json(200, $this->envelope([]))
            ->json(200, $this->envelope([]))
            ->json(200, $this->envelope([]))
            ->json(200, $this->envelope([]))
            ->json(200, $this->envelope([]));
    }

    private function screenWith(FakeTransport $transport): AdminDashboardScreen
    {
        $api = new ApiClient('https://srv', $transport);
        $api->setToken(new TokenBundle('access-1', 'refresh-1', 'Bearer', time() + 3600));

        return new AdminDashboardScreen(new AdminDashboardClient($api), cols: 120, rows: 50);
    }

    /** Drive init → the loaded/failed Msg, then apply it. */
    private function loaded(FakeTransport $transport): AdminDashboardScreen
    {
        $screen = $this->screenWith($transport);
        $msg = $this->runCmd($screen->init());
        self::assertNotNull($msg);

        return $screen->update($msg)[0];
    }

    public function testInitFetchesTheDashboard(): void
    {
        $transport = $this->populatedTransport();
        $screen = $this->screenWith($transport);

        $msg = $this->runCmd($screen->init());

        self::assertInstanceOf(AdminDashboardLoadedMsg::class, $msg);
        self::assertSame(5, $transport->requestCount());
    }

    public function testLoadingStateBeforeData(): void
    {
        $screen = $this->screenWith($this->populatedTransport());

        self::assertFalse($screen->isLoaded());
        self::assertStringContainsString('Loading', $screen->view());
    }

    public function testSingleFailedLegRendersUnavailableAndOtherPanelsStillShow(): void
    {
        // [phlix-console-admin-044] the storage leg (4th) 500s; the screen must
        // still render the surviving panels and mark only storage unavailable.
        $transport = (new FakeTransport())
            ->json(200, $this->envelope([
                ['stream_id' => 'st-1', 'username' => 'joe', 'media_title' => 'Heat', 'progress_percent' => 42.4],
            ]))
            ->json(200, $this->envelope([
                ['user_id' => 'u-1', 'username' => 'joe', 'play_count' => 12],
            ]))
            ->json(200, $this->envelope([
                ['media_item_id' => 'm-1', 'title' => 'Heat', 'play_count' => 7],
            ]))
            ->json(500, ['error' => 'boom'])
            ->json(200, $this->envelope([
                ['id' => 'a-1', 'event_type' => 'login', 'username' => 'joe', 'occurred_at' => '2026-06-26 12:00:00'],
            ]));

        $loaded = $this->loaded($transport);

        self::assertTrue($loaded->isLoaded());
        self::assertNull($loaded->error());

        $view = $loaded->view();
        self::assertStringContainsString('Data unavailable — press r to retry.', $view);
        self::assertStringContainsString('Now Playing', $view);
        self::assertStringContainsString('Heat', $view, 'a live panel survives a sibling failure');
        self::assertStringContainsString('Storage', $view, 'the failed panel keeps its title');
        self::assertStringNotContainsString('1.0 GiB', $view, 'zeroed storage rows must not render for a failed leg');
    }

    public function testRendersEveryPanelWithHumanizedStorage(): void
    {
        $loaded = $this->loaded($this->populatedTransport());

        self::assertTrue($loaded->isLoaded());
        self::assertNull($loaded->error());
        self::assertNotNull($loaded->dashboard());

        $view = $loaded->view();
        // Panels.
        self::assertStringContainsString('Now Playing', $view);
        self::assertStringContainsString('Storage', $view);
        self::assertStringContainsString('Top Users', $view);
        self::assertStringContainsString('Top Media', $view);
        self::assertStringContainsString('Recent Activity', $view);
        // Now-playing row (rounded percent).
        self::assertStringContainsString('joe', $view);
        self::assertStringContainsString('Heat', $view);
        self::assertStringContainsString('42%', $view);
        // Humanized storage (1 GiB movies, 1 MiB cache, sub-KiB photos as raw bytes).
        self::assertStringContainsString('1.0 GiB', $view);
        self::assertStringContainsString('1.0 MiB', $view);
        self::assertStringContainsString('512 B', $view);
        // Singular/plural play grammar.
        self::assertStringContainsString('12 plays', $view);
        self::assertStringContainsString('1 play', $view);
        // Activity row.
        self::assertStringContainsString('login', $view);
    }

    public function testEmptyPanelsRenderTheirPlaceholders(): void
    {
        $loaded = $this->loaded($this->emptyTransport());

        $view = $loaded->view();
        self::assertStringContainsString('Nobody is watching', $view);
        self::assertStringContainsString('No watch activity yet', $view);
        self::assertStringContainsString('No play history yet', $view);
        self::assertStringContainsString('No recent activity', $view);
        // Storage still renders (zeroed).
        self::assertStringContainsString('0 B', $view);
    }

    /** @param list<string> $names @return list<array<string, mixed>> */
    private function sessions(array $names): array
    {
        $out = [];
        foreach ($names as $i => $name) {
            $out[] = ['stream_id' => 'st-' . $i, 'username' => $name, 'media_title' => 'Film-' . $name, 'progress_percent' => 50.0];
        }

        return $out;
    }

    /** @return list<array<string, mixed>> */
    private function bigDashboardTransport(int $n): FakeTransport
    {
        $names = [];
        for ($i = 1; $i <= $n; $i++) {
            $names[] = 'u' . $i;
        }
        $users = [];
        $media = [];
        $activity = [];
        foreach ($names as $i => $name) {
            $users[] = ['user_id' => 'u-' . $i, 'username' => $name, 'play_count' => $i + 1];
            $media[] = ['media_item_id' => 'm-' . $i, 'title' => 'T' . $name, 'play_count' => $i + 1];
            $activity[] = ['id' => 'a-' . $i, 'event_type' => 'login', 'username' => $name, 'occurred_at' => '2026-06-26 12:0' . $i . ':00'];
        }

        return (new FakeTransport())
            ->json(200, $this->envelope($this->sessions($names)))
            ->json(200, $this->envelope($users))
            ->json(200, $this->envelope($media))
            ->json(200, $this->envelope([
                'movie_bytes' => 1073741824, 'series_bytes' => 0, 'music_bytes' => 1024,
                'photo_bytes' => 512, 'transcode_cache_bytes' => 1048576,
            ]))
            ->json(200, $this->envelope($activity));
    }

    public function testAt24RowsEveryPanelFitsWithHiddenRowsDisclosed(): void
    {
        // [phlix-console-admin-025] at the default 24-row terminal the five
        // stacked panels cannot all show their rows — the shared budget derived
        // from Chrome must still surface every panel title and disclose every
        // held-back row with a '+N more' marker instead of hiding it below the
        // fold. PANEL_ROWS math alone (5 panels × up to 6 lines + gaps) needs
        // 35 body lines; the body at 24 rows is Chrome::bodyHeight(24) = 16.
        $screen = new AdminDashboardScreen(new AdminDashboardClient(new ApiClient('https://srv', $this->bigDashboardTransport(8))), cols: 120, rows: 24);
        $msg = $this->runCmd($screen->init());
        self::assertInstanceOf(AdminDashboardLoadedMsg::class, $msg);
        $view = $screen->update($msg)[0]->view();

        // Every panel keeps its title inside the frame — nothing is clipped
        // below the fold (sugar-panels right/bottom-clips overflow, so a
        // missing title would prove the body was too tall).
        foreach (['Now Playing', 'Storage', 'Top Users', 'Top Media', 'Recent Activity'] as $title) {
            self::assertStringContainsString($title, $view, "panel '$title' hidden below the fold");
        }

        // The rows that do not fit are explicitly counted, not silently gone.
        self::assertMatchesRegularExpression('/\+\d+ more/', $view);
        // The 8th session (deep in the list) is not shown at 24 rows.
        self::assertStringNotContainsString('Film-u8', $view);
    }

    public function testAt24RowsTheBodyLineCountMatchesTheChromeBudget(): void
    {
        // The fitted body must occupy at most the lines Chrome::frame() shows:
        // Chrome::bodyHeight($rows). Counting the rendered frame's lines proves
        // the budget rides Chrome, not PANEL_ROWS arithmetic.
        $screen = new AdminDashboardScreen(new AdminDashboardClient(new ApiClient('https://srv', $this->bigDashboardTransport(8))), cols: 120, rows: 24);
        $msg = $this->runCmd($screen->init());
        $view = $screen->update($msg)[0]->view();

        self::assertCount(24, explode("\n", $view), 'the frame renders exactly its rows — the body never pushes content past the fold');
    }

    public function testTallTerminalShowsEveryRowAndOnlyDisclosesTheCap(): void
    {
        // At 60 rows the budget covers every visible row; the '+N more' marker
        // then discloses only the rows PANEL_ROWS itself holds back.
        $screen = new AdminDashboardScreen(new AdminDashboardClient(new ApiClient('https://srv', $this->bigDashboardTransport(8))), cols: 120, rows: 60);
        $msg = $this->runCmd($screen->init());
        $view = $screen->update($msg)[0]->view();

        self::assertStringContainsString('Film-u8', $view, 'a tall terminal shows every now-playing session');
        self::assertStringContainsString('+3 more', $view, 'the 8-user leaderboard discloses the 3 rows past PANEL_ROWS');
    }

    public function testFailedFetchShowsTheErrorAndARetryHint(): void
    {
        // [phlix-console-admin-044] single-leg failures no longer sink the
        // screen (see the per-panel unavailable test above); the whole-call
        // error path is the TOTAL-wipeout case — every leg 500s.
        $loaded = $this->loaded(
            (new FakeTransport())
                ->json(500, ['error' => 'boom'])
                ->json(500, ['error' => 'boom'])
                ->json(500, ['error' => 'boom'])
                ->json(500, ['error' => 'boom'])
                ->json(500, ['error' => 'boom']),
        );

        self::assertNotNull($loaded->error());
        $view = $loaded->view();
        self::assertStringContainsString('Could not load the dashboard', $view);
        self::assertStringContainsString('Press r to retry', $view);
    }

    public function testAuthErrorMapsToSessionExpired(): void
    {
        // The first leg is a 401 and there is NO refresh token, so it surfaces as
        // an AuthError → SessionExpiredMsg.
        $api = new ApiClient('https://srv', (new FakeTransport())->json(401, ['error' => 'expired']));
        $api->setToken(new TokenBundle('access-1', '', 'Bearer', time() + 3600));
        $screen = new AdminDashboardScreen(new AdminDashboardClient($api), cols: 120, rows: 50);

        $msg = $this->runCmd($screen->init());

        self::assertInstanceOf(SessionExpiredMsg::class, $msg);
    }

    public function testRRefetchesAndReturnsToLoading(): void
    {
        // The refetch re-dials all five panels — script their answers; they
        // used to ride the silent-200 default [review console-admin-007].
        $transport = $this->populatedTransport();
        for ($leg = 0; $leg < 5; $leg++) {
            $transport->json(200, $this->envelope([]));
        }
        $loaded = $this->loaded($transport);

        [$reloading, $cmd] = $loaded->update(new KeyMsg(KeyType::Char, 'r'));

        self::assertFalse($reloading->isLoaded(), 'r returns to the loading state');
        self::assertInstanceOf(\Closure::class, $cmd, 'r fires a fresh fetch');

        // The fresh fetch resolves to a loaded Msg.
        $msg = $this->runCmd($cmd);
        self::assertInstanceOf(AdminDashboardLoadedMsg::class, $msg);
    }

    public function testEscapeAndQGoBack(): void
    {
        $loaded = $this->loaded($this->populatedTransport());

        [, $escCmd] = $loaded->update(new KeyMsg(KeyType::Escape));
        self::assertInstanceOf(NavigateBackMsg::class, $this->runCmd($escCmd));

        [, $qCmd] = $loaded->update(new KeyMsg(KeyType::Char, 'q'));
        self::assertInstanceOf(NavigateBackMsg::class, $this->runCmd($qCmd));
    }

    public function testFailedMsgIsHandledDirectly(): void
    {
        $screen = $this->screenWith($this->populatedTransport());

        [$failed] = $screen->update(new AdminDashboardFailedMsg('nope'));

        self::assertTrue($failed->isLoaded());
        self::assertSame('nope', $failed->error());
    }

    public function testAnUnhandledKeyIsANoOp(): void
    {
        $loaded = $this->loaded($this->populatedTransport());

        [$next, $cmd] = $loaded->update(new KeyMsg(KeyType::Char, 'z'));

        self::assertSame($loaded, $next);
        self::assertNull($cmd);
    }

    public function testResizeReflowsTheScreen(): void
    {
        $loaded = $this->loaded($this->populatedTransport());

        [$resized, $cmd] = $loaded->update(new WindowSizeMsg(80, 30));

        self::assertNull($cmd);
        self::assertStringContainsString('Storage', $resized->view());
    }

    public function testCrumbLabelAndImmutability(): void
    {
        $screen = $this->screenWith($this->populatedTransport());
        self::assertSame('Dashboard', $screen->crumbLabel());

        $crumbed = $screen->withCrumbs(['Admin', 'Dashboard']);
        self::assertNotSame($screen, $crumbed);

        $themed = $screen->withTheme(Theme::midnight());
        self::assertNotSame($screen, $themed);
    }

    public function testAnUnhandledMessageIsANoOp(): void
    {
        $screen = $this->screenWith($this->populatedTransport());

        [$next, $cmd] = $screen->update(new class implements Msg {
        });

        self::assertSame($screen, $next);
        self::assertNull($cmd);
    }

    // ---- helpers -------------------------------------------------------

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
