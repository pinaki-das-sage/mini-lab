<?php
declare(strict_types=1);

function apIntacctVendorOptions($db, array $catalog): array
{
    $localByKey = [];
    $localByCode = [];
    $remoteCodeCounts = [];
    $remoteKeys = [];
    foreach ($db->select('SELECT VENDOR_ID, VENDOR_CODE, INTACCT_VENDOR_ID FROM VENDORS') as $vendor) {
        $key = trim((string) $vendor['INTACCT_VENDOR_ID']);
        if ($key !== '') {
            $localByKey[$key][] = $vendor['VENDOR_ID'];
        }
        $localByCode[strtoupper(trim($vendor['VENDOR_CODE']))][] = $vendor;
    }
    foreach ($catalog as $vendor) {
        $remoteKeys[(string) $vendor->key] = true;
        $code = strtoupper(trim((string) $vendor->id));
        $remoteCodeCounts[$code] = ($remoteCodeCounts[$code] ?? 0) + 1;
    }

    $options = [];
    foreach ($catalog as $vendor) {
        $key = (string) $vendor->key;
        $code = trim((string) $vendor->id);
        $name = trim((string) ($vendor->name ?? ''));
        $linked = $localByKey[$key] ?? [];
        $localId = count($linked) === 1 ? (string) $linked[0] : null;
        $normalizedCode = strtoupper($code);
        $matches = $localByCode[$normalizedCode] ?? [];
        if ($linked === [] && $remoteCodeCounts[$normalizedCode] === 1 && count($matches) === 1) {
            // Master Data treats generated seed IDs as placeholders until a real Intacct key is saved.
            $stored = trim((string) $matches[0]['INTACCT_VENDOR_ID']);
            if ($stored === '' || (!isset($remoteKeys[$stored]) && preg_match('/^INTACCT-VENDOR-[0-9]+$/iD', $stored))) {
                $localId = (string) $matches[0]['VENDOR_ID'];
            }
        }
        $options[] = ['vendorId' => $localId, 'code' => $code, 'name' => $name];
    }
    usort($options, static fn (array $a, array $b) => strnatcasecmp($a['name'], $b['name'])
        ?: strnatcasecmp($a['code'], $b['code']));
    return $options;
}
