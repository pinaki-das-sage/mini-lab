<?php
declare(strict_types=1);

require_once __DIR__ . '/ap_invoices.php';

function apDashboard($db, array $filters, bool $useDefaultCurrency): array
{
    $currencies = array_column($db->select('SELECT DISTINCT TRIM(CURRENCY_CODE) AS CODE FROM INVOICES ORDER BY CODE'), 'CODE');
    if ($useDefaultCurrency && $currencies !== [] && !in_array('USD', $currencies, true)) {
        $filters['currency'] = $currencies[0];
    }
    [$scope, $binds] = apInvoiceScope($filters);
    $summary = $db->selectOne('SELECT COUNT(*) AS INVOICE_COUNT, COALESCE(SUM(i.TOTAL_AMOUNT), 0) AS TOTAL_VALUE,
        COUNT(DISTINCT i.VENDOR_ID) AS VENDOR_COUNT,
        COUNT(CASE WHEN ' . AP_READY . ' THEN 1 END) AS READY_COUNT,
        COUNT(CASE WHEN ' . AP_EXCEPTIONS . ' THEN 1 END) AS EXCEPTION_COUNT' . $scope, $binds);
    $statuses = $db->select('SELECT i.STATUS, COUNT(*) AS INVOICE_COUNT, SUM(i.TOTAL_AMOUNT) AS TOTAL_VALUE'
        . $scope . ' GROUP BY i.STATUS ORDER BY i.STATUS', $binds);
    $bucket = ['day' => 'DD', 'week' => 'IW', 'month' => 'MM'][$filters['group']];
    $trend = $db->select("SELECT PERIOD_START, STATUS, INVOICE_COUNT FROM (
        SELECT buckets.*, DENSE_RANK() OVER (ORDER BY PERIOD_START DESC) AS PERIOD_RANK FROM (
            SELECT TO_CHAR(TRUNC(i.INVOICE_DATE, '{$bucket}'), 'YYYY-MM-DD') AS PERIOD_START,
                i.STATUS, COUNT(*) AS INVOICE_COUNT" . $scope . "
            GROUP BY TRUNC(i.INVOICE_DATE, '{$bucket}'), i.STATUS
        ) buckets
    ) WHERE PERIOD_RANK <= 121 ORDER BY PERIOD_START, STATUS", $binds);
    $periods = array_values(array_unique(array_column($trend, 'PERIOD_START')));
    $trendLimited = count($periods) > 120;
    if ($trendLimited) {
        $trend = array_values(array_filter($trend, static fn(array $row): bool => $row['PERIOD_START'] !== $periods[0]));
    }
    $vendors = $db->select('SELECT i.VENDOR_ID, v.VENDOR_NAME, COUNT(*) AS INVOICE_COUNT, SUM(i.TOTAL_AMOUNT) AS TOTAL_VALUE'
        . $scope . ' GROUP BY i.VENDOR_ID, v.VENDOR_NAME
        ORDER BY TOTAL_VALUE DESC, v.VENDOR_NAME, i.VENDOR_ID FETCH FIRST 12 ROWS ONLY', $binds);

    $lineFilter = $filters['gl'] === '' ? '' : ' WHERE ' . apGlCondition($filters['gl']);
    $groups = $db->select('WITH matched AS (SELECT i.INVOICE_ID' . $scope . ')
        SELECT li.GL_ACCOUNT_ID, g.ACCOUNT_NUMBER, g.ACCOUNT_NAME,
            COUNT(*) AS LINE_COUNT, SUM(li.LINE_AMOUNT) AS TOTAL_VALUE
        FROM matched m JOIN INVOICE_ITEMS li ON li.INVOICE_ID = m.INVOICE_ID
        LEFT JOIN GL_ACCOUNTS g ON g.GL_ACCOUNT_ID = li.GL_ACCOUNT_ID' . $lineFilter . '
        GROUP BY li.GL_ACCOUNT_ID, g.ACCOUNT_NUMBER, g.ACCOUNT_NAME
        ORDER BY TOTAL_VALUE DESC, g.ACCOUNT_NUMBER NULLS LAST, li.GL_ACCOUNT_ID', $binds);
    $summary['GL_COUNT'] = count(array_filter($groups, static fn(array $row): bool => $row['GL_ACCOUNT_ID'] !== null));
    $summary['LINE_COUNT'] = array_sum(array_column($groups, 'LINE_COUNT'));
    $summary['LINE_VALUE'] = array_sum(array_column($groups, 'TOTAL_VALUE'));

    $pages = max(1, (int) ceil((int) $summary['INVOICE_COUNT'] / 15));
    $page = min((int) $filters['page'], $pages);
    [$sql, $listBinds] = apInvoiceListSql($filters, $page);
    return [
        'currency' => $filters['currency'], 'summary' => $summary, 'statuses' => $statuses,
        'trend' => $trend, 'trendLimited' => $trendLimited, 'vendors' => $vendors, 'accounts' => array_slice($groups, 0, 12),
        'invoices' => $db->select($sql, $listBinds), 'page' => $page, 'pages' => $pages,
        'options' => [
            'currencies' => $currencies,
            'vendors' => $db->select('SELECT VENDOR_ID, VENDOR_NAME, VENDOR_CODE FROM VENDORS ORDER BY VENDOR_NAME, VENDOR_ID'),
            'accounts' => $db->select('SELECT GL_ACCOUNT_ID, ACCOUNT_NUMBER, ACCOUNT_NAME FROM GL_ACCOUNTS ORDER BY ACCOUNT_NUMBER'),
        ],
    ];
}

function apCsvCell(string $value): string
{
    // Invoice text can be supplied by another system. Keep spreadsheet formulas inert.
    return preg_match('/^(?:\s*[=+@-]|[\t\r\n])/u', $value) ? "'" . $value : $value;
}

function apWriteCsv($stream, array $rows): void
{
    fputcsv($stream, ['Invoice ID', 'Invoice number', 'Vendor', 'Invoice date', 'Due date', 'Status', 'Currency', 'Invoice value'], ',', '"', '');
    foreach ($rows as $row) {
        $fields = ['INVOICE_ID', 'INVOICE_NUMBER', 'VENDOR_NAME', 'INVOICE_DATE', 'DUE_DATE', 'STATUS', 'CURRENCY_CODE', 'TOTAL_AMOUNT'];
        fputcsv($stream, array_map(static fn(string $key): string => apCsvCell((string) $row[$key]), $fields), ',', '"', '');
    }
}
