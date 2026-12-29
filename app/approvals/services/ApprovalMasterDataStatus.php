<?php
/**
 * Purpose: Reads whether an invoice's vendor and GL accounts are active in Sage Intacct, the source of truth for master data.
 *
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */
declare(strict_types=1);

/** Sage Intacct could not answer, so activity is unknown. */
final class ApprovalMasterDataUnavailableException extends RuntimeException {}

/** Statuses are ACTIVE, ACTIVE_NON_POSTING or INACTIVE; null means the key does not exist in Sage Intacct. */
interface ApprovalMasterData
{
    /**
     * @param list<string> $keys Sage Intacct keys (GL_ACCOUNTS.INTACCT_GL_ACCOUNT_ID).
     * @return array<string, ?string>
     * @throws ApprovalMasterDataUnavailableException
     */
    public function glAccountStatuses(array $keys, bool $live): array;

    /**
     * @param list<string> $keys Sage Intacct keys (VENDORS.INTACCT_VENDOR_ID).
     * @return array<string, ?string>
     * @throws ApprovalMasterDataUnavailableException
     */
    public function vendorStatuses(array $keys, bool $live): array;
}

/** Calls the master data service in-process with the signed-in user's Sage Intacct session. */
final class IntacctApprovalMasterData implements ApprovalMasterData
{
    private ?IntacctMasterDataService $service = null;

    public function glAccountStatuses(array $keys, bool $live): array
    {
        return $this->ask(fn (IntacctMasterDataService $service): array => $service->glAccountStatuses($keys, $live));
    }

    public function vendorStatuses(array $keys, bool $live): array
    {
        return $this->ask(fn (IntacctMasterDataService $service): array => $service->vendorStatuses($keys, $live));
    }

    private function ask(callable $query): array
    {
        try {
            return $query($this->service());
        } catch (IntacctException $error) {
            throw new ApprovalMasterDataUnavailableException($error->getMessage());
        }
    }

    private function service(): IntacctMasterDataService
    {
        if ($this->service === null) {
            require_once dirname(__DIR__, 2) . '/master_data/services/IntacctMasterDataService.php';
            $userId = (int) ($_SESSION['user_id'] ?? 0);
            $this->service = new IntacctMasterDataService(intelliFlowMasterDataService(), new IntacctClient($userId));
        }
        return $this->service;
    }
}

/** Looks up statuses once per request and remembers the first failure so screens can show a single notice. */
final class ApprovalMasterDataStatus
{
    private ?string $error = null;

    public function __construct(private ?ApprovalMasterData $source = null)
    {
    }

    /** GL accounts count as active while posting is allowed or restricted. */
    public static function glActive(?string $status): bool
    {
        return in_array($status, ['ACTIVE', 'ACTIVE_NON_POSTING'], true);
    }

    /** Vendors must be fully active to be approved. */
    public static function vendorActive(?string $status): bool
    {
        return $status === 'ACTIVE';
    }

    /** Why the last lookup failed, or null when every lookup worked. */
    public function error(): ?string
    {
        return $this->error;
    }

    /** Sample data uses INTACCT-VENDOR-n placeholders; they are not real Sage Intacct keys, like in master data. */
    public static function vendorKey(?string $key): string
    {
        $key = trim((string) $key);
        return preg_match('/\AINTACCT-VENDOR-[0-9]+\z/i', $key) === 1 ? '' : $key;
    }

    /**
     * Vendor and GL account activity for each invoice, read from the cached Sage Intacct lists.
     * bad_lines counts coded lines whose account is not linked, not found or not active; all of them while Sage Intacct is unavailable.
     *
     * @param OracleDatabase|object $db
     * @param list<int> $invoiceIds
     * @return array<int, array{vendor_status: string, vendor_ok: ?bool, coded_lines: int, bad_lines: int, gl_status: ?string}>
     */
    public function summarize($db, array $invoiceIds): array
    {
        $invoiceIds = array_values(array_unique(array_filter(array_map('intval', $invoiceIds), static fn (int $id): bool => $id > 0)));
        $lines = [];
        $vendors = [];
        foreach (array_chunk($invoiceIds, 500) as $chunk) {
            $in = implode(',', $chunk);
            foreach ($db->select(
                'SELECT ii.INVOICE_ID AS INVOICE_ID, ga.INTACCT_GL_ACCOUNT_ID AS GL_KEY FROM INVOICE_ITEMS ii '
                . 'LEFT JOIN GL_ACCOUNTS ga ON ga.GL_ACCOUNT_ID = ii.GL_ACCOUNT_ID '
                . 'WHERE ii.GL_ACCOUNT_ID IS NOT NULL AND ii.INVOICE_ID IN (' . $in . ')'
            ) as $row) {
                $lines[(int) $row['INVOICE_ID']][] = trim((string) ($row['GL_KEY'] ?? ''));
            }
            foreach ($db->select(
                'SELECT i.INVOICE_ID AS INVOICE_ID, v.INTACCT_VENDOR_ID AS VENDOR_KEY FROM INVOICES i '
                . 'JOIN VENDORS v ON v.VENDOR_ID = i.VENDOR_ID WHERE i.INVOICE_ID IN (' . $in . ')'
            ) as $row) {
                $vendors[(int) $row['INVOICE_ID']] = self::vendorKey($row['VENDOR_KEY'] ?? null);
            }
        }
        $glStatuses = $this->glStatuses(array_merge([], ...array_values($lines)));
        $vendorStatuses = $this->vendorStatuses(array_values($vendors));
        $unavailable = $this->error !== null;

        $summary = [];
        foreach ($invoiceIds as $id) {
            $keys = $lines[$id] ?? [];
            $bad = 0;
            foreach ($keys as $key) {
                if ($unavailable || $key === '' || !self::glActive($glStatuses[$key] ?? null)) {
                    $bad++;
                }
            }
            $vendorKey = $vendors[$id] ?? '';
            $vendorStatus = $vendorKey === '' ? null : ($vendorStatuses[$vendorKey] ?? null);
            if ($unavailable && $vendorKey !== '') {
                [$label, $ok] = ['Unavailable', null];
            } elseif ($vendorKey === '') {
                [$label, $ok] = ['Not linked', false];
            } elseif ($vendorStatus === null) {
                [$label, $ok] = ['Not found', false];
            } else {
                $active = self::vendorActive($vendorStatus);
                [$label, $ok] = [$active ? 'Active' : ($vendorStatus === 'INACTIVE' ? 'Inactive' : 'Not active'), $active];
            }
            $summary[$id] = [
                'vendor_status' => $label,
                'vendor_ok' => $ok,
                'coded_lines' => count($keys),
                'bad_lines' => $bad,
                'gl_status' => $keys === [] ? null : ($unavailable ? 'Unavailable' : ($bad === 0 ? 'Active' : 'Inactive')),
            ];
        }
        return $summary;
    }

    /**
     * @param list<string> $keys
     * @return array<string, ?string> Empty when Sage Intacct is unavailable; check error().
     */
    public function glStatuses(array $keys): array
    {
        return $this->lookup($keys, fn (ApprovalMasterData $source, array $found): array => $source->glAccountStatuses($found, false));
    }

    /**
     * @param list<string> $keys
     * @return array<string, ?string> Empty when Sage Intacct is unavailable; check error().
     */
    public function vendorStatuses(array $keys): array
    {
        return $this->lookup($keys, fn (ApprovalMasterData $source, array $found): array => $source->vendorStatuses($found, false));
    }

    private function lookup(array $keys, callable $query): array
    {
        $keys = array_values(array_unique(array_filter(array_map('strval', $keys), static fn (string $key): bool => trim($key) !== '')));
        if ($keys === [] || $this->error !== null) {
            return [];
        }
        try {
            return $query($this->source ??= new IntacctApprovalMasterData(), $keys);
        } catch (ApprovalMasterDataUnavailableException $error) {
            $this->error = 'Sage Intacct could not be checked, so vendor and GL account status is unknown. ' . $error->getMessage();
            return [];
        }
    }
}
