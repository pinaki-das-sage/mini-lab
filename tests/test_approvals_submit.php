<?php
/**
 * Purpose: Exercises approval submit and resubmit, GL validation and coding, owner-only listing and log identity with an isolated SQLite adapter.
 *
 * @author    Pinaki Das <pinaki.das@sage.com>
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/approvals/ApprovalAccess.php';
require_once dirname(__DIR__) . '/app/approvals/services/ApprovalSubmitService.php';
require_once dirname(__DIR__) . '/app/approvals/services/ApprovalInvoiceReader.php';
require_once dirname(__DIR__) . '/app/approvals/services/GlCodingService.php';

ini_set('error_log', sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'intelliflow_approvals_test.log');

function approvalsCheck(bool $value, string $message): void
{
    if (!$value) { throw new RuntimeException($message); }
}

/** Not an Oracle substitute: SQLite strips FOR UPDATE and does not run Oracle check constraints. */
final class ApprovalTestDatabase
{
    public bool $failLogInsert = false;
    private PDO $db;
    private int $sequence = 0;

    public function __construct()
    {
        $this->db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_CASE => PDO::CASE_UPPER]);
        foreach ([
            'CREATE TABLE APP_USERS (USER_ID INTEGER PRIMARY KEY, USERNAME TEXT NOT NULL, DISPLAY_NAME TEXT NOT NULL, USER_ROLE TEXT NOT NULL, IS_ACTIVE TEXT NOT NULL)',
            'CREATE TABLE VENDORS (VENDOR_ID INTEGER PRIMARY KEY, VENDOR_NAME TEXT NOT NULL)',
            'CREATE TABLE GL_ACCOUNTS (GL_ACCOUNT_ID INTEGER PRIMARY KEY, ACCOUNT_NUMBER TEXT NOT NULL, ACCOUNT_NAME TEXT NOT NULL, IS_ACTIVE TEXT NOT NULL)',
            'CREATE TABLE INVOICES (INVOICE_ID INTEGER PRIMARY KEY, VENDOR_ID INTEGER NOT NULL, INVOICE_NUMBER TEXT NOT NULL, INVOICE_DATE TEXT, DUE_DATE TEXT, CURRENCY_CODE TEXT, '
                . 'SUBTOTAL_AMOUNT REAL, TAX_AMOUNT REAL, TOTAL_AMOUNT REAL NOT NULL, STATUS TEXT NOT NULL, CREATED_BY INTEGER, REQUIRED_APPROVAL_LEVELS INTEGER, '
                . 'CURRENT_APPROVAL_LEVEL INTEGER NOT NULL DEFAULT 0, CREATED_AT TEXT, UPDATED_AT TEXT)',
            'CREATE TABLE INVOICE_ITEMS (INVOICE_ITEM_ID INTEGER PRIMARY KEY, INVOICE_ID INTEGER NOT NULL, LINE_NUMBER INTEGER NOT NULL, DESCRIPTION TEXT NOT NULL, LINE_AMOUNT REAL, GL_ACCOUNT_ID INTEGER, UPDATED_AT TEXT)',
            'CREATE TABLE APPROVAL_LOGS (APPROVAL_LOG_ID INTEGER PRIMARY KEY, INVOICE_ID INTEGER NOT NULL, APPROVAL_LEVEL INTEGER NOT NULL, ACTION_TYPE TEXT NOT NULL, '
                . 'MODIFIED_BY TEXT NOT NULL, MODIFIED_BY_USER_ID INTEGER, MODIFIED_AT TEXT, COMMENTS TEXT)',
        ] as $statement) {
            $this->db->exec($statement);
        }
    }

    private function sql(string $sql): string
    {
        $sql = str_replace(['SYSTIMESTAMP', ' FOR UPDATE'], ['CURRENT_TIMESTAMP', ''], $sql);
        return str_contains($sql, 'APPROVAL_LOGS_SEQ.NEXTVAL') ? str_replace('APPROVAL_LOGS_SEQ.NEXTVAL', (string) ++$this->sequence, $sql) : $sql;
    }

    public function execute(string $sql, array $params = []): int
    {
        if ($this->failLogInsert && str_contains($sql, 'INSERT INTO APPROVAL_LOGS')) {
            throw new RuntimeException('Simulated log insert failure.');
        }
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

function approvalUser(int $id, string $username, string $role = 'non-admin', array $permissions = []): array
{
    return ['id' => $id, 'username' => $username, 'display_name' => ucfirst($username), 'role' => $role, 'active' => true, 'permissions' => $permissions];
}

function approvalFixture(): array
{
    $writer = ['invoices' => ['create' => true, 'read' => true, 'update' => true, 'delete' => false]];
    return [
        'alice' => approvalUser(1, 'alice', 'non-admin', $writer),
        'bob' => approvalUser(2, 'bob', 'non-admin', $writer),
        'approver' => approvalUser(3, 'approver', 'non-admin', ['invoices' => ['read' => true], 'approval_level_1' => ['update' => true]]),
        'admin' => approvalUser(4, 'admin', 'admin'),
        'reader' => approvalUser(5, 'reader', 'non-admin', ['invoices' => ['read' => true]]),
    ];
}

function approvalDb(): ApprovalTestDatabase
{
    $db = new ApprovalTestDatabase();
    foreach (approvalFixture() as $user) {
        $db->execute('INSERT INTO APP_USERS (USER_ID, USERNAME, DISPLAY_NAME, USER_ROLE, IS_ACTIVE) VALUES (:id, :username, :name, :role, :active)',
            ['id' => $user['id'], 'username' => $user['username'], 'name' => $user['display_name'], 'role' => $user['role'], 'active' => 'Y']);
    }
    $db->execute("INSERT INTO VENDORS (VENDOR_ID, VENDOR_NAME) VALUES (1, 'Acme')");
    $db->execute("INSERT INTO GL_ACCOUNTS (GL_ACCOUNT_ID, ACCOUNT_NUMBER, ACCOUNT_NAME, IS_ACTIVE) VALUES (1, '6000', 'Office', 'Y'), (2, '6100', 'Travel', 'Y'), (3, '6200', 'Old', 'N')");
    return $db;
}

function seedInvoice(ApprovalTestDatabase $db, int $id, string $status, float $total, ?int $owner, int $current = 0, ?int $required = null, string $created = '2026-01-01 00:00:00'): void
{
    $db->execute('INSERT INTO INVOICES (INVOICE_ID, VENDOR_ID, INVOICE_NUMBER, INVOICE_DATE, DUE_DATE, CURRENCY_CODE, SUBTOTAL_AMOUNT, TAX_AMOUNT, TOTAL_AMOUNT, STATUS, CREATED_BY, REQUIRED_APPROVAL_LEVELS, CURRENT_APPROVAL_LEVEL, CREATED_AT, UPDATED_AT) '
        . "VALUES (:id, 1, :number, '2026-01-01', '2026-02-01', 'USD', :total, 0, :total, :status, :owner, :required, :current, :created, :created)",
        ['id' => $id, 'number' => 'INV-' . $id, 'total' => $total, 'status' => $status, 'owner' => $owner, 'required' => $required, 'current' => $current, 'created' => $created]);
}

function seedLine(ApprovalTestDatabase $db, int $itemId, int $invoiceId, int $lineNumber, ?int $glAccountId): void
{
    $db->execute('INSERT INTO INVOICE_ITEMS (INVOICE_ITEM_ID, INVOICE_ID, LINE_NUMBER, DESCRIPTION, LINE_AMOUNT, GL_ACCOUNT_ID) VALUES (:item, :invoice, :line, :description, 10, :gl)',
        ['item' => $itemId, 'invoice' => $invoiceId, 'line' => $lineNumber, 'description' => 'Line ' . $lineNumber, 'gl' => $glAccountId]);
}

function seedLog(ApprovalTestDatabase $db, int $invoiceId, string $action, int $level, string $by, ?int $byId, ?string $comments = null): void
{
    $db->execute('INSERT INTO APPROVAL_LOGS (APPROVAL_LOG_ID, INVOICE_ID, APPROVAL_LEVEL, ACTION_TYPE, MODIFIED_BY, MODIFIED_BY_USER_ID, MODIFIED_AT, COMMENTS) '
        . 'VALUES (APPROVAL_LOGS_SEQ.NEXTVAL, :invoice, :level, :action, :by, :by_id, SYSTIMESTAMP, :comments)',
        ['invoice' => $invoiceId, 'level' => $level, 'action' => $action, 'by' => $by, 'by_id' => $byId, 'comments' => $comments]);
}

function invoiceRow(ApprovalTestDatabase $db, int $id): array
{
    return $db->selectOne('SELECT STATUS, CURRENT_APPROVAL_LEVEL, REQUIRED_APPROVAL_LEVELS FROM INVOICES WHERE INVOICE_ID = :id', ['id' => $id]);
}

function logCount(ApprovalTestDatabase $db, int $invoiceId): int
{
    return (int) $db->selectOne('SELECT COUNT(*) AS N FROM APPROVAL_LOGS WHERE INVOICE_ID = :id', ['id' => $invoiceId])['N'];
}

function lineGl(ApprovalTestDatabase $db, int $itemId): ?int
{
    $value = $db->selectOne('SELECT GL_ACCOUNT_ID FROM INVOICE_ITEMS WHERE INVOICE_ITEM_ID = :id', ['id' => $itemId])['GL_ACCOUNT_ID'];
    return $value === null ? null : (int) $value;
}

$users = approvalFixture();

// Submit sets required levels from the threshold, with a single SUBMITTED row at level 1.
$db = approvalDb();
$service = new ApprovalSubmitService($db, '500');
foreach ([[1, 129.0, 1], [2, 500.0, 1], [3, 500.01, 2], [4, 1161.0, 2]] as [$id, $total, $expected]) {
    seedInvoice($db, $id, 'EXTRACTED', $total, 1);
    $result = $service->submit($users['alice'], $id);
    approvalsCheck($result['ok'] === true && $result['required_levels'] === $expected, 'Submit of ' . $total . ' should require ' . $expected . ' level(s).');
    $row = invoiceRow($db, $id);
    approvalsCheck($row['STATUS'] === 'PENDING_APPROVAL' && (int) $row['CURRENT_APPROVAL_LEVEL'] === 0 && (int) $row['REQUIRED_APPROVAL_LEVELS'] === $expected, 'Submitted invoice state is wrong for ' . $total . '.');
    approvalsCheck(logCount($db, $id) === 1, 'Submit must write exactly one log row.');
}
$log = $db->selectOne("SELECT * FROM APPROVAL_LOGS WHERE INVOICE_ID = 1");
approvalsCheck($log['ACTION_TYPE'] === 'SUBMITTED' && (int) $log['APPROVAL_LEVEL'] === 1 && $log['COMMENTS'] === null, 'SUBMITTED row must be level 1 without comments.');

// The log actor comes from the session user, never from request input.
$_POST = ['username' => 'mallory', 'user_id' => '99', 'MODIFIED_BY' => 'mallory'];
approvalsCheck($log['MODIFIED_BY'] === 'alice' && (int) $log['MODIFIED_BY_USER_ID'] === 1, 'Log actor must be the session user.');
seedInvoice($db, 5, 'EXTRACTED', 100.0, 2);
$service->submit($users['bob'], 5);
$log = $db->selectOne('SELECT MODIFIED_BY, MODIFIED_BY_USER_ID FROM APPROVAL_LOGS WHERE INVOICE_ID = 5');
approvalsCheck($log['MODIFIED_BY'] === 'bob' && (int) $log['MODIFIED_BY_USER_ID'] === 2, 'Log actor ignored the session user.');
$_POST = [];

// Double submit and every refusal change nothing and write no log row.
$result = $service->submit($users['alice'], 1);
approvalsCheck(!$result['ok'] && $result['code'] === 'stale' && logCount($db, 1) === 1, 'A double submit must be refused as stale.');
seedInvoice($db, 10, 'EXTRACTED', 100.0, null);
$result = $service->submit($users['alice'], 10);
approvalsCheck($result['ok'] && invoiceRow($db, 10)['STATUS'] === 'PENDING_APPROVAL' && logCount($db, 10) === 1, 'A bill without an uploader must be submittable.');
seedInvoice($db, 16, 'EXTRACTED', 100.0, 1);
$result = $service->submit($users['bob'], 16);
$log = $db->selectOne('SELECT MODIFIED_BY, MODIFIED_BY_USER_ID FROM APPROVAL_LOGS WHERE INVOICE_ID = 16');
approvalsCheck($result['ok'] && $log['MODIFIED_BY'] === 'bob' && (int) $log['MODIFIED_BY_USER_ID'] === 2, 'A user who did not upload the bill must be able to submit it, logged as themselves.');
seedInvoice($db, 17, 'EXTRACTED', 100.0, 1);
approvalsCheck($service->submit($users['admin'], 17)['ok'], 'An admin must be able to submit any bill.');
seedInvoice($db, 11, 'EXTRACTED', 100.0, 1);
$result = $service->submit($users['reader'], 11);
approvalsCheck($result['code'] === 'forbidden' && invoiceRow($db, 11)['STATUS'] === 'EXTRACTED' && logCount($db, 11) === 0, 'A user without invoices update must be refused.');
seedInvoice($db, 12, 'REJECTED', 100.0, 1);
$result = $service->submit($users['alice'], 12);
approvalsCheck($result['code'] === 'stale', 'Submit of a REJECTED invoice must be refused (use resubmit).');
$result = $service->resubmit($users['alice'], 11);
approvalsCheck($result['code'] === 'stale' && invoiceRow($db, 11)['STATUS'] === 'EXTRACTED', 'Resubmit of an EXTRACTED invoice must be refused.');
seedInvoice($db, 13, 'APPROVED', 100.0, 1, 1, 1);
approvalsCheck($service->submit($users['alice'], 13)['code'] === 'stale' && $service->resubmit($users['alice'], 13)['code'] === 'stale', 'An APPROVED invoice must be final.');
approvalsCheck($service->submit($users['alice'], 999)['code'] === 'not_found', 'A missing invoice must be refused.');
seedInvoice($db, 14, 'EXTRACTED', 100.0, 1, 1);
approvalsCheck($service->submit($users['alice'], 14)['code'] === 'stale', 'A non-zero current level must be refused as stale.');

// Resubmit recomputes the required levels and starts a new submission.
seedInvoice($db, 20, 'REJECTED', 400.0, 1, 0, 2);
seedLog($db, 20, 'SUBMITTED', 1, 'alice', 1);
seedLog($db, 20, 'REJECTED', 2, 'approver', 3, 'wrong GL');
$result = $service->resubmit($users['alice'], 20);
$row = invoiceRow($db, 20);
approvalsCheck($result['ok'] && $row['STATUS'] === 'PENDING_APPROVAL' && (int) $row['REQUIRED_APPROVAL_LEVELS'] === 1 && (int) $row['CURRENT_APPROVAL_LEVEL'] === 0, 'Resubmit must recompute required levels.');
approvalsCheck(logCount($db, 20) === 3, 'Resubmit must add exactly one log row.');
seedInvoice($db, 21, 'REJECTED', 900.0, 1, 0, 1);
approvalsCheck($service->resubmit($users['alice'], 21)['required_levels'] === 2, 'Resubmit must raise required levels when the total exceeds the threshold.');
seedInvoice($db, 22, 'REJECTED', 100.0, 1, 0, 2);
approvalsCheck($service->resubmit($users['bob'], 22)['ok'], 'A user who did not upload the bill must be able to resubmit it.');

// A failure while logging rolls the invoice change back.
seedInvoice($db, 30, 'EXTRACTED', 100.0, 1);
$db->failLogInsert = true;
$result = $service->submit($users['alice'], 30);
$db->failLogInsert = false;
approvalsCheck(!$result['ok'] && $result['code'] === 'error' && invoiceRow($db, 30)['STATUS'] === 'EXTRACTED' && logCount($db, 30) === 0, 'A log failure must roll back the status change.');
approvalsCheck($service->submit($users['alice'], 30)['ok'], 'Submit must work after a rolled-back failure.');

// The threshold must be present and numeric.
foreach (['', '   ', 'abc', '-5', '5e2', '1,000'] as $bad) {
    try {
        (new ApprovalSubmitService($db, $bad))->submit($users['alice'], 11);
        throw new RuntimeException('Threshold "' . $bad . '" should have been rejected.');
    } catch (ApprovalConfigurationException $expected) {
    }
}
approvalsCheck(invoiceRow($db, 11)['STATUS'] === 'EXTRACTED', 'A bad threshold must not change the invoice.');
approvalsCheck((new ApprovalSubmitService($db, ' 500.50 '))->threshold() === '500.50', 'A decimal threshold must be accepted.');
approvalsCheck((new ApprovalSubmitService($db))->threshold() === '500', 'Threshold must be read from app/common/config/approvals.php.');

// GL validator: every case.
$db = approvalDb();
seedInvoice($db, 1, 'EXTRACTED', 100.0, 1);
$validator = new GlCodingValidator($db);
approvalsCheck($validator->validate(1) === [['line_number' => 0, 'error' => 'Invoice has no lines']], 'An invoice with no lines must fail.');
approvalsCheck($validator->validate(404) === [['line_number' => 0, 'error' => 'Invoice has no lines']], 'A missing invoice has no lines.');
seedLine($db, 101, 1, 1, 1);
approvalsCheck($validator->validate(1) === [], 'A valid invoice must return no errors.');
seedLine($db, 102, 1, 2, null);
seedLine($db, 103, 1, 3, 3);
seedLine($db, 104, 1, 4, 999);
approvalsCheck($validator->validate(1) === [
    ['line_number' => 2, 'error' => 'Missing GL account'],
    ['line_number' => 3, 'error' => 'Inactive GL account'],
    ['line_number' => 4, 'error' => 'Unknown GL account'],
], 'GL validator errors are wrong.');
try {
    $validator->validate(0);
    throw new RuntimeException('Invoice ID 0 should have been rejected.');
} catch (InvalidArgumentException $expected) {
}

// Log repository rules.
$repository = new ApprovalLogRepository($db);
foreach ([['REJECTED', 1, '   '], ['REJECTED', 1, null], ['EXPORTED', 1, null], ['SUBMITTED', 0, null], ['APPROVED', 3, null]] as [$action, $level, $comment]) {
    try {
        $repository->append($users['alice'], 1, $action, $level, $comment);
        throw new RuntimeException('Log event ' . $action . '/' . $level . ' should have been rejected.');
    } catch (InvalidArgumentException $expected) {
    }
}
approvalsCheck(logCount($db, 1) === 0, 'Rejected log events must not insert rows.');
$repository->append($users['approver'], 1, 'REJECTED', 1, '  wrong GL  ');
approvalsCheck($db->selectOne('SELECT COMMENTS FROM APPROVAL_LOGS WHERE INVOICE_ID = 1')['COMMENTS'] === 'wrong GL', 'The rejection reason must be stored trimmed.');

// Shared lists: every bill in All bills, only submitted bills with required levels in Waiting approvals.
$db = approvalDb();
seedInvoice($db, 10, 'EXTRACTED', 100.0, 1, 0, null, '2026-01-01 00:00:00');
seedInvoice($db, 11, 'PENDING_APPROVAL', 100.0, 1, 0, 1, '2026-02-01 00:00:00');
seedInvoice($db, 12, 'PARTIALLY_APPROVED', 900.0, 1, 1, 2, '2026-03-01 00:00:00');
seedInvoice($db, 13, 'REJECTED', 100.0, 1, 0, 2, '2026-04-01 00:00:00');
seedInvoice($db, 14, 'APPROVED', 100.0, 1, 1, 1, '2026-05-01 00:00:00');
seedInvoice($db, 20, 'EXTRACTED', 100.0, 2);
seedInvoice($db, 30, 'PENDING_APPROVAL', 100.0, null);
seedLog($db, 11, 'SUBMITTED', 1, 'alice', 1);
seedLog($db, 12, 'SUBMITTED', 1, 'alice', 1);
seedLog($db, 12, 'APPROVED', 1, 'approver', 3);
seedLog($db, 13, 'SUBMITTED', 1, 'alice', 1);
seedLog($db, 13, 'REJECTED', 1, 'approver', 3, 'old reason');
seedLog($db, 13, 'SUBMITTED', 1, 'alice', 1);
seedLog($db, 13, 'REJECTED', 2, 'approver', 3, 'wrong GL');
$reader = new ApprovalInvoiceReader($db);
$all = $reader->listAll();
approvalsCheck(array_column($all, 'id') === [14, 13, 12, 11, 30, 20, 10], 'All bills must list every bill, whoever uploaded it, newest update first.');
approvalsCheck(array_column($all, 'status_label') === ['Approved', 'Rejected', 'Partially approved', 'Submitted', 'Submitted', 'Extracted', 'Extracted'], 'Status labels are wrong.');
approvalsCheck(array_keys($all[0]) === ['id', 'invoice_number', 'vendor_name', 'invoice_date', 'total_amount', 'currency_code', 'status', 'status_label'], 'All bills rows must not carry uploader or update time.');
seedInvoice($db, 15, 'APPROVED', 900.0, 1, 2, 2, '2026-06-01 00:00:00');
seedLog($db, 15, 'SUBMITTED', 1, 'alice', 1);
seedLog($db, 15, 'APPROVED', 1, 'approver', 3);
seedLog($db, 15, 'APPROVED', 2, 'bob', 2);
$waiting = $reader->listWaiting();
approvalsCheck(array_column($waiting, 'id') === [15, 14, 13, 12, 11, 30], 'Waiting approvals must hold every bill past Extracted and no extracted ones.');
$byId = array_column($waiting, null, 'id');
approvalsCheck($byId[15]['stage'] === 'Approved' && $byId[15]['submitted_by'] === 'alice' && $byId[15]['level1_by'] === 'approver' && $byId[15]['level2_by'] === 'bob' && $byId[15]['rejection'] === null, 'An approved bill must show both approvers.');
approvalsCheck($byId[12]['stage'] === 'Partially approved' && $byId[12]['required_levels'] === 2 && $byId[12]['level1_by'] === 'approver' && $byId[12]['level2_by'] === null, 'A partially approved bill must show its level 1 approver only.');
approvalsCheck($byId[11]['stage'] === 'Submitted' && $byId[11]['submitted_by'] === 'alice' && $byId[11]['level1_by'] === null, 'A submitted bill has no approver yet.');
approvalsCheck($byId[13]['stage'] === 'Rejected' && $byId[13]['rejection'] === ['level' => 2, 'by' => 'approver', 'reason' => 'wrong GL'] && $byId[13]['level1_by'] === null, 'A rejected bill must show the latest rejection.');
approvalsCheck($byId[30]['required_levels'] === null && $byId[30]['submitted_by'] === null, 'A seed bill never submitted in the app must show empty submission columns.');

// Server-side search, status filter and paging.
approvalsCheck($reader->pageAll('', 'APPROVED', 1, 25)['total'] === 2 && $reader->pageAll('', 'EXTRACTED', 1, 25)['total'] === 2, 'The status filter must narrow All bills.');
approvalsCheck($reader->pageAll('nomatch', '', 1, 25)['total'] === 0 && $reader->pageAll('ACME', '', 1, 25)['total'] === 8, 'The search must be case-insensitive.');
approvalsCheck(array_column($reader->pageWaiting('bob', '', 1, 25)['rows'], 'id') === [15], 'Waiting approvals search must match the people who acted.');
approvalsCheck(array_column($reader->pageWaiting('', 'REJECTED', 1, 25)['rows'], 'id') === [13], 'The status filter must narrow Waiting approvals.');
$sixty = array_map(static fn (int $n): array => ['n' => $n], range(1, 60));
$first = ApprovalInvoiceReader::paginate($sixty, 1, 25);
approvalsCheck(count($first['rows']) === 25 && $first['pages'] === 3 && $first['from'] === 1 && $first['to'] === 25 && $first['total'] === 60, 'The first page of 60 bills at 25 per page is wrong.');
$last = ApprovalInvoiceReader::paginate($sixty, 3, 25);
approvalsCheck(count($last['rows']) === 10 && $last['from'] === 51 && $last['to'] === 60, 'The last page is wrong.');
approvalsCheck(ApprovalInvoiceReader::paginate($sixty, 99, 25)['page'] === 3 && ApprovalInvoiceReader::paginate($sixty, 0, 25)['page'] === 1, 'An out-of-range page must be clamped.');
approvalsCheck(ApprovalInvoiceReader::paginate($sixty, 1, 10)['per_page'] === 25 && ApprovalInvoiceReader::paginate($sixty, 1, 50)['pages'] === 2, 'Only 25 and 50 are valid page sizes.');
$none = ApprovalInvoiceReader::paginate([], 1, 25);
approvalsCheck($none['total'] === 0 && $none['pages'] === 1 && $none['from'] === 0 && $none['to'] === 0, 'An empty list must still produce one empty page.');
approvalsCheck(ApprovalInvoiceReader::statusLabel('EXPORTED') === 'EXPORTED', 'An unknown status must show as itself.');

// Detail loader: header, lines with GL accounts and history grouped by submission.
seedLine($db, 131, 13, 1, 1);
seedLine($db, 132, 13, 2, 3);
seedLine($db, 133, 13, 3, null);
$detail = approvalInvoiceDetail(13, $db);
approvalsCheck($detail['invoice']['id'] === 13 && $detail['invoice']['vendor_name'] === 'Acme' && $detail['invoice']['created_by_name'] === 'Alice', 'Invoice header is wrong.');
approvalsCheck($detail['invoice']['status_label'] === 'Rejected' && $detail['invoice']['rejection'] === ['level' => 2, 'reason' => 'wrong GL'], 'Detail must show the latest rejection reason.');
approvalsCheck(approvalInvoiceDetail(20, $db)['invoice']['rejection'] === null, 'A bill that is not rejected has no rejection reason.');
approvalsCheck($detail['lines'][0]['gl_account_number'] === '6000' && $detail['lines'][0]['gl_active'] === true && $detail['lines'][1]['gl_active'] === false && $detail['lines'][2]['gl_account_id'] === null, 'Detail lines are wrong.');
approvalsCheck(count($detail['submissions']) === 2 && $detail['submissions'][0]['number'] === 1 && $detail['submissions'][1]['number'] === 2, 'History must group into submissions.');
approvalsCheck(!$detail['submissions'][0]['expanded'] && $detail['submissions'][1]['expanded'], 'Only the latest submission must be expanded.');
approvalsCheck(array_column($detail['submissions'][0]['entries'], 'action') === ['SUBMITTED', 'REJECTED'] && $detail['submissions'][0]['entries'][1]['comments'] === 'old reason', 'Submission 1 entries are wrong.');
seedLog($db, 14, 'APPROVED', 1, 'approver', 3);
$legacyHistory = approvalInvoiceDetail(14, $db);
approvalsCheck(count($legacyHistory['submissions']) === 1 && $legacyHistory['submissions'][0]['number'] === null && $legacyHistory['submissions'][0]['expanded'], 'History without a SUBMITTED row needs one unnumbered group.');
$legacy = approvalInvoiceDetail(30, $db);
approvalsCheck($legacy['invoice']['created_by_name'] === null && $legacy['submissions'] === [], 'A bill without an uploader must still open, with no history.');
approvalsCheck(approvalInvoiceDetail(999, $db) === [], 'A missing invoice must return an empty detail.');

// Bills are shared; admin passes every approval level, others need their flag.
$noInvoiceAccess = approvalUser(6, 'outsider');
approvalsCheck(ApprovalAccess::canViewInvoice($users['alice']) && ApprovalAccess::canViewInvoice($users['bob']) && ApprovalAccess::canViewInvoice($users['reader']) && ApprovalAccess::canViewInvoice($users['admin']), 'Anyone with invoices read must be able to open any bill.');
approvalsCheck(!ApprovalAccess::canViewInvoice($noInvoiceAccess), 'A user without invoices read must be refused.');
approvalsCheck(ApprovalAccess::hasLevelFlag($users['admin'], 1) && ApprovalAccess::hasLevelFlag($users['admin'], 2), 'Admin must be able to approve at every level.');
approvalsCheck(!ApprovalAccess::hasLevelFlag($users['bob']), 'A user without a flag must not count as an approver.');
approvalsCheck(ApprovalAccess::hasLevelFlag($users['approver'], 1) && !ApprovalAccess::hasLevelFlag($users['approver'], 2), 'Level flags are checked per level.');
$inactive = $users['approver'];
$inactive['active'] = false;
approvalsCheck(!ApprovalAccess::canViewInvoice($inactive) && !ApprovalAccess::hasLevelFlag($inactive), 'An inactive user must be refused.');

// GL coding save: creator only, EXTRACTED or REJECTED only, active accounts only, no log row.
$db = approvalDb();
seedInvoice($db, 40, 'EXTRACTED', 100.0, 1);
seedLine($db, 401, 40, 1, null);
seedLine($db, 402, 40, 2, 3);
seedLine($db, 403, 40, 3, 1);
seedInvoice($db, 41, 'EXTRACTED', 100.0, 1);
seedLine($db, 501, 41, 1, null);
$gl = new GlCodingService($db);
approvalsCheck(array_column($gl->activeAccounts(), 'id') === [1, 2], 'Only active GL accounts may be offered.');
$result = $gl->save($users['alice'], 40, [401 => '2', 402 => '3', 403 => '1']);
approvalsCheck($result['ok'] && lineGl($db, 401) === 2 && lineGl($db, 402) === 3, 'Saving GL coding failed.');
approvalsCheck($result['warnings'] === ['Line 2: Inactive GL account'], 'Saving must return the validator warnings.');
approvalsCheck(logCount($db, 40) === 0, 'GL coding must not write a log row.');
approvalsCheck($gl->save($users['alice'], 40, [401 => 1])['ok'] && lineGl($db, 401) === 1, 'Integer account IDs must be accepted.');
$result = $gl->save($users['alice'], 40, [401 => '3']);
approvalsCheck(!$result['ok'] && lineGl($db, 401) === 1, 'An inactive account must not be chosen.');
$result = $gl->save($users['alice'], 40, [403 => '2', 401 => '999']);
approvalsCheck(!$result['ok'] && lineGl($db, 403) === 1 && lineGl($db, 401) === 1, 'A failed save must change nothing.');
$result = $gl->save($users['alice'], 40, [501 => '1']);
approvalsCheck(!$result['ok'] && $result['code'] === 'invalid' && lineGl($db, 501) === null, 'A line of another invoice must be refused.');
approvalsCheck(!$gl->save($users['alice'], 40, [401 => 'abc'])['ok'] && !$gl->save($users['alice'], 40, ['x' => '1'])['ok'], 'Malformed input must be refused.');
approvalsCheck($gl->save($users['bob'], 40, [401 => '2'])['code'] === 'not_owner' && lineGl($db, 401) === 1, 'Only the creator may save GL coding.');
approvalsCheck($gl->save($users['admin'], 40, [401 => '2'])['code'] === 'not_owner', 'An admin who is not the creator may not save GL coding.');
$result = $gl->save($users['alice'], 40, [403 => '']);
approvalsCheck($result['ok'] && lineGl($db, 403) === null && in_array('Line 3: Missing GL account', $result['warnings'], true), 'A line may be cleared and must then warn.');
$db->execute("UPDATE INVOICES SET STATUS = 'REJECTED' WHERE INVOICE_ID = 40");
approvalsCheck($gl->save($users['alice'], 40, [403 => '2'])['ok'], 'A REJECTED invoice must be editable.');
foreach (['PENDING_APPROVAL', 'APPROVED'] as $status) {
    $db->execute('UPDATE INVOICES SET STATUS = :status WHERE INVOICE_ID = 40', ['status' => $status]);
    $result = $gl->save($users['alice'], 40, [403 => '1']);
    approvalsCheck(!$result['ok'] && $result['code'] === 'stale' && lineGl($db, 403) === 2, 'A ' . $status . ' invoice must not be editable.');
}
seedInvoice($db, 42, 'EXTRACTED', 100.0, null);
approvalsCheck($gl->save($users['alice'], 42, [])['code'] === 'legacy', 'A legacy invoice must not be editable.');
approvalsCheck($gl->save($users['alice'], 999, [])['code'] === 'not_found', 'A missing invoice must be refused.');

echo "Approval submit, GL validation, listing and log identity checks passed (SQLite adapter; Oracle not exercised).\n";
