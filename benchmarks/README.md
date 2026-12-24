# Benchmark

`run.sh` serves one CodeIgniter 4 application with each runtime below and loads every route with [wrk](https://github.com/wg/wrk). The application is CodeIgniter's app starter (`codeigniter4/framework` 4.7.7) in production mode, with the routes and controller in [`app/`](app) on top.

| Runtime | How the app runs |
|---|---|
| pam-codeigniter | `pam vendor/bin/pam-codeigniter start --workers 4`, PAM's own PHP 8.5 |
| FrankenPHP | CodeIgniter's own worker entry point (`frankenphp-worker.php`, as `php spark worker:install` writes it), 4 workers and 4 threads ([`conf/Caddyfile`](conf/Caddyfile)) |
| nginx + PHP-FPM | `public/index.php`, `pm = static` with 4 children over a Unix socket ([`conf/`](conf)), PHP 8.5 built from php.net |

All of them run the same `vendor/` directory. PHP-FPM gets the PHP settings PAM's embedded PHP reports, with OPcache on and JIT off ([`conf/php.ini`](conf/php.ini)).

The PHP-FPM build carries only the extensions CodeIgniter needs: 20 compiled in, plus `intl` built with `phpize`, which `conf/php.ini` loads. PAM's PHP loads 56 (`gd`, `curl`, PDO drivers and so on), so its memory figure includes extensions this app never uses.

## Method

- The server runs on CPUs `0-3` and wrk on `4-5` (`taskset`), so they never share a core.
- Each route gets 5 s of warm-up, then `wrk -t2 -c64 -d20s --latency`.
- Before timing a route, the script checks that it answers `200` with `application/json`. A misrouted server answers fast too.
- Memory is the PSS (proportional set size) of every process the server runs, read right after each route. Pages that workers share are counted once.
- Rounds alternate the runtimes (A B C, A B C, A B C) so that a busy moment of the machine does not land on one of them only. The tables show the median of 3 rounds.

Rerun it:

```sh
PHP_FPM_BIN=/path/to/php-fpm NGINX_BIN=/path/to/nginx FRANKENPHP_BIN=/path/to/frankenphp \
    benchmarks/run.sh
```

A runtime without a binary is skipped. `benchmarks/results/` keeps the raw CSV and the machine details of every run.

## Results

Run of 24 December 2026 ([raw CSV](results/20261224T001501Z.csv), [machine details](results/20261224T001501Z.env)): pam 2.2.42, PHP-FPM 8.5.14, nginx 1.30.9, CodeIgniter 4.7.7, 4 workers. The machine is an Intel Core i7-1255U laptop chip (12 threads, Linux 7.0) that was running other jobs, with a load average of 16 when the run started. Treat the figures as ratios on one machine, not as absolute numbers.

| Route | Runtime | req/s (median) | req/s (min–max) | p50 ms | p99 ms | memory MiB (PSS) | processes | errors |
|---|---|---:|---:|---:|---:|---:|---:|---|
| `/` | pam | 1,999 | 1,543–2,310 | 21.31 | 80.68 | 43.3 | 6 | none |
| `/users/42?fields=name,email` | pam | 1,817 | 1,580–2,238 | 30.36 | 75.15 | 43.8 | 6 | none |
| `/posts?page=3` | pam | 1,385 | 1,267–2,078 | 42.06 | 95.08 | 44.2 | 6 | none |
| `/` | fpm | 957 | 830–987 | 66.27 | 97.38 | 28.4 | 8 | none |
| `/users/42?fields=name,email` | fpm | 835 | 819–841 | 75.93 | 118.83 | 28.4 | 8 | none |
| `/posts?page=3` | fpm | 778 | 690–888 | 81.25 | 118.66 | 28.6 | 8 | none |

- pam-codeigniter served about twice the requests per second of PHP-FPM on every route (1.8× to 2.2× on the medians), and its slowest round beat PHP-FPM's fastest round on every route.
- The gain is smaller than with lighter frameworks. CodeIgniter's worker mode still builds the request, response, router, filters and most services again for every request; on this machine that took 1–2.5 ms per request inside `CodeIgniter::run()` (its own benchmark timers), against well under 0.1 ms for the reset and cleanup pam-codeigniter adds.
- PHP-FPM uses less memory here: about 28 MiB for 4 children and nginx, against about 44 MiB for PAM's master, front and 4 workers. Part of the difference comes from the extra extensions in PAM's PHP (see above).

FrankenPHP is not in this run yet. The script and [`conf/Caddyfile`](conf/Caddyfile) are ready for it, and its column will be added from a run on the same machine.
