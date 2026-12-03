<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Msg;

use Phlix\Console\Api\Dto\Admin\ConnectionStat;
use Phlix\Console\Api\Dto\Admin\MetricBucket;
use Phlix\Console\Api\Dto\Admin\MetricsSnapshot;
use Phlix\Console\Api\Dto\Admin\RouteStat;
use SugarCraft\Core\Msg;

/**
 * The admin metrics data arrived — the AdminMetricsScreen renders its panels.
 *
 * Every payload crosses the DTO parse boundary before it is carried here: the
 * snapshot is a typed {@see MetricsSnapshot}, the series rows are
 * {@see MetricBucket}s, the connection descriptors {@see ConnectionStat}s
 * (terminal-control-neutralised strings) and route rows {@see RouteStat}s —
 * so a hostile server value can never reach the frame as raw arrays (S-admin-22).
 */
final readonly class AdminMetricsLoadedMsg implements Msg
{
    /**
     * @param list<MetricBucket>    $history
     * @param list<ConnectionStat>  $connections
     * @param list<RouteStat>       $routes
     */
    public function __construct(
        public MetricsSnapshot $snapshot,
        public array $history,
        public array $connections,
        public array $routes,
    ) {
    }
}
