<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\I18n;

/**
 * Localizes SyncPlay wire error codes into user-facing messages.
 *
 * Doctrine: error-code-first. The stable `error_code` on a server
 * `syncplay_error` frame selects the catalog string; the server's English
 * `message` is a log-surface detail only — an unrecognized code writes it
 * to the log and still renders the generic localized line, so no raw
 * server prose reaches the display [S-playback-41, finding
 * phlix-console-playback-012].
 */
final class SyncPlayErrors
{
    /**
     * Server error codes (phlix-server SyncPlayManager / MessageHandler
     * sendError literals) mapped to catalog keys.
     *
     * Wave-2 dotted twins: the server flip replaces the coarse SCREAMING
     * carriers below with the dotted codes reserved by the contracts
     * registry (@phlix/contracts src/errors.ts SYNCPLAY_ERROR_CODE_TWINS —
     * syncplay.create_failed / syncplay.join_failed / syncplay.leave_failed
     * twin CREATE_FAILED / JOIN_FAILED / LEAVE_FAILED). A twin is the same
     * failure as its carrier, so both wire codes resolve to the same
     * catalog key: two codes, one key, byte-identical text before and
     * after the flip. The SCREAMING entries stay mapped for older servers
     * that still emit them.
     *
     * Inner-path specializations: the five dotted codes the createGroup /
     * joinGroup / enqueue paths return beneath the carriers (srv SyncPlayManager
     * :621 group_limit_reached, :702 group_not_found, :741 invalid_password,
     * :745 group_full, :1230 queue_limit_exceeded LIVE since srv 7baa398a —
     * forwarded verbatim by the `?? ` wraps at :1588 /
     * :1627) un-wrap a coarse carrier into a precise reason, so each gets
     * its own catalog key instead of the carrier text. Before this mapping
     * they were unknown codes and rendered the server's English prose via
     * the debug fallback; texts mirror the roku catalogs byte-for-locale.
     *
     * Client-generated terminal codes: 'reconnect_exhausted' is emitted by
     * SyncPlayService::attemptReconnect() when the dial ladder dies — it is
     * NOT a wire error code (contracts stays untouched) and must still map,
     * or its precise reason would collapse into the generic unknown-error
     * line [phlix-console-playback-017].
     */
    private const CODE_KEYS = [
        'NOT_AUTHENTICATED' => 'syncplay.not_authenticated',
        'NOT_IN_GROUP' => 'syncplay.not_in_group',
        'NOT_HOST' => 'syncplay.not_host',
        'UNKNOWN_MESSAGE' => 'syncplay.unknown_message',
        'HANDLER_ERROR' => 'syncplay.handler_error',
        'PROTOCOL_VERSION_MISMATCH' => 'syncplay.protocol_version_mismatch',
        'INVALID_NEW_HOST' => 'syncplay.invalid_new_host',
        'MEMBER_NOT_FOUND' => 'syncplay.member_not_found',
        'SAME_HOST' => 'syncplay.same_host',
        'CREATE_FAILED' => 'syncplay.create_failed',
        'JOIN_FAILED' => 'syncplay.join_failed',
        'LEAVE_FAILED' => 'syncplay.leave_failed',
        'syncplay.create_failed' => 'syncplay.create_failed',
        'syncplay.join_failed' => 'syncplay.join_failed',
        'syncplay.leave_failed' => 'syncplay.leave_failed',
        'syncplay.group_limit_reached' => 'syncplay.group_limit_reached',
        'syncplay.group_not_found' => 'syncplay.group_not_found',
        'syncplay.invalid_password' => 'syncplay.invalid_password',
        'syncplay.group_full' => 'syncplay.group_full',
        'syncplay.queue_limit_exceeded' => 'syncplay.queue_limit_exceeded',
        'reconnect_exhausted' => 'syncplay.reconnect_exhausted',
    ];

    /**
     * Resolve user-facing text for a wire error.
     *
     * Fallback chain: known code → localized catalog string; anything
     * else → the raw code/message pair is written to the log and the
     * generic localized line is returned. The former unknown-code
     * passthrough (server English straight to the screen) is closed
     * [S-playback-41, finding phlix-console-playback-012].
     */
    public static function localize(string $code, string $message): string
    {
        $key = self::CODE_KEYS[$code] ?? null;

        if ($key !== null) {
            return Lang::t($key);
        }

        error_log('phlix-syncplay: unrecognized error code ' . $code . ' message: ' . $message);

        return Lang::t('syncplay.unknown_error');
    }
}
