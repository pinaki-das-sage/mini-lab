<?php
declare(strict_types=1);

final class IntacctTokenManager
{
    private const COOKIE = 'intelliflow_intacct';
    private const MAX_COOKIE_EXPIRY = 253402300799; // End of year 9999 UTC.

    private array $secrets = [];

    public function __construct(private string $baseUrl, private int $userId) {}

    public function accessToken(callable $requestToken): string
    {
        $grant = intelliFlowEnv('INTACCT_GRANT_TYPE', 'password');
        if (!in_array($grant, ['password', 'client_credentials'], true)) {
            throw new IntacctException('The configured Sage Intacct OAuth grant is unsupported.');
        }

        $credentials = [
            'client_id' => intelliFlowEnv('INTACCT_CLIENT_ID'),
            'client_secret' => intelliFlowEnv('INTACCT_CLIENT_SECRET'),
            'username' => intelliFlowEnv('INTACCT_USERNAME'),
        ];
        if ($grant === 'password') {
            $credentials = [
                'username' => $credentials['username'],
                'password' => intelliFlowEnv('INTACCT_PASSWORD'),
            ] + $credentials;
        }
        $missing = array_keys($credentials, '', true);
        if ($missing !== []) {
            throw new IntacctException('Missing Sage Intacct OAuth settings: '
                . implode(', ', array_map(static fn (string $field) => 'INTACCT_' . strtoupper($field), $missing)) . '.');
        }
        if ($grant === 'password') {
            $scope = intelliFlowEnv('INTACCT_TOKEN_SCOPE');
            if (trim($scope) !== '') {
                $credentials['scope'] = $scope;
            }
        }
        $this->secrets[] = $credentials['client_secret'];
        $key = base64_decode(intelliFlowEnv('INTACCT_COOKIE_KEY'), true);
        if (!function_exists('openssl_encrypt') || $key === false || strlen($key) !== 32) {
            throw new IntacctException('Sage Intacct requires OpenSSL and a base64-encoded 32-byte cookie key.');
        }
        if (session_status() !== PHP_SESSION_ACTIVE || (int) ($_SESSION['user_id'] ?? 0) !== $this->userId
            || empty($_SERVER['HTTPS']) || $_SERVER['HTTPS'] === 'off') {
            throw new IntacctException('Sage Intacct access requires an authenticated HTTPS session.');
        }

        $binding = hash_hmac('sha256', json_encode([
            session_id(), $this->userId, $this->baseUrl, $credentials,
        ], JSON_THROW_ON_ERROR), $key);
        $encoded = $_COOKIE[self::COOKIE] ?? '';
        $encrypted = is_string($encoded) && strlen($encoded) <= 3800 ? base64_decode($encoded, true) : false;
        $sessionToken = $_SESSION[self::COOKIE] ?? null;
        $cached = null;
        if ($encrypted !== false && strlen($encrypted) > 28) {
            $plain = openssl_decrypt(substr($encrypted, 28), 'aes-256-gcm', $key, OPENSSL_RAW_DATA,
                substr($encrypted, 0, 12), substr($encrypted, 12, 16), $binding);
            $cached = is_string($plain) ? json_decode($plain, true) : null;
        }
        if ($cached === null && ($sessionToken['binding'] ?? null) === $binding) {
            $cached = $sessionToken;
        }
        if (is_array($cached) && self::validToken($cached['token'] ?? null)
            && is_int($cached['expires'] ?? null) && $cached['expires'] > time() + 30) {
            $this->secrets[] = $cached['token'];
            return $cached['token'];
        }

        $response = $requestToken(['grant_type' => $grant] + $credentials);
        $token = $response->access_token ?? null;
        if (!self::validToken($token)) {
            throw new IntacctException('Sage Intacct did not return a valid OAuth access token.');
        }
        $expiresIn = $response->expires_in ?? null;
        $issuedAt = time();
        $lifetime = (is_int($expiresIn) || is_string($expiresIn)) ? filter_var($expiresIn, FILTER_VALIDATE_INT, ['options' => [
            'min_range' => 1, 'max_range' => min(PHP_INT_MAX, self::MAX_COOKIE_EXPIRY) - $issuedAt,
        ]]) : false;
        if ($lifetime === false) {
            throw new IntacctException('Sage Intacct did not return a valid OAuth token expiry (expires_in).');
        }
        $tokenType = $response->token_type ?? 'Bearer';
        if (!is_string($tokenType) || strcasecmp($tokenType, 'Bearer') !== 0) {
            throw new IntacctException('Sage Intacct did not return a Bearer token.');
        }
        $this->secrets[] = $token;
        $cached = ['token' => $token, 'expires' => $issuedAt + $lifetime];
        $nonce = random_bytes(12);
        $tag = '';
        $ciphertext = openssl_encrypt(json_encode($cached, JSON_THROW_ON_ERROR), 'aes-256-gcm',
            $key, OPENSSL_RAW_DATA, $nonce, $tag, $binding);
        if ($ciphertext === false) {
            throw new IntacctException('The Sage Intacct token could not be secured.');
        }
        $encoded = base64_encode($nonce . $tag . $ciphertext);
        if (strlen($encoded) > 3800) {
            // Oversized tokens stay in the authenticated PHP session.
            $this->writeCookie('', time() - 3600);
            unset($_COOKIE[self::COOKIE]);
            $_SESSION[self::COOKIE] = $cached + ['binding' => $binding];
        } else {
            $this->writeCookie($encoded, $cached['expires']);
            unset($_SESSION[self::COOKIE]);
            $_COOKIE[self::COOKIE] = $encoded;
        }
        return $token;
    }

    public function forget(): void
    {
        unset($_COOKIE[self::COOKIE], $_SESSION[self::COOKIE]);
        $this->writeCookie('', time() - 3600);
    }

    public function redact(string $value): string
    {
        foreach (array_unique([...$this->secrets, intelliFlowEnv('INTACCT_PASSWORD')]) as $secret) {
            if ($secret !== '') {
                $jsonValue = json_encode($secret, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
                $value = str_replace([$secret, rawurlencode($secret), urlencode($secret), substr($jsonValue, 1, -1)],
                    '[redacted]', $value);
            }
        }
        return preg_replace([
            '#\b(?:Basic|Bearer)\s+[A-Za-z0-9._~+/=-]+#i',
            '~\beyJ[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\b~',
            '~\b(?:authorization|access[ _-]?token|refresh[ _-]?token|password|client[ _-]?secret)\s*["\x27]?\s*[:=]\s*(?:"[^"]*"|\x27[^\x27]*\x27|[^\s,;}]+)~i',
        ], '[redacted]', $value) ?? '';
    }

    /** The payment-term endpoint acquires a token for this lookup only. */
    public static function paymentTermsAccessToken(callable $requestToken): string
    {
        $credentials = [
            'client_id' => intelliFlowEnv('INTELLIFLOW_INTACCT_CLIENT_ID'),
            'client_secret' => intelliFlowEnv('INTELLIFLOW_INTACCT_CLIENT_SECRET'),
            'username' => intelliFlowEnv('INTELLIFLOW_INTACCT_USERNAME'),
        ];
        if (in_array('', $credentials, true) || !function_exists('curl_init')) {
            throw new IntacctPaymentTermsUnavailableException('Sage Intacct payment-term lookup is not configured. Contact your administrator.');
        }
        $response = $requestToken(['grant_type' => 'client_credentials'] + $credentials);
        $token = $response->access_token ?? null;
        if (!self::validToken($token)) {
            throw new IntacctPaymentTermsUnavailableException('Sage Intacct did not issue a valid access token. Contact your administrator.');
        }
        return $token;
    }

    private static function validToken($token): bool
    {
        return is_string($token) && preg_match('#\A[A-Za-z0-9._~+/-]+=*\z#', $token) === 1;
    }

    private function writeCookie(string $value, int $expires): void
    {
        if (headers_sent() || !setcookie(self::COOKIE, $value, [
            'expires' => $expires,
            'path' => intelliFlowUrl('/api/index.php/master_data'),
            'secure' => true,
            'httponly' => true,
            'samesite' => 'Lax',
        ])) {
            throw new IntacctException('The Sage Intacct token cookie could not be written.');
        }
    }
}
