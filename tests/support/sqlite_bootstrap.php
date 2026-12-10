<?php
/**
 * Purpose: Supplies an isolated SQLite-backed stand-in for HTTP tests, never application runtime.
 *
 * @author    Pinaki Das <pinaki.das@sage.com>
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */
declare(strict_types=1);
require_once __DIR__ . '/common/config/environment.php';

final class TestDatabase
{
    private PDO $db;
    public function __construct()
    {
        $path = getenv('INTELLIFLOW_TEST_SQLITE');
        if (!$path) { throw new RuntimeException('Test database path is missing.'); }
        $this->db = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_CASE => PDO::CASE_UPPER]);
        $this->db->exec('PRAGMA foreign_keys = ON');
        if (!$this->db->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name = 'APP_USERS'")->fetch()) {
            $this->db->exec('CREATE TABLE TEST_METADATA (PURPOSE TEXT, AUTHOR TEXT, COPYRIGHT TEXT)');
            $this->db->exec("INSERT INTO TEST_METADATA VALUES ('Temporary HTTP test database', 'Pinaki Das <pinaki.das@sage.com>', '2026 Sage Intacct Corporation, All Rights Reserved')");
            $this->db->exec('CREATE TABLE APP_USERS (USER_ID INTEGER PRIMARY KEY, USERNAME TEXT UNIQUE NOT NULL, DISPLAY_NAME TEXT NOT NULL, PASSWORD_HASH TEXT NOT NULL, USER_ROLE TEXT NOT NULL, IS_ACTIVE TEXT NOT NULL, UPDATED_AT TEXT)');
            $this->db->exec('CREATE TABLE APP_USER_PERMISSIONS (USER_ID INTEGER NOT NULL, OBJECT_KEY TEXT NOT NULL, CAN_CREATE TEXT NOT NULL, CAN_READ TEXT NOT NULL, CAN_UPDATE TEXT NOT NULL, CAN_DELETE TEXT NOT NULL, PRIMARY KEY (USER_ID, OBJECT_KEY), FOREIGN KEY (USER_ID) REFERENCES APP_USERS(USER_ID) ON DELETE CASCADE)');
            $this->db->exec("CREATE TABLE VENDORS (VENDOR_ID INTEGER PRIMARY KEY, VENDOR_CODE TEXT UNIQUE NOT NULL, VENDOR_NAME TEXT NOT NULL, LEGAL_NAME TEXT, EMAIL_ADDRESS TEXT, PHONE_NUMBER TEXT, TAX_ID TEXT, PAYMENT_TERM_CODE TEXT NOT NULL DEFAULT 'NET30', CURRENCY_CODE TEXT NOT NULL DEFAULT 'USD', INTACCT_VENDOR_ID TEXT UNIQUE, STATUS TEXT NOT NULL DEFAULT 'ACTIVE', CREATED_AT TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, UPDATED_AT TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)");
            $this->db->exec("CREATE TABLE GL_ACCOUNTS (GL_ACCOUNT_ID INTEGER PRIMARY KEY, ACCOUNT_NUMBER TEXT UNIQUE NOT NULL, ACCOUNT_NAME TEXT NOT NULL, ACCOUNT_TYPE TEXT NOT NULL, INTACCT_GL_ACCOUNT_ID TEXT UNIQUE, IS_ACTIVE TEXT NOT NULL DEFAULT 'Y', CREATED_AT TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, UPDATED_AT TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)");
            $this->execute('INSERT INTO VENDORS (VENDOR_ID, VENDOR_CODE, VENDOR_NAME, LEGAL_NAME, PAYMENT_TERM_CODE, CURRENCY_CODE, INTACCT_VENDOR_ID, STATUS) VALUES (1, :code, :name, :legal, :term, :currency, :intacct, :status)', ['code' => 'VEND-001', 'name' => 'Seed Vendor 01', 'legal' => 'Seed Vendor 01 LLC', 'term' => 'NET30', 'currency' => 'USD', 'intacct' => 'INTACCT-VENDOR-001', 'status' => 'ACTIVE']);
            $this->execute('INSERT INTO GL_ACCOUNTS (GL_ACCOUNT_ID, ACCOUNT_NUMBER, ACCOUNT_NAME, ACCOUNT_TYPE, INTACCT_GL_ACCOUNT_ID, IS_ACTIVE) VALUES (1, :number, :name, :type, :intacct, :active)', ['number' => 'GL-0001', 'name' => 'Seed Expense Account 01', 'type' => 'EXPENSE', 'intacct' => 'INTACCT-GL-0001', 'active' => 'Y']);
            $this->execute('INSERT INTO APP_USERS (USER_ID, USERNAME, DISPLAY_NAME, PASSWORD_HASH, USER_ROLE, IS_ACTIVE) VALUES (APP_USERS_SEQ.NEXTVAL, :username, :name, :hash, :role, :active)', ['username' => 'admin', 'name' => 'Administrator', 'hash' => password_hash('admin', PASSWORD_DEFAULT), 'role' => 'admin', 'active' => 'Y']);
        }
    }
    private function sql(string $sql): string
    {
        $sql = str_replace('APP_USERS_SEQ.NEXTVAL', '(SELECT COALESCE(MAX(USER_ID), 0) + 1 FROM APP_USERS)', $sql);
        $sql = str_replace('VENDORS_SEQ.NEXTVAL', '(SELECT COALESCE(MAX(VENDOR_ID), 0) + 1 FROM VENDORS)', $sql);
        $sql = str_replace('GL_ACCOUNTS_SEQ.NEXTVAL', '(SELECT COALESCE(MAX(GL_ACCOUNT_ID), 0) + 1 FROM GL_ACCOUNTS)', $sql);
        return str_replace(['SYSTIMESTAMP', ' FOR UPDATE'], ['CURRENT_TIMESTAMP', ''], $sql);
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

function intelliFlowDatabase(): TestDatabase
{
    static $db = null;
    if ($db === null) { $db = new TestDatabase(); }
    return $db;
}
