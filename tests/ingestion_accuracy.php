<?php
/**
 * Purpose: Scores the invoice parser against sample documents: for each tests/fixtures/ingestion/<name>.txt it compares
 * the parser's values with <name>.expected.json and prints a per-document and per-field accuracy table.
 *
 * Usage: php tests/ingestion_accuracy.php [--min=90] [--verbose] [--dir=path]
 *   --min=N    exit with code 1 when overall accuracy is below N percent (for CI or a pre-demo check)
 *   --verbose  show expected and found values for every mismatch
 *
 * @author    Team 2 (Ingestion)
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/ingestion/contract.php';
require_once dirname(__DIR__) . '/app/ingestion/rules_extractor.php';

$options = getopt('', ['min:', 'verbose', 'dir:']);
$directory = $options['dir'] ?? __DIR__ . '/fixtures/ingestion';
$verbose = isset($options['verbose']);
$fields = ['vendor.name', 'vendor.tax_id', 'invoice_number', 'invoice_date', 'due_date', 'currency', 'subtotal', 'tax', 'total', 'line_count'];

/** Compares loosely where people would: vendor names ignore case, spacing and punctuation. */
function matches(string $field, $expected, $found): bool
{
    if ($expected === null || $found === null) {
        return $expected === $found;
    }
    if ($field === 'vendor.name') {
        $simplify = static fn (string $value) => preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower($value));
        return $simplify((string) $expected) === $simplify((string) $found);
    }
    return (string) $expected === (string) $found;
}

$samples = glob($directory . '/*.txt') ?: [];
if ($samples === []) {
    fwrite(STDERR, "No samples found in {$directory}.\n");
    exit(1);
}
$extractor = new RuleBasedInvoiceExtractor(getenv('INTELLIFLOW_DATE_ORDER') ?: 'DMY');
$fieldScores = array_fill_keys($fields, 0);
$rows = [];
$details = [];
foreach ($samples as $path) {
    $name = basename($path, '.txt');
    $expectedPath = $directory . '/' . $name . '.expected.json';
    if (!is_file($expectedPath)) {
        fwrite(STDERR, "Skipping {$name}: no {$name}.expected.json\n");
        continue;
    }
    $expected = json_decode((string) file_get_contents($expectedPath), true, 16, JSON_THROW_ON_ERROR);
    $contract = IngestionContract::normalize($extractor->extract((string) file_get_contents($path)));
    $found = [
        'vendor.name' => $contract['vendor']['name'], 'vendor.tax_id' => $contract['vendor']['tax_id'],
        'invoice_number' => $contract['invoice_number'], 'invoice_date' => $contract['invoice_date'], 'due_date' => $contract['due_date'],
        'currency' => $contract['currency'], 'subtotal' => $contract['subtotal'], 'tax' => $contract['tax'], 'total' => $contract['total'],
        'line_count' => count($contract['lines']),
    ];
    $correct = 0;
    $misses = [];
    foreach ($fields as $field) {
        if (!array_key_exists($field, $expected)) {
            throw new RuntimeException("{$name}.expected.json is missing \"{$field}\" (use null when the document does not have it).");
        }
        if (matches($field, $expected[$field], $found[$field])) {
            $correct++;
            $fieldScores[$field]++;
        } else {
            $misses[] = $field;
            $details[] = sprintf('  %-28s %-14s expected %-32s found %s', $name, $field, json_encode($expected[$field], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), json_encode($found[$field], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }
    }
    $rows[] = [$name, $correct, $misses];
}

$count = count($rows);
echo "Invoice parser accuracy on {$count} sample(s)\n\n";
foreach ($rows as [$name, $correct, $misses]) {
    printf("  %-32s %3d%%  %s\n", $name, round($correct / count($fields) * 100), $misses === [] ? 'all fields correct' : 'wrong: ' . implode(', ', $misses));
}
echo "\nBy field\n";
foreach ($fieldScores as $field => $score) {
    printf("  %-16s %3d%%  (%d/%d)\n", $field, round($score / $count * 100), $score, $count);
}
$overall = array_sum($fieldScores) / ($count * count($fields)) * 100;
printf("\nOverall: %.1f%% of fields correct\n", $overall);
if ($verbose && $details !== []) {
    echo "\nMismatches\n" . implode("\n", $details) . "\n";
}
if (isset($options['min']) && $overall < (float) $options['min']) {
    fwrite(STDERR, sprintf("Below the required %.1f%%.\n", (float) $options['min']));
    exit(1);
}
