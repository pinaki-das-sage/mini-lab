<?php
/**
 * Purpose: Review step of ingestion: lookups for the review form, a draft built from the chosen extraction (with an
 * automatic vendor match), saving the reviewer's draft, and confirming it into INVOICES and INVOICE_ITEMS
 * (status EXTRACTED, ready for Team 2's guarded submission to approval).
 *
 * @author    Team 2 (Ingestion)
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */
declare(strict_types=1);

require_once __DIR__ . '/service.php';
require_once dirname(__DIR__) . '/approvals/services/ApprovalSubmitService.php';

/** The submitted draft is malformed (wrong types, formats or lengths); the message is safe to show. */
final class ReviewFormatException extends RuntimeException
{
    /** @param list<array{field: string, message: string}> $problems */
    public function __construct(public readonly array $problems)
    {
        parent::__construct('The review has invalid values: ' . $problems[0]['message']);
    }
}

/** The draft is well formed but not complete or consistent enough to become an invoice. */
final class ReviewIncompleteException extends RuntimeException
{
    /** @param list<array{field: string, message: string}> $problems */
    public function __construct(public readonly array $problems)
    {
        parent::__construct('The invoice cannot be confirmed yet: ' . $problems[0]['message']);
    }
}

/** Submission was rejected because the upload or invoice is no longer eligible. */
final class InvoiceSubmissionConflictException extends RuntimeException
{
}

final class InvoiceReviewService
{
    public const MAX_LINES = 200;
    public const LOOKUP_LIMIT = 1000;
    private const BASE_CURRENCIES = ['USD', 'EUR', 'GBP', 'INR', 'CAD'];
    private const INVOICE_STATUS_LABELS = [
        'EXTRACTED' => 'Confirmed',
        'PENDING_APPROVAL' => 'Submitted',
        'APPROVED' => 'Approved',
        'REJECTED' => 'Rejected',
        'EXPORTED' => 'Exported',
    ];
    /** Header fields of a draft, in form order. Lines are listed under "lines". */
    public const HEADER_FIELDS = ['vendor_id', 'vendor_name', 'location', 'invoice_number', 'invoice_date', 'due_date', 'currency', 'base_currency', 'subtotal', 'tax', 'total'];
    public const LINE_FIELDS = ['description', 'quantity', 'unit_price', 'amount', 'gl_account_id', 'project_code'];

    private $db;
    private InvoiceUploadService $uploads;

    public function __construct($db, InvoiceUploadService $uploads)
    {
        $this->db = $db;
        $this->uploads = $uploads;
    }

    /** Active vendors and active GL accounts for the review form's dropdowns (Team 1 master data). */
    public function lookups(array $user): array
    {
        $this->requirePermission($user, 'read');
        $vendors = $this->db->select(
            "SELECT VENDOR_ID, VENDOR_CODE, VENDOR_NAME, TAX_ID, CURRENCY_CODE FROM VENDORS WHERE STATUS = 'ACTIVE' "
            . 'ORDER BY VENDOR_NAME, VENDOR_ID FETCH FIRST ' . self::LOOKUP_LIMIT . ' ROWS ONLY'
        );
        $accounts = $this->db->select(
            "SELECT GL_ACCOUNT_ID, ACCOUNT_NUMBER, ACCOUNT_NAME, ACCOUNT_TYPE FROM GL_ACCOUNTS WHERE IS_ACTIVE = 'Y' "
            . 'ORDER BY ACCOUNT_NUMBER FETCH FIRST ' . self::LOOKUP_LIMIT . ' ROWS ONLY'
        );

        return [
            'vendors' => array_map(static fn (array $row) => [
                'id' => (int) $row['VENDOR_ID'],
                'code' => $row['VENDOR_CODE'],
                'name' => $row['VENDOR_NAME'],
                'tax_id' => $row['TAX_ID'],
                'currency' => trim((string) $row['CURRENCY_CODE']),
            ], $vendors),
            'gl_accounts' => array_map(static fn (array $row) => [
                'id' => (int) $row['GL_ACCOUNT_ID'],
                'number' => $row['ACCOUNT_NUMBER'],
                'name' => $row['ACCOUNT_NAME'],
                'type' => $row['ACCOUNT_TYPE'],
            ], $accounts),
        ];
    }

    /**
     * The review for one upload: the saved draft, or a new draft from the chosen extraction, plus what still blocks
     * confirmation.
     */
    public function get(int $id, array $user): array
    {
        $upload = $this->uploads->get($id, $user, true);
        $row = $this->db->selectOne(
            "SELECT REVIEW_JSON, TO_CHAR(REVIEW_SAVED_AT, 'YYYY-MM-DD HH24:MI:SS') AS REVIEW_SAVED_AT FROM INVOICE_UPLOADS WHERE UPLOAD_ID = :id",
            ['id' => $id]
        );
        $saved = $row['REVIEW_JSON'] === null || $row['REVIEW_JSON'] === '' ? null : json_decode((string) $row['REVIEW_JSON'], true, 64, JSON_THROW_ON_ERROR);
        $suggestion = $this->vendorSuggestion($upload['extraction']);
        $draft = $saved ?? $this->draftFromExtraction($upload['extraction'], $suggestion);
        $draft['location'] = $draft['location'] ?? null;
        $invoiceStatus = null;
        if ($upload['invoice_id'] !== null) {
            $invoice = $this->db->selectOne(
                'SELECT STATUS FROM INVOICES WHERE INVOICE_ID = :id',
                ['id' => $upload['invoice_id']]
            );
            $invoiceStatus = $invoice['STATUS'] ?? null;
        }

        return $this->response(
            $upload,
            $draft,
            $saved === null ? 'extraction' : 'saved',
            $row['REVIEW_SAVED_AT'],
            $suggestion,
            $invoiceStatus,
            intelliFlowCan($user, 'invoices', 'create'),
            intelliFlowCan($user, 'invoices', 'update')
        );
    }

    /** Saves the reviewer's draft (any completeness; the format must be valid). Only before confirmation. */
    public function save(int $id, array $user, $input): array
    {
        $this->requireReadAndUpdate($user);
        $draft = $this->normalize($input);
        $this->db->beginTransaction();
        try {
            $this->lockReviewable($id, $user);
            $this->db->execute(<<<'SQL'
BEGIN
    UPDATE INVOICE_UPLOADS
       SET REVIEW_JSON = :review, REVIEW_SAVED_AT = SYSTIMESTAMP, REVIEW_SAVED_BY = :user_id, UPDATED_AT = SYSTIMESTAMP
     WHERE UPLOAD_ID = :id;
END;
SQL, ['review' => self::encode($draft), 'user_id' => (int) $user['id'], 'id' => $id]);
            $this->db->commit();
        } catch (Throwable $error) {
            $this->db->rollback();
            throw $error;
        }

        return $this->get($id, $user);
    }

    /**
     * Saves the draft and turns it into an invoice: INVOICES (status EXTRACTED) and INVOICE_ITEMS, all in one
     * transaction; the upload becomes CONFIRMED with its INVOICE_ID. Team 2 submits the linked invoice separately.
     *
     * @return array{invoice_id: int, upload: array<string, mixed>}
     * @throws ReviewIncompleteException When anything required is missing or inconsistent (nothing is saved).
     */
    public function confirm(int $id, array $user, $input): array
    {
        $this->requireReadAndUpdate($user);
        $draft = $this->normalize($input);

        $this->db->beginTransaction();
        try {
            $upload = $this->lockReviewable($id, $user);
            $problems = $this->problems($draft, true);
            if ($problems !== []) {
                throw new ReviewIncompleteException($problems);
            }
            $extraction = $upload['READING_CHOICE'] === 'server' && $upload['SERVER_EXTRACTION_JSON'] !== null
                ? $upload['SERVER_EXTRACTION_JSON'] : $upload['EXTRACTION_JSON'];
            $confidence = $extraction === null ? null : (json_decode((string) $extraction, true)['confidence'] ?? null);

            $this->db->execute(<<<'SQL'
BEGIN
    INSERT INTO INVOICES (INVOICE_ID, VENDOR_ID, VENDOR_LOCATION, INVOICE_NUMBER, INVOICE_DATE, DUE_DATE, CURRENCY_CODE,
                          SUBTOTAL_AMOUNT, TAX_AMOUNT, TOTAL_AMOUNT, STATUS, SOURCE_FILENAME, AI_EXTRACTION_JSON,
                          EXTRACTION_CONFIDENCE)
    VALUES (INVOICES_SEQ.NEXTVAL, :vendor_id, :location, :invoice_number, TO_DATE(:invoice_date, 'YYYY-MM-DD'),
            TO_DATE(:due_date, 'YYYY-MM-DD'), :currency, :subtotal_cents / 100.0, :tax_cents / 100.0, :total_cents / 100.0,
            'EXTRACTED', :source_filename, :extraction, :confidence_hundredths / 100.0);
END;
SQL, array_merge(self::headerBinds($draft), [
                'source_filename' => $upload['ORIGINAL_FILENAME'],
                'extraction' => $extraction,
                'confidence_hundredths' => is_int($confidence) || is_float($confidence) ? (int) round($confidence * 100) : null,
            ]));
            $invoice = $this->db->selectOne(
                'SELECT INVOICE_ID FROM INVOICES WHERE VENDOR_ID = :vendor_id AND INVOICE_NUMBER = :invoice_number',
                ['vendor_id' => $draft['vendor_id'], 'invoice_number' => $draft['invoice_number']]
            );
            $invoiceId = (int) $invoice['INVOICE_ID'];
            $this->insertLines($invoiceId, $draft);
            $this->db->execute(<<<'SQL'
BEGIN
    UPDATE INVOICE_UPLOADS
       SET STATUS = 'CONFIRMED', INVOICE_ID = :invoice_id, REVIEW_JSON = :review, REVIEW_SAVED_AT = SYSTIMESTAMP,
           REVIEW_SAVED_BY = :user_id, UPDATED_AT = SYSTIMESTAMP
     WHERE UPLOAD_ID = :id;
END;
SQL, ['invoice_id' => $invoiceId, 'review' => self::encode($draft), 'user_id' => (int) $user['id'], 'id' => $id]);
            $this->db->commit();
        } catch (Throwable $error) {
            $this->db->rollback();
            throw $error;
        }

        return ['invoice_id' => $invoiceId, 'upload' => $this->uploads->get($id, $user, true)];
    }

    /**
     * Saves changes to the confirmed invoice of an upload while the invoice is still EXTRACTED or REJECTED. The upload
     * stays CONFIRMED and the invoice keeps its status; submit or resubmit follows separately.
     *
     * @return array<string, mixed> The review, as get() returns it.
     * @throws ReviewIncompleteException When anything required is missing or inconsistent (nothing is saved).
     */
    public function revise(int $id, array $user, $input): array
    {
        $this->requireReadAndUpdate($user);
        $draft = $this->normalize($input);

        $this->db->beginTransaction();
        try {
            $upload = $this->lockRevisable($id, $user);
            $problems = $this->problems($draft, true, (int) $upload['INVOICE_ID']);
            if ($problems !== []) {
                throw new ReviewIncompleteException($problems);
            }
            $invoiceId = (int) $upload['INVOICE_ID'];
            $this->db->execute(<<<'SQL'
BEGIN
    UPDATE INVOICES
       SET VENDOR_ID = :vendor_id, VENDOR_LOCATION = :location, INVOICE_NUMBER = :invoice_number,
           INVOICE_DATE = TO_DATE(:invoice_date, 'YYYY-MM-DD'), DUE_DATE = TO_DATE(:due_date, 'YYYY-MM-DD'),
           CURRENCY_CODE = :currency, SUBTOTAL_AMOUNT = :subtotal_cents / 100.0, TAX_AMOUNT = :tax_cents / 100.0,
           TOTAL_AMOUNT = :total_cents / 100.0, UPDATED_AT = SYSTIMESTAMP
     WHERE INVOICE_ID = :invoice_id;
END;
SQL, array_merge(self::headerBinds($draft), ['invoice_id' => $invoiceId]));
            $this->db->execute('DELETE FROM INVOICE_ITEMS WHERE INVOICE_ID = :invoice_id', ['invoice_id' => $invoiceId]);
            $this->insertLines($invoiceId, $draft);
            $this->db->execute(<<<'SQL'
BEGIN
    UPDATE INVOICE_UPLOADS
       SET REVIEW_JSON = :review, REVIEW_SAVED_AT = SYSTIMESTAMP, REVIEW_SAVED_BY = :user_id, UPDATED_AT = SYSTIMESTAMP
     WHERE UPLOAD_ID = :id;
END;
SQL, ['review' => self::encode($draft), 'user_id' => (int) $user['id'], 'id' => $id]);
            $this->db->commit();
        } catch (Throwable $error) {
            $this->db->rollback();
            throw $error;
        }

        return $this->get($id, $user);
    }

    /**
     * Submits the linked invoice of a confirmed upload for approval (EXTRACTED to PENDING_APPROVAL).
     *
     * @return array{invoice_id: int, upload_id: int, status: string, status_label: string}
     */
    public function submit(int $invoiceId, array $user): array
    {
        return $this->handOff($invoiceId, $user, false);
    }

    /**
     * Sends the linked invoice of a confirmed upload back for approval after rejection (REJECTED to PENDING_APPROVAL).
     *
     * @return array{invoice_id: int, upload_id: int, status: string, status_label: string}
     */
    public function resubmit(int $invoiceId, array $user): array
    {
        return $this->handOff($invoiceId, $user, true);
    }

    /**
     * Checks that a confirmed upload links to the invoice and that the user may see it, then lets the Approvals service
     * change the status, set the required levels and write the log row in its own transaction.
     *
     * @return array{invoice_id: int, upload_id: int, status: string, status_label: string}
     */
    private function handOff(int $invoiceId, array $user, bool $resubmit): array
    {
        $this->requirePermission($user, 'create');
        $this->requirePermission($user, 'read');
        if ($invoiceId < 1) {
            throw new IngestionValidationException('Invoice ID must be a positive integer.');
        }

        $linkedUploads = $this->db->select(
            'SELECT UPLOAD_ID, STATUS FROM INVOICE_UPLOADS WHERE INVOICE_ID = :invoice_id',
            ['invoice_id' => $invoiceId]
        );
        if ($linkedUploads === []) {
            throw new IngestionNotFoundException('Invoice not found.');
        }
        $upload = null;
        foreach ($linkedUploads as $linkedUpload) {
            if ($linkedUpload['STATUS'] === 'CONFIRMED') {
                $upload = $linkedUpload;
                break;
            }
        }
        if ($upload === null) {
            throw new InvoiceSubmissionConflictException('The linked upload is not confirmed.');
        }

        $approvals = new ApprovalSubmitService($this->db);
        $result = $resubmit ? $approvals->resubmit($user, $invoiceId) : $approvals->submit($user, $invoiceId);
        if ($result['ok'] !== true) {
            throw match ($result['code']) {
                'not_found' => new IngestionNotFoundException($result['message']),
                'stale' => new InvoiceSubmissionConflictException('This invoice is no longer eligible for submission.'),
                'forbidden' => new IngestionForbiddenException($result['message']),
                default => new RuntimeException($result['message']),
            };
        }

        return [
            'invoice_id' => $invoiceId,
            'upload_id' => (int) $upload['UPLOAD_ID'],
            'status' => 'PENDING_APPROVAL',
            'status_label' => self::INVOICE_STATUS_LABELS['PENDING_APPROVAL'],
        ];
    }

    // ---- Draft building -----------------------------------------------------------

    /** A first draft from the extraction; one line for the subtotal when no lines were recognised. */
    private function draftFromExtraction(?array $extraction, ?array $suggestion): array
    {
        $value = static fn (string $key) => $extraction[$key] ?? null;
        $lines = [];
        foreach (($extraction['lines'] ?? []) as $line) {
            $lines[] = [
                'description' => $line['description'] ?? null,
                'quantity' => $line['quantity'] ?? '1',
                'unit_price' => $line['unit_price'] ?? ($line['amount'] ?? null),
                'amount' => $line['amount'] ?? null,
                'gl_account_id' => null,
                'project_code' => null,
            ];
        }
        $subtotal = $value('subtotal') ?? $value('total');
        if ($lines === [] && $subtotal !== null) {
            $lines[] = ['description' => $extraction['vendor']['name'] ?? 'Invoice', 'quantity' => '1', 'unit_price' => $subtotal,
                        'amount' => $subtotal, 'gl_account_id' => null, 'project_code' => null];
        }

        return $this->normalize([
            'vendor_id' => $suggestion['id'] ?? null,
            'vendor_name' => $extraction['vendor']['name'] ?? null,
            'location' => $extraction['vendor']['location'] ?? null,
            'invoice_number' => $value('invoice_number'),
            'invoice_date' => $value('invoice_date'),
            'due_date' => $value('due_date'),
            'currency' => $value('currency') ?? ($suggestion['currency'] ?? null),
            'subtotal' => $subtotal,
            'tax' => $value('tax') ?? ($subtotal !== null ? '0.00' : null),
            'total' => $value('total'),
            'lines' => array_slice($lines, 0, self::MAX_LINES),
        ]);
    }

    /** Matches the extracted vendor to an active vendor: by tax ID first, then by name (case and punctuation ignored). */
    private function vendorSuggestion(?array $extraction): ?array
    {
        $taxId = self::squash($extraction['vendor']['tax_id'] ?? '');
        $name = self::squash($extraction['vendor']['name'] ?? '');
        if ($taxId === '' && $name === '') {
            return null;
        }
        $vendors = $this->db->select("SELECT VENDOR_ID, VENDOR_NAME, LEGAL_NAME, TAX_ID, CURRENCY_CODE FROM VENDORS WHERE STATUS = 'ACTIVE'");
        foreach ([['tax_id', $taxId], ['name', $name]] as [$by, $wanted]) {
            if ($wanted === '') {
                continue;
            }
            foreach ($vendors as $vendor) {
                $candidates = $by === 'tax_id' ? [$vendor['TAX_ID']] : [$vendor['VENDOR_NAME'], $vendor['LEGAL_NAME']];
                foreach ($candidates as $candidate) {
                    if ($candidate !== null && self::squash($candidate) === $wanted) {
                        return ['id' => (int) $vendor['VENDOR_ID'], 'name' => $vendor['VENDOR_NAME'], 'matched_by' => $by,
                                'currency' => trim((string) $vendor['CURRENCY_CODE'])];
                    }
                }
            }
        }
        return null;
    }

    // ---- Validation ------------------------------------------------------------------

    /**
     * Checks types, formats and lengths and returns the draft in its stored shape. Missing values are allowed here.
     *
     * @throws ReviewFormatException
     */
    private function normalize($input): array
    {
        if (!is_array($input)) {
            throw new ReviewFormatException([['field' => 'review', 'message' => 'Send the review as a JSON object.']]);
        }
        $problems = [];
        $text = static function ($value, string $field, int $max) use (&$problems): ?string {
            if ($value === null || (is_string($value) && trim($value) === '')) {
                return null;
            }
            if (!is_string($value) || !mb_check_encoding($value, 'UTF-8')) {
                $problems[] = ['field' => $field, 'message' => "$field must be text."];
                return null;
            }
            $value = trim((string) preg_replace('/\s+/u', ' ', $value));
            if (mb_strlen($value) > $max) {
                $problems[] = ['field' => $field, 'message' => "$field must be at most $max characters."];
            }
            return $value;
        };
        $id = static function ($value, string $field) use (&$problems): ?int {
            if ($value === null || $value === '') {
                return null;
            }
            if (is_string($value) && preg_match('/^[1-9][0-9]{0,11}$/D', $value)) {
                return (int) $value;
            }
            if (!is_int($value) || $value < 1) {
                $problems[] = ['field' => $field, 'message' => "$field must be a positive whole number."];
                return null;
            }
            return $value;
        };
        $date = static function ($value, string $field) use (&$problems): ?string {
            if ($value === null || $value === '') {
                return null;
            }
            $parsed = is_string($value) ? DateTimeImmutable::createFromFormat('!Y-m-d', $value) : false;
            if ($parsed === false || $parsed->format('Y-m-d') !== $value) {
                $problems[] = ['field' => $field, 'message' => "$field must be a date as YYYY-MM-DD."];
                return null;
            }
            return $value;
        };
        $decimal = static function ($value, string $field, int $places) use (&$problems): ?string {
            if ($value === null || $value === '') {
                return null;
            }
            if (is_int($value)) {
                $value = (string) $value;
            }
            if (!is_string($value) || !preg_match('/^\d{1,14}(\.\d{1,' . $places . '})?$/D', trim($value))) {
                $problems[] = ['field' => $field, 'message' => "$field must be a non-negative amount with at most $places decimal places, as text (for example \"12.50\")."];
                return null;
            }
            [$whole, $fraction] = array_pad(explode('.', trim($value)), 2, '');
            return ltrim($whole, '0') === '' ? '0.' . str_pad($fraction, $places, '0') : ltrim($whole, '0') . '.' . str_pad($fraction, $places, '0');
        };

        $currency = $input['currency'] ?? null;
        if ($currency !== null && $currency !== '' && (!is_string($currency) || !preg_match('/^[A-Za-z]{3}$/D', trim($currency)))) {
            $problems[] = ['field' => 'currency', 'message' => 'currency must be a 3-letter code such as USD.'];
            $currency = null;
        }
        $baseCurrency = $input['base_currency'] ?? null;
        if ($baseCurrency === '') {
            $baseCurrency = null;
        } elseif ($baseCurrency !== null) {
            if (!is_string($baseCurrency) || !in_array(strtoupper(trim($baseCurrency)), self::BASE_CURRENCIES, true)) {
                $problems[] = ['field' => 'base_currency', 'message' => 'Choose a supported base currency.'];
                $baseCurrency = null;
            } else {
                $baseCurrency = strtoupper(trim($baseCurrency));
            }
        }
        $draft = [
            'vendor_id' => $id($input['vendor_id'] ?? null, 'vendor_id'),
            'vendor_name' => $text($input['vendor_name'] ?? null, 'vendor_name', 200),
            'location' => $text($input['location'] ?? null, 'location', 1000),
            'invoice_number' => $text($input['invoice_number'] ?? null, 'invoice_number', 100),
            'invoice_date' => $date($input['invoice_date'] ?? null, 'invoice_date'),
            'due_date' => $date($input['due_date'] ?? null, 'due_date'),
            'currency' => is_string($currency) && $currency !== '' ? strtoupper(trim($currency)) : null,
            'base_currency' => $baseCurrency,
            'subtotal' => $decimal($input['subtotal'] ?? null, 'subtotal', 2),
            'tax' => $decimal($input['tax'] ?? null, 'tax', 2),
            'total' => $decimal($input['total'] ?? null, 'total', 2),
            'lines' => [],
        ];
        $currenciesSelected = $draft['currency'] !== null && $draft['base_currency'] !== null;
        $sameCurrency = $currenciesSelected && $draft['currency'] === $draft['base_currency'];
        $draft['conversion'] = [
            'from_currency' => $draft['currency'],
            'to_currency' => $draft['base_currency'],
            'exchange_rate' => $sameCurrency ? '1' : null,
            'converted_total' => $sameCurrency ? $draft['total'] : null,
            'status' => !$currenciesSelected ? 'unselected' : ($sameCurrency ? 'available' : 'rate_unavailable'),
        ];
        $lines = $input['lines'] ?? [];
        if (!is_array($lines) || !array_is_list($lines)) {
            $problems[] = ['field' => 'lines', 'message' => 'lines must be a list.'];
            $lines = [];
        } elseif (count($lines) > self::MAX_LINES) {
            $problems[] = ['field' => 'lines', 'message' => 'An invoice can have at most ' . self::MAX_LINES . ' lines.'];
            $lines = [];
        }
        foreach ($lines as $index => $line) {
            $field = 'lines[' . ($index + 1) . ']';
            if (!is_array($line)) {
                $problems[] = ['field' => $field, 'message' => "$field must be an object."];
                continue;
            }
            $draft['lines'][] = [
                'description' => $text($line['description'] ?? null, "$field.description", 1000),
                'quantity' => $decimal($line['quantity'] ?? null, "$field.quantity", 4),
                'unit_price' => $decimal($line['unit_price'] ?? null, "$field.unit_price", 4),
                'amount' => $decimal($line['amount'] ?? null, "$field.amount", 2),
                'gl_account_id' => $id($line['gl_account_id'] ?? null, "$field.gl_account_id"),
                'project_code' => $text($line['project_code'] ?? null, "$field.project_code", 50),
            ];
        }
        if ($problems !== []) {
            throw new ReviewFormatException($problems);
        }
        return $draft;
    }

    /**
     * What stops this draft from becoming an invoice. With $forConfirm, the vendor, GL accounts and duplicates are
     * also checked against the database.
     *
     * @return list<array{field: string, message: string}>
     */
    private function problems(array $draft, bool $forConfirm, ?int $ignoreInvoiceId = null): array
    {
        $problems = [];
        $add = static function (string $field, string $message) use (&$problems): void {
            $problems[] = ['field' => $field, 'message' => $message];
        };
        $labels = ['vendor_id' => 'Vendor', 'invoice_number' => 'Bill number', 'invoice_date' => 'Bill date', 'due_date' => 'Due date',
                   'currency' => 'Currency', 'subtotal' => 'Subtotal', 'tax' => 'Tax', 'total' => 'Total'];
        foreach ($labels as $field => $label) {
            if ($draft[$field] === null) {
                $add($field, "$label is required.");
            }
        }
        if ($draft['invoice_date'] !== null && $draft['due_date'] !== null && $draft['due_date'] < $draft['invoice_date']) {
            $add('due_date', 'Due date cannot be before the bill date.');
        }
        if ($draft['subtotal'] !== null && $draft['tax'] !== null && $draft['total'] !== null
            && self::units($draft['subtotal'], 2) + self::units($draft['tax'], 2) !== self::units($draft['total'], 2)) {
            $add('total', 'Total must equal subtotal plus tax.');
        }
        if ($draft['lines'] === []) {
            $add('lines', 'Add at least one line.');
        }
        $lineSum = 0;
        foreach ($draft['lines'] as $index => $line) {
            $field = 'lines[' . ($index + 1) . ']';
            $number = $index + 1;
            if ($line['description'] === null) {
                $add("$field.description", "Line $number needs a description.");
            }
            if ($line['amount'] === null) {
                $add("$field.amount", "Line $number needs an amount.");
            } else {
                $lineSum += self::units($line['amount'], 2);
            }
            if ($line['quantity'] === null || self::units($line['quantity'], 4) === 0) {
                $add("$field.quantity", "Line $number needs a quantity above zero.");
            }
            if ($line['unit_price'] === null) {
                $add("$field.unit_price", "Line $number needs a unit price.");
            }
            if ($line['gl_account_id'] === null) {
                $add("$field.gl_account_id", "Line $number needs a GL account.");
            }
        }
        if ($draft['subtotal'] !== null && $draft['lines'] !== [] && $lineSum !== self::units($draft['subtotal'], 2)) {
            $add('lines', 'Line amounts add up to ' . self::format($lineSum) . ' but the subtotal is ' . $draft['subtotal'] . '.');
        }
        if (!$forConfirm) {
            return $problems;
        }

        if ($draft['vendor_id'] !== null) {
            $vendor = $this->db->selectOne('SELECT STATUS FROM VENDORS WHERE VENDOR_ID = :id', ['id' => $draft['vendor_id']]);
            if ($vendor === null) {
                $add('vendor_id', 'The selected vendor does not exist.');
            } elseif ($vendor['STATUS'] !== 'ACTIVE') {
                $add('vendor_id', 'The selected vendor is not active.');
            } elseif ($draft['invoice_number'] !== null) {
                $sql = 'SELECT INVOICE_ID FROM INVOICES WHERE VENDOR_ID = :vendor_id AND INVOICE_NUMBER = :invoice_number';
                $binds = ['vendor_id' => $draft['vendor_id'], 'invoice_number' => $draft['invoice_number']];
                if ($ignoreInvoiceId !== null) {
                    $sql .= ' AND INVOICE_ID <> :ignore_id';
                    $binds['ignore_id'] = $ignoreInvoiceId;
                }
                $existing = $this->db->selectOne($sql, $binds);
                if ($existing !== null) {
                    $add('invoice_number', 'Bill ' . $draft['invoice_number'] . ' from this vendor already exists as invoice #' . (int) $existing['INVOICE_ID'] . '.');
                }
            }
        }
        $accountIds = array_values(array_unique(array_filter(array_column($draft['lines'], 'gl_account_id'))));
        foreach ($accountIds as $accountId) {
            $account = $this->db->selectOne('SELECT IS_ACTIVE FROM GL_ACCOUNTS WHERE GL_ACCOUNT_ID = :id', ['id' => $accountId]);
            if ($account === null || $account['IS_ACTIVE'] !== 'Y') {
                foreach ($draft['lines'] as $index => $line) {
                    if ($line['gl_account_id'] === $accountId) {
                        $add('lines[' . ($index + 1) . '].gl_account_id', 'Line ' . ($index + 1) . ($account === null ? ' has an unknown GL account.' : ' has an inactive GL account.'));
                    }
                }
            }
        }
        return $problems;
    }

    // ---- Helpers -------------------------------------------------------------------------

    private function response(
        array $upload,
        array $draft,
        string $source,
        ?string $savedAt,
        ?array $suggestion,
        ?string $invoiceStatus,
        bool $canSubmitPermission,
        bool $canUpdatePermission
    ): array
    {
        $confirmed = $upload['status'] === 'CONFIRMED';
        $problems = $confirmed ? [] : $this->problems($draft, true);
        return [
            'upload' => $upload,
            'review' => $draft,
            'source' => $source,
            'saved_at' => $savedAt,
            'vendor_suggestion' => $suggestion === null ? null : ['id' => $suggestion['id'], 'name' => $suggestion['name'], 'matched_by' => $suggestion['matched_by']],
            'problems' => $problems,
            'can_confirm' => $canUpdatePermission && !$confirmed && $problems === [] && in_array($upload['status'], ['UPLOADED', 'EXTRACTED'], true),
            'invoice_id' => $upload['invoice_id'],
            'invoice_status' => $invoiceStatus,
            'invoice_status_label' => $invoiceStatus === null ? null : (self::INVOICE_STATUS_LABELS[$invoiceStatus] ?? 'Status unavailable'),
            'can_submit' => $confirmed && $invoiceStatus === 'EXTRACTED' && $canSubmitPermission,
            'can_resubmit' => $confirmed && $invoiceStatus === 'REJECTED' && $canSubmitPermission,
            'can_revise' => $confirmed && in_array($invoiceStatus, ['EXTRACTED', 'REJECTED'], true) && $canUpdatePermission,
        ];
    }

    /** Locks a confirmed upload and its invoice for a revision; the invoice must not have been submitted yet. */
    private function lockRevisable(int $id, array $user): array
    {
        $row = $this->db->selectOne(
            'SELECT UPLOAD_ID, UPLOADED_BY, STATUS, INVOICE_ID FROM INVOICE_UPLOADS WHERE UPLOAD_ID = :id FOR UPDATE',
            ['id' => $id]
        );
        if ($row === null) {
            throw new IngestionNotFoundException('Upload not found.');
        }
        if ($row['STATUS'] !== 'CONFIRMED' || $row['INVOICE_ID'] === null) {
            throw new IngestionValidationException('This upload is not confirmed, so its invoice cannot be edited here.');
        }
        $invoiceId = (int) $row['INVOICE_ID'];
        $invoice = $this->db->selectOne('SELECT STATUS FROM INVOICES WHERE INVOICE_ID = :id FOR UPDATE', ['id' => $invoiceId]);
        if (!in_array($invoice['STATUS'] ?? null, ['EXTRACTED', 'REJECTED'], true)) {
            throw new IngestionValidationException('Invoice #' . $invoiceId . ' is no longer waiting for submission and cannot change.');
        }

        return $row;
    }

    /** The INVOICES header binds shared by confirm and revise. */
    private static function headerBinds(array $draft): array
    {
        return [
            'vendor_id' => $draft['vendor_id'],
            'location' => $draft['location'],
            'invoice_number' => $draft['invoice_number'],
            'invoice_date' => $draft['invoice_date'],
            'due_date' => $draft['due_date'],
            'currency' => $draft['currency'],
            // Whole cents and hundredths: no locale-dependent decimal separators in the binds.
            'subtotal_cents' => self::units($draft['subtotal'], 2),
            'tax_cents' => self::units($draft['tax'], 2),
            'total_cents' => self::units($draft['total'], 2),
        ];
    }

    /** Inserts the draft's lines as the items of an invoice. */
    private function insertLines(int $invoiceId, array $draft): void
    {
        foreach ($draft['lines'] as $index => $line) {
            $this->db->execute(
                'INSERT INTO INVOICE_ITEMS (INVOICE_ITEM_ID, INVOICE_ID, LINE_NUMBER, DESCRIPTION, QUANTITY, UNIT_PRICE, '
                . 'LINE_AMOUNT, GL_ACCOUNT_ID, PROJECT_CODE) VALUES (INVOICE_ITEMS_SEQ.NEXTVAL, :invoice_id, :line_number, '
                . ':description, :quantity_units / 10000.0, :unit_price_units / 10000.0, :amount_cents / 100.0, :gl_account_id, :project_code)',
                [
                    'invoice_id' => $invoiceId,
                    'line_number' => $index + 1,
                    'description' => $line['description'],
                    'quantity_units' => self::units($line['quantity'], 4),
                    'unit_price_units' => self::units($line['unit_price'], 4),
                    'amount_cents' => self::units($line['amount'], 2),
                    'gl_account_id' => $line['gl_account_id'],
                    'project_code' => $line['project_code'],
                ]
            );
        }
    }

    /** Locks the upload for a change; it must be visible to the user and not yet confirmed or discarded. */
    private function lockReviewable(int $id, array $user): array
    {
        $row = $this->db->selectOne(
            'SELECT UPLOAD_ID, UPLOADED_BY, STATUS, INVOICE_ID, ORIGINAL_FILENAME, READING_CHOICE, EXTRACTION_JSON, SERVER_EXTRACTION_JSON '
            . 'FROM INVOICE_UPLOADS WHERE UPLOAD_ID = :id FOR UPDATE',
            ['id' => $id]
        );
        if ($row === null) {
            throw new IngestionNotFoundException('Upload not found.');
        }
        if (!in_array($row['STATUS'], ['UPLOADED', 'EXTRACTED'], true)) {
            throw new IngestionValidationException($row['STATUS'] === 'CONFIRMED'
                ? 'This upload is already confirmed as invoice #' . (int) $row['INVOICE_ID'] . '.'
                : 'This upload is ' . strtolower($row['STATUS']) . ' and can no longer change.');
        }
        return $row;
    }

    private function requirePermission(array $user, string $action): void
    {
        if (!intelliFlowCan($user, 'invoices', $action)) {
            throw new IngestionForbiddenException('You need the invoices ' . $action . ' permission.');
        }
    }

    private function requireReadAndUpdate(array $user): void
    {
        $this->requirePermission($user, 'read');
        $this->requirePermission($user, 'update');
    }

    private static function encode(array $draft): string
    {
        return json_encode($draft, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /** "12.5" with 2 places is 1250: exact integer arithmetic, no floats. */
    private static function units(string $decimal, int $places): int
    {
        [$whole, $fraction] = array_pad(explode('.', $decimal), 2, '');
        return (int) $whole * 10 ** $places + (int) str_pad(substr($fraction, 0, $places), $places, '0');
    }

    private static function format(int $cents): string
    {
        return intdiv($cents, 100) . '.' . str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
    }

    /** Lower case letters and digits only: "Acme Supplies, Ltd." and "ACME SUPPLIES LTD" compare equal. */
    private static function squash(string $value): string
    {
        return (string) preg_replace('/[^\p{L}\p{N}]/u', '', mb_strtolower($value));
    }
}
