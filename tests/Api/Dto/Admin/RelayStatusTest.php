<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Api\Dto\Admin;

use Phlix\Console\Api\Dto\Admin\RelayStatus;
use PHPUnit\Framework\TestCase;

final class RelayStatusTest extends TestCase
{
    public function testMapsAConnectedStatus(): void
    {
        $relay = RelayStatus::fromArray([
            'connected' => true,
            'active' => true,
            'endpoint' => null,
            'establishedAt' => '2026-06-26T10:00:00+00:00',
        ]);

        self::assertTrue($relay->connected);
        self::assertTrue($relay->active);
        self::assertNull($relay->endpoint);
        self::assertSame('2026-06-26T10:00:00+00:00', $relay->establishedAt);
        // [S-cadmin-006] stateLabel() emits a catalog key; the screen translates.
        self::assertSame('admin.remote_access.state_connected', $relay->stateLabel());
    }

    public function testMapsAnActiveButNotConnectedStatus(): void
    {
        $relay = RelayStatus::fromArray(['connected' => false, 'active' => true]);

        self::assertFalse($relay->connected);
        self::assertTrue($relay->active);
        // [CONSOLIDATED M20] the old label read "Active (not connected)" —
        // self-contradictory. Enabled (config) + offline (liveness) is the
        // truth, now carried as a key the screen translates.
        self::assertSame('admin.remote_access.state_enabled_offline', $relay->stateLabel());
    }

    public function testMapsADisconnectedStatus(): void
    {
        $relay = RelayStatus::fromArray(['connected' => false, 'active' => false]);

        self::assertFalse($relay->connected);
        self::assertFalse($relay->active);
        self::assertSame('admin.remote_access.state_disconnected', $relay->stateLabel());
    }

    public function testToleratesAnEmptyPayloadWithDisconnectedDefaults(): void
    {
        $relay = RelayStatus::fromArray([]);

        self::assertFalse($relay->connected);
        self::assertFalse($relay->active);
        self::assertNull($relay->endpoint);
        self::assertNull($relay->establishedAt);
        self::assertSame('admin.remote_access.state_disconnected', $relay->stateLabel());
    }

    public function testCoercesLooseScalarEncodings(): void
    {
        $relay = RelayStatus::fromArray(['connected' => 1, 'active' => '0']);

        self::assertTrue($relay->connected);
        self::assertFalse($relay->active);
        self::assertSame('admin.remote_access.state_connected', $relay->stateLabel());
    }
}
