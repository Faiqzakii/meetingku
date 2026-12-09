<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;

class CreateZoomOperations extends Migration
{
    public function up()
    {
        $this->forge->addField([
            'id' => ['type' => 'BIGINT', 'auto_increment' => true],
            'operation_key' => ['type' => 'VARCHAR', 'constraint' => 32],
            'action' => ['type' => 'VARCHAR', 'constraint' => 8],
            'meeting_id' => ['type' => 'INT'],
            'zoom_id' => ['type' => 'VARCHAR', 'constraint' => 15, 'null' => true],
            'marker' => ['type' => 'CHAR', 'constraint' => 32, 'null' => true],
            'last_error' => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true],
            'created_at' => ['type' => 'DATETIME'],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey('operation_key');
        if (!$this->forge->createTable('zoom_operations', true)) {
            throw new RuntimeException('Could not create the Zoom operations table.');
        }
    }

    public function down()
    {
        if (!$this->forge->dropTable('zoom_operations', true)) {
            throw new RuntimeException('Could not drop the Zoom operations table.');
        }
    }
}
