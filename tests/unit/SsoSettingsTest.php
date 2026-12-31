<?php

use App\Libraries\AccountsOidc;
use App\Models\PegawaiModel;
use CodeIgniter\HTTP\CURLRequest;
use CodeIgniter\Security\Exceptions\SecurityException;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\FeatureTestTrait;
use CodeIgniter\Test\TestResponse;
use Config\Services;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Tests\Support\Libraries\PegawaiTestDatabase;

/** @internal */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class SsoSettingsTest extends CIUnitTestCase
{
    use FeatureTestTrait;

    private const PASSWORD = 'test-only-emergency-passphrase';
    private array $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->mockSession();
        $this->db = PegawaiTestDatabase::create();
        $hash = password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]);
        $short = password_hash('abc', PASSWORD_BCRYPT, ['cost' => 4]);
        $this->db->query('INSERT INTO pegawai (id, nama, nip, username, password, is_admin) VALUES '
            . "(1, 'Cadangan', '198501012010011001', 'cadangan', ?, 1), "
            . "(2, 'Staf', '198501012010011002', 'staf', ?, 0), "
            . "(3, 'Admin', '198501012010011003', 'admin', ?, 1)", [$hash, $hash, $short]);
        $this->db->table('menara_pegawai')->insert(['menara_id' => 'm-2', 'nama' => 'Staf', 'status' => 'AKTIF']);
        $this->admin = ['logged_in' => true, 'pegawai_id' => 1, 'is_admin' => true, 'password_fingerprint' => hash('sha256', $hash)];
        $http = $this->createMock(CURLRequest::class);
        $http->expects($this->never())->method('request');
        Services::injectMock('curlrequest', $http);
        Services::injectMock('accounts', new AccountsOidc('https://accounts.example.test', 'meetingku', 'test-secret', 'https://meeting.example.test'));
    }

    private function postForm(string $path, array $fields, array $session = []): TestResponse
    {
        return $this->withSession($session)->post($path, $fields + [csrf_token() => csrf_hash()]);
    }

    private function manage(string $action, array $fields = []): TestResponse
    {
        return $this->postForm('admin/sso', ['action' => $action] + $fields, $this->admin);
    }

    private function designate(): void
    {
        $this->manage('emergency', ['pegawai_id' => '1', 'password' => self::PASSWORD])->assertSessionHas('success');
    }

    private function passwordLogin(string $username): TestResponse
    {
        return $this->postForm('auth/login', ['username' => $username, 'password' => self::PASSWORD]);
    }

    public function testReadinessSwitchAndEmergencyAuditAlsoWorkWhenProviderIsUnavailable(): void
    {
        $this->withSession([])->get('login')->assertDontSee('Masuk dengan Accounts');
        $this->withSession([])->get('sso/start')->assertRedirectTo(site_url('login'));
        $this->manage('enable')->assertSessionHas('error');
        $this->assertSame(0, $this->db->table('sso_settings')->get()->getRowArray()['enabled']);
        $this->manage('emergency', ['pegawai_id' => '3', 'password' => 'abc'])->assertSessionHas('error');
        $this->manage('emergency', ['pegawai_id' => '2', 'password' => self::PASSWORD])->assertSessionHas('error');
        $this->manage('emergency', ['pegawai_id' => '1', 'password' => 'wrong-test-only-passphrase'])->assertSessionHas('error');
        $this->assertStringNotContainsString('wrong-test-only-passphrase', serialize($_SESSION));
        $this->assertNull($this->db->table('sso_settings')->get()->getRowArray()['emergency_pegawai_id']);
        $this->designate();
        $this->assertStringNotContainsString(self::PASSWORD, serialize($_SESSION));
        $this->passwordLogin('cadangan')->assertSessionHas('logged_in', true);
        $this->passwordLogin('staf')->assertSessionHas('logged_in', true);
        $ordinary = session()->get();
        $this->manage('link', ['pegawai_id' => '2', 'menara_id' => 'm-2'])->assertSessionHas('success');
        $this->manage('enable')->assertSessionHas('error');
        $this->db->table('menara_sync')->where('id', 1)->update(['cursor' => 'one', 'last_snapshot_at' => date('Y-m-d H:i:s')]);
        $this->manage('enable')->assertSessionHas('success');
        $this->assertSame(1, $this->db->table('sso_settings')->get()->getRowArray()['enabled']);
        $this->withSession($ordinary)->get('auth/login')->assertSee('Masuk dengan Accounts');
        $this->assertNull(session()->get('logged_in'));
        $this->passwordLogin('staf')->assertSessionHas('error');
        $this->assertNull(session()->get('logged_in'));
        $this->assertStringNotContainsString(self::PASSWORD, serialize($_SESSION));
        $this->passwordLogin('cadangan')->assertSessionHas('logged_in', true);
        $emergency = session()->get();
        $this->withSession($emergency)->get('login')->assertRedirectTo(base_url('meeting/calendar'));
        $this->assertSame(2, $this->db->table('auth_logs')->where(['pegawai_id' => 1, 'event' => 'emergency_login'])->countAllResults());
        Services::injectMock('accounts', new AccountsOidc('http://invalid', '', '', 'http://localhost'));
        $this->postForm('admin/sso', ['action' => 'disable'], $emergency)->assertSessionHas('success');
        $this->passwordLogin('staf')->assertSessionHas('logged_in', true);
        $this->postForm('logout', [], session()->get())->assertRedirectTo(site_url('login?logged_out=1'));
        $this->assertNull(session()->get('logged_in'));
    }

    public function testDesignationBlocksCredentialResetDemotionDeletionLinkingAndDeactivation(): void
    {
        $this->designate();
        $employee = $this->db->table('pegawai')->where('id', 1)->get()->getRowArray();
        foreach ([['password' => 'new-password'], ['username' => 'other-user'], ['is_admin' => '0']] as $change) {
            $this->postForm('pegawai/update/1', ['revision' => PegawaiModel::revision($employee)] + $change, $this->admin)
                ->assertSessionHas('error');
        }
        $this->postForm('pegawai/delete/1', [], $this->admin)->assertSessionHas('error');
        $this->manage('link', ['pegawai_id' => '1', 'menara_id' => 'm-2'])->assertSessionHas('error');
        $this->manage('deactivate', ['pegawai_id' => '1'])->assertSessionHas('error');
        $this->assertSame($employee, $this->db->table('pegawai')->where('id', 1)->get()->getRowArray());
    }

    public function testAdminCanReviewConflictLinkOnceAndRevokeLocalAccessEvenWhenSsoIsOff(): void
    {
        $this->db->table('menara_conflicts')->insert([
            'pegawai_id' => 2, 'menara_id' => 'm-2', 'reason' => 'NIP duplikat', 'created_at' => date('Y-m-d H:i:s'),
        ]);
        $conflictId = (string) $this->db->insertID();
        $this->withSession($this->admin)->get('admin/sso')->assertSee('NIP duplikat');
        $this->manage('link', ['pegawai_id' => '2', 'menara_id' => 'missing'])->assertSessionHas('error');
        $this->manage('link', ['pegawai_id' => '2', 'menara_id' => 'm-2'])->assertSessionHas('success');
        $this->manage('link', ['pegawai_id' => '3', 'menara_id' => 'm-2'])->assertSessionHas('error');
        $this->manage('resolve', ['conflict_id' => $conflictId])->assertSessionHas('success');
        $this->withSession($this->admin)->get('admin/sso')->assertDontSee('NIP duplikat');
        $this->passwordLogin('staf')->assertSessionHas('logged_in', true);
        $identity = session()->get();
        $this->manage('deactivate', ['pegawai_id' => '2'])->assertSessionHas('success');
        $this->withSession($identity)->get('login')->assertStatus(200);
        $this->assertNull(session()->get('logged_in'));
        $this->passwordLogin('staf')->assertSessionHas('error');
        $this->manage('activate', ['pegawai_id' => '2'])->assertSessionHas('success');
        $this->db->table('menara_pegawai')->where('menara_id', 'm-2')->update(['deleted' => 1]);
        $this->passwordLogin('staf')->assertSessionHas('error');
        $this->withSession($identity)->get('login')->assertStatus(200);
        $this->assertNull(session()->get('logged_in'));
    }

    public function testNonAdminAndAnonymousUsersCannotManageSso(): void
    {
        $this->withSession([])->get('admin/sso')->assertRedirectTo(base_url('auth/login'));
        $this->passwordLogin('staf');
        $this->postForm('admin/sso', ['action' => 'deactivate', 'pegawai_id' => '1'], session()->get())->assertRedirectTo(base_url('meeting/calendar'));
        $this->assertSame(1, $this->db->table('pegawai')->where('id', 1)->get()->getRowArray()['is_active']);
    }

    public function testMissingCsrfTokenCannotChangeSettings(): void
    {
        $this->expectException(SecurityException::class);
        $this->withSession($this->admin)->post('admin/sso', ['action' => 'deactivate', 'pegawai_id' => '2']);
    }

    public function testMissingCsrfTokenCannotPerformLogout(): void
    {
        $this->expectException(SecurityException::class);
        $this->withSession($this->admin)->post('logout', []);
    }
}
