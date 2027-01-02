<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;

final class DisableMenaraAutoCreation extends Migration
{
    public function up(): void
    {
        if (!$this->db->table('sso_settings')->where('id', 1)->update(['auto_create' => 0, 'provision_unit' => null])) {
            throw new RuntimeException('Gagal menonaktifkan pembuatan akun otomatis Menara.');
        }
    }

    public function down(): void
    {
        // An older scheduler must never regain approval to create users on rollback.
        $this->up();
    }
}
