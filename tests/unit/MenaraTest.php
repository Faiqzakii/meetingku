<?php

use App\Commands\MenaraLink;
use App\Commands\MenaraScheduler;
use App\Commands\MenaraSync;
use App\Database\Migrations\AddAccountsSso;
use App\Database\Migrations\AddMenaraUnitPolicy;
use App\Database\Migrations\DisableMenaraAutoCreation;
use App\Libraries\AccountAccess;
use App\Libraries\MenaraClient;
use App\Libraries\MenaraDirectory;
use CodeIgniter\CLI\CLI;
use CodeIgniter\CLI\Console;
use CodeIgniter\Database\SQLite3\Connection;
use CodeIgniter\Database\SQLite3\Forge;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\StreamFilterTrait;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Tests\Support\Libraries\PegawaiTestDatabase;

final class MenaraTest extends CIUnitTestCase
{
    use StreamFilterTrait;

    private const NIP = '000000000000000001';
    private AddAccountsSso $migration;
    private AddMenaraUnitPolicy $unitPolicy;
    private MenaraDirectory $directory;

    protected function setUp(): void
    {
        parent::setUp();
        if (!extension_loaded('sqlite3')) {
            $this->markTestSkipped('Menara tests require SQLite3.');
        }
        $this->db = new Connection(['database' => ':memory:', 'DBPrefix' => 'mt_', 'DBDebug' => true]);
        $this->db->query('CREATE TABLE mt_pegawai (id INTEGER PRIMARY KEY AUTOINCREMENT, nama TEXT, nip VARCHAR(18), '
            . 'no_hp TEXT, username TEXT, password TEXT, is_admin INTEGER DEFAULT 0, terima_notif_offline INTEGER DEFAULT 0, '
            . 'terima_notif_zoom INTEGER DEFAULT 0, created_at TEXT, updated_at TEXT)');
        $this->db->query('CREATE TABLE mt_wa_message_queue (id INTEGER PRIMARY KEY, meta_pegawai_id INTEGER, '
            . 'meta_meeting_id INTEGER, meta_kind TEXT, status TEXT, updated_at TEXT)');
        $this->db->query("INSERT INTO mt_pegawai (id, nama, username, password, nip, is_admin) VALUES (7, 'Admin Lama', 'admin-lama', 'legacy-hash', ?, 1)", [self::NIP]);
        require_once APPPATH . 'Database/Migrations/2026-12-31-000001_AddAccountsSso.php';
        $this->migration = new AddAccountsSso(new Forge($this->db));
        $this->migration->up();
        require_once APPPATH . 'Database/Migrations/2026-12-31-000002_AutomateMenara.php';
        (new \App\Database\Migrations\AutomateMenara(new Forge($this->db)))->up();
        require_once APPPATH . 'Database/Migrations/2027-01-02-000001_AddMenaraUnitPolicy.php';
        $this->unitPolicy = new AddMenaraUnitPolicy(new Forge($this->db));
        $this->unitPolicy->up();
        $this->directory = new MenaraDirectory($this->db);
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            $this->db->close();
        }
        parent::tearDown();
    }

    public function testUpgradeKeepsLegacyAccountsAndEnforcesUniqueCaseSensitiveMapping(): void
    {
        $this->assertSame(0, $this->row('sso_settings')['enabled']);
        $this->assertNull($this->row('menara_sync')['cursor']);
        $this->assertSame(1, $this->row('pegawai')['is_active']);
        $this->assertNull($this->row('pegawai')['menara_id']);
        $this->db->query("INSERT INTO mt_pegawai (menara_id) VALUES (NULL), ('A'), ('a')");
        $this->db->query("INSERT OR IGNORE INTO mt_pegawai (menara_id) VALUES ('A')");
        $this->assertSame(4, $this->db->table('pegawai')->countAllResults());
        $this->unitPolicy->down();
        $this->assertArrayNotHasKey('menara_origin', $this->row('pegawai', ['id' => 7]));
        $this->assertArrayNotHasKey('unit_auto_link', $this->row('sso_settings'));
        $this->assertArrayNotHasKey('unit_auto_create', $this->row('sso_settings'));
        (new \App\Database\Migrations\AutomateMenara(new Forge($this->db)))->down();
        $this->migration->down();
        $legacy = $this->row('pegawai', ['id' => 7]);
        $this->assertArrayNotHasKey('sso_only', $legacy);
        $this->assertArrayNotHasKey('menara_id', $legacy);
        $this->assertSame('legacy-hash', $legacy['password']);
        $this->assertSame(7, (int) $legacy['id']);
        $this->assertSame(self::NIP, $legacy['nip']);
        $this->assertSame(1, (int) $legacy['is_admin']);
        $this->assertSame('Admin Lama', $legacy['nama']);
        $this->assertFalse($this->db->tableExists('menara_sync'));
        $this->migration->up();
        $this->assertNull($this->row('pegawai', ['id' => 7])['menara_id']);
    }

    public function testUpgradeAndRollbackKeepCreationOffWithoutChangingAccountsOrOtherSettings(): void
    {
        $this->unitPolicy->down();
        require_once APPPATH . 'Database/Migrations/2027-01-01-000001_DisableMenaraAutoCreation.php';
        $migration = new DisableMenaraAutoCreation(new Forge($this->db));
        $this->db->table('pegawai')->insert([
            'id' => 8, 'menara_id' => 'linked', 'sso_only' => 1, 'is_active' => 0, 'password' => '!',
            'is_admin' => 1, 'admin_suspended' => 1, 'no_hp' => '0812345', 'terima_notif_zoom' => 1,
        ]);
        $accounts = $this->db->table('pegawai')->orderBy('id')->get()->getResultArray();
        $settings = ['enabled' => 1, 'sync_identity' => 1, 'emergency_pegawai_id' => 7];
        foreach (['up', 'down'] as $direction) {
            $this->db->table('sso_settings')->update($settings + ['auto_create' => 1, 'provision_unit' => 'A']);
            $migration->{$direction}();
            $this->assertEquals($settings + ['id' => 1, 'auto_create' => 0, 'provision_unit' => null], $this->row('sso_settings'));
            $this->assertSame($accounts, $this->db->table('pegawai')->orderBy('id')->get()->getResultArray());
        }
    }

    public function testUnitPolicyStartsOffForExistingLinksAndCannotBeDroppedWhileInUse(): void
    {
        $this->unitPolicy->down();
        $this->db->table('pegawai')->update(['menara_id' => 'existing']);
        $this->db->table('sso_settings')->update(['auto_create' => 1, 'provision_unit' => '6500', 'sync_identity' => 1]);
        $this->unitPolicy->up();
        $access = new AccountAccess($this->db);
        $this->assertNull($access->employee(7)['menara_origin']);
        $this->assertSame('existing', $access->employee(7)['menara_id']);
        $this->assertSame(0, $access->settings()['unit_auto_link']);
        $this->assertSame(0, $access->settings()['unit_auto_create']);
        $this->assertSame(1, $access->settings()['sync_identity']);

        foreach ([[1, 0, null], [0, 1, null], [0, 0, 'unit_link'], [0, 0, 'unit_create']] as [$link, $create, $origin]) {
            $this->db->table('sso_settings')->update(['unit_auto_link' => $link, 'unit_auto_create' => $create]);
            $this->db->table('pegawai')->update(['menara_origin' => $origin, 'is_active' => 0]);
            try {
                $this->unitPolicy->down();
                $this->fail('Rollback removed a policy still in use.');
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('Rollback', $e->getMessage());
            }
            $this->assertSame($origin, $access->employee(7)['menara_origin']);
            $this->assertSame($link, $access->settings()['unit_auto_link']);
            $this->assertSame($create, $access->settings()['unit_auto_create']);
        }
    }

    public function testUnitAutomationRejectsDuplicateLocalNipWithoutCreatingAnotherAccount(): void
    {
        $nip = '000000000000000008';
        $this->db->table('pegawai')->insertBatch([['id' => 8, 'nip' => $nip], ['id' => 9, 'nip' => $nip]]);
        $this->db->table('sso_settings')->update(['emergency_pegawai_id' => 7, 'unit_auto_link' => 1, 'unit_auto_create' => 1]);
        $this->directory->sync(fn () => $this->snapshot('v1', [[
            'id' => 'm8', 'nip' => $nip, 'namaLengkap' => 'Pegawai Uji', 'status' => 'AKTIF', 'unitKerja' => ['code' => '6500'],
        ]]));
        $this->assertSame(3, $this->db->table('pegawai')->countAllResults());
        $this->assertSame(0, $this->db->table('pegawai')->where('menara_id IS NOT NULL')->countAllResults());
        $this->assertSame('m8', $this->row('menara_conflicts')['menara_id']);
    }

    public function testSnapshotPinsCursorAndMarksOnlyMissingEmployeesWithoutLinkingAnyone(): void
    {
        $requests = [];
        $this->directory->sync(function ($path, $query) use (&$requests) {
            $requests[] = [$path, $query];
            return count($requests) === 1
                ? ['hasMore' => true, 'snapshotCursor' => 'v1', 'nextAfterId' => 'x', 'data' => [$this->employee('a')]]
                : $this->snapshot('v1', [['id' => 'A', 'nip' => '000000000000000002', 'status' => 'CUTI']]);
        });
        $this->assertSame([
            ['snapshot', ['afterId' => '', 'limit' => 500]],
            ['snapshot', ['afterId' => 'x', 'limit' => 500, 'snapshotCursor' => 'v1']],
        ], $requests);
        $this->assertSame('v1', $this->row('menara_sync')['cursor']);
        $this->assertNotNull($this->row('menara_sync')['last_snapshot_at']);
        $this->assertNull($this->row('pegawai')['menara_id']);
        $this->assertSame(1, $this->db->table('pegawai')->countAllResults());
        $this->directory->sync(fn ($path) => $path === 'snapshot'
            ? $this->snapshot('v2', [$this->employee('a')])
            : ['nextCursor' => 'v2', 'hasMore' => false, 'data' => []], snapshot: true);
        $this->assertSame(1, $this->row('menara_pegawai', ['menara_id' => 'A'])['deleted']);
        $this->assertSame(0, $this->row('menara_pegawai', ['menara_id' => 'a'])['deleted']);
    }

    public function testLaterPagesCanOmitPinnedCursorAndUsePositiveNumericAfterId(): void
    {
        $this->directory->sync(function ($path, $query) {
            if ($query['afterId'] === '') {
                return ['snapshotCursor' => '001+/=', 'nextAfterId' => 42, 'hasMore' => true, 'data' => [['id' => 42]]];
            }
            $this->assertSame('42', $query['afterId']);
            $this->assertSame('001+/=', $query['snapshotCursor']);
            return ['hasMore' => false, 'data' => [['id' => '0042']]];
        });
        $this->assertSame('001+/=', $this->row('menara_sync')['cursor']);
        $this->assertSame(2, $this->db->table('menara_pegawai')->countAllResults());
    }

    public function testIncompleteDriftingLoopedAndMassMissingSnapshotsDoNotChangeAnything(): void
    {
        $this->directory->sync(fn () => $this->snapshot('old', [$this->employee('a')]));
        $before = $this->row('menara_sync');
        $first = ['snapshotCursor' => 'new', 'hasMore' => true, 'nextAfterId' => 'x', 'data' => [['id' => 'b']]];
        foreach ([
            [$this->snapshot('new', [])],
            [$this->snapshot('new', [$this->employee('b')])],
            [$first],
            [$first, $this->snapshot('changed', [['id' => 'a']])],
            [$first, ['hasMore' => false, 'snapshotCursor' => null, 'data' => [['id' => 'a']]]],
            [$first, $first],
            [$first, $this->snapshot('new', [['id' => 'a', 'nip' => 'bad']])],
        ] as $pages) {
            $this->reject(function () use (&$pages) {
                return array_shift($pages) ?? throw new RuntimeException('offline');
            }, true);
            $this->assertSame($before, $this->row('menara_sync'));
            $this->assertSame(1, $this->db->table('menara_pegawai')->countAllResults());
            $this->assertSame(0, $this->row('menara_pegawai')['deleted']);
        }
    }

    public function testDailySnapshotPreservesChangesToMissingAndDeletedEmployeesWithoutRevivingThem(): void
    {
        $this->db->table('sso_settings')->update(['auto_create' => 1, 'emergency_pegawai_id' => 7, 'provision_unit' => 'A']);
        $this->directory->sync(fn () => $this->snapshot('old', [
            ['id' => 'missing', 'nip' => '000000000000000008', 'namaLengkap' => 'Lama', 'status' => 'PINDAH',
                'unitKerja' => ['code' => 'A']],
            ['id' => 'explicit', 'nip' => '000000000000000009', 'namaLengkap' => 'Lama', 'status' => 'PINDAH',
                'unitKerja' => ['code' => 'A']],
            ['id' => 'retired', 'deleted' => true, 'namaLengkap' => 'Lama', 'unitKerja' => ['code' => 'A']],
            $this->employee('present'),
        ]));
        $this->directory->sync(fn ($path, $query) => $path === 'snapshot'
            ? $this->snapshot('daily', [$this->employee('present'), ['id' => 'explicit', 'deleted' => true, 'namaLengkap' => 'Snapshot', 'nip' => null]])
            : match ($query['since']) {
                'old' => ['nextCursor' => 'mid', 'hasMore' => true, 'data' => [
                    ['action' => 'UPDATE', 'pegawai' => ['id' => 'missing', 'unitKerja' => ['code' => 'C'], 'namaLengkap' => 'Baru']],
                    ['action' => 'UPDATE', 'pegawai' => ['id' => 'explicit', 'unitKerja' => ['code' => 'B'], 'status' => 'CUTI']],
                    ['action' => 'UPDATE', 'pegawai' => ['id' => 'retired', 'namaLengkap' => null]],
                ]],
                'mid' => ['nextCursor' => 'daily', 'hasMore' => false, 'data' => [
                    ['action' => 'UPDATE', 'pegawai' => ['id' => 'missing', 'unitKerja' => ['code' => 'B'], 'status' => 'AKTIF']],
                    ['action' => 'DELETE', 'pegawai' => ['id' => 'missing']],
                    ['action' => 'UPDATE', 'pegawai' => ['id' => 'explicit', 'deleted' => false, 'namaLengkap' => 'Later', 'nip' => self::NIP]],
                    ['action' => 'UPDATE', 'pegawai' => ['id' => 'retired', 'deleted' => false, 'unitKerja' => ['code' => null]]],
                    ['action' => 'CREATE', 'pegawai' => ['nip' => '000000000000000010', 'unitKerja' => ['code' => 'A']] + $this->employee('future')],
                ]],
            }, snapshot: true, scheduled: true);
        $this->assertSame('daily', $this->directory->state()['cursor']);
        $this->assertSame(1, $this->db->table('pegawai')->countAllResults());
        $this->assertSame(0, $this->db->table('menara_pegawai')->where('menara_id', 'future')->countAllResults());
        $missing = $this->row('menara_pegawai', ['menara_id' => 'missing']);
        $this->assertSame(1, $missing['deleted']);
        $this->assertSame('AKTIF', $missing['status']);
        $this->assertSame('Baru', $missing['nama']);
        $this->assertSame('B', $missing['unit_code']);
        $explicit = $this->row('menara_pegawai', ['menara_id' => 'explicit']);
        $this->assertSame(1, $explicit['deleted']);
        $this->assertSame('CUTI', $explicit['status']);
        $this->assertSame('Snapshot', $explicit['nama']);
        $this->assertNull($explicit['nip']);
        $this->assertSame('B', $explicit['unit_code']);
        $retired = $this->row('menara_pegawai', ['menara_id' => 'retired']);
        $this->assertSame(1, $retired['deleted']);
        $this->assertNull($retired['nama']);
        $this->assertNull($retired['unit_code']);

        $this->directory->sync(fn () => ['nextCursor' => 'return', 'hasMore' => false, 'data' => [
            ['action' => 'UPDATE', 'pegawai' => ['id' => 'missing', 'deleted' => false, 'status' => 'AKTIF']],
            ['action' => 'UPDATE', 'pegawai' => ['id' => 'explicit', 'deleted' => false, 'nip' => '000000000000000009']],
        ]]);
        $this->assertSame(0, $this->row('menara_pegawai', ['menara_id' => 'missing'])['deleted']);
        $this->assertSame(1, $this->db->table('pegawai')->countAllResults());
    }

    public function testManualSnapshotReplaysMissingEmployeeNipBeforeSparseReturnAndLink(): void
    {
        $this->db->table('pegawai')->insert(['id' => 8, 'nip' => '000000000000000008', 'is_admin' => 1]);
        $this->db->table('sso_settings')->update(['emergency_pegawai_id' => 8]);
        $present = ['nip' => '000000000000000003'] + $this->employee('present');
        $this->directory->sync(fn () => $this->snapshot('old', [$this->employee('missing'), $present]));
        $this->directory->sync(fn ($path) => $path === 'snapshot' ? $this->snapshot('manual', [$present])
            : ['nextCursor' => 'manual', 'hasMore' => false, 'data' => [
                ['action' => 'UPDATE', 'pegawai' => ['id' => 'missing', 'nip' => '000000000000000002']],
                ['action' => 'DELETE', 'pegawai' => ['id' => 'missing']],
            ]], snapshot: true);
        $this->assertSame(1, $this->row('menara_pegawai', ['menara_id' => 'missing'])['deleted']);
        $this->directory->sync(fn () => ['nextCursor' => 'return', 'hasMore' => false, 'data' => [
            ['action' => 'UPDATE', 'pegawai' => ['id' => 'missing', 'deleted' => false, 'status' => 'AKTIF']],
        ]]);
        $this->assertSame(0, $this->directory->link(true));
        $this->assertNull($this->row('pegawai', ['id' => 7])['menara_id']);
        $this->assertSame('000000000000000002', $this->row('menara_pegawai', ['menara_id' => 'missing'])['nip']);
    }

    public function testReplayCannotCountAbsentEmployeesAsPresentForMassMissingGuard(): void
    {
        $this->directory->sync(fn () => $this->snapshot('old', [$this->employee('a'), $this->employee('b'), $this->employee('c')]));
        $before = $this->directory->state();
        $this->reject(fn ($path) => $path === 'snapshot' ? $this->snapshot('bad', [$this->employee('a')])
            : ['nextCursor' => 'bad', 'hasMore' => false, 'data' => [
                ['action' => 'UPDATE', 'pegawai' => ['id' => 'b', 'nip' => null]],
                ['action' => 'DELETE', 'pegawai' => ['id' => 'c', 'namaLengkap' => null]],
            ]], true);
        $this->assertSame($before, $this->directory->state());
        $this->assertSame(3, $this->db->table('menara_pegawai')->where('deleted', 0)->countAllResults());
        $this->assertSame(self::NIP, $this->row('menara_pegawai', ['menara_id' => 'b'])['nip']);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testSparkSyncOnlyStartsRunsForBareSnapshotAndRecoveryFlags(): void
    {
        $db = PegawaiTestDatabase::create();
        $db->table('menara_sync')->update(['cursor' => 'prior']);
        // Stop accepted commands at client configuration, before any HTTP request.
        $_ENV['MENARA_URL'] = '';
        $spark = function (array $args): void {
            $_SERVER['argv'] = ['spark', 'menara:sync', ...$args];
            CLI::init();
            $this->resetStreamFilterBuffer();
            $this->assertSame(EXIT_ERROR, (new Console())->run(), implode(' ', $args));
        };
        foreach ([
            ['--snapshot', 'false'], ['--snapshot', '0'], ['--snapshot', 'true'], ['--snapshot', ''],
            ['--snapshot=false'], ['--snapshot='], ['-snapshot'], ['-'], ['--snapshop'], ['extra'],
            ['--snapshot', '--snapshot'], ['--snapshot', 'false', '--snapshot'], ['--snapshot', '--unknown'],
            ['extra', '--snapshot'], ['--skip-history'], ['--snapshot', '-skip-history'],
            ['--snapshot', '--skip-history=0'], ['--snapshot', '--skip-history', 'false'],
            ['--snapshot', 'true', '--skip-history'], ['--skip-history', '--snapshot', '0'],
            ['--snapshot', '--skip-history', '--skip-history'], ['--skip-history', 'false', '--skip-history', '--snapshot'],
        ] as $args) {
            $spark($args);
            $this->assertStringContainsString('--snapshot', $this->getStreamFilterBuffer(), implode(' ', $args));
        }
        $this->assertSame(0, $db->table('menara_sync_runs')->countAllResults());
        foreach ([[], ['--snapshot'], ['--snapshot', '--skip-history'], ['--skip-history', '--snapshot']] as $args) {
            $spark($args);
        }
        $runs = $db->table('menara_sync_runs')->orderBy('id')->get()->getResultArray();
        $this->assertSame(['changes', 'snapshot', 'snapshot', 'snapshot'], array_column($runs, 'kind'));
    }

    public function testSkipHistoryRequiresManualSnapshotInCommandAndDirectory(): void
    {
        $command = new MenaraSync(service('logger'), service('commands'));
        foreach ([['skip-history' => null], ['snapshot' => null, 'skip-history' => 'false'],
            ['snapshot' => false], ['snapshot' => 0], ['snapshot' => true], ['snapshot' => []]] as $options) {
            $this->resetStreamFilterBuffer();
            $this->assertSame(EXIT_ERROR, $command->run($options));
            $this->assertStringContainsString('--snapshot', $this->getStreamFilterBuffer());
        }
        $fetch = fn () => $this->snapshot('invalid', [$this->employee('a')]);
        foreach ([[false, false], [true, true]] as [$snapshot, $scheduled]) {
            try {
                $this->directory->sync($fetch, $snapshot, $scheduled, skipHistory: true);
                $this->fail('History skipped outside a manual snapshot.');
            } catch (DomainException) {
                $this->assertNull($this->directory->state()['cursor']);
            }
        }
    }

    public function testRecoveryOfAbsentEmployeesRequiresCompleteRowsAndDisabledAutomation(): void
    {
        $this->directory->sync(fn () => $this->snapshot('old', [$this->employee('a'), ['nip' => '000000000000000002'] + $this->employee('b')]));
        $before = $this->row('menara_pegawai', ['menara_id' => 'b']);
        $snapshot = $this->snapshot('new', [$this->employee('a')]);
        $this->reject(fn ($path, $query) => $path === 'snapshot' ? $snapshot : match ($query['since']) {
            'old' => ['nextCursor' => 'mid', 'hasMore' => true, 'data' => [
                ['action' => 'UPDATE', 'pegawai' => ['id' => 'b', 'nip' => null]],
            ]],
            'mid' => throw new RuntimeException('Invalid cursor'),
        }, true);
        $this->assertSame('old', $this->directory->state()['cursor']);
        $this->assertSame($before, $this->row('menara_pegawai', ['menara_id' => 'b']));
        $this->db->table('menara_sync')->update(['cursor' => null]);
        $this->reject(fn () => $snapshot, true);
        foreach ([['sync_identity' => 1], []] as $settings) {
            $this->db->table('sso_settings')->update($settings + ['auto_create' => 0, 'sync_identity' => 0, 'emergency_pegawai_id' => 7]);
            $data = $settings ? $snapshot : $this->snapshot('new', [['id' => 'a', 'deleted' => true]]);
            try {
                $this->directory->sync(fn () => $data, snapshot: true, skipHistory: true);
                $this->fail('Unsafe recovery accepted.');
            } catch (DomainException) {
                $this->assertSame($before, $this->row('menara_pegawai', ['menara_id' => 'b']));
                $this->assertNull($this->directory->state()['cursor']);
            }
        }
        $this->db->table('sso_settings')->update(['auto_create' => 1]);
        $this->db->table('menara_sync')->update(['cursor' => 'invalid']);
        $this->directory->sync(fn ($path) => $path === 'snapshot' ? $snapshot : throw new RuntimeException('Invalid cursor'),
            snapshot: true, skipHistory: true);
        $this->assertSame('new', $this->directory->state()['cursor']);
        $this->assertSame(array_replace($before, ['deleted' => 1]), $this->row('menara_pegawai', ['menara_id' => 'b']));
    }

    public function testReappearingSnapshotRestoresTombstoneWithoutClearingUnsentFields(): void
    {
        $this->directory->sync(fn () => $this->snapshot('v1', [$this->employee('a')]));
        $this->directory->sync(fn () => ['nextCursor' => 'v2', 'hasMore' => false,
            'data' => [['action' => 'DELETE', 'pegawai' => ['id' => 'a']]]]);
        $this->directory->sync(fn () => $this->changes('v2b', 'AKTIF'));
        $this->assertSame(1, $this->row('menara_pegawai')['deleted']);
        $this->directory->sync(fn ($path) => $path === 'snapshot'
            ? $this->snapshot('v3', [['id' => 'a', 'status' => null]])
            : ['nextCursor' => 'v3', 'hasMore' => false, 'data' => []], snapshot: true);
        $employee = $this->row('menara_pegawai');
        $this->assertSame(self::NIP, $employee['nip']);
        $this->assertSame(0, $employee['deleted']);
        $this->assertNull($employee['status']);
        $this->assertSame(0, $this->directory->link());
    }

    public function testIdentityIsOpaqueAndRejectsWhitespaceControlAndUnsafeTypes(): void
    {
        $this->assertSame('001', App\Libraries\MenaraPages::identity('001'));
        $this->assertSame('42', App\Libraries\MenaraPages::identity(42));
        foreach (['', ' a', "b\n", "a\0b", 0, true, [123], str_repeat('a', 129)] as $id) {
            $this->assertNull(App\Libraries\MenaraPages::identity($id));
        }
    }

    public function testIdentitySyncOnlyUpdatesExistingLinksEvenWithLegacyCreationEnabled(): void
    {
        $this->db->table('sso_settings')->where('id', 1)->update([
            'auto_create' => 1, 'sync_identity' => 1, 'emergency_pegawai_id' => 7, 'provision_unit' => 'A',
        ]);
        $this->db->table('pegawai')->insert([
            'id' => 8, 'nama' => 'Nama Lama', 'nip' => '000000000000000008', 'username' => 'admin-lokal',
            'password' => 'local-hash', 'is_admin' => 1, 'no_hp' => '62800000008', 'is_active' => 1,
            'menara_id' => 'linked', 'terima_notif_zoom' => 1,
        ]);
        $rows = [
            ['id' => 'linked', 'nip' => '000000000000000010', 'namaLengkap' => 'Nama Resmi', 'status' => 'AKTIF',
                'unitKerja' => null, 'is_admin' => false],
            ['id' => 'new', 'nip' => '000000000000000009', 'namaLengkap' => 'Pegawai Baru', 'status' => 'CUTI',
                'unitKerja' => ['code' => 'A'], 'is_admin' => true, 'nomorHp' => '62888888888'],
            ['id' => 'other', 'nip' => '000000000000000011', 'namaLengkap' => 'Di Luar', 'status' => 'AKTIF',
                'unitKerja' => ['code' => 'B']],
        ];
        $this->directory->sync(fn () => $this->snapshot('v1', $rows));
        $this->assertSame(2, $this->db->table('pegawai')->countAllResults());
        $this->directory->sync(fn () => $this->snapshot('v2', $rows), true);
        $linked = $this->row('pegawai', ['id' => 8]);
        $this->assertSame('000000000000000010', $linked['nip']);
        $this->assertSame('local-hash', $linked['password']);
        $this->assertSame(1, $linked['terima_notif_zoom']);
        $this->assertSame('admin-lokal', $linked['username']);
        $this->assertSame(0, $this->db->table('menara_conflicts')->countAllResults());
        $this->assertSame('Nama Resmi', $linked['nama']);
        $this->assertSame('62800000008', $linked['no_hp']);
        $this->assertSame(1, $linked['is_admin']);
        $this->assertSame(2, $this->db->table('pegawai')->countAllResults());
        $this->assertSame(3, $this->db->table('menara_pegawai')->countAllResults());
    }

    public function testConflictingNipChangeDoesNotBlockOtherLinksOrLogUnrelatedConflicts(): void
    {
        $this->db->table('sso_settings')->update(['auto_create' => 1, 'sync_identity' => 1, 'emergency_pegawai_id' => 7]);
        $this->db->table('pegawai')->where('id', 7)->update(['username' => '000000000000000004']);
        $this->db->table('pegawai')->insertBatch([
            ['id' => 8, 'menara_id' => 'linked', 'nip' => '000000000000000002'],
            ['id' => 9, 'menara_id' => 'other', 'nip' => '000000000000000003'],
        ]);
        $this->directory->sync(fn () => $this->snapshot('v1', [
            ['nip' => '000000000000000002'] + $this->employee('linked'),
            ['nip' => '000000000000000003'] + $this->employee('other'),
        ]));
        $before = $this->row('pegawai', ['menara_id' => 'linked']);
        $this->directory->sync(fn () => ['nextCursor' => 'v2', 'hasMore' => false, 'data' => [
            ['action' => 'UPDATE', 'pegawai' => ['id' => 'linked', 'nip' => self::NIP, 'namaLengkap' => 'Bentrok']],
            ['action' => 'UPDATE', 'pegawai' => ['id' => 'other', 'namaLengkap' => 'Nama Baru']],
            ['action' => 'CREATE', 'pegawai' => ['nip' => '000000000000000004'] + $this->employee('taken')],
            ['action' => 'CREATE', 'pegawai' => ['nip' => '000000000000000005'] + $this->employee('valid')],
            ['action' => 'CREATE', 'pegawai' => ['nip' => '000000000000000004'] + $this->employee('duplicate')],
            ['action' => 'CREATE', 'pegawai' => ['id' => 'missing', 'status' => 'AKTIF']],
        ]]);
        $this->assertSame($before, $this->row('pegawai', ['menara_id' => 'linked']));
        $this->assertSame('Nama Baru', $this->row('pegawai', ['menara_id' => 'other'])['nama']);
        $this->assertSame(0, $this->db->table('pegawai')->where('menara_id', 'taken')->countAllResults());
        $this->assertSame(3, $this->db->table('pegawai')->countAllResults());
        $this->assertSame(['linked'], array_column(
            $this->db->table('menara_conflicts')->orderBy('menara_id')->get()->getResultArray(), 'menara_id'));
        $this->assertSame('v2', $this->directory->state()['cursor']);
    }

    public function testNewNipOnLinkedAccountCannotHideASecondDirectoryIdentity(): void
    {
        $this->db->table('sso_settings')->update(['sync_identity' => 1, 'emergency_pegawai_id' => 7]);
        $this->db->table('pegawai')->insert(['id' => 8, 'menara_id' => 'linked', 'nip' => '000000000000000008']);
        $this->directory->sync(fn () => $this->snapshot('v1', [
            ['nip' => '000000000000000009'] + $this->employee('linked'),
            ['nip' => '000000000000000009'] + $this->employee('other'),
        ]));
        $this->assertSame('000000000000000008', $this->row('pegawai', ['id' => 8])['nip']);
        $this->assertSame('NIP ganda di Menara', $this->row('menara_conflicts', ['pegawai_id' => 8])['reason']);
    }

    public function testScheduledCatchUpPreservesLatestUnitAndStatusWithoutCreatingAccounts(): void
    {
        $this->db->table('sso_settings')->update(['auto_create' => 1, 'emergency_pegawai_id' => 7, 'provision_unit' => 'A']);
        $move = ['nip' => '000000000000000008', 'unitKerja' => ['code' => 'A']] + $this->employee('move');
        $this->directory->sync(fn () => $this->snapshot('old', [['status' => 'PINDAH'] + $move]));
        unset($move['status']);
        $activation = ['action' => 'UPDATE', 'pegawai' => ['id' => 'move', 'unitKerja' => ['code' => 'B'], 'status' => 'AKTIF']];
        $this->directory->sync(function ($path, $query) use ($move, $activation) {
            $this->assertSame(0, $this->db->transDepth);
            if ($path === 'snapshot') {
                return $this->snapshot('pinned', [$move]);
            }
            return match ($query['since']) {
                'old' => ['nextCursor' => 'replay-end', 'hasMore' => false, 'data' => [$activation]],
                'pinned' => ['nextCursor' => 'middle', 'hasMore' => true, 'data' => [
                    $activation,
                    ['action' => 'CREATE', 'pegawai' => ['nip' => '000000000000000009', 'unitKerja' => ['code' => 'A']] + $this->employee('new')],
                    ['action' => 'DELETE', 'pegawai' => ['id' => 'gone', 'namaLengkap' => 'Nama lama']],
                ]],
                'middle' => ['nextCursor' => 'caught-up', 'hasMore' => false, 'data' => [
                    ['action' => 'UPDATE', 'pegawai' => ['id' => 'new', 'namaLengkap' => 'Terbaru']],
                    ['action' => 'UPDATE', 'pegawai' => ['id' => 'gone', 'namaLengkap' => null]],
                    ['action' => 'UPDATE', 'pegawai' => ['id' => 'gone', 'status' => 'AKTIF', 'nip' => '000000000000000010', 'unitKerja' => ['code' => 'A']]],
                ]],
            };
        }, snapshot: true, scheduled: true);

        $this->assertSame('caught-up', $this->directory->state()['cursor']);
        $person = $this->row('menara_pegawai', ['menara_id' => 'move']);
        $this->assertSame('AKTIF', $person['status']);
        $this->assertSame('B', $person['unit_code']);
        $this->assertSame('Nama', $person['nama']);
        $this->assertSame(0, $this->db->table('pegawai')->where('menara_id', 'move')->countAllResults());
        $this->assertSame(1, $this->row('menara_pegawai', ['menara_id' => 'gone'])['deleted']);
        $this->assertNull($this->row('menara_pegawai', ['menara_id' => 'gone'])['nama']);
        $this->assertSame('Terbaru', $this->row('menara_pegawai', ['menara_id' => 'new'])['nama']);
        $this->assertSame(1, $this->db->table('pegawai')->countAllResults());
    }

    public function testCatchUpRestoresAnAbsentEmployeeWithoutRestoringTheirAdminGrant(): void
    {
        $this->db->table('pegawai')->where('id', 7)->update(['menara_id' => 'a']);
        $present = ['nip' => '000000000000000002'] + $this->employee('present');
        $this->directory->sync(fn () => $this->snapshot('old', [$this->employee('a'), $present]));
        $return = ['action' => 'UPDATE', 'pegawai' => ['id' => 'a', 'status' => 'CUTI', 'deleted' => false]];
        $this->directory->sync(fn ($path, $query) => $path === 'snapshot' ? $this->snapshot('pinned', [$present])
            : ['nextCursor' => 'latest', 'hasMore' => false, 'data' => match ($query['since']) {
                'old' => [['action' => 'UPDATE', 'pegawai' => ['id' => 'a', 'namaLengkap' => 'Baru']], $return],
                'pinned' => [$return],
            }], snapshot: true);
        $this->assertSame('latest', $this->directory->state()['cursor']);
        $employee = $this->row('menara_pegawai', ['menara_id' => 'a']);
        $this->assertSame('Baru', $employee['nama']);
        $this->assertSame('CUTI', $employee['status']);
        $this->assertSame(0, $employee['deleted']);
        $this->assertSame(1, $this->row('pegawai')['admin_suspended']);
        $this->assertSame(1, $this->row('pegawai')['access_version']);
    }

    public function testFailedOrEmptyCatchUpCannotCommitMixedSnapshotOrAdvanceCursor(): void
    {
        $this->directory->sync(fn () => $this->snapshot('old', [$this->employee('a')]));
        $state = $this->directory->state();
        $before = $this->row('menara_pegawai');
        foreach ([true, false] as $empty) {
            $this->reject(fn ($path, $query) => $path === 'snapshot' ? $this->snapshot('pinned', [['id' => 'a']])
                : match ($query['since']) {
                    'old' => $this->changes('later', 'PINDAH'),
                    'pinned' => $empty ? ['nextCursor' => 'pinned', 'hasMore' => false, 'data' => []]
                        : $this->changes('later', 'PINDAH', true),
                    'later' => throw new RuntimeException('Offline'),
                }, true);
            $this->assertSame($state, $this->directory->state());
            $this->assertSame($before, $this->row('menara_pegawai'));
        }
    }

    public function testReplayStopsAtExactSnapshotBoundaryEvenIfNewerChangesAreAvailable(): void
    {
        $this->directory->sync(fn () => $this->snapshot('old', [$this->employee('a')]));
        $this->directory->sync(fn ($path, $query) => $path === 'snapshot' ? $this->snapshot('pinned', [['id' => 'a']])
            : match ($query['since']) {
                'old' => $this->changes('pinned', 'PINDAH', true),
                'pinned' => $this->changes('latest', 'AKTIF'),
            }, snapshot: true);
        $this->assertSame('pinned', $this->directory->state()['cursor']);
        $this->assertSame('PINDAH', $this->row('menara_pegawai')['status']);
    }

    public function testDailySnapshotReplaysLatestSparseIdentityAndUnitBeforeLinking(): void
    {
        $this->db->table('sso_settings')->update(['auto_create' => 1, 'emergency_pegawai_id' => 7, 'provision_unit' => 'A']);
        $this->db->table('pegawai')->insert(['id' => 8, 'nip' => '000000000000000008', 'username' => 'lama']);
        $this->directory->sync(fn () => $this->snapshot('old', [
            ['id' => 'move', 'nip' => '000000000000000008', 'namaLengkap' => 'Lama', 'status' => 'PINDAH',
                'unitKerja' => ['code' => 'A']],
            ['id' => 'stay', 'nip' => '000000000000000010', 'status' => 'PINDAH', 'unitKerja' => ['code' => 'A']],
        ]));
        $this->directory->sync(fn ($path, $query) => $path === 'snapshot'
            ? $this->snapshot('daily', [['id' => 'move', 'status' => 'AKTIF'], ['id' => 'stay']])
            : match ($query['since']) {
                'old' => ['nextCursor' => 'mid', 'hasMore' => true, 'data' => [
                    ['action' => 'UPDATE', 'pegawai' => ['id' => 'move', 'nip' => '000000000000000009', 'unitKerja' => ['code' => 'C']]],
                    ['action' => 'UPDATE', 'pegawai' => ['id' => 'stay', 'status' => 'CUTI', 'namaLengkap' => 'Pertama']],
                ]],
                'mid' => ['nextCursor' => 'daily', 'hasMore' => false, 'data' => [
                    ['action' => 'UPDATE', 'pegawai' => ['id' => 'move', 'unitKerja' => ['code' => 'B']]],
                    ['action' => 'UPDATE', 'pegawai' => ['id' => 'stay', 'namaLengkap' => 'Terakhir']],
                ]],
            }, snapshot: true, scheduled: true);

        $this->assertSame('daily', $this->directory->state()['cursor']);
        $move = $this->row('menara_pegawai', ['menara_id' => 'move']);
        $this->assertSame('B', $move['unit_code']);
        $this->assertSame('000000000000000009', $move['nip']);
        $this->assertSame('Lama', $move['nama']);
        $this->assertSame(0, $this->db->table('pegawai')->where('menara_id', 'move')->countAllResults());
        $this->assertSame('Terakhir', $this->row('menara_pegawai', ['menara_id' => 'stay'])['nama']);
        $this->assertSame(2, $this->db->table('pegawai')->countAllResults());
        $this->assertSame(0, $this->directory->link(true));
        $this->assertNull($this->row('pegawai', ['id' => 8])['menara_id']);
    }

    public function testManualSnapshotWithCompleteStatusReplaysMissingFieldsButPreservesExplicitValuesAndNulls(): void
    {
        $this->directory->sync(fn () => $this->snapshot('old', [
            ['unitKerja' => ['code' => 'A']] + $this->employee('clear'), ['id' => 'unknown'],
        ]));
        $this->assertNull($this->row('menara_pegawai', ['menara_id' => 'unknown'])['status']);
        $this->directory->sync(fn ($path) => $path === 'snapshot' ? $this->snapshot('manual', [
            ['id' => 'clear', 'status' => 'AKTIF', 'unitKerja' => []],
            ['id' => 'unknown', 'status' => 'CUTI', 'unitKerja' => null, 'nip' => null, 'namaLengkap' => null],
            ['id' => 'new', 'status' => 'AKTIF', 'unitKerja' => ['code' => null]],
            ['unitKerja' => ['code' => 'B']] + $this->employee('fixed'),
            ['id' => 'deleted', 'deleted' => true],
        ]) : ['nextCursor' => 'manual', 'hasMore' => false, 'data' => [
            ['action' => 'UPDATE', 'pegawai' => ['id' => 'clear', 'nip' => null, 'namaLengkap' => null, 'unitKerja' => null]],
            ['action' => 'UPDATE', 'pegawai' => ['unitKerja' => ['code' => 'A']] + $this->employee('unknown')],
            ['action' => 'CREATE', 'pegawai' => ['id' => 'new', 'unitKerja' => ['code' => 'A'], 'namaLengkap' => 'Baru']],
            ['action' => 'UPDATE', 'pegawai' => ['id' => 'fixed', 'nip' => null, 'namaLengkap' => null, 'unitKerja' => null]],
            ['action' => 'UPDATE', 'pegawai' => ['id' => 'deleted', 'deleted' => false]],
        ]], snapshot: true);
        foreach (['unknown', 'clear'] as $id) {
            $row = $this->row('menara_pegawai', ['menara_id' => $id]);
            $this->assertNull($row['nip']);
            $this->assertNull($row['nama']);
            $this->assertNull($row['unit_code']);
        }
        $new = $this->row('menara_pegawai', ['menara_id' => 'new']);
        $this->assertNull($new['unit_code']);
        $this->assertSame('Baru', $new['nama']);
        $fixed = $this->row('menara_pegawai', ['menara_id' => 'fixed']);
        $this->assertSame('B', $fixed['unit_code']);
        $this->assertSame('Nama', $fixed['nama']);
        $this->assertSame(self::NIP, $fixed['nip']);
        $this->assertSame(1, $this->row('menara_pegawai', ['menara_id' => 'deleted'])['deleted']);
        $this->assertSame('manual', $this->directory->state()['cursor']);
    }

    public function testUnitOnlyOmissionCannotSkipFailedHistoryEvenWithoutPreviousUnit(): void
    {
        $this->directory->sync(fn () => $this->snapshot('old', [$this->employee('a')]));
        $before = $this->row('menara_pegawai');
        $state = $this->directory->state();
        $row = $this->employee('a');
        unset($row['unitKerja']);
        $snapshot = $this->snapshot('new', [$row]);
        $this->reject(fn ($path, $query) => $path === 'snapshot' ? $snapshot : match ($query['since']) {
            'old' => ['nextCursor' => 'middle', 'hasMore' => true, 'data' => [
                ['action' => 'UPDATE', 'pegawai' => ['id' => 'a', 'unitKerja' => ['code' => 'A']]],
            ]],
            'middle' => throw new RuntimeException('Invalid cursor'),
        }, true);
        $this->assertSame($state, $this->directory->state());
        $this->assertSame($before, $this->row('menara_pegawai'));
        $this->db->table('menara_sync')->update(['cursor' => null]);
        $this->reject(fn () => $snapshot);
        $this->assertNull($this->directory->state()['cursor']);
    }

    public function testManualSnapshotResolvesOmittedStatusAcrossSparsePagesAndKeepsExplicitDenials(): void
    {
        $this->db->table('pegawai')->where('id', 7)->update(['menara_id' => 'a']);
        $this->directory->sync(fn () => $this->snapshot('old', [
            $this->employee('a'), ['id' => 'b', 'status' => 'AKTIF'], ['id' => 'c', 'status' => 'CUTI'],
        ]));
        $this->directory->sync(function ($path, $query) {
            if ($path === 'snapshot') {
                return $this->snapshot('snapshot', [
                    ['id' => 'a', 'namaLengkap' => 'Snapshot'], ['id' => 'b', 'status' => null], ['id' => 'c'],
                ]);
            }
            return match ($query['since']) {
                'old' => $this->changes('middle', 'PINDAH', true),
                'middle' => ['nextCursor' => 'snapshot', 'hasMore' => false, 'data' => [
                    ['action' => 'UPDATE', 'pegawai' => ['id' => 'a', 'namaLengkap' => 'Later']],
                    ['action' => 'UPDATE', 'pegawai' => ['id' => 'b', 'status' => 'AKTIF']],
                    ['action' => 'UPDATE', 'pegawai' => ['id' => 'c', 'unitKerja' => null]],
                ]],
            };
        }, snapshot: true);
        $employee = $this->row('menara_pegawai', ['menara_id' => 'a']);
        $this->assertSame('PINDAH', $employee['status']);
        $this->assertSame('Snapshot', $employee['nama']);
        $this->assertSame(self::NIP, $employee['nip']);
        $this->assertNull($this->row('menara_pegawai', ['menara_id' => 'b'])['status']);
        $this->assertSame('CUTI', $this->row('menara_pegawai', ['menara_id' => 'c'])['status']);
        $this->assertFalse(AccountAccess::eligible((new AccountAccess($this->db))->employee(7)));
        $this->assertSame('snapshot', $this->directory->state()['cursor']);
    }

    public function testDailySnapshotResolvesOmittedStatusAndHonoursDeletesUntilLiveReturn(): void
    {
        $this->db->table('pegawai')->where('id', 7)->update(['menara_id' => 'a']);
        $this->directory->sync(fn () => $this->snapshot('old', [$this->employee('a'), ['id' => 'b', 'status' => 'AKTIF']]));
        $this->directory->sync(fn ($path) => $path === 'snapshot'
            ? $this->snapshot('daily', [['id' => 'a'], ['id' => 'b']])
            : ['nextCursor' => 'daily', 'hasMore' => false, 'data' => [
                ['action' => 'DELETE', 'pegawai' => ['id' => 'a']],
                ['action' => 'UPDATE', 'pegawai' => ['id' => 'a', 'status' => 'AKTIF']],
                ['action' => 'UPDATE', 'pegawai' => ['id' => 'b', 'status' => 'PINDAH']],
            ]], snapshot: true, scheduled: true);
        $access = new AccountAccess($this->db);
        $this->assertFalse(AccountAccess::eligible($access->employee(7)));
        $this->assertSame(1, $this->row('menara_pegawai', ['menara_id' => 'a'])['deleted']);
        $this->assertSame('PINDAH', $this->row('menara_pegawai', ['menara_id' => 'b'])['status']);
        $this->directory->sync(fn ($path) => $path === 'snapshot'
            ? $this->snapshot('return', [['id' => 'a'], ['id' => 'b']])
            : ['nextCursor' => 'return', 'hasMore' => false, 'data' => [
                ['action' => 'UPDATE', 'pegawai' => ['id' => 'a', 'deleted' => false, 'status' => 'CUTI']],
            ]], snapshot: true);
        $this->assertTrue(AccountAccess::eligible($access->employee(7)));
        $this->assertSame('CUTI', $access->employee(7)['status']);
        $this->assertSame(1, $this->row('pegawai')['admin_suspended']);
    }

    public function testPartialSnapshotReturnKeepsGrantsRevokedAndCannotOverrideExplicitInactivity(): void
    {
        $this->db->table('pegawai')->where('id', 7)->update(['menara_id' => 'a']);
        $this->directory->sync(fn () => $this->snapshot('old', [
            $this->employee('a'), ['id' => 'b', 'status' => 'AKTIF'], ['id' => 'c', 'status' => 'CUTI'],
        ]));
        $this->directory->sync(function ($path, $query) {
            if ($path === 'snapshot') {
                return $this->snapshot('daily', [['id' => 'a'], ['id' => 'b', 'status' => 'PINDAH'], ['id' => 'c']]);
            }
            return match ($query['since']) {
                'old' => $this->changes('mid', 'PINDAH', true),
                'mid' => ['nextCursor' => 'daily', 'hasMore' => false, 'data' => [
                    ['action' => 'UPDATE', 'pegawai' => ['id' => 'a', 'status' => 'CUTI']],
                    ['action' => 'UPDATE', 'pegawai' => ['id' => 'b', 'status' => 'AKTIF']],
                    ['action' => 'UPDATE', 'pegawai' => ['id' => 'c', 'status' => null]],
                ]],
            };
        }, snapshot: true, scheduled: true);
        $this->assertSame('CUTI', $this->row('menara_pegawai', ['menara_id' => 'a'])['status']);
        $this->assertSame('PINDAH', $this->row('menara_pegawai', ['menara_id' => 'b'])['status']);
        $this->assertNull($this->row('menara_pegawai', ['menara_id' => 'c'])['status']);
        $this->assertSame(1, $this->row('pegawai')['admin_suspended']);
        $this->assertSame(1, $this->row('pegawai')['access_version']);
        $this->assertSame('daily', $this->directory->state()['cursor']);
    }

    public function testCompleteLiveRecordWinsOverHistoricalDeleteWhenAnotherStatusIsOmitted(): void
    {
        $this->db->table('pegawai')->where('id', 7)->update(['menara_id' => 'a']);
        $this->directory->sync(fn () => $this->snapshot('old', [$this->employee('a'), ['id' => 'b', 'status' => 'CUTI']]));
        $this->directory->sync(fn ($path) => $path === 'snapshot'
            ? $this->snapshot('new', [['id' => 'a', 'deleted' => false, 'status' => 'AKTIF'], ['id' => 'b']])
            : ['nextCursor' => 'new', 'hasMore' => false, 'data' => [
                ['action' => 'DELETE', 'pegawai' => ['id' => 'a']],
                ['action' => 'UPDATE', 'pegawai' => ['id' => 'b', 'status' => 'PINDAH']],
            ]], snapshot: true);
        $this->assertTrue(AccountAccess::eligible((new AccountAccess($this->db))->employee(7)));
        $this->assertSame('PINDAH', $this->row('menara_pegawai', ['menara_id' => 'b'])['status']);
        $this->assertSame(1, $this->row('pegawai')['admin_suspended']);
        $this->assertSame(1, $this->row('pegawai')['access_version']);
    }

    public function testPartialSnapshotCannotSkipFailedHistoryOrReuseRowsAfterCursorReset(): void
    {
        $this->directory->sync(fn () => $this->snapshot('old', [$this->employee('a')]));
        $before = $this->row('menara_pegawai');
        $state = $this->directory->state();
        $snapshot = $this->snapshot('new', [['id' => 'a', 'namaLengkap' => 'Changed']]);
        $this->reject(fn ($path, $query) => $path === 'snapshot' ? $snapshot
            : ($query['since'] === 'old' ? $this->changes('mid', 'PINDAH', true) : throw new RuntimeException('Invalid cursor')), true);
        $this->assertSame($state, $this->directory->state());
        $this->assertSame($before, $this->row('menara_pegawai'));
        $this->db->table('menara_sync')->where('id', 1)->update(['cursor' => null]);
        $this->reject(fn () => $snapshot);
        $this->assertNull($this->directory->state()['cursor']);
        $this->assertSame($before, $this->row('menara_pegawai'));
    }

    public function testDailySnapshotDetectsDepartureFollowedByReturnAndKeepsSnapshotCursor(): void
    {
        $this->db->table('pegawai')->where('id', 7)->update(['menara_id' => 'a']);
        $this->directory->sync(fn () => $this->snapshot('old', [$this->employee('a')]));
        $this->db->query("INSERT INTO mt_wa_message_queue (meta_pegawai_id, meta_kind, status) VALUES (7,'meeting_handover','pending')");
        $this->directory->sync(function ($path, $query) {
            if ($path === 'snapshot') {
                return $this->snapshot('daily', [['namaLengkap' => 'Snapshot'] + $this->employee('a')]);
            }
            if ($query['since'] === 'old') {
                return $this->changes('between', 'CUTI', true);
            }
            $this->assertSame('between', $query['since']);
            return ['nextCursor' => 'later', 'hasMore' => false, 'data' => [
                ['action' => 'UPDATE', 'pegawai' => ['id' => 'a', 'status' => 'PINDAH']],
                ['action' => 'UPDATE', 'pegawai' => ['id' => 'a', 'status' => 'AKTIF', 'namaLengkap' => 'Later']],
            ]];
        }, snapshot: true, scheduled: true);
        $this->assertSame('daily', $this->directory->state()['cursor']);
        $this->assertSame('Snapshot', $this->row('menara_pegawai')['nama']);
        $this->assertSame('AKTIF', $this->row('menara_pegawai')['status']);
        $this->assertSame(1, $this->row('pegawai')['admin_suspended']);
        $this->assertSame(1, $this->row('pegawai')['access_version']);
        $this->assertSame('cancelled', $this->row('wa_message_queue')['status']);
    }

    public function testInvalidChangesCursorBlocksDailySnapshotButNotExplicitRecovery(): void
    {
        $this->directory->sync(fn () => $this->snapshot('old', [$this->employee('a')]));
        $load = fn ($path) => $path === 'snapshot' ? $this->snapshot('new', [$this->employee('a')])
            : throw new RuntimeException('Invalid cursor');
        try {
            $this->directory->sync($load, snapshot: true, scheduled: true);
            $this->fail('Daily snapshot skipped the invalid cursor.');
        } catch (RuntimeException $error) {
            $this->assertSame('Invalid cursor', $error->getMessage());
        }
        $this->assertSame('old', $this->directory->state()['cursor']);
        $this->directory->sync($load, snapshot: true);
        $this->assertSame('new', $this->directory->state()['cursor']);
    }

    public function testUniqueUnlinkedMatchIsNotAnAutomaticConflictOrAnImplicitLink(): void
    {
        $this->db->table('sso_settings')->where('id', 1)->update(['auto_create' => 1, 'emergency_pegawai_id' => 7]);
        $this->db->table('pegawai')->insert([
            'id' => 8, 'nama' => 'Akun Lama', 'nip' => '000000000000000008', 'username' => 'akun-lama',
            'password' => 'local-hash', 'is_admin' => 0, 'is_active' => 1,
        ]);
        $this->directory->sync(fn () => $this->snapshot('v1', [
            ['id' => 'collision', 'nip' => '000000000000000008', 'namaLengkap' => 'Bentrok', 'status' => 'AKTIF'],
            ['id' => 'new', 'nip' => '000000000000000009', 'namaLengkap' => 'Pegawai Baru', 'status' => 'PENSIUN'],
        ]));
        $this->assertSame(0, $this->db->table('menara_conflicts')->countAllResults());
        $this->assertNull($this->row('pegawai', ['id' => 8])['menara_id']);
        $this->assertNull($this->db->table('pegawai')->where('menara_id', 'collision')->get()->getRowArray());
        $this->assertNull($this->db->table('pegawai')->where('menara_id', 'new')->get()->getRowArray());
    }

    public function testRevokedLinkedAccountRemainsForMeetingHistoryAndCannotUseTheApplication(): void
    {
        $this->db->query("CREATE TABLE mt_meeting (id INTEGER PRIMARY KEY, pegawai_id INTEGER, status TEXT, waktu_selesai TEXT)");
        $this->db->query("INSERT INTO mt_meeting VALUES (1, 7, 'approved', '2099-01-01 00:00:00')");
        $this->db->table('pegawai')->where('id', 7)->update(['menara_id' => 'a']);
        $this->directory->sync(fn () => $this->snapshot('v1', [$this->employee('a')]));
        $this->db->query("INSERT INTO mt_wa_message_queue (id, meta_pegawai_id, meta_kind, status) VALUES "
            . "(1,7,'meeting_approved','pending'), (2,7,'new_meeting','pending'), (3,7,'zoom_created','processing')");
        $this->directory->sync(fn () => $this->changes('v2', 'PENSIUN'));
        $access = new AccountAccess($this->db);
        $this->assertFalse(AccountAccess::eligible($access->employee(7)));
        $this->assertSame(7, $this->row('meeting')['pegawai_id']);
        $this->assertSame(['cancelled', 'pending', 'processing'], array_column(
            $this->db->table('wa_message_queue')->orderBy('id')->get()->getResultArray(), 'status'));
        $this->directory->sync(fn () => $this->changes('v3', 'AKTIF'));
        $this->assertTrue(AccountAccess::eligible($access->employee(7)));
        $this->assertSame(1, $this->row('pegawai')['is_admin']);
        $this->assertSame(1, $this->row('pegawai')['admin_suspended']);
        $this->db->table('pegawai')->where('id', 7)->update(['is_active' => 0]);
        $this->directory->sync(fn () => $this->changes('v4', 'CUTI'));
        $this->assertFalse(AccountAccess::eligible($access->employee(7)));
    }

    public function testFailedIdentityUpdateLeavesCursorAndRequestForRetryAndDoesNotExposeException(): void
    {
        $this->directory->sync(fn () => $this->snapshot('v1', [$this->employee('a')]));
        $this->directory->request();
        $state = $this->directory->state();
        $this->assertSame('changes', MenaraScheduler::due($state, new DateTimeImmutable()));
        $this->db->table('sso_settings')->update(['sync_identity' => 1, 'emergency_pegawai_id' => 7]);
        $this->db->table('pegawai')->insert(['id' => 8, 'menara_id' => 'b', 'nip' => '000000000000000002', 'sso_only' => 1]);
        $this->db->query("CREATE TRIGGER stop_write BEFORE UPDATE ON mt_pegawai BEGIN SELECT RAISE(ABORT,'private'); END");
        $change = fn () => ['nextCursor' => 'v2', 'hasMore' => false, 'data' => [
            ['action' => 'CREATE', 'pegawai' => ['id' => 'b', 'namaLengkap' => 'Nama', 'nip' => '000000000000000002', 'status' => 'AKTIF']],
        ]];
        $this->reject($change);
        $this->assertSame($state, $this->directory->state());
        $this->assertNotEmpty($this->directory->activity()['warning']);
        $this->assertStringNotContainsString('private', serialize($this->directory->activity()));
        $this->db->query('DROP TRIGGER stop_write');
        $this->directory->sync($change);
        $this->assertNull($this->directory->activity()['requestedAt']);
        $this->assertNull($this->directory->activity()['warning']);
        $this->assertSame(1, $this->row('pegawai', ['menara_id' => 'b'])['sso_only']);
        $this->assertSame('Nama', $this->row('pegawai', ['id' => 8])['nama']);
    }

    public function testRawSnapshotAndSparseChangesDistinguishEmptyUnitObjectFromNull(): void
    {
        $this->directory->sync($this->client(
            '{"snapshotCursor":"s","hasMore":false,"data":[{"id":"a","unitKerja":{"code":"A"}}]}',
        ));
        $this->assertSame('s', $this->directory->state()['cursor']);
        $this->assertSame('A', $this->row('menara_pegawai')['unit_code']);

        $this->directory->sync($this->client(
            '{"nextCursor":"c","hasMore":false,"data":[{"action":"UPDATE","pegawai":{"id":"a","unitKerja":{}}}]}',
        ));
        $this->assertSame('A', $this->row('menara_pegawai')['unit_code']);
        $this->directory->sync($this->client('{"nextCursor":"empty","hasMore":false,"data":[]}'));
        $this->assertSame('empty', $this->directory->state()['cursor']);
        $this->directory->sync($this->client(
            '{"nextCursor":"end","hasMore":false,"data":[{"action":"UPDATE","pegawai":{"id":"a","unitKerja":null}}]}',
        ));
        $this->assertNull($this->row('menara_pegawai')['unit_code']);
    }

    public function testMalformedRawChangesKeepCursorRequestAndDirectoryIntact(): void
    {
        $this->directory->sync(fn () => $this->snapshot('old', [$this->employee('a')]));
        $this->directory->request();
        $state = $this->directory->state();
        $employee = $this->row('menara_pegawai');
        foreach ([
            '{}',
            '{"0":{"action":"DELETE","pegawai":{"id":"a"}}}',
            '[[]]',
            '[{"action":"UPDATE","pegawai":[]}]',
            '[{"action":"UPDATE","pegawai":{"id":"a","unitKerja":[]}}]',
            '[{"action":"UPDATE","pegawai":{"id":"a","unitKerja":[{"code":"private"}]}}]',
        ] as $index => $data) {
            $this->reject($this->client('{"nextCursor":"new","hasMore":false,"data":' . $data . '}'));
            $this->assertSame($state, $this->directory->state());
            $this->assertSame($employee, $this->row('menara_pegawai'));
            $this->assertSame($index + 1, $this->db->table('menara_sync_runs')->where('status', 'failed')->countAllResults());
        }
    }

    public function testMalformedRawSnapshotCannotCommitEvenItsValidFirstPage(): void
    {
        $state = $this->directory->state();
        foreach (['[]', '{"0":{"id":"b"}}', '[[]]', '[{"id":"b","unitKerja":[]}]'] as $index => $data) {
            $this->reject($this->client(
                '{"snapshotCursor":"new","hasMore":true,"nextAfterId":"a","data":[{"id":"a"}]}',
                '{"hasMore":false,"data":' . $data . '}',
            ));
            $this->assertSame($state, $this->directory->state());
            $this->assertSame(0, $this->db->table('menara_pegawai')->countAllResults());
            $this->assertSame($index + 1, $this->db->table('menara_sync_runs')->where('status', 'failed')->countAllResults());
        }
    }

    public function testMalformedLaterRawChangesKeepOnlyTheLastCommittedPage(): void
    {
        $this->directory->sync(fn () => $this->snapshot('old', [$this->employee('a')]));
        $this->directory->request();
        $state = $this->directory->state();
        $this->reject($this->client(
            '{"nextCursor":"mid","hasMore":true,"data":[{"action":"UPDATE","pegawai":{"id":"a","status":"CUTI"}}]}',
            '{"nextCursor":"end","hasMore":false,"data":[{"action":"DELETE","pegawai":{"id":"a"}},'
                . '{"action":"INSERT","pegawai":{"id":"b","unitKerja":[]}}]}',
        ));
        $state['cursor'] = 'mid';
        $state['revision']++;
        $this->assertSame($state, $this->directory->state());
        $this->assertSame(1, $this->db->table('menara_pegawai')->countAllResults());
        $this->assertSame('CUTI', $this->row('menara_pegawai')['status']);
        $this->assertSame(0, $this->row('menara_pegawai')['deleted']);
        $this->assertSame('failed', $this->row('menara_sync_runs', ['kind' => 'changes'])['status']);
    }

    public function testSnapshotStoresUnitCodeAndIgnoresUnknownFields(): void
    {
        $this->directory->sync(fn () => $this->snapshot('v1', [[
            'id' => 'unit-test', 'nip' => '000000000000000002', 'status' => 'AKTIF',
            'unitKerja' => ['id' => 'u1', 'code' => 'UNIT-C', 'kodeBps' => 'BPS-C', 'name' => 'Unit C'],
            'futureField' => ['ignored' => true],
        ]]));
        $row = $this->row('menara_pegawai', ['menara_id' => 'unit-test']);
        $this->assertSame('UNIT-C', $row['unit_code']);
    }

    public function testChangesPreserveAbsentFieldsClearNullsAndHandlePartialTombstones(): void
    {
        $this->directory->sync(fn () => $this->snapshot('old', [$this->employee('a')]));
        $this->db->table('pegawai')->where('id', 7)->update(['menara_id' => 'a', 'is_active' => 0]);
        $this->directory->sync(function ($path, $query) {
            $this->assertSame('changes', $path);
            $this->assertSame(500, $query['limit']);
            return match ($query['since']) {
                'old' => ['nextCursor' => 'mid', 'hasMore' => true, 'data' => [
                    ['action' => 'UPDATE', 'pegawai' => ['id' => 'a', 'namaLengkap' => null, 'newField' => 3]],
                    ['action' => 'UPDATE', 'pegawai' => ['id' => 'a', 'status' => 'NON_AKTIF']],
                ]],
                'mid' => ['nextCursor' => 'end', 'hasMore' => false, 'data' => [
                    ['action' => 'DELETE', 'pegawai' => ['id' => 'a', 'deleted' => false]],
                    ['action' => 'DELETE', 'pegawai' => ['id' => 'b']],
                ]],
            };
        });
        $row = $this->row('menara_pegawai', ['menara_id' => 'a']);
        $this->assertNull($row['nama']);
        $this->assertSame(self::NIP, $row['nip']);
        $this->assertSame('NON_AKTIF', $row['status']);
        $this->assertSame(2, $this->db->table('menara_pegawai')->where('deleted', 1)->countAllResults());
        $this->assertSame('end', $this->row('menara_sync')['cursor']);
        $this->assertSame(0, $this->row('pegawai')['is_active']);
    }

    public function testFailedPageRollsBackOnlyThatPageAndReleasesTransaction(): void
    {
        $this->directory->sync(fn () => $this->snapshot('v1', [$this->employee('a')]));
        $this->db->query("CREATE TRIGGER block_page BEFORE UPDATE ON mt_menara_pegawai WHEN NEW.status='BLOCK' BEGIN SELECT RAISE(ABORT, 'private'); END");
        $this->reject(fn ($path, $query) => $query['since'] === 'v1'
            ? $this->changes('v2', 'CUTI', true)
            : $this->changes('v3', 'BLOCK'));
        $this->assertSame('v2', $this->row('menara_sync')['cursor']);
        $this->assertSame('CUTI', $this->row('menara_pegawai')['status']);
        $this->reject(fn () => $this->changes('v2', 'AKTIF', true));
        $this->directory->sync(fn () => $this->changes('v3', 'PENSIUN'));
        $this->assertSame('PENSIUN', $this->row('menara_pegawai')['status']);
    }

    public function testConcurrentChangeCannotBeOverwrittenBySlowSnapshotEvenWithSameCursor(): void
    {
        $this->directory->sync(fn () => $this->snapshot('v1', [$this->employee('a')]));
        $this->reject(function () {
            $this->directory->sync(fn () => $this->snapshot('v1', [['status' => 'PINDAH'] + $this->employee('a')]), true);
            return $this->snapshot('stale', [$this->employee('a')]);
        }, true);
        $this->assertSame('PINDAH', $this->row('menara_pegawai')['status']);
        $this->assertSame('v1', $this->row('menara_sync')['cursor']);
    }

    public function testLinkRejectsMissingHistoryInvalidTimesAndUnusableCursorsBeforeWriting(): void
    {
        $this->db->table('pegawai')->insert(['id' => 8, 'nip' => 'invalid', 'is_admin' => 1]);
        $this->db->table('sso_settings')->update(['emergency_pegawai_id' => 8]);
        $this->directory->sync(fn () => $this->snapshot('v1', [$this->employee('a')]));
        $state = $this->directory->state();
        $latest = $this->row('menara_sync_runs');
        $blocked = function () {
            $this->assertNotEmpty($this->directory->activity()['warning']);
            $this->assertSame(1, $this->directory->link());
            try {
                $this->directory->link(true);
                $this->fail('Link accepted without a fresh completed run.');
            } catch (DomainException $error) {
                $this->assertNotEmpty($error->getMessage());
            }
            $this->assertNull($this->row('pegawai', ['id' => 7])['menara_id']);
            $this->assertSame(0, $this->db->table('menara_conflicts')->countAllResults());
        };
        foreach ([['revision' => 0], ['last_sync_at' => 'now'], ['last_sync_at' => date('Y-m-d H:i:s', time() + 60)],
            ['last_sync_at' => date('Y-m-d H:i:s', time() - 1900)], ['last_snapshot_at' => 'yesterday'],
            ['last_snapshot_at' => date('Y-m-d H:i:s', time() - 37 * 3600)], ['cursor' => null], ['cursor' => '  '],
            ['cursor' => ' leading'], ['cursor' => "a\nb"], ['requested_at' => date('Y-m-d H:i:s', time() - 700)]] as $change) {
            $this->db->table('menara_sync')->update($change);
            $blocked();
            $this->db->table('menara_sync')->update(array_intersect_key($state, $change));
        }
        foreach ([['status' => 'running'], ['status' => 'failed'], ['finished_at' => null], ['finished_at' => 'now'],
            ['finished_at' => date('Y-m-d H:i:s', time() + 60)], ['started_at' => date('Y-m-d H:i:s', time() + 60)]] as $change) {
            $this->db->table('menara_sync_runs')->update($change);
            $blocked();
            $this->db->table('menara_sync_runs')->update(array_intersect_key($latest, $change));
        }
        $this->db->table('menara_sync_runs')->emptyTable();
        $blocked();
        $this->directory->sync(fn () => ['hasMore' => false, 'nextCursor' => 'v1', 'data' => []]);
        $this->assertSame(1, $this->directory->link(true));
    }

    public function testOnlyACompletedNewerRunCanSupersedeAnInterruptedSync(): void
    {
        $this->directory->sync(fn () => $this->snapshot('v1', [$this->employee('a')]));
        $this->reject(function () {
            $this->assertNotEmpty($this->directory->activity()['warning']);
            $this->directory->sync(fn () => ['hasMore' => false, 'nextCursor' => 'v1', 'data' => []]);
            return $this->changes('partial', 'CUTI', true);
        });
        $this->assertSame('v1', $this->directory->state()['cursor']);
        $this->assertSame('AKTIF', $this->row('menara_pegawai')['status']);
        $this->assertNull($this->directory->activity()['warning']);
    }

    public function testLinkCommandRejectsValuedUnknownAndTrailingArguments(): void
    {
        $command = new MenaraLink(service('logger'), service('commands'));
        foreach ([['apply' => 'false'], ['apply' => '0'], ['apply' => false], ['apply' => 0], ['apply' => true],
            ['apply' => []], ['apply' => ''], ['apply=true' => null], ['apply=false' => null], ['unknown' => null],
            ['apply' => null, 'other' => null], ['apply' => null, 'trailing']] as $options) {
            $this->resetStreamFilterBuffer();
            $this->assertSame(EXIT_ERROR, $command->run($options));
            $this->assertStringContainsString('menara:link [--apply]', $this->getStreamFilterBuffer());
        }
    }

    public function testLinkRequiresUsableEmergencyAccountOnlyOnApplyAndSupportsNumericIds(): void
    {
        $this->directory->sync(fn () => $this->snapshot('v1', [$this->employee('0')]));
        $this->db->table('pegawai')->insert(['id' => 8, 'nip' => 'invalid']);
        $this->assertSame(1, $this->directory->link());
        $this->assertSame(0, $this->db->table('menara_conflicts')->countAllResults());
        foreach ([[null, 1, 1, null], [99, 1, 1, null], [8, 1, 0, null], [8, 0, 1, null], [8, 1, 1, 'taken']] as [$id, $active, $admin, $linked]) {
            $this->db->table('sso_settings')->where('id', 1)->update(['emergency_pegawai_id' => $id]);
            $this->db->table('pegawai')->where('id', 8)->update(['is_active' => $active, 'is_admin' => $admin, 'menara_id' => $linked]);
            try {
                $this->directory->link(true);
                $this->fail('Linking must preserve emergency access.');
            } catch (DomainException $error) {
                $this->assertStringContainsString('admin darurat', $error->getMessage());
            }
            $this->assertNull($this->row('pegawai', ['id' => 7])['menara_id']);
            $this->assertSame(0, $this->db->table('menara_conflicts')->countAllResults());
        }
        $this->db->table('pegawai')->where('id', 8)->update(['menara_id' => null]);
        $this->assertSame(1, $this->directory->link(true));
        $this->assertSame('0', $this->row('pegawai', ['id' => 7])['menara_id']);
    }

    public function testLinkRequiresUniqueExactEligiblePairsAndSkipsEmergencyAndOccupiedIds(): void
    {
        $this->db->table('sso_settings')->where('id', 1)->update(['emergency_pegawai_id' => 7]);
        $rows = [$this->employee('emergency')];
        foreach ([8, 9, 10, 11, 12, 13, 14, 15, 16] as $id) {
            $nip = sprintf('%018d', $id === 15 ? 14 : $id);
            $this->db->table('pegawai')->insert([
                'id' => $id, 'nip' => $id === 16 ? '16' : $nip, 'is_active' => (int) ($id !== 12),
                'menara_id' => $id === 13 ? 'm9' : null,
            ]);
            if ($id !== 15) {
                $rows[] = ['id' => 'm' . $id, 'nip' => $nip, 'deleted' => $id === 11,
                    'status' => match ($id) { 8 => 'CUTI', 10 => 'UNKNOWN', default => 'AKTIF' }];
            }
        }
        $rows[] = ['id' => 'duplicate', 'nip' => sprintf('%018d', 16), 'status' => 'AKTIF'];
        $this->directory->sync(fn () => $this->snapshot('v1', $rows));
        $this->assertSame(1, $this->directory->link());
        $this->assertNull($this->row('pegawai', ['id' => 8])['menara_id']);
        $this->assertSame(1, $this->directory->link(true));
        $this->assertSame('m8', $this->row('pegawai', ['id' => 8])['menara_id']);
        $this->assertSame('m9', $this->row('pegawai', ['id' => 13])['menara_id']);
        $this->assertSame(2, $this->db->table('pegawai')->where('menara_id IS NOT NULL')->countAllResults());
        $count = $this->db->table('menara_conflicts')->countAllResults();
        $this->assertGreaterThan(0, $count);
        $this->assertSame(0, $this->directory->link(true));
        $this->assertSame($count, $this->db->table('menara_conflicts')->countAllResults());
    }

    public function testScheduleBootstrapsAndCatchesUpOnceAfterDailyCutoff(): void
    {
        $now = new DateTimeImmutable('2026-12-31 02:34:00');
        $state = $this->row('menara_sync');
        $this->assertSame('snapshot', MenaraScheduler::due($state, $now));
        $state['cursor'] = 'v1';
        $state['last_snapshot_at'] = '2026-12-30 02:36:00';
        $state['last_sync_at'] = '2026-12-31 02:25:00';
        $this->assertNull(MenaraScheduler::due($state, $now));
        $this->assertSame('snapshot', MenaraScheduler::due($state, $now->modify('+1 minute')));
        $this->assertSame('snapshot', MenaraScheduler::due($state, $now->modify('+8 hours')));
        $this->assertSame('changes', MenaraScheduler::due($state, $now->modify('+4 minutes'), $now->modify('+30 minutes')));
        $state['last_sync_at'] = $state['last_snapshot_at'] = '2026-12-31 02:36:00';
        $this->assertNull(MenaraScheduler::due($state, $now->modify('+11 minutes')));
        $this->assertSame('changes', MenaraScheduler::due($state, $now->modify('+12 minutes')));
    }

    public function testSyncRecordsDuplicateNipsWithoutBlockingOthersAndDeduplicatesUponReplay(): void
    {
        $this->db->table('pegawai')->insert(['id' => 8, 'nip' => '000000000000000008', 'is_admin' => 1]);
        $this->db->table('sso_settings')->where('id', 1)->update(['emergency_pegawai_id' => 8]);
        $load = fn () => $this->snapshot('v1', [$this->employee('A'), $this->employee('B'),
            ['id' => 'C', 'status' => 'CUTI', 'nip' => null, 'namaLengkap' => null, 'unitKerja' => null]]);
        $this->directory->sync($load);
        $this->assertSame('CUTI', $this->row('menara_pegawai', ['menara_id' => 'C'])['status']);
        $count = $this->db->table('menara_conflicts')->countAllResults();
        $this->assertGreaterThan(0, $count);
        $this->directory->sync($load, true);
        $this->assertSame($count, $this->db->table('menara_conflicts')->countAllResults());
        $this->assertSame(0, $this->directory->link(true));
    }

    public function testRejectsInsecureEndpointAndHeaderInjectionWithoutNetwork(): void
    {
        foreach ([['http://menara.example', 'key'], ['https://user@menara.example', 'key'],
            ['https://menara.example', "key\r\nx: header"], ['https://menara.example', '']] as [$url, $key]) {
            try {
                new MenaraClient($url, $key);
                $this->fail('Invalid configuration accepted.');
            } catch (InvalidArgumentException $e) {
                $this->assertStringNotContainsString('key', $e->getMessage());
            }
        }
    }

    private function client(string ...$pages): MenaraClient
    {
        return new MenaraClient('https://menara.example', 'fixture', static function ($url, $options) use (&$pages) {
            $options[CURLOPT_WRITEFUNCTION](null, array_shift($pages));
            return 200;
        });
    }

    private function employee(string $id): array
    {
        return ['id' => $id, 'nip' => self::NIP, 'namaLengkap' => 'Nama', 'status' => 'AKTIF', 'unitKerja' => null];
    }

    private function snapshot(string $cursor, array $data): array
    {
        return ['hasMore' => false, 'snapshotCursor' => $cursor, 'data' => $data];
    }

    private function changes(string $cursor, string $status, bool $more = false): array
    {
        return ['nextCursor' => $cursor, 'hasMore' => $more, 'data' => [
            ['action' => 'UPDATE', 'pegawai' => ['id' => 'a', 'status' => $status]],
        ]];
    }

    private function reject(callable $fetch, bool $snapshot = false): void
    {
        try {
            $this->directory->sync($fetch, $snapshot);
            $this->fail('Unsafe update accepted.');
        } catch (RuntimeException $e) {
            $this->assertStringNotContainsString('private', $e->getMessage());
        }
    }

    private function row(string $table, array $where = []): array
    {
        return $this->db->table($table)->where($where)->get()->getRowArray();
    }
}
