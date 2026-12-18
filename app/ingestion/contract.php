<?php
/**
 * Purpose: Normalizes extractor output into the v1 extraction contract and lists issues for the reviewer.
 *
 * Wrong values never stop extraction: they become null (or stay as read) with an issue, so a person can fix
 * them on the review screen. Only a result with the wrong overall shape is rejected.
 *
 * @author    Team 2 (Ingestion)
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */
declare(strict_types=1);

final class IngestionContract
{
    public const VERSION = '1';
    public const MAX_LINES = 200;

    /** @var list<array{field:string, severity:string, message:string}> */
    private array $issues = [];

    /**
     * @param array<string, mixed> $raw Extractor result.
     * @return array<string, mixed> Normalized contract including `issues`.
     * @throws InvalidArgumentException When the result does not have the contract's shape.
     */
    public static function normalize(array $raw): array
    {
        return (new self())->run($raw);
    }

    private function run(array $raw): array
    {
        $vendor = $raw['vendor'] ?? null;
        if ($vendor !== null && !is_array($vendor)) {
            throw new InvalidArgumentException('Extraction field vendor must be an object or null.');
        }
        $lines = $raw['lines'] ?? [];
        if (!is_array($lines) || !array_is_list($lines)) {
            throw new InvalidArgumentException('Extraction field lines must be a list.');
        }
        if (count($lines) > self::MAX_LINES) {
            throw new InvalidArgumentException('Extraction has more than ' . self::MAX_LINES . ' lines.');
        }
        foreach ($this->extractorIssues($raw['issues'] ?? []) as $issue) {
            $this->issues[] = $issue;
        }

        $result = [
            'contract_version' => self::VERSION,
            'extractor' => $this->text($raw['extractor'] ?? 'unknown', 'extractor', 50) ?? 'unknown',
            'vendor' => [
                'name' => $this->text($vendor['name'] ?? null, 'vendor.name', 200),
                'tax_id' => $this->text($vendor['tax_id'] ?? null, 'vendor.tax_id', 50),
                'location' => $this->text($vendor['location'] ?? null, 'vendor.location', 1000),
            ],
            'invoice_number' => $this->text($raw['invoice_number'] ?? null, 'invoice_number', 100),
            'invoice_date' => $this->date($raw['invoice_date'] ?? null, 'invoice_date'),
            'due_date' => $this->date($raw['due_date'] ?? null, 'due_date'),
            'currency' => $this->currency($raw['currency'] ?? null),
            'subtotal' => $this->decimal($raw['subtotal'] ?? null, 'subtotal', 2, 16),
            'tax' => $this->decimal($raw['tax'] ?? null, 'tax', 2, 16),
            'total' => $this->decimal($raw['total'] ?? null, 'total', 2, 16),
            'lines' => [],
            'confidence' => $this->confidence($raw['confidence'] ?? null),
        ];
        foreach ($lines as $index => $line) {
            if (!is_array($line)) {
                throw new InvalidArgumentException('Each extraction line must be an object.');
            }
            $result['lines'][] = $this->line($line, $index + 1);
        }

        $this->checkRequired($result);
        $this->checkDates($result);
        $this->checkTotals($result);
        $result['issues'] = $this->issues;

        return $result;
    }

    /** True when no issue has severity `error`. */
    public static function isConfirmable(array $contract): bool
    {
        foreach ($contract['issues'] ?? [] as $issue) {
            if (($issue['severity'] ?? '') === 'error') {
                return false;
            }
        }
        return true;
    }

    private function line(array $line, int $number): array
    {
        $field = 'lines[' . $number . ']';
        $result = [
            'line_number' => $number,
            'description' => $this->text($line['description'] ?? null, $field . '.description', 1000),
            'quantity' => $this->decimal($line['quantity'] ?? null, $field . '.quantity', 4, 14),
            'unit_price' => $this->decimal($line['unit_price'] ?? null, $field . '.unit_price', 4, 14),
            'amount' => $this->decimal($line['amount'] ?? null, $field . '.amount', 2, 16),
        ];
        if ($result['description'] === null) {
            $this->issue($field . '.description', 'error', 'Line description is required.');
        }
        if ($result['quantity'] !== null && self::units($result['quantity'], 4) === 0) {
            $this->issue($field . '.quantity', 'error', 'Quantity must be greater than zero.');
        }
        if ($result['amount'] === null) {
            $this->issue($field . '.amount', 'error', 'Line amount is required.');
        }
        if ($result['quantity'] !== null && $result['unit_price'] !== null && $result['amount'] !== null) {
            $quantity = self::units($result['quantity'], 4);
            $price = self::units($result['unit_price'], 4);
            // Skip the check for huge values instead of risking integer overflow.
            if ($quantity < 1_000_000_000 && $price < 1_000_000_000) {
                $expectedCents = intdiv($quantity * $price + 500_000, 1_000_000);
                if ($expectedCents !== self::units($result['amount'], 2)) {
                    $this->issue($field . '.amount', 'warning', 'Amount does not equal quantity × unit price.');
                }
            }
        }
        return $result;
    }

    private function checkRequired(array $result): void
    {
        $required = [
            'vendor.name' => $result['vendor']['name'],
            'invoice_number' => $result['invoice_number'],
            'invoice_date' => $result['invoice_date'],
            'currency' => $result['currency'],
            'subtotal' => $result['subtotal'],
            'tax' => $result['tax'],
            'total' => $result['total'],
        ];
        foreach ($required as $field => $value) {
            if ($value === null && !$this->hasIssue($field)) {
                $this->issue($field, 'error', 'Required before the invoice can be confirmed.');
            }
        }
        if ($result['lines'] === []) {
            $this->issue('lines', 'error', 'At least one line item is required.');
        }
    }

    private function checkDates(array $result): void
    {
        if ($result['invoice_date'] !== null && $result['due_date'] !== null && $result['due_date'] < $result['invoice_date']) {
            $this->issue('due_date', 'error', 'Due date is before the invoice date.');
        }
    }

    private function checkTotals(array $result): void
    {
        if ($result['subtotal'] !== null && $result['tax'] !== null && $result['total'] !== null
            && self::units($result['subtotal'], 2) + self::units($result['tax'], 2) !== self::units($result['total'], 2)) {
            $this->issue('total', 'error', 'Total must equal subtotal plus tax.');
        }
        if ($result['subtotal'] !== null && $result['lines'] !== []) {
            $sum = 0;
            foreach ($result['lines'] as $line) {
                if ($line['amount'] === null) {
                    return;
                }
                $sum += self::units($line['amount'], 2);
            }
            if ($sum !== self::units($result['subtotal'], 2)) {
                $this->issue('subtotal', 'warning', 'Line amounts do not add up to the subtotal.');
            }
        }
    }

    private function text($value, string $field, int $maxLength): ?string
    {
        if ($value === null) {
            return null;
        }
        if (is_int($value) || is_float($value)) {
            $value = (string) $value;
        }
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8')) {
            $this->issue($field, 'error', 'Value is not readable text.');
            return null;
        }
        $value = trim((string) preg_replace('/[\p{Cc}\s]+/u', ' ', $value));
        if ($value === '') {
            return null;
        }
        if (mb_strlen($value) > $maxLength) {
            $this->issue($field, 'warning', 'Value was longer than ' . $maxLength . ' characters and was shortened.');
            $value = mb_substr($value, 0, $maxLength);
        }
        return $value;
    }

    private function date($value, string $field): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value)) {
            $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
            if ($date !== false && $date->format('Y-m-d') === $value) {
                return $value;
            }
        }
        $this->issue($field, 'error', 'Date must be a real date in YYYY-MM-DD format.');
        return null;
    }

    private function currency($value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_string($value) && preg_match('/^[A-Za-z]{3}$/D', trim($value))) {
            return strtoupper(trim($value));
        }
        $this->issue('currency', 'error', 'Currency must be a three-letter code such as USD or INR.');
        return null;
    }

    /** Returns a fixed-point string with exactly $places decimals, or null with an issue. */
    private function decimal($value, string $field, int $places, int $maxIntegerDigits): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_int($value)) {
            $value = (string) $value;
        } elseif (is_float($value)) {
            $value = rtrim(rtrim(sprintf('%.6F', $value), '0'), '.');
        }
        if (!is_string($value) || !preg_match('/^(\d+)(?:\.(\d+))?$/D', trim($value), $match)) {
            $this->issue($field, 'error', 'Must be a non-negative number without currency symbols or separators.');
            return null;
        }
        $integer = ltrim($match[1], '0');
        $fraction = rtrim($match[2] ?? '', '0');
        if (strlen($integer) > $maxIntegerDigits) {
            $this->issue($field, 'error', 'Number is too large.');
            return null;
        }
        if (strlen($fraction) > $places) {
            $this->issue($field, 'error', 'Use at most ' . $places . ' decimal places.');
            return null;
        }
        return ($integer === '' ? '0' : $integer) . '.' . str_pad($fraction, $places, '0');
    }

    private function confidence($value): ?float
    {
        if ($value === null) {
            return null;
        }
        if ((is_int($value) || is_float($value)) && $value >= 0 && $value <= 100) {
            return round((float) $value, 2);
        }
        $this->issue('confidence', 'warning', 'Confidence must be a number from 0 to 100; it was ignored.');
        return null;
    }

    /** @return list<array{field:string, severity:string, message:string}> */
    private function extractorIssues($issues): array
    {
        if (!is_array($issues) || !array_is_list($issues)) {
            throw new InvalidArgumentException('Extraction field issues must be a list.');
        }
        $clean = [];
        foreach ($issues as $issue) {
            if (!is_array($issue) || !is_string($issue['field'] ?? null) || !is_string($issue['message'] ?? null)
                || !in_array($issue['severity'] ?? null, ['error', 'warning'], true)) {
                throw new InvalidArgumentException('Each extraction issue needs field, severity (error or warning) and message.');
            }
            $clean[] = ['field' => mb_substr($issue['field'], 0, 100), 'severity' => $issue['severity'], 'message' => mb_substr($issue['message'], 0, 300)];
        }
        return $clean;
    }

    private function issue(string $field, string $severity, string $message): void
    {
        $this->issues[] = ['field' => $field, 'severity' => $severity, 'message' => $message];
    }

    private function hasIssue(string $field): bool
    {
        foreach ($this->issues as $issue) {
            if ($issue['field'] === $field) {
                return true;
            }
        }
        return false;
    }

    /** Converts a normalized decimal string to an integer count of its smallest unit. */
    private static function units(string $decimal, int $places): int
    {
        [$integer, $fraction] = explode('.', $decimal) + [1 => ''];
        return (int) ($integer . str_pad($fraction, $places, '0'));
    }
}
