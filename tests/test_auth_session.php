<?php
/**
 * Purpose: Unit-tests session and CSRF helpers using an in-memory PHP session handler.
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/common/view/web.php';

final class MemorySessionHandler implements SessionHandlerInterface
{
    private array $sessions = [];

    public function open(string $path, string $name): bool { return true; }
    public function close(): bool { return true; }
    public function read(string $id): string { return $this->sessions[$id] ?? ''; }
    public function write(string $id, string $data): bool { $this->sessions[$id] = $data; return true; }
    public function destroy(string $id): bool { unset($this->sessions[$id]); return true; }
    public function gc(int $max_lifetime): int|false { return 0; }
    public function create_sid(): string { return bin2hex(random_bytes(16)); }
    public function validateId(string $id): bool { return isset($this->sessions[$id]); }
}

$authTests = [];
function authTest(string $name, callable $test): void
{
    global $authTests;
    $authTests[] = [$name, $test];
}
function authAssert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

session_cache_limiter('');
session_set_save_handler(new MemorySessionHandler(), true);
session_id('intelliflow-unit-session');

authTest('session initialization creates a random token without persistent storage', function (): void {
    intelliFlowStartSession();
    authAssert(preg_match('/\A[a-f0-9]{64}\z/', $_SESSION['csrf'] ?? '') === 1, 'Session initialization did not create a 32-byte CSRF token.');
});

authTest('CSRF validation accepts only the matching string token', function (): void {
    $_SESSION['csrf'] = str_repeat('a', 64);
    authAssert(intelliFlowValidCsrf(str_repeat('a', 64)), 'The matching token was rejected.');
    authAssert(!intelliFlowValidCsrf(str_repeat('b', 64)), 'A wrong token was accepted.');
    authAssert(!intelliFlowValidCsrf(null) && !intelliFlowValidCsrf(123), 'A non-string token was accepted.');
    unset($_SESSION['csrf']);
    authAssert(!intelliFlowValidCsrf(str_repeat('a', 64)), 'A token was accepted when no session token existed.');
});

authTest('sign-in stores the user and rotates both session ID and CSRF token', function (): void {
    intelliFlowStartSession();
    $_SESSION['csrf'] = str_repeat('c', 64);
    $oldSessionId = session_id();
    $oldToken = $_SESSION['csrf'];
    intelliFlowSignIn(['id' => 51]);
    authAssert($_SESSION['user_id'] === 51, 'Sign-in did not store the user identifier.');
    authAssert(session_id() !== $oldSessionId && $_SESSION['csrf'] !== $oldToken, 'Sign-in did not rotate session credentials.');
});

authTest('sign-out removes identity and rotates the CSRF token', function (): void {
    $_SESSION['user_id'] = 51;
    $oldToken = $_SESSION['csrf'];
    intelliFlowSignOut();
    authAssert(!isset($_SESSION['user_id']), 'Sign-out retained the authenticated identity.');
    authAssert(isset($_SESSION['csrf']) && $_SESSION['csrf'] !== $oldToken, 'Sign-out did not issue a replacement CSRF token.');
});

ob_start();
$passed = 0;
$failed = [];
foreach ($authTests as [$name, $test]) {
    try {
        $test();
        $passed++;
        echo "PASS: {$name}\n";
    } catch (Throwable $error) {
        $failed[] = [$name, $error];
        echo "FAIL: {$name}: {$error->getMessage()}\n";
    }
}
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}
ob_end_flush();
printf("Session and CSRF unit tests: %d passed, %d failed, 0 skipped.\n", $passed, count($failed));
exit($failed === [] ? 0 : 1);
