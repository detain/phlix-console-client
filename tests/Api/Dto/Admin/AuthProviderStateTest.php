<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Api\Dto\Admin;

use Phlix\Console\Api\Dto\Admin\AuthProviderState;
use PHPUnit\Framework\TestCase;

final class AuthProviderStateTest extends TestCase
{
    public function testMapsAFullRow(): void
    {
        $row = AuthProviderState::fromArray([
            'name' => 'password',
            'enabled' => true,
            'supports_authentication' => true,
            'live' => false,
        ]);

        self::assertSame('password', $row->name);
        self::assertTrue($row->enabled);
        self::assertTrue($row->supportsAuthentication);
        self::assertFalse($row->live);
    }

    public function testDefaultsEveryMissingKey(): void
    {
        $row = AuthProviderState::fromArray([]);

        self::assertSame('', $row->name);
        self::assertFalse($row->enabled);
        self::assertFalse($row->supportsAuthentication);
        self::assertFalse($row->live);
    }

    public function testCoercesLooseTruthyShapes(): void
    {
        $row = AuthProviderState::fromArray([
            'name' => 'oid' . "\e[31mc",
            'enabled' => 1,
            'supports_authentication' => 'true',
            'live' => '0',
        ]);

        self::assertSame('oidc', $row->name, 'the name passes the terminal-sanitize boundary');
        self::assertTrue($row->enabled);
        self::assertTrue($row->supportsAuthentication);
        self::assertFalse($row->live);
    }

    public function testNoConfiguredKeyIsRead(): void
    {
        // The AuthProviderController payload has no `configured` field; a hostile
        // or future row carrying one must not influence the three states.
        $row = AuthProviderState::fromArray([
            'name' => 'ldap',
            'configured' => true,
        ]);

        self::assertFalse($row->enabled);
        self::assertFalse($row->live);
        self::assertFalse($row->supportsAuthentication);
    }

    public function testLiveFallsBackToTheLegacySupportsAuthenticationKey(): void
    {
        // Pre-`live` servers emitted only supports_authentication (equal value);
        // the DTO boundary resolves the screen's old ?? chain. An explicit
        // live key — even false — keeps precedence over the legacy one.
        $legacy = AuthProviderState::fromArray(['name' => 'oidc', 'supports_authentication' => true]);
        self::assertTrue($legacy->live, 'a row lacking live reads the legacy key');

        $explicit = AuthProviderState::fromArray(['name' => 'github', 'live' => false, 'supports_authentication' => true]);
        self::assertFalse($explicit->live, 'an explicit live is never resurrected by the legacy key');

        $neither = AuthProviderState::fromArray(['name' => 'ldap']);
        self::assertFalse($neither->live, 'no indicator at all reads false');
    }

    public function testListFromArraySkipsNonArrayRows(): void
    {
        $rows = AuthProviderState::listFromArray([
            ['name' => 'password', 'enabled' => true],
            'garbage',
            ['name' => 'ldap'],
        ]);

        self::assertCount(2, $rows);
        self::assertContainsOnlyInstancesOf(AuthProviderState::class, $rows);
        self::assertTrue($rows[0]->enabled);
    }

    public function testListFromArrayToleratesScalarInput(): void
    {
        self::assertSame([], AuthProviderState::listFromArray(null));
    }
}
