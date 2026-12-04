<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Screen;

use Phlix\Console\Api\AuthError;
use Phlix\Console\I18n\Lang;
use Phlix\Console\Msg\SessionExpiredMsg;
use SugarCraft\Core\Msg;

/**
 * The AuthError → SessionExpired translation choke point [phlix-console-screens-040].
 *
 * Every screen auth-reject arm asked the same question — "did this failure
 * end the session, and if so say session-expired instead of my screen's
 * generic failure text?" — and 45 screens carried the answer as byte-identical
 * reject arms plus a per-screen private key const copy each (110 translation
 * sites at the sweep). A new screen could silently omit the arm, the const, or
 * the translation; the copy guards in tests/I18n/SessionExpiredCopyTest.php
 * could only police what the sites said, not that every site existed.
 *
 * This trait collapses the shape to one place: the single type test, the
 * single translation-key spelling in the screen layer, and the single
 * SessionExpiredMsg construction — the latter with the Lang::t() call
 * inlined at the construction site, exactly as SessionExpiredCopyTest
 * requires. A reject arm is now written self::expiredOr($e, <fallback>):
 * there is no predicate to misspell and no copy to forge.
 *
 * The census (one live occurrence of each scanned shape in src/Screen/) and
 * the per-screen composition are pinned by
 * {@see \Phlix\Console\Tests\AppSessionTranslationTest}; the arms' behavior
 * stays pinned by the screens' own tests (e.g.
 * {@see \Phlix\Console\Tests\Screen\AdminAuthErrorArmTest}).
 */
trait TranslatesAuthErrors
{
    /**
     * The one translation key every session-expired surface shows, spelled
     * exactly once in the screen layer (PHP 8.3 dropped trait constants, so
     * the key lives in this function's return — the per-screen const copies
     * this replaces are all deleted).
     */
    private static function expiredKey(): string
    {
        return 'auth.session_expired';
    }

    /**
     * THE auth-failure predicate — the only live type test for it in the
     * screen layer. An AuthError is what ApiClient raises when a request 401s
     * and the refresh token is spent: the session is gone, and the App turns
     * any SessionExpiredMsg back into the login screen.
     */
    private static function isSessionExpired(\Throwable $e): bool
    {
        return $e instanceof AuthError;
    }

    /**
     * The session-gone message every auth-reject arm escalates to — the only
     * construction of it in src/, translated at the site.
     */
    private static function sessionExpired(): SessionExpiredMsg
    {
        return new SessionExpiredMsg(Lang::t(self::expiredKey()));
    }

    /**
     * The translated session-expired sentence on its own, for message VOs
     * that take the reason as a plain string argument rather than escalating
     * themselves.
     */
    private static function expiredSentence(): string
    {
        return Lang::t(self::expiredKey());
    }

    /**
     * Auth-reject arm in one call: a session-gone failure escalates to the
     * login round-trip; anything else keeps the screen's own failure message
     * (built eagerly by the caller — every fallback here is a pure readonly
     * value object, ExceptionSentences included, so nothing logs or throws
     * on a path that will not be shown).
     */
    private static function expiredOr(\Throwable $e, Msg $otherwise): Msg
    {
        return self::isSessionExpired($e) ? self::sessionExpired() : $otherwise;
    }

    /**
     * expiredOr() for the nullable arms — the map-to-null reject closures.
     */
    private static function expiredOrNull(\Throwable $e, ?Msg $otherwise): ?Msg
    {
        return self::isSessionExpired($e) ? self::sessionExpired() : $otherwise;
    }

    /**
     * The same choice at string level: screens that fold the reason into a
     * failure VO or toast pick between the session-expired sentence and one
     * of their own keys here, so the predicate stays single-source too.
     */
    private static function expiredSentenceOr(\Throwable $e, string $otherwiseKey): string
    {
        return self::isSessionExpired($e) ? self::expiredSentence() : Lang::t($otherwiseKey);
    }
}
