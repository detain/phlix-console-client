<?php

declare(strict_types=1);

namespace Phlix\Console\Tests\Api\Dto\Admin;

use Phlix\Console\Api\Dto\Admin\ServerSetting;
use Phlix\Console\Api\Dto\Admin\WebhookSubscription;
use PHPUnit\Framework\TestCase;

final class WebhookSubscriptionTest extends TestCase
{
    public function testMapsAFullRow(): void
    {
        $row = WebhookSubscription::fromArray([
            'id' => 'wh-1',
            'url' => 'https://example.test/hooks/phlix',
            'events' => ['media.playback_started', 'library.updated'],
        ]);

        self::assertSame('wh-1', $row->id);
        self::assertSame('https://example.test/hooks/phlix', $row->url);
        self::assertSame(['media.playback_started', 'library.updated'], $row->events);
        self::assertNull($row->secret, 'a row without a secret shows nothing');
    }

    public function testAnyNonEmptySecretIsMaskedAtParse(): void
    {
        $row = WebhookSubscription::fromArray([
            'id' => 'wh-1',
            'url' => 'https://example.test',
            'events' => [],
            'secret' => 's3cr3t-real-value',
        ]);

        self::assertSame(ServerSetting::MASK, $row->secret, 'the DTO boundary masks regardless of the rail');
        self::assertStringNotContainsString('s3cr3t', (string) $row->secret);
    }

    public function testAnAlreadyMaskedSecretStaysMasked(): void
    {
        // The webhooks rail masks server rows BEFORE 22b hands them to this DTO;
        // the mask must survive the second pass unchanged (idempotent belt).
        $row = WebhookSubscription::fromArray(['secret' => ServerSetting::MASK]);

        self::assertSame(ServerSetting::MASK, $row->secret);
    }

    public function testEmptyAndNullAndNonScalarSecretsCoerceToNull(): void
    {
        self::assertNull(WebhookSubscription::fromArray(['secret' => ''])->secret);
        self::assertNull(WebhookSubscription::fromArray(['secret' => null])->secret);
        self::assertNull(WebhookSubscription::fromArray(['secret' => ['nested']])->secret);
        self::assertNull(WebhookSubscription::fromArray([])->secret);
    }

    public function testStringsAreTerminalSafeAndListsTolerateGarbage(): void
    {
        $row = WebhookSubscription::fromArray([
            'id' => "wh-\e[31m1",
            'url' => "https://exa\x07mple.test",
            'events' => ['ok', ['nested'], "ev\e[31ment", 7],
        ]);

        self::assertSame('wh-1', $row->id);
        self::assertSame('https://example.test', $row->url);
        // nstr() renders the numeric scalar '7' (the server is loose-typed);
        // only non-scalars and empty-after-sanitize strings drop.
        self::assertSame(['ok', 'event', '7'], $row->events);
    }

    public function testActiveResolvesTheWireIsActiveFlag(): void
    {
        // The server row's ONLY liveness key is is_active (no 'enabled');
        // Coerce::bool absorbs the loose shapes, an absent key fails closed.
        self::assertTrue(WebhookSubscription::fromArray(['is_active' => true])->active);
        self::assertTrue(WebhookSubscription::fromArray(['is_active' => 1])->active);
        self::assertTrue(WebhookSubscription::fromArray(['is_active' => 'yes'])->active);
        self::assertFalse(WebhookSubscription::fromArray(['is_active' => false])->active);
        self::assertFalse(WebhookSubscription::fromArray(['is_active' => 0])->active);
        self::assertFalse(WebhookSubscription::fromArray([])->active, 'an absent flag fails closed');
        self::assertFalse(WebhookSubscription::fromArray(['is_active' => ['nested']])->active);
    }

    public function testListFromArraySkipsNonArrayRows(): void
    {
        $rows = WebhookSubscription::listFromArray([
            ['id' => 'a'],
            'garbage',
            ['id' => 'b', 'secret' => 'leak-me'],
        ]);

        self::assertCount(2, $rows);
        self::assertContainsOnlyInstancesOf(WebhookSubscription::class, $rows);
        self::assertSame(ServerSetting::MASK, $rows[1]->secret);
    }

    public function testListFromArrayToleratesScalarInput(): void
    {
        self::assertSame([], WebhookSubscription::listFromArray('nope'));
    }
}
