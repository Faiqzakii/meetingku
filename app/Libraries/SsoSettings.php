<?php

namespace App\Libraries;

use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\Exceptions\DatabaseException;
use Config\Services;
use DomainException;

final readonly class SsoSettings
{
    private const STALE_LINK = 'Pilihan tidak berlaku lagi. Muat ulang Pengaturan SSO dan periksa kembali identitas serta peran akun.';

    private AccountAccess $access;

    public function __construct(private BaseConnection $db)
    {
        $this->access = new AccountAccess($db);
    }

    public function overview(array $query = []): array
    {
        $settings = $this->access->settings();
        $sync = $this->db->table('menara_sync')->where('id', 1)->get()->getRowArray();
        $employees = $this->access->employeeQuery()->select('p.nip, p.access_version, m.nama AS menara_nama, m.nip AS menara_nip')
            ->orderBy('p.nama')->get()->getResultArray();
        $emergencyReady = false;
        foreach ($employees as $employee) {
            if (AccountAccess::isEmergency($employee, $settings)) {
                $emergencyReady = true;
                break;
            }
        }
        $activity = (new MenaraDirectory($this->db))->activity($sync);
        $available = $replacements = [];
        session()->removeTempdata('menara_links');
        if ($emergencyReady && $activity['warning'] === null) {
            $key = bin2hex(random_bytes(32));
            [$available, $replacements] = $this->linkOptions($employees, $settings, $key, (int) session('pegawai_id'), $activity['revision']);
            if ($available || $replacements) {
                session()->setTempdata('menara_links', $key, 600);
            }
        }
        $conflicts = $this->db->table('menara_conflicts c')
            ->select('c.id, c.pegawai_id, c.menara_id, c.reason, c.created_at, p.username, m.nama, m.nip')
            ->join('pegawai p', 'p.id = c.pegawai_id', 'left')->join('menara_pegawai m', 'm.menara_id = c.menara_id', 'left')
            ->orderBy('c.id', 'DESC')->get()->getResultArray();
        $lastLogin = $this->db->table('auth_logs')->select('created_at')
            ->where(['event' => 'emergency_login', 'pegawai_id' => $settings['emergency_pegawai_id']])
            ->orderBy('id', 'DESC')->get(1)->getRowArray();

        $options = ['sync_identity' => (int) $settings['sync_identity']];
        $preview = $previewError = null;
        if (($query['simulate'] ?? null) === '1') {
            try {
                self::rejectLegacyOptions($query);
                if ($sync === null) {
                    throw new DomainException('Status sinkronisasi belum tersedia. Periksa migrasi Menara.');
                }
                $options = $this->options($query);
                $preview = (new MenaraProvisioning($this->db, $options + $settings))->preview($options, $settings, $sync);
            } catch (DomainException $e) {
                $previewError = $e->getMessage();
            }
        }
        $unitPolicy = ['unit_auto_link' => (int) $settings['unit_auto_link'], 'unit_auto_create' => (int) $settings['unit_auto_create']];
        $unitOptions = $unitPolicy;
        $unitPreview = $unitPreviewError = null;
        session()->removeTempdata('menara_unit_review');
        if (($query['simulate_unit'] ?? null) === '1') {
            try {
                self::rejectLegacyOptions($query);
                $unitOptions = self::unitOptions($query, ['simulate_unit', 'unit_group', 'unit_page']);
                $plan = new MenaraUnitPlan($this->db, $unitOptions, (int) $settings['emergency_pegawai_id'], review: true);
                $token = null;
                if ($emergencyReady && $activity['warning'] === null && MenaraUnitPlan::enabled($unitOptions)) {
                    $key = bin2hex(random_bytes(32));
                    $token = $plan->token($key, (int) session('pegawai_id'), $settings, $activity['revision']);
                    session()->setTempdata('menara_unit_review', $key, 600);
                }
                $unitPreview = $plan->preview($employees, $query, $token);
            } catch (DomainException $e) {
                $unitPreviewError = $e->getMessage();
            }
        }
        return [
            'pageTitle' => 'Pengaturan SSO',
            'unitPolicy' => $unitPolicy,
            'unitOptions' => $unitOptions,
            'unitPreview' => $unitPreview,
            'unitPreviewError' => $unitPreviewError,
            'enabled' => (bool) $settings['enabled'],
            'emergencyId' => (int) $settings['emergency_pegawai_id'],
            'emergencyReady' => $emergencyReady,
            'lastLogin' => $lastLogin['created_at'] ?? null,
            'lastSync' => $sync['last_sync_at'] ?? null,
            'lastSnapshot' => $sync['last_snapshot_at'] ?? null,
            'requirements' => $this->requirements($settings, $employees, $activity['warning']),
            'employees' => $employees,
            'available' => $available,
            'replacements' => $replacements,
            'conflicts' => $conflicts,
            'options' => $options,
            'automated' => (bool) $settings['sync_identity'],
            'preview' => $preview,
            'previewError' => $previewError,
            'activity' => $activity,
        ];
    }

    private function requirements(array $settings, array $employees, ?string $syncWarning = null): array
    {
        $missing = [];
        if (!Services::accounts()->configured()) {
            $missing[] = 'Periksa alamat HTTPS MeetingKU dan konfigurasi Accounts di server.';
        }
        if ($syncWarning !== null) {
            $missing[] = $syncWarning;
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
        if ($this->db->transDepth !== 0 || !$this->db->transBegin()) {
            throw new DatabaseException('Transaksi pengaturan SSO tidak tersedia.');
        }
        $committed = false;
        try {
            // Serialize designation with employee edits, deletes and the one-time NIP mapping.
            $settings = $this->access->settings(true);
            if (!$this->access->lockedAdmin($settings, $actor)) {
                throw new DomainException('Akses admin sudah berubah. Masuk kembali untuk melanjutkan.');
            }
            self::rejectLegacyOptions($input);
            $action = $input['action'] ?? null;
            if ($action !== 'unit_automation' && array_intersect(['unit_auto_link', 'unit_auto_create', 'unit_preview'], array_keys($input))) {
                throw new DomainException('Ulangi simulasi unit 6500 sebelum menerapkan pilihan.');
            }
            if (array_key_exists('revision', $input) && !in_array($action, ['add_menara', 'link_menara', 'link', 'replace'], true)) {
                throw new DomainException(self::STALE_LINK);
            }
            $message = match ($action) {
                'enable', 'disable' => $this->toggle($settings, $action === 'enable'),
                'resolve' => $this->resolve(self::positiveId($input['conflict_id'] ?? null)),
                'automation' => $this->automation($settings, $input),
                'unit_automation', 'disable_unit_automation' => $this->unitAutomation($settings, $input, $actor),
                'request_sync' => $this->requestSync(),
                'add_menara' => $this->add($settings, $input, $actor),
                'link', 'link_menara', 'replace' => $this->link($settings, $input, $actor),
                'unlink', 'activate', 'deactivate', 'emergency' => $this->employeeChange($settings, $input, $actor),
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
                $this->db->resetTransStatus();
            }
        }
    }

    private static function positiveId(mixed $value): int
    {
        $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false || ($value !== $id && $value !== (string) $id)) {
            throw new DomainException('Pilihan tidak valid. Muat ulang halaman.');
        }

        return $id;
    }

    private function toggle(array $settings, bool $enabled): string
    {
        if ($enabled) {
            (new MenaraDirectory($this->db))->requireReady();
            $employees = $this->access->employeeQuery()->where('p.is_active', 1)->get()->getResultArray();
            $missing = $this->requirements($settings, $employees);
            if ($missing !== []) {
                throw new DomainException(implode(' ', $missing));
            }
        }
        $this->db->table('sso_settings')->where('id', 1)->update(['enabled' => (int) $enabled]);

        return $enabled ? 'SSO aktif. Gunakan Accounts untuk masuk.' : 'SSO nonaktif. Login lokal tersedia kembali.';
    }

    private static function rejectLegacyOptions(array $input): void
    {
        if (array_intersect(['auto_create', 'provision_scope', 'provision_unit'], array_keys($input))) {
            throw new DomainException('Formulir sudah berubah. Muat ulang halaman. Tambahkan pegawai satu per satu di Manajemen Pengguna.');
        }
    }

    private function options(array $input): array
    {
        $sync = array_key_exists('sync_identity', $input) ? $input['sync_identity'] : '0';
        if (!in_array($sync, ['0', '1'], true)) {
            throw new DomainException('Pilihan pembaruan identitas tidak valid.');
        }
        return ['sync_identity' => (int) $sync];
    }

    private function automation(array $settings, array $input): string
    {
        $options = $this->options($input);
        $enabled = $options['sync_identity'];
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
        return $enabled ? 'Pilihan disimpan. Penjadwal Menara akan memperbarui identitas akun tertaut.'
            : 'Otomatisasi dimatikan. Akun dan pemeriksaan status Menara tetap berlaku.';
    }

    private static function unitOptions(array $input, array $allowed): array
    {
        $options = ['unit_auto_link' => 0, 'unit_auto_create' => 0];
        if (array_diff(array_keys($input), $allowed, array_keys($options))) {
            throw new DomainException('Pilihan unit tidak valid. Ulangi simulasi.');
        }
        foreach (array_intersect_key($input, $options) as $flag => $value) {
            if (!in_array($value, ['0', '1'], true)) {
                throw new DomainException('Pilihan unit tidak valid. Ulangi simulasi.');
            }
            $options[$flag] = (int) $value;
        }
        return $options;
    }

    private function unitAutomation(array $settings, array $input, int $actor): string
    {
        if ($input['action'] === 'disable_unit_automation') {
            $options = ['unit_auto_link' => 0, 'unit_auto_create' => 0];
            $message = 'Penautan dan penambahan otomatis dihentikan. Batas unit akun otomatis tetap berlaku.';
        } else {
            $options = self::unitOptions($input, ['action', 'unit_preview']);
            $key = session()->getTempdata('menara_unit_review');
            if (!MenaraUnitPlan::enabled($options) || !is_string($key) || !is_string($input['unit_preview'] ?? null)) {
                throw new DomainException('Simulasikan kembali pilihan unit 6500 sebelum menerapkan.');
            }
            $directory = new MenaraDirectory($this->db);
            $revision = $directory->requireReady();
            $plan = new MenaraUnitPlan($this->db, $options, $this->requireEmergency($settings), review: true);
            if (!hash_equals($plan->token($key, $actor, $settings, $revision), $input['unit_preview'])) {
                throw new DomainException('Pilihan atau data pegawai berubah. Ulangi simulasi unit 6500.');
            }
            $message = $directory->applyUnit($plan);
        }
        session()->removeTempdata('menara_unit_review');
        if (!$this->db->table('sso_settings')->where('id', 1)->update($options)) {
            throw new DatabaseException('Otomatisasi unit tidak tersimpan.');
        }
        return $message;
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

    private function linkOptions(
        array $employees,
        array $settings,
        #[\SensitiveParameter] string $key,
        int $actor,
        int $revision,
        ?string $nip = null,
    ): array {
        $unique = $this->db->table('pegawai')->select('nip')->groupBy('nip')->having('COUNT(*) = 1');
        if ($nip !== null) {
            $unique->where('nip', $nip);
        }
        $rows = $this->db->table('menara_pegawai m')->select('m.menara_id, m.nip, m.nama, m.status, m.deleted, m.unit_code, p.id AS owner_id')
            ->join('pegawai p', 'p.menara_id = m.menara_id', 'left')->whereIn('m.nip', $unique)->get();
        $byNip = [];
        while ($row = $rows->getUnbufferedRow('array')) {
            $byNip[$row['nip']][] = $row;
        }
        $rows->freeResult();

        $available = $replacements = [];
        foreach ($employees as $employee) {
            $id = (int) $employee['id'];
            if ($id === (int) $settings['emergency_pegawai_id'] || !AccountAccess::validNip($employee['nip'])) {
                continue;
            }
            $matches = $byNip[$employee['nip']] ?? [];
            if ($employee['menara_id'] === null && (!AccountAccess::eligible($employee) || count($matches) !== 1)) {
                continue;
            }
            $new = $old = null;
            foreach ($matches as $row) {
                if ($row['nip'] !== $employee['nip'] || MenaraPages::identity($row['menara_id']) === null) {
                    continue 2;
                }
                if ($row['menara_id'] === $employee['menara_id']) {
                    if ((int) $row['owner_id'] !== $id || !AccountAccess::directoryRetired($row)) {
                        continue 2;
                    }
                    $old = $row;
                } elseif ($row['owner_id'] !== null) {
                    continue 2;
                } elseif (!AccountAccess::directoryRetired($row)) {
                    if ($new !== null || !AccountAccess::directoryActive($row)) {
                        continue 2;
                    }
                    $new = $row;
                }
            }
            if ($new === null || ($employee['menara_id'] !== null && $old === null)) {
                continue;
            }
            $review = [$id, $employee['username'], $employee['nama'], $employee['nip'], $employee['is_active'],
                $employee['sso_only'], $employee['is_admin'], $employee['admin_suspended'], $employee['access_version'],
                $employee['menara_origin'], $old, $new];
            $new['revision'] = MenaraMembership::revision($key, $actor, $old === null ? 'link' : 'replace', $review, $settings, $revision);
            if ($old === null) {
                $available[$id] = $new;
            } else {
                $replacements[$id] = $new + ['old' => $old];
            }
        }
        return [$available, $replacements];
    }

    private function requireEmergency(array $settings): int
    {
        $emergencyId = (int) $settings['emergency_pegawai_id'];
        $emergency = $emergencyId > 0 ? $this->access->employee($emergencyId, true) : null;
        if (!$emergency || !AccountAccess::isEmergency($emergency, $settings)) {
            throw new DomainException('Tetapkan admin darurat lokal yang aktif tanpa tautan Menara terlebih dahulu.');
        }
        return $emergencyId;
    }

    private function add(array $settings, array $input, int $actor): string
    {
        $this->requireEmergency($settings);
        $person = (new MenaraMembership($this->db))->confirm($input, $actor, $settings);
        $account = MenaraMembership::ssoAccount($person, date('Y-m-d H:i:s'));
        if (!$this->db->table('pegawai')->insert($account) || $this->db->affectedRows() !== 1) {
            throw new DatabaseException('Penambahan akun Menara gagal.');
        }
        return 'Pegawai ditambahkan. Akun ini hanya dapat masuk melalui SSO.';
    }

    private function link(array $settings, array $input, int $actor): string
    {
        $id = self::positiveId($input['pegawai_id'] ?? null);
        $emergencyId = $this->requireEmergency($settings);
        $employee = $this->access->lockForLink($id);
        if (!$employee || $id === $emergencyId || !AccountAccess::validNip($employee['nip'])) {
            throw new DomainException('Pilih akun selain admin darurat dengan NIP 18 digit.');
        }
        $replace = $input['action'] === 'replace';
        $proposal = $input['action'] === 'link_menara'
            ? (new MenaraMembership($this->db))->confirm($input, $actor, $settings, $id)
            : $this->confirmLink($employee, $settings, $input, $actor, $replace);
        $data = ['menara_id' => $proposal['menara_id']];
        if (!$replace) {
            $data['menara_origin'] = null;
        } else {
            if (bool_val($employee['is_admin'])) {
                $data['admin_suspended'] = 1;
            }
            $this->access->revoke([$id]);
            if (!$this->db->table('auth_logs')->insert([
                'pegawai_id' => $id, 'event' => 'menara_id_replaced_by:' . $actor, 'created_at' => date('Y-m-d H:i:s'),
            ])) {
                throw new DatabaseException('Penggantian ID Menara tidak dapat dicatat.');
            }
        }
        if (!$this->db->table('pegawai')->where(['id' => $id, 'menara_id' => $employee['menara_id']])->update($data)
            || $this->db->affectedRows() !== 1) {
            throw new DatabaseException('Tautan Menara tidak tersimpan.');
        }
        return $replace ? 'ID Menara diganti. Periksa konflik terkait dan tandai selesai.' : 'Akun terhubung ke Menara.';
    }

    private function confirmLink(array $employee, array $settings, array $input, int $actor, bool $replace): array
    {
        $revision = (new MenaraDirectory($this->db))->requireReady();
        $key = session()->getTempdata('menara_links');
        $allowed = ['action', 'pegawai_id', 'menara_id', 'revision'];
        if ($replace) {
            $allowed[] = 'old_menara_id';
            $allowed[] = 'confirm_nip';
        }
        if (!is_string($key) || !is_string($input['revision'] ?? null) || array_diff(array_keys($input), $allowed)) {
            throw new DomainException(self::STALE_LINK);
        }
        [$available, $replacements] = $this->linkOptions([$employee], $settings, $key, $actor, $revision, $employee['nip']);
        $id = (int) $employee['id'];
        $proposal = $replace ? ($replacements[$id] ?? null) : ($available[$id] ?? null);
        if (!$proposal || $proposal['menara_id'] !== ($input['menara_id'] ?? null)
            || !hash_equals($proposal['revision'], $input['revision'])
            || ($replace && $employee['menara_id'] !== ($input['old_menara_id'] ?? null))) {
            throw new DomainException(self::STALE_LINK);
        }
        if ($replace && $employee['nip'] !== ($input['confirm_nip'] ?? null)) {
            throw new DomainException('NIP konfirmasi tidak cocok. Periksa akun dan kedua ID Menara.');
        }
        session()->removeTempdata('menara_links');
        return $proposal;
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
                || !is_string($password) || mb_strlen($password) < 3
                || !password_verify($password, $employee['password'])) {
                throw new DomainException('Periksa akun admin dan kata sandinya.');
            }
            $this->db->table('sso_settings')->where('id', 1)->update(['emergency_pegawai_id' => $id]);
            return 'Admin darurat sudah ditetapkan. Uji login lokal di jendela privat sebelum mengaktifkan SSO.';
        }

        if ($action === 'unlink') {
            if ($employee['menara_id'] === null || $employee['menara_id'] !== ($input['menara_id'] ?? null)) {
                throw new DomainException('Tautan sudah berubah. Periksa kembali data terbaru.');
            }
            $linked = $this->access->employee($id, true);
            if ($employee['sso_only'] || !AccountAccess::eligible($linked)) {
                throw new DomainException('Tautan akun khusus SSO atau pegawai nonaktif tidak dapat dilepas.');
            }
            $this->access->revoke([$id]);
            $data = ['menara_id' => null, 'menara_origin' => 'unlinked'];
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
