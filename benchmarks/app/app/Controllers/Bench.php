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
