<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;

class AddWaNoticeProvenance extends Migration
{
    private const QUEUE = 'wa_message_queue';
    private const FIELDS = [
        'meta_pegawai_id' => ['type' => 'BIGINT', 'null' => true],
        'meta_revision' => ['type' => 'VARCHAR', 'constraint' => 64, 'null' => true],
    ];

    public function up()
    {
        if ($this->db->DBDriver === 'Postgre') {
            // CI's fieldExists does not limit PostgreSQL discovery to the current schema.
            $table = $this->queueIdentifier();
            if (!$this->db->query("ALTER TABLE {$table} ADD COLUMN IF NOT EXISTS meta_pegawai_id BIGINT,"
                . ' ADD COLUMN IF NOT EXISTS meta_revision VARCHAR(64)')) {
                throw new RuntimeException('Could not add WhatsApp queue notice provenance.');
            }
            $this->db->resetDataCache();

            return;
        }

        foreach (self::FIELDS as $column => $definition) {
            if (!$this->db->fieldExists($column, self::QUEUE)
                && !$this->forge->addColumn(self::QUEUE, [$column => $definition])) {
                throw new RuntimeException("Could not add WhatsApp queue column {$column}.");
            }
        }
        $this->db->resetDataCache();
    }

    public function down()
    {
        foreach (array_keys(self::FIELDS) as $column) {
            if ($this->db->DBDriver === 'SQLite3') {
                // Avoid a Forge rebuild that would reset SQLite's AUTOINCREMENT history.
                $dropped = $this->db->query('ALTER TABLE ' . $this->queueIdentifier() . " DROP COLUMN {$column}");
            } else {
                $dropped = $this->forge->dropColumn(self::QUEUE, $column);
            }
            if (!$dropped) {
                throw new RuntimeException("Could not drop WhatsApp queue column {$column}.");
            }
        }
        $this->db->resetDataCache();
    }

    private function queueIdentifier(): string
    {
        return $this->db->escapeIdentifiers($this->db->prefixTable(self::QUEUE));
    }
}
