<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/services/intacct_identifiers.php';

final class IdentifierFixture
{
    public function getVendor(string $key): array { return ['id' => $key, 'code' => 'VENDOR-BUSINESS-ID']; }
    public function listGLAccounts($search, $active): array
    {
        return [
            ['id' => '101', 'number' => '6000'],
            ['id' => '102', 'number' => '6200'],
            ['id' => '103', 'number' => '6200'],
        ];
    }
}
function checkIdentifiers(bool $condition, string $message): void
{
    if (!$condition) { throw new RuntimeException($message); }
}
$master = new IdentifierFixture();
$result = apResolveIntacctIdentifiers(['INTACCT_VENDOR_ID' => '42'], [
    ['INTACCT_GL_ACCOUNT_ID' => '101', 'ACCOUNT_NUMBER' => 'WRONG-LOCAL'],
    ['INTACCT_GL_ACCOUNT_ID' => 'INTACCT-GL-1', 'ACCOUNT_NUMBER' => '6000'],
    ['INTACCT_GL_ACCOUNT_ID' => '', 'ACCOUNT_NUMBER' => '6200'],
    ['INTACCT_GL_ACCOUNT_ID' => '', 'ACCOUNT_NUMBER' => 'UNKNOWN'],
], $master);
checkIdentifiers($result === ['vendor' => 'VENDOR-BUSINESS-ID', 'lines' => ['6000', '6000', null, null]],
    'Resolve keys to business IDs and refuse ambiguous or absent GL mappings.');
$result = apResolveIntacctIdentifiers(['INTACCT_VENDOR_ID' => 'INTACCT-VENDOR-1'], [], $master);
checkIdentifiers($result['vendor'] === null, 'Seed placeholders are never used as Intacct IDs.');
echo "Intacct identifier mapping checks passed.\n";
