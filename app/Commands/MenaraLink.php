<?php

namespace App\Commands;

use App\Libraries\ApplyFlag;
use App\Libraries\MenaraDirectory;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Config\Database;
use Throwable;

class MenaraLink extends BaseCommand
{
    protected $group = 'Menara';
    protected $name = 'menara:link';
    protected $description = 'Simulasikan penautan berdasarkan NIP unik atau simpan tautan dengan --apply.';
    protected $usage = 'menara:link [--apply]';
    protected $options = ['--apply' => 'Simpan tautan baru setelah menyiapkan admin darurat dan cadangan.'];

    public function run(array $params): int
    {
        $apply = ApplyFlag::parse($this->name, $params);
        if ($apply === null) {
            CLI::error("Gunakan php spark {$this->usage}. Opsi --apply tidak menerima nilai atau argumen tambahan.");
            return EXIT_ERROR;
        }
        try {
            $count = (new MenaraDirectory(Database::connect()))->link($apply, $warning);
        } catch (\DomainException $error) {
            CLI::error($error->getMessage());
            return EXIT_ERROR;
        } catch (Throwable) {
            CLI::error('Penautan gagal. Periksa migrasi dan pastikan snapshot Menara sudah berhasil.');
            return EXIT_ERROR;
        }
        if ($warning !== null) {
            CLI::write("{$warning} Penautan dengan --apply diblokir.", 'yellow');
            CLI::write("Simulasi sementara: {$count} calon tautan. Tidak ada perubahan.");
            return EXIT_SUCCESS;
        }
        CLI::write($apply
            ? "{$count} akun ditautkan. Periksa konflik di Pengaturan SSO."
            : "Simulasi: {$count} akun dapat ditautkan. Tidak ada perubahan.");
        return EXIT_SUCCESS;
    }
}
