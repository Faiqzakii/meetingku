<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use DateTimeImmutable;
use RuntimeException;

class KeepWaNotificationsCurrent extends Migration
{
    private const QUEUE = 'wa_message_queue';
    private const INDEX = 'wa_queue_meeting_status';
    private const SUMMARY_PREFIX = '📋 Agenda kegiatan';
    private const BATCH_SIZE = 100;
    private const WEEKDAYS = ['Minggu', 'Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu'];
    private const MONTHS = [1 => 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];

    public function up()
    {
        $this->addSchema();

        if (!$this->db->transBegin()) {
            throw new RuntimeException('Could not start the WhatsApp queue upgrade.');
        }

        $committed = false;
        try {
            $this->backfillSummaryDates();

            $meetingIds = $this->db->table('meeting')->select('id');
            if (!$this->db->table(self::QUEUE)
                ->where('status', 'pending')
                ->where('meta_meeting_id IS NOT NULL')
                ->whereNotIn('meta_meeting_id', $meetingIds)
                ->update(['status' => 'cancelled'])) {
                throw new RuntimeException('Could not cancel orphaned pending WhatsApp messages.');
            }

            $committed = $this->db->transStatus() && $this->db->transCommit();
            if (!$committed) {
                throw new RuntimeException('Could not commit the WhatsApp queue upgrade.');
            }
        } finally {
            if (!$committed) {
                $this->db->transRollback();
            }
        }
    }

    public function down()
    {
        // SQLite Forge rebuilds the table and loses the AUTOINCREMENT sequence.
        $dropped = $this->db->DBDriver === 'SQLite3'
            ? $this->db->query('ALTER TABLE ' . $this->queueIdentifier() . ' DROP COLUMN summary_date')
            : $this->forge->dropColumn(self::QUEUE, 'summary_date');
        if (!$dropped || !$this->forge->dropKey(self::QUEUE, $this->db->prefixTable(self::INDEX), false)) {
            throw new RuntimeException('Could not roll back the WhatsApp queue schema upgrade.');
        }
        $this->db->resetDataCache();
    }

    private function addSchema(): void
    {
        $index = $this->db->prefixTable(self::INDEX);
        if ($this->db->DBDriver === 'Postgre') {
            // CI's PostgreSQL index lookup only sees the public schema.
            $table = $this->queueIdentifier();
            if (!$this->db->query("ALTER TABLE {$table} ADD COLUMN IF NOT EXISTS summary_date DATE")
                || !$this->db->query('CREATE INDEX IF NOT EXISTS ' . $this->db->escapeIdentifiers($index)
                    . " ON {$table} (meta_meeting_id, status)")) {
                throw new RuntimeException('Could not add the WhatsApp queue summary date and meeting index.');
            }
        } else {
            if (!$this->db->fieldExists('summary_date', self::QUEUE)
                && !$this->forge->addColumn(self::QUEUE, ['summary_date' => ['type' => 'DATE', 'null' => true]])) {
                throw new RuntimeException('Could not add the WhatsApp queue summary date.');
            }
            if (!isset($this->db->getIndexData(self::QUEUE)[$index])) {
                $this->forge->addKey(['meta_meeting_id', 'status'], false, false, $index);
                if (!$this->forge->processIndexes(self::QUEUE)) {
                    throw new RuntimeException('Could not add the WhatsApp queue meeting index.');
                }
            }
        }
        $this->db->resetDataCache();
    }

    private function queueIdentifier(): string
    {
        return $this->db->escapeIdentifiers($this->db->prefixTable(self::QUEUE));
    }

    private function backfillSummaryDates(): void
    {
        $lastId = null;
        do {
            $query = $this->db->table(self::QUEUE)->select('id, message')
                ->whereIn('status', ['pending', 'processing', 'needs_review'])
                ->where('meta_kind', null)
                ->where('summary_date', null)
                ->like('message', self::SUMMARY_PREFIX, 'after')
                ->orderBy('id');
            if ($lastId !== null) {
                $query->where('id >', $lastId);
            }
            $result = $query->get(self::BATCH_SIZE);
            if ($result === false) {
                throw new RuntimeException('Could not read legacy WhatsApp summaries.');
            }
            $rows = $result->getResultArray();
            $result->freeResult();
            foreach ($rows as $row) {
                $lastId = $row['id'];
                if (!preg_match('/\A📋 Agenda kegiatan(?: besok| hari ini)?\n/', $row['message'], $header)) {
                    continue;
                }
                $date = $this->readSummaryDate($row['message'], strlen($header[0]), $lastId);
                if (!$this->db->table(self::QUEUE)->where('id', $lastId)->update(['summary_date' => $date])) {
                    throw new RuntimeException("Could not backfill WhatsApp summary date for queue row {$lastId}.");
                }
            }
        } while (count($rows) === self::BATCH_SIZE);
    }

    private function readSummaryDate(string $message, int $offset, int|string $id): string
    {
        if (preg_match('/\G([A-Za-z]+), ([0-9]{1,2}) ([A-Za-z]+) ([0-9]{4})(?:\n|\z)/', $message, $parts, 0, $offset)) {
            [, $weekday, $day, $monthName, $year] = $parts;
            $month = array_search($monthName, self::MONTHS, true);
            if ($month !== false && checkdate($month, (int) $day, (int) $year)) {
                $date = sprintf('%04d-%02d-%02d', $year, $month, $day);
                if ($weekday === self::WEEKDAYS[(int) (new DateTimeImmutable($date . 'T00:00:00Z'))->format('w')]) {
                    return $date;
                }
            }
        }

        throw new RuntimeException("Invalid legacy WhatsApp summary date for queue row {$id}.");
    }
}
