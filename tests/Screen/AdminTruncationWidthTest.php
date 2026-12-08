<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Screen;

use Phlix\Console\Api\Admin\AdminBackupsClient;
use Phlix\Console\Api\Admin\AdminLibrariesClient;
use Phlix\Console\Api\Admin\AdminWatchHistoryClient;
use Phlix\Console\Api\Admin\AdminWebhooksClient;
use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\Dto\Admin\AdminUser;
use Phlix\Console\Api\Dto\Admin\Backup;
use Phlix\Console\Api\Dto\Admin\BackupSchedule;
use Phlix\Console\Api\Dto\Admin\DuplicateGroup;
use Phlix\Console\Api\Dto\Admin\DuplicateItem;
use Phlix\Console\Api\Dto\Admin\WatchHistoryEntry;
use Phlix\Console\Api\Dto\Admin\WebhookSubscription;
use Phlix\Console\Api\Dto\Library;
use Phlix\Console\Config\TokenBundle;
use Phlix\Console\Msg\AdminBackupsLoadedMsg;
use Phlix\Console\Msg\AdminDuplicatesLoadedMsg;
use Phlix\Console\Msg\AdminWatchHistoryLoadedMsg;
use Phlix\Console\Msg\AdminWebhooksLoadedMsg;
use Phlix\Console\Screen\AdminBackupScreen;
use Phlix\Console\Screen\AdminDuplicatesScreen;
use Phlix\Console\Screen\AdminWatchHistoryScreen;
use Phlix\Console\Screen\AdminWebhooksScreen;
use Phlix\Console\Tests\Api\FakeTransport;
use Phlix\Console\Ui\ConfirmGate;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Util\Width;

/**
 * M-CONSOLE-47: the three admin screens that carried byte-identical private
 * truncate() helpers must hand their tables cells that fit the DISPLAY
 * budget, not the codepoint count. Driven through the public
 * update(LoadedMsg) seam into each screen's own row builder — the exact
 * cell that used to overflow the Table::render allotment.
 *
 * Red-on-parent: with the deleted helpers back in place, every budget
 * assert below fails ~2× over (the review's measurement: a 10-cell request
 * came back 19 columns wide for CJK).
 */
final class AdminTruncationWidthTest extends TestCase
{
    /** 20 CJK chars — 40 display cells, 20 codepoints. */
    private const CJK_40 = '怪物映画の非常に長いタイトルがありますね本当に';

    /** Two whole family-emoji clusters plus mixed-script tail — 33 cells. */
    private const EMOJI_NAME = "👨‍👩‍👦 party 👨‍👩‍👧 finale 🎬 encore 怪物";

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

    private function backupClient(): AdminBackupsClient
    {
        $api = new ApiClient('https://srv', new FakeTransport());
        $api->setToken(new TokenBundle('access-1', 'refresh-1', 'Bearer', time() + 3600));

        return new AdminBackupsClient($api);
    }

    /**
     * @return list<list<string>>
     */
    private function rowsOf(object $screen, string $method = 'tableRows'): array
    {
        $rows = (new ReflectionMethod($screen, $method))->invoke($screen);
        self::assertIsArray($rows);

        return $rows;
    }

    private function entry(string $id, string $mediaName): WatchHistoryEntry
    {
        return new WatchHistoryEntry(
            id: $id,
            mediaItemId: $id,
            mediaName: $mediaName,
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

    public function testWatchHistoryMediaCellRespectsItsColumnBudget(): void
    {
        $screen = new AdminWatchHistoryScreen($this->watchHistoryClient(), cols: 90, rows: 20);
        [$screen] = $screen->update(new AdminWatchHistoryLoadedMsg([$this->entry('h1', self::CJK_40)]));

        $mediaCell = $this->rowsOf($screen)[0][2];

        self::assertSame(
            rtrim(Width::truncate(self::CJK_40, 17)) . '…',
            $mediaCell,
            'the Media cell is the fitted prefix plus one ellipsis — 8 fullwidth chars, never the 17 codepoints the old helper took (34 cells for an 18-cell column)',
        );
        self::assertLessThanOrEqual(18, Width::string($mediaCell));
        self::assertTrue(str_ends_with($mediaCell, '…'));
    }

    public function testWatchHistoryMediaCellNeverSeversAnEmojiCluster(): void
    {
        $screen = new AdminWatchHistoryScreen($this->watchHistoryClient(), cols: 90, rows: 20);
        [$screen] = $screen->update(new AdminWatchHistoryLoadedMsg([$this->entry('h2', self::EMOJI_NAME)]));

        $mediaCell = $this->rowsOf($screen)[0][2];

        self::assertLessThanOrEqual(18, Width::string($mediaCell));
        self::assertSame(rtrim(Width::truncate(self::EMOJI_NAME, 17)) . '…', $mediaCell);
        // The last codepoint before the ellipsis may never be a bare ZWJ:
        // that is the seam a codepoint cut leaves mid-sequence.
        $prefix = mb_substr($mediaCell, 0, -1, 'UTF-8');
        self::assertNotSame("\u{200D}", mb_substr($prefix, -1, 1, 'UTF-8'), 'no lone ZWJ directly before the ellipsis');
    }

    public function testDuplicatesPrimaryCellRespectsItsColumnBudget(): void
    {
        $screen = new AdminDuplicatesScreen($this->librariesClient(), libraryId: 'l1', cols: 60, rows: 20);
        $groups = [new DuplicateGroup('k1', 'movie', 'l1', new DuplicateItem('p1', self::CJK_40), [new DuplicateItem('d1', self::CJK_40)])];
        [$screen] = $screen->update(new AdminDuplicatesLoadedMsg('l1', $groups));

        $primaryCell = $this->rowsOf($screen)[0][0];

        self::assertLessThanOrEqual(28, Width::string($primaryCell), 'cols-32 budget honored (was ~55 cells under the codepoint helper)');
        self::assertTrue(str_ends_with($primaryCell, '…'));
    }

    public function testDuplicatesGroupBodyKeepsCjkWithinTheViewport(): void
    {
        $screen = new AdminDuplicatesScreen($this->librariesClient(), libraryId: 'l1', cols: 40, rows: 20);
        $groups = [new DuplicateGroup('k1', 'movie', 'l1', new DuplicateItem('p1', 'short'), [new DuplicateItem('d1', self::CJK_40)])];
        [$screen] = $screen->update(new AdminDuplicatesLoadedMsg('l1', $groups));

        $body = (new ReflectionMethod($screen, 'groupBody'))->invoke($screen);

        self::assertStringNotContainsString(self::CJK_40, $body, 'the 40-cell name must not reach the body whole');
        self::assertTrue(str_contains($body, '…'));
        $widths = array_map(static fn(string $l): int => Width::string($l), explode("\n", $body));
        self::assertLessThanOrEqual(
            40,
            max($widths),
            'no group-body line (table frame included) bills more than the viewport: seen ' . implode(',', $widths),
        );
    }

    public function testWebhooksUrlCellRespectsItsColumnBudget(): void
    {
        $screen = new AdminWebhooksScreen($this->webhooksClient(), cols: 80, rows: 20);
        $url = 'https://example.jp/webhook/' . self::CJK_40;
        // S-admin-22b: rows arrive parsed — the width law applies to a typed
        // subscription row exactly as it did to the raw array.
        $webhooks = [
            new WebhookSubscription(
                id: 'w1',
                url: $url,
                events: ['media.play', 'library.update'],
                secret: null,
                active: true,
            ),
        ];
        [$screen] = $screen->update(new AdminWebhooksLoadedMsg($webhooks));

        $urlCell = $this->rowsOf($screen)[0][0];

        self::assertLessThanOrEqual(40, Width::string($urlCell), 'cols-40 budget honored (URLs carry IDN paths)');
        self::assertSame(rtrim(Width::truncate($url, 39)) . '…', $urlCell);
        self::assertTrue(str_ends_with($urlCell, '…'));
    }

    public function testWebhooksHintCarriesTheWindowPositionTail(): void
    {
        $screen = new AdminWebhooksScreen($this->webhooksClient(), cols: 80, rows: 20);
        $webhooks = [
            new WebhookSubscription(id: 'w1', url: 'https://one.test/hook', events: ['media.play'], secret: null, active: true),
            new WebhookSubscription(id: 'w2', url: 'https://two.test/hook', events: ['media.play'], secret: null, active: false),
        ];
        [$screen] = $screen->update(new AdminWebhooksLoadedMsg($webhooks));

        self::assertStringContainsString(' · 1/2', $screen->view(), 'the hint ends with the window position tail (phlix-console-admin-017)');
    }

    public function testDestructiveConfirmPromptsFitTheHundredColumnFrame(): void
    {
        // [review phlix-console-admin-020] consequence copy must not break the
        // render budget: at cols:100 a one-line prompt head-clips at cols-4,
        // so verb + object + consequence + (y/n) — or the typed word's full
        // echo — must fit for realistic names. Bold spans bill zero cells
        // (Width is ANSI-aware), so raw and stripped bill identically.
        $user = AdminUser::fromArray(['username' => 'bob', 'is_admin' => false]);
        $admin = AdminUser::fromArray(['username' => 'bob', 'is_admin' => true]);
        $library = Library::fromArray(['id' => 'l1', 'name' => 'Films']);
        $backup = new Backup('b-1', 'nightly', '2026-06-26 12:00:00', 1048576, false);

        $prompts = [
            ConfirmGate::yesNo('delete', "Delete user 'bob'? All its data is deleted and every device is signed out.", $user)->prompt(),
            ConfirmGate::yesNo('reject', "Reject (delete) pending user 'bob'? The request is deleted and cannot be restored.", $user)->prompt(),
            ConfirmGate::yesNo('disable', "Disable user 'bob'? They cannot sign in until an admin re-enables them.", $user)->prompt(),
            ConfirmGate::yesNo('set-admin', "Make 'bob' an admin? They gain full control of every admin screen.", $user)->prompt(),
            ConfirmGate::yesNo('set-admin', "Remove admin from 'bob'? They lose access to every admin screen.", $admin)->prompt(),
            ConfirmGate::typedAutoFire('delete-all', "DELETE ALL ITEMS in library 'Films'? Every item is deleted.", $library, 'delete')->prompt(),
            ConfirmGate::typedAutoFire('delete-all', "DELETE ALL ITEMS in library 'Films'? Every item is deleted.", $library, 'delete')->withTyped('delete')->prompt(),
            ConfirmGate::yesNo('delete', "Delete 'nightly'? The backup file is deleted for good.", $backup)->prompt(),
            ConfirmGate::yesNo('upload-s3', "Upload 'nightly' to S3? A copy goes to the configured bucket.", $backup)->prompt(),
            ConfirmGate::typedAutoFire('restore', "Restore 'nightly'? This OVERWRITES current data.", $backup, 'restore', codepointBudget: 7)->prompt(),
            ConfirmGate::typedAutoFire('restore', "Restore 'nightly'? This OVERWRITES current data.", $backup, 'restore', codepointBudget: 7)->withTyped('restore')->prompt(),
            ConfirmGate::typedAutoFire('merge', "Merge 2 items into 'Film A'? The duplicates will be deleted.", ['primary_id' => 'm1', 'duplicate_ids' => ['m2', 'm3']], 'merge', allowsBackspace: true)->prompt(),
            ConfirmGate::typedAutoFire('merge', "Merge 2 items into 'Film A'? The duplicates will be deleted.", ['primary_id' => 'm1', 'duplicate_ids' => ['m2', 'm3']], 'merge', allowsBackspace: true)->withTyped('merge')->prompt(),
        ];

        foreach ($prompts as $prompt) {
            self::assertLessThanOrEqual(
                96,
                Width::string('  ' . $prompt),
                'a guttered confirm prompt must fit the 100-col content budget',
            );
        }

        // Frame discipline end-to-end: the widest offender (CJK name + bold
        // confirm word + typed echo) still renders inside the 100-col frame —
        // Chrome head-clips the long name, the escape bytes bill nothing.
        $screen = new AdminBackupScreen($this->backupClient(), cols: 100, rows: 40);
        [$screen] = $screen->update(new AdminBackupsLoadedMsg(
            [new Backup('b-1', self::CJK_40, '2026-06-26 12:00:00', 1048576, false)],
            new BackupSchedule(7, 5, null),
        ));
        [$screen] = $screen->update(new KeyMsg(KeyType::Char, 'R'));
        [$screen] = $screen->update(new KeyMsg(KeyType::Char, 'r'));

        foreach (explode("\n", $screen->view()) as $line) {
            self::assertLessThanOrEqual(100, Width::string($line), 'view line must fit the frame: ' . $line);
        }
    }
}
