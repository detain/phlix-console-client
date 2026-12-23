<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Screen;

use Phlix\Console\Api\Admin\AdminAuthProvidersClient;
use Phlix\Console\Api\Admin\AdminLibrariesClient;
use Phlix\Console\Api\Admin\AdminWatchHistoryClient;
use Phlix\Console\Api\Admin\AdminWebhooksClient;
use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\Dto\Admin\AuthProviderState;
use Phlix\Console\Api\Dto\Admin\DuplicateGroup;
use Phlix\Console\Api\Dto\Admin\DuplicateItem;
use Phlix\Console\Api\Dto\Admin\WatchHistoryEntry;
use Phlix\Console\Api\Dto\Admin\WebhookSubscription;
use Phlix\Console\Config\TokenBundle;
use Phlix\Console\Msg\AdminAuthProvidersLoadedMsg;
use Phlix\Console\Msg\AdminDuplicatesLoadedMsg;
use Phlix\Console\Msg\AdminWatchHistoryLoadedMsg;
use Phlix\Console\Msg\AdminWebhooksLoadedMsg;
use Phlix\Console\Screen\AdminAuthProvidersScreen;
use Phlix\Console\Screen\AdminDuplicatesScreen;
use Phlix\Console\Screen\AdminMenuScreen;
use Phlix\Console\Screen\AdminWatchHistoryScreen;
use Phlix\Console\Screen\AdminWebhooksScreen;
use Phlix\Console\Ui\ConfirmGate;
use Phlix\Console\Tests\Api\FakeTransport;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * phlix-console-admin-016/017: the four windowed admin tables that passed the
 * raw body height as their data window clipped the selected row off the bottom
 * of the frame (the blank line + table header + rule bill rows too), and the
 * hint line carried no position tail. Driven at 200 rows in a 100x24 frame —
 * the exact geometry the original measurement used: a raw window paints 14
 * data rows ending one above the cursor, so row 200 never reaches the screen.
 */
final class AdminTableViewportTest extends TestCase
{
    private const COLS = 100;
    private const ROWS = 24;
    private const COUNT = 200;

    private function librariesClient(): AdminLibrariesClient
    {
        $api = new ApiClient('https://srv', new FakeTransport());
        $api->setToken(new TokenBundle('access-1', 'refresh-1', 'Bearer', time() + 3600));

        return new AdminLibrariesClient($api);
    }

    private function watchHistoryClient(): AdminWatchHistoryClient
    {
        $api = new ApiClient('https://srv', new FakeTransport());
        $api->setToken(new TokenBundle('access-1', 'refresh-1', 'Bearer', time() + 3600));

        return new AdminWatchHistoryClient($api);
    }

    private function webhooksClient(): AdminWebhooksClient
    {
        $api = new ApiClient('https://srv', new FakeTransport());
        $api->setToken(new TokenBundle('access-1', 'refresh-1', 'Bearer', time() + 3600));

        return new AdminWebhooksClient($api);
    }

    private function authProvidersClient(): AdminAuthProvidersClient
    {
        $api = new ApiClient('https://srv', new FakeTransport());
        $api->setToken(new TokenBundle('access-1', 'refresh-1', 'Bearer', time() + 3600));

        return new AdminAuthProvidersClient($api);
    }

    private function select(object $screen, string $property, int $index): void
    {
        (new ReflectionProperty($screen, $property))->setValue($screen, $index);
    }

    /** @return list<string> */
    private function linesOf(string $view): array
    {
        $lines = explode("\n", $view);
        self::assertLessThanOrEqual(self::ROWS, count($lines), 'the frame must fit its declared height, seen ' . count($lines));

        return $lines;
    }

    public function testDuplicatesSelectedRowSurvivesAtTheEndOfTheWindow(): void
    {
        $groups = [];
        for ($i = 0; $i < self::COUNT; $i++) {
            $groups[] = new DuplicateGroup(
                "k{$i}",
                'movie',
                'l1',
                new DuplicateItem("dup-id-{$i}", "Dup-{$i}"),
                [new DuplicateItem("d{$i}", "Kid-{$i}")],
            );
        }

        $screen = new AdminDuplicatesScreen($this->librariesClient(), libraryId: 'l1', cols: self::COLS, rows: self::ROWS);
        [$screen] = $screen->update(new AdminDuplicatesLoadedMsg('l1', $groups));
        $this->select($screen, 'selectedIndex', self::COUNT - 1);

        $view = $screen->view();

        self::assertStringContainsString('Dup-199', $view, 'the selected last row must be painted, not clipped below the frame');
        self::assertStringNotContainsString('Dup-185', $view, 'rows above the window stay out');
        self::assertStringContainsString(' · 200/200', $view, 'the hint carries the position tail');
    }

    public function testWatchHistorySelectedRowSurvivesAtTheEndOfTheWindow(): void
    {
        $entries = [];
        for ($i = 0; $i < self::COUNT; $i++) {
            $entries[] = new WatchHistoryEntry(
                id: "h{$i}",
                mediaItemId: "m{$i}",
                mediaName: "Wh-{$i}",
                mediaType: 'movie',
                libraryId: 'l1',
                userId: 'u1',
                username: 'alice',
                displayName: 'Alice',
                profileName: 'Home',
                lastWatchedAt: '2026-10-28T12:00:00+00:00',
                completedAt: '',
                progressPercent: 42.0,
                playbackStatus: 'watching',
            );
        }

        $screen = new AdminWatchHistoryScreen($this->watchHistoryClient(), cols: self::COLS, rows: self::ROWS);
        [$screen] = $screen->update(new AdminWatchHistoryLoadedMsg($entries));
        $this->select($screen, 'selectedIndex', self::COUNT - 1);

        $view = $screen->view();

        self::assertStringContainsString('Wh-199', $view);
        self::assertStringNotContainsString('Wh-185', $view);
        self::assertStringContainsString(' · 200/200', $view);
    }

    public function testWebhooksSelectedRowSurvivesAtTheEndOfTheWindow(): void
    {
        $webhooks = [];
        for ($i = 0; $i < self::COUNT; $i++) {
            $webhooks[] = new WebhookSubscription(
                id: "w{$i}",
                url: "https://example.test/hook/{$i}",
                events: ['media.play'],
                secret: null,
                active: true,
            );
        }

        $screen = new AdminWebhooksScreen($this->webhooksClient(), cols: self::COLS, rows: self::ROWS);
        [$screen] = $screen->update(new AdminWebhooksLoadedMsg($webhooks));
        $this->select($screen, 'selectedIndex', self::COUNT - 1);

        $view = $screen->view();

        self::assertStringContainsString('/199', $view, 'the selected webhook URL must be painted, not clipped below the frame');
        self::assertStringNotContainsString('/185', $view);
        self::assertStringContainsString(' · 200/200', $view, 'the hint carries the position tail');
    }

    public function testAuthProvidersPlainWindowKeepsTheSelectedRowVisible(): void
    {
        $providers = [];
        for ($i = 0; $i < self::COUNT; $i++) {
            $providers[] = ['name' => "prov{$i}", 'enabled' => true, 'live' => false];
        }

        $screen = new AdminAuthProvidersScreen($this->authProvidersClient(), cols: self::COLS, rows: self::ROWS);
        [$screen] = $screen->update(new AdminAuthProvidersLoadedMsg(AuthProviderState::listFromArray($providers)));
        $this->select($screen, 'selectedIndex', self::COUNT - 1);

        $view = $screen->view();

        self::assertStringContainsString('Prov199', $view);
        self::assertStringNotContainsString('Prov185', $view);
        self::assertStringContainsString(' · 200/200', $view);
        $this->linesOf($view);
    }

    public function testAuthProvidersStatusArmedRenderKeepsBothTheSelectedRowAndThePrompt(): void
    {
        $providers = [];
        for ($i = 0; $i < self::COUNT; $i++) {
            $providers[] = ['name' => "prov{$i}", 'enabled' => true, 'live' => false];
        }

        $screen = new AdminAuthProvidersScreen($this->authProvidersClient(), cols: self::COLS, rows: self::ROWS);
        [$screen] = $screen->update(new AdminAuthProvidersLoadedMsg(AuthProviderState::listFromArray($providers)));
        $this->select($screen, 'selectedIndex', self::COUNT - 1);
        (new ReflectionProperty($screen, 'pending'))->setValue($screen, ConfirmGate::yesNo('disable', "Disable 'Prov199'? This can lock out provider sign-in.", 'Prov199'));

        $view = $screen->view();

        self::assertStringContainsString('Prov199', $view, 'the selected row stays visible through the two-row status yield');
        self::assertStringContainsString("Disable 'Prov199'?", $view, 'the armed prompt must survive inside the frame, not bill past its bottom');
        $this->linesOf($view);
    }

    public function testMenuHintCarriesThePositionTail(): void
    {
        $screen = new AdminMenuScreen(cols: self::COLS, rows: self::ROWS, isAdmin: true);

        self::assertMatchesRegularExpression('/ · 1\/\d+/', $screen->view(), 'the admin menu hint ends with the window position tail');
    }
}
