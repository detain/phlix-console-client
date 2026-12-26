<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Screen;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\Cast\CastBackend;
use Phlix\Console\Api\Cast\CastClient;
use Phlix\Console\Api\Dto\Cast\CastDevice;
use Phlix\Console\Api\Dto\MediaItem;
use Phlix\Console\Config\TokenBundle;
use Phlix\Console\Msg\CastStartedMsg;
use Phlix\Console\Screen\CastScreen;
use Phlix\Console\Tests\Api\FakeTransport;
use Phlix\Console\Ui\DisplayCells;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * [finding console-playback-075 / S-playback-027] The cast transport rows are
 * fixed layout inside the content panel (cols - 4 cells) and interpolate
 * server text (item name, device label) plus the ⏸/▶ reservation glyph into
 * lines the old code never measured.
 *
 * The vendor scorer charges ⏸/▶ ONE cell while an emoji-aware terminal paints
 * TWO, so a reserved glyph in the name slot under-counted the row and the
 * physical line spilled the panel, shifting its border. The cure bills both
 * transport rows with the conservative CU-054 measure (DisplayCells) and
 * truncates the name slot to the remainder. These golden frames pin every
 * transport row at ≤ cols - 4 conservative cells, and pin the ASCII frame
 * byte-for-byte so the reservation costs an ordinary name nothing.
 */
final class CastScreenTransportWidthTest extends TestCase
{
    private const BASE = 'https://srv.example';

    /** @return list<string> */
    private function transportLines(string $item, string $deviceName, int $cols): array
    {
        $transport = (new FakeTransport())
            ->json(200, ['devices' => []])
            ->json(200, ['devices' => []])
            ->json(200, ['devices' => []])
            ->json(200, ['renderers' => []]);
        $api = new ApiClient(self::BASE, $transport);
        $api->setToken(new TokenBundle('a', 'r', 'Bearer', time() + 3600));

        $screen = new CastScreen(
            new CastClient($api),
            MediaItem::fromArray([
                'id' => 'm-1',
                'name' => $item,
                'type' => 'movie',
                'runtime' => 90,
                'stream_url' => 'https://srv.example/media/m-1/stream?sig=x',
            ]),
            self::BASE,
            cols: $cols,
            rows: 24,
        );
        $device = new CastDevice(CastBackend::Chromecast, 'cc-1', $deviceName, null, null, null);
        [$tp] = $screen->update(new CastStartedMsg($device));

        return explode("\n", (string) (new ReflectionMethod($tp, 'transportBody'))->invoke($tp, $device));
    }

    public static function provideWideNameOverflow(): iterable
    {
        // 40 ⏸: 40 vendor cells, 80 conservative cells — the vendor measure
        // waved this through a 36-cell panel while the terminal painted 44+.
        yield 'pause glyph run' => [str_repeat("\u{23F8}", 40), 40];
        yield 'play glyph run' => [str_repeat("\u{25B6}", 40), 40];
        // CJK already scores 2 in the vendor; the conservative bill must agree.
        yield 'cjk run' => [str_repeat('花', 40), 40];
        // Mixed: reserved glyph beside ordinary text at a tight terminal.
        yield 'mixed tight' => ["\u{23F8} \u{23F8} \u{23F8} \u{23F8} Ghost in the Shell \u{25B6}\u{25B6}", 30];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('provideWideNameOverflow')]
    public function testEveryTransportRowFitsThePanelCells(string $itemName, int $cols): void
    {
        $budget = $cols - 4;
        foreach ($this->transportLines($itemName, 'Living Room TV', $cols) as $i => $line) {
            self::assertLessThanOrEqual(
                $budget,
                DisplayCells::string($line),
                "transport row {$i} spills the content panel: [{$line}]",
            );
        }
    }

    public function testAWideDeviceLabelNeverSpillsTheHeaderRow(): void
    {
        $budget = 36;
        $lines = $this->transportLines('The Matrix', str_repeat("\u{23F8}", 30) . ' TV', 40);
        [$header] = $lines;

        self::assertLessThanOrEqual(
            $budget,
            DisplayCells::string($header),
            "the casting-to header spilled: [{$header}]",
        );
    }

    public function testTheAsciiTransportFrameIsByteIdentical(): void
    {
        // Probe half: an ordinary name under the budget is NOT trimmed — the
        // cure must cost plain ASCII nothing.
        $lines = $this->transportLines('The Matrix', 'Living Room TV', 120);

        self::assertSame('  Casting to Living Room TV · Chromecast', $lines[1]);
        self::assertSame('  ▶ The Matrix · Playing', $lines[3]);
    }
}
