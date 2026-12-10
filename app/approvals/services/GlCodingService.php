<?php
/**
 * Purpose: Saves GL account coding on invoice lines for the invoice creator while the invoice is EXTRACTED or REJECTED.
 *
 * @author    Pinaki Das <pinaki.das@sage.com>
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/GlCodingValidator.php';

final class GlCodingService
{
    private const EDITABLE_STATUSES = ['EXTRACTED', 'REJECTED'];

    /** @param OracleDatabase|object $db Any adapter with the OracleDatabase method set. */
    public function __construct(private $db)
    {
    }

    public static function isEditable(string $status): bool
    {
        return in_array($status, self::EDITABLE_STATUSES, true);
    }

    /** @return list<array{id:int, number:string, name:string}> */
    public function activeAccounts(): array
    {
        $rows = $this->db->select("SELECT GL_ACCOUNT_ID, ACCOUNT_NUMBER, ACCOUNT_NAME FROM GL_ACCOUNTS WHERE IS_ACTIVE = 'Y' ORDER BY ACCOUNT_NUMBER");
        return array_map(static fn (array $row): array => [
            'id' => (int) $row['GL_ACCOUNT_ID'],
            'number' => $row['ACCOUNT_NUMBER'],
            'name' => $row['ACCOUNT_NAME'],
        ], $rows);
    }

    /**
     * Updates only INVOICE_ITEMS.GL_ACCOUNT_ID; an audit row is not written because GL edits are not approval actions.
     *
     * @param array<int|string, mixed> $selection Posted line item ID => GL account ID ('' clears the line).
     * @return array{ok: bool, code: string, message: string, warnings: list<string>}
     */
    public function save(array $user, int $invoiceId, array $selection): array
    {
        $requested = [];
        foreach ($selection as $itemId => $accountId) {
            $item = filter_var($itemId, FILTER_VALIDATE_INT);
            $account = is_int($accountId) ? (string) $accountId : (is_string($accountId) ? trim($accountId) : null);
            if ($item === false || $item <= 0 || $account === null || ($account !== '' && !preg_match('/^[1-9][0-9]{0,11}$/D', $account))) {
                return $this->result(false, 'invalid', 'The submitted GL coding is not valid.');
            }
            $requested[$item] = $account === '' ? null : (int) $account;
        }
        if ($invoiceId <= 0) {
            return $this->result(false, 'not_found', 'Invoice not found.');
        }

        $this->db->beginTransaction();
        try {
            $invoice = $this->db->selectOne(
                'SELECT INVOICE_ID, STATUS, CREATED_BY FROM INVOICES WHERE INVOICE_ID = :id FOR UPDATE',
                ['id' => $invoiceId]
            );
            if ($invoice === null) {
                $this->db->rollback();
                return $this->result(false, 'not_found', 'Invoice not found.');
            }
            if ($invoice['CREATED_BY'] === null) {
                $this->db->rollback();
                return $this->result(false, 'legacy', 'Legacy invoices are read-only.');
            }
            if ((int) $invoice['CREATED_BY'] !== (int) $user['id']) {
                $this->db->rollback();
                return $this->result(false, 'not_owner', 'Only the creator of this invoice can change its GL coding.');
            }
            if (!self::isEditable((string) $invoice['STATUS'])) {
                $this->db->rollback();
                return $this->result(false, 'stale', 'Stale action: this invoice is now ' . $invoice['STATUS'] . ', so its GL coding can no longer be changed.');
            }

            $current = [];
            foreach ($this->db->select('SELECT INVOICE_ITEM_ID, GL_ACCOUNT_ID FROM INVOICE_ITEMS WHERE INVOICE_ID = :id', ['id' => $invoiceId]) as $line) {
                $current[(int) $line['INVOICE_ITEM_ID']] = $line['GL_ACCOUNT_ID'] === null ? null : (int) $line['GL_ACCOUNT_ID'];
            }

            $changes = [];
            foreach ($requested as $itemId => $accountId) {
                if (!array_key_exists($itemId, $current)) {
                    $this->db->rollback();
                    return $this->result(false, 'invalid', 'A submitted line does not belong to this invoice.');
                }
                if ($accountId === $current[$itemId]) {
                    continue;
                }
                if ($accountId !== null) {
                    $account = $this->db->selectOne('SELECT IS_ACTIVE FROM GL_ACCOUNTS WHERE GL_ACCOUNT_ID = :id', ['id' => $accountId]);
                    if ($account === null || $account['IS_ACTIVE'] !== 'Y') {
                        $this->db->rollback();
                        return $this->result(false, 'invalid', 'Choose an active GL account for every line you change.');
                    }
                }
                $changes[$itemId] = $accountId;
            }

            foreach ($changes as $itemId => $accountId) {
                $this->db->execute(
                    'UPDATE INVOICE_ITEMS SET GL_ACCOUNT_ID = :account, UPDATED_AT = SYSTIMESTAMP WHERE INVOICE_ITEM_ID = :item AND INVOICE_ID = :invoice',
                    ['account' => $accountId, 'item' => $itemId, 'invoice' => $invoiceId]
                );
            }
            $this->db->commit();
        } catch (Throwable $error) {
            try {
                $this->db->rollback();
            } catch (Throwable $ignored) {
                // No transaction was active, so there is nothing to undo.
            }
            error_log('GL coding save failed for invoice ' . $invoiceId . ' user ' . ($user['id'] ?? '?') . ': ' . $error->getMessage());
            return $this->result(false, 'error', 'The GL coding could not be saved and nothing was changed. Please try again.');
        }

        $warnings = array_map(
            static fn (array $issue): string => $issue['line_number'] === 0 ? $issue['error'] : 'Line ' . $issue['line_number'] . ': ' . $issue['error'],
            (new GlCodingValidator($this->db))->validate($invoiceId)
        );
        return $this->result(true, 'saved', 'GL coding saved (' . count($changes) . ' line' . (count($changes) === 1 ? '' : 's') . ' changed).', $warnings);
    }

    /** @param list<string> $warnings */
    private function result(bool $ok, string $code, string $message, array $warnings = []): array
    {
        return ['ok' => $ok, 'code' => $code, 'message' => $message, 'warnings' => $warnings];
    }
}
