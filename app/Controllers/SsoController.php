<?php

namespace App\Controllers;

use App\Libraries\SsoSettings;
use CodeIgniter\Database\Exceptions\DatabaseException;
use CodeIgniter\HTTP\RedirectResponse;
use DomainException;

final class SsoController extends BaseController
{
    public function index(): string
    {
        $this->response->setHeader('Cache-Control', 'private, no-store');
        return view('auth/settings', (new SsoSettings(db_connect()))->overview($this->request->getGet()));
    }

    public function update(): RedirectResponse
    {
        $settings = new SsoSettings(db_connect());
        $returnTo = $this->request->getPost('return_to') === 'pegawai' ? 'pegawai' : 'admin/sso';
        $redirect = redirect()->to($returnTo)->withCookies();
        try {
            $message = $settings->change($this->request->getPost(), (int) $this->session->get('pegawai_id'));
        } catch (DomainException $e) {
            return $redirect->with('error', $e->getMessage());
        } catch (DatabaseException|\RuntimeException) {
            return $redirect->with('error', 'Pengaturan SSO tidak tersimpan. Muat ulang halaman dan coba lagi.');
        }

        return $redirect->with('success', $message);
    }
}
