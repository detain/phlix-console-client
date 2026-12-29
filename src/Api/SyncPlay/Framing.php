<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Api\SyncPlay;

/**
 * SyncPlay protocol message framing and encoding/decoding.
 *
 * Mirrors the TypeScript `framing.ts` implementation.
 *
 * The sendable message-type vocabulary is NOT defined here: it comes from the
 * estate SSOT `Phlix\Shared\Relay\SyncPlayDialect` (detain/phlix-shared,
 * S-playback-14). This class carries the two console-local envelope members the
 * dialect deliberately excludes (its charter is types only): the integer
 * protocol version the encoder stamps, and the dispatch-only legacy error
 * type the dispatcher arms on.
 *
 * SSOT PIN (finding console-playback-046, step S-playback-038): the canonical
 * home of this framing law is now `Phlix\Shared\SyncPlay\Framing`
 * (detain/phlix-shared, `src/SyncPlay/Framing.php`), landed on shared master
 * with the frozen golden-vector corpus
 * (`phlix-shared/tests/SyncPlay/__fixtures__/SyncPlayGoldenVectors.php`,
 * vendored byte-identically at `tests/fixtures/SyncPlayGoldenVectors.php` and
 * sha256-pinned by `tests/Unit/Api/SyncPlay/SyncPlayGoldenVectorsTest.php`,
 * which runs it against THIS class). This file is the seat's stated
 * "console interim: pin comments only" state: it stays the shipped twin until
 * the shared release carrying `SyncPlay/` lands, then it flips to a thin
 * delegating wrapper in the rider commit — the pin rotation is: shared cuts
 * v0.61.0 (additive surface rides the next minor), console's
 * `detain/phlix-shared` constraint + `composer.lock` move to it in a
 * vendor-sync seat, and only then does the delegation edit land. Until that
 * rider, any edit to the math below MUST keep
 * `tests/Unit/Api/SyncPlay/SyncPlayGoldenVectorsTest.php` green — the corpus
 * is the contract this twin is pinned against.
 */
final class Framing
{
    /** Wire protocol version, sent as an integer per SPEC.md §2. */
    public const PROTOCOL_VERSION = 1;

    /**
     * Deprecated Tizen-style envelope type still emitted by the server's
     * Connection::sendMessage() error paths (MessageHandler JSON-parse
     * failure and handler-error catch). Carries `{type: 'error', data: {message}, timestamp}`
     * with no error_code. Dispatch-only: deliberately absent from the SSOT
     * sendable vocabulary (SyncPlayDialect::all()), so it is never sent or
     * treated as a current wire type.
     */
    public const LEGACY_TYPE_ERROR = 'error';

    /**
     * Encode a message object into a JSON wire format.
     *
     * @param array<string, mixed> $message
     */
    public static function encode(array $message): string
    {
        $message['protocol_version'] = self::PROTOCOL_VERSION;

        return (string) json_encode($message, JSON_THROW_ON_ERROR);
    }

    /**
     * Decode a raw JSON string into a message array.
     *
     * @return array<string, mixed>
     * @throws \JsonException
     */
    public static function decode(string $raw): array
    {
        $message = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);

        if (!is_array($message)) {
            throw new \JsonException('Message must be a JSON object');
        }

        /** @var array<string, mixed> $message */
        return $message;
    }

    /**
     * Validate that a decoded message carries a receiveable envelope.
     *
     * This is SPEC §2's `protocol_version` receive law — "a receiver MUST NOT
     * act on a frame whose `protocol_version` it does not understand" — and
     * it is enforced on the LIVE path: `SyncPlayService::handleMessage` calls
     * this gate at entry, before any dispatch arm runs. (It previously demanded
     * strict equality with the local version and nothing called it at all, so
     * the switch handled every decodable frame regardless of version.)
     *
     * The arms mirror the server's shipped inbound guard (`phlix-server`
     * `src/Server/WebSocket/MessageHandler.php`, including its SRV-46 floor
     * that `0`/negative versions are as unsupported as future ones) and the
     * `@phlix/syncplay` library's LW-049 receiver-side mirror:
     *
     * - `type` must be present and a string (frame-kind sanity);
     * - the version law binds FLAT canonical frames only — a deprecated
     *   `{type, data}` envelope is the server's no-version BC lane and is
     *   exempt even if a stale `protocol_version` rides along;
     * - a PRESENT `protocol_version` must be an integer in
     *   `[1, self::PROTOCOL_VERSION]`, else the frame is refused;
     * - an ABSENT `protocol_version` falls through accepted (pre-1 peers —
     *   the same tolerance the server's deprecated lane ships).
     *
     * Type vocabulary is deliberately NOT checked here: the server and hub
     * dispatchers key inbound handling on `type` alone, unknown types simply
     * reach no dispatch arm, and the dispatch-only `Framing::LEGACY_TYPE_ERROR`
     * is intentionally absent from the sendable vocabulary — membership is the
     * dispatcher's domain, not the envelope's. Refusal posture is a silent
     * drop (the library's `onFrameDropped` mirror): the server's
     * `PROTOCOL_VERSION_MISMATCH` reply is that carrier's own error-channel
     * arm and is not re-minted client-side (no contracts change).
     *
     * @param array<string, mixed> $message
     */
    public static function validateEnvelope(array $message): bool
    {
        if (!isset($message['type']) || !is_string($message['type'])) {
            return false;
        }

        if (!array_key_exists('data', $message) && isset($message['protocol_version'])) {
            $protocolVersion = $message['protocol_version'];

            if (
                !is_int($protocolVersion)
                || $protocolVersion < 1
                || $protocolVersion > self::PROTOCOL_VERSION
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * Build a frame string for sending via WebSocket.
     *
     * @param array<string, mixed> $payload
     */
    public static function frame(string $type, array $payload = []): string
    {
        return self::encode(array_merge(['type' => $type], $payload));
    }
}
