<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Msg;

use Phlix\Console\Ui\Bytes;
use SugarCraft\Core\Msg;

/**
 * Download completed successfully.
 *
 * Grammar exception [S-msg-13]: the `Complete` suffix is kept pending the
 * owner download-UX decision; allowlisted in the S-msg-18 catalog harness
 * grammar arm.
 */
final readonly class DownloadCompleteMsg implements Msg
{
    public function __construct(
        /** The media item id */
        public string $mediaId,
        /** The full path where the file was saved */
        public string $filepath,
        /** The filename */
        public string $filename,
        /** File size in bytes */
        public int $size,
    ) {
    }

    /**
     * Get human-readable size string.
     *
     * Delegates to the house byte formatter so the complete-toast prints the
     * same IEC labels as every other renderer (the old private ladder mixed
     * 1024-steps with decimal SI names, so a small size printed the wrong
     * unit suffix).
     */
    public function sizeFormatted(): string
    {
        return Bytes::human($this->size);
    }
}
