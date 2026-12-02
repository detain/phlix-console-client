<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Msg;

use SugarCraft\Core\Msg;

/**
 * Carries the raw recommendation rows from the API to the screen.
 *
 * Plain value object per docs/dev/client-console.md Step 2: no screen
 * references, no update policy. The coercion of rows to cards is applied
 * screen-side by RecommendationsScreen::withLoaded().
 */
final readonly class RecommendationsLoadedMsg implements Msg
{
    /**
     * @param list<array<string, mixed>> $recommendations
     */
    public function __construct(
        public array $recommendations,
    ) {
    }
}
