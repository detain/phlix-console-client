<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Ui;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\App;
use Phlix\Console\Config\Config;
use Phlix\Console\Config\ServerEntry;
use Phlix\Console\Config\TokenStore;
use Phlix\Console\Media\PosterLoader;
use Phlix\Console\Route;
use Phlix\Console\Screen\LoginScreen;
use Phlix\Console\Store\AuthStore;
use Phlix\Console\Store\LibrariesStore;
use Phlix\Console\Store\MediaStore;
use Phlix\Console\Tests\Api\FakeTransport;
use Phlix\Console\Ui\Theme;
use PHPUnit\Framework\TestCase;
use SugarCraft\Core\Model;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Subscriptions;
use SugarCraft\Image\Mosaic;
use SugarCraft\Toast\Position;
use SugarCraft\Toast\Toast;
use SugarCraft\Toast\ToastType;

/**
 * [finding CONSOLE-SCREENS-QA-004, S-screens-037] sugar-toast anchors its boxes
 * to the canvas it is handed, so the App handing it the whole frame painted every
 * top-anchored alert straight across the chrome: the outer `╭───╮` row — under an
 * http server the row the `auth.insecure_warning` banner is spliced into — the
 * `│ Phlix · …` header, and the content panel's own border. The render test the
 * cure demands pins the opposite: with a toast on screen every chrome row keeps
 * its bytes, and the box paints inside the content pane.
 */
final class ToastContentInteriorTest extends TestCase
{
    /** The probe text painted by the queued alert. */
    private const NEEDLE = 'INTERIOR_PROBE';

    /** Standard Chrome::frame() geometry: 4 chrome rows per edge, 2 rail cells per side. */
    private const CHROME_ROWS = 4;

    private const CHROME_COLS = 2;

    private const COLS = 80;

    private const ROWS = 24;

    /**
     * Acceptance leg 1: the insecure banner keeps the top border row whole while a
     * toast is on screen — the alert no longer truncates or replaces it.
     */
    public function testTheInsecureBannerKeepsTheTopBorderRowWhileAToasts(): void
    {
        $withToast = $this->lines($this->insecureApp($this->probeToast())->view());

        $corner = Theme::frameBorder()->topLeft;
        self::assertStringStartsWith(
            $corner . ' ⚠ This server uses an insecure connection',
            $withToast[0],
            'the warning still rides the top border — the toast box cannot overwrite it',
        );
        self::assertStringEndsWith(Theme::frameBorder()->topRight, $withToast[0], 'the border still closes at the right corner');
        self::assertStringNotContainsString(self::NEEDLE, $withToast[0], 'the alert never paints on the banner row');
    }

    /**
     * Acceptance leg 2: border-row integrity — every chrome row (outer borders,
     * header, both panel-border rails included) is byte-identical to the same
     * frame rendered with an empty toast host.
     */
    public function testEveryChromeRowIsByteIdenticalWithAndWithoutAToast(): void
    {
        $plain = $this->lines($this->insecureApp(null)->view());
        $withToast = $this->lines($this->insecureApp($this->probeToast())->view());

        self::assertSame(count($plain), count($withToast), 'the toast layer never grows or shrinks the frame');

        $chromeRows = [...range(0, self::CHROME_ROWS - 1), ...range(count($plain) - self::CHROME_ROWS, count($plain) - 1)];
        foreach ($chromeRows as $row) {
            self::assertSame($plain[$row], $withToast[$row], "chrome row {$row} is untouched by the alert");
        }
    }

    /**
     * Acceptance leg 3: the box paints inside the content pane — below the panel's
     * top border, above its bottom border, and with both vertical rails still
     * standing on the rows it crosses.
     */
    public function testTheToastPaintsInsideTheContentPane(): void
    {
        $withToast = $this->lines($this->insecureApp($this->probeToast())->view());

        $needleRow = -1;
        foreach ($withToast as $i => $line) {
            if (str_contains($line, self::NEEDLE)) {
                $needleRow = $i;
            }
        }
        self::assertGreaterThan(-1, $needleRow, 'the alert is on the frame');
        self::assertGreaterThanOrEqual(self::CHROME_ROWS, $needleRow, 'the box starts below the panel border, never across it');
        self::assertLessThan(count($withToast) - self::CHROME_ROWS, $needleRow, 'the box stops above the bottom chrome');

        $border = Theme::frameBorder();
        for ($row = $needleRow - 1; $row <= $needleRow + 1; $row++) {
            self::assertStringStartsWith($border->left . $border->left, $withToast[$row], "row {$row} keeps both left rails");
            self::assertStringEndsWith($border->right . $border->right, $withToast[$row], "row {$row} keeps both right rails");
        }
    }

    /**
     * The shape gate: a screen that does not draw the standard chrome is left to
     * the stock full-canvas composite — the cure anchors by recognised geometry,
     * it never force-insets a bespoke layout.
     */
    public function testABespokeFrameKeepsTheStockAnchor(): void
    {
        $api = new ApiClient('https://srv', new FakeTransport());
        $app = new App(
            new Config(servers: [new ServerEntry(id: 's1', label: 'S', url: 'https://srv')], activeServerId: 's1'),
            new AuthStore($api, TokenStore::default()),
            $api,
            new LibrariesStore($api),
            new MediaStore($api),
            new PosterLoader(Mosaic::halfBlock()),
            [['route' => Route::Browse, 'screen' => new BespokeFrameScreen()]],
            toast: $this->probeToast(),
        );

        $lines = $this->lines($app->view());
        $band = implode("\n", array_slice($lines, 0, self::CHROME_ROWS));
        self::assertStringContainsString(self::NEEDLE, $band, 'an unrecognised layout still composites over the whole canvas, box and all');
        self::assertStringStartsWith('bespoke 0', $lines[0], 'the stock path clips the box into row 0, exactly as before the cure');
    }

    /** A host carrying one live alert at the App's default top-right anchor. */
    private function probeToast(): Toast
    {
        return Toast::new()
            ->withPosition(Position::TopRight)
            ->alert(ToastType::Info, self::NEEDLE, microtime(true) + 60.0);
    }

    /** An authenticated-looking App on the login frame over an http:// server. */
    private function insecureApp(?Toast $toast): App
    {
        $api = new ApiClient('http://lab.local:8096', new FakeTransport());
        $config = new Config(
            servers: [new ServerEntry(id: 's1', label: 'S', url: 'http://lab.local:8096')],
            activeServerId: 's1',
        );

        return new App(
            $config,
            new AuthStore($api, TokenStore::default()),
            $api,
            new LibrariesStore($api),
            new MediaStore($api),
            new PosterLoader(Mosaic::halfBlock()),
            [['route' => Route::Login, 'screen' => LoginScreen::create(null, self::COLS, self::ROWS)]],
            cols: self::COLS,
            rows: self::ROWS,
            toast: $toast,
        );
    }

    /** @return list<string> */
    private function lines(string|\SugarCraft\Core\View $view): array
    {
        return explode("\n", (string) $view);
    }
}

/** A frame that is not Chrome::frame() chrome: no border runes the gate can read. */
final class BespokeFrameScreen implements Model
{
    public function init(): ?\Closure
    {
        return null;
    }

    public function update(Msg $msg): array
    {
        return [$this, null];
    }

    public function view(): string
    {
        $lines = [];
        for ($i = 0; $i < 24; $i++) {
            $lines[] = str_pad('bespoke ' . $i, 80);
        }

        return implode("\n", $lines);
    }

    public function subscriptions(): ?Subscriptions
    {
        return null;
    }
}
