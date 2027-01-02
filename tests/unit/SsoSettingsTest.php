<?php

use App\Libraries\AccountsOidc;
use App\Libraries\MenaraDirectory;
use App\Libraries\SsoSettings;
use App\Models\PegawaiModel;
use CodeIgniter\Debug\Toolbar;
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
    private const NIP = '198501012010011002';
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
        $this->db->table('menara_pegawai')->insert(['menara_id' => 'm-2', 'nip' => self::NIP, 'nama' => 'Staf', 'status' => 'AKTIF']);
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

    private function manage(string $action, array $fields = [], ?array $session = null): TestResponse
    {
        $session ??= in_array($action, ['link', 'replace'], true) ? $_SESSION : $this->admin;
        return $this->postForm('admin/sso', ['action' => $action] + $fields, $session);
    }

    private function snapshot(): void
    {
        (new MenaraDirectory($this->db))->sync(fn () => ['hasMore' => false, 'snapshotCursor' => 'one', 'data' => [
            ['id' => 'm-2', 'nip' => self::NIP, 'status' => 'AKTIF', 'namaLengkap' => 'Staf', 'unitKerja' => null],
        ]], snapshot: true);
    }

    private function linkForm(string $role = 'Pegawai'): array
    {
        $page = $this->withSession($this->admin)->get('admin/sso');
        $page->assertStatus(200);
        $body = $page->response()->getBody();
        $this->assertSame(1, preg_match('/<details\b[^>]*>(?:(?!<\/details>).)*?value="link".*?<\/details>/s', $body, $review));
        foreach (['Periksa tautan', 'Staf (staf)', self::NIP, $role, 'm-2', 'AKTIF', 'Hubungkan akun'] as $text) {
            $this->assertStringContainsString($text, strip_tags($review[0]));
        }
        preg_match_all('/name="(pegawai_id|menara_id|revision)" value="([^"]+)"/', $review[0], $fields);
        $data = array_combine($fields[1], array_map('html_entity_decode', $fields[2]));
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $data['revision']);
        return $data;
    }

    private function designate(): void
    {
        $this->manage('emergency', ['pegawai_id' => '1', 'password' => self::PASSWORD])->assertSessionHas('success');
    }

    private function passwordLogin(string $username): TestResponse
    {
        return $this->postForm('auth/login', ['username' => $username, 'password' => self::PASSWORD]);
    }

    public function testEmergencyAdminCanConfirmExistingLocalPassword(): void
    {
        $password = 'contoh1234';
        $hash = password_hash($password, PASSWORD_BCRYPT, ['cost' => 4]);
        $this->db->table('pegawai')->where('id', 3)->update(['password' => $hash]);
        $this->manage('emergency', ['pegawai_id' => '3', 'password' => $password])->assertSessionHas('success');
        $this->assertSame(3, $this->db->table('sso_settings')->get()->getRowArray()['emergency_pegawai_id']);
        $this->assertSame($hash, $this->db->table('pegawai')->where('id', 3)->get()->getRowArray()['password']);
    }

    public function testReadinessSwitchAndEmergencyAuditAlsoWorkWhenProviderIsUnavailable(): void
    {
        $this->withSession([])->get('login')->assertDontSee('Masuk dengan Accounts');
        $this->withSession([])->get('sso/start')->assertRedirectTo(site_url('login'));
        $this->manage('enable')->assertSessionHas('error');
        $this->assertSame(0, $this->db->table('sso_settings')->get()->getRowArray()['enabled']);
        $this->manage('emergency', ['pegawai_id' => '3', 'password' => ''])->assertSessionHas('error');
        $this->manage('emergency', ['pegawai_id' => '2', 'password' => self::PASSWORD])->assertSessionHas('error');
        $this->manage('emergency', ['pegawai_id' => '1', 'password' => 'wrong-test-only-passphrase'])->assertSessionHas('error');
        $this->assertStringNotContainsString('wrong-test-only-passphrase', serialize($_SESSION));
        $this->assertNull($this->db->table('sso_settings')->get()->getRowArray()['emergency_pegawai_id']);
        $this->designate();
        $this->assertStringNotContainsString(self::PASSWORD, serialize($_SESSION));
        $this->passwordLogin('cadangan')->assertSessionHas('logged_in', true);
        $this->passwordLogin('staf')->assertSessionHas('logged_in', true);
        $ordinary = session()->get();
        $this->withSession($this->admin)->get('admin/sso')->assertDontSee('Hubungkan akun');
        $this->snapshot();
        $this->manage('link', $this->linkForm())->assertSessionHas('success');
        $this->db->table('menara_sync')->update(['cursor' => null]);
        $this->manage('enable')->assertSessionHas('error');
        $this->db->table('menara_sync')->update(['cursor' => 'one']);
        $this->manage('enable')->assertSessionHas('success');
        $this->assertSame(1, $this->db->table('sso_settings')->get()->getRowArray()['enabled']);
        $this->db->table('menara_sync_runs')->update(['status' => 'failed']);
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

    public function testReadySyncDoesNotReplaceTheOtherActivationRequirements(): void
    {
        $this->snapshot();
        $this->db->table('pegawai')->where('id', 2)->update(['menara_id' => 'm-2']);
        $this->manage('enable')->assertSessionHas('error');
        $this->assertStringContainsString('admin darurat', session('error'));
        $this->designate();
        $this->db->table('pegawai')->where('id', 2)->update(['is_active' => 0]);
        $this->manage('enable')->assertSessionHas('error');
        $this->assertStringContainsString('akun aktif', session('error'));
        $this->db->table('pegawai')->where('id', 2)->update(['is_active' => 1]);
        Services::injectMock('accounts', new AccountsOidc('http://invalid', '', '', 'http://localhost'));
        $this->manage('enable')->assertSessionHas('error');
        $this->assertStringContainsString('konfigurasi Accounts', session('error'));
        $this->assertSame(0, $this->db->table('sso_settings')->get()->getRowArray()['enabled']);
    }

    public function testEnableRechecksDirectoryAfterRenderingAndShowsTheSameReason(): void
    {
        $this->designate();
        $this->snapshot();
        $this->manage('link', $this->linkForm())->assertSessionHas('success');
        $settings = new SsoSettings($this->db);
        $sync = $this->db->table('menara_sync')->get()->getRowArray();
        $run = $this->db->table('menara_sync_runs')->get()->getRowArray();
        $old = date('Y-m-d H:i:s', time() - 3600);
        foreach ([
            [[], ['status' => 'running'], 'belum selesai'],
            [[], ['status' => 'failed'], 'terakhir gagal'],
            [['last_sync_at' => $old, 'last_snapshot_at' => $old], ['started_at' => $old, 'finished_at' => $old], '30 menit'],
            [['last_snapshot_at' => date('Y-m-d H:i:s', time() - 37 * 3600)], [], '36 jam'],
            [['requested_at' => $old], [], 'Permintaan belum selesai'],
            [['cursor' => ' invalid'], [], 'sinkronisasi penuh'],
            [['revision' => 0], [], 'belum dapat diverifikasi'],
            [[], ['finished_at' => null], 'belum dapat diverifikasi'],
            [[], null, 'belum dapat diverifikasi'],
            [null, [], 'sinkronisasi penuh'],
        ] as [$state, $history, $reason]) {
            $this->assertSame([], $settings->overview()['requirements']);
            $this->db->table('menara_sync')->emptyTable();
            $this->db->table('menara_sync_runs')->emptyTable();
            if ($state !== null) {
                $this->db->table('menara_sync')->insert($state + $sync);
            }
            if ($history !== null) {
                $this->db->table('menara_sync_runs')->insert($history + $run);
            }
            $this->manage('enable')->assertSessionHas('error');
            $this->assertSame(0, $this->db->table('sso_settings')->get()->getRowArray()['enabled']);
            $warning = session('error');
            $this->assertStringContainsString($reason, $warning);
            $this->assertSame([$warning], $settings->overview()['requirements']);
            if ($reason === 'belum selesai') {
                $page = $this->withSession($this->admin)->get('admin/sso');
                $page->assertSee($warning);
                $this->assertMatchesRegularExpression('/<button[^>]*value="enable"[^>]*disabled/', $page->response()->getBody());
            }
            $this->db->table('menara_sync')->replace($sync);
            $this->db->table('menara_sync_runs')->replace($run);
        }
        $this->manage('enable')->assertSessionHas('success');
    }

    public function testAdminChangesBetweenAuthenticationAndWriteBlockSettingsAndEmployeeUpdates(): void
    {
        $settings = new SsoSettings($this->db);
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
        $this->db->table('sso_settings')->update(['sync_identity' => 0, 'auto_create' => 1, 'provision_unit' => 'A']);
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
        $options = ['sync_identity' => '1'];
        $this->db->table('pegawai')->where('id', 2)->update(['menara_id' => 'm-2', 'nama' => 'Lama']);
        $this->manage('automation', $options)->assertSessionHas('error');
        $directory = new MenaraDirectory($this->db);
        $directory->sync(fn () => ['hasMore' => false, 'snapshotCursor' => 'test', 'data' => [
            ['id' => 'm-2', 'nip' => self::NIP, 'status' => 'AKTIF', 'namaLengkap' => 'Staf', 'unitKerja' => null],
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
        $this->assertSame(0, (int) $settings['auto_create']);
        $this->assertSame(1, (int) $settings['sync_identity']);
        $this->assertNull($settings['provision_unit']);
        $this->manage('request_sync')->assertSessionHas('success');
        $this->assertNotNull($this->db->table('menara_sync')->where('id', 1)->get()->getRowArray()['requested_at']);
        $directory->sync(fn () => ['hasMore' => false, 'nextCursor' => 'test', 'data' => []]);
        $this->assertSame('Staf', (new PegawaiModel($this->db))->find(2)['nama']);
        $this->assertSame(0, $this->db->table('pegawai')->where('menara_id', 'new')->countAllResults());
        $this->manage('automation', $options + ['preview' => $token[1]])->assertSessionHas('error');
        $this->manage('automation')->assertSessionHas('success');
        $settings = $this->db->table('sso_settings')->where('id', 1)->get()->getRowArray();
        $this->assertSame(0, (int) $settings['auto_create']);
        $this->assertSame(0, (int) $settings['sync_identity']);
        $this->assertNull($settings['provision_unit']);
    }

    public function testRetiredCreationOptionsCannotBePreviewedOrAppliedEvenWithValidIdentityPreview(): void
    {
        $this->designate();
        $directory = new MenaraDirectory($this->db);
        $this->db->table('sso_settings')->update(['auto_create' => 1, 'provision_unit' => 'A']);
        $directory->sync(fn () => ['hasMore' => false, 'snapshotCursor' => 'test', 'data' => [
            ['id' => 'm-2', 'nip' => self::NIP, 'status' => 'AKTIF', 'namaLengkap' => 'Staf', 'unitKerja' => null],
            ['id' => 'new', 'nip' => '198501012010011004', 'namaLengkap' => 'Baru', 'status' => 'AKTIF', 'unitKerja' => ['code' => 'A']],
        ]]);
        $service = new SsoSettings($this->db);
        $options = ['sync_identity' => '1'];
        $overview = $service->overview(['simulate' => '1'] + $options);
        $this->assertFalse($overview['automated']);
        $this->assertSame(['sync_identity' => 1], $overview['options']);
        $this->assertTrue($overview['preview']['ready']);
        $preview = $overview['preview']['token'];
        foreach ([['auto_create' => '1'], ['auto_create' => '0'], ['provision_unit' => 'A'], ['provision_scope' => 'all'],
            ['provision_scope' => 'unit:A'], ['auto_create' => ['1']], ['sync_identity' => ['1']], ['sync_identity' => '2']] as $invalid) {
            $this->assertNull($service->overview($invalid + ['simulate' => '1'] + $options)['preview']);
            $this->manage('automation', $invalid + $options + ['preview' => $preview])->assertSessionHas('error');
        }
        $this->manage('request_sync', ['auto_create' => '1'])->assertSessionHas('error');
        $this->assertNull($directory->state()['requested_at']);
        $this->assertSame(0, (int) $this->db->table('sso_settings')->get()->getRowArray()['sync_identity']);
        $this->assertSame(3, $this->db->table('pegawai')->countAllResults());
        $this->assertNull((new PegawaiModel($this->db))->find(2)['menara_id']);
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

    private function prepareReplacement(): array
    {
        $this->designate();
        $this->snapshot();
        $this->db->table('pegawai')->where('id', 2)->update(['menara_id' => 'm-2']);
        $this->db->table('menara_pegawai')->where('menara_id', 'm-2')->update(['deleted' => 1]);
        $this->db->table('menara_pegawai')->insert([
            'menara_id' => 'M-2', 'nama' => 'Staf Baru', 'nip' => self::NIP, 'status' => 'CUTI',
        ]);
        return $this->replacementForm();
    }

    private function replacementForm(): array
    {
        $page = $this->withSession($this->admin)->get('admin/sso');
        $page->assertSee('Ganti ID Menara');
        $this->assertSame(1, preg_match('/name="revision" value="([a-f0-9]{64})"/', $page->response()->getBody(), $revision));
        return [
            'pegawai_id' => '2', 'old_menara_id' => 'm-2', 'menara_id' => 'M-2',
            'confirm_nip' => self::NIP, 'revision' => $revision[1],
        ];
    }

    public function testLinkAndReplacementRequireAnEligibleEmergencyAdministrator(): void
    {
        $link = ['pegawai_id' => '2', 'menara_id' => 'm-2'];
        $this->withSession($this->admin)->get('admin/sso')->assertDontSee('Hubungkan akun');
        $this->manage('link', $link)->assertSessionHas('error');
        $this->assertNull((new PegawaiModel($this->db))->find(2)['menara_id']);
        $replacement = $this->prepareReplacement();
        $this->db->table('pegawai')->insert([
            'id' => 4, 'nama' => 'Lokasi', 'nip' => '000000000000000004', 'username' => 'lokasi', 'password' => '!',
        ]);
        $this->db->table('menara_pegawai')->insert(['menara_id' => 'm4', 'nip' => '000000000000000004', 'status' => 'AKTIF']);
        $page = (new SsoSettings($this->db))->overview();
        $link = ['pegawai_id' => 4, 'menara_id' => 'm4', 'revision' => $page['available'][4]['revision']];
        $replacement['revision'] = $page['replacements'][2]['revision'];
        $normal = ['is_admin' => 1, 'admin_suspended' => 0, 'sso_only' => 0, 'is_active' => 1, 'menara_id' => null];
        foreach ([[null, []], [99, []], [3, ['is_admin' => 0]], [3, ['admin_suspended' => 1]], [3, ['sso_only' => 1]],
            [3, ['is_active' => 0]], [3, ['menara_id' => 'other']]] as [$id, $changes]) {
            $this->db->table('pegawai')->where('id', 3)->update($changes + $normal);
            $this->db->table('sso_settings')->update(['emergency_pegawai_id' => $id]);
            $this->manage('link', $link)->assertSessionHas('error');
            $this->manage('replace', $replacement)->assertSessionHas('error');
            $this->assertNull((new PegawaiModel($this->db))->find(4)['menara_id']);
            $this->assertSame('m-2', (new PegawaiModel($this->db))->find(2)['menara_id']);
        }
    }

    public function testDebugHistorySkipsLaterPagesWhileSettingsLinkReviewIsLive(): void
    {
        $this->db->query('CREATE TABLE ruangan (id INTEGER PRIMARY KEY, nama_ruangan TEXT, tipe TEXT, is_active INTEGER)');
        // FeatureTestTrait keeps POST data across GETs; a designation POST would trigger the separate password guard.
        $this->db->table('sso_settings')->where('id', 1)->update(['emergency_pegawai_id' => 1]);
        $this->snapshot();
        $this->linkForm();
        $this->assertNotNull(session()->getTempdata('menara_links'));

        $toolbar = $this->createMock(Toolbar::class);
        $toolbar->expects($this->never())->method('prepare');
        Services::injectMock('toolbar', $toolbar);
        $this->withSession()->get('ruangan')->assertStatus(200);

        $ordinary = $this->createMock(Toolbar::class);
        $ordinary->expects($this->once())->method('prepare');
        Services::injectMock('toolbar', $ordinary);
        $this->withSession($this->admin)->get('ruangan')->assertStatus(200);
        $this->assertNull(session()->getTempdata('menara_links'));
    }

    public function testSettingsLinkRejectsOldOrChangedReviewAndPreservesConfirmedAdminHold(): void
    {
        $this->designate();
        $this->snapshot();
        $model = new PegawaiModel($this->db);
        $before = $model->find(2);
        $form = $this->linkForm();
        $session = $_SESSION;
        $this->manage('link', ['pegawai_id' => '2', 'menara_id' => 'm-2'])->assertSessionHas('error');
        $this->manage('link', $form, $this->admin)->assertSessionHas('error');
        $other = ['pegawai_id' => 3, 'password_fingerprint' => hash('sha256', $model->find(3)['password'])] + $session;
        $this->manage('link', $form, $other)->assertSessionHas('error');
        foreach ([['revision' => ''], ['revision' => [$form['revision']]], ['pegawai_id' => 3], ['menara_id' => 'M-2'],
            ['return_to' => 'pegawai'], ['is_admin' => 1], ['confirm_nip' => self::NIP]] as $altered) {
            $this->manage('link', $altered + $form, $session)->assertSessionHas('error');
        }
        foreach (['replace', 'deactivate', 'link_menara'] as $action) {
            $this->manage($action, $form, $session)->assertSessionHas('error');
        }
        $this->assertSame($before, $model->find(2));
        foreach (['is_admin' => 1, 'admin_suspended' => 1, 'access_version' => 1, 'username' => 'baru', 'nama' => 'Baru'] as $key => $value) {
            $this->db->table('pegawai')->where('id', 2)->update([$key => $value]);
            $this->manage('link', $form, $session)->assertSessionHas('error');
            $this->assertSame(array_replace($before, [$key => $value]), $model->find(2));
            $this->db->table('pegawai')->where('id', 2)->update([$key => $before[$key]]);
        }
        $original = $this->db->table('menara_pegawai')->get()->getRowArray();
        foreach (['nama' => 'Resmi', 'status' => 'CUTI', 'unit_code' => 'B'] as $key => $value) {
            $this->db->table('menara_pegawai')->update([$key => $value]);
            $this->manage('link', $form, $session)->assertSessionHas('error');
            $this->db->table('menara_pegawai')->update([$key => $original[$key]]);
        }
        $this->db->table('sso_settings')->update(['sync_identity' => 1]);
        $this->manage('link', $form, $session)->assertSessionHas('error');
        $this->db->table('sso_settings')->update(['sync_identity' => 0]);
        (new MenaraDirectory($this->db))->sync(fn () => ['hasMore' => false, 'nextCursor' => 'one', 'data' => []]);
        $this->manage('link', $form, $session)->assertSessionHas('error');
        $this->assertSame($before, $model->find(2));
        $this->db->table('pegawai')->where('id', 2)->update(['is_admin' => 1, 'admin_suspended' => 1]);
        $old = $this->linkForm('Admin ditangguhkan');
        $fresh = $this->linkForm('Admin ditangguhkan');
        $this->manage('link', $old)->assertSessionHas('error');
        $this->manage('link', $fresh)->assertSessionHas('success');
        $this->assertSame(array_replace($before, ['is_admin' => 1, 'admin_suspended' => 1, 'menara_id' => 'm-2']), $model->find(2));
        $this->manage('link', $fresh)->assertSessionHas('error');
        $this->db->table('menara_sync_runs')->update(['status' => 'failed']);
        $this->manage('unlink', ['pegawai_id' => '2', 'menara_id' => 'm-2'])->assertSessionHas('success');
        $this->assertNull($model->find(2)['menara_id']);
    }

    public function testNewLinksAndReplacementStopDuringPartialChangesUntilDuplicatesAreKnown(): void
    {
        $this->prepareReplacement();
        $this->db->table('menara_pegawai')->insert([
            'menara_id' => 'm-3', 'nama' => 'Admin', 'nip' => '198501012010011003', 'status' => 'AKTIF',
        ]);
        $directory = new MenaraDirectory($this->db);
        $settings = new SsoSettings($this->db);
        $page = $settings->overview();
        $link = ['action' => 'link', 'pegawai_id' => 3, 'menara_id' => 'm-3', 'revision' => $page['available'][3]['revision']];
        $replace = ['action' => 'replace', 'pegawai_id' => 2, 'old_menara_id' => 'm-2', 'menara_id' => 'M-2',
            'confirm_nip' => self::NIP, 'revision' => $page['replacements'][2]['revision']];
        $assertBlocked = function () use ($settings, $link, $replace, $directory) {
            foreach ([$link, $replace] as $input) {
                try {
                    $settings->change($input, 1);
                    $this->fail('Partial directory accepted.');
                } catch (DomainException $e) {
                    $this->assertStringContainsString('Sinkronisasi', $e->getMessage());
                }
            }
            $page = $settings->overview();
            $this->assertSame([], $page['available']);
            $this->assertSame([], $page['replacements']);
            $this->assertSame(1, $directory->link());
            try {
                $directory->link(true);
                $this->fail('Partial directory applied via CLI.');
            } catch (DomainException $e) {
                $this->assertStringContainsString('Sinkronisasi', $e->getMessage());
            }
            $this->assertSame(['m-2', null], array_column($this->db->table('pegawai')->whereIn('id', [2, 3])->orderBy('id')->get()->getResultArray(), 'menara_id'));
            $this->assertSame(0, $this->db->table('auth_logs')->countAllResults());
            $this->assertSame(0, $this->db->table('menara_conflicts')->countAllResults());
        };
        try {
            $directory->sync(function ($path, $query) use ($assertBlocked) {
                if ($query['since'] === 'one') {
                    return ['hasMore' => true, 'nextCursor' => 'partial', 'data' => [
                        ['action' => 'UPDATE', 'pegawai' => ['id' => 'm-3', 'status' => 'CUTI']],
                    ]];
                }
                $assertBlocked();
                throw new RuntimeException('Interrupted');
            });
            $this->fail('Interrupted sync accepted.');
        } catch (RuntimeException $e) {
            $this->assertSame('Interrupted', $e->getMessage());
        }
        $assertBlocked();
        $directory->sync(fn () => ['hasMore' => false, 'nextCursor' => 'end', 'data' => [
            ['action' => 'CREATE', 'pegawai' => ['id' => 'other', 'nip' => '198501012010011003', 'status' => 'AKTIF']],
            ['action' => 'CREATE', 'pegawai' => ['id' => 'third', 'nip' => self::NIP, 'status' => 'AKTIF']],
        ]]);
        $this->assertNull($directory->activity()['warning']);
        $page = $settings->overview();
        $this->assertSame([], $page['available']);
        $this->assertSame([], $page['replacements']);
        $this->assertSame(0, $directory->link(true));
    }

    public function testMissingSyncStateDoesNotBlockEmergencyRecovery(): void
    {
        $this->designate();
        $this->db->table('menara_sync')->emptyTable();
        $this->db->table('sso_settings')->update(['enabled' => 1]);
        $this->passwordLogin('cadangan')->assertSessionHas('logged_in', true);
        $emergency = session()->get();
        $page = $this->withSession($emergency)->get('admin/sso?simulate=1&sync_identity=1');
        $page->assertStatus(200);
        $page->assertSee('Penautan dan penggantian ID belum tersedia');
        $page->assertSee('Nonaktifkan SSO');
        $page->assertDontSee('Hubungkan akun');
        $this->postForm('admin/sso', ['action' => 'disable'], $emergency)->assertSessionHas('success');
        $this->passwordLogin('staf')->assertSessionHas('logged_in', true);
    }

    public function testManualLinkRejectsInvalidNipsInactiveOrAmbiguousAccountsAndOwners(): void
    {
        $this->designate();
        $this->snapshot();
        $link = $this->linkForm();
        $model = new PegawaiModel($this->db);
        foreach (['', '12345', '12345678901234567X', '１９８５０１０１２０１００１１００２', self::NIP . "\n", null] as $nip) {
            $this->db->table('menara_pegawai')->update(['nip' => $nip]);
            $this->db->table('pegawai')->where('id', 2)->update(['nip' => $nip ?? self::NIP]);
            $this->manage('link', $link)->assertSessionHas('error');
            $this->assertNull($model->find(2)['menara_id']);
        }
        $this->db->table('menara_pegawai')->update(['nip' => '198501012010011003']);
        $this->manage('link', $link)->assertSessionHas('error');
        $this->db->table('menara_pegawai')->update(['nip' => self::NIP]);
        $this->db->table('pegawai')->where('id', 2)->update(['is_active' => 0]);
        $this->manage('link', $link)->assertSessionHas('error');
        $this->db->table('pegawai')->where('id', 2)->update(['is_active' => 1]);
        $this->db->table('pegawai')->where('id', 3)->update(['menara_id' => 'm-2']);
        $this->manage('link', $link)->assertSessionHas('error');
        $this->db->table('pegawai')->where('id', 3)->update(['menara_id' => null]);
        $this->db->table('menara_pegawai')->insert(['menara_id' => 'old', 'nip' => self::NIP, 'deleted' => 1]);
        $this->manage('link', $link)->assertSessionHas('error');
        $this->assertNull($model->find(2)['menara_id']);
    }

    public function testLegacyDuplicateLocalNipBlocksLinkAndReplacement(): void
    {
        $this->designate();
        $this->snapshot();
        $link = $this->linkForm();
        // A legacy import need not have the unique local NIP constraint.
        $this->db->query('ALTER TABLE pegawai RENAME TO original_pegawai');
        $this->db->query('CREATE TABLE pegawai AS SELECT * FROM original_pegawai');
        $this->db->table('pegawai')->where('id', 3)->update(['nip' => self::NIP]);
        $this->manage('link', $link)->assertSessionHas('error');
        $this->assertNull((new PegawaiModel($this->db))->find(2)['menara_id']);
        $this->withSession($this->admin)->get('admin/sso')->assertDontSee('Hubungkan akun');
        $this->db->table('pegawai')->where('id', 3)->update(['nip' => '198501012010011003']);
        $this->db->table('sso_settings')->update(['emergency_pegawai_id' => null]);
        $replacement = $this->prepareReplacement();
        $this->db->table('pegawai')->where('id', 3)->update(['nip' => self::NIP]);
        $this->manage('replace', $replacement)->assertSessionHas('error');
        $this->assertSame('m-2', (new PegawaiModel($this->db))->find(2)['menara_id']);
    }

    public function testConfirmedReplacementKeepsOwnershipAndRequiresSeparateAdminApproval(): void
    {
        $this->db->table('pegawai')->where('id', 2)->update([
            'is_admin' => 1, 'sso_only' => 1, 'no_hp' => '081234567890', 'terima_notif_zoom' => 1, 'access_version' => 5,
        ]);
        $fields = $this->prepareReplacement();
        $model = new PegawaiModel($this->db);
        $before = $model->find(2);
        $old = $this->db->table('menara_pegawai')->where('menara_id', 'm-2')->get()->getRowArray();
        $this->db->query('CREATE TABLE meeting (id INTEGER PRIMARY KEY, pegawai_id INTEGER, created_by INTEGER, handover_history TEXT)');
        $this->db->query("INSERT INTO meeting VALUES (5, 2, 3, 'history')");
        $this->db->query("INSERT INTO wa_message_queue (meta_meeting_id, meta_pegawai_id, meta_kind, status) VALUES "
            . "(5,2,'meeting_handover','pending'), (5,2,'new_meeting','pending'), (5,3,'meeting_approved','pending')");
        $this->manage('replace', $fields)->assertSessionHas('success');
        $this->manage('replace', $fields)->assertSessionHas('error');
        $after = $model->find(2);
        $this->assertSame(array_replace($before, ['menara_id' => 'M-2', 'access_version' => 6, 'admin_suspended' => 1]), $after);
        $this->assertSame(3, $this->db->table('pegawai')->countAllResults());
        $this->assertSame($old, $this->db->table('menara_pegawai')->where('menara_id', 'm-2')->get()->getRowArray());
        $this->assertSame(['id' => 5, 'pegawai_id' => 2, 'created_by' => 3, 'handover_history' => 'history'], $this->db->table('meeting')->get()->getRowArray());
        $queue = $this->db->table('wa_message_queue')->orderBy('id')->get()->getResultArray();
        $this->assertSame(['cancelled', 'pending', 'pending'], array_column($queue, 'status'));
        $this->assertSame([2, 2, 3], array_column($queue, 'meta_pegawai_id'));
        $this->assertSame(1, $this->db->table('auth_logs')->where('pegawai_id', 2)->countAllResults());
        $this->db->table('sso_settings')->update(['enabled' => 1]);
        $access = new App\Libraries\AccountAccess($this->db);
        $this->assertFalse($access->ssoLogin(['sso_menara_id' => 'm-2', 'sso_expires_at' => time() + 600]));
        $this->assertTrue($access->ssoLogin(['sso_menara_id' => 'M-2', 'sso_expires_at' => time() + 600]));
        $this->assertFalse(session('is_admin'));
        $this->postForm('pegawai/update/2', [
            'revision' => PegawaiModel::revision($after), 'is_admin' => '1', 'confirm_admin' => '1',
        ], ['auth_method' => 'emergency'] + $this->admin)->assertSessionHas('success');
        $this->assertSame(0, $model->find(2)['admin_suspended']);
    }

    public function testReplacementRejectsTamperingAndStaleOrUncertainIdentitiesWithoutRevocation(): void
    {
        $fields = $this->prepareReplacement();
        $session = $_SESSION;
        $this->db->query("INSERT INTO wa_message_queue (meta_pegawai_id, meta_kind, status) VALUES (2,'meeting_approved','pending')");
        $model = new PegawaiModel($this->db);
        $original = $model->find(2);
        foreach (['confirm_nip' => '', 'revision' => 'stale', 'old_menara_id' => 'M-2', 'menara_id' => 'm-2', 'pegawai_id' => '1'] as $key => $value) {
            $this->manage('replace', [$key => $value] + $fields)->assertSessionHas('error');
        }
        $this->manage('link', $fields)->assertSessionHas('error');
        $this->db->table('pegawai')->where('id', 3)->update(['menara_id' => 'M-2']);
        $this->manage('replace', $fields)->assertSessionHas('error');
        $this->db->table('pegawai')->where('id', 3)->update(['menara_id' => null]);
        $this->db->table('menara_pegawai')->insert(['menara_id' => 'extra', 'status' => 'AKTIF', 'nip' => self::NIP]);
        $this->manage('replace', $fields)->assertSessionHas('error');
        $this->db->table('menara_pegawai')->where('menara_id', 'extra')->delete();
        foreach ([['status' => 'AKTIF'], ['status' => 'CUTI'], ['status' => null], ['status' => 'UNKNOWN'],
            ['nip' => null], ['nip' => '123'], ['nip' => '198501012010011003']] as $change) {
            $this->db->table('menara_pegawai')->where('menara_id', 'm-2')->update($change + ['deleted' => 0, 'status' => 'PINDAH', 'nip' => self::NIP]);
            $this->withSession($this->admin)->get('admin/sso')->assertDontSee('Ganti ID Menara');
            $this->manage('replace', $fields, $session)->assertSessionHas('error');
        }
        $this->db->table('menara_pegawai')->where('menara_id', 'm-2')->update(['deleted' => 1, 'nip' => self::NIP, 'status' => 'AKTIF']);
        foreach ([['deleted' => 1], ['status' => 'PENSIUN'], ['nip' => null], ['nip' => '198501012010011003'], ['nama' => 'Berubah']] as $change) {
            $this->db->table('menara_pegawai')->where('menara_id', 'M-2')->update($change + ['deleted' => 0, 'nip' => self::NIP, 'status' => 'CUTI']);
            $this->manage('replace', $fields)->assertSessionHas('error');
        }
        $this->assertSame($original, $model->find(2));
        $this->assertSame('pending', $this->db->table('wa_message_queue')->get()->getRowArray()['status']);
        $this->assertSame(0, $this->db->table('auth_logs')->countAllResults());
    }

    public function testOnlyCurrentAdminCanReplaceAndAuditFailureRollsBackSessionAndQueueChanges(): void
    {
        $fields = $this->prepareReplacement();
        $model = new PegawaiModel($this->db);
        $this->db->table('pegawai')->where('id', 2)->update(['is_admin' => 1]);
        $this->manage('replace', $fields)->assertSessionHas('error');
        $this->assertSame('m-2', $model->find(2)['menara_id']);
        $fields = $this->replacementForm();
        $admin = $model->find(1);
        $this->db->table('pegawai')->insert([
            'id' => 4, 'nama' => 'Pegawai', 'nip' => '000000000000000004', 'username' => 'user', 'password' => $admin['password'],
        ]);
        $this->passwordLogin('user')->assertSessionHas('logged_in', true);
        $this->postForm('admin/sso', ['action' => 'replace'] + $fields, session()->get())->assertRedirectTo(base_url('meeting/calendar'));
        $this->db->query("INSERT INTO wa_message_queue (meta_pegawai_id, meta_kind, status) VALUES (2,'meeting_approved','pending')");
        $this->db->query("CREATE TRIGGER stop_audit BEFORE INSERT ON auth_logs BEGIN SELECT RAISE(ABORT,'blocked'); END");
        $fields = $this->replacementForm();
        $this->manage('replace', $fields)->assertSessionHas('error');
        $this->assertSame('m-2', $model->find(2)['menara_id']);
        $this->assertSame(0, $model->find(2)['access_version']);
        $this->assertSame('pending', $this->db->table('wa_message_queue')->get()->getRowArray()['status']);
    }

    public function testIntentionalUnlinkCannotBypassHistoricalNipCollision(): void
    {
        $fields = $this->prepareReplacement();
        $this->manage('replace', $fields)->assertSessionHas('success');
        $this->manage('unlink', ['pegawai_id' => '2', 'menara_id' => 'M-2'])->assertSessionHas('success');
        $this->manage('link', ['pegawai_id' => '2', 'menara_id' => 'M-2'])->assertSessionHas('error');
        $this->withSession($this->admin)->get('admin/sso')->assertDontSee('Hubungkan akun');
        $this->assertSame(0, (new MenaraDirectory($this->db))->link(true));
        $this->assertNull((new PegawaiModel($this->db))->find(2)['menara_id']);
    }

    public function testResolvedHistoryDoesNotBlockNameSyncOrReopenDuplicateConflictsUnlessOldIdReturns(): void
    {
        $this->prepareReplacement();
        $this->db->table('pegawai')->where('id', 2)->update(['is_active' => 0]);
        $this->db->table('menara_pegawai')->where('menara_id', 'm-2')->update(['deleted' => 0, 'status' => 'PENSIUN']);
        $this->db->table('sso_settings')->update(['auto_create' => 1, 'sync_identity' => 1]);
        $this->db->table('menara_sync')->update(['cursor' => 'base']);
        $directory = new MenaraDirectory($this->db);
        $directory->sync(fn () => ['hasMore' => false, 'nextCursor' => 'base', 'data' => []]);
        $this->assertSame(0, $directory->link(true));
        $this->assertSame('m-2', (new PegawaiModel($this->db))->find(2)['menara_id']);
        $this->assertSame(3, $this->db->table('pegawai')->countAllResults());
        $this->manage('replace', $this->replacementForm())->assertSessionHas('success');
        $duplicates = $this->db->table('menara_conflicts')->where('reason', 'NIP ganda di Menara')->get()->getResultArray();
        $this->assertNotEmpty($duplicates);
        foreach ($duplicates as $duplicate) {
            $this->manage('resolve', ['conflict_id' => $duplicate['id']])->assertSessionHas('success');
        }
        $directory->sync(fn () => ['hasMore' => false, 'nextCursor' => 'base', 'data' => []]);
        $this->assertSame(0, $directory->link(true));
        $employee = (new PegawaiModel($this->db))->find(2);
        $this->assertSame('M-2', $employee['menara_id']);
        $this->assertSame('Staf Baru', $employee['nama']);
        $this->assertSame(0, $employee['is_active']);
        $this->assertSame(0, $this->db->table('menara_conflicts')->where('reason', 'NIP ganda di Menara')->countAllResults());
        $directory->sync(fn () => ['hasMore' => false, 'nextCursor' => 'returned', 'data' => [
            ['action' => 'UPDATE', 'pegawai' => ['id' => 'm-2', 'status' => 'AKTIF']],
        ]]);
        $this->assertGreaterThan(0, $this->db->table('menara_conflicts')->where('reason', 'NIP ganda di Menara')->countAllResults());
        $this->assertSame(3, $this->db->table('pegawai')->countAllResults());
    }

    public function testRevokedLinkedAccountCannotBeUnlinkedToRestoreLocalAccess(): void
    {
        $this->designate();
        $this->snapshot();
        $this->manage('link', $this->linkForm())->assertSessionHas('success');
        $this->db->table('menara_pegawai')->where('menara_id', 'm-2')->update(['status' => 'PENSIUN']);
        $this->manage('unlink', ['pegawai_id' => '2', 'menara_id' => 'm-2'])->assertSessionHas('error');
        $this->assertSame('m-2', $this->db->table('pegawai')->where('id', 2)->get()->getRowArray()['menara_id']);
    }

    public function testAdminCanReviewConflictLinkOnceAndRevokeLocalAccessEvenWhenSsoIsOff(): void
    {
        $this->designate();
        $this->snapshot();
        $this->db->table('menara_conflicts')->insert([
            'pegawai_id' => 2, 'menara_id' => 'm-2', 'reason' => 'NIP duplikat', 'created_at' => date('Y-m-d H:i:s'),
        ]);
        $conflictId = (string) $this->db->insertID();
        $this->withSession($this->admin)->get('admin/sso')->assertSee('NIP duplikat');
        $form = $this->linkForm();
        $this->manage('link', ['menara_id' => 'missing'] + $form)->assertSessionHas('error');
        $this->manage('link', $form)->assertSessionHas('success');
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
