<?php

declare(strict_types=1);

namespace Pam\CodeIgniter\Tests\Integration;

/**
 * A CodeIgniter 4 application (the app starter of the installed framework,
 * with the routes, controller and filters of tests/Fixtures/app on top)
 * served by `vendor/bin/pam-codeigniter start` on a free local port, and a
 * small HTTP/1.1 client for it.
 *
 * @phpstan-type Response array{status: int, headers: array<string, list<string>>, body: string}
 */
final class AppServer
{
    /** @var resource */
    private $process;

    /**
     * @param resource $process
     */
    private function __construct(
        public readonly string $directory,
        public readonly int $port,
        mixed $process,
    ) {
        $this->process = $process;
    }

    public static function pam(): ?string
    {
        $configured = \getenv('PAM_BINARY');
        if (\is_string($configured) && $configured !== '') {
            return $configured;
        }

        foreach (\explode(\PATH_SEPARATOR, (string) \getenv('PATH')) as $directory) {
            if ($directory !== '' && \is_file($directory.'/pam') && \is_executable($directory.'/pam')) {
                return $directory.'/pam';
            }
        }

        return null;
    }

    /**
     * @param int $workers PAM workers; with 1, every request reaches the
     *                     same worker, which is what the leak checks need
     * @param string $ciEnvironment the app's CI_ENVIRONMENT
     * @param array<string, string> $environment more environment variables for the command
     */
    public static function start(string $pam, int $workers = 1, string $ciEnvironment = 'production', array $environment = []): self
    {
        $directory = self::createApplication(\dirname(__DIR__, 2), $ciEnvironment);
        $port = self::freePort();

        $server = new self($directory, $port, self::launch($pam, $directory, $port, $workers, $environment));
        $server->waitUntilListening();

        return $server;
    }

    /**
     * Runs `vendor/bin/pam-codeigniter start` on an application that cannot
     * boot, and waits for PAM to give up: without the file $missing (relative
     * to the application's root), or with a bad setting in $environment.
     *
     * @param array<string, string> $environment more environment variables for the command
     *
     * @return array{exitCode: int, log: string}
     */
    public static function failToBoot(string $pam, ?string $missing, string $ciEnvironment = 'production', array $environment = []): array
    {
        $directory = self::createApplication(\dirname(__DIR__, 2), $ciEnvironment);
        try {
            if ($missing !== null && !\unlink($directory.'/'.$missing)) {
                throw new \RuntimeException("Cannot remove {$missing} from the application.");
            }

            $process = self::launch($pam, $directory, self::freePort(), 1, $environment);
            $deadline = \microtime(true) + 30;
            while (($status = \proc_get_status($process))['running'] && \microtime(true) < $deadline) {
                \usleep(100_000);
            }
            if ($status['running']) {
                \proc_terminate($process, 9);
                \proc_close($process);

                throw new \RuntimeException("PAM still runs 30 s after a boot failure:\n".\file_get_contents($directory.'/pam.log'));
            }
            \proc_close($process);

            return ['exitCode' => $status['exitcode'], 'log' => (string) \file_get_contents($directory.'/pam.log')];
        } finally {
            self::remove($directory);
        }
    }

    /**
     * @param array<string, string> $extra more environment variables
     *
     * @return resource
     */
    private static function launch(string $pam, string $directory, int $port, int $workers, array $extra = []): mixed
    {
        $command = [$pam, \dirname(__DIR__, 2).'/bin/pam-codeigniter', 'start', '--port', (string) $port, '--workers', (string) $workers];
        // a PAM_REQUEST_TIMEOUT_MS of the shell running the tests does not reach the app
        $environment = \array_diff_key(\getenv(), ['PAM_REQUEST_TIMEOUT_MS' => true]);
        $environment = $extra + $environment;
        $environment['PAM_BINARY'] = $pam;
        $process = \proc_open(
            $command,
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $directory.'/pam.log', 'a'], 2 => ['file', $directory.'/pam.log', 'a']],
            $pipes,
            $directory,
            $environment,
        );
        if (!\is_resource($process)) {
            throw new \RuntimeException('Cannot run '.\implode(' ', $command));
        }

        return $process;
    }

    /**
     * Stops PAM with SIGTERM, as a supervisor does, and tells whether the
     * port is free afterwards.
     */
    public function stop(): bool
    {
        \proc_terminate($this->process, 15);
        $deadline = \microtime(true) + 15;
        while (\proc_get_status($this->process)['running'] && \microtime(true) < $deadline) {
            \usleep(50_000);
        }
        if (\proc_get_status($this->process)['running']) {
            \proc_terminate($this->process, 9);
        }
        \proc_close($this->process);

        $free = !$this->listening();
        self::remove($this->directory);

        return $free;
    }

    public function log(): string
    {
        return (string) @\file_get_contents($this->directory.'/pam.log');
    }

    /**
     * @param array<string, string> $headers
     * @return Response
     */
    public function request(string $method, string $target, array $headers = [], string $body = ''): array
    {
        $socket = \stream_socket_client('tcp://127.0.0.1:'.$this->port, $code, $message, 5);
        if ($socket === false) {
            throw new \RuntimeException("Cannot connect to port {$this->port}: {$message}\n".$this->log());
        }
        \stream_set_timeout($socket, 10);

        $headers += ['Host' => '127.0.0.1:'.$this->port, 'Connection' => 'close'];
        if ($body !== '' || $method === 'POST') {
            $headers['Content-Length'] = (string) \strlen($body);
        }
        $request = "{$method} {$target} HTTP/1.1\r\n";
        foreach ($headers as $name => $value) {
            $request .= "{$name}: {$value}\r\n";
        }
        \fwrite($socket, $request."\r\n".$body);

        $raw = (string) \stream_get_contents($socket);
        \fclose($socket);

        $split = \strpos($raw, "\r\n\r\n");
        if ($split === false || \preg_match('#^HTTP/1\.[01] (\d{3})#', $raw, $status) !== 1) {
            throw new \RuntimeException("No HTTP response to {$method} {$target}: ".\var_export($raw, true)."\n".$this->log());
        }

        $parsed = [];
        foreach (\array_slice(\explode("\r\n", \substr($raw, 0, $split)), 1) as $line) {
            [$name, $value] = \array_map('trim', \explode(':', $line, 2)) + [1 => ''];
            $parsed[\strtolower($name)][] = $value;
        }
        $content = \substr($raw, $split + 4);
        if (\in_array('chunked', $parsed['transfer-encoding'] ?? [], true)) {
            $content = self::unchunk($content);
        }

        return ['status' => (int) $status[1], 'headers' => $parsed, 'body' => $content];
    }

    /**
     * A multipart/form-data body with one file field.
     *
     * @return array{0: array<string, string>, 1: string}
     */
    public static function multipart(string $field, string $filename, string $content): array
    {
        $boundary = 'pam-codeigniter-'.\bin2hex(\random_bytes(8));
        $body = "--{$boundary}\r\n"
            ."Content-Disposition: form-data; name=\"{$field}\"; filename=\"{$filename}\"\r\n"
            ."Content-Type: application/octet-stream\r\n\r\n"
            .$content."\r\n"
            ."--{$boundary}--\r\n";

        return [['Content-Type' => 'multipart/form-data; boundary='.$boundary], $body];
    }

    private static function createApplication(string $root, string $ciEnvironment): string
    {
        $framework = $root.'/vendor/codeigniter4/framework';
        $directory = \sys_get_temp_dir().'/pam-codeigniter-app-'.\bin2hex(\random_bytes(6));
        foreach (['app', 'public', 'writable'] as $part) {
            self::copy($framework.'/'.$part, $directory.'/'.$part);
        }
        self::copy($root.'/tests/Fixtures/app', $directory);

        // the starter finds system/ next to app/; here it stays in vendor/
        $paths = $directory.'/app/Config/Paths.php';
        $source = (string) \file_get_contents($paths);
        $patched = \str_replace("__DIR__ . '/../../system'", \var_export($framework.'/system', true), $source);
        if ($patched === $source) {
            throw new \RuntimeException("Cannot point {$paths} at the framework's system directory.");
        }
        \file_put_contents($paths, $patched);

        \file_put_contents($directory.'/.env', <<<ENV
            CI_ENVIRONMENT = {$ciEnvironment}
            database.default.DBDriver = SQLite3
            database.default.database = app.sqlite

            ENV);

        return $directory;
    }

    private function waitUntilListening(): void
    {
        $deadline = \microtime(true) + 30;
        while (\microtime(true) < $deadline) {
            if ($this->listening()) {
                return;
            }
            if (!\proc_get_status($this->process)['running']) {
                throw new \RuntimeException("PAM exited before listening:\n".$this->log());
            }
            \usleep(100_000);
        }

        throw new \RuntimeException("PAM did not listen on port {$this->port} in 30 s:\n".$this->log());
    }

    private function listening(): bool
    {
        $socket = @\stream_socket_client('tcp://127.0.0.1:'.$this->port, $code, $message, 1);
        if ($socket === false) {
            return false;
        }
        \fclose($socket);

        return true;
    }

    private static function freePort(): int
    {
        $server = \stream_socket_server('tcp://127.0.0.1:0', $code, $message);
        if ($server === false) {
            throw new \RuntimeException("Cannot find a free port: {$message}");
        }
        $name = (string) \stream_socket_get_name($server, false);
        \fclose($server);

        return (int) \substr($name, (int) \strrpos($name, ':') + 1);
    }

    private static function unchunk(string $content): string
    {
        $body = '';
        while (($line = \strpos($content, "\r\n")) !== false) {
            $size = (int) \hexdec(\substr($content, 0, $line));
            if ($size === 0) {
                break;
            }
            $body .= \substr($content, $line + 2, $size);
            $content = \substr($content, $line + 2 + $size + 2);
        }

        return $body;
    }

    private static function copy(string $from, string $to): void
    {
        if (!\is_dir($to) && !\mkdir($to, 0o777, true) && !\is_dir($to)) {
            throw new \RuntimeException("Cannot create {$to}");
        }

        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($from, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST,
        );
        foreach ($items as $item) {
            \assert($item instanceof \SplFileInfo);
            $target = $to.\substr($item->getPathname(), \strlen($from));
            if ($item->isDir()) {
                if (!\is_dir($target)) {
                    \mkdir($target, 0o777, true);
                }
            } else {
                \copy($item->getPathname(), $target);
            }
        }
    }

    private static function remove(string $directory): void
    {
        if (!\is_dir($directory)) {
            return;
        }

        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($items as $item) {
            \assert($item instanceof \SplFileInfo);
            $item->isDir() && !$item->isLink() ? \rmdir($item->getPathname()) : \unlink($item->getPathname());
        }
        \rmdir($directory);
    }
}
