<?php

namespace App\Commands;

use App\Libraries\MenaraClient;
use App\Libraries\MenaraDirectory;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Config\Database;
use DateTimeImmutable;
use Throwable;

class MenaraScheduler extends BaseCommand
{
    protected $group = 'Menara';
    protected $name = 'menara:scheduler';
    protected $description = 'Sinkronkan perubahan tiap 10 menit dan snapshot harian mulai 02:35.';

    public function run(array $params): int
    {
        $retrySnapshot = null;
        while (true) {
            $db = null;
            $delay = 60;
            try {
                $client = MenaraClient::configured();
                $db = Database::connect(null, false);
                $directory = new MenaraDirectory($db);
                $task = self::due($directory->state(), new DateTimeImmutable(), $retrySnapshot);
                if ($task !== null) {
                    if ($task === 'snapshot') {
                        // A failed daily snapshot must not starve incremental revocations.
                        $retrySnapshot = new DateTimeImmutable('+30 minutes');
                    }
                    $directory->sync($client, $task === 'snapshot');
                    CLI::write("Menara {$task} selesai.");
                    if ($task === 'snapshot') {
                        $retrySnapshot = null;
                    }
                }
            } catch (Throwable) {
                CLI::error('Sinkronisasi Menara gagal. Periksa konfigurasi dan layanan. Jadwal akan dicoba lagi.');
                $delay = 120;
            } finally {
                $db?->close();
            }
            sleep($delay);
        }
    }

    public static function due(array $state, DateTimeImmutable $now, ?DateTimeImmutable $retrySnapshot = null): ?string
    {
        $cutoff = $now->setTime(2, 35);
        $bootstrap = $state['cursor'] === null || $state['last_snapshot_at'] === null;
        if (($retrySnapshot === null || $now >= $retrySnapshot)
            && ($bootstrap || ($now >= $cutoff && $state['last_snapshot_at'] < $cutoff->format('Y-m-d H:i:s')))) {
            return 'snapshot';
        }
        if (!$bootstrap && ($state['last_sync_at'] === null
            || $state['last_sync_at'] <= $now->modify('-10 minutes')->format('Y-m-d H:i:s'))) {
            return 'changes';
        }
        return null;
    }
}
