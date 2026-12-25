<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Api\Admin;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\ApiError;
use Phlix\Console\Api\Dto\Admin\ServerSettings;
use Phlix\Console\Api\Dto\Coerce;
use React\Promise\PromiseInterface;

/**
 *
 * Typed client for the admin server-settings rails (settings read + per-key
 * PUT), split out of {@see AdminClient} (S-admin-21 part 2). Byte-identical
 * bodies. The maintenance keys stay unbound (web-portal surface, see
 * {@see AdminClient}).
 */
final class AdminServerSettingsClient
{
    use AdminRailHelpers;

    /** The base path the server-settings endpoints hang off. */
    private const SETTINGS = '/api/v1/admin/settings';

    public function __construct(
        private readonly ApiClient $api,
    ) {
    }

    // ---- server settings -----------------------------------------------

    /**
     * Fetch the full server-settings set. {@see
     * \Phlix\Server\Http\Controllers\Admin\AdminSettingsController} envelops the
     * reply as `{success, data: {settings, overridden, types, meta, secretStatus}}`; {@see
     * \Phlix\Console\Api\ApiClient::decode()} strips that envelope, so the
     * `{settings, overridden, types, meta, secretStatus}` maps arrive as `$body`
     * itself. A payload without those keys yields an empty set. {@see
     * \Phlix\Console\Api\Dto\Admin\ServerSettings::fromArray()} consumes the
     * authoritative `secretStatus` map (review console-admin-003).
     *
     * @return PromiseInterface<ServerSettings>
     */
    public function serverSettings(): PromiseInterface
    {
        return $this->api->send('GET', self::SETTINGS)
            ->then(static fn (array $body): ServerSettings => ServerSettings::fromArray(Coerce::map($body)));  // C1.4: decode() returns unwrapped data
    }

    /**
     * Update one setting. The PUT body is `{settings:{$key:$value}}`; the value
     * is already coerced to its internal type by the caller (a real bool / int /
     * float / string / array). Resolves the server `message` (the PUT response
     * carries no `types`, so the screen refetches via GET). Rejects with the
     * server `error` on a 400 (validation / invalid payload) or 500 — the
     * {@see \Phlix\Console\Api\ApiError} carries it as the exception message.
     *
     * @param bool|int|float|string|array<array-key,mixed> $value
     * @return PromiseInterface<string>
     */
    public function updateServerSetting(string $key, bool|int|float|string|array $value): PromiseInterface
    {
        return $this->api->send('PUT', self::SETTINGS, [], ['settings' => [$key => $value]])
            ->then(static fn (array $body): string => Coerce::str($body['message'] ?? ''));
    }
}
