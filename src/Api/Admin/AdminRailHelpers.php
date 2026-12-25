<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Api\Admin;

use Phlix\Console\Api\ApiError;
use Phlix\Console\Api\AuthError;
use Phlix\Console\Api\Dto\Admin\ServerSetting;
use Phlix\Console\Api\Dto\Coerce;
use SugarCraft\Core\Util\Sanitize;

/**
 * Shared primitives for the admin rail clients split out of
 * {@see AdminClient} (S-admin-21): the write-only-secret mask,
 * {@see AdminWebhooksClient} and {@see AdminAuthProvidersClient} share
 * one copy now), the mapList row mapper for the ARRAY-shaped rails (the
 * stats/file/plugin-update sites whose rows are plain coerced arrays, not
 * DTOs — a wire list that maps onto a DTO converts via that DTO's
 * listFromArray instead, per the api-dto-coercion law, S-cadmin-029), the
 * messageOr curated-fallback
 * seam (R-011), and the reThrowFriendly error normalizer. Members are
 * private — each using class gets its own copy; the bodies are
 * byte-identical to the pre-split AdminClient originals. The one public
 * surface is the operator-URL belt ({@see self::INSECURE_URL_WARNING} and
 * {@see self::isSecureOperatorUrl()}, S-cadmin-011): screens reach it
 * through the client classes that use this trait, so the scheme policy and
 * the refusal warning have exactly one home. The mask GLYPH is not defined
 * here: it rides on {@see ServerSetting::MASK}, the one secret display mask
 * repo-wide (S-cadmin-007), so the rails and the editor screens can never
 * drift apart on what a hidden secret looks like.
 */
trait AdminRailHelpers
{
    /**
     * Explicit warning carried by the local refusal of an operator-typed URL
     * that fails the https-only scheme policy (plugin install, catalog add —
     * the two sites whose SERVER policy is https-only). The rails that
     * refuse https-only do it HERE — before any request leaves the client —
     * while the server stays the authority for everything that is actually
     * sent. Rails whose server policy is transport-only (hub pair, catalog
     * remove, webhooks) refuse a non-web scheme with
     * {@see self::INVALID_URL_WARNING} and let http:// through, warned. One
     * home for the text and the policy (S-cadmin-011); the plugins rail's
     * former private copy now rides on this trait.
     */
    public const INSECURE_URL_WARNING = 'This URL must be an https:// address; refused locally, no request was sent.';

    /**
     * Warning for an operator-typed URL that IS sendable but plaintext: the
     * webhook rail accepts http:// endpoints (the server delivers them
     * as-is), so the belt warns and sends rather than refusing — the same
     * surface, the honest verdict for this site's scheme policy
     * (S-cadmin-011).
     */
    public const PLAINTEXT_URL_WARNING = '⚠ This http:// endpoint is delivered unencrypted;'
        . ' prefer an https:// address.';

    /**
     * Warning for an operator-typed URL whose scheme is not a web transport at
     * all (neither http:// nor https://) — it can never succeed, so the rails
     * that accept cleartext (webhooks, hub pairing, catalog remove) refuse it
     * locally with this sentence instead of the https-only one (S-cadmin-011).
     */
    public const INVALID_URL_WARNING = 'This URL must be an http:// or https:// address;'
        . ' refused locally, no request was sent.';

    /**
     * The shared URL-input validator: trim, then parse the scheme at this
     * boundary. True only for https:// — the policy of the rails whose
     * server refuses plaintext (install, catalog add). The rails whose
     * server accepts http:// (hub pair, catalog remove, webhooks) take the
     * transport arm below instead, so the belt never refuses what the
     * server would have accepted.
     */
    public static function isSecureOperatorUrl(string $url): bool
    {
        return preg_match('#^https://#i', trim($url)) === 1;
    }

    /**
     * The transport-scheme arm of the shared validator: true for http:// or
     * https:// (trimmed). The webhooks, hub-pair and catalog-remove rails'
     * policy is transport-only — the server accepts cleartext there, so
     * plaintext is warned about, not refused — and this is how those sites
     * tell "sendable but insecure" from "not a web URL at all".
     */
    public static function isTransportOperatorUrl(string $url): bool
    {
        return preg_match('#^https?://#i', trim($url)) === 1;
    }

    /**
     * The single display-mask primitive: replace every present, non-empty
     * value under $keys in a row with the {@see ServerSetting::MASK}
     * placeholder — the one mask constant repo-wide (S-cadmin-007). Webhook
     * `secret`, OIDC/GitHub `client_secret` and LDAP `bind_pw` all ran
     * byte-identical guards apart from the key name — one mask, keyed by the
     * field, replaces the four helpers (S-admin-22). The server never returns
     * real secrets on GET, but this keeps the intent explicit at the client
     * boundary for any future API change.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function maskKey(array $row, string ...$keys): array
    {
        foreach ($keys as $key) {
            if (array_key_exists($key, $row) && $row[$key] !== null && $row[$key] !== '') {
                $row[$key] = ServerSetting::MASK;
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
