<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Screen;

use Phlix\Console\Api\Admin\AdminClient;
use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\Dto\Admin\WebhookSubscription;
use Phlix\Console\Config\TokenBundle;
use Phlix\Console\Msg\AdminWebhooksFailedMsg;
use Phlix\Console\Msg\AdminWebhooksLoadedMsg;
use Phlix\Console\Msg\SessionExpiredMsg;
use Phlix\Console\Screen\AdminWebhooksScreen;
use Phlix\Console\Tests\Api\FakeTransport;
use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use React\Promise\PromiseInterface;
use ReflectionMethod;
use SugarCraft\Core\AsyncCmd;
use SugarCraft\Core\BatchMsg;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;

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

        return new AdminWebhooksScreen(new AdminClient($api), cols: 120, rows: 40);
    }

    /** A screen whose token has NO refresh token, so a 401 is not retried. */
    private function screenWithNoRefresh(FakeTransport $transport): AdminWebhooksScreen
    {
        $api = new ApiClient('https://srv', $transport);
        $api->setToken(new TokenBundle('access-1', '', 'Bearer', time() + 3600));

        return new AdminWebhooksScreen(new AdminClient($api), cols: 120, rows: 40);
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
            $msg = $this->await($result->promise);

            return $msg instanceof Msg ? $msg : null;
        }

        return $result instanceof Msg ? $result : null;
    }

    private function await(PromiseInterface $promise, float $timeout = 2.0): mixed
    {
        $state = ['done' => false, 'value' => null];
        $promise->then(function ($value) use (&$state): void {
            $state['value'] = $value;
            $state['done'] = true;
            Loop::stop();
        });

        if (!$state['done']) {
            $timer = Loop::addTimer($timeout, static fn () => Loop::stop());
            Loop::run();
            Loop::cancelTimer($timer);
        }

        return $state['value'];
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
        self::assertStringNotContainsString(WebhookSubscription::MASKED_SECRET, $view, 'the screen renders no secret column at all — masked or not');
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
}
