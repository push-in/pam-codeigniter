<?php

use CodeIgniter\Router\RouteCollection;

/**
 * The routes benchmarks/run.sh loads, on every runtime it compares.
 *
 * @var RouteCollection $routes
 */
$routes->get('/', 'Bench::hello');
$routes->get('users/(:num)', 'Bench::user/$1');
$routes->get('posts', 'Bench::posts');
$routes->get('settings', 'Bench::settings');
