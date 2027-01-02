<?php

use App\Controllers\MeetingController;
use App\Database\Migrations\AddMenaraUnitPolicy;
use App\Database\Migrations\CreateZoomOperations;
use App\Libraries\AccountAccess;
use App\Libraries\MeetingNotice;
use App\Libraries\ZoomLibrary;
use App\Models\MeetingModel;
use App\Models\WaMessageQueueModel;
use CodeIgniter\Config\Factories;
use CodeIgniter\Database\SQLite3\Forge;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\StreamFilterTrait;
use Config\Database;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

require_once APPPATH . 'Database/Migrations/2026-12-09-000003_CreateZoomOperations.php';

/** @internal */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class MeetingLifecycleTest extends CIUnitTestCase
{
    use StreamFilterTrait;

    private MeetingModel $bookings;
    private WaMessageQueueModel $queue;

    protected function setUp(): void
    {
        parent::setUp();
        if (!extension_loaded('sqlite3')) {
            $this->markTestSkipped('SQLite3 is required for booking lifecycle tests.');
        }
        $config = new class extends Database {
            public array $tests = ['DBDriver' => 'SQLite3', 'database' => ':memory:', 'DBDebug' => true];
        };
        Factories::injectMock('config', Database::class, $config);
        $this->db = Database::connect('tests');
        $this->db->query('CREATE TABLE ruangan (id INTEGER PRIMARY KEY, nama_ruangan TEXT, tipe TEXT, is_active INTEGER)');
        $this->db->query("INSERT INTO ruangan VALUES (1, 'Aula', 'Hybrid', 1), (2, 'Ruang Arsip', 'Offline', 0)");
        $this->db->query('CREATE TABLE pegawai (id INTEGER PRIMARY KEY, nama TEXT, no_hp TEXT, username TEXT, is_admin INTEGER, '
            . 'is_active INTEGER, menara_id TEXT, sso_only INTEGER DEFAULT 0, admin_suspended INTEGER DEFAULT 0, '
            . 'access_version INTEGER DEFAULT 0, password TEXT)');
        $this->db->query("INSERT INTO pegawai VALUES (1, 'Pemohon Uji', NULL, 'pemohon', 1, 1, NULL, 0, 0, 0, 'hash')");
        $this->db->query('CREATE TABLE menara_pegawai (menara_id TEXT PRIMARY KEY, nama TEXT, nip TEXT, status TEXT, deleted INTEGER DEFAULT 0, unit_code TEXT)');
        $this->db->query('CREATE TABLE sso_settings (id INTEGER PRIMARY KEY, enabled INTEGER, emergency_pegawai_id INTEGER, auto_create INTEGER DEFAULT 0, sync_identity INTEGER DEFAULT 0, provision_unit TEXT)');
        $this->db->query('INSERT INTO sso_settings (id, enabled, emergency_pegawai_id) VALUES (1, 0, 1)');
        require_once APPPATH . 'Database/Migrations/2027-01-02-000001_AddMenaraUnitPolicy.php';
        (new AddMenaraUnitPolicy(new Forge($this->db)))->up();
        $this->db->query(<<<'SQL'
            CREATE TABLE meeting (
                id INTEGER PRIMARY KEY, nama_keg TEXT, ruangan_id INTEGER, pegawai_id INTEGER, jumlah_peserta INTEGER,
                fasilitas TEXT, waktu_mulai TEXT, waktu_selesai TEXT, status TEXT, zoom_meeting_id TEXT,
                zoom_source_meeting_id INTEGER, zoom_join_url TEXT, zoom_start_url TEXT, start_token TEXT,
                status_changed_by INTEGER, status_changed_at TEXT, last_edited_by INTEGER, last_edited_at TEXT,
                created_by INTEGER, handover_history TEXT, created_at TEXT, updated_at TEXT
            )
            SQL);
        $this->db->query(<<<'SQL'
            CREATE TABLE wa_message_queue (
                id INTEGER PRIMARY KEY, to_number TEXT, message TEXT, meta_kind TEXT, meta_meeting_id INTEGER,
                meta_pegawai_id INTEGER, meta_revision TEXT, status TEXT, attempts INTEGER, max_attempts INTEGER,
                scheduled_at TEXT, updated_at TEXT, created_at TEXT
            )
            SQL);
        $this->bookings = new MeetingModel($this->db);
        $this->queue = new WaMessageQueueModel($this->db);
        session()->set([
            'logged_in' => true, 'is_admin' => true, 'pegawai_id' => 1, 'auth_method' => 'local',
            'access_version' => 0, 'password_fingerprint' => hash('sha256', 'hash'),
        ]);
    }

    public static function revokedActions(): iterable
    {
        yield 'demoted before edit' => ['update', ['is_admin' => 0]];
        yield 'suspended before approval' => ['updateStatus', ['admin_suspended' => 1], 'approved'];
        yield 'session revoked before approval' => ['updateStatus', ['access_version' => 1], 'approved'];
        yield 'deactivated before rejection' => ['updateStatus', ['is_active' => 0], 'rejected'];
        yield 'suspended before cancellation' => ['updateStatus', ['admin_suspended' => 1], 'cancelled'];
        yield 'demoted before reopening' => ['updateStatus', ['is_admin' => 0], 'pending'];
        yield 'password reset before deletion' => ['delete', ['password' => 'new-hash']];
        yield 'revoked before manual Zoom' => ['updateManualZoomJoin', ['access_version' => 1]];
    }

    #[DataProvider('revokedActions')]
    public function testStaleAdminCannotChangeAnotherOwnersBookingOrNotices(string $action, array $change, ?string $status = null): void
    {
        $start = new DateTimeImmutable('+4 days noon');
        $id = $this->otherBooking($start, $status === 'approved' ? 'pending' : 'approved');
        $this->db->table('meeting')->where('id', $id)->update([
            'zoom_meeting_id' => '11111111111', 'zoom_join_url' => 'https://zoom.us/j/11111111111', 'start_token' => 'original',
        ]);
        $before = $this->bookings->find($id);
        $this->queue->insert([
            'to_number' => MeetingNotice::groupId(), 'meta_kind' => 'new_meeting', 'meta_meeting_id' => $id,
            'message' => 'Jadwal awal', 'status' => 'pending', 'attempts' => 0,
        ]);
        $notices = $this->queue->findAll();
        $payload = $this->editPayload($before, $start, 'Perubahan ditolak');
        $payload['status'] = $status;
        $payload['zoom_join_url'] = 'https://zoom.us/j/22222222222';

        (new AccountAccess($this->db))->refresh();
        $this->assertTrue(session('is_admin'));
        $this->db->table('pegawai')->where('id', 1)->update($change);
        $this->action($action, $id, $payload);

        $this->assertSame($before, $this->bookings->find($id));
        $this->assertSame($notices, $this->queue->findAll());
        $this->assertNull(session()->getFlashdata('success'));
    }

    public function testSsoApprovalRequiresCurrentModeBindingExpiryAndDirectoryEligibility(): void
    {
        $id = $this->otherBooking(new DateTimeImmutable('+4 days noon'), 'pending');
        $before = $this->bookings->find($id);
        $this->db->query("INSERT INTO menara_pegawai (menara_id, status) VALUES ('m-1', 'AKTIF'), ('M-1', 'AKTIF')");
        $this->db->table('pegawai')->where('id', 1)->update(['menara_id' => 'm-1', 'sso_only' => 1]);
        $this->db->table('sso_settings')->update(['enabled' => 1, 'emergency_pegawai_id' => null]);
        $expiry = time() + 3600;
        $this->assertTrue((new AccountAccess($this->db))->ssoLogin(['sso_menara_id' => 'm-1', 'sso_expires_at' => $expiry]));
        $payload = ['status' => 'approved', 'booking_version' => MeetingModel::formVersion($before)];
        $assertDenied = function () use ($id, $before, $payload): void {
            $this->action('updateStatus', $id, $payload);
            $this->assertSame($before, $this->bookings->find($id));
            $this->assertSame([], $this->queue->findAll());
        };

        $this->db->table('sso_settings')->update(['enabled' => 0]);
        $assertDenied();
        $this->db->table('sso_settings')->update(['enabled' => 1]);
        session()->set('sso_expires_at', 1);
        $assertDenied();
        session()->set('sso_expires_at', $expiry);
        $this->db->table('pegawai')->where('id', 1)->update(['menara_id' => 'M-1']);
        $assertDenied();
        $this->db->table('pegawai')->where('id', 1)->update(['menara_id' => 'm-1']);
        $this->db->table('menara_pegawai')->where('menara_id', 'm-1')->update(['status' => 'PINDAH']);
        $assertDenied();

        $this->db->table('menara_pegawai')->where('menara_id', 'm-1')->update(['status' => 'AKTIF']);
        $this->action('updateStatus', $id, $payload);
        $this->assertSame('approved', $this->bookings->find($id)['status']);
        $this->assertSame(1, $this->bookings->find($id)['status_changed_by']);
        $this->assertSame(2, $this->queue->first()['meta_pegawai_id']);
    }

    public function testRevokedOwnerCannotCreateEditCancelOrDeleteEvenWhenStillEligible(): void
    {
        $this->db->table('pegawai')->where('id', 1)->update(['is_admin' => 0]);
        (new AccountAccess($this->db))->refresh();
        $this->assertFalse(session('is_admin'));
        $start = new DateTimeImmutable('+5 days noon');
        $id = $this->booking($start);
        $before = $this->bookings->find($id);
        $payload = $this->editPayload($before, $start, 'Perubahan pemilik');
        $create = ['form_token' => 'create-token', 'tanggal_mulai' => $start->format('Y-m-d'), 'jam_mulai' => '12:00'] + $payload;
        $this->db->table('pegawai')->where('id', 1)->update(['access_version' => 1]);
        $this->action('create', 0, $create);
        $this->action('update', $id, $payload);
        $this->action('updateStatus', $id, ['status' => 'cancelled'] + $payload);
        $this->action('delete', $id, $payload);
        $this->assertSame([$before], $this->bookings->findAll());
        $this->assertSame([], $this->queue->findAll());

        session()->set('access_version', 1);
        $this->action('create', 0, $create);
        $this->assertSame(1, $this->bookings->where('nama_keg', 'Perubahan pemilik')->first()['created_by']);
        $this->assertSame('new_meeting', $this->queue->first()['meta_kind']);
    }

    public function testOrdinaryOwnerCanEditCancelAndDeleteOnlyTheirOwnBookingAndCannotApprove(): void
    {
        $start = new DateTimeImmutable('+5 days noon');
        $other = $this->otherBooking($start, 'pending');
        $before = $this->bookings->find($other);
        $id = $this->booking($start);
        $this->db->table('pegawai')->where('id', 1)->update(['is_admin' => 0]);
        (new AccountAccess($this->db))->refresh();
        $this->assertFalse(session('is_admin'));
        $payload = $this->editPayload($before, $start, 'Tidak diizinkan');
        $this->action('update', $other, $payload);
        $this->action('updateStatus', $other, ['status' => 'cancelled'] + $payload);
        $this->action('delete', $other, $payload);
        $this->assertSame($before, $this->bookings->find($other));

        $payload = $this->editPayload($this->bookings->find($id), $start, 'Revisi pemilik');
        $this->action('updateStatus', $id, ['status' => 'approved'] + $payload);
        $this->assertSame('pending', $this->bookings->find($id)['status']);
        $this->action('update', $id, $payload);
        $this->assertSame('Revisi pemilik', $this->bookings->find($id)['nama_keg']);
        $this->action('updateStatus', $id, ['status' => 'cancelled', 'booking_version' => MeetingModel::formVersion($this->bookings->find($id))]);
        $this->assertSame('cancelled', $this->bookings->find($id)['status']);
        $this->action('delete', $id, ['booking_version' => MeetingModel::formVersion($this->bookings->find($id))]);
        $this->assertNull($this->bookings->find($id));
        $this->assertSame([], $this->queue->findAll());
    }

    public function testDemotionRequiresFreshOwnerSessionAndPromotionDoesNotElevateAnInFlightRequest(): void
    {
        $start = new DateTimeImmutable('+4 days noon');
        $id = $this->booking($start);
        $before = $this->bookings->find($id);
        $this->db->table('pegawai')->where('id', 1)->update(['is_admin' => 0]);
        $this->action('delete', $id, ['booking_version' => MeetingModel::formVersion($before)]);
        $this->assertSame($before, $this->bookings->find($id));

        (new AccountAccess($this->db))->refresh();
        $this->assertFalse(session('is_admin'));
        $other = $this->otherBooking($start, 'pending');
        $otherBefore = $this->bookings->find($other);
        $this->db->table('pegawai')->where('id', 1)->update(['is_admin' => 1]);
        $payload = $this->editPayload($otherBefore, $start, 'Revisi admin');
        $this->action('update', $other, $payload);
        $this->assertSame($otherBefore, $this->bookings->find($other));
        (new AccountAccess($this->db))->refresh();
        $this->action('update', $other, $payload);
        $this->assertSame('Revisi admin', $this->bookings->find($other)['nama_keg']);
    }

    public function testAuthorizedAdminCanPersistZoomAndQueueApplicantNotice(): void
    {
        (new CreateZoomOperations(new Forge($this->db)))->up();
        $id = $this->otherBooking(new DateTimeImmutable('+4 days noon'), 'approved');
        $zoom = $this->createMock(ZoomLibrary::class);
        $zoom->method('isEnabled')->willReturn(true);
        $zoom->expects($this->once())->method('createMeetingOutcome')->willReturn(['status' => 'created', 'meeting' => [
            'id' => '12345678901', 'join_url' => 'https://zoom.us/j/12345678901', 'start_url' => 'https://zoom.us/s/12345678901',
        ]]);
        $this->action('sendZoom', $id, ['booking_version' => MeetingModel::formVersion($this->bookings->find($id))], $zoom);
        $this->assertSame('12345678901', $this->bookings->find($id)['zoom_meeting_id']);
        $this->assertNotEmpty($this->bookings->find($id)['start_token']);
        $this->assertSame(['zoom_created'], array_column($this->queue->findAll(), 'meta_kind'));
        $this->assertSame(0, $this->db->table('zoom_operations')->countAllResults());
    }

    public function testOnlyCurrentBookingCanReplaceManualZoomWithoutMeetingId(): void
    {
        (new CreateZoomOperations(new Forge($this->db)))->up();
        $id = $this->booking(new DateTimeImmutable('+4 days noon'), 1, 'approved');
        $original = ['booking_version' => MeetingModel::formVersion($this->bookings->find($id))];
        $url = 'https://zoom.us/my/nama-ruangan';
        $this->action('updateManualZoomJoin', $id, $original + ['zoom_join_url' => $url]);
        $manual = $this->bookings->find($id);
        $this->assertSame($url, $manual['zoom_join_url']);
        $this->assertNull($manual['zoom_meeting_id']);

        $zoom = $this->createMock(ZoomLibrary::class);
        $zoom->method('isEnabled')->willReturn(true);
        $zoom->expects($this->once())->method('createMeetingOutcome')->willReturn(['status' => 'created', 'meeting' => [
            'id' => '12345678901', 'join_url' => 'https://zoom.us/j/12345678901', 'start_url' => 'https://zoom.us/s/12345678901',
        ]]);
        $this->action('sendZoom', $id, $original, $zoom);
        $this->assertSame($manual, $this->bookings->find($id));
        $this->action('sendZoom', $id, ['booking_version' => MeetingModel::formVersion($manual)], $zoom);
        $managed = $this->bookings->find($id);
        $this->assertSame('12345678901', $managed['zoom_meeting_id']);
        $this->assertSame('https://zoom.us/j/12345678901', $managed['zoom_join_url']);
        $this->assertNotSame($manual['start_token'], $managed['start_token']);
    }

    public function testZoomRejectsStaleAdminBeforeProviderAndRetainsOrphanIfRevokedDuringCreation(): void
    {
        (new CreateZoomOperations(new Forge($this->db)))->up();
        $id = $this->otherBooking(new DateTimeImmutable('+4 days noon'), 'approved');
        $before = $this->bookings->find($id);
        $payload = ['booking_version' => MeetingModel::formVersion($before)];
        $zoom = $this->createMock(ZoomLibrary::class);
        $zoom->method('isEnabled')->willReturn(true);
        $zoom->expects($this->once())->method('createMeetingOutcome')->willReturnCallback(function (): array {
            $this->assertSame(0, $this->db->transDepth);
            $this->db->table('pegawai')->where('id', 1)->update(['access_version' => 1]);
            return ['status' => 'created', 'meeting' => [
                'id' => '12345678901', 'join_url' => 'https://zoom.us/j/12345678901', 'start_url' => 'https://zoom.us/s/12345678901',
            ]];
        });
        $this->db->table('pegawai')->where('id', 1)->update(['admin_suspended' => 1]);
        $this->action('sendZoom', $id, $payload, $zoom);
        $this->assertSame(0, $this->db->table('zoom_operations')->countAllResults());
        $this->assertSame($before, $this->bookings->find($id));
        $this->db->table('pegawai')->where('id', 1)->update(['admin_suspended' => 0]);
        $this->action('sendZoom', $id, $payload, $zoom);
        $this->assertSame($before, $this->bookings->find($id));
        $this->assertSame([], $this->queue->findAll());
        $this->assertSame([['action' => 'create', 'meeting_id' => $id, 'zoom_id' => '12345678901']],
            $this->db->table('zoom_operations')->select('action, meeting_id, zoom_id')->get()->getResultArray());
    }

    public function testFailedEditRetriesOnlyTheSubmittedBookingAndKeepsClearedFacilities(): void
    {
        $start = new DateTimeImmutable('+5 days noon');
        $id = $this->booking($start);
        $other = $this->booking($start);
        $this->db->table('meeting')->where('id', $id)->update(['fasilitas' => '["Snack","Lainnya: Layar"]']);
        $before = $this->bookings->find($id);
        $token = $this->formToken($this->page('edit', $id));
        $this->page('edit', $other);
        session()->set('_ci_previous_url', site_url('meeting/edit/' . $other));
        $post = [
            'form_token' => $token, 'jumlah_peserta' => '0', 'durasi' => '120',
            'pegawai_id' => '999', 'csrf_test_name' => 'not-a-draft',
        ] + $this->editPayload($before, $start->modify('+1 hour'), 'DrafPertama');

        $this->assertSame(site_url('meeting/edit/' . $id), $this->submit('update', $id, $post));
        $this->assertNull(session()->getFlashdata('_ci_old_input'));
        $this->assertStringNotContainsString('not-a-draft', serialize(session()->getTempdata()));
        foreach ([$this->page('edit', $other), $this->page('upcoming')] as $unrelated) {
            $this->assertStringNotContainsString('DrafPertama', $unrelated);
            $this->assertStringNotContainsString('Jumlah peserta harus lebih dari 0', $unrelated);
            $this->assertStringNotContainsString('"retryCreate":true', $unrelated);
        }
        $retry = $this->page('edit', $id);
        $this->assertStringContainsString('DrafPertama', $retry);
        $this->assertStringContainsString('Jumlah peserta harus', $retry);
        $this->assertStringContainsString('value="120" selected', $retry);
        $this->assertStringNotContainsString('value="Snack" checked', $retry);
        $this->assertStringNotContainsString('Layar', $retry);
        $this->assertNotSame($token, $this->formToken($retry));
        $this->assertStringNotContainsString('DrafPertama', $this->page('edit', $id));
        $this->submit('update', $id, ['jumlah_peserta' => '6'] + $post);
        $this->assertSame($before, $this->bookings->find($id));
        $this->assertStringNotContainsString('DrafPertama', $this->page('edit', $id));
    }

    public function testFailedEditCannotCarryAStaleDraftOverAConcurrentChange(): void
    {
        $start = new DateTimeImmutable('+5 days noon');
        $id = $this->booking($start);
        $post = ['ruangan_id' => ''] + $this->editPayload($this->bookings->find($id), $start, 'DrafLama');
        session()->set('_ci_previous_url', site_url('upcoming'));
        $this->assertSame(site_url('meeting/edit/' . $id), $this->action('update', $id, $post));
        $this->db->table('meeting')->where('id', $id)->update(['nama_keg' => 'RevisiBaru']);
        $html = $this->page('edit', $id);
        $this->assertStringContainsString('RevisiBaru', $html);
        $this->assertStringContainsString('Meeting sudah berubah', $html);
        $this->assertStringNotContainsString('DrafLama', $html);
        $this->assertStringNotContainsString('Pilih ruangan yang aktif.', $html);
    }

    public static function createPages(): iterable
    {
        yield 'calendar' => ['calendar', 'meeting/calendar', ['date' => '2030-01-15', 'view' => 'timeGridDay', 'room' => '1']];
        yield 'upcoming' => ['upcoming', 'upcoming', ['room' => '1', 'page_upcoming' => '2']];
    }

    #[DataProvider('createPages')]
    public function testFailedCreateReturnsOnlyToItsOwnFilteredPage(string $method, string $path, array $query): void
    {
        $start = new DateTimeImmutable('+5 days noon');
        $id = $this->booking($start);
        $token = $this->formToken($this->page($method, query: $query + ['next' => '//invalid.example'], path: $path));
        $this->page('edit', $id);
        session()->set('_ci_previous_url', site_url('meeting/edit/' . $id));
        $post = [
            'form_token' => $token, 'nama_keg' => 'DrafBaru', 'ruangan_id' => '2', 'jumlah_peserta' => '7',
            'tanggal_mulai' => $start->format('Y-m-d'), 'jam_mulai' => '09:15', 'durasi' => '180',
            'fasilitas' => ['Snack', 'Lainnya'], 'fasilitas_lainnya' => 'Proyektor', 'return_to' => '//invalid.example',
        ];
        $target = $this->submit('create', 0, $post);
        $this->assertSame(site_url($path), explode('?', $target)[0]);
        parse_str((string) parse_url($target, PHP_URL_QUERY), $filters);
        $this->assertEquals($query, $filters);
        $this->assertStringNotContainsString('DrafBaru', $this->page('edit', $id));
        $this->assertStringNotContainsString('DrafBaru', $this->page($method, path: $path));
        $retry = $this->page($method, query: $filters, path: $path);
        $this->assertStringContainsString('"retryCreate":true', $retry);
        $this->assertStringContainsString('DrafBaru', $retry);
        $this->assertStringContainsString('value="09:15" selected', $retry);
        $this->assertStringContainsString('value="Snack" checked', $retry);
        $this->assertStringContainsString('Proyektor', $retry);
        $this->assertNotSame($token, $this->formToken($retry));
        $this->assertStringNotContainsString('DrafBaru', $this->page($method, query: $filters, path: $path));
    }

    public function testUnrelatedValidationAndOtherUsersCannotRestoreBookingInput(): void
    {
        $id = $this->booking(new DateTimeImmutable('+5 days noon'));
        session()->setFlashdata('_ci_old_input', ['post' => ['form_token' => 'x', 'nama_keg' => 'FormLain']]);
        session()->setFlashdata('error', 'Periksa data');
        session()->setFlashdata('errors', ['nama_keg' => 'ValidasiLain']);
        foreach ([$this->page('calendar'), $this->page('edit', $id)] as $html) {
            $this->assertStringNotContainsString('FormLain', $html);
            $this->assertStringNotContainsString('ValidasiLain', $html);
            $this->assertStringNotContainsString('"retryCreate":true', $html);
        }
        $post = ['form_token' => $this->formToken($this->page('upcoming')), 'nama_keg' => 'MilikPertama'];
        $this->submit('create', 0, $post);
        $token = $this->formToken($this->page('calendar'));
        session()->set('pegawai_id', 2);
        $this->assertStringNotContainsString('MilikPertama', $this->page('upcoming'));
        $this->submit('create', 0, ['form_token' => $token] + $post);
        $this->assertStringNotContainsString('MilikPertama', $this->page('calendar'));
    }

    public function testApprovalFollowsTheFilteredListAndOnlyItsOwnRedirectCanShowZoom(): void
    {
        $start = new DateTimeImmutable('+4 days noon');
        $other = $this->booking($start->modify('+2 hours'));
        $id = $this->booking($start);
        $this->bookings->update($id, ['nama_keg' => 'Evaluasi A&B + #1']);
        $query = [
            'start_date' => $start->format('Y-m-d'), 'end_date' => $start->format('Y-m-d'),
            'status' => 'pending', 'range' => 'pending', 'q' => 'A&B + #1', 'page' => '1',
        ];
        $page = $this->page('all', query: $query + ['next' => '//invalid.example']);
        $post = $this->dialogPost($page, $id) + ['status' => 'approved', 'return_to' => 'https://invalid.example/'];
        $this->page('edit', $other);
        session()->set('_ci_previous_url', site_url('meeting/edit/' . $other));
        $target = $this->submit('updateStatus', $id, $post);
        $redirect = $this->redirectQuery($target, 'meeting/all', $query);
        $this->assertStringNotContainsString($post['action_token'], $target);
        $this->assertStringNotContainsString($post['booking_version'], $target);
        $this->assertSame('approved', $this->bookings->find($id)['status']);
        $this->assertStringNotContainsString('Meeting disetujui.', $this->page('edit', $other));
        foreach ([
            $this->page('upcoming', query: $redirect),
            $this->page('all', query: $query),
            $this->page('all', query: ['status' => 'approved'] + $redirect),
        ] as $unrelated) {
            $this->assertNull($this->meetingData($unrelated)['approvedMeeting']);
            $this->assertStringNotContainsString('Meeting disetujui.', $unrelated);
        }
        session()->set('pegawai_id', 2);
        $this->assertNull($this->meetingData($this->page('all', query: $redirect))['approvedMeeting']);
        session()->set('pegawai_id', 1);
        session()->setFlashdata('error', 'Pesan tab lain');
        $result = $this->page('all', query: $redirect);
        $this->assertStringNotContainsString('Pesan tab lain', $result);
        $data = $this->meetingData($result);
        $this->assertSame([], $data['events']);
        $this->assertSame($id, (int) $data['approvedMeeting']['id']);
        $this->assertSame('Hybrid', $data['approvedMeeting']['extendedProps']['tipe']);
        $this->assertSame(MeetingModel::formVersion($this->bookings->find($id)), $data['approvedMeeting']['extendedProps']['bookingVersion']);
        $this->assertNull($this->meetingData($this->page('all', query: $redirect))['approvedMeeting']);

        $manual = $this->dialogPost($result, $id) + ['zoom_join_url' => 'https://zoom.us/my/agenda'];
        $this->page('edit', $other);
        $return = $this->redirectQuery($this->submit('updateManualZoomJoin', $id, $manual), 'meeting/all', $query);
        $this->assertSame($manual['zoom_join_url'], $this->bookings->find($id)['zoom_join_url']);
        $this->assertStringContainsString('Tautan tersimpan', $this->page('all', query: $return));
    }

    public function testLastFilteredPageStillOffersZoomWhenApprovalRemovesItsOnlyRow(): void
    {
        $start = new DateTimeImmutable('+5 days noon');
        for ($row = 0; $row <= config('Pager')->perPage; $row++) {
            $id = $this->booking($start);
        }
        $query = [
            'start_date' => $start->format('Y-m-d'), 'end_date' => $start->format('Y-m-d'),
            'status' => 'pending', 'page' => '2', 'handover' => '1', 'page_handover' => '1',
        ];
        $post = $this->dialogPost($this->page('all', query: $query), $id) + ['status' => 'approved'];
        $redirect = $this->redirectQuery($this->submit('updateStatus', $id, $post), 'meeting/all', $query);
        $data = $this->meetingData($this->page('all', query: $redirect));
        $this->assertSame($id, (int) $data['approvedMeeting']['id']);
        $this->assertNotEmpty($data['events']);
        $this->assertNotContains($id, array_column($data['events'], 'id'));
    }

    public function testCalendarRejectsStaleStatusAndReturnsToTheSelectedDayWithoutLosingCreateDraft(): void
    {
        $start = new DateTimeImmutable('monday next week noon');
        $id = $this->booking($start->modify('+1 day'));
        $query = ['date' => $start->format('Y-m-d'), 'view' => 'timeGridWeek', 'room' => '1'];
        $page = $this->page('calendar', query: $query, path: '/');
        $selected = ['date' => $start->modify('+1 day')->format('Y-m-d')] + $query;
        $post = $this->dialogPost($page, $id) + ['status' => 'rejected', 'calendar_day' => $selected['date']];
        $token = $this->formToken($this->page('calendar', query: $selected, path: '/'));
        $this->submit('create', 0, ['form_token' => $token, 'nama_keg' => 'DrafKalender']);
        $this->bookings->update($id, ['nama_keg' => 'Versi baru']);
        session()->set('_ci_previous_url', site_url('meeting/all'));
        $redirect = $this->redirectQuery($this->submit('updateStatus', $id, $post), '/', $selected);
        $this->assertSame('pending', $this->bookings->find($id)['status']);
        $result = $this->page('calendar', query: $redirect, path: '/');
        $this->assertStringContainsString('Meeting sudah berubah.', $result);
        $this->assertStringNotContainsString('DrafKalender', $result);
        $this->assertStringContainsString('DrafKalender', $this->page('calendar', query: $selected, path: '/'));

        $post = $this->dialogPost($result, $id) + ['status' => 'rejected', 'calendar_day' => '2100-01-01'];
        $redirect = $this->redirectQuery($this->submit('updateStatus', $id, $post), '/', $selected);
        $this->assertStringContainsString('Meeting ditolak', $this->page('calendar', query: $redirect, path: '/'));
    }

    public function testOwnerStatusAndDeleteReturnToTheirScheduleWithoutAdminAccess(): void
    {
        $id = $this->booking(new DateTimeImmutable('+4 days noon'));
        $this->db->table('pegawai')->where('id', 1)->update(['is_admin' => 0]);
        (new AccountAccess($this->db))->refresh();
        $query = ['room' => '1', 'page_today' => '1', 'page_upcoming' => '1'];
        $page = $this->page('upcoming', query: $query);
        session()->set('_ci_previous_url', site_url('meeting/all'));
        foreach (['approved' => 'Anda tidak memiliki akses', 'cancelled' => 'Meeting dibatalkan.', 'delete' => 'Meeting dihapus'] as $status => $message) {
            $post = $this->dialogPost($page, $id);
            $target = $status === 'delete' ? $this->submit('delete', $id, $post)
                : $this->submit('updateStatus', $id, $post + ['status' => $status]);
            $redirect = $this->redirectQuery($target, 'meeting/upcoming', $query);
            $this->assertStringNotContainsString($message, $this->page('calendar'));
            $page = $this->page('upcoming', query: $redirect);
            $this->assertStringContainsString($message, $page);
            $this->assertNull($this->meetingData($page)['approvedMeeting']);
        }
        $this->assertNull($this->bookings->find($id));
    }

    public function testInvalidOriginFallsBackWithoutTrustingPreviousUrlOrChangingWriteRules(): void
    {
        $start = new DateTimeImmutable('+4 days noon');
        $id = $this->booking($start);
        $query = ['date' => $start->format('Y-m-d'), 'view' => 'timeGridDay'];
        $page = $this->page('calendar', query: $query);
        session()->set('_ci_previous_url', 'https://invalid.example');
        foreach (['pending' => null, 'unknown' => 'Status tidak valid'] as $status => $message) {
            $post = $this->dialogPost($page, $id) + ['status' => $status];
            $redirect = $this->redirectQuery($this->submit('updateStatus', $id, $post), 'meeting/calendar', $query);
            $page = $this->page('calendar', query: $redirect);
            if ($message === null) {
                $this->assertStringNotContainsString('id="meetingResult"', $page);
            } else {
                $this->assertStringContainsString($message, $page);
            }
        }
        $post = $this->dialogPost($page, $id) + ['status' => 'approved', 'return_to' => '//invalid.example'];
        $target = $this->submit('updateStatus', $id, ['action_token' => ['invalid']] + $post);
        $redirect = $this->redirectQuery($target, 'upcoming', []);
        $page = $this->page('upcoming', query: $redirect, path: 'upcoming');
        $this->assertSame($id, (int) $this->meetingData($page)['approvedMeeting']['id']);
        $zoom = $this->createMock(ZoomLibrary::class);
        $zoom->method('isEnabled')->willReturn(false);
        $zoom->expects($this->never())->method('createMeetingOutcome');
        $target = $this->submit('sendZoom', $id, $this->dialogPost($page, $id), $zoom);
        $redirect = $this->redirectQuery($target, 'upcoming', []);
        $this->assertStringContainsString('Integrasi Zoom belum dikonfigurasi', $this->page('upcoming', query: $redirect, path: 'upcoming'));
    }

    public static function malformedFacilities(): iterable
    {
        yield 'nested' => [['fasilitas' => ['Snack', ['Rusak']]]];
        yield 'associative' => [['fasilitas' => ['key' => 'Rusak']]];
        yield 'scalar' => [['fasilitas' => 'Rusak']];
        yield 'other' => [['fasilitas' => ['Lainnya'], 'fasilitas_lainnya' => ['Rusak']]];
    }

    #[DataProvider('malformedFacilities')]
    public function testMalformedFacilitiesCannotWriteBookingsOrQueueMessages(array $facilities): void
    {
        $start = new DateTimeImmutable('+5 days noon');
        $id = $this->booking($start);
        $before = $this->bookings->find($id);
        $post = $facilities + $this->editPayload($before, $start, 'DrafFasilitas');
        $this->action('create', 0, ['form_token' => 'create-token', 'tanggal_mulai' => $start->format('Y-m-d'), 'jam_mulai' => '12:00'] + $post);
        $this->action('update', $id, $post);
        $this->assertSame([$before], $this->bookings->findAll());
        $this->assertSame([], $this->queue->findAll());
        foreach ([$this->page('calendar'), $this->page('edit', $id)] as $html) {
            $this->assertStringContainsString('DrafFasilitas', $html);
            $this->assertStringContainsString('Fasilitas tidak valid', $html);
            $this->assertStringNotContainsString('Rusak', $html);
        }
    }

    public function testMixedLegacyFacilitiesRenderSafelyAndCustomFacilityIsStoredOnlyOnce(): void
    {
        $start = new DateTimeImmutable('+5 days noon');
        $id = $this->booking($start);
        $this->db->table('meeting')->where('id', $id)->update(['fasilitas' => '["Snack",["Rusak"],5,null,"Lainnya: Layar"]']);
        $upcoming = $this->page('upcoming');
        $this->assertStringContainsString('"fasilitas":"Snack, Lainnya: Layar"', $upcoming);
        $this->assertStringNotContainsString('Rusak', $upcoming);
        $edit = $this->page('edit', $id);
        $this->assertStringContainsString('value="Snack" checked', $edit);
        $this->assertStringContainsString('value="Layar"', $edit);
        $this->assertStringNotContainsString('Rusak', $edit);
        $this->action('update', $id, [
            'fasilitas' => ['Snack', 'Lainnya'], 'fasilitas_lainnya' => ' Lainnya: Lainnya: Proyektor ',
        ] + $this->editPayload($this->bookings->find($id), $start, 'Agenda baru'));
        $this->assertSame(['Snack', 'Lainnya: Proyektor'], json_decode($this->bookings->find($id)['fasilitas'], true));
    }

    public function testEditMovesThePendingHMinusTwoNoticeAndRejectsAStaleSecondEdit(): void
    {
        $start = new DateTimeImmutable('+7 days noon');
        $id = $this->booking($start);
        $before = $this->bookings->find($id);
        $notice = $this->queue->insert([
            'to_number' => MeetingNotice::groupId(), 'meta_kind' => 'new_meeting', 'meta_meeting_id' => $id,
            'message' => 'Jadwal sebelum diedit', 'status' => 'pending', 'attempts' => 0,
            'scheduled_at' => MeetingNotice::scheduledAt($before['waktu_mulai']),
        ]);
        $moved = $start->modify('-2 days');
        $payload = $this->editPayload($before, $moved, 'Jadwal dipindahkan');
        $this->action('update', $id, $payload);
        $this->assertSame('Jadwal dipindahkan', $this->bookings->find($id)['nama_keg']);
        $this->assertSame(1, $this->queue->countAllResults());
        $this->assertSame(MeetingNotice::scheduledAt($moved->format('Y-m-d H:i:s')), $this->queue->find($notice)['scheduled_at']);
        $this->assertStringContainsString('Jadwal dipindahkan', $this->queue->find($notice)['message']);

        $this->action('update', $id, array_replace($payload, ['nama_keg' => 'Perubahan dari formulir lama']));
        $this->assertSame('Jadwal dipindahkan', $this->bookings->find($id)['nama_keg']);
        $this->assertSame('Meeting sudah berubah atau form telah dikirim. Periksa data terbaru.', session()->getFlashdata('error'));
    }

    public function testApprovalRefreshesPendingHMinusTwoAndNotifiesOnlyTheApplicant(): void
    {
        $this->db->table('pegawai')->where('id', 1)->update(['no_hp' => '62800000123']);
        $id = $this->booking(new DateTimeImmutable('+4 days noon'));
        $meeting = $this->bookings->find($id);
        $scheduledAt = MeetingNotice::scheduledAt($meeting['waktu_mulai']);
        $group = $this->queue->insert([
            'to_number' => MeetingNotice::groupId(), 'meta_kind' => 'new_meeting', 'meta_meeting_id' => $id,
            'message' => 'Menunggu persetujuan', 'status' => 'pending', 'attempts' => 0, 'scheduled_at' => $scheduledAt,
        ]);

        $this->action('updateStatus', $id, ['status' => 'approved', 'booking_version' => MeetingModel::formVersion($meeting)]);

        $this->assertSame('approved', $this->bookings->find($id)['status']);
        $this->assertCount(2, $this->queue->findAll());
        $initial = $this->queue->find($group);
        $this->assertSame($scheduledAt, $initial['scheduled_at']);
        $this->assertStringContainsString('*Status*: Disetujui', $initial['message']);
        $approval = $this->queue->where('meta_kind', 'meeting_approved')->first();
        $this->assertSame('62800000123', $approval['to_number']);
        $this->assertStringContainsString('Meeting Anda disetujui', $approval['message']);
        $this->assertStringNotContainsString('Link Join', $approval['message']);
    }

    public function testApprovalOfAnAnnouncedMeetingDoesNotReplaceThePendingScheduleNotice(): void
    {
        $this->db->table('pegawai')->where('id', 1)->update(['no_hp' => '62800000123']);
        $start = new DateTimeImmutable('+4 days noon');
        $id = $this->booking($start);
        $join = 'https://us02web.zoom.us/j/11111111111';
        $this->bookings->update($id, ['zoom_join_url' => $join]);
        $this->queue->insert([
            'to_number' => MeetingNotice::groupId(), 'meta_kind' => 'new_meeting', 'meta_meeting_id' => $id,
            'message' => 'Sudah diumumkan', 'status' => 'sent',
        ]);
        $this->action('update', $id, $this->editPayload($this->bookings->find($id), $start->modify('+1 day'), 'Agenda pengujian'));
        $schedule = $this->queue->where('meta_kind', 'edit_meeting')->first();
        $this->assertStringContainsString('*Waktu*:', $schedule['message']);
        $this->assertStringNotContainsString('*Status*:', $schedule['message']);

        $meeting = $this->bookings->find($id);
        $this->action('updateStatus', $id, ['status' => 'approved', 'booking_version' => MeetingModel::formVersion($meeting)]);

        $edit = $this->queue->where('meta_kind', 'edit_meeting')->findAll();
        $this->assertSame([$schedule['id']], array_column($edit, 'id'));
        $this->assertSame('pending', $edit[0]['status']);
        $approval = $this->queue->where('meta_kind', 'meeting_approved')->first();
        $this->assertSame('62800000123', $approval['to_number']);
        $this->assertStringContainsString($join, $approval['message']);
    }

    public function testReturningToPendingKeepsTheGroupUpdateAndCancelsAnUnsentPrivateApproval(): void
    {
        $this->db->table('pegawai')->where('id', 1)->update(['no_hp' => '62800000123']);
        $id = $this->booking(new DateTimeImmutable('+4 days noon'));
        $this->queue->insert([
            'to_number' => MeetingNotice::groupId(), 'meta_kind' => 'new_meeting', 'meta_meeting_id' => $id,
            'message' => 'Sudah diumumkan', 'status' => 'sent',
        ]);
        foreach (['approved', 'pending'] as $status) {
            $this->action('updateStatus', $id, [
                'status' => $status, 'booking_version' => MeetingModel::formVersion($this->bookings->find($id)),
            ]);
        }

        $approval = $this->queue->where('meta_kind', 'meeting_approved')->first();
        $this->assertSame('cancelled', $approval['status']);
        $pending = $this->queue->where('status', 'pending')->findAll();
        $this->assertSame(['edit_meeting'], array_column($pending, 'meta_kind'));
        $this->assertStringContainsString('approved → pending', $pending[0]['message']);
    }

    public function testManualZoomDoesNotClaimItSentWhatsAppAndOnlyQueuesWithARecipient(): void
    {
        $id = $this->booking(new DateTimeImmutable('+4 days noon'), 1, 'approved');
        $join = 'https://us02web.zoom.us/j/11111111111';
        $target = $this->action('updateManualZoomJoin', $id, [
            'booking_version' => MeetingModel::formVersion($this->bookings->find($id)),
            'zoom_join_url' => $join,
        ]);
        $this->assertSame($join, $this->bookings->find($id)['zoom_join_url']);
        $this->assertSame(0, $this->queue->countAllResults());
        $redirect = $this->redirectQuery($target, 'upcoming', []);
        $this->assertStringContainsString('Tidak ada notifikasi WhatsApp', $this->page('upcoming', query: $redirect, path: 'upcoming'));

        $this->db->table('pegawai')->where('id', 1)->update(['no_hp' => '62800000123']);
        $target = $this->action('updateManualZoomJoin', $id, [
            'booking_version' => MeetingModel::formVersion($this->bookings->find($id)),
            'zoom_join_url' => 'https://us02web.zoom.us/j/22222222222',
        ]);
        $queued = $this->queue->first();
        $this->assertSame('pending', $queued['status']);
        $this->assertSame('62800000123', $queued['to_number']);
        $this->assertSame(1, (int) $queued['meta_pegawai_id']);
        $redirect = $this->redirectQuery($target, 'upcoming', []);
        $this->assertStringContainsString('Notifikasi WhatsApp masuk antrean', $this->page('upcoming', query: $redirect, path: 'upcoming'));
    }

    public function testManualZoomLinkChangeNotifiesAnAlreadyAnnouncedGroupWithoutSharingTheLink(): void
    {
        $id = $this->booking(new DateTimeImmutable('+4 days noon'), 1, 'approved');
        $this->queue->insert([
            'to_number' => MeetingNotice::groupId(), 'meta_kind' => 'new_meeting', 'meta_meeting_id' => $id,
            'message' => 'Sudah diumumkan', 'status' => 'sent',
        ]);
        $prior = null;
        foreach (['https://us02web.zoom.us/j/11111111111', 'https://us02web.zoom.us/j/22222222222'] as $link) {
            $payload = ['booking_version' => MeetingModel::formVersion($this->bookings->find($id)), 'zoom_join_url' => $link];
            $this->action('updateManualZoomJoin', $id, $payload);
            $pending = $this->queue->where('status', 'pending')->findAll();
            $this->assertSame(['meeting_zoom_link'], array_column($pending, 'meta_kind'));
            $this->assertSame(MeetingNotice::groupId(), $pending[0]['to_number']);
            $this->assertStringContainsString('Cek detail meeting di MeetingKu', $pending[0]['message']);
            $this->assertStringNotContainsString($link, $pending[0]['message']);
            if ($prior !== null) {
                $this->assertSame('cancelled', $this->queue->find($prior)['status']);
            }
            $prior = $pending[0]['id'];
        }
    }

    public function testCancellingKeepsHistoryAndDoesNotLeaveAnOlderEditPending(): void
    {
        $id = $this->booking(new DateTimeImmutable('+4 days noon'));
        $new = $this->queue->insert([
            'to_number' => MeetingNotice::groupId(), 'meta_kind' => 'new_meeting', 'meta_meeting_id' => $id,
            'message' => 'Sudah dikirim', 'status' => 'sent', 'attempts' => 1,
        ]);
        $oldEdit = $this->queue->insert([
            'to_number' => MeetingNotice::groupId(), 'meta_kind' => 'edit_meeting', 'meta_meeting_id' => $id,
            'message' => 'Perubahan lama', 'status' => 'pending', 'attempts' => 1,
        ]);
        $this->action('updateStatus', $id, ['status' => 'cancelled', 'booking_version' => MeetingModel::formVersion($this->bookings->find($id))]);
        $this->assertSame('cancelled', $this->bookings->find($id)['status']);
        $this->assertSame('sent', $this->queue->find($new)['status']);
        $this->assertSame('cancelled', $this->queue->find($oldEdit)['status']);
        $pending = $this->queue->where('status', 'pending')->findAll();
        $this->assertSame(['meeting_cancelled'], array_column($pending, 'meta_kind'));
        $this->assertStringContainsString('Agenda pengujian', $pending[0]['message']);
    }

    public function testCannotApproveInactiveOrOverlappingPhysicalBooking(): void
    {
        $start = new DateTimeImmutable('+4 days noon');
        $inactive = $this->booking($start, 2);
        $this->booking($start, 1, 'approved');
        $overlap = $this->booking($start);
        foreach ([$inactive, $overlap] as $id) {
            $this->action('updateStatus', $id, ['status' => 'approved', 'booking_version' => MeetingModel::formVersion($this->bookings->find($id))]);
            $this->assertSame('pending', $this->bookings->find($id)['status']);
        }
        $adjacent = $this->booking($start->modify('+1 hour'));
        $this->action('updateStatus', $adjacent, ['status' => 'approved', 'booking_version' => MeetingModel::formVersion($this->bookings->find($adjacent))]);
        $this->assertSame('approved', $this->bookings->find($adjacent)['status']);
    }

    public function testAgendaIncludesOvernightMeetingsWithoutIncludingExactBoundary(): void
    {
        $this->booking(new DateTimeImmutable('2025-12-09 23:30:00'), 1, 'approved');
        $this->booking(new DateTimeImmutable('2025-12-09 23:00:00'), 1, 'approved');
        $this->booking(new DateTimeImmutable('2025-12-10 23:30:00'), 1, 'cancelled');
        $onNextDay = $this->bookings->getDailyAgenda('2025-12-10');
        $this->assertSame(['2025-12-09 23:30:00'], array_column($onNextDay, 'waktu_mulai'));
        $this->assertCount(2, $this->bookings->getDailyAgenda('2025-12-09'));
    }

    public function testHandoverListRequiresAnExactActiveDirectoryStatus(): void
    {
        $start = new DateTimeImmutable('+4 days noon');
        $id = $this->booking($start);
        $this->db->table('pegawai')->where('id', 1)->update(['menara_id' => 'm-1']);
        $this->db->table('menara_pegawai')->insert(['menara_id' => 'm-1']);
        $access = new AccountAccess($this->db);
        $settings = $access->settings();
        foreach (['AKTIF', 'CUTI', 'aktif', 'AKTIF ', 'cuti', 'CUTI ', null] as $status) {
            $this->db->table('menara_pegawai')->where('menara_id', 'm-1')->update(['status' => $status]);
            $candidates = $this->bookings->handoverCandidates(date('Y-m-d H:i:s'), $settings)->get()->getResultArray();
            $this->assertSame(AccountAccess::canUseApp($access->employee(1), $settings) ? [] : [$id],
                array_column($candidates, 'id'), var_export($status, true));
        }
    }

    public function testHandoverListsOnlyManagedOwnersWhoseUnitIsMissingOrSuspended(): void
    {
        $id = $this->otherBooking(new DateTimeImmutable('+4 days noon'), 'approved');
        $this->db->table('menara_pegawai')->insert(['menara_id' => 'owner', 'status' => 'CUTI']);
        $this->db->table('sso_settings')->update(['enabled' => 1]);
        $access = new AccountAccess($this->db);
        $settings = $access->settings();
        foreach (['unit_link', 'unit_create', null] as $origin) {
            $this->db->table('pegawai')->where('id', 2)->update([
                'menara_id' => 'owner', 'menara_origin' => $origin, 'sso_only' => (int) ($origin === 'unit_create'),
            ]);
            foreach ([['6500', 0], ['6500 ', 0], ['06500', 0], ['6501', 0], [null, 0], ['6500', 1]] as [$unit, $suspended]) {
                $this->db->table('menara_pegawai')->where('menara_id', 'owner')->update(['unit_code' => $unit]);
                $this->db->table('pegawai')->where('id', 2)->update(['unit_suspended' => $suspended]);
                $allowed = $origin === null || ($unit === '6500' && !$suspended);
                $this->assertSame($allowed, AccountAccess::canUseApp($access->employee(2), $settings));
                $candidates = $this->bookings->handoverCandidates(date('Y-m-d H:i:s'), $settings)->get()->getResultArray();
                $this->assertSame($allowed ? [] : [$id], array_column($candidates, 'id'), var_export([$origin, $unit, $suspended], true));
            }
        }
    }

    public function testHandoverFailuresStayOnTheSubmittedMeetingEvenAfterItsOwnerRegainsAccess(): void
    {
        $start = new DateTimeImmutable('+4 days noon');
        $id = $this->otherBooking($start, 'pending');
        $other = $this->booking($start);
        $this->db->table('pegawai')->where('id', 2)->update(['is_active' => 0]);
        $page = $this->page('edit', $id);
        $this->page('edit', $other);
        session()->set('_ci_previous_url', site_url('meeting/edit/' . $other));
        $this->submit('update', $id, ['form_token' => $this->formToken($page), 'ruangan_id' => '']
            + $this->editPayload($this->bookings->find($id), $start, 'DrafEdit'));
        $post = ['pegawai_id' => 2, 'booking_version' => MeetingModel::formVersion($this->bookings->find($id))];
        $this->db->table('pegawai')->where('id', 2)->update(['is_active' => 1]);
        $target = $this->submit('transfer', $id, $post);
        $this->assertSame('handover', parse_url($target, PHP_URL_FRAGMENT));
        $redirect = $this->redirectQuery($target, 'meeting/edit/' . $id, []);
        $this->assertStringNotContainsString('Meeting gagal dialihkan.', $this->page('edit', $other, $redirect));
        $result = $this->page('edit', $id, $redirect);
        $this->assertStringContainsString('Meeting gagal dialihkan.', $result);
        $this->assertStringNotContainsString('DrafEdit', $result);
        $this->assertStringNotContainsString('id="handoverForm"', $result);
        $this->assertStringContainsString('DrafEdit', $this->page('edit', $id));
        $target = $this->submit('transfer', (string) PHP_INT_MAX . '0', $post);
        $redirect = $this->redirectQuery($target, 'meeting/all', ['handover' => '1']);
        $this->assertStringContainsString('Meeting tidak ditemukan', $this->page('all', query: $redirect));
    }

    public function testHandoverRejectsStaleOrActiveOwnersAndPreservesCreatorAndGroupNotice(): void
    {
        $this->db->query("INSERT INTO pegawai (id,nama,username,is_active,no_hp) VALUES "
            . "(2,'Pemilik','pemilik',1,'62800000222'),(3,'Penerima','penerima',1,'62800000333')");
        $id = $this->booking(new DateTimeImmutable('+2 days noon'), 1, 'approved');
        $this->db->table('meeting')->where('id', $id)->update([
            'pegawai_id' => 2, 'created_by' => 2, 'start_token' => 'old-token', 'zoom_meeting_id' => '9',
            'zoom_join_url' => 'https://zoom.example.test/j/9',
        ]);
        $original = $this->bookings->find($id);
        $payload = ['pegawai_id' => 3, 'booking_version' => MeetingModel::formVersion($original)];
        $this->action('transfer', $id, $payload);
        $this->assertSame(2, $this->bookings->find($id)['pegawai_id']);
        $this->db->table('pegawai')->where('id', 2)->update(['is_active' => 0]);
        $this->action('transfer', $id, ['booking_version' => 'old'] + $payload);
        $this->action('transfer', $id, ['pegawai_id' => 1] + $payload);
        $this->assertSame($original, $this->bookings->find($id));
        foreach (['new_meeting', 'meeting_approved'] as $kind) {
            $this->queue->insert(['to_number' => '62800000222', 'meta_meeting_id' => $id, 'meta_kind' => $kind,
                'meta_pegawai_id' => 2, 'status' => 'pending', 'message' => 'Lama', 'attempts' => 0]);
        }
        $target = $this->action('transfer', $id, $payload);
        $redirect = $this->redirectQuery($target, 'meeting/all', ['handover' => '1']);
        $this->assertStringContainsString('Penanggung jawab meeting berhasil dialihkan.', $this->page('all', query: $redirect));
        $current = $this->bookings->find($id);
        $this->assertSame(3, $current['pegawai_id']);
        $this->assertSame(2, $current['created_by']);
        $this->assertSame('Pemilik', $this->bookings->getMeetingDetails($id)['created_by_name']);
        $this->assertNotSame('old-token', $current['start_token']);
        $this->assertSame('9', $current['zoom_meeting_id']);
        $this->assertSame(1, json_decode($current['handover_history'], true)[0]['actor_id']);
        $this->assertSame('cancelled', $this->queue->where('meta_kind', 'meeting_approved')->first()['status']);
        $this->assertSame('pending', $this->queue->where('meta_kind', 'new_meeting')->first()['status']);
        $notice = $this->queue->where('meta_kind', 'meeting_handover')->first();
        $this->assertSame(3, $notice['meta_pegawai_id']);
        $this->assertSame(MeetingNotice::revision($current, 'meeting_handover'), $notice['meta_revision']);
        $this->assertStringNotContainsString('https://', $notice['message']);
        $this->assertStringNotContainsString('Waktu', $notice['message']);
    }

    public function testHandoverRotatesManualHostTokenAndPreservesOnlyCurrentGroupEdits(): void
    {
        $this->db->query("INSERT INTO pegawai (id,nama,username,is_active) VALUES (2,'Lama','lama',0),(3,'Baru','baru',1)");
        $id = $this->booking(new DateTimeImmutable('+2 days noon'), 1, 'approved');
        $this->db->table('meeting')->where('id', $id)->update([
            'pegawai_id' => 2, 'start_token' => 'manual-token', 'zoom_join_url' => 'https://zoom.example.test/my/room',
        ]);
        $before = $this->bookings->find($id);
        $pending = [
            'meta_kind' => 'edit_meeting', 'meta_meeting_id' => $id, 'to_number' => MeetingNotice::groupId(),
            'message' => 'Ruang berganti', 'status' => 'pending', 'attempts' => 2, 'scheduled_at' => '2030-01-01 01:30:00',
            'meta_revision' => MeetingNotice::revision($before, 'edit_meeting'),
        ];
        $valid = $this->queue->insert($pending);
        $stale = $this->queue->insert(['meta_revision' => 'obsolete'] + $pending);
        $claimed = $this->queue->insert(['status' => 'processing'] + $pending);
        $other = $this->queue->insert(['meta_meeting_id' => $id + 1] + $pending);
        $payload = ['pegawai_id' => 3, 'booking_version' => MeetingModel::formVersion($before)];
        $this->db->table('pegawai')->where('id', 1)->update(['admin_suspended' => 1]);
        $this->action('transfer', $id, $payload);
        $this->assertSame($before, $this->bookings->find($id));
        $this->db->table('pegawai')->where('id', 1)->update(['admin_suspended' => 0]);
        $this->action('transfer', $id, $payload);
        $after = $this->bookings->find($id);
        $this->assertSame(3, $after['pegawai_id']);
        $this->assertNotEmpty($after['start_token']);
        $this->assertNotSame('manual-token', $after['start_token']);
        $this->assertNull($after['zoom_meeting_id']);
        $this->assertSame('obsolete', $this->queue->find($stale)['meta_revision']);
        foreach ([$claimed, $other] as $untouched) {
            $this->assertSame($pending['meta_revision'], $this->queue->find($untouched)['meta_revision']);
        }
        $edit = $this->queue->find($valid);
        $this->assertSame(MeetingNotice::revision($after, 'edit_meeting'), $edit['meta_revision']);
        foreach (['status', 'message', 'attempts', 'scheduled_at'] as $field) {
            $this->assertSame($pending[$field], $edit[$field]);
        }

        $offline = $this->booking(new DateTimeImmutable('+3 days noon'));
        $this->db->table('meeting')->where('id', $offline)->update(['pegawai_id' => 2]);
        $this->action('transfer', $offline, [
            'pegawai_id' => 3, 'booking_version' => MeetingModel::formVersion($this->bookings->find($offline)),
        ]);
        $this->assertSame(3, $this->bookings->find($offline)['pegawai_id']);
        $this->assertNull($this->bookings->find($offline)['start_token']);
    }

    public function testRestoreInvalidatesHostLinksWithoutRevivingNoticesForTheFormerOwner(): void
    {
        $start = new DateTimeImmutable('-5 minutes');
        $manual = $this->booking($start, 1, 'approved');
        $managed = $this->booking($start, 1, 'approved');
        $expired = $this->booking(new DateTimeImmutable('-2 days'), 1, 'cancelled');
        $join = 'https://zoom.example.test/j/123456789';
        $host = 'https://zoom.us/s/987654321';
        $this->db->table('meeting')->where('id', $manual)->update([
            'start_token' => 'old-manual', 'zoom_meeting_id' => '123456789', 'zoom_join_url' => $join,
        ]);
        $this->db->table('meeting')->where('id', $managed)->update([
            'start_token' => 'old-managed', 'zoom_meeting_id' => '987654321', 'zoom_start_url' => $host,
        ]);
        $this->db->table('meeting')->where('id', $expired)->update(['start_token' => 'old-expired']);
        $before = $this->bookings->find($manual);
        $revision = MeetingNotice::revision($before, 'zoom_manual_created');
        $this->db->query('ALTER TABLE wa_message_queue ADD COLUMN claim_token TEXT');
        $this->db->query('ALTER TABLE wa_message_queue ADD COLUMN last_error TEXT');
        foreach (['pending', 'processing', 'needs_review', 'sent'] as $status) {
            $this->queue->insert([
                'message' => '/zoom/start/old-manual', 'meta_kind' => 'zoom_manual_created', 'meta_meeting_id' => $manual,
                'meta_revision' => $revision, 'meta_pegawai_id' => 1, 'to_number' => '62800000222', 'status' => $status,
            ]);
        }
        $commands = service('commands');
        $this->assertSame(EXIT_SUCCESS, $commands->run('wa:queue-hold', []));
        $held = $this->queue->orderBy('id')->findAll();
        $this->assertSame(['needs_review', 'needs_review', 'needs_review', 'sent'], array_column($held, 'status'));

        $zoom = $this->createMock(ZoomLibrary::class);
        $zoom->expects($this->once())->method('getMeeting')->with('987654321')->willReturn(['start_url' => $host]);
        $controller = new MeetingController(null, $zoom);
        $controller->initController(service('incomingrequest'), service('response'), service('logger'));
        session()->remove('logged_in');
        $this->assertSame($join, $controller->startHost('old-manual')->getHeaderLine('Location'));
        $this->assertSame(EXIT_SUCCESS, $commands->run('zoom:rotate-host-tokens', ['apply' => null]));
        foreach (['old-manual', 'old-managed', 'old-expired'] as $old) {
            $this->assertStringContainsString('Link host tidak valid', $controller->startHost($old));
        }
        $current = $this->bookings->find($manual);
        $this->assertSame($before, array_replace($current, ['start_token' => 'old-manual']));
        $this->assertSame($join, $controller->startHost($current['start_token'])->getHeaderLine('Location'));
        $this->assertSame($host, $controller->startHost($this->bookings->find($managed)['start_token'])->getHeaderLine('Location'));
        $this->assertNotEmpty($this->bookings->find($expired)['start_token']);
        $this->assertFalse(MeetingNotice::matchesRevision($current, 'zoom_manual_created', $revision));
        $this->assertSame($held, $this->queue->orderBy('id')->findAll());
    }

    private function otherBooking(DateTimeImmutable $start, string $status): int
    {
        $this->db->query("INSERT INTO pegawai (id,nama,username,is_admin,is_active,no_hp) VALUES (2,'Pemilik','pemilik',0,1,'62800000222')");
        $id = $this->booking($start, 1, $status);
        $this->db->table('meeting')->where('id', $id)->update(['pegawai_id' => 2, 'created_by' => 2]);
        return $id;
    }

    private function booking(DateTimeImmutable $start, int $room = 1, string $status = 'pending'): int
    {
        return (int) $this->bookings->insert([
            'nama_keg' => 'Agenda pengujian', 'ruangan_id' => $room, 'pegawai_id' => 1, 'jumlah_peserta' => 4,
            'waktu_mulai' => $start->format('Y-m-d H:i:s'),
            'waktu_selesai' => $start->modify('+1 hour')->format('Y-m-d H:i:s'), 'status' => $status,
        ]);
    }

    private function editPayload(array $before, DateTimeImmutable $start, string $name): array
    {
        return [
            'booking_version' => MeetingModel::formVersion($before), 'form_token' => 'edit-token',
            'nama_keg' => $name, 'waktu_mulai' => $start->format('Y-m-d H:i:s'), 'durasi' => '60',
            'ruangan_id' => (string) $before['ruangan_id'], 'jumlah_peserta' => '4',
        ];
    }

    private function meetingData(string $html): array
    {
        $this->assertSame(1, preg_match('/<script type="application\/json" id="meetingData">(.*?)<\/script>/s', $html, $matches));
        return json_decode($matches[1], true, flags: JSON_THROW_ON_ERROR);
    }

    private function dialogPost(string $html, int $id): array
    {
        $this->assertSame(1, preg_match('/name="action_token" value="([^"]+)"/', $html, $matches));
        $data = $this->meetingData($html);
        foreach ([$data['approvedMeeting'], ...$data['events']] as $event) {
            if ((int) ($event['id'] ?? 0) === $id) {
                return ['action_token' => $matches[1], 'booking_version' => $event['extendedProps']['bookingVersion']];
            }
        }
        $this->fail('Booking not present in the meeting dialog.');
    }

    private function redirectQuery(string $target, string $path, array $expected): array
    {
        $this->assertSame(site_url($path), explode('?', $target)[0]);
        parse_str((string) parse_url($target, PHP_URL_QUERY), $query);
        $this->assertNotEmpty($query['meeting_receipt']);
        $this->assertEquals($expected, array_diff_key($query, ['meeting_receipt' => true]));
        return $query;
    }

    private function page(string $method, int $id = 0, array $query = [], ?string $path = null): string
    {
        service('renderer')->resetData();
        \Config\Services::resetSingle('pager');
        $request = service('incomingrequest');
        $request->getUri()->setPath($path ?? ($method === 'edit' ? 'meeting/edit/' . $id : 'meeting/' . $method));
        $request->setGlobal('get', $query);
        $request->setGlobal('post', []);
        $controller = new MeetingController();
        $controller->initController($request, service('response'), service('logger'));
        return $controller->{$method}($id);
    }

    private function formToken(string $html): string
    {
        $this->assertSame(1, preg_match('/name="form_token" value="([^"]+)"/', $html, $matches));
        return $matches[1];
    }

    private function action(string $method, int $id, array $payload, ?ZoomLibrary $zoom = null): string
    {
        $actor = (int) session('pegawai_id');
        session()->set('meeting_form_tokens', [
            'edit-token' => ['actor' => $actor, 'action' => 'edit:' . $id, 'target' => 'meeting/edit/' . $id, 'version' => $payload['booking_version'] ?? null],
            'create-token' => ['actor' => $actor, 'action' => 'create', 'target' => 'meeting/calendar', 'version' => null],
        ]);
        return $this->submit($method, $id, $payload, $zoom);
    }

    private function submit(string $method, int|string $id, array $payload, ?ZoomLibrary $zoom = null): string
    {
        $controller = new MeetingController(null, $zoom);
        $request = service('incomingrequest');
        $request->setGlobal('post', $payload);
        $controller->initController($request, service('response'), service('logger'));
        $response = $controller->{$method}($id);
        $this->assertSame(302, $response->getStatusCode());
        return $response->getHeaderLine('Location');
    }
}
