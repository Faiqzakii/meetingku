<?php

use App\Commands\WaDailySummary;
use App\Commands\WaWorker;
use App\Database\Migrations\HardenWaQueue;
use App\Libraries\GowaClient;
use App\Libraries\WaDailySummaryFormatter;
use App\Models\MeetingModel;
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
    private Connection $queueDb;
    private Connection $peerDb;
    private HardenWaQueue $migration;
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

        require_once APPPATH . 'Database/Migrations/2026-11-24-000002_HardenWaQueue.php';
        $this->migration = new HardenWaQueue(new Forge($this->queueDb));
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
        $this->queueDb->query('CREATE TABLE test_ruangan (id INTEGER PRIMARY KEY, nama_ruangan TEXT)');
        $this->queueDb->query('INSERT INTO test_ruangan VALUES (1, \'Ruang Rapat\')');
        $this->queueDb->query(<<<'SQL'
            CREATE TABLE test_meeting (
                id INTEGER PRIMARY KEY, nama_keg TEXT, ruangan_id INTEGER,
                waktu_mulai TIMESTAMP, waktu_selesai TIMESTAMP, status VARCHAR(20)
            )
            SQL);
    }

    protected function tearDown(): void
    {
        if ($this->path !== null) {
            $this->peerDb->close();
            $this->queueDb->close();
            unlink($this->path);
        }
        parent::tearDown();
    }

    public function testWorkerSendsOnlyAfterCommitAndDoesNotClaimTheRestOfItsBatch(): void
    {
        $this->migration->up();
        $first = $this->insert(['message' => 'First']);
        $second = $this->insert(['message' => 'Second']);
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
        $retry = $this->insert();
        $final = $this->insert(['attempts' => 2]);
        $uncertain = $this->insert();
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
        $first = $this->insert();
        $second = $this->insert();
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
        $existing = $this->insert([
            'meta_meeting_id' => $this->agendaMeeting('Current meeting', '2026-06-12'),
            'message' => 'Current meeting notice',
        ]);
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
        $id = $this->insert(['summary_date' => $date, 'message' => 'Stale agenda']);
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

        return (new ReflectionMethod($worker, 'processBatch'))->invoke($worker, $limit, $this->queue, $client, new MeetingModel($this->queueDb));
    }

    private function response(int $status, array $data = []): Response
    {
        return (new Response(config('App')))->setStatusCode($status)->setBody(json_encode($data, JSON_THROW_ON_ERROR));
    }
}
