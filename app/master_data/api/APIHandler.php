<?php
declare(strict_types=1);

require_once __DIR__ . '/../services/IntacctMasterDataService.php';
require_once __DIR__ . '/../services/IntacctPaymentTermService.php';

final class APIHandler
{
    /** @return array{int, array} HTTP status and JSON response body. */
    public static function handle(string $method, string $path, ?array $user): array
    {
        if ($user === null) {
            return [401, ['error' => 'Sign in first.']];
        }
        try {
            return self::dispatch($method, $path, $user);
        } catch (MasterDataValidationException $exception) {
            return [422, ['error' => $exception->getMessage()]];
        } catch (MasterDataNotFoundException $exception) {
            return [404, ['error' => $exception->getMessage()]];
        } catch (MasterDataConflictException $exception) {
            return [409, ['error' => $exception->getMessage()]];
        } catch (MasterDataMalformedRequestException $exception) {
            return [400, ['error' => $exception->getMessage()]];
        } catch (IntacctPaymentTermsUnavailableException $exception) {
            return [503, ['error' => $exception->getMessage()]];
        } catch (IntacctException $exception) {
            $status = match ($exception->httpStatus) {
                404 => 404,
                400, 422 => 422,
                409 => 409,
                default => 503,
            };
            return [$status, ['error' => $exception->getMessage()]];
        }
    }

    private static function dispatch(string $method, string $path, array $user): array
    {
        if ($path === 'master_data/vendors/payment_terms') {
            if ($method !== 'GET') { return [405, ['error' => 'Method not allowed.']]; }
            if (!intelliFlowCan($user, 'vendors', 'create')) { return [403, ['error' => 'You do not have permission to create vendors.']]; }
            session_write_close();
            $terms = (new IntacctPaymentTermService())->listTerms();
            return [200, ['success' => true, 'data' => $terms]];
        }
        if (preg_match('#^master_data/vendors$#D', $path) && $method === 'GET') {
            if (!intelliFlowCan($user, 'vendors', 'read')) { return [403, ['error' => 'You do not have permission to read vendors.']]; }
            $search = isset($_GET['search']) && is_string($_GET['search']) ? $_GET['search'] : null;
            $status = isset($_GET['status']) && is_string($_GET['status']) ? $_GET['status'] : null;
            $refresh = ($_GET['refresh'] ?? null) === '1';
            return [200, ['success' => true] + self::intacctService($user)->listVendors($search, $status, $refresh)];
        }
        if (preg_match('#^master_data/vendors/([1-9][0-9]{0,11})/sync$#D', $path, $match)) {
            if ($method !== 'POST') { return [405, ['error' => 'Method not allowed.']]; }
            if (!intelliFlowCan($user, 'vendors', 'create') || !intelliFlowCan($user, 'vendors', 'read')) {
                return [403, ['error' => 'You need vendor read and create permissions to synchronize vendors.']];
            }
            if (!intelliFlowValidCsrf($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null)) { return [403, ['error' => 'Invalid CSRF token.']]; }
            $record = self::intacctService($user)->syncVendor((int) $match[1]);
            return [200, ['success' => true, 'data' => $record]];
        }
        if (preg_match('#^master_data/vendors/([A-Za-z0-9_-]{1,50})$#D', $path, $match) && $method === 'GET') {
            if (!intelliFlowCan($user, 'vendors', 'read')) { return [403, ['error' => 'You do not have permission to read vendors.']]; }
            $source = $_GET['source'] ?? 'oracle';
            if ($source === 'intacct') {
                $record = self::intacctService($user)->getVendor($match[1]);
            } elseif ($source === 'oracle' && preg_match('/\A[1-9][0-9]{0,11}\z/', $match[1])) {
                $record = intelliFlowMasterDataService()->getVendor((int) $match[1]);
            } else {
                throw new MasterDataValidationException('Provide a valid vendor identifier and source.');
            }
            return [200, ['success' => true, 'data' => $record]];
        }
        if (preg_match('#^master_data/gl_accounts$#D', $path) && $method === 'GET') {
            if (!intelliFlowCan($user, 'gl_accounts', 'read')) { return [403, ['error' => 'You do not have permission to read GL accounts.']]; }
            $search = isset($_GET['search']) && is_string($_GET['search']) ? $_GET['search'] : null;
            $active = isset($_GET['active']) && is_string($_GET['active']) ? $_GET['active'] : null;
            $accountType = $_GET['accountType'] ?? null;
            $normalBalance = $_GET['normalBalance'] ?? null;
            $closingType = $_GET['closingType'] ?? null;
            if (($accountType !== null && !is_string($accountType))
                || ($normalBalance !== null && !is_string($normalBalance))
                || ($closingType !== null && !is_string($closingType))) {
                throw new MasterDataValidationException('GL-account filters must be strings.');
            }
            $refresh = ($_GET['refresh'] ?? null) === '1';
            return [200, ['success' => true, 'data' => self::intacctService($user)->listGLAccounts(
                $search, $active, $refresh, $accountType, $normalBalance, $closingType
            )]];
        }
        if (preg_match('#^master_data/gl_accounts/([A-Za-z0-9_-]{1,50})$#D', $path, $match) && $method === 'GET') {
            if (!intelliFlowCan($user, 'gl_accounts', 'read')) { return [403, ['error' => 'You do not have permission to read GL accounts.']]; }
            return [200, ['success' => true, 'data' => self::intacctService($user)->getGLAccount($match[1])]];
        }
        if ($method === 'POST' && $path === 'master_data/vendors') {
            if (!intelliFlowCan($user, 'vendors', 'create')) { return [403, ['error' => 'You do not have permission to create vendors.']]; }
            if (!intelliFlowValidCsrf($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null)) { return [403, ['error' => 'Invalid CSRF token.']]; }
            $record = intelliFlowMasterDataService()->createVendor(self::readBody());
            return [201, intelliFlowCan($user, 'vendors', 'read')
                ? ['success' => true, 'data' => $record] : ['success' => true, 'message' => 'Vendor created.']];
        }
        if (preg_match('#^master_data/(vendors|gl_accounts)(?:/[A-Za-z0-9_-]{1,50})?$#D', $path)) {
            return [405, ['error' => 'Method not allowed.']];
        }
        return [404, ['error' => 'Endpoint not found.']];
    }

    private static function readBody(): array
    {
        $raw = file_get_contents('php://input');
        try { $decoded = json_decode($raw === false ? '' : $raw, false, 512, JSON_THROW_ON_ERROR); }
        catch (JsonException $exception) { throw new MasterDataMalformedRequestException('Provide valid JSON.'); }
        if (!$decoded instanceof stdClass) {
            throw new MasterDataValidationException('Provide a JSON object.');
        }
        return get_object_vars($decoded);
    }

    private static function intacctService(array $user): IntacctMasterDataService
    {
        return new IntacctMasterDataService(intelliFlowMasterDataService(), new IntacctClient((int) $user['id']));
    }
}
