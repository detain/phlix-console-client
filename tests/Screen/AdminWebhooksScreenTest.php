<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Screen;

use Phlix\Console\Api\Admin\AdminWebhooksClient;
use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\Dto\Admin\ServerSetting;
use Phlix\Console\Api\Dto\Admin\WebhookSubscription;
use Phlix\Console\Config\TokenBundle;
use Phlix\Console\Msg\AdminWebhooksFailedMsg;
use Phlix\Console\Msg\AdminWebhooksLoadedMsg;
use Phlix\Console\Msg\SessionExpiredMsg;
use Phlix\Console\Msg\ShowToastMsg;
use Phlix\Console\Screen\AdminWebhooksScreen;
use Phlix\Console\Tests\Api\FakeTransport;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use SugarCraft\Core\AsyncCmd;
use SugarCraft\Core\BatchMsg;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Toast\ToastType;
use Phlix\Console\Tests\Support\PromiseHarness;

/**
 * S-admin-22b pins for AdminWebhooksScreen after the DTO swap: rows cross the
 * WebhookSubscription boundary (terminal-sanitize law, secret masking, wire
 * is_active resolution) BEFORE the frame is composed, so the Enabled column
 * finally reads the real flag — the old raw-array version probed a
 * non-existent 'enabled' key and could only ever say No — control bytes from a
 * hostile server value never reach Chrome::frame, a write-only secret can
 * never be painted, and events slice at three with the honest ' …' tail.
 */
final class AdminWebhooksScreenTest extends TestCase
{
    use PromiseHarness;

    /** The controller's verbatim envelope after the central success/data strip. */
    private function envelope(array $subscriptions, int $total): array
    {
        return [
            'success' => true,
            'data' => ['subscriptions' => $subscriptions, 'total' => $total],
        ];
    }

    private function screenWith(FakeTransport $transport): AdminWebhooksScreen
    {
        $api = new ApiClient('https://srv', $transport);
        $api->setToken(new TokenBundle('access-1', 'refresh-1', 'Bearer', time() + 3600));

        return new AdminWebhooksScreen(new AdminWebhooksClient($api), cols: 120, rows: 40);
    }

    /** A screen whose token has NO refresh token, so a 401 is not retried. */
    private function screenWithNoRefresh(FakeTransport $transport): AdminWebhooksScreen
    {
        $api = new ApiClient('https://srv', $transport);
        $api->setToken(new TokenBundle('access-1', '', 'Bearer', time() + 3600));

        return new AdminWebhooksScreen(new AdminWebhooksClient($api), cols: 120, rows: 40);
    }

    /** Drive init → the loaded Msg, then apply it. */
    private function loaded(FakeTransport $transport): AdminWebhooksScreen
    {
        $screen = $this->screenWith($transport);
        $msg = $this->runCmd($screen->init());
        self::assertInstanceOf(AdminWebhooksLoadedMsg::class, $msg);

        return $screen->update($msg)[0];
    }

    /** @return list<array{0: string, 1: string, 2: string}> */
    private function rowsOf(AdminWebhooksScreen $screen): array
    {
        return (new ReflectionMethod($screen, 'tableRows'))->invoke($screen);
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

    public function testInitFetchesTheSubscriptionListAndParsesEachRow(): void
    {
        $transport = (new FakeTransport())->json(200, $this->envelope([
            ['id' => 'w-1', 'url' => 'https://one.test/hook', 'events' => ['media.play'], 'secret' => 's3cr3t-real-value', 'is_active' => true],
        ], 1));
        $screen = $this->screenWith($transport);

        $msg = $this->runCmd($screen->init());

        self::assertInstanceOf(AdminWebhooksLoadedMsg::class, $msg);
        self::assertContainsOnlyInstancesOf(WebhookSubscription::class, $msg->webhooks);
        self::assertSame('GET', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/admin/webhooks/subscriptions', $transport->requestAt(0)['url']);
    }

    public function testAWriteOnlySecretCanNeverBePainted(): void
    {
        $transport = (new FakeTransport())->json(200, $this->envelope([
            ['id' => 'w-1', 'url' => 'https://one.test/hook', 'events' => ['media.play'], 'secret' => 's3cr3t-real-value', 'is_active' => true],
        ], 1));

        $view = $this->loaded($transport)->view();

        self::assertStringNotContainsString('s3cr3t', $view, 'the raw secret must not survive the rail into the frame');
        self::assertStringNotContainsString(ServerSetting::MASK, $view, 'the screen renders no secret column at all — masked or not');
    }

    public function testEnabledColumnReadsTheWireIsActiveFlag(): void
    {
        // The old raw-array read looked for a non-existent 'enabled' key and
        // always rendered No. The DTO resolves the real is_active flag:
        // true → Yes, explicit false → No, ABSENT → No (fail-closed, never a
        // phantom Yes).
        $transport = (new FakeTransport())->json(200, $this->envelope([
            ['id' => 'w-1', 'url' => 'https://one.test/hook', 'events' => ['media.play'], 'is_active' => true],
            ['id' => 'w-2', 'url' => 'https://two.test/hook', 'events' => ['media.play'], 'is_active' => false],
            ['id' => 'w-3', 'url' => 'https://three.test/hook', 'events' => ['media.play']],
        ], 3));

        $rows = $this->rowsOf($this->loaded($transport));

        self::assertSame(['Yes', 'No', 'No'], array_column($rows, 2));
    }

    public function testControlBytesInAHostileUrlNeverReachTheFrame(): void
    {
        // Drift arm for the webhooks boundary (the metrics screen's arm lives
        // in AdminMetricsScreenTest): a raw CSI sequence riding a server value
        // is neutralised at DTO parse — BEFORE Chrome::frame composes the
        // screen — so the injected sequence is never painted.
        $transport = (new FakeTransport())->json(200, $this->envelope([
            ['id' => 'w-1', 'url' => "https://ex\e[31mample.test/hook", 'events' => ["media.\e]0;evil-prompt-title\aplay"], 'is_active' => true],
        ], 1));

        $screen = $this->loaded($transport);

        self::assertStringNotContainsString("\e[31m", $screen->view(), 'the injected red never survives parse');
        self::assertStringNotContainsString('evil-prompt-title', $screen->view(), 'the OSC title payload never survives parse');
        self::assertStringContainsString('example.test/hook', $screen->view(), 'the printable remainder still renders');
    }

    public function testEventsSliceAtThreeWithTheHonestTail(): void
    {
        $transport = (new FakeTransport())->json(200, $this->envelope([
            ['id' => 'w-1', 'url' => 'https://one.test/hook', 'events' => ['a.add', 'b.play', 'c.delete', 'd.update'], 'is_active' => true],
            ['id' => 'w-2', 'url' => 'https://two.test/hook', 'events' => [], 'is_active' => true],
            ['id' => 'w-3', 'url' => 'https://three.test/hook', 'events' => ['only.one'], 'is_active' => true],
        ], 3));

        $events = array_column($this->rowsOf($this->loaded($transport)), 1);

        self::assertSame('a.add, b.play, c.delete …', $events[0]);
        self::assertSame('—', $events[1]);
        self::assertSame('only.one', $events[2]);
    }

    public function testEmptyListRendersTheHonestPlaceholders(): void
    {
        $transport = (new FakeTransport())->json(200, $this->envelope([], 0));

        self::assertStringContainsString('No webhooks configured.', $this->loaded($transport)->view());
    }

    public function testFetchFailureShowsAnErrorAndRetryHint(): void
    {
        $transport = (new FakeTransport())->json(500, ['error' => 'boom']);
        $screen = $this->screenWith($transport);

        $msg = $this->runCmd($screen->init());
        self::assertInstanceOf(AdminWebhooksFailedMsg::class, $msg);

        [$next] = $screen->update($msg);
        self::assertStringContainsString('Could not load', $next->view());
        self::assertStringContainsString('Press r to retry', $next->view());
    }

    public function testFetchAuthErrorSurfacesASessionExpiry(): void
    {
        $transport = (new FakeTransport())->json(401, ['error' => 'Unauthorized']);
        $screen = $this->screenWithNoRefresh($transport);

        $msg = $this->runCmd($screen->init());

        self::assertInstanceOf(SessionExpiredMsg::class, $msg);
    }

    public function testRRefetchesTheList(): void
    {
        $transport = (new FakeTransport())->json(200, $this->envelope([
            ['id' => 'w-1', 'url' => 'https://one.test/hook', 'events' => ['media.play'], 'is_active' => true],
        ], 1));
        // The refetch is a second real dial — script its answer; it used to
        // ride the silent-200 default [review console-admin-007].
        $transport->json(200, $this->envelope([
            ['id' => 'w-1', 'url' => 'https://one.test/hook', 'events' => ['media.play'], 'is_active' => true],
        ], 1));
        $screen = $this->loaded($transport);
        self::assertSame(1, $transport->requestCount());

        [$next, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'r'));
        $msg = $this->runCmd($cmd);

        self::assertInstanceOf(AdminWebhooksLoadedMsg::class, $msg);
        self::assertSame(2, $transport->requestCount(), 'r re-issues the list request');
    }

    public function testRowsAccessorExposesTheParsedSubscriptions(): void
    {
        $transport = (new FakeTransport())->json(200, $this->envelope([
            ['id' => 'w-1', 'url' => 'https://one.test/hook', 'events' => ['media.play'], 'is_active' => true],
        ], 1));

        $rows = $this->loaded($transport)->webhooks();

        self::assertCount(1, $rows);
        self::assertInstanceOf(WebhookSubscription::class, $rows[0]);
        self::assertSame('w-1', $rows[0]->id);
        self::assertTrue($rows[0]->active);
    }

    // ---- S-admin-21: n-add / x-delete wiring ----------------------------

    private function transportWithOne(): FakeTransport
    {
        return (new FakeTransport())->json(200, $this->envelope([
            ['id' => 'w-1', 'url' => 'https://one.test/hook', 'events' => ['media.play'], 'is_active' => true],
        ], 1));
    }

    /** Feed printable keys to the focused field, one char at a time. */
    private function typeInto(AdminWebhooksScreen $screen, string $text): AdminWebhooksScreen
    {
        foreach (mb_str_split($text) as $ch) {
            [$screen] = $screen->update(new KeyMsg(KeyType::Char, $ch));
        }

        return $screen;
    }

    public function testNOpensTheAddFormWhichCapturesKeysUntilEsc(): void
    {
        $transport = $this->transportWithOne();
        $screen = $this->loaded($transport);

        [$adding, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'n'));
        self::assertNull($cmd, 'opening the form fires no request');
        self::assertTrue($adding->isAdding());
        self::assertTrue($adding->isEditingText(), 'printable keys belong to the url field');
        $view = $adding->view();
        self::assertStringContainsString('Admin · Webhooks · Add', $view);
        self::assertStringContainsString('Webhook URL', $view);
        self::assertStringContainsString('Esc  cancel', $view);
        self::assertSame(1, $transport->requestCount());

        $typed = $this->typeInto($adding, 'https://new.test/hook');
        self::assertTrue($typed->isAdding());

        [$closed, $cmd] = $typed->update(new KeyMsg(KeyType::Escape));
        self::assertFalse($closed->isAdding(), 'Esc closes the form');
        self::assertNull($cmd, 'cancelling never posts');
        self::assertSame(1, $transport->requestCount(), 'typing and cancelling produce no traffic');
    }

    public function testAnEmptyUrlKeepsTheFormOpenAndPostsNothing(): void
    {
        $transport = $this->transportWithOne();
        $screen = $this->loaded($transport);
        [$adding] = $screen->update(new KeyMsg(KeyType::Char, 'n'));

        // Enter on the url field advances focus to events; the submit gate
        // (revalidating the untouched required url) only fires once Enter is
        // pressed on the last field.
        [$onEvents] = $adding->update(new KeyMsg(KeyType::Enter));

        [$still, $cmd] = $onEvents->update(new KeyMsg(KeyType::Enter));

        self::assertInstanceOf(\Closure::class, $cmd, 'sugar-forms hands back its focus-the-error closure');
        self::assertTrue($still->isAdding(), 'an empty required url does not submit');
        self::assertStringContainsString('Value is required', $still->view());
        self::assertSame(1, $transport->requestCount(), 'a blocked submit produces no request');
    }

    public function testSubmitCreatesTheSubscriptionThenRefetchesInPlace(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->envelope([
                ['id' => 'w-1', 'url' => 'https://one.test/hook', 'events' => ['media.play'], 'is_active' => true],
            ], 1))
            ->json(200, ['message' => 'Webhook created'])
            ->json(200, $this->envelope([
                ['id' => 'w-1', 'url' => 'https://one.test/hook', 'events' => ['media.play'], 'is_active' => true],
                ['id' => 'w-2', 'url' => 'https://new.test/hook', 'events' => ['media.added', 'media.updated'], 'is_active' => true],
            ], 2));
        $screen = $this->loaded($transport);

        [$adding] = $screen->update(new KeyMsg(KeyType::Char, 'n'));
        $onEvents = $this->typeInto($adding, 'https://new.test/hook')->update(new KeyMsg(KeyType::Enter))[0];
        $typed = $this->typeInto($onEvents, 'media.added, media.updated');

        [$busy, $cmd] = $typed->update(new KeyMsg(KeyType::Enter));
        self::assertFalse($busy->isAdding(), 'the input closes on submit');
        self::assertTrue($busy->isBusy());

        $msg = $this->runCmd($cmd);
        self::assertInstanceOf(AdminWebhooksLoadedMsg::class, $msg, 'the refetched list is the confirmation');

        [$idle] = $busy->update($msg);
        self::assertFalse($idle->isBusy(), 'the arriving list ends the wait');
        self::assertCount(2, $idle->webhooks());

        self::assertSame('POST', $transport->requestAt(1)['method']);
        self::assertStringContainsString('/api/v1/admin/webhooks/subscriptions', $transport->requestAt(1)['url']);
        self::assertSame(
            ['url' => 'https://new.test/hook', 'events' => ['media.added', 'media.updated']],
            json_decode($transport->requestAt(1)['body'], true, flags: JSON_THROW_ON_ERROR),
            'the comma list parses into the trimmed event array',
        );
        self::assertSame('GET', $transport->requestAt(2)['method'], 'a create is followed by the list refetch');
    }

    public function testAPlaintextHttpUrlWarnsAndStillSubmits(): void
    {
        // S-cadmin-011: the webhook rail's policy is transport-only — the
        // server accepts and delivers http:// targets as-is — so the shared
        // belt warns and sends rather than refusing.
        $transport = (new FakeTransport())
            ->json(200, $this->envelope([], 0))
            ->json(200, ['message' => 'Webhook created'])
            ->json(200, $this->envelope([], 0));
        $screen = $this->loaded($transport);

        [$adding] = $screen->update(new KeyMsg(KeyType::Char, 'n'));
        $onEvents = $this->typeInto($adding, 'http://insecure.test/hook')->update(new KeyMsg(KeyType::Enter))[0];
        [$busy, $cmd] = $onEvents->update(new KeyMsg(KeyType::Enter));

        self::assertTrue($busy->isBusy(), 'the submit goes through — http is warned about, not refused');

        $batch = $cmd();
        self::assertInstanceOf(BatchMsg::class, $batch, 'the warning toast rides beside the create command');
        $toast = $this->runCmd($batch->cmds[0]);
        self::assertInstanceOf(ShowToastMsg::class, $toast);
        self::assertSame(ToastType::Warning, $toast->type);
        self::assertSame(AdminWebhooksClient::PLAINTEXT_URL_WARNING, $toast->message);

        $msg = $this->runCmd($batch->cmds[1]);
        self::assertInstanceOf(AdminWebhooksLoadedMsg::class, $msg);
        self::assertSame(
            ['url' => 'http://insecure.test/hook', 'events' => []],
            json_decode($transport->requestAt(1)['body'], true, flags: JSON_THROW_ON_ERROR),
        );
    }

    public function testASchemelessUrlIsRefusedLocallyWithNoRequest(): void
    {
        // S-cadmin-011: not a web transport at all — refused before anything
        // leaves the client, the form reopens fresh with the warning toasted
        // (the plugins-rail shape).
        $transport = (new FakeTransport())->json(200, $this->envelope([], 0));
        $screen = $this->loaded($transport);

        [$adding] = $screen->update(new KeyMsg(KeyType::Char, 'n'));
        $onEvents = $this->typeInto($adding, 'insecure.test/hook')->update(new KeyMsg(KeyType::Enter))[0];
        [$still, $cmd] = $onEvents->update(new KeyMsg(KeyType::Enter));

        self::assertTrue($still->isAdding(), 'the refusal reopens the add form instead of submitting');

        $toast = $this->runCmd($cmd);
        self::assertInstanceOf(ShowToastMsg::class, $toast);
        self::assertSame(ToastType::Error, $toast->type);
        self::assertSame(AdminWebhooksClient::INVALID_URL_WARNING, $toast->message);
        self::assertSame(1, $transport->requestCount(), 'the refused URL never leaves the client');
    }

    public function testAnEmptyEventsFieldPostsAnEmptyList(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->envelope([], 0))
            ->json(200, ['message' => 'Webhook created'])
            ->json(200, $this->envelope([
                ['id' => 'w-1', 'url' => 'https://one.test/hook', 'events' => [], 'is_active' => true],
            ], 1));
        $screen = $this->loaded($transport);

        [$adding] = $screen->update(new KeyMsg(KeyType::Char, 'n'));
        $onEvents = $this->typeInto($adding, 'https://one.test/hook')->update(new KeyMsg(KeyType::Enter))[0];

        [, $cmd] = $onEvents->update(new KeyMsg(KeyType::Enter));
        $msg = $this->runCmd($cmd);
        self::assertInstanceOf(AdminWebhooksLoadedMsg::class, $msg);

        self::assertSame(
            ['url' => 'https://one.test/hook', 'events' => []],
            json_decode($transport->requestAt(1)['body'], true, flags: JSON_THROW_ON_ERROR),
        );
    }

    public function testCreateFailureReplacesTheTableWithTheFailureLine(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->envelope([
                ['id' => 'w-1', 'url' => 'https://one.test/hook', 'events' => ['media.play'], 'is_active' => true],
            ], 1))
            ->json(422, ['error' => 'The webhook url must be https.']);
        $screen = $this->loaded($transport);

        [$adding] = $screen->update(new KeyMsg(KeyType::Char, 'n'));
        $onEvents = $this->typeInto($adding, 'https://insecure.test/hook')->update(new KeyMsg(KeyType::Enter))[0];
        [$busy, $cmd] = $onEvents->update(new KeyMsg(KeyType::Enter));

        $msg = $this->runCmd($cmd);
        self::assertInstanceOf(AdminWebhooksFailedMsg::class, $msg, 'the server 422 rides back as a failure line');

        [$failed] = $busy->update($msg);
        self::assertStringContainsString('Could not update the webhook.', $failed->view());
        self::assertStringContainsString('Press r to retry', $failed->view());
        self::assertFalse($failed->isBusy(), 'a failure idles the busy arm so r can start again');
        self::assertFalse($failed->isAdding());
    }

    public function testXArmsTheDeleteGateWhichFiresNoRequest(): void
    {
        $transport = $this->transportWithOne();
        $screen = $this->loaded($transport);

        [$armed, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'x'));
        self::assertNull($cmd, 'arming fires no command');
        self::assertNotNull($armed->pendingAction());
        self::assertSame('delete', $armed->pendingAction()?->label);
        self::assertStringContainsString("Delete webhook 'https://one.test/hook'?", $armed->view());
        self::assertSame(1, $transport->requestCount());
    }

    public function testYOnTheArmedGateDeletesThenRefetchesInPlace(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->envelope([
                ['id' => 'w-1', 'url' => 'https://one.test/hook', 'events' => ['media.play'], 'is_active' => true],
            ], 1))
            ->json(204, [])
            ->json(200, $this->envelope([], 0));
        $screen = $this->loaded($transport);

        [$armed] = $screen->update(new KeyMsg(KeyType::Char, 'x'));
        [$busy, $cmd] = $armed->update(new KeyMsg(KeyType::Char, 'y'));
        self::assertTrue($busy->isBusy());
        self::assertNull($busy->pendingAction(), 'performing clears the confirm');

        $msg = $this->runCmd($cmd);
        self::assertInstanceOf(AdminWebhooksLoadedMsg::class, $msg);

        [$idle] = $busy->update($msg);
        self::assertSame([], $idle->webhooks());
        self::assertFalse($idle->isBusy());

        self::assertSame('DELETE', $transport->requestAt(1)['method']);
        self::assertStringContainsString('/api/v1/admin/webhooks/subscriptions/w-1', $transport->requestAt(1)['url']);
        self::assertSame('GET', $transport->requestAt(2)['method'], 'a delete is followed by the list refetch');
    }

    public function testNOnTheArmedGateCancelsWithoutARequest(): void
    {
        $transport = $this->transportWithOne();
        $screen = $this->loaded($transport);

        [$armed] = $screen->update(new KeyMsg(KeyType::Char, 'x'));
        self::assertNotNull($armed->pendingAction());

        [$cancelled, $cmd] = $armed->update(new KeyMsg(KeyType::Char, 'n'));
        self::assertNull($cmd);
        self::assertNull($cancelled->pendingAction(), 'n dismisses the question');
        self::assertSame(1, $transport->requestCount());
    }

    public function testXOnAnEmptyListArmsNothing(): void
    {
        $transport = (new FakeTransport())->json(200, $this->envelope([], 0));
        $screen = $this->loaded($transport);

        [$next, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'x'));

        self::assertNull($cmd);
        self::assertNull($next->pendingAction(), 'there is no row to point a gate at');
    }

    public function testKeysAreIgnoredWhileAMutationIsInFlight(): void
    {
        $transport = (new FakeTransport())
            ->json(200, $this->envelope([
                ['id' => 'w-1', 'url' => 'https://one.test/hook', 'events' => ['media.play'], 'is_active' => true],
            ], 1))
            ->json(200, ['message' => 'Webhook created'])
            ->json(200, $this->envelope([], 0));
        $screen = $this->loaded($transport);

        [$adding] = $screen->update(new KeyMsg(KeyType::Char, 'n'));
        $onEvents = $this->typeInto($adding, 'https://new.test/hook')->update(new KeyMsg(KeyType::Enter))[0];
        [$busy, $cmd] = $onEvents->update(new KeyMsg(KeyType::Enter));
        self::assertTrue($busy->isBusy());

        [$again, $extra] = $busy->update(new KeyMsg(KeyType::Char, 'n'));
        self::assertNull($extra, 'a second n while mutating opens nothing');
        self::assertFalse($again->isAdding());

        [$again, $extra] = $busy->update(new KeyMsg(KeyType::Char, 'x'));
        self::assertNull($extra, 'a second x while mutating arms nothing');
        self::assertNull($again->pendingAction());

        $msg = $this->runCmd($cmd);
        self::assertInstanceOf(AdminWebhooksLoadedMsg::class, $msg);
    }

    public function testAnOversizedUrlPasteClampsAtTheDeclaredBound(): void
    {
        // [review console-admin-051] the url field's bound is set at input
        // construction from the server's row width (webhook_subscriptions.url
        // VARCHAR(2048)), so an oversized paste clamps instead of round-tripping
        // through the form and the POST body unbounded.
        $oversized = 'https://new.test/hook' . str_repeat('a', 2100);
        $transport = (new FakeTransport())
            ->json(200, $this->envelope([], 0))
            ->json(200, ['message' => 'Webhook created'])
            ->json(200, $this->envelope([], 0));
        $screen = $this->loaded($transport);

        [$adding] = $screen->update(new KeyMsg(KeyType::Char, 'n'));
        $onEvents = $this->typeInto($adding, $oversized)->update(new KeyMsg(KeyType::Enter))[0];
        [$busy, $cmd] = $onEvents->update(new KeyMsg(KeyType::Enter));
        self::assertTrue($busy->isBusy(), 'the clamped url still submits');

        $this->runCmd($cmd);
        self::assertSame('POST', $transport->requestAt(1)['method']);
        $body = json_decode($transport->requestAt(1)['body'], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(mb_substr($oversized, 0, 2048), $body['url'], 'the buffer clamps at the declared bound');
    }
}
