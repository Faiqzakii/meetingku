<?php

use App\Controllers\RuanganController;
use App\Libraries\AccountAccess;
use App\Models\RuanganModel;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\FeatureTestTrait;
use CodeIgniter\Test\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Tests\Support\Libraries\PegawaiTestDatabase;

/** @internal */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class RuanganAgendaAccessTest extends CIUnitTestCase
{
    use FeatureTestTrait;

    private const PASSWORD_HASH = 'room-test-password-hash';

    protected function setUp(): void
    {
        parent::setUp();

        if (!extension_loaded('sqlite3')) {
            $this->markTestSkipped('SQLite3 is required for room agenda tests.');
        }

        $this->db = PegawaiTestDatabase::create();
        $this->db->query('CREATE TABLE ruangan (id INTEGER PRIMARY KEY, nama_ruangan TEXT, tipe TEXT, '
            . 'is_active INTEGER NOT NULL, created_at TEXT, updated_at TEXT)');
        $this->db->query('CREATE TABLE meeting (id INTEGER PRIMARY KEY, nama_keg TEXT, ruangan_id INTEGER, '
            . 'pegawai_id INTEGER, waktu_mulai TEXT, waktu_selesai TEXT, status TEXT, '
            . 'FOREIGN KEY (ruangan_id) REFERENCES ruangan(id) ON DELETE RESTRICT)');
        $this->db->query("INSERT INTO ruangan (id, nama_ruangan, tipe, is_active) VALUES
            (1, 'Ruang Uji Agenda', 'Hybrid', 1),
            (2, 'Ruang Nonaktif', 'Offline', 0),
            (3, 'Ruang Kosong', 'Offline', 1)");
        $this->db->query("INSERT INTO pegawai (id, nama, nip, username, is_admin, password) VALUES
            (1, 'Nama Pemohon Internal', '198501012010011001', 'admin-ruang', 1, ?),
            (2, 'Pegawai Biasa', '198501012010011002', 'pegawai-ruang', 0, ?)", [self::PASSWORD_HASH, self::PASSWORD_HASH]);
        $this->db->query(<<<'SQL'
            INSERT INTO meeting VALUES
                (1, 'Rapat Uji Menunggu', 1, 1, '2025-09-15 08:00:00', '2025-09-15 09:00:00', 'pending'),
                (2, 'Rapat Uji Disetujui', 1, 1, '2025-09-15 09:00:00', '2025-09-15 10:00:00', 'approved'),
                (3, 'Rapat Uji Ditolak', 1, 1, '2025-09-15 10:00:00', '2025-09-15 11:00:00', 'rejected'),
                (4, 'Rapat Mulai Kemarin', 1, 1, '2025-09-14 23:30:00', '2025-09-15 01:30:00', 'approved'),
                (5, 'Rapat Sampai Besok', 1, 1, '2025-09-15 22:00:00', '2025-09-16 01:00:00', 'approved'),
                (6, 'Rapat Berakhir Tepat Tengah Malam', 1, 1, '2025-09-14 22:00:00', '2025-09-15 00:00:00', 'approved'),
                (7, 'Rapat Dimulai Tepat Besok', 1, 1, '2025-09-16 00:00:00', '2025-09-16 02:00:00', 'approved'),
                (8, 'Rapat Riwayat Dibatalkan', 2, 1, '2025-09-15 09:00:00', '2025-09-15 10:00:00', 'cancelled')
            SQL);
    }

    public static function viewers(): array
    {
        return [
            'guest' => [[], false],
            'employee' => [self::identity(2), true],
            'admin' => [self::identity(1), true],
            'deleted employee' => [self::identity(999), false],
        ];
    }

    #[DataProvider('viewers')]
    public function testAgendaShowsOnlyTheDataAllowedForTheViewer(array $session, bool $canSeeInternal): void
    {
        $agenda = $this->withSession($session)->get('/ruangan/1/meetings?date=2025-09-15');

        $agenda->assertStatus(200);
        $agenda->assertSee('Rapat Uji Disetujui');
        $agenda->assertSee('Rapat Mulai Kemarin');
        $agenda->assertSee('Rapat Sampai Besok');
        $agenda->assertDontSee('Rapat Berakhir Tepat Tengah Malam');
        $agenda->assertDontSee('Rapat Dimulai Tepat Besok');
        foreach (['Rapat Uji Menunggu', 'Rapat Uji Ditolak', 'Nama Pemohon Internal'] as $detail) {
            if ($canSeeInternal) {
                $agenda->assertSee($detail);
            } else {
                $agenda->assertDontSee($detail);
            }
        }
    }

    public static function revokedRoomWrites(): iterable
    {
        yield 'demotion before creation' => ['create', ['is_admin' => 0]];
        yield 'suspension before update' => ['update', ['admin_suspended' => 1]];
        yield 'revocation before deleting an empty room' => ['delete', ['access_version' => 1]];
    }

    #[DataProvider('revokedRoomWrites')]
    public function testRoomWriteRechecksAdminAfterIdentityFilter(string $action, array $change): void
    {
        session()->set(self::identity(1));
        (new AccountAccess($this->db))->refresh();
        $this->assertTrue(session('is_admin'));
        $rooms = new RuanganModel($this->db);
        $before = $rooms->orderBy('id')->findAll();
        $request = service('incomingrequest');
        $request->setGlobal('post', ['nama_ruangan' => 'Ruang Baru', 'tipe' => 'Online', 'is_active' => '1']);
        $controller = new RuanganController();
        $controller->initController($request, service('response'), service('logger'));
        $this->db->table('pegawai')->where('id', 1)->update($change);

        $response = $action === 'create' ? $controller->create() : $controller->{$action}(3);

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame($before, $rooms->orderBy('id')->findAll());
        $this->assertNotEmpty(session()->getFlashdata('error'));
        $this->assertNull(session()->getFlashdata('success'));
        $this->assertSame(0, $this->db->transDepth);
    }

    public function testCurrentAdminCanCreateAndDeleteAnUnusedRoom(): void
    {
        $this->postAsAdmin('/ruangan/create', [
            'nama_ruangan' => 'Ruang Baru', 'tipe' => 'Online', 'is_active' => '1',
        ])->assertSessionHas('success');
        $rooms = new RuanganModel($this->db);
        $created = $rooms->where('nama_ruangan', 'Ruang Baru')->first();
        $this->assertSame('Online', $created['tipe']);
        $this->assertTrue(bool_val($created['is_active']));
        $this->postAsAdmin('/ruangan/delete/' . $created['id'])->assertSessionHas('success');
        $this->assertNull($rooms->find($created['id']));
    }

    public function testRoomCanKeepItsNameWhenDeactivatedWithoutRemovingBookings(): void
    {
        $result = $this->postAsAdmin('/ruangan/update/1', [
            'nama_ruangan' => 'Ruang Uji Agenda',
            'tipe' => 'Hybrid',
            'is_active' => '0',
        ]);

        $result->assertRedirectTo(base_url('ruangan'));
        $result->assertSessionHas('success');
        $rooms = new RuanganModel($this->db);
        $this->assertFalse(bool_val($rooms->find(1)['is_active']));
        $this->assertSame(['Rapat Mulai Kemarin', 'Rapat Uji Disetujui', 'Rapat Sampai Besok'], array_column(
            $rooms->getMeetings(1, '2025-09-15', false),
            'nama_keg',
        ));
    }

    public static function duplicateMutations(): array
    {
        return [
            'create' => ['/ruangan/create'],
            'update' => ['/ruangan/update/1'],
        ];
    }

    #[DataProvider('duplicateMutations')]
    public function testOtherRoomNameIsRejectedEvenIfTheRoomIsInactive(string $path): void
    {
        $result = $this->postAsAdmin($path, [
            'nama_ruangan' => 'Ruang Nonaktif',
            'tipe' => 'Offline',
            'is_active' => '1',
        ]);

        $result->assertRedirect();
        $result->assertSessionHas('error', 'Nama ruangan sudah digunakan');
        $rooms = new RuanganModel($this->db);
        $this->assertSame('Ruang Uji Agenda', $rooms->find(1)['nama_ruangan']);
        $this->assertSame(1, $rooms->where('nama_ruangan', 'Ruang Nonaktif')->countAllResults());
    }

    public function testRoomWithOnlyACancelledBookingCannotBeDeleted(): void
    {
        $result = $this->postAsAdmin('/ruangan/delete/2');

        $result->assertRedirectTo(base_url('ruangan'));
        $result->assertSessionHas(
            'error',
            'Ruangan tidak dapat dihapus karena sudah digunakan untuk rapat. Nonaktifkan ruangan agar riwayat rapat tetap tersimpan.',
        );
        $rooms = new RuanganModel($this->db);
        $this->assertSame('Ruang Nonaktif', $rooms->find(2)['nama_ruangan']);
    }

    public function testForeignKeyFailureAfterPrecheckStillRedirects(): void
    {
        $this->db->query(<<<'SQL'
            CREATE TRIGGER create_late_booking BEFORE DELETE ON ruangan WHEN OLD.id = 3 BEGIN
                INSERT INTO meeting VALUES
                    (9, 'Rapat Baru', 3, 1, '2025-09-15 09:00:00', '2025-09-15 10:00:00', 'pending');
            END
            SQL);

        $result = $this->postAsAdmin('/ruangan/delete/3');

        $result->assertRedirectTo(base_url('ruangan'));
        $result->assertSessionHas('error', 'Gagal menghapus data ruangan');
        $rooms = new RuanganModel($this->db);
        $this->assertSame('Ruang Kosong', $rooms->find(3)['nama_ruangan']);
    }

    public function testBookingRoomLockAllowsInactiveOriginalOnlyAndChecksApprovedOverlap(): void
    {
        $rooms = new RuanganModel($this->db);
        $this->assertTrue($this->db->transBegin());
        try {
            $this->assertSame(1, (int) $rooms->lockBookingRoom(1)['id']);
            $this->assertNull($rooms->lockBookingRoom(2));
            $this->assertNull($rooms->lockBookingRoom(2, 1));
            $this->assertSame(2, (int) $rooms->lockBookingRoom(2, 2)['id']);
            $this->assertNull($rooms->lockBookingRoom(999, 999));
            $this->assertTrue($rooms->hasApprovedOverlap(1, '2025-09-15 09:30:00', '2025-09-15 10:30:00'));
            $this->assertFalse($rooms->hasApprovedOverlap(1, '2025-09-15 09:00:00', '2025-09-15 10:00:00', 2));
            $this->assertFalse($rooms->hasApprovedOverlap(1, '2025-09-15 10:00:00', '2025-09-15 11:00:00'));
            $this->assertFalse($rooms->hasApprovedOverlap(2, '2025-09-15 09:00:00', '2025-09-15 10:00:00'));
        } finally {
            $this->db->transRollback();
        }
    }

    private static function identity(int $employeeId): array
    {
        return [
            'logged_in' => true,
            'is_admin' => $employeeId === 1,
            'pegawai_id' => $employeeId,
            'password_fingerprint' => hash('sha256', self::PASSWORD_HASH),
        ];
    }

    private function postAsAdmin(string $path, array $data = []): TestResponse
    {
        $security = service('security');
        $data[$security->getTokenName()] = $security->getHash();

        return $this->withSession(self::identity(1))->post($path, $data);
    }
}
