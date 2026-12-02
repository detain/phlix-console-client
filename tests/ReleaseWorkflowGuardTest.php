<?php

/**
 * Guard for the immutable-release design [review phlix-console-once-053,
 * step S-console-once-43].
 *
 * The repo published nothing durable: every master push recreated the
 * mutable `latest` prerelease, and the recreate used to DELETE the live
 * release first and integrity-check afterwards — so a bad artifact could
 * leave the repo with no `latest` at all, and the plain `v*.*.*` tag-push
 * path that publishes immutable, version-named releases existed only
 * because no tag had ever been pushed to walk it.
 *
 * Doctrine (shared with BuildReproducibilityGuardTest): the pins are
 * DERIVED from build.yml on disk, never restated from prose. Removing the
 * tags trigger, un-gating a release job for the wrong event, sliding the
 * rolling reset back ahead of the checksum verify or away from the publish,
 * or pointing the tag job's publish at `latest` each reddens exactly one
 * named test here. Whether the first `v*.*.*` tag is ever cut is the
 * owner's call; this guard keeps the mechanism truthful — the docs in
 * README.md, docs/clients/console.md and docs/upgrade/v1.md promise the
 * exact wiring pinned below.
 */

declare(strict_types=1);

namespace Phlix\Console\Tests;

use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ReleaseWorkflowGuardTest extends TestCase
{
    private const BUILD_WORKFLOW = '.github/workflows/build.yml';

    /** The rolling job's reset command — the delete the window-pin orders. */
    private const ROLLING_RESET = 'gh release delete latest';

    public function testTheTagsTriggerStillAdmitsSemverTags(): void
    {
        $text = self::read();
        $onBlock = self::slice($text, "on:\n", "\nconcurrency:", 'the `on:` block');

        self::assertStringContainsString(
            "- 'v*.*.*'",
            $onBlock,
            self::BUILD_WORKFLOW . ': the push tags trigger disappeared — without it no `v*.*.*` '
            . 'tag push can ever run the immutable release-tag job.'
        );
    }

    public function testEachReleaseJobIsGatedToItsOwnEvent(): void
    {
        $rolling = self::rollingJob();
        $tagged = self::tagJob();

        self::assertStringContainsString(
            "if: github.event_name == 'push' && github.ref == 'refs/heads/master'",
            $rolling,
            'the rolling release-latest job no longer runs on master pushes ONLY — a tag push '
            . 'recreating `latest` would stomp the immutable release story.'
        );
        self::assertStringContainsString(
            "if: github.event_name == 'push' && startsWith(github.ref, 'refs/tags/v')",
            $tagged,
            'the immutable release-tag job lost its tag-push gate — it must never run on '
            . 'branch pushes, and nothing else walks the versioned-publish path.'
        );
        self::assertStringContainsString('needs: phar', $tagged, 'release-tag must consume the vetted phar job artifact.');
    }

    /**
     * The 404-window pin: everything that can fail (artifact downloads, the
     * SHA256SUMS check) runs BEFORE the live `latest` release is torn down,
     * and the reset sits as the immediate predecessor of the publish step —
     * no step may slot between them.
     */
    public function testTheRollingResetRunsAfterIntegrityChecksAndImmediatelyBeforePublish(): void
    {
        $rolling = self::rollingJob();

        $verify = strpos($rolling, '- name: Verify SHA256SUMS');
        $reset = strpos($rolling, self::ROLLING_RESET);
        $publish = strpos($rolling, '- name: Publish "latest" prerelease');
        if ($verify === false || $reset === false || $publish === false) {
            throw new RuntimeException(
                'release-latest lost one of the steps the ordering pin reads (Verify SHA256SUMS / '
                . self::ROLLING_RESET . ' / Publish "latest" prerelease); update ' . self::class . ' deliberately.'
            );
        }

        self::assertLessThan(
            $reset,
            $verify,
            'the rolling job deletes the live `latest` release BEFORE verifying SHA256SUMS again — '
            . 'that delete-first shape turns any integrity failure into a repo with no rolling release.'
        );
        self::assertLessThan(
            $publish,
            $reset,
            'the reset must precede the publish that recreates the release/tag.'
        );

        $between = substr($rolling, $reset, $publish - $reset);
        self::assertSame(
            0,
            substr_count($between, '- name: '),
            'a step now sits between the rolling reset and its publish — every step added there '
            . 'widens the window in which the latest-tag download URLs 404.'
        );
    }

    public function testTheRollingReleaseStaysMarkedPrereleaseAndNotMakeLatest(): void
    {
        $rolling = self::rollingJob();

        self::assertStringContainsString('tag_name: latest', $rolling, 'the rolling job must publish the `latest` tag path.');
        self::assertStringContainsString('prerelease: true', $rolling, 'the rolling release stays a prerelease by design.');
        self::assertStringContainsString(
            'make_latest: false',
            $rolling,
            'the rolling prerelease must not become GitHub\'s "Latest" pointer — that label belongs '
            . 'to the immutable versioned releases (and /releases/latest is documented as 404 today).'
        );
    }

    public function testTheTagJobPublishesTheVersionedTagAndCarriesThePharAssets(): void
    {
        $tagged = self::tagJob();

        self::assertStringContainsString(
            'tag_name: ${{ steps.version.outputs.tag }}',
            $tagged,
            'the release-tag job no longer publishes under the pushed version tag — pointing it at '
            . 'a moving name would make the "immutable" release mutable.'
        );
        self::assertStringNotContainsString(
            'tag_name: latest',
            $tagged,
            'the release-tag job must never publish under `latest`; that is the rolling job\'s tag.'
        );
        self::assertStringContainsString('artifacts/phlix.phar', $tagged, 'the versioned release must carry the runnable phar.');
        self::assertStringContainsString('artifacts/SHA256SUMS', $tagged, 'the versioned release must carry the checksums.');
    }

    public function testTheTagJobRefusesToPublishAVersionMismatch(): void
    {
        $tagged = self::tagJob();

        $check = strpos($tagged, '- name: Tag-vs-version consistency check');
        $publish = strpos($tagged, '- name: Publish release');
        if ($check === false || $publish === false) {
            throw new RuntimeException(
                'release-tag lost its consistency check or publish step — update ' . self::class . ' deliberately.'
            );
        }
        self::assertLessThan($publish, $check, 'the tag-vs-version gate must run BEFORE publishing.');

        $body = substr($tagged, $check, $publish - $check);
        self::assertStringContainsString('exit 1', $body, 'the consistency check must fail loud on a tag/phar mismatch.');
        self::assertStringNotContainsString('continue-on-error', $body, 'a neutered consistency check reopens the mismatch path.');
    }

    /** @return non-empty-string */
    private static function rollingJob(): string
    {
        return self::slice(self::read(), "\n  release-latest:\n", "\n  release-tag:\n", 'the release-latest job');
    }

    /** @return non-empty-string */
    private static function tagJob(): string
    {
        $text = self::read();
        $start = strpos($text, "\n  release-tag:\n");
        if ($start === false) {
            throw new RuntimeException('release-tag job not found in ' . self::BUILD_WORKFLOW . ' — moved or renamed?');
        }

        return substr($text, $start);
    }

    /** @return non-empty-string */
    private static function slice(string $text, string $startMarker, string $endMarker, string $what): string
    {
        $start = strpos($text, $startMarker);
        $end = $start === false ? false : strpos($text, $endMarker, $start + strlen($startMarker));
        if ($start === false || $end === false) {
            throw new RuntimeException($what . ' marker not found in ' . self::BUILD_WORKFLOW . ' — update ' . self::class . '.');
        }

        return substr($text, $start, $end - $start);
    }

    private static function read(): string
    {
        $path = dirname(__DIR__) . '/' . self::BUILD_WORKFLOW;
        $contents = file_get_contents($path);
        if (!is_string($contents)) {
            throw new RuntimeException('Unreadable ' . self::BUILD_WORKFLOW . ' at ' . $path);
        }

        return $contents;
    }
}
