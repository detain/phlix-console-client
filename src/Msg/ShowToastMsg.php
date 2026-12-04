<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Msg;

use SugarCraft\Core\Msg;
use SugarCraft\Toast\ToastType;

/**
 * Ask the App to surface a toast notification. Any screen (or the App itself)
 * emits this via {@see \SugarCraft\Core\Cmd::send()}; the App owns the single
 * toast host so notifications float above whatever screen is on top.
 *
 * Use the named constructors so callers needn't import {@see ToastType}.
 *
 * Property-name convention exception [S-msg-14]: this is the ONE message in
 * the non-admin set that keeps `$message` — it carries the toast text, not an
 * error reason, so the repo-wide one-word-per-concept law (marker/mediaId/
 * reason, see .claude/rules/msg-property-names.md) deliberately excludes it.
 * Allowlisted in the S-msg-18 harness.
 */
final readonly class ShowToastMsg implements Msg
{
    public function __construct(
        public ToastType $type,
        public string $message,
    ) {
    }

    public static function error(string $message): self
    {
        return new self(ToastType::Error, $message);
    }

    public static function warning(string $message): self
    {
        return new self(ToastType::Warning, $message);
    }

    public static function info(string $message): self
    {
        return new self(ToastType::Info, $message);
    }

    public static function success(string $message): self
    {
        return new self(ToastType::Success, $message);
    }
}
