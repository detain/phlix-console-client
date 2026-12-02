<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Msg;

use SugarCraft\Core\Msg;

/**
 * Carries the id of a dismissed recommendation for optimistic UI update.
 *
 * Plain value object per docs/dev/client-console.md Step 2: no screen
 * references, no update policy. The filter-and-clamp policy is applied
 * screen-side by RecommendationsScreen::withDismissed().
 */
final readonly class RecommendationDismissedMsg implements Msg
{
    public function __construct(
        public string $mediaItemId,
    ) {
    }
}
