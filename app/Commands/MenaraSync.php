<?php

namespace App\Commands;

use App\Libraries\MenaraClient;
use App\Libraries\MenaraDirectory;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Config\Database;
use Throwable;

class MenaraSync extends BaseCommand
{
    protected $group = 'Menara';
    protected $name = 'menara:sync';
    protected $description = 'Salin perubahan pegawai Menara atau muat snapshot awal.';
    protected $usage = 'menara:sync [--snapshot]';
    protected $options = ['--snapshot' => 'Muat ulang seluruh direktori Menara.'];

    public function run(array $params): int
    {
        try {
            $client = MenaraClient::configured();
            $directory = new MenaraDirectory(Database::connect());
            $directory->sync($client, array_key_exists('snapshot', $params));
        } catch (Throwable) {
            CLI::error('Sinkronisasi gagal. Periksa konfigurasi, izin pegawai:read, migrasi, dan layanan Menara.');
            return EXIT_ERROR;
        }
        CLI::write('Sinkronisasi Menara selesai. Periksa konflik di Pengaturan SSO.');
        return EXIT_SUCCESS;
    }
}
