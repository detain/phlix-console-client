<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Screen;

use Phlix\Console\Api\Admin\AdminParentalClient;
use Phlix\Console\Api\ApiClient;
use Phlix\Console\Api\Dto\Admin\Parental\AccessSchedule;
use Phlix\Console\Api\Dto\Admin\Parental\ProfileStreamLimit;
use Phlix\Console\Api\Dto\Admin\Parental\ProfileTag;
use Phlix\Console\Config\TokenBundle;
use Phlix\Console\Msg\NavigateBackMsg;
use Phlix\Console\Msg\SessionExpiredMsg;
use Phlix\Console\Msg\ShowToastMsg;
use Phlix\Console\Screen\ParentalControlsScreen;
use Phlix\Console\Tests\Api\FakeTransport;
use Phlix\Console\Ui\Theme;
use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use React\Promise\PromiseInterface;
use SugarCraft\Core\AsyncCmd;
use SugarCraft\Core\BatchMsg;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Toast\ToastType;

final class ParentalControlsScreenTest extends TestCase
{
    private const PROFILE_ID = 'p-4f3a9c21-7777-4bbb-9ddd-console';
    private const PROFILE_NAME = 'Kids';

    private function screenWith(FakeTransport $transport): ParentalControlsScreen
    {
        $api = new ApiClient('https://srv', $transport);
        $api->setToken(new TokenBundle('access-1', 'refresh-1', 'Bearer', time() + 3600));

        return new ParentalControlsScreen(new AdminParentalClient($api), self::PROFILE_ID, self::PROFILE_NAME, cols: 120, rows: 40);
    }

    private function runCmd(?\Closure $cmd): ?Msg
    {
        if ($cmd === null) {
            return null;
        }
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

    private function await(PromiseInterface $promise, float $timeout = 2.0): mixed
    {
        $state = ['done' => false, 'value' => null, 'error' => null];
        $promise->then(
            function ($value) use (&$state): void {
                $state['value'] = $value;
                $state['done'] = true;
                Loop::stop();
            },
            function ($error) use (&$state): void {
                $state['error'] = $error;
                $state['done'] = true;
                Loop::stop();
            },
        );

        if (!$state['done']) {
            $timer = Loop::addTimer($timeout, static fn () => Loop::stop());
            Loop::run();
            Loop::cancelTimer($timer);
        }

        if ($state['error'] !== null) {
            throw $state['error'];
        }

        return $state['value'];
    }

    // ---- construction & rendering -----------------------------------------

    public function testConstructsWithDependencies(): void
    {
        $screen = $this->screenWith(new FakeTransport());
        self::assertInstanceOf(ParentalControlsScreen::class, $screen);
    }

    public function testRendersWithoutThrowing(): void
    {
        $screen = $this->screenWith((new FakeTransport())->json(200, ['schedules' => []]));
        $view = $screen->view();
        self::assertIsString($view);
        self::assertStringContainsString('Parental Controls', $view);
        self::assertStringContainsString(self::PROFILE_NAME, $view);
    }

    public function testInitFetchesSchedulesSectionByDefault(): void
    {
        $transport = (new FakeTransport())->json(200, [
            'schedules' => [
                ['id' => 1, 'profile_id' => 42, 'name' => 'Weekday Evenings', 'start_time' => '18:00:00', 'end_time' => '22:00:00', 'days_of_week' => ['mon', 'tue', 'wed', 'thu', 'fri'], 'is_active' => true],
            ],
        ]);
        $screen = $this->screenWith($transport);
        $msg = $this->runCmd($screen->init());
        self::assertInstanceOf(\Phlix\Console\Msg\ParentalSchedulesLoadedMsg::class, $msg);
        self::assertCount(1, $msg->schedules);
        self::assertInstanceOf(AccessSchedule::class, $msg->schedules[0]);
        self::assertStringContainsString(
            '/api/v1/profiles/' . self::PROFILE_ID . '/schedules',
            $transport->requestAt(0)['url']
        );
    }

    public function testCrumbAndThemeAreImmutable(): void
    {
        $screen = $this->screenWith((new FakeTransport())->json(200, ['schedules' => []]));
        self::assertSame('Parental Controls', $screen->crumbLabel());

        $withCrumbs = $screen->withCrumbs(['Admin', 'Users', 'Profiles', 'Parental Controls']);
        self::assertNotSame($screen, $withCrumbs);

        $themed = $screen->withTheme(Theme::midnight());
        self::assertNotSame($screen, $themed);
    }

    public function testResizeReflowsTheView(): void
    {
        $transport = (new FakeTransport())->json(200, [
            'schedules' => [
                ['id' => 1, 'profile_id' => 42, 'name' => 'Weekday Evenings', 'start_time' => '18:00:00', 'end_time' => '22:00:00', 'days_of_week' => ['mon', 'tue', 'wed', 'thu', 'fri'], 'is_active' => true],
            ],
        ]);
        $screen = $this->screenWith($transport);
        $msg = $this->runCmd($screen->init());
        self::assertInstanceOf(\Phlix\Console\Msg\ParentalSchedulesLoadedMsg::class, $msg);
        $loaded = $screen->update($msg)[0];
        self::assertStringContainsString('Weekday Evenings', $loaded->view());
        $resized = $loaded->update(new WindowSizeMsg(60, 20))[0];
        self::assertStringContainsString('Weekday Evenings', $resized->view());
    }

    public function testEscAndQNavigateBack(): void
    {
        $screen = $this->screenWith((new FakeTransport())->json(200, ['schedules' => []]));
        [, $escCmd] = $screen->update(new KeyMsg(KeyType::Escape));
        self::assertInstanceOf(NavigateBackMsg::class, $this->runCmd($escCmd));

        [, $qCmd] = $screen->update(new KeyMsg(KeyType::Char, 'q'));
        self::assertInstanceOf(NavigateBackMsg::class, $this->runCmd($qCmd));
    }

    public function testAnUnhandledKeyIsANoOp(): void
    {
        $screen = $this->screenWith((new FakeTransport())->json(200, ['schedules' => []]));
        [$next, $cmd] = $screen->update(new KeyMsg(KeyType::Char, 'z'));
        self::assertSame($screen, $next);
        self::assertNull($cmd);
    }

    public function testLoadingStateBeforeSchedules(): void
    {
        $screen = $this->screenWith((new FakeTransport())->json(200, [
            'schedules' => [
                ['id' => 1, 'profile_id' => 42, 'name' => 'Weekday Evenings', 'start_time' => '18:00:00', 'end_time' => '22:00:00', 'days_of_week' => ['mon', 'tue', 'wed', 'thu', 'fri'], 'is_active' => true],
            ],
        ]));
        self::assertStringContainsString('Loading schedules', $screen->view());
    }

    /**
     * [S-screens-23 fix1 / review r1 MINOR-2] The loading panel, the section
     * tab labels and the breadcrumb must come from the catalog in the active
     * locale — a silent English re-hardcode of the parental.* conversion
     * (parts 2-4 regression class) reddens this pin.
     */
    public function testTheLoadingStateAndCrumbSpeakTheActiveLocale(): void
    {
        $screen = $this->screenWith((new FakeTransport())->json(200, ['schedules' => []]));

        \SugarCraft\Core\I18n\T::setLocale('de');
        try {
            $view = $screen->view();
            $crumb = $screen->crumbLabel();
        } finally {
            \SugarCraft\Core\I18n\T::setLocale('en');
        }

        self::assertStringContainsString('Zeitpläne', $view, 'in the German locale the section tab and loading prose render the catalog label');
        self::assertStringNotContainsString('Schedules', $view, 'the English literal must not survive into a localized render');
        self::assertSame('Jugendschutz', $crumb, 'the breadcrumb reuses the catalog adminmenu label in the active locale');
    }

    public function testTagsTabFetchesTags(): void
    {
        $transport = (new FakeTransport())
            ->json(200, ['schedules' => []])  // initial schedules fetch
            ->json(200, ['tags' => []]);      // tags fetch on section switch
        $screen = $this->screenWith($transport);

        // Init fetches schedules
        $msg = $this->runCmd($screen->init());
        self::assertInstanceOf(\Phlix\Console\Msg\ParentalSchedulesLoadedMsg::class, $msg);

        // Move to tags section
        $withTags = $screen->update($msg)[0]->update(new KeyMsg(KeyType::Right))[0];
        $loadedTags = $withTags->update(new KeyMsg(KeyType::Char, 'r'))[0];
        self::assertStringContainsString(
            '/api/v1/profiles/' . self::PROFILE_ID . '/tags',
            $transport->requestAt(1)['url']
        );
    }

    public function testStreamLimitsTabFetchesStreamLimits(): void
    {
        $transport = (new FakeTransport())
            ->json(200, ['schedules' => []])
            ->json(200, ['tags' => []])
            ->json(200, ['stream_limits' => ['max_concurrent_streams' => 3, 'max_total_bandwidth_kbps' => 1000]]);
        $screen = $this->screenWith($transport);

        $msg = $this->runCmd($screen->init());
        self::assertInstanceOf(\Phlix\Console\Msg\ParentalSchedulesLoadedMsg::class, $msg);

        // Navigate to stream limits
        $s1 = $screen->update($msg)[0]->update(new KeyMsg(KeyType::Right))[0];
        $s2 = $s1->update(new KeyMsg(KeyType::Right))[0];
        $s3 = $s2->update(new KeyMsg(KeyType::Char, 'r'))[0];
        self::assertStringContainsString(
            '/api/v1/profiles/' . self::PROFILE_ID . '/stream-limits',
            $transport->requestAt(2)['url']
        );
    }

    // ---- mutation admin call tests -----------------------------------------

    public function testCreateProfileSchedulePostsToCorrectEndpoint(): void
    {
        $transport = (new FakeTransport())
            ->json(200, ['schedules' => []])
            ->json(200, ['message' => 'Schedule created']);
        $screen = $this->screenWith($transport);

        $msg = $this->runCmd($screen->init());
        self::assertInstanceOf(\Phlix\Console\Msg\ParentalSchedulesLoadedMsg::class, $msg);

        // 'c' opens the create form; Tab×4 moves focus through fields to isActive (the last
        // non-skippable field) where Enter submits the filled-in defaults.
        $formScreen = $screen->update($msg)[0];
        $formScreen = $formScreen->update(new KeyMsg(KeyType::Char, 'c'))[0];
        $formScreen = $formScreen->update(new KeyMsg(KeyType::Char, 'W'))[0];
        $formScreen = $formScreen->update(new KeyMsg(KeyType::Tab))[0];
        $formScreen = $formScreen->update(new KeyMsg(KeyType::Tab))[0];
        $formScreen = $formScreen->update(new KeyMsg(KeyType::Tab))[0];
        $formScreen = $formScreen->update(new KeyMsg(KeyType::Tab))[0];
        $formScreen = $formScreen->update(new KeyMsg(KeyType::Enter))[0];

        self::assertSame('POST', $transport->requestAt(1)['method']);
        self::assertStringContainsString(
            '/api/v1/profiles/' . self::PROFILE_ID . '/schedules',
            $transport->requestAt(1)['url']
        );
    }

    public function testDeleteProfileScheduleDeletesToCorrectEndpoint(): void
    {
        $transport = (new FakeTransport())
            ->json(200, [
                'schedules' => [
                    ['id' => 1, 'profile_id' => 42, 'name' => 'Weekday Evenings', 'start_time' => '18:00:00', 'end_time' => '22:00:00', 'days_of_week' => ['mon', 'tue', 'wed', 'thu', 'fri'], 'is_active' => true],
                ],
            ])
            ->json(200, ['message' => 'Schedule deleted']);
        $screen = $this->screenWith($transport);

        $msg = $this->runCmd($screen->init());
        self::assertInstanceOf(\Phlix\Console\Msg\ParentalSchedulesLoadedMsg::class, $msg);

        // Schedules are already loaded via init(). 'x' arms the inline delete confirm; 'y' confirms it.
        $next = $screen->update($msg)[0];
        $armed = $next->update(new KeyMsg(KeyType::Char, 'x'))[0];
        $armed->update(new KeyMsg(KeyType::Char, 'y'));

        self::assertSame('DELETE', $transport->requestAt(1)['method']);
        self::assertStringContainsString(
            '/api/v1/profiles/' . self::PROFILE_ID . '/schedules/1',
            $transport->requestAt(1)['url']
        );
    }

    public function testAddProfileTagPostsToCorrectEndpoint(): void
    {
        $transport = (new FakeTransport())
            ->json(200, ['schedules' => []])
            ->json(200, ['tags' => []])
            ->json(200, ['message' => 'Tag added']);
        $screen = $this->screenWith($transport);

        $msg = $this->runCmd($screen->init());
        self::assertInstanceOf(\Phlix\Console\Msg\ParentalSchedulesLoadedMsg::class, $msg);

        // Navigate to tags section (Right arrow)
        $s1 = $screen->update($msg)[0]->update(new KeyMsg(KeyType::Right))[0];
        // 'c' opens the create form; Tab×2 moves focus through fields to tagType (the last
        // non-skippable field) where Enter submits the filled-in defaults.
        $formScreen = $s1->update(new KeyMsg(KeyType::Char, 'c'))[0];
        $formScreen = $formScreen->update(new KeyMsg(KeyType::Char, 'W'))[0];
        $formScreen = $formScreen->update(new KeyMsg(KeyType::Tab))[0];
        $formScreen = $formScreen->update(new KeyMsg(KeyType::Tab))[0];
        $formScreen = $formScreen->update(new KeyMsg(KeyType::Enter))[0];

        self::assertSame('POST', $transport->requestAt(2)['method']);
        self::assertStringContainsString(
            '/api/v1/profiles/' . self::PROFILE_ID . '/tags',
            $transport->requestAt(2)['url']
        );
    }

    public function testTagGateMirrorsTheServerByteCeiling(): void
    {
        // [S-screens-058 r1 cure] this gate is a MIRROR of the live server
        // contract, not a display budget: ProfileTagController::createForProfile
        // (phlix-server/src/Server/Http/Controllers/ProfileTagController.php:151)
        // refuses strlen($tag) > 100 with a 400. 60 'é' runes are 120 BYTES, so
        // the server rejects them; the client must refuse them inline with
        // parental.err_tag_length rather than POST into that 400. (The r1-
        // convicted landing billed display cells here — 60 cells fits 100 — and
        // shipped a tag the server answers with a raw API failure; red there.)
        $transport = (new FakeTransport())
            ->json(200, ['schedules' => []])
            ->json(200, ['tags' => []]);
        $screen = $this->screenWith($transport);
        $msg = $this->runCmd($screen->init());

        $s1 = $screen->update($msg)[0]->update(new KeyMsg(KeyType::Right))[0];
        $form = $s1->update(new KeyMsg(KeyType::Char, 'c'))[0];
        $form = $this->type($form, str_repeat('é', 60));
        $form = $this->tab($form, 2);
        [$next, $cmd] = $form->update(new KeyMsg(KeyType::Enter));

        self::assertNull($cmd, 'a 120-byte tag is refused client-side — the server 400s it');
        self::assertStringContainsString('Tag must be 1–100 characters.', $next->view());
        self::assertSame(2, $transport->requestCount(), 'the refused tag issues no POST');
    }

    public function testTagGateAcceptsATagAtTheServerByteBoundary(): void
    {
        // The accept leg of the same mirror: 50 'é' are exactly 100 bytes, inside
        // the server's strlen ceiling, so the tag must POST — the byte gate is a
        // mirror of the server's unit, not a blanket ban on multibyte tags.
        $transport = (new FakeTransport())
            ->json(200, ['schedules' => []])
            ->json(200, ['tags' => []])
            ->json(200, ['message' => 'Tag added']);
        $screen = $this->screenWith($transport);
        $msg = $this->runCmd($screen->init());

        $s1 = $screen->update($msg)[0]->update(new KeyMsg(KeyType::Right))[0];
        $form = $s1->update(new KeyMsg(KeyType::Char, 'c'))[0];
        $form = $this->type($form, str_repeat('é', 50));
        $form = $this->tab($form, 2);
        [, $cmd] = $form->update(new KeyMsg(KeyType::Enter));

        self::assertNotNull($cmd, 'a 100-byte tag is inside the server contract and must POST');
        $this->runCmd($cmd);
        self::assertSame('POST', $transport->requestAt(2)['method']);
    }

    public function testScheduleNameGateCountsCodepointsNotCells(): void
    {
        // [S-screens-058 r1 cure] the schedule-name gate is a STORAGE limit
        // mirror: access_schedules.name is VARCHAR(100) under utf8mb4 — 100
        // CHARACTERS — and AccessScheduleController enforces no length at all.
        // 60 花 are 60 codepoints (server-legal) but 120 display cells; the
        // r1-convicted landing billed cells here and refused a name the server
        // accepts and the column stores. Red under the cell math.
        $transport = (new FakeTransport())
            ->json(200, ['schedules' => []])
            ->json(201, ['schedule_id' => 2, 'message' => 'Schedule created']);
        $screen = $this->screenWith($transport);
        $msg = $this->runCmd($screen->init());
        $loaded = $screen->update($msg)[0];

        $form = $this->tab($this->type($loaded->update(new KeyMsg(KeyType::Char, 'c'))[0], str_repeat('花', 60)), 4);
        [, $cmd] = $form->update(new KeyMsg(KeyType::Enter));

        self::assertNotNull($cmd, 'a 60-codepoint / 120-cell name is server-legal and must POST');
        $this->runCmd($cmd);
        self::assertSame(2, $transport->requestCount());
        self::assertSame('POST', $transport->requestAt(1)['method']);
        $body = json_decode($transport->requestAt(1)['body'], true);
        self::assertSame(str_repeat('花', 60), $body['name']);
    }

    public function testDeleteProfileTagDeletesToCorrectEndpoint(): void
    {
        $transport = (new FakeTransport())
            ->json(200, ['schedules' => []])
            ->json(200, ['tags' => [['id' => 1, 'profile_id' => 42, 'tag' => 'restricted', 'type' => 'blocked']]])
            ->json(200, ['message' => 'Tag removed']);
        $screen = $this->screenWith($transport);

        $msg = $this->runCmd($screen->init());
        self::assertInstanceOf(\Phlix\Console\Msg\ParentalSchedulesLoadedMsg::class, $msg);

        // Navigate to tags section
        $s1 = $screen->update($msg)[0]->update(new KeyMsg(KeyType::Right))[0];
        // Manually load tags into screen state so selectedItem() works
        $tagMsg = new \Phlix\Console\Msg\ParentalTagsLoadedMsg([
            \Phlix\Console\Api\Dto\Admin\Parental\ProfileTag::fromArray([
                'id' => 1,
                'profile_id' => 42,
                'tag' => 'restricted',
                'tag_type' => 'blocked',
            ]),
        ]);
        $s1 = $s1->update($tagMsg)[0];
        // 'x' arms the inline delete confirm; 'y' confirms it.
        $armed = $s1->update(new KeyMsg(KeyType::Char, 'x'))[0];
        $armed->update(new KeyMsg(KeyType::Char, 'y'));

        self::assertSame('DELETE', $transport->requestAt(2)['method']);
        self::assertStringContainsString(
            '/api/v1/profiles/' . self::PROFILE_ID . '/tags/1',
            $transport->requestAt(2)['url']
        );
    }

    public function testUpdateProfileStreamLimitsPutsToCorrectEndpoint(): void
    {
        $transport = (new FakeTransport())
            ->json(200, ['schedules' => []])
            ->json(200, ['tags' => []])
            ->json(200, ['stream_limits' => ['max_concurrent_streams' => 3, 'max_total_bandwidth_kbps' => 1000]])
            ->json(200, ['message' => 'Stream limits updated']);
        $screen = $this->screenWith($transport);

        $msg = $this->runCmd($screen->init());
        self::assertInstanceOf(\Phlix\Console\Msg\ParentalSchedulesLoadedMsg::class, $msg);

        // Navigate to stream limits section (Right arrow twice)
        $s1 = $screen->update($msg)[0]->update(new KeyMsg(KeyType::Right))[0];
        $s2 = $s1->update(new KeyMsg(KeyType::Right))[0];
        // 'u' opens the update form; Tab×2 moves focus through fields to maxTotalBandwidthKbps
        // (the last field) where Enter submits the filled-in defaults.
        $formScreen = $s2->update(new KeyMsg(KeyType::Char, 'u'))[0];
        $formScreen = $formScreen->update(new KeyMsg(KeyType::Tab))[0];
        $formScreen = $formScreen->update(new KeyMsg(KeyType::Tab))[0];
        $formScreen = $formScreen->update(new KeyMsg(KeyType::Enter))[0];

        self::assertSame('PUT', $transport->requestAt(3)['method']);
        self::assertStringContainsString(
            '/api/v1/profiles/' . self::PROFILE_ID . '/stream-limits',
            $transport->requestAt(3)['url']
        );
    }

    // ---- message-consumption arms (S-screens-39) --------------------------

    public function testStreamLimitsLoadedMsgRendersTheLimitsSection(): void
    {
        $transport = (new FakeTransport())->json(200, ['schedules' => []]);
        $screen = $this->screenWith($transport);
        $msg = $this->runCmd($screen->init());
        self::assertInstanceOf(\Phlix\Console\Msg\ParentalSchedulesLoadedMsg::class, $msg);

        $s1 = $screen->update($msg)[0]->update(new KeyMsg(KeyType::Right))[0];
        $s2 = $s1->update(new KeyMsg(KeyType::Right))[0];

        [$next, $cmd] = $s2->update(new \Phlix\Console\Msg\ParentalStreamLimitsLoadedMsg(
            ProfileStreamLimit::fromArray(['max_concurrent_streams' => 2, 'max_total_bandwidth_kbps' => 500]),
        ));
        self::assertNull($cmd);
        $view = $next->view();
        self::assertStringContainsString('Max concurrent streams: 2', $view);
        self::assertStringContainsString('Max total bandwidth: 500 Kbps', $view);
    }

    public function testActionDoneMsgToastsAndRefetchesTheSection(): void
    {
        $transport = (new FakeTransport())->json(200, ['schedules' => []]);
        $screen = $this->screenWith($transport);
        $msg = $this->runCmd($screen->init());
        self::assertInstanceOf(\Phlix\Console\Msg\ParentalSchedulesLoadedMsg::class, $msg);
        $loaded = $screen->update($msg)[0];

        [, $cmd] = $loaded->update(new \Phlix\Console\Msg\ParentalActionDoneMsg('Schedule updated'));
        $msgs = $this->runCmdAll($cmd);

        self::assertNotEmpty($msgs);
        $toast = $msgs[0];
        self::assertInstanceOf(ShowToastMsg::class, $toast);
        self::assertSame(ToastType::Success, $toast->type);
        self::assertSame('Schedule updated', $toast->message);
        // init GET + the post-action refetch GET
        self::assertSame(2, $transport->requestCount());
        self::assertSame('GET', $transport->requestAt(1)['method']);
        self::assertStringContainsString(
            '/api/v1/profiles/' . self::PROFILE_ID . '/schedules',
            $transport->requestAt(1)['url']
        );
    }

    public function testActionDoneMsgWithEmptyMessageToastsDone(): void
    {
        $transport = (new FakeTransport())->json(200, ['schedules' => []]);
        $screen = $this->screenWith($transport);
        $msg = $this->runCmd($screen->init());
        $loaded = $screen->update($msg)[0];

        [, $cmd] = $loaded->update(new \Phlix\Console\Msg\ParentalActionDoneMsg(''));
        $msgs = $this->runCmdAll($cmd);

        self::assertNotEmpty($msgs);
        self::assertInstanceOf(ShowToastMsg::class, $msgs[0]);
        self::assertSame(ToastType::Success, $msgs[0]->type);
        self::assertSame('Done', $msgs[0]->message);
    }

    // ---- schedule edit atomicity (S-screens-39) ----------------------------

    public function testScheduleEditCreatesReplacementBeforeDeletingOriginal(): void
    {
        $transport = (new FakeTransport())
            ->json(200, [
                'schedules' => [
                    ['id' => 1, 'profile_id' => 42, 'name' => 'Weekday Evenings', 'start_time' => '18:00:00', 'end_time' => '22:00:00', 'days_of_week' => ['mon', 'tue', 'wed', 'thu', 'fri'], 'is_active' => true],
                ],
            ])
            ->json(201, ['schedule_id' => 2, 'message' => 'Schedule created'])
            ->json(200, ['message' => 'Schedule deleted']);
        $screen = $this->screenWith($transport);

        $msg = $this->runCmd($screen->init());
        $loaded = $screen->update($msg)[0];

        // 'E' opens the edit form pre-filled; Tab×4 walks to the last field, Enter submits.
        $form = $loaded->update(new KeyMsg(KeyType::Char, 'E'))[0];
        $form = $this->tab($form, 4);
        [$busy, $cmd] = $form->update(new KeyMsg(KeyType::Enter));

        $done = $this->runCmd($cmd);
        self::assertInstanceOf(\Phlix\Console\Msg\ParentalActionDoneMsg::class, $done);
        self::assertSame('Schedule updated', $done->reason);

        // The flip under test: request 1 is the create, request 2 the delete.
        self::assertSame('POST', $transport->requestAt(1)['method']);
        self::assertStringContainsString(
            '/api/v1/profiles/' . self::PROFILE_ID . '/schedules',
            $transport->requestAt(1)['url']
        );
        self::assertSame('DELETE', $transport->requestAt(2)['method']);
        self::assertStringContainsString(
            '/api/v1/profiles/' . self::PROFILE_ID . '/schedules/1',
            $transport->requestAt(2)['url']
        );

        $body = json_decode($transport->requestAt(1)['body'], true);
        self::assertIsArray($body);
        self::assertSame('Weekday Evenings', $body['name']);
        self::assertSame(['mon', 'tue', 'wed', 'thu', 'fri'], $body['days_of_week']);
    }

    public function testFailedScheduleEditNeverDeletesTheOriginal(): void
    {
        $transport = (new FakeTransport())
            ->json(200, [
                'schedules' => [
                    ['id' => 1, 'profile_id' => 42, 'name' => 'Weekday Evenings', 'start_time' => '18:00:00', 'end_time' => '22:00:00', 'days_of_week' => ['mon', 'tue', 'wed', 'thu', 'fri'], 'is_active' => true],
                ],
            ])
            ->json(400, ['error' => 'Name already in use']);
        $screen = $this->screenWith($transport);

        $msg = $this->runCmd($screen->init());
        $loaded = $screen->update($msg)[0];
        $form = $this->tab($loaded->update(new KeyMsg(KeyType::Char, 'E'))[0], 4);
        [$busy, $cmd] = $form->update(new KeyMsg(KeyType::Enter));

        $toast = $this->runCmd($cmd);
        self::assertInstanceOf(ShowToastMsg::class, $toast);
        self::assertSame(ToastType::Error, $toast->type);
        self::assertSame('Name already in use', $toast->message);

        // GET init + the failed POST only: no DELETE was ever dispatched.
        self::assertSame(2, $transport->requestCount());
        self::assertSame('POST', $transport->requestAt(1)['method']);
        self::assertStringContainsString('Weekday Evenings', $busy->view());
    }

    public function testDeleteFailureAfterCreatedReplacementIsDisclosed(): void
    {
        $transport = (new FakeTransport())
            ->json(200, [
                'schedules' => [
                    ['id' => 1, 'profile_id' => 42, 'name' => 'Weekday Evenings', 'start_time' => '18:00:00', 'end_time' => '22:00:00', 'days_of_week' => ['mon', 'tue', 'wed', 'thu', 'fri'], 'is_active' => true],
                ],
            ])
            ->json(201, ['schedule_id' => 2, 'message' => 'Schedule created'])
            ->json(404, ['error' => 'Schedule not found']);
        $screen = $this->screenWith($transport);

        $msg = $this->runCmd($screen->init());
        $loaded = $screen->update($msg)[0];
        $form = $this->tab($loaded->update(new KeyMsg(KeyType::Char, 'E'))[0], 4);
        [, $cmd] = $form->update(new KeyMsg(KeyType::Enter));

        $done = $this->runCmd($cmd);
        self::assertInstanceOf(\Phlix\Console\Msg\ParentalActionDoneMsg::class, $done);
        self::assertSame(
            'Schedule saved, but the previous schedule could not be removed. Delete the duplicate.',
            $done->reason,
        );
    }

    // ---- form validation reporting (S-screens-39) --------------------------

    public function testUnknownDayTokenIsReportedNotSilentlyDropped(): void
    {
        $transport = (new FakeTransport())->json(200, ['schedules' => []]);
        $screen = $this->screenWith($transport);
        $msg = $this->runCmd($screen->init());
        $loaded = $screen->update($msg)[0];

        $form = $this->type($loaded->update(new KeyMsg(KeyType::Char, 'c'))[0], 'X');
        $form = $this->tab($form, 3);                    // start → end → days
        $form = $this->backspace($form, 19);             // clear 'mon,tue,wed,thu,fri'
        $form = $this->type($form, 'mon,fun');
        $form = $this->tab($form, 1);                    // → isActive
        [$next, $cmd] = $form->update(new KeyMsg(KeyType::Enter));

        self::assertNull($cmd);
        self::assertStringContainsString('Unknown day: fun', $next->view());
        self::assertSame(1, $transport->requestCount());
        // The rejected entry stays visible for correction, not silently rewritten.
        self::assertStringContainsString('mon,fun', $next->view());
    }

    public function testWellFormedButOutOfRangeTimeIsRejected(): void
    {
        $transport = (new FakeTransport())->json(200, ['schedules' => []]);
        $screen = $this->screenWith($transport);
        $msg = $this->runCmd($screen->init());
        $loaded = $screen->update($msg)[0];

        $form = $this->type($loaded->update(new KeyMsg(KeyType::Char, 'c'))[0], 'X');
        $form = $this->tab($form, 1);                    // → startTime
        $form = $this->backspace($form, 8);              // clear '08:00:00'
        $form = $this->type($form, '99:99');
        $form = $this->tab($form, 3);                    // → end → days → isActive
        [$next, $cmd] = $form->update(new KeyMsg(KeyType::Enter));

        self::assertNull($cmd);
        self::assertStringContainsString('Invalid start time. Use a time within a single day', $next->view());
        self::assertSame(1, $transport->requestCount());
    }

    public function testScheduleNameLimitCountsCharactersNotBytes(): void
    {
        $transport = (new FakeTransport())
            ->json(200, ['schedules' => []])
            ->json(201, ['schedule_id' => 2, 'message' => 'Schedule created']);
        $screen = $this->screenWith($transport);
        $msg = $this->runCmd($screen->init());
        $loaded = $screen->update($msg)[0];

        $name = str_repeat('é', 100);                    // 200 bytes, 100 characters
        $form = $this->tab($this->type($loaded->update(new KeyMsg(KeyType::Char, 'c'))[0], $name), 4);
        [, $cmd] = $form->update(new KeyMsg(KeyType::Enter));

        self::assertSame(2, $transport->requestCount());
        self::assertSame('POST', $transport->requestAt(1)['method']);
        $body = json_decode($transport->requestAt(1)['body'], true);
        self::assertSame($name, $body['name']);
    }

    public function testScheduleNameOverOneHundredCharactersIsRejected(): void
    {
        $transport = (new FakeTransport())->json(200, ['schedules' => []]);
        $screen = $this->screenWith($transport);
        $msg = $this->runCmd($screen->init());
        $loaded = $screen->update($msg)[0];

        $form = $this->tab($this->type($loaded->update(new KeyMsg(KeyType::Char, 'c'))[0], str_repeat('é', 101)), 4);
        [$next, $cmd] = $form->update(new KeyMsg(KeyType::Enter));

        self::assertNull($cmd);
        self::assertStringContainsString('Name must be 100 characters or less.', $next->view());
        self::assertSame(1, $transport->requestCount());
    }

    // ---- auth-error translate arms [S-screens-29b phlix-console-screens-040]

    /**
     * Same client shape as screenWith() but with an EMPTY refresh secret, so
     * a 401 rejects as an AuthError after exactly one request — the arms
     * translate that to session expiry instead of the friendly failure copy.
     */
    private function adminNoRefresh(FakeTransport $transport): AdminParentalClient
    {
        $api = new ApiClient('https://srv', $transport);
        $api->setToken(new TokenBundle('access-1', '', 'Bearer', time() + 3600));

        return new AdminParentalClient($api);
    }

    private function parentalWithNoRefresh(FakeTransport $transport): ParentalControlsScreen
    {
        return new ParentalControlsScreen(
            $this->adminNoRefresh($transport),
            self::PROFILE_ID,
            self::PROFILE_NAME,
            cols: 120,
            rows: 40,
        );
    }

    /** One live schedule row, same shape as the pre-existing suites feed. */
    private function scheduleRow(): array
    {
        return [
            'id' => 1,
            'profile_id' => 42,
            'name' => 'Weekday Evenings',
            'start_time' => '18:00:00',
            'end_time' => '22:00:00',
            'days_of_week' => ['mon', 'tue', 'wed', 'thu', 'fri'],
            'is_active' => true,
        ];
    }

    public function testLoadAuthErrorBecomesSessionExpired(): void
    {
        $transport = (new FakeTransport())->json(401, []);
        $screen = $this->parentalWithNoRefresh($transport);

        $msg = $this->runCmd($screen->init());

        self::assertInstanceOf(SessionExpiredMsg::class, $msg, 'the schedules 401 must surface session expiry');
        self::assertSame(1, $transport->requestCount(), 'the load is exactly one snapshot request');
        self::assertStringContainsString(
            '/api/v1/profiles/' . self::PROFILE_ID . '/schedules',
            $transport->requestAt(0)['url'],
        );
    }

    public function testLoadServerFailureStaysFriendly(): void
    {
        $transport = (new FakeTransport())->json(500, []);
        $screen = $this->parentalWithNoRefresh($transport);

        $msg = $this->runCmd($screen->init());

        self::assertNotInstanceOf(SessionExpiredMsg::class, $msg, 'a server fault must not masquerade as expiry');
        self::assertInstanceOf(ShowToastMsg::class, $msg);
        self::assertSame(ToastType::Error, $msg->type);
        self::assertStringNotContainsStringIgnoringCase(
            'expired',
            $msg->message,
            'the friendly path must not carry expiry copy',
        );
    }

    public function testDeleteScheduleAuthErrorBecomesSessionExpired(): void
    {
        $transport = (new FakeTransport())
            ->json(200, ['schedules' => [$this->scheduleRow()]])
            ->json(401, []);
        $screen = $this->parentalWithNoRefresh($transport);

        $loaded = $screen->update($this->runCmd($screen->init()))[0];
        $armed = $loaded->update(new KeyMsg(KeyType::Char, 'x'))[0];
        [, $cmd] = $armed->update(new KeyMsg(KeyType::Char, 'y'));

        $msg = $this->runCmd($cmd);

        self::assertInstanceOf(SessionExpiredMsg::class, $msg, 'the delete 401 must surface session expiry');
        self::assertSame(2, $transport->requestCount());
        self::assertSame('DELETE', $transport->requestAt(1)['method']);
        self::assertStringContainsString('/schedules/1', $transport->requestAt(1)['url']);
    }

    public function testDeleteScheduleServerFailureStaysFriendly(): void
    {
        $transport = (new FakeTransport())
            ->json(200, ['schedules' => [$this->scheduleRow()]])
            ->json(500, []);
        $screen = $this->parentalWithNoRefresh($transport);

        $loaded = $screen->update($this->runCmd($screen->init()))[0];
        $armed = $loaded->update(new KeyMsg(KeyType::Char, 'x'))[0];
        [, $cmd] = $armed->update(new KeyMsg(KeyType::Char, 'y'));

        $msg = $this->runCmd($cmd);

        self::assertNotInstanceOf(SessionExpiredMsg::class, $msg, 'a server fault must not masquerade as expiry');
        self::assertInstanceOf(ShowToastMsg::class, $msg);
        self::assertSame(ToastType::Error, $msg->type);
        self::assertStringNotContainsStringIgnoringCase(
            'expired',
            $msg->message,
            'the friendly path must not carry expiry copy',
        );
    }

    // ---- keystroke helpers --------------------------------------------------

    private function type(ParentalControlsScreen $screen, string $text): ParentalControlsScreen
    {
        foreach (mb_str_split($text) as $rune) {
            $screen = $screen->update(new KeyMsg(KeyType::Char, $rune))[0];
        }

        return $screen;
    }

    private function tab(ParentalControlsScreen $screen, int $times): ParentalControlsScreen
    {
        for ($i = 0; $i < $times; $i++) {
            $screen = $screen->update(new KeyMsg(KeyType::Tab))[0];
        }

        return $screen;
    }

    private function backspace(ParentalControlsScreen $screen, int $times): ParentalControlsScreen
    {
        for ($i = 0; $i < $times; $i++) {
            $screen = $screen->update(new KeyMsg(KeyType::Backspace))[0];
        }

        return $screen;
    }

    /**
     * Like {@see runCmd()} but drains every batch child (toast AND refetch).
     *
     * @return list<Msg>
     */
    private function runCmdAll(?\Closure $cmd): array
    {
        if ($cmd === null) {
            return [];
        }
        $result = $cmd();
        if ($result instanceof BatchMsg) {
            $msgs = [];
            foreach ($result->cmds as $child) {
                foreach ($this->runCmdAll($child) as $msg) {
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
}
