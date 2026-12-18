<?php
/**
 * Purpose: Rule-based invoice parser: finds vendor, tax ID, invoice number, dates, currency, totals and line items
 * in raw document text (from pdf.js or OCR) using label patterns, without any AI service.
 *
 * Every guess or derived value adds a warning so the reviewer knows what to check. Values it cannot find stay
 * null; IngestionContract then marks required ones as errors.
 *
 * @author    Team 2 (Ingestion)
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */
declare(strict_types=1);

require_once __DIR__ . '/extractor.php';

final class RuleBasedInvoiceExtractor implements InvoiceExtractor
{
    /** Money: 1,234.56 / 1,23,456.78 / 1.234,56 / 1234.5 / 1234. Never a rate: "9%" is not an amount. */
    private const AMOUNT = '(\d{1,3}(?:[.,]\d{2,3})+(?:[.,]\d{1,2})?|\d+(?:[.,]\d{1,2})?)(?![\d.,]*\d)(?!\s*%)';
    /** What may sit between a label and its amount: separators, currency marks and an optional rate such as "@ 9%". */
    private const GAP = '(?:[\s:=\-–()\[\]@#₹$€£]|rs\.?|inr|usd|eur|gbp|amount|amt|in)*?(?:\d+(?:[.,]\d+)?\s*%[\s:=\-–()\]]*)?(?:[\s:=\-–()\[\]₹$€£]|rs\.?|inr|usd|eur|gbp)*';
    private const MONTHS = ['jan' => 1, 'feb' => 2, 'mar' => 3, 'apr' => 4, 'may' => 5, 'jun' => 6,
        'jul' => 7, 'aug' => 8, 'sep' => 9, 'oct' => 10, 'nov' => 11, 'dec' => 12];
    private const CURRENCY_CODES = ['INR', 'USD', 'EUR', 'GBP', 'AUD', 'CAD', 'SGD', 'AED', 'JPY', 'CHF', 'CNY', 'NZD', 'ZAR'];
    private const COMPANY_SUFFIX = '/(?:(?:pvt|private)\.?\s*(?:ltd|limited)\b|\b(?:ltd|limited|llc|llp|inc|incorporated|corp|corporation|pvt|private|gmbh|plc|pte|co\.|company|enterprises|traders|industries|solutions|services|technologies|stationers|supplies)\b)/iu';

    /** @var list<array{field:string, severity:string, message:string}> */
    private array $issues = [];

    /** @param string $dateOrder How to read ambiguous dates like 05/12/2026: 'DMY' (5 Dec) or 'MDY' (May 12). */
    public function __construct(private string $dateOrder = 'DMY')
    {
        if (!in_array($dateOrder, ['DMY', 'MDY'], true)) {
            throw new InvalidArgumentException('Date order must be DMY or MDY.');
        }
    }

    public function extract(string $text): array
    {
        $this->issues = [];
        // OCR often reads the rupee sign in "Amount Paid (₹):" as "(2)", "(3)" or "(z)"; the digit must not become the total.
        $text = (string) preg_replace('/((?:amount|total|paid|payable|due)[^\n:()]{0,15}?)\s*\(\s*(?:₹|[23z7%?])\s*\)(?=\s*[:\-]?\s*\d|\s*[:\-]\s*$)/imu', '$1 (₹)', $text);
        $lines = self::lines($text);
        $vendor = $this->vendorName($lines);

        $result = [
            'extractor' => 'rules',
            'vendor' => [
                'name' => $vendor['name'] ?? null,
                'tax_id' => $this->taxId($lines),
                'location' => $this->vendorLocation($lines, $vendor['line_index'] ?? null, $vendor['name'] ?? null),
            ],
            'invoice_number' => $this->invoiceNumber($lines),
            'invoice_date' => $this->invoiceDate($lines),
            'due_date' => $this->labelledDate($lines, ['due date', 'payment due', 'due on', 'due by', 'pay by', 'due'], 'due_date'),
            'currency' => $this->currency($text),
            'lines' => $this->lineItems($lines),
            'confidence' => null,
        ];
        $result += $this->totals($lines, $text, $result['lines']);
        $result['issues'] = $this->issues;

        return $result;
    }

    // ---- Text preparation --------------------------------------------------------------

    /** @return list<string> Non-empty lines with table borders removed and spacing normalized. */
    private static function lines(string $text): array
    {
        $text = str_replace(["\r\n", "\r", '|', '¦', '—', '–', "\u{00A0}"], ["\n", "\n", ' ', ' ', '-', '-', ' '], $text);
        $lines = [];
        foreach (explode("\n", $text) as $line) {
            $line = trim((string) preg_replace('/[ \t]+/u', ' ', $line));
            if ($line !== '') {
                $lines[] = $line;
            }
        }
        return $lines;
    }

    /** Turns a label like "invoice no" into a pattern tolerant of OCR spacing: invoice\s*no. */
    private static function labelPattern(string $label): string
    {
        return implode('\s*', array_map(static fn (string $word) => preg_quote($word, '/'), explode(' ', $label)));
    }

    /** Normalizes a matched amount to a plain decimal string ("1.234,56" → "1234.56"), or null. */
    public static function normalizeAmount(string $raw): ?string
    {
        $raw = str_replace(' ', '', $raw);
        $lastComma = strrpos($raw, ',');
        $lastDot = strrpos($raw, '.');
        if ($lastComma !== false && $lastDot !== false) {
            $decimal = $lastComma > $lastDot ? ',' : '.';
        } elseif ($lastComma !== false) {
            // One comma followed by exactly two digits is a decimal comma (12,50); otherwise commas group thousands.
            $decimal = substr_count($raw, ',') === 1 && preg_match('/,\d{2}$/', $raw) ? ',' : '';
        } elseif ($lastDot !== false) {
            // OCR often reads "1,200.00" as "1.200.00": several dots ending in two digits keep the last as decimal point.
            $decimal = substr_count($raw, '.') === 1 || preg_match('/\.\d{2}$/', $raw) ? '.' : '';
        } else {
            $decimal = '';
        }
        if ($decimal === '') {
            $value = str_replace([',', '.'], '', $raw);
        } else {
            $position = strrpos($raw, $decimal);
            $value = str_replace([',', '.'], '', substr($raw, 0, $position)) . '.' . substr($raw, $position + 1);
        }
        return preg_match('/^\d+(?:\.\d+)?$/D', $value) ? $value : null;
    }

    private static function toCents(string $amount): int
    {
        [$whole, $fraction] = explode('.', $amount) + [1 => ''];
        return (int) $whole * 100 + (int) str_pad(substr($fraction, 0, 2), 2, '0');
    }

    private static function fromCents(int $cents): string
    {
        return intdiv($cents, 100) . '.' . str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
    }

    private function warn(string $field, string $message): void
    {
        $this->issues[] = ['field' => $field, 'severity' => 'warning', 'message' => $message];
    }

    // ---- Vendor and identifiers ----------------------------------------------------------

    /** @return ?array{name:string, line_index:int} */
    private function vendorName(array $lines): ?array
    {
        // Lines under "Bill to" / "Ship to" describe the customer, not the vendor.
        $customerLines = [];
        // The block ends after 3 lines or at the first line that starts another section.
        $sectionStart = '/\b(?:invoice|inv|bill\s*no|receipt|date|due|gstin|tax|vat|total|ship(?:ped)?\s*to|from|seller|supplier|vendor|description|item)\b/iu';
        foreach ($lines as $index => $line) {
            if (!preg_match('/\b(?:b[il1|]{3}(?:ed)?\s*to|ship(?:ped)?\s*to|sold\s*to|customer|buyer|consignee)\b/iu', $line)) {
                continue;
            }
            $customerLines[$index] = true;
            for ($next = $index + 1; $next <= $index + 3 && isset($lines[$next]) && !preg_match($sectionStart, $lines[$next]); $next++) {
                $customerLines[$next] = true;
            }
        }
        // "Thank you for choosing … services" is a greeting, not a company name.
        $greeting = '/^\W*(?:thank\s*(?:you|s)|thanks)\b/iu';
        foreach ($lines as $index => $line) {
            if (isset($customerLines[$index]) || !preg_match(self::COMPANY_SUFFIX, $line) || preg_match($greeting, $line)) {
                continue;
            }
            // "Registered Office: Acme Retail Limited, 3rd floor, …" → "Acme Retail Limited".
            $name = trim((string) preg_replace('/^(?:registered\s*office|regd\.?\s*office|from|seller|supplier|vendor|sold\s*by)\s*[:\-]\s*/iu', '', $line));
            // OCR often drops the space: "HARDWARE PVTLTD" → "HARDWARE PVT LTD".
            $name = (string) preg_replace('/(?<=\p{L})(pvt|private)\.?(ltd|limited)\b/iu', ' $1 $2', $name);
            $name = (string) preg_replace('/\b(pvt|private)\.?(ltd|limited)\b/iu', '$1 $2', $name);
            $name = trim(preg_split('/\s*(?:,|\s-\s|\bGSTIN\b|\bTax\s*ID\b|\bPhone\b|\bTel\b)/iu', $name)[0]);
            if (mb_strlen($name) >= 3 && mb_strlen($name) <= 120 && !preg_match('/^\W*(?:tax\s*)?invoice\b/iu', $name)) {
                $this->warn('vendor.name', 'Vendor name was taken from a company-name line; check it.');
                return ['name' => $name, 'line_index' => $index];
            }
        }
        foreach (array_slice($lines, 0, 5, true) as $index => $line) {
            if (isset($customerLines[$index]) || str_contains($line, ':') || preg_match('/\d{3,}/', $line) || preg_match($greeting, $line)
                || preg_match('/^(?:(?:tax\s*)?invoice|bill|receipt|payment\s*receipt|estimate|quotation|original|duplicate|page\b)/iu', $line)
                || preg_match_all('/\p{L}/u', $line) < 3) {
                continue;
            }
            $this->warn('vendor.name', 'Vendor name was guessed from the top of the document; check it.');
            return ['name' => mb_substr($line, 0, 120), 'line_index' => $index];
        }
        return null;
    }

    private function vendorLocation(array $lines, ?int $vendorLineIndex, ?string $vendorName): ?string
    {
        if ($vendorLineIndex === null || !isset($lines[$vendorLineIndex])) {
            return null;
        }

        $location = [];
        $vendorLine = trim((string) preg_replace(
            '/^(?:from|seller|supplier|vendor|sold\s*by)\s*[:\-]\s*/iu',
            '',
            $this->cleanLocationLine($lines[$vendorLineIndex])
        ));
        if ($vendorName !== null && $vendorName !== '') {
            $vendorLine = trim((string) preg_replace(
                '/^' . preg_quote($vendorName, '/') . '\b[\s,:;\-]*/iu',
                '',
                $vendorLine,
                1
            ));
        }
        if ($this->looksLikeLocation($vendorLine)) {
            $location[] = $vendorLine;
        }

        $nextIndex = $vendorLineIndex + 1;
        if ($location === []) {
            $lastSearchIndex = min(count($lines) - 1, $vendorLineIndex + 3);
            for ($index = $nextIndex; $index <= $lastSearchIndex; $index++) {
                $candidate = $this->cleanLocationLine($lines[$index]);
                if ($candidate === '' || $this->isLocationSectionBoundary($candidate)) {
                    break;
                }
                if ($this->looksLikeLocation($candidate)) {
                    $location[] = $candidate;
                    $nextIndex = $index + 1;
                    break;
                }
            }
        }

        if ($location === []) {
            return null;
        }

        for ($index = $nextIndex; $index < count($lines) && count($location) < 3; $index++) {
            $candidate = $this->cleanLocationLine($lines[$index]);
            if ($candidate === '' || $this->isLocationSectionBoundary($candidate)) {
                break;
            }
            $location[] = $candidate;
        }

        $value = mb_substr(implode(', ', $location), 0, 1000);
        $this->warn('vendor.location', 'Vendor location was read from the lines near the vendor name; check it.');
        return $value;
    }

    private function cleanLocationLine(string $line): string
    {
        $line = trim((string) preg_replace('/^(?:address|location|registered\s*office|regd\.?\s*office)\s*[:\-]\s*/iu', '', $line));
        $line = (string) preg_replace(
            '/\s+\b(?:gstin|gst\s*(?:no|number)|vat(?:\s*(?:no|id|number))?|tax\s*id|pan|phone|telephone|tel|mobile|email|fax)\b\s*[:#]?\s*.*$/iu',
            '',
            $line
        );
        return trim($line);
    }

    private function looksLikeLocation(string $value): bool
    {
        return preg_match('/(?<!\d)[1-9]\d{5}(?!\d)/u', $value) === 1
            || preg_match('/\d|\b(?:address|location|po\s*box|street|st\.?|road|rd\.?|avenue|ave\.?|lane|ln\.?|drive|dr\.?|boulevard|blvd\.?|highway|hwy\.?|suite|ste\.?|unit|floor|flr\.?|building|bldg\.?|block|plot|sector|estate|district|postal|zip|pincode)\b/iu', $value) === 1;
    }

    private function isLocationSectionBoundary(string $line): bool
    {
        return preg_match('/\b(?:bill\s*to|ship(?:ped)?\s*to|sold\s*to|customer|buyer|consignee|invoice|inv\b|receipt|date|due|gstin|tax\s*id|vat|phone|telephone|tel|mobile|email|fax|subtotal|total|description|quantity|qty|unit\s*price)\b/iu', $line) === 1;
    }

    private function taxId(array $lines): ?string
    {
        $text = implode("\n", $lines);
        // Indian GSTIN, e.g. 27AAPFU0939F1ZV.
        if (preg_match('/\b(\d{2}[A-Z]{5}\d{4}[A-Z][1-9A-Z]Z[0-9A-Z])\b/u', $text, $match)) {
            return $match[1];
        }
        $label = '(?:gstin|gst\s*(?:no|number|reg(?:istration)?(?:\s*no)?)|vat\s*(?:no|number|id|reg(?:istration)?(?:\s*no)?)|tax\s*(?:id|no|number|reg(?:istration)?(?:\s*no)?)|tin|ein|abn|pan)';
        if (preg_match('/\b' . $label . '\.?\s*[:#.\-]?\s*([A-Z0-9][A-Z0-9\-\/]{3,24})/iu', $text, $match) && preg_match('/\d/', $match[1])) {
            return strtoupper($match[1]);
        }
        return null;
    }

    private function invoiceNumber(array $lines): ?string
    {
        // "No" tolerates common OCR misreads (N0, Wo, Nº).
        $label = '\b(?:invoice|inv|bill|receipt)\s*(?:no\.?|n0\.?|wo\.?|nº|n°|number|num\.?|#|id)';
        $value = '([A-Z0-9][A-Z0-9\-\/_.]{0,40})';
        $patterns = ['/' . $label . '\s*[:#\-.]?\s*' . $value . '/iu', '/\binvoice\s*[:#]\s*' . $value . '/iu'];
        foreach ($patterns as $pattern) {
            foreach ($lines as $line) {
                if (preg_match($pattern, $line, $match)) {
                    $found = rtrim($match[1], '.-/_');
                    if (preg_match('/\d/', $found)) {
                        return $found;
                    }
                }
            }
        }
        // Label alone on its line, value on the next ("Invoice Number" / "BSE-5510").
        foreach ($lines as $index => $line) {
            if (isset($lines[$index + 1]) && preg_match('/' . $label . '\s*[:#\-.]?\s*$/iu', $line)
                && preg_match('/^' . $value . '$/iu', $lines[$index + 1], $match) && preg_match('/\d/', $match[1])) {
                return rtrim($match[1], '.-/_');
            }
        }
        // Payment receipts have no invoice number, only a transaction reference.
        $reference = '/\b(?:transaction\s*(?:reference|ref\.?|id|no\.?)|txn\s*(?:id|ref\.?|no\.?)|reference\s*(?:no\.?|number)|ref\.?\s*no\.?)\s*[:#\-.]?\s*' . $value . '/iu';
        foreach ($lines as $line) {
            if (preg_match($reference, $line, $match) && preg_match('/\d/', $match[1])) {
                $this->warn('invoice_number', 'No invoice number; the transaction reference was used. Check it.');
                return rtrim($match[1], '.-/_');
            }
        }
        return null;
    }

    // ---- Dates -----------------------------------------------------------------------------

    private function invoiceDate(array $lines): ?string
    {
        $labels = ['invoice date', 'date of invoice', 'inv date', 'bill date', 'date of issue', 'issue date', 'issued on',
            'payment date', 'receipt date', 'dated', 'date'];
        $date = $this->labelledDate($lines, $labels, 'invoice_date');
        if ($date !== null) {
            return $date;
        }
        foreach ($lines as $line) {
            if (!preg_match('/\bdue\b/iu', $line) && ($date = $this->firstDate($line, 'invoice_date')) !== null) {
                $this->warn('invoice_date', 'No labelled invoice date; used the first date in the document.');
                return $date;
            }
        }
        return null;
    }

    /** Finds the first date after one of the labels, on the same line or the next one. */
    private function labelledDate(array $lines, array $labels, string $field): ?string
    {
        foreach ($labels as $label) {
            // The plain label "date" must not match inside "due date" or "update".
            $pattern = '/(?<![\p{L}])' . ($label === 'date' ? '(?<!due\s)(?<!due)' : '') . self::labelPattern($label) . '(?![\p{L}])/iu';
            foreach ($lines as $index => $line) {
                if (!preg_match($pattern, $line, $match, PREG_OFFSET_CAPTURE)) {
                    continue;
                }
                $after = substr($line, $match[0][1] + strlen($match[0][0]));
                $date = $this->firstDate(mb_substr($after, 0, 60), $field) ?? (isset($lines[$index + 1]) && trim($after, " :\t-") === '' ? $this->firstDate($lines[$index + 1], $field) : null);
                if ($date !== null) {
                    return $date;
                }
            }
        }
        return null;
    }

    /** Returns the first real date in the text as YYYY-MM-DD. */
    private function firstDate(string $text, string $field): ?string
    {
        $month = '(jan|feb|mar|apr|may|jun|jul|aug|sep|sept|oct|nov|dec)[a-z]*\.?';
        $candidates = [];
        if (preg_match('/\b(\d{4})[-\/.](\d{1,2})[-\/.](\d{1,2})\b/u', $text, $m, PREG_OFFSET_CAPTURE)) {
            $candidates[] = [$m[0][1], (int) $m[1][0], (int) $m[2][0], (int) $m[3][0], false];
        }
        // A 2-digit year only with / or -: "1.20.00" is an amount (OCR often drops spaces between numbers), not 20 Jan 2000.
        if (preg_match('/\b(\d{1,2})([-\/.])(\d{1,2})\2(\d{4}|\d{2}(?![.,]?\d))\b/u', $text, $m, PREG_OFFSET_CAPTURE)
            && !($m[2][0] === '.' && strlen($m[4][0]) === 2)) {
            $m = [$m[0], $m[1], $m[3], $m[4]];
            [$first, $second, $year] = [(int) $m[1][0], (int) $m[2][0], (int) $m[3][0]];
            $year += $year < 100 ? 2000 : 0;
            $ambiguous = $first <= 12 && $second <= 12 && $first !== $second;
            $dayFirst = $first > 12 || ($second <= 12 && $this->dateOrder === 'DMY');
            $candidates[] = [$m[0][1], $year, $dayFirst ? $second : $first, $dayFirst ? $first : $second, $ambiguous];
        }
        if (preg_match('/\b(\d{1,2})(?:st|nd|rd|th)?[\s\-\/.,]*' . $month . '[\s\-\/.,]*(\d{4}|\d{2})\b/iu', $text, $m, PREG_OFFSET_CAPTURE)) {
            $year = (int) $m[3][0];
            $candidates[] = [$m[0][1], $year + ($year < 100 ? 2000 : 0), self::MONTHS[substr(strtolower($m[2][0]), 0, 3)], (int) $m[1][0], false];
        }
        if (preg_match('/\b' . $month . '\s+(\d{1,2})(?:st|nd|rd|th)?,?\s+(\d{4})\b/iu', $text, $m, PREG_OFFSET_CAPTURE)) {
            $candidates[] = [$m[0][1], (int) $m[3][0], self::MONTHS[substr(strtolower($m[1][0]), 0, 3)], (int) $m[2][0], false];
        }
        usort($candidates, static fn (array $a, array $b) => $a[0] <=> $b[0]);
        foreach ($candidates as [, $year, $monthNumber, $day, $ambiguous]) {
            if ($year >= 2000 && $year <= 2100 && checkdate($monthNumber, $day, $year)) {
                if ($ambiguous) {
                    $this->warn($field, 'Date could be day/month or month/day; read as ' . ($this->dateOrder === 'DMY' ? 'day/month' : 'month/day') . '. Check it.');
                }
                return sprintf('%04d-%02d-%02d', $year, $monthNumber, $day);
            }
        }
        return null;
    }

    // ---- Currency ----------------------------------------------------------------------------

    private function currency(string $text): ?string
    {
        $counts = [];
        foreach (self::CURRENCY_CODES as $code) {
            $count = preg_match_all('/(?<![A-Z])' . $code . '(?![A-Z])/u', $text);
            if ($count > 0) {
                $counts[$code] = $count;
            }
        }
        if ($counts !== []) {
            arsort($counts);
            return array_key_first($counts);
        }
        if (preg_match('/₹|\bRs\.?\s*\d|\brupees?\b/iu', $text)) {
            return 'INR';
        }
        if (str_contains($text, '€')) {
            return 'EUR';
        }
        if (str_contains($text, '£')) {
            return 'GBP';
        }
        if (preg_match('/\bGSTIN\b|\b\d{2}[A-Z]{5}\d{4}[A-Z][1-9A-Z]Z[0-9A-Z]\b/u', $text)) {
            $this->warn('currency', 'No currency is printed; assumed INR because the document has a GSTIN.');
            return 'INR';
        }
        if (str_contains($text, '$')) {
            $this->warn('currency', 'Currency assumed USD from the $ sign; other dollars (AUD, CAD, SGD) also use it.');
            return 'USD';
        }
        return null;
    }

    // ---- Amounts -----------------------------------------------------------------------------

    /**
     * Finds the amount right after a label, on the same line, or at the start of the next line when the label stands
     * alone (column layouts put values under labels). Scans from the bottom because totals come last.
     */
    private function labelledAmount(array $lines, string $labelRegex, ?string $excludeRegex = null): ?string
    {
        $pattern = '/' . $labelRegex . self::GAP . self::AMOUNT . '/iu';
        $alone = '/' . $labelRegex . self::GAP . '$/iu';
        $startsWithAmount = '/^(?:[₹$€£]|rs\.?|inr|usd|eur|gbp)?\s*' . self::AMOUNT . '/iu';
        for ($index = count($lines) - 1; $index >= 0; $index--) {
            $line = $lines[$index];
            if ($excludeRegex !== null) {
                $line = (string) preg_replace('/' . $excludeRegex . '/iu', ' ', $line);
            }
            if (preg_match_all($pattern, $line, $matches)) {
                $amount = self::normalizeAmount(end($matches[1]));
                if ($amount !== null) {
                    return $amount;
                }
            }
            if (isset($lines[$index + 1]) && preg_match($alone, $line) && preg_match($startsWithAmount, $lines[$index + 1], $match)) {
                $amount = self::normalizeAmount($match[1]);
                if ($amount !== null) {
                    return $amount;
                }
            }
        }
        return null;
    }

    /** @return array{subtotal: ?string, tax: ?string, total: ?string} */
    private function totals(array $lines, string $text, array $items): array
    {
        $word = static fn (string $label) => '(?<![\p{L}])' . self::labelPattern($label) . '(?![\p{L}])';
        $any = static fn (array $labels) => '(?:' . implode('|', array_map($word, $labels)) . ')';

        $total = null;
        foreach ([['grand total'], ['total amount due', 'amount due', 'balance due', 'total due', 'net payable', 'amount payable', 'total payable'],
                  ['invoice total', 'total amount', 'total value'], ['total'], ['amount paid', 'paid amount']] as $group) {
            // "total" alone must not be "subtotal", "total tax" or "total qty".
            $labels = $any($group) . ($group === ['total'] ? '(?!\s*(?:tax|gst|vat|qty|quantity|items?|discount)\b)' : '');
            $labels = $group === ['total'] ? '(?<!sub)(?<!sub\s)(?<!sub-)' . $labels : $labels;
            if (($total = $this->labelledAmount($lines, $labels)) !== null) {
                break;
            }
        }

        $subtotal = $this->labelledAmount($lines, $any(['sub total', 'subtotal', 'sub-total', 'taxable value', 'taxable amount',
            'total before tax', 'amount before tax', 'net amount', 'net total']));

        // GST invoices list CGST + SGST (or IGST) separately: add them up unless a tax total is printed.
        $tax = $this->labelledAmount($lines, $any(['total tax', 'total gst', 'tax amount', 'total vat']));
        if ($tax === null) {
            $components = 0;
            $found = false;
            foreach (['cgst', 'sgst', 'utgst', 'igst', 'cess'] as $component) {
                $amount = $this->labelledAmount($lines, $word($component));
                if ($amount !== null) {
                    $components += self::toCents($amount);
                    $found = true;
                }
            }
            if ($found) {
                $tax = self::fromCents($components);
            } else {
                // "Tax ID", "GSTIN", "VAT No" are identifiers, not amounts.
                $tax = $this->labelledAmount($lines, $any(['sales tax', 'gst', 'vat', 'tax']), '\b(?:gstin|(?:tax|vat|gst)\s*(?:id|no|number|reg\w*))\b[^\n]*');
            }
        }

        $cents = static fn (?string $value) => $value === null ? null : self::toCents($value);
        [$s, $t, $g] = [$cents($subtotal), $cents($tax), $cents($total)];
        if ($s === null && $items !== []) {
            $s = array_sum(array_map(static fn (array $item) => self::toCents($item['amount']), $items));
            $this->warn('subtotal', 'Subtotal was calculated from the line items.');
        }
        if ($g !== null && $s !== null && $t === null && $g >= $s) {
            $t = $g - $s;
            $this->warn('tax', 'Tax was calculated as total minus subtotal.');
        } elseif ($g !== null && $t !== null && $s === null && $g >= $t) {
            $s = $g - $t;
            $this->warn('subtotal', 'Subtotal was calculated as total minus tax.');
        } elseif ($g === null && $s !== null && $t !== null) {
            $g = $s + $t;
            $this->warn('total', 'Total was calculated as subtotal plus tax.');
        } elseif ($g !== null && $s === null && $t === null && preg_match('/inclusive\s+of\s+(?:all\s+|applicable\s+)?tax/iu', $text)) {
            [$s, $t] = [$g, 0];
            $this->warn('tax', 'The document says tax is included in the amount; tax was set to 0.00. Enter it if you know it.');
        }

        return [
            'subtotal' => $s === null ? null : self::fromCents($s),
            'tax' => $t === null ? null : self::fromCents($t),
            'total' => $g === null ? null : self::fromCents($g),
        ];
    }

    // ---- Line items --------------------------------------------------------------------------

    /**
     * Accepts "description … quantity unit-price amount" lines only when quantity × unit price equals the amount,
     * which keeps addresses, phone numbers and totals out.
     *
     * @return list<array{description: string, quantity: string, unit_price: string, amount: string}>
     */
    private function lineItems(array $lines): array
    {
        $money = '(?:[₹$€£]|rs\.?)?\s*' . self::AMOUNT;
        $pattern = '/^(.*?\p{L}.*?)\s+(\d+(?:[.,]\d+)?)\s*(?:x|nos?\.?|pcs|units?|ea|qty)?\s+' . $money . '\s+' . $money . '\s*(?:[A-Z]{3})?$/iu';
        $items = [];
        foreach ($lines as $line) {
            if (!preg_match($pattern, $line, $match) || preg_match('/\b(?:sub\s*total|total|tax|gst|vat|balance|amount\s+due)\b/iu', $match[1])) {
                continue;
            }
            $quantity = self::normalizeAmount($match[2]);
            $price = self::normalizeAmount($match[3]);
            $amount = self::normalizeAmount($match[4]);
            if ($quantity === null || $price === null || $amount === null || (float) $quantity <= 0) {
                continue;
            }
            if (abs((float) $quantity * (float) $price - (float) $amount) > 0.011) {
                continue;
            }
            $items[] = ['description' => trim($match[1], " -:\t"), 'quantity' => $quantity, 'unit_price' => $price, 'amount' => self::fromCents(self::toCents($amount))];
        }
        if ($items === []) {
            $this->warn('lines', 'No line items were recognized; add them on the review screen.');
        }
        return $items;
    }
}
