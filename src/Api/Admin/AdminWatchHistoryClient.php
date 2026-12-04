<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Api\Admin;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\Dto\Admin\WatchHistoryEntry;
use React\Promise\PromiseInterface;

/**
  * Typed client for the admin watch-history rail, split out of
 * {@see AdminClient} (S-admin-21). Byte-identical body; the URL stays the
 * controller literal it was before the split.
 */
final class AdminWatchHistoryClient
{
    use AdminRailHelpers;

    public function __construct(
        private readonly ApiClient $api,
    ) {
    }

    /**
     * Fetch recent watch-history rows across all users. Supports filtering by
     * userId; the server clamps limit to [1, 200] (default 50). The controller
     * returns an enveloped `{success: true, data: [...], count: N}` response;
     * {@see \Phlix\Console\Api\ApiClient::decode()} strips it, so the closure
     * receives the row list directly as `$body` (the count is discarded).
     *
     * @return PromiseInterface<list<WatchHistoryEntry>>
     */
    public function watchHistory(?string $userId = null, int $limit = 50): PromiseInterface
    {
        $query = ['limit' => $limit];
        if ($userId !== null) {
            $query['userId'] = $userId;
        }

        return $this->api->send('GET', '/api/v1/admin/watch-history', $query)
            ->then(static function (array $body): array {
                return self::mapList(
                    $body,
                    static fn (array $row): WatchHistoryEntry => WatchHistoryEntry::fromArray($row),
                );
            });
    }
}
