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

    public function testAdminChangesBetweenAuthenticationAndWriteBlockSettingsAndEmployeeUpdates(): void
    {
        $settings = new App\Libraries\SsoSettings($this->db);
        $model = new PegawaiModel($this->db);
        $original = $model->find(2);
        $actor = $model->find(1);
        session()->set($this->admin + ['access_version' => 0]);
        foreach ([['is_admin' => 0], ['admin_suspended' => 1], ['access_version' => 1], ['is_active' => 0]] as $change) {
            $this->db->table('pegawai')->where('id', 1)->update($change + array_intersect_key($actor, array_flip([
                'is_admin', 'admin_suspended', 'access_version', 'is_active',
            ])));
            try {
                $settings->change(['action' => 'deactivate', 'pegawai_id' => 2], 1);
                $this->fail('A stale administrator session changed the account.');
            } catch (DomainException $e) {
                $this->assertStringContainsString('admin', $e->getMessage());
            }
            $model->updateFromRevision(2, PegawaiModel::revision($original), ['is_admin' => '1']);
            $this->assertSame($original, $model->find(2));
        }
    }

    public function testManagedModeRejectsManualCreateAndDeleteUntilReleased(): void
    {
        $candidate = ['nama' => 'Pegawai Baru', 'nip' => '198501012010011004', 'username' => 'baru', 'password' => 'test-only'];
        $this->db->table('sso_settings')->update(['sync_identity' => 1]);
        $this->postForm('pegawai/create', $candidate, $this->admin)->assertSessionHas('error');
        $this->postForm('pegawai/delete/2', [], $this->admin)->assertSessionHas('error');
        $this->assertSame(3, $this->db->table('pegawai')->countAllResults());
        $this->assertSame(1, $this->db->table('pegawai')->where('id', 2)->countAllResults());
        $this->db->table('sso_settings')->update(['sync_identity' => 0]);
        $this->postForm('pegawai/create', $candidate, $this->admin)->assertSessionHas('success');
        $this->assertSame(1, $this->db->table('pegawai')->where('username', 'baru')->countAllResults());
    }

    public function testRollbackRequiresExplicitReleaseOfSuspendedAdminGrant(): void
    {
        $this->db->table('pegawai')->where('id', 3)->update(['admin_suspended' => 1, 'is_active' => 0]);
        $migration = new App\Database\Migrations\AutomateMenara(new CodeIgniter\Database\SQLite3\Forge($this->db));
        try {
            $migration->down();
            $this->fail('Rollback would silently restore admin access.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('admin', $e->getMessage());
        }
        $this->assertTrue($this->db->tableExists('menara_sync_runs'));
        $employee = $this->db->table('pegawai')->where('id', 3)->get()->getRowArray();
        $this->postForm('pegawai/update/3', [
            'revision' => PegawaiModel::revision($employee), 'is_admin' => '1', 'confirm_admin' => '1',
        ], $this->admin)->assertSessionHas('errors');
        $this->postForm('pegawai/update/3', [
            'revision' => PegawaiModel::revision($employee), 'is_admin' => '0',
        ], $this->admin)->assertSessionHas('success');
        $this->assertSame(0, $this->db->table('pegawai')->where('id', 3)->get()->getRowArray()['admin_suspended']);
        $migration->down();
        $this->assertSame(0, $this->db->table('pegawai')->where('id', 3)->get()->getRowArray()['is_admin']);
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

    public function testAutomationSettingsAndSyncRequestAreAdminControlled(): void
    {
        $this->designate();
        $options = ['auto_create' => '1', 'sync_identity' => '1', 'provision_unit' => 'UNIT-A'];
        $this->manage('automation', $options)->assertSessionHas('error');
        $directory = new App\Libraries\MenaraDirectory($this->db);
        $directory->sync(fn () => ['hasMore' => false, 'snapshotCursor' => 'test', 'data' => [
            ['id' => 'm-2', 'nip' => '198501012010011002', 'status' => 'AKTIF'],
            ['id' => 'new', 'nip' => '198501012010011004', 'namaLengkap' => 'Pegawai Baru',
                'status' => 'AKTIF', 'unitKerja' => ['code' => 'UNIT-A']],
        ]]);
        $page = $this->withSession($this->admin)->get('admin/sso?simulate=1&' . http_build_query($options));
        $page->assertStatus(200);
        $this->assertSame(1, preg_match('/name="preview" value="([a-f0-9]{64})"/', $page->response()->getBody(), $token));
        $this->assertSame(0, $this->db->table('sso_settings')->get()->getRowArray()['auto_create']);
        $this->assertSame(3, $this->db->table('pegawai')->countAllResults());
        $this->manage('automation', $options + ['preview' => $token[1]])->assertSessionHas('success');
        $settings = $this->db->table('sso_settings')->where('id', 1)->get()->getRowArray();
        $this->assertSame(1, (int) $settings['auto_create']);
        $this->assertSame(1, (int) $settings['sync_identity']);
        $this->assertSame('UNIT-A', $settings['provision_unit']);
        $this->manage('request_sync')->assertSessionHas('success');
        $this->assertNotNull($this->db->table('menara_sync')->where('id', 1)->get()->getRowArray()['requested_at']);
        $directory->sync(fn () => ['hasMore' => false, 'nextCursor' => 'test', 'data' => []]);
        $this->assertSame(1, $this->db->table('pegawai')->where('menara_id', 'new')->countAllResults());
        $this->manage('automation', $options + ['preview' => $token[1]])->assertSessionHas('error');
        $this->manage('automation', [
            'auto_create' => '0', 'sync_identity' => '0', 'provision_unit' => '',
        ])->assertSessionHas('success');
        $settings = $this->db->table('sso_settings')->where('id', 1)->get()->getRowArray();
        $this->assertSame(0, (int) $settings['auto_create']);
        $this->assertSame(0, (int) $settings['sync_identity']);
        $this->assertNull($settings['provision_unit']);
    }

    public function testGeneratedAccountRequiresSsoAndAdminRestorationRequiresLocalApproval(): void
    {
        $this->designate();
        $this->db->table('pegawai')->where('id', 2)->update([
            'menara_id' => 'm-2', 'sso_only' => 1, 'is_admin' => 1, 'admin_suspended' => 1,
        ]);
        $this->passwordLogin('staf')->assertSessionHas('error');
        $this->manage('unlink', ['pegawai_id' => '2', 'menara_id' => 'm-2'])->assertSessionHas('error');
        $this->db->table('sso_settings')->update(['enabled' => 1]);
        $access = new App\Libraries\AccountAccess($this->db);
        $this->assertTrue($access->ssoLogin(['sso_menara_id' => 'm-2', 'sso_expires_at' => time() + 600]));
        $this->assertFalse(session()->get('is_admin'));
        $user = session()->get();
        $admin = ['auth_method' => 'emergency'] + $this->admin;
        $account = $this->db->table('pegawai')->where('id', 2)->get()->getRowArray();
        $revision = PegawaiModel::revision($account);
        foreach ([['nama' => 'Ditimpa'], ['nip' => '000000000000000000'], ['password' => 'baru']] as $data) {
            $this->postForm('pegawai/update/2', ['revision' => $revision] + $data, $admin)->assertSessionHas('errors');
        }
        $this->postForm('pegawai/delete/2', [], $admin)->assertSessionHas('error');
        $this->assertSame($account, $this->db->table('pegawai')->where('id', 2)->get()->getRowArray());
        $this->postForm('pegawai/update/2', [
            'revision' => $revision, 'is_admin' => '1', 'confirm_admin' => '1', 'no_hp' => '081234567890',
        ], $admin)->assertSessionHas('success');
        $restored = $this->db->table('pegawai')->where('id', 2)->get()->getRowArray();
        $this->assertSame(0, $restored['admin_suspended']);
        $this->assertSame('081234567890', $restored['no_hp']);
        $this->withSession($user)->get('admin/sso')->assertStatus(200);
        $this->postForm('admin/sso', ['action' => 'deactivate', 'pegawai_id' => 2], $admin);
        $this->postForm('admin/sso', ['action' => 'activate', 'pegawai_id' => 2], $admin);
        $this->withSession($user)->get('admin/sso')->assertRedirectTo(base_url('auth/login'));
    }

    public function testRevokedLinkedAccountCannotBeUnlinkedToRestoreLocalAccess(): void
    {
        $this->designate();
        $this->manage('link', ['pegawai_id' => '2', 'menara_id' => 'm-2'])->assertSessionHas('success');
        $this->db->table('menara_pegawai')->where('menara_id', 'm-2')->update(['status' => 'PENSIUN']);
        $this->manage('unlink', ['pegawai_id' => '2', 'menara_id' => 'm-2'])->assertSessionHas('error');
        $this->assertSame('m-2', $this->db->table('pegawai')->where('id', 2)->get()->getRowArray()['menara_id']);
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
