<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Screen;

use Phlix\Console\Api\Admin\AdminDashboardClient;
use Phlix\Console\Api\Admin\AdminPluginsClient;
use Phlix\Console\Api\Admin\AdminUsersClient;
use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\Dto\Admin\AdminUser;
use Phlix\Console\Api\Dto\Admin\CatalogPlugin;
use Phlix\Console\Api\Dto\Admin\LogFile;
use Phlix\Console\Api\Dto\Admin\PluginCatalog;
use Phlix\Console\Api\Dto\Admin\PluginCatalogResult;
use Phlix\Console\Config\TokenBundle;
use Phlix\Console\Msg\AdminLogFilesLoadedMsg;
use Phlix\Console\Msg\AdminPluginCatalogLoadedMsg;
use Phlix\Console\Msg\AdminUsersLoadedMsg;
use Phlix\Console\Screen\AdminLogsScreen;
use Phlix\Console\Screen\AdminPluginCatalogScreen;
use Phlix\Console\Screen\AdminUsersScreen;
use Phlix\Console\Tests\Api\FakeTransport;
use PHPUnit\Framework\TestCase;

/**
 * [console-admin-048 / phlix-console-client__admin::S-cadmin-031]
 *
 * `Coerce::str()` routes wire text through `Sanitize::untrustedForDisplay()`,
 * which PRESERVES LF and TAB by design — correct for a prose sink, wrong for a
 * cell grid, where a stray LF splits a row and a stray TAB repaints every column
 * to its right. The three admin cell feeders therefore pass their untrusted
 * cells through `Sanitize::cellValue()` at the boundary, which collapses each
 * newline variant to ↵ (U+21B5) and every other control byte to · (U+00B7).
 *
 * Each case renders the same screen twice — once with a benign label and once
 * with the adversarial one chosen so both strings occupy the SAME display width
 * (11 cells) — and pins three things: the frame keeps its exact line count (the
 * geometry cannot shift), no raw TAB reaches the buffer, and the collapsed
 * glyphs are what the operator actually reads.
 */
final class AdminCellGeometryTest extends TestCase
{
    private const COLS = 120;
    private const ROWS = 40;

    /** The adversarial cell: an LF and a TAB inside one label. */
    private const HOSTILE = "evil\nname\tx";

    /** The same label with the LF and TAB as ordinary spaces (11 cells wide, like HOSTILE). */
    private const BENIGN = 'evil name x';

    /** HOSTILE after `Sanitize::cellValue()`: newline → ↵, TAB → ·. */
    private const COLLAPSED = "evil\u{21B5}name\u{00B7}x";

    private function api(): ApiClient
    {
        $api = new ApiClient('https://srv', new FakeTransport());
        $api->setToken(new TokenBundle('access-1', 'refresh-1', 'Bearer', time() + 3600));

        return $api;
    }

    /**
     * The law applied to one screen: render $label and compare against the
     * benign render of the same cell.
     */
    private function assertGeometryHolds(string $view, string $benignView, string $label): void
    {
        self::assertSame(
            substr_count($benignView, "\n"),
            substr_count($view, "\n"),
            $label . ': an embedded LF/TAB must not add or drop a display row'
        );
        self::assertStringNotContainsString(
            "\t",
            $view,
            $label . ': a raw TAB must never reach the terminal buffer'
        );
        self::assertStringNotContainsString(
            self::HOSTILE,
            $view,
            $label . ': the raw control pair must not paint'
        );
        self::assertStringContainsString(
            self::COLLAPSED,
            $view,
            $label . ': the collapsed ↵/· form is what the operator reads'
        );
    }

    private function userWith(string $displayName): AdminUser
    {
        return new AdminUser(
            id: 'u-1',
            username: 'bob',
            email: 'bob@x',
            isAdmin: true,
            status: 'active',
            displayName: $displayName,
            createdAt: null,
            lastLoginAt: '2026-06-26',
        );
    }

    public function testAdminUsersDisplayNameCannotShiftTheTableGeometry(): void
    {
        $render = function (string $displayName): string {
            $screen = new AdminUsersScreen(new AdminUsersClient($this->api()), cols: self::COLS, rows: self::ROWS);
            [$screen] = $screen->update(new AdminUsersLoadedMsg([
                $this->userWith($displayName),
                $this->userWith('carol'),
            ]));

            return $screen->view();
        };

        $this->assertGeometryHolds($render(self::HOSTILE), $render(self::BENIGN), 'AdminUsersScreen');
    }

    public function testAdminLogsFileNameCannotShiftTheListPaneGeometry(): void
    {
        $render = function (string $fileName): string {
            $screen = new AdminLogsScreen(new AdminDashboardClient($this->api()), cols: self::COLS, rows: self::ROWS);
            [$screen] = $screen->update(new AdminLogFilesLoadedMsg([
                new LogFile($fileName, 4096, '2026-06-26T12:00:00-04:00'),
                new LogFile('error.log', 128, '2026-06-25T09:00:00-04:00'),
            ]));

            return $screen->view();
        };

        $this->assertGeometryHolds($render(self::HOSTILE), $render(self::BENIGN), 'AdminLogsScreen');
    }

    public function testAdminPluginCatalogTitleCannotShiftTheTableGeometry(): void
    {
        $render = function (string $title): string {
            $plugin = new CatalogPlugin(
                name: 'acme/thing',
                title: $title,
                type: 'metadata',
                summary: '',
                description: '',
                repo: 'https://example.test/acme/thing',
                author: 'acme',
                tags: [],
                installed: false,
                enabled: false,
            );

            $screen = new AdminPluginCatalogScreen(
                new AdminPluginsClient($this->api()),
                cols: self::COLS,
                rows: self::ROWS,
            );
            [$screen] = $screen->update(new AdminPluginCatalogLoadedMsg(new PluginCatalogResult(
                defaultSource: 'https://example.test/catalog.json',
                sources: ['https://example.test/catalog.json'],
                catalogs: [new PluginCatalog('https://example.test/catalog.json', 'Community', [$plugin])],
                errors: [],
            )));

            return $screen->view();
        };

        $this->assertGeometryHolds($render(self::HOSTILE), $render(self::BENIGN), 'AdminPluginCatalogScreen');
    }
}
