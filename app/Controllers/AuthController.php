<?php

namespace App\Controllers;

use App\Libraries\AccountAccess;
use CodeIgniter\HTTP\RedirectResponse;
use CodeIgniter\HTTP\ResponseInterface;
use Config\Services;

class AuthController extends BaseController
{
    public function login(): string
    {
        $settings = (new AccountAccess(db_connect()))->settings();

        return view('auth/login', [
            'ssoEnabled' => (bool) $settings['enabled'],
            'loggedOut' => $this->request->getGet('logged_out') === '1',
            'ssoError' => match ($this->request->getGet('sso_error')) {
                'sso_denied' => 'Login Accounts dibatalkan atau tidak dapat diverifikasi. Silakan coba lagi.',
                'no_access' => 'Akun MeetingKU belum terhubung atau akses Anda tidak aktif. Hubungi admin MeetingKU.',
                default => null,
            },
        ]);
    }

    public function attemptLogin(): RedirectResponse
    {
        $username = $this->request->getPost('username');
        $password = $this->request->getPost('password');
        $valid = is_string($username) && is_string($password)
            && mb_strlen($username) >= 3 && mb_strlen($username) <= 50 && mb_strlen($password) >= 3;
        if ($valid && (new AccountAccess(db_connect()))->localLogin($username, $password)) {
            return redirect()->to('/')->withCookies()->with('success', 'Login berhasil');
        }

        return redirect()->to('login')->withCookies()
            ->with('login_username', is_string($username) ? mb_substr($username, 0, 50) : '')
            ->with('local_attempt', true)
            ->with('error', $valid ? 'Username atau password salah, atau akses lokal tidak diizinkan.' : 'Periksa username dan password Anda.');
    }

    public function start(): ResponseInterface
    {
        if ($this->request->getGet('code') !== null || $this->request->getGet('error') !== null) {
            return $this->response->setStatusCode(400)->setContentType('text/plain')->setBody('Permintaan login tidak valid.');
        }
        if (!(new AccountAccess(db_connect()))->settings()['enabled']) {
            return redirect()->to('login');
        }
        $accounts = Services::accounts();
        if (!$accounts->configured()) {
            return redirect()->to('login?sso_error=sso_denied');
        }

        return redirect()->to($accounts->start());
    }

    public function callback(): RedirectResponse
    {
        $access = new AccountAccess(db_connect());
        if ($this->session->get('logged_in') || !$access->settings()['enabled']) {
            $this->session->remove('sso_transaction');
            return redirect()->to('login');
        }
        try {
            $verified = Services::accounts()->complete($this->request->getGet());
        } catch (\Throwable $e) {
            // The provider and JWT exceptions may include tokens or the full upstream response.
            log_message('warning', 'Login Accounts gagal ({type}).', ['type' => $e::class]);
            return redirect()->to('login?sso_error=sso_denied');
        }
        if (!$access->ssoLogin($verified)) {
            return redirect()->to('login?sso_error=no_access');
        }
        service('security')->generateHash();

        return redirect()->to('/')->withCookies()->with('success', 'Login berhasil');
    }

    public function logout(): RedirectResponse
    {
        $token = $this->session->get('sso_id_token');
        $issuer = $this->session->get('sso_issuer');
        AccountAccess::clear();
        $this->session->destroy();
        $url = is_string($token) && is_string($issuer)
            ? Services::accounts()->logoutUrl($token, $issuer)
            : site_url('login?logged_out=1');

        return redirect()->to($url, 303)->withCookies();
    }
}
