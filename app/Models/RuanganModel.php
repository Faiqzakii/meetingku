<?php

namespace App\Models;

use App\Libraries\AccountAccess;
use Closure;
use CodeIgniter\Database\BaseBuilder;
use CodeIgniter\Database\Exceptions\DatabaseException;
use CodeIgniter\Model;
use DateTimeImmutable;

class RuanganModel extends Model
{
    protected $table = 'ruangan';
    protected $primaryKey = 'id';
    protected $useAutoIncrement = true;
    protected $returnType = 'array';
    protected $useSoftDeletes = false;

    protected $allowedFields = ['nama_ruangan', 'tipe', 'is_active'];

    protected $useTimestamps = true;
    protected $createdField = 'created_at';
    protected $updatedField = 'updated_at';

    protected $validationRules = [
        'id' => 'permit_empty|is_natural_no_zero',
        'nama_ruangan' => 'required|min_length[3]|max_length[100]|is_unique[ruangan.nama_ruangan,id,{id}]',
        'tipe' => 'required|in_list[Online,Offline,Hybrid]'
    ];

    protected $validationMessages = [
        'nama_ruangan' => [
            'required' => 'Nama ruangan harus diisi',
            'min_length' => 'Nama ruangan minimal 3 karakter',
            'max_length' => 'Nama ruangan maksimal 100 karakter',
            'is_unique' => 'Nama ruangan sudah digunakan'
        ],
        'tipe' => [
            'required' => 'Tipe ruangan harus diisi',
            'in_list' => 'Tipe ruangan harus Online, Offline, atau Hybrid'
        ]
    ];

    public function writeAsAdmin(int $actor, Closure $write): bool
    {
        if ($this->db->transDepth !== 0 || !$this->db->transBegin()) {
            throw new DatabaseException('Gagal memulai transaksi ruangan.');
        }
        $committed = false;
        try {
            $access = new AccountAccess($this->db);
            if (!$access->lockedAdmin($access->settings(true), $actor) || !$write()) {
                return false;
            }
            $committed = $this->db->transStatus() && $this->db->transCommit();
            return $committed;
        } finally {
            if (!$committed) {
                $this->db->transRollback();
                $this->db->resetTransStatus();
            }
        }
    }

    public function canDelete($ruanganId)
    {
        return $this->db->table('meeting')
            ->select('id')
            ->where('ruangan_id', $ruanganId)
            ->get(1)
            ->getRowArray() === null;
    }

    public function getActiveRooms()
    {
        return $this->where('is_active', true)->findAll();
    }

    /**
     * Use the caller's transaction and connection so assignment and deactivation cannot race.
     */
    public function lockBookingRoom(int $id, ?int $existingRoomId = null): ?array
    {
        if ($this->db->DBDriver === 'SQLite3') {
            // A zero-row write takes SQLite's transaction writer lock without changing data.
            $table = $this->db->protectIdentifiers($this->table, true);
            if (!$this->db->query("UPDATE {$table} SET id = id WHERE 1 = 0")) {
                throw new DatabaseException('Could not lock the room for booking.');
            }
        }

        $room = $this->getBookingRow(
            $this->db->table($this->table)->where('id', $id),
            in_array($this->db->DBDriver, ['Postgre', 'MySQLi'], true),
        );

        return $room !== null && ($id === $existingRoomId || bool_val($room['is_active'])) ? $room : null;
    }

    public function hasApprovedOverlap(int $ruanganId, string $start, string $end, ?int $excludeMeetingId = null): bool
    {
        $builder = $this->db->table('meeting')
            ->select('id')
            ->where('ruangan_id', $ruanganId)
            ->where('status', 'approved')
            ->where('waktu_mulai <', $end)
            ->where('waktu_selesai >', $start);
        if ($excludeMeetingId !== null) {
            $builder->where('id !=', $excludeMeetingId);
        }

        // InnoDB uses a current read with FOR UPDATE even if the caller has an older read snapshot.
        return $this->getBookingRow($builder->limit(1), $this->db->DBDriver === 'MySQLi') !== null;
    }

    private function getBookingRow(BaseBuilder $builder, bool $forUpdate): ?array
    {
        $result = $this->db->query($builder->getCompiledSelect() . ($forUpdate ? ' FOR UPDATE' : ''));
        if ($result === false) {
            throw new DatabaseException('Could not read current booking data.');
        }

        return $result->getRowArray();
    }

    public function getMeetings(int $ruanganId, string $date, bool $loggedIn): array
    {
        $nextDate = (new DateTimeImmutable($date))->modify('+1 day')->format('Y-m-d');
        $builder = $this->db->table('meeting')
            ->select('meeting.id, meeting.nama_keg, meeting.waktu_mulai, meeting.waktu_selesai, meeting.status, meeting.ruangan_id')
            ->where('meeting.ruangan_id', $ruanganId)
            ->where('meeting.waktu_mulai <', $nextDate . ' 00:00:00')
            ->where('meeting.waktu_selesai >', $date . ' 00:00:00')
            ->orderBy('meeting.waktu_mulai', 'ASC');

        if ($loggedIn) {
            $builder->select('pegawai.nama as nama_pegawai')
                ->join('pegawai', 'pegawai.id = meeting.pegawai_id', 'left');
        } else {
            $builder->where('meeting.status', 'approved');
        }

        return $builder->get()->getResultArray();
    }
}
