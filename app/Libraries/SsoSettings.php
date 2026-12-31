<?php

namespace App\Libraries;

use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\Exceptions\DatabaseException;
use Config\Services;
use DomainException;

final readonly class SsoSettings
{
    private AccountAccess $access;

    public function __construct(private BaseConnection $db)
    {
        $this->access = new AccountAccess($db);
    }

    public function overview(array $query = []): array
    {
        $settings = $this->access->settings();
        $sync = $this->db->table('menara_sync')->where('id', 1)->get()->getRowArray();
        $employees = $this->access->employeeQuery()->select('p.nip, m.nama AS menara_nama, m.nip AS menara_nip')
            ->orderBy('p.nama')->get()->getResultArray();
        $available = $this->db->table('menara_pegawai m')->select('m.menara_id, m.nip, m.nama, m.status')
            ->join('pegawai p', 'p.menara_id = m.menara_id', 'left')->where('p.id', null)
            ->where('m.deleted', 0)->whereIn('m.status', ['AKTIF', 'CUTI'])->orderBy('m.nama')->get()->getResultArray();
        $conflicts = $this->db->table('menara_conflicts c')
            ->select('c.id, c.pegawai_id, c.menara_id, c.reason, c.created_at, p.username, m.nama, m.nip')
            ->join('pegawai p', 'p.id = c.pegawai_id', 'left')->join('menara_pegawai m', 'm.menara_id = c.menara_id', 'left')
            ->orderBy('c.id', 'DESC')->get()->getResultArray();
        $lastLogin = $this->db->table('auth_logs')->select('created_at')
            ->where(['event' => 'emergency_login', 'pegawai_id' => $settings['emergency_pegawai_id']])
            ->orderBy('id', 'DESC')->get(1)->getRowArray();

        $directory = new MenaraDirectory($this->db);
        $units = array_column($this->db->table('menara_pegawai')->distinct()->select('unit_code')
            ->where('deleted', 0)->where('unit_code IS NOT NULL')->orderBy('unit_code')->get()->getResultArray(), 'unit_code');
        $options = array_intersect_key($settings, array_flip(['auto_create', 'sync_identity', 'provision_unit']));
        $preview = $previewError = null;
        if (($query['simulate'] ?? null) === '1') {
            try {
                $options = $this->options($query);
                $preview = (new MenaraProvisioning($this->db, $options + $settings))->preview($options, $settings, $sync);
            } catch (DomainException $e) {
                $previewError = $e->getMessage();
            }
        }
        return [
            'pageTitle' => 'Pengaturan SSO',
            'enabled' => (bool) $settings['enabled'],
            'emergencyId' => (int) $settings['emergency_pegawai_id'],
            'lastLogin' => $lastLogin['created_at'] ?? null,
            'lastSync' => $sync['last_sync_at'] ?? null,
            'lastSnapshot' => $sync['last_snapshot_at'] ?? null,
            'requirements' => $this->requirements($settings, $sync, $employees),
            'employees' => $employees,
            'available' => $available,
            'conflicts' => $conflicts,
            'options' => $options,
            'automated' => $settings['auto_create'] || $settings['sync_identity'],
            'units' => $units,
            'preview' => $preview,
            'previewError' => $previewError,
            'activity' => $directory->activity(),
        ];
    }

    private function requirements(array $settings, ?array $sync, array $employees): array
    {
        $missing = [];
        if (!Services::accounts()->configured()) {
            $missing[] = 'Periksa alamat HTTPS MeetingKU dan konfigurasi Accounts di server.';
        }
        if (empty($sync['last_snapshot_at']) || ($sync['cursor'] ?? '') === '') {
            $missing[] = 'Jalankan sinkronisasi awal Menara.';
        }
        $emergency = false;
        $linked = false;
        foreach ($employees as $employee) {
            $emergency = $emergency || AccountAccess::isEmergency($employee, $settings);
            $linked = $linked || ($employee['menara_id'] !== null && AccountAccess::eligible($employee));
        }
        if (!$emergency) {
            $missing[] = 'Tetapkan satu admin darurat yang aktif dan belum terhubung ke Menara.';
        }
        if (!$linked) {
            $missing[] = 'Hubungkan setidaknya satu akun aktif ke pegawai Menara berstatus AKTIF atau CUTI.';
        }

        return $missing;
    }

    public function change(#[\SensitiveParameter] array $input, int $actor): string
    {
        if (!$this->db->transBegin()) {
            throw new DatabaseException('Transaksi pengaturan SSO tidak tersedia.');
        }
        $committed = false;
        try {
            // Serialize designation with employee edits, deletes and the one-time NIP mapping.
            $settings = $this->access->settings(true);
            if (!$this->access->lockedAdmin($settings, $actor)) {
                throw new DomainException('Akses admin sudah berubah. Masuk kembali untuk melanjutkan.');
            }
            $action = $input['action'] ?? null;
            $message = match ($action) {
                'enable', 'disable' => $this->toggle($settings, $action === 'enable'),
                'resolve' => $this->resolve(self::positiveId($input['conflict_id'] ?? null)),
                'automation' => $this->automation($settings, $input),
                'request_sync' => $this->requestSync(),
                'link', 'unlink', 'activate', 'deactivate', 'emergency' => $this->employeeChange($settings, $input, $actor),
                default => throw new DomainException('Pilih tindakan yang tersedia.'),
            };
            $committed = $this->db->transStatus() && $this->db->transCommit();
            if (!$committed) {
                throw new DatabaseException('Pengaturan SSO tidak tersimpan.');
            }

            return $message;
        } finally {
            if (!$committed) {
                $this->db->transRollback();
            }
        }
    }

    private static function positiveId(mixed $value): int
    {
        $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) {
            throw new DomainException('Pilihan tidak valid. Muat ulang halaman.');
        }

        return $id;
    }

    private function toggle(array $settings, bool $enabled): string
    {
        if ($enabled) {
            $sync = $this->db->table('menara_sync')->where('id', 1)->get()->getRowArray();
            $employees = $this->access->employeeQuery()->where('p.is_active', 1)->get()->getResultArray();
            $missing = $this->requirements($settings, $sync, $employees);
            if ($missing !== []) {
                throw new DomainException(implode(' ', $missing));
            }
        }
        $this->db->table('sso_settings')->where('id', 1)->update(['enabled' => (int) $enabled]);

        return $enabled ? 'SSO aktif. Gunakan Accounts untuk masuk.' : 'SSO nonaktif. Login lokal tersedia kembali.';
    }

    private function options(array $input): array
    {
        foreach (['auto_create', 'sync_identity'] as $key) {
            if (!in_array($input[$key] ?? '0', ['0', '1'], true)) {
                throw new DomainException('Pilihan otomatisasi tidak valid.');
            }
        }
        $create = ($input['auto_create'] ?? '0') === '1';
        $unit = $input['provision_unit'] ?? '';
        if ($create && (!is_string($unit) || $unit === '' || ($unit !== '*' && !$this->db->table('menara_pegawai')
            ->where(['unit_code' => $unit, 'deleted' => 0])->countAllResults()))) {
            throw new DomainException('Pilih kode unit atau seluruh direktori untuk membuat akun baru.');
        }
        return [
            'auto_create' => (int) $create,
            'sync_identity' => (int) (($input['sync_identity'] ?? '0') === '1'),
            'provision_unit' => $create && $unit !== '*' ? $unit : null,
        ];
    }

    private function automation(array $settings, array $input): string
    {
        $options = $this->options($input);
        $enabled = $options['auto_create'] || $options['sync_identity'];
        if ($enabled) {
            $directory = new MenaraDirectory($this->db);
            $plan = new MenaraProvisioning($this->db, $options + $settings);
            $preview = $plan->preview($options, $settings, $directory->state());
            if (!$preview['ready']) {
                throw new DomainException('Siapkan snapshot Menara dan satu admin darurat terlebih dahulu.');
            }
            if (!is_string($input['preview'] ?? null) || !hash_equals($preview['token'], $input['preview'])) {
                throw new DomainException('Jalankan ulang simulasi. Pilihan atau data pegawai sudah berubah.');
            }
            $directory->request();
        }
        $this->db->table('sso_settings')->where('id', 1)->update($options);
        return $enabled ? 'Pilihan disimpan. Penjadwal Menara akan menyinkronkan akun.'
            : 'Otomatisasi dimatikan. Akun dan pemeriksaan status Menara tetap berlaku.';
    }

    private function requestSync(): string
    {
        (new MenaraDirectory($this->db))->request();
        return 'Permintaan dicatat. Penjadwal Menara akan menjalankan sinkronisasi.';
    }

    private function resolve(int $id): string
    {
        $this->db->table('menara_conflicts')->where('id', $id)->delete();
        return 'Konflik ditandai selesai. Jika datanya masih bermasalah, konflik dapat muncul lagi.';
    }

    private function employeeChange(array $settings, #[\SensitiveParameter] array $input, int $actor): string
    {
        $id = self::positiveId($input['pegawai_id'] ?? null);
        if ($id === (int) $settings['emergency_pegawai_id']) {
            throw new DomainException('Ganti admin darurat sebelum mengubah akun ini.');
        }
        $employee = $this->db->table('pegawai')->where('id', $id)->get()->getRowArray();
        if ($employee === null) {
            throw new DomainException('Akun MeetingKU tidak ditemukan.');
        }
        $action = $input['action'];
        if ($action === 'emergency') {
            $password = $input['password'] ?? null;
            if (!AccountAccess::admin($employee) || $employee['sso_only'] || (int) $employee['is_active'] !== 1 || $employee['menara_id'] !== null
                || !is_string($password) || mb_strlen(trim($password)) < 20 || strlen($password) > 72
                || !password_verify($password, $employee['password'])) {
                throw new DomainException('Periksa akun admin dan kata sandinya. Gunakan kata sandi acak sepanjang 20–72 byte.');
            }
            $this->db->table('sso_settings')->where('id', 1)->update(['emergency_pegawai_id' => $id]);
            return 'Admin darurat sudah ditetapkan. Uji login lokal di jendela privat sebelum mengaktifkan SSO.';
        }

        if ($action === 'link') {
            $menaraId = MenaraPages::identity($input['menara_id'] ?? null);
            if ($menaraId === null || $employee['menara_id'] !== null) {
                throw new DomainException('Pilih akun yang belum terhubung dan ID Menara yang valid.');
            }
            $record = $this->db->table('menara_pegawai')->where('menara_id', $menaraId)->get()->getRowArray();
            if (!AccountAccess::directoryActive($record) || $record['menara_id'] !== $menaraId
                || $this->db->table('pegawai')->where('menara_id', $menaraId)->countAllResults() > 0) {
                throw new DomainException('Pegawai Menara tidak tersedia atau sudah terhubung ke akun lain.');
            }
            if ($record['nip'] !== null && ($record['nip'] !== $employee['nip']
                || $this->db->table('menara_pegawai')->where('nip', $record['nip'])->countAllResults() !== 1)) {
                throw new DomainException('NIP berbeda atau ganda. Periksa identitas sebelum menautkan akun.');
            }
            $data = ['menara_id' => $menaraId];
            $message = 'Akun terhubung ke Menara.';
        } elseif ($action === 'unlink') {
            if ($employee['menara_id'] === null || $employee['menara_id'] !== ($input['menara_id'] ?? null)) {
                throw new DomainException('Tautan sudah berubah. Periksa kembali data terbaru.');
            }
            $linked = $this->access->employee($id, true);
            if ($employee['sso_only'] || !AccountAccess::eligible($linked)) {
                throw new DomainException('Tautan akun khusus SSO atau pegawai nonaktif tidak dapat dilepas.');
            }
            $this->access->revoke([$id]);
            $data = ['menara_id' => null];
            $message = 'Tautan Menara dilepas.';
        } else {
            if ($action === 'deactivate' && $id === $actor) {
                throw new DomainException('Anda tidak dapat menonaktifkan akun sendiri.');
            }
            if ($action === 'deactivate' && $employee['is_active']) {
                $this->access->revoke([$id]);
            }
            $data = ['is_active' => (int) ($action === 'activate')];
            $message = $action === 'activate' ? 'Akun MeetingKU aktif.' : 'Akun MeetingKU dinonaktifkan.';
        }
        $this->db->table('pegawai')->where('id', $id)->update($data);

        return $message;
    }
}
