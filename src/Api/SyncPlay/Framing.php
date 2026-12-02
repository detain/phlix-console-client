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
 */
final class Framing
{
    /**
     * Encode a message object into a JSON wire format.
     *
     * @param array<string, mixed> $message
     */
    public static function encode(array $message): string
    {
        $message['protocol_version'] = Messages::PROTOCOL_VERSION;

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
     *   `[1, Messages::PROTOCOL_VERSION]`, else the frame is refused;
     * - an ABSENT `protocol_version` falls through accepted (pre-1 peers —
     *   the same tolerance the server's deprecated lane ships).
     *
     * Type vocabulary is deliberately NOT checked here: the server and hub
     * dispatchers key inbound handling on `type` alone, unknown types simply
     * reach no dispatch arm, and the dispatch-only `Messages::LEGACY_TYPE_ERROR`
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
                || $protocolVersion > Messages::PROTOCOL_VERSION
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
