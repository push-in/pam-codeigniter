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
- Memory is the PSS (proportional set size) of every process the server runs, read right after each route. Pages that workers share are counted once.
- Rounds alternate the runtimes (A B C, A B C, ...) so that a busy moment of the machine does not land on one of them only. The first table shows the median of the rounds (`ROUNDS`, 3 by default); the second, each round's ratio of requests per second between two runtimes.

Rerun it:

```sh
PHP_FPM_BIN=/path/to/php-fpm NGINX_BIN=/path/to/nginx FRANKENPHP_BIN=/path/to/frankenphp \
    benchmarks/run.sh
```

A runtime whose binary is not set is skipped, with a line saying so; a binary that is set but cannot be run stops the script. `benchmarks/results/` keeps the raw CSV and the machine details of every run.

## Results

Run of 24 December 2026 ([raw CSV](results/20261224T141535Z.csv), [machine details](results/20261224T141535Z.env)): pam 2.2.43, FrankenPHP 1.14.2 (its static build, PHP 8.6.1, Caddy 2.11.9), PHP-FPM 8.5.14, nginx 1.30.9, CodeIgniter 4.7.7, 4 workers, 5 rounds (`ROUNDS=5`). The machine is an Intel Core i7-1255U laptop chip (12 threads, Linux 7.0) that was running other jobs: its load average was 22 at the start. Treat the figures as ratios on one machine, not as absolute numbers.

| Route | Runtime | req/s (median) | req/s (min–max) | p50 ms | p99 ms | memory MiB (PSS) | processes | errors |
|---|---|---:|---:|---:|---:|---:|---:|---|
| `/` | pam | 2,283 | 1,622–2,341 | 30.17 | 63.10 | 46.8 | 6 | none |
| `/users/42?fields=name,email` | pam | 1,843 | 1,654–2,295 | 33.64 | 66.82 | 47.6 | 6 | none |
| `/posts?page=3` | pam | 2,039 | 1,415–2,079 | 25.83 | 65.97 | 47.9 | 6 | none |
| `/` | frankenphp | 1,695 | 1,561–1,852 | 36.31 | 57.34 | 127.8 | 1 | none |
| `/users/42?fields=name,email` | frankenphp | 1,807 | 1,650–1,840 | 34.38 | 51.12 | 128.1 | 1 | none |
| `/posts?page=3` | frankenphp | 1,650 | 1,596–1,839 | 37.22 | 57.29 | 128.4 | 1 | none |
| `/` | fpm | 1,144 | 996–1,177 | 54.47 | 79.84 | 31.3 | 8 | none |
| `/users/42?fields=name,email` | fpm | 983 | 880–1,078 | 62.85 | 88.00 | 31.4 | 8 | none |
| `/posts?page=3` | fpm | 1,030 | 900–1,113 | 61.02 | 94.68 | 32.4 | 8 | none |

Requests per second of one runtime over another, in the same round:

| Route | Ratio of req/s | per round | median |
|---|---|---|---:|
| `/` | pam ÷ frankenphp | 1.04×, 1.26×, 1.29×, 1.05×, 1.48× | 1.26× |
| `/` | pam ÷ fpm | 1.38×, 2.04×, 1.95×, 1.58×, 2.35× | 1.95× |
| `/` | frankenphp ÷ fpm | 1.33×, 1.62×, 1.52×, 1.50×, 1.59× | 1.52× |
| `/users/42?fields=name,email` | pam ÷ frankenphp | 0.91×, 0.97×, 1.27×, 1.06×, 1.39× | 1.06× |
| `/users/42?fields=name,email` | pam ÷ fpm | 1.53×, 1.71×, 2.33×, 1.91×, 2.61× | 1.91× |
| `/users/42?fields=name,email` | frankenphp ÷ fpm | 1.69×, 1.75×, 1.84×, 1.81×, 1.88× | 1.81× |
| `/posts?page=3` | pam ÷ frankenphp | 0.86×, 1.12×, 1.13×, 1.19×, 1.28× | 1.13× |
| `/posts?page=3` | pam ÷ fpm | 1.41×, 1.87×, 2.31×, 1.73×, 1.99× | 1.87× |
| `/posts?page=3` | frankenphp ÷ fpm | 1.64×, 1.66×, 2.04×, 1.45×, 1.55× | 1.64× |

- **pam-codeigniter and FrankenPHP** are close. pam-codeigniter served more requests per second in 12 of the 15 route-rounds (medians 1.06× to 1.26×), and FrankenPHP served more in 3 (0.86× to 0.97×). pam-codeigniter's numbers also swing more from round to round.
- **FrankenPHP has the better tail latency.** Its p99 was lower than pam-codeigniter's on `/posts` in all 5 rounds and in 3 of 5 rounds on `/users/42`; on `/` pam-codeigniter's p99 was lower in 3 of 5. On the medians, FrankenPHP's p99 is lower on every route (51–57 ms against 63–67 ms).
- **Both worker modes against PHP-FPM:** pam-codeigniter served 1.4× to 2.6× the requests of PHP-FPM and FrankenPHP 1.3× to 2.0×, round by round. On every route, the slowest round of each beat PHP-FPM's fastest round.
- The gain is smaller than with lighter frameworks. CodeIgniter's worker mode still builds the request, response, router, filters and most services again for every request; on this machine that took 1–2.5 ms per request inside `CodeIgniter::run()` (its own benchmark timers), against well under 0.1 ms for the reset and cleanup pam-codeigniter adds. Both worker modes pay that cost.
- **Memory:** PHP-FPM uses the least, about 31 MiB for 4 children and nginx, against about 47 MiB for PAM's master, front and 4 workers (part of that is the extra extensions in PAM's PHP, see above) and about 128 MiB for FrankenPHP's single process.
- FrankenPHP runs PHP 8.6.1, the PHP of its official static build; the other two run PHP 8.5.
- The three servers answer each route with the same bytes: the script compares every body with the first runtime's and stops if one differs.

The previous run ([`results/20261224T001501Z.csv`](results/20261224T001501Z.csv)) had no FrankenPHP and gave PHP-FPM OPcache without the JIT and with timestamp checks, while PAM's workers had the JIT on. The ratio barely moved with the settings aligned (pam-codeigniter ÷ PHP-FPM was 1.8× to 2.2× on the medians there, 1.9× to 2.0× here), so this application spends little time where the JIT helps; the settings match now anyway.
