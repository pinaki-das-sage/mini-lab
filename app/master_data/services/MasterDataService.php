<?php
/**
 * Purpose: Provides vendor and GL-account reference data through the shared Oracle gateway.
 *
 * @author    Pinaki Das <pinaki.das@sage.com>
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */
declare(strict_types=1);

final class MasterDataValidationException extends RuntimeException {}
final class MasterDataNotFoundException extends RuntimeException {}
final class MasterDataConflictException extends RuntimeException {}
final class MasterDataMalformedRequestException extends RuntimeException {}

final class MasterDataService
{
    private $db;

    public function __construct($db) { $this->db = $db; }

    public function listVendors(?string $search = null, ?string $status = null): array
    {
        $search = $search === null ? null : trim($search);
        $status = $status === null ? null : strtoupper(trim($status));
        if ($search !== null && $this->characterLength($search) > 100) {
            throw new MasterDataValidationException('Vendor search must be 100 characters or fewer.');
        }
        if ($status !== null && !in_array($status, ['ACTIVE', 'INACTIVE', 'ON_HOLD'], true)) {
            throw new MasterDataValidationException('Vendor status must be ACTIVE, INACTIVE, or ON_HOLD.');
        }

        $sql = 'SELECT VENDOR_ID, VENDOR_CODE, VENDOR_NAME, LEGAL_NAME, EMAIL_ADDRESS,
                       PHONE_NUMBER, PAYMENT_TERM_CODE, CURRENCY_CODE, INTACCT_VENDOR_ID, STATUS
                  FROM VENDORS
                 WHERE 1 = 1';
        $binds = [];
        if ($search !== null && $search !== '') {
            $sql .= ' AND (LOWER(VENDOR_CODE) LIKE LOWER(:search) OR LOWER(VENDOR_NAME) LIKE LOWER(:search))';
            $binds['search'] = '%' . $search . '%';
        }
        if ($status !== null) {
            $sql .= ' AND STATUS = :status';
            $binds['status'] = $status;
        }
        $sql .= ' ORDER BY VENDOR_CODE';

        return array_map(fn ($row) => $this->mapVendor($row), $this->db->select($sql, $binds));
    }

    public function getVendor(int $id): array
    {
        $row = $this->db->selectOne(
            'SELECT VENDOR_ID, VENDOR_CODE, VENDOR_NAME, LEGAL_NAME, EMAIL_ADDRESS,
                    PHONE_NUMBER, PAYMENT_TERM_CODE, CURRENCY_CODE, INTACCT_VENDOR_ID, STATUS
               FROM VENDORS
              WHERE VENDOR_ID = :id',
            ['id' => $id]
        );
        if ($row === null) { throw new MasterDataNotFoundException('Vendor not found.'); }
        return $this->mapVendor($row);
    }

    public function createVendor(array $data): array
    {
        $values = $this->validateVendor($data, true);
        $this->ensureUniqueVendorCode($values['vendor_code'], null);
        $this->executeWrite(
            'INSERT INTO VENDORS (
                VENDOR_ID, VENDOR_CODE, VENDOR_NAME, LEGAL_NAME, EMAIL_ADDRESS,
                PHONE_NUMBER, TAX_ID, PAYMENT_TERM_CODE, CURRENCY_CODE, STATUS
             ) VALUES (
                VENDORS_SEQ.NEXTVAL, :vendor_code, :vendor_name, :legal_name, :email_address,
                :phone_number, :tax_id, :payment_term_code, :currency_code, :status
             )',
            $values,
            'That vendor code is already in use.'
        );
        $row = $this->db->selectOne('SELECT VENDOR_ID FROM VENDORS WHERE VENDOR_CODE = :code', ['code' => $values['vendor_code']]);
        if ($row === null) { throw new RuntimeException('Created vendor could not be retrieved.'); }
        return $this->getVendor((int) $row['VENDOR_ID']);
    }

    public function updateVendor(int $id, array $data): array
    {
        $values = $this->validateVendor($data, false);
        $this->getVendor($id);
        if (array_key_exists('vendor_code', $values)) {
            $this->ensureUniqueVendorCode($values['vendor_code'], $id);
        }
        $this->updateRecord('VENDORS', 'VENDOR_ID', $id, $values, [
            'vendor_code' => 'VENDOR_CODE',
            'vendor_name' => 'VENDOR_NAME',
            'legal_name' => 'LEGAL_NAME',
            'email_address' => 'EMAIL_ADDRESS',
            'phone_number' => 'PHONE_NUMBER',
            'tax_id' => 'TAX_ID',
            'payment_term_code' => 'PAYMENT_TERM_CODE',
            'currency_code' => 'CURRENCY_CODE',
            'status' => 'STATUS',
        ], 'That vendor code is already in use.');
        return $this->getVendor($id);
    }

    public function deactivateVendor(int $id): void
    {
        $vendor = $this->getVendor($id);
        if ($vendor['status'] !== 'INACTIVE') {
            $this->db->execute(
                "UPDATE VENDORS SET STATUS = 'INACTIVE', UPDATED_AT = SYSTIMESTAMP WHERE VENDOR_ID = :id",
                ['id' => $id]
            );
        }
    }

    public function listGLAccounts(?string $search = null, ?string $active = null): array
    {
        $search = $search === null ? null : trim($search);
        $active = $active === null ? null : strtoupper(trim($active));
        if ($search !== null && $this->characterLength($search) > 100) {
            throw new MasterDataValidationException('GL-account search must be 100 characters or fewer.');
        }
        if ($active !== null && !in_array($active, ['Y', 'N'], true)) {
            throw new MasterDataValidationException('GL-account active value must be Y or N.');
        }

        $sql = 'SELECT GL_ACCOUNT_ID, ACCOUNT_NUMBER, ACCOUNT_NAME, ACCOUNT_TYPE,
                       INTACCT_GL_ACCOUNT_ID, IS_ACTIVE
                  FROM GL_ACCOUNTS
                 WHERE 1 = 1';
        $binds = [];
        if ($search !== null && $search !== '') {
            $sql .= ' AND (LOWER(ACCOUNT_NUMBER) LIKE LOWER(:search) OR LOWER(ACCOUNT_NAME) LIKE LOWER(:search))';
            $binds['search'] = '%' . $search . '%';
        }
        if ($active !== null) {
            $sql .= ' AND IS_ACTIVE = :active';
            $binds['active'] = $active;
        }
        $sql .= ' ORDER BY ACCOUNT_NUMBER';

        return array_map(fn ($row) => $this->mapGLAccount($row), $this->db->select($sql, $binds));
    }

    public function getGLAccount(int $id): array
    {
        $row = $this->db->selectOne(
            'SELECT GL_ACCOUNT_ID, ACCOUNT_NUMBER, ACCOUNT_NAME, ACCOUNT_TYPE,
                    INTACCT_GL_ACCOUNT_ID, IS_ACTIVE
               FROM GL_ACCOUNTS
              WHERE GL_ACCOUNT_ID = :id',
            ['id' => $id]
        );
        if ($row === null) { throw new MasterDataNotFoundException('GL account not found.'); }
        return $this->mapGLAccount($row);
    }

    public function createGLAccount(array $data): array
    {
        $values = $this->validateGLAccount($data, true);
        $this->ensureUniqueAccountNumber($values['account_number'], null);
        $this->executeWrite(
            'INSERT INTO GL_ACCOUNTS (
                GL_ACCOUNT_ID, ACCOUNT_NUMBER, ACCOUNT_NAME, ACCOUNT_TYPE, IS_ACTIVE
             ) VALUES (
                GL_ACCOUNTS_SEQ.NEXTVAL, :account_number, :account_name, :account_type, :is_active
             )',
            $values,
            'That account number is already in use.'
        );
        $row = $this->db->selectOne('SELECT GL_ACCOUNT_ID FROM GL_ACCOUNTS WHERE ACCOUNT_NUMBER = :number', ['number' => $values['account_number']]);
        if ($row === null) { throw new RuntimeException('Created GL account could not be retrieved.'); }
        return $this->getGLAccount((int) $row['GL_ACCOUNT_ID']);
    }

    public function updateGLAccount(int $id, array $data): array
    {
        $values = $this->validateGLAccount($data, false);
        $this->getGLAccount($id);
        if (array_key_exists('account_number', $values)) {
            $this->ensureUniqueAccountNumber($values['account_number'], $id);
        }
        $this->updateRecord('GL_ACCOUNTS', 'GL_ACCOUNT_ID', $id, $values, [
            'account_number' => 'ACCOUNT_NUMBER',
            'account_name' => 'ACCOUNT_NAME',
            'account_type' => 'ACCOUNT_TYPE',
            'is_active' => 'IS_ACTIVE',
        ], 'That account number is already in use.');
        return $this->getGLAccount($id);
    }

    public function deactivateGLAccount(int $id): void
    {
        $account = $this->getGLAccount($id);
        if ($account['active']) {
            $this->db->execute(
                "UPDATE GL_ACCOUNTS SET IS_ACTIVE = 'N', UPDATED_AT = SYSTIMESTAMP WHERE GL_ACCOUNT_ID = :id",
                ['id' => $id]
            );
        }
    }

    private function validateVendor(array $data, bool $creating): array
    {
        $allowed = [
            'vendor_code', 'vendor_name', 'legal_name', 'email_address', 'phone_number',
            'tax_id', 'payment_term_code', 'currency_code', 'status',
        ];
        $this->validateInputKeys($data, $allowed, ['vendor_id', 'intacct_vendor_id']);
        if ($creating) {
            foreach (['vendor_code', 'vendor_name'] as $required) {
                if (!array_key_exists($required, $data)) {
                    throw new MasterDataValidationException('Provide ' . $required . '.');
                }
            }
        } elseif ($data === []) {
            throw new MasterDataValidationException('Provide at least one vendor field to update.');
        }

        $rules = [
            'vendor_code' => [30, false],
            'vendor_name' => [200, false],
            'legal_name' => [200, true],
            'email_address' => [254, true],
            'phone_number' => [50, true],
            'tax_id' => [50, true],
        ];
        $values = [];
        foreach ($rules as $field => [$maxLength, $nullable]) {
            if (!array_key_exists($field, $data)) { continue; }
            $value = $this->textValue($field, $data[$field], $nullable);
            if ($value !== null && $this->characterLength($value) > $maxLength) {
                throw new MasterDataValidationException($field . ' must be ' . $maxLength . ' characters or fewer.');
            }
            if ($value === '' && !$nullable) {
                throw new MasterDataValidationException($field . ' cannot be empty.');
            }
            $values[$field] = $value;
        }
        foreach (['payment_term_code' => ['DUE_ON_RECEIPT', 'NET15', 'NET30', 'NET45', 'NET60'], 'status' => ['ACTIVE', 'INACTIVE', 'ON_HOLD']] as $field => $allowedValues) {
            if (!array_key_exists($field, $data)) { continue; }
            $value = $this->enumValue($field, $data[$field], $allowedValues);
            $values[$field] = $value;
        }
        if (array_key_exists('currency_code', $data)) {
            $currency = $this->textValue('currency_code', $data['currency_code'], false);
            if (!preg_match('/^[A-Za-z]{3}$/D', $currency)) {
                throw new MasterDataValidationException('currency_code must contain exactly three letters.');
            }
            $values['currency_code'] = strtoupper($currency);
        }
        if (array_key_exists('email_address', $values) && $values['email_address'] !== null && $values['email_address'] !== '' && filter_var($values['email_address'], FILTER_VALIDATE_EMAIL) === false) {
            throw new MasterDataValidationException('email_address must be a valid email address.');
        }
        if ($creating) {
            $values += [
                'legal_name' => null,
                'email_address' => null,
                'phone_number' => null,
                'tax_id' => null,
                'payment_term_code' => 'NET30',
                'currency_code' => 'USD',
                'status' => 'ACTIVE',
            ];
        }
        return $values;
    }

    private function validateGLAccount(array $data, bool $creating): array
    {
        $allowed = ['account_number', 'account_name', 'account_type', 'is_active'];
        $this->validateInputKeys($data, $allowed, ['gl_account_id', 'intacct_gl_account_id']);
        if ($creating) {
            foreach (['account_number', 'account_name', 'account_type'] as $required) {
                if (!array_key_exists($required, $data)) {
                    throw new MasterDataValidationException('Provide ' . $required . '.');
                }
            }
        } elseif ($data === []) {
            throw new MasterDataValidationException('Provide at least one GL-account field to update.');
        }

        $values = [];
        foreach (['account_number' => 30, 'account_name' => 200] as $field => $maxLength) {
            if (!array_key_exists($field, $data)) { continue; }
            $value = $this->textValue($field, $data[$field], false);
            if ($value === '' || $this->characterLength($value) > $maxLength) {
                throw new MasterDataValidationException($field . ' must contain 1 to ' . $maxLength . ' characters.');
            }
            $values[$field] = $value;
        }
        if (array_key_exists('account_type', $data)) {
            $values['account_type'] = $this->enumValue('account_type', $data['account_type'], ['ASSET', 'LIABILITY', 'EQUITY', 'REVENUE', 'EXPENSE']);
        }
        if (array_key_exists('is_active', $data)) {
            $values['is_active'] = $this->enumValue('is_active', $data['is_active'], ['Y', 'N']);
        }
        if ($creating) { $values += ['is_active' => 'Y']; }
        return $values;
    }

    private function validateInputKeys(array $data, array $allowed, array $protected): void
    {
        foreach ($data as $field => $_value) {
            $normalized = strtolower((string) $field);
            if (in_array($normalized, $protected, true)) {
                throw new MasterDataValidationException('The ' . $field . ' field cannot be supplied or modified.');
            }
            if (!in_array($field, $allowed, true)) {
                throw new MasterDataValidationException('Unknown field: ' . $field . '.');
            }
        }
    }

    private function textValue(string $field, $value, bool $nullable): ?string
    {
        if ($value === null && $nullable) { return null; }
        if (!is_string($value)) {
            throw new MasterDataValidationException($field . ' must be a string' . ($nullable ? ' or null.' : '.'));
        }
        $value = trim($value);
        return $nullable && $value === '' ? null : $value;
    }

    private function enumValue(string $field, $value, array $allowed): string
    {
        if (!is_string($value)) { throw new MasterDataValidationException($field . ' must be a string.'); }
        $value = strtoupper(trim($value));
        if (!in_array($value, $allowed, true)) {
            throw new MasterDataValidationException($field . ' must be one of: ' . implode(', ', $allowed) . '.');
        }
        return $value;
    }

    private function characterLength(string $value): int
    {
        $matched = preg_match_all('/[\s\S]/u', $value, $characters);
        if ($matched === false) { throw new MasterDataValidationException('Text fields must contain valid UTF-8.'); }
        return $matched;
    }

    private function ensureUniqueVendorCode(string $code, ?int $exceptId): void
    {
        $sql = 'SELECT VENDOR_ID FROM VENDORS WHERE VENDOR_CODE = :code';
        $binds = ['code' => $code];
        if ($exceptId !== null) {
            $sql .= ' AND VENDOR_ID <> :id';
            $binds['id'] = $exceptId;
        }
        if ($this->db->selectOne($sql, $binds) !== null) {
            throw new MasterDataConflictException('That vendor code is already in use.');
        }
    }

    private function ensureUniqueAccountNumber(string $number, ?int $exceptId): void
    {
        $sql = 'SELECT GL_ACCOUNT_ID FROM GL_ACCOUNTS WHERE ACCOUNT_NUMBER = :number';
        $binds = ['number' => $number];
        if ($exceptId !== null) {
            $sql .= ' AND GL_ACCOUNT_ID <> :id';
            $binds['id'] = $exceptId;
        }
        if ($this->db->selectOne($sql, $binds) !== null) {
            throw new MasterDataConflictException('That account number is already in use.');
        }
    }

    private function updateRecord(string $table, string $idColumn, int $id, array $values, array $columns, string $conflictMessage): void
    {
        $assignments = [];
        $binds = ['id' => $id];
        foreach ($values as $field => $value) {
            $placeholder = 'value_' . $field;
            $assignments[] = $columns[$field] . ' = :' . $placeholder;
            $binds[$placeholder] = $value;
        }
        $assignments[] = 'UPDATED_AT = SYSTIMESTAMP';
        $sql = 'UPDATE ' . $table . ' SET ' . implode(', ', $assignments) . ' WHERE ' . $idColumn . ' = :id';
        $this->executeWrite($sql, $binds, $conflictMessage);
    }

    private function executeWrite(string $sql, array $binds, string $conflictMessage): void
    {
        try {
            $this->db->execute($sql, $binds);
        } catch (Throwable $error) {
            if ($this->isUniqueConstraintViolation($error)) {
                throw new MasterDataConflictException($conflictMessage, 0, $error);
            }
            throw $error;
        }
    }

    private function isUniqueConstraintViolation(Throwable $error): bool
    {
        for ($cause = $error; $cause !== null; $cause = $cause->getPrevious()) {
            if ((string) $cause->getCode() === '1' || preg_match('/ORA-00001|unique constraint failed|UNIQUE constraint/i', $cause->getMessage())) {
                return true;
            }
        }
        return false;
    }

    private function mapVendor(array $row): array
    {
        return [
            'id' => (int) $row['VENDOR_ID'],
            'code' => $row['VENDOR_CODE'],
            'name' => $row['VENDOR_NAME'],
            'legal_name' => $row['LEGAL_NAME'],
            'email_address' => $row['EMAIL_ADDRESS'],
            'phone_number' => $row['PHONE_NUMBER'],
            'payment_term_code' => $row['PAYMENT_TERM_CODE'],
            'currency_code' => $row['CURRENCY_CODE'],
            'intacct_vendor_id' => $row['INTACCT_VENDOR_ID'],
            'status' => $row['STATUS'],
            'source' => 'MOCK',
        ];
    }

    private function mapGLAccount(array $row): array
    {
        return [
            'id' => (int) $row['GL_ACCOUNT_ID'],
            'number' => $row['ACCOUNT_NUMBER'],
            'name' => $row['ACCOUNT_NAME'],
            'account_type' => $row['ACCOUNT_TYPE'],
            'intacct_gl_account_id' => $row['INTACCT_GL_ACCOUNT_ID'],
            'active' => $row['IS_ACTIVE'] === 'Y',
            'source' => 'MOCK',
        ];
    }
}
