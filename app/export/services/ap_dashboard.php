<?php
declare(strict_types=1);

require_once __DIR__ . '/ap_invoices.php';

function apDashboard($db, array $filters, bool $useDefaultCurrency): array
{
    $currencies = array_column($db->select('SELECT DISTINCT TRIM(CURRENCY_CODE) AS CODE FROM INVOICES ORDER BY CODE'), 'CODE');
    if ($useDefaultCurrency && $currencies !== [] && !in_array('USD', $currencies, true)) {
        $filters['currency'] = $currencies[0];
    }
    $approvalTime = apApprovalLogColumns($db)['time'];
    [$scope, $binds] = apInvoiceScope($filters, $approvalTime);
    $value = $filters['currency'] === 'all' ? 'NULL' : 'SUM(i.TOTAL_AMOUNT)';
    $summary = $db->selectOne('SELECT COUNT(*) AS INVOICE_COUNT, '
        . ($value === 'NULL' ? 'NULL' : "COALESCE({$value}, 0)") . ' AS TOTAL_VALUE,
        COUNT(DISTINCT i.VENDOR_ID) AS VENDOR_COUNT,
        COUNT(CASE WHEN ' . AP_READY . ' THEN 1 END) AS READY_COUNT,
        COUNT(CASE WHEN ' . apQueueCondition('exceptions', $approvalTime) . ' THEN 1 END) AS EXCEPTION_COUNT,
        COUNT(CASE WHEN ' . AP_VENDOR_SETUP . ' THEN 1 END) AS VENDOR_SETUP_COUNT,
        COUNT(CASE WHEN ' . AP_REVIEW . ' THEN 1 END) AS REVIEW_COUNT,
        COUNT(CASE WHEN ' . apQueueCondition('aging', $approvalTime) . ' THEN 1 END) AS AGING_COUNT,
        COUNT(CASE WHEN ' . AP_RETRY . ' THEN 1 END) AS RETRY_COUNT' . $scope, $binds);
    $statuses = $db->select('SELECT i.STATUS, COUNT(*) AS INVOICE_COUNT, ' . $value . ' AS TOTAL_VALUE'
        . $scope . ' GROUP BY i.STATUS ORDER BY i.STATUS', $binds);
    $loadWorkflow = static function (string $workflowScope, array $workflowBinds) use ($db, $value): array {
        return $db->select("SELECT WORKFLOW, COUNT(*) AS INVOICE_COUNT, "
        . ($value === 'NULL' ? 'NULL' : 'SUM(TOTAL_AMOUNT)') . " AS TOTAL_VALUE FROM (
            SELECT CASE WHEN " . AP_READY . " THEN 'READY' WHEN " . AP_VENDOR_SETUP . " THEN 'VENDOR_SETUP'
                ELSE i.STATUS END AS WORKFLOW, i.TOTAL_AMOUNT" . $workflowScope . '
        ) GROUP BY WORKFLOW ORDER BY INVOICE_COUNT DESC, WORKFLOW', $workflowBinds);
    };
    $workflow = $loadWorkflow($scope, $binds);
    $workflowOptions = $workflow;
    if ($filters['status'] !== '' || $filters['flag'] !== '' || $filters['stage'] !== '') {
        // Status selection replaces these workflow filters. Keep the other report filters.
        $optionFilters = array_replace($filters, ['status' => '', 'flag' => '', 'stage' => '']);
        [$optionScope, $optionBinds] = apInvoiceScope($optionFilters, $approvalTime);
        $workflowOptions = $loadWorkflow($optionScope, $optionBinds);
    }
    $currencyMix = $db->select('SELECT TRIM(i.CURRENCY_CODE) AS CODE, COUNT(*) AS INVOICE_COUNT,
        SUM(i.TOTAL_AMOUNT) AS TOTAL_VALUE' . $scope . ' GROUP BY i.CURRENCY_CODE ORDER BY INVOICE_COUNT DESC, CODE', $binds);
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
    $vendorOrder = match ($filters['vendor_order']) {
        'value' => 'TOTAL_VALUE DESC NULLS LAST, INVOICE_COUNT DESC, v.VENDOR_NAME, i.VENDOR_ID',
        'name' => 'v.VENDOR_NAME, i.VENDOR_ID',
        default => 'INVOICE_COUNT DESC, v.VENDOR_NAME, i.VENDOR_ID',
    };
    $vendors = $db->select('SELECT i.VENDOR_ID, v.VENDOR_NAME, COUNT(*) AS INVOICE_COUNT, ' . $value . ' AS TOTAL_VALUE'
        . $scope . ' GROUP BY i.VENDOR_ID, v.VENDOR_NAME
        ORDER BY ' . $vendorOrder . ' FETCH FIRST 12 ROWS ONLY', $binds);

    $lineFilter = $filters['gl'] === '' ? '' : ' WHERE ' . apGlCondition($filters['gl']);
    $lineValue = $filters['currency'] === 'all' ? 'NULL' : 'SUM(li.LINE_AMOUNT)';
    $groups = $db->select('WITH matched AS (SELECT i.INVOICE_ID' . $scope . ')
        SELECT li.GL_ACCOUNT_ID, g.ACCOUNT_NUMBER, g.ACCOUNT_NAME,
            COUNT(*) AS LINE_COUNT, ' . $lineValue . ' AS TOTAL_VALUE
        FROM matched m JOIN INVOICE_ITEMS li ON li.INVOICE_ID = m.INVOICE_ID
        LEFT JOIN GL_ACCOUNTS g ON g.GL_ACCOUNT_ID = li.GL_ACCOUNT_ID' . $lineFilter . '
        GROUP BY li.GL_ACCOUNT_ID, g.ACCOUNT_NUMBER, g.ACCOUNT_NAME
        ORDER BY TOTAL_VALUE DESC, g.ACCOUNT_NUMBER NULLS LAST, li.GL_ACCOUNT_ID', $binds);
    $summary['GL_COUNT'] = count(array_filter($groups, static fn(array $row): bool => $row['GL_ACCOUNT_ID'] !== null));
    $summary['LINE_COUNT'] = array_sum(array_column($groups, 'LINE_COUNT'));
    $summary['LINE_VALUE'] = $lineValue === 'NULL' ? null : array_sum(array_column($groups, 'TOTAL_VALUE'));
    $cycle = $db->selectOne("WITH matched AS (SELECT i.INVOICE_ID" . $scope . "),
        decisions AS (
            SELECT al.INVOICE_ID, MAX(al.{$approvalTime}) AS APPROVED_AT
            FROM APPROVAL_LOGS al JOIN matched m ON m.INVOICE_ID = al.INVOICE_ID
            WHERE al.ACTION_TYPE = 'APPROVED' GROUP BY al.INVOICE_ID
        ), cycles AS (
            SELECT d.INVOICE_ID, d.APPROVED_AT, MAX(al.{$approvalTime}) AS SUBMITTED_AT
            FROM decisions d JOIN APPROVAL_LOGS al ON al.INVOICE_ID = d.INVOICE_ID
                AND al.ACTION_TYPE = 'SUBMITTED' AND al.{$approvalTime} <= d.APPROVED_AT
            GROUP BY d.INVOICE_ID, d.APPROVED_AT
        )
        SELECT COUNT(*) AS TIMED_APPROVALS,
            MEDIAN(CAST(APPROVED_AT AS DATE) - CAST(SUBMITTED_AT AS DATE)) AS MEDIAN_APPROVAL_DAYS
        FROM cycles", $binds);

    $pages = max(1, (int) ceil((int) $summary['INVOICE_COUNT'] / 15));
    $page = min((int) $filters['page'], $pages);
    [$sql, $listBinds] = apInvoiceListSql($filters, $page, $approvalTime);
    return [
        'currency' => $filters['currency'], 'summary' => $summary, 'statuses' => $statuses,
        'workflow' => $workflow, 'workflowOptions' => $workflowOptions, 'currencyMix' => $currencyMix, 'cycle' => $cycle,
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

/** Table-only pagination: no chart aggregates, filter option lists or cycle calculations. */
function apInvoicePage($db, array $filters, bool $useDefaultCurrency): array
{
    if ($useDefaultCurrency) {
        $preferred = $db->selectOne("SELECT TRIM(CURRENCY_CODE) AS CODE FROM INVOICES
            ORDER BY CASE WHEN CURRENCY_CODE = 'USD' THEN 0 ELSE 1 END, CURRENCY_CODE FETCH FIRST 1 ROW ONLY");
        $filters['currency'] = $preferred['CODE'] ?? $filters['currency'];
    }
    $approvalTime = in_array($filters['flag'], ['aging', 'exceptions'], true) ? apApprovalLogColumns($db)['time'] : null;
    [$scope, $binds] = apInvoiceScope($filters, $approvalTime);
    $total = (int) $db->selectOne('SELECT COUNT(*) AS INVOICE_COUNT' . $scope, $binds)['INVOICE_COUNT'];
    $pages = max(1, (int) ceil($total / 15));
    $page = min((int) $filters['page'], $pages);
    [$sql, $listBinds] = apInvoiceListSql($filters, $page, $approvalTime);
    return ['invoices' => $db->select($sql, $listBinds), 'total' => $total, 'page' => $page, 'pages' => $pages];
}
