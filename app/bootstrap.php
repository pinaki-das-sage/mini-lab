<?php
/**
 * Purpose: Loads IntelliFlow Hub shared code and lazily creates the configured Oracle database connection.
 *
 * @author    Pinaki Das <pinaki.das@sage.com>
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */

declare(strict_types=1);

require_once __DIR__ . '/common/db/class.db.php';
require_once __DIR__ . '/common/config/environment.php';
require_once __DIR__ . '/common/layout/header.php';
require_once __DIR__ . '/common/layout/footer.php';

/**
 * Creates one database connection per PHP request, only when a page needs it.
 */
function intelliFlowDatabase(): OracleDatabase
{
    static $database = null;

    if ($database instanceof OracleDatabase) {
        return $database;
    }

    $config = [
        'INTELLIFLOW_DB_USERNAME' => intelliFlowEnv('INTELLIFLOW_DB_USERNAME'),
        'INTELLIFLOW_DB_PASSWORD' => intelliFlowEnv('INTELLIFLOW_DB_PASSWORD'),
        'INTELLIFLOW_DB_DSN' => intelliFlowEnv('INTELLIFLOW_DB_DSN'),
    ];
    foreach ($config as $name => $value) {
        if ($value === '') {
            throw new RuntimeException('Missing ' . $name . '. Set it in .env or the process environment.');
        }
    }

    $database = new OracleDatabase(
        $config['INTELLIFLOW_DB_USERNAME'],
        $config['INTELLIFLOW_DB_PASSWORD'],
        $config['INTELLIFLOW_DB_DSN'],
        intelliFlowEnv('INTELLIFLOW_DB_CHARACTER_SET', 'AL32UTF8')
    );

    return $database;
}
