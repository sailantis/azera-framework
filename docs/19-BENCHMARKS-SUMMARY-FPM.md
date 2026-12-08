# Framework Competition — PHP-FPM Summary

The headline numbers from the measured nginx + PHP-FPM deployment: the cost of one pass over every endpoint, the plain routing request, the two data-access races, and what one request costs in memory. End-to-end HTTP over loopback, so the constant webserver overhead is included (see floor-http/floor-php in the dataset). The worker-recycling setting of the pool is stated with the server floor below, because it changes what each row contains.

**Environment** — PHP 8.5.11 · Linux 6.8.0-139-generic · OPcache: yes · JIT: tracing (buffer 64M) · 1000 iterations per run over 10 runs, lower is better.

**Frameworks** — Azera v0.8.0-rc.2 · Laravel 12.69.2 · Symfony 7.4.18 · Spiral 3.17.2 · CodeIgniter 4.7.4 · CakePHP 5.4.0 · Phalcon 6.0.0RC4.

_Measured 2026-12-08T16:15:27+00:00 · clarity-engine `v0.8.0-rc.1-2-gac1e547`_

## Total response times

Total time to serve one pass over the 23 endpoints EVERY entrant races (3 more are raced by only some, and are left out here so no framework is charged for work it does not do) — each framework's sum of its endpoint medians, not a single response time — drawn relative to the baseline, so a row states how many times the baseline's own total it needed. Each endpoint's median is boot-inclusive occupancy for this view's deployment model, so the total is the worker time one pass over those endpoints costs. The chart orders the frameworks by that total and prints each one's multiplier beside its row.

![Total response times](images/benchmarks/summary-fpm/speedup.svg)

## Feature benchmarks

One race per framework feature, each run as a real request against a real database. Each feature states the request it measures under its own heading. Every figure — the winner of each race and the margin over the runner-up — is in that feature's own chart below, which anchors each endpoint at its fastest framework.

### Routing
 `GET /api/routing/1` — matches a typed route and dispatches it to a constant handler — no template and no database access — so the band measures route matching and dispatch and nothing else. The endpoint sits in a deep bucket of the route table, which is where a compiled index actually saves work. `/echo` is drawn beside it: the same constant handler behind a STATIC route, i.e. the floor that route matching is measured against — and, like any floor, it is mostly the SERVER rather than the framework. Measured 2026-11-24 with `temp/echo-ab.php` on the bench VM, the entire framework layer on `/echo` costs single-digit microseconds, inside rows that print two to three orders of magnitude more. A difference of a few microseconds there is below the run-to-run spread, so read `/echo` as the common floor and NOT as a comparison between entrants; the charts that separate frameworks are the ones with real work in them.

![Routing](images/benchmarks/summary-fpm/feature-routing.svg)

### ORM / Active Record
 `GET /items` — loads one page of the 1,000 seeded rows through each framework's ORM / Active Record layer: 20 items plus a COUNT for the pagination total. The `-fast` band repeats that page with hydration switched off, so the cost of building one object per row can be read directly instead of inferred. These rows run with each framework's DEFAULT driver configuration. Azera ships an opt-in prepared-statement cache (`Database::useStatementCache()`) and it is DELIBERATELY DISABLED here: it is experimental, and its end-to-end effect on these endpoints measured below the run-to-run spread (+13 us to -19 us, sign flips between runs), so enabling it would move published numbers by an amount the harness cannot distinguish from zero. The isolated per-statement win is real and driver-dependent, so it is worth revisiting on PostgreSQL or MySQL, where it is far larger than on SQLite.

![ORM / Active Record](images/benchmarks/summary-fpm/feature-orm.svg)

### REST API (JSON)
 `GET /api/items` — serves the same page of items as a JSON response rather than HTML, which adds serialization to the ORM work. The `-fast` band repeats that response with hydration switched off, so serialization cost and hydration cost can be told apart.

![REST API (JSON)](images/benchmarks/summary-fpm/feature-rest-api.svg)

## Per-request memory

How much memory a single request needs, for every framework, measured inside the FPM worker that served it. The numbers come from the FPM worker process itself: because the entry script is torn down when the request ends, it appends one sample as it exits, and the harness reads that back. The pool is `pm = static` with `max_children = 1` and `max_requests = 0`, so this is ONE worker that stays alive for the whole block — which is why it has retained memory worth reporting at all.

A request's high-water mark is taken from the framework-ready boundary of the entry script to the moment the response is finished, with the mark reset at that boundary — so it counts exactly what serving the request cost, and never bleeds into the next one. Each endpoint was probed once, so the range shows how much the endpoints themselves differ — a property of the workload rather than of the measurement.

All seven frameworks are drawn on one shared MB axis. The **left cap** is the lightest probed endpoint, the **dot** is the median endpoint, and the **right cap** is the heaviest. Every mark is a measured endpoint rather than an interpolation, so each can be named — the three numbers printed beside each bar are those same three readings. The faint bar behind each mark runs from zero to the median, so a row's length is read against the axis rather than estimated from the caps. The multiplier beside a row divides its median by the lightest median on the page; the reference row carries none.

Rows are ordered by the **median** request — a framework's typical cost — so one heavy route cannot reorder the table on its own. A row that stays flat and a row that reaches far right therefore say different things: the first is cheap on every route, the second is cheap on a typical request until one heavy route sets the worst case a pool has to be sized for.

![Per-request memory](images/benchmarks/summary-fpm/resident-memory.svg)

## Latency by endpoint

Median in milliseconds, lower is better. **Bold** = fastest for that endpoint; a trailing `≈` = within the run-to-run noise band of the fastest, so read it as a tie rather than a defeat (`Tables::TIE_BAND` states the band and how it was calibrated). The median is the statistic the charts beside this table draw, so a cell and its bar are the same number; the dataset also carries a trimmed mean, which sits a few percent higher and ranks identically in all but two dead-heat cells, and it stays available for the outlier-robust cross-check rather than as a second published figure. Every number is END-TO-END per-request occupancy for the view's deployment model: the framework boot of that model is part of the cell, not parked in a separate chart. These are REAL deployments measured over HTTP: every row carries the constant server cost, which is why the values cluster — the floor note below states what stands under them. The workload column states what each request reads or writes. Every framework runs the same seeded database and the same page size, so the payload is identical no matter which framework served it; the workload column is the part of the suite that varies.

**Server floor** — measured nginx + PHP-FPM with `pm.max_requests=0`: the pool never recycles its worker, so no process is spawned per request — what remains is the FastCGI handshake plus a minimal script. A hello-world endpoint that boots nothing but PHP (`floor-php`) and a static file through nginx (`floor-http`) measure exactly that cost — the floor every row below stands on. Subtracting that floor leaves the framework's own per-request boot, which FPM still pays for every request even though its worker survives.

| Request | Workload | Azera | Laravel | Symfony | Spiral | CodeIgniter | CakePHP | Phalcon |
|---|---|---:|---:|---:|---:|---:|---:|---:|
| `GET /api/routing/1` | no DB — typed route + constant body (routing only) | **0.252** | 3.30 | 1.89 | 8.23 | 1.61 | 1.42 | 0.877 |
| `GET /` | no DB — routing + template only | **0.336** | 3.42 | 2.07 | 8.28 | 1.76 | 1.51 | 0.986 |
| `GET /echo` | no DB — static route, constant body (throughput floor) | **0.238** | 3.26 | 1.79 | 8.17 | 1.58 | 1.35 | 0.859 |
| `GET /items` | 20 of 1000 items (page 1, + COUNT) | **1.09** | 4.91 | 3.37 | 9.15 | 2.60 | 2.91 | 2.19 |
| `GET /items-fast` | 20 of 1000 items (page 1, + COUNT), hydrated rows not built | **0.995** | 4.62 | 3.27 | 9.00 | 2.49 | 2.82 | 2.10 |
| `GET /items/1` | 1 item by id | **0.984** | 4.55 | 2.68 | 8.94 | 2.44 | 2.68 | 1.90 |
| `POST /items` | 1 row upserted (sentinel #999999) | **2.05** | 5.82 | 3.67 | 10.2 | 3.52 | 3.83 | 2.98 |
| `GET /items-qb` | 20 of 1000 items (page 1, + COUNT) | **0.905** | 4.45 | 2.35 | 8.58 | 2.47 | 2.30 | 1.57 |
| `GET /items-qb/1` | 1 item by id | **0.882** | 4.28 | 2.27 | 8.54 | 2.38 | 2.22 | 1.44 |
| `POST /items-qb` | 1 row upserted (sentinel #999997) | **1.84** | 5.31 | 3.20 | 9.61 | 3.53 | 3.09 | 2.46 |
| `GET /api/items` | 20 of 1000 items as JSON | **0.907** | 4.37 | 2.67 | 8.12 | 2.42 | 2.56 | 1.90 |
| `GET /api/items-fast` | 20 of 1000 items as JSON, rows not hydrated | **0.819** | 4.00 | 2.58 | 7.92 | 2.31 | 2.52 | 1.81 |
| `GET /api/items/1` | 1 item by id as JSON | **0.840** | 4.18 | 2.39 | 8.04 | 2.32 | 2.53 | 1.79 |
| `POST /api/items` | 1 row upserted (sentinel #999998) | **1.75** | 5.30 | 3.41 | 9.30 | 3.43 | 3.64 | 2.84 |
| `GET /features/aop-tx` | 1 row upserted (sentinel #888800) | **1.75** | — | — | — | — | — | — |
| `GET /features/aop-tx-direct` | 1 row upserted (sentinel #888800) | **1.76** | 4.81 | 3.03 | 9.83 | 3.44 | 2.84 | 2.27 |
| `GET /features/aop-tx-explicit` | 1 row upserted (sentinel #888800) | **1.70** | — | — | 9.83 | — | — | — |
| `GET /features/aop-cache` | COUNT(*) of 1000 rows, cached 10s by #[Cache] (miss = query) | **0.806** | — | — | — | — | — | — |
| `GET /features/aop-cache-direct` | COUNT(*) of 1000 rows, cached 10s by hand (miss = query) | **0.782** | 4.10 | 2.61 | 8.84 | 2.29 | 2.42 | 1.39 |
| `GET /features/log` | no DB — one in-memory log sink per entrant | **0.336** | 3.60 | 1.92 | 8.55 | 1.73 | 1.43 | 0.966 |
| `GET /features/db-events` | 1 row upserted (sentinel #888800) + COUNT(*), events collected | **1.68** | 5.13 | 3.78 | 10.2 | 3.54 | 3.60 | 2.35 |
| `GET /features/events` | no DB — in-process listeners | **1.58** | 4.81 | 3.01 | 9.83 | 3.46 | 2.86 | 2.28 |
| `GET /features/validation` | no DB — validator run | **0.260** | 4.27 | 2.25 | 8.59 | 2.08 | 1.80 | 1.02 |
| `GET /features/config` | no DB — config lookup | **0.240** | 3.30 | 1.90 | 8.45 | 1.71 | 1.35 | 0.879 |
| `GET /features/rate-limit` | no DB — cache-backed limiter | **0.248** | 3.44 | 1.95 | 8.63 | 1.72 | 1.48 | 0.924 |
| `GET /features/lifecycle-hooks` | no DB — a request/response hook stamps a header and sets 203, via each framework's own mechanism | **0.247** | 3.32 | 1.91 | 8.56 | 1.70 | 1.39 | 0.885 |

**Full comparison** — this page is a summary. The complete report, with every feature chart and the endpoint table for all seven frameworks, is published at:

- The complete report (all seven frameworks, every feature chart) — <https://sailantis.github.io/azera-competition/benchmarks/>
- This model, measured end to end — <https://sailantis.github.io/azera-competition/benchmarks/view-real-fpm.html>
- The same work as a resident worker (Volucer) — <https://sailantis.github.io/azera-competition/benchmarks/view-summary-volucer.html>

---

> **Auto-generated.** This page and its charts are produced by the `azera-competition` repository:
> `php run.php --apps=azera,laravel,symfony,spiral,codeigniter,cakephp --warm --cold --seed --out=results/free-for-all-opcache-iso`
> then `php scripts/derive-fpm.php results/free-for-all-opcache-iso` and `php scripts/report.php --publish=framework`. Do not edit by hand — re-run the benchmark to update it.

Every chart is a plain SVG generated from the result JSON, so the numbers and the diagrams can never disagree.
