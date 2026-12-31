<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;

class AddMeetingOwnershipHistory extends Migration
{
    public function up(): void
    {
        $columns = [
            'created_by' => ['type' => 'INT', 'null' => true],
            'handover_history' => ['type' => 'TEXT', 'null' => true],
        ];
        if (!$this->forge->addColumn('meeting', $columns)) {
            throw new RuntimeException('Could not add meeting ownership history.');
        }
        if (!$this->db->table('meeting')->set('created_by', 'pegawai_id', false)->where('created_by', null)->update()) {
            throw new RuntimeException('Could not preserve existing meeting creators.');
        }
        $this->db->resetDataCache();
    }

    public function down(): void
    {
        $table = $this->db->escapeIdentifiers($this->db->prefixTable('meeting'));
        foreach (['handover_history', 'created_by'] as $name) {
            if (!$this->db->query("ALTER TABLE {$table} DROP COLUMN {$name}")) {
                throw new RuntimeException("Could not remove meeting {$name}.");
            }
        }
        $this->db->resetDataCache();
    }
}
