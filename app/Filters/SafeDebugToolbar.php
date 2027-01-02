<?php

namespace App\Filters;

use CodeIgniter\Filters\DebugToolbar;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;

final class SafeDebugToolbar extends DebugToolbar
{
    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
        if (!$request instanceof IncomingRequest) {
            return;
        }
        $path = trim($request->getPath(), '/');
        if (in_array($path, ['login', 'auth/login', 'logout', 'sso/start', 'sso/callback', 'admin/sso', 'pegawai'], true)) {
            $response->noCache()->setHeader('Referrer-Policy', 'no-referrer');
            return;
        }

        // CI's toolbar writes GET, POST, Location and the entire session to disk, even on redirects.
        if (isset($_SESSION['sso_transaction']) || isset($_SESSION['sso_id_token']) || isset($_SESSION['menara_selection'])
            || isset($_SESSION['menara_links']) || isset($_SESSION['menara_unit_review']) || $request->getPost('password') !== null) {
            return;
        }

        return parent::after($request, $response, $arguments);
    }
}
