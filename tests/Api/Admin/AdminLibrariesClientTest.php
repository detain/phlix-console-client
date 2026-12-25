<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Api\Admin;

use Phlix\Console\Api\Admin\AdminLibrariesClient;
use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\ApiError;
use Phlix\Console\Api\Dto\Admin\DuplicateGroup;
use Phlix\Console\Api\Dto\Admin\MergeResult;
use Phlix\Console\Api\Dto\Library;
use Phlix\Console\Api\Dto\Admin\ScanJob;
use Phlix\Console\Config\TokenBundle;
use Phlix\Console\Tests\Api\FakeTransport;
use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use React\Promise\PromiseInterface;

final class AdminLibrariesClientTest extends TestCase
{
    private const BASE = 'https://srv.example';

    /** Wrap a `data` payload in the server's `{success, data, count}` envelope. */
    private function envelope(mixed $data): array
    {
        return ['success' => true, 'data' => $data, 'count' => is_array($data) ? count($data) : 1];
    }

    private function clientWith(FakeTransport $transport): AdminLibrariesClient
    {
        $api = new ApiClient(self::BASE, $transport);
        $api->setToken(new TokenBundle('access-1', 'refresh-1', 'Bearer', time() + 3600));

        return new AdminLibrariesClient($api);
    }

    // ---- libraries -----------------------------------------------------

    /** The real top-level `GET /libraries` shape (NO `{success,data}` envelope). */

    private function librariesPayload(): array
    {
        return [
            'libraries' => [
                ['id' => 'lib-1', 'name' => 'Movies', 'type' => 'movie', 'item_count' => 42],
                ['id' => 'lib-2', 'name' => 'Shows', 'type' => 'series', 'item_count' => 7],
            ],
        ];
    }

    public function testLibrariesReadsTheTopLevelLibrariesList(): void
    {
        $transport = (new FakeTransport())->json(200, $this->librariesPayload());

        $libraries = $this->await($this->clientWith($transport)->libraries());

        self::assertCount(2, $libraries);
        self::assertContainsOnlyInstancesOf(\Phlix\Console\Api\Dto\Library::class, $libraries);
        self::assertSame('Movies', $libraries[0]->name);
        self::assertSame(42, $libraries[0]->itemCount);
        self::assertSame('GET', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/libraries', $transport->requestAt(0)['url']);
    }

    public function testLibrariesIgnoresAnEnvelopeDataKey(): void
    {
        // Regression guard: a `{data:{libraries}}` wrapper must yield an EMPTY list —
        // the endpoint is TOP-LEVEL, so a re-introduced `['data']` read would fail.
        $transport = (new FakeTransport())->json(200, ['data' => $this->librariesPayload()]);

        $libraries = $this->await($this->clientWith($transport)->libraries());

        self::assertSame([], $libraries);
    }

    public function testLibrariesSkipsNonArrayRowsAndToleratesANonListPayload(): void
    {
        $transport = (new FakeTransport())->json(200, ['libraries' => 'nope']);
        self::assertSame([], $this->await($this->clientWith($transport)->libraries()));

        $transport = (new FakeTransport())->json(200, ['libraries' => [['id' => 'lib-1'], 'junk', 5]]);
        $libraries = $this->await($this->clientWith($transport)->libraries());
        self::assertCount(1, $libraries);
        self::assertSame('lib-1', $libraries[0]->id);
    }

    public function testLibrariesSendsTheBearerToken(): void
    {
        $transport = (new FakeTransport())->json(200, $this->librariesPayload());

        $this->await($this->clientWith($transport)->libraries());

        self::assertSame('Bearer access-1', $transport->requestAt(0)['headers']['Authorization'] ?? null);
    }

    public function testScanLibraryPostsTheScanPathAndResolvesTheMessageOn202(): void
    {
        // 202 is a success (the 2xx range ApiClient::send accepts).
        $transport = (new FakeTransport())->json(202, ['job_id' => 'job-1', 'status' => 'queued', 'message' => 'Library scan queued']);

        $message = $this->await($this->clientWith($transport)->scanLibrary('lib-1'));

        self::assertSame('Library scan queued', $message);
        self::assertSame('POST', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/libraries/lib-1/scan', $transport->requestAt(0)['url']);
    }

    public function testRescanLibraryPostsTheRescanPathAndResolvesTheMessage(): void
    {
        $transport = (new FakeTransport())->json(202, ['job_id' => 'job-2', 'status' => 'queued', 'message' => 'Library rescan queued']);

        $message = $this->await($this->clientWith($transport)->rescanLibrary('lib-1'));

        self::assertSame('Library rescan queued', $message);
        self::assertStringContainsString('/api/v1/libraries/lib-1/rescan', $transport->requestAt(0)['url']);
    }

    public function testMatchLibraryMetadataPostsTheMatchPathAndResolvesTheMessage(): void
    {
        $transport = (new FakeTransport())->json(202, ['job_id' => 'job-3', 'status' => 'queued', 'message' => 'Metadata match queued']);

        $message = $this->await($this->clientWith($transport)->matchLibraryMetadata('lib-1'));

        self::assertSame('Metadata match queued', $message);
        self::assertStringContainsString('/api/v1/libraries/lib-1/match-metadata', $transport->requestAt(0)['url']);
    }

    public function testScanLibraryResolvesAnEmptyMessageWhenAbsent(): void
    {
        $transport = (new FakeTransport())->json(202, ['job_id' => 'job-1', 'status' => 'queued']);

        self::assertSame('', $this->await($this->clientWith($transport)->scanLibrary('lib-1')));
    }

    public function testScanLibraryRejectsWithTheServerErrorOnA404(): void
    {
        $transport = (new FakeTransport())->json(404, ['error' => 'Library not found']);

        $error = $this->awaitError($this->clientWith($transport)->scanLibrary('nope'));

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame('Library not found', $error->getMessage());
    }

    public function testLibraryScanStatusReadsTheTopLevelScanStatus(): void
    {
        $transport = (new FakeTransport())->json(200, ['scan_status' => [
            'id' => 'job-1', 'library_id' => 'lib-1', 'type' => 'scan', 'status' => 'running',
            'items_found' => 12, 'items_added' => 3, 'items_updated' => 1, 'items_removed' => 0,
            'current_path' => '/media/movies/a.mkv',
        ]]);

        $job = $this->await($this->clientWith($transport)->libraryScanStatus('lib-1'));

        self::assertInstanceOf(\Phlix\Console\Api\Dto\Admin\ScanJob::class, $job);
        self::assertSame('running', $job->status);
        self::assertSame(12, $job->itemsFound);
        self::assertTrue($job->isActive());
        self::assertSame('GET', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/libraries/lib-1/scan-status', $transport->requestAt(0)['url']);
    }

    public function testLibraryScanStatusResolvesNullWhenNoJobYet(): void
    {
        $transport = (new FakeTransport())->json(200, ['scan_status' => null]);
        self::assertNull($this->await($this->clientWith($transport)->libraryScanStatus('lib-1')));

        // A missing key (or a non-array value) is likewise treated as "no job".
        $transport = (new FakeTransport())->json(200, []);
        self::assertNull($this->await($this->clientWith($transport)->libraryScanStatus('lib-1')));
    }

    public function testLibraryScanStatusRejectsWithTheServerErrorOnA404(): void
    {
        $transport = (new FakeTransport())->json(404, ['error' => 'Library not found']);

        $error = $this->awaitError($this->clientWith($transport)->libraryScanStatus('nope'));

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame('Library not found', $error->getMessage());
    }

    public function testLibraryScanHistoryReadsTheTopLevelHistoryListAndSendsTheLimit(): void
    {
        $transport = (new FakeTransport())->json(200, ['history' => [
            ['id' => 'job-2', 'library_id' => 'lib-1', 'type' => 'scan', 'status' => 'completed',
             'items_found' => 5, 'items_added' => 2, 'items_updated' => 0, 'items_removed' => 0,
             'completed_at' => '2026-06-26 10:00:00'],
            ['id' => 'job-1', 'library_id' => 'lib-1', 'type' => 'rescan', 'status' => 'failed',
             'items_found' => 0, 'items_added' => 0, 'items_updated' => 0, 'items_removed' => 0,
             'error' => 'boom'],
        ]]);

        $history = $this->await($this->clientWith($transport)->libraryScanHistory('lib-1', 20));

        self::assertCount(2, $history);
        self::assertContainsOnlyInstancesOf(\Phlix\Console\Api\Dto\Admin\ScanJob::class, $history);
        self::assertSame('completed', $history[0]->status);
        self::assertSame('failed', $history[1]->status);
        self::assertSame('GET', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/libraries/lib-1/scan-history', $transport->requestAt(0)['url']);
        self::assertStringContainsString('limit=20', $transport->requestAt(0)['url']);
    }

    public function testLibraryScanHistoryIgnoresAnEnvelopeDataKey(): void
    {
        // Regression guard: a `{data:{history}}` wrapper must yield an EMPTY list —
        // the endpoint is TOP-LEVEL, so a re-introduced `['data']` read would fail.
        $transport = (new FakeTransport())->json(200, ['data' => ['history' => [
            ['id' => 'job-1', 'library_id' => 'lib-1', 'type' => 'scan', 'status' => 'completed'],
        ]]]);

        self::assertSame([], $this->await($this->clientWith($transport)->libraryScanHistory('lib-1')));
    }

    public function testLibraryScanHistoryToleratesANonListPayloadAndSkipsNonArrayRows(): void
    {
        $transport = (new FakeTransport())->json(200, ['history' => 'nope']);
        self::assertSame([], $this->await($this->clientWith($transport)->libraryScanHistory('lib-1')));

        $transport = (new FakeTransport())->json(200, ['history' => [['id' => 'job-1'], 'junk', 7]]);
        $history = $this->await($this->clientWith($transport)->libraryScanHistory('lib-1'));
        self::assertCount(1, $history);
        self::assertSame('job-1', $history[0]->id);
    }

    public function testLibraryScanHistoryRejectsWithTheServerErrorOnA404(): void
    {
        $transport = (new FakeTransport())->json(404, ['error' => 'Library not found']);

        $error = $this->awaitError($this->clientWith($transport)->libraryScanHistory('nope'));

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame('Library not found', $error->getMessage());
    }

    // ---- envelope rails (S-admin-02 / phlix-console-admin-002) ----------
    //
    // Each case feeds the VERBATIM wire JSON of the owning phlix-server
    // controller and asserts the rail resolves non-empty. decode() strips
    // {success:true,data:...} centrally (src/Api/ApiClient.php), so the
    // closure body receives the UNWRAPPED payload; rails that still read
    // $body['data'] resolve silently empty — these pins convict that class.

    public function testDuplicatesRailSanitizesNestedRowsAndDropsNonArrayGroups(): void
    {
        // S-admin-22c: the duplicate rows arrive as typed DTOs, so the rail
        // test pins the boundary result — hostile non-array group entries are
        // dropped, every typed string field is neutralised, and the nested
        // item shape is no longer reachable as raw arrays.
        $transport = (new FakeTransport())->json(200, [
            'groups' => [
                'not-a-group',
                [
                    'canonical_key' => 'imdb:tt0000001',
                    'type' => 'movie',
                    'library_id' => 'lib-1',
                    'primary' => ['id' => 'm-1', 'name' => "\e[31mHellsing", 'url' => 'https://a/\e]8;;x'],
                    'duplicates' => [
                        ['id' => 'm-2', 'name' => 'Hell["escaping"]\e[0m'],
                    ],
                ],
            ],
        ]);

        $groups = $this->await($this->clientWith($transport)->duplicates('lib-1'));

        self::assertContainsOnlyInstancesOf(DuplicateGroup::class, $groups);
        self::assertCount(1, $groups, 'non-array group entries are dropped');
        self::assertSame('imdb:tt0000001', $groups[0]->canonicalKey);
        self::assertStringNotContainsString("\e", $groups[0]->primary->name, 'escape bytes never reach a typed field');
        self::assertSame('Hellsing', $groups[0]->primary->name);
        self::assertStringNotContainsString("\e", $groups[0]->duplicates[0]->name);
        self::assertSame(['m-2'], $groups[0]->duplicateIds(), 'the merge arm reads typed ids');
    }

    public function testDuplicatesRailToleratesAMissingGroupsKey(): void
    {
        $transport = (new FakeTransport())->json(200, []);

        self::assertSame([], $this->await($this->clientWith($transport)->duplicates('lib-1')));
    }

    //
    // phlix-server StatsController emits BARE {data:[...]} bodies with NO
    // success key (StatsController.php:72/:107/:134/:151) — decode() passes
    // them through, so the data key legitimately lives on the closure body.
    // These pins lock that contract so a future envelope migration cannot
    // silently re-wrap or strip these reads.

    /**
     * A client whose token has NO refresh half: retryOnAuthError() skips the
     * refresh dance and re-surfaces the 401 as an AuthError immediately, so
     * the propagation legs below exercise the real single-request path
     * (same shape as the startDlna 401 leg in AdminDlnaClientTest).
     */

    private function sessionExpiredClientWith(FakeTransport $transport): AdminLibrariesClient
    {
        $api = new ApiClient(self::BASE, $transport);
        $api->setToken(new TokenBundle('access-1', '', 'Bearer', time() + 3600));

        return new AdminLibrariesClient($api);
    }

    public function testDeleteLibrarySendsDeleteAndResolvesTheMessage(): void
    {
        $transport = (new FakeTransport())->json(200, ['message' => 'Library deleted']);

        $message = $this->await($this->clientWith($transport)->deleteLibrary('lib-7'));

        self::assertSame('Library deleted', $message);
        self::assertSame('DELETE', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/libraries/lib-7', $transport->requestAt(0)['url']);
    }

    public function testDeleteLibrarySurfacesTheServerErrorOnA404(): void
    {
        $transport = (new FakeTransport())->json(404, ['error' => 'Library not found']);

        $error = $this->awaitError($this->clientWith($transport)->deleteLibrary('lib-7'));

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame('Library not found', $error->getMessage());
        self::assertSame(404, $error->statusCode);
    }

    public function testDeleteLibraryPropagatesAnAuthErrorUntouched(): void
    {
        $transport = (new FakeTransport())->json(401, ['error' => 'Unauthorized']);

        $error = $this->awaitError($this->sessionExpiredClientWith($transport)->deleteLibrary('lib-7'));

        self::assertInstanceOf(\Phlix\Console\Api\AuthError::class, $error);
    }

    public function testLibraryMaintenanceRailsPostTheirEnqueuePathAndResolveTheMessage(): void
    {
        // The three scan-family enqueues share the private enqueue() hop: POST
        // on /api/v1/libraries/{id}/<verb> resolving the server's 202 `message`.
        $prune = (new FakeTransport())->json(202, ['job_id' => 'job-1', 'status' => 'queued', 'message' => 'Prune queued']);
        self::assertSame('Prune queued', $this->await($this->clientWith($prune)->pruneLibrary('lib-7')));
        self::assertSame('POST', $prune->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/libraries/lib-7/prune', $prune->requestAt(0)['url']);

        $meta = (new FakeTransport())->json(202, ['job_id' => 'job-2', 'status' => 'queued', 'message' => 'Metadata reset queued']);
        self::assertSame('Metadata reset queued', $this->await($this->clientWith($meta)->clearMetadata('lib-7')));
        self::assertStringContainsString('/api/v1/libraries/lib-7/clear-metadata', $meta->requestAt(0)['url']);

        $art = (new FakeTransport())->json(202, ['job_id' => 'job-3', 'status' => 'queued', 'message' => 'Artwork cache cleared']);
        self::assertSame('Artwork cache cleared', $this->await($this->clientWith($art)->clearArtwork('lib-7')));
        self::assertStringContainsString('/api/v1/libraries/lib-7/clear-artwork', $art->requestAt(0)['url']);
    }

    public function testLibraryMaintenanceRailsSurfaceTheServerErrorOnA422(): void
    {
        $transport = (new FakeTransport())->json(422, ['error' => 'A scan is already running for this library']);

        $error = $this->awaitError($this->clientWith($transport)->pruneLibrary('lib-7'));

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame('A scan is already running for this library', $error->getMessage());

        $again = (new FakeTransport())->json(422, ['error' => 'A scan is already running for this library']);

        $error = $this->awaitError($this->clientWith($again)->clearMetadata('lib-7'));

        self::assertSame('A scan is already running for this library', $error->getMessage());
    }

    public function testDeleteAllLibraryItemsSendsTheConfirmFlagAndResolvesTheMessage(): void
    {
        // LANDMINE: the wipe rail carries its confirm flag as a QUERY parameter
        // (send's third hop), not a JSON body — the server's 400
        // 'library.delete_all.confirm_required' guard depends on that spelling.
        $transport = (new FakeTransport())->json(202, ['job_id' => 'job-9', 'status' => 'queued', 'message' => 'Item deletion queued']);

        $message = $this->await($this->clientWith($transport)->deleteAllLibraryItems('lib-7'));

        self::assertSame('Item deletion queued', $message);
        self::assertSame('POST', $transport->requestAt(0)['method']);
        $url = $transport->requestAt(0)['url'];
        self::assertStringContainsString('/api/v1/libraries/lib-7/delete-all', $url);
        self::assertStringContainsString('confirm=true', $url);
    }

    public function testDeleteAllLibraryItemsPropagatesAnAuthErrorUntouched(): void
    {
        $transport = (new FakeTransport())->json(401, ['error' => 'Unauthorized']);

        $error = $this->awaitError($this->sessionExpiredClientWith($transport)->deleteAllLibraryItems('lib-7'));

        self::assertInstanceOf(\Phlix\Console\Api\AuthError::class, $error);
    }

    public function testMergePostsTheIdSetAndResolvesTheCounters(): void
    {
        $transport = (new FakeTransport())->json(200, ['moved' => 2, 'deleted' => 2]);

        $result = $this->await($this->clientWith($transport)->merge('m-1', ['m-2', 'm-3']));

        // S-cadmin-042 (finding console-admin-058): the rail resolves the
        // MergeResult DTO — no anonymous hand-indexed array leaves the client.
        self::assertInstanceOf(MergeResult::class, $result);
        self::assertSame(2, $result->moved);
        self::assertSame(2, $result->deleted);
        self::assertSame('POST', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/admin/media/merge', $transport->requestAt(0)['url']);
        self::assertSame(
            ['primary_id' => 'm-1', 'duplicate_ids' => ['m-2', 'm-3']],
            json_decode($transport->requestAt(0)['body'], true),
        );
    }

    public function testMergeSurfacesTheSameLibraryGuardOnA400(): void
    {
        $transport = (new FakeTransport())->json(400, ['error' => 'All merge items must be in the same library.']);

        $error = $this->awaitError($this->clientWith($transport)->merge('m-1', ['m-9']));

        self::assertInstanceOf(ApiError::class, $error);
        self::assertSame('All merge items must be in the same library.', $error->getMessage());
        self::assertSame(400, $error->statusCode);
    }

    public function testMergePropagatesAnAuthErrorUntouched(): void
    {
        $transport = (new FakeTransport())->json(401, ['error' => 'Unauthorized']);

        $error = $this->awaitError($this->sessionExpiredClientWith($transport)->merge('m-1', ['m-2']));

        self::assertInstanceOf(\Phlix\Console\Api\AuthError::class, $error);
    }

    public function testUpdateLibrarySendsTheTypedFieldsAsThePutBody(): void
    {
        // S-cadmin-042: the update rail takes named params (no `array $data`
        // field bag) and assembles the wire body at the boundary.
        $transport = (new FakeTransport())->json(200, ['message' => 'Library updated']);

        $client = $this->clientWith($transport);
        $message = $this->await($client->updateLibrary('lib-9', 'Movies', 'movie', ['/media/movies']));

        self::assertSame('Library updated', $message);
        self::assertSame('PUT', $transport->requestAt(0)['method']);
        self::assertStringContainsString('/api/v1/libraries/lib-9', $transport->requestAt(0)['url']);
        self::assertSame(
            ['name' => 'Movies', 'type' => 'movie', 'paths' => ['/media/movies']],
            json_decode($transport->requestAt(0)['body'], true),
        );
    }

    // ---- helpers -------------------------------------------------------

    private function await(PromiseInterface $promise, float $timeout = 2.0): mixed
    {
        $state = ['done' => false, 'value' => null, 'error' => null];
        $promise->then(
            function ($value) use (&$state): void {
                $state['value'] = $value;
                $state['done'] = true;
                Loop::stop();
            },
            function ($error) use (&$state): void {
                $state['error'] = $error;
                $state['done'] = true;
                Loop::stop();
            },
        );

        if (!$state['done']) {
            $timer = Loop::addTimer($timeout, static fn () => Loop::stop());
            Loop::run();
            Loop::cancelTimer($timer);
        }

        if ($state['error'] !== null) {
            throw $state['error'];
        }

        return $state['value'];
    }

    private function awaitError(PromiseInterface $promise): \Throwable
    {
        try {
            $this->await($promise);
        } catch (\Throwable $e) {
            return $e;
        }

        self::fail('expected the promise to reject');
    }
}
