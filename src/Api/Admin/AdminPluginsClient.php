<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Api\Admin;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\ApiError;
use Phlix\Console\Api\Dto\Admin\Plugin;
use Phlix\Console\Api\Dto\Admin\PluginCatalogResult;
use Phlix\Console\Api\Dto\Admin\PluginDetail;
use Phlix\Console\Api\Dto\Coerce;
use React\Promise\PromiseInterface;

use function React\Promise\reject;

/**
 *
 * Typed client for the admin plugin rails (list / install / enable /
 * disable / uninstall, detail + settings, catalog sources / channel /
 * auto-update, and the update apply batch), split out of {@see AdminClient}
 * (S-admin-21 part 2). The https-only source gate travels with the rails
 * that enforce it. Byte-identical bodies.
 */
final class AdminPluginsClient
{
    use AdminRailHelpers;

    /** The base path every plugin-management endpoint hangs off. */
    private const PLUGINS = '/api/v1/admin/plugins';

    public function __construct(
        private readonly ApiClient $api,
    ) {
    }

    // ---- plugins -------------------------------------------------------

    /**
     * List the installed plugins. Like the user endpoints (and UNLIKE the
     * dashboard), {@see \Phlix\Server\Http\Controllers\PluginAdminController}
     * returns its payload at the TOP LEVEL with NO `{success, data}` envelope, so
     * the list is read straight from `$body['plugins']`. A non-list payload yields
     * an empty list.
     *
     * @return PromiseInterface<list<Plugin>>
     */
    public function plugins(): PromiseInterface
    {
        return $this->api->send('GET', self::PLUGINS)->then(static function (array $body): array {
            return self::mapList(
                $body['plugins'] ?? null,
                static fn (array $row): Plugin => Plugin::fromArray($row),
            );
        });
    }

    /**
     * Install a plugin from a URL. The body is `{url}`; on 201 the server returns
     * `{plugin: ManifestJson}` (the freshly-installed plugin). A URL that is not
     * https:// is refused LOCALLY with {@see self::INSECURE_URL_WARNING} before
     * any request is sent; everything that is sent still rejects with the
     * server `error` on 400 (missing / non-HTTPS URL) or 422 (install / signature
     * failure) — the {@see \Phlix\Console\Api\ApiError} carries it as the exception
     * message.
     *
     * @return PromiseInterface<Plugin>
     */
    public function installPlugin(string $url): PromiseInterface
    {
        $url = trim($url);
        if (!self::isSecureSourceUrl($url)) {
            return reject(new ApiError(self::INSECURE_URL_WARNING));
        }

        return $this->api->send('POST', self::PLUGINS . '/install', [], ['url' => $url])
            ->then(static fn (array $body): Plugin => self::plugin($body));
    }

    /**
     * Enable a previously-installed plugin. Resolves the refreshed
     * {@see Plugin} (the server returns `{plugin: {name, enabled: true}}`); rejects
     * with the server `error` on 404 / 422.
     *
     * @return PromiseInterface<Plugin>
     */
    public function enablePlugin(string $name): PromiseInterface
    {
        return $this->api->send('POST', self::PLUGINS . '/' . rawurlencode($name) . '/enable')
            ->then(static fn (array $body): Plugin => self::plugin($body));
    }

    /**
     * Disable a currently-enabled plugin. Resolves the refreshed {@see Plugin}
     * (the server returns `{plugin: {name, enabled: false}}`); rejects with the
     * server `error` on 404.
     *
     * @return PromiseInterface<Plugin>
     */
    public function disablePlugin(string $name): PromiseInterface
    {
        return $this->api->send('POST', self::PLUGINS . '/' . rawurlencode($name) . '/disable')
            ->then(static fn (array $body): Plugin => self::plugin($body));
    }

    /**
     * Uninstall a plugin entirely (removes files + DB row). The server returns
     * `204 No Content`, so this resolves null; rejects with the server `error` on
     * 404.
     *
     * @return PromiseInterface<null>
     */
    public function uninstallPlugin(string $name): PromiseInterface
    {
        return $this->api->send('DELETE', self::PLUGINS . '/' . rawurlencode($name))
            ->then(static fn (): null => null);
    }

    /**
     * Fetch one plugin's full detail (`GET .../plugins/{name}`). Like the plugin
     * LIST (and UNLIKE the dashboard), {@see \Phlix\Server\Http\Controllers\PluginAdminController}
     * is unenveloped (admin envelopes are per-controller), so the detail is read
     * straight from `$body['plugin']` — NOT `$body['data']['plugin']`; a
     * `{data:{plugin}}` wrapper therefore yields the tolerant empty default. The
     * name is rawurlencoded into the path. Rejects with the server `error` on 404.
     *
     * @return PromiseInterface<PluginDetail>
     */
    public function pluginDetail(string $name): PromiseInterface
    {
        return $this->api->send('GET', self::PLUGINS . '/' . rawurlencode($name))
            ->then(static fn (array $body): PluginDetail => self::pluginDetailOf($body));
    }

    /**
     * Update one plugin setting. The PUT body is `{settings:{$key:$value}}`; the
     * value is already coerced to its field type by the caller (a real bool / int /
     * float / string / array — and for a secret, only ever a non-blank value, since
     * a blank secret edit is a caller-side no-op). Resolves the REFRESHED
     * {@see PluginDetail} the server returns under `$body['plugin']` (so the screen
     * swaps the whole detail in). Rejects with the server `error` on a 400
     * (`plugin.settings.invalid` — unknown key / wrong type) or 404 — the
     * {@see \Phlix\Console\Api\ApiError} carries it as the exception message.
     *
     * @param bool|int|float|string|array<array-key,mixed> $value
     * @return PromiseInterface<PluginDetail>
     */
    public function updatePluginSetting(string $name, string $key, bool|int|float|string|array $value): PromiseInterface
    {
        return $this->api->send('PUT', self::PLUGINS . '/' . rawurlencode($name) . '/settings', [], ['settings' => [$key => $value]])
            ->then(static fn (array $body): PluginDetail => self::pluginDetailOf($body));
    }

    /**
     * Map a `{plugin: {...}}` detail response to a {@see PluginDetail}; a missing/
     * non-array `plugin` key (e.g. a wrong `{data:{plugin}}` wrapper) yields a
     * tolerant empty detail so the mapping never breaks.
     *
     * @param array<string,mixed> $body
     */
    private static function pluginDetailOf(array $body): PluginDetail
    {
        $plugin = $body['plugin'] ?? null;

        return PluginDetail::fromArray(is_array($plugin) ? $plugin : []);
    }

    /**
     * Map a `{plugin: {...}}` action response to a {@see Plugin}; a missing/
     * non-array `plugin` key yields a tolerant empty plugin (so a thin
     * enable/disable shape never breaks the mapping).
     *
     * @param array<string,mixed> $body
     */
    private static function plugin(array $body): Plugin
    {
        $plugin = $body['plugin'] ?? null;

        return Plugin::fromArray(is_array($plugin) ? $plugin : []);
    }

    // ---- plugin catalog ------------------------------------------------

    /**
     * Fetch the plugin catalog (browse + install-from-catalog + manage sources).
     * Like the plugin LIST (and UNLIKE the dashboard), the
     * {@see \Phlix\Server\Http\Controllers\PluginCatalogController} is unenveloped
     * (admin envelopes are per-controller), so the WHOLE body is read TOP-LEVEL into
     * {@see PluginCatalogResult::fromArray} — NOT `$body['data']`. A `{data:{...}}`
     * wrapper therefore yields the tolerant empty/default result. Rejects with the
     * server `error` on a non-2xx.
     *
     * @return PromiseInterface<PluginCatalogResult>
     */
    public function pluginCatalog(): PromiseInterface
    {
        return $this->api->send('GET', self::PLUGINS . '/catalog')
            ->then(static fn (array $body): PluginCatalogResult => PluginCatalogResult::fromArray($body));
    }

    /**
     * Add a catalog source URL. The body is `{url}`; on success the server returns
     * the updated `{sources}` list, read TOP-LEVEL from `$body['sources']`. A URL
     * that is not https:// is refused LOCALLY with {@see self::INSECURE_URL_WARNING}
     * before any request is sent; everything that is sent still rejects with the
     * server `error` on a 400 (invalid / unreachable URL) — the
     * {@see \Phlix\Console\Api\ApiError} carries it as the exception message.
     *
     * @return PromiseInterface<list<string>>
     */
    public function addCatalogSource(string $url): PromiseInterface
    {
        $url = trim($url);
        if (!self::isSecureSourceUrl($url)) {
            return reject(new ApiError(self::INSECURE_URL_WARNING));
        }

        return $this->api->send('POST', self::PLUGINS . '/catalog/sources', [], ['url' => $url])
            ->then(static fn (array $body): array => Coerce::stringList($body['sources'] ?? null));
    }

    /**
     * Remove a catalog source URL. The body is `{url}`; on success the server
     * returns the updated `{sources}` list, read TOP-LEVEL from `$body['sources']`.
     * The URL is trimmed so whitespace cannot drift the DELETE away from the
     * server's stored value (console-admin-050), and the scheme belt is
     * TRANSPORT-ONLY, unlike add's https-only one: the server's catalog policy
     * (requireHttpUrl) accepts http:// sources, and sources added through the
     * SPA or API land in this very list — refusing an http:// row locally
     * would make it permanently unremovable from the console, a stranded-state
     * dead-end (S-cadmin-011 fix round). A scheme that is neither http:// nor
     * https:// could never succeed, so it is refused LOCALLY with
     * {@see self::INVALID_URL_WARNING}. What is sent still rejects with the
     * server `error` on a 400.
     *
     * @return PromiseInterface<list<string>>
     */
    public function removeCatalogSource(string $url): PromiseInterface
    {
        $url = trim($url);
        if (!self::isTransportOperatorUrl($url)) {
            return reject(new ApiError(self::INVALID_URL_WARNING));
        }

        return $this->api->send('DELETE', self::PLUGINS . '/catalog/sources', [], ['url' => $url])
            ->then(static fn (array $body): array => Coerce::stringList($body['sources'] ?? null));
    }

    /**
     * Fetch the catalog update channel. The GET returns `{channel: string}` read
     * TOP-LEVEL from the body. Rejects with the server `error` on non-2xx.
     *
     * @return PromiseInterface<string>
     */
    public function pluginCatalogChannel(): PromiseInterface
    {
        return $this->api->send('GET', self::PLUGINS . '/catalog/channel')
            ->then(static fn (array $body): string => Coerce::str($body['channel'] ?? ''));
    }

    /**
     * Set the catalog update channel. The PUT body is `{channel: string}`; on
     * success the server returns `{message}`. Rejects with the server `error` on
     * a 400 (invalid channel).
     *
     * @return PromiseInterface<string>
     */
    public function setPluginCatalogChannel(string $channel): PromiseInterface
    {
        return $this->api->send('PUT', self::PLUGINS . '/catalog/channel', [], ['channel' => $channel])
            ->then(static fn (array $body): string => Coerce::str($body['message'] ?? ''));
    }

    /**
     * Fetch the auto-update setting. The GET returns `{auto_update: bool}` read
     * TOP-LEVEL from the body. Rejects with the server `error` on non-2xx.
     *
     * @return PromiseInterface<bool>
     */
    public function pluginAutoUpdate(): PromiseInterface
    {
        return $this->api->send('GET', self::PLUGINS . '/auto-update')
            ->then(static fn (array $body): bool => Coerce::bool($body['auto_update'] ?? false));
    }

    /**
     * Set the auto-update setting. The PUT body is `{auto_update: bool}`; on
     * success the server returns `{message}`. Rejects with the server `error` on
     * a 400.
     *
     * @return PromiseInterface<string>
     */
    public function setPluginAutoUpdate(bool $enabled): PromiseInterface
    {
        return $this->api->send('PUT', self::PLUGINS . '/auto-update', [], ['auto_update' => $enabled])
            ->then(static fn (array $body): string => Coerce::str($body['message'] ?? ''));
    }

    /**
     * Check for available plugin updates. The GET returns `{updates: list<{name,
     * current_version, latest_version}>}` read TOP-LEVEL from the body. An empty
     * list means no updates are available. Rejects with the server `error` on
     * non-2xx.
     *
     * @return PromiseInterface<list<array{name:string,current_version:string,latest_version:string}>>
     */
    public function pluginUpdates(): PromiseInterface
    {
        return $this->api->send('GET', self::PLUGINS . '/updates')->then(
            static function (array $body): array {
                /** @var list<array{name:string,current_version:string,latest_version:string}> $updates */
                $updates = self::mapList(
                    $body['updates'] ?? null,
                    static fn (array $row): array => [
                        'name' => Coerce::str($row['name'] ?? ''),
                        'current_version' => Coerce::str($row['current_version'] ?? ''),
                        'latest_version' => Coerce::str($row['latest_version'] ?? ''),
                    ],
                );

                return $updates;
            },
        );
    }

    /**
     * Apply all available plugin updates. ⚠️ Plugin updates can destroy settings
     * (including OAuth tokens). The POST returns `{message}` on success.
     * Rejects with the server `error` on non-2xx.
     *
     * @return PromiseInterface<string>
     */
    public function applyPluginUpdates(): PromiseInterface
    {
        return $this->api->send('POST', self::PLUGINS . '/updates/apply')
            ->then(static fn (array $body): string => Coerce::str($body['message'] ?? ''));
    }
    /**
     * Is this plugin / catalog URL sendable? Delegates to the shared
     * operator-URL validator in {@see AdminRailHelpers} (S-cadmin-011) — the
     * trim + https:// scheme policy and its refusal warning now live there
     * once for the whole admin rail; this name stays as the plugins-rail
     * spelling used by the screens and tests.
     */
    public static function isSecureSourceUrl(string $url): bool
    {
        return self::isSecureOperatorUrl($url);
    }
}
