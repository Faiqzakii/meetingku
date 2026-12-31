<?php

namespace App\Libraries;

use CodeIgniter\Database\BaseBuilder;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\Exceptions\DatabaseException;

final readonly class AccountAccess
{
    public function __construct(private BaseConnection $db)
    {
    }

    public function settings(bool $lock = false): array
    {
        $query = $this->db->table('sso_settings')->where('id', 1)->getCompiledSelect();
        if ($lock && $this->db->DBDriver !== 'SQLite3') {
            $query .= ' FOR UPDATE';
        }
        $settings = $this->db->query($query)->getRowArray();
        if ($settings === null || !in_array($settings['enabled'], [0, '0', 1, '1'], true)) {
            throw new DatabaseException('Pengaturan login tidak tersedia.');
        }

        return $settings;
    }

    public function employeeQuery(): BaseBuilder
    {
        return $this->db->table('pegawai p')
            ->select('p.id, p.nama, p.username, p.is_admin, p.is_active, p.menara_id, m.menara_id AS matched_id, m.status, m.deleted')
            ->join('menara_pegawai m', 'm.menara_id = p.menara_id', 'left');
    }

    public static function eligible(?array $employee): bool
    {
        if ($employee === null || (int) $employee['is_active'] !== 1) {
            return false;
        }

        // MySQL collation may fold case; Menara identifiers are opaque and case-sensitive.
        return $employee['menara_id'] === null || (
            $employee['matched_id'] === $employee['menara_id']
            && in_array($employee['deleted'], [0, '0'], true)
            && in_array($employee['status'], ['AKTIF', 'CUTI'], true)
        );
    }

    public static function isEmergency(array $employee, array $settings): bool
    {
        return (int) $settings['emergency_pegawai_id'] === (int) $employee['id']
            && bool_val($employee['is_admin']) && $employee['menara_id'] === null
            && (int) $employee['is_active'] === 1;
    }

    public function localLogin(string $username, #[\SensitiveParameter] string $password): bool
    {
        $employee = $this->employeeQuery()->select('p.password')->where('p.username', $username)->get()->getRowArray();
        if (!self::eligible($employee) || !password_verify($password, $employee['password'])) {
            return false;
        }
        $settings = $this->settings();
        $emergency = self::isEmergency($employee, $settings);
        if ($settings['enabled'] && !$emergency) {
            return false;
        }
        if ($emergency && !$this->db->table('auth_logs')->insert([
            'pegawai_id' => $employee['id'], 'event' => 'emergency_login', 'created_at' => date('Y-m-d H:i:s'),
        ])) {
            throw new DatabaseException('Login darurat tidak dapat dicatat.');
        }

        self::signIn($employee, [
            'password_fingerprint' => hash('sha256', $employee['password']),
            'auth_method' => $emergency ? 'emergency' : 'local',
        ]);

        return true;
    }

    public function ssoLogin(#[\SensitiveParameter] array $verified): bool
    {
        $employee = $this->employeeQuery()->where('p.menara_id', $verified['sso_menara_id'])->get()->getRowArray();
        if (!self::eligible($employee) || $employee['menara_id'] !== $verified['sso_menara_id']
            || !$this->settings()['enabled']) {
            return false;
        }
        self::signIn($employee, ['auth_method' => 'sso'] + $verified);

        return true;
    }

    public function refresh(): void
    {
        $session = session();
        $method = $session->get('auth_method') ?? 'local';
        $query = $this->employeeQuery()->where('p.id', (int) $session->get('pegawai_id'));
        if ($method !== 'sso') {
            $query->select('p.password');
        }
        $employee = $query->get()->getRowArray();
        if (!self::eligible($employee) || !$this->sessionMatches($employee, $method)) {
            self::clear();
            return;
        }

        $session->set(self::profile($employee));
    }

    private function sessionMatches(array $employee, string $method): bool
    {
        $session = session();
        $settings = $this->settings();
        if ($method === 'sso') {
            $deadline = $session->get('sso_expires_at');
            return $settings['enabled'] && is_int($deadline) && $deadline > time()
                && $employee['menara_id'] !== null && $employee['menara_id'] === $session->get('sso_menara_id');
        }

        $fingerprint = $session->get('password_fingerprint');
        if (!is_string($fingerprint) || !hash_equals(hash('sha256', $employee['password']), $fingerprint)) {
            return false;
        }

        return match ($method) {
            'emergency' => self::isEmergency($employee, $settings),
            'local' => !$settings['enabled'],
            default => false,
        };
    }

    private static function signIn(array $employee, #[\SensitiveParameter] array $binding): void
    {
        self::clear();
        session()->set(['logged_in' => true, 'pegawai_id' => (int) $employee['id']] + self::profile($employee) + $binding);
    }

    private static function profile(array $employee): array
    {
        return [
            'nama' => $employee['nama'],
            'username' => $employee['username'],
            'is_admin' => bool_val($employee['is_admin']),
        ];
    }

    public static function clear(): void
    {
        $session = session();
        $session->remove([
            'logged_in', 'pegawai_id', 'nama', 'username', 'is_admin', 'password_fingerprint', 'auth_method',
            'sso_menara_id', 'sso_id_token', 'sso_expires_at', 'sso_transaction', 'sso_issuer', 'redirect_url',
        ]);
        $session->regenerate(true);
    }
}
