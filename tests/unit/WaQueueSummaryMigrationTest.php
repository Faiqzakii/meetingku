<?php

use App\Database\Migrations\KeepWaNotificationsCurrent;
use CodeIgniter\Database\SQLite3\Connection;
use CodeIgniter\Database\SQLite3\Forge;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * @internal
 */
final class WaQueueSummaryMigrationTest extends CIUnitTestCase
{
    private const STANDARD = "📋 Agenda kegiatan besok\nKamis, 10 Desember 2026\n\n1. 09:00-10:00 — Rapat\n   📍 Aula";
    private const FORCED = "📋 Agenda kegiatan besok\nKamis, 29 Februari 2024\n\nTidak ada kegiatan terjadwal besok.";
    private const OLDER = "📋 Agenda kegiatan hari ini\nJumat, 22 Mei 2026\n\nTidak ada kegiatan terjadwal hari ini.";
    private const NEUTRAL = "📋 Agenda kegiatan\nJumat, 11 Desember 2026\n\nTidak ada kegiatan terjadwal.";
    private const MALFORMED = "📋 Agenda kegiatan besok\nKamis, 29 Februari 2026\n\nPrivate meeting payload";

    private KeepWaNotificationsCurrent $migration;

    protected function setUp(): void
    {
        parent::setUp();
        if (!extension_loaded('sqlite3')) {
            $this->markTestSkipped('The SQLite3 PHP extension is required for queue migration tests.');
        }

        $this->db = new Connection(['database' => ':memory:', 'DBPrefix' => 'test_', 'DBDebug' => true]);
        require_once APPPATH . 'Database/Migrations/2026-12-09-000001_KeepWaNotificationsCurrent.php';
        $this->migration = new KeepWaNotificationsCurrent(new Forge($this->db));
        $this->db->query(<<<'SQL'
            CREATE TABLE test_wa_message_queue (
                id INTEGER PRIMARY KEY AUTOINCREMENT, to_number VARCHAR(32) NOT NULL, message TEXT NOT NULL,
                meta_kind VARCHAR(32), meta_meeting_id BIGINT, status VARCHAR(20) NOT NULL DEFAULT 'pending',
                attempts INTEGER NOT NULL DEFAULT 0, max_attempts INTEGER NOT NULL DEFAULT 3,
                scheduled_at TIMESTAMP, processing_at TIMESTAMP, sent_at TIMESTAMP, failed_at TIMESTAMP,
                last_error TEXT, provider_message_id VARCHAR(128), created_at TIMESTAMP, updated_at TIMESTAMP,
                claim_token VARCHAR(32)
            )
            SQL);
        $this->db->query('CREATE INDEX test_wa_queue_due ON test_wa_message_queue (status, scheduled_at, id)');
        $this->db->query('CREATE TABLE test_meeting (id INTEGER PRIMARY KEY)');
        $this->db->query('CREATE TABLE test_wa_daily_summary_runs (send_day DATE PRIMARY KEY, queue_id BIGINT)');
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            $this->db->close();
        }
        parent::tearDown();
    }

    public function testBackfillsAgendaDatesAndCancelsOnlyPendingOrphans(): void
    {
        $this->db->table('meeting')->insert(['id' => 7]);
        $standard = $this->enqueue(['message' => self::STANDARD]);
        $forced = $this->enqueue([
            'message' => self::FORCED, 'to_number' => '120363012345678902@g.us', 'attempts' => 2,
            'scheduled_at' => '2026-12-10 07:00:00', 'last_error' => 'retry later',
        ]);
        $processing = $this->enqueue([
            'message' => self::OLDER, 'status' => 'processing', 'attempts' => 1,
            'claim_token' => 'active-claim', 'processing_at' => '2026-05-22 07:00:00',
        ]);
        $review = $this->enqueue([
            'message' => self::STANDARD, 'status' => 'needs_review', 'attempts' => 1,
            'processing_at' => '2026-12-09 07:00:00', 'last_error' => 'delivery outcome unknown',
        ]);
        $this->enqueue(['meta_kind' => 'new_meeting', 'meta_meeting_id' => 7, 'message' => self::MALFORMED]);
        $this->enqueue(['message' => "📋 Agenda kegiatan besok!\nThis is an ordinary message."]);
        $this->enqueue(['message' => "📋 Agenda kegiatan besok\r\nThis is an ordinary message."]);
        $orphan = $this->enqueue(['meta_kind' => 'new_meeting', 'meta_meeting_id' => 99, 'attempts' => 1]);
        $untypedOrphan = $this->enqueue(['meta_meeting_id' => 99]);
        $this->enqueue(['meta_kind' => 'new_meeting', 'meta_meeting_id' => 99, 'status' => 'processing']);
        $this->enqueue(['meta_meeting_id' => 99, 'status' => 'needs_review', 'last_error' => 'delivery outcome unknown']);
        $this->enqueue([
            'message' => self::STANDARD, 'meta_meeting_id' => 99, 'status' => 'sent',
            'provider_message_id' => 'sent-provider-id', 'sent_at' => '2026-12-09 07:00:00',
        ]);
        $this->enqueue(['message' => self::MALFORMED, 'meta_meeting_id' => 99, 'status' => 'failed']);
        $this->enqueue(['message' => self::MALFORMED, 'meta_meeting_id' => 99, 'status' => 'cancelled']);
        $lastUsedId = $this->enqueue(['id' => 900]);
        $this->db->table('wa_message_queue')->where('id', $lastUsedId)->delete();

        $runs = $this->db->table('wa_daily_summary_runs');
        $runs->insert(['send_day' => '2026-12-09', 'queue_id' => $standard]);
        $runs->insert(['send_day' => '2026-12-08', 'queue_id' => 0]);
        $reservations = $runs->orderBy('send_day')->get()->getResultArray();
        $expected = $this->queueRows();
        $expected[$orphan]['status'] = 'cancelled';
        $expected[$untypedOrphan]['status'] = 'cancelled';
        $dates = [$standard => '2026-12-10', $forced => '2024-02-29', $processing => '2026-05-22', $review => '2026-12-10'];

        $this->migration->up();

        $columns = array_column($this->db->getFieldData('wa_message_queue'), null, 'name');
        $this->assertSame('DATE', $columns['summary_date']->type);
        $this->assertTrue($columns['summary_date']->nullable);
        $indexes = $this->db->getIndexData('wa_message_queue');
        $this->assertSame(['meta_meeting_id', 'status'], $indexes['test_wa_queue_meeting_status']->fields);
        $this->assertSame('INDEX', $indexes['test_wa_queue_meeting_status']->type);
        $upgraded = $expected;
        foreach ($upgraded as $id => &$row) {
            $row['summary_date'] = $dates[$id] ?? null;
        }
        unset($row);
        $this->assertSame($upgraded, $this->queueRows());
        $this->assertSame($reservations, $runs->orderBy('send_day')->get()->getResultArray());

        $this->migration->down();

        $this->assertFalse($this->db->fieldExists('summary_date', 'wa_message_queue'));
        $indexes = $this->db->getIndexData('wa_message_queue');
        $this->assertArrayNotHasKey('test_wa_queue_meeting_status', $indexes);
        $this->assertSame(['status', 'scheduled_at', 'id'], $indexes['test_wa_queue_due']->fields);
        $this->assertSame($expected, $this->queueRows());
        $this->assertSame($reservations, $runs->orderBy('send_day')->get()->getResultArray());
        $neutral = $this->enqueue(['message' => self::NEUTRAL]);
        $this->assertGreaterThan($lastUsedId, $neutral);
        $neutralSnapshot = $this->queueRows()[$neutral] + ['summary_date' => '2026-12-11'];
        $this->migration->up();
        $this->assertSame($upgraded + [$neutral => $neutralSnapshot], $this->queueRows());
    }

    public function testMalformedSummaryRollsBackDataAndCanBeRetriedWithExistingSchema(): void
    {
        $fixture = ['to_number' => '120363012345678901@g.us', 'message' => self::STANDARD];
        $queue = $this->db->table('wa_message_queue');
        $queue->insertBatch(array_fill(0, 105, $fixture));
        $malformed = $this->enqueue(['message' => self::MALFORMED]);

        try {
            $this->migration->up();
            $this->fail('The pending legacy summary has an invalid calendar date.');
        } catch (RuntimeException $error) {
            $this->assertSame("Invalid legacy WhatsApp summary date for queue row {$malformed}.", $error->getMessage());
        }

        $this->assertSame(106, $queue->where('summary_date', null)->countAllResults());
        $queue->where('id', $malformed)->update(['message' => self::FORCED]);
        $this->migration->up();

        $this->assertSame(105, $queue->where('summary_date', '2026-12-10')->countAllResults());
        $this->assertSame('2024-02-29', $queue->where('id', $malformed)->get()->getRowArray()['summary_date']);
    }

    private function enqueue(array $fields): int
    {
        $this->db->table('wa_message_queue')->insert($fields + [
            'to_number' => '120363012345678901@g.us', 'message' => 'Queued notification snapshot',
        ]);

        return (int) $this->db->insertID();
    }

    private function queueRows(): array
    {
        return array_column($this->db->table('wa_message_queue')->orderBy('id')->get()->getResultArray(), null, 'id');
    }
}
