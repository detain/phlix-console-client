<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Msg;

use SugarCraft\Core\Msg;

/**
 * A grid cell's poster finished rendering; attach it to the card at $index.
 *
 * The $generation tags the poster with the fetch generation its producer
 * dispatched it under, so a screen mid-supersession (a new query applied while
 * this load was in flight) can refuse the stale art instead of painting it onto
 * a fresh card [phlix-console-screens-025].
 *
 * It is a required, non-nullable int [phlix-console-msg-008]. Every producer of
 * this carrier lives in a generation-tracking screen and already knows the
 * sweep's generation at dispatch time, so a tag could only ever be left out by
 * accident — and the consumer's "no tag means current" reading made that
 * accident fail OPEN: the untagged poster painted the new query's card and
 * poisoned the keep-set with its digest. The parameter sits ahead of the
 * optional overlay pair (the PhotoImageLoadedMsg shape) so the requirement
 * costs no implicit-required deprecation and `imageId`/`digest` keep their
 * documented defaults.
 */
final readonly class GridPosterLoadedMsg implements Msg
{
    public function __construct(
        public int $index,
        public string $marker,
        public int $generation,
        public ?int $imageId = null,
        public ?string $digest = null,
    ) {
    }
}
