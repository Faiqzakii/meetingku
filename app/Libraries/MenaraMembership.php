<?php

namespace App\Libraries;

use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\Exceptions\DatabaseException;
use CodeIgniter\Database\ResultInterface;
use DomainException;

final readonly class MenaraMembership
{
    private const STALE = 'Pilihan tidak berlaku lagi. Cari ulang dan periksa data pegawai sebelum mengonfirmasi.';
    private const EMERGENCY = 'Tetapkan admin darurat lokal yang aktif tanpa tautan Menara di Pengaturan SSO terlebih dahulu.';

    public function __construct(private BaseConnection $db)
    {
    }

    public function search(mixed $value): array
    {
        $result = ['query' => '', 'error' => null, 'warning' => null, 'more' => false, 'rows' => []];
        $session = session();
        $session->removeTempdata('menara_selection');
        $query = is_string($value) && preg_match('/[\p{Cc}\p{Cf}]/u', $value) === 0 ? self::trimmed($value) : '';
        $length = mb_strlen($query);
        if ($length < 3 || $length > 100) {
            $result['error'] = 'Masukkan 3–100 karakter nama atau NIP tanpa karakter kontrol.';
            return $result;
        }

        $access = new AccountAccess($this->db);
        $actor = (int) $session->get('pegawai_id');
        $settings = $access->settings();
        if (!$access->currentAdmin($settings)) {
            throw new DomainException('Akses admin sudah berubah. Masuk kembali untuk melanjutkan.');
        }
        $activity = (new MenaraDirectory($this->db))->activity();
        $emergency = (int) $settings['emergency_pegawai_id'];
        $backup = $emergency > 0 ? $access->employee($emergency) : null;
        $result['warning'] = $backup && AccountAccess::isEmergency($backup, $settings) ? $activity['warning'] : self::EMERGENCY;
        $result['query'] = $query;
        $matches = $this->lookup($query);
        if (count($matches) > 20) {
            array_pop($matches);
            $result['more'] = true;
        }

        $key = null;
        foreach ($matches as $row) {
            $reason = $this->blocked($row, $emergency) ?? $result['warning'];
            $action = $revision = $local = null;
            if ($reason === null) {
                $action = $row['id'] === null ? 'add_menara' : 'link_menara';
                $key ??= bin2hex(random_bytes(32));
                $revision = self::revision($key, $actor, $action, $row, $settings, $activity['revision']);
                if ($row['id'] !== null) {
                    $local = [
                        'id' => (int) $row['id'], 'nama' => $row['local_name'], 'username' => $row['username'],
                        'is_admin' => $row['is_admin'], 'admin_suspended' => $row['admin_suspended'],
                    ];
                }
            }
            $result['rows'][] = [
                'menara_id' => $row['menara_id'], 'nama' => $row['nama'], 'nip' => $row['nip'],
                'unit_code' => $row['unit_code'], 'status' => $row['status'], 'deleted' => $row['deleted'],
                'action' => $action, 'reason' => $reason, 'revision' => $revision, 'local' => $local,
            ];
        }
        if ($key !== null) {
            $session->setTempdata('menara_selection', $key, 600);
        }
        return $result;
    }

    /** SsoSettings holds the settings, actor, emergency and (for links) target account locks. */
    public function confirm(array $input, int $actor, array $settings, ?int $target = null): array
    {
        $action = $target === null ? 'add_menara' : 'link_menara';
        $allowed = ['action', 'menara_id', 'revision', 'return_to'];
        if ($target !== null) {
            $allowed[] = 'pegawai_id';
        }
        $id = $input['menara_id'] ?? null;
        $key = session()->getTempdata('menara_selection');
        if (!is_string($key) || !is_string($id) || MenaraPages::identity($id) === null
            || !is_string($input['revision'] ?? null) || $input['action'] !== $action
            || ($input['return_to'] ?? null) !== 'pegawai' || array_diff(array_keys($input), $allowed)) {
            throw new DomainException(self::STALE);
        }
        $revision = (new MenaraDirectory($this->db))->requireReady();
        $row = $this->lookup($id, true)[0] ?? null;
        if (!$row || $row['menara_id'] !== $id || ($row['id'] === null ? null : (int) $row['id']) !== $target
            || $this->blocked($row, (int) $settings['emergency_pegawai_id']) !== null
            || !hash_equals(self::revision($key, $actor, $action, $row, $settings, $revision), $input['revision'])) {
            throw new DomainException(self::STALE);
        }
        session()->removeTempdata('menara_selection');
        return ['menara_id' => $id, 'nama' => self::trimmed($row['nama']), 'nip' => $row['nip']];
    }

    private static function trimmed(string $text): string
    {
        return preg_replace('/\A\s+|\s+\z/u', '', $text) ?? '';
    }

    public static function revision(#[\SensitiveParameter] string $key, int $actor, string $action, array $row, array $settings, int $revision): string
    {
        return hash_hmac('sha256', serialize([$actor, (int) session('access_version'), $action, $row, $settings, $revision]), $key);
    }

    public static function ssoAccount(array $person, string $now): array
    {
        // Keep the password unusable even if the SSO-only flag is later rolled back.
        return [
            'menara_id' => $person['menara_id'], 'nama' => self::trimmed($person['nama']), 'nip' => $person['nip'],
            'username' => $person['nip'], 'password' => '!', 'is_admin' => false, 'is_active' => 1, 'sso_only' => 1,
            'created_at' => $now, 'updated_at' => $now,
        ];
    }

    public function blocked(array $row, int $emergency): ?string
    {
        return match (true) {
            !AccountAccess::directoryActive($row) => 'Hanya pegawai AKTIF atau CUTI yang belum terhapus yang dapat dipilih.',
            MenaraPages::identity($row['menara_id']) === null || preg_match('/\p{Cf}/u', $row['menara_id']) !== 0
                || (int) $row['id_count'] !== 1 => 'ID Menara tidak valid atau ganda.',
            !AccountAccess::validNip($row['nip']) => 'NIP Menara harus terdiri dari 18 digit.',
            !is_string($row['nama']) || mb_strlen($row['nama']) > 100 || mb_strlen(self::trimmed($row['nama'])) < 3
                || preg_match('/[\p{Cc}\p{Cf}]/u', $row['nama']) !== 0 || !preg_match('/\p{L}/u', $row['nama']) => 'Nama Menara tidak valid atau belum lengkap.',
            bool_val($row['owned']) => 'ID Menara sudah tertaut ke akun MeetingKu.',
            (int) $row['nip_count'] !== 1 => 'NIP ganda di Menara. Periksa tautan atau penggantian ID di Pengaturan SSO.',
            (int) $row['local_count'] > 1 => 'NIP ganda di MeetingKu. Periksa akun lokal.',
            bool_val($row['conflict']) => 'Selesaikan konflik identitas di Pengaturan SSO terlebih dahulu.',
            bool_val($row['taken']) => 'Username sudah digunakan akun lain di MeetingKu.',
            $row['id'] === null => null,
            (int) $row['id'] === $emergency => 'Admin darurat tidak boleh ditautkan ke Menara.',
            $row['linked_id'] !== null => 'Akun sudah tertaut. Periksa penggantian ID di Pengaturan SSO.',
            $row['local_nip'] !== $row['nip'] || (int) $row['id'] < 1 || !in_array($row['is_active'], [1, '1'], true) || $row['sso_only']
                => 'Akun lokal tidak dapat ditautkan. Periksa statusnya di Pengaturan SSO.',
            default => null,
        };
    }

    private function lookup(string $value, bool $exact = false): array
    {
        if ($exact) {
            $condition = 'menara_id = ?';
            $binds = [$value];
        } else {
            $lower = 'LOWER';
            if ($this->db->DBDriver === 'SQLite3') {
                // SQLite's built-in LOWER only handles ASCII.
                $lower = 'menara_lower';
                $this->db->connID->createFunction($lower, static fn (?string $s) => mb_strtolower($s ?? ''), 1);
            }
            $literal = '%' . strtr($value, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
            $condition = "{$lower}(nama) LIKE ? ESCAPE '!' OR nip LIKE ? ESCAPE '!'";
            $binds = [mb_strtolower($literal), $literal];
        }

        return $this->candidates($condition, $binds, true)->getResultArray();
    }

    public function unitCandidates(): \Generator
    {
        $accounts = $this->db->escapeIdentifiers($this->db->prefixTable('pegawai'));
        $unit = $this->db->DBDriver === 'MySQLi' ? 'CAST(unit_code AS BINARY)' : 'unit_code';
        $result = $this->candidates("{$unit} = ? AND menara_id NOT IN (SELECT menara_id FROM {$accounts} WHERE menara_id IS NOT NULL)",
            [AccountAccess::UNIT_CODE], false);
        try {
            while ($row = $result->getUnbufferedRow('array')) {
                yield $row;
            }
        } finally {
            $result->freeResult();
        }
    }

    private function candidates(string $condition, array $binds, bool $limited): ResultInterface
    {
        $directory = $this->db->escapeIdentifiers($this->db->prefixTable('menara_pegawai'));
        $accounts = $this->db->escapeIdentifiers($this->db->prefixTable('pegawai'));
        $conflicts = $this->db->escapeIdentifiers($this->db->prefixTable('menara_conflicts'));
        // Only limit manual search. Both paths check duplicates against the whole directory.
        $limit = $limited ? 'ORDER BY nama, menara_id LIMIT 21' : '';
        $result = $this->db->query(<<<SQL
            SELECT m.*, p.id, p.nama AS local_name, p.nip AS local_nip, p.username, p.is_admin,
                p.admin_suspended, p.is_active, p.sso_only, p.access_version, p.menara_origin, p.menara_id AS linked_id,
                (SELECT COUNT(*) FROM {$directory} d WHERE d.menara_id = m.menara_id) AS id_count,
                (SELECT COUNT(*) FROM {$directory} d WHERE d.nip = m.nip) AS nip_count,
                (SELECT COUNT(*) FROM {$accounts} a WHERE a.nip = m.nip) AS local_count,
                EXISTS (SELECT 1 FROM {$accounts} a WHERE a.menara_id = m.menara_id) AS owned,
                EXISTS (SELECT 1 FROM {$accounts} a WHERE (a.username = m.nip OR a.username = p.username)
                    AND (p.id IS NULL OR a.id <> p.id)) AS taken,
                EXISTS (SELECT 1 FROM {$conflicts} c WHERE c.menara_id = m.menara_id OR c.pegawai_id = p.id) AS conflict
            FROM (SELECT menara_id, nama, nip, status, deleted, unit_code FROM {$directory}
                WHERE {$condition} {$limit}) m
            LEFT JOIN {$accounts} p ON p.id = (SELECT MIN(a.id) FROM {$accounts} a WHERE a.nip = m.nip)
            ORDER BY m.nama, m.menara_id
            SQL, $binds);
        if ($result === false) {
            throw new DatabaseException('Pencarian pegawai Menara gagal.');
        }
        return $result;
    }
}
