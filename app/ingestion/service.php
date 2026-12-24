<?php
/**
 * Purpose: Stores uploaded invoice documents, records their text and draft extraction, and enforces access rules.
 *
 * @author    Team 2 (Ingestion)
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/common/auth/permissions.php';
require_once __DIR__ . '/contract.php';
require_once __DIR__ . '/extractor.php';
require_once __DIR__ . '/server_reader.php';
require_once __DIR__ . '/docx_reader.php';

/** A problem the user can fix; the message is safe to show. */
final class IngestionValidationException extends RuntimeException {}
/** The upload does not exist or belongs to someone else. */
final class IngestionNotFoundException extends RuntimeException {}
/** The user lacks the required `invoices` permission. */
final class IngestionForbiddenException extends RuntimeException {}

final class InvoiceUploadService
{
    /** Detected MIME type => stored file extension. Must match CK_INVOICE_UPLOADS_MIME. */
    public const MIME_EXTENSIONS = ['application/pdf' => 'pdf', 'image/png' => 'png', 'image/jpeg' => 'jpg', 'text/plain' => 'txt',
                                    DocxReader::MIME => 'docx'];
    /** Files whose text the server reads exactly at upload (no OCR, nothing read in the browser) => their text source. */
    public const SERVER_TEXT_TYPES = ['text/plain' => 'text_file', DocxReader::MIME => 'docx'];
    /** Separates pages in a reading's text, so a PDF holding several bills can be split by page. */
    public const PAGE_BREAK = "\f";
    /** Most bills one PDF can be split into. */
    public const MAX_SPLIT_BILLS = 50;
    private const ACCEPTED = 'Only PDF, PNG, JPEG, Word (.docx) and TXT files are accepted.';
    /** PL/SQL string binds hold at most 32,767 bytes; stay below that for CLOB writes. */
    public const MAX_TEXT_BYTES = 30000;
    public const MAX_EXTRACTION_BYTES = 32000;
    /** Very large images can freeze browser OCR; 40 megapixels covers phone photos. */
    public const MAX_IMAGE_PIXELS = 40_000_000;
    public const LIST_LIMIT = 50;
    /** Longest reading time accepted from the browser: 10 minutes. */
    public const MAX_READ_MS = 600000;

    private const COLUMNS = 'UPLOAD_ID, COMPANY_ID, UPLOADED_BY, ORIGINAL_FILENAME, STORED_FILENAME, MIME_TYPE, '
        . 'FILE_SIZE_BYTES, FILE_SHA256, STATUS, TEXT_SOURCE, OCR_CONFIDENCE, READ_DURATION_MS, EXTRACTION_JSON, ERROR_MESSAGE, '
        . 'SERVER_SOURCE, SERVER_CONFIDENCE, SERVER_READ_MS, SERVER_EXTRACTION_JSON, SERVER_ERROR, SERVER_REUSED_FROM, READING_CHOICE, '
        . 'PARENT_UPLOAD_ID, PAGE_FROM, PAGE_TO, '
        . "TO_CHAR(SERVER_READ_AT, 'YYYY-MM-DD HH24:MI:SS') AS SERVER_READ_AT, "
        . "INVOICE_ID, TO_CHAR(CREATED_AT, 'YYYY-MM-DD HH24:MI:SS') AS CREATED_AT";

    private $db;
    private string $storageDir;
    private int $maxBytes;
    private InvoiceExtractor $extractor;
    private ?ServerReader $serverReader;

    public function __construct($db, string $storageDir, int $maxBytes, InvoiceExtractor $extractor, ?ServerReader $serverReader = null)
    {
        $this->db = $db;
        $this->storageDir = rtrim($storageDir, '/\\');
        $this->maxBytes = $maxBytes;
        $this->extractor = $extractor;
        $this->serverReader = $serverReader;
    }

    /** True when the portable Python reader is installed and this web server can start it. */
    public function serverReadAvailable(): bool
    {
        return $this->serverReader !== null && $this->serverReader->isAvailable();
    }

    public function maxBytes(): int
    {
        return $this->maxBytes;
    }

    /**
     * Validates and stores one file, then records it as UPLOADED.
     *
     * @param bool $fromHttpUpload True for files from $_FILES (moved with move_uploaded_file); false in tests.
     * @return array{upload: array<string, mixed>, duplicate_of: ?int}
     */
    public function store(string $tmpPath, string $originalName, array $user, bool $fromHttpUpload = true): array
    {
        $this->requirePermission($user, 'create');
        $size = is_file($tmpPath) ? filesize($tmpPath) : false;
        if ($size === false || $size === 0) {
            throw new IngestionValidationException('The file is empty.');
        }
        if ($size > $this->maxBytes) {
            throw new IngestionValidationException('The file is larger than ' . self::formatBytes($this->maxBytes) . '.');
        }
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($tmpPath);
        $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        // Some systems report a .docx as a plain ZIP; it counts as Word only if it really holds a Word document.
        if ($extension === 'docx' && in_array($mime, [DocxReader::MIME, 'application/zip', 'application/octet-stream'], true)) {
            $mime = DocxReader::isDocx((string) file_get_contents($tmpPath)) ? DocxReader::MIME : 'invalid';
        }
        if (!is_string($mime) || !isset(self::MIME_EXTENSIONS[$mime])) {
            throw new IngestionValidationException(self::ACCEPTED);
        }
        // Text and Word files only with their own extension: a renamed .pdf/.jpg that is really text is a mistake.
        if (isset(self::SERVER_TEXT_TYPES[$mime]) && $extension !== self::MIME_EXTENSIONS[$mime]) {
            throw new IngestionValidationException(self::ACCEPTED);
        }
        $plainText = null;
        if ($mime === DocxReader::MIME) {
            try {
                $plainText = self::cleanText(DocxReader::text((string) file_get_contents($tmpPath)));
            } catch (DocxReadException $exception) {
                throw new IngestionValidationException($exception->getMessage());
            }
            if ($plainText === '') {
                throw new IngestionValidationException('The Word file has no text.');
            }
            if (strlen($plainText) > self::MAX_TEXT_BYTES) {
                throw new IngestionValidationException('The Word file has more than ' . self::MAX_TEXT_BYTES . ' bytes of text; upload one invoice per file.');
            }
        } elseif ($mime === 'text/plain') {
            // A text file is read exactly on the server; it must fit the stored-text limit and be UTF-8.
            if ($size > self::MAX_TEXT_BYTES) {
                throw new IngestionValidationException('Text files can be at most ' . self::formatBytes(self::MAX_TEXT_BYTES) . '.');
            }
            $plainText = (string) file_get_contents($tmpPath);
            if (str_starts_with($plainText, "\xEF\xBB\xBF")) {
                $plainText = substr($plainText, 3);
            }
            if (!mb_check_encoding($plainText, 'UTF-8')) {
                throw new IngestionValidationException('The text file must be saved as UTF-8.');
            }
            $plainText = self::cleanText($plainText);
            if ($plainText === '') {
                throw new IngestionValidationException('The text file has no text.');
            }
        } elseif ($mime !== 'application/pdf') {
            $image = @getimagesize($tmpPath);
            if ($image === false || $image['mime'] !== $mime || $image[0] < 1 || $image[1] < 1) {
                throw new IngestionValidationException('The image file is damaged or not a real PNG/JPEG.');
            }
            if ($image[0] * $image[1] > self::MAX_IMAGE_PIXELS) {
                throw new IngestionValidationException('The image is too large; use a photo of at most 40 megapixels.');
            }
        }

        $sha256 = hash_file('sha256', $tmpPath);
        // Originals are kept permanently (dispute evidence) in year/month/week folders, e.g. 2026/12/week-2/….pdf.
        $storedName = self::datedFolder(new DateTimeImmutable('now')) . '/' . bin2hex(random_bytes(16)) . '.' . self::MIME_EXTENSIONS[$mime];
        $target = $this->storagePath($storedName);
        $this->ensureDirectory(dirname($target));
        $moved = $fromHttpUpload ? move_uploaded_file($tmpPath, $target) : copy($tmpPath, $target);
        if (!$moved) {
            throw new RuntimeException('Could not move the uploaded file into storage.');
        }
        @chmod($target, 0640);

        try {
            $duplicate = $this->findDuplicate($sha256, $user);
            $this->db->execute(
                'INSERT INTO INVOICE_UPLOADS (UPLOAD_ID, UPLOADED_BY, ORIGINAL_FILENAME, STORED_FILENAME, MIME_TYPE, FILE_SIZE_BYTES, FILE_SHA256, STATUS) '
                . 'VALUES (INVOICE_UPLOADS_SEQ.NEXTVAL, :user_id, :original_name, :stored_name, :mime, :size_bytes, :sha256, :status)',
                ['user_id' => (int) $user['id'], 'original_name' => self::cleanFilename($originalName), 'stored_name' => $storedName,
                 'mime' => $mime, 'size_bytes' => $size, 'sha256' => $sha256, 'status' => 'UPLOADED']
            );
            $row = $this->db->selectOne('SELECT UPLOAD_ID FROM INVOICE_UPLOADS WHERE STORED_FILENAME = :stored_name', ['stored_name' => $storedName]);
        } catch (Throwable $error) {
            @unlink($target);
            throw $error;
        }

        $id = (int) $row['UPLOAD_ID'];
        if ($plainText !== null) {
            // Nothing to read in the browser: extract straight away.
            $started = hrtime(true);
            $this->recordText($id, $user, $plainText, self::SERVER_TEXT_TYPES[$mime], null, null, $started);
        } else {
            // The same file was read on the server before: copy that reading instead of running OCR again.
            $this->reuseServerReading($id, $user, $sha256);
        }

        return ['upload' => $this->get($id, $user, $plainText !== null, true), 'duplicate_of' => $duplicate];
    }

    /** Latest uploads visible in the shared workspace. */
    public function listUploads(array $user): array
    {
        $this->requirePermission($user, 'read');
        $order = ' ORDER BY CREATED_AT DESC, UPLOAD_ID DESC FETCH FIRST ' . self::LIST_LIMIT . ' ROWS ONLY';
        $rows = $this->db->select('SELECT ' . self::COLUMNS . ' FROM INVOICE_UPLOADS' . $order);

        return array_map(fn (array $row) => $this->mapRow($row, self::isAdmin($user) || intelliFlowCan($user, 'invoices', 'read')), $rows);
    }

    /** Summary counts follow the same visibility scope as the upload list. */
    public function summary(array $user): array
    {
        $this->requirePermission($user, 'read');
        $sql = <<<'SQL'
SELECT COUNT(DISTINCT u.UPLOAD_ID) AS TOTAL_INVOICES,
       COUNT(DISTINCT CASE WHEN u.STATUS = 'EXTRACTED' THEN u.UPLOAD_ID END) AS NEEDS_REVIEW,
       COUNT(DISTINCT CASE
           WHEN i.STATUS = 'PENDING_APPROVAL' THEN u.UPLOAD_ID
       END) AS SUBMITTED
FROM INVOICE_UPLOADS u
LEFT JOIN INVOICES i ON i.INVOICE_ID = u.INVOICE_ID
WHERE u.STATUS <> 'DISCARDED'
SQL;
        $row = $this->db->selectOne($sql);

        return [
            'total_invoices' => (int) $row['TOTAL_INVOICES'],
            'needs_review' => (int) $row['NEEDS_REVIEW'],
            'submitted' => (int) $row['SUBMITTED'],
        ];
    }

    /**
     * Paginated workspace over upload records; statuses come only from INVOICE_UPLOADS.
     *
     * @param array{search?: mixed, status?: mixed, uploaded_date?: mixed, page?: mixed, page_size?: mixed} $filters
     * @return array{uploads: list<array<string, mixed>>, pagination: array{page: int, page_size: int, total: int, total_pages: int}}
     */
    public function workspace(array $user, array $filters): array
    {
        $this->requirePermission($user, 'read');
        $page = filter_var($filters['page'] ?? 1, FILTER_VALIDATE_INT);
        $pageSize = filter_var($filters['page_size'] ?? 10, FILTER_VALIDATE_INT);
        if ($page === false || $page < 1 || $page > 1000000) {
            throw new IngestionValidationException('Page must be a positive integer.');
        }
        if (!in_array($pageSize, [10, 25, 50], true)) {
            throw new IngestionValidationException('Page size must be 10, 25, or 50.');
        }

        $search = $filters['search'] ?? '';
        $status = $filters['status'] ?? '';
        $uploadedDate = $filters['uploaded_date'] ?? '';
        if (!is_string($search) || mb_strlen($search) > 200) {
            throw new IngestionValidationException('Search text must be 200 characters or fewer.');
        }
        if (!is_string($status) || ($status !== '' && !in_array($status, [
            'UPLOADED', 'EXTRACTED', 'CONFIRMED', 'SUBMITTED', 'APPROVED', 'REJECTED', 'EXPORTED',
        ], true))) {
            throw new IngestionValidationException('Choose a valid workspace status.');
        }
        if (!is_string($uploadedDate) || ($uploadedDate !== '' && (
            !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $uploadedDate, $dateParts)
            || !checkdate((int) $dateParts[2], (int) $dateParts[3], (int) $dateParts[1])
        ))) {
            throw new IngestionValidationException('Upload date must use YYYY-MM-DD.');
        }

        $search = trim(mb_strtolower($search));
        $escapedSearch = strtr($search, ['\\' => '\\\\', '%' => '\\%', '_' => '\\_']);
        $filters = ['search' => $escapedSearch, 'status' => $status, 'uploaded_date' => $uploadedDate];

        $countParams = [];
        $countSql = $this->workspaceCte();
        $countSql .= ' SELECT COUNT(*) AS TOTAL FROM workspace_rows w' . $this->workspaceWhere($filters, $countParams, 'count');
        $total = (int) $this->db->selectOne($countSql, $countParams)['TOTAL'];
        $totalPages = max(1, (int) ceil($total / $pageSize));
        $page = min($page, $totalPages);

        $rowParams = [];
        $rowsSql = $this->workspaceCte();
        $rowsSql .= ' SELECT w.INVOICE_ID, w.UPLOAD_ID, w.FILE_NAME, w.VENDOR_NAME, w.UPLOADED_BY_NAME, '
            . 'w.STATUS, w.STATUS_LABEL, w.CAN_SUBMIT, w.CAN_RESUBMIT, w.CAN_EDIT, w.REVIEWED, w.UPLOADED_AT, w.INVOICE_NUMBER, w.UPLOAD_STATUS '
            . 'FROM workspace_rows w' . $this->workspaceWhere($filters, $rowParams, 'rows')
            . ' ORDER BY w.UPLOADED_AT DESC, w.SORT_ID DESC'
            . ' OFFSET ' . (($page - 1) * $pageSize) . ' ROWS FETCH NEXT ' . $pageSize . ' ROWS ONLY';
        $rows = $this->db->select($rowsSql, $rowParams);

        return [
            'uploads' => array_map(static fn (array $row): array => [
                'invoice_id' => $row['INVOICE_ID'] === null ? null : (int) $row['INVOICE_ID'],
                'upload_id' => $row['UPLOAD_ID'] === null ? null : (int) $row['UPLOAD_ID'],
                'file_name' => $row['FILE_NAME'],
                'vendor' => $row['VENDOR_NAME'],
                'uploaded_by' => $row['UPLOADED_BY_NAME'],
                'status' => $row['STATUS'],
                'status_label' => $row['STATUS_LABEL'],
                'can_submit' => intelliFlowCan($user, 'invoices', 'create') && (int) $row['CAN_SUBMIT'] === 1,
                'can_resubmit' => intelliFlowCan($user, 'invoices', 'create') && (int) $row['CAN_RESUBMIT'] === 1,
                'can_edit' => intelliFlowCan($user, 'invoices', 'update') && (int) $row['CAN_EDIT'] === 1,
                'reviewed' => $row['REVIEWED'] === null ? null : (int) $row['REVIEWED'] === 1,
                'uploaded_at' => $row['UPLOADED_AT'],
                'invoice_number' => $row['INVOICE_NUMBER'],
                'upload_status' => $row['UPLOAD_STATUS'],
            ], $rows),
            'pagination' => [
                'page' => $page,
                'page_size' => $pageSize,
                'total' => $total,
                'total_pages' => $totalPages,
            ],
        ];
    }

    /** Read-only view for invoice records without a linked upload row. */
    public function invoiceRecord(int $id, array $user): array
    {
        $this->requirePermission($user, 'read');
        $scope = '';
        $params = ['id' => $id];
        if (!self::isAdmin($user)) {
            $scope = ' AND (i.CREATED_BY = :created_owner OR EXISTS ('
                . 'SELECT 1 FROM INVOICE_UPLOADS u WHERE u.INVOICE_ID = i.INVOICE_ID AND u.UPLOADED_BY = :upload_owner))';
            $params['created_owner'] = (int) $user['id'];
            $params['upload_owner'] = (int) $user['id'];
        }
        $invoice = $this->db->selectOne(<<<'SQL'
SELECT i.INVOICE_ID, i.INVOICE_NUMBER, i.SOURCE_FILENAME,
       TO_CHAR(i.INVOICE_DATE, 'YYYY-MM-DD') AS INVOICE_DATE,
       TO_CHAR(i.DUE_DATE, 'YYYY-MM-DD') AS DUE_DATE, i.CURRENCY_CODE,
       i.SUBTOTAL_AMOUNT, i.TAX_AMOUNT, i.TOTAL_AMOUNT, i.STATUS, i.VENDOR_LOCATION, v.VENDOR_NAME,
       TO_CHAR(i.CREATED_AT, 'YYYY-MM-DD HH24:MI:SS') AS CREATED_AT
FROM INVOICES i
JOIN VENDORS v ON v.VENDOR_ID = i.VENDOR_ID
WHERE i.INVOICE_ID = :id
SQL . $scope, $params);
        if ($invoice === null) {
            throw new IngestionNotFoundException('Invoice not found.');
        }
        $invoice['LINES'] = $this->db->select(<<<'SQL'
SELECT LINE_NUMBER, DESCRIPTION, QUANTITY, UNIT_PRICE, LINE_AMOUNT, GL_ACCOUNT_ID, PROJECT_CODE
FROM INVOICE_ITEMS
WHERE INVOICE_ID = :id
ORDER BY LINE_NUMBER
SQL, ['id' => $id]);

        return $invoice;
    }

    /** Builds one Oracle CTE for visible upload records and both workspace queries. */
    private function workspaceCte(): string
    {
        return <<<'SQL'
WITH workspace_rows AS (
    SELECT u.INVOICE_ID, u.UPLOAD_ID, u.ORIGINAL_FILENAME AS FILE_NAME,
           COALESCE(v.VENDOR_NAME,
                    JSON_VALUE(u.REVIEW_JSON, '$.vendor_name' RETURNING VARCHAR2(200) NULL ON ERROR),
                    JSON_VALUE(u.EXTRACTION_JSON, '$.vendor.name' RETURNING VARCHAR2(200) NULL ON ERROR),
                    'Pending Identification') AS VENDOR_NAME,
           COALESCE(uploaded_user.DISPLAY_NAME, '—') AS UPLOADED_BY_NAME,
           u.STATUS AS STATUS,
           CASE
               WHEN u.STATUS = 'UPLOADED' THEN 'Uploaded'
               WHEN u.STATUS = 'EXTRACTED' THEN 'Extracted'
               WHEN u.STATUS = 'CONFIRMED' AND linked_invoice.STATUS = 'PENDING_APPROVAL' THEN 'Submitted'
               WHEN u.STATUS = 'CONFIRMED' AND linked_invoice.STATUS = 'APPROVED' THEN 'Approved'
               WHEN u.STATUS = 'CONFIRMED' AND linked_invoice.STATUS = 'REJECTED' THEN 'Rejected'
               WHEN u.STATUS = 'CONFIRMED' AND linked_invoice.STATUS = 'EXPORTED' THEN 'Exported'
               WHEN u.STATUS = 'CONFIRMED' AND linked_invoice.INVOICE_ID IS NULL THEN 'Confirmed'
               WHEN u.STATUS = 'CONFIRMED' AND linked_invoice.STATUS = 'EXTRACTED' THEN 'Confirmed'
               ELSE 'Status unavailable'
           END AS STATUS_LABEL,
           CASE
               WHEN u.STATUS = 'CONFIRMED'
                AND u.INVOICE_ID IS NOT NULL
                AND linked_invoice.STATUS = 'EXTRACTED' THEN 1
               ELSE 0
           END AS CAN_SUBMIT,
           CASE
               WHEN u.STATUS = 'CONFIRMED'
                AND u.INVOICE_ID IS NOT NULL
                AND linked_invoice.STATUS = 'REJECTED' THEN 1
               ELSE 0
           END AS CAN_RESUBMIT,
           CASE
               WHEN u.STATUS IN ('UPLOADED', 'EXTRACTED')
                 OR (u.STATUS = 'CONFIRMED' AND linked_invoice.STATUS IN ('EXTRACTED', 'REJECTED')) THEN 1
               ELSE 0
           END AS CAN_EDIT,
           CASE WHEN u.REVIEW_SAVED_AT IS NULL THEN 0 ELSE 1 END AS REVIEWED,
           TO_CHAR(u.CREATED_AT, 'YYYY-MM-DD HH24:MI:SS') AS UPLOADED_AT,
           COALESCE(JSON_VALUE(u.REVIEW_JSON, '$.invoice_number' RETURNING VARCHAR2(100) NULL ON ERROR),
                    JSON_VALUE(u.EXTRACTION_JSON, '$.invoice_number' RETURNING VARCHAR2(100) NULL ON ERROR)) AS INVOICE_NUMBER,
           u.STATUS AS UPLOAD_STATUS, u.UPLOAD_ID AS SORT_ID
    FROM INVOICE_UPLOADS u
    LEFT JOIN INVOICES linked_invoice
      ON linked_invoice.INVOICE_ID = u.INVOICE_ID AND u.STATUS = 'CONFIRMED'
    LEFT JOIN VENDORS v ON v.VENDOR_ID = JSON_VALUE(u.REVIEW_JSON, '$.vendor_id' RETURNING NUMBER NULL ON ERROR)
    LEFT JOIN APP_USERS uploaded_user ON uploaded_user.USER_ID = u.UPLOADED_BY
    WHERE u.STATUS IN ('UPLOADED', 'EXTRACTED', 'CONFIRMED')
)
SQL;
    }

    /** Adds bound workspace filters; suffixes keep Oracle named binds unique across the count and row queries. */
    private function workspaceWhere(array $filters, array &$params, string $suffix): string
    {
        $conditions = [];
        if ($filters['search'] !== '') {
            $searchConditions = [];
            foreach ([
                'upload' => 'LOWER(TO_CHAR(w.UPLOAD_ID))',
                'file' => 'LOWER(w.FILE_NAME)',
                'vendor' => 'LOWER(w.VENDOR_NAME)',
                'number' => 'LOWER(w.INVOICE_NUMBER)',
            ] as $key => $expression) {
                $name = 'search_' . $key . '_' . $suffix;
                $searchConditions[] = $expression . ' LIKE :' . $name . " ESCAPE '\\'";
                $params[$name] = '%' . $filters['search'] . '%';
            }
            $conditions[] = '(' . implode(' OR ', $searchConditions) . ')';
        }
        if ($filters['status'] !== '') {
            $name = 'status_' . $suffix;
            $conditions[] = "UPPER(REPLACE(w.STATUS_LABEL, ' ', '_')) = :" . $name;
            $params[$name] = $filters['status'];
        }
        if ($filters['uploaded_date'] !== '') {
            $name = 'uploaded_date_' . $suffix;
            $conditions[] = 'SUBSTR(w.UPLOADED_AT, 1, 10) = :' . $name;
            $params[$name] = $filters['uploaded_date'];
        }

        return $conditions === [] ? '' : ' WHERE ' . implode(' AND ', $conditions);
    }

    public function get(int $id, array $user, bool $withText = false, bool $uploadWorkflow = false): array
    {
        if ($uploadWorkflow) {
            $this->requirePermission($user, 'create');
        } else {
            $this->requirePermission($user, 'read');
        }
        $columns = self::COLUMNS . ($withText ? ', RAW_TEXT, SERVER_TEXT' : '');
        $row = $this->db->selectOne('SELECT ' . $columns . ' FROM INVOICE_UPLOADS WHERE UPLOAD_ID = :id', ['id' => $id]);
        if ($uploadWorkflow) {
            $this->requireUploader($row, $user);
        } else {
            $this->requireVisible($row);
        }

        return $this->mapRow($row, self::isAdmin($user) || intelliFlowCan($user, 'invoices', 'read'));
    }

    /**
     * Records text read by the browser (pdf.js or OCR) and runs the extractor on the server.
     *
     * @param array<string, mixed> $input JSON body: text, source, confidence.
     */
    public function submitText(int $id, array $user, array $input): array
    {
        $this->requirePermission($user, 'create');
        $text = $input['text'] ?? null;
        if (!is_string($text) || !mb_check_encoding($text, 'UTF-8')) {
            throw new IngestionValidationException('Provide the document text as a UTF-8 string.');
        }
        $text = self::cleanText($text);
        if ($text === '') {
            throw new IngestionValidationException('No text was found in the document.');
        }
        if (strlen($text) > self::MAX_TEXT_BYTES) {
            throw new IngestionValidationException('The document text is longer than ' . self::MAX_TEXT_BYTES . ' bytes; upload a shorter document.');
        }
        $source = $input['source'] ?? null;
        if (!in_array($source, ['pdf_text', 'ocr'], true)) {
            throw new IngestionValidationException('Source must be pdf_text or ocr.');
        }
        $confidence = $input['confidence'] ?? null;
        if ($confidence !== null && (!(is_int($confidence) || is_float($confidence)) || $confidence < 0 || $confidence > 100)) {
            throw new IngestionValidationException('Confidence must be a number from 0 to 100, or null.');
        }
        // Measured by the browser, so it is informative only; it is range-checked but not trusted for anything else.
        $readMs = $input['read_ms'] ?? null;
        if ($readMs !== null && (!is_int($readMs) || $readMs < 0 || $readMs > self::MAX_READ_MS)) {
            throw new IngestionValidationException('read_ms must be a whole number of milliseconds from 0 to ' . self::MAX_READ_MS . ', or null.');
        }

        $this->recordText($id, $user, $text, $source, $confidence, $readMs);

        return $this->get($id, $user, true, true);
    }

    /**
     * Saves a reading of the document's text (browser pdf.js/OCR, or a .txt file read on the server), runs the
     * extractor and decides again whether this reading or an earlier server reading is the one to use.
     *
     * @param ?int $started hrtime() when the server started reading a text file, to record its reading time.
     */
    private function recordText(int $id, array $user, string $text, string $source, $confidence, ?int $readMs, ?int $started = null): void
    {
        $this->db->beginTransaction();
        try {
            $row = $this->db->selectOne('SELECT UPLOAD_ID, UPLOADED_BY, STATUS, MIME_TYPE, SERVER_EXTRACTION_JSON, SERVER_CONFIDENCE, SERVER_SOURCE '
                . 'FROM INVOICE_UPLOADS WHERE UPLOAD_ID = :id FOR UPDATE', ['id' => $id]);
            $this->requireUploader($row, $user);
            if (!in_array($row['STATUS'], ['UPLOADED', 'EXTRACTED'], true)) {
                throw new IngestionValidationException('This upload is ' . strtolower($row['STATUS']) . ' and can no longer change.');
            }
            if (isset(self::SERVER_TEXT_TYPES[$row['MIME_TYPE']]) && $source !== self::SERVER_TEXT_TYPES[$row['MIME_TYPE']]) {
                throw new IngestionValidationException('Text and Word files are read on the server exactly; there is nothing to read in the browser.');
            }

            [$extractionJson, $error] = $this->runExtractor($text, $confidence);
            if ($started !== null) {
                $readMs = intdiv(hrtime(true) - $started, 1_000_000);
            }
            // A new browser reading is compared again with any earlier server reading.
            $serverExtraction = self::decodeJson($row['SERVER_EXTRACTION_JSON']);
            $choice = ReadingQuality::serverIsBetter(
                self::decodeJson($extractionJson),
                $source === 'ocr' && $confidence !== null ? (float) $confidence : null,
                $serverExtraction,
                $row['SERVER_SOURCE'] === 'ocr' && $row['SERVER_CONFIDENCE'] !== null ? (float) $row['SERVER_CONFIDENCE'] : null
            ) ? 'server' : 'browser';
            // Integer hundredths avoid locale-dependent decimal separators in the bind.
            $this->db->execute(<<<'SQL'
BEGIN
    UPDATE INVOICE_UPLOADS
       SET STATUS = :status, TEXT_SOURCE = :source, RAW_TEXT = :raw_text,
           OCR_CONFIDENCE = :confidence_hundredths / 100.0, READ_DURATION_MS = :read_ms, EXTRACTION_JSON = :extraction,
           ERROR_MESSAGE = :error_message, READING_CHOICE = :choice, UPDATED_AT = SYSTIMESTAMP
     WHERE UPLOAD_ID = :id;
END;
SQL, [
                'status' => $error === null || $choice === 'server' ? 'EXTRACTED' : 'UPLOADED',
                'choice' => $choice,
                'source' => $source,
                'raw_text' => $text,
                'confidence_hundredths' => $confidence === null ? null : (int) round($confidence * 100),
                'read_ms' => $readMs,
                'extraction' => $extractionJson,
                'error_message' => $error,
                'id' => $id,
            ]);
            $this->db->commit();
        } catch (Throwable $exception) {
            $this->db->rollback();
            throw $exception;
        }
    }

    /**
     * Second reading on the server for an unclear upload: the Python reader reads the stored original (RapidOCR, or the
     * PDF text layer), the same extractor turns the text into values, and the better of the browser and server readings
     * is chosen. Both readings are kept.
     *
     * @throws ServerReaderUnavailableException When the reader is not installed (API: 503).
     * @throws ServerReaderBusyException When another server reading is still running (API: 503, retry).
     */
    public function serverRead(int $id, array $user, bool $fresh = false): array
    {
        $this->requirePermission($user, 'create');
        $row = $this->db->selectOne('SELECT u.UPLOAD_ID, u.UPLOADED_BY, u.STATUS, u.MIME_TYPE, u.TEXT_SOURCE, u.FILE_SHA256, u.PAGE_FROM, u.PAGE_TO, '
            . 'u.PARENT_UPLOAD_ID, COALESCE(u.STORED_FILENAME, p.STORED_FILENAME) AS STORED_FILENAME '
            . 'FROM INVOICE_UPLOADS u LEFT JOIN INVOICE_UPLOADS p ON p.UPLOAD_ID = u.PARENT_UPLOAD_ID WHERE u.UPLOAD_ID = :id', ['id' => $id]);
        $this->requireUploader($row, $user);
        if (!in_array($row['STATUS'], ['UPLOADED', 'EXTRACTED'], true)) {
            throw new IngestionValidationException('This upload is ' . strtolower($row['STATUS']) . ' and can no longer change.');
        }
        if (isset(self::SERVER_TEXT_TYPES[$row['MIME_TYPE']])) {
            throw new IngestionValidationException('Text and Word files are read exactly; a server reading is not needed.');
        }
        // An earlier server reading of the identical file is reused unless a fresh reading is asked for. A bill split
        // from a PDF shares the PDF's hash but only some of its pages, so it is always read itself.
        if (!$fresh && $row['PARENT_UPLOAD_ID'] === null && $this->reuseServerReading($id, $user, trim((string) $row['FILE_SHA256']))) {
            return $this->get($id, $user, true, true);
        }
        if ($this->serverReader === null) {
            throw new ServerReaderUnavailableException('Server reading is not set up on this server.');
        }
        // The browser already read this PDF's text layer: a second look only helps if the server OCRs the page images.
        $forceOcr = $row['MIME_TYPE'] === 'application/pdf' && $row['TEXT_SOURCE'] === 'pdf_text';

        // Runs outside any transaction: it can take seconds and must not hold row locks.
        $reading = null;
        $error = null;
        try {
            $reading = $this->serverReader->read(
                $this->storagePath($row['STORED_FILENAME']),
                $forceOcr,
                $row['PAGE_FROM'] === null ? null : (int) $row['PAGE_FROM'],
                $row['PAGE_TO'] === null ? null : (int) $row['PAGE_TO']
            );
        } catch (ServerReaderFailedException $exception) {
            $error = $exception->getMessage();
        }

        $text = null;
        $extractionJson = null;
        if ($reading !== null) {
            $text = self::cleanText($reading['text']);
            if (strlen($text) > self::MAX_TEXT_BYTES) {
                $text = mb_strcut($text, 0, self::MAX_TEXT_BYTES, 'UTF-8');
            }
            if (preg_match_all('/\S/u', $text) < ReadingQuality::MIN_LETTERS) {
                $error = 'The server reading found almost no text.';
            } else {
                [$extractionJson, $error] = $this->runExtractor($text, $reading['confidence']);
            }
        }

        $this->saveServerReading($id, $user, $reading, $text, $extractionJson, $error, null);

        return $this->get($id, $user, true, true);
    }

    /**
     * Copies the latest successful server reading of an identical file (same SHA-256) to this upload, so the same
     * document is never OCRed twice. The text is parsed again, so parser improvements still apply.
     *
     * @return bool True when a reading was found and copied.
     */
    private function reuseServerReading(int $id, array $user, string $sha256): bool
    {
        $sql = 'SELECT UPLOAD_ID, SERVER_SOURCE, SERVER_TEXT, SERVER_CONFIDENCE, SERVER_READ_MS FROM INVOICE_UPLOADS '
            . 'WHERE FILE_SHA256 = :sha256 AND UPLOAD_ID <> :id AND PARENT_UPLOAD_ID IS NULL AND SERVER_READ_AT IS NOT NULL AND SERVER_ERROR IS NULL '
            . 'AND SERVER_TEXT IS NOT NULL AND STATUS <> :discarded';
        $params = ['sha256' => $sha256, 'id' => $id, 'discarded' => 'DISCARDED'];
        if (!self::isAdmin($user) && !intelliFlowCan($user, 'invoices', 'read')) {
            $sql .= ' AND UPLOADED_BY = :user_id';
            $params['user_id'] = (int) $user['id'];
        }
        $earlier = $this->db->selectOne(
            $sql . ' ORDER BY SERVER_READ_AT DESC, UPLOAD_ID DESC FETCH FIRST 1 ROWS ONLY',
            $params
        );
        if ($earlier === null) {
            return false;
        }
        $text = (string) $earlier['SERVER_TEXT'];
        $confidence = $earlier['SERVER_CONFIDENCE'] === null ? null : (float) $earlier['SERVER_CONFIDENCE'];
        [$extractionJson, $error] = $this->runExtractor($text, $confidence);
        $reading = [
            'source' => $earlier['SERVER_SOURCE'],
            'confidence' => $confidence,
            'read_ms' => $earlier['SERVER_READ_MS'] === null ? null : (int) $earlier['SERVER_READ_MS'],
        ];
        $this->saveServerReading($id, $user, $reading, $text, $extractionJson, $error, (int) $earlier['UPLOAD_ID']);

        return true;
    }

    /** Stores a server reading (new or reused) and chooses again between it and the browser's reading. */
    private function saveServerReading(int $id, array $user, ?array $reading, ?string $text, ?string $extractionJson, ?string $error, ?int $reusedFrom): void
    {
        $this->db->beginTransaction();
        try {
            $current = $this->db->selectOne('SELECT UPLOAD_ID, UPLOADED_BY, STATUS, EXTRACTION_JSON, OCR_CONFIDENCE, TEXT_SOURCE, ERROR_MESSAGE '
                . 'FROM INVOICE_UPLOADS WHERE UPLOAD_ID = :id FOR UPDATE', ['id' => $id]);
            $this->requireUploader($current, $user);
            if (!in_array($current['STATUS'], ['UPLOADED', 'EXTRACTED'], true)) {
                throw new IngestionValidationException('This upload changed while it was being read and can no longer change.');
            }
            $serverExtraction = $error === null ? self::decodeJson($extractionJson) : null;
            $useServer = ReadingQuality::serverIsBetter(
                self::decodeJson($current['EXTRACTION_JSON']),
                $current['TEXT_SOURCE'] === 'ocr' && $current['OCR_CONFIDENCE'] !== null ? (float) $current['OCR_CONFIDENCE'] : null,
                $serverExtraction,
                $reading !== null && $reading['source'] === 'ocr' ? $reading['confidence'] : null
            );
            $this->db->execute(<<<'SQL'
BEGIN
    UPDATE INVOICE_UPLOADS
       SET SERVER_SOURCE = :source, SERVER_TEXT = :server_text, SERVER_CONFIDENCE = :confidence_hundredths / 100.0,
           SERVER_READ_MS = :read_ms, SERVER_EXTRACTION_JSON = :extraction, SERVER_ERROR = :error_message,
           SERVER_REUSED_FROM = :reused_from, SERVER_READ_AT = SYSTIMESTAMP, READING_CHOICE = :choice, STATUS = :status, ERROR_MESSAGE = :browser_error,
           UPDATED_AT = SYSTIMESTAMP
     WHERE UPLOAD_ID = :id;
END;
SQL, [
                'source' => $reading['source'] ?? null,
                'server_text' => $text,
                'confidence_hundredths' => isset($reading['confidence']) ? (int) round($reading['confidence'] * 100) : null,
                'read_ms' => $reading['read_ms'] ?? null,
                'extraction' => $error === null ? $extractionJson : null,
                'error_message' => $error === null ? null : mb_substr($error, 0, 500),
                'choice' => $useServer ? 'server' : 'browser',
                'status' => $useServer ? 'EXTRACTED' : $current['STATUS'],
                // A browser extraction error no longer applies once the server's reading is used.
                'browser_error' => $useServer ? null : $current['ERROR_MESSAGE'],
                'reused_from' => $reusedFrom,
                'id' => $id,
            ]);
            $this->db->commit();
        } catch (Throwable $exception) {
            $this->db->rollback();
            throw $exception;
        }

    }

    /**
     * Where a multi-bill PDF divides: a page with a different invoice number from the bill before it starts a new
     * bill; pages without a number (continuations, terms) stay with the bill before; leading pages without a number
     * (a cover page) join the first bill.
     *
     * @return ?array{pages: int, bills: list<array{page_from: int, page_to: int, invoice_number: ?string, vendor: ?string, total: ?string}>}
     *     Null when the text has one page or only one bill was found.
     */
    public function splitProposal(string $text): ?array
    {
        $pages = explode(self::PAGE_BREAK, $text);
        if (count($pages) < 2) {
            return null;
        }
        $groups = [];
        foreach ($pages as $index => $page) {
            $number = $this->pageInvoiceNumber($page);
            $last = count($groups) - 1;
            if ($last >= 0 && ($number === null || $number === $groups[$last]['number'] || $groups[$last]['number'] === null)) {
                $groups[$last]['to'] = $index + 1;
                $groups[$last]['number'] ??= $number;
                continue;
            }
            $groups[] = ['from' => $index + 1, 'to' => $index + 1, 'number' => $number];
        }
        if (count($groups) < 2) {
            return null;
        }
        $bills = [];
        foreach (array_slice($groups, 0, self::MAX_SPLIT_BILLS) as $group) {
            $values = $this->quickExtract(implode("\n", array_slice($pages, $group['from'] - 1, $group['to'] - $group['from'] + 1)));
            $bills[] = ['page_from' => $group['from'], 'page_to' => $group['to'], 'invoice_number' => $group['number'],
                        'vendor' => $values['vendor']['name'] ?? null, 'total' => $values['total'] ?? null];
        }
        return ['pages' => count($pages), 'bills' => $bills];
    }

    /**
     * Divides a PDF holding several bills into one upload per bill (by page ranges; the proposed split when none are
     * given). Each bill gets its pages' text and its own extraction, and is reviewed and confirmed on its own; the
     * original becomes SPLIT and stays stored once.
     *
     * @param array<string, mixed> $input Optional JSON body: {"bills": [{"page_from": 1, "page_to": 2}, …]}.
     * @return array{upload: array<string, mixed>, bills: list<array<string, mixed>>}
     */
    public function split(int $id, array $user, array $input = []): array
    {
        $this->requirePermission($user, 'read');
        $this->requirePermission($user, 'update');
        $this->db->beginTransaction();
        try {
            $row = $this->db->selectOne(
                'SELECT UPLOAD_ID, UPLOADED_BY, STATUS, MIME_TYPE, ORIGINAL_FILENAME, FILE_SIZE_BYTES, FILE_SHA256, PARENT_UPLOAD_ID, '
                . 'READING_CHOICE, TEXT_SOURCE, OCR_CONFIDENCE, RAW_TEXT, SERVER_SOURCE, SERVER_CONFIDENCE, SERVER_TEXT, SERVER_EXTRACTION_JSON '
                . 'FROM INVOICE_UPLOADS WHERE UPLOAD_ID = :id FOR UPDATE',
                ['id' => $id]
            );
            $this->requireVisible($row);
            if ($row['MIME_TYPE'] !== 'application/pdf' || $row['PARENT_UPLOAD_ID'] !== null) {
                throw new IngestionValidationException('Only an original PDF can be split into bills.');
            }
            if (!in_array($row['STATUS'], ['UPLOADED', 'EXTRACTED'], true)) {
                throw new IngestionValidationException('This upload is ' . strtolower($row['STATUS']) . ' and can no longer be split.');
            }
            $useServer = $row['READING_CHOICE'] === 'server' && $row['SERVER_EXTRACTION_JSON'] !== null;
            $text = (string) ($useServer ? $row['SERVER_TEXT'] : $row['RAW_TEXT']);
            $source = $useServer ? $row['SERVER_SOURCE'] : $row['TEXT_SOURCE'];
            $confidence = $useServer ? $row['SERVER_CONFIDENCE'] : $row['OCR_CONFIDENCE'];
            $pages = explode(self::PAGE_BREAK, $text);
            if ($text === '' || count($pages) < 2) {
                throw new IngestionValidationException('Read the document first: its text must have at least two pages to split.');
            }
            $ranges = $this->splitRanges($input['bills'] ?? null, $text, count($pages));

            $baseName = (string) preg_replace('/\.pdf$/i', '', (string) $row['ORIGINAL_FILENAME']);
            foreach ($ranges as [$from, $to]) {
                $billText = implode(self::PAGE_BREAK, array_slice($pages, $from - 1, $to - $from + 1));
                [$extractionJson, $error] = $this->runExtractor($billText, $confidence === null ? null : (float) $confidence);
                $label = $from === $to ? "page $from" : "pages $from-$to";
                $this->db->execute(<<<'SQL'
BEGIN
    INSERT INTO INVOICE_UPLOADS (UPLOAD_ID, UPLOADED_BY, ORIGINAL_FILENAME, STORED_FILENAME, MIME_TYPE, FILE_SIZE_BYTES,
                                 FILE_SHA256, STATUS, TEXT_SOURCE, RAW_TEXT, OCR_CONFIDENCE, EXTRACTION_JSON, ERROR_MESSAGE,
                                 READING_CHOICE, PARENT_UPLOAD_ID, PAGE_FROM, PAGE_TO)
    VALUES (INVOICE_UPLOADS_SEQ.NEXTVAL, :uploaded_by, :name, NULL, 'application/pdf', :size_bytes, :sha256, :status,
            :source, :raw_text, :confidence_hundredths / 100.0, :extraction, :error_message, 'browser', :parent, :page_from, :page_to);
END;
SQL, [
                    'uploaded_by' => $row['UPLOADED_BY'] === null ? null : (int) $row['UPLOADED_BY'],
                    'name' => mb_substr($baseName, 0, 230) . " ($label).pdf",
                    'size_bytes' => (int) $row['FILE_SIZE_BYTES'],
                    'sha256' => trim((string) $row['FILE_SHA256']),
                    'status' => $error === null ? 'EXTRACTED' : 'UPLOADED',
                    'source' => $source,
                    'raw_text' => $billText,
                    'confidence_hundredths' => $confidence === null ? null : (int) round((float) $confidence * 100),
                    'extraction' => $extractionJson,
                    'error_message' => $error,
                    'parent' => $id,
                    'page_from' => $from,
                    'page_to' => $to,
                ]);
            }
            $this->db->execute("UPDATE INVOICE_UPLOADS SET STATUS = 'SPLIT', UPDATED_AT = SYSTIMESTAMP WHERE UPLOAD_ID = :id", ['id' => $id]);
            $this->db->commit();
        } catch (Throwable $exception) {
            $this->db->rollback();
            throw $exception;
        }

        $bills = array_map(fn (array $bill) => $this->get((int) $bill['UPLOAD_ID'], $user, true),
            $this->db->select('SELECT UPLOAD_ID FROM INVOICE_UPLOADS WHERE PARENT_UPLOAD_ID = :id ORDER BY PAGE_FROM', ['id' => $id]));
        return ['upload' => $this->get($id, $user, true), 'bills' => $bills];
    }

    /** @return list<array{0: int, 1: int}> Page ranges, checked: ascending, not overlapping, at least two. */
    private function splitRanges($requested, string $text, int $pageCount): array
    {
        if ($requested === null) {
            $proposal = $this->splitProposal($text);
            if ($proposal === null) {
                throw new IngestionValidationException('No separate bills were found in this PDF; send the page ranges to split it.');
            }
            return array_map(static fn (array $bill) => [$bill['page_from'], $bill['page_to']], $proposal['bills']);
        }
        if (!is_array($requested) || !array_is_list($requested) || count($requested) < 2 || count($requested) > self::MAX_SPLIT_BILLS) {
            throw new IngestionValidationException('Give 2 to ' . self::MAX_SPLIT_BILLS . ' bills, each with page_from and page_to.');
        }
        $ranges = [];
        $previous = 0;
        foreach ($requested as $number => $bill) {
            $from = $bill['page_from'] ?? null;
            $to = $bill['page_to'] ?? null;
            if (!is_int($from) || !is_int($to) || $from < 1 || $to < $from || $to > $pageCount) {
                throw new IngestionValidationException('Bill ' . ($number + 1) . ': pages must be whole numbers from 1 to ' . $pageCount . ', with page_to not before page_from.');
            }
            if ($from <= $previous) {
                throw new IngestionValidationException('Bill ' . ($number + 1) . ': page ranges must be in order and must not overlap.');
            }
            $ranges[] = [$from, $to];
            $previous = $to;
        }
        return $ranges;
    }

    private function pageInvoiceNumber(string $page): ?string
    {
        return trim($page) === '' ? null : ($this->quickExtract($page)['invoice_number'] ?? null);
    }

    /** The parser's values for a piece of text, or [] if it fails (used only to propose a split). */
    private function quickExtract(string $text): array
    {
        try {
            return IngestionContract::normalize($this->extractor->extract($text));
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Locates the stored original for display (review screen now, Team 3 approvers later).
     *
     * @return array{path: string, mime_type: string, filename: string}
     */
    public function document(int $id, array $user): array
    {
        $this->requirePermission($user, 'read');
        // A bill split from a PDF shows the original PDF (its pages are PAGE_FROM to PAGE_TO).
        $row = $this->db->selectOne('SELECT u.UPLOAD_ID, u.UPLOADED_BY, COALESCE(u.STORED_FILENAME, p.STORED_FILENAME) AS STORED_FILENAME, u.MIME_TYPE, '
            . 'COALESCE(p.ORIGINAL_FILENAME, u.ORIGINAL_FILENAME) AS ORIGINAL_FILENAME '
            . 'FROM INVOICE_UPLOADS u LEFT JOIN INVOICE_UPLOADS p ON p.UPLOAD_ID = u.PARENT_UPLOAD_ID WHERE u.UPLOAD_ID = :id', ['id' => $id]);
        $this->requireVisible($row);
        $path = $this->storagePath($row['STORED_FILENAME']);
        if (!is_file($path)) {
            throw new IngestionNotFoundException('The stored document is missing.');
        }

        return ['path' => $path, 'mime_type' => $row['MIME_TYPE'], 'filename' => $row['ORIGINAL_FILENAME']];
    }

    /** @return array{0: ?string, 1: ?string} Extraction JSON and error message (one of them is null). */
    private function runExtractor(string $text, $ocrConfidence): array
    {
        try {
            // The parser reads lines; page breaks are just line breaks to it.
            $contract = IngestionContract::normalize($this->extractor->extract(str_replace(self::PAGE_BREAK, "\n", $text)));
        } catch (InvalidArgumentException $error) {
            error_log('Invoice extraction returned an invalid result: ' . $error->getMessage());
            return [null, 'The extractor returned an unusable result. Try again or enter the values manually.'];
        }
        if ($contract['confidence'] === null && $ocrConfidence !== null) {
            $contract['confidence'] = round((float) $ocrConfidence, 2);
        }
        $json = json_encode($contract, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        if (strlen($json) > self::MAX_EXTRACTION_BYTES) {
            return [null, 'The extracted data is too large to store. Split the document or enter the values manually.'];
        }

        return [$json, null];
    }

    private function findDuplicate(string $sha256, array $user): ?int
    {
        $sql = 'SELECT UPLOAD_ID FROM INVOICE_UPLOADS WHERE FILE_SHA256 = :sha256 AND STATUS <> :discarded AND PARENT_UPLOAD_ID IS NULL';
        $binds = ['sha256' => $sha256, 'discarded' => 'DISCARDED'];
        if (!self::isAdmin($user) && !intelliFlowCan($user, 'invoices', 'read')) {
            // Without workspace read access, duplicate IDs are limited to the caller's own records.
            $sql .= ' AND UPLOADED_BY = :user_id';
            $binds['user_id'] = (int) $user['id'];
        }
        $row = $this->db->selectOne($sql . ' ORDER BY UPLOAD_ID FETCH FIRST 1 ROWS ONLY', $binds);

        return $row === null ? null : (int) $row['UPLOAD_ID'];
    }

    private static function decodeJson($json): ?array
    {
        return $json === null || $json === '' ? null : json_decode((string) $json, true, 64, JSON_THROW_ON_ERROR);
    }

    private function mapRow(array $row, bool $canSeeAllUploads = false): array
    {
        $browserExtraction = self::decodeJson($row['EXTRACTION_JSON']);
        $serverExtraction = self::decodeJson($row['SERVER_EXTRACTION_JSON']);
        $useServer = $row['READING_CHOICE'] === 'server' && $serverExtraction !== null;
        $upload = [
            'id' => (int) $row['UPLOAD_ID'],
            'original_filename' => $row['ORIGINAL_FILENAME'],
            'mime_type' => $row['MIME_TYPE'],
            'size_bytes' => (int) $row['FILE_SIZE_BYTES'],
            'sha256' => trim((string) $row['FILE_SHA256']),
            'status' => $row['STATUS'],
            // The browser's reading. When the server reading is used, "extraction" and "raw_text" come from it instead.
            'text_source' => $row['TEXT_SOURCE'],
            'ocr_confidence' => $row['OCR_CONFIDENCE'] === null ? null : (float) $row['OCR_CONFIDENCE'],
            'read_ms' => $row['READ_DURATION_MS'] === null ? null : (int) $row['READ_DURATION_MS'],
            'reading_choice' => $useServer ? 'server' : 'browser',
            'server_reading' => $row['SERVER_READ_AT'] === null ? null : [
                'source' => $row['SERVER_SOURCE'],
                'confidence' => $row['SERVER_CONFIDENCE'] === null ? null : (float) $row['SERVER_CONFIDENCE'],
                'read_ms' => $row['SERVER_READ_MS'] === null ? null : (int) $row['SERVER_READ_MS'],
                'error' => $row['SERVER_ERROR'],
                'read_at' => $row['SERVER_READ_AT'],
                'used' => $useServer,
                // Copied from an earlier upload of the identical file instead of reading it again.
                'reused' => $row['SERVER_REUSED_FROM'] !== null,
                // Reuse source IDs are shown only to users who can see the shared workspace.
                'reused_from' => $canSeeAllUploads && $row['SERVER_REUSED_FROM'] !== null ? (int) $row['SERVER_REUSED_FROM'] : null,
            ],
            'extraction' => $useServer ? $serverExtraction : $browserExtraction,
            'error' => $row['ERROR_MESSAGE'],
            'invoice_id' => $row['INVOICE_ID'] === null ? null : (int) $row['INVOICE_ID'],
            'uploaded_by' => $row['UPLOADED_BY'] === null ? null : (int) $row['UPLOADED_BY'],
            'created_at' => $row['CREATED_AT'],
            // One bill of a PDF that held several: the original upload and this bill's pages in it.
            'parent_upload_id' => $row['PARENT_UPLOAD_ID'] === null ? null : (int) $row['PARENT_UPLOAD_ID'],
            'page_from' => $row['PAGE_FROM'] === null ? null : (int) $row['PAGE_FROM'],
            'page_to' => $row['PAGE_TO'] === null ? null : (int) $row['PAGE_TO'],
        ];
        if (array_key_exists('RAW_TEXT', $row)) {
            $upload['browser_text'] = $row['RAW_TEXT'];
            $upload['server_text'] = $row['SERVER_TEXT'];
            // Both readings' values, whichever is used ("extraction" is the one in use).
            $upload['browser_extraction'] = $browserExtraction;
            $upload['server_extraction'] = $serverExtraction;
            $upload['raw_text'] = $useServer ? $row['SERVER_TEXT'] : $row['RAW_TEXT'];
            // Unclear browser readings get another try on the server, once (unless that try failed).
            $reasons = in_array($row['STATUS'], ['UPLOADED', 'EXTRACTED'], true) && $row['RAW_TEXT'] !== null && !in_array($row['TEXT_SOURCE'], self::SERVER_TEXT_TYPES, true)
                ? ReadingQuality::unclearReasons($browserExtraction, $upload['ocr_confidence'], (string) $row['RAW_TEXT'], $row['TEXT_SOURCE'])
                : [];
            $upload['unclear_reasons'] = $reasons;
            $upload['needs_server_read'] = $reasons !== [] && $row['SERVER_READ_AT'] === null;
            // A PDF that seems to hold several bills: the proposed split (null otherwise).
            $upload['bill_split'] = $row['MIME_TYPE'] === 'application/pdf' && $row['PARENT_UPLOAD_ID'] === null
                && in_array($row['STATUS'], ['UPLOADED', 'EXTRACTED'], true) && $upload['raw_text'] !== null
                ? $this->splitProposal((string) $upload['raw_text']) : null;
            $upload['split_into'] = $row['STATUS'] === 'SPLIT'
                ? array_map('intval', array_column($this->db->select('SELECT UPLOAD_ID FROM INVOICE_UPLOADS WHERE PARENT_UPLOAD_ID = :id ORDER BY PAGE_FROM', ['id' => (int) $row['UPLOAD_ID']]), 'UPLOAD_ID'))
                : [];
        }

        return $upload;
    }

    private function requirePermission(array $user, string $action): void
    {
        if (!intelliFlowCan($user, 'invoices', $action)) {
            throw new IngestionForbiddenException('You need the invoices ' . $action . ' permission.');
        }
    }

    /** A readable upload is shared across the single-company Ingestion workspace. */
    private function requireVisible(?array $row): void
    {
        if ($row === null) {
            throw new IngestionNotFoundException('Upload not found.');
        }
    }

    /** OCR and reading updates are limited to the uploader's authorized upload workflow. */
    private function requireUploader(?array $row, array $user): void
    {
        if ($row === null || (!self::isAdmin($user) && (int) $row['UPLOADED_BY'] !== (int) $user['id'])) {
            throw new IngestionNotFoundException('Upload not found.');
        }
    }

    private static function isAdmin(array $user): bool
    {
        return ($user['role'] ?? '') === 'admin';
    }

    /** Folder for files stored at $time: year/month/week-of-month, where week-1 is days 1-7, week-2 days 8-14, and so on. */
    public static function datedFolder(DateTimeImmutable $time): string
    {
        return $time->format('Y/m') . '/week-' . intdiv((int) $time->format('j') - 1, 7) + 1;
    }

    /** Accepts dated paths and the flat names used by uploads stored before dated folders existed. */
    private function storagePath(string $storedName): string
    {
        if (!preg_match('#^(?:\d{4}/(?:0[1-9]|1[0-2])/week-[1-5]/)?[a-f0-9]{32}\.(?:pdf|png|jpg|txt|docx)$#D', $storedName)) {
            throw new RuntimeException('Unexpected stored file name.');
        }
        return $this->storageDir . '/' . $storedName;
    }

    private function ensureDirectory(string $directory): void
    {
        if (!is_dir($directory) && !mkdir($directory, 0770, true) && !is_dir($directory)) {
            throw new RuntimeException('Cannot create the upload storage directory.');
        }
    }

    /** Line breaks as \n, tabs and page breaks kept, other control characters (which can break storage and display) removed. */
    private static function cleanText(string $text): string
    {
        // Form feeds stay: they separate pages (see PAGE_BREAK). Blank space around a page break is dropped.
        $text = (string) preg_replace('/[^\P{Cc}\n\t\f]/u', '', str_replace(["\r\n", "\r"], "\n", $text));
        // Each page break is kept, even around a blank page, so page numbers stay right.
        return trim((string) preg_replace('/[ \t\n]*\f[ \t\n]*/', self::PAGE_BREAK, $text), " \t\n");
    }

    /** Keeps the user's file name for display only; it is never used as a path. */
    public static function cleanFilename(string $name): string
    {
        if (!mb_check_encoding($name, 'UTF-8')) {
            return 'upload';
        }
        $name = preg_replace('/^.*[\/\\\\]/u', '', $name) ?? '';
        $name = trim((string) preg_replace('/\p{Cc}+/u', '', $name));

        return $name === '' ? 'upload' : mb_substr($name, 0, 255);
    }

    public static function formatBytes(int $bytes): string
    {
        return $bytes >= 1048576 ? round($bytes / 1048576, 1) . ' MB' : max(1, (int) round($bytes / 1024)) . ' KB';
    }
}
