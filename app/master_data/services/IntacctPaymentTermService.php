<?php
/** Retrieves the Sage Intacct AP terms available for Vendor creation. */
declare(strict_types=1);

require_once __DIR__ . '/../api/IntacctClient.php';

final class IntacctPaymentTermService
{
    /** @return list<array{id: string, name: string}> */
    public function listTerms(): array
    {
        $terms = [];
        $records = IntacctClient::queryPaymentTerms([
            'object' => 'accounts-payable/term',
            'fields' => ['id'],
            'filters' => [['$eq' => ['status' => 'active']]],
            'orderBy' => [['key' => 'asc']],
        ]);
        foreach ($records as $record) {
            // The AP term's business ID is its configured name. The record key is system-assigned.
            $id = $record->id ?? null;
            if (!is_string($id) || trim($id) === '') {
                throw new IntacctPaymentTermsUnavailableException('Sage Intacct returned an invalid payment-term identifier.');
            }
            $terms[$id] = ['id' => $id, 'name' => $id];
        }
        return array_values($terms);
    }
}
