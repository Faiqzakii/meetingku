<?php

namespace App\Commands;

use App\Libraries\ApplyFlag;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use CodeIgniter\Database\BaseConnection;
use Config\Database;
use RuntimeException;
use Throwable;

class RotateZoomHostTokens extends BaseCommand
{
    protected $group = 'Zoom';
    protected $name = 'zoom:rotate-host-tokens';
    protected $description = 'Hitung token host Zoom yang harus diganti setelah pemulihan database.';
    protected $usage = 'zoom:rotate-host-tokens [--apply]';
    protected $options = ['--apply' => 'Ganti semua token yang ada. Hentikan akses, penulis dan worker terlebih dahulu.'];

    public function run(array $params): int
    {
        $apply = ApplyFlag::parse($this->name, $params);
        if ($apply === null) {
            CLI::error('Gunakan php spark zoom:rotate-host-tokens atau tambahkan --apply tanpa nilai.');
            return EXIT_ERROR;
        }

        try {
            $db = Database::connect();
            $table = $this->meetingTable($db);
            // MySQL can equate whitespace with '' under a padded collation.
            $rows = "{$table} WHERE LENGTH(start_token) > 0";
            $count = (int) $db->query("SELECT COUNT(*) AS total FROM {$rows}")->getRowArray()['total'];
            if ($apply) {
                $this->rotate($db, $table, $rows, $count);
            }
        } catch (Throwable) {
            CLI::error('Rotasi gagal. Tetap tutup akses dan periksa koneksi, skema serta dukungan transaksi.');
            return EXIT_ERROR;
        }

        CLI::write($apply
            ? "{$count} token host diganti. Periksa pemilik dan rekonsiliasi antrean sebelum membuka akses."
            : "Simulasi: {$count} token host akan diganti. Tidak ada perubahan.");
        return EXIT_SUCCESS;
    }

    private function meetingTable(BaseConnection $db): string
    {
        if ($db->failover !== []) {
            throw new RuntimeException('Failover is not allowed during recovery.');
        }
        $table = $db->prefixTable('meeting');
        if ($db->DBDriver === 'Postgre') {
            if ($db->schema === '' || $db->schema === '$user') {
                throw new RuntimeException('A concrete PostgreSQL schema is required.');
            }
            // Never fall through to public when the recovery schema is incomplete.
            return 'ONLY "' . str_replace('"', '""', $db->schema) . '"."' . str_replace('"', '""', $table) . '"';
        }
        if ($db->DBDriver === 'MySQLi') {
            $engine = $db->query(
                'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
                [$table],
            )->getRowArray();
            if (strtoupper($engine['ENGINE'] ?? '') !== 'INNODB') {
                throw new RuntimeException('The meeting table must use InnoDB.');
            }
        } elseif ($db->DBDriver !== 'SQLite3') {
            throw new RuntimeException('Unsupported recovery driver.');
        }
        return $db->escapeIdentifiers($table);
    }

    private function rotate(BaseConnection $db, string $table, string $rows, int $expected): void
    {
        if ($db->transDepth !== 0 || !$db->transBegin()) {
            throw new RuntimeException('Could not start rotation.');
        }
        $committed = false;
        try {
            $last = null;
            $changed = 0;
            do {
                $after = $last === null ? '' : ' AND id > ?';
                $page = $db->query("SELECT id FROM {$rows}{$after} ORDER BY id LIMIT 100", $last === null ? [] : [$last])
                    ->getResultArray();
                foreach ($page as $row) {
                    $last = (int) $row['id'];
                    $this->replaceToken($db, $table, $last);
                    $changed++;
                }
            } while (count($page) === 100);

            $committed = $changed === $expected && $db->transStatus() && $db->transCommit();
            if (!$committed) {
                throw new RuntimeException('Incomplete rotation.');
            }
        } finally {
            if (!$committed) {
                $db->transRollback();
            }
        }
    }

    private function replaceToken(BaseConnection $db, string $table, int $id): void
    {
        // Bind at the driver: never interpolate a bearer token into CI query events or error logs.
        $token = bin2hex(random_bytes(32));
        $connection = $db->connID;
        [$value, $key] = $db->DBDriver === 'Postgre' ? ['$1', '$2'] : ['?', '?'];
        $sql = "UPDATE {$table} SET start_token = {$value} WHERE id = {$key} AND LENGTH(start_token) > 0";
        if ($db->DBDriver === 'Postgre') {
            $result = pg_query_params($connection, $sql, [$token, $id]);
            $ok = $result !== false && pg_affected_rows($result) === 1;
        } elseif ($db->DBDriver === 'MySQLi') {
            $ok = $connection->execute_query($sql, [$token, $id]) && $connection->affected_rows === 1;
        } else {
            $statement = $connection->prepare($sql);
            $ok = $statement->bindValue(1, $token, SQLITE3_TEXT) && $statement->bindValue(2, $id, SQLITE3_INTEGER)
                && $statement->execute() !== false && $connection->changes() === 1;
        }
        if (!$ok) {
            throw new RuntimeException('Could not replace host token.');
        }
    }
}
