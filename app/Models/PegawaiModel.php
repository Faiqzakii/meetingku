<?php

namespace App\Models;

use App\Libraries\AccountAccess;
use Closure;
use CodeIgniter\Database\Exceptions\DatabaseException;
use CodeIgniter\Model;

class PegawaiModel extends Model
{
    protected $table = 'pegawai';
    protected $primaryKey = 'id';
    protected $useAutoIncrement = true;
    protected $returnType = 'array';
    protected $useSoftDeletes = false;

    protected $allowedFields = [
        'nama',
        'nip',
        'no_hp',
        'username',
        'password',
        'is_admin',
        'terima_notif_offline',
        'terima_notif_zoom',
        'created_at',
        'updated_at'
    ];

    protected $useTimestamps = true;
    protected $createdField = 'created_at';
    protected $updatedField = 'updated_at';

    public function accessPolicy(): AccountAccess
    {
        return new AccountAccess($this->db);
    }

    protected $validationRules = [];
    protected $validationRulesCreate = [
        'nama' => 'required|min_length[3]|max_length[100]',
        'nip' => 'required|min_length[18]|max_length[18]|is_unique[pegawai.nip]',
        'username' => 'required|min_length[3]|max_length[25]|is_unique[pegawai.username]',
        'no_hp' => 'permit_empty|max_length[20]',
        'password' => 'required|min_length[3]',
        'is_admin' => 'permit_empty|in_list[0,1,true,false]',
        'terima_notif_offline' => 'permit_empty|in_list[0,1]',
        'terima_notif_zoom' => 'permit_empty|in_list[0,1]'
    ];
    protected $validationRulesUpdate = [
        'nama' => 'required|min_length[3]|max_length[100]',
        'nip' => 'required|min_length[18]|max_length[18]|is_unique[pegawai.nip,id,{id}]',
        'username' => 'required|min_length[3]|max_length[25]|is_unique[pegawai.username,id,{id}]',
        'no_hp' => 'permit_empty|max_length[20]',
        'password' => 'if_exist|min_length[3]',
        'is_admin' => 'if_exist|in_list[0,1,true,false]',
        'terima_notif_offline' => 'if_exist|in_list[0,1]',
        'terima_notif_zoom' => 'if_exist|in_list[0,1]'
    ];

    public const MANUAL_DISABLED = 'Penambahan manual dan impor Excel tidak tersedia saat SSO atau otomatisasi Menara aktif.';

    public function directory(bool $admin, array $settings): array
    {
        $conflicts = [];
        $identities = [];
        if ($admin) {
            $rows = $this->db->table('menara_conflicts')->select('pegawai_id, menara_id')->get();
            while ($conflict = $rows->getUnbufferedRow('array')) {
                if ($conflict['pegawai_id'] !== null) {
                    $conflicts[$conflict['pegawai_id']] = true;
                }
                if ($conflict['menara_id'] !== null) {
                    $identities[$conflict['menara_id']] = true;
                }
            }
            $rows->freeResult();
        }

        $employees = $this->accessPolicy()->employeeQuery()->select('p.nip')->orderBy('p.nama')->get();
        $list = [];
        while ($employee = $employees->getUnbufferedRow('array')) {
            if ($admin) {
                $employee['effective'] = AccountAccess::canUseApp($employee, $settings);
                $employee['conflict'] = isset($conflicts[$employee['id']])
                    || ($employee['menara_id'] !== null && isset($identities[$employee['menara_id']]));
                $list[] = $employee;
            } elseif (AccountAccess::assignable($employee, $settings)) {
                $list[] = [
                    'nama' => $employee['nama'], 'nip' => $employee['nip'],
                    'is_admin' => AccountAccess::admin($employee),
                ];
            }
        }
        $employees->freeResult();
        return $list;
    }

    public function manualCreationAllowed(?array $settings = null): bool
    {
        $settings ??= (new AccountAccess($this->db))->settings();
        return !$settings['enabled'] && !$settings['auto_create'] && !$settings['sync_identity'];
    }

    public function insert($data = null, bool $returnID = true)
    {
        return $this->insertLocal($data, $returnID, false);
    }

    public function createBootstrapAdmin(array $data): bool
    {
        $data['is_admin'] = true;
        return $this->insertLocal($data, false, true);
    }

    private function insertLocal($data, bool $returnID, bool $bootstrap)
    {
        $this->validationRules = $this->validationRulesCreate;
        // A spreadsheet may span a mode change. Commit each row independently under the settings lock.
        return $this->withLockedSettings(function (array $settings) use ($data, $returnID, $bootstrap) {
            if ($bootstrap) {
                if ($this->db->table('menara_pegawai')->where('nip', $data['nip'])->countAllResults() > 0) {
                    $this->ensureValidation();
                    $this->validation->reset()->setError('nip', 'Gunakan NIP admin darurat yang tidak terdaftar di Menara.');
                    return false;
                }
            } elseif (!$this->manualCreationAllowed($settings)) {
                $this->ensureValidation();
                $this->validation->reset()->setError('mode', self::MANUAL_DISABLED);
                return false;
            }

            try {
                $result = parent::insert($data, $returnID);
            } catch (DatabaseException $e) {
                $error = $this->db->error();
                $isConstraintFailure = match ($this->db->DBDriver) {
                    'MySQLi' => in_array((int) ($e->getCode() ?: $error['code']), [1048, 1062, 1265, 1364, 1406, 3819, 4025], true),
                    'SQLite3' => ((int) $error['code'] & 0xff) === 19 || preg_match('/\\b(?:UNIQUE|NOT NULL|CHECK|FOREIGN KEY) constraint failed\\b/i', $e->getMessage()) === 1,
                    'Postgre' => preg_match('/violates .+ constraint|value too long for type/i', $e->getMessage()) === 1,
                    default => false,
                };
                if (!$isConstraintFailure) {
                    throw $e;
                }
                $result = false;
            }
            if ($result === false && !$this->validation->getErrors()) {
                foreach ($this->doErrors() as $field => $message) {
                    $this->validation->setError($field, $message);
                }
            }
            return $result;
        });
    }

    public function update($id = null, $data = null): bool
    {
        $this->validationRules = $this->validationRulesUpdate;
        if (is_array($data) && (is_int($id) || is_string($id))) {
            $data['id'] = $id;
            $this->validationRules['id'] = 'required|is_natural_no_zero';
        } else {
            foreach (['nip', 'username'] as $field) {
                $this->validationRules[$field] = str_replace(',id,{id}', '', $this->validationRules[$field]);
            }
        }
        return parent::update($id, $data);
    }

    public function validate($row): bool
    {
        if (is_array($row) && is_bool($row['is_admin'] ?? null)) {
            $row['is_admin'] = (int) $row['is_admin'];
        }

        return parent::validate($row);
    }

    public static function revision(array $pegawai): string
    {
        return hash('sha256', serialize($pegawai));
    }

    public function editPermissions(array $pegawai): array
    {
        $linked = $pegawai['menara_id'] !== null;
        $ssoOnly = bool_val($pegawai['sso_only'] ?? false);
        return [
            'editIdentity' => !$linked,
            'editCredentials' => !$ssoOnly,
            'canPromote' => $pegawai['is_active'] && (!$linked || AccountAccess::eligible($this->accessPolicy()->employee((int) $pegawai['id']))),
        ];
    }

    public function updateFromRevision(int $id, string $revision, array $data): string
    {
        return $this->withLockedEmployee($id, function (array $pegawai) use ($id, $revision, $data): string {
            if (!hash_equals(self::revision($pegawai), $revision)) {
                return 'stale';
            }
            $confirm = ($data['confirm_admin'] ?? null) === '1' && ($data['is_admin'] ?? null) === '1';
            unset($data['confirm_admin']);

            foreach ($data as $field => $value) {
                if ($field !== 'password' && (
                    $value === ($pegawai[$field] ?? '')
                    || ($field === 'is_admin' && in_array($value, ['0', '1'], true) && bool_val($value) === bool_val($pegawai['is_admin']))
                )) {
                    unset($data[$field]);
                }
            }

            $permissions = $this->editPermissions($pegawai);
            if (!$permissions['editIdentity'] && (array_key_exists('nama', $data) || array_key_exists('nip', $data))) {
                return 'identity';
            }
            if (!$permissions['editCredentials'] && (array_key_exists('username', $data) || array_key_exists('password', $data))) {
                return 'credentials';
            }
            if (!$permissions['canPromote'] && ($confirm || bool_val($data['is_admin'] ?? false))) {
                return 'revoked';
            }
            $clearHold = $pegawai['admin_suspended'] && ($confirm || ($data['is_admin'] ?? null) === '0');
            if ($data === [] && !$clearHold) {
                return 'unchanged';
            }
            if ($data !== [] && !$this->update($id, $data)) {
                return 'invalid';
            }
            if ($clearHold) {
                $this->db->table('pegawai')->where('id', $id)->update(['admin_suspended' => 0]);
            }
            return 'updated';
        });
    }

    public function deleteWithoutActiveBookings(int $id): string
    {
        return $this->withLockedEmployee($id, function (array $pegawai, array $settings) use ($id): string {
            if ($pegawai['menara_id'] !== null || bool_val($pegawai['sso_only'] ?? false)
                || !$this->manualCreationAllowed($settings)) {
                return 'managed';
            }
            // Lock existing bookings too: a past or cancelled booking may be rescheduled.
            $bookings = $this->db->table('meeting')->select('status, waktu_selesai')
                ->where('pegawai_id', $id);
            $result = $this->db->query($bookings->getCompiledSelect() . $this->rowLock());
            if ($result === false) {
                return 'failed';
            }

            $now = date('Y-m-d H:i:s');
            while ($booking = $result->getUnbufferedRow('array')) {
                if (in_array($booking['status'], ['pending', 'approved'], true) && $booking['waktu_selesai'] > $now) {
                    $result->freeResult();
                    return 'bookings';
                }
            }
            $result->freeResult();

            return $this->delete($id) ? 'deleted' : 'failed';
        });
    }

    private function withLockedEmployee(int $id, Closure $write): string
    {
        $result = $this->withLockedSettings(function (array $settings) use ($id, $write): string {
            if ((int) $settings['emergency_pegawai_id'] === $id) {
                return 'emergency';
            }
            $employee = $this->db->table($this->table)->where('id', $id);
            $result = $this->db->query($employee->getCompiledSelect() . $this->rowLock());
            if ($result === false) {
                return 'failed';
            }
            $pegawai = $result->getRowArray();
            $result->freeResult();
            if ($pegawai === null) {
                return 'missing';
            }

            return $write($pegawai, $settings);
        });
        return $result === false ? 'failed' : $result;
    }

    private function withLockedSettings(Closure $write): mixed
    {
        if ($this->db->transDepth !== 0 || !$this->db->transBegin()) {
            throw new DatabaseException('Gagal memulai transaksi pegawai.');
        }
        $committed = false;
        try {
            $access = $this->accessPolicy();
            $settings = $access->settings(true);
            if ((!is_cli() || session('logged_in')) && !$access->lockedAdmin($settings, (int) session('pegawai_id'))) {
                $this->ensureValidation();
                $this->validation->reset()->setError('access', 'Akses admin sudah berubah. Masuk kembali untuk melanjutkan.');
                return false;
            }
            $result = $write($settings);
            if ($result === false || !$this->db->transStatus()) {
                return false;
            }
            $committed = $this->db->transCommit();
            if (!$committed) {
                throw new DatabaseException('Gagal menyimpan transaksi pegawai.');
            }
            return $result;
        } finally {
            if (!$committed) {
                $this->db->transRollback();
                $this->db->resetTransStatus();
            }
        }
    }

    private function rowLock(): string
    {
        // SQLite's read snapshot cannot be promoted to a write after another writer commits.
        return $this->db->DBDriver === 'SQLite3' ? '' : ' FOR UPDATE';
    }

    protected function doErrors(): array
    {
        $message = strtolower($this->db->error()['message'] ?? '');

        return match (true) {
            $message === '' => [],
            str_contains($message, 'duplicate') || str_contains($message, 'unique') => match (true) {
                str_contains($message, 'username') => ['username' => 'Username sudah digunakan'],
                str_contains($message, 'nip') => ['nip' => 'NIP sudah digunakan'],
                default => ['error' => 'Data pegawai sudah digunakan.'],
            },
            default => ['error' => 'Data pegawai tidak dapat disimpan.'],
        };
    }

    protected $validationMessages = [
        'nama' => [
            'required' => 'Nama harus diisi',
            'min_length' => 'Nama minimal 3 karakter',
            'max_length' => 'Nama maksimal 100 karakter'
        ],
        'nip' => [
            'required' => 'NIP harus diisi',
            'min_length' => 'NIP harus 18 karakter',
            'max_length' => 'NIP harus 18 karakter',
            'is_unique' => 'NIP sudah digunakan'
        ],
        'username' => [
            'required' => 'Username harus diisi',
            'min_length' => 'Username minimal 3 karakter',
            'max_length' => 'Username maksimal 25 karakter',
            'is_unique' => 'Username sudah digunakan'
        ],
        'no_hp' => [
            'max_length' => 'Nomor HP maksimal 20 karakter',
        ],
        'password' => [
            'min_length' => 'Password minimal 3 karakter'
        ],
        'is_admin' => [
            'in_list' => 'Status admin tidak valid'
        ]
    ];

    protected $beforeInsert = ['hashPassword', 'boolToPgString'];
    protected $beforeUpdate = ['hashPassword', 'boolToPgString'];

    protected function hashPassword(array $data)
    {
        if (!isset($data['data']['password']) || empty($data['data']['password'])) {
            unset($data['data']['password']);
            return $data;
        }

        $data['data']['password'] = password_hash($data['data']['password'], PASSWORD_DEFAULT);
        return $data;
    }

    /**
     * Convert values to native PHP bool for boolean columns.
     * Works with both MySQL TINYINT(1) and PostgreSQL boolean.
     */
    protected function boolToPgString(array $data): array
    {
        // is_admin is a PostgreSQL BOOLEAN column → native PHP bool
        if (isset($data['data']['is_admin'])) {
            $data['data']['is_admin'] = bool_val($data['data']['is_admin']);
        }
        // terima_notif_offline and terima_notif_zoom are SMALLINT → integer 0/1
        foreach (['terima_notif_offline', 'terima_notif_zoom'] as $field) {
            if (isset($data['data'][$field])) {
                $data['data'][$field] = $data['data'][$field] ? 1 : 0;
            }
        }
        return $data;
    }
}
