<?php

use CodeIgniter\Router\RouteCollection;

/**
 * @var RouteCollection $routes
 */

// Public liveness probe: framework and PHP, without database or session access.
$routes->get('healthz', 'HealthController::index');

// Auth Routes
$routes->get('login', 'AuthController::login');
$routes->get('auth/login', 'AuthController::login');
$routes->post('auth/login', 'AuthController::attemptLogin');
$routes->get('sso/start', 'AuthController::start');
$routes->get('sso/callback', 'AuthController::callback');
$routes->post('logout', 'AuthController::logout', ['filter' => 'auth']);
$routes->get('admin/sso', 'SsoController::index', ['filter' => ['auth', 'admin']]);
$routes->post('admin/sso', 'SsoController::update', ['filter' => ['auth', 'admin']]);

// Meeting Routes
$routes->get('meeting/calendar', 'MeetingController::calendar');
$routes->get('meeting/upcoming', 'MeetingController::upcoming');
$routes->get('meeting/all', 'MeetingController::all');
$routes->post('meeting/create', 'MeetingController::create');
$routes->get('meeting/edit/(:num)', 'MeetingController::edit/$1');
$routes->post('meeting/update/(:num)', 'MeetingController::update/$1');
$routes->post('meeting/delete/(:num)', 'MeetingController::delete/$1');
$routes->post('meeting/transfer/(:num)', 'MeetingController::transfer/$1', ['filter' => ['auth', 'admin']]);
$routes->post('meeting/status/(:num)', 'MeetingController::updateStatus/$1');
$routes->post('meeting/send-zoom/(:num)', 'MeetingController::sendZoom/$1');
$routes->post('meeting/refresh-zoom/(:num)', 'MeetingController::refreshZoom/$1');
$routes->post('meeting/manual-zoom/(:num)', 'MeetingController::updateManualZoomJoin/$1');

// Public Zoom host shortlink — no login required
$routes->get('zoom/start/(:any)', 'MeetingController::startHost/$1');

// Pegawai Routes
$routes->get('pegawai', 'PegawaiController::index');
$routes->post('pegawai', 'PegawaiController::menara', ['filter' => ['auth', 'admin']]);
$routes->post('pegawai/create', 'PegawaiController::create');
$routes->get('pegawai/edit/(:num)', 'PegawaiController::edit/$1');
$routes->put('pegawai/update/(:num)', 'PegawaiController::update/$1');
$routes->post('pegawai/update/(:num)', 'PegawaiController::update/$1'); // Keep POST for backward compatibility
$routes->post('pegawai/delete/(:num)', 'PegawaiController::delete/$1');
$routes->post('pegawai/import', 'PegawaiController::import');
$routes->get('pegawai/downloadTemplate', 'PegawaiController::downloadTemplate');

// Ruangan Routes
$routes->get('ruangan', 'RuanganController::index');
// Public read-only room agenda.
$routes->get('ruangan/(:num)/meetings', 'RuanganController::meetings/$1');
$routes->group('ruangan', ['filter' => ['auth', 'admin']], static function (RouteCollection $routes): void {
    $routes->post('create', 'RuanganController::create');
    $routes->get('edit/(:num)', 'RuanganController::edit/$1');
    $routes->post('update/(:num)', 'RuanganController::update/$1');
    $routes->post('delete/(:num)', 'RuanganController::delete/$1');
});

// WhatsApp Gateway Routes
$routes->get('whatsapp', 'WhatsappController::index');

// Default route
$routes->get('/', 'MeetingController::calendar');
$routes->get('/upcoming', 'MeetingController::upcoming');
