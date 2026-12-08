<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Api\Admin;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\ApiError;
use Phlix\Console\Api\Dto\Admin\DlnaServerStatus;
use React\Promise\PromiseInterface;

/**
 *
 * Typed client for the admin DLNA-server rails (status, start and stop),
 * split out of {@see AdminClient} (S-admin-21 part 3). Byte-identical bodies.
 */
final class AdminDlnaClient
{
    use AdminRailHelpers;

    /** The base path every DLNA-server endpoint hangs off. */
    private const DLNA = '/api/v1/admin/dlna';

    public function __construct(
        private readonly ApiClient $api,
    ) {
    }

    // ---- DLNA server ---------------------------------------------------

    /**
     * Fetch the DLNA media-server status. Like the users / plugins endpoints
     * (and UNLIKE the dashboard / backup / settings), the
     * {@see \Phlix\Server\Http\Controllers\Admin\AdminDlnaServerController}
     * returns its payload at the TOP LEVEL with NO `{success, data}` envelope, so
     * the status is read straight from `$body` (not `$body['data']`). A
     * `{data:{...}}` wrapper therefore yields the tolerant not-configured default.
     *
     * @return PromiseInterface<DlnaServerStatus>
     */
    public function dlnaStatus(): PromiseInterface
    {
        return $this->api->send('GET', self::DLNA . '/status')
            ->then(static fn (array $body): DlnaServerStatus => DlnaServerStatus::fromArray($body));
    }

    /**
     * Start the DLNA server. Resolves a confirmation string on a 200; on a 409
     * (not configured / already running) or 500 the failure body carries the
     * human text in `message`, NOT `error`, so {@see ApiClient::decode()} would
     * surface the generic "Request failed (HTTP …)". This maps the
     * {@see ApiError::$body}['message'] back onto the rejection so the screen
     * toasts e.g. "DLNA server is already running".
     *
     * @return PromiseInterface<string>
     */
    public function startDlna(): PromiseInterface
    {
        return $this->dlnaAction('/start', 'DLNA server started');
    }

    /**
     * Stop the DLNA server. Resolves a confirmation string on a 200; on a 409
     * (not configured / not running) or 500 the friendly `message` is surfaced
     * (see {@see startDlna()} for the message-not-error landmine).
     *
     * @return PromiseInterface<string>
     */
    public function stopDlna(): PromiseInterface
    {
        return $this->dlnaAction('/stop', 'DLNA server stopped');
    }

    /**
     * Fire one DLNA start/stop POST and resolve the given confirmation string.
     * On rejection, prefer the server's friendly `message` (carried on the
     * {@see ApiError::$body}) over the generic HTTP message — the start/stop
     * failure bodies put their human text in `message`, not `error`.
     *
     * @return PromiseInterface<string>
     */
    private function dlnaAction(string $suffix, string $confirmation): PromiseInterface
    {
        return $this->api->send('POST', self::DLNA . $suffix)->then(
            static fn (array $resp): string => $confirmation,
            self::reThrowFriendly(...),
        );
    }
}
