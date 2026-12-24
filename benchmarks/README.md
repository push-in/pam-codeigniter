# Benchmark

`run.sh` serves one CodeIgniter 4 application with each runtime below and loads every route with [wrk](https://github.com/wg/wrk). The application is CodeIgniter's app starter (`codeigniter4/framework` 4.7.7) in production mode, with the routes and controller in [`app/`](app) on top.

| Runtime | How the app runs |
|---|---|
| pam-codeigniter | `pam vendor/bin/pam-codeigniter start --workers 4`, PAM's own PHP 8.5 |
| FrankenPHP | CodeIgniter's own worker entry point (`frankenphp-worker.php`, as `php spark worker:install` writes it), 4 workers and 4 threads ([`conf/Caddyfile`](conf/Caddyfile)); its official static build, PHP 8.6.1 |
| nginx + PHP-FPM | `public/index.php`, `pm = static` with 4 children over a Unix socket ([`conf/`](conf)), PHP 8.5 built from php.net |

All of them run the same `vendor/` directory. PHP-FPM and FrankenPHP get the PHP settings a `pam start` worker runs with ([`conf/php.ini`](conf/php.ini), and `php_ini` in the Caddyfile): OPcache with the tracing JIT and no timestamp checks, which `pam start` sets for its workers.

The PHP-FPM build carries only the extensions CodeIgniter needs: 20 compiled in, plus `intl` built with `phpize`, which `conf/php.ini` loads. PAM's PHP loads 56 (`gd`, `curl`, PDO drivers and so on), so its memory figure includes extensions this app never uses.

## Method

- The server runs on CPUs `0-3` and wrk on `4-5` (`taskset`), so they never share a core.
- Each route gets 5 s of warm-up, then `wrk -t2 -c64 -d20s --latency`.
- Before timing a route, the script checks that it answers `200` with `application/json`, and the same bytes as the first runtime. A misrouted server answers fast too.
- Before timing, the script reads the PHP settings of a live worker of each runtime from the app's `/settings` route, which is never timed (PHP version, SAPI, OPcache, JIT mode and buffer, timestamp checks, `memory_limit`, `realpath_cache_size`, number of extensions). It writes them to the run's `.env` file, prints them as a table and stops if the OPcache and JIT settings of a runtime differ from the first one's.
- Memory is the PSS (proportional set size) of every process the server runs, read right after each route. Pages that workers share are counted once.
- Rounds alternate the runtimes (A B C, A B C, ...) so that a busy moment of the machine does not land on one of them only. The first table shows the median of the rounds (`ROUNDS`, 3 by default); the second, each round's ratio of requests per second between two runtimes.

Rerun it:

```sh
PHP_FPM_BIN=/path/to/php-fpm NGINX_BIN=/path/to/nginx FRANKENPHP_BIN=/path/to/frankenphp \
    benchmarks/run.sh
```

A runtime whose binary is not set is skipped, with a line saying so; a binary that is set but cannot be run stops the script. `benchmarks/results/` keeps the raw CSV and the machine details of every run.

## Results

Run of 24 December 2026 ([raw CSV](results/20261224T160804Z.csv), [machine details and settings](results/20261224T160804Z.env)): pam 2.2.43, FrankenPHP 1.14.2 (its static build, PHP 8.6.1, Caddy 2.11.9), PHP-FPM 8.5.14, nginx 1.30.9, CodeIgniter 4.7.7, 4 workers, 5 rounds (`ROUNDS=5`). The machine is an Intel Core i7-1255U laptop chip (12 threads, Linux 7.0) that was running other jobs: its load average was 12 at the start. Treat the figures as ratios on one machine, not as absolute numbers.

| Route | Runtime | req/s (median) | req/s (min–max) | p50 ms | p99 ms | memory MiB (PSS) | processes | errors |
|---|---|---:|---:|---:|---:|---:|---:|---|
| `/` | pam | 1,713 | 1,506–2,227 | 34.82 | 73.27 | 47.5 | 6 | none |
| `/users/42?fields=name,email` | pam | 1,676 | 1,517–2,214 | 31.08 | 82.49 | 48.2 | 6 | none |
| `/posts?page=3` | pam | 1,547 | 1,341–2,099 | 34.16 | 93.04 | 48.8 | 6 | none |
| `/` | frankenphp | 1,730 | 1,226–1,797 | 35.56 | 60.24 | 132.0 | 1 | none |
| `/users/42?fields=name,email` | frankenphp | 1,679 | 1,320–1,758 | 36.25 | 62.12 | 131.3 | 1 | none |
| `/posts?page=3` | frankenphp | 1,693 | 1,410–1,804 | 36.38 | 57.17 | 132.3 | 1 | none |
| `/` | fpm | 980 | 827–1,190 | 59.64 | 95.59 | 31.4 | 8 | none |
| `/users/42?fields=name,email` | fpm | 1,031 | 769–1,089 | 61.08 | 95.86 | 31.5 | 8 | none |
| `/posts?page=3` | fpm | 885 | 832–1,149 | 71.14 | 107.08 | 31.6 | 8 | none |

Requests per second of one runtime over another, in the same round:

| Route | Ratio of req/s | per round | median |
|---|---|---|---:|
| `/` | pam ÷ frankenphp | 0.90×, 0.87×, 1.29×, 1.44×, 1.40× | 1.29× |
| `/` | pam ÷ fpm | 1.39×, 1.27×, 2.52×, 2.30×, 1.75× | 1.75× |
| `/` | frankenphp ÷ fpm | 1.53×, 1.46×, 1.96×, 1.60×, 1.25× | 1.53× |
| `/users/42?fields=name,email` | pam ÷ frankenphp | 1.00×, 0.89×, 1.26×, 1.34×, 1.08× | 1.08× |
| `/users/42?fields=name,email` | pam ÷ fpm | 1.58×, 1.39×, 2.15×, 2.29×, 1.59× | 1.59× |
| `/users/42?fields=name,email` | frankenphp ÷ fpm | 1.58×, 1.56×, 1.71×, 1.72×, 1.46× | 1.58× |
| `/posts?page=3` | pam ÷ frankenphp | 0.79×, 0.90×, 1.16×, 1.13×, 1.05× | 1.05× |
| `/posts?page=3` | pam ÷ fpm | 1.51×, 1.35×, 2.13×, 1.92×, 1.82× | 1.82× |
| `/posts?page=3` | frankenphp ÷ fpm | 1.91×, 1.50×, 1.83×, 1.69×, 1.73× | 1.73× |

PHP settings read from a live worker of each runtime (`/settings`):

| Setting | pam | frankenphp | fpm |
|---|---|---|---|
| `php` | 8.5.14 | 8.6.1 | 8.5.14 |
| `sapi` | embed | frankenphp | fpm-fcgi |
| `opcache` | true | true | true |
| `jit` | tracing | tracing | tracing |
| `jit_on` | true | true | true |
| `jit_buffer_size` | 134217712 | 134217712 | 134217712 |
| `validate_timestamps` | false | false | false |
| `memory_limit` | 128M | 128M | 128M |
| `realpath_cache_size` | 4096K | 4096K | 4096K |
| `extensions` | 56 | 79 | 21 |

- **pam-codeigniter and FrankenPHP are close.** pam-codeigniter served more requests per second in 9 of the 15 route-rounds (up to 1.44×), FrankenPHP in 6 (0.79× to 1.00×). The medians of the per-round ratios are 1.05× to 1.29×, but the median req/s of each route is slightly higher for FrankenPHP: the difference is inside the noise of this machine. pam-codeigniter's numbers swing more from round to round.
- **FrankenPHP has the better tail latency.** Its p99 was lower than pam-codeigniter's on `/users/42` and `/posts` in all 5 rounds, and in 2 of 5 on `/`. On the medians, FrankenPHP's p99 is 57–62 ms against 73–93 ms.
- **Both worker modes against PHP-FPM:** pam-codeigniter served 1.3× to 2.5× the requests of PHP-FPM and FrankenPHP 1.3× to 2.0×, round by round.
- The gain is smaller than with lighter frameworks. CodeIgniter's worker mode still builds the request, response, router, filters and most services again for every request; on this machine that took 1–2.5 ms per request inside `CodeIgniter::run()` (its own benchmark timers), against well under 0.1 ms for the reset and cleanup pam-codeigniter adds. Both worker modes pay that cost, and it hides the part of each request where the two servers differ.
- **Memory:** PHP-FPM uses the least, about 31 MiB for 4 children and nginx, against about 48 MiB for PAM's master, front and 4 workers (part of that is the extra extensions in PAM's PHP, see above) and about 132 MiB for FrankenPHP's single process.
- FrankenPHP runs PHP 8.6.1, the PHP of its official static build; the other two run PHP 8.5. OPcache and JIT settings are the same in all three (table above).
- That static build is linked against musl libc. FrankenPHP's own performance guide says PHP is slower with musl and recommends a glibc build for production; this benchmark used the static release binary, so its FrankenPHP figures may be lower than a glibc build would give.
- The three servers answer each route with the same bytes: the script compares every body with the first runtime's and stops if one differs.

Earlier runs: [`results/20261224T141535Z.csv`](results/20261224T141535Z.csv), with the same settings but no `/settings` check, gave the same picture (pam-codeigniter ÷ FrankenPHP 1.06× to 1.26× on the medians of the ratios, FrankenPHP with the lower p99 on every route). [`results/20261224T001501Z.csv`](results/20261224T001501Z.csv) had no FrankenPHP and gave PHP-FPM OPcache without the JIT and with timestamp checks, while PAM's workers had the JIT on; pam-codeigniter ÷ PHP-FPM was 1.8× to 2.2× there, so this application spends little time where the JIT helps.
