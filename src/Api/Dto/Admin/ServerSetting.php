<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Api\Dto\Admin;

use Phlix\Console\Api\Dto\Coerce;

/**
 * One server setting (one key of `GET /api/v1/admin/settings` →
 * `{success, data:{settings, overridden, types, meta, secretStatus}}`). The
 * {@see \Phlix\Server\Http\Controllers\Admin\AdminSettingsController} IS enveloped
 * (admin envelopes are per-controller), so the maps live under `data`.
 *
 * The effective $value (a config default merged with any DB override) arrives
 * loosely typed; {@see fromParts()} renders it to a stable {@see $displayValue}
 * string so the DTO never carries `mixed` (PHPStan-clean) and the screen can
 * pre-fill an edit field directly. The authoritative {@see $type} (one of
 * `bool|int|float|string|json`) drives both the render and the edit coercion;
 * {@see $overridden} flags keys with a DB override.
 *
 * Display belt (review phlix-console-admin-053, widened by review
 * console-admin-003): the server replaces schema-flagged secrets with its
 * sentinel on GET and answers with an authoritative `secretStatus` map, but a
 * secret-valued key shipped WITHOUT that flag would otherwise render in
 * plaintext. {@see $secretNamed} is the OR of two legs: the server's wire flag
 * (the key appears in `secretStatus`, consumed by
 * {@see ServerSettings::fromArray()}) and the key-name heuristic over
 * {@see SECRET_NAME_FRAGMENTS} as the fallback belt. {@see maskedDisplay()} is
 * the table's value: masked by default, revealed only through the screen's
 * explicit edit affordance (which keeps reading the true {@see $displayValue}).
 * This is a display belt, not a write gate — {@see $secretNamed} never gates
 * what is PUT.
 *
 * Immutable.
 */
final readonly class ServerSetting
{
    /** Table mask for a {@see $secretNamed} key (the AdminPluginDetailScreen::SECRET_MASK glyph). */
    public const MASK = '••••••';

    /**
     * Case-insensitive substrings that mark a key name secret-ish.
     *
     * Mirrors the server SSOT `Phlix\Plugins\SettingsMasker::SECRET_NAME_FRAGMENTS`
     * byte-for-byte (review console-admin-003): the drift-pin laws in
     * {@see \Phlix\Console\Tests\Api\Dto\Admin\ServerSettingTest}
     * reddens if either side moves alone. Deliberately narrow on the
     * false-POSITIVE side's cost: a false positive merely hides a value behind
     * the mask until the explicit edit reveals it, never blocks an edit.
     *
     * @var list<string>
     */
    public const SECRET_NAME_FRAGMENTS = [
        'secret',
        'password',
        'passwd',
        'token',
        'api_key',
        'apikey',
        'credential',
        'private_key',
        'access_key',
    ];

    /**
     * Whether this key is treated as secret: true when the server's wire
     * `secretStatus` map names it (the authoritative leg, review
     * console-admin-003) OR its key NAME matches {@see SECRET_NAME_FRAGMENTS}
     * (the fallback belt for an unflagged secret).
     */
    public bool $secretNamed;

    public function __construct(
        public string $key,
        public string $displayValue,
        public string $type,
        public bool $overridden,
        public bool $secretFlagged = false,
    ) {
        $this->secretNamed = $secretFlagged || self::keyLooksSecret($key);
    }

    /**
     * Build a setting from its raw effective value, rendering $value to a
     * display string per $type: a bool → `'true'`/`'false'`, a json array →
     * compact `json_encode`, any other scalar → its string cast, null → `''`.
     *
     * $secretFlagged is the server's authoritative `secretStatus` verdict for
     * this key (review console-admin-003); the default `false` keeps the
     * name-heuristic belt alone.
     */
    public static function fromParts(string $key, mixed $value, string $type, bool $overridden, bool $secretFlagged = false): self
    {
        return new self($key, self::render($value), $type, $overridden, $secretFlagged);
    }

    /**
     * Render a loosely-typed effective value to a stable display string.
     *
     * Every arm neutralises at ingest (C22 law): the settings screen prefills
     * this string into a sugar-forms `Input::withValue()`, and Input carries NO
     * render-boundary sanitizer (review console__tuispec, M-CONSOLE-33__r1
     * reproduced control sequences landing verbatim through `Input::view()`).
     * The json arm deep-sanitises the structure BEFORE encoding so the result
     * is both inert terminal text and valid JSON for the editor round-trip.
     */
    private static function render(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_array($value)) {
            return (string) json_encode(Coerce::sanitizedTree($value));
        }
        if (is_scalar($value)) {
            return Coerce::str($value);
        }

        return '';
    }

    /** Whether this setting is edited via an immediate toggle (a bool key). */
    public function isBool(): bool
    {
        return $this->type === 'bool';
    }

    /** The boolean reading of a bool key's current display value. */
    public function boolValue(): bool
    {
        return $this->displayValue === 'true';
    }

    /**
     * The Value-column text: the mask for a {@see $secretNamed} key, the true
     * {@see $displayValue} otherwise. An unset (empty) value stays empty so the
     * screen renders its em dash — mirroring the server posture where an unset
     * secret is shown as unset, not masked.
     */
    public function maskedDisplay(): string
    {
        return $this->secretNamed ? self::MASK : $this->displayValue;
    }

    /** Whether the key name contains a secret-ish fragment (case-insensitive). */
    private static function keyLooksSecret(string $key): bool
    {
        $name = strtolower($key);
        foreach (self::SECRET_NAME_FRAGMENTS as $marker) {
            if (str_contains($name, $marker)) {
                return true;
            }
        }

        return false;
    }
}
