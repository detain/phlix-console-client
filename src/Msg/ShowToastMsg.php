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

    /**
     * Join a one-line sentence into a warning toast (or mint the toast when
     * there is none): two warnings dispatched in the same frame land in the
     * same toast slot and the second would clobber the first
     * [review console__shell #047], so same-frame disclosures arrive through
     * here. A null/blank line is a no-op; the joined message keeps the
     * existing type and stacks the sentences one per line (the toast host
     * breaks paragraphs on newlines). [S-shell-10 user-visible leg; the body
     * moved here from App::appended() with the revocation-drain extraction,
     * S-shell-026.]
     *
     * @return ($toast is null ? ?self : self)
     */
    public static function appended(?self $toast, ?string $line): ?self
    {
        if ($line === null || $line === '') {
            return $toast;
        }

        return $toast === null
            ? self::warning($line)
            : new self($toast->type, $toast->message . "\n" . $line);
    }
}
