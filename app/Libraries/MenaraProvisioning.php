<?php

namespace App\Libraries;

use CodeIgniter\Database\BaseConnection;
use DomainException;
use RuntimeException;

/** Build the same change set for the admin preview and the scheduler. Never link by name or email. */
final class MenaraProvisioning
{
    private array $create = [];
    private array $update = [];
    private array $matches = [];
    private array $missing = [];
    private array $revoked = [];
    private array $conflicts = [];
    private int $linked = 0;
    private int $excluded = 0;
    private bool $emergencyReady = false;

    public function __construct(private readonly BaseConnection $db, array $settings)
    {
        $people = $db->table('menara_pegawai')->orderBy('menara_id')->get()->getResultArray();
        $accounts = $db->table('pegawai')->select('id, nama, nip, username, menara_id, is_admin, admin_suspended, is_active, sso_only')
            ->orderBy('id')->get()->getResultArray();
        $directory = array_column($people, null, 'menara_id');
        $byNip = $byId = $usernames = [];
        foreach ($accounts as $account) {
            $byNip[$account['nip']][] = $account['id'];
            $usernames[rtrim((string) $account['username'])] = $account['id'];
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
                ++$this->excluded;
                continue;
            }
            if ($account === null && $settings['provision_unit'] !== null && $settings['provision_unit'] !== $person['unit_code']) {
                ++$this->excluded;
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
            if ($account !== null) {
                if ($owners !== [] && $owners !== [$account['id']]) {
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
                continue;
            }
            if ($owners !== []) {
                $this->matches[] = [$local, $id];
                if ($settings['auto_create']) {
                    $this->conflicts[] = [$local, $id, 'NIP sudah ada di MeetingKu. Verifikasi dan tautkan akun lama.'];
                }
                continue;
            }
            if (!$settings['auto_create']) {
                continue;
            }
            if ($name === '') {
                $this->conflicts[] = [null, $id, 'Nama belum tersedia di Menara'];
            } elseif (isset($usernames[$nip])) {
                $this->conflicts[] = [$usernames[$nip], $id, 'Username akun otomatis sudah digunakan di MeetingKu'];
            } else {
                $this->create[] = ['nama' => $name, 'nip' => $nip, 'username' => $nip, 'menara_id' => $id];
            }
        }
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
            'token' => hash('sha256', serialize([$options, $settings, $state['revision'], $this->create, $this->update,
                $this->matches, $this->missing, $this->revoked, $this->conflicts])),
            'counts' => [
                'Akun sudah tertaut dan ada di Menara' => $this->linked,
                'NIP akun lama yang perlu diperiksa' => count($this->matches),
                'Akun baru yang akan dibuat' => count($this->create),
                'Identitas yang akan diperbarui' => count($this->update),
                'Akun lokal tanpa data Menara' => count($this->missing),
                'Akun tertaut yang ditolak Menara' => count($this->revoked),
                'Data di luar cakupan atau nonaktif' => $this->excluded,
                'Konflik identitas' => count($this->conflicts),
            ],
            'changes' => array_slice($this->create, 0, 20),
            'ready' => $this->emergencyReady && $state['last_snapshot_at'] && $state['cursor'] !== null,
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
        // The password column is NOT NULL. An invalid hash has no usable password, including on rollback.
        foreach ($this->create as &$account) {
            $account += ['sso_only' => 1, 'password' => '!', 'created_at' => $now, 'updated_at' => $now];
        }
        unset($account);
        if (($this->update && $this->db->table('pegawai')->updateBatch($this->update, 'id') === false)
            || ($this->create && $this->db->table('pegawai')->insertBatch($this->create) === false)) {
            throw new RuntimeException('Gagal menyimpan identitas pegawai Menara.');
        }
        return sprintf('%d akun baru, %d pembaruan, %d konflik.', count($this->create), count($this->update), count($this->conflicts));
    }
}
