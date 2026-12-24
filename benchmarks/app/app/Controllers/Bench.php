<?php

namespace App\Controllers;

use CodeIgniter\HTTP\ResponseInterface;

/**
 * The CodeIgniter controller benchmarks/run.sh serves with every runtime it
 * compares: the same code runs under PHP-FPM, FrankenPHP's worker mode and
 * pam-codeigniter.
 */
class Bench extends BaseController
{
    /**
     * Not timed: the PHP settings this worker really runs with, which run.sh
     * records for every runtime and requires to match before timing anything.
     */
    public function settings(): ResponseInterface
    {
        $status = function_exists('opcache_get_status') ? opcache_get_status(false) : false;
        $flag   = static fn (string $name): bool => filter_var(ini_get($name), FILTER_VALIDATE_BOOLEAN);

        return $this->response->setJSON([
            'php'                 => PHP_VERSION,
            'sapi'                => PHP_SAPI,
            'opcache'             => $status['opcache_enabled'] ?? false,
            'jit'                 => ini_get('opcache.jit'),
            'jit_on'              => $status['jit']['on'] ?? false,
            'jit_buffer_size'     => $status['jit']['buffer_size'] ?? 0,
            'validate_timestamps' => $flag('opcache.validate_timestamps'),
            'memory_limit'        => ini_get('memory_limit'),
            'realpath_cache_size' => ini_get('realpath_cache_size'),
            'extensions'          => count(get_loaded_extensions()),
        ]);
    }

    /**
     * Plain JSON, the floor of what a CodeIgniter route costs.
     */
    public function hello(): ResponseInterface
    {
        return $this->response->setJSON(['hello' => 'world']);
    }

    /**
     * A route parameter, a query parameter and a header.
     */
    public function user(int $id): ResponseInterface
    {
        return $this->response->setJSON([
            'id' => $id,
            'fields' => $this->request->getGet('fields'),
            'agent' => $this->request->getHeaderLine('User-Agent'),
        ]);
    }

    /**
     * A page of 50 records built and encoded per request, like an API listing.
     */
    public function posts(): ResponseInterface
    {
        $page = max(1, (int) $this->request->getGet('page'));
        $posts = [];
        for ($i = 1; $i <= 50; $i++) {
            $id = ($page - 1) * 50 + $i;
            $posts[] = [
                'id' => $id,
                'title' => 'Post number ' . $id,
                'slug' => 'post-number-' . $id,
                'tags' => ['codeigniter', 'php', 'benchmark'],
                'score' => round(sin($id) * 100, 2),
            ];
        }

        return $this->response->setJSON(['page' => $page, 'data' => $posts]);
    }
}
