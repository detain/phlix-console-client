<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Api\Rails;

use Phlix\Console\Api\ApiClient;
use Phlix\Console\Tests\Api\FakeTransport;
use PHPUnit\Framework\TestCase;
use React\Promise\PromiseInterface;

/**
 * Behavioural pin for the `getPlaybackPreferences` rail [finding
 * console-api-012, step phlix-console-client__api::S-api-012]: it has no path
 * of its own — it rides `getUserSettings()` (GET /api/v1/users/me/settings)
 * once and projects the playback-relevant triple out of whatever nesting
 * carries the keys [phlix-console-once-031, S-console-once-24].
 */
final class GetPlaybackPreferencesRailTest extends TestCase
{
    use RailHarness;

    public function testRailDialsTheSettingsRequestLineOnce(): void
    {
        $t = (new FakeTransport())->json(200, ['settings' => []]);

        $this->hResolve($this->railClient($t)->getPlaybackPreferences());

        $this->assertRailRequestLine($t->requestAt(0), 'GET', '/api/v1/users/me/settings');
        $this->assertSame(1, $t->requestCount(), 'the projection rides one settings dial — no second round-trip');
    }

    public function testRailShapesTheTripleFromTheSettingsEnvelope(): void
    {
        $t = (new FakeTransport())->json(200, ['settings' => [
            'subtitle_mode' => 'only_foreign',
            'preferred_audio_language' => 'eng',
            'preferred_subtitle_language' => 'jpn',
            'theme' => 'jade',
        ]]);

        $prefs = $this->hResolve($this->railClient($t)->getPlaybackPreferences());

        $this->assertSame([
            'subtitle_mode' => 'only_foreign',
            'preferred_audio_language' => 'eng',
            'preferred_subtitle_language' => 'jpn',
        ], $prefs, 'the triple is exactly the playback keys — the rest of the map stays out');
    }

    public function testRailDegradesToTheBareBodyShape(): void
    {
        $t = (new FakeTransport())->json(200, ['subtitle_mode' => 'always']);

        $prefs = $this->hResolve($this->railClient($t)->getPlaybackPreferences());

        $this->assertSame('always', $prefs['subtitle_mode'], 'a server without the envelope still answers the mode');
        $this->assertNull($prefs['preferred_audio_language'], 'an absent key is null — the caller\'s nothing-to-honor arm');
        $this->assertNull($prefs['preferred_subtitle_language']);
    }

    public function testRailRefreshesAndRetriesOnceOn401(): void
    {
        $t = new FakeTransport();

        $prefs = $this->fortyOneLadder(
            $t,
            'GET',
            '/api/v1/users/me/settings',
            static fn (ApiClient $api): PromiseInterface => $api->getPlaybackPreferences(),
            200,
            ['settings' => ['subtitle_mode' => 'none']],
        );

        $this->assertSame('none', $prefs['subtitle_mode'], 'the healed leg answers the live triple, not three nulls');
    }
}
