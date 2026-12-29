<?php

declare(strict_types=1);

namespace Phlix\Console\Api\SyncPlay;

use InvalidArgumentException;
use Phlix\Console\Api\BrowserTransport;
use Phlix\Console\Async\WorkermanEventBridge;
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
 *
 * Promotion seat (review console-playback-045, S-playback-037): this
 * ceremony — URL admission, the never-loosen TLS ctx, the auth carrier —
 * belongs upstream in sugar-ws-rpc (which already owns the URL grammar as
 * `WsUrl`), and phlix-server's `Hub/RelayConsumer` and phlix-hub's
 * `Federation/FederationPeerManager` each hand-roll a drifted copy of it.
 * The promotion is ruled FUND UPSTREAM: this class stays the shipped
 * implementation and the estate's reference copy until a Workerman-backed
 * vendor seat is installable here (sugar-ws-rpc is not a dependency of this
 * project yet — see `docs/dev/upstream-lifts.md` L-13 for the full drift
 * census, the seven-part vendor ask and the parity-oracle tests that travel
 * with the lift); the day it is, this class becomes the thin adapter and
 * every law below moves upstream verbatim, not rewritten.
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
     * dialing a self-signed loopback listener TIGHTENS trust here — pinning
     * its own certificate via `cafile` — but it can never loosen it: the
     * merge restores the verification floor no matter what the caller asked
     * for (finding phlix-console-playback-012; construction is never
     * bypassed).
     *
     * @param array<string, mixed> $sslOptions extra stream-context `ssl` options
     *        (tightening only: e.g. `cafile`; loosening of verify_peer,
     *        verify_peer_name or allow_self_signed is inverted by the merge)
     *
     * @throws \RuntimeException when no Workerman event pump is installed
     *         (fail-loud stopguard; see {@see WorkermanEventBridge::pumpOrThrow()})
     *         or when a configured CA bundle is not readable (parity with
     *         {@see BrowserTransport}'s TLS-CA law)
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
            ['ssl' => self::secureContext($peerName, $sniEnabled, $sslOptions)],
        );
        $connection->transport = 'ssl';

        return $connection;
    }

    /**
     * The never-loosen TLS floor (findings phlix-console-playback-011/012).
     *
     * Verification is EXPLICIT here — the estate's "no implicit TLS
     * decisions" law means `verify_peer`/`verify_peer_name` must be written
     * down, not rested on PHP defaults that differ between SAPIs. The
     * caller's `$sslOptions` merge last for tightening keys (a `cafile`
     * pin, e.g. the loopback harnesses' self-signed anchor) but the three
     * trust-floor keys are restored after the merge: a caller cannot dial
     * `verify_peer => false`, `verify_peer_name => false` or
     * `allow_self_signed => true` through this door. The CA anchor honours
     * PHLIX_TLS_CA_BUNDLE (env beats the caller's `cafile`, house
     * env-doctrine, {@see BrowserTransport::ENV_TLS_CA_BUNDLE}); a
     * configured bundle that is not readable fails loud instead of
     * silently riding the system store the operator meant to replace.
     *
     * @param array<string, mixed> $sslOptions
     *
     * @return array<string, mixed>
     */
    private static function secureContext(string $peerName, bool $sniEnabled, array $sslOptions): array
    {
        $context = array_merge(
            [
                'SNI_enabled' => $sniEnabled,
                'peer_name' => $peerName,
                'verify_peer' => true,
                'verify_peer_name' => true,
                'allow_self_signed' => false,
            ],
            $sslOptions,
        );

        // Invert loosening: assignments to existing keys keep their merged
        // position, so the golden shape is stable whether or not the caller
        // touched these keys at all.
        $context['verify_peer'] = true;
        $context['verify_peer_name'] = true;
        $context['allow_self_signed'] = false;

        $fromEnv = getenv(BrowserTransport::ENV_TLS_CA_BUNDLE);
        $caFile = $fromEnv !== false && $fromEnv !== ''
            ? $fromEnv
            : (isset($context['cafile']) && is_string($context['cafile']) ? $context['cafile'] : null);
        if ($caFile !== null && !is_readable($caFile)) {
            throw new \RuntimeException('TLS CA bundle is not readable: ' . $caFile);
        }

        if ($caFile !== null) {
            $context['cafile'] = $caFile;
        }

        return $context;
    }
}
