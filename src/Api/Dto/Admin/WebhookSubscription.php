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
 * Mirrors the controller's real projected row `{id, url, events, is_active}`
 * (plus created_at/updated_at, which no console surface renders, so the DTO
 * defines no fields for them). `active` is the wire `is_active` boolean —
 * there is NO `enabled` key on the server, and an absent `is_active` coerces
 * to false (fail-closed display, never a phantom Yes). Secrets are write-only
 * — the server never returns one on GET — but this DTO enforces the same
 * posture independently: any non-empty `secret` reaching it is replaced by the
 * `********` display placeholder at parse, so the terminal can never paint a
 * real secret even on a future API change or a bypassed rail mask. A
 * present-but-empty or absent secret coerces to null (nothing to show).
 * Strings pass the {@see Coerce} terminal-sanitize boundary. Immutable.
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
        public bool $active,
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
            active: Coerce::bool($data['is_active'] ?? false),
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
