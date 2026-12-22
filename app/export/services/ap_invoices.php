<?php
declare(strict_types=1);

require_once __DIR__ . '/vendor_spend.php';

const AP_APPROVAL_STATES = ['PENDING_APPROVAL', 'APPROVED', 'REJECTED'];
const AP_SORTS = [
    'date' => 'INVOICE_DATE', 'number' => 'INVOICE_NUMBER', 'vendor' => 'VENDOR_NAME',
    'status' => 'STATUS', 'amount' => 'TOTAL_AMOUNT', 'due' => 'DUE_DATE',
];
const AP_APPROVED_UNSENT = "i.STATUS = 'APPROVED' AND i.INTACCT_BILL_ID IS NULL AND i.EXPORTED_AT IS NULL";
const AP_CODING_MISSING = "(NOT EXISTS (SELECT 1 FROM INVOICE_ITEMS missing WHERE missing.INVOICE_ID = i.INVOICE_ID) OR
    EXISTS (SELECT 1 FROM INVOICE_ITEMS unassigned WHERE unassigned.INVOICE_ID = i.INVOICE_ID AND unassigned.GL_ACCOUNT_ID IS NULL))";
const AP_EXPORT_GL_MISSING = 'EXISTS (SELECT 1 FROM INVOICE_ITEMS export_line
    LEFT JOIN GL_ACCOUNTS export_gl ON export_gl.GL_ACCOUNT_ID = export_line.GL_ACCOUNT_ID
    WHERE export_line.INVOICE_ID = i.INVOICE_ID AND COALESCE(LENGTH(TRIM(export_gl.INTACCT_GL_ACCOUNT_ID)), 0) = 0)';
const AP_EXPORT_AMOUNTS_MATCH = '(SELECT SUM(export_total.LINE_AMOUNT) FROM INVOICE_ITEMS export_total
    WHERE export_total.INVOICE_ID = i.INVOICE_ID) = i.SUBTOTAL_AMOUNT
    AND i.SUBTOTAL_AMOUNT + i.TAX_AMOUNT = i.TOTAL_AMOUNT';
// A single tax detail across the bill allows its recorded tax to be allocated proportionally.
const AP_EXPORT_TAX_SUPPORTED = '(i.TAX_AMOUNT = 0 OR (i.TAX_AMOUNT > 0 AND i.SUBTOTAL_AMOUNT > 0
    AND EXISTS (SELECT 1 FROM INVOICE_ITEMS tax_line
        WHERE tax_line.INVOICE_ID = i.INVOICE_ID AND tax_line.LINE_AMOUNT > 0
        GROUP BY tax_line.INVOICE_ID
        HAVING COUNT(DISTINCT TRIM(tax_line.TAX_CODE)) = 1
            AND COUNT(*) = COUNT(CASE WHEN LENGTH(TRIM(tax_line.TAX_CODE)) > 0 THEN 1 END))))';
const AP_READY = AP_APPROVED_UNSENT . ' AND LENGTH(TRIM(v.INTACCT_VENDOR_ID)) > 0 AND NOT ' . AP_CODING_MISSING
    . ' AND NOT ' . AP_EXPORT_GL_MISSING
    . " AND LENGTH(TRIM(i.INVOICE_NUMBER)) > 0 AND i.INVOICE_DATE IS NOT NULL
    AND i.DUE_DATE IS NOT NULL AND REGEXP_LIKE(TRIM(i.CURRENCY_CODE), '^[A-Z]{3}$', 'c')"
    . ' AND ' . AP_EXPORT_AMOUNTS_MATCH . ' AND ' . AP_EXPORT_TAX_SUPPORTED;
const AP_VENDOR_SETUP = AP_APPROVED_UNSENT . ' AND COALESCE(LENGTH(TRIM(v.INTACCT_VENDOR_ID)), 0) = 0';
const AP_REVIEW = "(i.STATUS IN ('PENDING_REVIEW', 'REJECTED') OR " . AP_CODING_MISSING . ')';
const AP_RETRY = "i.STATUS = 'EXPORT_FAILED'";
const AP_QUEUES = [
    'ready' => AP_READY, 'vendor_setup' => AP_VENDOR_SETUP, 'review' => AP_REVIEW, 'retry' => AP_RETRY,
    'intacct_ready' => AP_READY,
];
const AP_INVOICE_COLUMNS = "i.INVOICE_ID, i.INVOICE_NUMBER, v.VENDOR_NAME, i.STATUS, i.TOTAL_AMOUNT,
    TRIM(i.CURRENCY_CODE) AS CURRENCY_CODE, TO_CHAR(i.INVOICE_DATE, 'YYYY-MM-DD') AS INVOICE_DATE,
    TO_CHAR(i.DUE_DATE, 'YYYY-MM-DD') AS DUE_DATE";
const AP_ITEM_COLUMNS = 'li.LINE_NUMBER, li.DESCRIPTION, li.QUANTITY, li.UNIT_PRICE, li.LINE_AMOUNT,
    g.ACCOUNT_NUMBER, g.ACCOUNT_NAME';

function apValidId(string $value): bool
{
    return preg_match('/^[1-9][0-9]{0,11}$/D', $value) === 1;
}

function apApprovalLogColumns($db): array
{
    $columns = array_column($db->select("SELECT COLUMN_NAME FROM USER_TAB_COLUMNS
        WHERE TABLE_NAME = 'APPROVAL_LOGS'
        AND COLUMN_NAME IN ('ACTED_AT', 'ACTED_BY', 'MODIFIED_AT', 'MODIFIED_BY')"), 'COLUMN_NAME');
    foreach ([['ACTED_AT', 'ACTED_BY'], ['MODIFIED_AT', 'MODIFIED_BY']] as [$time, $actor]) {
        if (in_array($time, $columns, true) && in_array($actor, $columns, true)) {
            return ['time' => $time, 'actor' => $actor];
        }
    }
    throw new RuntimeException('Export could not identify the timestamp and actor columns in APPROVAL_LOGS.');
}

function apQueueCondition(string $flag, ?string $approvalTime): string
{
    if (isset(AP_QUEUES[$flag])) {
        return AP_QUEUES[$flag];
    }
    if (!in_array($approvalTime, ['ACTED_AT', 'MODIFIED_AT'], true)) {
        throw new LogicException('Export requires a supported approval log timestamp for this queue.');
    }
    $aging = "i.STATUS = 'PENDING_APPROVAL' AND (
        SELECT MAX(al.{$approvalTime}) FROM APPROVAL_LOGS al
        WHERE al.INVOICE_ID = i.INVOICE_ID AND al.ACTION_TYPE = 'SUBMITTED'
    ) < SYSTIMESTAMP - INTERVAL '2' DAY";
    return $flag === 'aging' ? $aging
        : '(' . AP_VENDOR_SETUP . ' OR ' . AP_REVIEW . ' OR (' . $aging . ') OR ' . AP_RETRY . ')';
}

function apFilters(array $input): array
{
    $defaults = [
        'from' => '', 'to' => '', 'vendor' => '', 'gl' => '', 'status' => '',
        'approval' => '', 'q' => '', 'flag' => '', 'type' => '', 'currency' => 'USD', 'group' => 'month',
        'sort' => 'date', 'direction' => 'desc', 'page' => '1', 'stage' => '', 'vendor_order' => 'count', 'ready_only' => '0',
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
        'flag' => ['', ...array_keys(AP_QUEUES), 'exceptions', 'aging'], 'type' => ['', 'invoice', 'expense'],
        'group' => ['day', 'week', 'month'],
        'stage' => ['', 'exported', 'approved', 'open'], 'vendor_order' => ['count', 'value', 'name'],
        'sort' => array_keys(AP_SORTS), 'direction' => ['asc', 'desc'], 'ready_only' => ['0', '1'],
    ];
    foreach ($choices as $name => $allowed) {
        if (!in_array($filters[$name], $allowed, true)) {
            throw new InvalidArgumentException("Invalid {$name} selection.");
        }
    }
    if ($filters['currency'] === 'all' && $filters['vendor_order'] === 'value') {
        throw new InvalidArgumentException('Choose one currency before ranking vendors by value.');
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

function apInvoiceScope(array $filters, ?string $approvalTime = null): array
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
    if ($filters['stage'] !== '') {
        $where[] = match ($filters['stage']) {
            'exported' => "i.STATUS = 'EXPORTED'",
            'approved' => "i.STATUS = 'APPROVED'",
            'open' => "i.STATUS NOT IN ('APPROVED', 'EXPORTED')",
        };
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
        $where[] = '(' . apQueueCondition($filters['flag'], $approvalTime) . ')';
    }
    if ($filters['ready_only'] === '1' && !in_array($filters['flag'], ['ready', 'intacct_ready'], true)) {
        $where[] = '(' . AP_READY . ')';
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

function apInvoiceListSql(array $filters, ?int $page = null, ?string $approvalTime = null): array
{
    [$scope, $binds] = apInvoiceScope($filters, $approvalTime);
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
    ['time' => $approvalTime, 'actor' => $approvalActor] = apApprovalLogColumns($db);
    $invoice = $db->selectOne('SELECT ' . AP_INVOICE_COLUMNS . ", i.EXTERNAL_REFERENCE, i.SOURCE_FILENAME,
        i.SUBTOTAL_AMOUNT, i.TAX_AMOUNT, i.INTACCT_BILL_ID,
        TO_CHAR(i.EXPORTED_AT, 'YYYY-MM-DD HH24:MI:SS') AS EXPORTED_AT,
        CASE WHEN " . AP_READY . ' THEN 1 ELSE 0 END AS READY_FOR_EXPORT,
        CASE WHEN ' . apQueueCondition('exceptions', $approvalTime) . ' THEN 1 ELSE 0 END AS HAS_EXCEPTION, CASE WHEN ' . AP_VENDOR_SETUP . ' THEN 1 ELSE 0 END AS VENDOR_SETUP_REQUIRED, CASE WHEN ' . apQueueCondition('aging', $approvalTime) . ' THEN 1 ELSE 0 END AS APPROVAL_AGING
        FROM INVOICES i JOIN VENDORS v ON v.VENDOR_ID = i.VENDOR_ID WHERE i.INVOICE_ID = :id', $binds);
    if ($invoice === null) {
        return null;
    }
    $items = $db->select('SELECT ' . AP_ITEM_COLUMNS . ' FROM INVOICE_ITEMS li
        LEFT JOIN GL_ACCOUNTS g ON g.GL_ACCOUNT_ID = li.GL_ACCOUNT_ID
        WHERE li.INVOICE_ID = :id ORDER BY li.LINE_NUMBER', $binds);
    $history = $db->select("SELECT ACTION_TYPE, APPROVAL_LEVEL, {$approvalActor} AS ACTED_BY, COMMENTS,
        TO_CHAR({$approvalTime}, 'YYYY-MM-DD HH24:MI:SS') AS ACTED_AT FROM APPROVAL_LOGS
        WHERE INVOICE_ID = :id ORDER BY {$approvalTime} DESC, APPROVAL_LOG_ID DESC", $binds);
    $reasons = [];
    if ($items === []) { $reasons[] = 'No line items are recorded.'; }
    if (array_filter($items, static fn(array $item): bool => $item['ACCOUNT_NUMBER'] === null)) {
        $reasons[] = 'One or more line items need a GL account.';
    }
    if ($invoice['STATUS'] === 'REJECTED') { $reasons[] = 'The bill was rejected; review the approval comments.'; }
    if ($invoice['STATUS'] === 'PENDING_REVIEW') { $reasons[] = 'The bill is waiting for review.'; }
    if ((int) $invoice['VENDOR_SETUP_REQUIRED'] === 1) { $reasons[] = 'The vendor needs an Intacct vendor ID.'; }
    if ((int) $invoice['APPROVAL_AGING'] === 1) { $reasons[] = 'Approval has been waiting more than two days since submission.'; }
    if ($invoice['STATUS'] === 'EXPORT_FAILED') { $reasons[] = 'The last export attempt failed; investigate before retrying.'; }
    return ['invoice' => $invoice, 'items' => $items, 'history' => $history, 'attentionReasons' => $reasons];
}
