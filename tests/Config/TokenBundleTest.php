<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Config;

use Phlix\Console\Config\TokenBundle;
use PHPUnit\Framework\TestCase;

final class TokenBundleTest extends TestCase
{
    public function testFromAuthResponseComputesExpiryFromNow(): void
    {
        $bundle = TokenBundle::fromAuthResponse([
            'access_token' => 'access-xyz',
            'refresh_token' => 'refresh-xyz',
            'token_type' => 'Bearer',
            'expires_in' => 3600,
            'user' => ['id' => 'u1'],
        ], now: 1_000_000);

        self::assertSame('access-xyz', $bundle->accessToken);
        self::assertSame('refresh-xyz', $bundle->refreshToken);
        self::assertSame('Bearer', $bundle->tokenType);
        self::assertSame(1_003_600, $bundle->expiresAt);
        self::assertTrue($bundle->isValid());
        self::assertTrue($bundle->hasRefreshToken());
    }

    public function testFromAuthResponseWithoutExpiresInHasNullExpiry(): void
    {
        $bundle = TokenBundle::fromAuthResponse([
            'access_token' => 'a',
            'refresh_token' => 'r',
        ], now: 1_000_000);

        self::assertNull($bundle->expiresAt);
        self::assertSame('Bearer', $bundle->tokenType, 'defaults to Bearer');
        self::assertFalse($bundle->isExpired(2_000_000), 'unknown expiry is never expired');
    }

    public function testAuthorizationHeader(): void
    {
        $bundle = new TokenBundle('tok', 'ref', 'Bearer', null);

        self::assertSame('Bearer tok', $bundle->authorizationHeader());
    }

    public function testIsExpiredHonoursSkew(): void
    {
        $bundle = new TokenBundle('a', 'r', 'Bearer', expiresAt: 1_000_000);

        self::assertFalse($bundle->isExpired(now: 1_000_000 - 100, skew: 30));
        // Within the 30s skew window counts as expired.
        self::assertTrue($bundle->isExpired(now: 1_000_000 - 10, skew: 30));
        self::assertTrue($bundle->isExpired(now: 1_000_001, skew: 30));
    }

    public function testInvalidWhenNoAccessToken(): void
    {
        $bundle = new TokenBundle('', 'r');

        self::assertFalse($bundle->isValid());
    }

    public function testArrayRoundTrip(): void
    {
        $bundle = new TokenBundle('a', 'r', 'Bearer', 123);
        $restored = TokenBundle::fromArray($bundle->toArray());

        self::assertEquals($bundle, $restored);
    }

    public function testFromArrayToleratesMissingFields(): void
    {
        $bundle = TokenBundle::fromArray([]);

        self::assertSame('', $bundle->accessToken);
        self::assertSame('Bearer', $bundle->tokenType);
        self::assertNull($bundle->expiresAt);
        self::assertFalse($bundle->isValid());
    }

    /**
     * Shape law [review phlix-console-shell-039]: the constructor is the
     * enforcement point — no bearer value that could split or poison the
     * Authorization header ever survives construction.
     */
    public static function malformedAccessTokens(): array
    {
        return [
            'space' => ['bad token'],
            'carriage return' => ["a\rb"],
            'line feed' => ["a\nb"],
            'tab' => ["a\tb"],
            'semicolon' => ['a;b'],
            'accented' => ['aé'],
            'leading space' => [' a'],
            'trailing space' => ['a '],
            'leading pad' => ['=abc'],
            'non-utf8 byte' => ["\xB3bad"],
            'backslash' => ['a\\b'],
            'at sign' => ['a@b'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('malformedAccessTokens')]
    public function testConstructorRejectsMalformedAccessToken(string $token): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new TokenBundle($token, 'r');
    }

    public function testConstructorRejectsForeignAndEmptyTokenTypes(): void
    {
        foreach (['bearer', 'MAC', 'Basic', '', 'bear'] as $type) {
            try {
                new TokenBundle('a', 'r', $type);
                self::fail('token type ' . var_export($type, true) . ' must not construct');
            } catch (\InvalidArgumentException $e) {
                if ($type !== '') {
                    // The message must never interpolate the untrusted value.
                    self::assertStringNotContainsString($type, $e->getMessage(), 'message leaks the rejected type');
                }
            }
        }
    }

    public function testWellFormedTokenShapesConstruct(): void
    {
        $shapes = [
            'jwt' => 'eyJhbGciOi.eyJzdWIi.OiJ9',
            'base64 with padding and specials' => 'abc+def/ghi==',
            'base64url' => 'abc-_123',
            'plain' => 'tok-abc.1',
        ];
        foreach ($shapes as $name => $token) {
            $bundle = new TokenBundle($token, '');
            self::assertTrue($bundle->isValid(), $name);
            self::assertSame('Bearer ' . $token, $bundle->authorizationHeader(), $name);
        }
    }

    public function testAccessTokenIsWellFormedPredicate(): void
    {
        self::assertFalse(TokenBundle::accessTokenIsWellFormed(''), 'the empty sentinel is not a token');
        self::assertTrue(TokenBundle::accessTokenIsWellFormed('a'));
        self::assertTrue(TokenBundle::accessTokenIsWellFormed('abc-_+/='), 'pad chars may trail');
        self::assertFalse(TokenBundle::accessTokenIsWellFormed('abc-_+/=123'), 'pad may not sit mid-token');
        self::assertFalse(TokenBundle::accessTokenIsWellFormed('a b'));
    }

    public function testFromAuthResponseThrowsLoudlyOnMalformedWireShape(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        TokenBundle::fromAuthResponse(['access_token' => "live\nheader", 'refresh_token' => 'r']);
    }

    public function testFromAuthResponseThrowsLoudlyOnForeignTokenType(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        TokenBundle::fromAuthResponse(['access_token' => 'a', 'token_type' => 'MAC']);
    }

    public function testFromArrayFoldsMalformedDiskShapeToInvalidSentinel(): void
    {
        // A corrupt vault entry must not crash the whole load — TokenStore's
        // counted dropped-entries machine code is the loud surface [039].
        $bundle = TokenBundle::fromArray(['access_token' => 'bad token', 'refresh_token' => 'r']);

        self::assertFalse($bundle->isValid());
        self::assertSame('', $bundle->accessToken);
    }
}
