<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Api;

/**
 * An API call failed. `statusCode` is the HTTP status (0 for transport
 * failures), `body` is the decoded JSON error payload when present, and
 * `errorCode` is the server's stable machine code (`auth.invalid_credentials`
 * and friends) when the error envelope carried one.
 */
class ApiError extends \RuntimeException
{
    /**
     * @param array<array-key,mixed>|null $body  Decoded error payload; integer
     *                                           keys when the server returned a
     *                                           bare JSON list (CU-045 law).
     * @param string|null $errorCode Server-stable error code read from the
     *                               envelope's top-level `code` member; null
     *                               when the server sent none or sent a
     *                               non-string. Trailing so the positional
     *                               callers and the AuthError/NetworkError
     *                               subclasses keep working unchanged.
     */
    public function __construct(
        string $message,
        public readonly int $statusCode = 0,
        public readonly ?array $body = null,
        ?\Throwable $previous = null,
        public readonly ?string $errorCode = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
