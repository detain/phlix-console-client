<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Unit\Msg;

use Phlix\Console\Msg\DetailEntityKind;
use Phlix\Console\Msg\LibraryKind;
use Phlix\Console\Msg\OpenDetailMsg;
use Phlix\Console\Msg\OpenLibraryMsg;
use PHPUnit\Framework\TestCase;
use ReflectionEnum;
use ReflectionParameter;

/**
 * The open-command discriminator pin [S-msg-007].
 *
 * Both Open* carriers route an App transition off a discriminator word, and
 * until this step the words were free-form strings with a silent `default`
 * behind them: a playlist/collection id misspelled as anything fell through
 * to the media-detail fetch, and a library type the client does not know
 * fell through to the poster grid in silence. The cure is enum-backed
 * discriminators ({@see DetailEntityKind}, {@see LibraryKind}, mirroring
 * {@see \Phlix\Console\Msg\ShufflePlayMode}) plus total match arms in
 * src/App.php.
 *
 * These pins convict the shape itself:
 * (a) each carrier's discriminator parameter is TYPED as its enum (a stray
 *     string cannot even construct the message);
 * (b) each enum is string-backed and total over the documented set;
 * (c) the App's two matches name every case and carry no `default` — the
 *     compiler-enforced leg of the acceptance;
 * (d) the wire-boundary parse (LibraryKind::fromWire) traces its fallback
 *     arm and stays silent on mapped values, same posture as S-msg-16.
 */
final class OpenDiscriminatorsEnumTest extends TestCase
{
    /**
     * The discriminator parameter of a carrier's constructor.
     */
    private static function discriminator(string $carrier, string $word): ReflectionParameter
    {
        $constructor = (new \ReflectionClass($carrier))->getConstructor();
        self::assertNotNull($constructor, $carrier . ' must have a constructor');
        foreach ($constructor->getParameters() as $parameter) {
            if ($parameter->getName() === $word) {
                return $parameter;
            }
        }
        self::fail($carrier . ' has no $' . $word . ' parameter — the discriminator word converged elsewhere');
    }

    /**
     * The declared type name of a parameter (nullable/enum types included).
     */
    private static function typeName(ReflectionParameter $parameter): string
    {
        $type = $parameter->getType();
        self::assertNotNull($type, 'the discriminator must be typed, not mixed');

        return $type instanceof \ReflectionNamedType ? $type->getName() : (string) $type;
    }

    public function testOpenDetailDiscriminatorIsEnumBacked(): void
    {
        $parameter = self::discriminator(OpenDetailMsg::class, 'kind');
        self::assertSame(
            DetailEntityKind::class,
            self::typeName($parameter),
            'OpenDetailMsg::$kind must speak the total DetailEntityKind enum'
        );
    }

    public function testOpenLibraryDiscriminatorIsEnumBackedAndSpeaksKind(): void
    {
        $parameter = self::discriminator(OpenLibraryMsg::class, 'kind');
        self::assertSame(
            LibraryKind::class,
            self::typeName($parameter),
            'OpenLibraryMsg::$kind must speak the total LibraryKind enum'
        );
        // The word convergence: the carrier no longer has a `type` parameter.
        $constructor = (new \ReflectionClass(OpenLibraryMsg::class))->getConstructor();
        $words = array_map(
            static fn (ReflectionParameter $p): string => $p->getName(),
            $constructor !== null ? $constructor->getParameters() : []
        );
        self::assertNotContains('type', $words, 'the library discriminator converged on $kind [S-msg-007]');
    }

    public function testBothDiscriminatorsAreStringBackedEnums(): void
    {
        foreach ([DetailEntityKind::class, LibraryKind::class] as $enum) {
            $reflection = new ReflectionEnum($enum);
            self::assertTrue($reflection->isBacked(), $enum . ' must be enum-backed');
            self::assertSame(
                'string',
                (string) $reflection->getBackingType(),
                $enum . ' mirrors a wire word, so its backing is string'
            );
        }
    }

    public function testDetailEntityKindIsTotalOverTheRoutingWords(): void
    {
        self::assertSame(
            ['media', 'playlist', 'collection'],
            array_column(DetailEntityKind::cases(), 'value'),
            'the detail routing set is exactly the three documented words'
        );
    }

    public function testLibraryKindCoversTheServerEnumPlusTheClientUnknown(): void
    {
        // migrations 001 + 035: libraries.type admits exactly these seven;
        // the client adds the '' spelling for a rail whose entry has not
        // arrived (and the fallback for anything stranger).
        self::assertSame(
            ['', 'movie', 'series', 'music', 'photo', 'video', 'book', 'audiobook'],
            array_column(LibraryKind::cases(), 'value'),
            'the library kind set is the server ENUM plus the explicit Unknown case'
        );
    }

    public function testAppMatchesNameEveryCaseAndCarryNoDefault(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 3) . '/src/App.php');

        $detailMatch = self::extractMatch($source, 'match ($msg->kind)');
        foreach (DetailEntityKind::cases() as $case) {
            self::assertStringContainsString(
                'DetailEntityKind::' . ucfirst($case->name),
                $detailMatch,
                'the OpenDetailMsg arm must route ' . $case->value . ' explicitly'
            );
        }
        self::assertStringNotContainsString('default', $detailMatch, 'no silent default behind the detail match');

        $libraryMatch = self::extractMatch($source, 'match ($kind)');
        foreach (LibraryKind::cases() as $case) {
            self::assertStringContainsString(
                'LibraryKind::',
                $libraryMatch,
                'the openLibrary match must route the kinds explicitly'
            );
        }
        foreach (['Music', 'Book', 'Audiobook', 'Photo', 'Movie', 'Series', 'Video', 'Unknown'] as $caseName) {
            self::assertStringContainsString(
                'LibraryKind::' . $caseName,
                $libraryMatch,
                'the openLibrary match must name LibraryKind::' . $caseName
            );
        }
        self::assertStringNotContainsString('default', $libraryMatch, 'no silent default behind the library match');
    }

    public function testKnownWireTypesParseWithoutATrace(): void
    {
        $written = self::captureErrorLog(static function (): void {
            foreach (LibraryKind::cases() as $case) {
                LibraryKind::fromWire($case->value);
            }
        });

        self::assertSame(
            '',
            $written,
            'the trace belongs to the fallback arm only — every mapped wire type stays silent'
        );
    }

    public function testStrayWireTypeTotalisesToUnknownAndTracesOnceNamingTheValue(): void
    {
        $type = 'podcast';

        $result = null;
        $written = self::captureErrorLog(static function () use (&$result, $type): void {
            $result = LibraryKind::fromWire($type);
        });

        self::assertSame(
            LibraryKind::Unknown,
            $result,
            'the TUI must not fail closed: an unmapped wire type still totalises to Unknown'
        );
        self::assertSame(
            1,
            substr_count($written, 'unrecognized library type'),
            'exactly one debug trace per unmapped value'
        );
        self::assertStringContainsString(
            $type,
            $written,
            'the trace names the unknown wire value so the server surprise is diagnosable [S-msg-007]'
        );
    }

    /**
     * The match block starting at $anchor, up to its closing `};`.
     */
    private static function extractMatch(string $source, string $anchor): string
    {
        $start = strpos($source, $anchor);
        self::assertNotFalse($start, 'src/App.php lost the ' . $anchor . ' site the pin guards');
        $end = strpos($source, '};', $start);
        self::assertNotFalse($end, 'unterminated match block at ' . $anchor);

        return substr($source, $start, $end - $start);
    }

    /**
     * Run $body with error_log pointed at a scratch file; return what landed.
     * Same capture idiom as ShufflePlayModeTraceTest.
     */
    private static function captureErrorLog(\Closure $body): string
    {
        $logFile = tempnam(sys_get_temp_dir(), 'phlix-open-kind-trace-');
        self::assertIsString($logFile);
        $previous = ini_get('error_log');
        ini_set('error_log', $logFile);
        try {
            $body();
        } finally {
            ini_set('error_log', $previous === false ? '' : (string) $previous);
        }

        $written = (string) file_get_contents($logFile);
        unlink($logFile);

        return $written;
    }
}
