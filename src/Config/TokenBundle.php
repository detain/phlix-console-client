<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Config;

/**
 * The auth tokens returned by `/auth/login` and `/auth/refresh`, plus a
 * computed absolute expiry. Immutable.
 *
 * SHAPE LAW [review phlix-console-shell-039]: the constructor is the single
 * enforcement point for the wire shape of the bearer pair. An access token
 * must match {@see ACCESS_TOKEN_PATTERN} (the unreserved + base64url/base64
 * alphabet the servers actually emit); a token type must be exactly
 * `Bearer`, case-sensitive. A bundle that reaches {@see authorizationHeader()}
 * therefore can never smuggle a CR, LF, space or other header-divider into
 * the `Authorization` line, and a server that answers with a foreign type
 * (e.g. `MAC`) is rejected loudly at parse time instead of being echoed
 * back on every later request. The empty access token stays a legal
 * sentinel — it means "no bundle" and {@see isValid()} gates it; TokenStore
 * drops such entries with the counted machine code that surfaces the loss.
 */
final readonly class TokenBundle
{
    /**
     * Accepted access-token shape: RFC 6749/6750 bearer-syntax characters
     * plus `=` padding (raw/URL-safe base64 and JWT bodies all fit). The
     * padding-only tail is anchored last so a leading `=` is rejected.
     */
    public const ACCESS_TOKEN_PATTERN = '/^[A-Za-z0-9\-._~+\/]+=*$/';

    public function __construct(
        public string $accessToken,
        public string $refreshToken,
        public string $tokenType = 'Bearer',
        public ?int $expiresAt = null,
    ) {
        if ($accessToken !== '' && !self::accessTokenIsWellFormed($accessToken)) {
            throw new \InvalidArgumentException('access token is not a well-formed bearer token');
        }

        if ($tokenType !== 'Bearer') {
            throw new \InvalidArgumentException('token type must be exactly "Bearer"');
        }
    }

    /**
     * Whether $token is a well-formed non-empty bearer value
     * ({@see ACCESS_TOKEN_PATTERN}). The empty string is NOT well-formed —
     * it is the "no token" sentinel, gated by {@see isValid()}.
     */
    public static function accessTokenIsWellFormed(string $token): bool
    {
        return $token !== '' && preg_match(self::ACCESS_TOKEN_PATTERN, $token) === 1;
    }

    /**
     * Build from a login/refresh response. `expires_in` (seconds) is converted
     * to an absolute unix timestamp using $now (defaults to time()).
     *
     * A malformed `access_token`/`token_type` on the wire throws (shape law
     * above) — the caller's promise rejects loudly rather than the bundle
     * being stored and replayed in every `Authorization` header.
     *
     * @param array<string,mixed> $response
     */
    public static function fromAuthResponse(array $response, ?int $now = null): self
    {
        $now ??= time();
        $expiresIn = isset($response['expires_in']) && is_numeric($response['expires_in'])
            ? (int) $response['expires_in']
            : null;

        return new self(
            accessToken: self::string($response['access_token'] ?? null),
            refreshToken: self::string($response['refresh_token'] ?? null),
            tokenType: self::string($response['token_type'] ?? null) ?: 'Bearer',
            expiresAt: $expiresIn !== null ? $now + $expiresIn : null,
        );
    }

    /**
     * Build from a persisted array (token vault). Unlike
     * {@see fromAuthResponse()}, a malformed shape here is a *disk* problem:
     * crashing the whole load would hide every other good bundle. It folds to
     * the invalid sentinel instead, and TokenStore's counted dropped-entries
     * machine code stays the loud surface [review phlix-console-shell-039].
     *
     * @param array<array-key,mixed> $data
     */
    public static function fromArray(array $data): self
    {
        try {
            return new self(
                accessToken: self::string($data['access_token'] ?? null),
                refreshToken: self::string($data['refresh_token'] ?? null),
                tokenType: self::string($data['token_type'] ?? null) ?: 'Bearer',
                expiresAt: isset($data['expires_at']) && is_numeric($data['expires_at'])
                    ? (int) $data['expires_at']
                    : null,
            );
        } catch (\InvalidArgumentException) {
            return new self('', '');
        }
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return [
            'access_token' => $this->accessToken,
            'refresh_token' => $this->refreshToken,
            'token_type' => $this->tokenType,
            'expires_at' => $this->expiresAt,
        ];
    }

    /** The `Authorization` header value, e.g. "Bearer eyJ...". */
    public function authorizationHeader(): string
    {
        return $this->tokenType . ' ' . $this->accessToken;
    }

    /**
     * Whether the access token is expired (or within $skew seconds of expiry).
     * Tokens with no known expiry are treated as not-expired.
     *
     * Consulted BEFORE the dial by the ApiClient's up-front expiry gate
     * [finding console-api-029]: a bearer whose recorded expiry has arrived is
     * refreshed without waiting to be rejected. Nothing else gates on it —
     * {@see TokenStore} still stores, loads and hands out an expired bundle on
     * purpose, because the refresh token inside it is what heals it [CON-41] —
     * and an unknown expiry (`expires_in` absent) stays advisory: the client
     * cannot predict it, so the 401 refresh-and-retry path still owns those
     * sessions.
     */
    public function isExpired(?int $now = null, int $skew = 30): bool
    {
        if ($this->expiresAt === null) {
            return false;
        }

        return ($now ?? time()) >= ($this->expiresAt - $skew);
    }

    public function hasRefreshToken(): bool
    {
        return $this->refreshToken !== '';
    }

    /**
     * Well-formed: the bundle carries an access token. Says nothing about
     * expiry - an expired bundle is still "valid" here by design, because its
     * refresh token can heal it ({@see isExpired()}) [CON-41].
     */
    public function isValid(): bool
    {
        return $this->accessToken !== '';
    }

    private static function string(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }
}
