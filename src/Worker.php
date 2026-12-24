<?php

declare(strict_types=1);

namespace Pam\CodeIgniter;

use CodeIgniter\Boot;
use CodeIgniter\CodeIgniter;
use CodeIgniter\Config\Factories;
use CodeIgniter\Config\Services;
use CodeIgniter\Database\Config as DatabaseConfig;
use CodeIgniter\Events\Events;
use CodeIgniter\HTTP\DownloadResponse;
use CodeIgniter\HTTP\ResponseInterface;
use CodeIgniter\Superglobals;
use Config\Paths;
use Config\WorkerMode;

/**
 * Serves a CodeIgniter 4 application from a PAM worker.
 *
 * The application boots once per worker with Boot::bootWorker(), as under
 * FrankenPHP, and PAM hands each request to handle(). handle() runs the same
 * steps, in the same order, as CodeIgniter's own worker entry point
 * (system/Commands/Worker/Views/frankenphp-worker.php.tpl): reconnect, reset,
 * run, then close the session, roll back unfinished transactions and reset
 * factories, services and event listeners.
 */
final class Worker
{
    private static ?CodeIgniter $app = null;

    private static ?WorkerMode $config = null;

    private static string $publicDirectory = '';

    /**
     * Boots the application whose front controller lives in $publicDirectory
     * (the directory of public/index.php), once for this worker.
     */
    public static function boot(string $publicDirectory): void
    {
        if (self::$app !== null) {
            throw new \LogicException('The CodeIgniter application is already booted in this worker.');
        }

        $publicDirectory = \rtrim($publicDirectory, \DIRECTORY_SEPARATOR).\DIRECTORY_SEPARATOR;
        if (!\defined('FCPATH')) {
            \define('FCPATH', $publicDirectory);
        }
        \chdir($publicDirectory);

        $pathsFile = $publicDirectory.'../app/Config/Paths.php';
        if (!\is_file($pathsFile)) {
            throw new \LogicException("Cannot find {$pathsFile}: point pam-codeigniter at the application's public/ directory.");
        }
        require_once $pathsFile;
        $paths = new Paths();
        require_once $paths->systemDirectory.'/Boot.php';

        $app = Boot::bootWorker($paths);
        // bootWorker() works the context out with is_cli(), from the $_SERVER
        // of the boot. PAM boots before any request, so it would pick php-cli
        // and every request would get a CLIRequest. A worker serves the web.
        $app->setContext('web');

        $config = \config('WorkerMode');
        if (!$config instanceof WorkerMode) {
            throw new \LogicException('Config\WorkerMode is missing: copy app/Config/WorkerMode.php from CodeIgniter 4.7 (php spark worker:install does it).');
        }

        self::$app = $app;
        self::$config = $config;
        self::$publicDirectory = $publicDirectory;
    }

    /**
     * Serves the request PAM has put in the superglobals. CodeIgniter writes
     * the status, headers and body as it always does, and PAM turns them into
     * the response.
     */
    public static function handle(): void
    {
        $app = self::$app;
        $config = self::$config;
        if ($app === null || $config === null) {
            throw new \LogicException('Boot the CodeIgniter application before handling requests.');
        }

        // what a web server sets for public/index.php, and PAM leaves out.
        // CodeIgniter reads SCRIPT_NAME to tell the base path from the route.
        $_SERVER['SCRIPT_FILENAME'] = self::$publicDirectory.'index.php';
        $_SERVER['SCRIPT_NAME'] = '/index.php';
        $_SERVER['PHP_SELF'] = '/index.php';
        $_SERVER['DOCUMENT_ROOT'] = \rtrim(self::$publicDirectory, \DIRECTORY_SEPARATOR);

        // the depth of PAM's buffer, which holds the body of this request
        $level = \ob_get_level();

        try {
            DatabaseConfig::reconnectForWorkerMode();
            Services::reconnectCacheForWorkerMode();
            $app->resetForWorkerMode();
            // PHP's default locale and timezone, which a request may have
            // changed: what CodeIgniter 4.7.8 adds to resetForWorkerMode()
            $app->initialize();

            // the shapes PHP fills the superglobals with
            /** @var array<string, array<mixed>|float|int|string|null> $server */
            $server = $_SERVER;
            /** @var array<string, array<mixed>|string> $get */
            $get = $_GET;
            /** @var array<string, array<mixed>|string> $post */
            $post = $_POST;
            /** @var array<string, array<mixed>|string> $cookie */
            $cookie = $_COOKIE;
            /** @var array<string, array<mixed>> $files */
            $files = $_FILES;
            /** @var array<string, array<mixed>|string> $request */
            $request = $_REQUEST;

            $superglobals = \service('superglobals');
            \assert($superglobals instanceof Superglobals);
            $superglobals
                ->setServerArray($server)
                ->setGetArray($get)
                ->setPostArray($post)
                ->setCookieArray($cookie)
                ->setFilesArray($files)
                ->setRequestArray($request);

            try {
                // run() hands the response back instead of sending it, so
                // that send() puts it where PAM collects it
                $response = $app->run(null, true);
                if ($response instanceof ResponseInterface) {
                    self::send($response, $level);
                }
            } catch (\Throwable $throwable) {
                self::reopenBuffers($level);
                Services::exceptions()->exceptionHandler($throwable);
            }

            self::defaultContentType($level);

            if ($config->forceGarbageCollection) {
                \gc_collect_cycles();
            }
        } finally {
            // PAM writes the response once this handler returns, so the
            // cleanup FrankenPHP runs after sending runs before it here.
            self::cleanUp($config);
        }
    }

    /**
     * PAM takes the body from the output buffers open above its own when the
     * handler returns, and what is written with no buffer open is lost. The
     * app can end PAM's buffer: the pre_system listener of CodeIgniter's app
     * starter (app/Config/Events.php) ends every buffer and opens its own,
     * and DownloadResponse::send() ends every buffer before writing the file.
     */
    private static function send(ResponseInterface $response, int $level): void
    {
        self::reopenBuffers($level);

        if ($response instanceof DownloadResponse) {
            // what DownloadResponse::send() does after ending the buffers
            // (tests/TemplateDriftTest.php keeps the two in step)
            $response->buildHeaders();
            $response->sendHeaders();
            $response->sendBody();

            return;
        }

        $response->send();
    }

    /**
     * CodeIgniter echoes its error and 404 pages without a Content-Type and
     * relies on PHP's default_mimetype and default_charset, which every PHP
     * SAPI applies (text/html; charset=UTF-8). PAM labels a body without a
     * type text/plain, and a browser would show the page's source.
     */
    private static function defaultContentType(int $level): void
    {
        if (\headers_sent()) {
            return;
        }

        foreach (\headers_list() as $header) {
            if (\stripos($header, 'content-type:') === 0) {
                return;
            }
        }

        // the body is what the buffers from PAM's own one up hold
        $length = 0;
        foreach (\array_slice(\ob_get_status(true), $level - 1) as $buffer) {
            if (\is_array($buffer) && \is_int($buffer['buffer_used'] ?? null)) {
                $length += $buffer['buffer_used'];
            }
        }

        $type = (string) \ini_get('default_mimetype');
        if ($length === 0 || $type === '') {
            return;
        }

        $charset = (string) \ini_get('default_charset');
        \header('Content-Type: '.$type.($charset !== '' && \stripos($type, 'text/') === 0 ? '; charset='.$charset : ''));
    }

    private static function reopenBuffers(int $level): void
    {
        while (\ob_get_level() < $level) {
            \ob_start();
        }
    }

    private static function cleanUp(WorkerMode $config): void
    {
        if (Services::has('session')) {
            Services::session()->close();
        }

        DatabaseConfig::cleanupForWorkerMode();
        Factories::reset();
        Services::resetForWorkerMode($config);
        Events::cleanupForWorkerMode($config->resetEventListeners);

        if (\CI_DEBUG) {
            Services::toolbar()->reset();
        }
    }
}
