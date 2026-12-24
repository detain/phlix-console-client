<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Api\Hub;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\ApiError;
use Phlix\Console\Api\AuthError;
use Phlix\Console\Api\Dto\Coerce;
use React\Promise\PromiseInterface;

use function React\Promise\reject;
use function React\Promise\resolve;

/**
 * The typed client for the hub's federation, sharing, and invite-link surfaces,
 * layered over {@see ApiClient::send()} (the public authed-JSON seam). One method
 * per surface returns a `PromiseInterface<Dto>`; later surfaces add sibling methods.
 *
 * The App holds NO HubClient field — it is built locally in the App's
 * hub-section handler from the shared {@see ApiClient} (mirroring the
 * BooksStore-built-locally pattern), so hub code needs no constructor wiring.
 */
final class HubClient
{
    /**
     * The base path every invite-link endpoint hangs off. Scope note: every
     * rail on this class is HUB-ONLY — on a connection known to be a plain
     * server (declared via {@see ApiClient::setHubConnection()} or learned
     * from a 404 on a hub-marker list route) the rails short-circuit with an
     * honest empty answer instead of paying a 404 round-trip
     * [phlix-console-once-058]. The dial sites themselves are unchanged.
     */
    private const INVITE_LINKS = '/api/v1/me/invite-links';

    /** The base path every federation endpoint hangs off. */
    private const FEDERATION = '/api/v1/me/federation';

    public function __construct(
        private readonly ApiClient $api,
    ) {
    }

    // ---- shared-with-me -------------------------------------------------

    /**
     * List the incoming federation share offers — libraries other hubs have
     * offered to this account, awaiting `accept`/`reject` [review
     * console__uxdesign C1]. The list is deliberately the SAME resource family
     * as the answer verbs below: the first cut listed `/api/v1/me/shares`
     * (already-materialized shares keyed by `share_id`) but answered
     * `/library-shares/incoming/{id}` (pending offers keyed by `id`), so no id
     * this screen ever displayed could be accepted from the real hub. The
     * federation controller returns data at the TOP LEVEL with NO `{success,
     * data}` envelope, so the list is read straight from
     * `$body['incoming_offers']`. A non-list payload yields an empty list.
     *
     * Alias law (phlix-console-api-028): this method and
     * {@see federationSharesIncoming()} are the two public ALIASES of ONE
     * resource — both fold through the single {@see incomingOfferRows()}
     * kernel, so key names and row mapping can no longer drift between them.
     * The two physical `send` sites are deliberate: the GateScanner
     * HUB_TUPLES law counts the hub partition per-PATH and pins both GET
     * verbs on this path (tests/Unit/Api/GateScanner.php), so neither alias
     * delegates to the other at the call level.
     *
     * @return PromiseInterface<list<array<string, mixed>>>
     */
    public function sharedWithMe(): PromiseInterface
    {
        return $this->guardAndCall(
            'sharedWithMe',
            fn (): PromiseInterface => $this->api
                ->send('GET', self::FEDERATION . '/library-shares/incoming')
                ->then(static fn (array $body): array => self::incomingOfferRows($body))
                ->otherwise(fn (\Throwable $error): never => $this->api->noteMissingHubRoute($error)),
            static fn (): PromiseInterface => resolve([]),
        );
    }

    // ---- invite links ----------------------------------------------------

    /**
     * List the invite links created by the current user.
     * The invite-link controller returns data at the TOP LEVEL with NO
     * `{success, data}` envelope, so the list is read straight from
     * `$body['invite_links']` — the controller's own snake_case key [review
     * console__uxdesign C1: the first cut read a fabricated `inviteLinks` key
     * that the hub never sends, so the list parsed empty forever]. A non-list
     * payload yields an empty list.
     *
     * @return PromiseInterface<list<array<string, mixed>>>
     */
    public function inviteLinks(): PromiseInterface
    {
        return $this->guardAndCall(
            'inviteLinks',
            fn (): PromiseInterface => $this->api->send('GET', self::INVITE_LINKS)
                ->then(static fn (array $body): array => self::mapList($body['invite_links'] ?? null))
                ->otherwise(fn (\Throwable $error): never => $this->api->noteMissingHubRoute($error)),
            static fn (): PromiseInterface => resolve([]),
        );
    }

    /**
     * The hub servers this user has access to — the pool the invite-create
     * endpoint's required `server_id` is drawn from. Rides
     * {@see \Phlix\Console\Api\ApiClient::myServers()} (the single canonical
     * send site for `GET /api/v1/me/servers` — GateScanner HUB_TUPLES law);
     * rows pass through as the hub's camelCase ServerInfoDto payloads, whose
     * `serverId` is the UUID {@see createInvite()} must carry.
     *
     * Hub-only rail [phlix-console-once-058]: off a connection known to be a
     * plain server this short-circuits to an empty list through the guard in
     * {@see \Phlix\Console\Api\ApiClient::myServers()} — no 404 round-trip.
     *
     * @return PromiseInterface<list<array<string, mixed>>>
     */
    public function servers(): PromiseInterface
    {
        return $this->api->myServers();
    }

    /**
     * Create a new invite link for a hub-registered server. The body is
     * `{server_id, expires_in?}` — the hub REQUIRES a non-empty `server_id`
     * and answers 400 `missing_server_id` without it [review w01L2console
     * C1: the first cut posted `{label, expires_in_seconds?}`, a fabricated
     * contract — the hub never reads `label`, and its expiry key is
     * `expires_in`, not `expires_in_seconds`. Estate second source: phlix-ui
     * src/api/invite-links.ts `CreateInviteLinkInput`]. The omitted
     * `expires_in` falls back to the hub's shipped default expiry;
     * permission/max_uses/library_id ride the hub-side defaults
     * ('read'/1/all-libraries).
     * On 201 the server returns the created link FLAT at the top level
     * (`{url, token, expires_at, id, permission, max_uses, library_id}` — the
     * plaintext token rides ONLY this response; listed links carry its hash),
     * and this resolves that row as a map [review console__uxdesign C1: the
     * first cut narrated an `{inviteLink: {...}}` wrapper that does not exist
     * and discarded the response, letting the screen fabricate an empty link].
     * Rejects with the server `error` on a 400 (missing_server_id/validation)
     * — the {@see \Phlix\Console\Api\ApiError} carries it as the exception
     * message.
     *
     * The row is hub-controlled text (url and token ride to the screen via
     * InviteLinkCreatedMsg): every string key and leaf passes
     * {@see \Phlix\Console\Api\Dto\Coerce::sanitizedMap()} HERE, at the wire
     * boundary, in the same call shape {@see self::mapList()} pins for hub
     * list rows — consumers treat the row as trusted display text and never
     * re-sanitize [review console-api-008].
     *
     * @return PromiseInterface<array<string, mixed>>
     */
    public function createInvite(string $serverId, ?int $expiresInSeconds = null): PromiseInterface
    {
        return $this->guardAndCall(
            'createInvite',
            function () use ($serverId, $expiresInSeconds): PromiseInterface {
                $body = ['server_id' => $serverId];
                if ($expiresInSeconds !== null) {
                    $body['expires_in'] = $expiresInSeconds;
                }

                return $this->api->send('POST', self::INVITE_LINKS, [], $body)
                    ->then(static fn (array $resp): array => Coerce::sanitizedMap(Coerce::map($resp)));
            },
            static fn (): PromiseInterface => reject(
                new ApiError('The hub invite-link endpoint is unreachable on a server-origin connection', 0),
            ),
        );
    }

    /**
     * Revoke (delete) an invite link by id. The hub answers 204 with NO body,
     * so this resolves an empty string on success (the value is discarded —
     * the screen re-reads the server-owned list); rejects with the server
     * `error` on 404.
     *
     * Void semantics (phlix-console-api-028): the hub's success body carries
     * no `message` on this route, so the resolved string is ALWAYS '' — the
     * promise settle itself is the signal, and the `Coerce::str` read exists
     * only to tolerate a hypothetical future body without a type break.
     *
     * @return PromiseInterface<string>
     */
    public function revokeInvite(string $id): PromiseInterface
    {
        return $this->guardAndCall(
            'revokeInvite',
            fn (): PromiseInterface => $this->api->send('DELETE', self::INVITE_LINKS . '/' . rawurlencode($id))
                ->then(static fn (array $resp): string => Coerce::str($resp['message'] ?? '')),
            static fn (): PromiseInterface => reject(
                new ApiError('The hub invite-link endpoint is unreachable on a server-origin connection', 0),
            ),
        );
    }

    // ---- federation shares -----------------------------------------------

    /**
     * List the outgoing federation library shares (libraries this hub has
     * shared with other federation peers). The federation controller returns
     * data at the TOP LEVEL with NO `{success, data}` envelope, so the list is
     * read straight from `$body['outgoing_shares']` — the controller's own key
     * (hub FederationController::getOutgoingShares) [review console__uxdesign
     * C2: the first cut parsed a stale `$body['outgoing']` the hub never sends,
     * so the screen's list was forever-empty against the real wire]. Rows carry
     * `id`, `library_id`, `library_name`, `peer_id`, `permission`, `status`,
     * `shared_at`, `revoked_at`. A non-list payload yields an empty list.
     *
     * @return PromiseInterface<list<array<string, mixed>>>
     */
    public function federationSharesOutgoing(): PromiseInterface
    {
        return $this->guardAndCall(
            'federationSharesOutgoing',
            fn (): PromiseInterface => $this->api->send('GET', self::FEDERATION . '/library-shares/outgoing')
                ->then(static fn (array $body): array => self::mapList($body['outgoing_shares'] ?? null))
                ->otherwise(fn (\Throwable $error): never => $this->api->noteMissingHubRoute($error)),
            static fn (): PromiseInterface => resolve([]),
        );
    }

    /**
     * List the incoming federation library offers (libraries other federation
     * peers have offered to this hub, pending acceptance). Same top-level law:
     * the list is read straight from `$body['incoming_offers']` — the key
     * getIncomingOffers actually emits [review console__uxdesign C2: the stale
     * `$body['incoming']` read parsed nothing] — and it is the resource the
     * accept/reject verbs answer, keyed by `id`. A non-list payload yields an
     * empty list.
     *
     * Alias law (phlix-console-api-028): the twin of
     * {@see sharedWithMe()} — both fold through the single
     * {@see incomingOfferRows()} kernel so the two public names can never
     * drift on one wire resource; the pair of physical `send` sites is the
     * GateScanner per-path HUB_TUPLES law (see {@see sharedWithMe()}).
     *
     * @return PromiseInterface<list<array<string, mixed>>>
     */
    public function federationSharesIncoming(): PromiseInterface
    {
        return $this->guardAndCall(
            'federationSharesIncoming',
            fn (): PromiseInterface => $this->api->send('GET', self::FEDERATION . '/library-shares/incoming')
                ->then(static fn (array $body): array => self::incomingOfferRows($body))
                ->otherwise(fn (\Throwable $error): never => $this->api->noteMissingHubRoute($error)),
            static fn (): PromiseInterface => resolve([]),
        );
    }

    /**
     * Accept an incoming federation library offer. The hub's success body is
     * the offer row itself — `{id, status: 'accepted', accepted_by}` — it
     * carries NO `message` key, so this resolves an empty string and the
     * screen discards the value (the list is re-read from the hub) [review
     * w01L2console m1: the old docblock narrated a `message` resolution and a
     * "400 already accepted/rejected" rejection the hub never sends].
     * Rejects with the server `error`: 409 `offer_already_responded` on an
     * already-answered offer, 404 `offer_not_found` on an unknown id (hub
     * FederationController acceptIncomingOffer).
     *
     * Void semantics (phlix-console-api-028): with no `message` in any
     * success body, the resolved string here is ALWAYS '' — the promise
     * settle is the signal; the `Coerce::str` read only future-proofs the
     * type against a body the hub does not send today.
     *
     * @return PromiseInterface<string>
     */
    public function acceptShare(string $id): PromiseInterface
    {
        return $this->guardAndCall(
            'acceptShare',
            fn (): PromiseInterface => $this->api
                ->send('POST', self::FEDERATION . '/library-shares/incoming/' . rawurlencode($id) . '/accept')
                ->then(static fn (array $resp): string => Coerce::str($resp['message'] ?? '')),
            static fn (): PromiseInterface => reject(
                new ApiError('The hub federation endpoint is unreachable on a server-origin connection', 0),
            ),
        );
    }

    /**
     * Reject an incoming federation library offer. Same wire truth as
     * {@see acceptShare()}: the success body is `{id, status: 'rejected',
     * accepted_by}` (no `message`; the resolved value is discarded), and the
     * rejections are 409 `offer_already_responded` / 404 `offer_not_found`.
     *
     * Void semantics (phlix-console-api-028): the resolved string is ALWAYS
     * '' for the same reason as {@see acceptShare()}.
     *
     * @return PromiseInterface<string>
     */
    public function rejectShare(string $id): PromiseInterface
    {
        return $this->guardAndCall(
            'rejectShare',
            fn (): PromiseInterface => $this->api
                ->send('POST', self::FEDERATION . '/library-shares/incoming/' . rawurlencode($id) . '/reject')
                ->then(static fn (array $resp): string => Coerce::str($resp['message'] ?? '')),
            static fn (): PromiseInterface => reject(
                new ApiError('The hub federation endpoint is unreachable on a server-origin connection', 0),
            ),
        );
    }

    /**
     * Revoke (delete) an outgoing federation library share by id. Hub truth
     * (FederationController::revokeOutgoingShare): success is 204 with NO body,
     * so this always resolves the empty string — the screen supplies its own
     * sentence. Rejects with the server `error` text: 404 `share_not_found` on
     * an unknown id; a 400 `missing_share_id` is unreachable from here since the
     * id comes from the row itself.
     *
     * Void semantics (phlix-console-api-028): consistent with
     * {@see revokeInvite()} — a 204 success resolves the always-'' string;
     * the settle is the signal.
     *
     * @return PromiseInterface<string>
     */
    public function removeShare(string $id): PromiseInterface
    {
        return $this->guardAndCall(
            'removeShare',
            fn (): PromiseInterface => $this->api->send('DELETE', self::FEDERATION . '/library-shares/outgoing/' . rawurlencode($id))
                ->then(static fn (array $resp): string => Coerce::str($resp['message'] ?? '')),
            static fn (): PromiseInterface => reject(
                new ApiError('The hub federation endpoint is unreachable on a server-origin connection', 0),
            ),
        );
    }

    // ---- helpers --------------------------------------------------------

    /**
     * The single hubRailsBlocked preamble for every rail on this class
     * (phlix-console-api-047): read the latch once, disclose through
     * {@see ApiClient::warnHubOnly()}, and hand back either the rail's honest
     * off-hub answer or its real dial. The nine rails used to repeat the
     * four-line preamble verbatim, so a guard change could drift across the
     * class; now the latch is consulted in exactly one place. The dials stay
     * physical per rail on purpose — the GateScanner HUB_TUPLES census counts
     * `send` sites per path.
     *
     * @template T
     * @param \Closure(): PromiseInterface<T> $call    The rail's real dial.
     * @param \Closure(): PromiseInterface<T> $blocked The honest off-hub answer.
     * @return PromiseInterface<T>
     */
    private function guardAndCall(string $rail, \Closure $call, \Closure $blocked): PromiseInterface
    {
        if ($this->api->hubRailsBlocked()) {
            $this->api->warnHubOnly($rail);

            return $blocked();
        }

        return $call();
    }

    /**
     * Map a mixed hub list payload to a list of row maps — THE ingest
     * boundary for every hub list this client surfaces.
     *
     * Row guard (phlix-console-api-011): a hub payload that is a list at the
     * top but carries non-array entries (`["ok", 42, null, {...}]` — a
     * degraded/partial upstream) used to TypeError inside the identity
     * mapper; non-array rows are now skipped, the well-formed rows still
     * map. A null/non-array payload yields an empty list (tolerance on
     * malformed responses).
     *
     * Coerce path (phlix-console-api-031): rows fold through
     * {@see Coerce::map()} + {@see Coerce::sanitizedTree()} instead of the
     * bespoke per-call mapper the first cut threaded — one house boundary
     * for key-shape and leaf safety, matching every other DTO in this repo.
     *
     * Sanitize ownership (phlix-console-api-039): INGEST OWNS LEAF SAFETY.
     * Hub list rows carry peer-controlled text (library names, peer ids,
     * host labels) that reaches the screen via these rows; sanitizing every
     * string leaf AND key HERE means downstream consumers treat hub list
     * rows as trusted display text and never re-sanitize (double-escaping
     * was the divergence this decision kills). Terminal control sequences
     * are stripped once, at the wire boundary.
     *
     * @param mixed $list
     * @return list<array<string, mixed>>
     */
    private static function mapList(mixed $list): array
    {
        if (!is_array($list)) {
            return [];
        }

        $rows = [];
        foreach ($list as $row) {
            if (!is_array($row)) {
                continue;
            }
            $rows[] = Coerce::sanitizedMap(Coerce::map($row));
        }

        return $rows;
    }

    /**
     * The single parse kernel behind BOTH public aliases of the incoming-
     * offers resource — {@see sharedWithMe()} and
     * {@see federationSharesIncoming()} (phlix-console-api-028 twin fold).
     * Key selection and row mapping live HERE only, so the two names cannot
     * drift; the aliases keep separate physical `send` sites on purpose
     * because the GateScanner HUB_TUPLES census pins both GET verbs on the
     * one path.
     *
     * @return list<array<string, mixed>>
     * @param array<array-key, mixed> $body
     */
    private static function incomingOfferRows(array $body): array
    {
        return self::mapList($body['incoming_offers'] ?? null);
    }
}
