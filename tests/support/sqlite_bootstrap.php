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
            $this->db->exec('CREATE TABLE INVOICE_UPLOADS (UPLOAD_ID INTEGER PRIMARY KEY, COMPANY_ID INTEGER, UPLOADED_BY INTEGER, ORIGINAL_FILENAME TEXT NOT NULL, STORED_FILENAME TEXT UNIQUE, MIME_TYPE TEXT NOT NULL, FILE_SIZE_BYTES INTEGER NOT NULL, FILE_SHA256 TEXT NOT NULL, STATUS TEXT NOT NULL DEFAULT \'UPLOADED\', TEXT_SOURCE TEXT, RAW_TEXT TEXT, OCR_CONFIDENCE REAL, READ_DURATION_MS INTEGER, EXTRACTION_JSON TEXT, ERROR_MESSAGE TEXT, SERVER_SOURCE TEXT, SERVER_TEXT TEXT, SERVER_CONFIDENCE REAL, SERVER_READ_MS INTEGER, SERVER_EXTRACTION_JSON TEXT, SERVER_ERROR TEXT, SERVER_REUSED_FROM INTEGER, PARENT_UPLOAD_ID INTEGER, PAGE_FROM INTEGER, PAGE_TO INTEGER, SERVER_READ_AT TEXT, READING_CHOICE TEXT NOT NULL DEFAULT \'browser\', REVIEW_JSON TEXT, REVIEW_SAVED_AT TEXT, REVIEW_SAVED_BY INTEGER, INVOICE_ID INTEGER, CREATED_AT TEXT DEFAULT CURRENT_TIMESTAMP, UPDATED_AT TEXT DEFAULT CURRENT_TIMESTAMP)');
            // Master data and invoices for Team 2's review step (sample rows: two active vendors and GL accounts, one inactive of each).
            $this->db->exec("CREATE TABLE VENDORS (VENDOR_ID INTEGER PRIMARY KEY, VENDOR_CODE TEXT UNIQUE NOT NULL, VENDOR_NAME TEXT NOT NULL, LEGAL_NAME TEXT, EMAIL_ADDRESS TEXT, PHONE_NUMBER TEXT, TAX_ID TEXT, PAYMENT_TERM_CODE TEXT NOT NULL DEFAULT 'NET30', CURRENCY_CODE TEXT NOT NULL DEFAULT 'USD', INTACCT_VENDOR_ID TEXT UNIQUE, COMMENTS TEXT, STATUS TEXT NOT NULL DEFAULT 'ACTIVE', CREATED_AT TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, UPDATED_AT TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)");
            $this->db->exec("CREATE TABLE GL_ACCOUNTS (GL_ACCOUNT_ID INTEGER PRIMARY KEY, ACCOUNT_NUMBER TEXT UNIQUE NOT NULL, ACCOUNT_NAME TEXT NOT NULL, ACCOUNT_TYPE TEXT NOT NULL, INTACCT_GL_ACCOUNT_ID TEXT UNIQUE, IS_ACTIVE TEXT NOT NULL DEFAULT 'Y', CREATED_AT TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, UPDATED_AT TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)");
            $this->db->exec('CREATE TABLE INVOICES (INVOICE_ID INTEGER PRIMARY KEY, VENDOR_ID INTEGER NOT NULL REFERENCES VENDORS (VENDOR_ID), VENDOR_LOCATION TEXT, INVOICE_NUMBER TEXT NOT NULL, INVOICE_DATE TEXT NOT NULL, DUE_DATE TEXT, CURRENCY_CODE TEXT NOT NULL, SUBTOTAL_AMOUNT NUMERIC NOT NULL, TAX_AMOUNT NUMERIC NOT NULL, TOTAL_AMOUNT NUMERIC NOT NULL, STATUS TEXT NOT NULL, SOURCE_FILENAME TEXT, AI_EXTRACTION_JSON TEXT, EXTRACTION_CONFIDENCE NUMERIC, REQUIRED_APPROVAL_LEVELS INTEGER, CURRENT_APPROVAL_LEVEL INTEGER NOT NULL DEFAULT 0, CREATED_BY INTEGER, CREATED_AT TEXT DEFAULT CURRENT_TIMESTAMP, UPDATED_AT TEXT DEFAULT CURRENT_TIMESTAMP, UNIQUE (VENDOR_ID, INVOICE_NUMBER))');
            $this->db->exec('CREATE TABLE INVOICE_ITEMS (INVOICE_ITEM_ID INTEGER PRIMARY KEY, INVOICE_ID INTEGER NOT NULL REFERENCES INVOICES (INVOICE_ID), LINE_NUMBER INTEGER NOT NULL, DESCRIPTION TEXT NOT NULL, QUANTITY NUMERIC NOT NULL, UNIT_PRICE NUMERIC NOT NULL, LINE_AMOUNT NUMERIC NOT NULL, GL_ACCOUNT_ID INTEGER REFERENCES GL_ACCOUNTS (GL_ACCOUNT_ID), TAX_CODE TEXT, PROJECT_CODE TEXT, UNIQUE (INVOICE_ID, LINE_NUMBER))');
            $this->db->exec('CREATE TABLE APPROVAL_LOGS (APPROVAL_LOG_ID INTEGER PRIMARY KEY, INVOICE_ID INTEGER NOT NULL REFERENCES INVOICES (INVOICE_ID), APPROVAL_LEVEL INTEGER NOT NULL, ACTION_TYPE TEXT NOT NULL, MODIFIED_BY TEXT NOT NULL, MODIFIED_BY_USER_ID INTEGER NOT NULL, MODIFIED_AT TEXT DEFAULT CURRENT_TIMESTAMP, COMMENTS TEXT)');
            $this->db->exec("INSERT INTO VENDORS (VENDOR_ID, VENDOR_CODE, VENDOR_NAME, TAX_ID, CURRENCY_CODE, STATUS) VALUES (1001, 'V-ACME', 'Acme Office Supplies Ltd', NULL, 'USD', 'ACTIVE'), (1002, 'V-SRV', 'Server Read Supplies Ltd', NULL, 'USD', 'ACTIVE'), (1003, 'V-OLD', 'Old Paper Co', NULL, 'USD', 'INACTIVE')");
            $this->db->exec("INSERT INTO GL_ACCOUNTS (GL_ACCOUNT_ID, ACCOUNT_NUMBER, ACCOUNT_NAME, ACCOUNT_TYPE, IS_ACTIVE) VALUES (2001, '6100', 'Office supplies', 'EXPENSE', 'Y'), (2002, '6200', 'Marketing and advertising', 'EXPENSE', 'Y'), (2003, '6900', 'Retired account', 'EXPENSE', 'N')");
            $this->db->exec('CREATE TABLE APP_USER_PERMISSIONS (USER_ID INTEGER NOT NULL, OBJECT_KEY TEXT NOT NULL, CAN_CREATE TEXT NOT NULL, CAN_READ TEXT NOT NULL, CAN_UPDATE TEXT NOT NULL, CAN_DELETE TEXT NOT NULL, PRIMARY KEY (USER_ID, OBJECT_KEY), FOREIGN KEY (USER_ID) REFERENCES APP_USERS(USER_ID) ON DELETE CASCADE)');
            $this->execute('INSERT INTO VENDORS (VENDOR_ID, VENDOR_CODE, VENDOR_NAME, LEGAL_NAME, PAYMENT_TERM_CODE, CURRENCY_CODE, INTACCT_VENDOR_ID, STATUS) VALUES (1, :code, :name, :legal, :term, :currency, :intacct, :status)', ['code' => 'VEND-001', 'name' => 'Seed Vendor 01', 'legal' => 'Seed Vendor 01 LLC', 'term' => 'NET30', 'currency' => 'USD', 'intacct' => 'INTACCT-VENDOR-001', 'status' => 'ACTIVE']);
            $this->execute('INSERT INTO GL_ACCOUNTS (GL_ACCOUNT_ID, ACCOUNT_NUMBER, ACCOUNT_NAME, ACCOUNT_TYPE, INTACCT_GL_ACCOUNT_ID, IS_ACTIVE) VALUES (1, :account_number, :name, :type, :intacct, :active)', ['account_number' => 'GL-0001', 'name' => 'Seed Expense Account 01', 'type' => 'EXPENSE', 'intacct' => 'INTACCT-GL-0001', 'active' => 'Y']);
            $this->execute('INSERT INTO APP_USERS (USER_ID, USERNAME, DISPLAY_NAME, PASSWORD_HASH, USER_ROLE, IS_ACTIVE) VALUES (APP_USERS_SEQ.NEXTVAL, :username, :name, :hash, :role, :active)', ['username' => 'admin', 'name' => 'Administrator', 'hash' => password_hash('admin', PASSWORD_DEFAULT), 'role' => 'admin', 'active' => 'Y']);
        }
    }
    private function sql(string $sql): string
    {
        $sql = str_replace('APP_USERS_SEQ.NEXTVAL', '(SELECT COALESCE(MAX(USER_ID), 0) + 1 FROM APP_USERS)', $sql);
        $sql = str_replace('INVOICE_UPLOADS_SEQ.NEXTVAL', '(SELECT COALESCE(MAX(UPLOAD_ID), 5999) + 1 FROM INVOICE_UPLOADS)', $sql);
        $sql = str_replace('INVOICES_SEQ.NEXTVAL', '(SELECT COALESCE(MAX(INVOICE_ID), 2999) + 1 FROM INVOICES)', $sql);
        $sql = str_replace('INVOICE_ITEMS_SEQ.NEXTVAL', '(SELECT COALESCE(MAX(INVOICE_ITEM_ID), 3999) + 1 FROM INVOICE_ITEMS)', $sql);
        $sql = str_replace('APPROVAL_LOGS_SEQ.NEXTVAL', '(SELECT COALESCE(MAX(APPROVAL_LOG_ID), 0) + 1 FROM APPROVAL_LOGS)', $sql);
        $sql = (string) preg_replace("/TO_DATE\\((:\\w+), 'YYYY-MM-DD'\\)/", '$1', $sql);
        $sql = (string) preg_replace_callback(
            "/JSON_VALUE\\(\\s*([\\w.]+)\\s*,\\s*'([^']+)'(?:\\s+RETURNING\\s+(?:VARCHAR2\\s*\\(\\s*\\d+\\s*\\)|NUMBER))?(?:\\s+NULL\\s+ON\\s+ERROR)?\\s*\\)/i",
            static fn (array $match): string => "json_extract({$match[1]}, '{$match[2]}')",
            $sql
        );
        // Team 2 uses a PL/SQL block for CLOB writes and Oracle row limiting.
        $sql = (string) preg_replace('/^\s*BEGIN\s+(.*);\s*END;\s*$/s', '$1', $sql);
        $sql = (string) preg_replace('/FETCH FIRST (\d+) ROWS ONLY/', 'LIMIT $1', $sql);
        $sql = (string) preg_replace('/OFFSET (\d+) ROWS FETCH NEXT (\d+) ROWS ONLY/i', 'LIMIT $2 OFFSET $1', $sql);
        $sql = (string) preg_replace("/TO_CHAR\\(([\\w.]+), 'YYYY-MM-DD HH24:MI:SS'\\)/", '$1', $sql);
        $sql = (string) preg_replace("/TO_CHAR\\((\\w+), 'YYYY-MM-DD'\\)/", '$1', $sql);
        $sql = (string) preg_replace('/TO_CHAR\\(([\\w.]+)\\)/', '$1', $sql);
        $sql = (string) preg_replace('/\s+FROM DUAL\b/i', '', $sql);
        $sql = str_replace('VENDORS_SEQ.NEXTVAL', '(SELECT COALESCE(MAX(VENDOR_ID), 0) + 1 FROM VENDORS)', $sql);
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
