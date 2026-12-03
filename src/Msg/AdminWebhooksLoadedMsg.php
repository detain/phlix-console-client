<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Msg;

use Phlix\Console\Api\Dto\Admin\WebhookSubscription;
use SugarCraft\Core\Msg;

/**
 * The admin webhooks data arrived — the AdminWebhooksScreen renders the list.
 *
 * Rows arrive parsed: each is a {@see WebhookSubscription} (terminal-sanitize
 * law applied, `secret` masked, wire `is_active` resolved) at the rail.
 *
 * @param list<WebhookSubscription> $webhooks
 */
final readonly class AdminWebhooksLoadedMsg implements Msg
{
    /**
     * @param list<WebhookSubscription> $webhooks
     */
    public function __construct(
        public array $webhooks,
    ) {
    }
}
