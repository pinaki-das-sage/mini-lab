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

/** A problem the user can fix; the message is safe to show. */
final class IngestionValidationException extends RuntimeException {}
/** The upload does not exist or belongs to someone else. */
final class IngestionNotFoundException extends RuntimeException {}
/** The user lacks the required `invoices` permission. */
final class IngestionForbiddenException extends RuntimeException {}

final class InvoiceUploadService
{
    /** Detected MIME type => stored file extension. Must match CK_INVOICE_UPLOADS_MIME. */
    public const MIME_EXTENSIONS = ['application/pdf' => 'pdf', 'image/png' => 'png', 'image/jpeg' => 'jpg'];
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
        . 'SERVER_SOURCE, SERVER_CONFIDENCE, SERVER_READ_MS, SERVER_EXTRACTION_JSON, SERVER_ERROR, READING_CHOICE, '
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
        if (!is_string($mime) || !isset(self::MIME_EXTENSIONS[$mime])) {
            throw new IngestionValidationException('Only PDF, PNG and JPEG files are accepted.');
        }
        if ($mime !== 'application/pdf') {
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

        return ['upload' => $this->get((int) $row['UPLOAD_ID'], $user), 'duplicate_of' => $duplicate];
    }

    /** Latest uploads: all for admins, only the user's own otherwise. */
    public function listUploads(array $user): array
    {
        $this->requirePermission($user, 'read');
        $order = ' ORDER BY CREATED_AT DESC, UPLOAD_ID DESC FETCH FIRST ' . self::LIST_LIMIT . ' ROWS ONLY';
        $rows = self::isAdmin($user)
            ? $this->db->select('SELECT ' . self::COLUMNS . ' FROM INVOICE_UPLOADS' . $order)
            : $this->db->select('SELECT ' . self::COLUMNS . ' FROM INVOICE_UPLOADS WHERE UPLOADED_BY = :user_id' . $order, ['user_id' => (int) $user['id']]);

        return array_map(fn (array $row) => $this->mapRow($row), $rows);
    }

    public function get(int $id, array $user, bool $withText = false): array
    {
        $this->requirePermission($user, 'read');
        $columns = self::COLUMNS . ($withText ? ', RAW_TEXT, SERVER_TEXT' : '');
        $row = $this->db->selectOne('SELECT ' . $columns . ' FROM INVOICE_UPLOADS WHERE UPLOAD_ID = :id', ['id' => $id]);
        $this->requireVisible($row, $user);

        return $this->mapRow($row);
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
        // Keep line breaks and tabs; drop other control characters that can break storage and display.
        $text = trim((string) preg_replace('/[^\P{Cc}\n\t]/u', '', str_replace(["\r\n", "\r"], "\n", $text)));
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

        $this->db->beginTransaction();
        try {
            $row = $this->db->selectOne('SELECT UPLOAD_ID, UPLOADED_BY, STATUS, SERVER_EXTRACTION_JSON, SERVER_CONFIDENCE, SERVER_SOURCE '
                . 'FROM INVOICE_UPLOADS WHERE UPLOAD_ID = :id FOR UPDATE', ['id' => $id]);
            $this->requireVisible($row, $user);
            if (!in_array($row['STATUS'], ['UPLOADED', 'EXTRACTED'], true)) {
                throw new IngestionValidationException('This upload is ' . strtolower($row['STATUS']) . ' and can no longer change.');
            }

            [$extractionJson, $error] = $this->runExtractor($text, $confidence);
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

        return $this->get($id, $user, true);
    }

    /**
     * Second reading on the server for an unclear upload: the Python reader reads the stored original (RapidOCR, or the
     * PDF text layer), the same extractor turns the text into values, and the better of the browser and server readings
     * is chosen. Both readings are kept.
     *
     * @throws ServerReaderUnavailableException When the reader is not installed (API: 503).
     * @throws ServerReaderBusyException When another server reading is still running (API: 503, retry).
     */
    public function serverRead(int $id, array $user): array
    {
        $this->requirePermission($user, 'create');
        $row = $this->db->selectOne('SELECT UPLOAD_ID, UPLOADED_BY, STATUS, MIME_TYPE, STORED_FILENAME, TEXT_SOURCE FROM INVOICE_UPLOADS WHERE UPLOAD_ID = :id', ['id' => $id]);
        $this->requireVisible($row, $user);
        if (!in_array($row['STATUS'], ['UPLOADED', 'EXTRACTED'], true)) {
            throw new IngestionValidationException('This upload is ' . strtolower($row['STATUS']) . ' and can no longer change.');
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
            $reading = $this->serverReader->read($this->storagePath($row['STORED_FILENAME']), $forceOcr);
        } catch (ServerReaderFailedException $exception) {
            $error = $exception->getMessage();
        }

        $text = null;
        $extractionJson = null;
        if ($reading !== null) {
            $text = trim((string) preg_replace('/[^\P{Cc}\n\t]/u', '', str_replace(["\r\n", "\r"], "\n", $reading['text'])));
            if (strlen($text) > self::MAX_TEXT_BYTES) {
                $text = mb_strcut($text, 0, self::MAX_TEXT_BYTES, 'UTF-8');
            }
            if (preg_match_all('/\S/u', $text) < ReadingQuality::MIN_LETTERS) {
                $error = 'The server reading found almost no text.';
            } else {
                [$extractionJson, $error] = $this->runExtractor($text, $reading['confidence']);
            }
        }

        $this->db->beginTransaction();
        try {
            $current = $this->db->selectOne('SELECT UPLOAD_ID, UPLOADED_BY, STATUS, EXTRACTION_JSON, OCR_CONFIDENCE, TEXT_SOURCE, ERROR_MESSAGE '
                . 'FROM INVOICE_UPLOADS WHERE UPLOAD_ID = :id FOR UPDATE', ['id' => $id]);
            $this->requireVisible($current, $user);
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
           SERVER_READ_AT = SYSTIMESTAMP, READING_CHOICE = :choice, STATUS = :status, ERROR_MESSAGE = :browser_error,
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
                'id' => $id,
            ]);
            $this->db->commit();
        } catch (Throwable $exception) {
            $this->db->rollback();
            throw $exception;
        }

        return $this->get($id, $user, true);
    }

    /**
     * Locates the stored original for display (review screen now, Team 3 approvers later).
     *
     * @return array{path: string, mime_type: string, filename: string}
     */
    public function document(int $id, array $user): array
    {
        $this->requirePermission($user, 'read');
        $row = $this->db->selectOne('SELECT UPLOAD_ID, UPLOADED_BY, STORED_FILENAME, MIME_TYPE, ORIGINAL_FILENAME FROM INVOICE_UPLOADS WHERE UPLOAD_ID = :id', ['id' => $id]);
        $this->requireVisible($row, $user);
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
            $contract = IngestionContract::normalize($this->extractor->extract($text));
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
        $sql = 'SELECT UPLOAD_ID FROM INVOICE_UPLOADS WHERE FILE_SHA256 = :sha256 AND STATUS <> :discarded';
        $binds = ['sha256' => $sha256, 'discarded' => 'DISCARDED'];
        if (!self::isAdmin($user)) {
            // Do not reveal other people's uploads to non-admins.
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

    private function mapRow(array $row): array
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
            ],
            'extraction' => $useServer ? $serverExtraction : $browserExtraction,
            'error' => $row['ERROR_MESSAGE'],
            'invoice_id' => $row['INVOICE_ID'] === null ? null : (int) $row['INVOICE_ID'],
            'uploaded_by' => $row['UPLOADED_BY'] === null ? null : (int) $row['UPLOADED_BY'],
            'created_at' => $row['CREATED_AT'],
        ];
        if (array_key_exists('RAW_TEXT', $row)) {
            $upload['browser_text'] = $row['RAW_TEXT'];
            $upload['server_text'] = $row['SERVER_TEXT'];
            $upload['raw_text'] = $useServer ? $row['SERVER_TEXT'] : $row['RAW_TEXT'];
            // Unclear browser readings get another try on the server, once (unless that try failed).
            $reasons = in_array($row['STATUS'], ['UPLOADED', 'EXTRACTED'], true) && $row['RAW_TEXT'] !== null
                ? ReadingQuality::unclearReasons($browserExtraction, $upload['ocr_confidence'], (string) $row['RAW_TEXT'], $row['TEXT_SOURCE'])
                : [];
            $upload['unclear_reasons'] = $reasons;
            $upload['needs_server_read'] = $reasons !== [] && $row['SERVER_READ_AT'] === null;
        }

        return $upload;
    }

    private function requirePermission(array $user, string $action): void
    {
        if (!intelliFlowCan($user, 'invoices', $action)) {
            throw new IngestionForbiddenException('You need the invoices ' . $action . ' permission.');
        }
    }

    /** Missing and not-yours look the same, so IDs of other people's uploads are not revealed. */
    private function requireVisible(?array $row, array $user): void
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
        if (!preg_match('#^(?:\d{4}/(?:0[1-9]|1[0-2])/week-[1-5]/)?[a-f0-9]{32}\.(?:pdf|png|jpg)$#D', $storedName)) {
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
