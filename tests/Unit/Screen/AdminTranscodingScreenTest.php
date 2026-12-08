<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Unit\Screen;

use Phlix\Console\Api\Admin\AdminTranscodingClient;
use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\Dto\Admin\ToneMappingSettings;
use Phlix\Console\Api\Dto\Admin\TranscodingAccelerators;
use Phlix\Console\Msg\ShowToastMsg;
use Phlix\Console\Msg\TranscodingActionDoneMsg;
use Phlix\Console\Msg\TranscodingActionFailedMsg;
use Phlix\Console\Msg\TranscodingFailedMsg;
use Phlix\Console\Msg\TranscodingLoadedMsg;
use Phlix\Console\Screen\AdminTranscodingScreen;
use Phlix\Console\Tests\Api\FakeTransport;
use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use React\Promise\PromiseInterface;
use SugarCraft\Core\AsyncCmd;
use SugarCraft\Core\BatchMsg;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Toast\ToastType;

/**
 * Red-path and handler coverage for the four transcoding carriers
 * [S-msg-17, phlix-console-msg-014]: the paired init fetch (loaded /
 * failed), the save round-trip (action done / action failed), and the
 * arms that consume each one.
 */
final class AdminTranscodingScreenTest extends TestCase
{
    private const LOAD_FAILED = 'Could not load the transcoding settings.';

    private const ACCEL_BODY = [
        'accelerators' => [
            ['name' => 'vaapi', 'encoders' => ['h264_vaapi'], 'isHardware' => true],
            ['name' => 'x264', 'encoders' => ['libx264'], 'isHardware' => false],
        ],
        'ffmpeg_version' => '8.0.1',
        'preferred_accelerator' => 'vaapi',
    ];

    private const TONE_BODY = [
        'tone_mapping_mode' => 'zscale',
        'prefer_hdr_output' => false,
    ];

    public function testTheInitPairResolvesThroughTheLoadedCarrier(): void
    {
        $transport = (new FakeTransport())
            ->json(200, self::ACCEL_BODY)
            ->json(200, self::TONE_BODY);
        $screen = $this->screenWith($transport);

        $msgs = $this->runBatch($screen->init());
        self::assertCount(1, $msgs);
        $msg = $msgs[0];
        self::assertInstanceOf(TranscodingLoadedMsg::class, $msg, 'the paired fetch resolves through its carrier');
        self::assertSame('8.0.1', $msg->accelerators->ffmpegVersion);
        self::assertSame('vaapi', $msg->accelerators->preferredAccelerator);
        self::assertSame('vaapi', $msg->accelerators->accelerators[0]->name);
        self::assertTrue($msg->accelerators->accelerators[0]->isHardware);
        self::assertFalse($msg->accelerators->accelerators[1]->isHardware);
        self::assertSame('zscale', $msg->toneMapping->toneMappingMode);
        self::assertFalse($msg->toneMapping->preferHdrOutput);

        [$loaded, $cmd] = $screen->update($msg);
        self::assertNull($cmd);
        self::assertTrue($loaded->isLoaded());
        self::assertStringContainsString('Tone Mapping', $loaded->view());
        self::assertStringContainsString('vaapi', $loaded->view());
        self::assertStringContainsString('8.0.1', $loaded->view());
    }

    public function testTheRejectedInitPairEmitsTheFailureCarrier(): void
    {
        $transport = (new FakeTransport())->fail(new \RuntimeException('socket died'));
        $screen = $this->screenWith($transport);

        $msg = $this->runBatch($screen->init())[0];
        self::assertInstanceOf(TranscodingFailedMsg::class, $msg, 'the rejected pair lands on the failure carrier');
        self::assertSame(self::LOAD_FAILED, $msg->reason);

        [$errored, $cmd] = $screen->update($msg);
        self::assertNull($cmd);
        self::assertFalse($errored->isLoaded());
        self::assertSame(self::LOAD_FAILED, $errored->error());
        self::assertStringContainsString(self::LOAD_FAILED, $errored->view());
        self::assertStringContainsString('Press r to retry.', $errored->view());
    }

    public function testTheFailedCarrierReplacesLoadedStateWithItsReason(): void
    {
        $screen = $this->loadedScreen();

        [$failed, $cmd] = $screen->update(new TranscodingFailedMsg('nope'));
        self::assertNull($cmd);
        self::assertFalse($failed->isLoaded());
        self::assertSame('nope', $failed->error());
        self::assertStringContainsString('nope', $failed->view());
    }

    public function testTheDoneCarrierToastsAndRefetchesThePage(): void
    {
        $screen = $this->loadedScreen();
        $transport = $this->transport;
        self::assertNotNull($transport);

        $transport
            ->json(200, self::ACCEL_BODY)
            ->json(200, self::TONE_BODY);

        [$idle, $cmd] = $screen->update(new TranscodingActionDoneMsg('Tone-mapping settings updated'));
        self::assertNotNull($cmd, 'the done arm schedules a toast plus a refetch');
        self::assertFalse($idle->isBusy());

        $msgs = $this->runBatch($cmd);
        self::assertCount(2, $msgs);
        self::assertInstanceOf(ShowToastMsg::class, $msgs[0]);
        self::assertSame(ToastType::Success, $msgs[0]->type);
        self::assertSame('Tone-mapping settings updated', $msgs[0]->message);
        self::assertInstanceOf(TranscodingLoadedMsg::class, $msgs[1], 'the done arm refetches the page after the write');
    }

    public function testTheActionFailedCarrierToastsItsReason(): void
    {
        $screen = $this->loadedScreen();

        [$idle, $cmd] = $screen->update(new TranscodingActionFailedMsg('the PUT died'));
        self::assertNotNull($cmd);
        self::assertFalse($idle->isBusy());

        $msgs = $this->runBatch($cmd);
        self::assertCount(1, $msgs);
        self::assertInstanceOf(ShowToastMsg::class, $msgs[0]);
        self::assertSame(ToastType::Error, $msgs[0]->type);
        self::assertSame('the PUT died', $msgs[0]->message);
    }

    public function testTheSaveFlowResolvesThroughTheDoneCarrier(): void
    {
        $screen = $this->loadedScreen();
        $transport = $this->transport;
        self::assertNotNull($transport);

        $transport->json(200, ['tone_mapping_mode' => 'none', 'prefer_hdr_output' => false]);
        [$editing, $openCmd] = $screen->update(new KeyMsg(KeyType::Char, 'e'));
        self::assertNull($openCmd);
        [$mid, $midCmd] = $editing->update(new KeyMsg(KeyType::Enter));
        self::assertNull($midCmd, 'the first Enter only moves focus inside the form');
        [$busy, $saveCmd] = $mid->update(new KeyMsg(KeyType::Enter));
        self::assertNotNull($saveCmd, 'the last Enter submits the tone-mapping form');
        self::assertTrue($busy->isBusy());

        $msgs = $this->runBatch($saveCmd);
        self::assertCount(1, $msgs);
        self::assertInstanceOf(TranscodingActionDoneMsg::class, $msgs[0], 'the accepted PUT lands on the done carrier');
        self::assertSame('Tone-mapping settings updated', $msgs[0]->reason);

        $last = $transport->lastRequest();
        self::assertNotNull($last);
        self::assertStringEndsWith('/api/v1/admin/transcoding/tone-mapping', (string) $last['url']);
    }

    public function testTheRejectedSaveEmitsTheActionFailedCarrier(): void
    {
        $screen = $this->loadedScreen();
        $transport = $this->transport;
        self::assertNotNull($transport);

        $transport->fail(new \RuntimeException('put exploded'));
        [$editing] = $screen->update(new KeyMsg(KeyType::Char, 'e'));
        [$mid] = $editing->update(new KeyMsg(KeyType::Enter));
        [, $saveCmd] = $mid->update(new KeyMsg(KeyType::Enter));
        self::assertNotNull($saveCmd);

        $msgs = $this->runBatch($saveCmd);
        self::assertCount(1, $msgs);
        self::assertInstanceOf(TranscodingActionFailedMsg::class, $msgs[0], 'the rejected PUT lands on the action failure carrier');
        self::assertNotSame('', $msgs[0]->reason);
    }

    // ---- harness --------------------------------------------------------

    private ?FakeTransport $transport = null;

    private function screenWith(FakeTransport $transport): AdminTranscodingScreen
    {
        $api = new ApiClient('https://srv', $transport);

        return new AdminTranscodingScreen(new AdminTranscodingClient($api), cols: 120, rows: 40);
    }

    /**
     * A screen already showing its loaded data, built without spending any
     * transport legs so each test controls its own queue.
     */
    private function loadedScreen(): AdminTranscodingScreen
    {
        $this->transport = new FakeTransport();
        $screen = $this->screenWith($this->transport);
        [$loaded] = $screen->update(new TranscodingLoadedMsg(
            TranscodingAccelerators::fromArray(self::ACCEL_BODY),
            ToneMappingSettings::fromArray(self::TONE_BODY),
        ));

        return $loaded;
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

            return $msg instanceof Msg ? $msg : null;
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
