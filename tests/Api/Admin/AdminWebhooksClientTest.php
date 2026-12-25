<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Api\Admin;

use PHPUnit\Framework\TestCase;
use Phlix\Console\Api\Admin\AdminWebhooksClient;
use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\ApiError;
use Phlix\Console\Api\Dto\Admin\ServerSetting;
use Phlix\Console\Api\Dto\Admin\WebhookSubscription;
use Phlix\Console\Config\TokenBundle;
use Phlix\Console\Tests\Api\FakeTransport;
use React\EventLoop\Loop;
use React\Promise\PromiseInterface;

final class AdminWebhooksClientTest extends TestCase
{
    private const BASE = 'https://srv.example';

    /** Wrap a `data` payload in the server's `{success, data, count}` envelope. */
    private function envelope(mixed $data): array
    {
        return ['success' => true, 'data' => $data, 'count' => is_array($data) ? count($data) : 1];
    }

    private function clientWith(FakeTransport $transport): AdminWebhooksClient
    {
        $api = new ApiClient(self::BASE, $transport);
        $api->setToken(new TokenBundle('access-1', 'refresh-1', 'Bearer', time() + 3600));

        return new AdminWebhooksClient($api);
    }

    /**
     * A client whose token has NO refresh half: retryOnAuthError() skips the
     * refresh dance and re-surfaces the 401 as an AuthError immediately, so
     * the propagation legs below exercise the real single-request path.
     */
    private function sessionExpiredClientWith(FakeTransport $transport): AdminWebhooksClient
    {
        $api = new ApiClient(self::BASE, $transport);
        $api->setToken(new TokenBundle('access-1', '', 'Bearer', time() + 3600));

        return new AdminWebhooksClient($api);
    }

    public function testWebhooksResolvesFromTheControllersVerbatimEnvelope(): void
    {
        // phlix-server AdminWebhooksController::listSubscriptions (:85-92):
        // {success:true,data:{subscriptions:[...],total:N}} — after the central
        // strip the closure body IS {subscriptions,total}. The wire row is
        // {id,url,events,is_active,created_at,updated_at} — there is no
        // 'enabled' key, and the DTO resolves `is_active` into ->active.
        $transport = (new FakeTransport())->json(200, [
            'success' => true,
            'data' => [
                'subscriptions' => [
                    [
                        'id' => 'w-1', 'url' => 'https://hook.example/ep',
                        'events' => ['item.added'], 'secret' => 'plain-secret',
                        'is_active' => true,
                    ],
                ],
                'total' => 1,
            ],
        ]);

        $rows = $this->await($this->clientWith($transport)->webhooks());

        self::assertCount(1, $rows, 'the stripped subscriptions list must arrive');
        self::assertContainsOnlyInstancesOf(WebhookSubscription::class, $rows);
        self::assertSame('https://hook.example/ep', $rows[0]->url);
        self::assertSame(ServerSetting::MASK, $rows[0]->secret, 'masking still applies on the fixed path');
        self::assertTrue($rows[0]->active, 'the wire is_active flag resolves at the DTO boundary');
        self::assertStringContainsString('/api/v1/admin/webhooks/subscriptions', $transport->requestAt(0)['url']);
    }

    public function testWebhooksRailMasksPassThroughSecretsAndDropsNonArrayRows(): void
    {
        // The mask belt runs BEFORE the DTO: a raw secret value never reaches
        // a parsed row, and hostile non-array entries are dropped whole.
        $transport = (new FakeTransport())->json(200, [
            'success' => true,
            'data' => [
                'subscriptions' => [
                    'garbage',
                    ['id' => 'w-2', 'url' => "https://hook.example/\e[31mred", 'events' => [], 'secret' => 'live-value'],
                ],
                'total' => 1,
            ],
        ]);

        $rows = $this->await($this->clientWith($transport)->webhooks());

        self::assertCount(1, $rows, 'non-array rows are dropped');
        self::assertSame(ServerSetting::MASK, $rows[0]->secret, 'a present secret arrives masked, never raw');
        self::assertStringNotContainsString('live-value', $rows[0]->secret);
        self::assertStringNotContainsString("\e[", $rows[0]->url, 'terminal bytes are neutralised at the DTO boundary');
        self::assertFalse($rows[0]->active, 'an absent is_active fails closed to false');
    }

    public function testWebhooksToleratesAMissingSubscriptionsKey(): void
    {
        $transport = (new FakeTransport())->json(200, ['success' => true, 'data' => ['total' => 0]]);

        self::assertSame([], $this->await($this->clientWith($transport)->webhooks()));
    }

    /**
     * [S-admin-21 part 2] the R-011 success-prose seam law (server prose rides
     * first even when it words the event differently; the curated sentence
     * appears only on silence — an empty message is silence, not prose) was
     * pinned here over the AdminClient disconnectTrakt rail, which the split
     * disposition deleted as an unwired survivor. createWebhook's messageOr
     * curation now carries the same law.
     */
    public function testSuccessProsePrefersTheServerMessageAndCuratesOnlyOnSilence(): void
    {
        $spoken = $this->await($this->clientWith(
            (new FakeTransport())->json(201, ['message' => 'Webhook registered for media changes']),
        )->createWebhook('https://hook.example', ['media.added']));
        self::assertSame('Webhook registered for media changes', $spoken);

        $silent = $this->await($this->clientWith(
            (new FakeTransport())->json(201, ['success' => true]),
        )->createWebhook('https://hook.example', ['media.added']));
        self::assertSame('Webhook created', $silent);

        $blank = $this->await($this->clientWith(
            (new FakeTransport())->json(201, ['message' => '']),
        )->createWebhook('https://hook.example', ['media.added']));
        self::assertSame('Webhook created', $blank, 'an empty message is silence, not prose');
    }

    public function testCreateWebhookPostsUrlAndEventsAndPrefersServerProse(): void
    {
        $transport = (new FakeTransport())->json(200, ['message' => 'Subscription created for media.added']);

        $message = $this->await($this->clientWith($transport)->createWebhook('https://hook.example', ['media.added']));

        self::assertSame('Subscription created for media.added', $message, 'server prose rides first (R-011 law)');
        self::assertSame('POST', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/admin/webhooks/subscriptions', $transport->requestAt(0)['url']);
        self::assertSame(
            ['url' => 'https://hook.example', 'events' => ['media.added']],
            json_decode($transport->requestAt(0)['body'], true),
        );
    }

    public function testCreateWebhookCuratesTheAcknowledgementOnSilence(): void
    {
        $transport = (new FakeTransport())->json(200, ['success' => true]);

        self::assertSame('Webhook created', $this->await($this->clientWith($transport)->createWebhook('https://hook.example', [])));
    }

    public function testCreateWebhookSurfacesTheValidationErrorOnA422(): void
    {
        $transport = (new FakeTransport())->json(422, ['error' => 'The webhook url must be https.']);

        $error = $this->awaitError($this->clientWith($transport)->createWebhook('http://hook.example', []));

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame('The webhook url must be https.', $error->getMessage());
        self::assertSame(422, $error->statusCode);
    }

    public function testDeleteWebhookResolvesNullOnTheNoContentAck(): void
    {
        $transport = (new FakeTransport())->json(204, []);

        self::assertNull($this->await($this->clientWith($transport)->deleteWebhook('wh-1')));
        self::assertSame('DELETE', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/admin/webhooks/subscriptions/wh-1', $transport->requestAt(0)['url']);
    }

    public function testDeleteWebhookSurfacesTheServerErrorOnA404(): void
    {
        $transport = (new FakeTransport())->json(404, ['error' => 'Subscription not found']);

        $error = $this->awaitError($this->clientWith($transport)->deleteWebhook('wh-1'));

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame('Subscription not found', $error->getMessage());
    }

    public function testDeleteWebhookPropagatesAnAuthErrorUntouched(): void
    {
        $transport = (new FakeTransport())->json(401, ['error' => 'Unauthorized']);

        $error = $this->awaitError($this->sessionExpiredClientWith($transport)->deleteWebhook('wh-1'));

        self::assertInstanceOf(\Phlix\Console\Api\AuthError::class, $error);
    }

    // ---- helpers -------------------------------------------------------

    private function await(PromiseInterface $promise, float $timeout = 2.0): mixed
    {
        $state = ['done' => false, 'value' => null, 'error' => null];
        $promise->then(
            function ($value) use (&$state): void {
                $state['value'] = $value;
                $state['done'] = true;
                Loop::stop();
            },
            function ($error) use (&$state): void {
                $state['error'] = $error;
                $state['done'] = true;
                Loop::stop();
            },
        );

        if (!$state['done']) {
            $timer = Loop::addTimer($timeout, static fn () => Loop::stop());
            Loop::run();
            Loop::cancelTimer($timer);
        }

        if ($state['error'] !== null) {
            throw $state['error'];
        }

        return $state['value'];
    }

    private function awaitError(PromiseInterface $promise): \Throwable
    {
        try {
            $this->await($promise);
        } catch (\Throwable $e) {
            return $e;
        }

        self::fail('expected the promise to reject');
    }
}
