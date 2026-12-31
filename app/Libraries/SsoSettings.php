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

    public function overview(): array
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
            $action = $input['action'] ?? null;
            $message = match ($action) {
                'enable', 'disable' => $this->toggle($settings, $action === 'enable'),
                'resolve' => $this->resolve(self::positiveId($input['conflict_id'] ?? null)),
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
            if (!bool_val($employee['is_admin']) || (int) $employee['is_active'] !== 1 || $employee['menara_id'] !== null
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
            if ($record === null || $record['menara_id'] !== $menaraId || (int) $record['deleted'] !== 0
                || !in_array($record['status'], ['AKTIF', 'CUTI'], true)
                || $this->db->table('pegawai')->where('menara_id', $menaraId)->countAllResults() > 0) {
                throw new DomainException('Pegawai Menara tidak tersedia atau sudah terhubung ke akun lain.');
            }
            $data = ['menara_id' => $menaraId];
            $message = 'Akun terhubung ke Menara.';
        } elseif ($action === 'unlink') {
            if ($employee['menara_id'] === null || $employee['menara_id'] !== ($input['menara_id'] ?? null)) {
                throw new DomainException('Tautan sudah berubah. Periksa kembali data terbaru.');
            }
            $data = ['menara_id' => null];
            $message = 'Tautan Menara dilepas.';
        } else {
            if ($action === 'deactivate' && $id === $actor) {
                throw new DomainException('Anda tidak dapat menonaktifkan akun sendiri.');
            }
            $data = ['is_active' => (int) ($action === 'activate')];
            $message = $action === 'activate' ? 'Akun MeetingKU aktif.' : 'Akun MeetingKU dinonaktifkan.';
        }
        $this->db->table('pegawai')->where('id', $id)->update($data);

        return $message;
    }
}
