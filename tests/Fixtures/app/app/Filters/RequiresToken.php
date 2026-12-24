<?php

namespace App\Filters;

use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;

final class RequiresToken implements FilterInterface
{
    public function before(RequestInterface $request, $arguments = null)
    {
        if ($request->getHeaderLine('X-Token') !== 'secret') {
            return service('response')->setStatusCode(403)->setBody('forbidden');
        }

        return null;
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
        return null;
    }
}
