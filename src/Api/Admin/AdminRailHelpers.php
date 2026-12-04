<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Api\Admin;

use Phlix\Console\Api\ApiError;
use Phlix\Console\Api\AuthError;
use Phlix\Console\Api\Dto\Coerce;
use SugarCraft\Core\Util\Sanitize;

/**
 * Shared primitives for the admin rail clients split out of
 * {@see AdminClient} (S-admin-21): the write-only-secret mask,
 * {@see AdminWebhooksClient} and {@see AdminAuthProvidersClient} share
 * one copy now), the mapList row mapper, the messageOr curated-fallback
 * seam (R-011), and the reThrowFriendly error normalizer. Members are
 * private — each using class gets its own private copy; the bodies are
 * byte-identical to the pre-split AdminClient originals.
 */
trait AdminRailHelpers
{
    /** The fixed display stand-in for a write-only secret. */
    private const SECRET_MASK = '********';

    /**
     * The single display-mask primitive: replace every present, non-empty
     * value under $keys in a row with the {@see self::SECRET_MASK}
     * placeholder. Webhook `secret`, OIDC/GitHub `client_secret` and LDAP
     * `bind_pw` all ran byte-identical guards apart from the key name — one
     * mask, keyed by the field, replaces the four helpers (S-admin-22). The
     * server never returns real secrets on GET, but this keeps the intent
     * explicit at the client boundary for any future API change.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function maskKey(array $row, string ...$keys): array
    {
        foreach ($keys as $key) {
            if (array_key_exists($key, $row) && $row[$key] !== null && $row[$key] !== '') {
                $row[$key] = self::SECRET_MASK;
            }
        }

        return $row;
    }

    /**
     * R-011 transport seam ([review phlix-console-admin-034]): server wire prose
     * rides FIRST — a non-empty `message` in the response is passed through as the
     * user-visible status. The curated `$curated` sentence is the EMPTY-MESSAGE
     * fallback only, never a replacement for what the server chose to say. Full
     * structured status+data arrives with the S-admin-21 sub-client split; until
     * then every success-prose site in this class that carries a curated fallback
     * sentence resolves through here.
     *
     * @param array<string, mixed> $resp
     */
    private static function messageOr(array $resp, string $curated): string
    {
        return Coerce::nstr($resp['message'] ?? null) ?? $curated;
    }

    /**
     * admin controllers that wrap failures in an `error()` helper emit
     * `{success:false, message:…}` with NO `error` key (DLNA, Remote Access,
     * Live TV), but {@see ApiClient::decode()} only reads `error`, so without this
     * the failure degrades to the generic "Request failed (HTTP …)". This prefers
     * `body['message']`, then `body['error']`, re-throwing a new {@see ApiError}
     * whose message is the friendly text. An {@see AuthError} (401) is let through
     * UNTOUCHED so the screen can route to a session expiry rather than a toast.
     */
    private static function reThrowFriendly(\Throwable $e): never
    {
        if ($e instanceof ApiError && !$e instanceof AuthError) {
            $message = $e->body['message'] ?? $e->body['error'] ?? null;
            if (is_string($message) && $message !== '') {
                throw new ApiError(Sanitize::untrustedForDisplay($message), $e->statusCode, $e->body, $e);
            }
        }

        throw $e;
    }

    /**
     * Map every array row of a loosely-typed list payload through $factory,
     * skipping any non-array entry. Returns a re-indexed `list<T>`.
     *
     * @template T
     * @param mixed                               $rows
     * @param \Closure(array<array-key,mixed>): T $factory
     * @return list<T>
     */
    private static function mapList(mixed $rows, \Closure $factory): array
    {
        if (!is_array($rows)) {
            return [];
        }

        $out = [];
        foreach ($rows as $row) {
            if (is_array($row)) {
                $out[] = $factory($row);
            }
        }

        return $out;
    }
}
