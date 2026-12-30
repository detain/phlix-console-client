<?php

/**
 * SyncPlay golden-vector corpus — canonical SSOT fixture (S-playback-038).
 *
 * Pinned ONCE against the shipped phlix-console-client math at commit
 * ad09d8d324063a6e56b82b7267316ac54dedc0fa (the post-S-playback-012/-013
 * state) on 2026-12-29, BEFORE the lift of Framing + TimeSync into
 * Phlix\Shared\SyncPlay; the lift had to preserve every value here
 * byte-exact. Treat this file as frozen data: a vector that changes means
 * either the lift broke behavior or a repo discovered a genuine third
 * divergence — both go through the queue, never through a silent edit.
 *
 * One corpus, four runners:
 *   - phlix-shared      tests/SyncPlay/SyncPlayGoldenVectorsTest.php (canonical)
 *   - phlix-console     tests/Unit/Api/SyncPlay/SyncPlayGoldenVectorsTest.php (vendored copy)
 *   - phlix-server      deferred rider (copy this file verbatim, keep the hash pin)
 *   - phlix-hub         deferred rider (same)
 * Every runner pins this file's sha256 in its own test class, so a diverged
 * copy reddens its own battery (finding console-playback-046: three copies
 * of one wire law drifted until the twin-divisor bug shipped — the hash pin
 * is the structural answer).
 *
 * The fix round r2 added the five timesync cases named "S-playback-038 r2":
 * the 58d2a40 analyzer cure had moved the stability variance into the double
 * domain and flipped isStable() at 1e18 magnitudes, and no existing case
 * pinned BOTH a >2^53 magnitude and a stable expectation, so the corpus could
 * not see it. Their expectations were captured from the SAME pre-lift console
 * class (ad09d8d, loaded standalone into a scratch namespace) exactly as the
 * original vectors were — never read off the new code — and the cure was
 * accepted only after a 1,000,000-window exactly-divisible-magnitude sweep
 * (scratch copy) reported 0 divergences pre-lift-vs-fixed across every
 * public output. A later lane re-deriving parity needs that method, not just
 * these numbers: the capture harness itself was a run artifact.
 *
 * Case shapes:
 *   constants  — the law VALUES both classes carry (the divisor-bug class
 *                hides in these numbers as much as in the formulas).
 *   framing    — {name, op: encode|frame|decode|validate, args, expect};
 *                decode cases carry expectThrows instead of expect when the
 *                arm must refuse the bytes.
 *   timesync   — {name, wall, mono, ops, expect}: two scripted clocks
 *                (wall epoch ms, monotonic ms) drive the estimator through
 *                ops; each op's adv=[dWall,dMono] advances BOTH clocks
 *                before the op runs. expect keys are optional; every key
 *                present is asserted against the estimator's public API
 *                after the last op (adjusted/appliedDrift are probe lists).
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

return [
    'constants' => [
        'framing' => [
            'PROTOCOL_VERSION' => 1,
            'LEGACY_TYPE_ERROR' => 'error',
        ],
        'timesync' => [
            'OFFSET_SAMPLE_COUNT' => 5,
            'MAX_ACCEPTABLE_RTT' => 1000,
            'STABILITY_VARIANCE_THRESHOLD' => 50,
            'DRIFT_CORRECTION_FACTOR' => 0.1,
            'DRIFT_RATE_MIN' => 0.99,
            'DRIFT_RATE_MAX' => 1.01,
            'MAX_OFFSET_MS' => 315576000000,
            'TRAINED_SAMPLE_MAX_AGE_MS' => 60000,
        ],
    ],

    'framing' => [
        [
            'name' => 'frame stamps the protocol version after the payload',
            'op' => 'frame',
            'args' => ['time_ping', ['client_time' => 1000]],
            'expect' => '{"type":"time_ping","client_time":1000,"protocol_version":1}',
        ],
        [
            'name' => 'frame with an empty payload still carries type and version',
            'op' => 'frame',
            'args' => ['group_leave', []],
            'expect' => '{"type":"group_leave","protocol_version":1}',
        ],
        [
            'name' => 'a payload type key wins over the frame argument (current precedence)',
            'op' => 'frame',
            'args' => ['x', ['type' => 'y']],
            'expect' => '{"type":"y","protocol_version":1}',
        ],
        [
            'name' => 'encode stamps the version on a bare message',
            'op' => 'encode',
            'args' => [['type' => 'x']],
            'expect' => '{"type":"x","protocol_version":1}',
        ],
        [
            'name' => 'encode overwrites a caller-supplied protocol_version',
            'op' => 'encode',
            'args' => [['type' => 'x', 'protocol_version' => 99]],
            'expect' => '{"type":"x","protocol_version":1}',
        ],
        [
            'name' => 'decode round-trips a flat canonical object',
            'op' => 'decode',
            'args' => ['{"type":"group_join","group_id":"g1","protocol_version":1}'],
            'expect' => ['type' => 'group_join', 'group_id' => 'g1', 'protocol_version' => 1],
        ],
        [
            'name' => 'decode refuses JSON null through the non-object arm',
            'op' => 'decode',
            'args' => ['null'],
            'expectThrows' => 'Message must be a JSON object',
        ],
        [
            'name' => 'decode refuses a bare JSON string through the non-object arm',
            'op' => 'decode',
            'args' => ['"x"'],
            'expectThrows' => 'Message must be a JSON object',
        ],
        [
            'name' => 'decode refuses a bare JSON number through the non-object arm',
            'op' => 'decode',
            'args' => ['5'],
            'expectThrows' => 'Message must be a JSON object',
        ],
        [
            'name' => 'decode refuses malformed bytes with the JsonException syntax message',
            'op' => 'decode',
            'args' => ['not json'],
            'expectThrows' => 'Syntax error',
        ],
        [
            'name' => 'decode of an empty JSON LIST decodes to the empty array (as-shipped quirk, pinned)',
            'op' => 'decode',
            'args' => ['[]'],
            'expect' => [],
        ],
        [
            'name' => 'validate: an absent protocol_version falls through accepted (pre-1 peers)',
            'op' => 'validate',
            'args' => [['type' => 'x']],
            'expect' => true,
        ],
        [
            'name' => 'validate: the current version is accepted',
            'op' => 'validate',
            'args' => [['type' => 'x', 'protocol_version' => 1]],
            'expect' => true,
        ],
        [
            'name' => 'validate: a future version is refused',
            'op' => 'validate',
            'args' => [['type' => 'x', 'protocol_version' => 2]],
            'expect' => false,
        ],
        [
            'name' => 'validate: zero is refused (SRV-46 floor — as unsupported as a future version)',
            'op' => 'validate',
            'args' => [['type' => 'x', 'protocol_version' => 0]],
            'expect' => false,
        ],
        [
            'name' => 'validate: a negative version is refused',
            'op' => 'validate',
            'args' => [['type' => 'x', 'protocol_version' => -3]],
            'expect' => false,
        ],
        [
            'name' => 'validate: a string version is refused (strict int law)',
            'op' => 'validate',
            'args' => [['type' => 'x', 'protocol_version' => '1']],
            'expect' => false,
        ],
        [
            'name' => 'validate: a float 1.0 version is refused (strict int law)',
            'op' => 'validate',
            'args' => [['type' => 'x', 'protocol_version' => 1.0]],
            'expect' => false,
        ],
        [
            'name' => 'validate: the deprecated {type,data} envelope is the no-version BC lane (exempt even at version 99)',
            'op' => 'validate',
            'args' => [['type' => 'x', 'data' => [], 'protocol_version' => 99]],
            'expect' => true,
        ],
        [
            'name' => 'validate: the deprecated lane is exempt even with a garbage version',
            'op' => 'validate',
            'args' => [['type' => 'x', 'data' => 'str', 'protocol_version' => 2]],
            'expect' => true,
        ],
        [
            'name' => 'validate: the legacy error lane is receiveable',
            'op' => 'validate',
            'args' => [['type' => 'error', 'data' => ['message' => 'boom']]],
            'expect' => true,
        ],
        [
            'name' => 'validate: a frame with no type is refused',
            'op' => 'validate',
            'args' => [[]],
            'expect' => false,
        ],
        [
            'name' => 'validate: a non-string type is refused',
            'op' => 'validate',
            'args' => [['type' => 123]],
            'expect' => false,
        ],
        [
            'name' => 'validate: a version without a type is refused',
            'op' => 'validate',
            'args' => [['protocol_version' => 1]],
            'expect' => false,
        ],
    ],

    'timesync' => [
        [
            'name' => 'basic quad: rtt 10, oneWay trunc(10/2)=5, offset = t2-t1-oneWay (SPEC §5 theta)',
            'wall' => 1000,
            'mono' => 0,
            'ops' => [
                ['op' => 'sample', 'args' => [1000, 2000, 2000, 1010], 'adv' => [0, 0]],
            ],
            'expect' => [
                'offset' => 995,
                'latency' => 5,
                'stable' => false,
                'count' => 1,
                'drift' => 1.0,
                'trained' => true,
                'syncTime' => 1995,
            ],
        ],
        [
            'name' => 'TWIN-DIVISOR REGRESSION (console-playback-046): realistic RTTs — the legacy max(1,weightSum) divisor would crush 14 to 0',
            'wall' => 0,
            'mono' => 0,
            'ops' => [
                ['op' => 'sample', 'args' => [0, 100, 100, 200], 'adv' => [0, 0]],
                ['op' => 'sample', 'args' => [0, 300, 300, 500], 'adv' => [0, 0]],
            ],
            'expect' => [
                'offset' => 14,
                'latency' => 175,
                'count' => 2,
                'stable' => false,
                'drift' => 1.0,
                'trained' => true,
                'syncTime' => 14,
            ],
        ],
        [
            'name' => 'odd rtt truncates toward zero: oneWay = trunc(11/2) = 5, not 6',
            'wall' => 0,
            'mono' => 0,
            'ops' => [
                ['op' => 'sample', 'args' => [0, 1000, 1000, 11], 'adv' => [0, 0]],
            ],
            'expect' => ['offset' => 995, 'latency' => 5, 'count' => 1],
        ],
        [
            'name' => 'rtt 0 is accepted (the bound is strict at 0 — same-process path)',
            'wall' => 500,
            'mono' => 0,
            'ops' => [
                ['op' => 'sample', 'args' => [500, 1500, 1500, 500], 'adv' => [0, 0]],
            ],
            'expect' => ['offset' => 1000, 'latency' => 0, 'count' => 1, 'syncTime' => 1500],
        ],
        [
            'name' => 'rtt exactly MAX_ACCEPTABLE_RTT is accepted',
            'wall' => 0,
            'mono' => 0,
            'ops' => [
                ['op' => 'sample', 'args' => [0, 1000, 1000, 1000], 'adv' => [0, 0]],
            ],
            'expect' => ['offset' => 500, 'latency' => 500, 'count' => 1],
        ],
        [
            'name' => 'rtt above MAX_ACCEPTABLE_RTT is rejected (window unchanged)',
            'wall' => 0,
            'mono' => 0,
            'ops' => [
                ['op' => 'sample', 'args' => [0, 1000, 1000, 1001], 'adv' => [0, 0]],
            ],
            'expect' => ['offset' => 0, 'latency' => 0, 'count' => 0, 'trained' => false, 'syncTime' => 0],
        ],
        [
            'name' => 'negative rtt is rejected (corrupt quad: t4 < t1)',
            'wall' => 0,
            'mono' => 0,
            'ops' => [
                ['op' => 'sample', 'args' => [1000, 2000, 2000, 900], 'adv' => [0, 0]],
            ],
            'expect' => ['count' => 0, 'offset' => 0],
        ],
        [
            'name' => 'Math.round tie law: mean -100.5 rounds to -100 (floor(x+0.5), toward +inf — PHP round() would say -101)',
            'wall' => 0,
            'mono' => 0,
            'ops' => [
                ['op' => 'sample', 'args' => [0, 400, 400, 1000], 'adv' => [0, 0]],
                ['op' => 'sample', 'args' => [0, 399, 399, 1000], 'adv' => [0, 0]],
            ],
            'expect' => ['offset' => -100, 'latency' => 500, 'count' => 2],
        ],
        [
            'name' => 'stability is STRICT: population variance exactly 50 is NOT stable (§5 vector)',
            'wall' => 0,
            'mono' => 0,
            'ops' => [
                ['op' => 'sample', 'args' => [0, 10, 10, 0], 'adv' => [0, 0]],
                ['op' => 'sample', 'args' => [0, -10, -10, 0], 'adv' => [0, 0]],
                ['op' => 'sample', 'args' => [0, 5, 5, 0], 'adv' => [0, 0]],
                ['op' => 'sample', 'args' => [0, -5, -5, 0], 'adv' => [0, 0]],
                ['op' => 'sample', 'args' => [0, 0, 0, 0], 'adv' => [0, 0]],
            ],
            'expect' => ['offset' => 0, 'latency' => 0, 'stable' => false, 'count' => 5],
        ],
        [
            'name' => 'population variance 42.4 under the threshold IS stable',
            'wall' => 0,
            'mono' => 0,
            'ops' => [
                ['op' => 'sample', 'args' => [0, 9, 9, 0], 'adv' => [0, 0]],
                ['op' => 'sample', 'args' => [0, -9, -9, 0], 'adv' => [0, 0]],
                ['op' => 'sample', 'args' => [0, 5, 5, 0], 'adv' => [0, 0]],
                ['op' => 'sample', 'args' => [0, -5, -5, 0], 'adv' => [0, 0]],
                ['op' => 'sample', 'args' => [0, 0, 0, 0], 'adv' => [0, 0]],
            ],
            'expect' => ['offset' => 0, 'stable' => true, 'count' => 5],
        ],
        [
            'name' => 'weighted mean favors the low-RTT sample (unweighted mean would say 243)',
            'wall' => 0,
            'mono' => 0,
            'ops' => [
                ['op' => 'sample', 'args' => [0, 0, 0, 10], 'adv' => [0, 0]],
                ['op' => 'sample', 'args' => [0, 990, 990, 1000], 'adv' => [0, 0]],
            ],
            'expect' => ['offset' => 0, 'latency' => 252, 'count' => 2],
        ],
        [
            'name' => 'rolling buffer keeps 2x the window; aggregates read the LAST 5 only',
            'wall' => 0,
            'mono' => 0,
            'ops' => [
                ['op' => 'sample', 'args' => [0, 100, 100, 0], 'adv' => [0, 0]],
                ['op' => 'sample', 'args' => [0, 100, 100, 0], 'adv' => [0, 0]],
                ['op' => 'sample', 'args' => [0, 100, 100, 0], 'adv' => [0, 0]],
                ['op' => 'sample', 'args' => [0, 100, 100, 0], 'adv' => [0, 0]],
                ['op' => 'sample', 'args' => [0, 100, 100, 0], 'adv' => [0, 0]],
                ['op' => 'sample', 'args' => [0, 100, 100, 0], 'adv' => [0, 0]],
                ['op' => 'sample', 'args' => [0, 100, 100, 0], 'adv' => [0, 0]],
                ['op' => 'sample', 'args' => [0, 100, 100, 0], 'adv' => [0, 0]],
                ['op' => 'sample', 'args' => [0, 100, 100, 0], 'adv' => [0, 0]],
                ['op' => 'sample', 'args' => [0, 100, 100, 0], 'adv' => [0, 0]],
                ['op' => 'sample', 'args' => [0, 200, 200, 0], 'adv' => [0, 0]],
            ],
            'expect' => ['offset' => 120, 'latency' => 0, 'stable' => false, 'count' => 10],
        ],
        [
            'name' => 'drift window slope clamps at DRIFT_RATE_MAX (raw estimate 3.0)',
            'wall' => 0,
            'mono' => 0,
            'ops' => [
                ['op' => 'sample', 'args' => [0, 100, 100, 0], 'adv' => [0, 0]],
                ['op' => 'sample', 'args' => [0, 20100, 20100, 0], 'adv' => [0, 1000]],
            ],
            'expect' => ['drift' => 1.01, 'offset' => 10100, 'count' => 2],
        ],
        [
            'name' => 'drift window slope clamps at DRIFT_RATE_MIN (raw estimate -1.0); mean -9900 floor(+0.5) stays -9900',
            'wall' => 0,
            'mono' => 0,
            'ops' => [
                ['op' => 'sample', 'args' => [0, 100, 100, 0], 'adv' => [0, 0]],
                ['op' => 'sample', 'args' => [0, -19900, -19900, 0], 'adv' => [0, 1000]],
            ],
            'expect' => ['drift' => 0.99, 'offset' => -9900, 'count' => 2],
        ],
        [
            'name' => 'gentle slope inside the band: +50 ms of offset over 1 s -> 1.005',
            'wall' => 0,
            'mono' => 0,
            'ops' => [
                ['op' => 'sample', 'args' => [0, 100, 100, 0], 'adv' => [0, 0]],
                ['op' => 'sample', 'args' => [0, 150, 150, 0], 'adv' => [0, 1000]],
            ],
            'expect' => ['drift' => 1.005, 'offset' => 125, 'count' => 2],
        ],
        [
            'name' => 'drift has NO CARRY: the window slope recomputes from scratch (clamped 1.01 -> flat window -> 1.0)',
            'wall' => 0,
            'mono' => 0,
            'ops' => [
                ['op' => 'sample', 'args' => [0, 100, 100, 0], 'adv' => [0, 0]],
                ['op' => 'sample', 'args' => [0, 20100, 20100, 0], 'adv' => [0, 1000]],
                ['op' => 'sample', 'args' => [0, 100, 100, 0], 'adv' => [0, 0]],
            ],
            'expect' => ['drift' => 1.0, 'offset' => 6767, 'count' => 3],
        ],
        [
            'name' => 'S-playback-013 fuzz: 1e18 stamp — rtt 0 admits it, computeOffset clamps the aggregate to +MAX_OFFSET_MS',
            'wall' => 0,
            'mono' => 0,
            'ops' => [
                ['op' => 'sample', 'args' => [0, 1000000000000000000, 1000000000000000000, 0], 'adv' => [0, 0]],
            ],
            'expect' => ['offset' => 315576000000, 'count' => 1, 'syncTime' => 315576000000],
        ],
        [
            'name' => 'S-playback-013 fuzz: 2^62 stamp clamps to +MAX_OFFSET_MS',
            'wall' => 0,
            'mono' => 0,
            'ops' => [
                ['op' => 'sample', 'args' => [0, 4611686018427387904, 4611686018427387904, 0], 'adv' => [0, 0]],
            ],
            'expect' => ['offset' => 315576000000, 'count' => 1],
        ],
        [
            'name' => 'S-playback-013 fuzz: PHP_INT_MAX stamp clamps to +MAX_OFFSET_MS',
            'wall' => 0,
            'mono' => 0,
            'ops' => [
                ['op' => 'sample', 'args' => [0, 9223372036854775807, 9223372036854775807, 0], 'adv' => [0, 0]],
            ],
            'expect' => ['offset' => 315576000000, 'count' => 1],
        ],
        [
            'name' => 'S-playback-013 fuzz: -1e18 stamp clamps to -MAX_OFFSET_MS (clamp lands on the exact bound; floor(x+0.5) of -315575999999.5 is -315576000000)',
            'wall' => 0,
            'mono' => 0,
            'ops' => [
                ['op' => 'sample', 'args' => [0, -1000000000000000000, -1000000000000000000, 0], 'adv' => [0, 0]],
            ],
            'expect' => ['offset' => -315576000000, 'count' => 1],
        ],
        [
            'name' => 'S-playback-012 trained law: an empty window is never trained',
            'wall' => 0,
            'mono' => 0,
            'ops' => [],
            'expect' => ['count' => 0, 'offset' => 0, 'trained' => false, 'syncTime' => 0],
        ],
        [
            'name' => 'S-playback-012 trained law: age exactly TRAINED_SAMPLE_MAX_AGE_MS is still trained (<=)',
            'wall' => 500,
            'mono' => 0,
            'ops' => [
                ['op' => 'sample', 'args' => [500, 1500, 1500, 500], 'adv' => [0, 0]],
                ['op' => 'advance', 'args' => [], 'adv' => [0, 60000]],
            ],
            'expect' => ['trained' => true, 'count' => 1, 'syncTime' => 1500],
        ],
        [
            'name' => 'S-playback-012 trained law: one ms past the bound the fossil stamp is refused',
            'wall' => 500,
            'mono' => 0,
            'ops' => [
                ['op' => 'sample', 'args' => [500, 1500, 1500, 500], 'adv' => [0, 0]],
                ['op' => 'advance', 'args' => [], 'adv' => [0, 60001]],
            ],
            'expect' => ['trained' => false, 'count' => 1],
        ],
        [
            'name' => 'S-playback-013 monotonic pong: a wall step of ~10^7 ms mid-round cannot forge the RTT — t4 is reconstructed on the mono leg (5000+50)',
            'wall' => 5000,
            'mono' => 100,
            'ops' => [
                ['op' => 'ping', 'args' => [], 'adv' => [0, 0]],
                ['op' => 'pong', 'args' => [5000, 5100], 'adv' => [9995000, 50]],
            ],
            'expect' => ['offset' => 75, 'latency' => 25, 'count' => 1, 'syncTime' => 10000075],
        ],
        [
            'name' => 'S-playback-013 pong arms: a mismatched echo falls back to the wall clock (rtt 1001 -> rejected) and the pending ping still matches the next pong',
            'wall' => 5000,
            'mono' => 100,
            'ops' => [
                ['op' => 'ping', 'args' => [], 'adv' => [0, 0]],
                ['op' => 'pong', 'args' => [4999, 5100], 'adv' => [1000, 50]],
                ['op' => 'pong', 'args' => [5000, 5100], 'adv' => [0, 0]],
            ],
            'expect' => ['offset' => 75, 'count' => 1, 'syncTime' => 6075],
        ],
        [
            'name' => 'getAdjustedPosition arms: zero elapsed holds, +1500 ms advances at drift 1.0, a future serverTime floors at 0 (never rewinds)',
            'wall' => 1000,
            'mono' => 0,
            'ops' => [
                ['op' => 'sample', 'args' => [1000, 2000, 2000, 1010], 'adv' => [0, 0]],
            ],
            'expect' => [
                'offset' => 995,
                'adjusted' => [
                    [60000, 1995, 1000, 60000],
                    [60000, 495, 1000, 61500],
                    [60000, 6995, 1000, 60000],
                ],
            ],
        ],
        [
            'name' => 'applyDriftCorrection is PURE (server-twin form): projects 2000 from (2000,1000) at drift 1.0 and mutates nothing',
            'wall' => 1000,
            'mono' => 0,
            'ops' => [
                ['op' => 'sample', 'args' => [1000, 2000, 2000, 1010], 'adv' => [0, 0]],
            ],
            'expect' => ['offset' => 995, 'appliedDrift' => [[2000, 1000, 2000]]],
        ],
        [
            'name' => 'reset restores the pristine estimator (§10.1)',
            'wall' => 0,
            'mono' => 0,
            'ops' => [
                ['op' => 'sample', 'args' => [0, 100, 100, 200], 'adv' => [0, 0]],
                ['op' => 'sample', 'args' => [0, 300, 300, 500], 'adv' => [0, 0]],
                ['op' => 'reset', 'args' => [], 'adv' => [0, 0]],
            ],
            'expect' => ['count' => 0, 'offset' => 0, 'latency' => 0, 'drift' => 1.0, 'trained' => false, 'syncTime' => 0],
        ],
        [
            'name' => 'stability needs OFFSET_SAMPLE_COUNT samples: 4 identical offsets are NOT stable',
            'wall' => 0,
            'mono' => 0,
            'ops' => [
                ['op' => 'sample', 'args' => [0, 10, 10, 0], 'adv' => [0, 0]],
                ['op' => 'sample', 'args' => [0, 10, 10, 0], 'adv' => [0, 0]],
                ['op' => 'sample', 'args' => [0, 10, 10, 0], 'adv' => [0, 0]],
                ['op' => 'sample', 'args' => [0, 10, 10, 0], 'adv' => [0, 0]],
            ],
            'expect' => ['stable' => false, 'count' => 4, 'offset' => 10],
        ],
        [
            'name' => 'S-playback-038 r2 CRITICAL: five rtt-0 samples at 1e18 step 8 — integer-domain variance 128 is NOT stable (a double mean collapses every difference to 0)',
            'wall' => 0,
            'mono' => 0,
            'ops' => [
                ['op' => 'sample', 'args' => [0, 1000000000000000000, 1000000000000000000, 0], 'adv' => [0, 0]],
                ['op' => 'sample', 'args' => [0, 1000000000000000008, 1000000000000000008, 0], 'adv' => [0, 0]],
                ['op' => 'sample', 'args' => [0, 1000000000000000016, 1000000000000000016, 0], 'adv' => [0, 0]],
                ['op' => 'sample', 'args' => [0, 1000000000000000024, 1000000000000000024, 0], 'adv' => [0, 0]],
                ['op' => 'sample', 'args' => [0, 1000000000000000032, 1000000000000000032, 0], 'adv' => [0, 0]],
            ],
            'expect' => [
                'offset' => 315576000000,
                'latency' => 0,
                'stable' => false,
                'count' => 5,
                'trained' => true,
                'syncTime' => 315576000000,
            ],
        ],
        [
            'name' => 'S-playback-038 r2 CRITICAL: 1e18 step 5 — variance exactly 50 stays NOT stable at a wild magnitude (the §5 strict law and the integer domain at once)',
            'wall' => 0,
            'mono' => 0,
            'ops' => [
                ['op' => 'sample', 'args' => [0, 1000000000000000000, 1000000000000000000, 0], 'adv' => [0, 0]],
                ['op' => 'sample', 'args' => [0, 1000000000000000005, 1000000000000000005, 0], 'adv' => [0, 0]],
                ['op' => 'sample', 'args' => [0, 1000000000000000010, 1000000000000000010, 0], 'adv' => [0, 0]],
                ['op' => 'sample', 'args' => [0, 1000000000000000015, 1000000000000000015, 0], 'adv' => [0, 0]],
                ['op' => 'sample', 'args' => [0, 1000000000000000020, 1000000000000000020, 0], 'adv' => [0, 0]],
            ],
            'expect' => [
                'offset' => 315576000000,
                'latency' => 0,
                'stable' => false,
                'count' => 5,
                'trained' => true,
            ],
        ],
        [
            'name' => 'S-playback-038 r2 CRITICAL (other direction): 1e17 step 3 — integer-domain variance 18 IS stable where a double mean manufactures spread',
            'wall' => 0,
            'mono' => 0,
            'ops' => [
                ['op' => 'sample', 'args' => [0, 100000000000000000, 100000000000000000, 0], 'adv' => [0, 0]],
                ['op' => 'sample', 'args' => [0, 100000000000000003, 100000000000000003, 0], 'adv' => [0, 0]],
                ['op' => 'sample', 'args' => [0, 100000000000000006, 100000000000000006, 0], 'adv' => [0, 0]],
                ['op' => 'sample', 'args' => [0, 100000000000000009, 100000000000000009, 0], 'adv' => [0, 0]],
                ['op' => 'sample', 'args' => [0, 100000000000000012, 100000000000000012, 0], 'adv' => [0, 0]],
            ],
            'expect' => [
                'offset' => 315576000000,
                'latency' => 0,
                'stable' => true,
                'count' => 5,
                'trained' => true,
            ],
        ],
        [
            'name' => 'S-playback-038 r2 control: an INDIVISIBLE sum at 1e18 divided to a double before the lift too — the double-domain arm is unchanged',
            'wall' => 0,
            'mono' => 0,
            'ops' => [
                ['op' => 'sample', 'args' => [0, 1000000000000000000, 1000000000000000000, 0], 'adv' => [0, 0]],
                ['op' => 'sample', 'args' => [0, 1000000000000000008, 1000000000000000008, 0], 'adv' => [0, 0]],
                ['op' => 'sample', 'args' => [0, 1000000000000000016, 1000000000000000016, 0], 'adv' => [0, 0]],
                ['op' => 'sample', 'args' => [0, 1000000000000000024, 1000000000000000024, 0], 'adv' => [0, 0]],
                ['op' => 'sample', 'args' => [0, 1000000000000000033, 1000000000000000033, 0], 'adv' => [0, 0]],
            ],
            'expect' => [
                'offset' => 315576000000,
                'latency' => 0,
                'stable' => true,
                'count' => 5,
                'trained' => true,
            ],
        ],
        [
            'name' => 'S-playback-038 r2 control: just BELOW the 2^53 boundary (step 8, divisible) — exact int and exact double agree, variance 128 NOT stable',
            'wall' => 0,
            'mono' => 0,
            'ops' => [
                ['op' => 'sample', 'args' => [0, 9007199254740952, 9007199254740952, 0], 'adv' => [0, 0]],
                ['op' => 'sample', 'args' => [0, 9007199254740960, 9007199254740960, 0], 'adv' => [0, 0]],
                ['op' => 'sample', 'args' => [0, 9007199254740968, 9007199254740968, 0], 'adv' => [0, 0]],
                ['op' => 'sample', 'args' => [0, 9007199254740976, 9007199254740976, 0], 'adv' => [0, 0]],
                ['op' => 'sample', 'args' => [0, 9007199254740984, 9007199254740984, 0], 'adv' => [0, 0]],
            ],
            'expect' => [
                'offset' => 315576000000,
                'latency' => 0,
                'stable' => false,
                'count' => 5,
                'trained' => true,
            ],
        ],
    ],
];
