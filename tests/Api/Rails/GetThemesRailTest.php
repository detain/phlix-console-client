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
 * Behavioural pin for the `getThemes` rail [finding console-api-012,
 * step phlix-console-client__api::S-api-012]: GET /api/v1/themes answers a
 * `themes` envelope of `{id,name,…}` rows; only the pair rides down, rows
 * without a usable id are dropped, and a missing envelope is the honest empty
 * list [phlix-console-once-026, S-console-once-19].
 */
final class GetThemesRailTest extends TestCase
{
    use RailHarness;

    public function testRailDialsItsOwnRequestLine(): void
    {
        $t = (new FakeTransport())->json(200, ['themes' => []]);

        $this->hResolve($this->railClient($t)->getThemes());

        $this->assertRailRequestLine($t->requestAt(0), 'GET', '/api/v1/themes');
        $this->assertSame('', $t->requestAt(0)['body'], 'a read rail sends no body');
        $this->assertSame(1, $t->requestCount(), 'the rail dials once');
    }

    public function testRailShapesTheIdNamePairs(): void
    {
        $t = (new FakeTransport())->json(200, ['themes' => [
            ['id' => ' default ', 'name' => 'Default', 'palette' => ['bg' => '#000']],
            ['id' => 'jade'],
            'junk',
            ['id' => '  ', 'name' => 'blank id is unaddressable'],
            ['name' => 'no id at all'],
        ]]);

        $themes = $this->hResolve($this->railClient($t)->getThemes());

        $this->assertSame(
            [
                ['id' => 'default', 'name' => 'Default'],
                ['id' => 'jade', 'name' => 'jade'],
            ],
            $themes,
            'ids trim; the name falls back to the trimmed id; a row without a usable id (junk included) is dropped',
        );
    }

    public function testRailAnswersTheHonestEmptyListWithoutAnEnvelope(): void
    {
        $t = (new FakeTransport())->json(200, []);

        $this->assertSame([], $this->hResolve($this->railClient($t)->getThemes()));
    }

    public function testRailRefreshesAndRetriesOnceOn401(): void
    {
        $t = new FakeTransport();

        $themes = $this->fortyOneLadder(
            $t,
            'GET',
            '/api/v1/themes',
            static fn (ApiClient $api): PromiseInterface => $api->getThemes(),
            200,
            ['themes' => [['id' => 'jade', 'name' => 'Jade']]],
        );

        $this->assertSame([['id' => 'jade', 'name' => 'Jade']], $themes, 'the healed leg answers the live catalogue, not a stale empty list');
    }
}
