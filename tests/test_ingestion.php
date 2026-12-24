<?php
/**
 * Purpose: Checks the Team 2 extraction contract and upload service with a SQLite stand-in (Oracle is not exercised).
 *
 * @author    Team 2 (Ingestion)
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/ingestion/service.php';
require_once dirname(__DIR__) . '/app/ingestion/rules_extractor.php';
require_once dirname(__DIR__) . '/app/ingestion/server_reader.php';

$checks = 0;
function check(bool $condition, string $message): void
{
    global $checks;
    $checks++;
    if (!$condition) {
        throw new RuntimeException('FAILED: ' . $message);
    }
}
function expectException(string $class, callable $action, string $message): void
{
    try {
        $action();
    } catch (Throwable $error) {
        check($error instanceof $class, $message . ' (got ' . get_class($error) . ': ' . $error->getMessage() . ')');
        return;
    }
    check(false, $message . ' (no exception)');
}
function issueFor(array $contract, string $field, string $severity): bool
{
    foreach ($contract['issues'] as $issue) {
        if ($issue['field'] === $field && $issue['severity'] === $severity) {
            return true;
        }
    }
    return false;
}

/** Translates the few Oracle-only pieces of SQL this service uses; not an Oracle substitute. */
final class IngestionTestDatabase
{
    public PDO $pdo;
    private int $sequence = 5999;

    public function __construct()
    {
        $this->pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_CASE => PDO::CASE_UPPER]);
        $this->pdo->exec('CREATE TABLE INVOICE_UPLOADS (UPLOAD_ID INTEGER PRIMARY KEY, COMPANY_ID INTEGER, UPLOADED_BY INTEGER, ORIGINAL_FILENAME TEXT NOT NULL,
            STORED_FILENAME TEXT UNIQUE, MIME_TYPE TEXT NOT NULL CHECK (MIME_TYPE IN (\'application/pdf\', \'image/png\', \'image/jpeg\', \'text/plain\', \'application/vnd.openxmlformats-officedocument.wordprocessingml.document\')), FILE_SIZE_BYTES INTEGER NOT NULL, FILE_SHA256 TEXT NOT NULL,
            STATUS TEXT NOT NULL DEFAULT \'UPLOADED\' CHECK (STATUS IN (\'UPLOADED\', \'EXTRACTED\', \'CONFIRMED\', \'DISCARDED\', \'SPLIT\')),
            TEXT_SOURCE TEXT CHECK (TEXT_SOURCE IS NULL OR TEXT_SOURCE IN (\'pdf_text\', \'ocr\', \'text_file\', \'docx\')), RAW_TEXT TEXT, OCR_CONFIDENCE REAL, READ_DURATION_MS INTEGER, EXTRACTION_JSON TEXT CHECK (EXTRACTION_JSON IS NULL OR json_valid(EXTRACTION_JSON)),
            ERROR_MESSAGE TEXT, SERVER_SOURCE TEXT, SERVER_TEXT TEXT, SERVER_CONFIDENCE REAL, SERVER_READ_MS INTEGER, SERVER_EXTRACTION_JSON TEXT, SERVER_ERROR TEXT, SERVER_REUSED_FROM INTEGER, PARENT_UPLOAD_ID INTEGER, PAGE_FROM INTEGER, PAGE_TO INTEGER, SERVER_READ_AT TEXT, READING_CHOICE TEXT NOT NULL DEFAULT \'browser\', INVOICE_ID INTEGER, CREATED_AT TEXT DEFAULT CURRENT_TIMESTAMP, UPDATED_AT TEXT DEFAULT CURRENT_TIMESTAMP)');
    }

    private function sql(string $sql): string
    {
        $sql = (string) preg_replace('/^\s*BEGIN\s+(.*);\s*END;\s*$/s', '$1', $sql);
        $sql = (string) preg_replace('/FETCH FIRST (\d+) ROWS ONLY/', 'LIMIT $1', $sql);
        $sql = (string) preg_replace("/TO_CHAR\\((\\w+), 'YYYY-MM-DD HH24:MI:SS'\\)/", '$1', $sql);
        $sql = str_replace(['SYSTIMESTAMP', ' FOR UPDATE'], ['CURRENT_TIMESTAMP', ''], $sql);
        if (str_contains($sql, 'INVOICE_UPLOADS_SEQ.NEXTVAL')) {
            $sql = str_replace('INVOICE_UPLOADS_SEQ.NEXTVAL', (string) ++$this->sequence, $sql);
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
    public function selectOne(string $sql, array $params = []): ?array { return $this->select($sql, $params)[0] ?? null; }
    public function beginTransaction(): void { $this->pdo->beginTransaction(); }
    public function commit(): void { $this->pdo->commit(); }
    public function rollback(): void { $this->pdo->rollBack(); }
}

final class BrokenExtractor implements InvoiceExtractor
{
    public function extract(string $text): array { return ['lines' => 'not a list']; }
}

// ---- Contract ----------------------------------------------------------------

$good = IngestionContract::normalize([
    'extractor' => 'test',
    'vendor' => ['name' => "  Acme\n Supplies ", 'tax_id' => null, 'location' => "  12 Main\n Road  "],
    'invoice_number' => 'INV-1', 'invoice_date' => '2026-12-01', 'due_date' => '2026-12-31', 'currency' => 'usd',
    'subtotal' => '100', 'tax' => 8, 'total' => 108.0,
    'lines' => [['description' => 'A', 'quantity' => '2', 'unit_price' => '50', 'amount' => '100.00']],
    'confidence' => 91.256,
]);
check($good['vendor']['name'] === 'Acme Supplies', 'Whitespace in text fields is collapsed.');
check($good['vendor']['location'] === '12 Main Road', 'Vendor location is normalized as optional contract text.');
check($good['currency'] === 'USD', 'Currency is upper-cased.');
check([$good['subtotal'], $good['tax'], $good['total']] === ['100.00', '8.00', '108.00'], 'Money becomes 2-decimal strings from strings, ints and floats.');
check($good['lines'][0]['quantity'] === '2.0000' && $good['lines'][0]['line_number'] === 1, 'Quantities keep 4 decimals; lines are numbered.');
check($good['confidence'] === 91.26, 'Confidence is rounded to 2 decimals.');
check($good['issues'] === [] && IngestionContract::isConfirmable($good), 'A consistent invoice has no issues.');

$bad = IngestionContract::normalize([
    'invoice_date' => '2026-02-30', 'due_date' => '2026-01-01', 'currency' => '$',
    'subtotal' => '100.00', 'tax' => '8.00', 'total' => '108.01',
    'lines' => [['description' => '', 'quantity' => '0', 'unit_price' => '1.00', 'amount' => '1,000.00'],
                ['description' => 'B', 'quantity' => '3', 'unit_price' => '10', 'amount' => '31.00']],
]);
check(issueFor($bad, 'invoice_date', 'error') && $bad['invoice_date'] === null, 'Impossible dates are rejected.');
check(issueFor($bad, 'currency', 'error'), 'Bad currency is flagged.');
check(issueFor($bad, 'total', 'error'), 'Total that is not subtotal + tax is an error (database rule).');
check(issueFor($bad, 'lines[1].description', 'error') && issueFor($bad, 'lines[1].quantity', 'error'), 'Empty description and zero quantity are flagged.');
check(issueFor($bad, 'lines[1].amount', 'error'), 'Thousands separators are rejected, not guessed.');
check(issueFor($bad, 'lines[2].amount', 'warning'), 'Amount different from quantity × price is a warning.');
check(issueFor($bad, 'vendor.name', 'error') && issueFor($bad, 'invoice_number', 'error'), 'Missing required fields are errors.');
check(!IngestionContract::isConfirmable($bad), 'Errors block confirmation.');
check(issueFor(IngestionContract::normalize(['subtotal' => '1.005']), 'subtotal', 'error'), 'Too many decimals are not silently rounded.');
check(issueFor(IngestionContract::normalize(['subtotal' => '10.00', 'lines' => [['description' => 'x', 'quantity' => 1, 'unit_price' => 5, 'amount' => 5]]]), 'subtotal', 'warning'), 'Lines not adding up to subtotal is a warning.');
check(issueFor(IngestionContract::normalize(['invoice_date' => '2026-12-05', 'due_date' => '2026-12-01']), 'due_date', 'error'), 'Due date before invoice date is an error.');
expectException(InvalidArgumentException::class, fn () => IngestionContract::normalize(['lines' => ['a' => []]]), 'Lines must be a list.');
expectException(InvalidArgumentException::class, fn () => IngestionContract::normalize(['vendor' => 'Acme']), 'Vendor must be an object.');
expectException(InvalidArgumentException::class, fn () => IngestionContract::normalize(['issues' => [['field' => 'x', 'severity' => 'fatal', 'message' => 'm']]]), 'Unknown issue severity is rejected.');
$mock = IngestionContract::normalize((new MockInvoiceExtractor())->extract('anything'));
check(IngestionContract::isConfirmable($mock) && issueFor($mock, 'extractor', 'warning'), 'Mock output satisfies the contract and warns that it is a mock.');
check(InvoiceUploadService::cleanFilename("..\\..\\C:/x/evil\x07.pdf") === 'evil.pdf', 'Paths and control characters are removed from file names.');

// ---- Rule-based parser -------------------------------------------------------

foreach (['1,234.56' => '1234.56', '1,23,456.78' => '123456.78', '1.234,56' => '1234.56', '12,50' => '12.50', '1,234' => '1234',
          '1.200.00' => '1200.00', '1.234.567' => '1234567', '850' => '850'] as $raw => $normalized) {
    // PHP turns numeric-looking keys such as '850' into integers, hence the cast.
    check(RuleBasedInvoiceExtractor::normalizeAmount((string) $raw) === $normalized, "Amount {$raw} reads as {$normalized}.");
}
$rules = new RuleBasedInvoiceExtractor('DMY');
$parse = static fn (string $text, string $order = 'DMY') => IngestionContract::normalize((new RuleBasedInvoiceExtractor($order))->extract($text));
$gst = $parse("Sharma Traders\nInvoice No: ST-1\nInvoice Date: 05/12/2026\nTaxable Value 1,000.00\nCGST @ 9% 90.00\nSGST @ 9% 90.00\nGrand Total 1,180.00 INR");
check($gst['tax'] === '180.00' && $gst['total'] === '1180.00' && $gst['subtotal'] === '1000.00', 'CGST and SGST are added up; rates are never read as amounts.');
check($gst['invoice_date'] === '2026-12-05' && issueFor($gst, 'invoice_date', 'warning'), 'Ambiguous 05/12/2026 is day/month by default, with a warning.');
check($parse("Invoice Date: 05/12/2026", 'MDY')['invoice_date'] === '2026-05-12', 'MDY setting reads 05/12/2026 as 12 May.');
check($parse("Invoice Date: 13/12/2026", 'MDY')['invoice_date'] === '2026-12-13', 'An unambiguous date ignores the setting.');
$billTo = $parse("Bill To:\nBuyer Corp Pvt Ltd\nInvoice #A-77\nSeller Supplies Ltd\nTotal 50.00");
check($billTo['vendor']['name'] === 'Seller Supplies Ltd', 'The customer in a "Bill To" block is not taken as the vendor.');
$address = $parse("Blue River Hardware Pvt Ltd\n12 River Road\nSpringfield, IL 62704\nGSTIN: 29ABCDE1234F1Z5\nInvoice No: BRH-1\nTotal 50.00");
check($address['vendor']['location'] === '12 River Road, Springfield, IL 62704', 'The address below the vendor name is extracted as one location.');
$pinAddress = $parse("BLUE RIVER HARDWARE PVT LTD\n12 Industrial Estate, Pune 411001 GSTIN: 29ABCDE1234F1Z5\nTAX INVOICE\nInvoice No: BRH-2026-0912\nTotal 5428.00 INR");
check($pinAddress['vendor']['location'] === '12 Industrial Estate, Pune 411001', 'A six-digit Indian PIN is recognized even when OCR puts GSTIN after the address on the same line.');
$inlinePinAddress = $parse("BLUE RIVER HARDWARE PVT LTD, 12 Industrial Estate, Pune 411001 GSTIN: 29ABCDE1234F1Z5\nInvoice No: BRH-2026-0913\nTotal 5428.00 INR");
check($inlinePinAddress['vendor']['location'] === '12 Industrial Estate, Pune 411001', 'An inline vendor address ending in a six-digit PIN is extracted without its vendor name or GSTIN.');
$inlineAddress = $parse("Registered Office: Blue River Hardware Pvt Ltd, 4th Floor, 12 Pine Road\nInvoice No: BRH-2\nTotal 50.00");
check($inlineAddress['vendor']['location'] === '4th Floor, 12 Pine Road', 'An address on the vendor name line is extracted without its registered-office label.');
$customerAddress = $parse("Blue River Hardware Pvt Ltd\nInvoice No: BRH-3\nBill To:\n42 Buyer Road\nSpringfield, IL 62704\nTotal 50.00");
check($customerAddress['vendor']['location'] === null, 'A billing address is not mistaken for the vendor location.');
$idOnly = $parse("Acme Ltd\nTax ID: TAX-0042\nInvoice No: 9\nTotal: 20.00 USD");
check($idOnly['tax'] === null && $idOnly['vendor']['tax_id'] === 'TAX-0042', 'A tax ID number is not read as a tax amount.');
check($parse("Northwind\nInvoice No 5\nSubtotal 10.00\nTotal 12.00")['tax'] === '2.00', 'Missing tax is derived from total minus subtotal.');
check(issueFor($parse("Northwind\nInvoice No 5\nSubtotal 10.00\nTotal 12.00"), 'tax', 'warning'), 'Derived values carry a warning.');
$noise = $parse("Phone 022-67673800\nPIN 400002\nThank you");
check($noise['lines'] === [] && $noise['total'] === null, 'Phone numbers and postcodes are not read as lines or totals.');
check(issueFor($parse("Total 108.00"), 'lines', 'warning'), 'No recognized line items is flagged for the reviewer.');
$receipt = $parse("Payment Receipt\nThank you for choosing Demo services\nTransactionReference:PT0000D20W75\nPayment Date & Time : 27 Nov, 2026 09:57 PM\nAmount Paid (2) : 706.82\nRegistered Office:\nDemo Retail Limited, 3rd floor, Mumbai 400002");
check($receipt['total'] === '706.82' && $receipt['currency'] === 'INR', 'A rupee sign read by OCR as "(2)" is not taken as the amount.');
check($receipt['vendor']['name'] === 'Demo Retail Limited', 'A "Thank you for choosing … services" greeting is not the vendor.');
check($receipt['invoice_number'] === 'PT0000D20W75' && issueFor($receipt, 'invoice_number', 'warning'), 'A receipt without an invoice number uses its transaction reference, with a warning.');
check($parse("Acme Ltd\nInvoice No: A-1\nItems (2): 2 pens\nTotal 10.00")['total'] === '10.00', 'Other bracketed digits are left alone.');
$output = [];
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/ingestion_accuracy.php') . ' --min=95', $output, $exitCode);
check($exitCode === 0, "Parser stays at 95% or better on the sample set:\n" . implode("\n", $output));

// ---- Upload service ----------------------------------------------------------

$work = sys_get_temp_dir() . '/ingestion-test-' . bin2hex(random_bytes(4));
mkdir($work);
$storage = $work . '/uploads';
register_shutdown_function(static function () use ($work): void {
    $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($work, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($items as $item) { $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname()); }
    rmdir($work);
});
$pdf = $work . '/sample.pdf';
file_put_contents($pdf, "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF\n");
$png = $work . '/photo.png';
$image = imagecreatetruecolor(4, 3);
imagepng($image, $png);
$fake = $work . '/fake.pdf';
file_put_contents($fake, "MZ this is really an executable\n");
$empty = $work . '/empty.pdf';
touch($empty);
$big = $work . '/big.pdf';
file_put_contents($big, "%PDF-1.4\n" . str_repeat('x', 3000));

$db = new IngestionTestDatabase();
$service = new InvoiceUploadService($db, $storage, 2048, new MockInvoiceExtractor());
$uploader = ['id' => 7, 'role' => 'non-admin', 'active' => true, 'permissions' => ['invoices' => ['create' => true, 'read' => true, 'update' => true]]];
$reader = ['id' => 8, 'role' => 'non-admin', 'active' => true, 'permissions' => ['invoices' => ['read' => true]]];
$readCreator = ['id' => 10, 'role' => 'non-admin', 'active' => true, 'permissions' => ['invoices' => ['create' => true, 'read' => true]]];
$createOnly = ['id' => 12, 'role' => 'non-admin', 'active' => true, 'permissions' => ['invoices' => ['create' => true]]];
$nobody = ['id' => 9, 'role' => 'non-admin', 'active' => true, 'permissions' => []];
$admin = ['id' => 1, 'role' => 'admin', 'active' => true, 'permissions' => []];

$stored = $service->store($pdf, 'Acme invoice.pdf', $uploader, false);
$upload = $stored['upload'];
check($upload['status'] === 'UPLOADED' && $upload['mime_type'] === 'application/pdf' && $upload['uploaded_by'] === 7, 'A PDF is stored as UPLOADED.');
check($upload['sha256'] === hash_file('sha256', $pdf) && $stored['duplicate_of'] === null, 'Hash is recorded; first upload is not a duplicate.');
/** Stored files as paths relative to the storage root. */
function storedFiles(string $storage): array
{
    $files = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($storage, FilesystemIterator::SKIP_DOTS)) as $file) {
        $files[] = substr($file->getPathname(), strlen($storage) + 1);
    }
    return $files;
}
$storedFiles = storedFiles($storage);
$folder = InvoiceUploadService::datedFolder(new DateTimeImmutable('now'));
check(count($storedFiles) === 1 && preg_match('#^' . preg_quote($folder, '#') . '/[a-f0-9]{32}\.pdf$#', $storedFiles[0]) === 1, 'The file is stored under a random name in this year/month/week folder.');
check(InvoiceUploadService::datedFolder(new DateTimeImmutable('2026-12-08')) === '2026/12/week-2'
    && InvoiceUploadService::datedFolder(new DateTimeImmutable('2026-12-31')) === '2026/12/week-5'
    && InvoiceUploadService::datedFolder(new DateTimeImmutable('2027-01-07')) === '2027/01/week-1', 'Week of month: days 1-7 are week-1, 29-31 are week-5.');
check($service->store($pdf, 'again.pdf', $uploader, false)['duplicate_of'] === $upload['id'], 'Re-uploading the same file reports the earlier upload.');
check($service->store($pdf, 'theirs.pdf', $admin, false)['duplicate_of'] === $upload['id'], 'Admins see duplicates across users.');
check($service->store($png, 'photo.png', $uploader, false)['upload']['mime_type'] === 'image/png', 'A real PNG is accepted.');
expectException(IngestionValidationException::class, fn () => $service->store($fake, 'fake.pdf', $uploader, false), 'A renamed non-PDF is rejected by its contents.');
expectException(IngestionValidationException::class, fn () => $service->store($empty, 'empty.pdf', $uploader, false), 'An empty file is rejected.');
expectException(IngestionValidationException::class, fn () => $service->store($big, 'big.pdf', $uploader, false), 'A file over the limit is rejected.');
expectException(IngestionForbiddenException::class, fn () => $service->store($pdf, 'x.pdf', $reader, false), 'Uploading needs invoices create.');
check(count(storedFiles($storage)) === 4, 'Rejected files leave nothing in storage.');

check(count($service->listUploads($uploader)) === 3 && count($service->listUploads($admin)) === 4, 'Uploaders and admins see the shared workspace.');
check(count($service->listUploads($reader)) === 4, 'A read-only user sees all uploads in the shared workspace.');
check($service->get($upload['id'], $reader)['uploaded_by'] === 7, 'A reader can view another uploader’s upload.');
$readerWorkspace = $service->workspace($reader, []);
$uploaderWorkspace = $service->workspace($uploader, []);
check($readerWorkspace['pagination']['total'] === 4, 'A read-only user sees all shared workspace rows.');
check(array_reduce($readerWorkspace['uploads'], static fn (bool $allReadOnly, array $row): bool => $allReadOnly && !$row['can_edit'], true)
    && $uploaderWorkspace['uploads'][0]['can_edit'], 'Workspace edit controls follow the invoices update permission.');
expectException(IngestionForbiddenException::class, fn () => $service->listUploads($nobody), 'Listing needs invoices read.');
expectException(IngestionForbiddenException::class, fn () => $service->get($upload['id'], $nobody), 'Opening an upload needs invoices read.');
$sharedDuplicate = $service->store($pdf, 'shared-copy.pdf', $readCreator, false);
check($sharedDuplicate['duplicate_of'] === $upload['id'], 'A read/create user detects duplicates across the shared workspace.');

$text = "ACME SUPPLIES\r\nInvoice INV-1\x00\x07\tTotal 108.00";
$extracted = $service->submitText($upload['id'], $uploader, ['text' => $text, 'source' => 'pdf_text', 'confidence' => null]);
check($extracted['status'] === 'EXTRACTED' && $extracted['text_source'] === 'pdf_text', 'Submitting text extracts the upload.');
check($extracted['raw_text'] === "ACME SUPPLIES\nInvoice INV-1\tTotal 108.00", 'Line endings are normalized and control characters removed, tabs kept.');
check($extracted['extraction']['extractor'] === 'mock' && $extracted['extraction']['contract_version'] === '1', 'The stored extraction follows the contract.');
$ocr = $service->submitText($upload['id'], $uploader, ['text' => 'scan text', 'source' => 'ocr', 'confidence' => 87.5]);
check($ocr['ocr_confidence'] === 87.5 && $ocr['extraction']['confidence'] === 87.5, 'OCR confidence is stored and copied into the extraction.');
check($extracted['read_ms'] === null && $service->submitText($upload['id'], $uploader, ['text' => 'timed', 'source' => 'pdf_text', 'read_ms' => 412])['read_ms'] === 412, 'Reading time is optional and stored when sent.');
foreach ([-1, 600001, 1.5, '412'] as $badReadMs) {
    expectException(IngestionValidationException::class, fn () => $service->submitText($upload['id'], $uploader, ['text' => 'x', 'source' => 'ocr', 'read_ms' => $badReadMs]), 'Reading time must be whole milliseconds from 0 to 600000: ' . var_export($badReadMs, true));
}
expectException(IngestionValidationException::class, fn () => $service->submitText($upload['id'], $uploader, ['text' => "  \n ", 'source' => 'ocr']), 'Blank text is rejected.');
expectException(IngestionValidationException::class, fn () => $service->submitText($upload['id'], $uploader, ['text' => str_repeat('a', 30001), 'source' => 'ocr']), 'Text over 30,000 bytes is rejected.');
expectException(IngestionValidationException::class, fn () => $service->submitText($upload['id'], $uploader, ['text' => 'x', 'source' => 'email']), 'Unknown source is rejected.');
expectException(IngestionValidationException::class, fn () => $service->submitText($upload['id'], $uploader, ['text' => 'x', 'source' => 'ocr', 'confidence' => 101]), 'Confidence over 100 is rejected.');
expectException(IngestionNotFoundException::class, fn () => $service->submitText($upload['id'], ['id' => 99] + $uploader, ['text' => 'x', 'source' => 'ocr']), 'Another uploader cannot submit text for this upload.');
expectException(IngestionNotFoundException::class, fn () => $service->submitText($upload['id'], $readCreator, ['text' => 'overwritten', 'source' => 'ocr']), 'A read/create user cannot overwrite another uploader’s extraction.');
check(!$db->pdo->inTransaction(), 'Failed submissions roll back their transaction.');

$db->execute("UPDATE INVOICE_UPLOADS SET STATUS = 'CONFIRMED', INVOICE_ID = 1 WHERE UPLOAD_ID = :id", ['id' => $upload['id']]);
expectException(IngestionValidationException::class, fn () => $service->submitText($upload['id'], $uploader, ['text' => 'x', 'source' => 'ocr']), 'A confirmed upload can no longer change.');

$broken = new InvoiceUploadService($db, $storage, 2048, new BrokenExtractor());
$second = $broken->store($png, 'second.png', $uploader, false)['upload'];
$failed = $broken->submitText($second['id'], $uploader, ['text' => 'text', 'source' => 'ocr']);
check($failed['status'] === 'UPLOADED' && $failed['error'] !== null && $failed['extraction'] === null, 'A broken extractor result is recorded as an error, and the upload can be retried.');

// Uploads stored before dated folders existed keep their flat names and must still open.
$legacyName = str_repeat('ab', 16) . '.pdf';
copy($pdf, $storage . '/' . $legacyName);
$db->execute("INSERT INTO INVOICE_UPLOADS (UPLOAD_ID, UPLOADED_BY, ORIGINAL_FILENAME, STORED_FILENAME, MIME_TYPE, FILE_SIZE_BYTES, FILE_SHA256) VALUES (5000, 7, 'old.pdf', :name, 'application/pdf', 1, 'x')", ['name' => $legacyName]);
check($service->document(5000, $uploader)['path'] === $storage . '/' . $legacyName, 'Old flat storage names still open.');
$db->execute("UPDATE INVOICE_UPLOADS SET STORED_FILENAME = '../../etc/passwd' WHERE UPLOAD_ID = 5000");
expectException(RuntimeException::class, fn () => $service->document(5000, $uploader), 'A tampered stored path is refused.');
$document = $service->document($upload['id'], $uploader);
check($document['mime_type'] === 'application/pdf' && file_get_contents($document['path']) === file_get_contents($pdf), 'The original document can be retrieved by its owner.');
check($service->document($upload['id'], $reader)['mime_type'] === 'application/pdf', 'A read-authorized user can open another uploader’s document.');

// ---- Server reading (second try for unclear documents) -------------------------

$rulesParse = static fn (string $text) => IngestionContract::normalize((new RuleBasedInvoiceExtractor('DMY'))->extract($text));
$clearText = "Blue River Hardware Pvt Ltd\nInvoice No: BRH-1\nInvoice Date: 14/11/2026\nSubtotal 100.00\nTax 18.00\nTotal 118.00 INR";
$clear = $rulesParse($clearText);
check(ReadingQuality::unclearReasons($clear, 92.0, $clearText, 'ocr') === [], 'A complete, confident reading is clear.');
check(ReadingQuality::unclearReasons($clear, null, $clearText, 'pdf_text') === [], 'A PDF text layer has no confidence and is not unclear for that.');
check(count(ReadingQuality::unclearReasons($clear, 41.0, $clearText, 'ocr')) === 1, 'OCR confidence under 60% is unclear.');
check(ReadingQuality::unclearReasons(null, 95.0, $clearText, 'ocr') !== [], 'A failed extraction is unclear.');
$sparse = $rulesParse('Thank you 12.00');
check(in_array('Very little text was found.', ReadingQuality::unclearReasons($sparse, 90.0, 'Thank you 12.00', 'ocr'), true), 'Almost no text is unclear.');
check(preg_grep('/Key values are missing/', ReadingQuality::unclearReasons($rulesParse("Some shop\n" . str_repeat('words ', 10) . "\nTotal 5.00"), 90.0, str_repeat('words ', 10), 'ocr')) !== [], 'Two or more key values missing is unclear.');
$wrongSum = $rulesParse("Acme Ltd\nInvoice No: A-1\nInvoice Date: 01/12/2026\nSubtotal 100.00\nTax 18.00\nTotal 200.00");
check(in_array('The totals do not add up.', ReadingQuality::unclearReasons($wrongSum, 90.0, str_repeat('x', 40), 'ocr'), true), 'Totals that do not add up are unclear.');
$blurryCoastal = "Coastal Print House Ltd\nInvoice No: CPH-3307\nInvoice Date: 1971172026\nFlyers AS colour 1000 1.20 1.20.00\n'Total INR 3,540.00";
$coastal = $rulesParse($blurryCoastal);
check($coastal['invoice_date'] === null, 'An amount such as 1.20.00 is not read as a date (20 Jan 2000).');
check(preg_grep('/subtotal\/tax/', ReadingQuality::unclearReasons($coastal, 66.75, $blurryCoastal, 'ocr')) !== [], 'A total without subtotal and tax, plus a missing date, is unclear.');
check(ReadingQuality::unclearReasons($rulesParse("Metro Cafe\nBill No: 7\nDate: 01/12/2026\nTotal 120.00"), 90.0, str_repeat('x', 40), 'ocr') === [], 'A receipt with only a total is still clear.');
check(ReadingQuality::serverIsBetter($sparse, 40.0, $clear, 90.0), 'A server reading with more values wins.');
check(!ReadingQuality::serverIsBetter($clear, 90.0, $sparse, 99.0), 'A server reading with fewer values loses, whatever its confidence.');
check(!ReadingQuality::serverIsBetter($clear, 88.0, $clear, 91.0) && ReadingQuality::serverIsBetter($clear, 70.0, $clear, 90.0), 'On a tie the server needs clearly (over 5 points) higher confidence.');
check(ReadingQuality::serverIsBetter(null, null, $sparse, 50.0) && !ReadingQuality::serverIsBetter($clear, 90.0, null, null), 'No browser extraction: server wins; no server extraction: browser stays.');

// The real reader needs the portable Python; a small PHP script stands in for it here, driven by a mode file.
$fakeReader = $work . '/fake_reader.php';
$readerMode = $work . '/reader-mode';
file_put_contents($fakeReader, <<<'PHP'
<?php
$mode = trim((string) @file_get_contents(__DIR__ . '/reader-mode'));
$force = in_array('--force-ocr', $argv, true);
file_put_contents(__DIR__ . '/reader-args', json_encode(array_slice($argv, 1)));
$good = "Blue River Hardware Pvt Ltd\nInvoice No: BRH-1\nInvoice Date: 14/11/2026\nSubtotal 100.00\nTax 18.00\nTotal 118.00 INR";
switch ($mode) {
    case 'slow': sleep(5); break;
    case 'garbage': fwrite(STDERR, "Traceback: boom\n"); echo "not json\n"; exit(3);
    case 'error': echo json_encode(['ok' => false, 'error' => 'Unsupported file.']), "\n"; exit(2);
    case 'invalid': echo json_encode(['ok' => true, 'text' => 'x', 'source' => 'fax', 'confidence' => 50]), "\n"; break;
    case 'empty': echo json_encode(['ok' => true, 'text' => 'a b', 'source' => 'ocr', 'confidence' => 30, 'pages' => 1, 'engine' => 'fake', 'warnings' => []]), "\n"; break;
    case 'poor': echo json_encode(['ok' => true, 'text' => "Thank you for shopping with us today\nTotal 5.00", 'source' => 'ocr', 'confidence' => 95.5, 'pages' => 1, 'engine' => 'fake', 'warnings' => []]), "\n"; break;
    case 'bill2': echo json_encode(['ok' => true, 'text' => "Blue River Hardware Pvt Ltd\nInvoice No: BRH-2\nInvoice Date: 15/11/2026\nSubtotal 200.00\nTax 36.00\nTotal 236.00 INR", 'source' => 'ocr', 'confidence' => 91.0, 'pages' => 1, 'engine' => 'fake', 'warnings' => []]), "\n"; break;
    default: echo "progress noise\n", json_encode(['ok' => true, 'text' => $good, 'source' => 'ocr', 'confidence' => 93.25, 'pages' => 1, 'engine' => 'fake', 'warnings' => ['w']]), "\n";
}
PHP);
$lockFile = $work . '/reader.lock';
$serverReader = new ServerReader(PHP_BINARY, $fakeReader, 2, 1, $lockFile);
check($serverReader->isAvailable() && !(new ServerReader($work . '/missing-python', $fakeReader))->isAvailable(), 'The reader is available only when the Python and script exist.');
expectException(ServerReaderUnavailableException::class, fn () => (new ServerReader($work . '/missing-python', $fakeReader))->read($png), 'A missing reader says it is not set up.');
file_put_contents($readerMode, 'good');
$readResult = $serverReader->read($png, true);
check($readResult['source'] === 'ocr' && $readResult['confidence'] === 93.25 && str_contains($readResult['text'], 'BRH-1'), 'The last JSON line of the reader output is the result.');
check($readResult['read_ms'] >= 0 && $readResult['engine'] === 'fake' && $readResult['warnings'] === ['w'], 'Reading time, engine and warnings come back.');
check(json_decode(file_get_contents($work . '/reader-args'), true) === [$png, '--force-ocr'], 'The file and --force-ocr are passed as separate arguments (no shell).');
foreach (['garbage' => 'stopped unexpectedly', 'error' => 'Unsupported file', 'invalid' => 'invalid result', 'slow' => 'longer than 2 seconds'] as $mode => $expected) {
    file_put_contents($readerMode, $mode);
    try {
        $serverReader->read($png);
        check(false, "Reader mode {$mode} should fail.");
    } catch (ServerReaderFailedException $exception) {
        check(str_contains($exception->getMessage(), $expected), "Reader failure '{$mode}' is reported: " . $exception->getMessage());
    }
}
$held = fopen($lockFile, 'c');
flock($held, LOCK_EX);
file_put_contents($readerMode, 'good');
expectException(ServerReaderBusyException::class, fn () => $serverReader->read($png), 'A second reading waits for the first, then reports busy.');
flock($held, LOCK_UN);
fclose($held);

$serverService = new InvoiceUploadService($db, $storage, 2048, new RuleBasedInvoiceExtractor('DMY'), $serverReader);
check($serverService->serverReadAvailable() && !$service->serverReadAvailable(), 'Server reading is offered only when a reader is configured.');
$unclearUpload = $serverService->store($png, 'blurry.png', $uploader, false)['upload'];
$blurry = $serverService->submitText($unclearUpload['id'], $uploader, ['text' => "8lue R1ver\nlnvoice ... 1l8.0O\nthank you for your business", 'source' => 'ocr', 'confidence' => 38.0]);
check($blurry['needs_server_read'] === true && $blurry['unclear_reasons'] !== [] && $blurry['server_reading'] === null, 'A blurry browser reading asks for a server reading.');
check($blurry['reading_choice'] === 'browser', 'Until the server reads it, the browser reading is used.');
expectException(IngestionForbiddenException::class, fn () => $serverService->serverRead($unclearUpload['id'], $reader), 'Server reading needs invoices create.');
expectException(IngestionNotFoundException::class, fn () => $serverService->serverRead($unclearUpload['id'], ['id' => 99] + $uploader), 'Another uploader cannot ask for a server reading.');
expectException(ServerReaderUnavailableException::class, fn () => $service->serverRead($unclearUpload['id'], $uploader), 'Without a reader, server reading is unavailable.');
file_put_contents($readerMode, 'good');
$better = $serverService->serverRead($unclearUpload['id'], $uploader);
check($better['reading_choice'] === 'server' && $better['server_reading']['used'] === true && $better['status'] === 'EXTRACTED', 'A better server reading is used.');
check($better['extraction']['invoice_number'] === 'BRH-1' && str_contains($better['raw_text'], 'Blue River'), 'The page shows the server text and values once they are used.');
check($better['server_reading']['confidence'] === 93.25 && $better['server_reading']['source'] === 'ocr' && $better['server_reading']['error'] === null, 'Server confidence and source are stored.');
check($better['needs_server_read'] === false && $better['ocr_confidence'] === 38.0, 'After a server reading it is not asked for again; the browser values stay on record.');
check(!(json_decode(file_get_contents($work . '/reader-args'), true)[1] ?? false), 'A photo is not forced into OCR mode (it always is OCR).');

$clearUpload = $serverService->store($pdf, 'clear.pdf', $uploader, false)['upload'];
$serverService->submitText($clearUpload['id'], $uploader, ['text' => $clearText, 'source' => 'pdf_text']);
file_put_contents($readerMode, 'poor');
$kept = $serverService->serverRead($clearUpload['id'], $uploader);
check($kept['reading_choice'] === 'browser' && $kept['server_reading']['used'] === false && $kept['extraction']['invoice_number'] === 'BRH-1', 'A worse server reading is stored but the browser reading is kept.');
check(json_decode(file_get_contents($work . '/reader-args'), true)[1] === '--force-ocr', 'A PDF whose text layer was read in the browser is OCRed on the server.');
$resubmitted = $serverService->submitText($clearUpload['id'], $uploader, ['text' => $clearText, 'source' => 'pdf_text']);
check($resubmitted['reading_choice'] === 'browser', 'Submitting text again recomputes which reading is used.');

// A different image: the same file again would get the earlier server reading copied (tested below).
$otherPng = $work . '/other.png';
$otherImage = imagecreatetruecolor(5, 3);
imagepng($otherImage, $otherPng);
$failUpload = $serverService->store($otherPng, 'fail.png', $uploader, false)['upload'];
file_put_contents($readerMode, 'error');
$failedRead = $serverService->serverRead($failUpload['id'], $uploader);
check($failedRead['status'] === 'UPLOADED' && $failedRead['reading_choice'] === 'browser' && str_contains((string) $failedRead['server_reading']['error'], 'Unsupported file'), 'A failed server reading is recorded and the upload is unchanged.');
file_put_contents($readerMode, 'empty');
$emptyRead = $serverService->serverRead($failUpload['id'], $uploader);
check($emptyRead['server_reading']['error'] === 'The server reading found almost no text.' && $emptyRead['reading_choice'] === 'browser', 'Almost no server text is an error, not a reading.');
file_put_contents($readerMode, 'good');
$retried = $serverService->serverRead($failUpload['id'], $uploader);
check($retried['reading_choice'] === 'server' && $retried['server_reading']['error'] === null && $retried['status'] === 'EXTRACTED', 'With no browser reading at all, a good server reading is used.');
check(!$db->pdo->inTransaction(), 'Server reading leaves no open transaction.');

// ---- Duplicate files reuse the earlier server reading -------------------------
$readsBefore = file_get_contents($work . '/reader-args');
file_put_contents($readerMode, 'error'); // A real reading now would fail, so a good result proves the copy.
$again = $serverService->store($otherPng, 'fail-again.png', $uploader, false);
$copied = $again['upload'];
check($again['duplicate_of'] === $failUpload['id'], 'The re-upload is reported as a duplicate.');
check($copied['server_reading'] !== null && $copied['server_reading']['reused'] === true && $copied['server_reading']['error'] === null, 'A duplicate gets the earlier server reading at upload, without OCR.');
check(file_get_contents($work . '/reader-args') === $readsBefore, 'The server reader was not run for the duplicate.');
check($copied['server_reading']['reused_from'] === $failUpload['id'], 'A reader can see the shared source upload ID.');
check($serverService->get($copied['id'], $admin)['server_reading']['reused_from'] === $failUpload['id'], 'Admins see which upload the reading was copied from.');
check($copied['reading_choice'] === 'server' && $copied['status'] === 'EXTRACTED' && $copied['extraction']['invoice_number'] === 'BRH-1', 'With no browser reading yet, the copied reading is used.');
$readReuse = $serverService->store($otherPng, 'read-reuse.png', $readCreator, false);
check($readReuse['duplicate_of'] === $failUpload['id'] && $readReuse['upload']['server_reading']['reused_from'] !== null, 'Read/create users can reuse readings from visible shared uploads.');
$privateReuse = $serverService->store($otherPng, 'private-reuse.png', $createOnly, false);
check($privateReuse['duplicate_of'] === null && $privateReuse['upload']['server_reading'] === null, 'Create-only users cannot discover or reuse another uploader’s duplicate.');
$browserAfter = $serverService->submitText($copied['id'], $uploader, ['text' => $clearText, 'source' => 'pdf_text']);
check($browserAfter['server_reading']['reused'] === true && $browserAfter['needs_server_read'] === false, 'The browser can still read a duplicate; it is not sent to the server again.');
check($browserAfter['browser_extraction']['invoice_number'] === 'BRH-1' && $browserAfter['server_extraction']['invoice_number'] === 'BRH-1', 'Detailed responses carry both readings\' values.');
check(!array_key_exists('browser_extraction', $serverService->listUploads($uploader)[0]), 'The upload list stays light (no per-reading values).');
$reRead = $serverService->serverRead($copied['id'], $uploader);
check(file_get_contents($work . '/reader-args') === $readsBefore && $reRead['server_reading']['reused'] === true, 'Asking for a server reading of a duplicate copies again instead of reading.');
$fresh = $serverService->serverRead($copied['id'], $uploader, true);
check($fresh['server_reading']['reused'] === false && str_contains((string) $fresh['server_reading']['error'], 'Unsupported file'), 'fresh=true reads the file again on the server.');
file_put_contents($work . '/never-read.pdf', "%PDF-1.4\n% never read on the server\n");
$serverService->store($work . '/never-read.pdf', 'first.pdf', $uploader, false);
$noReading = $serverService->store($work . '/never-read.pdf', 'never-read.pdf', $uploader, false)['upload'];
check($noReading['server_reading'] === null, 'A duplicate of a file never read on the server gets no reading.');
file_put_contents($readerMode, 'good');

// ---- Plain-text invoices --------------------------------------------------------
$txt = $work . '/invoice.txt';
file_put_contents($txt, "\xEF\xBB\xBFBlue River Hardware Pvt Ltd\r\nInvoice No: TXT-9\r\nInvoice Date: 14/11/2026\r\nSubtotal 100.00\r\nTax 18.00\r\nTotal 118.00 INR\r\n");
$textUpload = $serverService->store($txt, 'invoice.txt', $uploader, false)['upload'];
check($textUpload['mime_type'] === 'text/plain' && $textUpload['status'] === 'EXTRACTED' && $textUpload['text_source'] === 'text_file', 'A .txt invoice is read and extracted on upload.');
check($textUpload['extraction']['invoice_number'] === 'TXT-9' && $textUpload['extraction']['total'] === '118.00', 'Values come from the text file.');
check(str_starts_with($textUpload['raw_text'], 'Blue River') && !str_contains($textUpload['raw_text'], "\r"), 'The byte-order mark and Windows line ends are removed.');
check($textUpload['needs_server_read'] === false && $textUpload['unclear_reasons'] === [] && $textUpload['read_ms'] >= 0, 'A text file is never sent for OCR.');
expectException(IngestionValidationException::class, fn () => $serverService->serverRead($textUpload['id'], $uploader), 'A text file cannot be re-read on the server.');
expectException(IngestionValidationException::class, fn () => $serverService->submitText($textUpload['id'], $uploader, ['text' => 'Other text here please', 'source' => 'ocr']), 'The browser cannot replace a text file\'s text.');
$document = $serverService->document($textUpload['id'], $uploader);
check($document['mime_type'] === 'text/plain' && str_ends_with($document['path'], '.txt'), 'The original text file is kept and served as text.');
file_put_contents($work . '/latin1.txt', "Caf\xE9 invoice total 10.00");
expectException(IngestionValidationException::class, fn () => $serverService->store($work . '/latin1.txt', 'latin1.txt', $uploader, false), 'A text file that is not UTF-8 is rejected.');
file_put_contents($work . '/long.txt', str_repeat("Line of invoice text\n", 2000));
expectException(IngestionValidationException::class, fn () => $serverService->store($work . '/long.txt', 'long.txt', $uploader, false), 'A text file over 30 KB is rejected.');
file_put_contents($work . '/blank.txt', " \n\t\n");
expectException(IngestionValidationException::class, fn () => $serverService->store($work . '/blank.txt', 'blank.txt', $uploader, false), 'A text file with no text is rejected.');
expectException(IngestionValidationException::class, fn () => $serverService->store($txt, 'invoice.pdf', $uploader, false), 'Text renamed to .pdf is rejected.');
check(!$db->pdo->inTransaction(), 'No transaction is left open.');


// ---- Word (.docx) invoices ------------------------------------------------------------------
$makeDocx = static function (string $path, string $documentXml, bool $stored = false): void {
    $zip = new ZipArchive();
    $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $zip->addFromString('[Content_Types].xml', '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"/>');
    $zip->addFromString('word/document.xml', $documentXml);
    if ($stored) {
        $zip->setCompressionName('word/document.xml', ZipArchive::CM_STORE);
    }
    $zip->close();
};
$wordBody = static fn (string $inner): string => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>' . $inner . '</w:body></w:document>';
$para = static fn (string $text): string => '<w:p><w:r><w:t xml:space="preserve">' . htmlspecialchars($text, ENT_XML1) . '</w:t></w:r></w:p>';
$row = static fn (array $cells): string => '<w:tr>' . implode('', array_map(fn ($cell) => '<w:tc><w:p><w:r><w:t>' . htmlspecialchars($cell, ENT_XML1) . '</w:t></w:r></w:p></w:tc>', $cells)) . '</w:tr>';
$docxXml = $wordBody($para('Blue River Hardware Pvt Ltd') . $para('Invoice No: DOC-7') . '<w:p><w:r><w:t>Invoice Date:</w:t><w:tab/><w:t>14/11/2026</w:t></w:r></w:p>'
    . '<w:tbl>' . $row(['Description', 'Qty', 'Rate', 'Amount']) . $row(['Hammer & nails', '2', '50.00', '100.00']) . '</w:tbl>'
    . $para('Subtotal 100.00') . $para('Tax 18.00') . $para('Total 118.00 INR'));
$docx = $work . '/invoice.docx';
$makeDocx($docx, $docxXml);
$wordUpload = $serverService->store($docx, 'invoice.docx', $uploader, false)['upload'];
check($wordUpload['mime_type'] === DocxReader::MIME && $wordUpload['status'] === 'EXTRACTED' && $wordUpload['text_source'] === 'docx', 'A Word invoice is read and extracted on upload.');
check($wordUpload['extraction']['invoice_number'] === 'DOC-7' && $wordUpload['extraction']['total'] === '118.00' && $wordUpload['extraction']['invoice_date'] === '2026-11-14', 'Values come from the Word text.');
check(str_contains($wordUpload['raw_text'], "Hammer & nails\t2\t50.00\t100.00") && str_contains($wordUpload['raw_text'], "Invoice Date:\t14/11/2026"), 'Table cells and tabs become tab-separated text on one line.');
check($wordUpload['needs_server_read'] === false && $wordUpload['server_reading'] === null, 'A Word file is never sent for OCR.');
check(str_ends_with($serverService->document($wordUpload['id'], $uploader)['path'], '.docx'), 'The original Word file is kept.');
expectException(IngestionValidationException::class, fn () => $serverService->serverRead($wordUpload['id'], $uploader), 'A Word file cannot be re-read on the server.');
$makeDocx($work . '/stored.docx', $docxXml, true);
check($serverService->store($work . '/stored.docx', 'stored.docx', $uploader, false)['upload']['extraction']['invoice_number'] === 'DOC-7', 'Uncompressed Word files are read too.');
expectException(IngestionValidationException::class, fn () => $serverService->store($docx, 'invoice.pdf', $uploader, false), 'A Word file renamed to .pdf is rejected.');
$zipOnly = $work . '/notword.docx';
$notWord = new ZipArchive();
$notWord->open($zipOnly, ZipArchive::CREATE | ZipArchive::OVERWRITE);
$notWord->addFromString('readme.txt', 'Just a zip');
$notWord->close();
expectException(IngestionValidationException::class, fn () => $serverService->store($zipOnly, 'notword.docx', $uploader, false), 'A ZIP that is not a Word document is rejected.');
file_put_contents($work . '/broken.docx', "PK\x03\x04 broken");
expectException(IngestionValidationException::class, fn () => $serverService->store($work . '/broken.docx', 'broken.docx', $uploader, false), 'A damaged Word file is rejected.');
$makeDocx($work . '/empty.docx', $wordBody(''));
expectException(IngestionValidationException::class, fn () => $serverService->store($work . '/empty.docx', 'empty.docx', $uploader, false), 'A Word file without text is rejected.');
$makeDocx($work . '/huge.docx', $wordBody(str_repeat($para(str_repeat('Long line of text ', 20)), 120)));
expectException(IngestionValidationException::class, fn () => $serverService->store($work . '/huge.docx', 'huge.docx', $uploader, false), 'A Word file with more than 30 KB of text is rejected.');
check(DocxReader::text((string) file_get_contents($docx)) !== '' && !DocxReader::isDocx('%PDF-1.4'), 'The Word reader needs no ZIP extension and refuses non-Word bytes.');

// ---- Page breaks and PDFs holding several bills ----------------------------------------------
$billPage = static fn (string $number, string $total): string => "Blue River Hardware Pvt Ltd\nInvoice No: $number\nInvoice Date: 14/11/2026\nTotal $total INR";
$multiText = "Cover letter for our December bills\f" . $billPage('BRH-1', '118.00') . "\fTerms: payment within 30 days\f" . $billPage('BRH-2', '236.00') . "\f" . $billPage('BRH-3', '50.00');
file_put_contents($work . '/three-bills.pdf', "%PDF-1.4\n% three bills\n");
$multi = $serverService->store($work . '/three-bills.pdf', 'three-bills.pdf', $uploader, false)['upload'];
$multiRead = $serverService->submitText($multi['id'], $uploader, ['text' => $multiText . "\n", 'source' => 'pdf_text']);
check(substr_count((string) $multiRead['raw_text'], "\f") === 4, 'Page breaks (form feeds) in the browser text are kept.');
check($multiRead['extraction']['invoice_number'] === 'BRH-1', 'The whole text is still parsed as one document until it is split.');
$proposal = $multiRead['bill_split'];
check($proposal !== null && $proposal['pages'] === 5 && count($proposal['bills']) === 3, 'Three bills are found in a five-page PDF.');
check(array_map(fn ($bill) => [$bill['page_from'], $bill['page_to'], $bill['invoice_number']], $proposal['bills']) === [[1, 3, 'BRH-1'], [4, 4, 'BRH-2'], [5, 5, 'BRH-3']], 'A cover page joins the first bill, a terms page stays with the bill before it.');
check($proposal['bills'][1]['total'] === '236.00' && $proposal['bills'][0]['vendor'] !== null, 'Each proposed bill shows its total and vendor.');
check($serverService->splitProposal($billPage('X-1', '1.00') . "\f" . 'More lines of the same bill') === null, 'A multi-page single bill is not split.');
check($serverService->splitProposal($billPage('X-1', '1.00') . "\f" . $billPage('X-1', '1.00')) === null, 'Pages repeating the same invoice number stay one bill.');
check($serverService->get($wordUpload['id'], $uploader, true)['bill_split'] === null && $serverService->get($upload['id'], $uploader, true)['bill_split'] === null, 'Only PDFs are offered a split.');

expectException(IngestionValidationException::class, fn () => $serverService->split($multi['id'], $uploader, ['bills' => [['page_from' => 1, 'page_to' => 3], ['page_from' => 3, 'page_to' => 5]]]), 'Overlapping page ranges are refused.');
expectException(IngestionValidationException::class, fn () => $serverService->split($multi['id'], $uploader, ['bills' => [['page_from' => 1, 'page_to' => 9], ['page_from' => 2, 'page_to' => 2]]]), 'Pages beyond the end are refused.');
expectException(IngestionValidationException::class, fn () => $serverService->split($multi['id'], $uploader, ['bills' => [['page_from' => 1, 'page_to' => 5]]]), 'A split needs at least two bills.');
expectException(IngestionForbiddenException::class, fn () => $serverService->split($multi['id'], $reader, []), 'Splitting needs invoices create.');
expectException(IngestionForbiddenException::class, fn () => $serverService->split($multi['id'], $readCreator, []), 'Splitting needs invoices update.');
expectException(IngestionValidationException::class, fn () => $serverService->split($wordUpload['id'], $uploader, []), 'Only PDFs can be split.');
check($serverService->get($multi['id'], $uploader)['status'] === 'EXTRACTED', 'A refused split changes nothing.');

$result = $serverService->split($multi['id'], $uploader, []);
$parts = $result['bills'];
check($result['upload']['status'] === 'SPLIT' && $result['upload']['split_into'] === array_column($parts, 'id') && count($parts) === 3, 'Splitting as proposed makes three uploads and marks the original SPLIT.');
check($parts[0]['parent_upload_id'] === $multi['id'] && [$parts[0]['page_from'], $parts[0]['page_to']] === [1, 3] && $parts[0]['original_filename'] === 'three-bills (pages 1-3).pdf', 'Each bill knows its original and its pages.');
check($parts[1]['status'] === 'EXTRACTED' && $parts[1]['extraction']['invoice_number'] === 'BRH-2' && $parts[1]['extraction']['total'] === '236.00' && $parts[1]['raw_text'] === $billPage('BRH-2', '236.00'), 'Each bill has its own pages\' text and values.');
check($parts[2]['bill_split'] === null && $parts[0]['bill_split'] === null, 'Bills split from a PDF are not offered another split.');
check($serverService->document($parts[1]['id'], $uploader)['path'] === $serverService->document($multi['id'], $uploader)['path'] && $serverService->document($parts[1]['id'], $uploader)['filename'] === 'three-bills.pdf', 'A bill shows the original PDF (its pages are page_from to page_to).');
expectException(IngestionValidationException::class, fn () => $serverService->split($multi['id'], $uploader, []), 'A split PDF cannot be split again.');
expectException(IngestionValidationException::class, fn () => $serverService->submitText($multi['id'], $uploader, ['text' => $multiText, 'source' => 'pdf_text']), 'A split PDF can no longer be read again.');
check($serverService->store($work . '/three-bills.pdf', 'again.pdf', $uploader, false)['duplicate_of'] === $multi['id'], 'Uploading the same PDF again points to the original, not to one of its bills.');

file_put_contents($readerMode, 'bill2');
$partRead = $serverService->serverRead($parts[1]['id'], $uploader);
$args = json_decode(file_get_contents($work . '/reader-args'), true);
check(array_slice($args, 1) === ['--force-ocr', '--first-page', '4', '--last-page', '4'] && str_ends_with($args[0], '.pdf'), 'A bill is re-read on the server from the original PDF, only its own pages (OCR, since its text came from the text layer).');
check($partRead['server_reading']['reused'] === false && $partRead['server_reading']['error'] === null, 'A bill never copies the whole PDF\'s server reading.');
file_put_contents($readerMode, 'good');
$partUpload = $serverService->get($parts[1]['id'], $uploader, true);
check($partUpload['extraction']['invoice_number'] === 'BRH-2', 'The bill keeps its own values after a server reading.');
echo "Ingestion contract and upload service: {$checks} checks passed (SQLite stand-in; Oracle not exercised).\n";
