<?php

use App\Commands\MenaraLink;
use App\Database\Migrations\AddMenaraUnitPolicy;
use App\Database\Migrations\AutomateMenara;
use App\Libraries\AccountAccess;
use App\Libraries\MenaraDirectory;
use App\Libraries\MenaraMembership;
use App\Libraries\SsoSettings;
use App\Models\PegawaiModel;
use CodeIgniter\Database\SQLite3\Forge;
use CodeIgniter\HTTP\CURLRequest;
use CodeIgniter\Security\Exceptions\SecurityException;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\FeatureTestTrait;
use CodeIgniter\Test\StreamFilterTrait;
use CodeIgniter\Test\TestResponse;
use Config\Services;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Tests\Support\Libraries\PegawaiTestDatabase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class MenaraMembershipTest extends CIUnitTestCase
{
    use FeatureTestTrait;
    use StreamFilterTrait;

    private const NIP = '098501012010011004';
    private const LOCAL_NIP = '198501012010011002';
    private array $admin;
    private PegawaiModel $model;
    private MenaraMembership $membership;

    protected function setUp(): void
    {
        parent::setUp();
        $this->mockSession();
        $this->db = PegawaiTestDatabase::create();
        $this->model = new PegawaiModel($this->db);
        $this->membership = new MenaraMembership($this->db);
        $http = $this->createMock(CURLRequest::class);
        $http->expects($this->never())->method('request');
        Services::injectMock('curlrequest', $http);
        $password = password_hash('test-only-local-passphrase', PASSWORD_BCRYPT, ['cost' => 4]);
        $this->db->query('INSERT INTO pegawai (id, nama, nip, username, password, is_admin) VALUES '
            . "(1, 'Cadangan', '198501012010011001', 'cadangan', ?, 1), "
            . "(2, 'Nama Lokal', '198501012010011002', 'lokal', ?, 0), "
            . "(3, 'Admin', '198501012010011003', 'admin', ?, 1)", [$password, $password, $password]);
        $this->db->table('sso_settings')->update(['emergency_pegawai_id' => 1, 'auto_create' => 1]);
        $this->admin = [
            'logged_in' => true, 'pegawai_id' => 1, 'is_admin' => true, 'auth_method' => 'emergency',
            'password_fingerprint' => hash('sha256', $password), 'access_version' => 0,
        ];
        session()->set($this->admin);
        (new MenaraDirectory($this->db))->sync(fn () => ['snapshotCursor' => 'v1', 'hasMore' => false, 'data' => [
            ['id' => 'M-4', 'namaLengkap' => 'Érika Sulis', 'nip' => self::NIP, 'status' => 'CUTI',
                'unitKerja' => ['code' => 'A-01'], 'is_admin' => true, 'nomorHp' => '0888111222333'],
            ['id' => 'm-2', 'namaLengkap' => 'Nama Resmi', 'nip' => self::LOCAL_NIP, 'status' => 'AKTIF'],
            ['id' => 'm-1', 'namaLengkap' => 'Nama Cadangan', 'nip' => '198501012010011001', 'status' => 'AKTIF'],
        ]]);
    }

    private function submit(string $uri, array $fields, ?array $session = null): TestResponse
    {
        return $this->withSession($session)->post($uri, $fields + [csrf_token() => csrf_hash()]);
    }

    private function form(string $query, string $action): array
    {
        $page = $this->submit('pegawai', ['q' => $query], $this->admin);
        $page->assertStatus(200);
        $this->assertStringContainsString('no-store', $page->response()->getHeaderLine('Cache-Control'));
        $body = $page->response()->getBody();
        $this->assertStringContainsString('data-reopen', $body);
        $this->assertStringNotContainsString(self::NIP, $body);
        $this->assertStringNotContainsString('0888111222333', $body);
        $this->assertSame(1, preg_match('/<form\b[^>]*>(?:(?!<\/form>).)*?name="action" value="' . $action . '".*?<\/form>/s', $body, $form));
        preg_match_all('/name="(action|menara_id|revision|pegawai_id|return_to)" value="([^"]+)"/', $form[0], $parts);
        $fields = array_combine($parts[1], array_map('html_entity_decode', $parts[2]));
        $this->assertSame('pegawai', $fields['return_to']);
        return $fields;
    }

    public function testLinkCommandSimulatesWithoutWritesAndOnlyAppliesAfterSuccessfulSync(): void
    {
        $command = new MenaraLink(service('logger'), service('commands'));
        $this->db->table('menara_sync_runs')->update(['status' => 'failed']);
        $this->assertSame(EXIT_SUCCESS, $command->run([]));
        $this->assertStringContainsString('Simulasi', $this->getStreamFilterBuffer());
        $this->assertStringContainsString('gagal', $this->getStreamFilterBuffer());
        $this->resetStreamFilterBuffer();
        $this->assertSame(EXIT_ERROR, $command->run(['apply' => null]));
        $this->assertStringContainsString('gagal', $this->getStreamFilterBuffer());
        $this->assertNull($this->model->find(2)['menara_id']);
        $this->assertSame(0, $this->db->table('menara_conflicts')->countAllResults());
        (new MenaraDirectory($this->db))->sync(fn () => ['hasMore' => false, 'nextCursor' => 'v1', 'data' => []]);
        $this->assertSame(EXIT_SUCCESS, $command->run([]));
        $this->assertNull($this->model->find(2)['menara_id']);
        $this->assertSame(EXIT_SUCCESS, $command->run(['apply' => null]));
        $this->assertSame('m-2', $this->model->find(2)['menara_id']);
        $this->assertNull($this->model->find(1)['menara_id']);
        $this->assertSame(3, $this->db->table('pegawai')->countAllResults());
    }

    public function testOnlyExplicitConfirmationCreatesOneSsoOnlyAccountAndRollbackCannotEnablePasswords(): void
    {
        $this->db->table('sso_settings')->update(['enabled' => 1]);
        $access = new AccountAccess($this->db);
        $verified = ['sso_menara_id' => 'M-4', 'sso_expires_at' => time() + 600];
        $this->assertFalse($access->ssoLogin($verified));
        $this->db->table('sso_settings')->update(['enabled' => 0]);
        $form = $this->form('  éRIka  ', 'add_menara');
        $this->assertSame(3, $this->db->table('pegawai')->countAllResults());
        $response = $this->submit('admin/sso', $form);
        $response->assertRedirectTo(site_url('pegawai'));
        $response->assertSessionHas('success');
        $employee = $this->model->where('menara_id', 'M-4')->first();
        $this->assertSame('Érika Sulis', $employee['nama']);
        $this->assertSame(self::NIP, $employee['nip']);
        $this->assertSame(self::NIP, $employee['username']);
        $this->assertSame(0, $employee['is_admin']);
        $this->assertSame(1, $employee['is_active']);
        $this->assertSame(1, $employee['sso_only']);
        $this->assertNull($employee['menara_origin']);
        $this->assertNull($employee['no_hp']);
        $this->assertFalse($access->localLogin(self::NIP, '!'));
        $this->assertFalse($access->ssoLogin($verified));
        $this->submit('admin/sso', $form)->assertSessionHas('error');
        $this->assertSame(4, $this->db->table('pegawai')->countAllResults());
        $this->assertNull($this->model->find(2)['menara_id']);
        $this->db->table('sso_settings')->update(['enabled' => 1]);
        $this->assertTrue($access->ssoLogin($verified));
        $this->assertFalse(session('is_admin'));
        (new AddMenaraUnitPolicy(new Forge($this->db)))->down();
        (new AutomateMenara(new Forge($this->db)))->down();
        $this->assertSame('unknown', password_get_info($this->model->find($employee['id'])['password'])['algoName']);
    }

    public function testUnitExitBlocksManagedLoginsAndSessionsEvenAfterAutomationIsDisabled(): void
    {
        $access = new AccountAccess($this->db);
        $this->db->table('pegawai')->where('id', 2)->update(['menara_id' => 'm-2', 'menara_origin' => 'unit_link']);
        $this->db->table('menara_pegawai')->where('menara_id', 'm-2')->update(['unit_code' => '6500']);
        $this->assertTrue($access->localLogin('lokal', 'test-only-local-passphrase'));
        $this->db->table('menara_pegawai')->where('menara_id', 'm-2')->update(['unit_code' => '6500 ']);
        $access->refresh();
        $this->assertFalse((bool) session('logged_in'));
        $this->assertFalse($access->localLogin('lokal', 'test-only-local-passphrase'));
        $this->assertFalse(AccountAccess::assignable($access->employee(2), $access->settings()));

        $verified = ['sso_menara_id' => 'm-2', 'sso_expires_at' => time() + 600];
        $this->db->table('sso_settings')->update(['enabled' => 1]);
        $this->db->table('pegawai')->where('id', 2)->update(['sso_only' => 1, 'menara_origin' => 'unit_create']);
        $this->db->table('menara_pegawai')->where('menara_id', 'm-2')->update(['unit_code' => '6500', 'status' => 'CUTI']);
        $this->db->table('pegawai')->where('id', 2)->update(['unit_suspended' => 1]);
        $this->assertFalse($access->ssoLogin($verified));
        $this->assertNull($access->recipient(2));
        $this->db->table('pegawai')->where('id', 2)->update(['unit_suspended' => 0]);
        $this->assertTrue($access->ssoLogin($verified));
        $this->db->table('menara_pegawai')->where('menara_id', 'm-2')->update(['unit_code' => null]);
        $access->refresh();
        $this->assertFalse((bool) session('logged_in'));
        $this->assertFalse($access->ssoLogin($verified));
        $this->db->table('pegawai')->where('id', 2)->update(['menara_origin' => null]);
        $this->assertTrue($access->ssoLogin($verified));
    }

    public function testSearchIsLocalBoundedLiteralAndStableAndRejectsMalformedQueries(): void
    {
        foreach ([null, ['sul'], '', ' ab ', 'éé', "a\0bc", "\nÉrika", "a\xffbc", str_repeat('é', 101)] as $invalid) {
            $result = $this->membership->search($invalid);
            $this->assertNotEmpty($result['error']);
            $this->assertSame([], $result['rows']);
        }
        foreach (range(21, 1) as $number) {
            $this->db->table('menara_pegawai')->insert([
                'menara_id' => sprintf('s%02d', $number), 'nip' => sprintf('%018d', $number),
                'nama' => 'Serupa', 'status' => 'AKTIF',
            ]);
        }
        $this->db->table('menara_pegawai')->insert(['menara_id' => 'literal', 'nama' => "D'ani %_!", 'status' => 'AKTIF']);
        foreach (["d'ani", '%_!'] as $query) {
            $this->assertSame(['literal'], array_column($this->membership->search($query)['rows'], 'menara_id'));
        }
        $this->assertSame([], $this->membership->search("' OR 1=1 --")['rows']);
        $result = $this->membership->search(' sERup ');
        $this->assertTrue($result['more']);
        $this->assertSame('sERup', $result['query']);
        $this->assertSame(array_map(static fn ($i) => sprintf('s%02d', $i), range(1, 20)), array_column($result['rows'], 'menara_id'));
        $this->db->table('menara_pegawai')->where('menara_id', 's21')->delete();
        $this->assertFalse($this->membership->search('serup')['more']);
        $this->assertSame(['M-4'], array_column($this->membership->search('11004')['rows'], 'menara_id'));
        $this->db->table('menara_pegawai')->where('menara_id', 'M-4')->update(['nama' => str_repeat('é', 100)]);
        $this->assertSame(['M-4'], array_column($this->membership->search(str_repeat('é', 100))['rows'], 'menara_id'));
    }

    public function testAUniqueMatchRequiresConfirmedLinkAndNeverReplacesLocalDetailsOrAdminHold(): void
    {
        $this->db->table('pegawai')->where('id', 2)->update([
            'is_admin' => 1, 'admin_suspended' => 1, 'no_hp' => '0800111222', 'terima_notif_zoom' => 1, 'access_version' => 6,
        ]);
        $this->db->query('CREATE TABLE meeting (id INTEGER PRIMARY KEY, pegawai_id INTEGER)');
        $this->db->query('INSERT INTO meeting VALUES (42, 2)');
        $before = $this->model->find(2);
        $row = $this->membership->search('resmi')['rows'][0];
        $this->assertSame(['id' => 2, 'nama' => 'Nama Lokal', 'username' => 'lokal', 'is_admin' => 1, 'admin_suspended' => 1], $row['local']);
        $this->assertStringNotContainsString('0800111222', serialize($row));
        $form = $this->form('resmi', 'link_menara');
        $this->assertSame('2', $form['pegawai_id']);
        $session = $_SESSION;
        $this->db->table('menara_sync_runs')->update(['status' => 'running']);
        $this->submit('admin/sso', $form, $session)->assertSessionHas('error');
        $this->assertSame($before, $this->model->find(2));
        $this->db->table('menara_sync_runs')->update(['status' => 'completed']);
        $this->submit('admin/sso', $form)->assertSessionHas('success');
        $this->submit('admin/sso', $form)->assertSessionHas('error');
        $this->assertSame(array_replace($before, ['menara_id' => 'm-2']), $this->model->find(2));
        $this->assertFalse(AccountAccess::admin($this->model->find(2)));
        $this->assertSame(2, $this->db->table('meeting')->get()->getRowArray()['pegawai_id']);
        $this->assertSame(3, $this->db->table('pegawai')->countAllResults());
    }

    public function testLinkFormIsBoundToCurrentRoleAccountActorAndDecision(): void
    {
        $form = $this->form('resmi', 'link_menara');
        $session = $_SESSION;
        foreach ([['pegawai_id' => 3], ['pegawai_id' => 0], ['action' => 'add_menara'], ['action' => 'link'], ['menara_id' => 'M-4']] as $changes) {
            $this->submit('admin/sso', $changes + $form, $session)->assertSessionHas('error');
        }
        $other = ['pegawai_id' => 3, 'auth_method' => 'local'] + $session;
        $this->submit('admin/sso', $form, $other)->assertSessionHas('error');
        $before = $this->model->find(2);
        foreach (['is_admin' => 1, 'admin_suspended' => 1, 'nama' => 'Baru', 'username' => 'baru', 'access_version' => 1,
            'is_active' => 0, 'sso_only' => 1, 'menara_id' => 'old', 'nip' => '198501012010011008'] as $field => $value) {
            $this->db->table('pegawai')->where('id', 2)->update([$field => $value]);
            $this->submit('admin/sso', $form, $session)->assertSessionHas('error');
            $this->assertSame(array_replace($before, [$field => $value]), $this->model->find(2));
            $this->db->table('pegawai')->where('id', 2)->update([$field => $before[$field]]);
        }
        $this->db->table('pegawai')->where('id', 2)->update(['is_admin' => 1]);
        $form = $this->form('resmi', 'link_menara');
        $this->submit('admin/sso', $form)->assertSessionHas('success');
        $this->assertTrue(AccountAccess::admin($this->model->find(2)));
    }

    public function testSettingsAndSearchReviewsCannotSubstituteForEachOtherOrSurviveLogin(): void
    {
        $search = $this->form('resmi', 'link_menara');
        $settings = new SsoSettings($this->db);
        $review = $settings->overview()['available'][2];
        $link = ['action' => 'link', 'pegawai_id' => '2', 'menara_id' => 'm-2', 'revision' => $review['revision']];
        $this->submit('admin/sso', ['revision' => $search['revision']] + $link)->assertSessionHas('error');
        $this->submit('admin/sso', ['revision' => $review['revision']] + $search)->assertSessionHas('error');
        $this->assertNull($this->model->find(2)['menara_id']);
        $this->submit('admin/sso', $search)->assertSessionHas('success');
        $this->submit('admin/sso', ['action' => 'unlink', 'pegawai_id' => '2', 'menara_id' => 'm-2'])->assertSessionHas('success');
        $this->assertSame('unlinked', $this->model->find(2)['menara_origin']);
        $this->submit('admin/sso', $link)->assertSessionHas('error');
        $fresh = ['revision' => $settings->overview()['available'][2]['revision']] + $link;
        $this->assertTrue((new AccountAccess($this->db))->localLogin('cadangan', 'test-only-local-passphrase'));
        $this->submit('admin/sso', $fresh)->assertSessionHas('error');
        $this->assertNull($this->model->find(2)['menara_id']);
    }

    public function testAddRejectsForgedPayloadAndRereadsChangedDirectoryFields(): void
    {
        $form = $this->form('Sulis', 'add_menara');
        $session = $_SESSION;
        foreach ([['pegawai_id' => 2], ['action' => 'link_menara'], ['revision' => ''], ['revision' => ['bad']],
            ['menara_id' => 'm-4'], ['menara_id' => ['M-4']], ['is_admin' => 1], ['nama' => 'Other'], ['password' => 'guess'],
            ['sso_only' => 0], ['no_hp' => '08004444'], ['auto_create' => '1']] as $changes) {
            $this->submit('admin/sso', $changes + $form, $session)->assertSessionHas('error');
        }
        $original = $this->db->table('menara_pegawai')->where('menara_id', 'M-4')->get()->getRowArray();
        foreach (['nama' => 'Other', 'unit_code' => 'B-01', 'status' => 'AKTIF', 'deleted' => 1, 'nip' => '198501012010011008'] as $field => $value) {
            $this->db->table('menara_pegawai')->where('menara_id', 'M-4')->update([$field => $value]);
            $this->submit('admin/sso', $form, $session)->assertSessionHas('error');
            $this->db->table('menara_pegawai')->where('menara_id', 'M-4')->update([$field => $original[$field]]);
        }
        $this->db->table('pegawai')->where('id', 3)->update(['nip' => self::NIP]);
        $this->submit('admin/sso', $form, $session)->assertSessionHas('error');
        $this->assertNull($this->model->find(3)['menara_id']);
        $this->assertSame(3, $this->db->table('pegawai')->countAllResults());
    }

    public function testConflictsDuplicatesAndUnsafeRecordsAreNotSelectable(): void
    {
        $this->assertNull($this->membership->search('Cadangan')['rows'][0]['action']);
        $original = $this->db->table('menara_pegawai')->where('menara_id', 'M-4')->get()->getRowArray();
        $this->db->table('menara_pegawai')->where('menara_id', 'M-4')->delete();
        foreach ([['status' => 'aktif'], ['status' => null], ['status' => 'UNKNOWN'], ['status' => 'PINDAH'], ['deleted' => 1],
            ['nama' => str_repeat('é', 101)], ['nama' => null], ['nama' => '   '], ['nama' => "Tiga\nbaris"], ['nama' => 'Ab'],
            ['nip' => '１２３４５６７８９０１２３４５６７８'], ['nip' => '123'], ['nip' => null], ['menara_id' => ' M-4']] as $changes) {
            $this->db->table('menara_pegawai')->insert($changes + $original);
            $row = $this->membership->search(array_key_exists('nama', $changes) ? '11004' : 'Sulis')['rows'][0];
            $this->assertNull($row['action']);
            $this->assertNotEmpty($row['reason']);
            $this->db->table('menara_pegawai')->where('menara_id', $changes['menara_id'] ?? 'M-4')->delete();
        }
        $this->db->table('menara_pegawai')->insert($original);
        $form = $this->form('sulis', 'add_menara');
        $session = $_SESSION;
        $this->db->table('menara_conflicts')->insert(['menara_id' => 'M-4', 'reason' => 'Lama', 'created_at' => date('Y-m-d H:i:s')]);
        $this->assertStringContainsString('Pengaturan SSO', $this->membership->search('Sulis')['rows'][0]['reason']);
        $this->submit('admin/sso', $form, $session)->assertSessionHas('error');
        $this->db->table('menara_conflicts')->where('menara_id', 'M-4')->delete();
        $this->db->table('pegawai')->where('id', 3)->update(['username' => self::NIP]);
        $this->assertNull($this->membership->search('Sulis')['rows'][0]['action']);
        $this->submit('admin/sso', $form, $session)->assertSessionHas('error');
        $this->db->table('pegawai')->where('id', 3)->update(['username' => 'admin']);
        $this->db->table('menara_pegawai')->insert(['menara_id' => 'hidden', 'nip' => self::NIP, 'deleted' => 1]);
        $this->assertNull($this->membership->search('Sulis')['rows'][0]['action']);
        $this->submit('admin/sso', $form, $session)->assertSessionHas('error');
        $this->assertSame(3, $this->db->table('pegawai')->countAllResults());
    }

    public function testSameNameNeverImplicitlyLinksAndLocalConflictRequiresResolutionBeforeSelection(): void
    {
        $this->db->table('pegawai')->where('id', 2)->update(['nama' => 'Érika Sulis']);
        $this->db->table('menara_conflicts')->insert(['pegawai_id' => 2, 'reason' => 'Periksa', 'created_at' => date('Y-m-d H:i:s')]);
        $this->assertSame('add_menara', $this->membership->search('Sulis')['rows'][0]['action']);
        $match = $this->membership->search('Resmi')['rows'][0];
        $this->assertNull($match['action']);
        $this->assertStringContainsString('Pengaturan SSO', $match['reason']);
        $this->db->table('menara_conflicts')->where('pegawai_id', 2)->delete();
        $this->assertSame('link_menara', $this->membership->search('Resmi')['rows'][0]['action']);
    }

    public function testLegacyDuplicateNipAndAlreadyOwnedIdentityAreNeverProposed(): void
    {
        $this->db->query('ALTER TABLE pegawai RENAME TO original_pegawai');
        $this->db->query('CREATE TABLE pegawai AS SELECT * FROM original_pegawai');
        $this->db->table('pegawai')->where('id', 3)->update(['nip' => self::LOCAL_NIP, 'menara_id' => 'M-4']);
        $this->assertNull($this->membership->search('Resmi')['rows'][0]['action']);
        $this->assertNull($this->membership->search('Sulis')['rows'][0]['action']);
    }

    public function testOnlyTheLatestSearchAndSyncRevisionCanAuthorizeASelection(): void
    {
        $old = $this->form('Sulis', 'add_menara');
        $current = $this->form('Sulis', 'add_menara');
        $this->submit('admin/sso', $old)->assertSessionHas('error');
        (new MenaraDirectory($this->db))->sync(fn () => ['nextCursor' => 'v1', 'hasMore' => false, 'data' => []]);
        $this->submit('admin/sso', $current)->assertSessionHas('error');
        $this->assertSame(3, $this->db->table('pegawai')->countAllResults());
    }

    public function testConcurrentAdminSelectionBecomesStaleOnceAnotherAdminAddsTheAccount(): void
    {
        $other = ['pegawai_id' => 3, 'auth_method' => 'local'] + $this->admin;
        session()->set($other);
        $row = $this->membership->search('Sulis')['rows'][0];
        $earlier = $_SESSION;
        $form = $this->form('Sulis', 'add_menara');
        $this->submit('admin/sso', $form)->assertSessionHas('success');
        $this->submit('admin/sso', ['revision' => $row['revision']] + $form, $earlier)->assertSessionHas('error');
        $this->assertSame(1, $this->db->table('pegawai')->where('menara_id', 'M-4')->countAllResults());
    }

    public function testRejectedDatabaseInsertDoesNotExposeInternalErrorsOrLeaveAPartialAccount(): void
    {
        $form = $this->form('Sulis', 'add_menara');
        $this->db->query("CREATE TRIGGER reject_member BEFORE INSERT ON pegawai BEGIN SELECT RAISE(ABORT,'private'); END");
        $this->submit('admin/sso', $form)->assertSessionHas('error');
        $this->assertStringNotContainsString('private', session('error'));
        $this->assertSame(3, $this->db->table('pegawai')->countAllResults());
        $this->db->query('DROP TRIGGER reject_member');
        $form = $this->form('Sulis', 'add_menara');
        $this->submit('admin/sso', $form)->assertSessionHas('success');
        $this->assertSame(4, $this->db->table('pegawai')->countAllResults());
    }

    public function testEmergencyAndSuccessfulFreshSyncAreRequiredAgainAtConfirmation(): void
    {
        $form = $this->form('Sulis', 'add_menara');
        $session = $_SESSION;
        $state = (new MenaraDirectory($this->db))->state();
        foreach (['last_sync_at' => date('Y-m-d H:i:s', time() - 1900), 'last_snapshot_at' => date('Y-m-d H:i:s', time() - 37 * 3600),
            'cursor' => null, 'requested_at' => date('Y-m-d H:i:s', time() - 700)] as $field => $value) {
            $this->db->table('menara_sync')->update([$field => $value]);
            $result = $this->membership->search('Sulis');
            $this->assertNotEmpty($result['warning']);
            $this->assertNull($result['rows'][0]['action']);
            $this->submit('admin/sso', $form, $session)->assertSessionHas('error');
            $this->db->table('menara_sync')->update([$field => $state[$field]]);
        }
        foreach (['running', 'failed'] as $status) {
            $this->db->table('menara_sync_runs')->update(['status' => $status]);
            $this->assertNull($this->membership->search('Resmi')['rows'][0]['action']);
            $this->submit('admin/sso', $form, $session)->assertSessionHas('error');
        }
        $this->db->table('menara_sync_runs')->update(['status' => 'completed']);
        $this->db->table('sso_settings')->update(['emergency_pegawai_id' => null]);
        $session['auth_method'] = 'local';
        session()->set('auth_method', 'local');
        $this->assertNull($this->membership->search('Sulis')['rows'][0]['action']);
        $this->submit('admin/sso', $form, $session)->assertSessionHas('error');
        $this->assertSame(3, $this->db->table('pegawai')->countAllResults());
    }

    public function testPartialChangesCannotAuthorizeNewMembership(): void
    {
        $form = $this->form('sulis', 'add_menara');
        $session = $_SESSION;
        try {
            (new MenaraDirectory($this->db))->sync(function ($path, $query) {
                if ($query['since'] === 'v1') {
                    return ['hasMore' => true, 'nextCursor' => 'v2', 'data' => [
                        ['action' => 'UPDATE', 'pegawai' => ['id' => 'M-4', 'status' => 'AKTIF']],
                    ]];
                }
                $this->assertNull($this->membership->search('Sulis')['rows'][0]['action']);
                throw new RuntimeException('Synthetic interruption');
            });
            $this->fail('The interrupted run was treated as complete.');
        } catch (RuntimeException $e) {
            $this->assertSame('Synthetic interruption', $e->getMessage());
        }
        $this->assertNull($this->membership->search('Sulis')['rows'][0]['action']);
        $this->submit('admin/sso', $form, $session)->assertSessionHas('error');
        $this->assertSame(3, $this->db->table('pegawai')->countAllResults());
    }

    public function testAnonymousNonAdminAndStaleAdminCannotSearchOrConfirm(): void
    {
        $form = $this->form('sulis', 'add_menara');
        $session = $_SESSION;
        $user = ['auth_method' => 'local', 'pegawai_id' => 2] + $session;
        foreach (['pegawai' => ['q' => 'sulis'], 'admin/sso' => $form] as $uri => $fields) {
            $this->submit($uri, $fields, [])->assertRedirectTo(base_url('auth/login'));
            $this->submit($uri, $fields, $user)->assertRedirectTo(base_url('meeting/calendar'));
        }
        session()->set($session);
        $this->db->table('pegawai')->where('id', 1)->update(['admin_suspended' => 1]);
        try {
            (new SsoSettings($this->db))->change($form, 1);
            $this->fail('A stale grant authorized a new account.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('admin', $e->getMessage());
        }
        $this->assertSame(3, $this->db->table('pegawai')->countAllResults());
    }

    public function testMissingEmergencyOrMalformedSearchCannotExposeAChoice(): void
    {
        $this->db->table('sso_settings')->update(['emergency_pegawai_id' => 2]);
        $local = ['auth_method' => 'local'] + $this->admin;
        $page = $this->submit('pegawai', ['q' => 'sulis'], $local);
        $page->assertStatus(200);
        $page->assertSee('admin darurat');
        $this->assertStringNotContainsString('value="add_menara"', $page->response()->getBody());
        $page = $this->submit('pegawai', ['q' => ['sulis']], $local);
        $page->assertStatus(200);
        $page->assertDontSee('Érika Sulis');
        $this->assertStringContainsString('no-store', $page->response()->getHeaderLine('Cache-Control'));
    }

    public function testReturningFromAnInvalidLocalCreateAfterSearchOpensTheRosterWithoutReposting(): void
    {
        $this->submit('pegawai', ['q' => 'sulis'], $this->admin)->assertStatus(200);
        $this->submit('pegawai/create', ['nama' => 'x'])->assertRedirectTo(site_url('pegawai'));
        $page = $this->withSession()->get('pegawai');
        $page->assertStatus(200);
        $page->assertDontSee('Érika Sulis');
    }

    public function testSearchRequiresCsrf(): void
    {
        $this->expectException(SecurityException::class);
        $this->withSession($this->admin)->post('pegawai', ['q' => 'sulis']);
    }

    public function testConfirmationRequiresCsrf(): void
    {
        $form = $this->form('Sulis', 'add_menara');
        $this->expectException(SecurityException::class);
        $this->withSession()->post('admin/sso', $form);
    }
}
