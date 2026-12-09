<?php

namespace App\Filters;

use App\Models\PegawaiModel;
use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;

class CurrentIdentityFilter implements FilterInterface
{
    public function before(RequestInterface $request, $arguments = null)
    {
        if (empty($_SESSION['logged_in']) && $request->getCookie(config('Session')->cookieName) === null) {
            return;
        }

        $session = session();
        if (!$session->get('logged_in')) {
            return;
        }

        $id = (int) $session->get('pegawai_id');
        $fingerprint = $session->get('password_fingerprint');
        // An unbound legacy session cannot establish that its password is still current.
        $pegawai = $id > 0 && is_string($fingerprint)
            ? model(PegawaiModel::class)->select('nama, username, is_admin, password')->find($id)
            : null;

        if ($pegawai === null || !hash_equals(hash('sha256', $pegawai['password']), $fingerprint)) {
            $session->remove(['logged_in', 'pegawai_id', 'nama', 'username', 'is_admin', 'password_fingerprint']);
            $session->regenerate(true);
            return;
        }

        $session->set([
            'nama' => $pegawai['nama'],
            'username' => $pegawai['username'],
            'is_admin' => bool_val($pegawai['is_admin']),
        ]);
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
    }
}
