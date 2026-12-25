<?php

declare(strict_types=1);

/*
 * The worker script `vendor/bin/pam-codeigniter start` runs in every PAM
 * worker: it boots the CodeIgniter application once and hands it each request
 * PAM receives.
 */

if (!class_exists(\Pam\Http\Server::class)) {
    fwrite(STDERR, "pam-codeigniter: run this script with PAM (vendor/bin/pam-codeigniter start).\n");

    exit(64);
}

$environment = static function (string $name): ?string {
    $value = $_SERVER[$name] ?? $_ENV[$name] ?? getenv($name);

    return is_string($value) && $value !== '' ? $value : null;
};

$public = $environment('PAM_CODEIGNITER_PUBLIC') ?? getcwd().'/public';
if (!is_file($public.'/index.php')) {
    fwrite(STDERR, "pam-codeigniter: cannot find {$public}/index.php; run it from a CodeIgniter 4 project or pass --public.\n");

    exit(66);
}
$public = (string) realpath($public);

// PAM loads the project's Composer autoloader before this script. It is
// loaded here too for projects whose vendor/ PAM did not find.
if (!class_exists(\Pam\CodeIgniter\Worker::class)) {
    $autoload = dirname($public).'/vendor/autoload.php';
    if (!is_file($autoload)) {
        fwrite(STDERR, "pam-codeigniter: Composer's autoloader was not found at {$autoload}. Did you run composer install?\n");

        exit(66);
    }

    require_once $autoload;
}

// A boot failure goes to stderr and exits with EX_SOFTWARE: once
// Boot::bootWorker() has run, CodeIgniter's own exception handler is in place,
// and in production it prints nothing, so `pam start` would only report a
// worker that exited before readiness. No trace, which can hold secrets.
try {
    \Pam\CodeIgniter\Worker::boot($public);
} catch (\Throwable $throwable) {
    fwrite(STDERR, sprintf(
        "pam-codeigniter: the application failed to boot: %s: %s (%s:%d)\n",
        $throwable::class,
        $throwable->getMessage(),
        $throwable->getFile(),
        $throwable->getLine(),
    ));

    exit(70);
}

\Pam\Http\Server::createNative(static function (\Pam\Http\Response $response): \Pam\Http\Response {
    \Pam\CodeIgniter\Worker::handle();

    return $response;
})->listen(
    (int) ($environment('PAM_CODEIGNITER_PORT') ?? '8080'),
    $environment('PAM_CODEIGNITER_HOST') ?? '127.0.0.1',
    [
        // CodeIgniter keeps the current request in shared services: one request at a time per worker.
        'maxConcurrentRequests' => 1,
        // PAM turns display_errors off in its workers unless told otherwise.
        // Keep what the app's boot file chose (app/Config/Boot/*.php), so that
        // development shows CodeIgniter's detailed exception page, as under
        // PHP-FPM, and production keeps its generic one.
        'exposeErrors' => filter_var(ini_get('display_errors'), FILTER_VALIDATE_BOOLEAN),
    ],
);
