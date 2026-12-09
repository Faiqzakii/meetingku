<?php

use App\Commands\WaQueueHold;
use CodeIgniter\CLI\Commands;
use CodeIgniter\Config\Factories;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\StreamFilterTrait;
use Config\Database;
use Psr\Log\NullLogger;

/** @internal */
final class WaQueueHoldTest extends CIUnitTestCase
{
    use StreamFilterTrait;

    public function testHoldsOnlyRestoredPendingAndProcessingRowsAndPreservesDeliveryEvidence(): void
    {
        if (!extension_loaded('sqlite3')) {
            $this->markTestSkipped('SQLite3 is required for the queue hold fixture.');
        }

        $config = new class extends Database {
            public array $queueHoldFixture = [
                'DBDriver' => 'SQLite3', 'database' => ':memory:', 'DBPrefix' => 'test_', 'DBDebug' => true,
            ];
        };
        Factories::injectMock('config', Database::class, $config);
        $db = Database::connect('queueHoldFixture');
        try {
            $db->query('CREATE TABLE test_wa_message_queue (id INTEGER PRIMARY KEY, status TEXT, claim_token TEXT,
                last_error TEXT, processing_at TEXT, provider_message_id TEXT)');
            $db->query(<<<'SQL'
                INSERT INTO test_wa_message_queue VALUES
                    (1, 'pending', NULL, NULL, NULL, NULL),
                    (2, 'processing', 'active-claim', 'read timeout', '2026-12-09 13:00:00', 'provider-2'),
                    (3, 'needs_review', NULL, 'original review', NULL, NULL),
                    (4, 'sent', NULL, NULL, '2026-12-09 12:00:00', 'provider-4'),
                    (5, 'failed', NULL, 'rejected', NULL, NULL),
                    (6, 'cancelled', NULL, NULL, NULL, NULL)
                SQL);
            $command = new WaQueueHold(new NullLogger(), new Commands(new NullLogger()));
            $this->assertSame(EXIT_SUCCESS, $command->run(['group' => 'queueHoldFixture']), $this->getStreamFilterBuffer());
            $this->assertStringContainsString('Held 2 WhatsApp queue rows', $this->getStreamFilterBuffer());
            $rows = $db->table('wa_message_queue')->orderBy('id')->get()->getResultArray();
            $this->assertSame(['needs_review', 'needs_review', 'needs_review', 'sent', 'failed', 'cancelled'], array_column($rows, 'status'));
            $this->assertSame(WaQueueHold::PENDING_REASON, $rows[0]['last_error']);
            $this->assertSame(WaQueueHold::PROCESSING_REASON . "\nPrevious error: read timeout", $rows[1]['last_error']);
            $this->assertSame('original review', $rows[2]['last_error']);
            $this->assertNull($rows[1]['claim_token']);
            $this->assertSame('2026-12-09 13:00:00', $rows[1]['processing_at']);
            $this->assertSame('provider-2', $rows[1]['provider_message_id']);
            $this->assertSame('provider-4', $rows[3]['provider_message_id']);

            $this->resetStreamFilterBuffer();
            $this->assertSame(EXIT_SUCCESS, $command->run(['group' => 'queueHoldFixture']));
            $this->assertStringContainsString('Held 0 WhatsApp queue rows', $this->getStreamFilterBuffer());
            $this->assertSame($rows, $db->table('wa_message_queue')->orderBy('id')->get()->getResultArray());
        } finally {
            $db->close();
        }
    }
}
