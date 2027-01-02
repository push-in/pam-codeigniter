<?php

namespace App\Controllers;

use App\Libraries\Visits;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * What the integration tests ask a CodeIgniter application served by PAM.
 */
class Fixture extends BaseController
{
    public function setup(): ResponseInterface
    {
        db_connect()->query('CREATE TABLE IF NOT EXISTS notes (id INTEGER PRIMARY KEY AUTOINCREMENT, text TEXT NOT NULL)');

        return $this->response->setJSON(['ready' => true]);
    }

    /**
     * What a worker keeps between requests (the app) and what it must not
     * (the request).
     */
    public function state(): ResponseInterface
    {
        return $this->response->setJSON([
            'pid' => getmypid(),
            'visits' => ++Visits::$count,
            'sapi' => PHP_SAPI,
            'q' => $this->request->getGet('q'),
            'token' => $this->request->getHeaderLine('X-Token'),
            'post' => $_POST,
            'files' => count($_FILES),
        ]);
    }

    public function user(int $id): ResponseInterface
    {
        return $this->response->setJSON(['id' => $id, 'fields' => $this->request->getGet('fields')]);
    }

    public function boom(): never
    {
        throw new \RuntimeException('boom');
    }

    public function admin(): string
    {
        return 'admin area';
    }

    public function notes(): ResponseInterface
    {
        $texts = array_column(db_connect()->table('notes')->orderBy('id')->get()->getResultArray(), 'text');

        return $this->response->setJSON(['notes' => $texts]);
    }

    public function addNote(): ResponseInterface
    {
        $db = db_connect();
        $db->table('notes')->insert(['text' => (string) $this->request->getPost('text')]);

        return $this->response->setStatusCode(201)->setJSON(['id' => $db->insertID()]);
    }

    /**
     * Opens a transaction and never ends it: the worker has to roll it back
     * before the next request uses the connection.
     */
    public function unfinishedNote(): ResponseInterface
    {
        $db = db_connect();
        $db->transBegin();
        $db->table('notes')->insert(['text' => 'never committed']);

        return $this->response->setJSON(['open' => $db->transDepth]);
    }

    public function login(string $name): ResponseInterface
    {
        session()->set('user', $name);

        return $this->response->setJSON(['user' => $name]);
    }

    public function me(): ResponseInterface
    {
        return $this->response->setJSON(['user' => session('user')]);
    }

    public function upload(): ResponseInterface
    {
        $file = $this->request->getFile('document');
        if ($file === null || ! $file->isValid()) {
            return $this->response->setStatusCode(422)->setJSON(['files' => count($_FILES)]);
        }

        return $this->response->setJSON([
            'name' => $file->getClientName(),
            'size' => $file->getSize(),
            'sha1' => sha1_file($file->getTempName()),
        ]);
    }

    public function download(): ResponseInterface
    {
        return $this->response->download('report.csv', "id,name\n1,Ada\n")->setContentType('text/csv');
    }

    /**
     * Waits on PAM's event loop: PAM suspends the request and serves others
     * in the meantime.
     */
    public function wait(): ResponseInterface
    {
        echo 'before the wait,';
        \Pam\Async\delay(0.05);

        return $this->response->setJSON(['waited' => true]);
    }

    /**
     * Keeps the worker's thread for ?ms= milliseconds, as a long report or
     * export does: PAM cannot serve anything else on it meanwhile.
     */
    public function sleep(): ResponseInterface
    {
        \usleep(\max(0, (int) $this->request->getGet('ms')) * 1000);

        return $this->response->setJSON(['slept' => true]);
    }

    /**
     * Ends every output buffer, as code that streams a file by hand does.
     */
    public function endBuffers(): string
    {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        return 'sent after the buffers ended';
    }

    /**
     * PHP's default locale and timezone, changed with ?change=1.
     */
    public function defaults(): ResponseInterface
    {
        $current = ['locale' => \Locale::getDefault(), 'timezone' => date_default_timezone_get()];
        if ($this->request->getGet('change') !== null) {
            \Locale::setDefault('ja_JP');
            date_default_timezone_set('Asia/Tokyo');
        }

        return $this->response->setJSON($current);
    }

    public function locale(): ResponseInterface
    {
        $language = service('language');
        $set = $this->request->getGet('set');
        if (is_string($set)) {
            $language->setLocale($set);
        }

        return $this->response->setJSON(['locale' => $language->getLocale()]);
    }
}
