# PAM CodeIgniter

Serve a [CodeIgniter 4](https://codeigniter.com) application from [PAM](https://pamphp.com) workers, in CodeIgniter's own worker mode. Each worker boots the application once and keeps configuration, routes, services and loaded classes in memory between requests. Between requests it runs the same resets as CodeIgniter's FrankenPHP worker.

```
HTTP → PAM (C runtime, multi-worker cluster) → pam-codeigniter worker → CodeIgniter app (booted once per worker)
```

## Requirements

- PAM 2.2.29 or newer on Linux or macOS. The tests run on 2.2.29 and 2.2.43.
- CodeIgniter 4.7.7 or newer. Worker mode arrived in 4.7, and every earlier 4.7 release has published security advisories.
- `app/Config/WorkerMode.php` in the application. `php spark worker:install` creates it, along with FrankenPHP files that PAM does not need. You can also copy it from `vendor/codeigniter4/framework/app/Config/`.
- PHP 8.2 or newer for Composer. `vendor/bin/pam-codeigniter` also needs the `pcntl` extension. The workers run PAM's own PHP.

## Quick start

In a CodeIgniter 4 project:

```sh
composer require pushinbr/pam-codeigniter
vendor/bin/pam-codeigniter start --workers 4 --port 8080
```

Without PHP on the host, `pam vendor/bin/pam-codeigniter start` runs the command with PAM's PHP.

The command becomes a foreground `pam start` cluster: it hands its process to PAM with `pcntl_exec()`. `Ctrl+C` or a `SIGTERM` to its PID stops every worker, and `SIGHUP` to the PAM master replaces the workers without dropping requests. Without `pcntl`, the command refuses to start, so that PAM never keeps serving after a `SIGTERM`. `pam vendor/bin/pam-codeigniter start` runs it on PAM's PHP, which has `pcntl`.

| Option | Default | |
|---|---|---|
| `--workers N` | PAM's default | Worker processes |
| `--host HOST` | `127.0.0.1` | Listen address |
| `--port PORT` | `8080` | Listen port, as `php spark serve` |
| `--public DIR` | `public` | Directory of the front controller (`index.php`) |

Any other option goes to `pam start` unchanged, for example `--max-requests 1000` or `--admin-address 127.0.0.1:3010`. See `pam start --help`.

`PAM_REQUEST_TIMEOUT_MS` sets how long a request may run, in milliseconds (PAM's default is 30000). A request past it is answered `504 Gateway Timeout`, even while its code blocks, and PAM replaces the worker; until the replacement is up, the retired worker answers `503` with `Retry-After`. `0` disables the timeout, and any other value than a whole number of milliseconds stops the command with a message. pam-octane reads the same variable.

```sh
# reports that can take up to two minutes
PAM_REQUEST_TIMEOUT_MS=120000 vendor/bin/pam-codeigniter start --workers 4
```

PAM runs PHP only: it does not serve the files in `public/` (`favicon.ico`, `robots.txt`, CSS, JavaScript, images). They answer with CodeIgniter's 404. Put a web server in front that serves them and passes every other request to PAM, as in [Production](#production).

## Production

```sh
CI_ENVIRONMENT=production vendor/bin/pam-codeigniter start --workers 4 --port 8080
```

- Set `CI_ENVIRONMENT=production`, or `CI_ENVIRONMENT = production` in `.env`. In `development`, an exception page shows visitors the message, file paths and the stack trace.
- Keep `--host 127.0.0.1` (the default) behind a proxy on the same machine. Behind a TLS proxy, list it in `Config\App::$proxyIPs`, as you would under PHP-FPM, so that CodeIgniter sees HTTPS.
- Serve `public/` from the web server in front of PAM. With nginx:

  ```nginx
  server {
      listen 80;
      root /var/www/app/public;

      proxy_set_header Host $host;
      proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
      proxy_set_header X-Forwarded-Proto $scheme;

      location / {
          try_files $uri @pam;
      }

      location ~ \.php(/|$) {
          proxy_pass http://127.0.0.1:8080;
      }

      location @pam {
          proxy_pass http://127.0.0.1:8080;
      }
  }
  ```

  Existing files are served by nginx; everything else, and any `.php` path (such as `/index.php/...` URLs), goes to PAM, so nginx never sends PHP source.

## How it works

`vendor/bin/pam-codeigniter start` starts `pam start bin/pam-codeigniter-worker.php`. Each worker:

1. boots the application once with `Boot::bootWorker()`, as CodeIgniter's FrankenPHP entry point does, and sets the web context. If the boot throws, the worker writes the exception's class, message, file and line (no trace) to stderr and exits with status 70, in every environment;
2. for each request PAM hands over, runs the steps of CodeIgniter's worker template (`system/Commands/Worker/Views/frankenphp-worker.php.tpl`) in the same order. It reconnects the database and cache, resets the application, hands the request's superglobals to CodeIgniter and runs it. Exceptions get CodeIgniter's error page;
3. sends the response, then closes the session, rolls back unfinished transactions, and resets factories, services, event listeners and (with `CI_DEBUG`) the toolbar.

pam-codeigniter also brings PHP's default locale and timezone back to the values in `Config\App` before each request. CodeIgniter 4.7.7 leaves them as the previous request set them; 4.7.8 fixes that.

A test reads the installed worker template and fails when a CodeIgniter release adds a step that pam-codeigniter does not run.

A worker serves one request at a time, because CodeIgniter keeps the current request in shared services. Use `--workers` for concurrency. A route can wait on a PAM async API such as `Pam\Async\delay()` or `Pam\Http\Client`.

## Performance

On one laptop CPU, with 4 workers, the same app and `vendor/` and the same OPcache and JIT settings (read from a live worker of each server), pam-codeigniter served 1.9× to 2.0× the requests per second of nginx + PHP-FPM (medians of 5 rounds, three routes). Against FrankenPHP's worker mode, set up as its performance docs advise for a worker-only app (the worker inside `php_server` with `match *`), the two are close: pam-codeigniter served more requests per second in 11 of 15 route-rounds and FrankenPHP in 4, and FrankenPHP had the lower p99 latency on every route (49–52 ms against 66–72 ms). Memory: about 48 MiB for pam-codeigniter, 32 MiB for PHP-FPM and nginx, 124 to 138 MiB for FrankenPHP. CodeIgniter's worker mode keeps the app booted but still builds most per-request objects again, so the gain is smaller than with lighter frameworks. Method, raw results and the script are in [`benchmarks/`](benchmarks).

## Writing code that runs in a worker

The rules are the same as for CodeIgniter's worker mode under FrankenPHP. See [Worker Mode](https://codeigniter.com/user_guide/installation/worker_mode.html) in the user guide.

- State kept in static properties or globals outlives the request. Services listed in `Config\WorkerMode::$persistentServices` are shared by every request a worker serves.
- **Cleanup runs before PAM writes the response, not after.** PAM sends the response once the worker's handler returns. Under FrankenPHP, cleanup runs after the response has been sent.
- A body echoed without a `Content-Type`, as CodeIgniter's error and 404 pages are, gets PHP's `default_mimetype` and `default_charset` (`text/html; charset=UTF-8`), as under PHP-FPM.
- **`exit()` and `die()` end the worker.** PAM answers that request with `500 Internal Server Error` and starts a new worker. Return a response instead.

## Evaluated packages

| Package | Version | Licence | Decision |
|---|---|---|---|
| [`codeigniter4/framework`](https://packagist.org/packages/codeigniter4/framework) | 4.7.7 (Dec 2026) | MIT | Required. Maintained by the CodeIgniter Foundation. Its worker mode (`Boot::bootWorker()`, `resetForWorkerMode()`) does the per-request resets, and pam-codeigniter only drives it |
| [`monken/codeigniter4-burner`](https://packagist.org/packages/monken/codeigniter4-burner) | 1.0.0-beta.3 (Oct 2023) | MIT | Not used. Unmaintained, predates CodeIgniter's own worker mode, and has no PAM driver |
| [`sdpmlab/codeigniter4-roadrunner`](https://packagist.org/packages/sdpmlab/codeigniter4-roadrunner) | 1.3.1 (Jun 2022) | MIT | Not used. Unmaintained, RoadRunner only |

No Packagist or GitHub package runs CodeIgniter 4 on PAM.

## Development

```sh
composer install
tests/tools/fetch-pam-runtime.sh   # PAM's runtime classes, for PHPStan
composer verify                    # PHPStan and PHPUnit
```

The integration tests copy CodeIgniter's app starter to a temporary directory, add the routes, controller and filters of `tests/Fixtures/app`, and serve it with `vendor/bin/pam-codeigniter start` over HTTP. They need `pam` on the `PATH` or `PAM_BINARY`; without PAM, they are skipped.

See [CONTRIBUTING.md](CONTRIBUTING.md) and [SECURITY.md](SECURITY.md).

## License

Apache-2.0. See [LICENSE](LICENSE).
