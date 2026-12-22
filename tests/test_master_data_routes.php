<?php
/**
 * Purpose: Unit-tests master-data API authorization and unsupported methods without HTTP or Intacct calls.
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/common/view/web.php';
require_once dirname(__DIR__) . '/app/master_data/api/APIHandler.php';

$routeTests = [];
function routeTest(string $name, callable $test): void
{
    global $routeTests;
    $routeTests[] = [$name, $test];
}
function routeAssert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$vendorCreator = ['id' => 1, 'active' => true, 'role' => 'non-admin', 'permissions' => ['vendors' => ['create' => true]]];
$vendorReader = ['id' => 2, 'active' => true, 'role' => 'non-admin', 'permissions' => ['vendors' => ['read' => true]]];
$glReader = ['id' => 3, 'active' => true, 'role' => 'non-admin', 'permissions' => ['gl_accounts' => ['read' => true]]];
$noMasterData = ['id' => 4, 'active' => true, 'role' => 'non-admin', 'permissions' => []];

routeTest('anonymous access is denied before service construction', function (): void {
    [$status] = APIHandler::handle('GET', 'master_data/vendors', null);
    routeAssert($status === 401, 'Anonymous master-data access did not return 401.');
});

routeTest('vendor read and GL read are checked independently', function () use ($vendorCreator, $noMasterData): void {
    [$vendorStatus] = APIHandler::handle('GET', 'master_data/vendors', $vendorCreator);
    [$glStatus] = APIHandler::handle('GET', 'master_data/gl_accounts', $noMasterData);
    routeAssert($vendorStatus === 403 && $glStatus === 403, 'Missing object-level read permission was not denied.');
});

routeTest('malformed vendor identifiers fail validation without a lookup', function () use ($vendorReader): void {
    [$status] = APIHandler::handle('GET', 'master_data/vendors/000', $vendorReader);
    routeAssert($status === 422, 'Malformed numeric vendor identifier did not return validation status.');
});

routeTest('vendor read permission does not authorize creation', function () use ($vendorReader): void {
    $_SESSION['csrf'] = 'route-test-token';
    $_SERVER['HTTP_X_CSRF_TOKEN'] = 'route-test-token';
    [$status] = APIHandler::handle('POST', 'master_data/vendors', $vendorReader);
    unset($_SERVER['HTTP_X_CSRF_TOKEN']);
    routeAssert($status === 403, 'Vendor Read incorrectly authorized Create.');
});

routeTest('vendor update and delete methods are unsupported', function () use ($vendorReader): void {
    [$update] = APIHandler::handle('PUT', 'master_data/vendors/7', $vendorReader);
    [$delete] = APIHandler::handle('DELETE', 'master_data/vendors/7', $vendorReader);
    routeAssert($update === 405 && $delete === 405, 'An unsupported vendor mutation method was accepted.');
});

routeTest('GL account create update and delete methods are unsupported', function () use ($glReader): void {
    [$create] = APIHandler::handle('POST', 'master_data/gl_accounts', $glReader);
    [$update] = APIHandler::handle('PUT', 'master_data/gl_accounts/7', $glReader);
    [$delete] = APIHandler::handle('DELETE', 'master_data/gl_accounts/7', $glReader);
    routeAssert($create === 405 && $update === 405 && $delete === 405, 'An unsupported GL account mutation method was accepted.');
});

$passed = 0;
$failed = [];
foreach ($routeTests as [$name, $test]) {
    try {
        $test();
        $passed++;
        echo "PASS: {$name}\n";
    } catch (Throwable $error) {
        $failed[] = [$name, $error];
        echo "FAIL: {$name}: {$error->getMessage()}\n";
    }
}
printf("Master-data route unit tests: %d passed, %d failed, 0 skipped.\n", $passed, count($failed));
exit($failed === [] ? 0 : 1);
