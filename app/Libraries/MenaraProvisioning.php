<?php

namespace App\Libraries;

use CodeIgniter\Database\BaseConnection;
use DomainException;
use RuntimeException;

/** Build the same change set for the admin preview and the scheduler. Never link by name or email. */
final class MenaraProvisioning
{
    private array $update = [];
    private array $matches = [];
    private array $missing = [];
    private array $revoked = [];
    private array $conflicts = [];
    private int $linked = 0;
    private bool $emergencyReady = false;

    public function __construct(private readonly BaseConnection $db, array $settings)
    {
        $people = self::relatedPeople($db);
        $accounts = $db->table('pegawai')->select('id, nama, nip, menara_id, is_admin, admin_suspended, is_active, sso_only')
            ->orderBy('id')->get()->getResultArray();
        $directory = array_column($people, null, 'menara_id');
        $byNip = $byId = [];
        foreach ($accounts as $account) {
            $byNip[$account['nip']][] = $account['id'];
            if ($account['menara_id'] !== null) {
                $byId[$account['menara_id']] = $account;
            }
            if (AccountAccess::isEmergency($account, $settings)) {
                $this->emergencyReady = true;
            }
        }
        $candidates = self::candidatesByNip($people, $byId, $byNip);
        foreach ($accounts as $account) {
            $id = $account['menara_id'];
            $nip = $account['nip'];
            if ($id !== null) {
                $person = $directory[$id] ?? null;
                if (!AccountAccess::directoryActive($person)) {
                    $this->revoked[] = $account['id'];
                }
                if (!$person || $person['deleted']) {
                    $this->missing[] = $account['id'];
                } else {
                    ++$this->linked;
                }
            } elseif ((int) $account['id'] !== (int) $settings['emergency_pegawai_id'] && !isset($candidates[$nip])) {
                $this->missing[] = $account['id'];
            }
        }
        foreach ($people as $person) {
            $id = $person['menara_id'];
            $account = $byId[$id] ?? null;
            $nip = $person['nip'];
            $name = trim((string) $person['nama']);
            $owners = $byNip[$nip] ?? [];
            $local = $account['id'] ?? $owners[0] ?? null;
            if ($nip !== null && count($candidates[$nip]) > 1) {
                $this->conflicts[] = [$local, $id, 'NIP ganda di Menara'];
                continue;
            }
            if (!AccountAccess::directoryActive($person)) {
                continue;
            }
            if (MenaraPages::identity($id) === null) {
                $this->conflicts[] = [$local, $id, 'ID Menara tidak valid'];
                continue;
            }
            if (!AccountAccess::validNip($nip)) {
                $this->conflicts[] = [$local, $id, 'NIP Menara belum lengkap'];
                continue;
            }
            if ($account === null) {
                if ($owners !== []) {
                    $this->matches[] = [$local, $id];
                }
            } elseif ($owners !== [] && $owners !== [$account['id']]) {
                $this->conflicts[] = [$local, $id, 'NIP Menara sudah digunakan akun lain'];
            } elseif (!$settings['sync_identity']) {
                if ($nip !== $account['nip']) {
                    $this->conflicts[] = [$local, $id, 'Periksa tautan: identitas atau NIP berbeda'];
                }
            } elseif ($name === '') {
                $this->conflicts[] = [$local, $id, 'Nama belum tersedia di Menara'];
            } elseif ($name !== $account['nama'] || $nip !== $account['nip']) {
                $this->update[] = ['id' => (int) $local, 'nama' => $name, 'nip' => $nip];
            }
        }
    }

    public static function relatedPeople(BaseConnection $db): array
    {
        // A linked person's new NIP may not exist locally yet. Include its other owners too.
        $linkedNips = $db->table('menara_pegawai m')->select('m.nip')->join('pegawai p', 'p.menara_id = m.menara_id');
        return $db->table('menara_pegawai')->select('menara_id, nip, nama, status, deleted')
            ->whereIn('menara_id', $db->table('pegawai')->select('menara_id')->where('menara_id IS NOT NULL'))
            ->orWhereIn('nip', $db->table('pegawai')->select('nip'))
            ->orWhereIn('nip', $linkedNips)
            ->orderBy('menara_id')->get()->getResultArray();
    }

    /** Only an exact existing link can disambiguate a live identity from its unowned history. */
    public static function candidatesByNip(array $people, array $owners, array $locals): array
    {
        $groups = [];
        foreach ($people as $row) {
            if ($row['nip'] !== null) {
                $groups[$row['nip']][] = $row;
            }
        }
        foreach ($groups as $nip => $rows) {
            if (count($rows) === 1 || count($locals[$nip] ?? []) !== 1) {
                continue;
            }
            $current = null;
            foreach ($rows as $row) {
                $owner = $owners[$row['menara_id']] ?? null;
                if ($owner === null && AccountAccess::directoryRetired($row)) {
                    continue;
                }
                if ($owner === null || $owner['nip'] !== $row['nip'] || !AccountAccess::validNip($row['nip'])
                    || !AccountAccess::directoryActive($row) || $current !== null) {
                    continue 2;
                }
                $current = $row;
            }
            if ($current !== null) {
                $groups[$nip] = [$current];
            }
        }
        return $groups;
    }

    public function preview(array $options, array $settings, array $state): array
    {
        return [
            'token' => hash('sha256', serialize([$options, $settings, $state['revision'], $this->update,
                $this->matches, $this->missing, $this->revoked, $this->conflicts])),
            'counts' => [
                'Akun sudah tertaut dan ada di Menara' => $this->linked,
                'NIP akun lama yang perlu diperiksa' => count($this->matches),
                'Identitas yang akan diperbarui' => count($this->update),
                'Akun lokal tanpa data Menara' => count($this->missing),
                'Akun tertaut yang ditolak Menara' => count($this->revoked),
                'Konflik identitas' => count($this->conflicts),
            ],
            'ready' => $this->emergencyReady && $state['last_snapshot_at'] && ($state['cursor'] ?? '') !== '',
        ];
    }

    public function conflicts(): array
    {
        return $this->conflicts;
    }

    public function apply(): string
    {
        if (!$this->emergencyReady) {
            throw new DomainException('Tetapkan admin darurat sebelum menjalankan otomatisasi.');
        }
        $now = date('Y-m-d H:i:s');
        foreach ($this->update as &$change) {
            $change['updated_at'] = $now;
        }
        unset($change);
        if ($this->update && $this->db->table('pegawai')->updateBatch($this->update, 'id') === false) {
            throw new RuntimeException('Gagal menyimpan identitas pegawai Menara.');
        }
        return sprintf('%d pembaruan identitas, %d konflik.', count($this->update), count($this->conflicts));
    }
}
