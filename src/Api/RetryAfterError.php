<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Api;

/**
 * A 429 the transport refused to retry inside the caller's budget [finding
 * console-api-002]. {@see BrowserTransport} mints this when a server hint
 * (clamped to MAX_RETRY_AFTER_SECONDS) no longer fits the remaining aggregate
 * deadline, or when the caller has already settled at the deadline and the
 * 429 arm short-circuits instead of queueing a ghost retry.
 *
 * It exists so the rate-limit signal survives the deadline race: without it
 * the caller would only ever see the generic timeout rejection and the typed
 * 429/Retry-After information would be lost. Carries the real HTTP status and
 * the clamped hint under the same reserved `retry_after_seconds` body key the
 * ApiClient's 429 mapping uses, so screens classify it with the rest of the
 * ApiError family rather than as "can't reach the server".
 */
final class RetryAfterError extends ApiError
{
}
