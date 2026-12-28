<?php
/**
 * Purpose: Unit-tests object permission policy without authentication or database dependencies.
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/common/auth/permissions.php';

$permissionTests = [];
function permissionTest(string $name, callable $test): void
{
    global $permissionTests;
    $permissionTests[] = [$name, $test];
}
function permissionAssert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$vendorCreator = ['active' => true, 'role' => 'non-admin', 'permissions' => ['vendors' => ['create' => true, 'read' => false]]];
$vendorReader = ['active' => true, 'role' => 'non-admin', 'permissions' => ['vendors' => ['create' => false, 'read' => true]]];
$glReader = ['active' => true, 'role' => 'non-admin', 'permissions' => ['gl_accounts' => ['read' => true]]];
$admin = ['active' => true, 'role' => 'admin', 'permissions' => []];

permissionTest('vendor create is supported independently of vendor read', fn () =>
    permissionAssert(intelliFlowCan($vendorCreator, 'vendors', 'create') && !intelliFlowCan($vendorCreator, 'vendors', 'read'), 'Vendor Create without Read must remain authorized.'));
permissionTest('vendor read does not imply vendor create', fn () =>
    permissionAssert(intelliFlowCan($vendorReader, 'vendors', 'read') && !intelliFlowCan($vendorReader, 'vendors', 'create'), 'Vendor Read must not imply Create.'));
permissionTest('vendor update and delete are never supported', fn () =>
    permissionAssert(!intelliFlowCan($admin, 'vendors', 'update') && !intelliFlowCan($admin, 'vendors', 'delete'), 'Unsupported vendor permission was granted.'));
permissionTest('GL account read is supported but writes are not', fn () =>
    permissionAssert(intelliFlowCan($glReader, 'gl_accounts', 'read') && !intelliFlowCan($admin, 'gl_accounts', 'create') && !intelliFlowCan($admin, 'gl_accounts', 'update') && !intelliFlowCan($admin, 'gl_accounts', 'delete'), 'GL Account permission matrix is incorrect.'));
permissionTest('administrators may use supported master-data permissions without user CRUD coupling', fn () =>
    permissionAssert(intelliFlowCan($admin, 'vendors', 'create') && intelliFlowCan($admin, 'gl_accounts', 'read') && !intelliFlowCan($admin, 'vendors', 'delete'), 'Administrator master-data policy is incorrect.'));
permissionTest('master-data availability includes create-only vendor users', fn () =>
    permissionAssert(intelliFlowCanAccessMasterData($vendorCreator), 'Vendor creator should have access to the master-data surface.'));
permissionTest('user management stays administrator-only independently from master-data access', fn () =>
    permissionAssert(!intelliFlowCan($vendorCreator, 'users', 'read') && intelliFlowCan($admin, 'users', 'read') && !intelliFlowCan($vendorReader, 'users', 'create'), 'User Management authorization was coupled to master-data access.'));
permissionTest('inactive users and unknown permissions default to denied', fn () =>
    permissionAssert(!intelliFlowCan(array_merge($admin, ['active' => false]), 'vendors', 'create') && !intelliFlowCan($admin, 'unknown', 'read') && !intelliFlowCan($admin, 'vendors', 'unknown'), 'Inactive or unsupported permission was granted.'));

$passed = 0;
$failed = [];
foreach ($permissionTests as [$name, $test]) {
    try {
        $test();
        $passed++;
        echo "PASS: {$name}\n";
    } catch (Throwable $error) {
        $failed[] = [$name, $error];
        echo "FAIL: {$name}: {$error->getMessage()}\n";
    }
}
printf("Permission unit tests: %d passed, %d failed, 0 skipped.\n", $passed, count($failed));
exit($failed === [] ? 0 : 1);
