<?php
/**
 * Purpose: Provides user CRUD and transactional permission management for the UI and API.
 *
 * @author    Pinaki Das <pinaki.das@sage.com>
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/common/auth/permissions.php';

final class UserValidationException extends RuntimeException {}
final class UserNotFoundException extends RuntimeException {}

final class UserService
{
    private $db;

    public function __construct($db) { $this->db = $db; }

    /** Public user data never includes the password hash. */
    public function listUsers(): array
    {
        $rows = $this->db->select('SELECT USER_ID, USERNAME, DISPLAY_NAME, USER_ROLE, IS_ACTIVE FROM APP_USERS ORDER BY USERNAME');
        return array_map(fn ($row) => $this->mapUser($row), $rows);
    }

    public function getUser(int $id): array
    {
        $row = $this->db->selectOne('SELECT USER_ID, USERNAME, DISPLAY_NAME, USER_ROLE, IS_ACTIVE FROM APP_USERS WHERE USER_ID = :id', ['id' => $id]);
        if ($row === null) { throw new UserNotFoundException('User not found.'); }
        return $this->mapUser($row);
    }

    public function authenticate(string $username, string $password): ?array
    {
        $row = $this->db->selectOne('SELECT USER_ID, USERNAME, DISPLAY_NAME, USER_ROLE, IS_ACTIVE, PASSWORD_HASH FROM APP_USERS WHERE USERNAME = :username', ['username' => strtolower(trim($username))]);
        if ($row === null || $row['IS_ACTIVE'] !== 'Y' || !password_verify($password, $row['PASSWORD_HASH'])) {
            return null;
        }
        return $this->mapUser($row);
    }

    public function create(array $input): array
    {
        $data = $this->validate($input, true);
        $this->db->beginTransaction();
        try {
            $this->ensureUniqueUsername($data['username'], null);
            $this->db->execute(
                'INSERT INTO APP_USERS (USER_ID, USERNAME, DISPLAY_NAME, PASSWORD_HASH, USER_ROLE, IS_ACTIVE) VALUES (APP_USERS_SEQ.NEXTVAL, :username, :name, :hash, :role, :active)',
                ['username' => $data['username'], 'name' => $data['display_name'], 'hash' => password_hash($data['password'], PASSWORD_DEFAULT), 'role' => $data['role'], 'active' => $data['active'] ? 'Y' : 'N']
            );
            $row = $this->db->selectOne('SELECT USER_ID FROM APP_USERS WHERE USERNAME = :username', ['username' => $data['username']]);
            $id = (int) $row['USER_ID'];
            if ($data['role'] === 'non-admin') { $this->replacePermissions($id, $data['permissions']); }
            else { $this->replacePermissions($id, $this->approvalLevelGrants($data['permissions'])); }
            $this->db->commit();
        } catch (Throwable $error) {
            $this->db->rollback();
            throw $error;
        }
        return $this->getUser($id);
    }

    public function update(int $id, array $input): array
    {
        $data = $this->validate($input, false);
        $this->db->beginTransaction();
        try {
            $activeAdmins = $this->lockActiveAdmins();
            $current = $this->getUser($id);
            if ($current['role'] === 'admin' && $current['active'] && ($data['role'] !== 'admin' || !$data['active']) && count($activeAdmins) <= 1) {
                throw new UserValidationException('At least one active administrator must remain.');
            }
            $this->ensureUniqueUsername($data['username'], $id);
            $sql = 'UPDATE APP_USERS SET USERNAME = :username, DISPLAY_NAME = :name, USER_ROLE = :role, IS_ACTIVE = :active, UPDATED_AT = SYSTIMESTAMP';
            $binds = ['username' => $data['username'], 'name' => $data['display_name'], 'role' => $data['role'], 'active' => $data['active'] ? 'Y' : 'N', 'id' => $id];
            if ($data['password'] !== '') {
                $sql .= ', PASSWORD_HASH = :hash';
                $binds['hash'] = password_hash($data['password'], PASSWORD_DEFAULT);
            }
            $this->db->execute($sql . ' WHERE USER_ID = :id', $binds);
            if ($data['role'] === 'admin') {
                $granted = array_key_exists('permissions', $input) ? $data['permissions'] : $current['permissions'];
                $this->replacePermissions($id, $this->approvalLevelGrants($granted));
            } elseif (array_key_exists('permissions', $input) || $current['role'] === 'admin') {
                $this->replacePermissions($id, $data['permissions']);
            }
            $this->db->commit();
        } catch (Throwable $error) {
            $this->db->rollback();
            throw $error;
        }
        return $this->getUser($id);
    }

    public function delete(int $id): void
    {
        $this->db->beginTransaction();
        try {
            $activeAdmins = $this->lockActiveAdmins();
            $current = $this->getUser($id);
            if ($current['role'] === 'admin' && $current['active'] && count($activeAdmins) <= 1) {
                throw new UserValidationException('At least one active administrator must remain.');
            }
            $this->db->execute('DELETE FROM APP_USERS WHERE USER_ID = :id', ['id' => $id]);
            $this->db->commit();
        } catch (Throwable $error) {
            $this->db->rollback();
            // ORA-02292: invoices or approval logs still reference this user.
            if ($error->getCode() === 2292 || str_contains($error->getMessage(), 'ORA-02292')) {
                throw new UserValidationException('This user has history; deactivate instead.');
            }
            throw $error;
        }
    }

    private function lockActiveAdmins(): array
    {
        return $this->db->select("SELECT USER_ID FROM APP_USERS WHERE USER_ROLE = 'admin' AND IS_ACTIVE = 'Y' ORDER BY USER_ID FOR UPDATE");
    }

    private function ensureUniqueUsername(string $username, ?int $id): void
    {
        $existing = $this->db->selectOne('SELECT USER_ID FROM APP_USERS WHERE USERNAME = :username', ['username' => $username]);
        if ($existing !== null && (int) $existing['USER_ID'] !== $id) {
            throw new UserValidationException('That username is already in use.');
        }
    }

    private function mapUser(array $row): array
    {
        $permissions = [];
        $isAdmin = $row['USER_ROLE'] === 'admin';
        foreach ($this->db->select('SELECT OBJECT_KEY, CAN_CREATE, CAN_READ, CAN_UPDATE, CAN_DELETE FROM APP_USER_PERMISSIONS WHERE USER_ID = :id', ['id' => (int) $row['USER_ID']]) as $permission) {
            $object = $permission['OBJECT_KEY'];
            if (!array_key_exists($object, intelliFlowObjects())) { continue; }
            if ($isAdmin && !in_array($object, intelliFlowApprovalLevelObjects(), true)) { continue; }
            $supported = intelliFlowObjectActions($object);
            foreach (intelliFlowActions() as $action) {
                $permissions[$object][$action] = in_array($action, $supported, true)
                    && $permission['CAN_' . strtoupper($action)] === 'Y';
            }
        }
        return ['id' => (int) $row['USER_ID'], 'username' => $row['USERNAME'], 'display_name' => $row['DISPLAY_NAME'], 'role' => $row['USER_ROLE'], 'active' => $row['IS_ACTIVE'] === 'Y', 'permissions' => $permissions];
    }

    /** Admins already have every other object implicitly, so only approval-level flags are stored for them. */
    private function approvalLevelGrants(array $permissions): array
    {
        return array_intersect_key($permissions, array_flip(intelliFlowApprovalLevelObjects()));
    }

    private function replacePermissions(int $id, array $permissions): void
    {
        $this->db->execute('DELETE FROM APP_USER_PERMISSIONS WHERE USER_ID = :id', ['id' => $id]);
        foreach ($permissions as $object => $actions) {
            if (!in_array(true, $actions, true)) { continue; }
            $this->db->execute('INSERT INTO APP_USER_PERMISSIONS (USER_ID, OBJECT_KEY, CAN_CREATE, CAN_READ, CAN_UPDATE, CAN_DELETE) VALUES (:id, :object_key, :can_create, :can_read, :can_update, :can_delete)', [
                'id' => $id, 'object_key' => $object,
                'can_create' => ($actions['create'] ?? false) ? 'Y' : 'N',
                'can_read' => ($actions['read'] ?? false) ? 'Y' : 'N',
                'can_update' => ($actions['update'] ?? false) ? 'Y' : 'N',
                'can_delete' => ($actions['delete'] ?? false) ? 'Y' : 'N',
            ]);
        }
    }

    private function validate(array $input, bool $creating): array
    {
        foreach (['username', 'display_name', 'role'] as $name) {
            if (!isset($input[$name]) || !is_string($input[$name])) { throw new UserValidationException('Provide a valid ' . $name . '.'); }
        }
        $username = strtolower(trim($input['username']));
        $name = trim($input['display_name']);
        if (!preg_match('/^[a-z0-9][a-z0-9._-]{2,99}$/D', $username)) { throw new UserValidationException('Username must contain 3–100 letters, numbers, dots, dashes or underscores.'); }
        if ($name === '' || mb_strlen($name) > 200) { throw new UserValidationException('Display name must contain 1–200 characters.'); }
        if (!in_array($input['role'], ['admin', 'non-admin'], true)) { throw new UserValidationException('Role must be admin or non-admin.'); }
        if (!$creating && !array_key_exists('active', $input)) { throw new UserValidationException('Provide the active status when updating a user.'); }
        $active = array_key_exists('active', $input) ? $input['active'] : true;
        if (!is_bool($active)) { throw new UserValidationException('Active must be true or false.'); }
        $password = array_key_exists('password', $input) ? $input['password'] : '';
        if (!is_string($password) || ($creating && $password === '') || strlen($password) > 72) { throw new UserValidationException('Provide a password of 1–72 bytes when creating a user.'); }
        $permissions = array_key_exists('permissions', $input) ? $input['permissions'] : [];
        if (!is_array($permissions)) { throw new UserValidationException('Permissions must be an object keyed by registered object.'); }
        foreach ($permissions as $object => $actions) {
            if (!is_string($object) || !array_key_exists($object, intelliFlowObjects()) || !is_array($actions)) { throw new UserValidationException('Unknown permission object.'); }
            $supported = intelliFlowObjectActions($object);
            foreach ($actions as $action => $allowed) {
                if (!in_array($action, intelliFlowActions(), true) || !is_bool($allowed)) { throw new UserValidationException('Each permission must be a CRUD action with a boolean value.'); }
                $permissions[$object][$action] = $allowed && in_array($action, $supported, true);
            }
        }
        $grantedLevels = array_filter(intelliFlowApprovalLevelObjects(), fn ($object) => ($permissions[$object][intelliFlowApprovalLevelAction()] ?? false) === true);
        if (count($grantedLevels) > 1) { throw new UserValidationException('A user can be an approver for only one approval level.'); }
        if ($grantedLevels !== [] && $input['role'] === 'non-admin' && ($permissions['approvals']['read'] ?? false) !== true) {
            throw new UserValidationException('Approval level users also need Approvals: Read.');
        }
        return ['username' => $username, 'display_name' => $name, 'role' => $input['role'], 'active' => $active, 'password' => $password, 'permissions' => $permissions];
    }
}
