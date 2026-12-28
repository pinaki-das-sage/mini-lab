<?php
declare(strict_types=1);

// SQLite stand-in for Team 4 tests. Production uses the shared OCI8 wrapper.
require_once __DIR__ . '/../../common/config/environment.php';

final class ApFixture
{
    private PDO $pdo;
    public int $queries = 0;

    public function __construct(bool $modifiedApprovalColumns = false)
    {
        $this->pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->pdo->sqliteCreateFunction('TO_CHAR', static fn(?string $value, string $format): ?string =>
            $value === null ? null : substr($value, 0, $format === 'YYYY-MM-DD' ? 10 : 19));
        $this->pdo->sqliteCreateFunction('TO_CHAR', static fn($value, string $format, string $nls): ?string =>
            $value === null ? null : number_format((float) $value, 2, '.', ''), 3);
        $this->pdo->sqliteCreateFunction('REGEXP_LIKE', static fn(?string $value, string $pattern, string $flags): int =>
            $value === null ? 0 : (int) preg_match('/' . $pattern . '/D' . ($flags === 'i' ? 'i' : ''), $value), 3);
        $this->pdo->sqliteCreateFunction('TRUNC', static function (string $value, string $bucket): string {
            $date = new DateTimeImmutable($value);
            return match ($bucket) {
                'IW' => $date->modify('monday this week')->format('Y-m-d'),
                'MM' => $date->format('Y-m-01'),
                'DD' => $date->format('Y-m-d'),
            };
        });
        $this->pdo->sqliteCreateAggregate('MEDIAN', static function (?array $values, int $row, float $value): array {
            $values[] = $value;
            return $values;
        }, static function (?array $values): ?float {
            if (!$values) { return null; }
            sort($values);
            $middle = intdiv(count($values), 2);
            return count($values) % 2 ? $values[$middle] : ($values[$middle - 1] + $values[$middle]) / 2;
        }, 1);
        $this->pdo->exec(<<<'SQL'
CREATE TABLE VENDORS (VENDOR_ID INTEGER PRIMARY KEY, VENDOR_NAME TEXT, VENDOR_CODE TEXT, INTACCT_VENDOR_ID TEXT);
CREATE TABLE GL_ACCOUNTS (GL_ACCOUNT_ID INTEGER PRIMARY KEY, ACCOUNT_NUMBER TEXT, ACCOUNT_NAME TEXT);
CREATE TABLE INVOICES (
    INVOICE_ID INTEGER PRIMARY KEY, VENDOR_ID INTEGER, INVOICE_NUMBER TEXT, EXTERNAL_REFERENCE TEXT,
    SOURCE_FILENAME TEXT, INVOICE_DATE TEXT, DUE_DATE TEXT, CURRENCY_CODE TEXT, STATUS TEXT,
    SUBTOTAL_AMOUNT NUMERIC, TAX_AMOUNT NUMERIC, TOTAL_AMOUNT NUMERIC, INTACCT_BILL_ID TEXT, EXPORTED_AT TEXT
);
CREATE TABLE INVOICE_ITEMS (
    INVOICE_ID INTEGER, LINE_NUMBER INTEGER, DESCRIPTION TEXT, QUANTITY NUMERIC,
    UNIT_PRICE NUMERIC, LINE_AMOUNT NUMERIC, GL_ACCOUNT_ID INTEGER
);
CREATE TABLE APPROVAL_LOGS (
    APPROVAL_LOG_ID INTEGER, INVOICE_ID INTEGER, ACTION_TYPE TEXT, APPROVAL_LEVEL INTEGER, ACTED_BY TEXT, COMMENTS TEXT, ACTED_AT TEXT
);
CREATE TABLE APP_USERS (USER_ID INTEGER PRIMARY KEY, USERNAME TEXT, DISPLAY_NAME TEXT, PASSWORD_HASH TEXT, USER_ROLE TEXT, IS_ACTIVE TEXT);
CREATE TABLE APP_USER_PERMISSIONS (USER_ID INTEGER, OBJECT_KEY TEXT, CAN_CREATE TEXT, CAN_READ TEXT, CAN_UPDATE TEXT, CAN_DELETE TEXT);
INSERT INTO VENDORS VALUES (1, 'Apex Office', 'APEX', 'V-1'), (2, 'Birch Services', 'BIRCH', NULL);
INSERT INTO GL_ACCOUNTS VALUES (1, '6100', 'Office supplies'), (2, '6200', 'Professional fees');
INSERT INTO INVOICES VALUES
    (1, 1, 'INV-001', 'ref-arc', 'bill.pdf', '2025-05-04 15:00:00', '2025-05-30', 'USD', 'APPROVED', 100, 10, 110, NULL, NULL),
    (2, 2, '=FORMULA', NULL, NULL, '2025-05-05', NULL, 'USD', 'PENDING_APPROVAL', 45, 0, 45, NULL, NULL),
    (3, 1, 'INV-003', NULL, NULL, '2025-05-06', NULL, 'EUR', 'EXPORTED', 800, 0, 800, 'B-3', '2025-05-08 12:22:00'),
    (4, 2, 'INV-004', NULL, NULL, '2025-04-28', NULL, 'USD', 'REJECTED', 35, 0, 35, NULL, NULL),
    (5, 1, 'INV-005', NULL, NULL, '2025-04-25', NULL, 'USD', 'EXPORT_FAILED', 16, 0, 16, NULL, NULL);
INSERT INTO INVOICE_ITEMS VALUES
    (1, 1, 'Paper', 1, 20, 20, 1), (1, 2, 'Pens', 2, 10, 20, 1), (1, 3, 'Consulting', 1, 60, 60, 2),
    (2, 1, 'Pending allocation', 1, 45, 45, NULL), (3, 1, 'Invoice in EUR', 1, 800, 800, 1);
INSERT INTO APPROVAL_LOGS VALUES (1, 1, 'APPROVED', 1, 'Reviewer', 'Reviewed', '2025-05-05 12:00:00'),
    (2, 1, 'SUBMITTED', 1, 'Preparer', NULL, '2025-05-04 12:00:00'),
    (3, 2, 'SUBMITTED', 1, 'Preparer', NULL, '2025-05-05 12:00:00');
WITH RECURSIVE n(id) AS (SELECT 6 UNION ALL SELECT id + 1 FROM n WHERE id < 22)
INSERT INTO INVOICES
SELECT id, 2, printf('INV-%03d', id), NULL, NULL, '2025-03-01', NULL, 'USD', 'DRAFT', 0, 0, 0, NULL, NULL FROM n;
SQL);
        $this->pdo->exec("ALTER TABLE VENDORS ADD PAYMENT_TERM_CODE TEXT DEFAULT 'NET30';
            ALTER TABLE GL_ACCOUNTS ADD INTACCT_GL_ACCOUNT_ID TEXT;
            UPDATE GL_ACCOUNTS SET INTACCT_GL_ACCOUNT_ID = ACCOUNT_NUMBER;
            ALTER TABLE INVOICE_ITEMS ADD PROJECT_CODE TEXT;
            ALTER TABLE INVOICE_ITEMS ADD TAX_CODE TEXT;");
        if ($modifiedApprovalColumns) {
            $this->pdo->exec('ALTER TABLE APPROVAL_LOGS RENAME COLUMN ACTED_AT TO MODIFIED_AT');
            $this->pdo->exec('ALTER TABLE APPROVAL_LOGS RENAME COLUMN ACTED_BY TO MODIFIED_BY');
        }
        $password = password_hash('dashboard-test', PASSWORD_DEFAULT);
        $this->pdo->prepare("INSERT INTO APP_USERS VALUES
            (1, 'admin', 'Administrator', :password, 'admin', 'Y'),
            (2, 'blocked', 'Unprivileged', :password, 'user', 'Y')")->execute(['password' => $password]);
    }

    public function execute(string $sql, array $params = []): void
    {
        $this->pdo->prepare($sql)->execute($params);
    }

    public function select(string $sql, array $params = []): array
    {
        $this->queries++;
        if (str_contains($sql, 'FROM USER_TAB_COLUMNS')) {
            return $this->pdo->query("SELECT name AS COLUMN_NAME FROM pragma_table_info('APPROVAL_LOGS')")
                ->fetchAll(PDO::FETCH_ASSOC);
        }
        $sql = str_replace([
            "TO_DATE(:date_from, 'YYYY-MM-DD')",
            "TO_DATE(:date_to, 'YYYY-MM-DD') + 1",
            "SYSTIMESTAMP - INTERVAL '2' DAY",
            'CAST(APPROVED_AT AS DATE) - CAST(SUBMITTED_AT AS DATE)',
            'OFFSET :row_offset ROWS FETCH NEXT 15 ROWS ONLY',
            'FETCH FIRST 1 ROW ONLY', 'FETCH FIRST 12 ROWS ONLY', 'FETCH FIRST 50001 ROWS ONLY',
        ], [':date_from', "DATE(:date_to, '+1 day')", "DATETIME('now', '-2 days')",
            'JULIANDAY(APPROVED_AT) - JULIANDAY(SUBMITTED_AT)', 'LIMIT 15 OFFSET CAST(:row_offset AS INTEGER)',
            'LIMIT 1', 'LIMIT 12', 'LIMIT 50001'], $sql);
        $statement = $this->pdo->prepare($sql);
        $statement->execute($params);
        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    public function selectOne(string $sql, array $params = []): ?array
    {
        return $this->select($sql, $params)[0] ?? null;
    }
}

function intelliFlowDatabase(): ApFixture
{
    static $db;
    return $db ??= new ApFixture(getenv('INTELLIFLOW_TEST_MODIFIED_APPROVAL_COLUMNS') === '1');
}
