<?php

use App\Filters\AddsHeader;
use App\Filters\RequiresToken;
use CodeIgniter\Router\RouteCollection;

/**
 * Routes of the CodeIgniter application the integration tests serve with PAM.
 *
 * @var RouteCollection $routes
 */
$routes->get('setup', 'Fixture::setup');
$routes->get('state', 'Fixture::state');
$routes->get('users/(:num)', 'Fixture::user/$1');
$routes->get('boom', 'Fixture::boom');
$routes->get('admin', 'Fixture::admin', ['filter' => [RequiresToken::class, AddsHeader::class]]);
$routes->get('notes', 'Fixture::notes');
$routes->post('notes', 'Fixture::addNote');
$routes->get('notes/unfinished', 'Fixture::unfinishedNote');
$routes->get('login/(:segment)', 'Fixture::login/$1');
$routes->get('me', 'Fixture::me');
$routes->post('upload', 'Fixture::upload');
$routes->get('download', 'Fixture::download');
$routes->get('wait', 'Fixture::wait');
$routes->get('sleep', 'Fixture::sleep');
$routes->get('locale', 'Fixture::locale');
$routes->get('buffers/ended', 'Fixture::endBuffers');
$routes->get('defaults', 'Fixture::defaults');
