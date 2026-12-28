<?php
declare(strict_types=1);

// Copied into the disposable browser-test checkout only; no live Intacct calls.
require_once __DIR__ . '/../api/IntacctClient.php';

final class IntacctMasterDataService
{
    public function __construct($oracle, $intacct) {}
    public function getVendor(string $key): array { return ['id' => $key, 'code' => $key]; }
    public function listGLAccounts($search, $active, ...$unused): array
    {
        return [['id' => '6100', 'number' => '6100'], ['id' => '6200', 'number' => '6200']];
    }
    public function listVendors($search, $status, $refresh = false): array { return ['data' => []]; }
}
