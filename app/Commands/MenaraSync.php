<?php

namespace App\Commands;

use App\Libraries\MenaraDirectory;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Config\Database;
use DomainException;
use Throwable;

class MenaraSync extends BaseCommand
{
    protected $group = 'Menara';
    protected $name = 'menara:sync';
    protected $description = 'Salin perubahan pegawai Menara atau muat snapshot awal.';
    protected $usage = 'menara:sync [--snapshot [--skip-history]]';
    protected $options = [
        '--snapshot' => 'Muat ulang seluruh direktori Menara.',
        '--skip-history' => 'Pulihkan dari snapshot lengkap tanpa riwayat. Matikan otomatisasi terlebih dahulu.',
    ];

    public function run(array $params): int
    {
        $snapshot = array_key_exists('snapshot', $params);
        $skipHistory = array_key_exists('skip-history', $params);
        if (($skipHistory && !$snapshot) || !$this->validFlags($params)) {
            CLI::error('Gunakan ' . $this->usage . ' tanpa nilai. --skip-history hanya untuk pemulihan.');
            return EXIT_ERROR;
        }
        try {
            $directory = new MenaraDirectory(Database::connect());
            $directory->sync(snapshot: $snapshot, skipHistory: $skipHistory);
        } catch (DomainException $error) {
            CLI::error($error->getMessage());
            return EXIT_ERROR;
        } catch (Throwable) {
            CLI::error('Sinkronisasi gagal. Periksa konfigurasi, izin pegawai:read, migrasi, dan layanan Menara.');
            return EXIT_ERROR;
        }
        CLI::write($skipHistory
            ? 'Pemulihan tanpa riwayat selesai. Periksa akun yang hilang dengan admin Menara sebelum mengaktifkan otomatisasi.'
            : 'Sinkronisasi Menara selesai. Periksa konflik di Pengaturan SSO.');
        return EXIT_SUCCESS;
    }

    private function validFlags(array $params): bool
    {
        $expected = [$this->name];
        foreach ($params as $name => $value) {
            if ($value !== null || !isset($this->options['--' . $name])) {
                return false;
            }
            $expected[] = '--' . $name;
        }

        // Spark strips leading dashes and collapses repeated options.
        $args = array_slice($_SERVER['argv'] ?? [], 1);
        return !in_array($this->name, $args, true) || $args === $expected;
    }
}
