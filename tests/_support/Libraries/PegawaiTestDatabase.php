<?php

namespace Tests\Support\Libraries;

use App\Database\Migrations\AddAccountsSso;
use App\Database\Migrations\AddMenaraUnitPolicy;
use App\Database\Migrations\AutomateMenara;
use CodeIgniter\Config\Factories;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\SQLite3\Forge;
use Config\Database;

final class PegawaiTestDatabase
{
    public static function create(): BaseConnection
    {
        $config = new class extends Database {
            public array $tests = [
                'DBDriver' => 'SQLite3',
                'database' => ':memory:',
                'DBDebug' => true,
                'foreignKeys' => true,
            ];
        };
        $config->defaultGroup = 'tests';
        Factories::injectMock('config', Database::class, $config);
        $db = Database::connect('tests');
        $db->query(<<<'SQL'
            CREATE TABLE pegawai (
                id INTEGER PRIMARY KEY, nama TEXT NOT NULL, nip TEXT NOT NULL UNIQUE, no_hp TEXT,
                username TEXT NOT NULL COLLATE NOCASE UNIQUE, password TEXT NOT NULL, is_admin INTEGER NOT NULL DEFAULT 0,
                terima_notif_offline INTEGER DEFAULT 0, terima_notif_zoom INTEGER DEFAULT 0, created_at TEXT, updated_at TEXT
            )
            SQL);
        require_once APPPATH . 'Database/Migrations/2026-12-31-000001_AddAccountsSso.php';
        (new AddAccountsSso(new Forge($db)))->up();
        require_once APPPATH . 'Database/Migrations/2026-12-31-000002_AutomateMenara.php';
        (new AutomateMenara(new Forge($db)))->up();
        require_once APPPATH . 'Database/Migrations/2027-01-02-000001_AddMenaraUnitPolicy.php';
        (new AddMenaraUnitPolicy(new Forge($db)))->up();
        $db->query('CREATE TABLE wa_message_queue (id INTEGER PRIMARY KEY, meta_pegawai_id INTEGER, '
            . 'meta_meeting_id INTEGER, meta_kind TEXT, status TEXT, updated_at TEXT)');

        return $db;
    }
}
