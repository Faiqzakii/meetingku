<?php

namespace App\Libraries;

use App\Models\WaMessageQueueModel;
use CodeIgniter\Database\BaseBuilder;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\Exceptions\DatabaseException;

final readonly class AccountAccess
{
    public const UNIT_CODE = '6500';
    public const UNIT_ORIGINS = ['unit_link', 'unit_create'];

    public function __construct(private BaseConnection $db)
    {
    }

    public function settings(bool $lock = false): array
    {
        $query = $this->db->table('sso_settings')
            ->select('id, enabled, emergency_pegawai_id, sync_identity, unit_auto_link, unit_auto_create')
            ->where('id', 1)->getCompiledSelect();
        if ($lock && $this->db->DBDriver !== 'SQLite3') {
            $query .= ' FOR UPDATE';
        }
        $settings = $this->db->query($query)->getRowArray();
        foreach (['enabled', 'unit_auto_link', 'unit_auto_create'] as $flag) {
            if (!in_array($settings[$flag] ?? null, [0, '0', 1, '1'], true)) {
                throw new DatabaseException('Pengaturan login tidak tersedia.');
            }
        }

        return $settings;
    }

    public function employeeQuery(): BaseBuilder
    {
        return $this->db->table('pegawai p')
            ->select('p.id, p.nama, p.username, p.is_admin, p.is_active, p.menara_id, p.sso_only, p.admin_suspended, '
                . 'p.menara_origin, p.unit_suspended, m.menara_id AS matched_id, m.status, m.deleted, m.unit_code')
            ->join('menara_pegawai m', 'm.menara_id = p.menara_id', 'left');
    }

    public function employee(int $id, bool $lock = false): ?array
    {
        return $this->employeeRow($this->employeeQuery()->where('p.id', $id), $lock);
    }

    public function lockForLink(int $id): ?array
    {
        $query = $this->employeeQuery()->select('p.nip, p.access_version')->where('p.id', $id);
        return $this->employeeRow($query, true);
    }

    private function employeeRow(BaseBuilder $builder, bool $lock): ?array
    {
        $query = $builder->getCompiledSelect();
        if ($lock && $this->db->DBDriver !== 'SQLite3') {
            // PostgreSQL cannot lock the nullable side of the directory LEFT JOIN.
            $query .= $this->db->DBDriver === 'Postgre' ? ' FOR UPDATE OF p' : ' FOR UPDATE';
        }

        return $this->db->query($query)->getRowArray();
    }

    public static function canUseApp(?array $employee, array $settings): bool
    {
        if (!self::eligible($employee)) {
            return false;
        }
        return $settings['enabled']
            ? $employee['menara_id'] !== null || self::isEmergency($employee, $settings)
            : !$employee['sso_only'];
    }

    public static function assignable(?array $employee, array $settings): bool
    {
        return $employee !== null && self::canUseApp($employee, $settings)
            && !self::isEmergency($employee, $settings);
    }

    public function recipient(int $id): ?array
    {
        $employee = $this->employeeQuery()->select('p.no_hp')->where('p.id', $id)->get()->getRowArray();

        return self::eligible($employee) ? $employee : null;
    }

    public function revoke(array $ids): void
    {
        // A session cannot revive if the employee returns before their next request.
        foreach (array_chunk($ids, 500) as $chunk) {
            if (!$this->db->table('pegawai')->whereIn('id', $chunk)->set('access_version', 'access_version + 1', false)->update()) {
                throw new DatabaseException('Pencabutan akses tidak tersimpan.');
            }
            (new WaMessageQueueModel($this->db))->cancelPendingPersonal($chunk);
        }
    }

    public static function directoryActive(?array $record): bool
    {
        return $record !== null && in_array($record['deleted'], [0, '0'], true)
            && in_array($record['status'], ['AKTIF', 'CUTI'], true);
    }

    public static function directoryRetired(array $record): bool
    {
        return in_array($record['deleted'], [1, '1'], true)
            || (in_array($record['deleted'], [0, '0'], true) && in_array($record['status'], ['PENSIUN', 'PINDAH', 'NON_AKTIF'], true));
    }

    public static function validNip(mixed $nip): bool
    {
        return is_string($nip) && preg_match('/\A[0-9]{18}\z/', $nip) === 1;
    }

    public static function admin(array $employee): bool
    {
        return bool_val($employee['is_admin']) && !$employee['admin_suspended'];
    }

    public static function unitManaged(array $employee): bool
    {
        return in_array($employee['menara_origin'] ?? null, self::UNIT_ORIGINS, true);
    }

    public static function unitAllowed(array $employee): bool
    {
        return !self::unitManaged($employee)
            || (empty($employee['unit_suspended']) && ($employee['unit_code'] ?? null) === self::UNIT_CODE);
    }

    public static function eligible(?array $employee): bool
    {
        if ($employee === null || (int) $employee['is_active'] !== 1 || !self::unitAllowed($employee)) {
            return false;
        }

        // MySQL collation may fold case; Menara identifiers are opaque and case-sensitive.
        return $employee['menara_id'] === null ? !$employee['sso_only']
            : $employee['matched_id'] === $employee['menara_id'] && self::directoryActive($employee);
    }

    public static function isEmergency(array $employee, array $settings): bool
    {
        return (int) $settings['emergency_pegawai_id'] === (int) $employee['id']
            && self::admin($employee) && !$employee['sso_only'] && $employee['menara_id'] === null
            && (int) $employee['is_active'] === 1;
    }

    public function localLogin(string $username, #[\SensitiveParameter] string $password): bool
    {
        $employee = $this->employeeQuery()->select('p.password, p.access_version')
            ->where('p.username', $username)->get()->getRowArray();
        if (!self::eligible($employee) || bool_val($employee['sso_only'] ?? false)
            || !password_verify($password, $employee['password'])) {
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
        $employee = $this->employeeQuery()->select('p.access_version')
            ->where('p.menara_id', $verified['sso_menara_id'])->get()->getRowArray();
        if (!self::eligible($employee) || $employee['menara_id'] !== $verified['sso_menara_id']
            || !$this->settings()['enabled']) {
            return false;
        }
        self::signIn($employee, ['auth_method' => 'sso'] + $verified);

        return true;
    }

    public function refresh(): void
    {
        $employee = $this->sessionEmployee();
        if ($employee === null) {
            self::clear();
            return;
        }

        session()->set(self::profile($employee));
    }

    public function currentAdmin(array $settings): bool
    {
        if (!session('logged_in') || (int) session('pegawai_id') < 1) {
            return false;
        }
        $employee = $this->sessionEmployee($settings);
        return $employee !== null && self::admin($employee);
    }

    public function lockedAdmin(array $settings, int $actor): bool
    {
        return $this->lockedSession($settings, $actor, requireAdmin: true);
    }

    /** Call after taking the settings lock so a concurrent revocation cannot race the write. */
    public function lockedSession(array $settings, int $actor, bool $requireAdmin = false): bool
    {
        if ($actor < 1 || !session('logged_in') || $actor !== (int) session('pegawai_id')) {
            return false;
        }
        $employee = $this->sessionEmployee($settings, true);
        return $employee !== null && (!$requireAdmin || self::admin($employee));
    }

    private function sessionEmployee(?array $settings = null, bool $lock = false): ?array
    {
        $session = session();
        $method = $session->get('auth_method') ?? 'local';
        $query = $this->employeeQuery()->select('p.access_version')->where('p.id', (int) $session->get('pegawai_id'));
        if ($method !== 'sso') {
            $query->select('p.password');
        }
        $employee = $this->employeeRow($query, $lock);
        if (!self::eligible($employee) || (int) $employee['access_version'] !== (int) $session->get('access_version')
            || !$this->sessionMatches($employee, $method, $settings ?? $this->settings())) {
            return null;
        }
        return $employee;
    }

    private function sessionMatches(array $employee, string $method, array $settings): bool
    {
        $session = session();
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
            'local' => !bool_val($settings['enabled']) && !bool_val($employee['sso_only'] ?? false),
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
            'is_admin' => self::admin($employee),
            'access_version' => (int) $employee['access_version'],
        ];
    }

    public static function clear(): void
    {
        $session = session();
        $session->remove([
            'logged_in', 'pegawai_id', 'nama', 'username', 'is_admin', 'password_fingerprint', 'auth_method', 'access_version',
            'sso_menara_id', 'sso_id_token', 'sso_expires_at', 'sso_transaction', 'sso_issuer', 'redirect_url',
            'meeting_form_tokens', 'meeting_action_origins', 'csrf_channel',
        ]);
        $session->removeTempdata('menara_selection');
        $session->removeTempdata('menara_links');
        $session->removeTempdata('menara_unit_review');
        $session->removeTempdata('meeting_form_retries');
        $session->removeTempdata('meeting_action_results');
        $session->regenerate(true);
    }
}
