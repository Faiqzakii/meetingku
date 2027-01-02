<?php

namespace App\Filters;

use App\Libraries\AccountAccess;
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

        (new AccountAccess(db_connect()))->refresh();
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
    }
}
