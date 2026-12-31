<?php

use App\Commands\MenaraScheduler;
use App\Database\Migrations\AddAccountsSso;
use App\Libraries\MenaraClient;
use App\Libraries\MenaraDirectory;
use CodeIgniter\Database\SQLite3\Connection;
use CodeIgniter\Database\SQLite3\Forge;
use CodeIgniter\Test\CIUnitTestCase;

final class MenaraTest extends CIUnitTestCase
{
    private const NIP = '000000000000000001';
    private AddAccountsSso $migration;
    private MenaraDirectory $directory;

    protected function setUp(): void
    {
        parent::setUp();
        if (!extension_loaded('sqlite3')) {
            $this->markTestSkipped('Menara tests require SQLite3.');
        }
        $this->db = new Connection(['database' => ':memory:', 'DBPrefix' => 'mt_', 'DBDebug' => true]);
        $this->db->query('CREATE TABLE mt_pegawai (id INTEGER PRIMARY KEY AUTOINCREMENT, nip VARCHAR(18), is_admin INTEGER DEFAULT 0)');
        $this->db->query('INSERT INTO mt_pegawai (id, nip, is_admin) VALUES (7, ?, 1)', [self::NIP]);
        require_once APPPATH . 'Database/Migrations/2026-12-31-000001_AddAccountsSso.php';
        $this->migration = new AddAccountsSso(new Forge($this->db));
        $this->migration->up();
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
        $this->migration->down();
        $this->assertSame(['id' => 7, 'nip' => self::NIP, 'is_admin' => 1], $this->row('pegawai', ['id' => 7]));
        $this->assertFalse($this->db->tableExists('menara_sync'));
        $this->migration->up();
        $this->assertNull($this->row('pegawai', ['id' => 7])['menara_id']);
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
        $this->directory->sync(fn () => $this->snapshot('v2', [$this->employee('a')]), true);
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
            [$this->snapshot('new', [['id' => 'b']])],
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

    public function testReappearingSnapshotRestoresTombstoneWithoutClearingUnsentFields(): void
    {
        $this->directory->sync(fn () => $this->snapshot('v1', [$this->employee('a')]));
        $this->directory->sync(fn () => ['nextCursor' => 'v2', 'hasMore' => false,
            'data' => [['action' => 'DELETE', 'pegawai' => ['id' => 'a']]]]);
        $this->directory->sync(fn () => $this->changes('v2b', 'AKTIF'));
        $this->assertSame(1, $this->row('menara_pegawai')['deleted']);
        $this->directory->sync(fn () => $this->snapshot('v3', [['id' => 'a', 'status' => null]]), true);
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
            $this->directory->sync(fn () => $this->snapshot('v1', [['id' => 'a', 'status' => 'PINDAH']]), true);
            return $this->snapshot('stale', [$this->employee('a')]);
        }, true);
        $this->assertSame('PINDAH', $this->row('menara_pegawai')['status']);
        $this->assertSame('v1', $this->row('menara_sync')['cursor']);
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
        $load = fn () => $this->snapshot('v1', [$this->employee('A'), $this->employee('B'), ['id' => 'C', 'status' => 'CUTI']]);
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

    private function employee(string $id): array
    {
        return ['id' => $id, 'nip' => self::NIP, 'namaLengkap' => 'Nama', 'status' => 'AKTIF'];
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
