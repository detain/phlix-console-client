<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Api\Dto;

use SugarCraft\Core\Util\Sanitize;

/**
 * Defensive coercion helpers for mapping loosely-typed server JSON into
 * strict readonly DTOs.
 *
 * The phlix-server shapes numbers as ints or numeric strings depending on the
 * code path, omits keys, and (for raw metadata_json) can carry actors as either
 * plain strings or `{name: ...}` objects. These helpers normalise all of that
 * so a DTO constructor always receives the declared type.
 *
 * String fields additionally pass the terminal-injection boundary: server-
 * sourced text is run through {@see Sanitize::untrustedForDisplay()} (ESC/CSI/
 * OSC sequences, raw and UTF-8-encoded C1, DEL, stray C0; CR mapped to LF) so
 * a hostile media title, room name, or genre can never paint control sequences
 * into the frame-diff renderer, an overlay, or a toast. Downstream code is
 * trusted text by construction — the app's OWN styling is applied after this
 * point, never inside server values.
 *
 * @internal
 */
final class Coerce
{
    /**
     * Coerce a scalar to a sanitized display string, falling back to $default
     * for non-scalars (the default is app-authored text, trusted as-is).
     */
    public static function str(mixed $value, string $default = ''): string
    {
        return is_scalar($value) ? Sanitize::untrustedForDisplay((string) $value) : $default;
    }

    /**
     * Coerce to a non-empty sanitized string, or null when absent/empty/
     * non-scalar — including text that neutralises to nothing (a pure control
     * payload is absent text, not hostile text).
     */
    public static function nstr(mixed $value): ?string
    {
        if ($value === null || $value === '' || !is_scalar($value)) {
            return null;
        }

        $string = Sanitize::untrustedForDisplay((string) $value);

        return $string === '' ? null : $string;
    }

    /**
     * Coerce a numeric value to int, or null when absent, non-numeric, or too
     * large to live in an int. Non-finite and out-of-range numerics never reach
     * the (int) cast, which folds them silently: (int)'1e400' and (int)NAN are
     * 0 on this build, (int)1e30 wraps to garbage, and a float holding exactly
     * 2^63 (what json_decode yields for an integer over PHP_INT_MAX) casts to
     * PHP_INT_MIN. Absent is the honest answer for a number that cannot fit.
     * The rounding of the range test is float-wide, so a string spelling
     * PHP_INT_MAX itself still coerces exactly (its float form sits on, not
     * past, the boundary).
     */
    public static function nint(mixed $value): ?int
    {
        if ($value === null || $value === '' || !is_numeric($value)) {
            return null;
        }

        if (is_int($value)) {
            return $value;
        }

        $number = (float) $value;
        if (!is_finite($number) || $number < (float) PHP_INT_MIN || $number > (float) PHP_INT_MAX) {
            return null;
        }

        if (is_float($value) && $number >= (float) PHP_INT_MAX) {
            // (float)PHP_INT_MAX rounds up to 2^63, one past the int range;
            // only a float-typed value can actually sit on it (an integral
            // string saturates instead), and casting it wraps to PHP_INT_MIN.
            return null;
        }

        return (int) $value;
    }

    /**
     * Coerce to int with a default (server sends 0|1, "0"|"1"). Booleans are
     * not numeric and take the default — use {@see bool()} for truthy
     * encodings.
     */
    public static function int(mixed $value, int $default = 0): int
    {
        return self::nint($value) ?? $default;
    }

    /**
     * Multiply two ints, saturating at the int boundary instead of silently
     * promoting to float. Plain `*` overflows into a float, which TypeErrors
     * on a strict-typed int property write and renders into JSON as
     * scientific notation ("1.0E+25") — poison for device wire values like
     * DLNA position ticks. The guard compares the operands against the
     * boundary quotient, so no intermediate ever leaves the int range and
     * the saturation direction is total (zero factors return early).
     */
    public static function clampedMul(int $value, int $factor): int
    {
        if ($value === 0 || $factor === 0) {
            return 0;
        }

        if ($factor === PHP_INT_MIN) {
            // The one factor the quotient guard below cannot see: abs() of
            // PHP_INT_MIN overflows to float and intdiv() rejects a float
            // divisor under strict types. A factor of PHP_INT_MIN multiplies
            // in range only for value === 1 (the exact product PHP_INT_MIN);
            // every other product saturates by the sign of the true value,
            // the same direction the generic rule below applies.
            return $value < 0 ? PHP_INT_MAX : PHP_INT_MIN;
        }

        // |value| * |factor| stays in range exactly while |value| fits under
        // the int ceiling divided by the factor magnitude.
        $limit = intdiv(PHP_INT_MAX, abs($factor));

        if (abs($value) <= $limit) {
            return $value * $factor;
        }

        return (($value > 0) === ($factor > 0)) ? PHP_INT_MAX : PHP_INT_MIN;
    }

    /**
     * Add two ints, saturating at the int boundary instead of silently
     * promoting to float (the overflow companion to {@see clampedMul()}):
     * a seek delta applied to a saturated position stays a real int.
     * The boundary test is phrased as a difference ($a against MAX - $b),
     * which cannot itself overflow for the sign it guards.
     */
    public static function clampedAdd(int $a, int $b): int
    {
        if ($b > 0 && $a > PHP_INT_MAX - $b) {
            return PHP_INT_MAX;
        }

        if ($b < 0 && $a < PHP_INT_MIN - $b) {
            return PHP_INT_MIN;
        }

        return $a + $b;
    }

    /**
     * Coerce a numeric value to float, or null when absent, non-numeric, or
     * non-finite. is_numeric() is true for the INF/-INF/NAN floats themselves
     * and for exponent strings like '1e400' that the (float) cast folds to
     * INF, so without the gate a hostile server number reaches renderers as
     * a value json_encode rejects and sprintf prints as "INF". Absent is the
     * honest answer for a number that cannot be painted — the float twin of
     * the {@see nint()} non-finite guard.
     */
    public static function nfloat(mixed $value): ?float
    {
        if ($value === null || $value === '' || !is_numeric($value)) {
            return null;
        }

        $number = (float) $value;

        return is_finite($number) ? $number : null;
    }

    /**
     * Coerce a numeric value to float with a default (e.g. marker seconds).
     * Non-finite numerics take the default — the same gate as
     * {@see nfloat()}, so a screen renderer cannot receive INF.
     */
    public static function float(mixed $value, float $default = 0.0): float
    {
        return self::nfloat($value) ?? $default;
    }

    /** Coerce assorted truthy encodings (bool, 0|1, "0"|"1", "true") to bool. */
    public static function bool(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_numeric($value)) {
            return (int) $value !== 0;
        }

        return $value === 'true' || $value === 'yes';
    }

    /**
     * Neutralise every string leaf (and string key) of a loosely-typed
     * structure at ingest — the json-arm companion to {@see str()}.
     *
     * `json_encode` escapes control bytes below 0x20 as `\uXXXX` text (NUL
     * included, as `\u0000`) but leaves DEL (0x7F) verbatim, and rejects
     * malformed UTF-8 outright (returning false), so a raw
     * `(string) json_encode($value)` of server data is NOT a safe display
     * string. Walking the structure through this helper before encoding
     * means the result is inert terminal text AND valid JSON — the settings
     * editor round-trips it without type drift on non-string leaves (ints,
     * bools, nulls pass through untouched).
     *
     * @param mixed $value
     * @return mixed the same shape with every string run through {@see str()}
     */
    public static function sanitizedTree(mixed $value): mixed
    {
        if (is_array($value)) {
            $out = [];
            foreach ($value as $key => $item) {
                $out[is_string($key) ? self::str($key) : $key] = self::sanitizedTree($item);
            }

            return $out;
        }

        return is_string($value) ? self::str($value) : $value;
    }

    /**
     * Coerce a value to a list of non-empty strings (e.g. genres, paths).
     *
     * @return list<string>
     */
    public static function stringList(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        $out = [];
        foreach ($value as $item) {
            $string = self::nstr($item);
            if ($string !== null) {
                $out[] = $string;
            }
        }

        return $out;
    }

    /**
     * Normalise an actors value that may be a list of plain names or of
     * `{name: ...}` objects (the TMDB-shaped metadata) into flat names.
     *
     * @return list<string>
     */
    public static function actorNames(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        $out = [];
        foreach ($value as $item) {
            if (is_array($item)) {
                $name = self::nstr($item['name'] ?? null);
                if ($name !== null) {
                    $out[] = $name;
                }
                continue;
            }
            $name = self::nstr($item);
            if ($name !== null) {
                $out[] = $name;
            }
        }

        return $out;
    }

    /**
     * Normalise a cast value from the shaped API response into CastMember DTOs.
     * Returns null when the input is absent/empty to match the API shape.
     *
     * @param mixed $value
     * @return list<CastMember>|null
     */
    public static function castList(mixed $value): ?array
    {
        if (!is_array($value) || $value === []) {
            return null;
        }

        $out = [];
        foreach ($value as $item) {
            if (!is_array($item)) {
                continue;
            }
            $name = self::nstr($item['name'] ?? null);
            if ($name === null) {
                continue;
            }
            $out[] = new CastMember(
                name: $name,
                role: self::nstr($item['role'] ?? null),
                profileUrl: self::nstr($item['profile_url'] ?? null),
            );
        }

        return $out;
    }

    /**
     * Normalise a crew value from the shaped API response into CrewMember DTOs.
     * Returns null when the input is absent/empty to match the API shape.
     *
     * @param mixed $value
     * @return list<CrewMember>|null
     */
    public static function crewList(mixed $value): ?array
    {
        if (!is_array($value) || $value === []) {
            return null;
        }

        $out = [];
        foreach ($value as $item) {
            if (!is_array($item)) {
                continue;
            }
            $name = self::nstr($item['name'] ?? null);
            if ($name === null) {
                continue;
            }
            $out[] = new CrewMember(
                name: $name,
                job: self::nstr($item['job'] ?? null),
                profileUrl: self::nstr($item['profile_url'] ?? null),
            );
        }

        return $out;
    }

    /**
     * Coerce to an associative array, or [] when absent/non-array.
     *
     * @return array<string,mixed>
     */
    public static function map(mixed $value): array
    {
        return is_array($value) ? $value : [];
    }

    /**
     * map() + sanitizedTree() in one step for wire rows: an associative
     * payload is sanitized leaf-by-leaf and stays array<string,mixed> for
     * static analysis (the shape-preserving walk loses its key type through
     * the generic mixed-in/mixed-out helper otherwise).
     *
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    public static function sanitizedMap(array $row): array
    {
        /** @var array<string,mixed> $clean */
        $clean = self::sanitizedTree($row);

        return $clean;
    }
}
