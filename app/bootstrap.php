<?php
/**
 * Purpose: Loads IntelliFlow Hub shared code and lazily creates the configured Oracle database connection.
 *
 * @author    Pinaki Das <pinaki.das@sage.com>
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */

declare(strict_types=1);

require_once __DIR__ . '/common/db/class.db.php';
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

    $configPath = __DIR__ . '/config/database.php';
    if (!is_file($configPath)) {
        throw new RuntimeException(
            'Missing app/config/database.php. Copy database.php.example and add local development credentials.'
        );
    }

    $config = require $configPath;
    if (!is_array($config)) {
        throw new RuntimeException('Database configuration must return an array.');
    }

    foreach (['username', 'password', 'connection_string'] as $requiredKey) {
        if (!isset($config[$requiredKey]) || $config[$requiredKey] === '') {
            throw new RuntimeException('Database configuration is missing a value for ' . $requiredKey . '.');
        }
    }

    $database = new OracleDatabase(
        (string) $config['username'],
        (string) $config['password'],
        (string) $config['connection_string'],
        (string) ($config['character_set'] ?? 'AL32UTF8')
    );

    return $database;
}
