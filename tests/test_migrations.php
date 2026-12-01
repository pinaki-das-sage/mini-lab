<?php
/**
 * Purpose: Verifies migration discovery, ordering, history guards and failure handling without Oracle.
 *
 * @author    Pinaki Das <pinaki.das@sage.com>
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/app/common/migrations/runner.php';

function expect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function expectFailure(callable $action, string $message): void
{
    try {
        $action();
    } catch (RuntimeException $error) {
        return;
    }
    throw new RuntimeException($message);
}

function historyRow(array $migration, string $status = 'SUCCESS'): array
{
    return [
        'MIGRATION_PATH' => $migration['path'],
        'MIGRATION_TYPE' => $migration['type'],
        'CHECKSUM' => $migration['checksum'],
        'STATUS' => $status,
    ];
}

/** Minimal fake exercises runner control flow; it does not simulate Oracle DDL. */
final class MigrationFakeDatabase
{
    public array $events = [];

    public function execute(string $sql, array $parameters = []): int
    {
        $this->events[] = $parameters['status'] ?? 'work';
        return 1;
    }

    public function beginTransaction(): void { $this->events[] = 'begin'; }
    public function commit(): void { $this->events[] = 'commit'; }
    public function rollback(): void { $this->events[] = 'rollback'; }
}

$migrations = intelliFlowDiscoverMigrations(dirname(__DIR__) . '/database');
expect(count($migrations) >= 20, 'Expected the baseline schema and sample migrations.');
expect($migrations[0]['path'] === '001-master-data/001-create-vendors.php', 'Master data must run first.');
$schema = array_values(array_filter($migrations, static fn (array $m): bool => $m['type'] === 'schema'));
$seed = array_values(array_filter($migrations, static fn (array $m): bool => $m['type'] === 'seed'));
expect(count(intelliFlowMigrationPlan($migrations, [], false)) === count($schema), 'Seed must be excluded when not selected.');
expect(count(intelliFlowMigrationPlan($migrations, [], true)) === count($migrations), 'Seed must be included when selected.');
$history = array_map('historyRow', $schema);
expect(intelliFlowMigrationPlan($migrations, $history, false) === [], 'Applied migrations must be skipped.');
$seedPlan = intelliFlowMigrationPlan($migrations, $history, true);
expect($seedPlan === $seed, 'Seed must be installable later.');
$complete = array_merge($history, array_map('historyRow', $seed));
expect(intelliFlowMigrationPlan($migrations, $complete, true) === [], 'A second complete run must be empty.');

$changed = $complete;
$changed[0]['CHECKSUM'] = str_repeat('0', 64);
expectFailure(static fn () => intelliFlowMigrationPlan($migrations, $changed, true), 'Changed migration was accepted.');
$missing = $complete;
$missing[0]['MIGRATION_PATH'] = '999-missing/001-file.php';
expectFailure(static fn () => intelliFlowMigrationPlan($migrations, $missing, true), 'Missing migration was accepted.');
$failed = $complete;
$failed[0]['STATUS'] = 'FAILED';
expectFailure(static fn () => intelliFlowMigrationPlan($migrations, $failed, true), 'Failed migration was accepted.');
$running = $complete;
$running[0]['STATUS'] = 'RUNNING';
expectFailure(static fn () => intelliFlowMigrationPlan($migrations, $running, true), 'Incomplete migration was accepted.');
expectFailure(static fn () => intelliFlowMigrationPlan($migrations, [historyRow($schema[1])], true), 'Out-of-order migration was accepted.');

$fake = new MigrationFakeDatabase();
$sample = ['path' => '001-test/001-test.php', 'type' => 'schema', 'checksum' => str_repeat('a', 64),
    'up' => static function ($db): void { $db->execute('example'); }];
intelliFlowApplyMigration($fake, $sample);
expect($fake->events === ['RUNNING', 'begin', 'work', 'SUCCESS', 'commit'], 'Successful migration event order is wrong.');
$fake = new MigrationFakeDatabase();
$sample['up'] = static function ($db): void { throw new RuntimeException('deliberate failure'); };
expectFailure(static fn () => intelliFlowApplyMigration($fake, $sample), 'Migration failure was not propagated.');
expect($fake->events === ['RUNNING', 'begin', 'rollback', 'FAILED'], 'Failed migration event order is wrong.');

$temporary = sys_get_temp_dir() . '/intelliflow-migration-test-' . bin2hex(random_bytes(6));
$folder = $temporary . '/001-team';
$nested = $folder . '/002-nested';
mkdir($nested, 0700, true);
$fixture = <<<'PHPFILE'
<?php
// Purpose: Temporary migration fixture for runner checks.
// @author    Pinaki Das <pinaki.das@sage.com>
// @copyright 2026 Sage Intacct Corporation, All Rights Reserved
return ['type' => 'schema', 'up' => static function ($db): void {}];
PHPFILE;
try {
    file_put_contents($folder . '/001-first.php', $fixture);
    file_put_contents($nested . '/001-second.php', $fixture);
    file_put_contents($folder . '/README.md', "<!-- Purpose: Temporary migration test documentation.\n@author    Pinaki Das <pinaki.das@sage.com>\n@copyright 2026 Sage Intacct Corporation, All Rights Reserved -->\n");
    $found = intelliFlowDiscoverMigrations($temporary);
    expect(array_column($found, 'path') === ['001-team/001-first.php', '001-team/002-nested/001-second.php'], 'Nested discovery order is wrong.');
    file_put_contents($folder . '/001-conflict.php', $fixture);
    expectFailure(static fn () => intelliFlowDiscoverMigrations($temporary), 'Duplicate prefix was accepted.');
    unlink($folder . '/001-conflict.php');
    file_put_contents($folder . '/incorrect.php', $fixture);
    expectFailure(static fn () => intelliFlowDiscoverMigrations($temporary), 'Unnumbered file was accepted.');
} finally {
    foreach ([$folder . '/incorrect.php', $folder . '/001-conflict.php', $folder . '/README.md', $nested . '/001-second.php', $folder . '/001-first.php'] as $file) {
        if (is_file($file)) {
            unlink($file);
        }
    }
    rmdir($nested);
    rmdir($folder);
    rmdir($temporary);
}

echo "Migration discovery, history and control-flow checks passed (Oracle not exercised).\n";
