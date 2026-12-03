<?php

/**
 * This file is part of the Phlix project.
 *
 * (c) Joe Huss <detain@interserver.net>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Phlix\Console\Download;

/**
 * A live byte counter for one in-flight download. [step S-console-once-16]
 *
 * The transfer legs run on the event-loop thread and are the sole writers;
 * the render loop only samples, so a plain mutable holder is the whole
 * concurrency story — no locks, no queue. The monotonic guard exists because
 * a redirect leg re-opens the stream with a fresh receive counter: bytes may
 * legitimately stop growing, but a reported total that shrank behind the
 * current reading would make the screen lie.
 *
 * Not thread-safe by design: this client has exactly one loop thread, and a
 * terminal or a new press resets the holder from the same thread.
 */
final class DownloadProgress
{
    private int $bytes = 0;

    private ?int $totalBytes = null;

    /**
     * Record the newest reading. A reading below the current byte count is
     * dropped (the counter never walks backwards on screen).
     */
    public function report(int $receivedBytes, ?int $declaredTotalBytes): void
    {
        if ($receivedBytes < $this->bytes) {
            return;
        }

        $this->bytes = $receivedBytes;
        $this->totalBytes = $declaredTotalBytes;
    }

    /** Forget everything: a fresh transfer starts its own accounting. */
    public function reset(): void
    {
        $this->bytes = 0;
        $this->totalBytes = null;
    }

    public function bytes(): int
    {
        return $this->bytes;
    }

    public function totalBytes(): ?int
    {
        return $this->totalBytes;
    }
}
