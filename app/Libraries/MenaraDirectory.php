<?php

namespace App\Libraries;

use CodeIgniter\Database\BaseConnection;
use DomainException;
use RuntimeException;

final class MenaraDirectory
{
    public function __construct(private BaseConnection $db)
    {
    }

    public function state(): array
    {
        return $this->db->table('menara_sync')->where('id', 1)->get()->getRowArray()
            ?? throw new RuntimeException('Status sinkronisasi belum tersedia.');
    }

    public function sync(callable $fetch, bool $snapshot = false): void
    {
        $state = $this->state();
        $revision = (int) $state['revision'];
        if ($snapshot || $state['cursor'] === null) {
            [$cursor, $records] = MenaraPages::snapshot($fetch);
            $this->commitPage($revision, $cursor, $records, true, true);
            return;
        }
        foreach (MenaraPages::changes($fetch, $state['cursor']) as [$cursor, $records, $last]) {
            $this->commitPage($revision++, $cursor, $records, false, $last);
        }
    }

    private function commitPage(int $revision, string $cursor, array $records, bool $snapshot, bool $last): void
    {
        $this->transaction(function () use ($revision, $cursor, $records, $snapshot, $last) {
            // Compare generations, not opaque cursors: two snapshots can have the same cursor.
            $state = ['revision' => $revision + 1, 'cursor' => $cursor];
            if ($last) {
                $state['last_sync_at'] = date('Y-m-d H:i:s');
            }
            if ($snapshot) {
                $state['last_snapshot_at'] = $state['last_sync_at'];
            }
            if (!$this->db->table('menara_sync')->where(['id' => 1, 'revision' => $revision])->update($state)
                || $this->db->affectedRows() !== 1) {
                throw new RuntimeException('Sinkronisasi lain telah menyimpan perubahan.');
            }
            if ($snapshot) {
                $this->markMissing($records);
            }
            if ($records !== []) {
                $this->store($records);
                $this->review(false, false);
            }
        });
    }

    private function markMissing(array $records): void
    {
        $live = $this->db->table('menara_pegawai')->select('menara_id')->where('deleted', 0)->get()->getResultArray();
        $missing = [];
        foreach ($live as $row) {
            if (!isset($records[$row['menara_id']])) {
                $missing[] = $row['menara_id'];
            }
        }
        if (count($missing) * 2 > count($live)) {
            throw new RuntimeException('Lebih dari separuh pegawai hilang.');
        }
        foreach (array_chunk($missing, 500) as $chunk) {
            if (!$this->db->table('menara_pegawai')->whereIn('menara_id', $chunk)->update(['deleted' => 1])) {
                throw new RuntimeException('Gagal menandai pegawai terhapus.');
            }
        }
    }

    private function store(array $records): void
    {
        // Batch only identical field sets: omitted fields must not overwrite older values with NULL.
        $groups = [];
        foreach ($records as $record) {
            if (count($record) > 1) {
                ksort($record);
                $groups[implode(',', array_keys($record))][] = $record;
            }
        }
        foreach ($groups as $rows) {
            $result = $this->db->table('menara_pegawai')->onConstraint('menara_id')->upsertBatch($rows);
            if ($result === false || !$this->db->transStatus()) {
                throw new RuntimeException('Gagal menyimpan data Menara.');
            }
        }
    }

    public function link(bool $apply = false): int
    {
        return $this->transaction(function () use ($apply) {
            // The admin UI takes the settings lock before locking any account.
            $settings = $this->locked('sso_settings', 'emergency_pegawai_id', ' WHERE id = 1');
            if (!$settings || !$this->locked('menara_sync', 'id', ' WHERE id = 1 AND last_snapshot_at IS NOT NULL')) {
                throw new RuntimeException('Jalankan snapshot Menara terlebih dahulu.');
            }
            return $this->review(true, $apply, (int) $settings[0]['emergency_pegawai_id']);
        });
    }

    private function locked(string $table, string $columns, string $where = ''): array
    {
        $name = $this->db->escapeIdentifiers($this->db->prefixTable($table));
        $lock = $this->db->DBDriver === 'SQLite3' ? '' : ' FOR UPDATE';
        return $this->db->query("SELECT {$columns} FROM {$name}{$where}{$lock}")->getResultArray();
    }

    private function review(bool $link, bool $apply, int $emergency = 0): int
    {
        $columns = 'id, nip, menara_id, is_active';
        $accounts = $link ? $this->locked('pegawai', $columns . ', is_admin', ' ORDER BY id')
            : $this->db->table('pegawai')->select($columns)->get()->getResultArray();
        $owners = [];
        $hasEmergency = false;
        foreach ($accounts as $account) {
            if ($account['menara_id'] !== null) {
                $owners[$account['menara_id']] = true;
            } elseif ($apply && $emergency > 0 && (int) $account['id'] === $emergency) {
                $hasEmergency = (int) $account['is_active'] === 1
                    && in_array($account['is_admin'], [true, 1, '1', 't', 'true'], true);
            }
        }
        if ($apply && !$hasEmergency) {
            throw new DomainException('Tetapkan admin darurat aktif tanpa tautan di Pengaturan SSO sebelum --apply.');
        }
        $directory = $this->db->table('menara_pegawai')->select('menara_id, nip, status, deleted')->get()->getResultArray();
        $employees = array_column($directory, null, 'menara_id');
        $localCounts = array_count_values(array_filter(array_column($accounts, 'nip'), 'is_string'));
        $byNip = [];
        $issues = [];
        foreach ($directory as $row) {
            if ($row['nip'] !== null) {
                $byNip[$row['nip']][] = $row['menara_id'];
            }
        }
        foreach ($byNip as $ids) {
            if (count($ids) > 1) {
                foreach ($ids as $id) {
                    $issues[] = [null, $id, 'NIP ganda di Menara'];
                }
            }
        }
        $count = 0;
        foreach ($accounts as $account) {
            $local = (int) $account['id'];
            $nip = $account['nip'];
            $id = $account['menara_id'];
            if ($id !== null) {
                if (!isset($employees[$id]) || $employees[$id]['nip'] !== $nip) {
                    $issues[] = [$local, $id, 'Periksa tautan: identitas atau NIP berbeda'];
                }
                continue;
            }
            if ($local === $emergency || (int) $account['is_active'] !== 1) {
                continue;
            }
            if (!is_string($nip) || !preg_match('/\A[0-9]{18}\z/', $nip)) {
                if ($link) {
                    $issues[] = [$local, null, 'NIP lokal tidak valid'];
                }
                continue;
            }
            if ($localCounts[$nip] !== 1) {
                $issues[] = [$local, null, 'NIP ganda di MeetingKu'];
                continue;
            }
            $matches = $byNip[$nip] ?? [];
            if (count($matches) !== 1) {
                if ($link && $matches === []) {
                    $issues[] = [$local, null, 'NIP tidak ditemukan di Menara'];
                }
                continue;
            }
            $id = $matches[0];
            $employee = $employees[$id];
            if (isset($owners[$id])) {
                $issues[] = [$local, $id, 'ID Menara sudah ditautkan ke akun lain'];
                continue;
            }
            if (!$link) {
                continue;
            }
            if ((int) $employee['deleted'] || !in_array($employee['status'], ['AKTIF', 'CUTI'], true)) {
                $issues[] = [$local, $id, 'Pegawai Menara tidak aktif atau terhapus'];
                continue;
            }
            if ($apply && (!$this->db->table('pegawai')->where(['id' => $local, 'nip' => $nip, 'menara_id' => null, 'is_active' => 1])
                ->update(['menara_id' => $id]) || $this->db->affectedRows() !== 1)) {
                throw new RuntimeException('Akun berubah saat penautan.');
            }
            ++$count;
        }
        if ($issues !== [] && (!$link || $apply)) {
            $this->recordConflicts($issues);
        }
        return $count;
    }

    private function recordConflicts(array $issues): void
    {
        $previous = $this->db->table('menara_conflicts')->select('pegawai_id, menara_id, reason')->get()->getResultArray();
        $seen = [];
        foreach ($previous as $row) {
            $seen[(int) $row['pegawai_id']][$row['menara_id']][$row['reason']] = true;
        }
        $new = [];
        foreach ($issues as [$account, $employee, $reason]) {
            if (!isset($seen[(int) $account][$employee][$reason])) {
                $new[] = [
                    'pegawai_id' => $account, 'menara_id' => $employee, 'reason' => $reason,
                    'created_at' => date('Y-m-d H:i:s'),
                ];
            }
        }
        if ($new !== [] && $this->db->table('menara_conflicts')->insertBatch($new) === false) {
            throw new RuntimeException('Gagal mencatat konflik Menara.');
        }
    }

    private function transaction(callable $work): mixed
    {
        if (!$this->db->transBegin()) {
            throw new RuntimeException('Gagal memulai transaksi Menara.');
        }
        $committed = false;
        try {
            $result = $work();
            $committed = $this->db->transStatus() && $this->db->transCommit();
            if (!$committed) {
                throw new RuntimeException('Gagal menyimpan transaksi Menara.');
            }
            return $result;
        } finally {
            if (!$committed) {
                $this->db->transRollback();
                $this->db->resetTransStatus();
            }
        }
    }
}
