<?php

use App\Models\MeetingModel;
use App\Models\WaMessageQueueModel;
use CodeIgniter\Database\SQLite3\Connection;
use CodeIgniter\Test\CIUnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/** @internal */
final class MeetingDeletionQueueTest extends CIUnitTestCase
{
    private const ZOOM_ID = '12345678901';
    private const ZOOM_START_URL = 'https://zoom.example.test/s/12345678901';

    private ?Connection $fixtureDb = null;
    private MeetingModel $meetings;
    private WaMessageQueueModel $queue;

    protected function setUp(): void
    {
        parent::setUp();
        if (!extension_loaded('sqlite3')) {
            $this->markTestSkipped('SQLite3 is required for meeting deletion integration tests.');
        }

        $this->fixtureDb = new Connection(['database' => ':memory:', 'DBPrefix' => 'test_', 'DBDebug' => true]);
        $this->meetings = new MeetingModel($this->fixtureDb);
        $this->queue = new WaMessageQueueModel($this->fixtureDb);
        $this->fixtureDb->query(<<<'SQL'
            CREATE TABLE test_meeting (
                id INTEGER PRIMARY KEY AUTOINCREMENT, nama_keg TEXT NOT NULL, jumlah_peserta INTEGER NOT NULL,
                status TEXT NOT NULL, zoom_meeting_id TEXT, zoom_source_meeting_id INTEGER, zoom_join_url TEXT,
                zoom_start_url TEXT, created_at TEXT, updated_at TEXT
            )
            SQL);
        $this->fixtureDb->query(<<<'SQL'
            CREATE TABLE test_wa_message_queue (
                id INTEGER PRIMARY KEY AUTOINCREMENT, to_number TEXT NOT NULL, message TEXT NOT NULL,
                meta_kind TEXT, meta_meeting_id INTEGER, status TEXT NOT NULL DEFAULT 'pending',
                attempts INTEGER NOT NULL DEFAULT 0, max_attempts INTEGER NOT NULL DEFAULT 3,
                scheduled_at TEXT, processing_at TEXT, sent_at TEXT, failed_at TEXT, last_error TEXT,
                provider_message_id TEXT, claim_token TEXT, created_at TEXT, updated_at TEXT
            )
            SQL);
    }

    protected function tearDown(): void
    {
        $this->fixtureDb?->close();
        parent::tearDown();
    }

    public function testHardDeleteCancelsOnlyLinkedPendingNotificationsAndPreservesHistory(): void
    {
        $meeting = $this->insertMeeting();
        $other = $this->insertMeeting();
        $pending = [
            $this->insertNotification($meeting['id']),
            $this->insertNotification($meeting['id'], ['meta_kind' => null, 'scheduled_at' => '2099-01-01 09:00:00']),
            $this->insertNotification($meeting['id'], [
                'meta_kind' => 'edit_meeting', 'attempts' => 1, 'last_error' => 'Provider busy',
                'scheduled_at' => '2099-01-01 09:01:00',
            ]),
        ];
        $untouched = [
            $this->insertNotification($meeting['id'], [
                'status' => 'sent', 'sent_at' => '2026-01-01 09:00:01', 'provider_message_id' => 'provider-id',
            ]),
            $this->insertNotification($meeting['id'], [
                'status' => 'failed', 'attempts' => 3, 'failed_at' => '2026-01-01 09:00:02', 'last_error' => 'Rejected',
            ]),
            $this->insertNotification($meeting['id'], [
                'status' => 'processing', 'processing_at' => '2026-01-01 09:00:03', 'claim_token' => str_repeat('a', 32),
            ]),
            $this->insertNotification($meeting['id'], ['status' => 'needs_review', 'last_error' => 'Outcome unknown']),
            $this->insertNotification($meeting['id'], ['status' => 'cancelled']),
            $this->insertNotification(null),
            $this->insertNotification($other['id']),
        ];

        $this->assertTrue($this->detach($meeting));
        $this->assertNull($this->meetings->find($meeting['id']));

        foreach ($pending as $before) {
            $after = $this->queue->find($before['id']);
            $this->assertNotNull($after);
            $before['status'] = 'cancelled';
            unset($before['updated_at'], $after['updated_at']);
            $this->assertSame($before, $after);
        }
        foreach ($untouched as $before) {
            $this->assertSame($before, $this->queue->find($before['id']));
        }
    }

    public function testDeletingSharedZoomRootTransfersHostAccessAndKeepsSiblingNotification(): void
    {
        [$root, $next, $sibling] = $this->insertSharedZoomBookings();
        $rootNotification = $this->insertNotification($root['id']);
        $nextNotification = $this->insertNotification($next['id']);

        $this->assertTrue($this->detach($root));

        $this->assertNull($this->meetings->find($root['id']));
        $newRoot = $this->meetings->find($next['id']);
        $this->assertNull($newRoot['zoom_source_meeting_id']);
        $this->assertSame(self::ZOOM_START_URL, $newRoot['zoom_start_url']);
        $this->assertSame($next['id'], $this->meetings->find($sibling['id'])['zoom_source_meeting_id']);
        $this->assertSame('cancelled', $this->queue->find($rootNotification['id'])['status']);
        $this->assertSame($nextNotification, $this->queue->find($nextNotification['id']));
    }

    public static function bookingTypes(): array
    {
        return ['non-Zoom' => [false], 'shared Zoom root' => [true]];
    }

    #[DataProvider('bookingTypes')]
    public function testQueueCancellationFailureRollsBackDeletionAndZoomTransfer(bool $withZoom): void
    {
        $bookings = $withZoom ? $this->insertSharedZoomBookings() : [$this->insertMeeting()];
        $notification = $this->insertNotification($bookings[0]['id']);
        $this->fixtureDb->query(<<<'SQL'
            CREATE TRIGGER reject_queue_cancellation BEFORE UPDATE OF status ON test_wa_message_queue
            WHEN NEW.status = 'cancelled' BEGIN SELECT RAISE(ABORT, 'queue cancellation rejected'); END
            SQL);

        try {
            $this->detach($bookings[0]);
            $this->fail('Expected queue cancellation to fail.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('queue', $e->getMessage());
        }

        foreach ($bookings as $before) {
            $this->assertSame($before, $this->meetings->find($before['id']));
        }
        $this->assertSame($notification, $this->queue->find($notification['id']));
    }

    #[DataProvider('bookingTypes')]
    public function testReplacementUpdatesMeetingWithoutCancellingPendingNotifications(bool $withZoom): void
    {
        $meeting = $withZoom ? $this->insertSharedZoomBookings()[0] : $this->insertMeeting();
        $notification = $this->insertNotification($meeting['id']);

        $this->assertTrue($this->detach($meeting, [
            'status' => 'cancelled', 'zoom_meeting_id' => null, 'zoom_join_url' => null, 'zoom_start_url' => null,
        ]));

        $updated = $this->meetings->find($meeting['id']);
        $this->assertNotNull($updated);
        $this->assertSame('cancelled', $updated['status']);
        $this->assertNull($updated['zoom_meeting_id']);
        $this->assertSame($notification, $this->queue->find($notification['id']));
    }

    private function detach(array $meeting, ?array $replacement = null): bool
    {
        return $this->meetings->withZoomWrite(
            $meeting,
            null,
            fn (): bool => $this->meetings->detachZoomBooking($meeting, $replacement),
        );
    }

    private function insertSharedZoomBookings(): array
    {
        $zoom = ['zoom_meeting_id' => self::ZOOM_ID, 'zoom_join_url' => 'https://zoom.example.test/j/12345678901'];
        $root = $this->insertMeeting($zoom + ['zoom_start_url' => self::ZOOM_START_URL]);
        $child = $zoom + ['zoom_source_meeting_id' => $root['id']];

        return [$root, $this->insertMeeting($child), $this->insertMeeting($child)];
    }

    private function insertMeeting(array $changes = []): array
    {
        $id = $this->meetings->insert($changes + ['nama_keg' => 'Meeting reminder', 'jumlah_peserta' => 2, 'status' => 'approved']);
        $this->assertNotFalse($id);

        return $this->meetings->find($id);
    }

    private function insertNotification(?int $meetingId, array $changes = []): array
    {
        $this->assertTrue($this->fixtureDb->table('wa_message_queue')->insert($changes + [
            'to_number' => '620000000001', 'message' => 'Meeting reminder for 09:00',
            'meta_kind' => 'new_meeting', 'meta_meeting_id' => $meetingId, 'scheduled_at' => '2026-01-01 09:00:00',
            'created_at' => '2026-01-01 08:59:00', 'updated_at' => '2026-01-01 08:59:00',
        ]));

        return $this->queue->find($this->fixtureDb->insertID());
    }
}
