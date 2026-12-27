<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Config;

/**
 * Machine codes for "a local file exists but could not be honoured".
 *
 * [review console__shell #015] The data layer carries no English: a load
 * failure is a code plus its parameters, and every display seam renders the
 * sentence through Lang::t at the moment of display — in the user's locale.
 * The enum value IS the catalog key, so the code, the sentence and the
 * `phlix doctor` WARN line all name the same stable token.
 *
 * Cases and values are append-only: the value strings are wire-stable
 * identifiers — doctor output and tests cite them by name; renaming one is a
 * breaking change.
 */
enum LoadErrorCode: string
{
    /** Config file present but unreadable. Params: path. */
    case ConfigUnreadable = 'config.load.unreadable';

    /** Config file present but holds no bytes. Params: path. */
    case ConfigEmpty = 'config.load.empty';

    /** Config file present but is not valid JSON. Params: path, reason. */
    case ConfigInvalidJson = 'config.load.invalid_json';

    /** Config honoured except for type-garbage keys. Params: path, keys. */
    case ConfigIgnoredKeys = 'config.load.ignored_keys';

    /** Legacy migration held in memory; the write-back failed. Params: path, reason. */
    case ConfigMigrationWriteFailed = 'config.load.migration_write_failed';

    /**
     * Config file carries a `schema` marker higher than this client knows
     * [review console-shell-036]: the document is a newer client's shape and
     * is refused loud, never silently down-migrated. Params: path, found, known.
     */
    case ConfigSchemaTooNew = 'config.load.schema_too_new';

    /** Token file present but unreadable. Params: path. */
    case TokenUnreadable = 'token.load.unreadable';

    /** Token file present but holds no bytes. Params: path. */
    case TokenEmpty = 'token.load.empty';

    /** Token file present but is not valid JSON. Params: path, reason. */
    case TokenInvalidJson = 'token.load.invalid_json';

    /** Token file's top-level by_server entry is not a map. Params: path. */
    case TokenMalformedMap = 'token.load.malformed_map';

    /** Per-server token entries dropped as malformed [review console__shell #037]. Params: count. */
    case TokenDroppedEntries = 'token.load.dropped_entries';
}
