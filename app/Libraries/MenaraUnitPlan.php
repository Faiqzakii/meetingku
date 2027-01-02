<?php

namespace App\Libraries;

use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\Exceptions\DatabaseException;
use DomainException;

/** One set of decisions for preview, approval and completed syncs. */
final class MenaraUnitPlan
{
    private const PAGE_SIZE = 20;
    private const GROUPS = [
        'link' => 'Akan ditautkan', 'create' => 'Akan ditambahkan', 'admin' => 'Admin perlu konfirmasi',
        'conflict' => 'Konflik', 'suspended' => 'Akses ditangguhkan', 'linked' => 'Sudah tertaut',
        'excluded' => 'Dilewati', 'outside' => 'Di luar unit / tidak diketahui',
    ];
    private array $links = [];
    private array $additions = [];
    private array $issues = [];
    private array $details = [];

    public function __construct(
        private readonly BaseConnection $db,
        private readonly array $options,
        int $emergency,
        bool $review = false,
    ) {
        $membership = new MenaraMembership($db);
        foreach ($membership->unitCandidates() as $row) {
            $local = $row['id'] === null ? null : (int) $row['id'];
            $id = $row['menara_id'];
            if ($row['unit_code'] !== AccountAccess::UNIT_CODE) {
                continue;
            }
            if (!AccountAccess::directoryActive($row)) {
                $group = 'excluded';
                $reason = $row['deleted'] ? 'Terhapus di Menara.' : 'Status tidak mengizinkan akses.';
            } elseif ($local === $emergency) {
                $group = 'excluded';
                $reason = 'Admin darurat tetap menggunakan akun lokal.';
            } elseif ($local !== null && (!$row['is_active'] || $row['menara_origin'] === 'unlinked')) {
                $group = 'excluded';
                $reason = !$row['is_active'] ? 'Akun diblokir manual.' : 'Tautan dilepas manual.';
            } elseif (($reason = $membership->blocked($row, $emergency)) !== null) {
                $group = 'conflict';
                if (!bool_val($row['conflict']) && ($local === null ? $options['unit_auto_create'] : $options['unit_auto_link'])) {
                    $this->issues[] = [$local, $id, $reason];
                }
            } elseif ($local !== null && (bool_val($row['is_admin']) || $row['admin_suspended'])) {
                $group = 'admin';
                $reason = 'Periksa peran dan tautkan secara manual.';
            } elseif ($local !== null && $options['unit_auto_link']) {
                $group = 'link';
                $reason = 'NIP cocok. Akun dan riwayat tetap sama.';
                $this->links[] = ['id' => $local, 'menara_id' => $id, 'menara_origin' => 'unit_link'];
            } elseif ($local === null && $options['unit_auto_create']) {
                $group = 'create';
                $reason = 'Akun baru khusus SSO dengan peran Pegawai.';
                $this->additions[] = ['menara_id' => $id, 'nama' => $row['nama'], 'nip' => $row['nip']];
            } else {
                $group = 'excluded';
                $reason = $local === null ? 'Penambahan tidak dipilih.' : 'Penautan tidak dipilih.';
            }
            if ($review) {
                $this->details[$group][] = $row + ['reason' => $reason];
            }
        }
    }

    public static function enabled(array $settings): bool
    {
        return $settings['unit_auto_link'] || $settings['unit_auto_create'];
    }

    public function token(#[\SensitiveParameter] string $key, int $actor, array $settings, int $revision): string
    {
        return MenaraMembership::revision($key, $actor, 'unit_automation', [$this->options, $this->details], $settings, $revision);
    }

    public function preview(array $employees, array $query, ?string $token): array
    {
        $details = $this->details;
        foreach ($employees as $person) {
            if ($person['menara_id'] === null) {
                continue;
            }
            $allowed = AccountAccess::eligible($person);
            $reason = match (true) {
                !$person['is_active'] => 'Akun diblokir manual.',
                AccountAccess::unitManaged($person) && $person['unit_suspended'] => 'Menunggu sinkronisasi lengkap.',
                !AccountAccess::unitAllowed($person) => 'Unit berubah atau tidak diketahui.',
                !$allowed => 'Status Menara tidak mengizinkan akses.',
                AccountAccess::unitManaged($person) => 'Tautan otomatis unit 6500 dipertahankan.',
                default => 'Tautan lama atau manual tanpa batas unit.',
            };
            $details[$allowed ? 'linked' : 'suspended'][] = [
                'local_name' => $person['nama'], 'username' => $person['username'], 'nama' => $person['menara_nama'],
                'nip' => $person['menara_nip'], 'menara_id' => $person['menara_id'], 'unit_code' => $person['unit_code'],
                'status' => $person['status'], 'reason' => $reason,
            ];
        }
        $outside = $this->db->table('menara_pegawai')->whereNotIn('menara_id',
            $this->db->table('pegawai')->select('menara_id')->where('menara_id IS NOT NULL'))
            ->groupStart()->where('unit_code', null)
            ->orWhere($this->db->DBDriver === 'MySQLi' ? 'CAST(unit_code AS BINARY) !=' : 'unit_code !=', AccountAccess::UNIT_CODE)
            ->groupEnd();
        $groups = [];
        $first = null;
        foreach (self::GROUPS as $key => $label) {
            $count = $key === 'outside' ? $outside->countAllResults(false) : count($details[$key] ?? []);
            $groups[$key] = ['label' => $label, 'count' => $count];
            if ($count) {
                $first ??= $key;
            }
        }
        $group = $query['unit_group'] ?? $first ?? 'link';
        $page = $query['unit_page'] ?? '1';
        if (!is_string($group) || !isset($groups[$group]) || !is_string($page) || !preg_match('/^[1-9][0-9]{0,8}$/D', $page)) {
            throw new DomainException('Kelompok atau halaman simulasi tidak valid. Ulangi simulasi.');
        }
        $page = min((int) $page, max(1, (int) ceil($groups[$group]['count'] / self::PAGE_SIZE)));
        $offset = ($page - 1) * self::PAGE_SIZE;
        if ($group === 'outside') {
            $rows = $outside->select('menara_id, nip, nama, unit_code, status')->orderBy('nama')->orderBy('menara_id')
                ->get(self::PAGE_SIZE, $offset)->getResultArray();
            foreach ($rows as &$row) {
                $row['reason'] = 'Kode unit bukan 6500 atau tidak tersedia.';
            }
            unset($row);
        } else {
            $rows = array_slice($details[$group] ?? [], $offset, self::PAGE_SIZE);
        }
        return ['token' => $token, 'ready' => $token !== null, 'groups' => $groups, 'group' => $group,
            'page' => $page, 'perPage' => self::PAGE_SIZE, 'rows' => $rows];
    }

    public function conflicts(): array
    {
        return $this->issues;
    }

    /** The caller owns the settings lock and transaction, including all employee writes. */
    public function apply(): string
    {
        if ($this->links && $this->db->table('pegawai')->updateBatch($this->links, 'id') !== count($this->links)) {
            throw new DatabaseException('Penautan akun unit 6500 gagal.');
        }
        $now = date('Y-m-d H:i:s');
        foreach (array_chunk($this->additions, 100) as $batch) {
            $accounts = array_map(static fn (array $row) => MenaraMembership::ssoAccount($row, $now)
                + ['menara_origin' => 'unit_create'], $batch);
            if ($this->db->table('pegawai')->insertBatch($accounts) !== count($accounts)) {
                throw new DatabaseException('Penambahan akun unit 6500 gagal.');
            }
        }
        return sprintf('Unit 6500: %d ditautkan, %d ditambahkan, %d konflik baru.',
            count($this->links), count($this->additions), count($this->issues));
    }
}
