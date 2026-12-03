<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Api\Dto\Admin;

use Phlix\Console\Api\Dto\Coerce;

/**
 * One webhook subscription from `GET /api/v1/admin/webhooks/subscriptions`.
 *
 * Mirrors an {@see \Phlix\Server\Http\Controllers\Admin\AdminWebhooksController}
 * row `{id, url, events, secret}`. Secrets are write-only — the server never
 * returns one on GET — but this DTO enforces the same posture independently:
 * any non-empty `secret` reaching it is replaced by the `********` display
 * placeholder at parse, so the terminal can never paint a real secret even on
 * a future API change or a bypassed rail mask. A present-but-empty or absent
 * secret coerces to null (nothing to show). Strings pass the {@see Coerce}
 * terminal-sanitize boundary. Immutable.
 */
final readonly class WebhookSubscription
{
    /** The fixed display stand-in for a write-only secret. */
    public const MASKED_SECRET = '********';

    /**
     * @param list<string> $events
     */
    public function __construct(
        public string $id,
        public string $url,
        public array $events,
        public ?string $secret,
    ) {
    }

    /**
     * @param array<array-key,mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $secret = Coerce::nstr($data['secret'] ?? null);

        return new self(
            id: Coerce::str($data['id'] ?? ''),
            url: Coerce::str($data['url'] ?? ''),
            events: Coerce::stringList($data['events'] ?? null),
            secret: $secret === null ? null : self::MASKED_SECRET,
        );
    }

    /**
     * Decode the webhooks closure body's `subscriptions` list.
     *
     * @return list<self>
     */
    public static function listFromArray(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        $out = [];
        foreach ($value as $row) {
            if (is_array($row)) {
                $out[] = self::fromArray($row);
            }
        }

        return $out;
    }
}
