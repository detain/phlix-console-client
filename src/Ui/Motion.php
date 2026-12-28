<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Ui;

/**
 * Motion opt-out. Animation (the loading-skeleton shimmer) is disabled when the
 * environment sets `NO_MOTION` or `PHLIX_NO_ANIMATION` to any non-empty value
 * other than `0`/`false`/`no`/`off`, or when the config file carries
 * `"no_motion": true` — the persisted twin of the env pair, passed in by the
 * caller that owns the Config (the App shimmer gate). When disabled the
 * skeleton renders a static (phase-0) placeholder and the App never arms the
 * shimmer tick.
 *
 * Kept local with a pointer [review console-shell-034, UPSTREAM-008]: the
 * env-gate half is a registered lift candidate, L-3 in
 * docs/dev/upstream-lifts.md — the day it lands in the vendor this
 * class becomes a thin adapter. The `no_motion` config twin is app policy and
 * stays here either way.
 */
final class Motion
{
    private const VARIABLES = ['NO_MOTION', 'PHLIX_NO_ANIMATION'];

    /**
     * True when animation is allowed: the config-file opt-out must be false and
     * each env opt-out variable unset or set to a value trimming to one of
     * `''`, `0`, `false`, `no` or `off` (case-insensitive) — so
     * `NO_MOTION=false` still animates, while `no_motion: true` in
     * config.json never does [finding phlix-console-shell-029].
     *
     * @param bool $configNoMotion the Config `no_motion` value; the file knob
     *                             outranks the env pair (an explicit persisted
     *                             refusal is never overridden by ambient env)
     */
    public static function enabled(bool $configNoMotion = false): bool
    {
        if ($configNoMotion) {
            return false;
        }

        foreach (self::VARIABLES as $name) {
            $value = $_SERVER[$name] ?? getenv($name);
            if (!is_string($value)) {
                continue;
            }
            if (!in_array(strtolower(trim($value)), ['', '0', 'false', 'no', 'off'], true)) {
                return false;
            }
        }

        return true;
    }
}
