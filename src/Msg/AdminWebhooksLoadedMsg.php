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
 * `$seq` is the fetch attempt token [phlix-console-admin-023]: every dispatch
 * that owns the mutating flag retires the previous token, and an arrival
 * tagged with a superseded one is dropped instead of clearing the flag a live
 * mutation set.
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
        public int $seq = 0,
    ) {
    }
}
