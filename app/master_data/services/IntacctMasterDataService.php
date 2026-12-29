<?php
declare(strict_types=1);

require_once __DIR__ . '/../api/IntacctClient.php';
require_once __DIR__ . '/conversion.php';

final class IntacctMasterDataService
{
    private const VENDOR = 'accounts-payable/vendor';
    private const VENDOR_FIELDS = [
        'key', 'id', 'name', 'contacts.default.email1', 'contacts.default.phone1',
        'term.id', 'currency', 'status',
    ];
    private const ACCOUNT = 'general-ledger/account';
    private const ACCOUNT_FIELDS = ['key', 'id', 'name', 'accountType', 'normalBalance', 'closingType', 'status', 'href'];
    private const SUCCESS = 'Success';
    private const FAILURE = 'Vendor synchronization failed';
    private const PENDING = 'PENDING: Sage Intacct synchronization is awaiting confirmation.';
    private const UNCERTAIN = 'ERROR [RECONCILIATION_REQUIRED]: ';

    public function __construct(private MasterDataService $oracle, private IntacctClient $intacct) {}

    public function listVendors(?string $search, ?string $status, bool $refresh = false): array
    {
        $status = $status === null ? null : strtoupper(trim($status));
        $this->validateSearch($search);
        if ($status !== null && !in_array($status, ['ACTIVE', 'ACTIVE_NON_POSTING', 'INACTIVE'], true)) {
            throw new MasterDataValidationException('Vendor status must be ACTIVE, ACTIVE_NON_POSTING, or INACTIVE.');
        }

        $locals = $this->oracle->listVendors();
        $warning = null;
        $available = true;
        try {
            $remote = $this->intacct->queryForListing(self::VENDOR, self::VENDOR_FIELDS, $refresh);
        } catch (IntacctException $error) {
            $remote = [];
            $available = false;
            $warning = 'Sage Intacct vendors could not be loaded. Showing Oracle vendors. ' . $error->getMessage();
        }

        $rows = [];
        $linked = [];
        $remoteById = $this->byBusinessId($remote);
        $verificationDeadline = microtime(true) + 8;
        // Give an existing verified key priority over business-ID matches.
        foreach ($locals as $local) {
            $key = $this->storedKey($local);
            if ($key !== null && isset($remote[$key])) {
                $linked[$key] = $local;
            }
        }
        foreach ($locals as $local) {
            $stored = $this->storedKey($local);
            if ($stored !== null && isset($remote[$stored])) { continue; }

            $matches = $remoteById[$this->identity($local['code'])] ?? [];
            if (count($matches) === 1 && !isset($linked[$matches[0]])) {
                $key = $matches[0];
                if ($stored !== null && IntacctClient::validKey($stored)) {
                    try {
                        $remote[$stored] = $this->intacct->get(self::VENDOR, $stored, $verificationDeadline);
                        $linked[$stored] = $local;
                        continue;
                    } catch (IntacctException $error) {
                        if ($error->httpStatus !== 404) {
                            $warning ??= 'A saved Sage Intacct vendor key could not be verified. ' . $error->getMessage();
                            $local['source'] = 'oracle';
                            $local['can_sync'] = false;
                            $rows[] = $local;
                            continue;
                        }
                    }
                }
                try {
                    $linked[$key] = $this->reconcile($local, $remote[$key], true);
                } catch (MasterDataConflictException $error) {
                    $linked[$key] = $local;
                    $warning ??= 'An existing Sage Intacct vendor could not be linked in Oracle. ' . $error->getMessage();
                }
                continue;
            }
            $local['source'] = 'oracle';
            $local['can_sync'] = $available && $stored === null && $matches === [];
            $rows[] = $local;
        }
        foreach ($remote as $key => $record) {
            $rows[] = $this->vendorRow($record, $linked[$key]['comments'] ?? null);
        }
        $rows = array_values(array_filter($rows, fn (array $row) =>
            ($status === null || $this->status($row['status']) === $status)
            && $this->matchesSearch($search, $row['code'], $row['name'])));
        usort($rows, static fn (array $a, array $b) => strnatcasecmp($a['code'], $b['code'])
            ?: strcmp($a['source'], $b['source']) ?: strcmp((string) $a['id'], (string) $b['id']));
        return ['data' => $rows] + ($warning === null ? [] : ['warning' => $warning]);
    }

    public function getVendor(string $key): array
    {
        $record = $this->intacct->get(self::VENDOR, $key);
        $comments = $this->oracle->getVendorCommentsByIntacctKey((string) $record->key);
        return $this->vendorRow($record, $this->intacct->publicDetails($comments))
            + ['details' => $this->intacct->publicDetails($record)];
    }

    public function listGLAccounts(
        ?string $search,
        ?string $active,
        bool $refresh = false,
        ?string $accountType = null,
        ?string $normalBalance = null,
        ?string $closingType = null
    ): array {
        $this->validateSearch($search);
        $active = $active === null ? null : strtoupper(trim($active));
        if ($active !== null && !in_array($active, ['Y', 'N'], true)) {
            throw new MasterDataValidationException('GL-account active value must be Y or N.');
        }
        $accountType = $accountType === null ? null : trim($accountType);
        $normalBalance = $normalBalance === null ? null : trim($normalBalance);
        $closingType = $closingType === null ? null : trim($closingType);
        $accountType = $accountType === '' ? null : $accountType;
        $normalBalance = $normalBalance === '' ? null : $normalBalance;
        $closingType = $closingType === '' ? null : $closingType;
        if ($accountType !== null && !in_array($accountType, ['balanceSheet', 'incomeStatement'], true)) {
            throw new MasterDataValidationException('GL-account accountType must be balanceSheet or incomeStatement.');
        }
        if ($normalBalance !== null && !in_array($normalBalance, ['debit', 'credit'], true)) {
            throw new MasterDataValidationException('GL-account normalBalance must be debit or credit.');
        }
        if ($closingType !== null && !in_array($closingType, ['non-closing account', 'closing account'], true)) {
            throw new MasterDataValidationException('GL-account closingType must be non-closing account or closing account.');
        }
        $rows = [];
        foreach ($this->intacct->queryForListing(
            self::ACCOUNT,
            self::ACCOUNT_FIELDS,
            $refresh
        ) as $record) {
            $row = $this->accountRow($record);
            if (($active === null || $row['active'] === ($active === 'Y'))
                && ($accountType === null || $row['accountType'] === $accountType)
                && ($normalBalance === null || $row['normalBalance'] === $normalBalance)
                && ($closingType === null || $row['closingType'] === $closingType)
                && $this->matchesSearch($search, $row['number'], $row['name'])) {
                $rows[] = $row;
            }
        }
        usort($rows, static fn (array $a, array $b) => strnatcasecmp($a['number'], $b['number'])
            ?: strcmp($a['id'], $b['id']));
        return $rows;
    }

    public function getGLAccount(string $key): array
    {
        $record = $this->intacct->get(self::ACCOUNT, $key);
        return $this->accountRow($record) + ['details' => $this->intacct->publicDetails($record)];
    }

    /**
     * Sage Intacct status (ACTIVE, ACTIVE_NON_POSTING or INACTIVE) per GL account key; null when the key does not exist.
     * $live reads each key from Sage Intacct; otherwise the cached account list is used.
     *
     * @param list<string> $keys
     * @return array<string, ?string>
     */
    public function glAccountStatuses(array $keys, bool $live): array
    {
        return $this->statusesByKey(self::ACCOUNT, self::ACCOUNT_FIELDS, $keys, $live);
    }

    /**
     * Same as glAccountStatuses() for vendors.
     *
     * @param list<string> $keys
     * @return array<string, ?string>
     */
    public function vendorStatuses(array $keys, bool $live): array
    {
        return $this->statusesByKey(self::VENDOR, self::VENDOR_FIELDS, $keys, $live);
    }

    private function statusesByKey(string $object, array $fields, array $keys, bool $live): array
    {
        $keys = array_values(array_unique(array_map('strval', $keys)));
        $statuses = [];
        $listing = $live || $keys === [] ? [] : $this->intacct->queryForListing($object, $fields, false);
        foreach ($keys as $key) {
            $record = null;
            if ($live && IntacctClient::validKey($key)) {
                try {
                    $record = $this->intacct->get($object, $key);
                } catch (IntacctException $error) {
                    if ($error->httpStatus !== 404) { throw $error; }
                }
            } elseif (!$live) {
                $record = $listing[$key] ?? null;
            }
            $statuses[$key] = $record === null ? null
                : $this->status($this->text($this->intacct->publicDetails($record)->status ?? null));
        }
        return $statuses;
    }

    public function syncVendor(int $id): array
    {
        $vendor = $this->oracle->getVendor($id);
        try {
            $existing = $this->findExisting($vendor);
            if ($existing !== null) {
                $this->intacct->invalidateQueryCache(self::VENDOR, self::VENDOR_FIELDS);
                $local = $this->reconcile($vendor, $existing);
                return $this->vendorRow($existing, $local['comments']);
            }
            if ($this->awaitingConfirmation($vendor)) {
                throw new MasterDataConflictException('The previous request still needs reconciliation. Check Sage Intacct for this vendor before another creation can be attempted.');
            }
            if ($this->storedKey($vendor) !== null) {
                throw new MasterDataConflictException('The saved Sage Intacct key could not be verified. Review the existing link before syncing.');
            }
            $payload = IntacctVendorConverter::convertOracleVendorToIntacct($vendor);
        } catch (IntacctException $error) {
            $failure = $this->awaitingConfirmation($vendor)
                ? $this->commentText($error->responseMessage ?? '')
                : $this->saveFailure($vendor, $error->responseMessage);
            throw new IntacctException($failure, $error->httpStatus);
        } catch (MasterDataValidationException | MasterDataConflictException $error) {
            if (!$this->awaitingConfirmation($vendor)) {
                $this->saveFailure($vendor, $error->getMessage());
            }
            throw $error;
        }

        // Persist the claim before the remote write. A crash or ambiguous response leaves it in place.
        try {
            $claimed = $this->oracle->saveVendorSync($vendor, $vendor['intacct_vendor_id'], self::PENDING);
        } catch (Throwable $error) {
            error_log('Oracle could not record the Sage Intacct synchronization attempt.');
            throw new IntacctException('Oracle could not record the synchronization attempt. Try again.');
        }
        if (!$claimed) {
            throw new MasterDataConflictException('The vendor changed while synchronization was being prepared. Refresh the list.');
        }
        $vendor['comments'] = self::PENDING;

        try {
            $record = $this->intacct->createVendor($payload, bin2hex(random_bytes(16)));
            if ($this->identity((string) $record->id) !== $this->identity($vendor['code'])) {
                throw new IntacctException('Sage Intacct returned a different vendor ID after creation.', 0, true);
            }
        } catch (IntacctException $error) {
            if (!$error->createSent || in_array($error->httpStatus, [400, 401, 403, 404, 422], true)) {
                $failure = $this->saveFailure($vendor, $error->responseMessage);
                throw new IntacctException($failure, $error->httpStatus);
            }
            try {
                $record = $this->findExisting($vendor);
            } catch (IntacctException | MasterDataConflictException $ignored) {
                $record = null;
            }
            if ($record === null) {
                // Keep the pending claim until a subsequent lookup can verify the remote outcome.
                throw new MasterDataConflictException($this->commentText($error->responseMessage ?? ''));
            }
        }

        $this->intacct->invalidateQueryCache(self::VENDOR, self::VENDOR_FIELDS);
        $local = $this->reconcile($vendor, $record);
        // The create response can contain identity fields only. Use the submitted fields until the list reloads.
        $record = (object) (get_object_vars($record) + $payload);
        return $this->vendorRow($record, $local['comments']);
    }

    private function queryVendors(): array
    {
        return $this->intacct->query(self::VENDOR, self::VENDOR_FIELDS);
    }

    private function byBusinessId(array $records): array
    {
        $byId = [];
        foreach ($records as $record) {
            $byId[$this->identity((string) $record->id)][] = (string) $record->key;
        }
        return $byId;
    }

    private function findExisting(array $vendor): ?object
    {
        $key = $this->storedKey($vendor);
        if ($key !== null && IntacctClient::validKey($key)) {
            try {
                return $this->intacct->get(self::VENDOR, $key);
            } catch (IntacctException $error) {
                if ($error->httpStatus !== 404) { throw $error; }
            }
        }
        $records = $this->queryVendors();
        $matches = $this->byBusinessId($records)[$this->identity($vendor['code'])] ?? [];
        if (count($matches) > 1) {
            throw new MasterDataConflictException('Multiple Sage Intacct vendors match this vendor code.');
        }
        return $matches === [] ? null : $records[$matches[0]];
    }

    private function storedKey(array $vendor): ?string
    {
        $key = $vendor['intacct_vendor_id'];
        return $key === null || preg_match('/\AINTACCT-VENDOR-[0-9]+\z/i', $key) ? null : $key;
    }

    private function awaitingConfirmation(array $vendor): bool
    {
        return $vendor['comments'] === self::PENDING || str_starts_with($vendor['comments'] ?? '', self::UNCERTAIN);
    }

    private function reconcile(array $vendor, object $record, bool $passive = false): array
    {
        $key = (string) $record->key;
        if ($vendor['intacct_vendor_id'] === $key
            && ($vendor['comments'] === self::SUCCESS || ($passive && !$this->awaitingConfirmation($vendor)))) {
            return $vendor;
        }
        $comments = $passive && !$this->awaitingConfirmation($vendor) ? $vendor['comments'] : self::SUCCESS;
        for ($attempt = 0; $attempt < 2; $attempt++) {
            try {
                if ($this->oracle->saveVendorSync($vendor, $key, $comments)) {
                    $vendor['intacct_vendor_id'] = $key;
                    $vendor['comments'] = $comments;
                    return $vendor;
                }
                $current = $this->oracle->getVendor($vendor['id']);
                if ($current['intacct_vendor_id'] === $key
                    && ($current['comments'] === self::SUCCESS || ($passive && !$this->awaitingConfirmation($current)))) {
                    return $current;
                }
                break;
            } catch (Throwable $error) {
                // The remote identity is known. Retry the Oracle write only.
                error_log('Oracle could not save a verified Sage Intacct vendor link.');
            }
        }
        throw new MasterDataConflictException('The vendor exists in Sage Intacct, but its Oracle link could not be saved. Refresh to reconcile the existing record.');
    }

    private function saveFailure(array $vendor, ?string $message): string
    {
        $message = $this->commentText($message ?? '');
        try {
            $this->oracle->saveVendorSync($vendor, $vendor['intacct_vendor_id'], $message);
        } catch (Throwable $error) {
            error_log('Oracle could not save a Sage Intacct vendor synchronization error.');
            $message .= ' The error could not be saved in Oracle.';
        }
        return $message;
    }

    private function commentText(string $message): string
    {
        $message = trim(preg_replace('/(?!\n)[\p{Cc}\p{Cf}]/u', '', $message) ?? $message);
        preg_match('/\A[\s\S]{0,2000}/u', $message, $match);
        $message = substr($match[0] ?? '', 0, 4000);
        while (preg_match('//u', $message) !== 1) {
            $message = substr($message, 0, -1);
        }
        return $message === '' ? self::FAILURE : $message;
    }

    private function vendorRow(object $record, ?string $comments): array
    {
        $safe = $this->intacct->publicDetails($record);
        $default = $safe->contacts->default ?? null;
        return [
            'id' => (string) $record->key,
            'code' => (string) ($safe->id ?? ''),
            'name' => $this->text($safe->name ?? null),
            'email_address' => $this->text($safe->{'contacts.default.email1'} ?? $default->email1 ?? null),
            'phone_number' => $this->text($safe->{'contacts.default.phone1'} ?? $default->phone1 ?? null),
            'payment_term_code' => $this->text($safe->{'term.id'} ?? $safe->term->id ?? null),
            'currency_code' => $this->text($safe->currency ?? null),
            'status' => $this->status($this->text($safe->status ?? null)),
            'intacct_vendor_id' => (string) $record->key,
            'href' => $this->href($safe, self::VENDOR),
            'source' => 'intacct',
            'comments' => $comments,
            'can_sync' => false,
        ];
    }

    private function accountRow(object $record): array
    {
        $safe = $this->intacct->publicDetails($record);
        $status = $this->status($this->text($safe->status ?? null));
        return [
            'id' => (string) $record->key,
            'number' => (string) ($safe->id ?? ''),
            'name' => $this->text($safe->name ?? null),
            'account_type' => $this->text($safe->accountType ?? null),
            'accountType' => $this->text($safe->accountType ?? null),
            'normalBalance' => $this->text($safe->normalBalance ?? null),
            'closingType' => $this->text($safe->closingType ?? null),
            'intacct_gl_account_id' => (string) $record->key,
            'status' => $status,
            'active' => in_array($status, ['ACTIVE', 'ACTIVE_NON_POSTING'], true),
            'href' => $this->href($safe, self::ACCOUNT),
            'source' => 'intacct',
        ];
    }

    private function href(object $record, string $object): string
    {
        $path = '/objects/' . $object . '/' . rawurlencode((string) ($record->key ?? ''));
        return ($record->href ?? null) === $path ? $record->href : $path;
    }

    private function text($value): ?string
    {
        return is_string($value) || is_int($value) ? (string) $value : null;
    }

    private function status(?string $status): string
    {
        return match (strtolower(preg_replace('/[^a-z0-9]/i', '', $status ?? ''))) {
            'a', 'active' => 'ACTIVE',
            'n', 'activenonpost', 'activenonposting', 'nonposting', 'onhold' => 'ACTIVE_NON_POSTING',
            'i', 'inactive' => 'INACTIVE',
            default => $status ?? '',
        };
    }

    private function identity(string $id): string
    {
        return function_exists('mb_strtolower') ? mb_strtolower(trim($id), 'UTF-8') : strtolower(trim($id));
    }

    private function validateSearch(?string $search): void
    {
        if ($search !== null && preg_match('/\A[\s\S]{0,100}\z/u', trim($search)) !== 1) {
            throw new MasterDataValidationException('Search must contain 100 or fewer valid UTF-8 characters.');
        }
    }

    private function matchesSearch(?string $search, string $id, ?string $name): bool
    {
        $search = $this->identity($search ?? '');
        return str_contains($this->identity($id), $search) || str_contains($this->identity($name ?? ''), $search);
    }
}
