<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Api\Admin;

use PHPUnit\Framework\TestCase;
use Phlix\Console\Config\TokenBundle;
use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\Admin\AdminServerSettingsClient;
use Phlix\Console\Api\ApiError;
use Phlix\Console\Api\Dto\Admin\ServerSettings;
use Phlix\Console\Tests\Api\FakeTransport;
use React\EventLoop\Loop;
use React\Promise\PromiseInterface;

final class AdminServerSettingsClientTest extends TestCase
{
    private const BASE = 'https://srv.example';

    /** Wrap a `data` payload in the server's `{success, data, count}` envelope. */
    private function envelope(mixed $data): array
    {
        return ['success' => true, 'data' => $data, 'count' => is_array($data) ? count($data) : 1];
    }

    private function clientWith(FakeTransport $transport): AdminServerSettingsClient
    {
        $api = new ApiClient(self::BASE, $transport);
        $api->setToken(new TokenBundle('access-1', 'refresh-1', 'Bearer', time() + 3600));

        return new AdminServerSettingsClient($api);
    }

    // ---- server settings -----------------------------------------------

    private function settingsEnvelope(): array
    {
        return $this->envelope([
            'settings' => ['theme' => 'dark', 'port' => 8096, 'debug' => true],
            'types' => ['theme' => 'string', 'port' => 'int', 'debug' => 'bool'],
            'overridden' => ['port'],
        ]);
    }

    public function testServerSettingsReadsTheEnvelopedData(): void
    {
        $transport = (new FakeTransport())->json(200, $this->settingsEnvelope());

        $settings = $this->await($this->clientWith($transport)->serverSettings());

        self::assertInstanceOf(ServerSettings::class, $settings);
        self::assertCount(3, $settings->settings);
        self::assertStringContainsString('/api/v1/admin/settings', $transport->requestAt(0)['url']);
        self::assertSame('GET', $transport->requestAt(0)['method']);

        $byKey = [];
        foreach ($settings->settings as $setting) {
            $byKey[$setting->key] = $setting;
        }
        self::assertSame('dark', $byKey['theme']->displayValue);
        self::assertSame('8096', $byKey['port']->displayValue);
        self::assertTrue($byKey['port']->overridden);
        self::assertSame('true', $byKey['debug']->displayValue);
    }

    public function testServerSettingsToleratesAMissingDataKey(): void
    {
        $transport = (new FakeTransport())->json(200, ['success' => true]);

        $settings = $this->await($this->clientWith($transport)->serverSettings());

        self::assertSame([], $settings->settings);
    }

    public function testServerSettingsReadsFromProperlyEnvelopedData(): void
    {
        // C1.4 FIX VERIFICATION: properly enveloped {success:true,data:{settings}}
        // response is correctly read after envelope unwrapping.
        $transport = (new FakeTransport())->json(200, [
            'success' => true,
            'data' => [
                'settings' => ['theme' => 'dark'],
                'types' => ['theme' => 'string'],
                'overridden' => [],
            ],
        ]);

        $settings = $this->await($this->clientWith($transport)->serverSettings());

        self::assertNotEmpty($settings->settings, 'settings are read from unwrapped data');
        self::assertSame('theme', $settings->settings[0]->key);
    }

    public function testServerSettingsAttachesTheBearerToken(): void
    {
        $transport = (new FakeTransport())->json(200, $this->settingsEnvelope());

        $this->await($this->clientWith($transport)->serverSettings());

        self::assertSame('Bearer access-1', $transport->requestAt(0)['headers']['Authorization'] ?? null);
    }

    public function testUpdateServerSettingPutsABoolAndResolvesTheMessage(): void
    {
        $transport = (new FakeTransport())->json(200, ['success' => true, 'message' => 'Settings updated.']);

        $message = $this->await($this->clientWith($transport)->updateServerSetting('debug', false));

        self::assertSame('Settings updated.', $message);
        self::assertSame('PUT', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/admin/settings', $transport->requestAt(0)['url']);
        /** @var array<string,mixed> $body */
        $body = json_decode($transport->requestAt(0)['body'], true);
        self::assertSame(['settings' => ['debug' => false]], $body);
        self::assertFalse($body['settings']['debug'], 'a real bool is sent (not "false")');
    }

    public function testUpdateServerSettingPutsAnInt(): void
    {
        $transport = (new FakeTransport())->json(200, ['success' => true, 'message' => 'Settings updated.']);

        $this->await($this->clientWith($transport)->updateServerSetting('port', 9000));

        /** @var array<string,mixed> $body */
        $body = json_decode($transport->requestAt(0)['body'], true);
        self::assertSame(['settings' => ['port' => 9000]], $body);
        self::assertIsInt($body['settings']['port']);
    }

    public function testUpdateServerSettingPutsAFloat(): void
    {
        $transport = (new FakeTransport())->json(200, ['success' => true, 'message' => 'Settings updated.']);

        $this->await($this->clientWith($transport)->updateServerSetting('ratio', 1.5));

        /** @var array<string,mixed> $body */
        $body = json_decode($transport->requestAt(0)['body'], true);
        self::assertSame(1.5, $body['settings']['ratio']);
    }

    public function testUpdateServerSettingPutsAString(): void
    {
        $transport = (new FakeTransport())->json(200, ['success' => true, 'message' => 'Settings updated.']);

        $this->await($this->clientWith($transport)->updateServerSetting('theme', 'light'));

        /** @var array<string,mixed> $body */
        $body = json_decode($transport->requestAt(0)['body'], true);
        self::assertSame(['settings' => ['theme' => 'light']], $body);
    }

    public function testUpdateServerSettingPutsAnArray(): void
    {
        $transport = (new FakeTransport())->json(200, ['success' => true, 'message' => 'Settings updated.']);

        $this->await($this->clientWith($transport)->updateServerSetting('hosts', ['a', 'b']));

        /** @var array<string,mixed> $body */
        $body = json_decode($transport->requestAt(0)['body'], true);
        self::assertSame(['settings' => ['hosts' => ['a', 'b']]], $body);
    }

    public function testUpdateServerSettingResolvesAnEmptyMessageWhenAbsent(): void
    {
        $transport = (new FakeTransport())->json(200, ['success' => true]);

        $message = $this->await($this->clientWith($transport)->updateServerSetting('theme', 'light'));

        self::assertSame('', $message);
    }

    public function testUpdateServerSettingRejectsWithTheServerErrorOnA400(): void
    {
        $transport = (new FakeTransport())->json(400, ['success' => false, 'error' => 'Validation failed']);

        $error = $this->awaitError($this->clientWith($transport)->updateServerSetting('port', 0));

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame('Validation failed', $error->getMessage());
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
