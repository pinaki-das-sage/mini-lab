<?php
/**
 * Purpose: Provides shared Smarty rendering, URL, session, and login helpers.
 *
 * @author    Pinaki Das <pinaki.das@sage.com>
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/bootstrap.php';
$autoload = dirname(__DIR__, 3) . '/vendor/autoload.php';
if (is_file($autoload)) { require_once $autoload; }
require_once dirname(__DIR__, 2) . '/users/service.php';
require_once dirname(__DIR__, 2) . '/master_data/services/MasterDataService.php';

function intelliFlowBasePath(): string
{
    $configured = trim(intelliFlowEnv('APP_BASE_PATH'));
    if ($configured !== '') {
        if ($configured === '/') { return ''; }
        if (!preg_match('#^/[a-zA-Z0-9._~/-]+$#D', $configured) || str_contains($configured, '..')) {
            throw new RuntimeException('APP_BASE_PATH must be a local URL path, such as /intelliflow/public.');
        }
        return rtrim($configured, '/');
    }
    $script = $_SERVER['SCRIPT_NAME'] ?? '/index.php';
    if ($script === '' || $script[0] !== '/') { $script = '/index.php'; }
    $base = preg_replace('#/(?:api|docs|login|logout|users|master_data|ingestion|approvals|export|openapi)/index\.php$#', '', $script);
    if ($base === $script) { $base = preg_replace('#/index\.php$#', '', $script); }
    return rtrim($base ?? '', '/');
}

function intelliFlowUrl(string $path): string
{
    return intelliFlowBasePath() . '/' . ltrim($path, '/');
}

function intelliFlowSwaggerReturnUrl($candidate): ?string
{
    if (!is_string($candidate)) {
        return null;
    }

    $target = intelliFlowUrl('/swagger.html');
    if ($candidate === $target) {
        return $target;
    }

    $prefix = $target . '?spec=';
    if (!str_starts_with($candidate, $prefix)) {
        return null;
    }
    $spec = substr($candidate, strlen($prefix));
    if (!in_array($spec, ['complete', 'master-data', 'ingestion', 'approvals', 'export'], true)) {
        return null;
    }

    return $prefix . $spec;
}

function intelliFlowStartSession(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) { return; }
    session_set_cookie_params([
        'path' => intelliFlowBasePath() === '' ? '/' : intelliFlowBasePath() . '/',
        'httponly' => true,
        'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'samesite' => 'Lax',
    ]);
    session_start();
    if (!isset($_SESSION['csrf'])) { $_SESSION['csrf'] = bin2hex(random_bytes(32)); }
}

function intelliFlowUserService(): UserService { return new UserService(intelliFlowDatabase()); }

function intelliFlowMasterDataService(): MasterDataService { return new MasterDataService(intelliFlowDatabase()); }

function intelliFlowCurrentUser(): ?array
{
    intelliFlowStartSession();
    if (!isset($_SESSION['user_id'])) { return null; }
    try {
        $user = intelliFlowUserService()->getUser((int) $_SESSION['user_id']);
        if ($user['active']) { return $user; }
    } catch (UserNotFoundException $ignored) {}
    unset($_SESSION['user_id']);
    return null;
}

function intelliFlowSignIn(array $user): void
{
    intelliFlowStartSession();
    session_regenerate_id(true);
    $_SESSION['user_id'] = $user['id'];
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}

function intelliFlowSignOut(): void
{
    intelliFlowStartSession();
    $_SESSION = [];
    session_regenerate_id(true);
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}

function intelliFlowValidCsrf($token): bool
{
    return is_string($token) && isset($_SESSION['csrf']) && hash_equals($_SESSION['csrf'], $token);
}

function intelliFlowRequireUser(): array
{
    $user = intelliFlowCurrentUser();
    if ($user === null) {
        header('Location: ' . intelliFlowUrl('/login/index.php'));
        exit;
    }
    return $user;
}

/** Render a Smarty view through the shared application layout. */
function intelliFlowRender(string $template, array $values = []): void
{
    $autoload = dirname(__DIR__, 3) . '/vendor/autoload.php';
    if (!is_file($autoload)) { throw new RuntimeException('Smarty is not installed. Run composer install.'); }
    require_once $autoload;
    $root = dirname(__DIR__, 3);
    $compileDir = $root . '/storage/smarty/compile';
    if (!is_dir($compileDir) && !mkdir($compileDir, 0770, true) && !is_dir($compileDir)) {
        throw new RuntimeException('Cannot create Smarty compile directory.');
    }
    $smarty = new Smarty\Smarty();
    $smarty->setTemplateDir($root . '/app/views');
    $smarty->setCompileDir($compileDir);
    $smarty->assign('base_path', intelliFlowBasePath());
    $smarty->assign('csrf', $_SESSION['csrf'] ?? '');
    $smarty->assign('can_access_master_data', isset($values['user']) && intelliFlowCanAccessMasterData($values['user']));
    foreach ($values as $name => $value) { $smarty->assign($name, $value); }
    $smarty->display($template);
}
