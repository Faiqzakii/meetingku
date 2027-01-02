<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;

final class AddMenaraUnitPolicy extends Migration
{
    private const COLUMNS = [
        'pegawai' => [
            'menara_origin' => "VARCHAR(16) NULL CHECK (menara_origin IN ('unit_link', 'unit_create', 'unlinked'))",
            'unit_suspended' => 'SMALLINT NOT NULL DEFAULT 0 CHECK (unit_suspended IN (0, 1))',
        ],
        'sso_settings' => [
            'unit_auto_link' => 'SMALLINT NOT NULL DEFAULT 0 CHECK (unit_auto_link IN (0, 1))',
            'unit_auto_create' => 'SMALLINT NOT NULL DEFAULT 0 CHECK (unit_auto_create IN (0, 1))',
        ],
    ];

    public function up(): void
    {
        // PostgreSQL field discovery in CI can include columns from another schema.
        $ifMissing = $this->db->DBDriver === 'Postgre' ? 'IF NOT EXISTS ' : '';
        foreach (self::COLUMNS as $table => $columns) {
            $name = $this->db->escapeIdentifiers($this->db->prefixTable($table));
            foreach ($columns as $column => $definition) {
                if ($ifMissing === '' && $this->db->fieldExists($column, $table)) {
                    continue;
                }
                if (!$this->db->query("ALTER TABLE {$name} ADD COLUMN {$ifMissing}{$column} {$definition}")) {
                    throw new RuntimeException("Gagal menambahkan kolom {$column}.");
                }
            }
        }
        $this->db->resetDataCache();
    }

    public function down(): void
    {
        if ($this->db->table('sso_settings')->where('unit_auto_link !=', 0)->orWhere('unit_auto_create !=', 0)->countAllResults() > 0) {
            throw new RuntimeException('Rollback dibatalkan. Nonaktifkan otomatisasi unit Menara terlebih dahulu.');
        }
        if ($this->db->table('pegawai')->select('id')->whereIn('menara_origin', ['unit_link', 'unit_create'])->get(1)->getRowArray() !== null) {
            throw new RuntimeException('Rollback dibatalkan. Masih ada akun yang dikelola melalui unit Menara.');
        }

        // Native DROP COLUMN retains SQLite foreign keys and AUTOINCREMENT history.
        foreach (self::COLUMNS as $table => $columns) {
            $name = $this->db->escapeIdentifiers($this->db->prefixTable($table));
            foreach (array_keys($columns) as $column) {
                if (!$this->db->query("ALTER TABLE {$name} DROP COLUMN {$column}")) {
                    throw new RuntimeException("Gagal menghapus kolom {$column}.");
                }
            }
        }
        $this->db->resetDataCache();
    }
}
