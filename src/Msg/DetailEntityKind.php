<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Msg;

/**
 * What kind of entity an {@see OpenDetailMsg} asks the App to open.
 *
 * The three members mirror the routing words the open-command family
 * historically spelled as free-form strings: 'media' (the default detail
 * push), 'playlist' and 'collection' (the two list screens' container rows,
 * the same server entity reached from either [S-console-once-14]). The enum
 * makes the set total so the App's dispatch match names every case with no
 * silent default — a playlist/collection id can no longer fall through to
 * the media-detail fetch [S-msg-007]. Producers are all internal screens
 * that name a case directly, so unlike {@see ShufflePlayMode} there is no
 * wire string to parse and no fromWire() boundary arm.
 */
enum DetailEntityKind: string
{
    case Media = 'media';
    case Playlist = 'playlist';
    case Collection = 'collection';
}
