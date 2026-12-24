<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Api\Admin;

use PHPUnit\Framework\TestCase;
use Phlix\Console\Config\TokenBundle;
use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\Admin\AdminPluginsClient;
use Phlix\Console\Api\ApiError;
use Phlix\Console\Api\Dto\Admin\Plugin;
use Phlix\Console\Api\Dto\Admin\PluginCatalogResult;
use Phlix\Console\Api\Dto\Admin\PluginDetail;
use Phlix\Console\Tests\Api\FakeTransport;
use React\EventLoop\Loop;
use React\Promise\PromiseInterface;

final class AdminPluginsClientTest extends TestCase
{
    private const BASE = 'https://srv.example';

    /** Wrap a `data` payload in the server's `{success, data, count}` envelope. */
    private function envelope(mixed $data): array
    {
        return ['success' => true, 'data' => $data, 'count' => is_array($data) ? count($data) : 1];
    }

    private function clientWith(FakeTransport $transport): AdminPluginsClient
    {
        $api = new ApiClient(self::BASE, $transport);
        $api->setToken(new TokenBundle('access-1', 'refresh-1', 'Bearer', time() + 3600));

        return new AdminPluginsClient($api);
    }

    // ---- plugins -------------------------------------------------------

    public function testPluginsMapsTheTopLevelList(): void
    {
        // The real PluginAdminController returns the list at the TOP LEVEL, with
        // NO {success, data} envelope (envelopes are per-controller).
        $transport = (new FakeTransport())->json(200, [
            'plugins' => [
                ['name' => 'trakt', 'version' => '1.0', 'type' => 'scrobbler', 'enabled' => true, 'installed_at' => '2026-06-26T12:00:00-04:00', 'signed' => true],
                ['name' => 'lastfm', 'version' => '2.0', 'type' => 'scrobbler', 'enabled' => false, 'signed' => false],
            ],
        ]);

        $plugins = $this->await($this->clientWith($transport)->plugins());

        self::assertContainsOnlyInstancesOf(Plugin::class, $plugins);
        self::assertCount(2, $plugins);
        self::assertSame('trakt', $plugins[0]->name);
        self::assertTrue($plugins[0]->enabled);
        self::assertFalse($plugins[1]->enabled);
        self::assertStringContainsString('/api/v1/admin/plugins', $transport->requestAt(0)['url']);
    }

    public function testPluginsToleratesAMissingPluginsKey(): void
    {
        $transport = (new FakeTransport())->json(200, []);

        $plugins = $this->await($this->clientWith($transport)->plugins());

        self::assertSame([], $plugins);
    }

    public function testPluginsIgnoresAnEnvelopeDataKey(): void
    {
        // Guard against regressing to a dashboard-style `{success, data:{plugins}}`
        // read: PluginAdminController is top-level, so a `data` wrapper must NOT
        // be where the list is found.
        $transport = (new FakeTransport())->json(200, [
            'data' => ['plugins' => [['name' => 'ghost']]],
        ]);

        $plugins = $this->await($this->clientWith($transport)->plugins());

        self::assertSame([], $plugins, 'plugins are read top-level, not from data');
    }

    public function testPluginsSkipsNonArrayRows(): void
    {
        $transport = (new FakeTransport())->json(200, [
            'plugins' => [['name' => 'trakt'], 'nope', 7],
        ]);

        $plugins = $this->await($this->clientWith($transport)->plugins());

        self::assertCount(1, $plugins);
        self::assertSame('trakt', $plugins[0]->name);
    }

    public function testPluginsAttachesTheBearerToken(): void
    {
        $transport = (new FakeTransport())->json(200, ['plugins' => []]);

        $this->await($this->clientWith($transport)->plugins());

        self::assertSame('Bearer access-1', $transport->requestAt(0)['headers']['Authorization'] ?? null);
    }

    public function testEnablePluginPostsAndResolvesThePlugin(): void
    {
        $transport = (new FakeTransport())->json(200, ['plugin' => ['name' => 'trakt', 'enabled' => true]]);

        $plugin = $this->await($this->clientWith($transport)->enablePlugin('trakt'));

        self::assertInstanceOf(Plugin::class, $plugin);
        self::assertSame('trakt', $plugin->name);
        self::assertTrue($plugin->enabled);
        self::assertSame('POST', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/admin/plugins/trakt/enable', $transport->requestAt(0)['url']);
    }

    public function testDisablePluginResolvesTheDisabledPlugin(): void
    {
        $transport = (new FakeTransport())->json(200, ['plugin' => ['name' => 'trakt', 'enabled' => false]]);

        $plugin = $this->await($this->clientWith($transport)->disablePlugin('trakt'));

        self::assertFalse($plugin->enabled);
        self::assertStringContainsString('/api/v1/admin/plugins/trakt/disable', $transport->requestAt(0)['url']);
    }

    public function testDisablePluginToleratesAMissingPluginKey(): void
    {
        $transport = (new FakeTransport())->json(200, []);

        $plugin = $this->await($this->clientWith($transport)->disablePlugin('trakt'));

        self::assertInstanceOf(Plugin::class, $plugin);
        self::assertSame('', $plugin->name);
    }

    public function testInstallPluginPostsTheUrlAndResolvesThePlugin(): void
    {
        $transport = (new FakeTransport())->json(201, [
            'plugin' => ['name' => 'trakt', 'version' => '1.0', 'type' => 'scrobbler', 'signed' => true],
        ]);

        $plugin = $this->await($this->clientWith($transport)->installPlugin('https://github.com/owner/repo'));

        self::assertSame('trakt', $plugin->name);
        self::assertSame('1.0', $plugin->version);
        self::assertSame('POST', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/admin/plugins/install', $transport->requestAt(0)['url']);
        /** @var array<string,mixed> $body */
        $body = json_decode($transport->requestAt(0)['body'], true);
        self::assertSame('https://github.com/owner/repo', $body['url']);
    }

    public function testInstallPluginRejectsWithTheServerErrorOnA400(): void
    {
        $transport = (new FakeTransport())->json(400, ['error' => 'Plugin archive could not be fetched']);

        $error = $this->awaitError($this->clientWith($transport)->installPlugin('https://github.com/owner/not-an-archive'));

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame(400, $error->statusCode);
        self::assertSame('Plugin archive could not be fetched', $error->getMessage());
        self::assertSame(1, $transport->requestCount());
    }

    public function testInstallPluginRefusesAnInsecureUrlLocallyWithoutARequest(): void
    {
        $transport = new FakeTransport();

        $error = $this->awaitError($this->clientWith($transport)->installPlugin('http://insecure.example/plugin.zip'));

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame(AdminPluginsClient::INSECURE_URL_WARNING, $error->getMessage());
        self::assertSame(0, $transport->requestCount(), 'a non-https URL must never leave the client');
    }

    public function testInstallPluginRefusesASchemelessUrlLocallyWithoutARequest(): void
    {
        $transport = new FakeTransport();

        $error = $this->awaitError($this->clientWith($transport)->installPlugin('github.com/owner/repo'));

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame(AdminPluginsClient::INSECURE_URL_WARNING, $error->getMessage());
        self::assertSame(0, $transport->requestCount());
    }

    public function testInstallPluginRejectsWithTheServerErrorOnA422(): void
    {
        $transport = (new FakeTransport())->json(422, ['error' => 'Plugin signature invalid']);

        $error = $this->awaitError($this->clientWith($transport)->installPlugin('https://bad'));

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame('Plugin signature invalid', $error->getMessage());
    }

    public function testUninstallPluginSendsADeleteAndResolvesNull(): void
    {
        // The server returns 204 No Content (an empty body decodes to []).
        $transport = (new FakeTransport())->json(204, []);

        $result = $this->await($this->clientWith($transport)->uninstallPlugin('trakt'));

        self::assertNull($result);
        self::assertSame('DELETE', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/admin/plugins/trakt', $transport->requestAt(0)['url']);
    }

    public function testUninstallPluginRejectsWithTheServerErrorOnA404(): void
    {
        $transport = (new FakeTransport())->json(404, ['error' => 'Plugin not found']);

        $error = $this->awaitError($this->clientWith($transport)->uninstallPlugin('missing'));

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame('Plugin not found', $error->getMessage());
    }

    // ---- plugin detail + settings --------------------------------------

    /** @return array<string,mixed> */
    private function pluginDetailBody(): array
    {
        return ['plugin' => [
            'name' => 'trakt',
            'version' => '1.0',
            'type' => 'scrobbler',
            'enabled' => true,
            'installed_at' => '2026-06-26T12:00:00-04:00',
            'settings_schema' => [
                'api_key' => ['type' => 'string', 'required' => true, 'secret' => true, 'label' => 'API Key'],
                'limit' => ['type' => 'int', 'label' => 'Limit'],
            ],
            'settings' => ['api_key' => '••••', 'limit' => 50],
        ]];
    }

    public function testPluginDetailReadsTheTopLevelPluginKey(): void
    {
        $transport = (new FakeTransport())->json(200, $this->pluginDetailBody());

        $detail = $this->await($this->clientWith($transport)->pluginDetail('trakt'));

        self::assertInstanceOf(PluginDetail::class, $detail);
        self::assertSame('trakt', $detail->name);
        self::assertCount(2, $detail->fields);
        self::assertSame('GET', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/admin/plugins/trakt', $transport->requestAt(0)['url']);
    }

    public function testPluginDetailRawurlencodesTheName(): void
    {
        $transport = (new FakeTransport())->json(200, $this->pluginDetailBody());

        $this->await($this->clientWith($transport)->pluginDetail('a b/c'));

        self::assertStringContainsString('/api/v1/admin/plugins/a%20b%2Fc', $transport->requestAt(0)['url']);
    }

    public function testPluginDetailIgnoresAnEnvelopeDataWrapper(): void
    {
        // Guard against regressing to a `{data:{plugin}}` read: the controller is
        // top-level, so a data wrapper must yield the tolerant empty default.
        $transport = (new FakeTransport())->json(200, ['data' => ['plugin' => ['name' => 'ghost']]]);

        $detail = $this->await($this->clientWith($transport)->pluginDetail('trakt'));

        self::assertInstanceOf(PluginDetail::class, $detail);
        self::assertSame('', $detail->name, 'the plugin is read top-level, not from data');
        self::assertSame([], $detail->fields);
    }

    public function testPluginDetailToleratesAMissingPluginKey(): void
    {
        $transport = (new FakeTransport())->json(200, []);

        $detail = $this->await($this->clientWith($transport)->pluginDetail('trakt'));

        self::assertInstanceOf(PluginDetail::class, $detail);
        self::assertSame('', $detail->name);
    }

    public function testPluginDetailRejectsWithTheServerErrorOnA404(): void
    {
        $transport = (new FakeTransport())->json(404, ['error' => 'Plugin not found']);

        $error = $this->awaitError($this->clientWith($transport)->pluginDetail('missing'));

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame('Plugin not found', $error->getMessage());
    }

    public function testUpdatePluginSettingPutsTheStringSettingAndResolvesTheRefreshedDetail(): void
    {
        $transport = (new FakeTransport())->json(200, $this->pluginDetailBody());

        $detail = $this->await($this->clientWith($transport)->updatePluginSetting('trakt', 'api_key', 'newkey'));

        self::assertInstanceOf(PluginDetail::class, $detail);
        self::assertSame('trakt', $detail->name);
        self::assertSame('PUT', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/admin/plugins/trakt/settings', $transport->requestAt(0)['url']);
        /** @var array<string,mixed> $body */
        $body = json_decode($transport->requestAt(0)['body'], true);
        self::assertSame(['settings' => ['api_key' => 'newkey']], $body);
    }

    public function testUpdatePluginSettingSendsARealBool(): void
    {
        $transport = (new FakeTransport())->json(200, $this->pluginDetailBody());

        $this->await($this->clientWith($transport)->updatePluginSetting('trakt', 'on', true));

        /** @var array<string,mixed> $body */
        $body = json_decode($transport->requestAt(0)['body'], true);
        self::assertSame(['settings' => ['on' => true]], $body);
        self::assertIsBool($body['settings']['on']);
    }

    public function testUpdatePluginSettingSendsARealInt(): void
    {
        $transport = (new FakeTransport())->json(200, $this->pluginDetailBody());

        $this->await($this->clientWith($transport)->updatePluginSetting('trakt', 'limit', 9000));

        /** @var array<string,mixed> $body */
        $body = json_decode($transport->requestAt(0)['body'], true);
        self::assertSame(['settings' => ['limit' => 9000]], $body);
        self::assertIsInt($body['settings']['limit']);
    }

    public function testUpdatePluginSettingSendsAnArrayValue(): void
    {
        $transport = (new FakeTransport())->json(200, $this->pluginDetailBody());

        $this->await($this->clientWith($transport)->updatePluginSetting('trakt', 'hosts', ['a', 'b']));

        /** @var array<string,mixed> $body */
        $body = json_decode($transport->requestAt(0)['body'], true);
        self::assertSame(['settings' => ['hosts' => ['a', 'b']]], $body);
    }

    public function testUpdatePluginSettingRejectsWithTheServerErrorOnA400(): void
    {
        $transport = (new FakeTransport())->json(400, ['error' => 'Invalid setting', 'code' => 'plugin.settings.invalid']);

        $error = $this->awaitError($this->clientWith($transport)->updatePluginSetting('trakt', 'limit', 'nope'));

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame('Invalid setting', $error->getMessage());
    }

    public function testUpdatePluginSettingRawurlencodesTheName(): void
    {
        $transport = (new FakeTransport())->json(200, $this->pluginDetailBody());

        $this->await($this->clientWith($transport)->updatePluginSetting('a/b', 'k', 'v'));

        self::assertStringContainsString('/api/v1/admin/plugins/a%2Fb/settings', $transport->requestAt(0)['url']);
    }

    // ---- plugin catalog ------------------------------------------------

    /** @return array<string,mixed> */
    private function catalogBody(): array
    {
        return [
            'default_source' => 'https://a.com/catalog.json',
            'sources' => ['https://a.com/catalog.json', 'https://b.com/catalog.json'],
            'catalogs' => [
                ['source' => 'https://a.com/catalog.json', 'name' => 'A', 'plugins' => [
                    ['name' => 'trakt', 'title' => 'Trakt', 'repo' => 'https://github.com/owner/trakt', 'installed' => false],
                ]],
                ['source' => 'https://b.com/catalog.json', 'name' => 'B', 'plugins' => [
                    ['name' => 'lastfm', 'title' => 'Last.fm', 'repo' => 'https://github.com/owner/lastfm', 'installed' => true],
                ]],
            ],
            'errors' => ['https://b.com fetch failed'],
        ];
    }

    public function testPluginCatalogReadsTheTopLevelBody(): void
    {
        $transport = (new FakeTransport())->json(200, $this->catalogBody());

        $result = $this->await($this->clientWith($transport)->pluginCatalog());

        self::assertInstanceOf(PluginCatalogResult::class, $result);
        self::assertSame('https://a.com/catalog.json', $result->defaultSource);
        self::assertCount(2, $result->sources);
        self::assertCount(2, $result->catalogs);
        self::assertCount(2, $result->flatPlugins());
        self::assertSame(['https://b.com fetch failed'], $result->errors);
        self::assertSame('GET', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/admin/plugins/catalog', $transport->requestAt(0)['url']);
    }

    public function testPluginCatalogIgnoresAnEnvelopeDataWrapper(): void
    {
        // Guard against regressing to a `{data:{...}}` read: the controller is
        // top-level, so a data wrapper must yield the tolerant empty default.
        $transport = (new FakeTransport())->json(200, ['data' => $this->catalogBody()]);

        $result = $this->await($this->clientWith($transport)->pluginCatalog());

        self::assertInstanceOf(PluginCatalogResult::class, $result);
        self::assertSame('', $result->defaultSource, 'the body is read top-level, not from data');
        self::assertSame([], $result->sources);
        self::assertSame([], $result->catalogs);
    }

    public function testPluginCatalogToleratesAnEmptyBody(): void
    {
        $transport = (new FakeTransport())->json(200, []);

        $result = $this->await($this->clientWith($transport)->pluginCatalog());

        self::assertSame([], $result->catalogs);
        self::assertSame([], $result->sources);
    }

    public function testPluginCatalogAttachesTheBearerToken(): void
    {
        $transport = (new FakeTransport())->json(200, []);

        $this->await($this->clientWith($transport)->pluginCatalog());

        self::assertSame('Bearer access-1', $transport->requestAt(0)['headers']['Authorization'] ?? null);
    }

    public function testAddCatalogSourcePostsTheUrlAndReadsSources(): void
    {
        $transport = (new FakeTransport())->json(200, ['sources' => ['https://a.com/catalog.json', 'https://new.com/catalog.json']]);

        $sources = $this->await($this->clientWith($transport)->addCatalogSource('https://new.com/catalog.json'));

        self::assertSame(['https://a.com/catalog.json', 'https://new.com/catalog.json'], $sources);
        self::assertSame('POST', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/admin/plugins/catalog/sources', $transport->requestAt(0)['url']);
        /** @var array<string,mixed> $body */
        $body = json_decode($transport->requestAt(0)['body'], true);
        self::assertSame(['url' => 'https://new.com/catalog.json'], $body);
    }

    public function testAddCatalogSourceToleratesAMissingSourcesKey(): void
    {
        $transport = (new FakeTransport())->json(200, []);

        $sources = $this->await($this->clientWith($transport)->addCatalogSource('https://new.com'));

        self::assertSame([], $sources);
    }

    public function testAddCatalogSourceRejectsWithTheServerErrorOnA400(): void
    {
        $transport = (new FakeTransport())->json(400, ['error' => 'Source URL is unreachable', 'code' => 'catalog.source.invalid']);

        $error = $this->awaitError($this->clientWith($transport)->addCatalogSource('https://unreachable.example/catalog.json'));

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame(400, $error->statusCode);
        self::assertSame('Source URL is unreachable', $error->getMessage());
        self::assertSame(1, $transport->requestCount());
    }

    public function testAddCatalogSourceRefusesAnInsecureUrlLocallyWithoutARequest(): void
    {
        $transport = new FakeTransport();

        $error = $this->awaitError($this->clientWith($transport)->addCatalogSource('http://nope.example/catalog.json'));

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame(AdminPluginsClient::INSECURE_URL_WARNING, $error->getMessage());
        self::assertSame(0, $transport->requestCount(), 'a non-https URL must never leave the client');
    }

    public function testRemoveCatalogSourceSendsADeleteWithTheUrlAndReadsSources(): void
    {
        $transport = (new FakeTransport())->json(200, ['sources' => ['https://a.com/catalog.json']]);

        $sources = $this->await($this->clientWith($transport)->removeCatalogSource('https://b.com/catalog.json'));

        self::assertSame(['https://a.com/catalog.json'], $sources);
        self::assertSame('DELETE', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/admin/plugins/catalog/sources', $transport->requestAt(0)['url']);
        /** @var array<string,mixed> $body */
        $body = json_decode($transport->requestAt(0)['body'], true);
        self::assertSame(['url' => 'https://b.com/catalog.json'], $body);
    }

    public function testRemoveCatalogSourceRejectsWithTheServerErrorOnA400(): void
    {
        $transport = (new FakeTransport())->json(400, ['error' => 'Unknown source']);

        $error = $this->awaitError($this->clientWith($transport)->removeCatalogSource('https://gone'));

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame('Unknown source', $error->getMessage());
    }

    public function testRemoveCatalogSourceSendsAPlaintextUrlForTheServerToJudge(): void
    {
        // S-cadmin-011 fix round / console-admin-050: the server's catalog
        // policy (requireHttpUrl) accepts http:// sources, and sources added
        // through the SPA or API land in this very list — an https-only local
        // refusal on REMOVE would strand such a row as permanently
        // unremovable from the console. The belt is transport-only here.
        $transport = (new FakeTransport())->json(200, ['sources' => []]);

        $sources = $this->await($this->clientWith($transport)->removeCatalogSource('http://nope.example/catalog.json'));

        self::assertSame([], $sources);
        self::assertSame('DELETE', $transport->requestAt(0)['method']);
        /** @var array<string,mixed> $body */
        $body = json_decode($transport->requestAt(0)['body'], true);
        self::assertSame(['url' => 'http://nope.example/catalog.json'], $body, 'a plaintext stored source is sendable; the server judges it');
    }

    public function testRemoveCatalogSourceRefusesASchemelessUrlLocallyWithoutARequest(): void
    {
        // Not a web transport at all — it could only come back invalid, so it
        // never leaves the client (S-cadmin-011 fix round).
        $transport = new FakeTransport();

        $error = $this->awaitError($this->clientWith($transport)->removeCatalogSource('nope.example/catalog.json'));

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame(AdminPluginsClient::INVALID_URL_WARNING, $error->getMessage());
        self::assertSame(0, $transport->requestCount(), 'a non-transport URL must never leave the client');
    }

    public function testRemoveCatalogSourceTrimsTheUrlBeforeSendingIt(): void
    {
        $transport = (new FakeTransport())->json(200, ['sources' => []]);

        $this->await($this->clientWith($transport)->removeCatalogSource('  https://b.com/catalog.json '));

        /** @var array<string,mixed> $body */
        $body = json_decode($transport->requestAt(0)['body'], true);
        self::assertSame(['url' => 'https://b.com/catalog.json'], $body, 'whitespace cannot drift the DELETE away from the stored value');
    }

    public function testAddCatalogSourceTrimsTheUrlBeforeSendingIt(): void
    {
        $transport = (new FakeTransport())->json(200, ['sources' => []]);

        $this->await($this->clientWith($transport)->addCatalogSource('  https://new.example/catalog.json '));

        /** @var array<string,mixed> $body */
        $body = json_decode($transport->requestAt(0)['body'], true);
        self::assertSame(['url' => 'https://new.example/catalog.json'], $body);
    }

    public function testInstallPluginTrimsTheUrlBeforeSendingIt(): void
    {
        $transport = (new FakeTransport())->json(201, ['plugin' => ['name' => 'trakt', 'version' => '1.0', 'type' => 'scrobbler', 'enabled' => true]]);

        $this->await($this->clientWith($transport)->installPlugin('  https://github.com/owner/repo  '));

        /** @var array<string,mixed> $body */
        $body = json_decode($transport->requestAt(0)['body'], true);
        self::assertSame('https://github.com/owner/repo', $body['url']);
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
