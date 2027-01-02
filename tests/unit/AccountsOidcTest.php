<?php

use App\Libraries\AccountsOidc;
use CodeIgniter\HTTP\CURLRequest;
use CodeIgniter\HTTP\Response;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\FeatureTestTrait;
use CodeIgniter\Test\TestLogger;
use CodeIgniter\Test\TestResponse;
use Config\Services;
use Firebase\JWT\JWT;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Tests\Support\Libraries\PegawaiTestDatabase;

/** @internal */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class AccountsOidcTest extends CIUnitTestCase
{
    use FeatureTestTrait;

    private const ISSUER = 'https://accounts.example.test/api/auth';
    private const APP = 'https://meeting.example.test';
    private const ID = 'm-A2026';
    private array $requests = [];
    private mixed $keys = [];
    private int $providerStatus = 200;
    private string $token = '';
    private OpenSSLAsymmetricKey $privateKey;

    protected function setUp(): void
    {
        parent::setUp();
        $this->mockSession();
        $this->db = PegawaiTestDatabase::create();
        $this->db->table('sso_settings')->where('id', 1)->update(['enabled' => 1]);
        $this->db->table('pegawai')->insert([
            'id' => 42, 'nama' => 'Nama Lokal', 'username' => 'lokal', 'nip' => '198501012010011001',
            'menara_id' => self::ID, 'password' => 'unused', 'is_admin' => 0,
        ]);
        $this->db->table('menara_pegawai')->insert(['menara_id' => self::ID, 'status' => 'CUTI']);
        Services::injectMock('accounts', new AccountsOidc('https://accounts.example.test/', 'meetingku', 'test-secret', self::APP . '/'));
        $http = $this->createMock(CURLRequest::class);
        $http->method('request')->willReturnCallback(function (string $method, string $url, array $options): Response {
            $this->requests[] = [$method, $url, $options];
            $result = match ($url) {
                self::ISSUER . '/oauth2/token' => ['id_token' => $this->token, 'access_token' => 'never-store'],
                self::ISSUER . '/jwks' => ['keys' => $this->keys],
                default => throw new LogicException('Unexpected endpoint'),
            };
            return (new Response(config('App')))->setStatusCode($this->providerStatus)->setBody(json_encode($result, JSON_THROW_ON_ERROR));
        });
        Services::injectMock('curlrequest', $http);
    }

    private function key(): OpenSSLAsymmetricKey
    {
        if (!isset($this->privateKey)) {
            $options = ['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048];
            if (PHP_OS_FAMILY === 'Windows' && !getenv('OPENSSL_CONF')) {
                $bundled = dirname(PHP_BINARY) . '/extras/ssl/openssl.cnf';
                if (is_file($bundled)) {
                    $options['config'] = $bundled;
                }
            }
            $key = openssl_pkey_new($options);
            $this->assertInstanceOf(OpenSSLAsymmetricKey::class, $key, 'OpenSSL could not generate a test key. Check OPENSSL_CONF.');
            $this->privateKey = $key;
            $rsa = openssl_pkey_get_details($this->privateKey)['rsa'];
            $this->keys[] = [
                'kty' => 'RSA', 'alg' => 'RS256', 'use' => 'sig', 'kid' => 'test',
                'n' => JWT::urlsafeB64Encode($rsa['n']), 'e' => JWT::urlsafeB64Encode($rsa['e']),
            ];
        }

        return $this->privateKey;
    }

    private function begin(): array
    {
        $result = $this->withSession([])->get('sso/start');
        $location = $result->getRedirectUrl();
        $this->assertStringStartsWith(self::ISSUER . '/oauth2/authorize?', $location);
        $this->assertStringNotContainsString('test-secret', $location);
        parse_str(parse_url($location, PHP_URL_QUERY), $query);

        return $query;
    }

    private function completeLogin(array $query, array $overrides = [], bool $tamper = false): TestResponse
    {
        $claims = array_replace([
            'iss' => self::ISSUER, 'sub' => 'unstable', 'aud' => 'meetingku', 'iat' => time(),
            'exp' => time() + 43200, 'nonce' => $query['nonce'], 'menara_id' => self::ID,
            'name' => 'Nama Lain', 'is_admin' => true, 'email' => 'lokal@example.test',
        ], $overrides);
        $this->token = JWT::encode($claims, $this->key(), 'RS256', 'test');
        if ($tamper) {
            [$header, $payload, $signature] = explode('.', $this->token);
            $signature[0] = $signature[0] === 'a' ? 'b' : 'a';
            $this->token = "$header.$payload.$signature";
        }

        return $this->withSession(session()->get())->get('sso/callback?code=one-time&state=' . $query['state']);
    }

    public function testCodeFlowUsesPkceVerifiedIdLocalRoleAndCentralLogout(): void
    {
        $query = $this->begin();
        $this->assertSame('code', $query['response_type']);
        $this->assertSame('meetingku', $query['client_id']);
        $this->assertSame('openid profile email', $query['scope']);
        $this->assertSame('S256', $query['code_challenge_method']);
        $this->assertSame(self::APP . '/sso/callback', $query['redirect_uri']);
        $this->assertNotSame($query['state'], $query['nonce']);
        $this->assertArrayNotHasKey('code_verifier', $query);
        $expires = time() + 900;
        $this->completeLogin($query, ['exp' => $expires])->assertRedirectTo(site_url('/'));
        $this->assertCount(2, $this->requests);
        [[$method, $url, $exchange], [$keyMethod, $keyUrl, $keys]] = $this->requests;
        $this->assertSame(['POST', self::ISSUER . '/oauth2/token'], [$method, $url]);
        $this->assertSame(['meetingku', 'test-secret', 'basic'], $exchange['auth']);
        $this->assertSame(['GET', self::ISSUER . '/jwks'], [$keyMethod, $keyUrl]);
        $this->assertArrayNotHasKey('auth', $keys);
        foreach ([$exchange, $keys] as $options) {
            $this->assertTrue($options['verify']);
            $this->assertFalse($options['allow_redirects']);
        }
        $form = $exchange['form_params'];
        $this->assertSame('authorization_code', $form['grant_type']);
        $this->assertSame('one-time', $form['code']);
        $this->assertSame($query['redirect_uri'], $form['redirect_uri']);
        $this->assertSame($query['code_challenge'], JWT::urlsafeB64Encode(hash('sha256', $form['code_verifier'], true)));
        $this->assertTrue(session()->didRegenerate);
        $identity = session()->get();
        $this->assertSame(42, $identity['pegawai_id']);
        $this->assertSame('Nama Lokal', $identity['nama']);
        $this->assertFalse($identity['is_admin']);
        $this->assertSame($expires, $identity['sso_expires_at']);
        $this->assertArrayNotHasKey('password_fingerprint', $identity);
        $this->assertStringNotContainsString('never-store', serialize($_SESSION));
        $this->assertStringNotContainsString('one-time', serialize($_SESSION));
        $this->assertStringNotContainsString('test-secret', serialize($_SESSION));
        $this->assertStringNotContainsString($form['code_verifier'], serialize($identity));
        $this->db->table('pegawai')->where('id', 42)->update(['is_admin' => 1, 'password' => 'changed']);
        $identity['__ci_last_regenerate'] = time() - 7200;
        $this->withSession($identity)->get('admin/sso')->assertStatus(200);
        $this->assertTrue(session()->get('is_admin'));
        $this->assertSame($expires, session()->get('sso_expires_at'));
        $logout = $this->withSession(session()->get())->post('logout', [csrf_token() => csrf_hash()]);
        $location = $logout->getRedirectUrl();
        $this->assertStringStartsWith(self::ISSUER . '/oauth2/end-session?', $location);
        $this->assertStringContainsString('post_logout_redirect_uri=' . rawurlencode(self::APP . '/login?logged_out=1'), $location);
        parse_str(parse_url($location, PHP_URL_QUERY), $params);
        $this->assertSame($this->token, $params['id_token_hint']);
        $this->assertNull(session()->get('logged_in'));
        $this->assertNull(session()->get('sso_id_token'));
        $this->withSession([])->get('login?logged_out=1')->assertSee('Anda sudah keluar');
    }

    public function testWrongStateProviderErrorAndExpiredHandshakeCannotExchangeOrReplay(): void
    {
        foreach (['state', 'denied', 'expired'] as $failure) {
            $query = $this->begin();
            $session = session()->get();
            $params = ['state' => $query['state'], 'code' => 'one-time'];
            if ($failure === 'state') {
                $params['state'] = 'wrong';
            } elseif ($failure === 'denied') {
                $params['error'] = 'access_denied';
            } else {
                $session['sso_transaction']['expires'] = time() - 1;
            }
            $this->withSession($session)->get('sso/callback', $params)->assertRedirectTo(site_url('login?sso_error=sso_denied'));
            $this->withSession(session()->get())->get('sso/callback', ['state' => $query['state'], 'code' => 'one-time'])
                ->assertRedirectTo(site_url('login?sso_error=sso_denied'));
        }
        $this->withSession([])->get('sso/start?code=unexpected')->assertStatus(400);
        $this->assertSame([], $this->requests);
    }

    public function testInsecureOriginsOrMissingSecretsNeverRedirectToProvider(): void
    {
        foreach ([
            ['http://accounts.example.test', self::APP, 'test-secret'],
            ['https://accounts.example.test@other.test', self::APP, 'test-secret'],
            ['https://accounts.example.test', self::APP . '/subfolder', 'test-secret'],
            ['https://accounts.example.test', self::APP, ''],
        ] as [$base, $app, $secret]) {
            Services::injectMock('accounts', new AccountsOidc($base, 'meetingku', $secret, $app));
            $this->withSession([])->get('sso/start')->assertRedirectTo(site_url('login?sso_error=sso_denied'));
            $this->assertNull(session()->get('sso_transaction'));
        }
        $this->assertSame([], $this->requests);
    }

    public function testProviderFailureAndMalformedKeysAreRejectedWithoutLeakingCodeOrToken(): void
    {
        $this->key();
        $key = $this->keys[0];
        foreach ([[503, [$key]], [200, 'invalid'], [200, [null, $key + ['key_ops' => 'verify']]]] as [$status, $keys]) {
            $this->providerStatus = $status;
            $this->keys = $keys;
            $response = $this->completeLogin($this->begin());
            $response->assertRedirectTo(site_url('login?sso_error=sso_denied'));
            $this->assertSame('no-referrer', $response->response()->getHeaderLine('Referrer-Policy'));
            $this->assertNull(session()->get('logged_in'));
            $visible = serialize($_SESSION) . $response->getRedirectUrl() . $response->response()->getBody();
            foreach (['one-time', $this->token, 'test-secret', 'never-store'] as $secret) {
                $this->assertStringNotContainsString($secret, $visible);
                $this->assertFalse(TestLogger::didLog('warning', $secret, false));
                $this->assertFalse(TestLogger::didLog('error', $secret, false));
            }
        }
    }

    public function testInvalidSignatureOrClaimsNeverCreatesASession(): void
    {
        $now = time();
        foreach ([
            'tampered' => [], 'issuer' => ['iss' => self::ISSUER . '/other'], 'audience' => ['aud' => 'other'],
            'party' => ['azp' => 'other'], 'multi' => ['aud' => ['meetingku', 'other']],
            'nonce' => ['nonce' => 'different'], 'future' => ['iat' => $now + 900],
            'premature' => ['nbf' => $now + 900], 'expired' => ['exp' => $now - 1], 'missing' => ['exp' => null],
            'id' => ['menara_id' => null], 'type' => ['menara_id' => [self::ID]],
            'whitespace' => ['menara_id' => ' ' . self::ID], 'boolean' => ['menara_id' => true],
            'float' => ['menara_id' => 1.5], 'invalid-audience' => ['aud' => ['meetingku', false], 'azp' => 'meetingku'],
        ] as $case => $overrides) {
            $this->completeLogin($this->begin(), $overrides, $case === 'tampered')->assertRedirectTo(site_url('login?sso_error=sso_denied'));
            $this->assertNull(session()->get('logged_in'), $case);
            $this->assertNull(session()->get('sso_transaction'), $case);
        }
    }

    public function testMissingOrRevokedAccessNeverFallsBackToOtherClaimsOrAutoProvisioning(): void
    {
        $this->completeLogin($this->begin(), ['menara_id' => 'other', 'sub' => self::ID, 'name' => 'Nama Lokal'])
            ->assertRedirectTo(site_url('login?sso_error=no_access'));
        $this->assertSame(1, $this->db->table('pegawai')->countAllResults());
        $this->completeLogin($this->begin(), ['menara_id' => strtolower(self::ID)])
            ->assertRedirectTo(site_url('login?sso_error=no_access'));
        foreach (['PENSIUN', 'PINDAH', 'NON_AKTIF', null] as $status) {
            $this->db->table('menara_pegawai')->where('menara_id', self::ID)->update(['status' => $status]);
            $this->completeLogin($this->begin())->assertRedirectTo(site_url('login?sso_error=no_access'));
            $this->assertNull(session()->get('logged_in'));
        }
        $this->db->table('menara_pegawai')->where('menara_id', self::ID)->update(['status' => 'AKTIF', 'deleted' => 1]);
        $this->completeLogin($this->begin())->assertRedirectTo(site_url('login?sso_error=no_access'));
    }

    public function testPublicRequestsDropExpiredRelinkedOrRevokedSsoSessions(): void
    {
        $this->completeLogin($this->begin(), ['exp' => time() + 50000])->assertRedirectTo(site_url('/'));
        $identity = session()->get();
        $this->assertLessThanOrEqual(time() + 43200, $identity['sso_expires_at']);
        $this->db->table('menara_pegawai')->insert(['menara_id' => 'different', 'status' => 'AKTIF']);
        $this->withSession(array_replace($identity, ['sso_expires_at' => time()]))->get('login')->assertStatus(200);
        $this->assertNull(session()->get('logged_in'));
        $this->assertNull(session()->get('sso_id_token'));
        foreach ([
            ['menara_pegawai', 'status', 'PINDAH', 'CUTI'], ['menara_pegawai', 'deleted', 1, 0],
            ['pegawai', 'is_active', 0, 1], ['pegawai', 'menara_id', 'different', self::ID],
            ['sso_settings', 'enabled', 0, 1],
        ] as [$table, $column, $value, $restore]) {
            $this->db->table($table)->update([$column => $value]);
            $this->withSession($identity)->get('auth/login')->assertStatus(200);
            $this->assertNull(session()->get('pegawai_id'));
            $this->assertNull(session()->get('sso_id_token'));
            $this->db->table($table)->update([$column => $restore]);
        }
    }
}
