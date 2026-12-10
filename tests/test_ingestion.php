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
            STORED_FILENAME TEXT NOT NULL UNIQUE, MIME_TYPE TEXT NOT NULL, FILE_SIZE_BYTES INTEGER NOT NULL, FILE_SHA256 TEXT NOT NULL,
            STATUS TEXT NOT NULL DEFAULT \'UPLOADED\' CHECK (STATUS IN (\'UPLOADED\', \'EXTRACTED\', \'CONFIRMED\', \'DISCARDED\')),
            TEXT_SOURCE TEXT, RAW_TEXT TEXT, OCR_CONFIDENCE REAL, READ_DURATION_MS INTEGER, EXTRACTION_JSON TEXT CHECK (EXTRACTION_JSON IS NULL OR json_valid(EXTRACTION_JSON)),
            ERROR_MESSAGE TEXT, SERVER_SOURCE TEXT, SERVER_TEXT TEXT, SERVER_CONFIDENCE REAL, SERVER_READ_MS INTEGER, SERVER_EXTRACTION_JSON TEXT, SERVER_ERROR TEXT, SERVER_READ_AT TEXT, READING_CHOICE TEXT NOT NULL DEFAULT \'browser\', INVOICE_ID INTEGER, CREATED_AT TEXT DEFAULT CURRENT_TIMESTAMP, UPDATED_AT TEXT DEFAULT CURRENT_TIMESTAMP)');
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
    'vendor' => ['name' => "  Acme\n Supplies ", 'tax_id' => null],
    'invoice_number' => 'INV-1', 'invoice_date' => '2026-12-01', 'due_date' => '2026-12-31', 'currency' => 'usd',
    'subtotal' => '100', 'tax' => 8, 'total' => 108.0,
    'lines' => [['description' => 'A', 'quantity' => '2', 'unit_price' => '50', 'amount' => '100.00']],
    'confidence' => 91.256,
]);
check($good['vendor']['name'] === 'Acme Supplies', 'Whitespace in text fields is collapsed.');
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
$uploader = ['id' => 7, 'role' => 'non-admin', 'active' => true, 'permissions' => ['invoices' => ['create' => true, 'read' => true]]];
$reader = ['id' => 8, 'role' => 'non-admin', 'active' => true, 'permissions' => ['invoices' => ['read' => true]]];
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

check(count($service->listUploads($uploader)) === 3 && count($service->listUploads($admin)) === 4, 'Non-admins list only their own uploads; admins list all.');
check($service->listUploads($reader) === [], 'A reader with no uploads sees an empty list.');
expectException(IngestionNotFoundException::class, fn () => $service->get($upload['id'], $reader), 'Other users\' uploads look not found.');
expectException(IngestionForbiddenException::class, fn () => $service->listUploads($nobody), 'Listing needs invoices read.');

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
expectException(IngestionNotFoundException::class, fn () => $service->document($upload['id'], $reader), 'Other users cannot open the document.');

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

$failUpload = $serverService->store($png, 'fail.png', $uploader, false)['upload'];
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

echo "Ingestion contract and upload service: {$checks} checks passed (SQLite stand-in; Oracle not exercised).\n";
