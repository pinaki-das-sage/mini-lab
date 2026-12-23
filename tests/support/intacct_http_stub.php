<?php
/** Supplies Sage Intacct listing and detail fixtures for the isolated HTTP suite. */
declare(strict_types=1);

final class IntacctException extends RuntimeException
{
    public function __construct(string $message, public int $httpStatus)
    {
        parent::__construct($message);
    }
}

final class IntacctClient
{
    public function __construct(int $userId) {}

    public function queryForListing(string $object, array $fields, bool $refresh): array
    {
        if ($object === 'accounts-payable/vendor' && $fields === ['key', 'id', 'name']) {
            return [
                'V-1' => (object) ['key' => 'V-1', 'id' => 'APEX-REMOTE', 'name' => 'Apex Office Intacct'],
                'V-2' => (object) ['key' => 'V-2', 'id' => 'REMOTE-ONLY', 'name' => 'Remote Only Vendor'],
                'V-3' => (object) ['key' => 'V-3', 'id' => 'vend-001', 'name' => 'Seed Vendor Match'],
            ];
        }
        if ($object !== 'general-ledger/account') { return []; }
        return [1 => (object) [
            'key' => '1', 'id' => 'GL-0001', 'name' => 'Seed Expense Account 01',
            'status' => 'active', 'accountType' => 'EXPENSE',
        ]];
    }

    public static function validKey($key): bool
    {
        return is_string($key) && preg_match('/^[A-Za-z0-9_-]{1,50}$/D', $key) === 1;
    }

    public function get(string $object, string $key): object
    {
        $fields = $object === 'accounts-payable/vendor' ? ['key', 'id', 'name'] : [];
        $records = $this->queryForListing($object, $fields, false);
        return $records[$key] ?? throw new IntacctException('Record not found.', 404);
    }

    public function publicDetails(object $record): object { return $record; }

    public static function queryPaymentTerms(array $payload): array { return [(object) ['id' => 'NET30']]; }
}
