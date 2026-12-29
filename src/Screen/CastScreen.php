<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Screen;

use Phlix\Console\Api\Cast\CastClient;
use Phlix\Console\Api\Dto\Cast\CastDevice;
use Phlix\Console\Api\Dto\Cast\CastStatus;
use Phlix\Console\Api\Dto\Coerce;
use Phlix\Console\Api\Dto\MediaItem;
use Phlix\Console\I18n\ExceptionSentences;
use Phlix\Console\I18n\Lang;
use Phlix\Console\Msg\CastActionDoneMsg;
use Phlix\Console\Msg\CastActionFailedMsg;
use Phlix\Console\Msg\CastDevicesFailedMsg;
use Phlix\Console\Msg\CastDevicesLoadedMsg;
use Phlix\Console\Msg\CastFailedMsg;
use Phlix\Console\Msg\CastStartedMsg;
use Phlix\Console\Msg\CastStatusLoadedMsg;
use Phlix\Console\Msg\CastStatusTickMsg;
use Phlix\Console\Msg\CastStopDoneMsg;
use Phlix\Console\Msg\CastStopFailedMsg;
use Phlix\Console\Msg\NavigateBackMsg;
use Phlix\Console\Msg\ShowToastMsg;
use Phlix\Console\Ui\Chrome;
use Phlix\Console\Ui\Clock;
use Phlix\Console\Ui\DisplayCells;
use Phlix\Console\Ui\Table;
use React\Promise\PromiseInterface;
use SugarCraft\Core\Cmd;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Core\SubscriptionCapable;

use function React\Promise\reject;

/**
 * The "Cast to…" surface: discover cast targets across all four backends, pick
 * one, send the current video item's signed stream to it, then drive a small
 * transport overlay (pause / resume / stop) with a live status poll.
 *
 * Three modes, held in {@see $mode}:
 *  • DISCOVERING — `init()` fans out {@see CastClient::discover()} and shows
 *    "Searching for devices…".
 *  • PICKER — a windowed {@see Table} of devices (Device · Type · Detail); ↑/↓
 *    select, `r` rescan, Enter sends to the selection (→ Transport), Esc/q back.
 *    An empty list shows a "no devices / r to rescan" placeholder. A session
 *    left playing carries a " · live" badge on its row, and Enter on it
 *    RE-ENTERS the transport instead of spawning a second session. While a
 *    cast send is unresolved the picker renders a "Casting to X…" line from
 *    the in-flight lock, so Enter never looks dead for seconds
 *    [finding console-playback-041].
 *  • TRANSPORT — a header showing the device + title + last-known state, with
 *    Space pause/resume (capability-gated: DLNA has no resume, so Space only
 *    pauses), `x` stop (only when the backend `canStop()` — Roku has none),
 *    `r` refresh-now, Esc/q back to the picker (the remote session keeps
 *    playing, and the picker badges it). The header wears a " · stopping…"
 *    badge while the stop POST is in flight, and only the settled SUCCESS
 *    demotes to the picker — a failed stop keeps the transport and its
 *    device-live affordance [finding console-playback-054].
 *
 * Casting is FIRE-TO-DEVICE, not a persistent now-playing session: leaving
 * Transport via Esc/q returns to the picker but LEAVES the device playing; only
 * `x` explicitly stops it. That left-playing session is never orphaned
 * silently [phlix-console-playback-035]: the picker badges it and Enter
 * re-enters the transport, the cast send carries an in-flight lock so
 * hammering Enter during the round-trip POSTs /cast exactly once, and Enter on
 * a DIFFERENT device stops the live session BEFORE the replacement cast is
 * dispatched, so a second target never strands the first stream. The screen is
 * deliberately NOT {@see Teardownable} — popping it does NOT force-stop the
 * device; it only drops the status-poll tick via the epoch guard.
 *
 * The status poll is an epoch-guarded {@see Cmd::tick}: each {@see CastStatusTickMsg}
 * whose `epoch` matches the current {@see $pollEpoch} fires {@see CastClient::status()}
 * and re-arms; the epoch is bumped on entering Transport (a fresh chain) and on
 * leaving it (so any in-flight tick is dropped).
 *
 * Stable collaborators are readonly; the mode, device list, selection, bound
 * device, live-session device, cast-in-flight flag, paused flag, last state, and
 * poll epoch are private mutable view state set via clone-mutate (the
 * established screen idiom).
 */
final class CastScreen implements Breadcrumbed, Themed
{
    use SubscriptionCapable;
    use ThemedScreen;
    use LoadState;
    use ResizesTo;
    use ResolvesUrls;
    use TranslatesAuthErrors;

    private const MODE_DISCOVERING = 'discovering';
    private const MODE_PICKER = 'picker';
    private const MODE_TRANSPORT = 'transport';

    /** Seconds between status polls while in Transport mode. */
    private const STATUS_INTERVAL = 2.5;


    /**
     * The one rescan sentence, shared by the empty-list placeholder and the
     * error state so both arms carry identical voice [review console__writer
     * #12 / CU-040].
     */
    public const RESCAN_PROMPT = 'Press r to rescan.';

    private string $mode = self::MODE_DISCOVERING;

    /** @var list<CastDevice> */
    private array $devices = [];
    private bool $loaded = false;
    private int $selected = 0;

    /** The device Transport is bound to, or null while discovering / picking. */
    private ?CastDevice $active = null;

    /**
     * The device left playing when Transport was exited via Esc/q — the live
     * session the picker badges (" · live") and Enter re-enters instead of
     * spawning a second session [phlix-console-playback-035]. The explicit
     * `x` stop retires it once the stop POST SETTLES successfully — a failed
     * stop keeps the badge and the transport affordance
     * [finding console-playback-054] — and a replacement
     * cast to another device supersedes it after the stop-then-cast sequence
     * stops the old session first.
     */
    private ?CastDevice $live = null;

    /**
     * The cast round-trip lock: true from dispatching the POST /cast until the
     * send resolves either way, so hammering Enter cannot spawn duplicate
     * sessions / last-wins device thrash [phlix-console-playback-035].
     */
    private bool $castInFlight = false;

    /**
     * The device the in-flight cast send is going to (null while nothing is
     * being cast) — the picker's "Casting to X…" line names it from the
     * round-trip lock instead of leaving Enter looking dead for seconds
     * [finding console-playback-041].
     */
    private ?CastDevice $casting = null;

    /** True while the explicit `x` stop POST is unresolved [finding console-playback-054]. */
    private bool $stopping = false;

    private bool $paused = false;
    private ?string $state = null;

    /** The last-known playback position in milliseconds (null until status poll provides it). */
    private ?int $positionMs = null;

    /** The status-poll generation; an armed tick carries this. */
    private int $pollEpoch = 0;

    /** @var list<string> */
    private array $crumbs = [];

    public function __construct(
        private readonly CastClient $cast,
        private readonly MediaItem $item,
        private readonly string $baseUrl,
        private int $cols = 80,
        private int $rows = 24,
    ) {
    }

    public function init(): \Closure
    {
        return $this->discoverCmd();
    }

    // ---- update --------------------------------------------------------

    /** @return array{self, ?\Closure} */
    public function update(Msg $msg): array
    {
        if ($msg instanceof WindowSizeMsg) {
            return [$this->resizedTo($msg->cols, $msg->rows), null];
        }
        if ($msg instanceof KeyMsg) {
            return $this->handleKey($msg);
        }
        if ($msg instanceof CastDevicesLoadedMsg) {
            return [$this->withDevices($msg->devices), null];
        }
        if ($msg instanceof CastDevicesFailedMsg) {
            return [$this->withError($msg->reason), null];
        }
        if ($msg instanceof CastStartedMsg) {
            return $this->onCastStarted($msg->device);
        }
        if ($msg instanceof CastFailedMsg) {
            return [$this->toPicker(), Cmd::send(ShowToastMsg::error($msg->reason))];
        }
        if ($msg instanceof CastStatusTickMsg) {
            return $this->onStatusTick($msg->epoch);
        }
        if ($msg instanceof CastStatusLoadedMsg) {
            return [$this->withStatus($msg->epoch, $msg->status), null];
        }
        if ($msg instanceof CastActionDoneMsg) {
            return [$this->withState($msg->state), null];
        }
        if ($msg instanceof CastActionFailedMsg) {
            return [$this, Cmd::send(ShowToastMsg::error($msg->reason))];
        }
        if ($msg instanceof CastStopDoneMsg) {
            // Settle-only demotion [finding console-playback-054]: the picker
            // badge retires when the stop POST SUCCEEDS, not when stop intent
            // is dispatched.
            return [$this->stoppedToPicker(), null];
        }
        if ($msg instanceof CastStopFailedMsg) {
            // The device may still be streaming: keep Transport, keep the
            // live session and its affordance, clear only the stopping badge,
            // and toast the reason [finding console-playback-054].
            return [$this->stopFailed(), Cmd::send(ShowToastMsg::error($msg->reason))];
        }

        return [$this, null];
    }

    public function view(): string
    {
        return Chrome::frame(Lang::t('cast.title'), $this->body(), $this->hint(), $this->cols, $this->rows, $this->crumbs, $this->theme());
    }

    // ---- input ---------------------------------------------------------

    /** @return array{self, ?\Closure} */
    private function handleKey(KeyMsg $msg): array
    {
        // Transport keys need the bound device; the mode and the device are set /
        // cleared together, so $active is non-null exactly in Transport mode.
        $device = $this->active;
        if ($this->mode === self::MODE_TRANSPORT && $device !== null) {
            return $this->handleTransportKey($msg, $device);
        }

        return $this->handlePickerKey($msg);
    }

    /** @return array{self, ?\Closure} */
    private function handlePickerKey(KeyMsg $msg): array
    {
        if ($msg->type === KeyType::Escape || ($msg->type === KeyType::Char && $msg->rune === 'q')) {
            return [$this, Cmd::send(new NavigateBackMsg())];
        }
        if ($msg->type === KeyType::Char && $msg->rune === 'r') {
            return $this->rescan();
        }
        if ($msg->type === KeyType::Up) {
            return [$this->moveSelection(-1), null];
        }
        if ($msg->type === KeyType::Down) {
            return [$this->moveSelection(1), null];
        }
        if ($msg->type === KeyType::Enter) {
            return $this->castSelected();
        }

        return [$this, null];
    }

    /** @return array{self, ?\Closure} */
    private function handleTransportKey(KeyMsg $msg, CastDevice $device): array
    {
        // q joins Esc as the back key [phlix-console-playback-058]: the picker
        // already honored both, and transport honoring only Esc was a key-model
        // split inside one screen. Same semantics — leave Transport, LEAVE the
        // session playing (badged for re-entry [phlix-console-playback-035]);
        // drop the poll by bumping the epoch so any in-flight tick is ignored.
        if ($msg->type === KeyType::Escape || ($msg->type === KeyType::Char && $msg->rune === 'q')) {
            return [$this->toPicker(), null];
        }
        if ($msg->type === KeyType::Space) {
            return $this->togglePause($device);
        }
        if ($msg->type === KeyType::Char && $msg->rune === 'r') {
            return [$this, $this->statusFetchCmd($device, $this->pollEpoch)];
        }
        if ($msg->type === KeyType::Char && $msg->rune === 'x' && $device->backend->canStop()) {
            return $this->stop($device);
        }
        // ← / → → seek −10 s / +10 s; Shift+← / Shift+→ → −60 s / +60 s.
        if (($msg->type === KeyType::Left || $msg->type === KeyType::Right) && $device->backend->canSeek()) {
            if ($this->positionMs === null) {
                return [$this, null];
            }
            $deltaMs = ($msg->type === KeyType::Left ? -1 : 1) * ($msg->shift ? 60 : 10) * 1000;

            return $this->seekBy($device, $deltaMs);
        }

        return [$this, null];
    }

    // ---- the shared sync-throw wrap --------------------------------------

    /**
     * THE cast-dispatch law [finding console-playback-053], lifted out of
     * discoverCmd so one helper guards EVERY Cmd builder on this screen: the
     * client call is dispatched INSIDE the command, and a transport layer that
     * throws SYNCHRONOUSLY (a dead HTTP stack cannot even hand back a promise)
     * is normalized into a rejected promise before any ->then() runs. Without
     * the wrap a raw throw escapes the command machinery and bypasses every
     * rejection arm here — the asymmetry was a loaded footgun, safe today only
     * because ApiClient::send() never sync-throws. With it, every failure
     * reaches $onReject and no rejection evaporates.
     *
     * An arm may return a promise (a chained leg, e.g. stop-then-cast); React
     * flattens it, so the command still dispatches one settle Msg. Both arms
     * are mandatory: a builder with nothing to map still says so with an
     * identity arm, so no rejection can evaporate past a null handler.
     *
     * @template T of object|array|string|int|float|bool|null
     * @param \Closure(): PromiseInterface<T>                        $call      the deferred client call
     * @param \Closure(T): (Msg|PromiseInterface<Msg>|null)          $onResolve
     * @param \Closure(\Throwable): (Msg|PromiseInterface<Msg>|null) $onReject
     */
    private function guardedCmd(\Closure $call, \Closure $onResolve, \Closure $onReject): \Closure
    {
        return Cmd::promise(function () use ($call, $onResolve, $onReject): PromiseInterface {
            return $this->guardedCall($call)->then($onResolve, $onReject);
        });
    }

    /**
     * The promise-level half of the same law: a client call that explodes
     * before it can hand back a promise is normalized into a rejected promise,
     * so a rejection arm always exists to see it. Needed INSIDE the chained
     * legs too (castPromise runs within stopThenCastCmd's handler, where a raw
     * throw would reject the chain past every mapping arm).
     *
     * @template T of object|array|string|int|float|bool|null
     * @param \Closure(): PromiseInterface<T> $call
     * @return PromiseInterface<T>
     */
    private function guardedCall(\Closure $call): PromiseInterface
    {
        try {
            return $call();
        } catch (\Throwable $e) {
            return reject($e);
        }
    }

    /**
     * The failure-reason channel [finding console-playback-080]: the exception
     * CLASSES (never messages) {@see CastClient::discover()} collected from its
     * failed legs, formatted for the error row — '' when the channel is empty,
     * so a failure with no collected cause keeps its curated sentence alone.
     * Classes are code identifiers, not wire prose: nothing here can leak a
     * server message verbatim.
     */
    private function failureDetail(): string
    {
        $classes = $this->cast->lastDiscoveryFailureClasses();

        return $classes === [] ? '' : ' (' . implode(', ', $classes) . ')';
    }

    // ---- discovery -----------------------------------------------------

    private function discoverCmd(): \Closure
    {
        // The fan-out is per-backend fault-tolerant: each leg swallows its own
        // failure into an empty slice, so partial outages still resolve to a
        // (possibly empty) list and land in the picker's "no devices / r to
        // rescan" placeholder. TOTAL failure lands in the honest error state
        // instead of leaking past the screen: the shared wrap normalizes a
        // synchronous explosion while the legs are being built into a
        // rejection, and the rejection arm maps every failure to
        // {@see CastDevicesFailedMsg}, whose handler shows the error state
        // with a live `r` retry.
        return $this->guardedCmd(
            fn () => $this->cast->discover(),
            /** @param list<CastDevice> $devices */
            static fn (array $devices): Msg => new CastDevicesLoadedMsg($devices),
            fn (\Throwable $e): Msg => new CastDevicesFailedMsg(
                ExceptionSentences::sentence(
                    $e,
                    'cast-screen',
                    Lang::t('cast.discovery_failed'),
                ) . $this->failureDetail(),
            ),
        );
    }

    /** @return array{self, ?\Closure} */
    private function rescan(): array
    {
        $next = clone $this;
        $next->mode = self::MODE_DISCOVERING;
        $next->devices = [];
        $next->loaded = false;
        $next->loading = true;
        $next->error = null;
        $next->selected = 0;

        return [$next, $next->discoverCmd()];
    }

    // ---- cast send -----------------------------------------------------

    /** @return array{self, ?\Closure} */
    private function castSelected(): array
    {
        $device = $this->selectedDevice();
        if ($device === null) {
            return [$this, null];
        }

        // Re-enter, don't duplicate [phlix-console-playback-035]: Enter on the
        // badged live device returns the controls to the session already
        // playing instead of POSTing a SECOND /cast on the same target.
        if ($this->isLive($device)) {
            return $this->enterTransport($device);
        }

        // The in-flight lock [phlix-console-playback-035]: Enter during the
        // round-trip used to fire one POST per keypress (duplicate sessions,
        // last-wins device thrash). While a send is unresolved, further
        // Enters are no-ops; the lock lands with either resolution Msg.
        if ($this->castInFlight) {
            return [$this, null];
        }

        // Capability filter [phlix-console-playback-034]: this screen casts video
        // items, so a device that AFFIRMATIVELY reports it cannot play video
        // (AirPlay audio targets) is refused locally — no lock, no POST, a toast.
        // Unknown capability (null) still casts; only false blocks.
        if ($device->refusesVideo()) {
            return [$this, Cmd::send(new CastFailedMsg(Lang::t('cast.device_no_video')))];
        }

        $next = clone $this;
        $next->castInFlight = true;
        // The picker names the target the locked Enter is waiting on
        // [finding console-playback-041].
        $next->casting = $device;

        // Stop-then-cast [phlix-console-playback-035 / finding
        // console-playback-042]: replacing a live session must not orphan the
        // first stream. Enter on a DIFFERENT device while one is live stops
        // the old transport first and dispatches the replacement cast only
        // once that stop settles. The local refusal gate is consulted BEFORE
        // the stop is built, so a cast that cannot go out (no streamable
        // source / foreign host) never disturbs the live session — the old
        // stream keeps playing and the picker keeps its badge.
        $live = $this->live;
        [$mediaUrl, $refusal] = $this->castGate();
        if ($mediaUrl !== null && $live !== null) {
            return [$next, $this->stopThenCastCmd($live, $device, $mediaUrl)];
        }

        return [$next, $this->castCmd($device, $mediaUrl, $refusal)];
    }

    /**
     * The local cast gate in one pass: the resolved media URL when a cast
     * POST would really go out, and the refusal sentence when it cannot —
     * an empty source [S-playback-29 / playback-048] or a foreign media
     * host [M-CONSOLE-55]. Shared by the picker branch (which must not
     * build a stop for a cast that cannot go out) and {@see castCmd()}, so
     * the two can never drift and the authority gate stays single-sourced
     * [MediaAuthorityWiringTest].
     *
     * @return array{?string, ?string} [mediaUrl, refusal] — exactly one non-null
     */
    private function castGate(): array
    {
        $rawStream = $this->item->streamUrl ?? '';
        if ($rawStream === '') {
            // [S-playback-29 / playback-048] an empty source is not castable at
            // all — the old gate only fired on the foreign-host arm, so the
            // console POSTed media_url:'' and let the device sort it out.
            return [null, Lang::t('cast.no_streamable_source')];
        }

        $mediaUrl = $this->resolveMediaUrl($rawStream);
        if ($mediaUrl === '') {
            return [null, Lang::t('cast.foreign_source')];
        }

        return [$mediaUrl, null];
    }

    /**
     * The poster URL forwarded to the renderer device, on the SAME gated arm
     * as the media URL [finding console-playback-062]: the cast bridge hands
     * this URL to a living-room device to FETCH, so the bare resolveUrl()
     * join was a scheme/host the stream could never carry — a hostile server
     * could point the device at file:// or any foreign host while the media
     * itself stayed authority-pinned. A poster the gate refuses degrades to
     * "no poster" (null), the same arm an empty posterUrl already takes; the
     * cast itself is unaffected — art is optional, the stream is not.
     */
    private function castPosterUrl(): ?string
    {
        $poster = $this->item->posterUrl;
        if ($poster === null || $poster === '') {
            return null;
        }

        $resolved = $this->resolveMediaUrl($poster);

        return $resolved === '' ? null : $resolved;
    }

    /**
     * Dispatch the cast POST for $device on the gate-resolved $mediaUrl and
     * map its round-trip to the started/failed Msgs.
     *
     * @return PromiseInterface<Msg>
     */
    private function castPromise(CastDevice $device, string $mediaUrl): PromiseInterface
    {
        // [S-playback-29 / playback-023] announce the container the item really
        // is: path metadata outranks the (typically extensionless) signed stream
        // URL; if neither proves it, castTo ships no mime claim at all.
        $mime = CastClient::mimeForPath((string) ($this->item->path ?? ''))
            ?? CastClient::mimeForPath($this->item->streamUrl ?? '');

        // The client call itself sits behind the wrap: this promise is built
        // inside stopThenCastCmd's settle arm, where a sync throw would reject
        // the chain past every Msg-mapping arm on this screen.
        return $this->guardedCall(fn (): PromiseInterface => $this->cast->castTo(
            $device,
            $this->item->id,
            $mediaUrl,
            $this->item->name,
            $this->castPosterUrl(),
            $this->item->runtime ?? $this->item->duration,
            $mime,
        ))->then(
            static fn (string $sessionId): Msg => new CastStartedMsg($device),
            static fn (\Throwable $e): Msg => self::expiredOr($e, new CastFailedMsg(ExceptionSentences::sentence($e, 'cast-screen'))),
        );
    }

    /**
     * Stop the live session, THEN cast to the replacement device: the stop is
     * dispatched and settles before the replacement POST is even built, so a
     * second target never strands the first stream [phlix-console-playback-035
     * / finding console-playback-042]. Both settle arms proceed to the cast —
     * a stop that fails (the device may already be gone) is best-effort and
     * the replacement still goes out, the documented residual of the finding.
     * The in-flight lock spans both legs and lands with the chain's final
     * started/failed Msg.
     */
    private function stopThenCastCmd(CastDevice $live, CastDevice $device, string $mediaUrl): \Closure
    {
        // NB: the inner closure must name its captures — PHP captures
        // nothing implicitly, and a bare $device here is an undefined
        // variable, not the outer parameter.
        /** @return PromiseInterface<Msg> */
        $proceed = function () use ($device, $mediaUrl): PromiseInterface {
            return $this->castPromise($device, $mediaUrl);
        };

        return $this->guardedCmd(
            fn (): PromiseInterface => $this->cast->stop($live),
            static fn (string $state): PromiseInterface => $proceed(),
            static fn (\Throwable $e): PromiseInterface => $proceed(),
        );
    }

    /**
     * @param ?string $mediaUrl the gate-resolved cast URL, or null when refused
     * @param ?string $refusal the gate's refusal sentence when $mediaUrl is null
     */
    private function castCmd(CastDevice $device, ?string $mediaUrl, ?string $refusal): \Closure
    {
        // Media-authority gate [M-CONSOLE-55]: the cast bridge hands media_url
        // to a living-room device to fetch — never let a hostile server drive
        // that from an arbitrary host. Refuse locally, before the POST.
        if ($mediaUrl === null) {
            return Cmd::send(new CastFailedMsg((string) $refusal));
        }

        // The promise is BUILT inside the command, so the wrap guards the cast
        // call itself — the old eager build sync-threw before the command ran.
        // The same deferral is what makes the command REPLAYABLE [finding
        // console-playback-076]: building it during an update pass touches the
        // wire zero times and every execution dispatches exactly one POST, the
        // law the double-dispatch pin in CastScreenTest counts both ways.
        // castPromise maps both of its own settle arms to Msgs; the reject arm
        // here only ever sees a SYNCHRONOUS throw from the transport layer
        // (a dead HTTP stack that never handed back a promise), and maps it to
        // the same failure sentence castPromise's async arm would have.
        return $this->guardedCmd(
            fn (): PromiseInterface => $this->castPromise($device, $mediaUrl),
            static fn (Msg $msg): Msg => $msg,
            fn (\Throwable $e): Msg => self::expiredOr($e, new CastFailedMsg(ExceptionSentences::sentence($e, 'cast-screen'))),
        );
    }

    /** @return array{self, ?\Closure} */
    private function onCastStarted(CastDevice $device): array
    {
        return $this->enterTransport($device);
    }

    /**
     * Bind Transport to $device and arm a fresh poll generation — shared by a
     * successful cast send and by re-entering a live session from the badge
     * [phlix-console-playback-035]. A fresh send resolving here is what clears
     * the in-flight lock and stamps the device as the live session.
     *
     * @return array{self, ?\Closure}
     */
    private function enterTransport(CastDevice $device): array
    {
        $next = clone $this;
        $next->mode = self::MODE_TRANSPORT;
        $next->active = $device;
        $next->live = $device;
        $next->castInFlight = false;
        $next->casting = null;
        $next->paused = false;
        $next->state = null;
        // The device position is UNKNOWN until the first status poll lands —
        // deliberately null, not the item's total runtime [phlix-console-playback-032]:
        // seeding runtime × 1000 anchored every pre-poll arrow-seek near the
        // end of the movie. The transport starts from zero: the server cast
        // bridge accepts no start position on ANY backend (wire check for
        // [finding console-playback-068], documented in CastClient's class
        // header), so the resume position the MediaItem DTO carries cannot be
        // threaded into the cast POST — the readout renders 0:00 until the
        // first poll, and the null position keeps the pre-first-poll seek
        // guard in handleTransportKey shut.
        $next->positionMs = null;
        // Arm a fresh poll generation for this device.
        $next->pollEpoch = $this->pollEpoch + 1;

        return [$next, $next->statusTickCmd($next->pollEpoch)];
    }

    // ---- transport -----------------------------------------------------

    /** @return array{self, ?\Closure} */
    private function togglePause(CastDevice $device): array
    {
        // DLNA has no resume endpoint: once paused, Space only ever pauses (a
        // no-op resume would be dishonest). Otherwise Space toggles.
        if ($this->paused && !$device->backend->canResume()) {
            return [$this, null];
        }

        $resume = $this->paused;
        $next = clone $this;
        $next->paused = !$this->paused;

        return [
            $next,
            $this->actionCmd(fn (): PromiseInterface => $resume
                ? $this->cast->resume($device)
                : $this->cast->pause($device)),
        ];
    }

    /** @return array{self, ?\Closure} */
    private function stop(CastDevice $device): array
    {
        // Stop the remote session, and demote to the picker ONLY once the POST
        // settles successfully [finding console-playback-054]: the old arm
        // returned toPicker(sessionStopped: true) beside the still-pending
        // actionCmd, so a failed stop showed the device as released while it
        // kept streaming. While the round-trip is unresolved Transport wears
        // the " · stopping…" badge; a failure keeps the device-live
        // affordance and stays put.
        $next = clone $this;
        $next->stopping = true;

        return [$next, $this->stopCmd(fn (): PromiseInterface => $this->cast->stop($device))];
    }

    /**
     * Map the explicit stop's round-trip to the settle carriers: the success
     * arm demotes, the failure arm keeps Transport. A 401 still surfaces the
     * session expiry through {@see TranslatesAuthErrors}, the same posture as
     * every other reject arm on this screen.
     *
     * @param \Closure(): PromiseInterface<string> $promise
     */
    private function stopCmd(\Closure $promise): \Closure
    {
        return $this->guardedCmd(
            $promise,
            static fn (string $state): Msg => new CastStopDoneMsg(),
            fn (\Throwable $e): Msg => self::expiredOr(
                $e,
                new CastStopFailedMsg(ExceptionSentences::sentence($e, 'cast-screen')),
            ),
        );
    }

    /**
     * The stop POST settled: only now does the session retire — demote to the
     * picker (the epoch bump strands the poll of a session that is over) and
     * clear the badge with the settled stop [finding console-playback-054].
     */
    private function stoppedToPicker(): self
    {
        // toPicker already clears the stopping stamp with the lock.
        return $this->toPicker(sessionStopped: true);
    }

    /**
     * The stop POST failed — the device may still be streaming, so the
     * transport keeps its controls and the live session keeps its badge;
     * only the stopping badge clears [finding console-playback-054].
     */
    private function stopFailed(): self
    {
        $next = clone $this;
        $next->stopping = false;

        return $next;
    }

    /** @return array{self, ?\Closure} */
    private function seekBy(CastDevice $device, int $deltaMs): array
    {
        // The transport key arm already refuses to seek without a known
        // position; the local narrowing keeps the arithmetic total under
        // strict analysis as well.
        $positionMs = $this->positionMs;
        if ($positionMs === null) {
            return [$this, null];
        }

        // Saturating: → at the int ceiling stays an int (plain + would promote
        // to float and TypeError the strict ?int write below).
        $targetMs = max(0, Coerce::clampedAdd($positionMs, $deltaMs));
        $next = clone $this;
        $next->positionMs = $targetMs;

        return [$next, $this->actionCmd(fn (): PromiseInterface => $this->cast->seek($device, $targetMs))];
    }

    /**
     * Map a transport-action call to a done/failed Msg through the shared wrap.
     *
     * @param \Closure(): PromiseInterface<string> $promise
     */
    private function actionCmd(\Closure $promise): \Closure
    {
        return $this->guardedCmd(
            $promise,
            static fn (string $state): Msg => new CastActionDoneMsg($state),
            fn (\Throwable $e): Msg => self::expiredOr($e, new CastActionFailedMsg(ExceptionSentences::sentence($e, 'cast-screen'))),
        );
    }

    /** @return array{self, ?\Closure} */
    private function onStatusTick(int $epoch): array
    {
        // A stale tick (the screen left Transport / re-armed under a new epoch) is
        // dropped, killing that chain.
        if ($this->mode !== self::MODE_TRANSPORT || $epoch !== $this->pollEpoch || $this->active === null) {
            return [$this, null];
        }

        // Fetch the status AND re-arm the next tick under the same epoch.
        return [$this, Cmd::batch($this->statusFetchCmd($this->active, $epoch), $this->statusTickCmd($epoch))];
    }

    private function statusTickCmd(int $epoch): \Closure
    {
        return Cmd::tick(self::STATUS_INTERVAL, static fn (): Msg => new CastStatusTickMsg($epoch));
    }

    private function statusFetchCmd(CastDevice $device, int $epoch): \Closure
    {
        return $this->guardedCmd(
            fn (): PromiseInterface => $this->cast->status($device),
            static fn (CastStatus $status): Msg => new CastStatusLoadedMsg($epoch, $status),
            // A failed status poll is best-effort — keep the last-known line, never crash.
            static fn (\Throwable $e): ?Msg => self::expiredOrNull($e, null),
        );
    }

    // ---- clone-mutate copies -------------------------------------------

    /** @param list<CastDevice> $devices */
    private function withDevices(array $devices): self
    {
        $next = clone $this;
        $next->mode = self::MODE_PICKER;
        $next->devices = $devices;
        $next->loaded = true;
        $next->loading = false;
        $next->error = null;
        $next->selected = $devices === [] ? 0 : min($this->selected, count($devices) - 1);

        return $next;
    }

    private function withError(string $error): self
    {
        $next = clone $this;
        $next->mode = self::MODE_PICKER;
        $next->error = $error;
        $next->loaded = false;
        $next->loading = false;

        return $next;
    }

    /**
     * Return to the picker, dropping the status poll (the epoch bump strands it)
     * and releasing any cast round-trip lock. The live-session badge SURVIVES by
     * default — Esc/q leaves the device playing and the picker keeps the
     * re-entry affordance [phlix-console-playback-035]; only an explicit stop
     * passes $sessionStopped to retire it.
     */
    private function toPicker(bool $sessionStopped = false): self
    {
        $next = clone $this;
        $next->mode = self::MODE_PICKER;
        $next->active = null;
        $next->paused = false;
        $next->state = null;
        $next->positionMs = null;
        $next->castInFlight = false;
        $next->casting = null;
        $next->stopping = false;
        if ($sessionStopped) {
            $next->live = null;
        }
        $next->pollEpoch = $this->pollEpoch + 1;

        return $next;
    }

    private function withStatus(int $epoch, CastStatus $status): self
    {
        // Drop a status that resolved for a superseded poll generation.
        if ($epoch !== $this->pollEpoch) {
            return $this;
        }
        $next = clone $this;
        $next->state = $status->state ?? ($status->active ? 'playing' : 'idle');
        $next->paused = $status->state !== null && strtolower($status->state) === 'paused';
        if ($status->positionMs !== null) {
            $next->positionMs = $status->positionMs;
        }

        return $next;
    }

    private function withState(string $state): self
    {
        if ($state === '') {
            return $this;
        }
        $next = clone $this;
        $next->state = $state;

        return $next;
    }

    private function moveSelection(int $delta): self
    {
        $count = count($this->devices);
        if ($count === 0) {
            return $this;
        }
        $selected = max(0, min($count - 1, $this->selected + $delta));
        if ($selected === $this->selected) {
            return $this;
        }
        $next = clone $this;
        $next->selected = $selected;

        return $next;
    }

    // ---- rendering -----------------------------------------------------

    private function body(): string
    {
        // In Transport mode the bound device is always set (mode + device move
        // together), so render the transport view from it.
        if ($this->mode === self::MODE_TRANSPORT && $this->active !== null) {
            return $this->transportBody($this->active);
        }
        if ($this->mode === self::MODE_DISCOVERING) {
            return "\n  " . Lang::t('cast.searching');
        }
        if ($this->error !== null) {
            return "\n  " . Chrome::errorLine($this->error, $this->cols, $this->theme()) . "\n\n  " . Lang::t('cast.rescan_prompt');
        }
        if ($this->devices === []) {
            return "\n  " . Lang::t('cast.no_devices') . "\n\n  " . Lang::t('cast.rescan_prompt');
        }

        return "\n" . $this->castingLine() . "\n" . $this->deviceTable();
    }

    private function castingLine(): string
    {
        $position = Table::positionIndicator(count($this->devices), $this->selected);
        // The in-flight send is visible [finding console-playback-041]: while
        // the POST /cast is unresolved the head line names the target
        // ("Casting to X…") instead of the launch prompt, so the locked Enter
        // carries a progress affordance rather than looking dead for seconds —
        // the flag's first reader outside the lock's own arms.
        // The swap stays on the SAME line, so the table window never shifts.
        $casting = $this->casting;
        if ($this->isCastInFlight() && $casting !== null) {
            return Lang::t('cast.in_flight', ['device' => $casting->label()]) . $position;
        }

        return Lang::t('cast.launch_prompt', ['name' => $this->item->name]) . $position;
    }

    private function deviceTable(): string
    {
        $rows = [];
        foreach ($this->devices as $device) {
            // Badge the row of a session left playing so it is never orphaned
            // silently, and Enter can re-enter it [phlix-console-playback-035].
            $name = $device->name === '' ? Lang::t('cast.unnamed') : $device->name;
            if ($this->isLive($device)) {
                $name .= Lang::t('cast.badge_live');
            }
            if ($device->refusesVideo()) {
                $name .= Lang::t('cast.badge_no_video');
            }
            $rows[] = [
                $name,
                $device->backend->label(),
                $device->model ?? $device->detail ?? '—',
            ];
        }

        return Table::render([
            ['title' => Lang::t('cast.col_device'), 'width' => 0],
            ['title' => Lang::t('cast.col_type'), 'width' => 14],
            ['title' => Lang::t('cast.col_detail'), 'width' => 28],
        ], $rows, $this->selected, $this->cols - 4, $this->viewportRows());
    }

    private function transportBody(CastDevice $device): string
    {
        $glyph = $this->paused ? '⏸' : '▶';
        // The device state word is a display value: map every internal wire
        // token onto the catalog; an unrecognized one renders the localized
        // 'unknown' rather than leaking the raw string [S-playback-41].
        $normalized = strtolower((string) $this->state);
        $state = match ($normalized !== '' ? $normalized : ($this->paused ? 'paused' : 'playing')) {
            'playing' => Lang::t('cast.state_playing'),
            'paused' => Lang::t('cast.state_paused'),
            'buffering' => Lang::t('cast.state_buffering'),
            'idle' => Lang::t('cast.state_idle'),
            default => Lang::t('cast.state_unknown'),
        };
        $header = Lang::t('cast.casting_to', ['device' => $device->label()]);
        // The stop round-trip is visible [finding console-playback-054]: while
        // the POST is unresolved the header wears a " · stopping…" badge —
        // the demotion below it only ever rides the success arm. The badge is
        // appended BEFORE the cell billing, so it can never push the header
        // past the content panel [CU-054].
        if ($this->stopping) {
            $header .= Lang::t('cast.badge_stopping');
        }
        // CU-054 [finding console-playback-075]: both transport rows are fixed
        // layout inside the content panel (cols - 4 cells), and the now-line
        // leads with the ⏸/▶ reservation glyph while interpolating server
        // text (item name) and catalog prose (the translated state word).
        // The row is billed with the conservative cell scorer and the name
        // slot is truncated to the remainder, so a 2-cell glyph can never
        // push the physical line past the panel and shift its border.
        $budget = max(1, $this->cols - 4);
        $header = DisplayCells::truncate($header, $budget);
        $fixed = 2 + DisplayCells::string($glyph) + 4 + DisplayCells::string($state);
        $name = DisplayCells::truncate($this->item->name, max(1, $budget - $fixed));
        $now = sprintf('  %s %s · %s', $glyph, $name, $state);

        return "\n" . $header . "\n\n" . $now . "\n  " . $this->clockLine();
    }

    /**
     * The transport clock [phlix-console-playback-031]: last-known device
     * position over the item total. Before the first status poll the position
     * renders from the resume seed (0 → 0:00) while the seek guard still
     * treats the real position as unknown; once a poll reports positionMs the
     * readout follows it, and any value past the item's end clamps to the end.
     * Plain digits — no language keys, no width-hostile glyphs.
     */
    private function clockLine(): string
    {
        $positionSeconds = intdiv(max(0, $this->positionMs ?? 0), 1000);
        $totalSeconds = $this->item->runtime ?? $this->item->duration;
        if ($totalSeconds !== null) {
            $totalSeconds = max(0, $totalSeconds);
            $positionSeconds = min($positionSeconds, $totalSeconds);
        }

        return $totalSeconds === null
            ? Clock::format($positionSeconds)
            : Clock::format($positionSeconds) . ' / ' . Clock::format($totalSeconds);
    }

    private function hint(): string
    {
        if ($this->mode === self::MODE_TRANSPORT) {
            return $this->transportHint();
        }

        return Lang::t('cast.picker_hint');
    }

    private function transportHint(): string
    {
        $device = $this->active;
        $space = ($device !== null && !$device->backend->canResume())
            ? Lang::t('cast.hint_space_pause')
            : Lang::t('cast.hint_space_pause_resume');
        $stop = ($device !== null && $device->backend->canStop()) ? Lang::t('cast.hint_stop') : '';
        $seek = ($device !== null && $device->backend->canSeek())
            ? Lang::t('cast.hint_seek')
            : '';

        return $space . $stop . $seek . Lang::t('cast.hint_back');
    }

    private function viewportRows(): int
    {
        // The frame body holds the "Cast … to:" line, then the table (header + rule
        // = 2 extra rows). Window the data rows to the body height less that chrome.
        return max(1, Chrome::bodyHeight($this->rows) - 3);
    }

    /** The highlighted device in the list (null when the selection is out of range). */
    private function selectedDevice(): ?CastDevice
    {
        return $this->devices[$this->selected] ?? null;
    }

    /**
     * True when $device is the unbound live session — matched by backend + id
     * (identity, not object), so re-entry works from any re-discovered list
     * copy [phlix-console-playback-035].
     */
    private function isLive(CastDevice $device): bool
    {
        $live = $this->live;

        return $live !== null && $live->backend === $device->backend && $live->id === $device->id;
    }

    // ---- breadcrumb ----------------------------------------------------

    public function crumbLabel(): string
    {
        return Lang::t('cast.title');
    }

    public function withCrumbs(array $trail): static
    {
        $next = clone $this;
        $next->crumbs = $trail;

        return $next;
    }

    // ---- accessors (for tests) ----------------------------------------

    public function mode(): string
    {
        return $this->mode;
    }

    public function isLoaded(): bool
    {
        return $this->loaded;
    }

    /** @return list<CastDevice> */
    public function deviceList(): array
    {
        return $this->devices;
    }


    public function selectedIndex(): int
    {
        return $this->selected;
    }

    public function activeDevice(): ?CastDevice
    {
        return $this->active;
    }

    public function isPaused(): bool
    {
        return $this->paused;
    }

    public function state(): ?string
    {
        return $this->state;
    }

    /** The current status-poll generation (an armed status tick carries this). */
    public function pollEpoch(): int
    {
        return $this->pollEpoch;
    }

    public function positionMs(): ?int
    {
        return $this->positionMs;
    }

    /** The device left playing after Transport was exited, or null [playback-035]. */
    public function liveDevice(): ?CastDevice
    {
        return $this->live;
    }

    /** True while a cast POST is in flight (the round-trip Enter lock). */
    public function isCastInFlight(): bool
    {
        return $this->castInFlight;
    }

    /** The device the in-flight cast send is going to, or null [finding console-playback-041]. */
    public function castingDevice(): ?CastDevice
    {
        return $this->casting;
    }

    /** True while the explicit `x` stop POST is unresolved [finding console-playback-054]. */
    public function isStopping(): bool
    {
        return $this->stopping;
    }
}
