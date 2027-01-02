<?php

namespace App\Libraries;

use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use RuntimeException;
use stdClass;
use UnexpectedValueException;

/** Accounts has fixed endpoints. No discovery response or token header can redirect the exchange. */
final readonly class AccountsOidc
{
    private const TRANSACTION_SECONDS = 600;
    private const SESSION_SECONDS = 12 * 3600;
    private string $provider;
    private string $issuer;
    private string $app;

    public function __construct(
        string $provider,
        private string $clientId,
        #[\SensitiveParameter] private string $secret,
        string $baseUrl,
    ) {
        $this->provider = rtrim($provider, '/');
        $this->issuer = $this->provider . '/api/auth';
        $this->app = rtrim($baseUrl, '/');
    }

    public function configured(): bool
    {
        return self::httpsOrigin($this->provider)
            && self::httpsOrigin($this->app)
            && preg_match('/^[a-z][a-z-]*$/D', $this->clientId) === 1
            && trim($this->secret) !== '';
    }

    private static function httpsOrigin(string $url): bool
    {
        return filter_var($url, FILTER_VALIDATE_URL) !== false
            && preg_match('~^https://[a-zA-Z0-9.-]+(?::[0-9]+)?$~D', $url) === 1;
    }

    public function start(): string
    {
        if (!$this->configured()) {
            throw new RuntimeException('Accounts belum dikonfigurasi.');
        }

        $transaction = [
            'state' => bin2hex(random_bytes(32)),
            'nonce' => bin2hex(random_bytes(32)),
            'verifier' => JWT::urlsafeB64Encode(random_bytes(32)),
            'expires' => time() + self::TRANSACTION_SECONDS,
            'issuer' => $this->issuer,
        ];
        session()->set('sso_transaction', $transaction);

        return $this->issuer . '/oauth2/authorize?' . http_build_query([
            'response_type' => 'code',
            'client_id' => $this->clientId,
            'redirect_uri' => $this->app . '/sso/callback',
            'scope' => 'openid profile email',
            'state' => $transaction['state'],
            'nonce' => $transaction['nonce'],
            'code_challenge' => JWT::urlsafeB64Encode(hash('sha256', $transaction['verifier'], true)),
            'code_challenge_method' => 'S256',
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /** @return array{sso_menara_id: string, sso_id_token: string, sso_expires_at: int, sso_issuer: string} */
    public function complete(#[\SensitiveParameter] array $query): array
    {
        $transaction = session()->get('sso_transaction');
        session()->remove('sso_transaction');
        if (!$this->configured() || !is_array($transaction) || $transaction['expires'] <= time()
            || $transaction['issuer'] !== $this->issuer || isset($query['error'])
            || !is_string($query['state'] ?? null) || !hash_equals($transaction['state'], $query['state'])
            || !is_string($query['code'] ?? null) || trim($query['code']) === '' || strlen($query['code']) > 4096
            || (isset($query['iss']) && $query['iss'] !== $this->issuer)) {
            throw new UnexpectedValueException('Permintaan login tidak valid.');
        }

        $response = $this->request('/oauth2/token', [
            'grant_type' => 'authorization_code',
            'code' => $query['code'],
            'redirect_uri' => $this->app . '/sso/callback',
            'code_verifier' => $transaction['verifier'],
        ]);
        $token = $response['id_token'] ?? null;
        if (!is_string($token) || strlen($token) > 16384
            || !preg_match('/^[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+$/D', $token)) {
            throw new UnexpectedValueException('ID token tidak valid.');
        }

        $headers = new stdClass();
        $claims = JWT::decode($token, $this->signingKeys(), $headers);
        $now = time();
        $audience = is_string($claims->aud ?? null) ? [$claims->aud] : ($claims->aud ?? null);
        $menaraId = MenaraPages::identity($claims->menara_id ?? null);
        if ($headers->alg !== 'RS256' || !is_string($headers->kid ?? null) || isset($headers->crit)
            || ($claims->iss ?? null) !== $this->issuer || !is_string($claims->sub ?? null) || $claims->sub === ''
            || !is_array($audience) || !in_array($this->clientId, $audience, true)
            || count(array_filter($audience, 'is_string')) !== count($audience)
            || ((count($audience) > 1 || property_exists($claims, 'azp')) && ($claims->azp ?? null) !== $this->clientId)
            || !is_int($claims->iat ?? null) || $claims->iat > $now || $claims->iat < $now - self::TRANSACTION_SECONDS
            || !is_int($claims->exp ?? null) || $claims->exp <= $now
            || (property_exists($claims, 'nbf') && (!is_int($claims->nbf) || $claims->nbf > $now))
            || !is_string($claims->nonce ?? null) || !hash_equals($transaction['nonce'], $claims->nonce)
            || $menaraId === null) {
            throw new UnexpectedValueException('Identitas Accounts tidak valid.');
        }

        return [
            'sso_menara_id' => $menaraId,
            'sso_id_token' => $token,
            'sso_expires_at' => min($now + self::SESSION_SECONDS, $claims->exp),
            'sso_issuer' => $this->issuer,
        ];
    }

    public function logoutUrl(#[\SensitiveParameter] string $token, string $issuer): string
    {
        if (!$this->configured() || $issuer !== $this->issuer) {
            return site_url('login?logged_out=1');
        }

        return $this->issuer . '/oauth2/end-session?' . http_build_query([
            'id_token_hint' => $token,
            'post_logout_redirect_uri' => $this->app . '/login?logged_out=1',
        ], '', '&', PHP_QUERY_RFC3986);
    }

    private function signingKeys(): array
    {
        $jwks = $this->request('/jwks');
        if (!is_array($jwks['keys'] ?? null) || !array_is_list($jwks['keys'])) {
            throw new UnexpectedValueException('Daftar kunci Accounts tidak valid.');
        }
        $keys = [];
        foreach ($jwks['keys'] as $key) {
            if (!is_array($key) || ($key['kty'] ?? null) !== 'RSA' || ($key['alg'] ?? 'RS256') !== 'RS256'
                || ($key['use'] ?? 'sig') !== 'sig' || !is_string($key['kid'] ?? null) || $key['kid'] === ''
                || !is_string($key['n'] ?? null) || !is_string($key['e'] ?? null)
                || (array_key_exists('key_ops', $key) && (!is_array($key['key_ops']) || !in_array('verify', $key['key_ops'], true)))) {
                continue;
            }
            if (isset($keys[$key['kid']])) {
                throw new UnexpectedValueException('Kunci Accounts ganda.');
            }
            $keys[$key['kid']] = JWK::parseKey($key, 'RS256');
        }

        return $keys;
    }

    private function request(string $path, #[\SensitiveParameter] array $form = []): array
    {
        $options = [
            'headers' => ['Accept' => 'application/json'],
            'verify' => true,
            'allow_redirects' => false,
            'connect_timeout' => 3,
            'timeout' => 10,
            'http_errors' => false,
        ];
        if ($form !== []) {
            $options['auth'] = [urlencode($this->clientId), urlencode($this->secret), 'basic'];
            $options['form_params'] = $form;
        }
        $response = service('curlrequest')->request($form === [] ? 'GET' : 'POST', $this->issuer . $path, $options);
        $body = (string) $response->getBody();
        if ($response->getStatusCode() !== 200 || strlen($body) > 262144) {
            throw new RuntimeException('Accounts tidak merespons.');
        }
        $data = json_decode($body, true, 16, JSON_THROW_ON_ERROR);
        if (!is_array($data) || isset($data['error'])) {
            throw new UnexpectedValueException('Respons Accounts tidak valid.');
        }

        return $data;
    }
}
