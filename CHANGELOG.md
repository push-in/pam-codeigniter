# Changelog

All notable changes to PAM CodeIgniter will be documented here.

## Unreleased

### Added

- `PAM_REQUEST_TIMEOUT_MS` sets the request timeout of the workers, in
  milliseconds, as in pam-octane: a request past it is answered 504 and its
  worker is replaced. `0` disables the timeout; an invalid value stops the
  worker before it boots, with a message on stderr. Unset, PAM's default
  (30 s) applies, as before.

## 0.1.1 - 2026-12-30

### Changed

- Benchmark: FrankenPHP now runs CodeIgniter's worker inside `php_server`
  with `match *` and the file server off (`benchmarks/conf/Caddyfile`), the
  setup FrankenPHP's performance docs show for an app served by one worker
  script, instead of the Caddyfile `php spark worker:install` generates,
  which looks every path up on disk. README and `benchmarks/README.md` carry
  the new run (20261226T161211Z): pam-codeigniter and FrankenPHP stay close
  (medians of the per-round ratios 1.03× to 1.10×), FrankenPHP keeps the
  lower p99.

### Fixed

- A worker whose application fails to boot now says why on stderr
  (`pam-codeigniter: the application failed to boot: <class>: <message>
  (<file>:<line>)`) and exits with status 70. In `production`, CodeIgniter's
  exception handler printed nothing and exited with 0, so `pam start` only
  reported a worker that exited before readiness, for example when
  `app/Config/WorkerMode.php` was missing.

## 0.1.0 - 2026-12-24

### Added

- `vendor/bin/pam-codeigniter start`: serves a CodeIgniter 4.7.7+
  application from a foreground `pam start` cluster in CodeIgniter's worker
  mode, with `--workers`, `--host`, `--port` and `--public`. Other options go
  to `pam start` unchanged. The command hands its process to PAM, so a
  `SIGTERM` to it stops the cluster; on a PHP without `pcntl` it refuses to
  start instead of running PAM as a child that a `SIGTERM` would leave
  serving.
- `Pam\CodeIgniter\Worker`: boots the application once per worker with
  `Boot::bootWorker()` and runs, for each request, the steps of CodeIgniter's
  worker template in the same order. A test fails when the installed template
  gains a step the worker does not run.
- Responses are sent where PAM collects them, including downloads:
  `DownloadResponse::send()` ends every output buffer, PAM's too.
- PHP's default locale and timezone are restored from `Config\App` before
  each request (CodeIgniter 4.7.7 leaves them as the previous request set
  them; fixed in 4.7.8).
- A body sent without a `Content-Type`, such as CodeIgniter's error and 404
  pages, gets PHP's `default_mimetype` and `default_charset`
  (`text/html; charset=UTF-8`), as under PHP-FPM, instead of PAM's
  `text/plain`.
- The worker keeps the `display_errors` the app's boot file sets: in
  `development`, an exception shows CodeIgniter's detailed page, as under
  PHP-FPM, instead of the production page PAM's workers fell back to.
- `benchmarks/run.sh` compares pam-codeigniter with FrankenPHP's worker mode
  (CodeIgniter's own `frankenphp-worker.php`) and nginx + PHP-FPM on the same
  application, with the PHP settings of a `pam start` worker (tracing JIT, no
  timestamp checks) for all three. It stops when two runtimes answer a route
  with different bytes or a binary that is set cannot run, prints each
  round's ratios, and stops its servers on Ctrl-C or `SIGTERM`.
  Before timing, it reads the PHP settings of a live worker of each runtime
  (a `/settings` route that is not timed), records them with the run and
  stops if the OPcache or JIT settings differ.
