<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\I18n;

use Phlix\Console\I18n\Lang;
use Phlix\Console\Ui\ConfirmGate;
use PHPUnit\Framework\TestCase;
use SugarCraft\Core\I18n\T;
use SugarCraft\Core\Util\Ansi;

/**
 * Non-en render contract for the ConfirmGate affordance wording
 * [S-cadmin-047 / review console-admin-047]: the (y/n) suffix, the typed
 * instruction prose and the mistype refusal resolve through the catalogs,
 * so a localized gate never bolts fixed English onto a translated question.
 *
 * Expectations are derived from the locale catalogs themselves — a gate
 * still carrying its baked-in English would render the English word in
 * every locale and fail here — while the en control pins the byte-identity
 * with the absorbed dialects the gate owes [review phlix-console-admin-024].
 */
final class ConfirmGateLocalizationTest extends TestCase
{
    /** @var list<string> every non-en shipped locale */
    private const LOCALES = ['es', 'fr', 'de', 'it', 'pt-br', 'ja'];

    /** @return array<string,string> */
    private function cat(string $locale): array
    {
        /** @var array<string,string> $catalog */
        $catalog = require __DIR__ . '/../../resources/lang/' . $locale . '.php';

        return $catalog;
    }

    /** @param array<string,string> $params */
    private function fill(string $template, array $params): string
    {
        return strtr($template, $params);
    }

    protected function setUp(): void
    {
        parent::setUp();
        T::reset();
        Lang::t('recommendations.title'); // registers the real catalog directory
    }

    protected function tearDown(): void
    {
        T::reset();
        parent::tearDown();
    }

    public function testEnglishRendersByteIdenticallyToTheAbsorbedDialects(): void
    {
        // The catalog round-trip must not move a single byte of the en
        // affordance: questions, suffix, bold word, prose and refusal.
        T::setLocale('en');

        $yesNo = ConfirmGate::yesNo('delete', "Delete 'nightly'? The backup file is deleted for good.", 'b-1');
        self::assertSame(
            "Delete 'nightly'? The backup file is deleted for good. (y/n)",
            $yesNo->prompt(),
        );

        $auto = ConfirmGate::typedAutoFire('restore', "Restore 'nightly'? This OVERWRITES current data.", 'b-1', 'restore');
        self::assertSame(
            "Restore 'nightly'? This OVERWRITES current data. Type \e[1m'restore'\e[0m to confirm: ",
            $auto->prompt(),
        );

        $enter = ConfirmGate::typedEnter('restart', 'This will interrupt all active streams.', null, 'restart');
        self::assertSame("Type \e[1m'restart'\e[0m and press Enter to confirm", $enter->instruction());

        $mismatch = ConfirmGate::typedEnter('update', 'Plugin updates can destroy settings.', null, 'update');
        self::assertSame("That didn't match 'update'. Nothing was done.", $mismatch->mismatchSentence());
    }

    public function testYesNoSuffixIsTheLocalizedAffordance(): void
    {
        foreach (self::LOCALES as $locale) {
            T::setLocale($locale);
            $gate = ConfirmGate::yesNo('delete', 'Question.', 'x');

            self::assertSame(
                'Question.' . $this->cat($locale)['confirm.yn_suffix'],
                $gate->prompt(),
                "$locale: (y/n) suffix did not resolve through the catalog",
            );

            if ($locale !== 'ja') {
                // ja keeps the Latin y/n letter pair by convention (pinned in
                // LocaleCatalogsTest); every other locale must not surface
                // the English affordance at all.
                self::assertStringNotContainsString('(y/n)', $gate->prompt(), "$locale: fixed-English suffix leaked");
            }
        }
    }

    public function testTypedInstructionProseResolvesThroughTheCatalog(): void
    {
        foreach (self::LOCALES as $locale) {
            T::setLocale($locale);

            $auto = ConfirmGate::typedAutoFire('merge', 'Question.', 'm1', 'merge');
            self::assertSame(
                $this->fill($this->cat($locale)['confirm.type'], ['{word}' => "'merge'"]),
                Ansi::strip($auto->instruction()),
                "$locale: auto-fire instruction did not resolve through the catalog",
            );

            $enter = ConfirmGate::typedEnter('restart', 'Question.', null, 'restart');
            self::assertSame(
                $this->fill($this->cat($locale)['confirm.type_and_enter'], ['{word}' => "'restart'"]),
                Ansi::strip($enter->instruction()),
                "$locale: Enter-submit instruction did not resolve through the catalog",
            );

            // No baked English survives in the localized prose (the 'Enter'
            // key NAME legitimately rides in de/pt/ja — the English sentence
            // stem never does).
            foreach ([$auto, $enter] as $gate) {
                $stripped = Ansi::strip($gate->instruction());
                self::assertStringNotContainsString('Type ', $stripped, "$locale: fixed-English 'Type' leaked");
                self::assertStringNotContainsString('to confirm', $stripped, "$locale: fixed-English 'to confirm' leaked");
            }
        }
    }

    public function testMismatchSentenceResolvesThroughTheCatalog(): void
    {
        foreach (self::LOCALES as $locale) {
            T::setLocale($locale);
            $gate = ConfirmGate::typedEnter('update', 'Question.', null, 'update');

            self::assertSame(
                $this->fill($this->cat($locale)['confirm.mismatch'], ['{word}' => 'update']),
                $gate->mismatchSentence(),
                "$locale: mistype refusal did not resolve through the catalog",
            );
            self::assertStringNotContainsString(
                "That didn't match",
                $gate->mismatchSentence(),
                "$locale: fixed-English refusal leaked",
            );
        }
    }
}
