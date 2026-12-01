<?php
/**
 * Purpose: Provides the command-line entry point for IntelliFlow Hub Oracle migrations.
 *
 * @author    Pinaki Das <pinaki.das@sage.com>
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */

declare(strict_types=1);

if (PHP_VERSION_ID < 80000) {
    fwrite(STDERR, "PHP 8 or newer is required. Set PHP_BIN when launching migration.sh.\n");
    exit(1);
}

require_once dirname(__DIR__) . '/app/bootstrap.php';
require_once dirname(__DIR__) . '/app/common/migrations/runner.php';

$db = null;
$lockToken = null;
$exitCode = 0;
try {
    $options = array_slice($argv, 1);
    $allowed = ['--help', '--plan', '--with-seed', '--without-seed'];
    if (array_diff($options, $allowed) !== [] || count($options) !== count(array_unique($options))
        || (in_array('--with-seed', $options, true) && in_array('--without-seed', $options, true))) {
        throw new InvalidArgumentException('Invalid options. Run ./migration.sh --help.');
    }
    if (in_array('--help', $options, true)) {
        echo "Usage: ./migration.sh [--plan] [--with-seed | --without-seed]\n";
        echo "  --plan          List discovered migrations without connecting or making changes.\n";
        echo "  --with-seed     Include development sample data.\n";
        echo "  --without-seed  Exclude development sample data.\n";
        echo "Without a seed option, interactive runs ask (default yes); non-interactive runs require a choice.\n";
        exit(0);
    }
    $migrations = intelliFlowDiscoverMigrations(dirname(__DIR__) . '/database');
    $planOnly = in_array('--plan', $options, true);
    $includeSeed = in_array('--with-seed', $options, true);
    if ($planOnly) {
        echo "Discovered migrations (offline; applied status is not checked):\n";
        foreach ($migrations as $migration) {
            if (in_array('--without-seed', $options, true) && $migration['type'] === 'seed') {
                continue;
            }
            echo '  [' . $migration['type'] . '] ' . $migration['path'] . "\n";
        }
        exit(0);
    }
    if (!in_array('--with-seed', $options, true) && !in_array('--without-seed', $options, true)) {
        if (!function_exists('stream_isatty') || !stream_isatty(STDIN)) {
            throw new RuntimeException('Non-interactive runs require --with-seed or --without-seed.');
        }
        echo 'Include development sample data? [Y/n] ';
        $answer = fgets(STDIN);
        if ($answer === false) {
            throw new RuntimeException('Could not read the sample-data choice.');
        }
        $answer = strtolower(trim($answer));
        if (!in_array($answer, ['', 'y', 'yes', 'n', 'no'], true)) {
            throw new InvalidArgumentException('Enter yes or no for sample data.');
        }
        $includeSeed = in_array($answer, ['', 'y', 'yes'], true);
    }

    $db = intelliFlowDatabase();
    $target = $db->selectOne(<<<'SQL'
SELECT SYS_CONTEXT('USERENV', 'DB_NAME') AS DB_NAME,
       SYS_CONTEXT('USERENV', 'CON_NAME') AS CON_NAME,
       SYS_CONTEXT('USERENV', 'CURRENT_SCHEMA') AS SCHEMA_NAME
FROM DUAL
SQL);
    $targetName = $target['DB_NAME'] . '/' . $target['CON_NAME'] . '/' . $target['SCHEMA_NAME'];
    echo 'Oracle target: ' . $targetName . "\n";
    $lockToken = intelliFlowMigrationLock($db);
    intelliFlowEnsureMigrationHistory($db);
    $history = $db->select('SELECT MIGRATION_PATH, MIGRATION_TYPE, CHECKSUM, STATUS FROM IFLOW_MIGRATIONS');
    $plan = intelliFlowMigrationPlan($migrations, $history, $includeSeed);
    if ($plan === []) {
        echo "No pending selected migrations.\n";
    } else {
        echo "Pending migrations:\n";
        foreach ($plan as $migration) {
            echo '  [' . $migration['type'] . '] ' . $migration['path'] . "\n";
        }
        foreach ($plan as $migration) {
            echo 'Applying ' . $migration['path'] . "\n";
            intelliFlowApplyMigration($db, $migration);
            echo "  done\n";
        }
        echo "Selected migrations completed.\n";
    }
} catch (Throwable $error) {
    fwrite(STDERR, 'Migration stopped: ' . $error->getMessage() . "\n");
    $exitCode = 1;
} finally {
    if ($lockToken !== null) {
        try {
            intelliFlowReleaseMigrationLock($db, $lockToken);
        } catch (Throwable $error) {
            fwrite(STDERR, 'Migration lock release failed: ' . $error->getMessage() . "\n");
            $exitCode = 1;
        }
    }
}
exit($exitCode);
