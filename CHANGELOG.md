# Changelog

All notable changes to `sailantis/azera-framework` are documented here.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [0.8.0] - 2027-01-01

Install with `composer require`. Stable release of 0.8.0; it supersedes 0.8.0-rc.3 and
includes everything in rc.1 through rc.3. Test suite: 1453 tests, 3343 assertions, 3 skipped.

Version 0.8 requires `sailantis/clarity-engine` **0.8** (template warmup), updates cookie
emission, changes the `Advised` AOP marker to an interface and adds route context groups.
**`Request::get()` and `Request::setInput()` are removed, and `Response::setStatus()` gained
an optional body that overriding subclasses must accept.** See
[docs/UPGRADING.md](docs/UPGRADING.md).

### Fixed

- **Resident workers no longer leak controller and view state across requests.**
  `AppContext::clearRequestScope()` now drops cached `Azera\Core\Controller`
  instances (they hold request state such as filters and pagination) and clears
  variables set on an already-resolved `ViewEngine` via its new `clearVars()`
  method.

## [0.8.0-rc.3] - 2026-12-28

Third release candidate for 0.8.0; it supersedes 0.8.0-rc.2 and includes
everything in it. Test suite: 1451 tests, 3337 assertions, 3 skipped.

**`Request::get()` and `Request::setInput()` are removed, and
`Response::setStatus()` gained an optional body that overriding subclasses must
accept.** See [docs/UPGRADING.md](docs/UPGRADING.md).

This candidate adds CLI option handling before task construction, a
pre-construction dispatch listener, request input setters, and joined-column
validation against the joined model's metadata.

### Added

- **`AppContext::unset()`.** Removes a service registration and its cached
  instance. A built-in service (e.g. `EventDispatcherInterface`, `LoggerInterface`)
  falls back to its default definition, so a resident worker can deactivate
  wiring installed for a period of work without rebuilding the context; any other
  id is dropped so `has()` is false. `set($id, null)` was not a removal — it
  registers the id itself as an autowire target, which makes `get()` fail for an
  interface. Also: `AppContext::set()` docs now state what null means.

- **`Response::status()` takes an optional body.** `Response::status(404, 'Not Found')`
  creates a status response with that body in one call. Omitting the argument keeps the
  body empty, as before.

- **`Response::setStatus()` takes an optional body.** `->setStatus(404, 'Not Found')`
  sets the status and the body in one call, for the common case of a status that
  carries its own message. Passing a body is exactly `setBody()`, so it drops a
  file body the same way. Omitting the argument leaves the body untouched, so a
  middleware that overrides only the status does not discard the body written
  before it. A status with no body (204, 304, 1xx) still needs
  `->setStatus(204, '')`: `''` is an empty body, `null` is an omitted argument.

  The parameter is optional but the signature is not backward compatible for
  **overriding subclasses**: PHP requires an override to accept every parent
  parameter, so a subclass that declares `setStatus(int $code): static` fails to
  load against this version. Add the parameter to the override, or drop it.
  Internal calls through the base class are unaffected.

- **`Request` can rewrite its input bags in place.** `setQuery()`, `setPost()`,
  `setCookie()` and `setServer()` write a single named value and return `$this`
  for chaining, and `hasCookie()`/`hasServer()` add existence checks for the two
  bags that lacked one. A worker adapter or middleware can fill or normalise a
  value before dispatch without replacing the `Request` object.

  Each setter writes **one** bag: `setQuery()` writes `query()`, `setPost()`
  writes `post()`. Nothing is mirrored into another bag, so `query()` and
  `post()` keep meaning what they say. `input()` is the merged view and is
  invalidated by the two setters that can affect it, then rebuilt on next read.
  `setCookie()`/`setServer()` do not touch it — cookies and server variables are
  not part of the merge.

  Every setter takes `string $value`, so only strings are stored: a non-string
  argument coerces to a string, or raises a `TypeError` when the caller declares
  `strict_types=1`. Pass the value you want to read back, not a number you
  expect to get back as a number.

  The input bags are now `protected` instead of `private`, so a subclass that
  overrides one of these methods can still reach the underlying data.

- **`Console::option()` / `Console::options()`.** The console now holds the
  options it parses, so a flag is readable without a task instance. Its main use
  is code that runs between parsing and the action — a middleware reading a
  global flag — and it is what `Console::instantiateTask()` reads from.

- **`Console::onDispatch()` — a pre-construction hook.** Registers a callback
  that runs on every dispatch after argv is parsed and before the task is
  constructed, receiving the parsed options plus the task and action names.

  This fills a gap neither middleware nor interceptors can: both run inside the
  action pipeline, so the task already exists and its constructor has already
  read `$this->options`. A listener is the only point where the options exist and
  the task does not, which makes it the place for global setup driven by a flag
  (the `--verbosity` / `--silent` case in a project entry point).

  Listeners are skipped for `--help` and for an unknown task, run in registration
  order, and run before `--context` is applied and before the action name is
  validated. A listener that must refuse a command throws; the exception
  propagates out of `process()`.

### Changed

- **Task constructors now see `$this->options` and `$this->console`.** The
  options are parsed before the task is constructed, but were assigned
  afterwards, so a constructor that read `$this->options['model-setup'] ?? $x`
  silently got `$x` — the flag parsed correctly and never took effect. Tasks are
  now built with `ReflectionClass::newInstanceWithoutConstructor()`, the two
  properties are assigned, and only then is the constructor invoked.

  The constructor signature is unchanged (`__construct()`, no parameters), and
  the failure modes are the ones `new $class()` had: an abstract class still
  fails, a constructor with required parameters still throws
  `ArgumentCountError`, and the constructor still runs exactly once (including
  a subclass `parent::__construct()` call).

  A constructor that assigns `$this->options` or `$this->console` itself is
  overwritten by the console after construction — the parsed argv and the
  dispatching console are not a task's to rewrite. Reading them is the point;
  writing them was never supported.

  **This changes behaviour for existing tasks.** A constructor that read
  `$this->options` and silently fell back to a default will now honour the flag,
  which is the fix, but a task whose defaults were tuned around the old
  behaviour will run differently.

- **`Request::input()` merges GET+POST on first read instead of in the
  constructor.** The merged bag used to be built eagerly for every request, even
  ones that never call `input()`. It is now built by `input()` or `hasInput()`
  on first use (`mergedInput`), and dropped by `setQuery()`/`setPost()` so the
  next read rebuilds it. Precedence is unchanged and still explicit rather than
  inherited from `php.ini`: POST wins over GET.

  `input()` is a **read-only** view. Write through `setQuery()`/`setPost()`: an
  injected request value has to live in one of the two bags, and a separate
  "input" write would leave `query()`/`post()` disagreeing with `input()`. Any
  `input()` value that is `null` reads as absent, so it falls back to the
  `$default` argument, matching how `query()`/`post()` treat `null` and how
  `hasInput()`/`hasQuery()`/`hasPost()` treat it — all four use `isset()`.

- **BREAKING: `Request::get()` and `Request::setInput()` are removed.** `get()`
  was a pure alias of `query()` — both read the `$_GET` bag and returned it
  whole when `$name` was null — and shared its name with `AppContext::get()`,
  which means something entirely different (service lookup), so a misread was
  easy to miss. `setInput()` wrote a third bag that only `input()` could see,
  which made `input()` disagree with both `query()` and `post()`; the setters
  above cover every case it served. Nothing in the framework called either
  method; update any application code that did.

- **The outer middleware chain is built once per route instead of once per
  request.** `Dispatcher::buildPipeline()` normalised the global middleware list
  and re-wrapped the whole chain on every request, for a chain that cannot
  change: it captures only middleware instances, the core handler and `$this`,
  and the core handler re-resolves the controller on each call. The built chain
  is now cached in `$outerPipelineCache`, keyed by controller class, action and
  group names.

  Measured at `php-attach`, W=32, c=96, t=12, JIT on, 3 passes × 4 rounds:
  **98,665 → 100,275 rps median (+1.6%)**, and in-process `dispatch()`
  4,940 → 4,290 ns (**−13%**). A route with two global middleware now costs
  3,683 → 2,022 ns.

  Correctness rules, all tested:

  * **A route with route variables is not cached.** `/items/{id}` carries `$vars`,
    which the core handler captures, so caching it would add one entry per
    distinct URL — an unbounded map in a long-lived worker. It keeps building
    per request, exactly as before.
  * **`addMiddleware()` and `defineMiddlewareGroup()` invalidate every cached
    chain.** Both run at boot; reusing a chain built before a group was
    redefined would be a silent behaviour change, which is the one failure a
    chain cache must not have.
  * Middleware still runs on every request; only its *assembly* is amortised.

- **Hex/RGB styles adapt to the terminal's color depth.** `Console` detects
  support for 24-bit truecolor, the 256-color palette, or the basic 16-color
  palette. It emits `\033[38;2;R;G;Bm` only when truecolor is supported. At
  lower depths, a hex color maps to the nearest available palette entry; below
  256 colors, only the named style in a style list (for example,
  `['bcyan', '#2cc4eb']`) is applied. Previously, any TTY was treated as
  truecolor. In terminals such as XShell over SSH with `TERM=xterm` and
  `COLORTERM` unset, truecolor sequences could be interpreted as separate SGR
  codes, affecting text and background colors. `Console::colorDepth()` and
  `Console::setColorDepth()` expose the detected depth and allow it to be set.

- **`NO_COLOR` and `TERM=dumb` disable styling.** `NO_COLOR` (any value) is now
  honoured by `Console::hasColors()`, and `detectColorSupport()` returns false
  for `TERM=dumb`.

- **`Database::selectAll()` now returns `array`, and both read helpers require
  result columns.** Previously, `selectAll()` returned `true` for a statement
  with no result columns. For example, `count($db->selectAll('DELETE ...'))`
  then raised a `TypeError` in the caller. `selectAll()` and `selectRow()` now
  throw `Azera\Db\Exception` for such statements; use `query()` for writes.
  The narrowed return type is covariant, so subclasses and test doubles that
  already declare `: array` remain compatible.

- **Task discovery scans registered namespaces by default.** Previously,
  `autodiscover()` scanned every `composer.json` PSR-4 root on each
  `process()` call. Determining whether a matching `*Task.php` file declares a
  task requires loading it, which can run its include-time code. Scanning PSR-4
  roots is now opt-in via `Console::setScanPsr4Roots(true)`. In this mode,
  discovery checks classes through the project autoloader, which may load
  matching files. Use `addNamespace()` to register task namespaces explicitly,
  including those outside `App\Tasks`.

### Fixed

- **`Query::count()` sums every count row the statement returns.** Previously it read
  only the first value with `fetchColumn()`. A statement yielding several count rows
  now returns their total.

- **Model-mode field validation resolves qualified fields against the source
  they name.** `columns()`, `orderBy()` and `groupBy()` stripped the qualifier
  and checked the field against the query's own model, so a joined column was rejected when the joined model was the one that declared it. Each source
  registered by `table()`, `from()` and `join()` now records its model, and a
  qualified field is validated against that model's metadata. A field set
  before its `join()` is deferred and re-checked at compile time, so chain
  order does not matter. Qualifiers with no metadata (subquery aliases,
  literal tables, mapping entries) are not checked, and `Query::raw()` is
  unaffected. Typo detection is unchanged for the root model and is now
  precise for joined models — the message names the joined class and alias.

- **Abstract task classes are skipped during discovery.** For example,
  `app/Tasks/BaseTask.php` may match the `*Task.php` suffix and extend `Task`
  while remaining abstract. Discovery now registers only instantiable classes.

- **`ORDER BY` and `GROUP BY` accept a select-list alias.** An alias declared in the
  query's own `columns()` — `title AS headline` or `Sql::raw('COUNT(*)')->as('n')` —
  is accepted by `orderBy()` and `groupBy()` in model mode instead of being rejected
  as an unknown field. An alias from another query is still rejected.

- **`Console` parameter coercion accepts scientific notation.** With
  `setCoerceParams(true)`, `1e3` now coerces to `float` rather than staying a string.
  Leading-zero tokens such as `0123` remain strings.

- **Composer root and PSR-4 caches are scoped to each `Console` instance.**
  They were previously stored in method-level static variables shared by all
  instances in the process. As a result, calling `setComposerRoot()` on a
  second console did not update the root used for scanning. The method now
  invalidates both caches when the root changes.

## [0.8.0-rc.2] - 2026-12-08

Second release candidate for 0.8.0; it supersedes 0.8.0-rc.1 and includes
everything in it. Test suite: 1375 tests, 3162 assertions, 3 skipped.

**`Azera\Aop\Advised` is an interface now, not a class attribute.** Classes still
marked `#[Advised]` compile but are no longer proxied, so their advised methods run
unintercepted. See [docs/UPGRADING.md](docs/UPGRADING.md).

This candidate adds route context groups, explicit ORM write intent, a cheaper
`exists()` compilation, and a statement pool that the ORM's read paths actually
return to. The statement pool remains **experimental and off by default**.

### Added

- **Route context groups.** Define container wiring once and activate it only for
  routes that require it.

  ```php
  // Register the group activator.
  $dispatcher->defineContextGroup('aop', function (AppContext $ctx): void {
      $ctx->setAopCacheDir($dir);
      $ctx->registerInterceptors([...]);
  });

  // Apply the group to selected routes.
  $router->context('aop', function ($r) {
      $r->get('/features/aop-tx', '::aopAction');
  });
  ```

  `Router::context()` stores group names per route in the cache.
  `Dispatcher::defineContextGroup()` registers activators, and `activateContexts()`
  runs each required activator once per request after `match()` and before service
  resolution. `activateAllContexts()` activates every declared group when no route
  is matched, such as in the console.

  Undeclared groups are skipped so cached routes remain usable after wiring changes.
  On the Azera benchmark app under php-fpm, `GET /echo` boot time measured
  70-79 µs → 55.8 µs; routes without AOP or logging avoid initializing those services
  and probing the proxy cache directory.

- **`--context` selects context groups for console tasks.** The console activates
  groups before constructing a task, making their services available to its
  constructor, `$middlewares`, and `$interceptors`:

  ```
  azera migrate:run                    # all declared groups (default)
  azera migrate:run --context=db2      # only `db2`
  azera migrate:run --context=aop,db2  # both
  ```

  The default activates all groups. Unknown names produce an error and a non-zero
  exit status; route-cache entries with undeclared groups are skipped.

- **`Azera\Aop\Advised` is now an interface, replacing the `#[Advised]` class
  attribute.** See Changed.

- **`Model::insert()` and `Model::update()` provide explicit write intent.**
  For an untracked model, `save()` selects UPDATE when all ID fields are set; it
  does not check whether the row exists. Use `insert()` for a new model with an
  assigned key, and `update()` to update a row by its key.

  ```php
  $user        = new User();
  $user->id    = 7;                    // assigned by the caller
  $user->email = 'new@example.com';
  $user->insert();                     // INSERT INTO users ("id","email") VALUES (?,?)

  $loaded        = User::find(7);
  $loaded->email = 'changed@example.com';
  $loaded->update();                   // UPDATE users SET email = ? WHERE id = ?
  ```

  `insert()` throws if the entity is already tracked. `update()` requires a
  declared, set key and returns `false` when no changes are pending.
  `Document` provides the same methods. Both use the existing `persist()` /
  `adopt()` pipeline.

### Changed

- **AOP uses an interface to mark advised classes.** `Advised` replaces the
  `#[\Attribute]` class marker. The advice attributes (`#[Transactional]`,
  `#[Cache]`, `#[Log]`, `#[Retry]`) are unchanged.

  ```php
  #[Advised]                              // before
  class BillingService { ... }

  class BillingService implements Advised // after
  { ... }
  ```

  PHP class attributes are not inherited, so the former check walked the parent
  chain. The `Advised` interface is inherited and detected with
  `is_a($class, Advised::class, true)`. Classes that still use `#[Advised]` compile
  but are not proxied; see `UPGRADING.md`.
- **`AppContext::build()` checks the advice interface directly.**
  `isAdvisedClass()` and `hasAdvisedMethods()` use `instanceof` / `is_a()`.
  `hasAdvisedMethods()` memoises its result to avoid repeating the method scan.
- **`Dispatcher` skips middleware setup for routes without middleware.** Routes
  without global or group middleware bypass pipeline setup unless controller or
  action middleware is found after controller construction. Those routes use the
  full pipeline. Interleaved php-fpm measurements over four rounds showed dispatch
  p50 decreasing from 35.0 µs to 32.8 µs (floor: 21.4 µs to 19.3 µs).
- **The router skips route-table checks when OPcache serves a frozen table.**
  `Router::readIfFresh()` skips `stat` checks when the table is compiled and
  `opcache.validate_timestamps` is disabled. Other configurations retain full
  validation; `opcache_invalidate()` restores checks on the next request. On the
  Azera benchmark app, router boot measured 6.8 µs → 1.7 µs. The `GET /echo` probe
  did not resolve an endpoint-level change.
- **`Router` shares built-in validators across instances.** The five validators are
  created once per process, while custom types registered with `type()` remain
  instance-specific. For per-request routers, this saves an estimated 823 ns.
- **`AppContext` shares factories that do not use context state.** Twenty of 27
  built-in service factories are created once per process; seven context-bound
  factories remain per-instance. Container construction measured 2.31 µs → 1.13 µs
  on the benchmark VM under php-fpm. This is a constructor measurement, not an
  endpoint-latency measurement.
- **`Router::restoreState()` skips key checks for tables written by `exportState()`.**
  Other table shapes retain validation. The skipped checks account for 187 ns of a
  1.2 µs restore.
- **`exists()` compiles to `SELECT 1 … LIMIT 1` instead of an `EXISTS()` wrapper.**
  `Query::compileExists()` builds only the clauses that decide whether a row matches
  — joins, `WHERE`, `GROUP BY` — and drops `ORDER BY`, `LIMIT`/`OFFSET`, and locking
  clauses, which cannot change the answer. Ordering a query that only asks "is there
  one?" was pure cost. The result is read by fetching the single row, so no driver's
  `EXISTS()` return-type differences are involved. Compilation measured 2.18 µs →
  1.31 µs.
- **The statement pool is reachable from the ORM read path.** `selectRow()` and
  `selectAll()` now return their exhausted statement to the pool through a shared
  helper, with release strictly after the cursor is drained and closed. Previously
  only `ResultSet::__destruct()` could release a statement, so the pool stayed empty
  on every endpoint that read through the ORM, and `useStatementCache()` measured
  zero end-to-end. `Database::query()` also releases statements that produce no
  result columns immediately. See **the experimental note** below.
- **`Database::useStatementCache()` is documented as experimental**, with the
  statement-level and endpoint-level measurements beside it. It stays off by default:
  the isolated per-statement win is real and driver-dependent (SQLite +18%, MySQL with
  real prepares +54%, PostgreSQL +69%), but on the benchmark endpoints the effect is
  ±19 µs, which flips sign between runs. Measure against the target workload before
  enabling it. `tests/Db/StatementPoolReachTest.php` pins the drain → close → release
  contract, including that a failed drain is never pooled.
- **`Database::query()` returns `true` for statements with no result columns** rather
  than the spent `PDOStatement`, so a caller cannot keep a cursor that was already
  released. `rowCount()` is unaffected: the executing statement is recorded before the
  release.

### Fixed

- **Proxy generation includes inherited advised methods.** `ProxyFactory` collects
  inherited methods carrying `#[Transactional]`, `#[Cache]`, `#[Log]`, or `#[Retry]`,
  so subclasses are proxied even when they declare no advice of their own. An
  override without an advice attribute remains unadvised because `getMethods()`
  reports each method under its most-derived declaration.

## [0.8.0-rc.1] - 2026-12-07

Install with `composer require`. This **minor** release adds deploy-time template
warmup, stores the pending response on the request context, and bases cookie emission
on write intent.

Version 0.8.0-rc.1 is a **release candidate** for evaluation before 0.8.0. Template
warmup uses `sailantis/clarity-engine` 0.8. With Clarity 0.7, the `views` task reports
that warmup is unsupported; the framework remains installable with the released 0.7
version.

**`Cookie::isDirty()` and `Cookie::markClean()` have been removed.** Cookie emission
now follows write intent: `Cookie::create()` and `new Cookie($name, $value)` queue a
cookie for emission. `Cookie::fromRequest()` creates an unqueued request cookie, which
is queued if modified. See [docs/UPGRADING.md](docs/UPGRADING.md) for the migration.

### Added

- **`AppContext::setLazy()`** registers a factory without `set()`'s instance
  inspection.
- **`AppContext::registerInterceptors()`** registers several interceptors in one
  invalidation pass instead of scanning resolved services once per interceptor.
- **`views` task.** `views:compile` compiles templates before requests using the
  view engine configured in `AppContext`, so a deploy pays that cost once instead of
  every cold request. `views:list` reports what the loader enumerates without
  compiling anything. Both accept `--json` for CI; `views:compile` also accepts
  `--path=<dir>` to override the cache directory. A compile attempts and reports every
  template, then exits with status 1 if any fail.
- **Task exit codes.** `Task::setExitCode()` / `getExitCode()` let a task report
  failure without calling `exit()`. `Console::getExitCode()` collects the result after
  dispatch, and `bin/azera` returns it as the process status.

### Changed

- **`Kernel` is the documented entry point.** The README and `azera-app` skeleton now
  use it for routing, 404/405 responses, and exception handling. Manual `match()` /
  `dispatch()` remains public and is used by tests. Handler examples now use classes,
  since anonymous classes do not capture `$ctx`.
- **Responses are stored on the request context.** `AppContext::response()` lazily
  creates a per-request response that `Dispatcher` and `Kernel` populate or replace
  with the action's returned response. A `null` result defaults to `204 No Content`;
  returning a `Response` short-circuits the pipeline. Pending headers and status are
  preserved, and queued cookies accompany the sent response. `Controller::response()`
  exposes the pending response.
- **Cookie emission follows write intent.** `Cookie::create()` creates a writable
  cookie; `Cookie::fromRequest()` creates a read-only one. Request cookies, including
  decrypted cookies, are not re-sent unless modified by a setter or `delete()`.
  `Cookies::applyTo()` is deprecated. `AppContext::finalizeResponse()` selects the
  pipeline response, pending response, or a new `204`; queued cookies are attached to
  the selected response, merging by name when needed. Dispatcher and Kernel call `AppContext::finalizeResponse()` automatically.
- **Cookie jar operations.** `Cookies::add()` queues a cookie, `merge()` combines jars
  by name, and `pending()` lists cookies queued for response emission.
- **Response cookie and body APIs.** `Response::cookies()` returns its jar,
  `setCookies()` replaces it, and `setBody()` / `fillWith()` set the body directly.

### Removed

- **`Cookie::isDirty()` and `Cookie::markClean()` are removed.** Use
  `Cookie::isPending()` to inspect emission state. `Cookie::create()` and the
  value-carrying constructor queue a cookie; `Cookie::fromRequest()` starts unqueued.

## [0.7.0] - 2026-12-02

Install with `composer require`. This **minor** release requires
`sailantis/clarity-engine` **0.7.0**, rebuilds AOP around a single invocation model,
and adds upserts on alternate unique keys.

Two upgrade steps are worth planning for. **Interceptors have a new signature** —
`intercept(Invocation $invocation, callable $next): mixed` — so any custom
interceptor you wrote must be migrated; [docs/UPGRADING.md](docs/UPGRADING.md) has a
before/after table for every value that used to come from `ReflectionMethod`. And
**generated proxies must be regenerated**: the advice map and parameter names are now
baked into each proxy, so delete the AOP cache directory (or change the advice) and
let the next request rebuild it.

### Changed

- **Generated proxies embed advice arguments and parameter names.** `AopRuntime::plan()`
  constructs advice without reflection. Attribute changes alter the digest;
  `GENERATOR_VERSION` is `8`.
- **AOP stores one proxy file per class.** Its header records the generator version, target
  and proxy classes, advice map, and source `mtime:size`. Matching metadata skips
  regeneration; a warm lookup took ~3 µs versus ~140 µs for scanning and generation in the
  measured setup. Files are backdated for OPcache, and unchanged bodies retain their mtime.
  The emitted-body digest is now in the class name; the file path is keyed by namespace
  and class, so updates replace it in place.
- **`cache:status` reads headers to report proxies, their sizes, and files left by earlier
  releases.**
- **Event dispatch caches listeners by event class in priority order.** `listen()` refreshes
  the bounded cache; class-string listeners remain lazy.
- **AOP uses a shared `Invocation` model.** Interceptors now implement
  `intercept(Invocation $invocation, callable $next): mixed`. Pipelines compose once and
  proxies reuse per-method plans. `Pipeline::call()` and `handle()` accept invocation
  data; advice overrides constructor defaults. This changes signatures and removes
  `ProxyFactory::setCurrent()` and `current()`. `Pipeline::through()` remains as a
  deprecated immutable alias. See [docs/UPGRADING.md](docs/UPGRADING.md).
- `DatabaseManager::peek(string $role): ?Database` returns an instantiated connection
  without invoking its factory.
- **Cache keys use typed `xxh128` digests** of identity, method, and arguments, invalidating
  existing entries. Explicit placeholders encode values by type.
- **Removing an untracked entity with a complete key deletes it from storage.** Use
  `clear()` or `detach()` to remove it only from identity tracking.
- **`Orm\Concerns\EntityFacade` shares entity finders and writers** across `Model` and
  `Document`, using the document's configured store. SQL query-builder methods remain on
  `Model`.

### Added

- **`Orm\ConflictTarget` supports upserts on alternate unique keys.**
  `Model::upsert()` and `EntityManager::upsert()` accept target columns and an optional
  partial-index predicate, which must match the PostgreSQL index. This supports generated
  primary keys and natural keys. `$updateColumns` limits conflict updates; `[]` means
  insert-only. Missing target values are rejected, and MySQL does not support explicit
  targets.
- **Query-builder conflict targets: `conflictWhere()` and `conflictOnConstraint()`.**
  `conflictWhere()` adds a partial-index predicate to `ON CONFLICT` and may be called
  before or after `conflict()`. Predicates are emitted verbatim, so placeholders and
  statement terminators are rejected; PostgreSQL and SQLite use them to infer partial
  indexes. `conflictOnConstraint()` targets a named constraint, including exclusion
  constraints, and cannot be combined with `conflictWhere()`. `conflict()` accepts column
  lists or a `ConflictTarget` (arrays or comma-separated strings). PostgreSQL `ignore()`
  honors explicit targets; SQLite now emits them for partial-index targets.
- **Prerelease GitHub releases.** SemVer prerelease tags create or update prereleases and
  are excluded from "Latest".
- **Interceptor registration enables AOP;** without interceptors, `build()` returns raw
  instances.
- **Container definitions remain separate from resolved instances.** Invalidation keeps
  factory recipes; `get()` and `tryGet()` do not replace definitions.

### Fixed

- **`where()` preserves a right-hand side of `'0'`.** Only `''` now means there is no
  right-hand side, preventing invalid SQL such as `WHERE ("x" =)`.
- **Facade saves write only the requested entity and its `belongsTo` owners.**
  `EntityManager::flush()` retains unit-of-work behavior; `flushEntity()` prevents
  unrelated pending writes from masking save errors.
- **Failed transactions no longer leave scheduled nodes for later flushes.**
- **`composer install` works outside the monorepo.** The lock file uses the released
  Clarity Engine archive by default; local development can link `dev-main`.
- **The default AOP cache path is `<temp>/azera_aop`.** Header mismatches regenerate
  proxies; `setAopCacheDir()` supports custom paths.
- **Advice changes generate new proxies, while existing services retain their plan.**
  Replace workers after advice changes; late interceptor registration rebuilds proxies.
- **Keyless entities are supported.** `Metadata::pkFields` contains declared keys only
  (version `v11`); key-dependent operations validate keys, and keyless upserts insert.
- **Explicit cache-key placeholders are typed and key-safe.** Serialization failures are
  reported, and validation checks the template rather than argument contents.
- **AOP proxies support cloning, serialization, and by-reference variadics.** Per-call
  terminals avoid instance binding; registries are factory-scoped and plans refresh on
  registration.
- **Transaction interception checks for leaks before commit and rolls back on failure.**
  It recognizes transactions on other roles and uses the manager's default connection.
- **Store-aware queries reject entities from another store.** `Model::findAll()` uses the
  EntityManager; ID mismatch errors include the class and expected/actual counts.
- **Entity identity and deletion validate required keys.** Complete-key untracked entities
  are adopted before removal.
- **ORM examples use `Sql::raw()` and seed IDs used by finder examples.**

## [0.6.0] - 2026-11-24

This **minor** release adds compiled route matching, request handling, localization,
session and response features, alongside routing and locale fixes.

It requires `sailantis/clarity-engine` **0.6.0**, whose `escape`/`esc`/`e` output
markers now escape once instead of twice. Templates that compensated for the old
double escaping must drop the workaround; compiled caches recompile on upgrade.

### Added

- **Compiled router index.** `Router::match()` combines compatible routes into
  per-method PCRE groups of up to 128 alternatives; other routes retain
  specificity-ordered matching. In a 60-route bucket, matching the last route
  measured **277 µs → 8.1 µs**. `benchmarks/router-match.php` reports candidate and
  compilation costs (`-d xdebug.mode=off`).
- **`Router::allowedMethods()`** returns matching methods or `null` when the URI has
  no route, distinguishing 405 from 404 without changing `match()`'s return type.
- **Request kernel and handlers.** Optional `Azera\Core\Kernel` coordinates routing,
  dispatch, 404/405 responses, and exception handling without writing output.
  `NotFoundHandlerInterface` and `ErrorHandlerInterface` provide customizable
  policies, with plain handlers registered by default on `AppContext`.
- **Localization.** `AppContext::translator()` provides shared translation with
  locale precedence, domain scopes, fallback lookup, placeholders, and engine
  binding. `LoaderInterface`, `TranslationLoaderBridge`, and `LocaleNegotiator`
  integrate Clarity loaders and `Accept-Language`; request scopes reset between
  worker requests. `Validator::setTranslations()`, `Controller::translator()` and
  `Controller::t()` provide framework integration. See the new
  [Localization guide](docs/12-LOCALIZATION.md).
- **Locale-aware formatting.** `AppContext::intl()` delegates to Clarity's
  `IntlFormatter` for number, currency, date, time, text and ICU message
  formatting. The framework and template filters share the locale stack;
  formatting is also available outside templates. Clarity bridge modules register
  the filters and locale block. See the [Localization guide](docs/12-LOCALIZATION.md)
  and updated validation, controller and Clarity documentation.
- **`Cookie::sameSite()`**, plus a `$sameSite` argument on `Cookie::create()` and
  `Cookies::set()` adds the `SameSite` cookie attribute with canonical casing and
  validates that `SameSite=None` is paired with `Secure`.
- **Session lifecycle methods:** `Session::regenerateId()`, `Session::destroy()`,
  `Session::isActive()` and `Session::id()`.
- **`Azera\Http\Flash`** and **`AppContext::flash()`** / **`Controller::flash()`** —
  provide queued and immediate messages, consumption and escaped rendering. Storage
  uses the session when available and request-scoped memory otherwise.
- **Response caching and file delivery.** `Response` adds conditional GET support
  (ETag and modification-time validators) and file responses with metadata,
  streaming, and optional `X-Sendfile` support.

### Changed

- **`Controller::flash()`** is public and returns `Azera\Http\Flash`. Existing
  controller methods with the same name must be renamed or adapted; use
  `$this->flash()->error($message)` to queue a message or
  `$this->flash()->now($type, $message)` for immediate display.
- **Route definition and matching rules:** UUID parameters require the canonical
  hexadecimal `8-4-4-4-12` form; static segments after a wildcard are required
  suffixes, and non-static segments cannot follow a wildcard; unknown parameter
  types raise an error when the route is added. A trailing wildcard continues to
  match zero or more segments.
- The compiled index is derived at runtime and excluded from route caches; needed
  buckets are rebuilt on the first match after cache restoration.
- **`getAllowedMethods()`** includes synthesized `OPTIONS` when auto-OPTIONS is
  enabled and returns registered methods beyond the standard list, ordered after
  standard methods.
- `sailantis/clarity-engine` is now required at `^0.6` or `dev-main` for
  `IntlFormatter` and the escaping markers. Run `composer update
  sailantis/clarity-engine` to update a conflicting lock file.

### Fixed

- `setRevalidateFreq()` without `cached()` now retains the route table.
- Auto-OPTIONS no longer recurses through `getAllowedMethods()`, which walks the
  compiled index once to find matching methods.
- Route matching and method lookup share URI decoding for percent-encoded static
  segments; encoded slashes retain their segment boundaries.
- `$ctx->intl()` follows the translator's configured locale, including when set
  after the formatter is resolved.

### Performance

| Case | Before | After |
| --- | ---: | ---: |
| typed match, 20-route bucket | 94.7 µs | 5.5 µs |
| typed match, 60-route bucket | 277 µs | 8.1 µs |
| typed match, 200-route bucket | 740 µs | 12.7 µs |
| static match | 1.6 µs | 1.8 µs |
| 404 | 17.6 µs | 2.3 µs |
| 405 / `getAllowedMethods()` | 197 µs | 8.5 µs |
| first match, 300-bucket table | 32 µs | 46 µs |

Indexes compile on demand, so the first match compiles only the buckets it uses.

## [0.5.1] - 2026-11-18

A **patch** release. Header validation — commented out since 0.5.0's predecessor — is
restored behind `Response::strict()`, off by default, and the header API now has tests.

### Added

- `Response::strict()` enables header validation, which is **off by default**. This is a
  development assertion, not a security control: PHP's `header()` rejects CR/LF, and
  PSR-7 adapters reject malformed headers during construction. The check adds an
  error that identifies the offending field when application code builds an invalid
  header, such as `'Location: ' . $url` or a name containing spaces.

  Set it once at startup using the application's debug switch. It is process-wide,
  so resident workers share the setting across requests. When disabled, it adds one
  static read per header. Validation covers both name/value setters and complete
  `Name: value` lines, including `new Response(headers: ['ETag: ' . $etag])`.
  Invalid names (not RFC 9110 tokens) and values containing CR, LF, or NUL raise
  `InvalidArgumentException` when strict mode is enabled.

### Fixed

- **Header validation was silently disabled.** The guard had been commented out
  while the documentation still promised that malformed names and values raise
  `InvalidArgumentException`. It is now gated by `Response::strict()` rather than
  removed, and covered by `tests/Http/ResponseHeaderTest.php` — the header API had
  no tests at all, which is why the guard could be dropped without a failure.
- **Documentation no longer claims validation that is off by default.** The
  `addHeader()` `@throws` tag and the API doc described a guard that never ran.

## [0.5.0] - 2026-11-18

A **minor, breaking** release. Response headers are now stored by field name, so repeated
fields such as `Set-Cookie` survive; cookies are emitted through the response instead of
`setcookie()`; and the middleware pipeline builds in two stages so global and route-group
middleware run before the controller does.

### Fixed

- **Global and route-group middleware now run before controller construction and
  action resolution.** If they allow the request, `Dispatcher` constructs the
  controller, runs controller and action middleware, then reflects the action and
  resolves its arguments. Rejected requests no longer reveal whether an action exists
  through a 404-versus-redirect difference; unknown actions are reported only after
  middleware allows the request.
- **Unknown controller classes now raise `ControllerNotFoundException`.** The previous
  `AppContext::get()` path raised `RuntimeException("Service not found: ...")`,
  despite `dispatch()` declaring the former in `@throws`.
- **Incoming cookies are read from `Request`, not `$_COOKIE`.** `Cookies`, `Cookie`,
  and `CsrfMiddleware` can now read cookies when workers disable CGI globals with
  `Worker::withoutCgiGlobals()`. Previously, they returned the caller's default if
  `$_COOKIE` was unavailable.
- **Worker responses now include `Set-Cookie` headers.** `setcookie()` does not add
  response headers under worker SAPIs, so cookies were silently dropped. `Dispatcher`
  now adds jar cookies to responses, and repeated header values such as multiple
  `Set-Cookie` headers are preserved.
- **Auto-`OPTIONS` responses now include the `Allow` value.** A call to
  `addHeader('Allow', $methods)` silently dropped the methods, leaving a bare header
  that clients reject.

### Added

- `Request::cookies()` and `Request::cookie()`.
- `Cookie::create()` (replacing `make()`), `toHeader()`, `isDirty()`, and `setRaw()`.
- `Cookies::applyTo()` and `Cookies::clear()`.
- `Response::addHeader()`, `addHeaders()`, `addCookie()`, `setHeader()`,
  `setHeaders()`, `getHeaderValues()`, and `getHeaderLines()`.

### Changed

- **BREAKING:** `Dispatcher::buildPipeline()` now takes a controller class
  (`string $controllerClass`) instead of an instance and no longer receives resolved
  action parameters. It builds the global and route-group stages only.
  `buildActionPipeline(Controller $controller, string $action, array $vars,
AppContext $context)` builds the controller and action stages and resolves action
  arguments. Subclasses overriding `buildPipeline()` must be updated.
- Controller and action middleware declarations are read from the controller
  _instance_. A subclass that redeclares `$middlewares` replaces the parent's list;
  it does not extend it. This behavior is unchanged.
- **BREAKING:** `Cookie::make()` is now `Cookie::create()`, following the
  `Model::create()` factory convention. `make()` has been removed without an alias.
- **BREAKING:** `Response::getHeaders()` now returns a map from field names to value
  lists (for example, `['Content-Type' => ['application/json']]`), matching PSR-7's
  shape and preserving repeated values such as `Set-Cookie`. Use `getHeader($name)`
  for one value, `getHeaderValues($name)` for all values, and `getHeaderLines()` for
  formatted lines such as `'Content-Type: application/json'`.
- **BREAKING:** `Response::setHeader()` and `addHeader()` now take a field name and
  value; `addHeader()` still accepts a complete `Name: value` line as its first
  argument. `setHeader()` replaces a field's values; `addHeader()` appends one.
  `setHeaders()` and `addHeaders()` accept lists, with `setHeaders()` replacing the
  field's full list. The constructor and `json()`, `html()`, `text()`, and `redirect()`
  factories now take a name-keyed header map (lists of lines are still accepted).
- `Response::send()` now preserves repeated field values by passing `replace: false`
  for the second and later values. Previously only the last `Set-Cookie` was written.
- `Response::send()` no longer emits headers after `headers_sent()`.
- **BREAKING:** `Cookie::send()` and `Cookies::sendAll()` have been removed.
  `setcookie()` has no effect under workers and would duplicate headers under
  `php-fpm`; responses are now the only cookie emission path. `Cookie::delete()` now
  returns `static` and queues a past-expiry header.
- Only **written or modified** cookies are emitted. Re-emitting a read cookie with
  default attributes could change its expiry, path, or security settings.
- Changing an attribute such as `expires()` or `secure()` on a request cookie emits
  its existing value with the updated attributes. `Cookie::toHeader()` gets that value
  through `value()`, which decrypts the raw incoming value unless `set()` replaced it.
- `Cookies` now needs a `Request` to read incoming cookies; `AppContext` supplies it.
  `new Cookies()` creates a jar with no incoming cookies.

## [0.4.2] - 2026-11-09

Installed by `composer require` from this tag. A **minor** release with no breaking changes. Updated product images and documentation.

## [0.4.1] - 2026-11-09

Installed by `composer require` from this tag. A **minor** release with no breaking changes. Condensed v0.4.0 comments and changelog entries.

## [0.4.0] - 2026-11-09

Installed by `composer require` from this tag. A **minor, breaking** release: route handlers
and middleware now require strings. It also fixes a PHP 8.5 fatal in v0.3.1.

### Added

- **Route cache.** Declaring routes inside `cached($files, $closure)` compiles the route
  table to PHP. It enables caching automatically; the first router read loads a fresh
  table or rebuilds and writes a stale or missing one. The 120-route homepage build drops
  from 191 µs to 5.7 µs; nginx + php-fpm `/echo` throughput at c=96 rises from 23,814 to
  49,174 rps.

  Declared source files are checked for edits, additions, and removals, including edits
  within the same second. `setRevalidateFreq()` bounds staleness in long-lived workers.
  `azera routes:cache|clear|status|list` supports deploys, CI, and inspection.

- `Router::setCachePath()`, `disableCache()`, `cachedSources()`, `cachePath()`,
  `cacheStatus()`, `compileCache()`, `clearCache()`, `setRevalidateFreq()`,
  `getRevalidateFreq()`, `warnOnWriteFailure()`.

  By default, the table path hashes declared sources and effective UID under
  `sys_get_temp_dir()/azera_routes/`. The directory is `0700`, files are `0600`, and
  group/world-writable directories are refused because tables are loaded with `require`.

### Changed

- **Route handlers and middleware must be strings.** Other values throw
  `InvalidArgumentException` even without caching; dispatch treats them as names, and
  the route table must remain serializable.
- `cached()` accepts `string|array $files` and defers route registration.
- Routes outside cached blocks are rejected, both before the first block and after the
  table is read, so no route is silently omitted from a rebuild.

### Removed

- `Router::enableCache()` and `enableCacheLazy()`. Declaring a unit enables caching;
  `disableCache()` opts out, while `setCachePath(null)` selects the default path. Lazy
  read-only mode was removed because writes are non-fatal and failures can be reported
  with `warnOnWriteFailure()`.
- `Router::recordSources()`, `recordedSources()`, `markCompiled()`, `restoreIfCached()`,
  `forget()`. `cached()` declares source files explicitly instead of recording them.
- `RoutesTask::verifyAction()`. Stale tables rebuild on read; use
  `routes:status --strict` in CI instead.

### Fixed

- **PHP 8.5 compatibility.** Removed `#[\Attribute]` from abstract `Azera\Aop\Advice`
  (concrete subclasses retain it) and removed 25 deprecated
  `ReflectionProperty::setAccessible()` calls, including in console help. The suite has
  no PHP 8.5 deprecations; CI now tests PHP 8.2–8.5. v0.3.1 fatals on PHP 8.5.

## [0.3.1] - 2026-11-08

Installed by `composer require` from this tag. A patch release: no API removed and no
behaviour changed, only the dynamic-route fatal error below.

**If you are on v0.3.0, upgrade.** That tag ships the bug — any route that has both a path
variable and an action taking an injected service fails on every request with
`Serialization of 'Closure' is not allowed`.

### Fixed

- **Dynamic routes no longer fail when an action receives a closure-backed service.**
  The route cache serialized invocation `$params`, including injected services; a
  closure in a service caused `Serialization of 'Closure' is not allowed` when the
  route also had path variables (for example, the docs route with `DocsService`).

  Invocation parameters are no longer cached. They are rebuilt for each dispatch to
  avoid stale request-scoped services; `ResolvedRoute::$params` remains empty, and
  route variables are available through `->vars`.

  Regression tests in `tests/Mvc/DispatcherCacheTest.php` cover the failure and were
  mutation-checked against the original implementation.

## [0.3.0] - 2026-11-07

Installed by `composer require` from this tag. Carries three BREAKING changes and ten security
fixes — read _Security_ and _Changed_ below before upgrading.

This is the first release since 0.1.0. There was no 0.2.0: the number is skipped, not lost. It
requires `sailantis/clarity-engine` `^0.4` (or `dev-main`), and before this the bare `dev-main`
constraint made the package uninstallable by a project on Composer's default stability.

### Security

- **SQL placeholder substitution** (`Db\Condition`): A `?` in a substituted value could be mistaken for a placeholder, escaping its string literal. Substitution now skips quoted literals in one pass.
- **Encrypted cookies** (`Http\Cookie`, `Http\Cookies`): Failed decryption now returns the default instead of the raw cookie value; reading an unregistered cookie no longer dereferences null.
- **CSRF method override** (`Security\CsrfMiddleware`): Enforcement now checks the transport method, not the method overridden by `_method` or `X-HTTP-Method-Override`.
- **View path traversal** (`Core\ViewEngine`): View names are canonicalised and confined to their root, including POSIX, Windows, and UNC paths.
- **`extract()` shadowing** (`Core\Engines\NativeEngine`): Rendering uses a closure with `EXTR_SKIP` to prevent view variables from overwriting the template path.
- **Identifier clauses** (`Db\Query`): `orderBy()`, `columns()` and `groupBy()` validate the whole term. Use `Sql` nodes for expressions.
- **PostgreSQL array literals** (`Db\Sql`): `pgArray()` escapes single quotes.
- **AOP proxy cache** (`Aop\ProxyFactory`): proxies are written to a `0700` directory that is checked for group and world writability. Writes use `tempnam()` with an atomic rename, and files load only after a successful write.
- **SQLite introspection** (`Sync\Schema\SqliteSchemaProvider`): PRAGMA statements quote table and index names.

### Changed

- **The clarity-engine constraint no longer blocks a stable install.** `require` said bare
  `dev-main`, and a dependency on `dev-main` forces every consumer's `minimum-stability` to
  `dev` — so a project on the default `stable` could not install this package at all
  (`… requires sailantis/clarity-engine dev-main … does not match your minimum-stability`).
  It is now `dev-main || ^0.4`, which keeps local development on `dev-main` while letting a
  stable project resolve the tagged release.
- **BREAKING:** `Cookie::encrypted()` requires an explicit key via `Cookie::key()`. The former default derived the key from `php_uname()`, which is predictable. Encrypting without a key throws.
- **BREAKING:** Model-mode `orderBy()`, `columns()` and `groupBy()` reject string expressions. Use `Sql::raw()` or a `Sql` node instead. `Query::raw()` is unaffected.
- **Cookie cipher API:** Removed without shims: `Cookie::CIPHER_*`, `getAvailableCipher()`, `hasSodium()` and `hasOpenSSL()`. Select an algorithm with `->cipher(SodiumCipher::ID)` or through `CipherRegistry`.

### Added

- **Cookie cipher providers** (`Azera\Security\Crypt`): pluggable AEAD providers (`CipherProviderInterface`, `CipherRegistry`, `SodiumCipher`, `OpenSslCipher`) and a self-describing payload format. The cookie name is bound as associated data, so copied ciphertexts are rejected.
- Regression tests for each security fix (`tests/Security/*RegressionTest.php`).

### Performance

- **`Request::header()` caches header-name mappings** (`Http\Request`), reducing lookup time from **0.234 µs to 0.083 µs** (−64%) and `/echo` PHP CPU by **0.43 µs/request** (10.75 → 10.32 µs). Only the mapping is cached—not the request-specific value—to prevent cross-request leakage.
- **Prepared statements are pooled per connection** (`Db\Database`), opt-in via `Database::useStatementCache()`. Statements are reused after they are no longer reachable, avoiding repeated SQL parsing and planning (about 4.6% of busy pdo_sqlite worker samples).

  Measured on PHP 8.5.11 with `opcache.jit=tracing`, interleaved:

  |                                             | before   | after                 |
  | ------------------------------------------- | -------- | --------------------- |
  | one `SELECT … LIMIT 20` through `ResultSet` | 13.45 µs | **9.74 µs** (−27.6%)  |
  | the same in a full `/api/items` dispatch    | 28.94 µs | **23.82 µs** (−17.7%) |

  **One available statement per SQL.** A statement is removed from the pool while in use, so concurrent readers never share a cursor. It is returned only when its `ResultSet` is destroyed, not on `closeCursor()`. Regression tests cover both rules (`tests/Db/StatementCacheTest.php`).

  **Off by default.** The benefit is unproven for emulated prepares (the `pdo_mysql` default); enable only after measuring. `connect()` flushes the pool because statements belong to their connection.

- **Route resolution is cached** (`Core\Router`): Each distinct handler is parsed once (including separate array and `null` forms), reducing `match()` from **0.53 µs to 0.28 µs**.
- **The dispatcher reuses stable data** (`Core\Dispatcher`): Cache action reflection and reuse readonly `ResolvedRoute` objects. Dynamic-route cache entries include variables and are capped at 256.
- **Routes without middleware call the handler directly** (`Core\Dispatcher`), avoiding an unnecessary closure chain.
- Scope: These microbench gains are throughput-neutral in served requests: dispatch is ~3 µs of a ~200 µs request, and the ~0.3 µs saved is below measurement noise (±4%).

## [0.1.0]

The first public release of Azera. It ships the complete MVC stack, the ORM and
query builder, and the supporting services, all built for PHP 8.2+, together
with the packaging and tooling a published library is expected to carry.

### Added

- **Routing & dispatch** — `Router` with named routes, typed parameters,
  deferred specificity sorting and middleware; `Dispatcher` with a middleware
  pipeline; action-based controllers with dependency injection.
- **ViewEngine** — Clarity as the default template engine, plus adapters for
  Twig, Plates, Blade (`illuminate/view`) and Spiral Stempler, and plain PHP
  templates.
- **Database & ORM** — unified fluent `Query` builder for SELECT, INSERT,
  UPDATE, DELETE; Active Record models with state tracking and typed
  properties; `EntityManager` with metadata, casting and column-nullability
  policy; read/write splitting and connection pooling; schema introspection;
  bulk writes and composite keys.
- **Storage drivers** — PDO (MySQL, PostgreSQL, SQLite) and an optional MongoDB
  document store.
- **ORM performance** — two-level metadata cache (`clearL1()`/`clearL2()`),
  hydration fast paths, and strict-cast handling to cut per-request overhead.
- **HTTP utilities** — `Request`, `Response`, `Session`, `Cookies` and
  composable `Middleware`.
- **CLI** — `Console` with task auto-discovery, grouping, styled help and option
  parsing; the built-in `model-sync` task; and the `azera` binary.
- **Validation** — fluent field rules with type coercion and nested
  list/object validation.
- **Security** — CSRF tokens, password hashing, Sodium/OpenSSL encryption and a
  rate limiter.
- **Logging** — PSR-3 logging hooks for database and application events.
- **Events, cache, queues & AOP** — PSR-14 events, PSR-16 cache, a task queue,
  and attribute-driven aspect-oriented interceptors.
- **AppContext** — a service container that resolves lazily from the DI
  container.
- **`bin/azera`** is declared in `composer.json`, so Composer links it as
  `vendor/bin/azera` (with an `azera.bat` shim on Windows) for consuming
  projects. The documented CLI workflow works after `composer require`.
- Continuous integration (`.github/workflows/tests.yml`): the suite runs on
  PHP 8.2, 8.3 and 8.4, together with `composer validate --strict`.
- `CHANGELOG.md`, `CONTRIBUTING.md`, `SECURITY.md`, `.editorconfig` and
  `.gitattributes` (the latter trims development files from the package
  archive).
- Package metadata for Packagist: `keywords`, `homepage`, `support` and
  `authors`, plus `config.sort-packages`.
- Documentation under `docs/`, a generated API reference under `docs/api/`,
  runnable examples, and published PHP-FPM and RoadRunner benchmark summaries.

### Changed

- `sailantis/clarity-engine` is required at `^0.1` and resolved from Packagist
  instead of the local `dev-main` path repository. The path repository entry
  was removed: a `path` URL pointing at an absent directory makes
  `composer install` fail outright.
- PSR dependency constraints relaxed to caret ranges (`psr/log ^3.0`,
  `psr/event-dispatcher ^1.0`, `psr/simple-cache ^3.0`), so the package is no
  longer pinned to a single patch version.
- The install example in `docs/00-GETTING-STARTED.md` now uses `^0.1`.

### Fixed

- **AOP cache keys no longer depend on the filesystem layout.** The explicit
  `Pipeline` reflected an anonymous class to build the placeholder method it
  hands to interceptors, and an anonymous class name embeds its declaring file
  path. On Linux `getShortName()` has no backslash to split on, so the full
  absolute path leaked into `CacheInterceptor`'s key, pushed it past
  `ArrayCache`'s 64-character limit, and made every cached pipeline call throw
  `InvalidArgumentException: Cache key must be non-empty and at most 64
characters`. The pipeline now reflects a named class, and over-long keys are
  folded into a fixed-length digest instead of overflowing.

[Unreleased]: https://github.com/sailantis/azera-framework/compare/v0.8.0...HEAD
[0.8.0]: https://github.com/sailantis/azera-framework/releases/tag/v0.8.0
[0.8.0-rc.3]: https://github.com/sailantis/azera-framework/releases/tag/v0.8.0-rc.3
[0.8.0-rc.2]: https://github.com/sailantis/azera-framework/releases/tag/v0.8.0-rc.2
[0.8.0-rc.1]: https://github.com/sailantis/azera-framework/releases/tag/v0.8.0-rc.1
[0.7.0]: https://github.com/sailantis/azera-framework/releases/tag/v0.7.0
[0.6.0]: https://github.com/sailantis/azera-framework/releases/tag/v0.6.0
[0.5.1]: https://github.com/sailantis/azera-framework/releases/tag/v0.5.1
[0.5.0]: https://github.com/sailantis/azera-framework/releases/tag/v0.5.0
[0.4.2]: https://github.com/sailantis/azera-framework/releases/tag/v0.4.2
[0.4.1]: https://github.com/sailantis/azera-framework/releases/tag/v0.4.1
[0.4.0]: https://github.com/sailantis/azera-framework/releases/tag/v0.4.0
[0.3.1]: https://github.com/sailantis/azera-framework/releases/tag/v0.3.1
[0.3.0]: https://github.com/sailantis/azera-framework/releases/tag/v0.3.0
[0.1.0]: https://github.com/sailantis/azera-framework/releases/tag/v0.1.0
