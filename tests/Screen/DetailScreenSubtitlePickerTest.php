<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Screen;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Media\PosterLoader;
use Phlix\Console\Msg\DetailLoadedMsg;
use Phlix\Console\Msg\ShowToastMsg;
use Phlix\Console\Msg\SubtitleDownloadedMsg;
use Phlix\Console\Msg\SubtitleSearchFailedMsg;
use Phlix\Console\Msg\SubtitleSearchLoadedMsg;
use Phlix\Console\Screen\DetailScreen;
use Phlix\Console\Store\FavoritesStore;
use Phlix\Console\Store\MediaStore;
use Phlix\Console\Tests\Api\FakeTransport;
use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use React\Promise\PromiseInterface;
use SugarCraft\Core\AsyncCmd;
use SugarCraft\Core\BatchMsg;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Image\Mosaic;

/**
 * The media detail screen's 'u' subtitle candidate picker [S-console-once-15].
 *
 * These tests pin the wire: 'u' searches with GET /api/v1/media/{id}/subtitles/search,
 * the result now opens a picker (the finding's core complaint was a dead count-only
 * toast), and Enter fires the real POST /api/v1/media/{id}/subtitles/download and
 * dispatches SubtitleDownloadedMsg so the player can refresh its track list.
 */
final class DetailScreenSubtitlePickerTest extends TestCase
{
    private FakeTransport $transport;

    public function test_u_opens_the_picker_instead_of_a_dead_count_toast(): void
    {
        $detail = $this->loadedDetail();

        $this->transport->json(200, [
            'candidates' => [
                ['provider' => 'opensubtitles', 'download_id' => 'd1', 'language' => 'en', 'name' => 'Matrix.eng.srt', 'format' => 'srt'],
                ['provider' => 'opensubtitles', 'download_id' => 'd2', 'language' => 'es', 'name' => 'Matrix.esp.srt', 'format' => 'srt'],
            ],
        ]);

        [$awaiting, $cmd] = $detail->update(new KeyMsg(KeyType::Char, 'u'));
        $msg = $this->runBatch($cmd)[0] ?? null;
        self::assertInstanceOf(SubtitleSearchLoadedMsg::class, $msg);
        self::assertCount(2, $msg->candidates);

        [$picker] = $awaiting->update($msg);
        $view = $picker->view();
        self::assertStringContainsString('Matrix.eng.srt', $view, 'the picker lists the first candidate');
        self::assertStringContainsString('Matrix.esp.srt', $view, 'the picker lists the second candidate');
        self::assertStringContainsString('Subtitles — choose one to download:', $view, 'the picker renders its title');
        self::assertSame('GET', $this->transport->requestAt(1)['method']);
        self::assertStringContainsString('/api/v1/media/m1/subtitles/search', $this->transport->requestAt(1)['url']);
    }

    public function test_enter_downloads_the_highlighted_file_and_dispatches_the_message(): void
    {
        $picker = $this->openPicker();

        $this->transport->json(200, ['stream_id' => 's9']);

        [$closed, $cmd] = $picker->update(new KeyMsg(KeyType::Enter));
        $msg = $this->runBatch($cmd)[0] ?? null;
        self::assertInstanceOf(SubtitleDownloadedMsg::class, $msg, 'a successful download dispatches SubtitleDownloadedMsg');
        self::assertSame('m1', $msg->mediaId);
        self::assertSame('POST', $this->transport->requestAt(2)['method']);
        self::assertStringContainsString('/api/v1/media/m1/subtitles/download', $this->transport->requestAt(2)['url']);
        $body = json_decode((string) $this->transport->requestAt(2)['body'], true);
        self::assertSame('opensubtitles', $body['provider']);
        self::assertSame('d1', $body['downloadId']);
        self::assertSame('en', $body['language']);
        self::assertSame('srt', $body['format']);

        self::assertStringNotContainsString('Matrix.eng.srt', $closed->view(), 'the picker closes once the download is dispatched');

        [$done, $notice] = $closed->update(new SubtitleDownloadedMsg('m1'));
        self::assertNotNull($notice, 'the detail screen acknowledges the completed download');
        $toast = $notice();
        self::assertInstanceOf(ShowToastMsg::class, $toast);
        self::assertStringContainsString('Subtitle downloaded', $toast->message);
    }

    public function test_highlight_moves_and_the_second_candidate_downloads_on_enter(): void
    {
        $picker = $this->openPicker();

        [$moved] = $picker->update(new KeyMsg(KeyType::Char, 'j'));
        self::assertStringContainsString('▶ Matrix.esp.srt', $moved->view(), 'j moves the highlight to the second candidate');

        $this->transport->json(200, ['stream_id' => 's10']);
        [, $cmd] = $moved->update(new KeyMsg(KeyType::Enter));
        $msg = $this->runBatch($cmd)[0] ?? null;
        self::assertInstanceOf(SubtitleDownloadedMsg::class, $msg);
        $body = json_decode((string) $this->transport->requestAt(2)['body'], true);
        self::assertSame('d2', $body['downloadId'], 'Enter downloads the highlighted row, not the first row');
    }

    public function test_escape_closes_the_picker_without_any_download_call(): void
    {
        $picker = $this->openPicker();

        [$closed] = $picker->update(new KeyMsg(KeyType::Escape));
        self::assertStringNotContainsString('Matrix.eng.srt', $closed->view(), 'Escape dismisses the picker');
        self::assertSame(2, $this->transport->requestCount(), 'cancelling never touches the download route');
    }

    public function test_an_empty_candidate_list_notices_instead_of_opening_a_picker(): void
    {
        $detail = $this->loadedDetail();

        $this->transport->json(200, ['candidates' => []]);

        [$awaiting, $cmd] = $detail->update(new KeyMsg(KeyType::Char, 'u'));
        $msg = $this->runBatch($cmd)[0] ?? null;
        self::assertInstanceOf(SubtitleSearchLoadedMsg::class, $msg);
        self::assertSame([], $msg->candidates);

        [$screen, $notice] = $awaiting->update($msg);
        self::assertNotNull($notice, 'the empty list produces the no-candidates notice');
        $toast = $notice();
        self::assertInstanceOf(ShowToastMsg::class, $toast);
        self::assertSame('No subtitle candidates were found for this title.', $toast->message);
        self::assertStringNotContainsString('choose one to download', $screen->view(), 'no picker renders without a single candidate');
    }

    public function test_a_failed_search_still_surfaces_the_failure_reason(): void
    {
        $detail = $this->loadedDetail();

        $this->transport->fail(new \RuntimeException('boom'));

        [, $cmd] = $detail->update(new KeyMsg(KeyType::Char, 'u'));
        $msg = $this->runBatch($cmd)[0] ?? null;
        self::assertInstanceOf(SubtitleSearchFailedMsg::class, $msg);

        [, $notice] = $detail->update($msg);
        $toast = $notice();
        self::assertInstanceOf(ShowToastMsg::class, $toast);
        self::assertStringContainsString('Subtitle search failed', $toast->message);
    }

    // ---- harness (mirrors DetailScreenAddToPlaylistTest) -------------------------------------

    /** Open the picker with two candidates and return the picker-state screen. */
    private function openPicker(): DetailScreen
    {
        $detail = $this->loadedDetail();

        $this->transport->json(200, [
            'candidates' => [
                ['provider' => 'opensubtitles', 'download_id' => 'd1', 'language' => 'en', 'name' => 'Matrix.eng.srt', 'format' => 'srt'],
                ['provider' => 'opensubtitles', 'download_id' => 'd2', 'language' => 'es', 'name' => 'Matrix.esp.srt', 'format' => 'srt'],
            ],
        ]);

        [$awaiting, $cmd] = $detail->update(new KeyMsg(KeyType::Char, 'u'));
        $msg = $this->runBatch($cmd)[0] ?? null;
        self::assertInstanceOf(SubtitleSearchLoadedMsg::class, $msg);

        return $awaiting->update($msg)[0];
    }

    private function loadedDetail(): DetailScreen
    {
        $this->transport = (new FakeTransport())->json(200, $this->detailResponse());
        $api = new ApiClient('https://srv', $this->transport);
        $screen = new DetailScreen(
            'm1',
            'The Matrix',
            new MediaStore($api),
            new FavoritesStore($api),
            new PosterLoader(Mosaic::halfBlock()),
            $api->baseUrl(),
            cols: 120,
            rows: 40,
        );

        $msg = $this->runBatch($screen->init())[0];
        self::assertInstanceOf(DetailLoadedMsg::class, $msg);

        return $screen->update($msg)[0];
    }

    /**
     * @param array<string, mixed> $overrides
     *
     * @return array{item: array<string, mixed>}
     */
    private function detailResponse(array $overrides = []): array
    {
        return ['item' => array_merge([
            'id' => 'm1',
            'name' => 'The Matrix',
            'type' => 'movie',
            'year' => 1999,
            'rating' => 'R',
            'runtime' => 136,
            'genres' => ['Action', 'Sci-Fi'],
            'crew' => [
                ['name' => 'The Wachowskis', 'job' => 'Director', 'profile_url' => null],
            ],
            'cast' => [
                ['name' => 'Keanu Reeves', 'role' => 'Neo', 'profile_url' => null],
                ['name' => 'Laurence Fishburne', 'role' => 'Morpheus', 'profile_url' => null],
            ],
            'overview' => 'A hacker discovers the shocking truth about his reality.',
            'poster_url' => 'https://p/m1.jpg',
            'stream_url' => 'https://srv/media/m1/stream?sig=x',
        ], $overrides)];
    }

    /** @return list<Msg> */
    private function runBatch(?\Closure $cmd): array
    {
        if ($cmd === null) {
            return [];
        }

        $result = $cmd();

        if ($result instanceof BatchMsg) {
            $msgs = [];
            foreach ($result->cmds as $child) {
                $msg = $this->runCmd($child);
                if ($msg !== null) {
                    $msgs[] = $msg;
                }
            }

            return $msgs;
        }

        if ($result instanceof AsyncCmd) {
            $msg = $this->await($result->promise);

            return $msg instanceof Msg ? [$msg] : [];
        }

        return $result instanceof Msg ? [$result] : [];
    }

    private function runCmd(\Closure $cmd): ?Msg
    {
        $result = $cmd();
        if ($result instanceof BatchMsg) {
            foreach ($result->cmds as $child) {
                $msg = $this->runCmd($child);
                if ($msg !== null) {
                    return $msg;
                }
            }

            return null;
        }
        if ($result instanceof AsyncCmd) {
            $msg = $this->await($result->promise);
            if ($msg instanceof BatchMsg) {
                foreach ($msg->cmds as $child) {
                    $innerMsg = $this->runCmd($child);
                    if ($innerMsg !== null) {
                        return $innerMsg;
                    }
                }

                return null;
            }

            return $msg;
        }

        return $result instanceof Msg ? $result : null;
    }

    private function await(PromiseInterface $promise, float $timeout = 5.0): mixed
    {
        $state = ['done' => false, 'value' => null, 'error' => null];
        $timer = null;
        $settle = static function () use (&$timer): void {
            if ($timer !== null) {
                Loop::cancelTimer($timer);
                $timer = null;
            }
            Loop::stop();
        };
        $promise->then(
            function ($v) use (&$state, $settle): void {
                $state['value'] = $v;
                $state['done'] = true;
                $settle();
            },
            function ($e) use (&$state, $settle): void {
                $state['error'] = $e;
                $state['done'] = true;
                $settle();
            },
        );

        if (!$state['done']) {
            $timer = Loop::addTimer($timeout, static fn () => Loop::stop());
            Loop::run();
            if ($timer !== null) {
                Loop::cancelTimer($timer);
            }
        }

        if (!$state['done']) {
            throw new \RuntimeException('cmd did not settle in time');
        }
        if ($state['error'] !== null) {
            throw $state['error'];
        }

        return $state['value'];
    }
}
