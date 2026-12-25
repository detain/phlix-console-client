<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Screen;

use Phlix\Console\Api\Admin\AdminBackupsClient;
use Phlix\Console\Api\Admin\AdminClient;
use Phlix\Console\Api\Admin\AdminDlnaClient;
use Phlix\Console\Api\Admin\AdminLiveTvClient;
use Phlix\Console\Api\Admin\AdminPluginsClient;
use Phlix\Console\Api\Admin\AdminTranscodingClient;
use Phlix\Console\Api\Admin\AdminUsersClient;
use Phlix\Console\Api\Admin\AdminWebhooksClient;
use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\Dto\Admin\AcceleratorInfo;
use Phlix\Console\Api\Dto\Admin\AdminUser;
use Phlix\Console\Api\Dto\Admin\Backup;
use Phlix\Console\Api\Dto\Admin\BackupSchedule;
use Phlix\Console\Api\Dto\Admin\DlnaServerStatus;
use Phlix\Console\Api\Dto\Admin\PluginCatalog;
use Phlix\Console\Api\Dto\Admin\PluginCatalogResult;
use Phlix\Console\Api\Dto\Admin\PluginDetail;
use Phlix\Console\Api\Dto\Admin\ToneMappingSettings;
use Phlix\Console\Api\Dto\Admin\TranscodingAccelerators;
use Phlix\Console\Api\Dto\Admin\Tuner;
use Phlix\Console\Api\Dto\Admin\WebhookSubscription;
use Phlix\Console\Config\TokenBundle;
use Phlix\Console\Msg\AdminBackupsLoadedMsg;
use Phlix\Console\Msg\AdminDlnaStatusLoadedMsg;
use Phlix\Console\Msg\AdminLiveTvTunersLoadedMsg;
use Phlix\Console\Msg\AdminPluginCatalogLoadedMsg;
use Phlix\Console\Msg\AdminPluginDetailLoadedMsg;
use Phlix\Console\Msg\AdminPluginUpdateLoadedMsg;
use Phlix\Console\Msg\AdminServerRestartDoneMsg;
use Phlix\Console\Msg\AdminUsersLoadedMsg;
use Phlix\Console\Msg\AdminWebhooksLoadedMsg;
use Phlix\Console\Msg\TranscodingLoadedMsg;
use Phlix\Console\Screen\AdminBackupScreen;
use Phlix\Console\Screen\AdminDlnaScreen;
use Phlix\Console\Screen\AdminLiveTvScreen;
use Phlix\Console\Screen\AdminPluginCatalogScreen;
use Phlix\Console\Screen\AdminPluginDetailScreen;
use Phlix\Console\Screen\AdminPluginUpdateScreen;
use Phlix\Console\Screen\AdminServerRestartScreen;
use Phlix\Console\Screen\AdminTranscodingScreen;
use Phlix\Console\Screen\AdminUsersScreen;
use Phlix\Console\Screen\AdminWebhooksScreen;
use Phlix\Console\Tests\Api\FakeTransport;
use Phlix\Console\Ui\Chrome;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Util\Width;

/**
 * [review phlix-console-admin-026 / S-cadmin-020] Clamp discipline: every
 * composed status/header/tab/row line the ten admin screens build from wire
 * text rides Chrome::clampLine at BUILD time, so no line can wrap inside the
 * content panel and steal a body row the screen's viewport math never
 * budgeted for.
 *
 * The law is measured on each screen's BODY, not the finished frame: sugar-
 * panels word-wraps over-long body lines (SugarPanels::renderText), so the
 * frame still bills cols per line after the wrap — what the wrap costs is a
 * physical row the layout never budgeted, pushing the lines below (and at the
 * bottom, the selected table row) out of the content region. A body line
 * therefore must fit the content panel's cell budget (cols - 4) AT BUILD
 * TIME; that is exactly what clampLine guarantees.
 *
 * Each case drives a screen at a deliberately narrow 40-cell frame with
 * server data long enough to overrun it (CJK labels, hostile URLs, raw ack
 * sentences) and sweeps every body line. Red-on-parent: with the un-clamped
 * composition the cited lines run past 36 cells and the sweep fails.
 *
 * The clamped arms mirror the finding's site list: schedule/status lines
 * (Backup), header + status (Users, PluginCatalog, PluginDetail), the raw
 * server-ack echo (ServerRestart — QA-003), concatenated server strings
 * (Dlna — UXD-010), the five-label tab bar (LiveTv), the `{name}: {cur} →
 * {latest}` rows (PluginUpdate — UXD-009), and the armed-gate prompt lines
 * carrying server names (Backup, Webhooks).
 */
final class AdminClampDisciplineTest extends TestCase
{
    /** Narrow frame the un-clamped composed lines blow past. */
    private const COLS = 40;
    private const ROWS = 24;

    /** The content panel's cell budget: cols minus the two borders twice. */
    private const BODY_BUDGET = self::COLS - 4;

    /** 20 CJK chars — 40 display cells, 20 codepoints. */
    private const CJK_40 = '怪物映画の非常に長いタイトルがありますね本当に';

    /** A 60-cell ASCII run — comfortably past the 40-cell frame. */
    private const LONG_ASCII = 'overlong-server-value-0123456789-abcdefghijklmnop-0123456789-tail';

    private function api(): ApiClient
    {
        $api = new ApiClient('https://srv', new FakeTransport());
        $api->setToken(new TokenBundle('access-1', 'refresh-1', 'Bearer', time() + 3600));

        return $api;
    }

    /**
     * The law, at the body seam: every logical body line fits the content
     * panel, so the renderer's word-wrap never fires and no row is stolen.
     */
    private function assertBodyLinesFit(object $screen, string $label): void
    {
        $body = (new ReflectionMethod($screen, 'body'))->invoke($screen);
        self::assertIsString($body);

        foreach (explode("\n", $body) as $line) {
            self::assertLessThanOrEqual(
                self::BODY_BUDGET,
                Width::string($line),
                $label . ': a composed body line exceeds the content panel and wraps, stealing a row: ' . $line
            );
        }
    }

    public function testChromeClampLineFitsShortLinesByteIdenticallyAndCutsLongOnes(): void
    {
        // A line inside the budget is returned untouched — the wide-terminal
        // goldens across the estate ride this property.
        self::assertSame('  short  ', Chrome::clampLine('  short  ', 80));

        // A long line loses its tail to the house ellipsis and never bills
        // more than cols-4 (the content panel's width).
        $clamped = Chrome::clampLine(self::CJK_40 . self::CJK_40, self::COLS);
        self::assertLessThanOrEqual(self::COLS - 4, Width::string($clamped));
        self::assertTrue(str_ends_with($clamped, '…'), 'the cut is announced, never silent');

        // A degenerate frame still yields at least one cell, never negative.
        self::assertLessThanOrEqual(1, Width::string(Chrome::clampLine(self::CJK_40, 2)));

        // Multi-line blocks clamp EVERY leg and keep every leg: the restart
        // ack shape (blank, long ack, blanks, two hints) must not lose its
        // trailing hint lines to a whole-string budget.
        $block = "\n  " . self::CJK_40 . self::CJK_40 . "\n\n  accepted\n\n  esc closes";
        $legs = explode("\n", Chrome::clampLine($block, self::COLS));
        self::assertCount(6, $legs, 'clampLine fits legs, it never deletes them');
        foreach ($legs as $leg) {
            self::assertLessThanOrEqual(self::COLS - 4, Width::string($leg));
        }
        self::assertSame('  accepted', $legs[3], 'a leg that fits survives byte-identical');
    }

    public function testBackupScheduleStatusAndGatePromptFitTheNarrowFrame(): void
    {
        $screen = new AdminBackupScreen(new AdminBackupsClient($this->api()), cols: self::COLS, rows: self::ROWS);
        // The schedule line composes the server's next-run string; the table
        // row carries a CJK label; the status line is the bare hint.
        [$screen] = $screen->update(new AdminBackupsLoadedMsg(
            [new Backup('b-1', self::CJK_40, '2026-06-26 12:00:00', 1048576, false)],
            new BackupSchedule(7, 5, self::CJK_40),
        ));
        $this->assertBodyLinesFit($screen, 'AdminBackupScreen loaded');

        // 'R' arms the typed restore gate: the prompt echoes the CJK backup
        // name and the typed buffer — the widest composed status line there is.
        [$screen] = $screen->update(new KeyMsg(KeyType::Char, 'R'));
        $this->assertBodyLinesFit($screen, 'AdminBackupScreen armed gate');
    }

    public function testUsersHeaderAndStatusFitTheNarrowFrame(): void
    {
        $user = AdminUser::fromArray([
            'username' => self::LONG_ASCII,
            'email' => 'a-very-long-address-for-the-narrow-frame@example.test',
            'is_admin' => false,
            'status' => 'active',
            'display_name' => self::CJK_40,
        ]);
        $screen = new AdminUsersScreen(new AdminUsersClient($this->api()), cols: self::COLS, rows: self::ROWS);
        [$screen] = $screen->update(new AdminUsersLoadedMsg([$user, $user]));

        $this->assertBodyLinesFit($screen, 'AdminUsersScreen');
    }

    public function testTranscodingStatusLineFitsTheNarrowFrame(): void
    {
        $screen = new AdminTranscodingScreen(new AdminTranscodingClient($this->api()), self::COLS, self::ROWS);
        [$screen] = $screen->update(new TranscodingLoadedMsg(
            new TranscodingAccelerators(
                [new AcceleratorInfo(self::LONG_ASCII, [self::LONG_ASCII, 'h264'], true)],
                self::CJK_40,
                self::LONG_ASCII,
            ),
            new ToneMappingSettings('zscale', true),
        ));

        $this->assertBodyLinesFit($screen, 'AdminTranscodingScreen');
    }

    public function testWebhooksTableAndGatePromptFitTheNarrowFrame(): void
    {
        $screen = new AdminWebhooksScreen(new AdminWebhooksClient($this->api()), cols: self::COLS, rows: self::ROWS);
        [$screen] = $screen->update(new AdminWebhooksLoadedMsg([
            new WebhookSubscription(
                id: 'w1',
                url: 'https://example.jp/webhook/' . self::CJK_40,
                events: ['media.play', 'library.update', self::LONG_ASCII, 'extra.event'],
                secret: null,
                active: true,
            ),
        ]));
        $this->assertBodyLinesFit($screen, 'AdminWebhooksScreen loaded');

        // 'x' arms the delete gate: its prompt echoes the full CJK URL.
        [$screen] = $screen->update(new KeyMsg(KeyType::Char, 'x'));
        $this->assertBodyLinesFit($screen, 'AdminWebhooksScreen armed gate');
    }

    public function testPluginCatalogHeaderErrorLegsAndStatusFitTheNarrowFrame(): void
    {
        $plugins = new AdminPluginsClient($this->api());
        $screen = new AdminPluginCatalogScreen($plugins, cols: self::COLS, rows: self::ROWS);
        [$screen] = $screen->update(new AdminPluginCatalogLoadedMsg(new PluginCatalogResult(
            defaultSource: self::LONG_ASCII,
            // The header line implodes the source URLs; each error rides its
            // own leg of the same composed block.
            sources: ['https://very.long.catalog.host.test/a/' . self::LONG_ASCII, self::CJK_40],
            catalogs: [],
            errors: ['catalog fetch failed: ' . self::CJK_40],
        )));

        $this->assertBodyLinesFit($screen, 'AdminPluginCatalogScreen');
    }

    public function testPluginDetailHeaderLineFitsTheNarrowFrame(): void
    {
        $plugins = new AdminPluginsClient($this->api());
        $screen = new AdminPluginDetailScreen($plugins, 'trakt', cols: self::COLS, rows: self::ROWS);
        [$screen] = $screen->update(new AdminPluginDetailLoadedMsg(new PluginDetail(
            name: self::CJK_40,
            version: self::LONG_ASCII,
            type: 'metadata-provider-long',
            enabled: true,
            installedAt: '2026-06-26T12:00:00.123456+00:00-ish',
            fields: [],
        )));

        $this->assertBodyLinesFit($screen, 'AdminPluginDetailScreen');
    }

    public function testServerRestartRawAckEchoIsClamped(): void
    {
        // QA-003: $ack is the RAW server sentence echoed onto its own body
        // line. The two fixed hint legs below it must survive whole.
        $screen = new AdminServerRestartScreen(new AdminClient($this->api()), cols: self::COLS, rows: self::ROWS);
        [$screen] = $screen->update(new AdminServerRestartDoneMsg(self::CJK_40 . self::CJK_40));

        $this->assertBodyLinesFit($screen, 'AdminServerRestartScreen');
    }

    public function testDlnaRawServerStringsAreClamped(): void
    {
        // UXD-010: every label leg concatenates a raw server string.
        $screen = new AdminDlnaScreen(new AdminDlnaClient($this->api()), cols: self::COLS, rows: self::ROWS);
        [$screen] = $screen->update(new AdminDlnaStatusLoadedMsg(new DlnaServerStatus(
            enabled: true,
            running: true,
            serverId: self::LONG_ASCII,
            friendlyName: self::CJK_40,
            port: 1900,
            baseUrl: 'http://10.0.0.5:1900/' . self::LONG_ASCII,
            message: self::CJK_40,
        )));

        $this->assertBodyLinesFit($screen, 'AdminDlnaScreen');
    }

    public function testLiveTvTabBarAndStatusFitTheNarrowFrame(): void
    {
        $screen = new AdminLiveTvScreen(new AdminLiveTvClient($this->api()), cols: self::COLS, rows: self::ROWS);
        [$screen] = $screen->update(new AdminLiveTvTunersLoadedMsg([
            new Tuner(
                't1',
                self::LONG_ASCII,
                'hdhomerun',
                self::CJK_40,
                '10.0.0.9',
                50200,
                true,
                'tuned',
                '2026-06-26',
            ),
        ]));

        $this->assertBodyLinesFit($screen, 'AdminLiveTvScreen');
    }

    public function testPluginUpdateRowsAndStatusFitTheNarrowFrame(): void
    {
        // UXD-009: the `  {$name}: {$current} → {$latest}` rows are raw
        // catalog text; the status line composes the wire channel name.
        $screen = new AdminPluginUpdateScreen(new AdminPluginsClient($this->api()), self::COLS, self::ROWS);
        [$screen] = $screen->update(new AdminPluginUpdateLoadedMsg(self::CJK_40, false, [[
            'name' => self::LONG_ASCII,
            'current_version' => '1.0.0-' . self::LONG_ASCII,
            'latest_version' => '2.0.0-' . self::CJK_40,
        ]]));

        $this->assertBodyLinesFit($screen, 'AdminPluginUpdateScreen');
    }

    /**
     * The empty-state placeholders ride the same body seam as the cited
     * status/header lines (the finding's Users :847 arm is exactly this
     * branch), so they pay the same law.
     */
    public function testEmptyStateBodiesFitTheNarrowFrame(): void
    {
        $backup = new AdminBackupScreen(new AdminBackupsClient($this->api()), cols: self::COLS, rows: self::ROWS);
        [$backup] = $backup->update(new AdminBackupsLoadedMsg([], new BackupSchedule(7, 5, null)));
        $this->assertBodyLinesFit($backup, 'AdminBackupScreen empty');

        $users = new AdminUsersScreen(new AdminUsersClient($this->api()), cols: self::COLS, rows: self::ROWS);
        [$users] = $users->update(new AdminUsersLoadedMsg([]));
        $this->assertBodyLinesFit($users, 'AdminUsersScreen empty');

        $webhooks = new AdminWebhooksScreen(new AdminWebhooksClient($this->api()), cols: self::COLS, rows: self::ROWS);
        [$webhooks] = $webhooks->update(new AdminWebhooksLoadedMsg([]));
        $this->assertBodyLinesFit($webhooks, 'AdminWebhooksScreen empty');

        $plugins = new AdminPluginsClient($this->api());
        $catalog = new AdminPluginCatalogScreen($plugins, cols: self::COLS, rows: self::ROWS);
        [$catalog] = $catalog->update(new AdminPluginCatalogLoadedMsg(new PluginCatalogResult(
            defaultSource: 'https://example.test/catalog.json',
            sources: [],
            catalogs: [],
            errors: [],
        )));
        $this->assertBodyLinesFit($catalog, 'AdminPluginCatalogScreen empty');

        $liveTv = new AdminLiveTvScreen(new AdminLiveTvClient($this->api()), cols: self::COLS, rows: self::ROWS);
        [$liveTv] = $liveTv->update(new AdminLiveTvTunersLoadedMsg([]));
        $this->assertBodyLinesFit($liveTv, 'AdminLiveTvScreen empty');

        $updates = new AdminPluginUpdateScreen(new AdminPluginsClient($this->api()), self::COLS, self::ROWS);
        [$updates] = $updates->update(new AdminPluginUpdateLoadedMsg('stable', false, []));
        $this->assertBodyLinesFit($updates, 'AdminPluginUpdateScreen empty');
    }
}
