<?php
/**
 * Purpose: Creates the initial local-lab administrator independently of optional sample data.
 *
 * @author    Pinaki Das <pinaki.das@sage.com>
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */
declare(strict_types=1);
return ['type' => 'schema', 'up' => static function ($db): void {
    $existing = $db->selectOne('SELECT USER_ID FROM APP_USERS WHERE USERNAME = :username', ['username' => 'admin']);
    if ($existing !== null) {
        throw new RuntimeException('The initial admin username already exists; inspect the database before continuing.');
    }
    $hash = password_hash('admin', PASSWORD_DEFAULT);
    if ($hash === false) {
        throw new RuntimeException('Could not hash the initial administrator password.');
    }
    $db->execute(
        'INSERT INTO APP_USERS (USER_ID, USERNAME, DISPLAY_NAME, PASSWORD_HASH, USER_ROLE, IS_ACTIVE) VALUES (APP_USERS_SEQ.NEXTVAL, :username, :name, :password, :role, :active)',
        ['username' => 'admin', 'name' => 'Administrator', 'password' => $hash, 'role' => 'admin', 'active' => 'Y']
    );
}];
