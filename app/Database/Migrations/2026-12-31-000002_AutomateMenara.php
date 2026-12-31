<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;

final class AutomateMenara extends Migration
{
    public function up(): void
    {
        if (!$this->forge->addColumn('pegawai', [
            'sso_only' => ['type' => 'SMALLINT', 'default' => 0, 'null' => false],
            'admin_suspended' => ['type' => 'SMALLINT', 'default' => 0, 'null' => false],
            'access_version' => ['type' => 'BIGINT', 'default' => 0, 'null' => false],
        ])) {
            throw new RuntimeException('Gagal menyiapkan mode akun SSO.');
        }
        if (!$this->forge->addColumn('menara_pegawai', [
            'unit_code' => ['type' => 'VARCHAR', 'constraint' => 64, 'null' => true],
        ])) {
            throw new RuntimeException('Gagal menyimpan unit pegawai Menara.');
        }
        if (!$this->forge->addColumn('menara_sync', [
            'requested_at' => ['type' => 'DATETIME', 'null' => true],
        ])) {
            throw new RuntimeException('Gagal menyiapkan permintaan sinkronisasi Menara.');
        }
        if (!$this->forge->addColumn('sso_settings', [
            'auto_create' => ['type' => 'SMALLINT', 'default' => 0, 'null' => false],
            'sync_identity' => ['type' => 'SMALLINT', 'default' => 0, 'null' => false],
            'provision_unit' => ['type' => 'VARCHAR', 'constraint' => 64, 'null' => true],
        ])) {
            throw new RuntimeException('Gagal menyiapkan otomatisasi akun Menara.');
        }

        $this->forge->addField([
            'id' => ['type' => 'INT', 'auto_increment' => true],
            'kind' => ['type' => 'VARCHAR', 'constraint' => 16],
            'status' => ['type' => 'VARCHAR', 'constraint' => 16],
            'started_at' => ['type' => 'DATETIME'],
            'finished_at' => ['type' => 'DATETIME', 'null' => true],
            'message' => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true],
        ]);
        $this->forge->addPrimaryKey('id');
        $attributes = $this->db->DBDriver === 'MySQLi' ? ['ENGINE' => 'InnoDB'] : [];
        if (!$this->forge->createTable('menara_sync_runs', false, $attributes)) {
            throw new RuntimeException('Gagal membuat riwayat sinkronisasi Menara.');
        }
        $this->db->resetDataCache();
    }

    public function down(): void
    {
        if ($this->db->table('pegawai')->where(['is_admin' => true, 'admin_suspended' => 1])->countAllResults() > 0) {
            throw new RuntimeException('Rollback dibatalkan. Lepas atau konfirmasi ulang semua hak admin yang ditangguhkan terlebih dahulu.');
        }
        if (!$this->forge->dropTable('menara_sync_runs')) {
            throw new RuntimeException('Gagal menghapus riwayat sinkronisasi Menara.');
        }
        foreach ([
            'sso_settings' => ['provision_unit', 'auto_create', 'sync_identity'],
            'menara_sync' => ['requested_at'],
            'menara_pegawai' => ['unit_code'],
            'pegawai' => ['admin_suspended', 'access_version', 'sso_only'],
        ] as $table => $columns) {
            $name = $this->db->escapeIdentifiers($this->db->prefixTable($table));
            foreach ($columns as $column) {
                if (!$this->db->query("ALTER TABLE {$name} DROP COLUMN {$column}")) {
                    throw new RuntimeException("Gagal menghapus kolom {$column}.");
                }
            }
        }
        $this->db->resetDataCache();
    }
}
