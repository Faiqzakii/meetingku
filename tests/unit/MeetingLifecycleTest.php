<?php

use App\Controllers\MeetingController;
use App\Libraries\MeetingNotice;
use App\Models\MeetingModel;
use App\Models\WaMessageQueueModel;
use CodeIgniter\Config\Factories;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/** @internal */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class MeetingLifecycleTest extends CIUnitTestCase
{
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
        $this->action('updateManualZoomJoin', $id, [
            'booking_version' => MeetingModel::formVersion($this->bookings->find($id)),
            'zoom_join_url' => $join,
        ]);
        $this->assertSame($join, $this->bookings->find($id)['zoom_join_url']);
        $this->assertSame(0, $this->queue->countAllResults());
        $this->assertStringContainsString('Tidak ada notifikasi WhatsApp', session()->getFlashdata('success'));

        $this->db->table('pegawai')->where('id', 1)->update(['no_hp' => '62800000123']);
        $this->action('updateManualZoomJoin', $id, [
            'booking_version' => MeetingModel::formVersion($this->bookings->find($id)),
            'zoom_join_url' => 'https://us02web.zoom.us/j/22222222222',
        ]);
        $queued = $this->queue->first();
        $this->assertSame('pending', $queued['status']);
        $this->assertSame('62800000123', $queued['to_number']);
        $this->assertSame(1, (int) $queued['meta_pegawai_id']);
        $this->assertStringContainsString('Notifikasi WhatsApp masuk antrean', session()->getFlashdata('success'));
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
        $this->action('transfer', $id, $payload);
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

    private function action(string $method, int $id, array $payload): void
    {
        session()->set([
            'logged_in' => true, 'is_admin' => true, 'pegawai_id' => 1,
            'access_version' => 0, 'password_fingerprint' => hash('sha256', 'hash'),
            'meeting_form_tokens' => ['edit-token' => 'edit:' . $id],
        ]);
        $controller = new MeetingController();
        $request = service('incomingrequest');
        $request->setGlobal('post', $payload);
        $controller->initController($request, service('response'), service('logger'));
        $response = $controller->{$method}($id);
        $this->assertSame(302, $response->getStatusCode());
    }
}
