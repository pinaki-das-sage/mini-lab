<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/app/export/vendor_spend.php';

final class VendorSpendFakeDatabase
{
    public array $parameters = [];
    public function select(string $sql, array $parameters): array
    {
        $this->parameters = $parameters;
        if (!str_contains($sql, 'SUM(i.TOTAL_AMOUNT)') || !str_contains($sql, 'COALESCE(:status, i.STATUS)')) {
            throw new RuntimeException('Unexpected vendor-spend query.');
        }
        return [
            ['VENDOR_ID' => '12', 'VENDOR_NAME' => 'Example', 'TOTAL_AMOUNT' => '123.45'],
        ];
    }
}

$db = new VendorSpendFakeDatabase();
$result = intelliFlowVendorSpend($db, 'USD');
if ($result !== [['vendorId' => '12', 'vendor' => 'Example', 'amount' => 123.45]]) {
    throw new RuntimeException('Vendor-spend response did not match the contract.');
}
if ($db->parameters !== ['currency' => 'USD', 'status' => null]) {
    throw new RuntimeException('All-status parameters are incorrect.');
}
intelliFlowVendorSpend($db, 'USD', 'APPROVED');
if ($db->parameters !== ['currency' => 'USD', 'status' => 'APPROVED']) {
    throw new RuntimeException('Status parameter was not passed to the query.');
}
echo "Vendor-spend response checks passed.\n";
