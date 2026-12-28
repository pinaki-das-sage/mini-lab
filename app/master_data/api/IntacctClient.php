<?php
declare(strict_types=1);

require_once __DIR__ . '/IntacctTokenManager.php';
require_once __DIR__ . '/IntacctQueryCache.php';

final class IntacctException extends RuntimeException
{
    public function __construct(
        string $message,
        public int $httpStatus = 0,
        public bool $createSent = false,
        public ?string $responseMessage = null
    ) {
        parent::__construct($message);
    }
}

final class IntacctPaymentTermsUnavailableException extends RuntimeException {}

final class IntacctClient
{
    private const PAYMENT_TERMS_BASE_URL = 'https://api.intacct.com/ia/api/v1';

    private IntacctTokenManager $tokens;
    private string $baseUrl;

    public function __construct(int $userId)
    {
        $this->baseUrl = rtrim(intelliFlowEnv('INTACCT_BASE_URL'), '/');
        $this->tokens = new IntacctTokenManager($this->baseUrl, $userId);
    }

    public function queryForListing(string $object, array $fields, bool $refresh): array
    {
        // A cached query still requires the same authenticated Intacct context as a live query.
        $this->getValidAccessToken(microtime(true) + 15);
        return IntacctQueryCache::remember(
            $this->queryCacheKey($object, $fields),
            $refresh,
            fn () => $this->query($object, $fields),
            // Skip persistence if redaction detects sensitive fields or values in the reply.
            fn (array $records) => $this->publicDetails($records) == $records
        );
    }

    public function invalidateQueryCache(string $object, array $fields): void
    {
        IntacctQueryCache::invalidate($this->queryCacheKey($object, $fields));
    }

    private function queryCacheKey(string $object, array $fields): string
    {
        $grant = intelliFlowEnv('INTACCT_GRANT_TYPE', 'password');
        // The full configured Sage username includes the company and any entity context.
        return hash_hmac('sha256', json_encode([
            $this->baseUrl,
            intelliFlowEnv('INTACCT_USERNAME'),
            $grant,
            intelliFlowEnv('INTACCT_CLIENT_ID'),
            intelliFlowEnv('INTACCT_CLIENT_SECRET'),
            $grant === 'password' ? intelliFlowEnv('INTACCT_PASSWORD') : '',
            $grant === 'password' ? intelliFlowEnv('INTACCT_TOKEN_SCOPE') : '',
            $object,
            $fields,
        ], JSON_THROW_ON_ERROR), intelliFlowEnv('INTACCT_COOKIE_KEY'));
    }

    public static function validKey($key): bool
    {
        return (is_string($key) || is_int($key)) && preg_match('/\A[A-Za-z0-9_-]{1,50}\z/', (string) $key) === 1;
    }

    public function query(string $object, array $fields): array
    {
        $records = [];
        $start = 1;
        $deadline = microtime(true) + 30;
        do {
            $page = $this->authorizedRequest('POST', '/services/core/query', [
                'object' => $object,
                'fields' => $fields,
                'orderBy' => [['key' => 'asc']],
                'start' => $start,
                'size' => 1000,
            ], $deadline);
            $result = $page->{'ia::result'} ?? null;
            $meta = $page->{'ia::meta'} ?? null;
            if (!is_array($result) || !is_object($meta) || !property_exists($meta, 'next')) {
                throw new IntacctException('Sage Intacct returned an invalid query page.');
            }
            foreach ($result as $record) {
                $record = $this->validateRecord($record);
                $key = (string) $record->key;
                if (isset($records[$key]) && (string) $records[$key]->id !== (string) $record->id) {
                    throw new IntacctException('Sage Intacct returned conflicting record identities.');
                }
                $records[$key] = $record;
            }
            $next = $meta->next;
            if ($next !== null && $next !== 0 && (!is_int($next) || $next <= $start || $result === [])) {
                throw new IntacctException('Sage Intacct returned invalid query pagination.');
            }
            $start = $next;
        } while ($start !== null && $start !== 0);

        return $records;
    }

    /** @return iterable<mixed> */
    public static function queryPaymentTerms(array $query): iterable
    {
        $deadline = microtime(true) + 20;
        $token = IntacctTokenManager::paymentTermsAccessToken(
            static fn (array $credentials) => self::postPaymentTerms('/oauth2/token', $credentials, $deadline)
        );
        $start = 1;
        do {
            $page = self::postPaymentTerms('/services/core/query', array_merge($query, [
                'start' => $start,
                'size' => 1000,
            ]), $deadline, $token);
            $records = $page->{'ia::result'} ?? null;
            $meta = $page->{'ia::meta'} ?? null;
            if (!is_array($records) || !is_object($meta) || !property_exists($meta, 'next')) {
                throw new IntacctPaymentTermsUnavailableException('Sage Intacct returned an invalid payment-term list.');
            }
            yield from $records;

            $next = $meta->next;
            if ($next !== null && $next !== 0 && (!is_int($next) || $next <= $start)) {
                throw new IntacctPaymentTermsUnavailableException('Sage Intacct returned invalid payment-term pagination.');
            }
            $start = $next;
        } while ($start !== null && $start !== 0);
    }

    public function get(string $object, string $key, ?float $deadline = null): object
    {
        if (!self::validKey($key)) {
            throw new MasterDataValidationException('Provide a valid Sage Intacct REST key.');
        }
        $response = $this->authorizedRequest('GET', '/objects/' . $object . '/' . rawurlencode($key),
            null, $deadline ?? microtime(true) + 15);
        $record = $this->validateRecord($response->{'ia::result'} ?? $response);
        if ((string) $record->key !== $key) {
            throw new IntacctException('Sage Intacct returned a different record key.');
        }
        return $record;
    }

    public function createVendor(array $payload, string $idempotencyKey): object
    {
        $response = $this->authorizedRequest('POST', '/objects/accounts-payable/vendor',
            $payload, microtime(true) + 15, $idempotencyKey);
        try {
            return $this->validateRecord($response->{'ia::result'} ?? $response);
        } catch (IntacctException $error) {
            throw new IntacctException($error->getMessage(), 0, true);
        }
    }

    public function publicDetails($value)
    {
        if (is_object($value)) {
            $safe = new stdClass();
            foreach (get_object_vars($value) as $name => $child) {
                if (!preg_match('/authorization|accesstoken|refreshtoken|password|clientsecret/i',
                    str_replace(['_', '-', ' '], '', $name))) {
                    $safe->{$this->tokens->redact($name)} = $this->publicDetails($child);
                }
            }
            return $safe;
        }
        if (is_array($value)) {
            return array_map([$this, 'publicDetails'], $value);
        }
        return is_string($value) ? $this->tokens->redact($value) : $value;
    }

    private function validateRecord($record): object
    {
        if (!is_object($record) || !self::validKey($record->key ?? null)
            || (!is_string($record->id ?? null) && !is_int($record->id ?? null))
            || trim((string) $record->id) === '') {
            throw new IntacctException('Sage Intacct returned a record without a valid key and ID.');
        }
        return $record;
    }

    private function authorizedRequest(string $method, string $path, ?array $payload, float $deadline,
        ?string $idempotencyKey = null): object
    {
        $token = $this->getValidAccessToken($deadline);
        try {
            return $this->request($method, $path, $payload, $deadline, $token, $idempotencyKey);
        } catch (IntacctException $error) {
            if ($error->httpStatus !== 401) { throw $error; }
            $this->tokens->forget();
            if ($idempotencyKey !== null) { throw $error; }
            $token = $this->getValidAccessToken($deadline);
            return $this->request($method, $path, $payload, $deadline, $token);
        }
    }

    private function getValidAccessToken(float $deadline): string
    {
        return $this->tokens->accessToken(fn (array $form) => $this->request('POST', '/oauth2/token', $form, $deadline));
    }

    private function request(string $method, string $path, ?array $payload, float $deadline,
        ?string $token = null, ?string $idempotencyKey = null): object
    {
        if (!preg_match('#\Ahttps://[A-Za-z0-9.-]+(?::[0-9]+)?(?:/[A-Za-z0-9._~/-]+)?\z#', $this->baseUrl)
            || !function_exists('curl_init')) {
            throw new IntacctException('Sage Intacct requires a configured HTTPS base URL and PHP cURL.');
        }
        $remainingMs = (int) (($deadline - microtime(true)) * 1000);
        if ($remainingMs <= 0) {
            throw new IntacctException('Sage Intacct request timed out.');
        }
        $isOAuth = $path === '/oauth2/token';
        $passwordGrant = $isOAuth && ($payload['grant_type'] ?? null) === 'password';
        try {
            $body = $passwordGrant ? http_build_query($payload, '', '&', PHP_QUERY_RFC3986)
                : ($payload === null ? null : json_encode($payload, JSON_THROW_ON_ERROR));
        } catch (JsonException $error) {
            throw new IntacctException('The Sage Intacct request contains text that could not be encoded.');
        }
        [$raw, $status, $errno] = self::send($this->baseUrl . $path, $method, $body,
            min(10000, $remainingMs), $token, $idempotencyKey,
            $passwordGrant ? 'application/x-www-form-urlencoded' : 'application/json');
        if (!is_string($raw)) {
            error_log(sprintf('Sage Intacct transport failure (HTTP %d, cURL %d).', $status, $errno));
            throw new IntacctException($errno === CURLE_OPERATION_TIMEDOUT
                ? 'Sage Intacct request timed out.' : 'Sage Intacct is currently unreachable.', $status, $idempotencyKey !== null);
        }
        $response = json_decode($raw);
        $responseErrors = array_values(array_filter([
            $response->error ?? null,
            $response->{'ia::error'} ?? null,
            $response->errors ?? null,
        ], static fn ($error) => $error !== null));
        if ($status < 200 || $status >= 300) {
            error_log(sprintf('Sage Intacct request failed (HTTP %d).', $status));
            if ($isOAuth) {
                throw new IntacctException(self::oauthError($response, $status, $passwordGrant));
            }
            $details = $this->errorDetails($responseErrors[0] ?? $response->{'ia::result'} ?? $response);
            throw new IntacctException(
                'Sage Intacct HTTP ' . $status . ($details ? ': ' . implode(' | ', $details) : '.'),
                $status,
                $idempotencyKey !== null,
                implode(' | ', $this->errorDetails($responseErrors ?: ($response->{'ia::result'} ?? $response), true))
            );
        }
        if (!is_object($response) || $responseErrors !== []) {
            if ($isOAuth) {
                throw new IntacctException(is_object($response) ? self::oauthError($response, $status, $passwordGrant)
                    : 'Sage Intacct returned an invalid OAuth token response.');
            }
            throw new IntacctException(
                'Sage Intacct returned an invalid response.',
                $status,
                $idempotencyKey !== null,
                implode(' | ', $this->errorDetails($responseErrors, true))
            );
        }
        return $response;
    }

    private static function oauthError($response, int $status, bool $passwordGrant): string
    {
        // Provider descriptions can echo credentials. Translate only recognized OAuth codes.
        $error = $response->error ?? $response->{'ia::error'} ?? null;
        $code = is_object($error) ? ($error->code ?? null) : $error;
        $description = match ($code) {
            'invalid_client' => 'Invalid client ID or client secret (invalid_client).',
            'invalid_grant' => $passwordGrant ? 'Invalid username or password (invalid_grant).'
                : 'The configured OAuth grant was rejected (invalid_grant).',
            'unsupported_grant_type' => 'The configured OAuth grant is unsupported (unsupported_grant_type).',
            'unauthorized_client' => 'The client is not authorized to use this OAuth grant (unauthorized_client).',
            'invalid_request' => 'The OAuth request was malformed or missing a required field (invalid_request).',
            'invalid_scope' => 'The configured OAuth scope was rejected (invalid_scope).',
            default => match ($status) {
                400 => 'The OAuth request was rejected. Check the grant, credentials, and request format.',
                401 => 'The OAuth credentials were rejected.',
                403 => 'The OAuth client or user was denied access.',
                415 => 'The token endpoint rejected the OAuth request content type.',
                default => 'Sage Intacct could not issue an access token.',
            },
        };
        return 'Sage Intacct OAuth HTTP ' . $status . ': ' . $description;
    }

    private static function postPaymentTerms(string $path, array $payload, float $deadline, ?string $token = null): object
    {
        $remainingMs = (int) (($deadline - microtime(true)) * 1000);
        if ($remainingMs <= 0) {
            throw new IntacctPaymentTermsUnavailableException('Sage Intacct payment-term lookup timed out. Try again.');
        }
        $body = json_encode($payload, JSON_THROW_ON_ERROR);
        try {
            [$raw, $status, $errno] = self::send(self::PAYMENT_TERMS_BASE_URL . $path, 'POST', $body, $remainingMs, $token);
        } catch (IntacctException $error) {
            throw new IntacctPaymentTermsUnavailableException('Unable to connect to Sage Intacct. Try again.');
        }
        if (!is_string($raw) || $status < 200 || $status >= 300) {
            error_log(sprintf('Sage Intacct %s failed (HTTP %d, cURL %d).', $path, $status, $errno));
            if ($status === 401 || $status === 403 || ($path === '/oauth2/token' && $status === 400)) {
                throw new IntacctPaymentTermsUnavailableException('Sage Intacct denied access to payment terms. Contact your administrator.');
            }
            throw new IntacctPaymentTermsUnavailableException('Unable to load payment terms from Sage Intacct. Try again.');
        }
        $response = json_decode($raw);
        if (!is_object($response)) {
            throw new IntacctPaymentTermsUnavailableException('Sage Intacct returned an invalid response. Try again.');
        }
        return $response;
    }

    /** @return array{string|false, int, int} */
    private static function send(string $url, string $method, ?string $body, int $timeoutMs,
        ?string $token, ?string $idempotencyKey = null, string $contentType = 'application/json'): array
    {
        $headers = ['Accept: application/json'];
        if ($body !== null) { $headers[] = 'Content-Type: ' . $contentType; }
        if ($token !== null) { $headers[] = 'Authorization: Bearer ' . $token; }
        if ($idempotencyKey !== null) { $headers[] = 'Idempotency-Key: ' . $idempotencyKey; }
        $curl = curl_init($url);
        if ($curl === false) { throw new IntacctException('Unable to connect to Sage Intacct.'); }
        try {
            $options = [
                CURLOPT_CUSTOMREQUEST => $method,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_CONNECTTIMEOUT_MS => min(3000, $timeoutMs),
                CURLOPT_TIMEOUT_MS => $timeoutMs,
            ];
            if ($body !== null) { $options[CURLOPT_POSTFIELDS] = $body; }
            if (!curl_setopt_array($curl, $options)) {
                throw new IntacctException('The Sage Intacct HTTP request could not be configured.');
            }
            $raw = curl_exec($curl);
            return [$raw, (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE), curl_errno($curl)];
        } finally {
            curl_close($curl);
        }
    }

    private function errorDetails($error, bool $messagesOnly = false): array
    {
        $details = [];
        if (is_object($error)) {
            if ($messagesOnly) {
                foreach (['message', 'description', 'errorDescription', 'detail'] as $field) {
                    $value = $error->$field ?? null;
                    if (!is_string($value)) { continue; }
                    $message = $this->cleanErrorMessage($value);
                    if ($message !== null) {
                        $details[] = $message;
                        break;
                    }
                }
            } else {
                $code = $error->code ?? $error->errorCode ?? null;
                $message = $error->message ?? $error->description ?? $error->errorDescription ?? null;
                if (is_string($code) || is_string($message)) {
                    $details[] = $this->tokens->redact(
                        (is_string($code) ? '[' . $code . '] ' : '') . (is_string($message) ? $message : '')
                    );
                }
            }
            foreach (['details', 'errors', 'error', 'additionalInfo', 'ia::error'] as $field) {
                if (isset($error->$field)) {
                    $details = array_merge($details, $this->errorDetails($error->$field, $messagesOnly));
                }
            }
        } elseif (is_array($error)) {
            foreach ($error as $item) {
                $details = array_merge($details, $this->errorDetails($item, $messagesOnly));
            }
        } elseif ($messagesOnly && is_string($error) && !preg_match('/\A[A-Za-z0-9_-]+\z/', trim($error))) {
            $message = $this->cleanErrorMessage($error);
            if ($message !== null) { $details[] = $message; }
        }
        return array_values(array_unique($details));
    }

    private function cleanErrorMessage(string $value): ?string
    {
        $lines = preg_split('/(?:^|\R)[\t ]*(?:stack trace\b|traceback\b|#\d+\s|at\s+\S+\()/i', $value, 2);
        $message = trim($lines[0]);
        return $message === '' || is_array(json_decode($message, true)) ? null : $this->tokens->redact($message);
    }
}
