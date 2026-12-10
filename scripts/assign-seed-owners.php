<?php
/**
 * Purpose: Development-only command that assigns seed invoices to named users and resets them to EXTRACTED for the approval workflow.
 *
 * Usage: php scripts/assign-seed-owners.php <username> [<username> ...]
 *
 * @author    Pinaki Das <pinaki.das@sage.com>
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/app/bootstrap.php';

function failSeedOwners(string $message): void
{
    fwrite(STDERR, $message . PHP_EOL);
    exit(1);
}

if (intelliFlowEnv('INTELLIFLOW_ENV') !== 'development') {
    failSeedOwners('This script runs only when INTELLIFLOW_ENV is development.');
}

$requested = array_map(static fn (string $name): string => strtolower(trim($name)), array_slice($argv, 1));
$usernames = array_values(array_filter(array_unique($requested), static fn (string $name): bool => $name !== ''));
if ($usernames === []) {
    failSeedOwners('Usage: php scripts/assign-seed-owners.php <username> [<username> ...]');
}

$db = intelliFlowDatabase();
$users = [];
foreach ($usernames as $username) {
    $row = $db->selectOne(
        'SELECT USER_ID, USERNAME FROM APP_USERS WHERE USERNAME = :username AND IS_ACTIVE = :active',
        ['username' => $username, 'active' => 'Y']
    );
    if ($row === null) {
        failSeedOwners('Active user not found: ' . $username);
    }
    $users[] = ['id' => (int) $row['USER_ID'], 'username' => $row['USERNAME']];
}

$assigned = array_fill_keys(array_column($users, 'username'), 0);
$legacy = 0;
$position = 0;

$db->beginTransaction();
try {
    $invoices = $db->select(
        "SELECT INVOICE_ID, STATUS FROM INVOICES WHERE INVOICE_NUMBER LIKE 'SEED-INV-%' ORDER BY INVOICE_ID FOR UPDATE"
    );
    foreach ($invoices as $invoice) {
        if ($invoice['STATUS'] === 'APPROVED') {
            $legacy++;
            continue;
        }
        $owner = $users[$position % count($users)];
        $position++;
        $db->execute(
            "UPDATE INVOICES SET CREATED_BY = :owner, STATUS = 'EXTRACTED', CURRENT_APPROVAL_LEVEL = 0, REQUIRED_APPROVAL_LEVELS = NULL, UPDATED_AT = SYSTIMESTAMP WHERE INVOICE_ID = :id",
            ['owner' => $owner['id'], 'id' => (int) $invoice['INVOICE_ID']]
        );
        $assigned[$owner['username']]++;
    }
    $db->commit();
} catch (Throwable $error) {
    $db->rollback();
    failSeedOwners('Seed owner assignment rolled back: ' . $error->getMessage());
}

echo 'Seed invoices reset to EXTRACTED: ' . $position . PHP_EOL;
echo 'APPROVED seed invoices left legacy: ' . $legacy . PHP_EOL;
foreach ($users as $user) {
    echo $user['username'] . ': ' . $assigned[$user['username']] . PHP_EOL;
}
exit(0);
