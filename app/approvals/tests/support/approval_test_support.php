<?php
/**
 * Purpose: Provides the SQLite stand-in database and helpers shared by the approval tests.
 *
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/services/ApprovalService.php';

/** This test adapter is not an Oracle substitute; it exercises service behaviour only. */
final class ApprovalTestDatabase
{
    public PDO $pdo;
    private int $sequence = 5000;

    /** Seeds GL accounts 1 and 2 (active), 3 (inactive) and vendor 1. */
    public function __construct()
    {
        $this->pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_CASE => PDO::CASE_UPPER]);
        $this->pdo->exec('CREATE TABLE GL_ACCOUNTS (GL_ACCOUNT_ID INTEGER PRIMARY KEY, IS_ACTIVE TEXT NOT NULL)');
        $this->pdo->exec('CREATE TABLE VENDORS (VENDOR_ID INTEGER PRIMARY KEY, VENDOR_NAME TEXT NOT NULL)');
        $this->pdo->exec("CREATE TABLE INVOICES (INVOICE_ID INTEGER PRIMARY KEY, VENDOR_ID INTEGER NOT NULL, INVOICE_NUMBER TEXT NOT NULL, INVOICE_DATE TEXT NOT NULL, DUE_DATE TEXT, CURRENCY_CODE TEXT NOT NULL DEFAULT 'USD', STATUS TEXT NOT NULL, TOTAL_AMOUNT REAL NOT NULL, UPDATED_AT TEXT)");
        $this->pdo->exec('CREATE TABLE INVOICE_ITEMS (INVOICE_ID INTEGER NOT NULL, LINE_NUMBER INTEGER NOT NULL, GL_ACCOUNT_ID INTEGER)');
        $this->pdo->exec('CREATE TABLE APPROVAL_LOGS (APPROVAL_LOG_ID INTEGER PRIMARY KEY, INVOICE_ID INTEGER NOT NULL, APPROVAL_LEVEL INTEGER NOT NULL, ACTION_TYPE TEXT NOT NULL, ACTED_BY TEXT NOT NULL, COMMENTS TEXT)');
        $this->pdo->exec("INSERT INTO GL_ACCOUNTS (GL_ACCOUNT_ID, IS_ACTIVE) VALUES (1, 'Y'), (2, 'Y'), (3, 'N')");
        $this->pdo->exec("INSERT INTO VENDORS (VENDOR_ID, VENDOR_NAME) VALUES (1, 'Acme Supplies')");
    }

    private function sql(string $sql): string
    {
        $sql = str_replace(['SYSTIMESTAMP', ' FOR UPDATE', ' FROM DUAL'], ['CURRENT_TIMESTAMP', '', ''], $sql);
        $sql = preg_replace("/TO_CHAR\\(([A-Za-z_.]+), 'YYYY-MM-DD'\\)/", '$1', $sql);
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

    /** Invoice numbers are INV-<id> and invoice dates follow the id, so queue order matches id order. */
    public function addInvoice(int $id, float $total, string $status = 'PENDING_APPROVAL', ?string $submittedBy = 'creator', array $glAccounts = [1, 2]): void
    {
        $this->execute(
            'INSERT INTO INVOICES (INVOICE_ID, VENDOR_ID, INVOICE_NUMBER, INVOICE_DATE, DUE_DATE, STATUS, TOTAL_AMOUNT) VALUES (:id, 1, :number, :invoice_date, NULL, :status, :total)',
            ['id' => $id, 'number' => 'INV-' . $id, 'invoice_date' => sprintf('2026-%02d-%02d', intdiv($id, 28) + 1, $id % 28 + 1), 'status' => $status, 'total' => $total]
        );
        foreach ($glAccounts as $index => $glAccount) {
            $this->execute('INSERT INTO INVOICE_ITEMS (INVOICE_ID, LINE_NUMBER, GL_ACCOUNT_ID) VALUES (:id, :line, :gl)', ['id' => $id, 'line' => $index + 1, 'gl' => $glAccount]);
        }
        if ($submittedBy !== null) { $this->log($id, 1, 'SUBMITTED', $submittedBy); }
    }

    public function log(int $invoiceId, int $level, string $action, string $actedBy): void
    {
        $this->execute('INSERT INTO APPROVAL_LOGS (APPROVAL_LOG_ID, INVOICE_ID, APPROVAL_LEVEL, ACTION_TYPE, ACTED_BY) VALUES (:id, :invoice, :level, :action, :by)',
            ['id' => ++$this->sequence, 'invoice' => $invoiceId, 'level' => $level, 'action' => $action, 'by' => $actedBy]);
    }

    public function status(int $invoiceId): string
    {
        return $this->selectOne('SELECT STATUS FROM INVOICES WHERE INVOICE_ID = :id', ['id' => $invoiceId])['STATUS'];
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
    $status = $db->status($invoiceId);
    $logs = $db->logCount($invoiceId);
    try { $operation(); } catch (ApprovalException $error) {
        checkApproval($error instanceof $class, $message . ' (got ' . get_class($error) . ': ' . $error->getMessage() . ')');
        checkApproval($db->status($invoiceId) === $status && $db->logCount($invoiceId) === $logs, $message . ' (invoice was changed)');
        return;
    }
    throw new RuntimeException($message . ' (no error raised)');
}

function approvalUser(string $username, array $levels, string $role = 'non-admin'): array
{
    $permissions = ['approvals' => ['read' => true, 'update' => true]];
    foreach ($levels as $level) { $permissions['approval_level_' . $level] = ['update' => true]; }
    return ['id' => crc32($username), 'username' => $username, 'active' => true, 'role' => $role, 'permissions' => $permissions];
}
