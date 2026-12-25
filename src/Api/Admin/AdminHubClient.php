<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Api\Admin;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\ApiError;
use Phlix\Console\Api\AuthError;
use Phlix\Console\Api\Dto\Coerce;
use Phlix\Console\I18n\Lang;
use React\Promise\PromiseInterface;

use function React\Promise\reject;

/**
 *
 * Typed client for the hub-pairing rails on the remote-access surface
 * (pair claim-code request, pairing poll, hub unenroll), split out of
 * {@see AdminClient} (S-admin-21 part 4). Byte-identical bodies.
 *
 * These rails hang off the same `/api/v1/admin/remote` base path as the
 * relay / subdomain / port-forward toggles ({@see AdminRemoteAccessClient}):
 * the REMOTE const and the private {@see self::remoteAction()} glue travel
 * byte-ident into BOTH clients (the deliberate const-duplication precedent
 * set by the part-3 users split — each client stands alone).
 */
final class AdminHubClient
{
    use AdminRailHelpers;

    /** The base path every remote-access endpoint hangs off. */
    private const REMOTE = '/api/v1/admin/remote';

    public function __construct(
        private readonly ApiClient $api,
    ) {
    }

    /**
     * Unenroll from the hub (remove the pairing). Resolves a confirmation on a
     * 200 — the server's own `message` first, the curated catalog sentence
     * `admin.remote_access.ack_unenrolled` on a silent body [review
     * console-admin-004]; a 500 surfaces the friendly `message`.
     *
     * @return PromiseInterface<string>
     */
    public function hubUnenroll(): PromiseInterface
    {
        return $this->remoteAction('/hub/unenroll', static fn (array $resp): string => self::messageOr($resp, Lang::t('admin.remote_access.ack_unenrolled')));
    }

    /**
     * Request a new hub pairing claim code. The server initiates contact with the
     * hub and returns a short-lived claim code the operator enters on the hub
     * website to complete pairing.
     *
     * POST /api/v1/admin/remote/hub/pair → {success:true, claimCode, claimId, expiresIn}
     * or {success:false, message:'...'}
     *
     * The belt here mirrors the SERVER's pairing policy, not the plugins
     * rail's: the pair endpoint runs HubUrlPolicy::isHttpScheme and 400s a
     * scheme that is neither http:// nor https://, while cleartext http://
     * targets (the documented default for a locally hosted hub) are legal.
     * So a non-transport URL is refused LOCALLY with
     * {@see self::INVALID_URL_WARNING} before any request is sent — it could
     * only ever come back as that 400 — while http:// rides the wire and the
     * server judges it; the wizard toasts the plaintext warning on the way
     * out (S-cadmin-011 fix round).
     *
     * @param string $hubUrl     The hub base URL (e.g. https://hub.example.com)
     * @param string $serverName The friendly server name shown on the hub dashboard
     * @return PromiseInterface<array{claimCode:string,claimId:string,expiresIn:int}>
     */
    public function hubPair(string $hubUrl, string $serverName = 'Phlix Server'): PromiseInterface
    {
        $hubUrl = trim($hubUrl);
        if (!self::isTransportOperatorUrl($hubUrl)) {
            return reject(new ApiError(self::INVALID_URL_WARNING));
        }

        return $this->api->send('POST', self::REMOTE . '/hub/pair', [], [
            'hubUrl' => $hubUrl,
            'serverName' => $serverName,
        ])->then(static function (array $body): array {
            // The {success:false} case is now handled centrally in ApiClient::decode(),
            // so any 200 response reaching here is guaranteed to be successful.
            return [
                'claimCode' => Coerce::str($body['claimCode'] ?? ''),
                'claimId' => Coerce::str($body['claimId'] ?? ''),
                'expiresIn' => Coerce::int($body['expiresIn'] ?? 600),
            ];
        }, self::reThrowFriendly(...));
    }

    /**
     * Poll the server for hub pairing completion. The server stores enrollment
     * atomically the moment the hub consumes the claim, so a `paired:true` response
     * means the pairing is complete — the operator has finished the hub web flow.
     *
     * POST /api/v1/admin/remote/hub/poll → {success:true, paired:true, token, hubJwksUrl, serverId}
     *                                   or {success:false, message:'Claim is still pending.'}
     *                                   or {success:false, message:'Claim has expired.'}
     *
     * @param string $claimId The claim ID returned by hubPair()
     * @param string $hubUrl  The hub base URL (used as a fallback when not stored yet)
     * @return PromiseInterface<array{paired:bool, serverId?:string}>
     */
    public function hubPoll(string $claimId, string $hubUrl): PromiseInterface
    {
        return $this->api->send('POST', self::REMOTE . '/hub/poll', [], [
            'claimId' => $claimId,
            'hubUrl' => $hubUrl,
        ])->then(static function (array $body): array {
            // The {success:false} case is now handled centrally in ApiClient::decode(),
            // so any 200 response reaching here is guaranteed to be successful.
            // [phlix-console-admin-039] the hub answers `paired` as a JSON boolean OR a
            // legacy 'true'/'false' string — (bool)'false' is TRUE, so the flag goes
            // through Coerce::bool. `serverId` is present only when the server sends a
            // non-empty one, matching the advertised optional shape.
            $result = ['paired' => Coerce::bool($body['paired'] ?? false)];
            $serverId = Coerce::nstr($body['serverId'] ?? null);
            if ($serverId !== null) {
                $result['serverId'] = $serverId;
            }

            return $result;
        }, self::reThrowFriendly(...));
    }

    /**
     * Fire one remote-access POST and resolve a confirmation string derived from
     * the 200 body. On rejection, prefer the server's friendly `message` (carried
     * on {@see ApiError::$body}) over the generic HTTP text — the remote-access
     * failure bodies (409 / 500) put their human text in `message`, NOT `error`,
     * so {@see ApiClient::decode()} would otherwise surface "Request failed
     * (HTTP …)". An {@see AuthError} (401) is let through untouched so the screen
     * can surface a session expiry rather than a toast.
     *
     * @param \Closure(array<string,mixed>): string $confirm
     * @return PromiseInterface<string>
     */
    private function remoteAction(string $suffix, \Closure $confirm): PromiseInterface
    {
        return $this->api->send('POST', self::REMOTE . $suffix)->then(
            static fn (array $resp): string => $confirm($resp),
            self::reThrowFriendly(...),
        );
    }
}
