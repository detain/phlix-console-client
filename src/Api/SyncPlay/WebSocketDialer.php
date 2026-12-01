<?php

declare(strict_types=1);

namespace Phlix\Console\Api\SyncPlay;

use InvalidArgumentException;
use Workerman\Connection\AsyncTcpConnection;

/**
 * The single seam that turns a canonical `ws(s)://` URL into a constructed
 * (not yet dialled) Workerman client socket.
 *
 * Why the seam exists: the pinned Workerman v5.2.2 ships NO
 * `Protocols\Wss` class. `AsyncTcpConnection::__construct()` maps a URL
 * scheme to EITHER a built-in transport (`BUILD_IN_TRANSPORTS` =
 * tcp/udp/unix/ssl/sslv2/sslv3/tls, AsyncTcpConnection.php:58-68) OR a
 * `\Workerman\Protocols\{Ucfirst(scheme)}` framing class (:212-224).
 * `ws` resolves to `Protocols\Ws`; `wss` finds no class and the
 * constructor throws `RuntimeException("class \Protocols\Wss not
 * exist")` — every `https:`-based syncplay/relay dial died at
 * construction, before a socket existed.
 *
 * The vendor's sanctioned TLS-websocket form splits the two layers the
 * URL encodes:
 *  - framing: the `ws` scheme stays, so `Protocols\Ws` is chosen, and
 *  - crypto:  the PUBLIC `$transport` property (:87) is set to `'ssl'`
 *    BEFORE `connect()`. Construction never dials (:233 only stores the
 *    context); `connect()` opens a plain `tcp://` async socket with the
 *    stream context applied (:289-292) and `checkConnection()` upgrades
 *    the established stream via `doSslHandshake()` when
 *    `transport === 'ssl'` (:476-478 → TcpConnection.php:924).
 *
 * Call sites keep emitting canonical `wss://` URLs — the correct wire
 * notation, pinned by the URL-builder tests; only this construction
 * step translates it into the vendor's two-layer form.
 */
final class WebSocketDialer
{
    /**
     * Build — without dialling — the client socket for a canonical ws(s):// URL.
     *
     * Production passes no `$sslOptions`: peer verification stays ON and
     * `peer_name` pins the URL host — the bare form for IPv6 literals (the
     * SAN spelling), which are also the one case SNI stays off (RFC 6066);
     * for hostnames and IPv4 the name doubles as the SNI name. A test harness
     * dialing a self-signed loopback listener loosens trust HERE only — the
     * construction path itself is never bypassed.
     *
     * @param array<string, mixed> $sslOptions extra stream-context `ssl` options
     *
     * @throws \RuntimeException when no Workerman event pump is installed
     *         (fail-loud stopguard; see {@see WorkermanEventBridge::pumpOrThrow()})
     * @throws InvalidArgumentException when the URL is not a ws(s):// URL with a
     *         host, or the host is a malformed bracketed IPv6 literal
     */
    public static function dial(string $url, array $sslOptions = []): AsyncTcpConnection
    {
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        $host = parse_url($url, PHP_URL_HOST);

        if (($scheme !== 'ws' && $scheme !== 'wss') || !is_string($host) || $host === '') {
            throw new InvalidArgumentException(
                sprintf('WebSocketDialer requires a ws(s):// URL with a host, got "%s"', $url),
            );
        }

        // parse_url() never validates IPv6 and it keeps the brackets in the
        // host — "[::1]" for a literal, "[garage]" for garbage. A bracketed
        // host is therefore an IPv6 literal claim to parse at the boundary:
        // refuse the malformed form as the deterministic argument error it is,
        // still ahead of the environment precondition (the pump guard).
        $peerName = $host;
        $sniEnabled = true;
        if (str_starts_with($host, '[')) {
            // Strict bracket parse: exactly one wrap, no brackets inside.
            // trim() would silently strip the surplus from "[[::1]]",
            // "[::1]]" or "[[::1" and let their valid-looking cores pass
            // filter_var, so the shape is checked before the address.
            if (
                preg_match('/^\[(?P<addr>[^\[\]]+)\]$/', $host, $matches) !== 1 ||
                filter_var($matches['addr'], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false
            ) {
                throw new InvalidArgumentException(
                    sprintf('WebSocketDialer received a malformed IPv6 literal host, got "%s"', $url),
                );
            }

            // TLS identity for an IP literal must be canonicalized, not
            // copied: the dialled URI keeps the brackets ("tcp://[::1]:port"
            // is the stream syntax the vendor hands to stream_socket_client
            // verbatim), but peer_name takes the bare address — certificate
            // SANs store IPs unbracketed, so a bracketed peer_name can never
            // match and wss to an IPv6 literal verified closed
            // (phlix-console-playback-071). SNI stays off (RFC 6066 bars IP
            // literals from server_name); the name check still rides
            // peer_name against the SAN.
            $peerName = $matches['addr'];
            $sniEnabled = false;
        }

        // Deterministic argument error first, environment precondition second:
        // fail loud BEFORE handing out a socket that would only TypeError at
        // connect(). Workerman client sockets resolve their loop from
        // Worker::$globalEvent, which interactive boot installs via the React
        // bridge and the watch command installs as a Select.
        WorkermanEventBridge::pumpOrThrow();

        if ($scheme === 'ws') {
            return new AsyncTcpConnection($url);
        }

        // Swap the scheme to `ws` so the vendor picks Protocols\Ws
        // framing, then arm the crypto transport on the same socket.
        $connection = new AsyncTcpConnection(
            'ws://' . substr($url, strlen($scheme) + 3),
            ['ssl' => array_merge(
                ['SNI_enabled' => $sniEnabled, 'peer_name' => $peerName],
                $sslOptions,
            )],
        );
        $connection->transport = 'ssl';

        return $connection;
    }
}
