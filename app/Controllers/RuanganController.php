<?php

namespace App\Controllers;

use App\Models\RuanganModel;
use CodeIgniter\Controller;
use CodeIgniter\Database\Exceptions\DatabaseException;
use CodeIgniter\Exceptions\PageNotFoundException;
use DateTimeImmutable;

class RuanganController extends Controller
{
    protected $ruanganModel;

    public function __construct()
    {
        $this->ruanganModel = new RuanganModel();
    }

    protected function isAdmin()
    {
        return session()->get('is_admin') === true;
    }

    public function index()
    {
        if (!session()->get('logged_in')) {
            return redirect()->to('auth/login');
        }

        $data['ruangan'] = $this->ruanganModel->findAll();
        $data['isAdmin'] = session()->get('is_admin') ?? false;
        return view('ruangan/index', $data);
    }

    public function create()
    {
        if (!$this->isAdmin()) {
            return redirect()->back()->with('error', 'Hanya admin yang dapat membuat ruangan baru');
        }

        $data = [
            'nama_ruangan' => $this->request->getPost('nama_ruangan'),
            'tipe' => $this->request->getPost('tipe'),
            'is_active' => bool_val($this->request->getPost('is_active'))
        ];

        $created = $this->ruanganModel->writeAsAdmin(
            (int) session('pegawai_id'),
            fn (): bool => $this->ruanganModel->insert($data, false),
        );
        if (!$created) {
            $errors = array_intersect_key($this->ruanganModel->errors(), $data);
            return redirect()->to('/ruangan')
                ->with('error', $errors ? implode(' ', $errors) : 'Gagal menyimpan data ruangan')
                ->withInput();
        }

        return redirect()->to('/ruangan')->with('success', 'Ruangan berhasil ditambahkan');
    }

    public function edit($id = null)
    {
        if (!$this->isAdmin()) {
            return redirect()->back()->with('error', 'Hanya admin yang dapat mengubah data ruangan');
        }

        $ruangan = $this->ruanganModel->find($id);
        if (!$ruangan) {
            return redirect()->to('/ruangan')->with('error', 'Ruangan tidak ditemukan');
        }

        $data['ruangan'] = $ruangan;
        $data['isAdmin'] = true;
        return view('ruangan/edit', $data);
    }

    public function update($id = null)
    {
        if (!$this->isAdmin()) {
            return redirect()->back()->with('error', 'Hanya admin yang dapat mengubah data ruangan');
        }

        $ruangan = $this->ruanganModel->find($id);
        if (!$ruangan) {
            return redirect()->to('/ruangan')->with('error', 'Ruangan tidak ditemukan');
        }

        $data = [
            'id' => $ruangan['id'],
            'nama_ruangan' => $this->request->getPost('nama_ruangan'),
            'tipe' => $this->request->getPost('tipe'),
            'is_active' => bool_val($this->request->getPost('is_active'))
        ];

        $updated = $this->ruanganModel->writeAsAdmin(
            (int) session('pegawai_id'),
            fn (): bool => $this->ruanganModel->update($ruangan['id'], $data),
        );
        if (!$updated) {
            $errors = array_intersect_key($this->ruanganModel->errors(), $data);
            return redirect()->to('/ruangan/edit/' . $ruangan['id'])
                ->with('error', $errors ? implode(' ', $errors) : 'Gagal memperbarui data ruangan')
                ->withInput();
        }

        return redirect()->to('/ruangan')->with('success', 'Data ruangan berhasil diupdate');
    }

    public function delete($id = null)
    {
        if (!$this->isAdmin()) {
            return redirect()->back()->with('error', 'Hanya admin yang dapat menghapus ruangan');
        }

        $ruangan = $this->ruanganModel->find($id);
        if (!$ruangan) {
            return redirect()->to('/ruangan')->with('error', 'Ruangan tidak ditemukan');
        }

        if (!$this->ruanganModel->canDelete($id)) {
            return redirect()->to('/ruangan')->with(
                'error',
                'Ruangan tidak dapat dihapus karena sudah digunakan untuk rapat. Nonaktifkan ruangan agar riwayat rapat tetap tersimpan.',
            );
        }

        try {
            $deleted = $this->ruanganModel->writeAsAdmin(
                (int) session('pegawai_id'),
                fn (): bool => $this->ruanganModel->delete($id),
            );
        } catch (DatabaseException $e) {
            // A booking can reference the room after the precheck.
            log_message('error', 'Could not delete room {id}: {message}', ['id' => $id, 'message' => $e->getMessage()]);
            $deleted = false;
        }
        if (!$deleted) {
            return redirect()->to('/ruangan')->with('error', 'Gagal menghapus data ruangan');
        }

        return redirect()->to('/ruangan')->with('success', 'Data ruangan berhasil dihapus');
    }

    public function meetings($id = null)
    {
        $roomId = filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($roomId === false || !($ruangan = $this->ruanganModel->find($roomId))) {
            throw PageNotFoundException::forPageNotFound('Ruangan tidak ditemukan.');
        }

        $date = $this->request->getGet('date');
        $parsedDate = is_string($date) && preg_match('/^[1-9]\d{3}-\d{2}-\d{2}$/D', $date)
            ? DateTimeImmutable::createFromFormat('!Y-m-d', $date)
            : false;
        if ($parsedDate === false || $parsedDate->format('Y-m-d') !== $date) {
            $date = date('Y-m-d');
        }

        $loggedIn = (bool) session()->get('logged_in');
        $isAdmin = $loggedIn && $this->isAdmin();
        if ($loggedIn) {
            $this->response->setHeader('Cache-Control', 'private, no-store');
        }

        $meetings = $this->ruanganModel->getMeetings($roomId, $date, $loggedIn);
        $events = array_map(static function (array $meeting) use ($ruangan, $loggedIn): array {
            return [
                'id' => $meeting['id'],
                'title' => $meeting['nama_keg'],
                'start' => str_replace(' ', 'T', $meeting['waktu_mulai']),
                'end' => str_replace(' ', 'T', $meeting['waktu_selesai']),
                'extendedProps' => [
                    'ruangan' => $ruangan['nama_ruangan'],
                    'ruangan_id' => (int) $ruangan['id'],
                    'tipe' => $ruangan['tipe'],
                    'status' => $meeting['status'],
                    'pegawai' => $loggedIn ? ($meeting['nama_pegawai'] ?? null) : null,
                    'jumlah_peserta' => null,
                    'fasilitas' => '',
                    'canManage' => false,
                ],
            ];
        }, $meetings);

        return view('ruangan/meetings', [
            'meetings' => $meetings,
            'ruangan' => $ruangan,
            'date' => $date,
            'loggedIn' => $loggedIn,
            'isAdmin' => $isAdmin,
            'events' => $events,
            'approvedMeeting' => null,
            'actionResult' => null,
        ]);
    }
}
