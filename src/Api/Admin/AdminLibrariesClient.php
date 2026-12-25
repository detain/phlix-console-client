<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Api\Admin;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\Dto\Admin\DuplicateGroup;
use Phlix\Console\Api\Dto\Admin\MergeResult;
use Phlix\Console\Api\Dto\Library;
use Phlix\Console\Api\Dto\Admin\ScanJob;
use Phlix\Console\Api\Dto\Coerce;
use React\Promise\PromiseInterface;

/**
 *
 * Typed client for the admin library rails (listing, scan orchestration,
 * CRUD, clears and the delete-all sweep) plus the duplicate-detection and
 * merge surface, split out of {@see AdminClient} (S-admin-21 part 3).
 * Byte-identical bodies.
 *
 * The two library base-path consts are NOT collapsible: the duplicate rail
 * is registered under the admin-prefixed group while the other rails
 * genuinely live under the plain one ({@see AdminClient} class docblock).
 */
final class AdminLibrariesClient
{
    use AdminRailHelpers;

    /** The base path every library endpoint hangs off. */
    private const LIBRARIES = '/api/v1/libraries';

    /**
     * The base path for the ADMIN-prefixed library rails (S405). Distinct from
     * {@see self::LIBRARIES}: the duplicate-detection rail is registered under
     * `/api/v1/admin/libraries`, while the other library rails this client
     * calls genuinely live under `/api/v1/libraries` — the two bases must not
     * be collapsed into one const.
     */
    private const ADMIN_LIBRARIES = '/api/v1/admin/libraries';

    public function __construct(
        private readonly ApiClient $api,
    ) {
    }

    // ---- libraries -----------------------------------------------------

    /**
     * List the media libraries (each row + the router-added `item_count`). Like
     * the users / plugins endpoints (and UNLIKE the dashboard / backup / settings),
     * {@see \Phlix\Server\Http\Controllers\LibraryController} returns its payload at
     * the TOP LEVEL with NO `{success, data}` envelope, so the list is read straight
     * from `$body['libraries']`. A non-list payload yields an empty list.
     *
     * @return PromiseInterface<list<Library>>
     */
    public function libraries(): PromiseInterface
    {
        return $this->api->send('GET', self::LIBRARIES)->then(static function (array $body): array {
            return self::mapList(
                $body['libraries'] ?? null,
                static fn (array $row): Library => Library::fromArray($row),
            );
        });
    }

    /**
     * Enqueue a scan of a library (add new items). The server returns 202 with
     * `{job_id, status, message}`; this resolves the `message`. Rejects with the
     * server `error` on 404 (the {@see \Phlix\Console\Api\ApiError} carries it as
     * the exception message).
     *
     * @return PromiseInterface<string>
     */
    public function scanLibrary(string $id): PromiseInterface
    {
        return $this->enqueue('/' . rawurlencode($id) . '/scan');
    }

    /**
     * Enqueue a rescan of a library — DESTRUCTIVE-ish: purges then rescans. The
     * server returns 202 with `{job_id, status, message}`; this resolves the
     * `message`. Rejects with the server `error` on 404.
     *
     * @return PromiseInterface<string>
     */
    public function rescanLibrary(string $id): PromiseInterface
    {
        return $this->enqueue('/' . rawurlencode($id) . '/rescan');
    }

    /**
     * Enqueue a metadata re-match of a library (reuses the scan-job queue, so
     * scan-status shows its progress too). The server returns 202 with
     * `{job_id, status, message}`; this resolves the `message`. Rejects with the
     * server `error` on 404.
     *
     * @return PromiseInterface<string>
     */
    public function matchLibraryMetadata(string $id): PromiseInterface
    {
        return $this->enqueue('/' . rawurlencode($id) . '/match-metadata');
    }

    /**
     * Fetch a library's latest scan-job status. Read TOP-LEVEL from
     * `$body['scan_status']`; a null (or non-array) value means no job has run yet
     * and resolves null. Rejects (via {@see ApiClient::send()}) on a non-2xx.
     *
     * @return PromiseInterface<?ScanJob>
     */
    public function libraryScanStatus(string $id): PromiseInterface
    {
        return $this->api->send('GET', self::LIBRARIES . '/' . rawurlencode($id) . '/scan-status')
            ->then(static function (array $body): ?ScanJob {
                $status = $body['scan_status'] ?? null;

                return is_array($status) ? ScanJob::fromArray($status) : null;
            });
    }

    /**
     * Fetch a library's recent scan-job history (newest first; the server clamps
     * `limit` to `[1,100]`, default 20). Read TOP-LEVEL from `$body['history']` via
     * {@see mapList} — like the other LibraryController endpoints there is NO
     * `{success, data}` envelope, so a `{data:{history}}` wrapper yields an empty
     * list. The rows are the SAME shape as scan-status, so each is mapped to a
     * {@see ScanJob}. Rejects (via {@see ApiClient::send()}) with the server `error`
     * on a 404.
     *
     * @return PromiseInterface<list<ScanJob>>
     */
    public function libraryScanHistory(string $id, int $limit = 20): PromiseInterface
    {
        return $this->api->send('GET', self::LIBRARIES . '/' . rawurlencode($id) . '/scan-history', ['limit' => $limit])
            ->then(static function (array $body): array {
                return self::mapList(
                    $body['history'] ?? null,
                    static fn (array $row): ScanJob => ScanJob::fromArray($row),
                );
            });
    }

    /**
     * Fire one scan-enqueue POST (scan / rescan / match-metadata) and resolve the
     * server `message`. The server returns 202 (a success in the 2xx range that
     * {@see ApiClient::send()} accepts); a non-2xx rejects with the server `error`.
     *
     * @return PromiseInterface<string>
     */
    private function enqueue(string $suffix): PromiseInterface
    {
        return $this->api->send('POST', self::LIBRARIES . $suffix)
            ->then(static fn (array $resp): string => Coerce::str($resp['message'] ?? ''));
    }

    /**
     * Create a new library. The server returns 201 with `{library_id, job_id,
     * status, message}`; this resolves the `message`. Rejects with the server
     * `error` on validation failure (400) or 404.
     *
     * @param string                $name       The library name
     * @param string                $type       One of MediaItemType::validLibraryTypes()
     * @param list<string>          $paths      One or more filesystem paths to scan
     * @param array<string, mixed>  $options    Optional library options
     * @return PromiseInterface<string>
     */
    public function createLibrary(string $name, string $type, array $paths, array $options = []): PromiseInterface
    {
        return $this->api->send('POST', self::LIBRARIES, [], [
            'name' => $name,
            'type' => $type,
            'paths' => $paths,
            'options' => $options,
        ])->then(static fn (array $resp): string => Coerce::str($resp['message'] ?? ''));
    }

    /**
     * Update an existing library. The server returns 200 with `{message}`; this
     * resolves the `message`. Rejects with the server `error` on 400/404.
     *
     * S-cadmin-042 (finding console-admin-058) retired the `array $data` field
     * bag: the ONLY caller (the update form) always sends the full triple, so
     * the partial-update shape the docblock advertised was a fiction the wire
     * never exercised — the three fields are named parameters now and the body
     * is assembled here, at the boundary that owns the wire spelling.
     *
     * @param string       $id    The library UUID
     * @param string       $name  The new library name
     * @param string       $type  One of MediaItemType::validLibraryTypes()
     * @param list<string> $paths One or more filesystem paths to scan
     * @return PromiseInterface<string>
     */
    public function updateLibrary(string $id, string $name, string $type, array $paths): PromiseInterface
    {
        return $this->api->send('PUT', self::LIBRARIES . '/' . rawurlencode($id), [], [
            'name' => $name,
            'type' => $type,
            'paths' => $paths,
        ])
            ->then(static fn (array $resp): string => Coerce::str($resp['message'] ?? ''));
    }

    /**
     * Delete a library and all its items. The server returns 200 with `{message}`;
     * this resolves the `message`. Rejects with the server `error` on 404.
     *
     * @return PromiseInterface<string>
     */
    public function deleteLibrary(string $id): PromiseInterface
    {
        return $this->api->send('DELETE', self::LIBRARIES . '/' . rawurlencode($id))
            ->then(static fn (array $resp): string => Coerce::str($resp['message'] ?? ''));
    }

    /**
     * Enqueue a prune of a library (drop items whose files are gone). The server
     * returns 202 with `{job_id, status, message}`; this resolves the `message`.
     *
     * @return PromiseInterface<string>
     */
    public function pruneLibrary(string $id): PromiseInterface
    {
        return $this->enqueue('/' . rawurlencode($id) . '/prune');
    }

    /**
     * Enqueue a metadata reset for a library (strip fetched metadata, keep items).
     * The server returns 202 with `{job_id, status, message}`; this resolves the
     * `message`.
     *
     * @return PromiseInterface<string>
     */
    public function clearMetadata(string $id): PromiseInterface
    {
        return $this->enqueue('/' . rawurlencode($id) . '/clear-metadata');
    }

    /**
     * Enqueue an artwork-cache purge for a library (free disk; re-downloads on next
     * match). The server returns 202 with `{job_id, status, message}`; this
     * resolves the `message`.
     *
     * @return PromiseInterface<string>
     */
    public function clearArtwork(string $id): PromiseInterface
    {
        return $this->enqueue('/' . rawurlencode($id) . '/clear-artwork');
    }

    /**
     * Enqueue a DESTRUCTIVE full item wipe for a library (remove every item, keeping
     * the library row). Requires `confirm=true` in the request body. The server
     * returns 202 with `{job_id, status, message}`; this resolves the `message`.
     * Without confirm it returns 400 with `library.delete_all.confirm_required`.
     *
     * @return PromiseInterface<string>
     */
    public function deleteAllLibraryItems(string $id): PromiseInterface
    {
        return $this->api->send('POST', self::LIBRARIES . '/' . rawurlencode($id) . '/delete-all', ['confirm' => 'true'])
            ->then(static fn (array $resp): string => Coerce::str($resp['message'] ?? ''));
    }
    // ---- duplicates & merge --------------------------------------------

    /**
     * Fetch the duplicate groups for one library. Each group carries a
     * designated primary + a list of duplicate items, all hydrated from
     * `media_items` with an added `descendant_count`. Groups with fewer than
     * two members are excluded. An empty library yields `{groups: []}` (200,
     * not 404). The controller returns data at the TOP LEVEL with NO
     * `{success, data}` envelope (admin envelopes are per-controller), so
     * the list is read straight from `$body['groups']`. S-admin-22c closes
     * the family's typed-consumption swap: the rows arrive as
     * {@see DuplicateGroup} DTOs, so every scalar (and the nested
     * primary/duplicate item fields) is sanitized at the {@see Coerce}
     * boundary and the screens read typed fields with no per-key
     * archaeology; non-array group rows are dropped whole.
     *
     * @return PromiseInterface<list<DuplicateGroup>>
     */
    public function duplicates(string $libraryId): PromiseInterface
    {
        return $this->api->send('GET', self::ADMIN_LIBRARIES . '/' . rawurlencode($libraryId) . '/duplicates')
            ->then(static fn (array $body): array => DuplicateGroup::listFromArray($body['groups'] ?? null));
    }

    /**
     * Apply a merge: re-parent every duplicate's children onto the primary
     * and delete the empty duplicate shells. The POST body is
     * `{primary_id, duplicate_ids[]}`; the response is `{moved, deleted}`.
     * Merge is destructive — the server validates all items are in the same
     * library and of the same type before mutating anything.
     *
     * @param list<string> $duplicateIds
     * @return PromiseInterface<MergeResult>
     */
    public function merge(string $primaryId, array $duplicateIds): PromiseInterface
    {
        return $this->api->send('POST', '/api/v1/admin/media/merge', [], [
            'primary_id' => $primaryId,
            'duplicate_ids' => $duplicateIds,
        ])->then(static fn (array $body): MergeResult => MergeResult::fromArray($body));
    }
}
