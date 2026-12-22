<?php
declare(strict_types=1);

require_once __DIR__ . '/MasterDataService.php';

final class IntacctVendorConverter
{
    /** Convert an OCI row or the Vendor record returned by MasterDataService. */
    public static function convertOracleVendorToIntacct(array $vendor): array
    {
        $fields = array_change_key_case($vendor, CASE_UPPER);
        $code = $fields['VENDOR_CODE'] ?? $fields['CODE'] ?? null;
        $name = $fields['VENDOR_NAME'] ?? $fields['NAME'] ?? null;
        $term = $fields['PAYMENT_TERM_CODE'] ?? null;
        $currency = $fields['CURRENCY_CODE'] ?? null;

        foreach ([
            'VENDOR_CODE' => [$code, 30],
            'VENDOR_NAME' => [$name, 200],
            'PAYMENT_TERM_CODE' => [$term, 20],
        ] as $field => [$value, $limit]) {
            if (!is_string($value) || trim($value) === ''
                || preg_match('/\A[\s\S]{1,' . $limit . '}\z/u', $value) !== 1) {
                throw new MasterDataValidationException(
                    $field . ' must be a nonblank UTF-8 string of at most ' . $limit . ' characters.'
                );
            }
        }
        if (!is_string($currency) || preg_match('/\A[A-Za-z]{3}\z/', $currency) !== 1) {
            throw new MasterDataValidationException('CURRENCY_CODE must contain exactly three letters.');
        }

        $payload = [
            'id' => $code,
            'name' => $name,
            'currency' => $currency,
            'term' => (object) ['id' => $term],
        ];
        $contact = [];
        foreach (['EMAIL_ADDRESS' => 'email1', 'PHONE_NUMBER' => 'phone1'] as $field => $property) {
            $value = $fields[$field] ?? null;
            if ($value === null) { continue; }
            if (!is_string($value)) {
                throw new MasterDataValidationException($field . ' must be a string or null.');
            }
            if (trim($value) !== '') {
                $contact[$property] = $value;
            }
        }
        if ($contact !== []) {
            $payload['contacts'] = (object) ['default' => (object) $contact];
        }
        return $payload;
    }
}
