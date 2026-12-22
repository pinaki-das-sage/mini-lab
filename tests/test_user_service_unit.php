<?php
/**
 * Purpose: Unit-tests user management with a stateful repository/database test double.
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/vendor/autoload.php';
require_once dirname(__DIR__) . '/app/users/service.php';

final class UserServiceDatabaseDouble
{
    private array $users = [];
    private array $permissions = [];
    private int $nextId = 1;
    private ?array $snapshot = null;

    public function beginTransaction(): void
    {
        $this->snapshot = [$this->users, $this->permissions, $this->nextId];
    }

    public function commit(): void
    {
        $this->snapshot = null;
    }

    public function rollback(): void
    {
        if ($this->snapshot !== null) {
            [$this->users, $this->permissions, $this->nextId] = $this->snapshot;
            $this->snapshot = null;
        }
    }

    public function select(string $sql, array $params = []): array
    {
        if (str_contains($sql, 'FROM APP_USER_PERMISSIONS')) {
            return $this->permissions[(int) $params['id']] ?? [];
        }
        if (str_contains($sql, "USER_ROLE = 'admin'")) {
            return array_map(
                static fn ($row) => ['USER_ID' => $row['USER_ID']],
                array_values(array_filter($this->users, static fn ($row) => $row['USER_ROLE'] === 'admin' && $row['IS_ACTIVE'] === 'Y'))
            );
        }
        if (str_contains($sql, 'ORDER BY USERNAME')) {
            $rows = array_values($this->users);
            usort($rows, static fn ($left, $right) => strcmp($left['USERNAME'], $right['USERNAME']));
            return array_map([$this, 'withoutPasswordHash'], $rows);
        }
        throw new LogicException('Unexpected user service SELECT query: ' . $sql);
    }

    public function selectOne(string $sql, array $params = []): ?array
    {
        if (str_contains($sql, 'WHERE USERNAME = :username')) {
            foreach ($this->users as $row) {
                if ($row['USERNAME'] === $params['username']) {
                    return str_contains($sql, 'PASSWORD_HASH') ? $row : $this->withoutPasswordHash($row);
                }
            }
            return null;
        }
        if (str_contains($sql, 'WHERE USER_ID = :id')) {
            $row = $this->users[(int) $params['id']] ?? null;
            return $row === null ? null : $this->withoutPasswordHash($row);
        }
        throw new LogicException('Unexpected user service SELECT ONE query: ' . $sql);
    }

    public function execute(string $sql, array $params = []): int
    {
        if (str_starts_with($sql, 'INSERT INTO APP_USERS')) {
            $id = $this->nextId++;
            $this->users[$id] = [
                'USER_ID' => $id,
                'USERNAME' => $params['username'],
                'DISPLAY_NAME' => $params['name'],
                'PASSWORD_HASH' => $params['hash'],
                'USER_ROLE' => $params['role'],
                'IS_ACTIVE' => $params['active'],
            ];
            return 1;
        }
        if (str_starts_with($sql, 'DELETE FROM APP_USER_PERMISSIONS')) {
            unset($this->permissions[(int) $params['id']]);
            return 1;
        }
        if (str_starts_with($sql, 'INSERT INTO APP_USER_PERMISSIONS')) {
            $this->permissions[(int) $params['id']][] = [
                'OBJECT_KEY' => $params['object_key'],
                'CAN_CREATE' => $params['can_create'],
                'CAN_READ' => $params['can_read'],
                'CAN_UPDATE' => $params['can_update'],
                'CAN_DELETE' => $params['can_delete'],
            ];
            return 1;
        }
        if (str_starts_with($sql, 'UPDATE APP_USERS')) {
            $id = (int) $params['id'];
            if (!isset($this->users[$id])) {
                return 0;
            }
            $this->users[$id]['USERNAME'] = $params['username'];
            $this->users[$id]['DISPLAY_NAME'] = $params['name'];
            $this->users[$id]['USER_ROLE'] = $params['role'];
            $this->users[$id]['IS_ACTIVE'] = $params['active'];
            if (array_key_exists('hash', $params)) {
                $this->users[$id]['PASSWORD_HASH'] = $params['hash'];
            }
            return 1;
        }
        if (str_starts_with($sql, 'DELETE FROM APP_USERS')) {
            $id = (int) $params['id'];
            unset($this->users[$id], $this->permissions[$id]);
            return 1;
        }
        throw new LogicException('Unexpected user service write query: ' . $sql);
    }

    private function withoutPasswordHash(array $row): array
    {
        unset($row['PASSWORD_HASH']);
        return $row;
    }
}

$userUnitCases = [];
function userUnitTest(string $name, callable $test): void
{
    global $userUnitCases;
    $userUnitCases[] = [$name, $test];
}
function userUnitAssert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}
function userUnitExpect(string $exceptionClass, callable $operation): Throwable
{
    try {
        $operation();
    } catch (Throwable $error) {
        if ($error instanceof $exceptionClass) {
            return $error;
        }
        throw new RuntimeException('Expected ' . $exceptionClass . ', received ' . get_class($error) . '.', 0, $error);
    }
    throw new RuntimeException('Expected ' . $exceptionClass . ' to be thrown.');
}
function validNonAdminInput(array $overrides = []): array
{
    return array_replace([
        'username' => 'reviewer',
        'display_name' => 'Invoice Reviewer',
        'password' => 'local-password',
        'role' => 'non-admin',
        'active' => true,
        'permissions' => ['vendors' => ['create' => true, 'read' => true]],
    ], $overrides);
}

userUnitTest('create hashes passwords and public reads never reveal hashes', function (): void {
    $service = new UserService(new UserServiceDatabaseDouble());
    $created = $service->create(validNonAdminInput());
    userUnitAssert($created['username'] === 'reviewer' && !array_key_exists('PASSWORD_HASH', $created), 'Create returned unexpected public user data.');
    userUnitAssert($service->authenticate(' REVIEWER ', 'local-password')['id'] === $created['id'], 'Stored password hash did not verify.');
    userUnitAssert($service->authenticate('reviewer', 'wrong-password') === null, 'Invalid password was accepted.');
    userUnitAssert($service->authenticate('', '') === null && $service->authenticate('unknown', 'pass') === null, 'Missing credentials or unknown users were accepted.');
});

userUnitTest('duplicate usernames are case-normalized and rejected', function (): void {
    $service = new UserService(new UserServiceDatabaseDouble());
    $service->create(validNonAdminInput());
    userUnitExpect(UserValidationException::class, fn () => $service->create(validNonAdminInput(['username' => ' Reviewer '])));
});

userUnitTest('invalid user fields and permission shapes fail validation', function (): void {
    $service = new UserService(new UserServiceDatabaseDouble());
    foreach ([
        ['username' => 'x'],
        ['display_name' => ''],
        ['role' => 'superuser'],
        ['password' => ''],
        ['active' => 'true'],
        ['permissions' => null],
        ['permissions' => ['not_registered' => ['read' => true]]],
        ['permissions' => ['vendors' => ['read' => 'true']]],
    ] as $override) {
        userUnitExpect(UserValidationException::class, fn () => $service->create(validNonAdminInput($override)));
    }
});

userUnitTest('inactive users cannot authenticate and reads return not-found for missing IDs', function (): void {
    $service = new UserService(new UserServiceDatabaseDouble());
    $created = $service->create(validNonAdminInput(['active' => false]));
    userUnitAssert($service->authenticate('reviewer', 'local-password') === null, 'Inactive user authenticated.');
    userUnitExpect(UserNotFoundException::class, fn () => $service->getUser(999));
    userUnitAssert($service->listUsers()[0]['id'] === $created['id'], 'User listing omitted a created account.');
});

userUnitTest('update changes account details and permissions while preserving an omitted password', function (): void {
    $service = new UserService(new UserServiceDatabaseDouble());
    $created = $service->create(validNonAdminInput());
    $updated = $service->update($created['id'], [
        'username' => 'reviewer',
        'display_name' => 'Updated Reviewer',
        'role' => 'non-admin',
        'active' => true,
        'permissions' => ['gl_accounts' => ['read' => true]],
    ]);
    userUnitAssert($updated['display_name'] === 'Updated Reviewer', 'User details were not updated.');
    userUnitAssert($updated['permissions']['gl_accounts']['read'] === true && !isset($updated['permissions']['vendors']), 'Permission replacement was incorrect.');
    userUnitAssert($service->authenticate('reviewer', 'local-password') !== null, 'Omitted update password was not retained.');
});

userUnitTest('password updates replace the prior password hash', function (): void {
    $service = new UserService(new UserServiceDatabaseDouble());
    $created = $service->create(validNonAdminInput());
    $service->update($created['id'], [
        'username' => 'reviewer',
        'display_name' => 'Reviewer',
        'role' => 'non-admin',
        'active' => true,
        'password' => 'replacement-password',
    ]);
    userUnitAssert($service->authenticate('reviewer', 'replacement-password') !== null, 'Replacement password did not authenticate.');
    userUnitAssert($service->authenticate('reviewer', 'local-password') === null, 'Prior password still authenticated.');
});

userUnitTest('unsupported permission assignments are discarded on create and update', function (): void {
    $service = new UserService(new UserServiceDatabaseDouble());
    $created = $service->create(validNonAdminInput([
        'permissions' => ['vendors' => ['create' => false, 'read' => false, 'update' => true, 'delete' => true]],
    ]));
    userUnitAssert(!intelliFlowCan($created, 'vendors', 'update') && !intelliFlowCan($created, 'vendors', 'delete'), 'Unsupported create permissions were granted.');
    $updated = $service->update($created['id'], [
        'username' => 'reviewer',
        'display_name' => 'Reviewer',
        'role' => 'non-admin',
        'active' => true,
        'permissions' => ['vendors' => ['update' => true, 'delete' => true]],
    ]);
    userUnitAssert(!intelliFlowCan($updated, 'vendors', 'update') && !intelliFlowCan($updated, 'vendors', 'delete'), 'Unsupported update permissions were granted.');
});

userUnitTest('last active administrator cannot be demoted, deactivated or deleted', function (): void {
    $service = new UserService(new UserServiceDatabaseDouble());
    $admin = $service->create(['username' => 'admin', 'display_name' => 'Administrator', 'password' => 'admin-pass', 'role' => 'admin']);
    userUnitExpect(UserValidationException::class, fn () => $service->delete($admin['id']));
    userUnitExpect(UserValidationException::class, fn () => $service->update($admin['id'], [
        'username' => 'admin',
        'display_name' => 'Administrator',
        'role' => 'non-admin',
        'active' => true,
    ]));
    userUnitAssert($service->getUser($admin['id'])['role'] === 'admin', 'Rejected administrator update was not rolled back.');
});

userUnitTest('administrator authorization is separate from master-data access and permits another admin deletion', function (): void {
    $service = new UserService(new UserServiceDatabaseDouble());
    $first = $service->create(['username' => 'admin1', 'display_name' => 'Admin One', 'password' => 'pass', 'role' => 'admin']);
    $second = $service->create(['username' => 'admin2', 'display_name' => 'Admin Two', 'password' => 'pass', 'role' => 'admin']);
    userUnitAssert(intelliFlowCan($first, 'users', 'read') && !intelliFlowCan($first, 'vendors', 'delete'), 'Admin did not receive only supported operations.');
    $service->delete($first['id']);
    userUnitExpect(UserNotFoundException::class, fn () => $service->getUser($first['id']));
    userUnitAssert($service->getUser($second['id'])['role'] === 'admin', 'The remaining administrator was not retained.');
});

$passed = 0;
$failed = [];
foreach ($userUnitCases as [$name, $test]) {
    try {
        $test();
        $passed++;
        echo "PASS: {$name}\n";
    } catch (Throwable $error) {
        $failed[] = [$name, $error];
        echo "FAIL: {$name}: {$error->getMessage()}\n";
    }
}
printf("User service unit tests: %d passed, %d failed, 0 skipped.\n", $passed, count($failed));
exit($failed === [] ? 0 : 1);
