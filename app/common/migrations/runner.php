<?php
/**
 * Purpose: Discovers, validates and applies ordered, checksummed Oracle migrations.
 *
 * @author    Pinaki Das <pinaki.das@sage.com>
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */

declare(strict_types=1);

/**
 * Discover numbered directories and PHP files in numeric, depth-first order.
 * Each migration returns its type (schema or seed) and an up callable.
 *
 * @return list<array{path:string, checksum:string, type:string, up:callable}>
 */
function intelliFlowDiscoverMigrations(string $root): array
{
    $root = rtrim($root, DIRECTORY_SEPARATOR);
    if (!is_dir($root)) {
        throw new RuntimeException('Migration directory does not exist.');
    }
    $migrations = [];
    $walk = static function (string $directory, string $relative) use (&$walk, &$migrations): void {
        $entries = scandir($directory);
        if ($entries === false) {
            throw new RuntimeException('Cannot read migration directory: ' . $relative);
        }
        $ordered = [];
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $absolute = $directory . DIRECTORY_SEPARATOR . $entry;
            $path = $relative === '' ? $entry : $relative . '/' . $entry;
            if (is_link($absolute)) {
                throw new RuntimeException('Symbolic links are not allowed in migrations: ' . $path);
            }
            // A team folder may describe future work without creating a no-op migration.
            if ($entry === 'README.md' && is_file($absolute)) {
                continue;
            }
            if (is_dir($absolute)) {
                $pattern = '/^(\d{3})-[a-z0-9]+(?:-[a-z0-9]+)*$/';
            } elseif (is_file($absolute) && str_ends_with($entry, '.php')) {
                $pattern = '/^(\d{3})-[a-z0-9]+(?:-[a-z0-9]+)*\.php$/';
            } else {
                throw new RuntimeException('Unexpected file in migration directory: ' . $path);
            }
            if (!preg_match($pattern, $entry, $match)) {
                throw new RuntimeException('Invalid migration name: ' . $path);
            }
            if (isset($ordered[$match[1]])) {
                throw new RuntimeException('Duplicate migration prefix in ' . ($relative ?: 'database') . ': ' . $match[1]);
            }
            $ordered[$match[1]] = [$absolute, $path];
        }
        ksort($ordered, SORT_STRING);
        foreach ($ordered as [$absolute, $path]) {
            if (is_dir($absolute)) {
                $walk($absolute, $path);
                continue;
            }
            $checksum = hash_file('sha256', $absolute);
            if ($checksum === false) {
                throw new RuntimeException('Cannot hash migration: ' . $path);
            }
            $migration = require $absolute;
            if (!is_array($migration) || !in_array($migration['type'] ?? null, ['schema', 'seed'], true)
                || !isset($migration['up']) || !is_callable($migration['up'])) {
                throw new RuntimeException('Invalid migration definition: ' . $path);
            }
            $migrations[] = [
                'path' => $path,
                'checksum' => $checksum,
                'type' => $migration['type'],
                'up' => $migration['up'],
            ];
        }
    };
    $walk($root, '');
    return $migrations;
}

/** Validate the entire history before returning migrations eligible to run. */
function intelliFlowMigrationPlan(array $migrations, array $history, bool $includeSeed): array
{
    $byPath = [];
    $latest = ['schema' => -1, 'seed' => -1];
    foreach ($migrations as $index => $migration) {
        $byPath[$migration['path']] = $index;
    }
    foreach ($history as $row) {
        $path = $row['MIGRATION_PATH'];
        if (!isset($byPath[$path])) {
            throw new RuntimeException('Applied migration is missing or was renamed: ' . $path);
        }
        $index = $byPath[$path];
        $migration = $migrations[$index];
        if ($row['STATUS'] !== 'SUCCESS') {
            throw new RuntimeException('Migration has an incomplete or failed status; inspect and repair manually: ' . $path);
        }
        if ($row['MIGRATION_TYPE'] !== $migration['type'] || !hash_equals($row['CHECKSUM'], $migration['checksum'])) {
            throw new RuntimeException('Applied migration was changed: ' . $path);
        }
        $latest[$migration['type']] = max($latest[$migration['type']], $index);
    }
    $applied = array_fill_keys(array_column($history, 'MIGRATION_PATH'), true);
    $schemaPlan = [];
    $seedPlan = [];
    foreach ($migrations as $index => $migration) {
        if (isset($applied[$migration['path']])) {
            continue;
        }
        if ($index < $latest[$migration['type']]) {
            throw new RuntimeException('New migration sorts before an applied migration; use a later numbered folder: ' . $migration['path']);
        }
        if ($migration['type'] === 'schema') {
            $schemaPlan[] = $migration;
        } elseif ($includeSeed) {
            $seedPlan[] = $migration;
        }
    }
    // Seed history is independent so an initially skipped seed can be applied later.
    return array_merge($schemaPlan, $seedPlan);
}

/**
 * Create a schema-owned lock table if necessary. A unique primary key ensures
 * that concurrent runners cannot both claim the single migration lock.
 */
function intelliFlowEnsureMigrationLockTable($db): void
{
    $tableQuery = "SELECT COUNT(*) AS TOTAL FROM USER_TABLES WHERE TABLE_NAME = 'IFLOW_MIGRATION_LOCK'";
    $row = $db->selectOne($tableQuery);
    if ((int) $row['TOTAL'] === 0) {
        try {
            $db->execute(<<<'SQL'
CREATE TABLE IFLOW_MIGRATION_LOCK (
    LOCK_NAME VARCHAR2(30 CHAR) NOT NULL,
    OWNER_TOKEN VARCHAR2(48 CHAR) NOT NULL,
    ACQUIRED_AT TIMESTAMP(6) DEFAULT SYSTIMESTAMP NOT NULL,
    CONSTRAINT PK_IFLOW_MIGRATION_LOCK PRIMARY KEY (LOCK_NAME)
)
SQL);
        } catch (Throwable $error) {
            // Another runner may have created this exact table after our check.
            if ((int) $error->getCode() !== 955 || (int) $db->selectOne($tableQuery)['TOTAL'] !== 1) {
                throw $error;
            }
        }
    }
    // Do not use an unrelated or malformed existing table as a concurrency lock.
    $key = $db->selectOne(<<<'SQL'
SELECT COUNT(*) AS TOTAL FROM USER_CONSTRAINTS c
WHERE c.TABLE_NAME = 'IFLOW_MIGRATION_LOCK'
  AND c.CONSTRAINT_TYPE = 'P' AND c.STATUS = 'ENABLED' AND c.VALIDATED = 'VALIDATED'
  AND (SELECT COUNT(*) FROM USER_CONS_COLUMNS cols
       WHERE cols.CONSTRAINT_NAME = c.CONSTRAINT_NAME AND cols.TABLE_NAME = c.TABLE_NAME) = 1
  AND EXISTS (SELECT 1 FROM USER_CONS_COLUMNS cols
              WHERE cols.CONSTRAINT_NAME = c.CONSTRAINT_NAME AND cols.TABLE_NAME = c.TABLE_NAME
                AND cols.COLUMN_NAME = 'LOCK_NAME')
SQL);
    if ((int) $key['TOTAL'] !== 1) {
        throw new RuntimeException('IFLOW_MIGRATION_LOCK must have an enabled, validated primary key on LOCK_NAME alone.');
    }
}

/** Claim a durable lock that is unaffected by Oracle DDL commits. */
function intelliFlowMigrationLock($db): string
{
    intelliFlowEnsureMigrationLockTable($db);
    $token = bin2hex(random_bytes(24));
    try {
        $db->execute(
            'INSERT INTO IFLOW_MIGRATION_LOCK (LOCK_NAME, OWNER_TOKEN) VALUES (:name, :token)',
            ['name' => 'SCHEMA', 'token' => $token]
        );
    } catch (Throwable $error) {
        if ((int) $error->getCode() === 1) {
            throw new RuntimeException(
                'A migration lock already exists. Another runner may be active, or an interrupted run may need manual recovery. See the README.',
                0,
                $error
            );
        }
        throw $error;
    }
    return $token;
}

/** Release only the lock belonging to this invocation. */
function intelliFlowReleaseMigrationLock($db, string $token): void
{
    // An unexpected open transaction must fail closed instead of silently
    // rolling back the lock deletion when the connection is later closed.
    $db->beginTransaction();
    try {
        $deleted = $db->execute(
            'DELETE FROM IFLOW_MIGRATION_LOCK WHERE LOCK_NAME = :name AND OWNER_TOKEN = :token',
            ['name' => 'SCHEMA', 'token' => $token]
        );
        if ($deleted !== 1) {
            throw new RuntimeException('Could not release this runner\'s migration lock; inspect the lock table.');
        }
        $db->commit();
    } catch (Throwable $error) {
        try { $db->rollback(); } catch (Throwable $ignored) { /* A lost connection may leave the lock in place. */ }
        throw $error;
    }
}

/** Create the history table only for a fresh, uninstalled application schema. */
function intelliFlowEnsureMigrationHistory($db): void
{
    $row = $db->selectOne("SELECT COUNT(*) AS TOTAL FROM USER_TABLES WHERE TABLE_NAME = 'IFLOW_MIGRATIONS'");
    if ((int) $row['TOTAL'] > 0) {
        return;
    }
    $existing = $db->selectOne(<<<'SQL'
SELECT COUNT(*) AS TOTAL FROM USER_OBJECTS
WHERE OBJECT_NAME IN ('VENDORS', 'GL_ACCOUNTS', 'INVOICES', 'INVOICE_ITEMS', 'APPROVAL_LOGS',
                      'VENDORS_SEQ', 'GL_ACCOUNTS_SEQ', 'INVOICES_SEQ', 'INVOICE_ITEMS_SEQ', 'APPROVAL_LOGS_SEQ')
SQL);
    if ((int) $existing['TOTAL'] > 0) {
        throw new RuntimeException('Existing application objects have no migration history. Do not baseline automatically; inspect the schema.');
    }
    $db->execute(<<<'SQL'
CREATE TABLE IFLOW_MIGRATIONS (
    MIGRATION_PATH VARCHAR2(500 CHAR) NOT NULL,
    MIGRATION_TYPE VARCHAR2(10 CHAR) NOT NULL,
    CHECKSUM CHAR(64 CHAR) NOT NULL,
    STATUS VARCHAR2(10 CHAR) NOT NULL,
    STARTED_AT TIMESTAMP(6) DEFAULT SYSTIMESTAMP NOT NULL,
    FINISHED_AT TIMESTAMP(6),
    CONSTRAINT PK_IFLOW_MIGRATIONS PRIMARY KEY (MIGRATION_PATH),
    CONSTRAINT CK_IFLOW_MIG_TYPE CHECK (MIGRATION_TYPE IN ('schema', 'seed')),
    CONSTRAINT CK_IFLOW_MIG_STATUS CHECK (STATUS IN ('RUNNING', 'SUCCESS', 'FAILED'))
)
SQL);
}

/** Record RUNNING before execution so a crash cannot silently replay partial DDL. */
function intelliFlowApplyMigration($db, array $migration): void
{
    $db->execute(
        'INSERT INTO IFLOW_MIGRATIONS (MIGRATION_PATH, MIGRATION_TYPE, CHECKSUM, STATUS) VALUES (:path, :type, :checksum, :status)',
        ['path' => $migration['path'], 'type' => $migration['type'], 'checksum' => $migration['checksum'], 'status' => 'RUNNING']
    );
    try {
        $db->beginTransaction();
        ($migration['up'])($db);
        $db->execute(
            'UPDATE IFLOW_MIGRATIONS SET STATUS = :status, FINISHED_AT = SYSTIMESTAMP WHERE MIGRATION_PATH = :path',
            ['status' => 'SUCCESS', 'path' => $migration['path']]
        );
        $db->commit();
    } catch (Throwable $error) {
        try {
            $db->rollback();
        } catch (Throwable $ignored) {
            // A lost connection leaves RUNNING in the history and blocks a retry.
        }
        try {
            $db->execute(
                'UPDATE IFLOW_MIGRATIONS SET STATUS = :status, FINISHED_AT = SYSTIMESTAMP WHERE MIGRATION_PATH = :path',
                ['status' => 'FAILED', 'path' => $migration['path']]
            );
        } catch (Throwable $ignored) {
            // The previously committed RUNNING marker remains the recovery signal.
        }
        throw $error;
    }
}
