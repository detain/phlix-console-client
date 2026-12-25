<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Api\Dto\Admin;

use Phlix\Console\Api\Dto\Admin\SubdomainStatus;
use PHPUnit\Framework\TestCase;

final class SubdomainStatusTest extends TestCase
{
    public function testMapsAClaimedStatus(): void
    {
        $sub = SubdomainStatus::fromArray([
            'claimed' => true,
            'subdomain' => 'myserver',
            'fqdn' => 'myserver.phlix.tv',
            'certPath' => '/etc/ssl/cert.pem',
            'keyPath' => '/etc/ssl/key.pem',
        ]);

        self::assertTrue($sub->claimed);
        self::assertSame('myserver', $sub->subdomain);
        self::assertSame('myserver.phlix.tv', $sub->fqdn);
        self::assertSame('/etc/ssl/cert.pem', $sub->certPath);
        self::assertSame('/etc/ssl/key.pem', $sub->keyPath);
        // [S-cadmin-006] stateLabel() emits a catalog key; the screen translates.
        self::assertSame('admin.remote_access.state_claimed', $sub->stateLabel());
    }

    public function testMapsAnUnclaimedStatus(): void
    {
        $sub = SubdomainStatus::fromArray(['claimed' => false]);

        self::assertFalse($sub->claimed);
        self::assertNull($sub->subdomain);
        self::assertNull($sub->fqdn);
        self::assertSame('admin.remote_access.state_not_claimed', $sub->stateLabel());
    }

    public function testToleratesAnEmptyPayloadWithUnclaimedDefaults(): void
    {
        $sub = SubdomainStatus::fromArray([]);

        self::assertFalse($sub->claimed);
        self::assertNull($sub->subdomain);
        self::assertNull($sub->fqdn);
        self::assertNull($sub->certPath);
        self::assertNull($sub->keyPath);
        self::assertSame('admin.remote_access.state_not_claimed', $sub->stateLabel());
    }

    public function testCoercesLooseClaimedEncoding(): void
    {
        $sub = SubdomainStatus::fromArray(['claimed' => 1, 'subdomain' => 'myserver']);

        self::assertTrue($sub->claimed);
        self::assertSame('myserver', $sub->subdomain);
        self::assertSame('admin.remote_access.state_claimed', $sub->stateLabel());
    }
}
