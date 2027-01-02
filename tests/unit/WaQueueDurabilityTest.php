<?php

use App\Commands\WaDailySummary;
use App\Commands\WaWorker;
use App\Database\Migrations\AddMenaraUnitPolicy;
use App\Database\Migrations\AddWaNoticeProvenance;
use App\Database\Migrations\HardenWaQueue;
use App\Libraries\GowaClient;
use App\Libraries\MeetingNotice;
use App\Libraries\WaDailySummaryFormatter;
use App\Models\MeetingModel;
use App\Models\PegawaiModel;
use App\Models\RuanganModel;
use App\Models\WaMessageQueueModel;
use CodeIgniter\Database\Query;
use CodeIgniter\Database\SQLite3\Connection;
use CodeIgniter\Database\SQLite3\Forge;
use CodeIgniter\Events\Events;
use CodeIgniter\HTTP\CURLRequest;
use CodeIgniter\HTTP\Response;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\StreamFilterTrait;
use Config\Services;

/**
 * @internal
 */
final class WaQueueDurabilityTest extends CIUnitTestCase
{
    use StreamFilterTrait;

    private const GROUP_ID = '120363425375670792@g.us';

    private ?string $path = null;
    private ?string $meetingGroup = null;
    private Connection $queueDb;
    private Connection $peerDb;
    private HardenWaQueue $migration;
    private AddWaNoticeProvenance $provenance;
    private WaMessageQueueModel $queue;
    private WaMessageQueueModel $peerQueue;

    protected function setUp(): void
    {
        parent::setUp();
        if (!extension_loaded('sqlite3')) {
            $this->markTestSkipped('The SQLite3 PHP extension is required for queue integration tests.');
        }

        $path = tempnam(sys_get_temp_dir(), 'wa-queue-');
        $this->assertNotFalse($path);
        $this->path = $path;
        $config = ['database' => $path, 'DBPrefix' => 'test_', 'DBDebug' => true, 'busyTimeout' => 500];
        $this->queueDb = new Connection($config);
        $this->peerDb = new Connection($config);
        $this->queue = new WaMessageQueueModel($this->queueDb);
        $this->peerQueue = new WaMessageQueueModel($this->peerDb);
        $this->meetingGroup = $_ENV['MEETING_NOTIFICATION_GROUP_ID'] ?? null;
        $_ENV['MEETING_NOTIFICATION_GROUP_ID'] = self::GROUP_ID;

        require_once APPPATH . 'Database/Migrations/2026-11-24-000002_HardenWaQueue.php';
        $this->migration = new HardenWaQueue(new Forge($this->queueDb));
        require_once APPPATH . 'Database/Migrations/2026-12-09-000002_AddWaNoticeProvenance.php';
        $this->provenance = new AddWaNoticeProvenance(new Forge($this->queueDb));
        $this->queueDb->query(<<<'SQL'
            CREATE TABLE test_wa_message_queue (
                id INTEGER PRIMARY KEY AUTOINCREMENT, to_number VARCHAR(32) NOT NULL, message TEXT NOT NULL,
                status VARCHAR(20) NOT NULL DEFAULT 'pending', attempts INTEGER NOT NULL DEFAULT 0,
                meta_kind VARCHAR(40), meta_meeting_id INTEGER, summary_date DATE,
                max_attempts INTEGER NOT NULL DEFAULT 3, scheduled_at TIMESTAMP, processing_at TIMESTAMP,
                sent_at TIMESTAMP, failed_at TIMESTAMP, last_error TEXT, provider_message_id VARCHAR(128),
                created_at TIMESTAMP, updated_at TIMESTAMP
            )
            SQL);
        $this->queueDb->query('CREATE TABLE test_wa_settings (`key` TEXT PRIMARY KEY, value TEXT, created_at TIMESTAMP, updated_at TIMESTAMP)');
        $this->provenance->up();
        $this->queueDb->query('CREATE TABLE test_ruangan (id INTEGER PRIMARY KEY, nama_ruangan TEXT, tipe TEXT)');
        $this->queueDb->query("INSERT INTO test_ruangan VALUES (1, 'Ruang Rapat', 'Offline')");
        $this->queueDb->query('CREATE TABLE test_pegawai (id INTEGER PRIMARY KEY, nama TEXT, no_hp TEXT, username TEXT, '
            . 'is_admin INTEGER, is_active INTEGER, menara_id TEXT, sso_only INTEGER, admin_suspended INTEGER DEFAULT 0)');
        $this->queueDb->query("INSERT INTO test_pegawai VALUES (1, 'Ayu', '+62 812-3456', 'ayu', 0, 1, NULL, 0, 0)");
        $this->queueDb->query('CREATE TABLE test_menara_pegawai (menara_id TEXT PRIMARY KEY, nama TEXT, nip TEXT, status TEXT, deleted INTEGER DEFAULT 0, unit_code TEXT)');
        $this->queueDb->query('CREATE TABLE test_sso_settings (id INTEGER PRIMARY KEY, enabled INTEGER, emergency_pegawai_id INTEGER, auto_create INTEGER DEFAULT 0, sync_identity INTEGER DEFAULT 0, provision_unit TEXT)');
        $this->queueDb->query('INSERT INTO test_sso_settings (id, enabled, emergency_pegawai_id) VALUES (1, 0, NULL)');
        require_once APPPATH . 'Database/Migrations/2027-01-02-000001_AddMenaraUnitPolicy.php';
        (new AddMenaraUnitPolicy(new Forge($this->queueDb)))->up();
        $this->queueDb->query(<<<'SQL'
            CREATE TABLE test_meeting (
                id INTEGER PRIMARY KEY, nama_keg TEXT, ruangan_id INTEGER, pegawai_id INTEGER,
                waktu_mulai TIMESTAMP, waktu_selesai TIMESTAMP, status VARCHAR(20), jumlah_peserta INTEGER,
                fasilitas TEXT, zoom_join_url TEXT, start_token TEXT, created_by INTEGER, handover_history TEXT, updated_at TIMESTAMP
            )
            SQL);
    }

    protected function tearDown(): void
    {
        if ($this->path !== null) {
            if ($this->meetingGroup === null) {
                unset($_ENV['MEETING_NOTIFICATION_GROUP_ID']);
            } else {
                $_ENV['MEETING_NOTIFICATION_GROUP_ID'] = $this->meetingGroup;
            }
            $this->peerDb->close();
            $this->queueDb->close();
            unlink($this->path);
        }
        parent::tearDown();
    }

    public function testWorkerSendsOnlyAfterCommitAndDoesNotClaimTheRestOfItsBatch(): void
    {
        $this->migration->up();
        $notice = $this->currentEditNotice();
        $first = $this->insert(['message' => 'First'] + $notice);
        $second = $this->insert(['message' => 'Second'] + $notice);
        $http = $this->createMock(CURLRequest::class);
        $http->expects($this->exactly(2))->method('request')->willReturnCallback(function ($method, $url, $options) use ($first, $second): Response {
            $this->assertSame('POST', $method);
            $this->assertSame('https://gowa.example.test/send/message', $url);
            $this->assertSame('Meetingku', $options['headers']['X-Device-Id']);
            if ($options['json']['message'] === 'First') {
                $this->assertSame('processing', $this->peerQueue->find($first)['status']);
                $this->assertSame('pending', $this->peerQueue->find($second)['status']);
            } else {
                $this->assertSame('sent', $this->peerQueue->find($first)['status']);
                $this->assertSame('processing', $this->peerQueue->find($second)['status']);
            }

            return $this->response(200, ['code' => 'SUCCESS', 'results' => ['message_id' => 'provider-id']]);
        });
        Services::injectMock('curlrequest', $http);

        $this->assertSame(2, $this->processBatch(20));
        $this->assertSame('sent', $this->queue->find($second)['status']);
        $this->assertSame('provider-id', $this->queue->find($second)['provider_message_id']);
    }

    public function testOtherWorkerWinsAClaimBetweenSelectionAndUpdate(): void
    {
        $this->queueDb->query('PRAGMA journal_mode = WAL')->freeResult();
        $this->migration->up();
        $first = $this->insert();
        $second = $this->insert();
        $peerClaim = null;
        $interleaved = false;
        $listener = function (Query $query) use (&$peerClaim, &$interleaved): void {
            if (!$interleaved && str_contains($query->getQuery(), 'SELECT `id`') && str_contains($query->getQuery(), 'test_wa_message_queue')) {
                $interleaved = true;
                $peerClaim = $this->peerQueue->claimNext();
            }
        };
        Events::on('DBQuery', $listener);
        try {
            $claim = $this->queue->claimNext();
        } finally {
            Events::removeListener('DBQuery', $listener);
        }

        $this->assertSame($first, (int) $peerClaim['id']);
        $this->assertSame($second, (int) $claim['id']);
        $this->assertSame($peerClaim['claim_token'], $this->queue->find($first)['claim_token']);
    }

    public function testClaimCannotBeReturnedFromAnOuterTransaction(): void
    {
        $this->migration->up();
        $id = $this->insert();
        $this->assertTrue($this->queueDb->transBegin());
        try {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('standalone WhatsApp queue transaction');
            $this->queue->claimNext();
        } finally {
            $this->assertTrue($this->queueDb->transRollback());
            $this->assertSame('pending', $this->peerQueue->find($id)['status']);
        }
    }

    public function testExpiredAndLegacyClaimsAreQuarantinedWithoutRequeueingAndOldClaimIsFenced(): void
    {
        $legacyId = $this->insert(['status' => 'processing', 'processing_at' => date('Y-m-d H:i:s')]);
        $this->migration->up();
        $id = $this->insert(['attempts' => 1]);
        $pastClaim = $this->queue->claimNext();
        $futureId = $this->insert(['scheduled_at' => date('Y-m-d H:i:s', time() + 300)]);

        $this->assertSame($id, (int) $pastClaim['id']);
        $this->assertSame(1, $this->peerQueue->quarantineExpiredClaims());
        $this->assertSame('needs_review', $this->queue->find($legacyId)['status']);
        $this->assertSame('processing', $this->queue->find($id)['status']);
        $this->assertFalse($this->queue->reconcile($id, false));
        $this->assertSame(1, $this->peerQueue->quarantineExpiredClaims(time() + WaMessageQueueModel::CLAIM_TIMEOUT_SECONDS));
        $this->assertNull($this->peerQueue->claimNext());
        $this->assertSame('pending', $this->peerQueue->find($futureId)['status']);
        $this->assertTrue($this->queue->reconcile($legacyId, true, 'confirmed-on-provider'));
        $this->assertSame('confirmed-on-provider', $this->queue->find($legacyId)['provider_message_id']);
        $this->assertFalse($this->queue->reconcile($legacyId, false));

        $this->assertTrue($this->peerQueue->reconcile($id, false));
        $newClaim = $this->peerQueue->claimNext();
        $this->assertSame($id, (int) $newClaim['id']);
        $this->assertSame(1, (int) $newClaim['attempts']);
        $this->assertNotSame($pastClaim['claim_token'], $newClaim['claim_token']);
        $this->assertFalse($this->queue->finishClaim($pastClaim, ['status' => 'sent']));
        $this->assertTrue($this->peerQueue->finishClaim($newClaim, ['status' => 'sent']));
    }

    public function testProviderRejectionBacksOffButAmbiguousResponseRequiresManualReview(): void
    {
        $this->migration->up();
        $notice = $this->currentEditNotice();
        $retry = $this->insert($notice);
        $final = $this->insert(['attempts' => 2] + $notice);
        $uncertain = $this->insert($notice);
        $http = $this->createMock(CURLRequest::class);
        $http->expects($this->exactly(3))->method('request')->willReturnOnConsecutiveCalls(
            $this->response(429),
            $this->response(400),
            $this->response(504),
        );
        Services::injectMock('curlrequest', $http);

        $before = time();
        $this->assertSame(3, $this->processBatch(20));
        $row = $this->queue->find($retry);
        $this->assertSame('pending', $row['status']);
        $this->assertSame(1, (int) $row['attempts']);
        $this->assertGreaterThanOrEqual($before + 60, strtotime($row['scheduled_at']));
        $this->assertLessThanOrEqual(time() + 60, strtotime($row['scheduled_at']));
        $this->assertSame('failed', $this->queue->find($final)['status']);
        $this->assertSame(3, (int) $this->queue->find($final)['attempts']);
        $this->assertSame('needs_review', $this->queue->find($uncertain)['status']);
        $this->assertSame(0, (int) $this->queue->find($uncertain)['attempts']);
        $this->assertNull($this->queue->claimNext());
    }

    public function testFailureToRecordSentOutcomeIsNotTreatedAsAProviderRejection(): void
    {
        $this->migration->up();
        $notice = $this->currentEditNotice();
        $first = $this->insert($notice);
        $second = $this->insert($notice);
        $this->queueDb->query(<<<'SQL'
            CREATE TRIGGER fail_sending_confirmation BEFORE UPDATE ON test_wa_message_queue
            WHEN NEW.status = 'sent' BEGIN SELECT RAISE(ABORT, 'status store unavailable'); END
            SQL);
        $http = $this->createMock(CURLRequest::class);
        $http->expects($this->once())->method('request')->willReturn(
            $this->response(200, ['code' => 'SUCCESS', 'results' => ['message_id' => 'accepted']]),
        );
        Services::injectMock('curlrequest', $http);

        try {
            $this->processBatch(20);
            $this->fail('Expected the status update to fail.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('status store unavailable', $e->getMessage());
        }
        $this->assertSame('processing', $this->peerQueue->find($first)['status']);
        $this->assertSame('pending', $this->peerQueue->find($second)['status']);
        $this->assertSame(1, $this->peerQueue->quarantineExpiredClaims(time() + WaMessageQueueModel::CLAIM_TIMEOUT_SECONDS));
        $this->assertSame('needs_review', $this->queue->find($first)['status']);
    }

    public function testWorkerCancelsOldOrRequeuedNotificationsForAMissingMeeting(): void
    {
        $this->migration->up();
        $missing = $this->insert(['meta_meeting_id' => 42, 'message' => 'Orphaned notice']);
        $requeued = $this->insert(['meta_meeting_id' => 42, 'status' => 'needs_review', 'attempts' => 1]);
        $this->assertTrue($this->peerQueue->reconcile($requeued, false));
        $currentMeeting = $this->agendaMeeting('Current meeting', date('Y-m-d', strtotime('tomorrow')));
        $existing = $this->insert([
            'meta_kind' => 'edit_meeting', 'meta_meeting_id' => $currentMeeting,
            'meta_revision' => MeetingNotice::revision((new MeetingModel($this->queueDb))->find($currentMeeting), 'edit_meeting'),
            'message' => 'Current meeting notice',
        ]);
        $this->peerDb->table('meeting')->where('id', $currentMeeting)->update(['zoom_join_url' => 'https://zoom.example.test/j/1']);
        $http = $this->createMock(CURLRequest::class);
        $http->expects($this->once())->method('request')->willReturnCallback(function ($method, $url, $options): Response {
            $this->assertSame('Current meeting notice', $options['json']['message']);

            return $this->response(200, ['code' => 'SUCCESS', 'results' => ['message_id' => 'current']]);
        });
        Services::injectMock('curlrequest', $http);

        $this->assertSame(3, $this->processBatch(10));
        $this->assertSame('cancelled', $this->queue->find($missing)['status']);
        $this->assertSame('Orphaned notice', $this->queue->find($missing)['message']);
        $this->assertSame('cancelled', $this->queue->find($requeued)['status']);
        $this->assertSame(1, (int) $this->queue->find($requeued)['attempts']);
        $this->assertSame('sent', $this->queue->find($existing)['status']);
    }

    public function testAgendaUsesCurrentMeetingsOnTheSavedDateForEveryAttempt(): void
    {
        $this->migration->up();
        $date = '2026-06-12';
        $deleted = $this->agendaMeeting('Deleted before delivery', $date);
        $kept = $this->agendaMeeting('Before editing', $date);
        $this->agendaMeeting('Rejected meeting', $date, 'rejected');
        $this->agendaMeeting('Cancelled meeting', $date, 'cancelled');
        $this->agendaMeeting('Different day', '2026-06-13');
        $meetings = new MeetingModel($this->queueDb);
        $snapshot = WaDailySummaryFormatter::format($date, $meetings->getDailyAgenda($date));
        $id = $this->queue->enqueueDailySummary('2026-06-09', self::GROUP_ID, $date, $snapshot, true);
        $this->peerDb->table('meeting')->where('id', $deleted)->delete();
        $this->peerDb->table('meeting')->where('id', $kept)->update(['nama_keg' => 'Updated meeting', 'status' => 'pending']);

        $messages = [];
        $http = $this->createMock(CURLRequest::class);
        $http->expects($this->exactly(3))->method('request')->willReturnCallback(
            function ($method, $url, $options) use ($id, $date, &$messages): Response {
                $message = $options['json']['message'];
                $row = $this->peerQueue->find($id);
                $this->assertSame($message, $row['message']);
                $this->assertSame($date, $row['summary_date']);
                $this->assertSame('processing', $row['status']);
                $messages[] = $message;

                return count($messages) < 3
                    ? $this->response(429)
                    : $this->response(200, ['code' => 'SUCCESS', 'results' => ['message_id' => 'agenda']]);
            },
        );
        Services::injectMock('curlrequest', $http);

        $this->assertSame(1, $this->processBatch(10));
        $this->assertStringContainsString('Jumat, 12 Juni 2026', $messages[0]);
        $this->assertStringContainsString('Updated meeting [PENDING]', $messages[0]);
        foreach (['Deleted before delivery', 'Before editing', 'Rejected meeting', 'Cancelled meeting', 'Different day'] as $excluded) {
            $this->assertStringNotContainsString($excluded, $messages[0]);
        }

        $this->assertSame('pending', $this->queue->find($id)['status']);
        $this->queue->update($id, ['scheduled_at' => '2026-01-01 09:00:00']);
        $this->assertSame(1, $this->processBatch(10));
        $this->assertSame($messages[0], $messages[1]);

        $this->peerDb->table('meeting')->where('id', $kept)->delete();
        $this->queue->update($id, ['scheduled_at' => '2026-01-01 09:00:00']);
        $this->assertSame(1, $this->processBatch(10));
        $this->assertSame(WaDailySummaryFormatter::format($date, []), $messages[2]);
        $this->assertSame('sent', $this->queue->find($id)['status']);
    }

    public function testWorkerDoesNotSendStaleAgendaWhenTheSnapshotWriteFails(): void
    {
        $this->migration->up();
        $date = '2026-06-12';
        $id = $this->insert(['meta_kind' => 'daily_summary_manual', 'summary_date' => $date, 'message' => 'Stale agenda']);
        $this->queueDb->query(<<<'SQL'
            CREATE TRIGGER fail_agenda_refresh BEFORE UPDATE OF message ON test_wa_message_queue
            BEGIN SELECT RAISE(ABORT, 'agenda storage unavailable'); END
            SQL);
        $http = $this->createMock(CURLRequest::class);
        $http->expects($this->never())->method('request');
        Services::injectMock('curlrequest', $http);

        try {
            $this->processBatch(10);
            $this->fail('Expected the agenda snapshot update to fail.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('agenda storage unavailable', $e->getMessage());
        }
        $row = $this->peerQueue->find($id);
        $this->assertSame('processing', $row['status']);
        $this->assertSame(0, (int) $row['attempts']);
        $this->assertSame('Stale agenda', $row['message']);
    }

    public function testNoticeMigrationPreservesHistoryAcrossRollback(): void
    {
        $history = $this->insert(['status' => 'sent', 'provider_message_id' => 'previously-delivered']);
        $highId = $this->insert();
        $this->queue->delete($highId);

        $this->provenance->down();
        $this->assertFalse($this->queueDb->fieldExists('meta_pegawai_id', 'wa_message_queue'));
        $this->assertFalse($this->queueDb->fieldExists('meta_revision', 'wa_message_queue'));
        $this->provenance->up();

        $this->assertGreaterThan($highId, $this->insert());
        $row = $this->queue->find($history);
        $this->assertSame('previously-delivered', $row['provider_message_id']);
        $this->assertSame('sent', $row['status']);
        $this->assertNull($row['meta_pegawai_id']);
        $this->assertNull($row['meta_revision']);
    }

    public function testPendingNoticeRefreshAndSupersessionPreserveBackoffAndHistory(): void
    {
        $this->migration->up();
        $this->queueDb->transBegin();
        $new = $this->insert(['meta_meeting_id' => 42, 'meta_kind' => 'new_meeting', 'scheduled_at' => '2099-01-01 09:00:00']);
        $retry = $this->insert([
            'meta_meeting_id' => 42, 'meta_kind' => 'new_meeting', 'scheduled_at' => '2099-01-01 09:00:00', 'attempts' => 1,
        ]);
        $stale = $this->insert(['meta_meeting_id' => 42, 'meta_kind' => 'edit_meeting', 'message' => 'Superseded edit']);
        $review = $this->insert(['meta_meeting_id' => 42, 'meta_kind' => 'edit_meeting', 'status' => 'needs_review']);
        $unrelated = $this->insert(['meta_meeting_id' => 43, 'meta_kind' => 'edit_meeting']);

        $this->assertTrue($this->queue->refreshPendingNewNotice(42, 'Latest meeting', '2098-12-30 09:00:00'));
        $this->queue->supersedePendingNotices(42, ['edit_meeting']);
        $this->assertNull($this->peerQueue->find($new));
        $this->assertTrue($this->queueDb->transCommit());

        $this->assertSame('2098-12-30 09:00:00', $this->peerQueue->find($new)['scheduled_at']);
        $this->assertSame('Latest meeting', $this->peerQueue->find($retry)['message']);
        $this->assertSame('2099-01-01 09:00:00', $this->peerQueue->find($retry)['scheduled_at']);
        $this->assertSame('cancelled', $this->peerQueue->find($stale)['status']);
        $this->assertSame('Superseded edit', $this->peerQueue->find($stale)['message']);
        $this->assertSame('needs_review', $this->peerQueue->find($review)['status']);
        $this->assertSame('pending', $this->peerQueue->find($unrelated)['status']);
        $this->assertTrue($this->queue->refreshPendingNewNotice(42, 'Later meeting', '2099-01-02 09:00:00'));
        $this->assertSame('2099-01-02 09:00:00', $this->peerQueue->find($retry)['scheduled_at']);
    }

    public function testWorkerDefersPostponedNoticeThenSendsCurrentMeetingDetails(): void
    {
        $this->migration->up();
        $future = date('Y-m-d', strtotime('+7 days'));
        $meetingId = $this->agendaMeeting('Original title', $future, 'pending');
        $id = $this->insert(['meta_meeting_id' => $meetingId, 'meta_kind' => 'new_meeting', 'message' => 'Stale snapshot']);
        $expired = $this->insert([
            'meta_kind' => 'new_meeting', 'meta_meeting_id' => $this->agendaMeeting('Expired', '2000-01-01'),
        ]);
        $http = $this->createMock(CURLRequest::class);
        $tomorrow = date('Y-m-d', strtotime('tomorrow'));
        $end = strtotime('+2 days 01:00:00');
        $http->expects($this->once())->method('request')->willReturnCallback(function ($method, $url, $options) use ($id, $end): Response {
            $body = $options['json']['message'];
            $this->assertSame($body, $this->peerQueue->find($id)['message']);
            foreach (['Corrected title', 'Aula - Hybrid', '25', 'Papan tulis', 'Ayu'] as $current) {
                $this->assertStringContainsString($current, $body);
            }
            $this->assertStringContainsString('*Status*: Disetujui', $body);
            $this->assertStringContainsString(' - ' . date('d M Y H:i', $end), $body);
            $this->assertStringNotContainsString('Terdapat pengajuan meeting baru', $body);
            $this->assertStringNotContainsString('Stale snapshot', $body);

            return $this->response(200, ['code' => 'SUCCESS', 'results' => ['message_id' => 'new-notice']]);
        });
        Services::injectMock('curlrequest', $http);

        $this->assertSame(2, $this->processBatch(10));
        $this->assertSame('pending', $this->queue->find($id)['status']);
        $this->assertSame(MeetingNotice::scheduledAt($future . ' 09:00:00'), $this->queue->find($id)['scheduled_at']);
        $this->assertSame('cancelled', $this->queue->find($expired)['status']);

        $this->peerDb->table('meeting')->where('id', $meetingId)->update([
            'nama_keg' => 'Corrected title', 'pegawai_id' => 1, 'jumlah_peserta' => 25, 'fasilitas' => '["Papan tulis"]',
            'waktu_mulai' => $tomorrow . ' 23:00:00', 'waktu_selesai' => date('Y-m-d H:i:s', $end), 'status' => 'approved',
        ]);
        $this->peerDb->table('ruangan')->where('id', 1)->update(['nama_ruangan' => 'Aula', 'tipe' => 'Hybrid']);
        $this->queue->update($id, ['scheduled_at' => '2000-01-01 09:00:00']);
        $this->assertSame(1, $this->processBatch(10));
        $this->assertSame('sent', $this->queue->find($id)['status']);
    }

    public function testWorkerHoldsLegacyPrivateNoticesAndCancelsSupersededZoomOrRecipients(): void
    {
        $this->migration->up();
        $meetingId = $this->agendaMeeting('Zoom meeting', date('Y-m-d', strtotime('tomorrow')));
        $this->peerDb->table('meeting')->where('id', $meetingId)->update([
            'pegawai_id' => 1, 'zoom_join_url' => 'https://zoom.example.test/j/1', 'start_token' => 'old',
        ]);
        $meetings = new MeetingModel($this->queueDb);
        $prior = MeetingNotice::revision($meetings->find($meetingId));
        $this->peerDb->table('meeting')->where('id', $meetingId)->update(['start_token' => 'current']);
        $current = MeetingNotice::revision($meetings->find($meetingId));
        $this->peerDb->table('meeting')->where('id', $meetingId)->update(['updated_at' => '2026-01-19 07:00:00']);

        $scope = ['meta_kind' => 'zoom_created', 'meta_meeting_id' => $meetingId, 'meta_pegawai_id' => 1];
        $stale = $this->insert(['meta_revision' => $prior, 'to_number' => '628123456'] + $scope);
        $oldNumber = $this->insert(['meta_revision' => $current, 'to_number' => '628123457'] + $scope);
        $oldEmployee = $this->insert(['meta_revision' => $current, 'to_number' => '628123456', 'meta_pegawai_id' => 2] + $scope);
        $legacy = $this->insert(['to_number' => '628123456', 'message' => 'Private legacy text', 'meta_pegawai_id' => null] + $scope);
        $untyped = $this->insert(['to_number' => '628123456', 'message' => '*[Meetingku]* Private legacy text']);
        $untypedGroup = $this->insert(['message' => 'Legacy message with an unverified destination']);
        $valid = $this->insert(['meta_revision' => $current, 'to_number' => '628123456@c.us', 'message' => 'Current Zoom link'] + $scope);

        $http = $this->createMock(CURLRequest::class);
        $http->expects($this->once())->method('request')->willReturnCallback(function ($method, $url, $options): Response {
            $this->assertSame('628123456@s.whatsapp.net', $options['json']['phone']);
            $this->assertSame('Current Zoom link', $options['json']['message']);

            return $this->response(200, ['code' => 'SUCCESS', 'results' => ['message_id' => 'zoom-notice']]);
        });
        Services::injectMock('curlrequest', $http);

        $this->assertSame(7, $this->processBatch(10));
        foreach ([$stale, $oldNumber, $oldEmployee] as $cancelled) {
            $this->assertSame('cancelled', $this->queue->find($cancelled)['status']);
        }
        foreach ([$legacy, $untyped, $untypedGroup] as $held) {
            $this->assertSame('needs_review', $this->queue->find($held)['status']);
        }
        $this->assertSame('sent', $this->queue->find($valid)['status']);
    }

    public function testHandoverNoticeCannotReachAFormerEmployeeEvenWithAnUnchangedPhone(): void
    {
        $this->migration->up();
        $id = $this->agendaMeeting('Alih tugas', date('Y-m-d', strtotime('tomorrow')));
        $this->queueDb->table('meeting')->where('id', $id)->update(['pegawai_id' => 1]);
        $this->queueDb->table('pegawai')->where('id', 1)->update(['menara_id' => 'old']);
        $this->queueDb->table('menara_pegawai')->insert(['menara_id' => 'old', 'status' => 'PINDAH']);
        $message = $this->insert(['meta_kind' => 'meeting_handover', 'meta_meeting_id' => $id, 'meta_pegawai_id' => 1,
            'to_number' => '628123456', 'meta_revision' => MeetingNotice::revision((new MeetingModel($this->queueDb))->find($id), 'meeting_handover')]);
        $http = $this->createMock(CURLRequest::class);
        $http->expects($this->never())->method('request');
        Services::injectMock('curlrequest', $http);
        $this->processBatch(1);
        $this->assertSame('cancelled', $this->queue->find($message)['status']);
    }

    public function testWorkerRechecksUnitAtDispatchWithoutRestrictingManualLinks(): void
    {
        $this->migration->up();
        $id = $this->agendaMeeting('Alih tugas', date('Y-m-d', strtotime('tomorrow')));
        $this->queueDb->table('meeting')->where('id', $id)->update(['pegawai_id' => 1]);
        $this->queueDb->table('pegawai')->where('id', 1)->update(['menara_id' => 'owner', 'menara_origin' => 'unit_link']);
        $this->queueDb->table('menara_pegawai')->insert(['menara_id' => 'owner', 'status' => 'AKTIF', 'unit_code' => '6500']);
        $notice = ['meta_kind' => 'meeting_handover', 'meta_meeting_id' => $id, 'meta_pegawai_id' => 1,
            'to_number' => '628123456', 'meta_revision' => MeetingNotice::revision((new MeetingModel($this->queueDb))->find($id), 'meeting_handover')];
        $managed = $this->insert($notice);
        $this->peerDb->table('menara_pegawai')->where('menara_id', 'owner')->update(['unit_code' => '6501']);
        $http = $this->createMock(CURLRequest::class);
        $http->expects($this->once())->method('request')->willReturn(
            $this->response(200, ['code' => 'SUCCESS', 'results' => ['message_id' => 'manual-owner']])
        );
        Services::injectMock('curlrequest', $http);
        $this->processBatch(1);
        $this->assertSame('cancelled', $this->queue->find($managed)['status']);

        $this->peerDb->table('pegawai')->where('id', 1)->update(['menara_origin' => null]);
        $manual = $this->insert($notice);
        $this->processBatch(1);
        $this->assertSame('sent', $this->queue->find($manual)['status']);
    }

    public function testHandoverSurvivesBookingEditsButNotAnEarlierAssignmentToTheSameEmployee(): void
    {
        $this->migration->up();
        $date = date('Y-m-d', strtotime('tomorrow'));
        $id = $this->agendaMeeting('Nama lama', $date);
        $meetings = new MeetingModel($this->queueDb);
        $this->peerDb->table('meeting')->where('id', $id)->update([
            'pegawai_id' => 1, 'handover_history' => '[{"to_id":1}]',
        ]);
        $scope = ['meta_kind' => 'meeting_handover', 'meta_meeting_id' => $id, 'meta_pegawai_id' => 1,
            'to_number' => '628123456', 'message' => 'Nama lama https://example.test/expired'];
        $old = $this->insert(['meta_revision' => MeetingNotice::revision($meetings->find($id), 'meeting_handover')] + $scope);
        $this->peerDb->table('meeting')->where('id', $id)->update([
            'handover_history' => '[{"to_id":1},{"to_id":2},{"to_id":1}]',
        ]);
        $revision = MeetingNotice::revision($meetings->find($id), 'meeting_handover');
        $wrongNumber = $this->insert(['meta_revision' => $revision, 'to_number' => '628123457'] + $scope);
        $valid = $this->insert(['meta_revision' => $revision] + $scope);
        $this->peerDb->table('meeting')->where('id', $id)->update([
            'nama_keg' => 'Nama baru', 'waktu_selesai' => $date . ' 11:00:00', 'ruangan_id' => 2,
            'zoom_join_url' => 'https://example.test/current', 'start_token' => 'new-token',
        ]);
        $http = $this->createMock(CURLRequest::class);
        $http->expects($this->once())->method('request')->willReturnCallback(function ($method, $url, $options): Response {
            $message = $options['json']['message'];
            $this->assertSame('628123456@s.whatsapp.net', $options['json']['phone']);
            $this->assertStringContainsString('Nama baru', $message);
            $this->assertStringContainsString('penanggung jawab', $message);
            $this->assertStringNotContainsString('https://', $message);
            $this->assertStringNotContainsString('11:00', $message);
            return $this->response(200, ['code' => 'SUCCESS', 'results' => ['message_id' => 'new-owner']]);
        });
        Services::injectMock('curlrequest', $http);
        $this->processBatch(3);
        $this->assertSame('cancelled', $this->queue->find($old)['status']);
        $this->assertSame('cancelled', $this->queue->find($wrongNumber)['status']);
        $this->assertSame('sent', $this->queue->find($valid)['status']);
    }

    public function testWorkerPermitsOnlyCurrentCancellationAndCorrectGroup(): void
    {
        $this->migration->up();
        $meetingId = $this->agendaMeeting('Cancelled Zoom meeting', '2000-01-01', 'cancelled');
        $this->peerDb->table('meeting')->where('id', $meetingId)->update(['pegawai_id' => 1]);
        $meeting = (new MeetingModel($this->queueDb))->find($meetingId);
        $scope = ['meta_meeting_id' => $meetingId];
        $private = $this->insert([
            'meta_kind' => 'cancelled', 'meta_pegawai_id' => 1, 'to_number' => '628123456', 'message' => 'Private cancellation',
            'meta_revision' => MeetingNotice::revision($meeting, 'cancelled'),
        ] + $scope);
        $groupScope = ['meta_kind' => 'meeting_cancelled', 'meta_revision' => MeetingNotice::revision($meeting, 'meeting_cancelled')] + $scope;
        $group = $this->insert(['message' => 'Group cancellation'] + $groupScope);
        $wrongGroup = $this->insert(['to_number' => '999@g.us'] + $groupScope);
        $invalid = $this->insert(['meta_kind' => 'edit_meeting', 'meta_revision' => MeetingNotice::revision($meeting, 'edit_meeting')] + $scope);
        $seen = [];
        $http = $this->createMock(CURLRequest::class);
        $http->expects($this->exactly(2))->method('request')->willReturnCallback(function ($method, $url, $options) use (&$seen): Response {
            $seen[$options['json']['phone']] = $options['json']['message'];

            return $this->response(200, ['code' => 'SUCCESS', 'results' => ['message_id' => 'cancellation']]);
        });
        Services::injectMock('curlrequest', $http);

        $this->assertSame(4, $this->processBatch(10));
        $this->assertSame(['628123456@s.whatsapp.net' => 'Private cancellation', self::GROUP_ID => 'Group cancellation'], $seen);
        $this->assertSame('sent', $this->queue->find($private)['status']);
        $this->assertSame('sent', $this->queue->find($group)['status']);
        $this->assertSame('cancelled', $this->queue->find($wrongGroup)['status']);
        $this->assertSame('cancelled', $this->queue->find($invalid)['status']);
    }

    public function testWorkerPreservesLegacyFacilityRevisionsOnlyForUnchangedBookings(): void
    {
        $this->migration->up();
        $id = $this->agendaMeeting('Rapat', date('Y-m-d', strtotime('tomorrow')));
        $this->queueDb->table('meeting')->where('id', $id)->update([
            'pegawai_id' => 1, 'fasilitas' => '{"extra":"Snack","ignored":["nested"],"0":"Microphone"}',
        ]);
        $booking = (new MeetingModel($this->queueDb))->find($id);
        // Before the upgrade, object keys were ignored and only string values were sorted.
        $legacy = ['fasilitas' => '["Microphone","Snack"]'] + $booking;
        $edit = [
            'meta_meeting_id' => $id, 'meta_kind' => 'edit_meeting',
            'meta_revision' => MeetingNotice::revision($legacy, 'edit_meeting'),
        ];
        $approval = [
            'meta_meeting_id' => $id, 'meta_kind' => 'meeting_approved', 'meta_pegawai_id' => 1,
            'to_number' => '628123456', 'meta_revision' => MeetingNotice::revision($legacy, 'meeting_approved'),
        ];
        $http = $this->createMock(CURLRequest::class);
        $http->expects($this->exactly(2))->method('request')->willReturn(
            $this->response(200, ['code' => 'SUCCESS', 'results' => ['message_id' => 'delivered']]),
        );
        Services::injectMock('curlrequest', $http);

        $currentEdit = $this->insert($edit);
        $currentApproval = $this->insert($approval);
        $this->processBatch(2);
        $this->assertSame('sent', $this->queue->find($currentEdit)['status']);
        $this->assertSame('sent', $this->queue->find($currentApproval)['status']);

        $staleEdit = $this->insert($edit);
        $this->peerDb->table('meeting')->where('id', $id)->update(['fasilitas' => '{"extra":"Snack"}']);
        $this->processBatch(1);
        $this->assertSame('cancelled', $this->queue->find($staleEdit)['status']);

        $staleApproval = $this->insert($approval);
        $this->peerDb->table('meeting')->where('id', $id)->update(['nama_keg' => 'Revisi', 'fasilitas' => $booking['fasilitas']]);
        $this->processBatch(1);
        $this->assertSame('cancelled', $this->queue->find($staleApproval)['status']);
    }

    public function testWorkerSuppressesLegacyStatusOnlyEditsButDeliversTheCurrentApprovalAndChanges(): void
    {
        $this->migration->up();
        $meetingId = $this->agendaMeeting('Approved booking', date('Y-m-d', strtotime('tomorrow')), 'pending');
        $this->peerDb->table('meeting')->where('id', $meetingId)->update([
            'pegawai_id' => 1,
            'zoom_join_url' => 'https://us02web.zoom.us/j/11111111111',
        ]);
        $meetings = new MeetingModel($this->queueDb);
        $before = $meetings->find($meetingId);
        $scope = ['meta_meeting_id' => $meetingId];
        $edit = $this->insert([
            'meta_kind' => 'edit_meeting', 'meta_revision' => MeetingNotice::revision($before, 'edit_meeting'),
            'message' => 'New schedule notice',
        ] + $scope);
        $legacyEdit = $this->insert([
            'meta_kind' => 'edit_meeting', 'meta_revision' => MeetingNotice::revision($before, 'meeting_cancelled'),
            'message' => "*[Meetingku]*\nTerdapat edit detail meeting\n\n*Perubahan*:\n• *Waktu*: 08:00 → 09:00",
        ] + $scope);
        $this->peerDb->table('meeting')->where('id', $meetingId)->update(['status' => 'approved']);
        $current = $meetings->find($meetingId);
        $statusOnly = $this->insert([
            'meta_kind' => 'edit_meeting', 'meta_revision' => MeetingNotice::revision($current, 'meeting_cancelled'),
            'message' => "*[Meetingku]*\nTerdapat edit detail meeting\n\n*Perubahan*:\n• *Status*: pending → approved",
        ] + $scope);
        $approval = [
            'meta_kind' => 'meeting_approved', 'meta_revision' => MeetingNotice::revision($current, 'meeting_approved'),
            'meta_pegawai_id' => 1, 'message' => 'Meeting Anda disetujui',
        ] + $scope;
        $oldNumber = $this->insert(['to_number' => '628123457'] + $approval);
        $applicant = $this->insert(['to_number' => '628123456'] + $approval);
        $link = $this->insert([
            'meta_kind' => 'meeting_zoom_link', 'meta_revision' => MeetingNotice::revision($current, 'meeting_zoom_link'),
            'message' => 'Old name should not be sent',
        ] + $scope);
        $seen = [];
        $http = $this->createMock(CURLRequest::class);
        $http->expects($this->exactly(4))->method('request')->willReturnCallback(function ($method, $url, $options) use (&$seen): Response {
            $seen[] = [$options['json']['phone'], $options['json']['message']];

            return $this->response(200, ['code' => 'SUCCESS', 'results' => ['message_id' => 'verified-notice']]);
        });
        Services::injectMock('curlrequest', $http);

        $this->assertSame(6, $this->processBatch(10));
        $this->assertSame([
            [self::GROUP_ID, 'New schedule notice'],
            [self::GROUP_ID, "*[Meetingku]*\nTerdapat edit detail meeting\n\n*Perubahan*:\n• *Waktu*: 08:00 → 09:00"],
            ['628123456@s.whatsapp.net', 'Meeting Anda disetujui'],
            [self::GROUP_ID, MeetingNotice::zoomLinkMessage($current)],
        ], $seen);
        foreach ([$edit, $legacyEdit, $applicant, $link] as $sent) {
            $this->assertSame('sent', $this->queue->find($sent)['status']);
        }
        foreach ([$statusOnly, $oldNumber] as $cancelled) {
            $this->assertSame('cancelled', $this->queue->find($cancelled)['status']);
        }
    }

    public function testWorkerGuardsAutomaticSummariesWithoutBlockingIntentionalManualSends(): void
    {
        $this->migration->up();
        $current = date('Y-m-d');
        $default = '1234@g.us';
        $manualDestination = '5678@g.us';
        $automatic = $this->queue->enqueueDailySummary($current, $default, $current, 'Outdated daily snapshot', false, true);
        $rotated = $this->insert(['meta_kind' => 'daily_summary_auto', 'summary_date' => $current]);
        $expired = $this->insert(['meta_kind' => 'daily_summary_auto', 'summary_date' => '2000-01-01', 'to_number' => $default]);
        $manual = $this->insert(['meta_kind' => 'daily_summary_manual', 'summary_date' => '2000-01-01', 'to_number' => $manualDestination]);
        $legacyBody = "📋 Agenda kegiatan besok\nKamis, 10 Desember 2026\n\nPrivate snapshot";
        $legacy = $this->insert(['message' => $legacyBody]);
        $seen = [];
        $http = $this->createMock(CURLRequest::class);
        $http->expects($this->exactly(2))->method('request')->willReturnCallback(function ($method, $url, $options) use (&$seen): Response {
            $seen[$options['json']['phone']] = $options['json']['message'];

            return $this->response(200, ['code' => 'SUCCESS', 'results' => ['message_id' => 'summary']]);
        });
        Services::injectMock('curlrequest', $http);

        $previous = $_ENV['WA_DAILY_SUMMARY_GROUP_ID'] ?? null;
        $_ENV['WA_DAILY_SUMMARY_GROUP_ID'] = $default;
        try {
            $this->assertSame(5, $this->processBatch(10));
            $this->assertTrue($this->queue->reconcile($legacy, false));
            $this->assertSame(1, $this->processBatch(10));
        } finally {
            if ($previous === null) {
                unset($_ENV['WA_DAILY_SUMMARY_GROUP_ID']);
            } else {
                $_ENV['WA_DAILY_SUMMARY_GROUP_ID'] = $previous;
            }
        }

        $this->assertSame(WaDailySummaryFormatter::format($current, []), $seen[$default]);
        $this->assertSame(WaDailySummaryFormatter::format('2000-01-01', []), $seen[$manualDestination]);
        $this->assertSame('sent', $this->queue->find($automatic)['status']);
        $this->assertSame('sent', $this->queue->find($manual)['status']);
        $this->assertSame('cancelled', $this->queue->find($rotated)['status']);
        $this->assertSame('cancelled', $this->queue->find($expired)['status']);
        $this->assertSame('needs_review', $this->queue->find($legacy)['status']);
        $this->assertTrue($this->queue->cancelUnsentReview($legacy));
        $this->assertSame('cancelled', $this->queue->find($legacy)['status']);
        $this->assertSame($legacyBody, $this->queue->find($legacy)['message']);
    }

    public function testSummaryRejectsMissingAndInvalidExplicitDates(): void
    {
        $summary = new WaDailySummary(service('logger'), service('commands'));

        $this->assertSame(EXIT_ERROR, $summary->run(['date' => null]));
        $this->assertSame(EXIT_ERROR, $summary->run(['date' => '2026-02-29', 'force' => true]));
    }

    public function testSummaryDedupeSurvivesConnectionsAndForcePreservesItsOriginalSemantics(): void
    {
        $day = date('Y-m-d');
        $nextDay = date('Y-m-d', strtotime('tomorrow'));
        $this->queueDb->table('wa_settings')->insert(['key' => 'wa_daily_summary_last_date', 'value' => $day]);
        $sent = $this->insert(['status' => 'sent', 'provider_message_id' => 'legacy-provider-id']);
        $this->migration->up();

        $this->assertTrue($this->queue->hasDailySummary($day));
        $agendaDate = '2026-06-12';
        $this->assertNull($this->queue->enqueueDailySummary($day, self::GROUP_ID, $agendaDate, 'Legacy already queued', false));
        $forced = $this->queue->enqueueDailySummary($day, self::GROUP_ID, $agendaDate, 'Forced legacy resend', true);
        $this->assertNotNull($forced);
        $this->assertSame($agendaDate, $this->peerQueue->find($forced)['summary_date']);
        $this->assertSame('daily_summary_manual', $this->peerQueue->find($forced)['meta_kind']);
        $this->assertNotNull($this->peerQueue->enqueueDailySummary($nextDay, self::GROUP_ID, $agendaDate, 'First run is forced', true));
        $this->assertNull($this->queue->enqueueDailySummary($nextDay, self::GROUP_ID, $agendaDate, 'Scheduled re-run', false));
        $another = $this->queue->enqueueDailySummary($nextDay, self::GROUP_ID, '2026-06-13', 'Another forced run', true);
        $this->assertNotNull($another);
        $this->assertSame('2026-06-13', $this->peerQueue->find($another)['summary_date']);
        $this->assertSame(4, $this->queue->countAll());
        $this->assertSame('legacy-provider-id', $this->queue->find($sent)['provider_message_id']);
        $indexes = array_column($this->queueDb->query('PRAGMA index_list(test_wa_message_queue)')->getResultArray(), 'name');
        $this->assertContains('test_wa_queue_due', $indexes);
        $this->assertContains('test_wa_queue_processing', $indexes);

        $this->migration->down();
        $this->assertSame($nextDay, $this->queueDb->table('wa_settings')->get()->getRowArray()['value']);
        $this->assertSame(4, $this->queue->countAll());
        $this->assertSame('legacy-provider-id', $this->queue->find($sent)['provider_message_id']);
    }

    public function testFailedEnqueueRollsBackReservationSoAnotherSchedulerCanEnqueue(): void
    {
        $this->migration->up();
        $day = date('Y-m-d');
        $agendaDate = '2026-06-12';
        $this->queueDb->query(<<<'SQL'
            CREATE TRIGGER fail_summary_insert BEFORE INSERT ON test_wa_message_queue
            BEGIN SELECT RAISE(ABORT, 'queue unavailable'); END
            SQL);
        try {
            $this->queue->enqueueDailySummary($day, self::GROUP_ID, $agendaDate, 'Rolled back', false);
            $this->fail('Expected queue insertion to fail.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('daily WhatsApp summary', $e->getMessage());
        }
        $this->assertFalse($this->peerQueue->hasDailySummary($day));
        $this->assertSame(0, $this->peerQueue->countAll());
        $this->queueDb->query('DROP TRIGGER fail_summary_insert');
        $this->assertNotNull($this->peerQueue->enqueueDailySummary($day, self::GROUP_ID, $agendaDate, 'Retry', false));
        $this->assertNull($this->queue->enqueueDailySummary($day, self::GROUP_ID, $agendaDate, 'Duplicate', false));
        $this->assertSame(1, $this->queue->countAll());
    }

    private function agendaMeeting(string $name, string $date, string $status = 'approved'): int
    {
        $this->queueDb->table('meeting')->insert([
            'nama_keg' => $name,
            'ruangan_id' => 1,
            'waktu_mulai' => $date . ' 09:00:00',
            'waktu_selesai' => $date . ' 10:00:00',
            'status' => $status,
        ]);

        return (int) $this->queueDb->insertID();
    }

    private function currentEditNotice(): array
    {
        $meetingId = $this->agendaMeeting('Current meeting', date('Y-m-d', strtotime('tomorrow')));
        $meeting = (new MeetingModel($this->queueDb))->find($meetingId);

        return [
            'meta_kind' => 'edit_meeting',
            'meta_meeting_id' => $meetingId,
            'meta_revision' => MeetingNotice::revision($meeting, 'edit_meeting'),
        ];
    }

    private function insert(array $changes = []): int
    {
        return (int) $this->queue->insert($changes + [
            'to_number' => self::GROUP_ID,
            'message' => 'Meeting reminder',
            'status' => 'pending',
            'scheduled_at' => '2026-01-01 09:00:00',
        ]);
    }

    private function processBatch(int $limit): int
    {
        $worker = new WaWorker(service('logger'), service('commands'));
        $client = new GowaClient('https://gowa.example.test', 'test-user', 'test-password', 'Meetingku');

        return (new ReflectionMethod($worker, 'processBatch'))->invoke(
            $worker,
            $limit,
            $this->queue,
            $client,
            new MeetingModel($this->queueDb),
            new RuanganModel($this->queueDb),
            new PegawaiModel($this->queueDb),
        );
    }

    private function response(int $status, array $data = []): Response
    {
        return (new Response(config('App')))->setStatusCode($status)->setBody(json_encode($data, JSON_THROW_ON_ERROR));
    }
}
