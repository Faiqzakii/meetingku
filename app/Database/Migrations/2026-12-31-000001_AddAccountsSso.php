<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;

class AddAccountsSso extends Migration
{
    public function up(): void
    {
        $identity = ['type' => match ($this->db->DBDriver) {
            'MySQLi' => 'VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin',
            'Postgre' => 'VARCHAR(128) COLLATE "C"',
            default => 'VARCHAR(128)',
        }];
        $flag = ['type' => 'SMALLINT', 'default' => 0];
        $date = ['type' => 'DATETIME', 'null' => true];
        $account = ['type' => 'INT', 'null' => true];
        $id = ['type' => 'INT'];
        $audit = [
            'id' => $id + ['auto_increment' => true],
            'pegawai_id' => $account,
            'created_at' => ['type' => 'DATETIME'],
        ];

        $table = $this->db->escapeIdentifiers($this->db->prefixTable('pegawai'));
        $index = $this->db->escapeIdentifiers($this->db->prefixTable('pegawai_menara_unique'));
        if (!$this->forge->addColumn('pegawai', ['menara_id' => $identity + ['null' => true]])
            || !$this->forge->addColumn('pegawai', ['is_active' => ['type' => 'SMALLINT', 'default' => 1, 'null' => false]])
            || !$this->db->query("CREATE UNIQUE INDEX {$index} ON {$table} (menara_id)")) {
            throw new RuntimeException('Gagal menyiapkan tautan Accounts pada pegawai.');
        }

        $this->forge->addKey('nip');
        $this->create('menara_pegawai', [
            'menara_id' => $identity,
            'nip' => ['type' => 'VARCHAR', 'constraint' => 18, 'null' => true],
            'nama' => ['type' => 'VARCHAR', 'constraint' => 100, 'null' => true],
            'status' => ['type' => 'VARCHAR', 'constraint' => 32, 'null' => true],
            'deleted' => $flag,
        ], 'menara_id');
        $this->create('menara_sync', [
            'id' => $id,
            'cursor' => ['type' => 'TEXT', 'null' => true],
            'revision' => ['type' => 'BIGINT', 'default' => 0],
            'last_sync_at' => $date,
            'last_snapshot_at' => $date,
        ]);
        $this->create('sso_settings', [
            'id' => $id,
            'enabled' => $flag,
            'emergency_pegawai_id' => $account,
        ]);
        $this->create('auth_logs', $audit + [
            'event' => ['type' => 'VARCHAR', 'constraint' => 64],
        ]);
        $this->create('menara_conflicts', $audit + [
            'menara_id' => $identity + ['null' => true],
            'reason' => ['type' => 'VARCHAR', 'constraint' => 128],
        ]);
        if (!$this->db->table('menara_sync')->insert(['id' => 1])
            || !$this->db->table('sso_settings')->insert(['id' => 1])) {
            throw new RuntimeException('Gagal menyimpan pengaturan awal Accounts.');
        }
        $this->db->resetDataCache();
    }

    private function create(string $name, array $fields, string $primary = 'id'): void
    {
        $this->forge->addField($fields);
        $this->forge->addPrimaryKey($primary);
        $attributes = $this->db->DBDriver === 'MySQLi' ? ['ENGINE' => 'InnoDB'] : [];
        if (!$this->forge->createTable($name, false, $attributes)) {
            throw new RuntimeException("Gagal membuat tabel {$name}.");
        }
    }

    public function down(): void
    {
        $table = $this->db->escapeIdentifiers($this->db->prefixTable('pegawai'));
        $index = $this->db->escapeIdentifiers($this->db->prefixTable('pegawai_menara_unique'));
        $on = $this->db->DBDriver === 'MySQLi' ? " ON {$table}" : '';
        // Native DROP COLUMN preserves SQLite's foreign keys and original AUTOINCREMENT sequence.
        if (!$this->db->query("DROP INDEX {$index}{$on}")
            || !$this->db->query("ALTER TABLE {$table} DROP COLUMN menara_id")
            || !$this->db->query("ALTER TABLE {$table} DROP COLUMN is_active")) {
            throw new RuntimeException('Gagal melepas tautan Accounts.');
        }
        foreach (['menara_conflicts', 'auth_logs', 'sso_settings', 'menara_sync', 'menara_pegawai'] as $name) {
            if (!$this->forge->dropTable($name)) {
                throw new RuntimeException("Gagal menghapus tabel {$name}.");
            }
        }
        $this->db->resetDataCache();
    }
}
