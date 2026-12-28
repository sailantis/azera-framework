# Upgrading to 0.8

Version 0.8 updates cookie emission, changes the `Advised` AOP marker to an interface,
and adds route context groups. The cookie constructor remains public.

## `Advised` is now an interface

Replace the `#[Advised]` class attribute with `implements Advised`:

```php
// Before
#[\Azera\Aop\Advised]
class BillingService
{
    #[Transactional]
    public function charge(Account $a): void { ... }
}

// After
use Azera\Aop\Advised;

class BillingService implements Advised
{
    #[Transactional]
    public function charge(Account $a): void { ... }
}
```

The advice attributes (`#[Transactional]`, `#[Cache]`, `#[Log]`, and `#[Retry]`) are
unchanged. Classes that still use `#[Advised]` compile but are not proxied; their
advised methods therefore run without the associated interception.

Class attributes are not inherited, so the previous implementation checked parent
classes in `AppContext::build()` and `AppContext::hasAdvisedMethods()`. The interface
is inherited, allowing AOP detection to use `is_a()` and include subclasses.

## Cookie emission follows write intent

Emission depends on how a cookie is created and whether it has been modified:

| Create it with | Initially emitted? |
| --- | --- |
| `Cookie::create('theme', 'dark')` | Yes; the factory marks it for emission. |
| `new Cookie('theme', 'dark')` | Yes; the value marks write intent. |
| `new Cookie('theme')` | No; it is a name-only placeholder. |
| `Cookie::fromRequest('session', $raw)` | No; it represents a request cookie. |

A cookie that is not initially queued is queued when written with `set()`, an attribute
setter, or `delete()`. Reading a request cookie through the constructor or
`fromRequest()` does not re-emit it.

## Replace `isDirty()` and `markClean()`

The cookie's pending state follows how it was created and subsequent changes. Use
`isPending()` to check whether it is queued for emission.

| Removed | Replacement |
| --- | --- |
| `Cookie::isDirty()` | `Cookie::isPending()` |
| `Cookie::markClean()` | no equivalent; a cookie is written or it is not |

Choose `Cookie::create()`, `Cookie::fromRequest()`, or the constructor to establish the
cookie's intent; use `isPending()` to inspect its state.

## Choose `insert()` or `update()` for assigned keys

`save()` infers whether to insert or update from the model's identity. It cannot
distinguish a newly built model from one loaded from storage when both have the
same caller-assigned primary key. In that case, `save()` issues an `UPDATE`, which
may affect zero rows without an error. Choose the operation explicitly:

| Before | After |
| --- | --- |
| `$m = new Order(); $m->id = 7; $m->save();` (silently an UPDATE) | `$m->insert()` |
| `$em->persist($m); $em->flushEntity($m);` | `$m->insert()` |
| `$em->adopt($m); $em->persist($m); $em->flushEntity($m);` | `$m->update()` |

`insert()` and `update()` use the same `persist()` / `adopt()` pipeline as `save()`;
they make the intended operation explicit while preserving identity, diffing,
ordering, and transaction handling. For models loaded through the EntityManager,
`save()` continues to update tracked changes.

## `Cookies::applyTo()` is deprecated

The response owns its cookie jar. Use `$response->cookies()` or
`$response->addCookie()` instead of moving cookies between jars. `Dispatcher` and
`Kernel` attach queued cookies automatically, so most applications require no changes.

## `Request::get()` and `Request::setInput()` are removed

`Request::get()` was an alias of `query()`; use `query()` instead:

| Before | After |
| --- | --- |
| `$request->get('page')` | `$request->query('page')` |
| `$request->get()` | `$request->query()` |
| `$request->setInput('key', $value)` | `$request->setPost('key', $value)` (or `setQuery()`) |

`setInput()` wrote a third bag visible only to `input()`. Write through `setQuery()`
or `setPost()`, which `input()` merges (POST wins).

## `Response::setStatus()` gained an optional `$body` parameter

The parameter is optional for callers, but a subclass that overrides `setStatus()`
must accept it too or PHP refuses to load the class:

```php
// before
public function setStatus(int $code): static

// after
public function setStatus(int $code, ?string $body = null): static
```

`Response::status()` likewise gained an optional `string $body = ''` parameter.

---

# Upgrading to AOP 0.7

Version 0.7 replaces the earlier interception model with a single invocation object:

- `InterceptorInterface::intercept(object $target, ReflectionMethod $method, array $args, callable $next): mixed`
- `Pipeline::through([...])->call($callable, $args)` (a mutable fluent pipeline)
- `PipelineHandler`, an `@internal` stand-in used to provide a `ReflectionMethod` to proxy interceptors
- a per-call `ReflectionMethod` construction in each generated proxy override

The new design uses one interceptor contract, chain implementation, and generated-code path.

## Breaking changes

### `selectAll()` returns `array` and requires result columns

Previously, `Database::selectAll()` was declared `array|bool` and returned
`true` when a statement produced no result columns, as with a write statement.
For example, `count($db->selectAll('DELETE ...'))` passed that value to the
caller, where `count()` raised a `TypeError`.

`selectAll()` now returns `array` and throws `Azera\Db\Exception` if a statement
has no result columns. `selectRow()` applies the same check. Use `$db->query()`
for write statements.

Overrides and test doubles that declare `: array` remain compatible because
`array` narrows the previous `array|bool` return type. Update code that checks
for a `true` return value.

### Task discovery no longer walks every PSR-4 root

`Console::process()` used to scan every `composer.json` PSR-4 root for
`*Task.php`. That found the same files a registered namespace already finds, and
to learn whether a file declares a task it had to load it, running include-time
code for unrelated files.

Only registered namespaces (`App\Tasks` by default, plus `addNamespace()`) and
`addTaskPath()` directories are scanned now. The opted-in walk registers only
classes the autoloader already resolves, but it cannot stop that autoloader from
loading a `*Task.php` that is not a task — so opt in only if your tasks live
outside every declared namespace, and prefer `addNamespace()` instead:

```php
$console->setScanPsr4Roots(true);
```

### Abstract task classes are no longer registered

A `*Task.php` file whose class is abstract (a shared `BaseTask`) used to be
registered and then fatal on `new $class()`. Discovery now skips
non-instantiable classes.

### `InterceptorInterface` signature

```php
// before
public function intercept(object $target, ReflectionMethod $method, array $args, callable $next): mixed;

// after
public function intercept(Invocation $invocation, callable $next): mixed;
```

`$next` now receives the `Invocation` instead of `$args`. Values previously read from
`ReflectionMethod` are available on the invocation:

| Before | After |
| --- | --- |
| `$method->getName()` | `$invocation->method` (`null` on the explicit path) |
| `$method->getDeclaringClass()->getName()` | `$invocation->identity` (or `$invocation->target::class`) |
| `$method->getAttributes(X::class)` + `newInstance()` | `$invocation->advice(X::class)` |
| `$method->getParameters()` / `getParameters()[$i]->getName()` | `$invocation->parameterNames` (proxy-baked) |
| `$next($args)` | `$next($invocation)` |

`$target` is now `object|string|null`. Explicit calls using closures or string callables
have no target object; interceptors that require an object must handle or reject those cases.

### `$next` now takes the invocation, not the args

```php
// before
public function intercept(object $target, ReflectionMethod $m, array $args, callable $next): mixed
{
    return $next($args);
}

// after
public function intercept(Invocation $invocation, callable $next): mixed
{
    return $next($invocation);
}
```

### `Pipeline::through()` is deprecated; the chain is precomposed

`Pipeline` composes its chain once, in the constructor. Pass all interceptors there:

```php
// before
$pipeline = (new Pipeline([$retry]))->through([$log]);

// after (preferred)
$pipeline = new Pipeline([$retry, $log]);
```

`through()` remains as a deprecated, immutable alias. It returns a new pipeline with the
receiver's interceptors followed by the supplied ones; it does not mutate the receiver.
Capture the returned instance:

```php
$pipeline = (new Pipeline([$retry]))->through([$log]);   // works, but capture the result
```

`Pipeline::call()` gained optional `identity:` and `advice:` parameters.
`Pipeline::wrap()` gained `?string $identity = null`. `Pipeline::handle(Invocation)` is new.

### Advice wins over constructor defaults (and is now uniform)

Both paths now prefer advice on the invocation and otherwise use constructor defaults:

```php
new RetryInterceptor(defaultTimes: 5);   // no advice present: 5 attempts

#[Retry(times: 2, backoff: 0)]           // advice present: 2 attempts, not 5
public function flaky(): void { ... }
```

Previously, attributes were read through `ReflectionMethod`, so only proxies could use
them; `Pipeline::call()` had no `advice` parameter. Both paths now support
`$invocation->advice(X::class)`, and explicit calls can pass an `advice:` map. Attribute
precedence is unchanged.

### `ProxyFactory::setCurrent()` / `ProxyFactory::current()` removed

Generated proxies no longer use a process-wide "current factory." Each override embeds
the advice class names and interceptor namespace, then requests a plan from
`AopRuntime::plan(<namespace>, class, method, [Advice::class, ...])`. The runtime builds
and memoizes the pipeline and advice instances once per `(class, method)`, rather than
per call. `ProxyFactory::getInterceptor()` remains for diagnostics.

The namespace derives from the proxy cache directory (`ProxyFactory::namespace()`).
`setCacheDir()` rebuilds proxies when that directory changes. Namespaces also isolate
factories in the same process, such as separate `AppContext` instances. Previously, one
factory could overwrite another's interceptors.

`AppContext` still calls `registerInterceptor()` and configures the factory.
`ProxyFactory::register()` publishes interceptors to `AopRuntime`; `AppContext` also
publishes the fully resolved map after invoking lazy factories. `AppContext::registerInterceptor()`
clears memoized plans so existing proxies use newly registered interceptors.

### Generated proxies changed shape

Each generated call creates one `Invocation` and a by-reference variadic terminal closure
(`fn(&...$a) => parent::method(...$a)`). It no longer constructs a `ReflectionMethod` or
chain per call. Consequences:

- Reference parameters survive through the proxy and chain, including `&$arg` parameters
  and `&...$args` variadics. The 0.6 generator dropped by-reference variadics.
- `parameterNames` is baked into the invocation, so `#[Cache(key: 'order_{id}')]` works on the proxied path with no per-call reflection.
- `void` methods are still emitted as a statement, not a `return` (unchanged from 0.6).
- Proxies declare no properties. The terminal closure is created per call because caching
  it on the instance caused clone binding, serialization, and property-name collision
  problems. The per-call closure adds about 0.2 µs per advised call.

`GENERATOR_VERSION` was bumped, so stale proxy cache files are ignored automatically; no manual cache flush is needed.

### Explicit calls carry no advice by default

`Pipeline::call()` has no method attributes to read. Interceptors receive `null` advice
and use constructor defaults unless advice is passed explicitly:

```php
$pipeline->call(
    $callable,
    args: [$id],
    identity: 'orders.charge',
    advice: [Retry::class => new Retry(times: 3, backoff: 100)],
);
```

`Cache` key templates resolve placeholders from argument names. On the explicit path, names
come from the `$args` array keys; `Pipeline::call()` has no separate `parameterNames`
argument. Pass named arguments such as `['id' => $id]`. An unresolved placeholder raises
a `LogicException` instead of reusing one cache entry for different arguments.

## New in 0.7

- `Azera\Aop\Invocation` — the single interception context.
- `Azera\Aop\AopRuntime::plan()` — memoized `(namespace, class, method) → plan` registry used by generated proxies. `@internal`.
- `Azera\Aop\AopRuntime::setInterceptors()` / `setInterceptor()` / `clearPlans()` — per-namespace registry maintenance. `@internal`.
- `Azera\Aop\AopPlan` — the plan object (pipeline + advice map + parameter names), in its own `src/Aop/AopPlan.php` so PSR-4 can resolve it directly. `@internal`.
- `ProxyFactory::namespace()` — the interceptor namespace this factory publishes under, derived from its cache directory. `@internal`.
- `Pipeline::ATTR_CALLABLE` — the attribute key on `Invocation::$attributes` under which the wrapped callable is stored (`'azera.aop.callable'`). `@internal`; generated proxies and `Pipeline::call()` use it to hand the terminal callable to the chain.
- `Azera\Db\DatabaseManager::peek()` — read a role's already-instantiated connection without triggering its factory. Used by `TransactionalInterceptor` to detect connections left inside a transaction.
- `docs/16-AOP.md` — rewritten for the new model; includes measured performance figures.

### Proxy cache uses one file per class

Previously, the cache stored a content-addressed body (`Proxy_<digest>.php`) and a
per-class pointer (`Proxy_<key>.ptr`). Changed proxies used new paths, leaving old bodies
to be pruned.

Each class now has one file, `Proxy_<key>.php`, keyed by namespace and class. Its header
records the generator version, target and proxy class names, advice map, and source
`mtime:size`. A warm load reads the header without `require` or reflection and skips
generation when it matches. Updates replace the file in place.

The emitted-body digest now identifies the declared class instead of the filename. A new
class name is required when the file changes, so workers that loaded the old class can
continue using it.

Migration steps:

- No application changes are needed; `proxyPath()` still returns the cache file path.
- `ProxyFactory::pointerFileFor()` is removed. Use `proxyPath()` to inspect or warm a
  cache entry.
- `ProxyFactory::prune()` and `cache:prune` are removed because proxies no longer
  accumulate separate files.
- After upgrading, run `cache:clear --only=aop` once. The generator cannot read or replace
  0.6 files named after the emitted body. `cache:status` reports how many remain.

## Not changed

- `AppContext::registerInterceptor()` — signature and semantics are unchanged; late
  registration still evicts cached `#[Advised]` definitions.
- `#[Advised]`, method advice attributes, and `Advised` discovery are unchanged. Proxy
  files are still written atomically with `assertSafeCacheDir`; the digest is now in the
  class name, and the per-class `.ptr` file has been removed.
- Existing built-in interceptor constructor arguments are unchanged. New optional
  parameters were appended: `CacheInterceptor` adds `$defaultTtl`, `LogInterceptor` adds
  `$defaultLevel` and `$logArgs`, and `TransactionalInterceptor` adds `$defaultRole` and
  `$detectLeakedConnections`. These support explicit calls without advice. Subclasses
  that call `parent::__construct(...)` are unaffected; review subclasses that depend on
  the exact parameter list.

## If you have written custom interceptors

Porting checklist:

1. Change the signature to `intercept(Invocation $invocation, callable $next): mixed`.
2. Replace `ReflectionMethod` reads with `$invocation->method` / `$invocation->parameterNames` / `$invocation->advice()`.
3. Replace `$next($args)` with `$next($invocation)`.
4. For the class name, use `$invocation->target::class` or `$invocation->identity`.
5. Remove cached `ReflectionMethod` instances; the proxy now owns per-method state.
