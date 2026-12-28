<?php
/**
 * Purpose: Unit-tests master-data services with a query-spy database double.
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/master_data/services/MasterDataService.php';

final class MasterDataDatabaseDouble
{
    public array $queries = [];
    public array $writes = [];
    public $selectHandler;
    public $selectOneHandler;
    public $executeHandler;

    public function select(string $sql, array $params = []): array
    {
        $this->queries[] = [$sql, $params];
        return $this->selectHandler ? ($this->selectHandler)($sql, $params) : [];
    }

    public function selectOne(string $sql, array $params = []): ?array
    {
        $this->queries[] = [$sql, $params];
        return $this->selectOneHandler ? ($this->selectOneHandler)($sql, $params) : null;
    }

    public function execute(string $sql, array $params = []): int
    {
        $this->writes[] = [$sql, $params];
        return $this->executeHandler ? ($this->executeHandler)($sql, $params) : 1;
    }
}

$masterDataTests = [];
function masterDataTest(string $name, callable $test): void
{
    global $masterDataTests;
    $masterDataTests[] = [$name, $test];
}
function masterDataAssert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}
function masterDataExpect(string $exceptionClass, callable $operation): Throwable
{
    try {
        $operation();
    } catch (Throwable $error) {
        if ($error instanceof $exceptionClass) {
            return $error;
        }
        throw new RuntimeException('Expected ' . $exceptionClass . ', received ' . get_class($error) . '.', 0, $error);
    }
    throw new RuntimeException('Expected ' . $exceptionClass . ' to be thrown.');
}
function masterDataRow(array $overrides = []): array
{
    return $overrides + [
        'VENDOR_ID' => 7,
        'VENDOR_CODE' => 'VEND-007',
        'VENDOR_NAME' => 'Example Vendor',
        'LEGAL_NAME' => 'Example Vendor LLC',
        'EMAIL_ADDRESS' => 'billing@example.test',
        'PHONE_NUMBER' => '+1-555-0100',
        'PAYMENT_TERM_CODE' => 'NET30',
        'CURRENCY_CODE' => 'USD',
        'INTACCT_VENDOR_ID' => null,
        'STATUS' => 'ACTIVE',
        'COMMENTS' => null,
    ];
}
function masterDataGLRow(array $overrides = []): array
{
    return $overrides + [
        'GL_ACCOUNT_ID' => 9,
        'ACCOUNT_NUMBER' => 'GL-009',
        'ACCOUNT_NAME' => 'Office Expenses',
        'ACCOUNT_TYPE' => 'EXPENSE',
        'INTACCT_GL_ACCOUNT_ID' => null,
        'IS_ACTIVE' => 'Y',
    ];
}
masterDataTest('vendor listing maps records and excludes tax identifiers', function (): void {
    $db = new MasterDataDatabaseDouble();
    $service = new MasterDataService($db);
    $db->selectHandler = fn () => [masterDataRow()];
    $records = $service->listVendors();
    masterDataAssert($records[0]['id'] === 7 && $records[0]['code'] === 'VEND-007', 'Vendor identifiers were not mapped.');
    masterDataAssert($records[0]['source'] === 'MOCK' && !array_key_exists('tax_id', $records[0]), 'Vendor result exposed an unexpected field.');
});

masterDataTest('vendor listing binds search and normalized status and orders by vendor code', function (): void {
    $db = new MasterDataDatabaseDouble();
    $service = new MasterDataService($db);
    $service->listVendors('  Acme  ', ' active ');
    [$sql, $params] = $db->queries[0];
    masterDataAssert($params === ['search' => '%Acme%', 'status' => 'ACTIVE'], 'Search/status parameters were not normalized and bound.');
    masterDataAssert(str_contains($sql, 'LOWER(VENDOR_NAME) LIKE LOWER(:search)') && str_ends_with($sql, 'ORDER BY VENDOR_CODE'), 'Vendor search or ordering query was not built as expected.');
});

masterDataTest('vendor lookup maps details and throws for an unknown identifier', function (): void {
    $db = new MasterDataDatabaseDouble();
    $service = new MasterDataService($db);
    $db->selectOneHandler = fn ($sql) => str_contains($sql, 'WHERE VENDOR_ID') ? masterDataRow() : null;
    masterDataAssert($service->getVendor(7)['name'] === 'Example Vendor', 'Vendor details were not returned.');
    $db->selectOneHandler = fn () => null;
    masterDataExpect(MasterDataNotFoundException::class, fn () => $service->getVendor(404));
});

masterDataTest('vendor creation validates, binds values and omits comments and tax ID in its response', function (): void {
    $db = new MasterDataDatabaseDouble();
    $service = new MasterDataService($db);
    $singleResult = 0;
    $db->selectOneHandler = function () use (&$singleResult) {
        return match ($singleResult++) {
            0 => null,
            1 => ['VENDOR_ID' => 21],
            default => masterDataRow(['VENDOR_ID' => 21, 'VENDOR_CODE' => 'NEW-21', 'COMMENTS' => 'internal note']),
        };
    };
    $record = $service->createVendor([
        'vendor_code' => ' NEW-21 ',
        'vendor_name' => '  Example Vendor  ',
        'currency_code' => 'eur',
        'tax_id' => 'TAX-SECRET',
    ]);
    masterDataAssert($record['code'] === 'NEW-21' && !array_key_exists('comments', $record), 'Created vendor response is incorrect.');
    [$sql, $params] = $db->writes[0];
    masterDataAssert(str_contains($sql, 'INSERT INTO VENDORS') && $params['currency_code'] === 'EUR', 'Vendor write did not use validated values.');
    masterDataAssert(!array_key_exists('tax_id', $record), 'Created vendor response exposed tax data.');
});

masterDataTest('duplicate vendor identifier is rejected before writing', function (): void {
    $db = new MasterDataDatabaseDouble();
    $service = new MasterDataService($db);
    $db->selectOneHandler = fn () => ['VENDOR_ID' => 4];
    masterDataExpect(MasterDataConflictException::class, fn () => $service->createVendor(['vendor_code' => 'DUP', 'vendor_name' => 'Duplicate']));
    masterDataAssert($db->writes === [], 'Duplicate validation attempted a write.');
});

masterDataTest('database unique-constraint races are translated to vendor conflicts', function (): void {
    $db = new MasterDataDatabaseDouble();
    $service = new MasterDataService($db);
    $db->executeHandler = fn () => throw new PDOException('UNIQUE constraint failed: VENDORS.VENDOR_CODE');
    masterDataExpect(MasterDataConflictException::class, fn () => $service->createVendor([
        'vendor_code' => 'RACE',
        'vendor_name' => 'Concurrent Vendor',
    ]));
});

foreach ([
    'missing vendor code' => ['vendor_name' => 'Vendor'],
    'missing vendor name' => ['vendor_code' => 'V-1'],
    'blank vendor code' => ['vendor_code' => ' ', 'vendor_name' => 'Vendor'],
    'invalid field type' => ['vendor_code' => 14, 'vendor_name' => 'Vendor'],
    'invalid currency' => ['vendor_code' => 'V-1', 'vendor_name' => 'Vendor', 'currency_code' => 'US'],
    'invalid payment term type' => ['vendor_code' => 'V-1', 'vendor_name' => 'Vendor', 'payment_term_code' => 30],
    'blank payment term' => ['vendor_code' => 'V-1', 'vendor_name' => 'Vendor', 'payment_term_code' => '  '],
    'invalid status' => ['vendor_code' => 'V-1', 'vendor_name' => 'Vendor', 'status' => 'PENDING'],
    'invalid email' => ['vendor_code' => 'V-1', 'vendor_name' => 'Vendor', 'email_address' => 'not-an-email'],
    'unexpected input key' => ['vendor_code' => 'V-1', 'vendor_name' => 'Vendor', 'extra' => 'no'],
    'protected synchronization key' => ['vendor_code' => 'V-1', 'vendor_name' => 'Vendor', 'intacct_vendor_id' => 'foreign-key'],
] as $case => $input) {
    masterDataTest('vendor validation rejects ' . $case, function () use ($input): void {
        $db = new MasterDataDatabaseDouble();
        $service = new MasterDataService($db);
        masterDataExpect(MasterDataValidationException::class, fn () => $service->createVendor($input));
        masterDataAssert($db->queries === [] && $db->writes === [], 'Invalid vendor input reached the database dependency.');
    });
}

masterDataTest('vendor validation accepts Unicode and measures maximum lengths in characters', function (): void {
    $db = new MasterDataDatabaseDouble();
    $service = new MasterDataService($db);
    $name = str_repeat('界', 200);
    $singleResult = 0;
    $db->selectOneHandler = function () use (&$singleResult) {
        return match ($singleResult++) {
            0 => null,
            1 => ['VENDOR_ID' => 22],
            default => masterDataRow(['VENDOR_ID' => 22, 'VENDOR_CODE' => 'V-UNICODE']),
        };
    };
    $service->createVendor(['vendor_code' => 'V-UNICODE', 'vendor_name' => $name]);
    masterDataExpect(MasterDataValidationException::class, fn () => $service->createVendor([
        'vendor_code' => 'V-LONG',
        'vendor_name' => $name . '界',
    ]));
});

masterDataTest('vendor code, payment term and optional-field maximum lengths are enforced', function (): void {
    $db = new MasterDataDatabaseDouble();
    $service = new MasterDataService($db);
    foreach ([
        ['vendor_code' => str_repeat('V', 31), 'vendor_name' => 'Vendor'],
        ['vendor_code' => 'V-1', 'vendor_name' => 'Vendor', 'payment_term_code' => str_repeat('T', 21)],
        ['vendor_code' => 'V-2', 'vendor_name' => 'Vendor', 'phone_number' => str_repeat('1', 51)],
    ] as $input) {
        masterDataExpect(MasterDataValidationException::class, fn () => $service->createVendor($input));
    }
    masterDataAssert($db->queries === [] && $db->writes === [], 'Overlong fields reached the database dependency.');
});

masterDataTest('GL listing maps accounts and binds search and active filter in stable order', function (): void {
    $db = new MasterDataDatabaseDouble();
    $service = new MasterDataService($db);
    $db->selectHandler = fn () => [masterDataGLRow()];
    $records = $service->listGLAccounts(' rent ', ' y ');
    masterDataAssert($records[0]['number'] === 'GL-009' && $records[0]['active'] === true, 'GL account mapping failed.');
    [$sql, $params] = $db->queries[0];
    masterDataAssert($params === ['search' => '%rent%', 'active' => 'Y'], 'GL search/filter parameters were not bound.');
    masterDataAssert(str_ends_with($sql, 'ORDER BY ACCOUNT_NUMBER'), 'GL results were not ordered by account number.');
});

masterDataTest('GL lookup returns details and reports unknown identifiers', function (): void {
    $db = new MasterDataDatabaseDouble();
    $service = new MasterDataService($db);
    $db->selectOneHandler = fn () => masterDataGLRow();
    masterDataAssert($service->getGLAccount(9)['account_type'] === 'EXPENSE', 'GL account details were not mapped.');
    $db->selectOneHandler = fn () => null;
    masterDataExpect(MasterDataNotFoundException::class, fn () => $service->getGLAccount(404));
});

masterDataTest('GL account filter rejects unsupported values before querying', function (): void {
    $db = new MasterDataDatabaseDouble();
    $service = new MasterDataService($db);
    masterDataExpect(MasterDataValidationException::class, fn () => $service->listGLAccounts(null, 'maybe'));
    masterDataAssert($db->queries === [], 'Invalid GL filter reached the database dependency.');
});

masterDataTest('search limits count Unicode characters and reject malformed UTF-8', function (): void {
    $db = new MasterDataDatabaseDouble();
    $service = new MasterDataService($db);
    masterDataExpect(MasterDataValidationException::class, fn () => $service->listVendors(str_repeat('界', 101)));
    masterDataExpect(MasterDataValidationException::class, fn () => $service->listGLAccounts("\xC3\x28"));
});

$passed = 0;
$failed = [];
foreach ($masterDataTests as [$name, $test]) {
    try {
        $test();
        $passed++;
        echo "PASS: {$name}\n";
    } catch (Throwable $error) {
        $failed[] = [$name, $error];
        echo "FAIL: {$name}: {$error->getMessage()}\n";
    }
}
printf("Master-data unit tests: %d passed, %d failed, 0 skipped.\n", $passed, count($failed));
exit($failed === [] ? 0 : 1);
