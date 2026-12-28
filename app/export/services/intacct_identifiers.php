<?php
declare(strict_types=1);

/** Resolve Oracle mapping keys using the existing Master Data service. */
function apResolveIntacctIdentifiers(array $invoice, array $lines, $master): array
{
    $vendor = null;
    $key = trim((string) ($invoice['INTACCT_VENDOR_ID'] ?? ''));
    if ($key !== '' && !preg_match('/\AINTACCT-VENDOR-[0-9]+\z/i', $key)) {
        try {
            $record = $master->getVendor($key);
            if ((string) $record['id'] === $key && trim((string) $record['code']) !== '') {
                $vendor = trim((string) $record['code']);
            }
        } catch (IntacctException $error) {
            if ($error->httpStatus !== 404) { throw $error; }
        }
    }
    $accounts = $master->listGLAccounts(null, null);
    $resolved = [];
    foreach ($lines as $line) {
        $accountKey = trim((string) ($line['INTACCT_GL_ACCOUNT_ID'] ?? ''));
        $number = trim((string) ($line['ACCOUNT_NUMBER'] ?? ''));
        $matches = array_values(array_filter($accounts, static fn(array $account): bool =>
            $accountKey !== '' && (string) $account['id'] === $accountKey));
        if ($matches === [] && $number !== '') {
            $matches = array_values(array_filter($accounts, static fn(array $account): bool =>
                (string) $account['number'] === $number));
        }
        $resolved[] = count($matches) === 1 && trim((string) $matches[0]['number']) !== ''
            ? trim((string) $matches[0]['number']) : null;
    }
    return ['vendor' => $vendor, 'lines' => $resolved];
}
