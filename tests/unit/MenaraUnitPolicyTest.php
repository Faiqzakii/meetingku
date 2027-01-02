<?php

use App\Libraries\AccountAccess;
use App\Libraries\MenaraDirectory;
use App\Libraries\SsoSettings;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\FeatureTestTrait;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Tests\Support\Libraries\PegawaiTestDatabase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class MenaraUnitPolicyTest extends CIUnitTestCase
{
    use FeatureTestTrait;

    private const BOTH = ['unit_auto_link' => '1', 'unit_auto_create' => '1'];
    private MenaraDirectory $directory;
    private SsoSettings $settings;
    private AccountAccess $access;
    private array $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->mockSession();
        $this->db = PegawaiTestDatabase::create();
        $this->directory = new MenaraDirectory($this->db);
        $this->settings = new SsoSettings($this->db);
        $this->access = new AccountAccess($this->db);
        $password = password_hash('uji', PASSWORD_BCRYPT, ['cost' => 4]);
        foreach ([1 => 'Darurat', 2 => 'Nama lokal', 3 => 'Admin lain'] as $id => $name) {
            $this->db->table('pegawai')->insert([
                'id' => $id, 'nama' => $name, 'nip' => sprintf('%018d', $id), 'username' => "lokal{$id}",
                'is_admin' => (int) ($id !== 2), 'password' => $password, 'no_hp' => '0800000000', 'terima_notif_zoom' => 1,
            ]);
        }
        $this->db->table('sso_settings')->update(['emergency_pegawai_id' => 1, 'auto_create' => 1, 'provision_unit' => '6500']);
        $this->admin = ['logged_in' => true, 'pegawai_id' => 1, 'is_admin' => true, 'auth_method' => 'emergency',
            'password_fingerprint' => hash('sha256', $password), 'access_version' => 0];
        session()->set($this->admin);
    }

    private function person(int $id, ?string $unit = '6500', string $status = 'AKTIF'): array
    {
        return [
            'id' => "m{$id}", 'namaLengkap' => "Pegawai {$id}", 'nip' => sprintf('%018d', $id),
            'status' => $status, 'unitKerja' => ['code' => $unit], 'is_admin' => true, 'role' => 'admin',
        ];
    }

    private function snapshot(array $data): void
    {
        $this->directory->sync(fn () => ['hasMore' => false, 'snapshotCursor' => 'initial', 'data' => $data], snapshot: true);
    }

    private function change(string $cursor, array ...$people): void
    {
        $this->directory->sync(fn () => ['hasMore' => false, 'nextCursor' => $cursor,
            'data' => array_map(static fn ($person) => ['action' => 'UPSERT', 'pegawai' => $person], $people)]);
    }

    private function form(array $options = self::BOTH): array
    {
        $preview = $this->settings->overview(['simulate_unit' => '1'] + $options)['unitPreview'];
        $this->assertTrue($preview['ready']);
        return ['action' => 'unit_automation', 'unit_preview' => $preview['token']] + $options;
    }

    private function account(int $id): ?array
    {
        return $this->db->table('pegawai')->where('nip', sprintf('%018d', $id))->get()->getRowArray();
    }

    private function submitPolicy(array $input, bool $success = true): void
    {
        $this->withSession($_SESSION)->post('admin/sso', $input + [csrf_token() => csrf_hash()])
            ->assertSessionHas($success ? 'success' : 'error');
    }

    public function testApprovalLinksOnlyRegularEmployeesAndGrantsNewUsersOnlySsoEmployeeAccess(): void
    {
        $this->db->query('CREATE TABLE meeting (id INTEGER PRIMARY KEY, pegawai_id INTEGER)');
        $this->db->query('INSERT INTO meeting VALUES (13,2)');
        $before = $this->account(2);
        $this->snapshot([$this->person(1), $this->person(2), $this->person(3), $this->person(4, '6500', 'CUTI'),
            $this->person(5, '6501'), $this->person(6, null), $this->person(7, '6500 '), $this->person(8, '06500'),
            $this->person(9, '6500', 'PINDAH'), ['deleted' => true] + $this->person(10)]);
        $body = $this->withSession($this->admin)->get('admin/sso?simulate_unit=1&unit_auto_link=1&unit_auto_create=1');
        $body->assertStatus(200);
        $body->assertSee('Nama lokal');
        $this->assertSame(1, preg_match('/name="unit_preview" value="([a-f0-9]{64})"/', $body->response()->getBody(), $match));
        $this->assertSame(3, $this->db->table('pegawai')->countAllResults());
        $this->assertSame($before, $this->account(2));
        $this->submitPolicy(['action' => 'unit_automation', 'unit_preview' => $match[1]] + self::BOTH);
        $this->assertSame(array_replace($before, ['menara_id' => 'm2', 'menara_origin' => 'unit_link']), $this->account(2));
        $this->assertSame(2, $this->db->table('meeting')->get()->getRowArray()['pegawai_id']);
        $this->assertNull($this->account(1)['menara_id']);
        $this->assertNull($this->account(3)['menara_id']);
        $this->assertSame(4, $this->db->table('pegawai')->countAllResults());
        $new = $this->account(4);
        $this->assertSame('unit_create', $new['menara_origin']);
        $this->assertSame('m4', $new['menara_id']);
        $this->assertSame('Pegawai 4', $new['nama']);
        $this->assertSame($new['nip'], $new['username']);
        $this->assertSame(1, $new['sso_only']);
        $this->assertSame(0, $new['is_admin']);
        $this->assertNull($new['no_hp']);
        $this->assertFalse($this->access->localLogin($new['username'], '!'));
        $this->db->table('sso_settings')->update(['enabled' => 1]);
        $this->assertTrue($this->access->ssoLogin(['sso_menara_id' => 'm4', 'sso_expires_at' => time() + 600]));
        $this->assertFalse(session('is_admin'));
        $this->assertFalse($this->access->ssoLogin(['sso_menara_id' => 'm5', 'sso_expires_at' => time() + 600]));
        $this->assertNull($this->account(5));
    }

    public function testIndependentOptionsAndExplicitUnlinkSurviveReplayAndStop(): void
    {
        $this->snapshot([$this->person(2), $this->person(4), $this->person(5, '6501')]);
        $this->submitPolicy($this->form(['unit_auto_create' => '1']));
        $created = $this->account(4);
        $this->assertNotNull($created);
        $this->assertNull($this->account(2)['menara_id']);
        $this->submitPolicy($this->form(['unit_auto_link' => '1']));
        $this->assertSame('m2', $this->account(2)['menara_id']);
        $this->change('moved', ['id' => 'm5', 'unitKerja' => ['code' => '6500']]);
        $this->assertNull($this->account(5));
        $this->submitPolicy(['action' => 'unlink', 'pegawai_id' => '2', 'menara_id' => 'm2']);
        $this->submitPolicy($this->form());
        $this->assertNull($this->account(2)['menara_id']);
        $this->assertSame('unlinked', $this->account(2)['menara_origin']);
        $this->assertSame('m5', $this->account(5)['menara_id']);
        $this->change('more', $this->person(6), $this->person(4));
        $this->change('more');
        $this->assertSame($created, $this->account(4));
        $this->assertSame('m6', $this->account(6)['menara_id']);
        $this->assertSame(6, $this->db->table('pegawai')->countAllResults());
        $this->submitPolicy(['action' => 'disable_unit_automation']);
        $this->change('off', $this->person(7), $this->person(6, '6502'));
        $this->assertNull($this->account(7));
        $this->assertFalse(AccountAccess::eligible($this->access->employee($this->account(6)['id'])));
        $review = $this->settings->overview()['available'][2];
        $this->submitPolicy(['action' => 'link', 'pegawai_id' => '2', 'menara_id' => 'm2', 'revision' => $review['revision']]);
        $this->assertNull($this->account(2)['menara_origin']);
        $this->change('manual', $this->person(2, '6501'));
        $this->assertTrue(AccountAccess::eligible($this->access->employee(2)));
    }

    public function testOnlyUniqueAndUncontestedNipsAreEligibleEvenWhenCollisionIsOutsideTheUnit(): void
    {
        $this->db->table('pegawai')->where('id', 3)->update(['username' => sprintf('%018d', 5)]);
        $this->db->table('menara_conflicts')->insert(['pegawai_id' => 2, 'reason' => 'Periksa', 'created_at' => date('Y-m-d H:i:s')]);
        $this->db->table('menara_conflicts')->insert(['menara_id' => 'm7', 'reason' => 'Periksa', 'created_at' => date('Y-m-d H:i:s')]);
        $this->snapshot([$this->person(2), $this->person(4), ['id' => 'other'] + $this->person(4, '6501'),
            $this->person(5), ['nip' => null] + $this->person(6), $this->person(7), $this->person(8),
            ['namaLengkap' => '  '] + $this->person(9)]);
        $this->submitPolicy($this->form());
        $this->assertNull($this->account(2)['menara_id']);
        $this->assertSame('m8', $this->account(8)['menara_id']);
        $this->assertSame(4, $this->db->table('pegawai')->countAllResults());
        $this->assertGreaterThan(0, $this->db->table('menara_conflicts')->where('menara_id', 'm4')->countAllResults());
        $this->expectException(DomainException::class);
        $this->directory->link(true);
    }

    public function testConfirmationRejectsChangedRolesOptionsDataAndUnhealthySync(): void
    {
        $this->snapshot([$this->person(2), $this->person(4)]);
        $form = $this->form();
        $this->submitPolicy(['unit_auto_create' => '0'] + $form, false);
        $this->submitPolicy(['unit_auto_link' => ['1']] + $form, false);
        $this->submitPolicy(['provision_unit' => 'all'] + $form, false);
        $this->submitPolicy(['is_admin' => '1'] + $form, false);
        $this->db->table('pegawai')->where('id', 2)->update(['is_admin' => 1]);
        $this->submitPolicy($form, false);
        $this->db->table('pegawai')->where('id', 2)->update(['is_admin' => 0]);
        $form = $this->form();
        $this->change('newer', $this->person(5));
        $this->submitPolicy($form, false);
        $form = $this->form();
        $this->db->table('menara_sync_runs')->update(['status' => 'failed']);
        $this->submitPolicy($form, false);
        $this->assertSame(0, $this->access->settings()['unit_auto_link']);
        $this->assertSame(3, $this->db->table('pegawai')->countAllResults());
        $this->assertNull($this->account(2)['menara_id']);
        $this->change('recovered');
        $form = $this->form();
        $this->submitPolicy($form);
        $this->submitPolicy($form, false);
        $this->assertSame(5, $this->db->table('pegawai')->countAllResults());
    }

    public function testNoGrantsOnPartialSyncOrUnavailableEmergencyAccountAndNoDuplicateOnRetry(): void
    {
        $this->snapshot([$this->person(2, '6501'), $this->person(4, '6501')]);
        $this->submitPolicy($this->form());
        try {
            $this->directory->sync(function ($endpoint, $params) {
                if ($params['since'] === 'initial') {
                    return ['hasMore' => true, 'nextCursor' => 'mid', 'data' => [
                        ['action' => 'UPDATE', 'pegawai' => $this->person(2)], ['action' => 'CREATE', 'pegawai' => $this->person(5)],
                    ]];
                }
                throw new RuntimeException('Interrupted');
            });
            $this->fail('Partial result treated as complete.');
        } catch (RuntimeException $e) {
            $this->assertSame('Interrupted', $e->getMessage());
        }
        $this->assertNull($this->account(5));
        $this->assertNull($this->account(2)['menara_id']);
        $this->db->table('sso_settings')->update(['emergency_pegawai_id' => null]);
        $this->change('done', $this->person(4));
        $this->assertNull($this->account(4));
        $this->db->table('sso_settings')->update(['emergency_pegawai_id' => 1]);
        $this->change('retry', $this->person(5, '6600'));
        $this->assertSame('m2', $this->account(2)['menara_id']);
        $this->assertSame('m4', $this->account(4)['menara_id']);
        $this->assertNull($this->account(5));
        $this->assertSame(4, $this->db->table('pegawai')->countAllResults());
    }

    public function testUnitExitAndReturnTerminateOldGrantWithoutAffectingManualMembers(): void
    {
        $this->db->table('pegawai')->where('id', 3)->update(['menara_id' => 'm3']);
        $this->snapshot([$this->person(2), $this->person(3), $this->person(4)]);
        $this->submitPolicy($this->form());
        $this->db->table('pegawai')->where('id', 2)->update(['is_admin' => 1]);
        $this->db->query("INSERT INTO wa_message_queue (meta_pegawai_id,meta_kind,status) VALUES (2,'meeting_approved','pending'),(3,'meeting_approved','pending')");
        $this->assertTrue($this->access->localLogin('lokal2', 'uji'));
        $this->change('roundtrip', $this->person(2, '6501'), $this->person(2), $this->person(3, null), $this->person(3));
        $this->access->refresh();
        $this->assertFalse((bool) session('logged_in'));
        $this->assertTrue(AccountAccess::eligible($this->access->employee(2)));
        $this->assertFalse(AccountAccess::admin($this->account(2)));
        $this->assertTrue(AccountAccess::admin($this->account(3)));
        $this->assertSame(['cancelled', 'pending'], array_column($this->db->table('wa_message_queue')->orderBy('id')->get()->getResultArray(), 'status'));
        $this->db->table('pegawai')->where('id', 2)->update(['is_active' => 0]);
        $this->change('out', $this->person(2, '6501'), ['id' => 'm4', 'unitKerja' => null]);
        $this->assertFalse(AccountAccess::eligible($this->access->employee($this->account(4)['id'])));
        $this->change('back', $this->person(2), $this->person(4, '6500', 'CUTI'));
        $this->assertFalse(AccountAccess::eligible($this->access->employee(2)));
        $this->assertTrue(AccountAccess::eligible($this->access->employee($this->account(4)['id'])));
        $this->assertSame(1, $this->account(2)['admin_suspended']);
        $this->assertSame(4, $this->db->table('pegawai')->countAllResults());
    }

    public function testScheduledSnapshotChecksTransientMovesAndDoesNotClaimManualAccounts(): void
    {
        $this->snapshot([$this->person(2), $this->person(3)]);
        $this->submitPolicy($this->form());
        $this->db->table('pegawai')->where('id', 2)->update(['is_admin' => 1]);
        $this->db->table('pegawai')->where('id', 3)->update(['menara_id' => 'm3']);
        $this->directory->sync(fn ($path) => $path === 'snapshot'
            ? ['hasMore' => false, 'snapshotCursor' => 'daily', 'data' => [$this->person(2), $this->person(3, '6501')]]
            : ['hasMore' => false, 'nextCursor' => 'daily', 'data' => [
                ['action' => 'UPDATE', 'pegawai' => $this->person(2, '6501')],
                ['action' => 'UPDATE', 'pegawai' => $this->person(2)],
                ['action' => 'UPDATE', 'pegawai' => $this->person(3, '6501')],
            ]], snapshot: true, scheduled: true);
        $this->assertSame(1, $this->account(2)['access_version']);
        $this->assertSame(1, $this->account(2)['admin_suspended']);
        $this->assertSame(0, $this->account(3)['access_version']);
        $this->assertTrue(AccountAccess::admin($this->account(3)));
    }

    public function testPreviewPaginatesOutsideEmployeesWithoutNarrowingApprovalToCurrentPage(): void
    {
        $people = [$this->person(2), $this->person(3), $this->person(4), $this->person(5, null)];
        foreach (range(6, 30) as $id) {
            $people[] = $this->person($id, '6501');
        }
        $this->snapshot($people);
        $query = ['simulate_unit' => '1', 'unit_group' => 'outside'] + self::BOTH;
        $first = $this->settings->overview($query)['unitPreview'];
        $this->assertSame(26, $first['groups']['outside']['count']);
        $this->assertSame(1, $first['groups']['admin']['count']);
        $this->assertSame(1, $first['groups']['link']['count']);
        $this->assertSame(1, $first['groups']['create']['count']);
        $this->assertCount(20, $first['rows']);
        $second = $this->settings->overview($query + ['unit_page' => '2'])['unitPreview'];
        $this->assertCount(6, $second['rows']);
        $this->assertCount(26, array_unique(array_column(array_merge($first['rows'], $second['rows']), 'menara_id')));
        $this->submitPolicy(['action' => 'unit_automation', 'unit_preview' => $first['token']] + self::BOTH, false);
        $this->submitPolicy(['action' => 'unit_automation', 'unit_preview' => $second['token']] + self::BOTH);
        $this->assertSame('m2', $this->account(2)['menara_id']);
        $this->assertSame('m4', $this->account(4)['menara_id']);
        $this->assertSame(4, $this->db->table('pegawai')->countAllResults());
    }

    public function testStaleSnapshotAndSkipHistoryDoNotPermitNewGrants(): void
    {
        $this->snapshot([$this->person(2)]);
        $this->submitPolicy($this->form());
        $this->db->table('menara_sync')->update(['last_snapshot_at' => date('Y-m-d H:i:s', time() - 37 * 3600)]);
        $this->change('old', $this->person(2, '6501'), $this->person(4));
        $this->assertNull($this->account(4));
        $this->assertFalse(AccountAccess::eligible($this->access->employee(2)));
        $this->assertSame(1, $this->account(2)['access_version']);
        try {
            $this->directory->sync(fn () => ['hasMore' => false, 'snapshotCursor' => 'unsafe',
                'data' => [$this->person(2), $this->person(4)]], snapshot: true, skipHistory: true);
            $this->fail('Recovery must not create accounts without history.');
        } catch (DomainException) {
            $this->assertSame('old', $this->directory->state()['cursor']);
            $this->assertNull($this->account(4));
        }
        $this->submitPolicy(['action' => 'disable_unit_automation']);
        $this->assertSame(0, $this->access->settings()['unit_auto_create']);
    }

    public function testPendingAdminDecisionsAndManualBlocksAreNotOverwritten(): void
    {
        $this->db->table('pegawai')->where('id', 2)->update(['is_active' => 0]);
        $this->db->table('pegawai')->where('id', 3)->update(['admin_suspended' => 1]);
        $this->snapshot([$this->person(1), $this->person(2), $this->person(3)]);
        $this->submitPolicy($this->form());
        $this->change('next', $this->person(3), $this->person(2));
        $this->assertSame(3, $this->db->table('pegawai')->countAllResults());
        $this->assertNull($this->account(1)['menara_id']);
        $this->assertNull($this->account(2)['menara_id']);
        $this->assertNull($this->account(3)['menara_id']);
        $this->assertSame(1, $this->account(3)['admin_suspended']);
        $this->assertSame(0, $this->account(2)['is_active']);
    }

    public function testInterruptedReturnDoesNotRestoreAccessBeforeFinalPageEvenWhenPolicyHasStopped(): void
    {
        $this->snapshot([$this->person(2)]);
        $this->submitPolicy($this->form());
        $this->submitPolicy(['action' => 'disable_unit_automation']);
        $this->change('outside', $this->person(2, '6501'));
        try {
            $this->directory->sync(function ($endpoint, $params) {
                if ($params['since'] === 'outside') {
                    return ['hasMore' => true, 'nextCursor' => 'mid', 'data' => [
                        ['action' => 'UPDATE', 'pegawai' => $this->person(2)],
                    ]];
                }
                throw new RuntimeException('Interrupted');
            });
            $this->fail('Expected interrupted sync.');
        } catch (RuntimeException $e) {
            $this->assertSame('Interrupted', $e->getMessage());
        }
        $this->assertSame('mid', $this->directory->state()['cursor']);
        $this->assertSame('6500', $this->access->employee(2)['unit_code']);
        $this->assertFalse($this->access->localLogin('lokal2', 'uji'));
        $this->assertNull($this->access->recipient(2));
        $this->change('done');
        $this->assertTrue($this->access->localLogin('lokal2', 'uji'));
        $this->assertSame(1, $this->account(2)['access_version']);
    }

    public function testManualSnapshotRetainsTransientExitAndAppliesNewerUnitBeforeLinkOrCreation(): void
    {
        $this->snapshot([$this->person(2), $this->person(4, '6501')]);
        $this->submitPolicy($this->form());
        $this->db->table('pegawai')->where('id', 2)->update(['is_admin' => 1]);
        $move = ['action' => 'UPDATE', 'pegawai' => ['id' => 'm4', 'unitKerja' => ['code' => '6501']]];
        $this->directory->sync(function ($endpoint, $params) use ($move) {
            if ($endpoint === 'snapshot') {
                return ['hasMore' => false, 'snapshotCursor' => 'pinned', 'data' => [$this->person(2), $this->person(4)]];
            }
            $data = $params['since'] === 'pinned' ? [$move] : [
                ['action' => 'UPDATE', 'pegawai' => $this->person(2, '6501')],
                ['action' => 'UPDATE', 'pegawai' => $this->person(2)], $move,
            ];
            return ['hasMore' => false, 'nextCursor' => 'beyond', 'data' => $data];
        }, snapshot: true);
        $this->assertSame('beyond', $this->directory->state()['cursor']);
        $this->assertSame(1, $this->account(2)['admin_suspended']);
        $this->assertSame(1, $this->account(2)['access_version']);
        $this->assertNull($this->account(4));
        $this->submitPolicy(['action' => 'disable_unit_automation']);
        $this->db->table('pegawai')->where('id', 2)->update(['admin_suspended' => 0]);
        $this->directory->sync(fn ($path) => $path === 'snapshot'
            ? ['hasMore' => false, 'snapshotCursor' => 'final', 'data' => [$this->person(2), $this->person(4)]]
            : ['hasMore' => false, 'nextCursor' => 'final', 'data' => [
                ['action' => 'UPDATE', 'pegawai' => $this->person(2, null)],
                ['action' => 'UPDATE', 'pegawai' => $this->person(2)],
            ]], snapshot: true);
        $this->assertSame(1, $this->account(2)['admin_suspended']);
        $this->assertSame(2, $this->account(2)['access_version']);
        $this->assertNull($this->account(4));
    }

    public function testFailureRollsBackBothPolicyAndLinks(): void
    {
        $this->snapshot([$this->person(2), $this->person(4)]);
        $this->db->query("CREATE TRIGGER reject_creation BEFORE INSERT ON pegawai BEGIN SELECT RAISE(ABORT, 'blocked'); END");
        $this->submitPolicy($this->form(), false);
        $this->assertSame(0, $this->access->settings()['unit_auto_create']);
        $this->assertNull($this->account(2)['menara_id']);
        $this->assertNull($this->account(4));
    }
}
