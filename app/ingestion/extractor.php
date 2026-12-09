<?php
/**
 * Purpose: Defines how raw invoice text becomes extraction data, with a mock used until the real parser exists.
 *
 * The real rule-based parser (week 2) implements the same interface, so the API and screens do not change.
 *
 * @author    Team 2 (Ingestion)
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */
declare(strict_types=1);

interface InvoiceExtractor
{
    /**
     * Turns raw document text into an extraction array in the v1 contract shape.
     * The result is normalized and checked by IngestionContract afterwards.
     *
     * @return array<string, mixed>
     */
    public function extract(string $text): array;
}

/**
 * Returns the same sample values for every document so the review screen can be built before parsing works.
 */
final class MockInvoiceExtractor implements InvoiceExtractor
{
    public function extract(string $text): array
    {
        $today = (new DateTimeImmutable('today'))->format('Y-m-d');
        $due = (new DateTimeImmutable('today +30 days'))->format('Y-m-d');

        return [
            'extractor' => 'mock',
            'vendor' => ['name' => 'Seed Vendor 01', 'tax_id' => 'TAX-0001'],
            'invoice_number' => 'MOCK-' . strtoupper(substr(hash('sha256', $text), 0, 8)),
            'invoice_date' => $today,
            'due_date' => $due,
            'currency' => 'USD',
            'subtotal' => '100.00',
            'tax' => '8.00',
            'total' => '108.00',
            'lines' => [
                ['description' => 'Sample service', 'quantity' => '1', 'unit_price' => '60.00', 'amount' => '60.00'],
                ['description' => 'Sample subscription', 'quantity' => '2', 'unit_price' => '20.00', 'amount' => '40.00'],
            ],
            'confidence' => null,
            'issues' => [
                ['field' => 'extractor', 'severity' => 'warning', 'message' => 'Mock extractor: these values were not read from the document.'],
            ],
        ];
    }
}
