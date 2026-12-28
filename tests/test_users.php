<?php
/**
 * Purpose: Exercises user CRUD and permissions with an isolated SQLite test adapter.
 *
 * @author    Pinaki Das <pinaki.das@sage.com>
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/vendor/autoload.php';
require_once dirname(__DIR__) . '/app/users/service.php';

function checkUserTest(bool $value, string $message): void
{
    if (!$value) { throw new RuntimeException($message); }
}
function expectUserValidation(callable $operation): void
{
    try { $operation(); } catch (UserValidationException $expected) { return; }
    throw new RuntimeException('Expected user validation failure.');
}

/** This test adapter is not an Oracle substitute; it exercises service behavior only. */
final class UserTestDatabase
{
    private PDO $db;
    private int $sequence = 0;
    public function __construct()
    {
        $this->db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_CASE => PDO::CASE_UPPER]);
        $this->db->exec('PRAGMA foreign_keys = ON');
        $this->db->exec('CREATE TABLE APP_USERS (USER_ID INTEGER PRIMARY KEY, USERNAME TEXT UNIQUE NOT NULL, DISPLAY_NAME TEXT NOT NULL, PASSWORD_HASH TEXT NOT NULL, USER_ROLE TEXT NOT NULL, IS_ACTIVE TEXT NOT NULL, UPDATED_AT TEXT)');
        $this->db->exec('CREATE TABLE APP_USER_PERMISSIONS (USER_ID INTEGER NOT NULL, OBJECT_KEY TEXT NOT NULL, CAN_CREATE TEXT NOT NULL, CAN_READ TEXT NOT NULL, CAN_UPDATE TEXT NOT NULL, CAN_DELETE TEXT NOT NULL, PRIMARY KEY (USER_ID, OBJECT_KEY), FOREIGN KEY (USER_ID) REFERENCES APP_USERS(USER_ID) ON DELETE CASCADE)');
    }
    private function sql(string $sql): string
    {
        $sql = str_replace('SYSTIMESTAMP', 'CURRENT_TIMESTAMP', $sql);
        $sql = str_replace(' FOR UPDATE', '', $sql);
        if (str_contains($sql, 'APP_USERS_SEQ.NEXTVAL')) { $sql = str_replace('APP_USERS_SEQ.NEXTVAL', (string) ++$this->sequence, $sql); }
        return $sql;
    }
    public function execute(string $sql, array $params = []): int
    {
        $statement = $this->db->prepare($this->sql($sql));
        $statement->execute($params);
        return $statement->rowCount();
    }
    public function select(string $sql, array $params = []): array
    {
        $statement = $this->db->prepare($this->sql($sql));
        $statement->execute($params);
        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }
    public function selectOne(string $sql, array $params = []): ?array { return $this->select($sql, $params)[0] ?? null; }
    public function beginTransaction(): void { $this->db->beginTransaction(); }
    public function commit(): void { $this->db->commit(); }
    public function rollback(): void { $this->db->rollBack(); }
}

$db = new UserTestDatabase();
$service = new UserService($db);
$admin = $service->create(['username' => 'admin', 'display_name' => 'Admin', 'password' => 'admin', 'role' => 'admin']);
checkUserTest($service->authenticate('ADMIN', 'admin')['id'] === $admin['id'], 'Admin authentication failed.');
checkUserTest($service->authenticate('admin', 'wrong') === null, 'Invalid password accepted.');
checkUserTest($service->authenticate('', '') === null && $service->authenticate('missing-user', 'anything') === null, 'Missing credentials or unknown accounts were accepted.');
checkUserTest(!array_key_exists('PASSWORD_HASH', $service->getUser($admin['id'])), 'Password hash was exposed.');
checkUserTest(intelliFlowCan($admin, 'vendors', 'create') && intelliFlowCan($admin, 'users', 'create'), 'Admin access failed.');
checkUserTest(!intelliFlowCan($admin, 'vendors', 'delete') && !intelliFlowCan($admin, 'gl_accounts', 'create'), 'Unsupported admin action was granted.');
checkUserTest(!intelliFlowCan($admin, 'missing', 'read') && !intelliFlowCan($admin, 'vendors', 'missing'), 'Unknown access was granted.');

$input = ['username' => 'graduate', 'display_name' => 'Graduate', 'password' => 'example', 'role' => 'non-admin',
    'permissions' => ['vendors' => ['create' => true, 'read' => true, 'update' => false, 'delete' => false]]];
$user = $service->create($input);
checkUserTest(intelliFlowCan($user, 'vendors', 'create') && intelliFlowCan($user, 'vendors', 'read'), 'Granted access failed.');
checkUserTest(!intelliFlowCan($user, 'vendors', 'delete') && !intelliFlowCan($user, 'users', 'read'), 'Access was granted unexpectedly.');
checkUserTest(!intelliFlowCan($user, 'invoices', 'read'), 'Missing object permission must default to denied.');
checkUserTest($service->authenticate('graduate', '') === null, 'An empty password was accepted.');
$db->execute("UPDATE APP_USER_PERMISSIONS SET CAN_UPDATE = 'Y' WHERE USER_ID = :id AND OBJECT_KEY = 'vendors'", ['id' => $user['id']]);
$storedUser = $service->getUser($user['id']);
checkUserTest($storedUser['permissions']['vendors']['update'] === false, 'Existing unsupported grant was exposed.');
$storedUser['permissions']['vendors']['update'] = true;
checkUserTest(!intelliFlowCan($storedUser, 'vendors', 'update'), 'Existing unsupported grant authorized an action.');
$input['permissions']['vendors']['update'] = true;
$input['active'] = true;
$service->update($user['id'], $input);
$storedGrant = $db->selectOne("SELECT CAN_UPDATE FROM APP_USER_PERMISSIONS WHERE USER_ID = :id AND OBJECT_KEY = 'vendors'", ['id' => $user['id']]);
checkUserTest($storedGrant['CAN_UPDATE'] === 'N', 'Unsupported grant was persisted.');
$inactive = $user;
$inactive['active'] = false;
checkUserTest(!intelliFlowCan($inactive, 'vendors', 'read'), 'Inactive user was granted access.');
expectUserValidation(fn () => $service->create($input));
expectUserValidation(fn () => $service->create(array_merge($input, ['username' => 'other', 'permissions' => ['unknown' => ['read' => true]]])));
expectUserValidation(fn () => $service->create(array_merge($input, ['username' => 'other', 'permissions' => ['vendors' => ['read' => 'true']]])));
expectUserValidation(fn () => $service->create(array_merge($input, ['username' => 'other', 'active' => null])));
expectUserValidation(fn () => $service->create(array_merge($input, ['username' => 'other', 'permissions' => null])));

$update = ['username' => 'graduate', 'display_name' => 'Updated', 'role' => 'non-admin', 'active' => true,
    'permissions' => ['invoices' => ['read' => true]]];
$user = $service->update($user['id'], $update);
checkUserTest(!intelliFlowCan($user, 'vendors', 'read') && intelliFlowCan($user, 'invoices', 'read'), 'Permission replacement failed.');
checkUserTest($service->authenticate('graduate', 'example') !== null, 'Omitted update password did not remain unchanged.');
$passwordUpdate = $update;
$passwordUpdate['password'] = 'updated-example';
$service->update($user['id'], $passwordUpdate);
checkUserTest($service->authenticate('graduate', 'updated-example') !== null && $service->authenticate('graduate', 'example') === null, 'Updated password was not stored as a verified credential.');
$update['active'] = false;
$service->update($user['id'], $update);
checkUserTest($service->authenticate('graduate', 'example') === null, 'Inactive user was allowed to log in.');
expectUserValidation(fn () => $service->delete($admin['id']));
expectUserValidation(fn () => $service->update($admin['id'], ['username' => 'admin', 'display_name' => 'Admin', 'role' => 'non-admin', 'active' => true]));
checkUserTest($service->getUser($admin['id'])['role'] === 'admin', 'Admin guard did not roll back.');
$second = $service->create(['username' => 'admin2', 'display_name' => 'Second admin', 'password' => 'admin', 'role' => 'admin']);
$service->delete($admin['id']);
checkUserTest($service->getUser($second['id'])['role'] === 'admin', 'Second admin was not retained.');
$service->delete($user['id']);
checkUserTest(count($service->listUsers()) === 1, 'Delete or listing failed.');

$levelOne = ['approval_level_1' => ['update' => true]];
$approver = $service->create(['username' => 'approver.one', 'display_name' => 'Approver one', 'password' => 'example', 'role' => 'non-admin', 'permissions' => $levelOne + ['approvals' => ['read' => true]]]);
checkUserTest(intelliFlowCanApproveAtLevel($approver, 1) && !intelliFlowCanApproveAtLevel($approver, 2), 'Approval levels must be granted independently.');
checkUserTest(!intelliFlowCanApproveAtLevel($approver, 3), 'An unknown approval level was granted.');
checkUserTest(intelliFlowCanApproveAtLevel($second, 1) && intelliFlowCanApproveAtLevel($second, 2), 'Admin must be able to approve at every level.');
checkUserTest(intelliFlowCan($second, 'approvals', 'update'), 'Admin lost implicit access to other objects.');
$adminUpdate = ['username' => 'admin2', 'display_name' => 'Second admin', 'role' => 'admin', 'active' => true];
$second = $service->update($second['id'], $adminUpdate + ['permissions' => ['approval_level_2' => ['update' => true], 'vendors' => ['read' => true]]]);
checkUserTest(array_key_exists('approval_level_2', $second['permissions']) && !array_key_exists('approval_level_1', $second['permissions']), 'Admin approval flag was not stored.');
checkUserTest(!array_key_exists('vendors', $second['permissions']), 'Admin stored a non-approval permission.');
$second = $service->update($second['id'], $adminUpdate);
checkUserTest(array_key_exists('approval_level_2', $second['permissions']), 'Admin approval flag was lost when permissions were omitted.');
$adminApprover = $service->create(['username' => 'admin3', 'display_name' => 'Third admin', 'password' => 'admin', 'role' => 'admin', 'permissions' => $levelOne]);
checkUserTest(array_key_exists('approval_level_1', $adminApprover['permissions']), 'Admin created with an approval flag lost it.');
$bothLevels = ['approval_level_1' => ['update' => true], 'approval_level_2' => ['update' => true]];
expectUserValidation(fn () => $service->create(['username' => 'approver.both', 'display_name' => 'Both levels', 'password' => 'example', 'role' => 'non-admin', 'permissions' => $bothLevels]));
expectUserValidation(fn () => $service->create(['username' => 'admin.both', 'display_name' => 'Both levels', 'password' => 'admin', 'role' => 'admin', 'permissions' => $bothLevels]));
expectUserValidation(fn () => $service->update($approver['id'], ['username' => 'approver.one', 'display_name' => 'Approver one', 'role' => 'non-admin', 'active' => true, 'permissions' => $bothLevels]));
checkUserTest(intelliFlowCanApproveAtLevel($service->getUser($approver['id']), 1) && !intelliFlowCanApproveAtLevel($service->getUser($approver['id']), 2), 'Rejected update changed approval levels.');
expectUserValidation(fn () => $service->create(['username' => 'approver.noread', 'display_name' => 'No read', 'password' => 'example', 'role' => 'non-admin', 'permissions' => ['approval_level_2' => ['update' => true]]]));

// ORA-02292 on delete becomes a validation message.
final class HistoryUserDatabase
{
    public function __construct(private UserTestDatabase $inner) {}
    public function execute(string $sql, array $params = []): int
    {
        if (str_starts_with($sql, 'DELETE FROM APP_USERS ')) { throw new RuntimeException('Executing Oracle SQL failed (Oracle error 2292): ORA-02292: child record found', 2292); }
        return $this->inner->execute($sql, $params);
    }
    public function select(string $sql, array $params = []): array { return $this->inner->select($sql, $params); }
    public function selectOne(string $sql, array $params = []): ?array { return $this->inner->selectOne($sql, $params); }
    public function beginTransaction(): void { $this->inner->beginTransaction(); }
    public function commit(): void { $this->inner->commit(); }
    public function rollback(): void { $this->inner->rollback(); }
}
$withHistory = $service->create(['username' => 'has.history', 'display_name' => 'Has history', 'password' => 'example', 'role' => 'non-admin']);
try {
    (new UserService(new HistoryUserDatabase($db)))->delete($withHistory['id']);
    throw new RuntimeException('Expected the history refusal.');
} catch (UserValidationException $expected) {
    checkUserTest($expected->getMessage() === 'This user has history; deactivate instead.', 'Wrong message for a user with history.');
}
checkUserTest($service->getUser($withHistory['id'])['username'] === 'has.history', 'User with history was removed.');

echo "User CRUD, authentication and permission checks passed (SQLite adapter; Oracle not exercised).\n";
