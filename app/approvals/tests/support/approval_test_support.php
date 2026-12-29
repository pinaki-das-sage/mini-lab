<?php
/**
 * Purpose: Provides the SQLite stand-in database and helpers shared by the approval tests.
 *
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/services/ApprovalService.php';

ini_set('error_log', sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'intelliflow_approval_decisions_test.log');

/** Stands in for Sage Intacct: GL-1 and GL-2 are active, GL-3 is inactive, vendor V-1 is active. Set $down to simulate an outage. */
final class ApprovalTestMasterData implements ApprovalMasterData
{
    public bool $down = false;
    public array $glStatuses = ['GL-1' => 'ACTIVE', 'GL-2' => 'ACTIVE', 'GL-3' => 'INACTIVE'];
    public array $vendorStatuses = ['V-1' => 'ACTIVE'];
    public int $liveCalls = 0;

    public function glAccountStatuses(array $keys, bool $live): array
    {
        return $this->answer($this->glStatuses, $keys, $live);
    }

    public function vendorStatuses(array $keys, bool $live): array
    {
        return $this->answer($this->vendorStatuses, $keys, $live);
    }

    private function answer(array $statuses, array $keys, bool $live): array
    {
        if ($this->down) { throw new ApprovalMasterDataUnavailableException('Sage Intacct is currently unreachable.'); }
        $this->liveCalls += $live ? 1 : 0;
        $answer = [];
        foreach ($keys as $key) { $answer[$key] = $statuses[$key] ?? null; }
        return $answer;
    }
}

/** This test adapter is not an Oracle substitute: it strips FOR UPDATE and does not run Oracle check constraints. */
final class ApprovalTestDatabase
{
    public PDO $pdo;
    public ApprovalTestMasterData $masterData;
    private int $sequence = 5000;

    /** Seeds GL accounts 1 and 2 (active in Sage Intacct), 3 (inactive) and vendor 1 (active). */
    public function __construct()
    {
        $this->masterData = new ApprovalTestMasterData();
        $this->pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_CASE => PDO::CASE_UPPER]);
        foreach ([
            'CREATE TABLE APP_USERS (USER_ID INTEGER PRIMARY KEY, USERNAME TEXT NOT NULL, DISPLAY_NAME TEXT NOT NULL)',
            'CREATE TABLE GL_ACCOUNTS (GL_ACCOUNT_ID INTEGER PRIMARY KEY, INTACCT_GL_ACCOUNT_ID TEXT)',
            'CREATE TABLE VENDORS (VENDOR_ID INTEGER PRIMARY KEY, VENDOR_NAME TEXT NOT NULL, INTACCT_VENDOR_ID TEXT)',
            "CREATE TABLE INVOICES (INVOICE_ID INTEGER PRIMARY KEY, VENDOR_ID INTEGER NOT NULL, INVOICE_NUMBER TEXT NOT NULL, INVOICE_DATE TEXT NOT NULL, DUE_DATE TEXT,
                CURRENCY_CODE TEXT NOT NULL DEFAULT 'USD', STATUS TEXT NOT NULL, TOTAL_AMOUNT REAL NOT NULL, CREATED_BY INTEGER, REQUIRED_APPROVAL_LEVELS INTEGER,
                CURRENT_APPROVAL_LEVEL INTEGER NOT NULL DEFAULT 0, UPDATED_AT TEXT)",
            'CREATE TABLE INVOICE_ITEMS (INVOICE_ID INTEGER NOT NULL, LINE_NUMBER INTEGER NOT NULL, GL_ACCOUNT_ID INTEGER)',
            'CREATE TABLE APPROVAL_LOGS (APPROVAL_LOG_ID INTEGER PRIMARY KEY, INVOICE_ID INTEGER NOT NULL, APPROVAL_LEVEL INTEGER NOT NULL, ACTION_TYPE TEXT NOT NULL,
                MODIFIED_BY TEXT NOT NULL, MODIFIED_BY_USER_ID INTEGER, MODIFIED_AT TEXT, COMMENTS TEXT)',
            "CREATE TABLE INVOICE_UPLOADS (UPLOAD_ID INTEGER PRIMARY KEY, UPLOADED_BY INTEGER, ORIGINAL_FILENAME TEXT NOT NULL, STORED_FILENAME TEXT NOT NULL,
                MIME_TYPE TEXT NOT NULL, FILE_SIZE_BYTES INTEGER NOT NULL, STATUS TEXT NOT NULL, TEXT_SOURCE TEXT, OCR_CONFIDENCE REAL, RAW_TEXT TEXT,
                EXTRACTION_JSON TEXT, INVOICE_ID INTEGER, CREATED_AT TEXT)",
            "INSERT INTO GL_ACCOUNTS (GL_ACCOUNT_ID, INTACCT_GL_ACCOUNT_ID) VALUES (1, 'GL-1'), (2, 'GL-2'), (3, 'GL-3')",
            "INSERT INTO VENDORS (VENDOR_ID, VENDOR_NAME, INTACCT_VENDOR_ID) VALUES (1, 'Acme Supplies', 'V-1')",
        ] as $statement) {
            $this->pdo->exec($statement);
        }
    }

    private function sql(string $sql): string
    {
        $sql = str_replace(['SYSTIMESTAMP', ' FOR UPDATE'], ['CURRENT_TIMESTAMP', ''], $sql);
        $sql = preg_replace("/TO_CHAR\\(([A-Za-z_.]+), '[^']*'\\)/", '$1', $sql);
        if (str_contains($sql, 'APPROVAL_LOGS_SEQ.NEXTVAL')) { $sql = str_replace('APPROVAL_LOGS_SEQ.NEXTVAL', (string) ++$this->sequence, $sql); }
        return $sql;
    }

    public function execute(string $sql, array $params = []): int
    {
        $statement = $this->pdo->prepare($this->sql($sql));
        $statement->execute($params);
        return $statement->rowCount();
    }

    public function select(string $sql, array $params = []): array
    {
        $statement = $this->pdo->prepare($this->sql($sql));
        $statement->execute($params);
        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    public function selectOne(string $sql, array $params = []): ?array { return $this->select($sql, $params)[0] ?? null; }
    public function beginTransaction(): void { $this->pdo->beginTransaction(); }
    public function commit(): void { $this->pdo->commit(); }
    public function rollback(): void { $this->pdo->rollBack(); }

    public function addUser(array $user): void
    {
        $this->execute('INSERT INTO APP_USERS (USER_ID, USERNAME, DISPLAY_NAME) VALUES (:id, :username, :name)',
            ['id' => $user['id'], 'username' => $user['username'], 'name' => $user['display_name'] ?? ucfirst($user['username'])]);
    }

    /**
     * Adds an invoice as if $creator had submitted it: required levels follow a threshold of 1000 and a SUBMITTED row is logged.
     * An EXTRACTED invoice is not submitted yet, so it has no required levels and no log row.
     * A null creator makes a legacy invoice. Invoice numbers are INV-<id> and dates follow the id, so queues list ids in order.
     */
    public function addInvoice(int $id, float $total, ?array $creator, string $status = 'PENDING_APPROVAL', array $glAccounts = [1, 2]): void
    {
        $submitted = $status !== 'EXTRACTED';
        $this->execute(
            'INSERT INTO INVOICES (INVOICE_ID, VENDOR_ID, INVOICE_NUMBER, INVOICE_DATE, STATUS, TOTAL_AMOUNT, CREATED_BY, REQUIRED_APPROVAL_LEVELS, UPDATED_AT)
             VALUES (:id, 1, :number, :invoice_date, :status, :total, :created_by, :required, :updated_at)',
            ['id' => $id, 'number' => 'INV-' . $id, 'invoice_date' => sprintf('2026-%02d-%02d', intdiv($id, 28) + 1, $id % 28 + 1),
                'status' => $status, 'total' => $total, 'created_by' => $creator['id'] ?? null,
                'required' => $submitted ? ($total <= 1000 ? 1 : 2) : null, 'updated_at' => sprintf('2026-01-01 00:%02d', $id % 60)]
        );
        foreach ($glAccounts as $index => $glAccount) {
            $this->execute('INSERT INTO INVOICE_ITEMS (INVOICE_ID, LINE_NUMBER, GL_ACCOUNT_ID) VALUES (:id, :line, :gl)', ['id' => $id, 'line' => $index + 1, 'gl' => $glAccount]);
        }
        if ($creator !== null && $submitted) { $this->log($id, 1, 'SUBMITTED', $creator); }
    }

    public function addUpload(int $uploadId, ?int $invoiceId, string $status, string $filename, ?float $ocrConfidence = null, string $textSource = 'ocr'): void
    {
        $this->execute(
            "INSERT INTO INVOICE_UPLOADS (UPLOAD_ID, ORIGINAL_FILENAME, STORED_FILENAME, MIME_TYPE, FILE_SIZE_BYTES, STATUS, TEXT_SOURCE, OCR_CONFIDENCE, INVOICE_ID, CREATED_AT)
             VALUES (:id, :filename, :stored, 'application/pdf', 1024, :status, :source, :confidence, :invoice_id, '2026-01-02 09:30')",
            ['id' => $uploadId, 'filename' => $filename, 'stored' => 'stored-' . $uploadId . '.pdf', 'status' => $status,
                'source' => $textSource, 'confidence' => $ocrConfidence, 'invoice_id' => $invoiceId]
        );
    }

    /** Resubmits a rejected invoice the way the submit service does: back to level 0 with a new SUBMITTED row. */
    public function resubmit(int $invoiceId, array $creator): void
    {
        $this->execute("UPDATE INVOICES SET STATUS = 'PENDING_APPROVAL', CURRENT_APPROVAL_LEVEL = 0 WHERE INVOICE_ID = :id", ['id' => $invoiceId]);
        $this->log($invoiceId, 1, 'SUBMITTED', $creator);
    }

    public function log(int $invoiceId, int $level, string $action, array $user): void
    {
        $this->execute('INSERT INTO APPROVAL_LOGS (APPROVAL_LOG_ID, INVOICE_ID, APPROVAL_LEVEL, ACTION_TYPE, MODIFIED_BY, MODIFIED_BY_USER_ID) VALUES (:id, :invoice, :level, :action, :by, :user_id)',
            ['id' => ++$this->sequence, 'invoice' => $invoiceId, 'level' => $level, 'action' => $action, 'by' => $user['username'], 'user_id' => $user['id']]);
    }

    public function status(int $invoiceId): string
    {
        return $this->selectOne('SELECT STATUS FROM INVOICES WHERE INVOICE_ID = :id', ['id' => $invoiceId])['STATUS'];
    }

    public function level(int $invoiceId): int
    {
        return (int) $this->selectOne('SELECT CURRENT_APPROVAL_LEVEL FROM INVOICES WHERE INVOICE_ID = :id', ['id' => $invoiceId])['CURRENT_APPROVAL_LEVEL'];
    }

    public function logCount(int $invoiceId): int
    {
        return (int) $this->selectOne('SELECT COUNT(*) AS TOTAL FROM APPROVAL_LOGS WHERE INVOICE_ID = :id', ['id' => $invoiceId])['TOTAL'];
    }
}

$approvalChecks = 0;
function checkApproval(bool $value, string $message): void
{
    global $approvalChecks;
    if (!$value) { throw new RuntimeException($message); }
    $approvalChecks++;
}

/** Runs an operation that must fail with the given exception class and leave the invoice unchanged. */
function expectApprovalFailure(string $class, callable $operation, ApprovalTestDatabase $db, int $invoiceId, string $message): void
{
    $before = [$db->status($invoiceId), $db->level($invoiceId), $db->logCount($invoiceId)];
    try { $operation(); } catch (ApprovalException $error) {
        checkApproval($error instanceof $class, $message . ' (got ' . get_class($error) . ': ' . $error->getMessage() . ')');
        checkApproval([$db->status($invoiceId), $db->level($invoiceId), $db->logCount($invoiceId)] === $before, $message . ' (invoice was changed)');
        return;
    }
    throw new RuntimeException($message . ' (no error raised)');
}

/** An active user with Approvals: Read and Update plus the given approval level flags. */
function approvalUser(int $id, string $username, array $levels, string $role = 'non-admin'): array
{
    $permissions = ['approvals' => ['read' => true, 'update' => true]];
    foreach ($levels as $level) { $permissions['approval_level_' . $level] = ['update' => true]; }
    return ['id' => $id, 'username' => $username, 'active' => true, 'role' => $role, 'permissions' => $permissions];
}
