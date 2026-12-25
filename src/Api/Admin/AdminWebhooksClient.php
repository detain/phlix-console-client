<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Api\Admin;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\Dto\Coerce;
use Phlix\Console\Api\Dto\Admin\WebhookSubscription;
use Phlix\Console\I18n\Lang;
use React\Promise\PromiseInterface;

/**
  * Typed client for the admin webhook subscription rails, split out of
 * {@see AdminClient} (S-admin-21). Byte-identical bodies; the write-only-secret
 * mask lives in {@see AdminRailHelpers} now.
 */
final class AdminWebhooksClient
{
    use AdminRailHelpers;

    public function __construct(
        private readonly ApiClient $api,
    ) {
    }

    /** The base path every webhooks endpoint hangs off. */
    private const WEBHOOKS = '/api/v1/admin/webhooks';

    /**
     * List all webhook subscriptions. The controller answers with the enveloped
     * `{success: true, data: {subscriptions: [...], total: N}}` shape; {@see
     * \Phlix\Console\Api\ApiClient::decode()} strips it, so the closure receives
     * `{subscriptions, total}` as `$body` and the list is read from
     * `$body['subscriptions']`. Each row arrives as a parsed
     * {@see WebhookSubscription}: the rail masks any `secret` value to
     * {@see ServerSetting::MASK}, the one secret display mask repo-wide
     * (S-cadmin-007; secrets are write-only and the server never returns one —
     * the belt exists for bypassed shapes), and the DTO's {@see Coerce}
     * boundary neutralises terminal control bytes in every string. A
     * non-list yields an empty list.
     *
     * @return PromiseInterface<list<WebhookSubscription>>
     */
    public function webhooks(): PromiseInterface
    {
        return $this->api->send('GET', self::WEBHOOKS . '/subscriptions')
            ->then(static fn (array $body): array => WebhookSubscription::listFromArray(
                self::mapList(
                    $body['subscriptions'] ?? null,
                    static fn (array $row): array => self::maskKey($row, 'secret'),
                ),
            ));
    }

    /**
     * Create a new webhook subscription. The POST body is `{url, events}`; the
     * URL is trimmed at this boundary (the shared validator's trim arm,
     * S-cadmin-011 — the scheme policy for webhooks is http(s) and is warned
     * about at the screen, where a refusal would fight the server's accepted
     * cleartext delivery). On 201 the server resolves the call. Rejects with
     * the server `error` on a 400 (validation) — the
     * {@see \Phlix\Console\Api\ApiError} carries it as the exception message.
     *
     * @param string        $url    The webhook endpoint URL
     * @param list<string>  $events The event types to subscribe to
     * @return PromiseInterface<string>
     */
    public function createWebhook(string $url, array $events): PromiseInterface
    {
        return $this->api->send('POST', self::WEBHOOKS . '/subscriptions', [], [
            'url' => trim($url),
            'events' => $events,
        ])->then(static fn (array $resp): string => self::messageOr($resp, Lang::t('admin.webhooks.created')));
    }

    /**
     * Delete a webhook subscription. The server returns 204 No Content, so
     * this resolves null; rejects with the server `error` on 404.
     *
     * @return PromiseInterface<null>
     */
    public function deleteWebhook(string $id): PromiseInterface
    {
        return $this->api->send('DELETE', self::WEBHOOKS . '/subscriptions/' . rawurlencode($id))
            ->then(static fn (): null => null);
    }

    /** The fixed display stand-in for a write-only secret. */
}
