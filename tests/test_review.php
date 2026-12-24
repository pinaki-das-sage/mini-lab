<?php
/**
 * Purpose: Checks Team 2's review step (lookups, draft, vendor match, save, confirm into INVOICES) with a SQLite
 * stand-in for Oracle.
 *
 * @author    Team 2 (Ingestion)
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/ingestion/review.php';
require_once dirname(__DIR__) . '/app/ingestion/rules_extractor.php';

$checks = 0;
function check(bool $condition, string $message): void
{
    global $checks;
    $checks++;
    if (!$condition) {
        throw new RuntimeException('FAILED: ' . $message);
    }
}
/** @return array{0: string, 1: array} Exception class and its problems (if any). */
function failure(callable $action): array
{
    try {
        $action();
    } catch (Throwable $error) {
        return [get_class($error), property_exists($error, 'problems') ? $error->problems : [], $error->getMessage()];
    }
    return ['none', [], ''];
}
function hasProblem(array $problems, string $field): bool
{
    return in_array($field, array_column($problems, 'field'), true);
}

/** Translates the Oracle-only SQL this code uses; not an Oracle substitute. */
final class ReviewTestDatabase
{
    public PDO $pdo;
    private array $next = ['INVOICE_UPLOADS_SEQ' => 6000, 'INVOICES_SEQ' => 3000, 'INVOICE_ITEMS_SEQ' => 4000, 'APPROVAL_LOGS_SEQ' => 0];

    public function __construct()
    {
        $this->pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->pdo->exec('PRAGMA foreign_keys = ON');
        $this->pdo->exec("CREATE TABLE VENDORS (VENDOR_ID INTEGER PRIMARY KEY, VENDOR_CODE TEXT NOT NULL UNIQUE, VENDOR_NAME TEXT NOT NULL,
            LEGAL_NAME TEXT, TAX_ID TEXT, CURRENCY_CODE TEXT NOT NULL DEFAULT 'USD', STATUS TEXT NOT NULL DEFAULT 'ACTIVE')");
        $this->pdo->exec("CREATE TABLE GL_ACCOUNTS (GL_ACCOUNT_ID INTEGER PRIMARY KEY, ACCOUNT_NUMBER TEXT NOT NULL UNIQUE, ACCOUNT_NAME TEXT NOT NULL,
            ACCOUNT_TYPE TEXT NOT NULL, IS_ACTIVE TEXT NOT NULL DEFAULT 'Y')");
        $this->pdo->exec("CREATE TABLE INVOICES (INVOICE_ID INTEGER PRIMARY KEY, VENDOR_ID INTEGER NOT NULL REFERENCES VENDORS (VENDOR_ID),
            VENDOR_LOCATION TEXT, INVOICE_NUMBER TEXT NOT NULL, INVOICE_DATE TEXT NOT NULL, DUE_DATE TEXT, CURRENCY_CODE TEXT NOT NULL,
            SUBTOTAL_AMOUNT NUMERIC NOT NULL, TAX_AMOUNT NUMERIC NOT NULL, TOTAL_AMOUNT NUMERIC NOT NULL, STATUS TEXT NOT NULL,
            SOURCE_FILENAME TEXT, AI_EXTRACTION_JSON TEXT, EXTRACTION_CONFIDENCE NUMERIC, REQUIRED_APPROVAL_LEVELS INTEGER,
            CURRENT_APPROVAL_LEVEL INTEGER NOT NULL DEFAULT 0,
            CREATED_BY INTEGER, CREATED_AT TEXT DEFAULT CURRENT_TIMESTAMP, UPDATED_AT TEXT DEFAULT CURRENT_TIMESTAMP,
            UNIQUE (VENDOR_ID, INVOICE_NUMBER),
            CHECK (ROUND(TOTAL_AMOUNT * 100) = ROUND(SUBTOTAL_AMOUNT * 100) + ROUND(TAX_AMOUNT * 100)),
            CHECK (DUE_DATE IS NULL OR DUE_DATE >= INVOICE_DATE))");
        $this->pdo->exec("CREATE TABLE INVOICE_ITEMS (INVOICE_ITEM_ID INTEGER PRIMARY KEY, INVOICE_ID INTEGER NOT NULL REFERENCES INVOICES (INVOICE_ID),
            LINE_NUMBER INTEGER NOT NULL, DESCRIPTION TEXT NOT NULL, QUANTITY NUMERIC NOT NULL CHECK (QUANTITY > 0),
            UNIT_PRICE NUMERIC NOT NULL, LINE_AMOUNT NUMERIC NOT NULL, GL_ACCOUNT_ID INTEGER REFERENCES GL_ACCOUNTS (GL_ACCOUNT_ID),
            TAX_CODE TEXT, PROJECT_CODE TEXT, UNIQUE (INVOICE_ID, LINE_NUMBER))");
        $this->pdo->exec("CREATE TABLE INVOICE_UPLOADS (UPLOAD_ID INTEGER PRIMARY KEY, COMPANY_ID INTEGER, UPLOADED_BY INTEGER,
            ORIGINAL_FILENAME TEXT NOT NULL, STORED_FILENAME TEXT UNIQUE, MIME_TYPE TEXT NOT NULL, FILE_SIZE_BYTES INTEGER NOT NULL,
            FILE_SHA256 TEXT NOT NULL, STATUS TEXT NOT NULL DEFAULT 'UPLOADED'
                CHECK (STATUS IN ('UPLOADED', 'EXTRACTED', 'CONFIRMED', 'DISCARDED', 'SPLIT')), TEXT_SOURCE TEXT, RAW_TEXT TEXT,
            OCR_CONFIDENCE REAL, READ_DURATION_MS INTEGER, EXTRACTION_JSON TEXT, ERROR_MESSAGE TEXT, SERVER_SOURCE TEXT, SERVER_TEXT TEXT,
            SERVER_CONFIDENCE REAL, SERVER_READ_MS INTEGER, SERVER_EXTRACTION_JSON TEXT, SERVER_ERROR TEXT, SERVER_REUSED_FROM INTEGER, PARENT_UPLOAD_ID INTEGER, PAGE_FROM INTEGER, PAGE_TO INTEGER,
            SERVER_READ_AT TEXT, READING_CHOICE TEXT NOT NULL DEFAULT 'browser', REVIEW_JSON TEXT, REVIEW_SAVED_AT TEXT, REVIEW_SAVED_BY INTEGER,
            INVOICE_ID INTEGER REFERENCES INVOICES (INVOICE_ID), CREATED_AT TEXT DEFAULT CURRENT_TIMESTAMP, UPDATED_AT TEXT DEFAULT CURRENT_TIMESTAMP,
            CHECK (STATUS <> 'CONFIRMED' OR INVOICE_ID IS NOT NULL))");
        $this->pdo->exec("CREATE TABLE APPROVAL_LOGS (APPROVAL_LOG_ID INTEGER PRIMARY KEY, INVOICE_ID INTEGER NOT NULL REFERENCES INVOICES (INVOICE_ID),
            APPROVAL_LEVEL INTEGER NOT NULL, ACTION_TYPE TEXT NOT NULL, MODIFIED_BY TEXT NOT NULL, MODIFIED_BY_USER_ID INTEGER NOT NULL,
            MODIFIED_AT TEXT DEFAULT CURRENT_TIMESTAMP, COMMENTS TEXT)");
    }
    private function sql(string $sql): string
    {
        $sql = (string) preg_replace('/^\s*BEGIN\s+(.*);\s*END;\s*$/s', '$1', $sql);
        $sql = (string) preg_replace('/FETCH FIRST (\d+) ROWS ONLY/', 'LIMIT $1', $sql);
        $sql = (string) preg_replace('/OFFSET (\d+) ROWS FETCH NEXT (\d+) ROWS ONLY/i', 'LIMIT $2 OFFSET $1', $sql);
        $sql = (string) preg_replace("/TO_CHAR\\((\\w+), 'YYYY-MM-DD HH24:MI:SS'\\)/", '$1', $sql);
        $sql = (string) preg_replace("/TO_CHAR\\((\\w+), 'YYYY-MM-DD'\\)/", '$1', $sql);
        $sql = (string) preg_replace('/TO_CHAR\\(([\\w.]+)\\)/', '$1', $sql);
        $sql = (string) preg_replace("/TO_DATE\\((:\\w+), 'YYYY-MM-DD'\\)/", '$1', $sql);
        $sql = (string) preg_replace('/\s+FROM DUAL\b/i', '', $sql);
        $sql = str_replace(['SYSTIMESTAMP', ' FOR UPDATE'], ['CURRENT_TIMESTAMP', ''], $sql);
        foreach ($this->next as $sequence => $value) {
            if (str_contains($sql, "$sequence.NEXTVAL")) {
                $sql = str_replace("$sequence.NEXTVAL", (string) ++$this->next[$sequence], $sql);
            }
        }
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
    public function selectOne(string $sql, array $params = []): ?array
    {
        return $this->select($sql, $params)[0] ?? null;
    }
    public function beginTransaction(): void { $this->pdo->beginTransaction(); }
    public function commit(): void { $this->pdo->commit(); }
    public function rollback(): void { $this->pdo->rollBack(); }
}

$work = sys_get_temp_dir() . '/review-test-' . bin2hex(random_bytes(4));
mkdir($work . '/uploads', 0700, true);
register_shutdown_function(static function () use ($work): void {
    exec('rm -rf ' . escapeshellarg($work));
});
$db = new ReviewTestDatabase();
$db->execute("INSERT INTO VENDORS (VENDOR_ID, VENDOR_CODE, VENDOR_NAME, LEGAL_NAME, TAX_ID, CURRENCY_CODE, STATUS) VALUES
    (1001, 'V-BLUE', 'Blue River Hardware', 'Blue River Hardware Pvt Ltd', '29ABCDE1234F1Z5', 'INR', 'ACTIVE'),
    (1002, 'V-ACME', 'Acme Office Supplies', NULL, NULL, 'USD', 'ACTIVE'),
    (1003, 'V-OLD', 'Old Paper Co', NULL, 'OLD-1', 'USD', 'INACTIVE')");
$db->execute("INSERT INTO GL_ACCOUNTS (GL_ACCOUNT_ID, ACCOUNT_NUMBER, ACCOUNT_NAME, ACCOUNT_TYPE, IS_ACTIVE) VALUES
    (2001, '6100', 'Office supplies', 'EXPENSE', 'Y'),
    (2002, '6200', 'Marketing and advertising', 'EXPENSE', 'Y'),
    (2003, '6900', 'Retired account', 'EXPENSE', 'N')");

$uploader = ['id' => 7, 'username' => 'uploader', 'role' => 'non-admin', 'active' => true, 'permissions' => ['invoices' => ['create' => true, 'read' => true, 'update' => true]]];
$other = ['id' => 9, 'username' => 'other', 'role' => 'non-admin', 'active' => true, 'permissions' => ['invoices' => ['read' => true, 'update' => true]]];
$readOnly = ['id' => 8, 'username' => 'reader', 'role' => 'non-admin', 'active' => true, 'permissions' => ['invoices' => ['read' => true]]];
$readCreate = ['id' => 10, 'username' => 'readcreate', 'role' => 'non-admin', 'active' => true, 'permissions' => ['invoices' => ['create' => true, 'read' => true]]];
$admin = ['id' => 1, 'username' => 'admin', 'role' => 'admin', 'active' => true, 'permissions' => []];
$uploads = new InvoiceUploadService($db, $work . '/uploads', 1048576, new RuleBasedInvoiceExtractor('DMY'));
$review = new InvoiceReviewService($db, $uploads);

$newText = static function (string $name, string $text) use ($work, $uploads, $uploader): array {
    file_put_contents("$work/$name", $text);
    return $uploads->store("$work/$name", $name, $uploader, false)['upload'];
};
$gst = "Blue River Hardware Pvt Ltd\n12 River Road\nSpringfield, IL 62704\nGSTIN: 29ABCDE1234F1Z5\nInvoice No: BRH-1\nInvoice Date: 14/11/2026\nDue Date: 14/12/2026\n"
    . "Description Qty Rate Amount\nHammer 2 50.00 100.00\nSubtotal 100.00\nTax 18.00\nTotal 118.00 INR\n";

// ---- Lookups ------------------------------------------------------------------------------
$lookups = $review->lookups($readOnly);
check(array_column($lookups['vendors'], 'name') === ['Acme Office Supplies', 'Blue River Hardware'], 'Lookups list active vendors only, by name.');
check(array_column($lookups['gl_accounts'], 'number') === ['6100', '6200'], 'Lookups list active GL accounts only, by number.');
check($lookups['vendors'][1] === ['id' => 1001, 'code' => 'V-BLUE', 'name' => 'Blue River Hardware', 'tax_id' => '29ABCDE1234F1Z5', 'currency' => 'INR'], 'A vendor entry has id, code, name, tax ID and currency.');
check(failure(fn () => $review->lookups(['id' => 5, 'role' => 'non-admin', 'permissions' => []]))[0] === IngestionForbiddenException::class, 'Lookups need invoices read.');

// ---- Draft from the extraction ---------------------------------------------------------------
$upload = $newText('blue-river.txt', $gst);
$initialSummary = $uploads->summary($uploader);
check($initialSummary === ['total_invoices' => 1, 'needs_review' => 1, 'submitted' => 0], 'An extracted upload counts once in Total and Needs Review.');
check($uploads->summary($other) === $initialSummary, 'Read-authorized users see shared workspace summary counts.');
$first = $review->get($upload['id'], $uploader);
$draft = $first['review'];
check($first['source'] === 'extraction' && $first['saved_at'] === null, 'Without a saved draft, the review starts from the extraction.');
check($first['vendor_suggestion'] === ['id' => 1001, 'name' => 'Blue River Hardware', 'matched_by' => 'tax_id'], 'The vendor is matched by tax ID.');
check($draft['vendor_id'] === 1001 && $draft['vendor_name'] === 'Blue River Hardware Pvt Ltd', 'The matched vendor is preselected and the name as read is kept.');
check($draft['location'] === '12 River Road, Springfield, IL 62704', 'The extracted vendor location starts the review draft.');
check($draft['invoice_number'] === 'BRH-1' && $draft['invoice_date'] === '2026-11-14' && $draft['due_date'] === '2026-12-14', 'Header values come from the extraction.');
check($draft['currency'] === 'INR' && $draft['subtotal'] === '100.00' && $draft['tax'] === '18.00' && $draft['total'] === '118.00', 'Amounts come from the extraction as text.');
check($draft['base_currency'] === null && $draft['conversion']['status'] === 'unselected', 'Base currency starts unselected without assuming a company currency.');
check(count($draft['lines']) === 1 && $draft['lines'][0]['amount'] === '100.00' && $draft['lines'][0]['gl_account_id'] === null, 'Lines come from the extraction, without GL coding.');
check(hasProblem($first['problems'], 'lines[1].gl_account_id') && $first['can_confirm'] === false, 'A line without a GL account blocks confirmation.');

$receipt = $newText('acme.txt', "ACME OFFICE SUPPLIES\nInvoice No: AC-9\nInvoice Date: 01/12/2026\nTotal 45.00 USD\n");
$receiptSummary = $uploads->summary($uploader);
check($receiptSummary === ['total_invoices' => 2, 'needs_review' => 2, 'submitted' => 0], 'Each extracted upload is counted once in Total and Needs Review.');
$acmeDraft = $review->get($receipt['id'], $uploader);
check($acmeDraft['vendor_suggestion']['matched_by'] === 'name' && $acmeDraft['review']['vendor_id'] === 1002, 'Without a tax ID the vendor is matched by name, ignoring case and punctuation.');
check(count($acmeDraft['review']['lines']) === 1 && $acmeDraft['review']['lines'][0]['amount'] === '45.00' && $acmeDraft['review']['tax'] === '0.00', 'Without recognised lines, one line for the subtotal is proposed (tax 0 when none was read).');
check(hasProblem($acmeDraft['problems'], 'due_date'), 'A missing due date is reported.');
$unknown = $newText('unknown.txt', "Zephyr Consulting LLC\nInvoice No: Z-1\nInvoice Date: 01/12/2026\nTotal 10.00 USD\n");
$unknownDraft = $review->get($unknown['id'], $uploader);
check($unknownDraft['vendor_suggestion'] === null && $unknownDraft['review']['vendor_id'] === null && hasProblem($unknownDraft['problems'], 'vendor_id'), 'An unknown vendor is left for the reviewer to choose.');
check($unknownDraft['review']['vendor_name'] === 'Zephyr Consulting LLC', 'The vendor name as read is still shown.');
$inactive = $newText('old.txt', "Old Paper Co\nTax ID: OLD-1\nInvoice No: O-1\nInvoice Date: 01/12/2026\nTotal 5.00 USD\n");
check($review->get($inactive['id'], $uploader)['vendor_suggestion'] === null, 'Inactive vendors are never suggested.');

// ---- Saving drafts ----------------------------------------------------------------------------
$draft['lines'][0]['gl_account_id'] = 2001;
$draft['lines'][0]['project_code'] = 'PRJ-104';
$draft['location'] = 'Corrected location, Suite 2, Portland, OR 97201';
$draft['due_date'] = '';
$draft['base_currency'] = 'INR';
$saved = $review->save($upload['id'], $uploader, $draft);
check($saved['source'] === 'saved' && $saved['saved_at'] !== null && $saved['review']['due_date'] === null, 'A draft is saved even when incomplete (empty text becomes null).');
check($saved['review']['lines'][0]['project_code'] === 'PRJ-104' && hasProblem($saved['problems'], 'due_date') && !$saved['can_confirm'], 'The saved draft is returned with what still blocks confirmation.');
check($saved['review']['currency'] === 'INR' && $saved['review']['subtotal'] === '100.00' && $saved['review']['total'] === '118.00', 'Base-currency selection leaves transaction currency and invoice amounts unchanged.');
check($saved['review']['conversion']['exchange_rate'] === '1' && $saved['review']['conversion']['converted_total'] === '118.00', 'Matching currencies produce a 1:1 rate and unchanged converted total.');
$savedJson = json_decode($db->selectOne('SELECT REVIEW_JSON FROM INVOICE_UPLOADS WHERE UPLOAD_ID = :id', ['id' => $upload['id']])['REVIEW_JSON'], true, 64, JSON_THROW_ON_ERROR);
check($savedJson['base_currency'] === 'INR' && $savedJson['conversion']['exchange_rate'] === '1', 'Base currency and conversion metadata are persisted in REVIEW_JSON.');
check($review->get($upload['id'], $uploader)['review'] === $saved['review'], 'The saved draft, including base currency, is what the review shows next time.');
$draft['base_currency'] = 'USD';
$unavailable = $review->save($upload['id'], $uploader, $draft);
check($unavailable['review']['conversion']['status'] === 'rate_unavailable'
    && $unavailable['review']['conversion']['exchange_rate'] === null
    && $unavailable['review']['conversion']['converted_total'] === null, 'Different currencies without an approved rate remain unavailable.');
check($review->get($upload['id'], $uploader)['review']['base_currency'] === 'USD', 'A different base-currency selection survives draft reload.');
check($uploads->get($upload['id'], $uploader)['status'] === 'EXTRACTED', 'Saving a draft does not change the upload status.');
[$class, $problems] = failure(fn () => $review->save($upload['id'], $uploader, ['base_currency' => 'JPY']));
check($class === ReviewFormatException::class && hasProblem($problems, 'base_currency'), 'Base currency is limited to the supported dropdown values.');
[$class, $problems] = failure(fn () => $review->save($upload['id'], $uploader, ['invoice_date' => '14/11/2026', 'subtotal' => 12.5, 'currency' => 'Rupees', 'lines' => [['quantity' => '-1']]]));
check($class === ReviewFormatException::class && hasProblem($problems, 'invoice_date') && hasProblem($problems, 'subtotal') && hasProblem($problems, 'currency') && hasProblem($problems, 'lines[1].quantity'), 'Malformed values are rejected with a problem per field (dates, numbers as text, currency, negative quantity).');
check(failure(fn () => $review->save($upload['id'], $uploader, ['lines' => array_fill(0, 201, [])]))[0] === ReviewFormatException::class, 'More than 200 lines are refused.');
check(failure(fn () => $review->save($upload['id'], $uploader, ['invoice_number' => str_repeat('x', 101)]))[0] === ReviewFormatException::class, 'Over-long text is refused.');
check(failure(fn () => $review->save($upload['id'], $readOnly, $draft))[0] === IngestionForbiddenException::class, 'Saving needs invoices update.');
check(failure(fn () => $review->save($upload['id'], $readCreate, $draft))[0] === IngestionForbiddenException::class, 'Read/create users cannot save drafts without invoices update.');
check($review->save($upload['id'], $other, $draft)['source'] === 'saved', 'A read/update user can save a draft on another uploader\'s shared upload.');
check($review->save($upload['id'], $admin, $saved['review'])['source'] === 'saved', 'Admins can review any upload.');
check(!$db->pdo->inTransaction(), 'No transaction is left open after saving.');

// ---- Confirming ---------------------------------------------------------------------------------
[$class, $problems, $message] = failure(fn () => $review->confirm($upload['id'], $uploader, $saved['review']));
check($class === ReviewIncompleteException::class && hasProblem($problems, 'due_date') && str_contains($message, 'Due date is required'), 'Confirming an incomplete draft is refused with its problems.');
check($db->selectOne('SELECT COUNT(*) AS N FROM INVOICES')['N'] == 0, 'Nothing is created when confirmation is refused.');
$complete = $saved['review'];
$complete['due_date'] = '2026-12-14';
$bad = $complete;
$bad['lines'][0]['amount'] = '90.00';
$bad['total'] = '120.00';
$bad['lines'][0]['gl_account_id'] = 2003;
[$class, $problems] = failure(fn () => $review->confirm($upload['id'], $uploader, $bad));
check(hasProblem($problems, 'total') && hasProblem($problems, 'lines') && hasProblem($problems, 'lines[1].gl_account_id'), 'Totals, line sums and inactive GL accounts are checked.');
$early = $complete;
$early['due_date'] = '2026-11-01';
check(hasProblem(failure(fn () => $review->confirm($upload['id'], $uploader, $early))[1], 'due_date'), 'A due date before the bill date is refused.');
$noVendor = $complete;
$noVendor['vendor_id'] = 1003;
check(hasProblem(failure(fn () => $review->confirm($upload['id'], $uploader, $noVendor))[1], 'vendor_id'), 'An inactive vendor is refused.');
$noVendor['vendor_id'] = 999;
check(hasProblem(failure(fn () => $review->confirm($upload['id'], $uploader, $noVendor))[1], 'vendor_id'), 'An unknown vendor is refused.');

$confirmed = $review->confirm($upload['id'], $uploader, $complete);
$sharedWorkspace = $uploads->workspace($other, [])['uploads'];
$sharedConfirmed = array_values(array_filter($sharedWorkspace, static fn (array $row): bool => $row['upload_id'] === $upload['id']))[0];
check($sharedConfirmed['can_edit'] === true && $sharedConfirmed['can_submit'] === false, 'Workspace actions distinguish invoices update from create.');
$confirmedSummary = $uploads->summary($uploader);
check($confirmedSummary === ['total_invoices' => 4, 'needs_review' => 3, 'submitted' => 0], 'Total counts upload records; confirmation keeps the upload in Total and removes it from Needs Review.');
$invoice = $db->selectOne('SELECT * FROM INVOICES WHERE INVOICE_ID = :id', ['id' => $confirmed['invoice_id']]);
check($confirmed['invoice_id'] === 3001 && $invoice['STATUS'] === 'EXTRACTED', 'Confirming creates an invoice in EXTRACTED, ready for guarded submission.');
check($review->get($upload['id'], $uploader)['can_submit'] === true, 'A confirmed invoice in EXTRACTED is eligible for submission.');
$submission = $review->submit($confirmed['invoice_id'], $uploader);
check($submission === [
    'invoice_id' => 3001,
    'upload_id' => $upload['id'],
    'status' => 'PENDING_APPROVAL',
    'status_label' => 'Submitted',
], 'Submission returns the linked upload and the new invoice status.');
check($db->selectOne('SELECT STATUS FROM INVOICES WHERE INVOICE_ID = :id', ['id' => $confirmed['invoice_id']])['STATUS'] === 'PENDING_APPROVAL', 'Submission transitions the linked invoice to PENDING_APPROVAL.');
check($uploads->get($upload['id'], $uploader)['status'] === 'CONFIRMED', 'Submission leaves the upload status CONFIRMED.');
check($uploads->summary($uploader) === ['total_invoices' => 4, 'needs_review' => 3, 'submitted' => 1], 'Only a linked invoice in PENDING_APPROVAL counts as submitted.');
check($review->get($upload['id'], $uploader)['can_submit'] === false, 'A submitted invoice is no longer eligible for submission.');
check(failure(fn () => $review->submit($confirmed['invoice_id'], $uploader))[0] === InvoiceSubmissionConflictException::class, 'Duplicate submission does not overwrite the current invoice status.');
check(failure(fn () => $review->submit($confirmed['invoice_id'], $readOnly))[0] === IngestionForbiddenException::class, 'Submission requires invoices create.');
check(failure(fn () => $review->submit($confirmed['invoice_id'], $other))[0] === IngestionForbiddenException::class, 'Submission still requires invoices create.');
check((int) $invoice['VENDOR_ID'] === 1001 && $invoice['INVOICE_NUMBER'] === 'BRH-1' && $invoice['INVOICE_DATE'] === '2026-11-14' && $invoice['DUE_DATE'] === '2026-12-14', 'The invoice header holds the reviewed values.');
check($invoice['VENDOR_LOCATION'] === 'Corrected location, Suite 2, Portland, OR 97201', 'The confirmed invoice stores the reviewer-corrected location.');
check((float) $invoice['TOTAL_AMOUNT'] === 118.0 && (float) $invoice['TAX_AMOUNT'] === 18.0 && $invoice['CURRENCY_CODE'] === 'INR', 'Amounts and currency are stored.');
check($invoice['SOURCE_FILENAME'] === 'blue-river.txt'
    && json_decode($invoice['AI_EXTRACTION_JSON'], true)['invoice_number'] === 'BRH-1'
    && json_decode($invoice['AI_EXTRACTION_JSON'], true)['vendor']['location'] === '12 River Road, Springfield, IL 62704',
    'The original file name and unedited extraction are kept on the invoice.');
$items = $db->select('SELECT * FROM INVOICE_ITEMS WHERE INVOICE_ID = :id ORDER BY LINE_NUMBER', ['id' => $confirmed['invoice_id']]);
check(count($items) === 1 && (int) $items[0]['LINE_NUMBER'] === 1 && (int) $items[0]['GL_ACCOUNT_ID'] === 2001 && $items[0]['PROJECT_CODE'] === 'PRJ-104' && (float) $items[0]['LINE_AMOUNT'] === 100.0, 'Lines are stored with their GL account and project.');
check($confirmed['upload']['status'] === 'CONFIRMED' && $confirmed['upload']['invoice_id'] === 3001, 'The upload becomes CONFIRMED with its invoice ID.');
$after = $review->get($upload['id'], $uploader);
check($after['invoice_id'] === 3001 && $after['can_confirm'] === false && $after['problems'] === [] && $after['review']['due_date'] === '2026-12-14', 'After confirmation the review shows the confirmed values, read-only.');
[$class, , $message] = failure(fn () => $review->save($upload['id'], $uploader, $complete));
check($class === IngestionValidationException::class && str_contains($message, 'already confirmed as invoice #3001'), 'A confirmed upload can no longer be changed here.');
check(failure(fn () => $review->confirm($upload['id'], $uploader, $complete))[0] === IngestionValidationException::class, 'Confirming twice is refused.');
check(failure(fn () => $uploads->submitText($upload['id'], $uploader, ['text' => 'New text for this upload', 'source' => 'ocr']))[0] === IngestionValidationException::class, 'A confirmed upload cannot be read again.');

// The same bill from the same vendor cannot become a second invoice.
$copy = $newText('blue-river-copy.txt', $gst . "\n");
[$class, $problems, $message] = failure(fn () => $review->confirm($copy['id'], $uploader, $complete));
check($class === ReviewIncompleteException::class && str_contains($message, 'already exists as invoice #3001'), 'A bill number already invoiced for that vendor is refused.');

// Two lines, quantities with 4 decimals, made by hand for a document nothing could read.
$manual = [
    'vendor_id' => '1002', 'invoice_number' => 'AC-9', 'invoice_date' => '2026-12-01', 'due_date' => '2026-12-31', 'currency' => 'usd',
    'subtotal' => '45', 'tax' => '0', 'total' => '45.00',
    'lines' => [
        ['description' => 'Paper  A4', 'quantity' => '2.5', 'unit_price' => '10.0000', 'amount' => '25.00', 'gl_account_id' => 2001],
        ['description' => 'Pens', 'quantity' => '1', 'unit_price' => '20', 'amount' => '20', 'gl_account_id' => '2002', 'project_code' => ''],
    ],
];
$second = $review->confirm($receipt['id'], $uploader, $manual);
$lines = $db->select('SELECT DESCRIPTION, QUANTITY, UNIT_PRICE, LINE_AMOUNT, GL_ACCOUNT_ID, PROJECT_CODE FROM INVOICE_ITEMS WHERE INVOICE_ID = :id ORDER BY LINE_NUMBER', ['id' => $second['invoice_id']]);
check($second['invoice_id'] === 3002 && count($lines) === 2 && $lines[0]['DESCRIPTION'] === 'Paper A4' && (float) $lines[0]['QUANTITY'] === 2.5, 'Several lines are stored in order; spaces are tidied.');
check((int) $lines[1]['GL_ACCOUNT_ID'] === 2002 && $lines[1]['PROJECT_CODE'] === null, 'IDs sent as text are accepted; an empty project is stored as none.');
check($db->selectOne('SELECT CURRENCY_CODE FROM INVOICES WHERE INVOICE_ID = 3002')['CURRENCY_CODE'] === 'USD', 'Currency codes are stored in upper case.');
check(!$db->pdo->inTransaction(), 'No transaction is left open.');


// A bill split from a multi-bill PDF is reviewed and confirmed on its own; the original cannot be.
file_put_contents("$work/two.pdf", "%PDF-1.4\n% two bills\n");
$two = $uploads->store("$work/two.pdf", 'two.pdf', $uploader, false)['upload'];
$page = static fn (string $number, string $amount): string => "Acme Office Supplies\nInvoice No: $number\nInvoice Date: 01/12/2026\nDue Date: 31/12/2026\nSubtotal $amount\nTax 0.00\nTotal $amount USD";
$uploads->submitText($two['id'], $uploader, ['text' => $page('SPL-1', '10.00') . "\f" . $page('SPL-2', '20.00'), 'source' => 'pdf_text']);
$parts = $uploads->split($two['id'], $uploader)['bills'];
$partReview = $review->get($parts[1]['id'], $uploader);
check($partReview['review']['invoice_number'] === 'SPL-2' && $partReview['review']['total'] === '20.00' && $partReview['review']['vendor_id'] === 1002, 'A split bill gets its own review draft.');
$partDraft = $partReview['review'];
$partDraft['lines'][0]['gl_account_id'] = 2001;
$partInvoice = $review->confirm($parts[1]['id'], $uploader, $partDraft);
check($partInvoice['upload']['status'] === 'CONFIRMED' && $db->selectOne('SELECT SOURCE_FILENAME FROM INVOICES WHERE INVOICE_ID = :id', ['id' => $partInvoice['invoice_id']])['SOURCE_FILENAME'] === 'two (page 2).pdf', 'A split bill becomes its own invoice, named after its pages.');
[$class, , $message] = failure(fn () => $review->confirm($two['id'], $uploader, $partDraft));
check($class === IngestionValidationException::class && str_contains($message, 'split'), 'The original of a split PDF cannot be confirmed itself.');
// ---- Approval hand-off: Approvals sets the required levels and writes one SUBMITTED row per submit or resubmit ----------
$stateOf = static fn (int $invoiceId): array => $db->selectOne(
    'SELECT STATUS, CURRENT_APPROVAL_LEVEL, REQUIRED_APPROVAL_LEVELS, UPDATED_AT FROM INVOICES WHERE INVOICE_ID = :id',
    ['id' => $invoiceId]
);
$logsFor = static fn (int $invoiceId): array => $db->select(
    'SELECT APPROVAL_LEVEL, ACTION_TYPE, MODIFIED_BY, MODIFIED_BY_USER_ID FROM APPROVAL_LOGS WHERE INVOICE_ID = :id ORDER BY APPROVAL_LOG_ID',
    ['id' => $invoiceId]
);
$billFor = static function (string $name, string $number, string $amount) use ($newText, $review, $uploader): array {
    $upload = $newText($name, "Acme Office Supplies\nInvoice No: $number\nInvoice Date: 01/12/2026\nDue Date: 31/12/2026\nSubtotal $amount\nTax 0.00\nTotal $amount USD\n");
    $draft = $review->get($upload['id'], $uploader)['review'];
    $draft['lines'][0]['gl_account_id'] = 2001;
    return $review->confirm($upload['id'], $uploader, $draft);
};

$state = $stateOf($confirmed['invoice_id']);
check($state['STATUS'] === 'PENDING_APPROVAL' && (int) $state['CURRENT_APPROVAL_LEVEL'] === 0 && (int) $state['REQUIRED_APPROVAL_LEVELS'] === 1 && $state['UPDATED_AT'] !== null, 'A bill of 118.00 is submitted with one required level, level 0 and UPDATED_AT set.');
$logs = $logsFor($confirmed['invoice_id']);
check(count($logs) === 1 && $logs[0]['ACTION_TYPE'] === 'SUBMITTED' && (int) $logs[0]['APPROVAL_LEVEL'] === 1 && $logs[0]['MODIFIED_BY'] === 'uploader' && (int) $logs[0]['MODIFIED_BY_USER_ID'] === 7, 'Submitting writes exactly one SUBMITTED row at level 1 for the session user.');
check(failure(fn () => $review->submit($confirmed['invoice_id'], $uploader))[0] === InvoiceSubmissionConflictException::class && count($logsFor($confirmed['invoice_id'])) === 1, 'A second submit is refused and writes no second SUBMITTED row.');

$big = $billFor('big.txt', 'BIG-1', '600.00');
$review->submit($big['invoice_id'], $uploader);
check((int) $stateOf($big['invoice_id'])['REQUIRED_APPROVAL_LEVELS'] === 2 && (int) $logsFor($big['invoice_id'])[0]['APPROVAL_LEVEL'] === 1, 'A bill over the 500 threshold requires two levels; its SUBMITTED row is still level 1.');

$guarded = $billFor('guarded.txt', 'GRD-1', '30.00');
check(failure(fn () => $review->submit($guarded['invoice_id'], $other))[0] === IngestionForbiddenException::class && $stateOf($guarded['invoice_id'])['STATUS'] === 'EXTRACTED' && $logsFor($guarded['invoice_id']) === [], 'A read/update user cannot submit without invoices create.');
check(failure(fn () => $review->submit($guarded['invoice_id'], $readOnly))[0] === IngestionForbiddenException::class && $stateOf($guarded['invoice_id'])['STATUS'] === 'EXTRACTED', 'Submitting needs invoices create; a read-only user changes nothing.');
$adminSubmit = $review->submit($guarded['invoice_id'], $admin);
check($adminSubmit['status'] === 'PENDING_APPROVAL' && $logsFor($guarded['invoice_id'])[0]['MODIFIED_BY'] === 'admin', 'An admin can submit any bill, and the log names the admin.');

$plain = $billFor('plain.txt', 'PLN-1', '25.00');
check(failure(fn () => $review->resubmit($plain['invoice_id'], $uploader))[0] === InvoiceSubmissionConflictException::class && $stateOf($plain['invoice_id'])['STATUS'] === 'EXTRACTED' && $logsFor($plain['invoice_id']) === [], 'Resubmitting a bill that was never submitted is refused and changes nothing.');

$rejected = $billFor('rejected.txt', 'REJ-1', '40.00');
$review->submit($rejected['invoice_id'], $uploader);
$db->execute("UPDATE INVOICES SET STATUS = 'REJECTED', REQUIRED_APPROVAL_LEVELS = 9 WHERE INVOICE_ID = :id", ['id' => $rejected['invoice_id']]);
check($review->get($rejected['upload']['id'], $uploader)['can_resubmit'] === true && $review->get($rejected['upload']['id'], $uploader)['can_submit'] === false, 'A rejected bill can be resubmitted and cannot be submitted.');
$again = $review->resubmit($rejected['invoice_id'], $uploader);
check($again['status'] === 'PENDING_APPROVAL' && $again['invoice_id'] === (int) $rejected['invoice_id'] && $again['upload_id'] === (int) $rejected['upload']['id'], 'Resubmission returns the same shape as submission.');
$state = $stateOf($rejected['invoice_id']);
check($state['STATUS'] === 'PENDING_APPROVAL' && (int) $state['REQUIRED_APPROVAL_LEVELS'] === 1, 'Resubmission recomputes the required levels from the threshold.');
$logs = $logsFor($rejected['invoice_id']);
check(count($logs) === 2 && $logs[1]['ACTION_TYPE'] === 'SUBMITTED' && (int) $logs[1]['APPROVAL_LEVEL'] === 1, 'Resubmission adds a second SUBMITTED row at level 1.');
check(failure(fn () => $review->resubmit($rejected['invoice_id'], $uploader))[0] === InvoiceSubmissionConflictException::class && $review->get($rejected['upload']['id'], $uploader)['can_resubmit'] === false, 'A pending bill cannot be resubmitted again.');

$sharedUpload = $newText('shared-confirm.txt', "Acme Office Supplies Ltd\nInvoice No: SHARED-1\nInvoice Date: 01/12/2026\nDue Date: 31/12/2026\nSubtotal 30.00\nTax 0.00\nTotal 30.00 USD\n");
$sharedDraft = $review->get($sharedUpload['id'], $uploader)['review'];
$sharedDraft['lines'][0]['gl_account_id'] = 2001;
$confirmedByUpdater = $review->confirm($sharedUpload['id'], $other, $sharedDraft);
check($confirmedByUpdater['upload']['status'] === 'CONFIRMED', 'A read/update user can confirm another uploader\'s shared upload.');
$sharedDraft['location'] = 'Updated shared location';
check($review->revise($sharedUpload['id'], $other, $sharedDraft)['review']['location'] === 'Updated shared location', 'A read/update user can revise an eligible shared invoice.');
check(failure(fn () => $review->revise($sharedUpload['id'], $readCreate, $sharedDraft))[0] === IngestionForbiddenException::class, 'Read/create users cannot revise without invoices update.');
check(failure(fn () => $review->submit($confirmedByUpdater['invoice_id'], $other))[0] === IngestionForbiddenException::class, 'A read/update user cannot submit without create.');
check($review->submit($confirmedByUpdater['invoice_id'], $readCreate)['status'] === 'PENDING_APPROVAL', 'A read/create user can submit a shared confirmed invoice.');

echo "Review step: {$checks} checks passed (SQLite stand-in; Oracle not exercised).\n";
