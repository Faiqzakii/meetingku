<?php

namespace App\Commands;

use App\Libraries\MenaraDirectory;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Config\Database;
use Throwable;

class MenaraLink extends BaseCommand
{
    protected $group = 'Menara';
    protected $name = 'menara:link';
    protected $description = 'Hitung akun yang dapat ditautkan dengan NIP unik, tanpa mengubah data.';
    protected $usage = 'menara:link [--apply]';
    protected $options = ['--apply' => 'Simpan tautan baru setelah menyiapkan admin darurat dan cadangan.'];

    public function run(array $params): int
    {
        $apply = array_key_exists('apply', $params);
        try {
            $count = (new MenaraDirectory(Database::connect()))->link($apply);
        } catch (\DomainException) {
            CLI::error('Tetapkan admin darurat aktif tanpa tautan di Pengaturan SSO sebelum --apply.');
            return EXIT_ERROR;
        } catch (Throwable) {
            CLI::error('Penautan gagal. Periksa migrasi dan pastikan snapshot Menara sudah berhasil.');
            return EXIT_ERROR;
        }
        CLI::write($apply
            ? "{$count} akun ditautkan. Periksa konflik di Pengaturan SSO."
            : "Simulasi: {$count} akun dapat ditautkan. Tidak ada perubahan.");
        return EXIT_SUCCESS;
    }
}
