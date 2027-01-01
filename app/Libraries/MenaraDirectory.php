<?php

namespace App\Libraries;

use CodeIgniter\Database\BaseConnection;
use DomainException;
use RuntimeException;
use Throwable;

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

    public function sync(?callable $fetch = null, bool $snapshot = false, bool $scheduled = false, bool $skipHistory = false): void
    {
        if ($skipHistory && (!$snapshot || $scheduled)) {
            throw new DomainException('--skip-history hanya untuk pemulihan manual dengan --snapshot.');
        }
        $state = $this->state();
        $revision = (int) $state['revision'];
        $snapshot = $snapshot || $state['cursor'] === null;
        $run = ['kind' => $snapshot ? 'snapshot' : 'changes', 'started_at' => date('Y-m-d H:i:s')];
        if (!$this->db->table('menara_sync_runs')->insert($run + ['status' => 'running'])) {
            throw new RuntimeException('Pencatatan sinkronisasi gagal.');
        }
        $runId = (int) $this->db->insertID();
        try {
            $fetch ??= MenaraClient::configured();
            if ($snapshot) {
                [$cursor, $records] = MenaraPages::snapshot($fetch);
                [$departures, $patches, $catchUp] = $this->reconcileSnapshot(
                    $fetch, $state['cursor'], $scheduled, $skipHistory, $cursor, $records,
                );
                $this->commitPage(
                    $revision, $cursor, $records, true, $state['requested_at'], $runId, $departures, $patches, $skipHistory, $catchUp,
                );
            } else {
                foreach (MenaraPages::changes($fetch, $state['cursor']) as [$cursor, $records, $last, $departures]) {
                    $this->commitPage($revision++, $cursor, $records, false, $state['requested_at'], $last ? $runId : null, $departures);
                }
            }
        } catch (Throwable $error) {
            $this->finishRun($runId, 'failed', 'Periksa koneksi, izin Menara, migrasi dan data sinkronisasi.');
            throw $error;
        }
    }

    private function reconcileSnapshot(
        callable $fetch,
        ?string $previous,
        bool $scheduled,
        bool $skipHistory,
        string &$cursor,
        array &$records,
    ): array {
        // Keep the original omissions across pages: later changes win, even when the value is null.
        $fields = ['status' => true, 'nip' => true, 'nama' => true, 'unit_code' => true];
        $missing = [];
        foreach ($records as $id => $record) {
            $omitted = array_diff_key($fields, $record);
            if (!$record['deleted'] && isset($omitted['status'])) {
                // Only a live row without status needs history to decide deletion.
                $omitted['deleted'] = true;
            }
            if ($omitted) {
                $missing[$id] = $omitted;
            }
        }
        if ($skipHistory) {
            if ($missing) {
                throw new DomainException('--skip-history memerlukan status, NIP, nama dan unit lengkap pada setiap baris snapshot.');
            }
            return [[], [], []];
        }

        // Include prior tombstones: a later return may omit any of their identity fields.
        $absent = [];
        $known = $this->db->table('menara_pegawai')->select('menara_id')->get();
        $populated = false;
        while ($row = $known->getUnbufferedRow('array')) {
            $populated = true;
            if (!isset($records[$row['menara_id']])) {
                $absent[$row['menara_id']] = true;
            }
        }
        $known->freeResult();
        if (!$scheduled && !$missing && !$absent) {
            return [[], [], []];
        }
        if ($previous === null) {
            if ($populated && ($missing || $absent)) {
                throw new RuntimeException('Snapshot sebagian memerlukan cursor sebelumnya.');
            }
            return [[], [], []];
        }

        $departures = $patches = $catchUp = [];
        $filled = false;
        foreach (MenaraPages::changes($fetch, $previous) as [$next, $changes, , $exits]) {
            $departures += $exits;
            foreach ($changes as $id => $change) {
                if (isset($missing[$id])) {
                    foreach (array_intersect_key($change, $missing[$id]) as $field => $value) {
                        $records[$id][$field] = $value;
                        $filled = true;
                    }
                } elseif (isset($absent[$id])) {
                    $values = array_intersect_key($change, $fields);
                    if ($values) {
                        $patches[$id] = $values + ($patches[$id] ?? ['menara_id' => $change['menara_id']]);
                    }
                }
            }
            if ($next === $cursor) {
                return [$departures, $patches, []];
            }
        }

        // A page can straddle the opaque snapshot cursor. A later status must not be used
        // with an earlier unit or identity. Apply the full suffix before granting access.
        if ($filled || $patches) {
            foreach (MenaraPages::changes($fetch, $cursor) as [$next, $changes, , $exits]) {
                $departures += $exits;
                foreach ($changes as $id => $change) {
                    $catchUp[$id] = $change + ($catchUp[$id] ?? []);
                }
            }
            if (!$catchUp) {
                throw new RuntimeException('Riwayat setelah snapshot Menara tidak konsisten.');
            }
            $cursor = $next;
        }
        return [$departures, $patches, $catchUp];
    }

    private function commitPage(
        int $revision,
        string $cursor,
        array $records,
        bool $snapshot,
        ?string $requestedAt,
        ?int $completedRun,
        array $departures = [],
        array $patches = [],
        bool $skipHistory = false,
        array $catchUp = [],
    ): void {
        $this->transaction(function () use (
            $revision, $cursor, $records, $snapshot, $requestedAt, $completedRun, $departures, $patches, $skipHistory, $catchUp,
        ) {
            $access = new AccountAccess($this->db);
            $settings = $access->settings(true);
            $automated = $settings['sync_identity'];
            if ($skipHistory && $automated) {
                throw new DomainException('Matikan otomatisasi akun Menara sebelum memakai --skip-history.');
            }
            $state = ['revision' => $revision + 1, 'cursor' => $cursor];
            if ($completedRun !== null) {
                $state['last_sync_at'] = date('Y-m-d H:i:s');
                if ($requestedAt !== null) {
                    $state['requested_at'] = null;
                }
            }
            if ($snapshot) {
                $state['last_snapshot_at'] = $state['last_sync_at'];
            }
            // Two snapshots can have the same opaque cursor. Compare local generations instead.
            if (!$this->db->table('menara_sync')->where(['id' => 1, 'revision' => $revision])->update($state)
                || $this->db->affectedRows() !== 1) {
                throw new RuntimeException('Sinkronisasi lain telah menyimpan perubahan.');
            }
            if ($records !== []) {
                $before = $this->revoked($access);
                if ($snapshot) {
                    $this->markMissing($records);
                    // Patches never count towards snapshot coverage or change the deletion marker.
                    $this->store($patches);
                }
                $this->store($records);
                if ($catchUp) {
                    // A return in the suffix must not restore grants lost at the snapshot itself.
                    foreach ($this->revoked($access) as $id => $employee) {
                        if (!isset($before[$id])) {
                            $departures[$employee['menara_id']] = true;
                        }
                    }
                    $this->store($catchUp);
                }
                $after = $this->revoked($access);
                // An exit and return can share one changes page. Never restore a prior grant or session.
                $this->suspend($access, $before, $after, $departures);
            }

            if ($completedRun !== null) {
                $message = $skipHistory ? 'Pemulihan tanpa riwayat. Periksa akun sebelum mengaktifkan otomatisasi.' : 'Direktori diperbarui.';
                if ($automated || $records || $departures) {
                    $plan = new MenaraProvisioning($this->db, $settings);
                    if ($automated) {
                        $message = $plan->apply();
                    }
                    if ($plan->conflicts()) {
                        $this->recordConflicts($plan->conflicts());
                    }
                }
                $this->finishRun($completedRun, 'completed', $message);
                if ($snapshot) {
                    $this->db->table('menara_sync_runs')->where('started_at <', date('Y-m-d H:i:s', strtotime('-90 days')))->delete();
                }
            }
        });
    }

    private function revoked(AccountAccess $access): array
    {
        $revoked = [];
        $rows = $access->employeeQuery()->where('p.menara_id IS NOT NULL')->get();
        while ($employee = $rows->getUnbufferedRow('array')) {
            if (!AccountAccess::directoryActive($employee)) {
                $revoked[$employee['id']] = $employee;
            }
        }
        $rows->freeResult();
        return $revoked;
    }

    private function suspend(AccountAccess $access, array $before, array $after, array $departures): void
    {
        $exits = array_diff_key($after, $before);
        foreach (array_chunk(array_keys($departures), 500) as $ids) {
            $employees = $access->employeeQuery()->whereIn('p.menara_id', array_map('strval', $ids))->get()->getResultArray();
            foreach ($employees as $employee) {
                if (!isset($before[$employee['id']])) {
                    $exits[$employee['id']] = $employee;
                }
            }
        }
        $priorDepartures = array_filter($before, static fn (array $row): bool => $row['matched_id'] !== null);
        $admins = array_filter($priorDepartures + $after + $exits, AccountAccess::admin(...));
        foreach (array_chunk(array_keys($admins), 500) as $ids) {
            $this->db->table('pegawai')->whereIn('id', $ids)->update(['admin_suspended' => 1]);
        }
        $access->revoke(array_keys($exits));
    }

    public function activity(): array
    {
        $state = $this->state();
        $runs = $this->db->table('menara_sync_runs')->orderBy('id', 'DESC')->get(10)->getResultArray();
        $latest = $runs[0] ?? null;
        $now = time();
        $sync = strtotime($state['last_sync_at'] ?? '');
        $snapshot = strtotime($state['last_snapshot_at'] ?? '');
        $warning = match (true) {
            ($latest['status'] ?? null) === 'failed' => 'Sinkronisasi terakhir gagal. Periksa riwayat di Pengaturan SSO.',
            $latest && ($latest['status'] !== 'completed' || !$latest['finished_at']) => 'Sinkronisasi belum selesai. Tunggu hingga selesai, lalu cari lagi.',
            $state['requested_at'] !== null && strtotime($state['requested_at']) < $now - 600 => 'Permintaan belum selesai. Periksa penjadwal Menara.',
            !$sync || $sync > $now => 'Belum ada sinkronisasi Menara yang berhasil dengan waktu yang valid.',
            $sync < $now - 1800 => 'Data Menara lebih dari 30 menit. Periksa penjadwal sebelum mengubah akses.',
            !$snapshot || $snapshot > $sync || trim($state['cursor'] ?? '') === '' => 'Jalankan sinkronisasi penuh Menara terlebih dahulu.',
            $snapshot < $now - 36 * 3600 => 'Snapshot penuh terlambat. Periksa kesehatan sinkronisasi Menara.',
            default => null,
        };
        return [
            'revision' => $state['revision'],
            'lastSync' => $state['last_sync_at'], 'requestedAt' => $state['requested_at'],
            'warning' => $warning, 'runs' => $runs,
        ];
    }

    public function request(): void
    {
        $this->db->table('menara_sync')->where('id', 1)->where('requested_at', null)
            ->update(['requested_at' => date('Y-m-d H:i:s')]);
    }

    private function finishRun(int $id, string $status, string $message): void
    {
        if (!$this->db->table('menara_sync_runs')->where('id', $id)->update([
            'status' => $status, 'finished_at' => date('Y-m-d H:i:s'), 'message' => $message,
        ])) {
            throw new RuntimeException('Riwayat sinkronisasi tidak tersimpan.');
        }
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
            return $this->review($apply, (int) $settings[0]['emergency_pegawai_id']);
        });
    }

    private function locked(string $table, string $columns, string $where = ''): array
    {
        $name = $this->db->escapeIdentifiers($this->db->prefixTable($table));
        $lock = $this->db->DBDriver === 'SQLite3' ? '' : ' FOR UPDATE';
        return $this->db->query("SELECT {$columns} FROM {$name}{$where}{$lock}")->getResultArray();
    }

    private function review(bool $apply, int $emergency): int
    {
        $accounts = $this->locked('pegawai', 'id, nip, menara_id, is_active, is_admin, admin_suspended, sso_only', ' ORDER BY id');
        $owners = $locals = [];
        $hasEmergency = false;
        foreach ($accounts as $account) {
            $locals[$account['nip']][] = $account['id'];
            if ($account['menara_id'] !== null) {
                $owners[$account['menara_id']] = $account;
            } elseif ($apply && $emergency > 0 && (int) $account['id'] === $emergency) {
                $hasEmergency = AccountAccess::isEmergency($account, ['emergency_pegawai_id' => $emergency]);
            }
        }
        if ($apply && !$hasEmergency) {
            throw new DomainException('Tetapkan admin darurat aktif tanpa tautan di Pengaturan SSO sebelum --apply.');
        }
        $directory = MenaraProvisioning::relatedPeople($this->db);
        $employees = array_column($directory, null, 'menara_id');
        $byNip = MenaraProvisioning::candidatesByNip($directory, $owners, $locals);
        $issues = [];
        foreach ($byNip as $rows) {
            if (count($rows) > 1) {
                foreach ($rows as $row) {
                    $issues[] = [null, $row['menara_id'], 'NIP ganda di Menara'];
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
            if (!AccountAccess::validNip($nip)) {
                $issues[] = [$local, null, 'NIP lokal tidak valid'];
                continue;
            }
            if (count($locals[$nip]) !== 1) {
                $issues[] = [$local, null, 'NIP ganda di MeetingKu'];
                continue;
            }
            $matches = $byNip[$nip] ?? [];
            if (count($matches) !== 1) {
                if ($matches === []) {
                    $issues[] = [$local, null, 'NIP tidak ditemukan di Menara'];
                }
                continue;
            }
            $employee = $matches[0];
            $id = $employee['menara_id'];
            if (MenaraPages::identity($id) === null) {
                $issues[] = [$local, $id, 'ID Menara tidak valid'];
                continue;
            }
            if (isset($owners[$id])) {
                $issues[] = [$local, $id, 'ID Menara sudah ditautkan ke akun lain'];
                continue;
            }
            if (!AccountAccess::directoryActive($employee)) {
                $issues[] = [$local, $id, 'Pegawai Menara tidak aktif atau terhapus'];
                continue;
            }
            if ($apply && (!$this->db->table('pegawai')->where(['id' => $local, 'nip' => $nip, 'menara_id' => null, 'is_active' => 1])
                ->update(['menara_id' => $id]) || $this->db->affectedRows() !== 1)) {
                throw new RuntimeException('Akun berubah saat penautan.');
            }
            ++$count;
        }
        if ($issues !== [] && $apply) {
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
        if ($this->db->transDepth !== 0 || !$this->db->transBegin()) {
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
