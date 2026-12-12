<?php
declare(strict_types=1);

require_once __DIR__ . '/vendor_spend.php';

const AP_APPROVAL_STATES = ['PENDING_APPROVAL', 'APPROVED', 'REJECTED'];
const AP_SORTS = [
    'date' => 'INVOICE_DATE', 'number' => 'INVOICE_NUMBER', 'vendor' => 'VENDOR_NAME',
    'status' => 'STATUS', 'amount' => 'TOTAL_AMOUNT', 'due' => 'DUE_DATE',
];
const AP_APPROVED_UNSENT = "i.STATUS = 'APPROVED' AND i.INTACCT_BILL_ID IS NULL AND i.EXPORTED_AT IS NULL";
const AP_READY = AP_APPROVED_UNSENT . ' AND v.INTACCT_VENDOR_ID IS NOT NULL';
const AP_VENDOR_SETUP = AP_APPROVED_UNSENT . ' AND v.INTACCT_VENDOR_ID IS NULL';
const AP_REVIEW = "(i.STATUS IN ('PENDING_REVIEW', 'REJECTED') OR
    NOT EXISTS (SELECT 1 FROM INVOICE_ITEMS missing WHERE missing.INVOICE_ID = i.INVOICE_ID) OR
    EXISTS (SELECT 1 FROM INVOICE_ITEMS unassigned WHERE unassigned.INVOICE_ID = i.INVOICE_ID AND unassigned.GL_ACCOUNT_ID IS NULL))";
const AP_AGING = "i.STATUS = 'PENDING_APPROVAL' AND (
    SELECT MAX(al.ACTED_AT) FROM APPROVAL_LOGS al WHERE al.INVOICE_ID = i.INVOICE_ID AND al.ACTION_TYPE = 'SUBMITTED'
) < SYSTIMESTAMP - INTERVAL '2' DAY";
const AP_RETRY = "i.STATUS = 'EXPORT_FAILED'";
const AP_QUEUES = [
    'ready' => AP_READY, 'exceptions' => '(' . AP_VENDOR_SETUP . ' OR ' . AP_REVIEW . ' OR ' . AP_AGING . ' OR ' . AP_RETRY . ')',
    'vendor_setup' => AP_VENDOR_SETUP, 'review' => AP_REVIEW, 'aging' => AP_AGING, 'retry' => AP_RETRY,
];
const AP_EXCEPTIONS = AP_QUEUES['exceptions'];
const AP_INVOICE_COLUMNS = "i.INVOICE_ID, i.INVOICE_NUMBER, v.VENDOR_NAME, i.STATUS, i.TOTAL_AMOUNT,
    TRIM(i.CURRENCY_CODE) AS CURRENCY_CODE, TO_CHAR(i.INVOICE_DATE, 'YYYY-MM-DD') AS INVOICE_DATE,
    TO_CHAR(i.DUE_DATE, 'YYYY-MM-DD') AS DUE_DATE";

function apValidId(string $value): bool
{
    return preg_match('/^[1-9][0-9]{0,11}$/D', $value) === 1;
}

function apFilters(array $input): array
{
    $defaults = [
        'from' => '', 'to' => '', 'vendor' => '', 'gl' => '', 'status' => '',
        'approval' => '', 'q' => '', 'flag' => '', 'type' => '', 'currency' => 'USD', 'group' => 'month',
        'sort' => 'date', 'direction' => 'desc', 'page' => '1',
    ];
    $filters = array_replace($defaults, array_intersect_key($input, $defaults));
    foreach ($filters as $name => $value) {
        if (!is_string($value)) {
            throw new InvalidArgumentException("Invalid {$name} parameter.");
        }
        $filters[$name] = trim($value);
    }
    foreach (['from', 'to'] as $name) {
        $date = $filters[$name];
        if ($date !== '' && (!preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D', $date)
            || !checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4))
            || $date === '9999-12-31')) {
            throw new InvalidArgumentException('Enter a valid invoice date.');
        }
    }
    if ($filters['from'] !== '' && $filters['to'] !== '' && $filters['from'] > $filters['to']) {
        throw new InvalidArgumentException('Start date must be on or before end date.');
    }
    foreach (['vendor', 'gl'] as $name) {
        if ($filters[$name] !== '' && !($name === 'gl' && $filters[$name] === 'unassigned')
            && !apValidId($filters[$name])) {
            throw new InvalidArgumentException("Invalid {$name} selection.");
        }
    }
    $choices = [
        'status' => ['', ...array_keys(intelliFlowInvoiceStatuses())],
        'approval' => ['', ...AP_APPROVAL_STATES, 'OTHER'],
        'flag' => ['', ...array_keys(AP_QUEUES)], 'type' => ['', 'invoice', 'expense'],
        'group' => ['day', 'week', 'month'],
        'sort' => array_keys(AP_SORTS), 'direction' => ['asc', 'desc'],
    ];
    foreach ($choices as $name => $allowed) {
        if (!in_array($filters[$name], $allowed, true)) {
            throw new InvalidArgumentException("Invalid {$name} selection.");
        }
    }
    if (($filters['currency'] !== 'all' && !preg_match('/^[A-Z]{3}$/D', $filters['currency']))
        || !preg_match('/^[1-9][0-9]{0,8}$/D', $filters['page']) || strlen($filters['q']) > 400
        || !preg_match('//u', $filters['q'])) {
        throw new InvalidArgumentException('Invalid currency, page, or search text.');
    }
    return $filters;
}

function apGlCondition(string $account): string
{
    return $account === 'unassigned' ? 'li.GL_ACCOUNT_ID IS NULL' : 'li.GL_ACCOUNT_ID = :gl';
}

function apInvoiceScope(array $filters): array
{
    $where = [];
    $binds = [];
    if ($filters['currency'] !== 'all') {
        $where[] = 'i.CURRENCY_CODE = :currency';
        $binds['currency'] = $filters['currency'];
    }
    if ($filters['type'] === 'expense') {
        // The current schema stores invoices only. Expense allocations are invoice lines.
        $where[] = '1 = 0';
    }
    $conditions = [
        'from' => "i.INVOICE_DATE >= TO_DATE(:date_from, 'YYYY-MM-DD')",
        'to' => "i.INVOICE_DATE < TO_DATE(:date_to, 'YYYY-MM-DD') + 1",
        'vendor' => 'i.VENDOR_ID = :vendor', 'status' => 'i.STATUS = :status',
    ];
    foreach ($conditions as $key => $condition) {
        if ($filters[$key] !== '') {
            $where[] = $condition;
            $binds[in_array($key, ['from', 'to'], true) ? 'date_' . $key : $key] = $filters[$key];
        }
    }
    if ($filters['approval'] === 'OTHER') {
        $where[] = "i.STATUS NOT IN ('PENDING_APPROVAL', 'APPROVED', 'REJECTED')";
    } elseif ($filters['approval'] !== '') {
        $where[] = 'i.STATUS = :approval';
        $binds['approval'] = $filters['approval'];
    }
    if ($filters['gl'] !== '') {
        $where[] = 'EXISTS (SELECT 1 FROM INVOICE_ITEMS li WHERE li.INVOICE_ID = i.INVOICE_ID AND '
            . apGlCondition($filters['gl']) . ')';
        if ($filters['gl'] !== 'unassigned') {
            $binds['gl'] = $filters['gl'];
        }
    }
    if ($filters['flag'] !== '') {
        $where[] = '(' . AP_QUEUES[$filters['flag']] . ')';
    }
    if ($filters['q'] !== '') {
        $where[] = '(INSTR(UPPER(i.INVOICE_NUMBER), UPPER(:search)) > 0
            OR INSTR(UPPER(i.EXTERNAL_REFERENCE), UPPER(:search)) > 0
            OR INSTR(UPPER(i.SOURCE_FILENAME), UPPER(:search)) > 0
            OR INSTR(UPPER(v.VENDOR_NAME), UPPER(:search)) > 0)';
        $binds['search'] = $filters['q'];
    }
    return [' FROM INVOICES i JOIN VENDORS v ON v.VENDOR_ID = i.VENDOR_ID'
        . ($where === [] ? '' : ' WHERE ' . implode(' AND ', $where)), $binds];
}

function apInvoiceListSql(array $filters, ?int $page = null): array
{
    [$scope, $binds] = apInvoiceScope($filters);
    $order = AP_SORTS[$filters['sort']] . ' ' . ($filters['direction'] === 'asc' ? 'ASC' : 'DESC');
    $currencyOrder = $filters['currency'] === 'all' && $filters['sort'] === 'amount' ? 'CURRENCY_CODE ASC, ' : '';
    $sql = 'SELECT ' . AP_INVOICE_COLUMNS
        . ', CASE WHEN ' . AP_READY . ' THEN 1 ELSE 0 END AS READY_FOR_EXPORT'
        . ', CASE WHEN ' . AP_VENDOR_SETUP . ' THEN 1 ELSE 0 END AS VENDOR_SETUP_REQUIRED'
        . $scope . " ORDER BY {$currencyOrder}{$order} NULLS LAST, i.INVOICE_ID DESC";
    if ($page !== null) {
        $sql .= ' OFFSET :row_offset ROWS FETCH NEXT 15 ROWS ONLY';
        $binds['row_offset'] = ($page - 1) * 15;
    }
    return [$sql, $binds];
}

function apInvoiceDetails($db, string $id): ?array
{
    $binds = ['id' => $id];
    $invoice = $db->selectOne('SELECT ' . AP_INVOICE_COLUMNS . ", i.EXTERNAL_REFERENCE, i.SOURCE_FILENAME,
        i.SUBTOTAL_AMOUNT, i.TAX_AMOUNT, i.INTACCT_BILL_ID,
        TO_CHAR(i.EXPORTED_AT, 'YYYY-MM-DD HH24:MI:SS') AS EXPORTED_AT,
        CASE WHEN " . AP_READY . ' THEN 1 ELSE 0 END AS READY_FOR_EXPORT,
        CASE WHEN ' . AP_EXCEPTIONS . ' THEN 1 ELSE 0 END AS HAS_EXCEPTION
        FROM INVOICES i JOIN VENDORS v ON v.VENDOR_ID = i.VENDOR_ID WHERE i.INVOICE_ID = :id', $binds);
    if ($invoice === null) {
        return null;
    }
    $items = $db->select('SELECT li.LINE_NUMBER, li.DESCRIPTION, li.QUANTITY, li.UNIT_PRICE, li.LINE_AMOUNT,
        g.ACCOUNT_NUMBER, g.ACCOUNT_NAME FROM INVOICE_ITEMS li
        LEFT JOIN GL_ACCOUNTS g ON g.GL_ACCOUNT_ID = li.GL_ACCOUNT_ID
        WHERE li.INVOICE_ID = :id ORDER BY li.LINE_NUMBER', $binds);
    $history = $db->select("SELECT ACTION_TYPE, APPROVAL_LEVEL, ACTED_BY, COMMENTS,
        TO_CHAR(ACTED_AT, 'YYYY-MM-DD HH24:MI:SS') AS ACTED_AT FROM APPROVAL_LOGS
        WHERE INVOICE_ID = :id ORDER BY ACTED_AT DESC, APPROVAL_LOG_ID DESC", $binds);
    return ['invoice' => $invoice, 'items' => $items, 'history' => $history];
}
