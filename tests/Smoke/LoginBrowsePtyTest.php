<?php

/**
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Console\Tests\Smoke;

use PHPUnit\Framework\TestCase;

/**
 * Live-PTY login→browse smoke [phlix-console-client__screens::S-screens-001].
 *
 * The -001 focus sink was the failure class golden renders cannot see: after
 * the auth round-trip every key mis-routed — raw echo (including a buffered
 * ESC) landed on error rows and across panel borders, fields never received
 * focus, Enter produced zero requests and Esc stopped exiting — even though
 * POST /api/v1/auth/login had succeeded and Browse had been entered
 * internally. Only the real launcher on a real pty talking over a real socket
 * proves the captured path routes; this file is that proof and its permanent
 * regression gate. Red here means a fresh install can no longer be driven
 * past Sign in.
 *
 * The scenario is the seat's acceptance, one boot, in order:
 *  1. fresh config (throwaway HOME) boots to the first-run wizard;
 *  2. the typed server URL stays in-field and Enter advances to Login
 *     (the URL→Username carry: the next keys land in the Username field);
 *  3. Tab moves to Password and the secret stays masked in-field — raw echo
 *     never leaves the field and the password never renders in clear;
 *  4. Enter submits; the mock's 401 re-enters Login with the username
 *     carried in the field;
 *  5. Enter submits AGAIN on that re-entry — proved by counting the second
 *     POST on the mock's hit log, never inferred from paint;
 *  6. the good password lands: LoginDoneMsg→goBrowse paints Browse (the
 *     mocked library row shows), and a post-paint key burst produces zero
 *     raw echo anywhere on the frame;
 *  7. Esc at the stack root is a terminal-state fallback: the app exits 0.
 *
 * Isolation law (the seat names it): one private tmux socket per run
 * (`tmux -L`), a fresh HOME per run, and an ephemeral-port `php -S` mock of
 * the auth + browse wire. Nothing host-side is read and nothing host-side is
 * left behind. Legs skip — never redden — when this machine has no tmux,
 * cannot bind a loopback port, or cannot start a tmux server: the same
 * posture BootSmokeTest takes for its pty legs and AdminE2eTest for its
 * `php -S` stub.
 */
final class LoginBrowsePtyTest extends TestCase
{
    /** Seconds until the first painted frame must appear. */
    private const BOOT_TIMEOUT = 30.0;

    /** Seconds any later wait (screen transition, hit-log line, exit) may take. */
    private const STEP_TIMEOUT = 20.0;

    /** Pane geometry — wide enough that no field text can word-wrap out of it. */
    private const COLS = 100;
    private const ROWS = 30;

    private const USERNAME = 'joe';
    private const GOOD_PASSWORD = 'phlix-right';
    private const BAD_PASSWORD = 'phlix-wrong';

    /** Poll interval for every wait loop. */
    private const POLL_US = 200_000;

    public function testFreshConfigLoginToBrowsePathRoutesEveryKeyWithZeroMisRoute(): void
    {
        $tmux = $this->locateTmux();
        $root = $this->makeScratchRoot();
        $hits = $root . '/mock-hits.log';
        $exitFile = $root . '/exit.log';

        $server = $this->startMockServer($root, $hits);
        if ($server === null) {
            exec('rm -rf ' . escapeshellarg($root));
            $this->markTestSkipped('could not bind a local php -S mock for the login->browse legs');
        }
        [$mock, $port] = $server;

        $sock = 'phlix-s001-' . bin2hex(random_bytes(3));
        $sess = 'login';

        try {
            $home = $root . '/home';
            mkdir($home . '/.config', 0o700, true);
            $entrypoint = dirname(__DIR__, 2) . '/bin/phlix';
            $pane = sprintf(
                'env HOME=%s XDG_CONFIG_HOME=%s/.config PATH=/usr/bin:/bin TERM=xterm-256color %s %s run'
                . ' ; echo EXITED:$? >> %s ; sleep 20',
                $home,
                $home,
                escapeshellarg(PHP_BINARY),
                escapeshellarg($entrypoint),
                escapeshellarg($exitFile),
            );
            $started = $this->tmux($tmux, $sock, ['new-session', '-d', '-s', $sess, '-x', (string) self::COLS, '-y', (string) self::ROWS, $pane]);
            if ($started['rc'] !== 0) {
                $this->markTestSkipped('this machine could not start an isolated tmux server: ' . $started['out']);
            }

            // 1. Fresh config boots to the first-run wizard.
            $this->waitForScreen($tmux, $sock, $sess, $exitFile, 'Connect to your Phlix server.', self::BOOT_TIMEOUT, 'the first-run wizard');

            // 2. The typed URL stays in-field; Enter carries the path to Login.
            $this->typeText($tmux, $sock, $sess, 'http://127.0.0.1:' . $port);
            $screen = $this->capture($tmux, $sock, $sess);
            $this->assertStringContainsString(
                '> http://127.0.0.1:' . $port,
                $screen,
                "the typed URL must echo inside the '> ' field line — raw echo outside the field is the -001 sink",
            );
            $this->sendKey($tmux, $sock, $sess, 'Enter');
            $this->waitForScreen($tmux, $sock, $sess, $exitFile, 'Sign in to Phlix.', self::STEP_TIMEOUT, 'the Sign in screen after the URL submit');

            // 3. Keys land in the focused Username field; Tab moves to Password,
            //    which stays masked in-field.
            $this->typeText($tmux, $sock, $sess, self::USERNAME);
            $screen = $this->capture($tmux, $sock, $sess);
            $this->assertStringContainsString(
                '> ' . self::USERNAME,
                $screen,
                'the first keys after the URL→Login carry must land in the focused Username field',
            );
            $this->sendKey($tmux, $sock, $sess, 'Tab');
            $this->typeText($tmux, $sock, $sess, self::BAD_PASSWORD);
            $screen = $this->capture($tmux, $sock, $sess);
            $this->assertStringNotContainsString(
                self::BAD_PASSWORD,
                $screen,
                'the password must never render in clear on the Sign in frame',
            );
            $this->assertStringContainsString(
                '> ' . str_repeat('*', strlen(self::BAD_PASSWORD)),
                $screen,
                "the password echo must stay masked inside the '> ' field line",
            );

            // 4. Enter submits; the 401 re-enters Login carrying the username.
            $this->sendKey($tmux, $sock, $sess, 'Enter');
            $this->waitForScreen($tmux, $sock, $sess, $exitFile, 'Could not sign in.', self::STEP_TIMEOUT, 'the failed-sign-in error row');
            $screen = $this->capture($tmux, $sock, $sess);
            $this->assertStringContainsString(
                '> ' . self::USERNAME,
                $screen,
                'a failed sign-in must carry the typed username into the re-entered Login form [review console m49]',
            );

            // 5. Enter submits on EVERY re-entry: the second POST is counted
            //    on the wire, not inferred from paint.
            $this->sendKey($tmux, $sock, $sess, 'Tab');
            $this->typeText($tmux, $sock, $sess, self::GOOD_PASSWORD);
            $this->sendKey($tmux, $sock, $sess, 'Enter');
            $this->waitForHits($hits, 'POST /api/v1/auth/login', 2, 'Enter submits on every Login re-entry');

            // 6. LoginDoneMsg→goBrowse paints Browse with the mocked library.
            $screen = $this->waitForScreen($tmux, $sock, $sess, $exitFile, 'Libraries', self::STEP_TIMEOUT, 'Browse after LoginDoneMsg→goBrowse');
            $this->assertStringContainsString('Movies', $screen, 'the mocked library must paint in Browse sidebar');
            $this->waitForHits($hits, 'GET /api/v1/libraries', 1, 'Browse entered the libraries fetch after the login landed');

            // Post-paint keys must route, never raw-echo: the -001 symptom was
            // typed characters (and buffered ESC bytes) landing outside fields.
            $this->sendKey($tmux, $sock, $sess, 'Down');
            $this->sendKey($tmux, $sock, $sess, 'Down');
            $this->typeText($tmux, $sock, $sess, 'jj');
            $screen = $this->capture($tmux, $sock, $sess);
            $this->assertStringNotContainsString('jj', $screen, 'post-Browse keys must be consumed by routing, never echoed raw onto the frame');
            $this->assertStringNotContainsString("\x1b", $screen, 'no raw ESC byte may surface on the painted frame (the buffered ^[ leg of the -001 sink)');
            $this->assertStringContainsString('Libraries', $screen, 'Browse must still own the frame after the key burst');

            // 7. Esc at the stack root is the terminal-state fallback.
            $this->sendKey($tmux, $sock, $sess, 'Escape');
            $this->waitForExit($exitFile);
            $this->assertStringContainsString('EXITED:0', (string) @file_get_contents($exitFile), 'Esc at the auth-root stack must exit the app cleanly');
        } finally {
            $this->tmux($tmux, $sock, ['kill-server']);
            proc_terminate($mock, SIGTERM);
            proc_close($mock);
            exec('rm -rf ' . escapeshellarg($root));
        }
    }

    /**
     * Resolve the tmux binary, or skip the leg when this machine has none —
     * the seat names `tmux -L` as the harness's isolation mechanism.
     */
    private function locateTmux(): string
    {
        $out = [];
        $rc = 0;
        @exec('command -v tmux 2>/dev/null', $out, $rc);
        $path = trim($out[0] ?? '');
        if ($rc !== 0 || $path === '' || !is_executable($path)) {
            $this->markTestSkipped('tmux is not on PATH; the live-PTY smoke cannot run');
        }

        return $path;
    }

    /** @return string The per-run scratch root (never collides with another lane). */
    private function makeScratchRoot(): string
    {
        $root = sys_get_temp_dir() . '/phlix-screens001-' . bin2hex(random_bytes(4));
        if (!mkdir($root, 0o700, true) && !is_dir($root)) {
            throw new \RuntimeException("scratch root {$root} could not be created");
        }

        return $root;
    }

    /**
     * Spawn the auth+browse mock on an ephemeral loopback port (the
     * AdminE2eTest bind ladder). Null means no port could be bound — the
     * caller skips instead of reddening a machine that forbids listeners.
     *
     * @return null|array{0: resource, 1: int}
     */
    private function startMockServer(string $root, string $hits): ?array
    {
        $router = $root . '/mock.php';
        file_put_contents($router, self::mockRouterSource());

        $logFile = $root . '/mock-server.log';
        for ($attempt = 0; $attempt < 12; $attempt++) {
            $port = random_int(20000, 59000);
            if ($this->portIsListening($port)) {
                continue;
            }

            $process = @proc_open(
                [PHP_BINARY, '-S', '127.0.0.1:' . $port, $router],
                [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', $logFile, 'a']],
                $pipes,
                null,
                ['PATH' => (string) (getenv('PATH') ?: '/usr/bin:/bin'), 'PHLIX_MOCK_LOG' => $hits],
            );
            if (!is_resource($process)) {
                continue;
            }

            $deadline = microtime(true) + 5.0;
            while (microtime(true) < $deadline) {
                $status = proc_get_status($process);
                if (!$status['running']) {
                    break; // bind raced — next candidate
                }
                if ($this->portIsListening($port)) {
                    return [$process, $port];
                }
                usleep(25_000);
            }

            if ((proc_get_status($process))['running']) {
                proc_terminate($process, SIGKILL);
            }
            proc_close($process);
        }

        return null;
    }

    private function portIsListening(int $port): bool
    {
        $errno = 0;
        $errstr = '';

        return @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2) !== false;
    }

    /**
     * The mock's wire: exactly the endpoints the captured path dials, with
     * every hit appended to $hits so the test can COUNT submits on the socket
     * instead of trusting what painted.
     */
    private static function mockRouterSource(): string
    {
        return <<<'PHP'
        <?php
        declare(strict_types=1);
        $log = getenv('PHLIX_MOCK_LOG') ?: '';
        $method = $_SERVER['REQUEST_METHOD'];
        $uri = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
        if ($log !== '') {
            file_put_contents($log, $method . ' ' . $uri . "\n", FILE_APPEND);
        }
        $user = ['id' => 'u-1', 'username' => 'joe', 'email' => 'joe@example.test', 'display_name' => 'joe', 'is_admin' => 1, 'status' => 'active'];
        header('Content-Type: application/json');
        if ($method === 'POST' && $uri === '/api/v1/auth/login') {
            $body = json_decode((string) file_get_contents('php://input'), true) ?: [];
            if (($body['password'] ?? '') === 'phlix-right') {
                echo json_encode([
                    'access_token' => 'mockaccesstoken.AAAA',
                    'refresh_token' => 'mockrefreshtoken.RRRR',
                    'token_type' => 'Bearer',
                    'expires_in' => 3600,
                    'user' => $user,
                ]);
                return true;
            }
            http_response_code(401);
            echo json_encode(['error' => 'Invalid credentials', 'code' => 'auth.invalid_credentials']);
            return true;
        }
        if ($method === 'GET' && $uri === '/api/v1/auth/me') {
            echo json_encode(['user' => $user]);
            return true;
        }
        if ($method === 'GET' && $uri === '/api/v1/libraries') {
            echo json_encode(['libraries' => [['id' => 'lib-1', 'name' => 'Movies', 'type' => 'movie', 'item_count' => 0]]]);
            return true;
        }
        if ($method === 'GET' && $uri === '/api/v1/media') {
            echo json_encode(['items' => [], 'total' => 0]);
            return true;
        }
        if ($method === 'GET' && $uri === '/api/v1/users/me/continue-watching') {
            echo json_encode(['items' => []]);
            return true;
        }
        if ($method === 'GET' && $uri === '/api/v1/media/most-watched') {
            echo json_encode(['items' => []]);
            return true;
        }
        if ($method === 'GET' && $uri === '/api/v1/users/me/next-up') {
            echo json_encode(['items' => []]);
            return true;
        }
        if ($method === 'GET' && $uri === '/api/v1/users/me/settings') {
            echo json_encode(['settings' => []]);
            return true;
        }
        if ($method === 'GET' && $uri === '/api/v1/users/me/favorites') {
            echo json_encode(['items' => []]);
            return true;
        }
        http_response_code(404);
        echo json_encode(['error' => 'not found']);
        return true;
        PHP;
    }

    /**
     * One tmux invocation on the per-run private socket.
     *
     * @param list<string> $args
     * @return array{rc: int, out: string}
     */
    private function tmux(string $tmux, string $sock, array $args): array
    {
        $line = escapeshellarg($tmux) . ' -L ' . escapeshellarg($sock);
        foreach ($args as $arg) {
            $line .= ' ' . escapeshellarg($arg);
        }
        $out = [];
        $rc = 0;
        @exec($line . ' 2>&1', $out, $rc);

        return ['rc' => $rc, 'out' => implode("\n", $out)];
    }

    /** Send literal text (the -l leg: tmux never re-interprets control names). */
    private function typeText(string $tmux, string $sock, string $sess, string $text): void
    {
        $this->tmux($tmux, $sock, ['send-keys', '-t', $sess, '-l', $text]);
        usleep(self::POLL_US);
    }

    /** Send one named key (Enter / Tab / Escape / Down). */
    private function sendKey(string $tmux, string $sock, string $sess, string $key): void
    {
        $this->tmux($tmux, $sock, ['send-keys', '-t', $sess, $key]);
        usleep(self::POLL_US);
    }

    private function capture(string $tmux, string $sock, string $sess): string
    {
        return $this->tmux($tmux, $sock, ['capture-pane', '-p', '-t', $sess])['out'];
    }

    /**
     * Poll the pane until $needle paints. A dead pane (its shell already
     * wrote the exit file) fails fast with the last screen and exit code in
     * the message — a boot regression reddens with evidence, never hangs.
     */
    private function waitForScreen(string $tmux, string $sock, string $sess, string $exitFile, string $needle, float $timeout, string $what): string
    {
        $deadline = microtime(true) + $timeout;
        $screen = '';
        while (microtime(true) < $deadline) {
            $screen = $this->capture($tmux, $sock, $sess);
            if (str_contains($screen, $needle)) {
                return $screen;
            }
            if ($this->tmux($tmux, $sock, ['has-session', '-t', $sess])['rc'] !== 0) {
                $this->fail("the pane died before {$what} painted (looking for '{$needle}'). Last screen:\n{$screen}\nExit record: " . $this->exitRecord($exitFile));
            }
            usleep(self::POLL_US);
        }

        $this->fail("timeout waiting for {$what} (looking for '{$needle}'). Last screen:\n{$screen}\nExit record: " . $this->exitRecord($exitFile));
    }

    private function exitRecord(string $exitFile): string
    {
        $record = @file_get_contents($exitFile);

        return $record === false ? '(none yet)' : trim($record);
    }

    /**
     * Wait until the mock's hit log carries $needle $count times — the wire
     * proof behind "Enter submits on every Login re-entry".
     */
    private function waitForHits(string $hits, string $needle, int $count, string $what): void
    {
        $deadline = microtime(true) + self::STEP_TIMEOUT;
        $seen = 0;
        while (microtime(true) < $deadline) {
            $seen = substr_count((string) @file_get_contents($hits), $needle . "\n");
            if ($seen >= $count) {
                return;
            }
            usleep(self::POLL_US);
        }

        $this->fail("{$what}: expected {$count} × '{$needle}' on the mock hit log, saw {$seen}. Full log:\n" . @file_get_contents($hits));
    }

    /** Wait for the pane shell to record the app's exit code. */
    private function waitForExit(string $exitFile): void
    {
        $deadline = microtime(true) + self::STEP_TIMEOUT;
        while (microtime(true) < $deadline) {
            if ($this->exitRecord($exitFile) !== '(none yet)') {
                return;
            }
            usleep(self::POLL_US);
        }

        $this->fail('the app never exited after Esc at the stack root — Esc is not a terminal-state fallback');
    }
}
