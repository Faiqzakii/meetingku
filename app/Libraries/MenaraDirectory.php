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

    private function readState(): ?array
    {
        return $this->db->table('menara_sync')->where('id', 1)->get()->getRowArray();
    }

    public function state(): array
    {
        return $this->readState() ?? throw new RuntimeException('Status sinkronisasi belum tersedia.');
    }

    public function sync(?callable $fetch = null, bool $snapshot = false, bool $scheduled = false, bool $skipHistory = false): void
    {
        if ($skipHistory && (!$snapshot || $scheduled)) {
            throw new DomainException('--skip-history hanya untuk pemulihan manual dengan --snapshot.');
        }
        // Run IDs must order the captured revisions. A newer completion fences out every older writer.
        [$state, $snapshot, $runId, $trackUnit] = $this->transaction(function () use ($snapshot) {
            $settings = (new AccountAccess($this->db))->settings(true);
            $state = $this->state();
            $snapshot = $snapshot || $state['cursor'] === null;
            $trackUnit = $snapshot && (MenaraUnitPlan::enabled($settings) || $this->db->table('pegawai')->select('id')
                ->whereIn('menara_origin', AccountAccess::UNIT_ORIGINS)->get(1)->getRowArray() !== null);
            if (!$this->db->table('menara_sync_runs')->insert([
                'kind' => $snapshot ? 'snapshot' : 'changes', 'started_at' => date('Y-m-d H:i:s'), 'status' => 'running',
            ])) {
                throw new RuntimeException('Pencatatan sinkronisasi gagal.');
            }
            return [$state, $snapshot, (int) $this->db->insertID(), $trackUnit];
        });
        $revision = (int) $state['revision'];
        try {
            $fetch ??= MenaraClient::configured();
            if ($snapshot) {
                [$cursor, $records] = MenaraPages::snapshot($fetch);
                [$departures, $unitExits, $patches, $catchUp] = $this->reconcileSnapshot(
                    $fetch, $state['cursor'], $scheduled, $skipHistory, $cursor, $records, $trackUnit,
                );
                $this->commitPage(
                    $revision, $cursor, $records, true, $state['requested_at'], $runId,
                    $departures, $unitExits, $patches, $skipHistory, $catchUp,
                );
            } else {
                foreach (MenaraPages::changes($fetch, $state['cursor']) as [$cursor, $records, $last, $departures, $unitExits]) {
                    $this->commitPage($revision++, $cursor, $records, false, $state['requested_at'], $last ? $runId : null,
                        $departures, $unitExits);
                }
            }
        } catch (Throwable $error) {
            $this->transaction(function () use ($runId) {
                (new AccountAccess($this->db))->settings(true);
                $this->finishRun($runId, 'failed', 'Periksa koneksi, izin Menara, migrasi dan data sinkronisasi.');
            });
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
        bool $trackUnit,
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
            return [[], [], [], []];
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
        if (!$scheduled && !$trackUnit && !$missing && !$absent) {
            return [[], [], [], []];
        }
        if ($previous === null) {
            if ($populated && ($missing || $absent || $trackUnit)) {
                throw new RuntimeException('Pemulihan direktori ini memerlukan riwayat dari cursor sebelumnya.');
            }
            return [[], [], [], []];
        }

        $departures = $unitExits = $patches = $catchUp = [];
        $filled = false;
        foreach (MenaraPages::changes($fetch, $previous) as [$next, $changes, , $exits, $moves]) {
            $departures += $exits;
            $unitExits += $moves;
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
                return [$departures, $unitExits, $patches, []];
            }
        }

        // A page can straddle the opaque snapshot cursor. A later status must not be used
        // with an earlier unit or identity. Apply the full suffix before granting access.
        if ($trackUnit || $filled || $patches) {
            foreach (MenaraPages::changes($fetch, $cursor) as [$next, $changes, , $exits, $moves]) {
                $departures += $exits;
                $unitExits += $moves;
                foreach ($changes as $id => $change) {
                    $catchUp[$id] = $change + ($catchUp[$id] ?? []);
                }
            }
            if (!$catchUp) {
                throw new RuntimeException('Riwayat setelah snapshot Menara tidak konsisten.');
            }
            $cursor = $next;
        }
        return [$departures, $unitExits, $patches, $catchUp];
    }

    private function commitPage(
        int $revision,
        string $cursor,
        array $records,
        bool $snapshot,
        ?string $requestedAt,
        ?int $completedRun,
        array $departures = [],
        array $unitExits = [],
        array $patches = [],
        bool $skipHistory = false,
        array $catchUp = [],
    ): void {
        $this->transaction(function () use (
            $revision, $cursor, $records, $snapshot, $requestedAt, $completedRun, $departures, $unitExits, $patches, $skipHistory, $catchUp,
        ) {
            $access = new AccountAccess($this->db);
            $settings = $access->settings(true);
            $automated = $settings['sync_identity'];
            $manageUnit = MenaraUnitPlan::enabled($settings);
            if ($skipHistory && ($automated || $manageUnit)) {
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
            $ready = $completedRun !== null && $this->syncActivity($this->state(), 1, $completedRun)['warning'] === null;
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
                // An exit and return can share one page. Never revive an old admin grant or session.
                $this->suspend($access, $before, $this->revoked($access, $departures, $unitExits), $ready);
            }

            if ($completedRun !== null) {
                if ($ready) {
                    // Clearing the temporary hold never overrides status, unit, admin suspension or manual blocks.
                    $this->db->table('pegawai')->where('unit_suspended', 1)->update(['unit_suspended' => 0]);
                }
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
                if ($manageUnit) {
                    $message .= $ready ? ' ' . $this->processUnit($access, $settings)
                        : ' Unit 6500 dilewati. Periksa riwayat dan waktu snapshot.';
                }
                $this->finishRun($completedRun, 'completed', $message);
                if ($snapshot) {
                    $this->db->table('menara_sync_runs')->where('started_at <', date('Y-m-d H:i:s', strtotime('-90 days')))->delete();
                }
            }
        });
    }

    private function processUnit(AccountAccess $access, array $settings): string
    {
        // A stale snapshot must not grant access, but revocations still need to commit.
        $emergency = (int) $settings['emergency_pegawai_id'];
        $admin = $emergency > 0 ? $access->employee($emergency, true) : null;
        if (!$admin || !AccountAccess::isEmergency($admin, $settings)) {
            return 'Unit 6500 dilewati. Periksa admin darurat.';
        }
        return $this->applyUnit(new MenaraUnitPlan($this->db, $settings, $emergency));
    }

    public function applyUnit(MenaraUnitPlan $plan): string
    {
        $result = $plan->apply();
        if ($plan->conflicts()) {
            $this->recordConflicts($plan->conflicts());
        }
        return $result;
    }

    private function revoked(AccountAccess $access, array $departures = [], array $unitExits = []): array
    {
        $revoked = [];
        $rows = $access->employeeQuery()->where('p.menara_id IS NOT NULL')->get();
        while ($employee = $rows->getUnbufferedRow('array')) {
            if (!AccountAccess::directoryActive($employee) || !AccountAccess::unitAllowed($employee)
                || isset($departures[$employee['menara_id']])
                || (isset($unitExits[$employee['menara_id']]) && AccountAccess::unitManaged($employee))) {
                $revoked[$employee['id']] = $employee;
            }
        }
        $rows->freeResult();
        return $revoked;
    }

    private function suspend(AccountAccess $access, array $before, array $after, bool $ready): void
    {
        if (!$ready) {
            // A partial page may already contain a return. Do not grant access until the final page commits.
            $hold = array_filter($before + $after, static fn (array $row) => AccountAccess::unitManaged($row) && !$row['unit_suspended']);
            foreach (array_chunk(array_keys($hold), 500) as $ids) {
                $this->db->table('pegawai')->whereIn('id', $ids)->update(['unit_suspended' => 1]);
            }
        }
        $exits = array_diff_key($after, $before);
        $priorDepartures = array_filter($before, static fn (array $row): bool => $row['matched_id'] !== null);
        $admins = array_filter($priorDepartures + $after, AccountAccess::admin(...));
        foreach (array_chunk(array_keys($admins), 500) as $ids) {
            $this->db->table('pegawai')->whereIn('id', $ids)->update(['admin_suspended' => 1]);
        }
        $access->revoke(array_keys($exits));
    }

    public function activity(?array $state = null): array
    {
        return $this->syncActivity($state ?? $this->readState(), 10);
    }

    /** Call inside the settings transaction, after taking the settings lock. */
    public function requireReady(): int
    {
        $state = $this->locked('menara_sync', '*', ' WHERE id = 1')[0] ?? null;
        $activity = $this->syncActivity($state, 1);
        if ($activity['warning'] !== null) {
            throw new DomainException($activity['warning']);
        }
        return $activity['revision'];
    }

    private static function timestamp(?string $value): ?int
    {
        $time = $value === null ? false : strtotime($value);
        return $time !== false && date('Y-m-d H:i:s', $time) === $value ? $time : null;
    }

    private function syncActivity(?array $state, int $limit, ?int $completing = null): array
    {
        $runs = $this->db->table('menara_sync_runs')->orderBy('id', 'DESC')->get($limit)->getResultArray();
        $latest = $runs[0] ?? null;
        // Only the final page of the latest run can grant access in its own transaction.
        if ($completing !== null && (int) ($latest['id'] ?? 0) === $completing && $latest['status'] === 'running') {
            $latest['status'] = 'completed';
            $latest['finished_at'] = $state['last_sync_at'];
        }
        $now = time();
        $started = self::timestamp($latest['started_at'] ?? null);
        $finished = self::timestamp($latest['finished_at'] ?? null);
        $sync = self::timestamp($state['last_sync_at'] ?? null);
        $snapshot = self::timestamp($state['last_snapshot_at'] ?? null);
        $requested = self::timestamp($state['requested_at'] ?? null);
        $revision = filter_var($state['revision'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $warning = match (true) {
            ($latest['status'] ?? null) === 'failed' => 'Sinkronisasi terakhir gagal. Periksa riwayat di Pengaturan SSO dan jalankan ulang sinkronisasi.',
            $latest && $latest['status'] !== 'completed' => 'Sinkronisasi belum selesai. Tunggu hingga selesai, lalu muat ulang halaman.',
            !$snapshot || !MenaraPages::validCursor($state['cursor'] ?? null) => 'Jalankan sinkronisasi penuh Menara terlebih dahulu.',
            !$latest || !$sync || !$started || !$finished || $started > $sync || $sync > $finished || $finished > $now
                || $snapshot > $sync || $revision === false || !in_array($latest['kind'], ['changes', 'snapshot'], true)
                => 'Sinkronisasi Menara belum dapat diverifikasi. Periksa waktu server dan jalankan ulang sinkronisasi.',
            ($state['requested_at'] ?? null) !== null && (!$requested || $requested > $now || $requested < $now - 600)
                => 'Permintaan belum selesai. Periksa penjadwal Menara.',
            $sync < $now - 1800 => 'Data Menara lebih dari 30 menit. Periksa penjadwal sebelum mengubah akses.',
            $snapshot < $now - 36 * 3600 => 'Snapshot penuh lebih dari 36 jam. Jalankan sinkronisasi penuh Menara.',
            default => null,
        };
        return [
            'revision' => (int) $revision,
            'lastSync' => $state['last_sync_at'] ?? null, 'requestedAt' => $state['requested_at'] ?? null,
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

    public function link(bool $apply = false, ?string &$warning = null): int
    {
        return $this->transaction(function () use ($apply, &$warning) {
            $settings = (new AccountAccess($this->db))->settings(true);
            if ($apply) {
                if (MenaraUnitPlan::enabled($settings)) {
                    throw new DomainException('Penautan massal lintas unit diblokir selama otomatisasi unit 6500 aktif.');
                }
                $this->requireReady();
            } else {
                $state = $this->readState();
                if (empty($state['last_snapshot_at'])) {
                    throw new DomainException('Jalankan snapshot Menara terlebih dahulu.');
                }
                $warning = $this->syncActivity($state, 1)['warning'];
            }
            return $this->review($apply, (int) $settings['emergency_pegawai_id']);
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
                ->update(['menara_id' => $id, 'menara_origin' => null]) || $this->db->affectedRows() !== 1)) {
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
