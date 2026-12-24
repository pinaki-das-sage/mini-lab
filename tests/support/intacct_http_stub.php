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
        if ($object !== 'general-ledger/account') { return []; }
        return [1 => (object) [
            'key' => '1', 'id' => 'GL-0001', 'name' => 'Seed Expense Account 01',
            'status' => 'active', 'accountType' => 'EXPENSE',
        ]];
    }

    public function get(string $object, string $key): object
    {
        $records = $this->queryForListing($object, [], false);
        return $records[$key] ?? throw new IntacctException('Record not found.', 404);
    }

    public function publicDetails(object $record): object { return $record; }

    public static function queryPaymentTerms(array $payload): array { return [(object) ['id' => 'NET30']]; }
}
