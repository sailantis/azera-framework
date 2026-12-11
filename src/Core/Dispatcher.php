<?php

namespace Azera\Core;

use Azera\AppContext;
use Azera\Core\ResolvedRoute;
use Azera\Http\Response;
use InvalidArgumentException;
use Azera\Core\Exceptions\ActionNotFoundException;
use Azera\Core\Exceptions\InvalidControllerException;
use Azera\Core\Exceptions\ControllerNotFoundException;

/**
 * Dispatcher is responsible for handling the execution of controller actions based on the current routing information. It builds a middleware pipeline, and invokes the action, returning a Response object. It supports global and group-based middleware, as well as controller and action-specific middleware.
 *
 * The pipeline is assembled in two stages. Global and group middleware run from
 * {@see buildPipeline()}, which needs only the controller's class name, so the
 * controller is not constructed until that stage allows the request through.
 * Controller and action middleware run from {@see buildActionPipeline()}, after
 * construction but before the action is reflected.
 */
class Dispatcher
{
    protected AppContext $context;

    /**
     * Create a new Dispatcher and bind it to an {@see AppContext}.
     *
     * Defaults to the current singleton, which keeps existing call sites
     * unchanged; pass one explicitly to run against a non-singleton context
     * (tests, workers, multi-tenant hosts).
     */
    public function __construct(?AppContext $context = null)
    {
        $this->context       = $context ?? AppContext::instance();
        $this->baseNamespace = '\\App\\Controllers';
    }

    protected array $globalMiddleware = [];

    /**
     * Register a middleware that runs on every dispatched request.
     *
     * Global middleware is prepended to the pipeline before any group,
     * controller, or action middleware.
     *
     * @param MiddlewareInterface $mw Middleware instance to add.
     */
    public function addMiddleware(MiddlewareInterface $mw): void
    {
        $this->globalMiddleware[] = $mw;
        // A cached chain holds the list as it was, so adding one invalidates all of
        // them. Middleware is registered at boot, where this costs nothing.
        $this->outerPipelineCache = [];
    }

    protected array $middlewareGroups = [];

    /**
     * Built outer middleware chains, keyed by {@see outerPipelineKey()}.
     *
     * The chain is a pure function of the global middleware list, the route's
     * groups, the controller class and the action — all of which are fixed for a
     * route once the application has booted. It captures only middleware instances,
     * the core handler and `$this`, and the core handler re-resolves the controller
     * on every call, so building it again per request buys nothing.
     *
     * That per-request rebuild was the largest single cost in a routed request:
     * measured at **-13%** of `dispatch()` (4,940 → 4,290 ns) and **+1.6% served
     * throughput** at `php-attach`, W=32, c=96, t=12, JIT on.
     *
     * Dynamic routes are deliberately NOT cached — see {@see outerPipelineKey()}.
     *
     * @var array<string, callable>
     */
    protected array $outerPipelineCache = [];

    /**
     * The key an outer chain may be cached under, or `null` when it must not be.
     *
     * A static route has no route variables, so its chain depends only on the
     * controller class, the action and the group names — a small, bounded set.
     *
     * A dynamic route (`/items/{id}`) carries `$vars`, which the core handler
     * captures, so caching it would add one entry per distinct URL: an unbounded
     * map in a long-lived worker, which is the failure mode a cache must not have.
     * It keeps building per request, which is what it did before.
     */
    protected function outerPipelineKey(string $controllerClass, string $action, array $vars, ?array $groups): ?string
    {
        if ($vars !== []) {
            return null;
        }

        return $controllerClass . '::' . $action . '|' . implode(',', $groups ?? []);
    }

    /**
     * Declared context groups: name => activator.
     *
     * Mirrors the router's declaration map. The dispatcher owns ACTIVATION because
     * it runs after `match()` and before anything is resolved, which is the only
     * point where "what does this route need" is known and nothing has been built
     * yet. The router owns the DECLARATION on each route.
     *
     * @var array<string, callable>
     */
    protected array $contextGroups = [];

    /** Names already activated, so a route's list costs one isset per entry. */
    protected array $activeContexts = [];

    /**
     * Define a named context group.
     *
     * The activator receives the {@see AppContext} and runs at most once per
     * request, before the controller is resolved, and only when the matched route
     * requires it — a route requires one with `$router->context('name', ...)`.
     *
     * This is the ONLY place an activator is registered. The router records which
     * groups a route needs as data; it deliberately holds no activator map, because
     * a second registration point would be a second thing to forget, and the
     * requirement has to be serialisable for {@see \Azera\Core\Router::exportState()}.
     *
     * @param string   $name      Unique group name (e.g. "aop").
     * @param callable $activator Receives the context to wire.
     */
    public function defineContextGroup(string $name, callable $activator): void
    {
        $this->contextGroups[$name] = $activator;
    }

    /**
     * Run the activators for a route's context list.
     *
     * Unknown names are skipped rather than thrown: a route table is data and may
     * legitimately name a context the application stopped wiring. Failing here
     * would turn a stale table into a 500 on every request that matched it.
     *
     * @param list<string> $names Context group names required by the route.
     */
    public function activateContexts(array $names): void
    {
        foreach ($names as $name) {
            if (isset($this->activeContexts[$name]) || !isset($this->contextGroups[$name])) {
                continue;
            }

            // Marked active BEFORE the call: an activator that resolves a service
            // which itself dispatches must not re-enter its own activator.
            //
            // …and unmarked if the activator throws. A resident worker catches a
            // per-request failure and keeps serving, so leaving the flag set after a
            // throw would make that context permanently considered active in this
            // process — every later request would skip the wiring, and the app would
            // be wrong for the rest of the worker's life with nothing to show for it.
            // Re-throwing keeps the failure visible; the half-applied wiring it may
            // leave behind is the application's activator to make idempotent.
            $this->activeContexts[$name] = true;

            try {
                ($this->contextGroups[$name])($this->context);
            } catch (\Throwable $error) {
                unset($this->activeContexts[$name]);

                throw $error;
            }
        }
    }

    /**
     * Run every declared activator.
     *
     * For a CLI task, which never matches a route and therefore has no single
     * route to derive requirements from. {@see \Azera\Cli\Console} calls this before
     * constructing a task unless `--context=...` narrowed the set.
     *
     * NOT for a resident worker. A worker's `Dispatcher` outlives its requests, so
     * activating everything here would charge every subsequent request — including
     * routes that asked for nothing — for wiring it never uses, which is the exact
     * cost per-route contexts exist to remove. A worker needs no equivalent: the
     * lazy path activates each group on the first request that requires it and then
     * keeps it, which is the behaviour a long-lived process wants.
     *
     * Under php-fpm this is likewise never the right call.
     */
    public function activateAllContexts(): void
    {
        $this->activateContexts(array_keys($this->contextGroups));
    }

    /**
     * The context groups currently active in this process.
     *
     * @return list<string>
     */
    public function activeContexts(): array
    {
        return array_keys($this->activeContexts);
    }

    /**
     * The declared context groups: name => activator.
     *
     * @return array<string, callable>
     */
    public function declaredContextGroups(): array
    {
        return $this->contextGroups;
    }

    /**
     * Define a named middleware group that can be referenced from route definitions.
     *
     * Groups are applied after global middleware and before controller/action
     * middleware. If several middleware groups are active for a route, they are
     * applied in the order they are listed on the route.
     *
     * @param string $name       Unique group name (e.g. "auth", "admin").
     * @param array  $middleware Array of middleware definitions accepted by the pipeline normalizer.
     */
    public function defineMiddlewareGroup(string $name, array $middleware): void
    {
        $this->middlewareGroups[$name] = $middleware;
        // A chain built before this point holds the group's OLD middleware list, so
        // every cached chain that names this group is stale. Cached chains are keyed
        // by group NAME, so the cheap correct move is to forget all of them: defining
        // a group happens at boot, and a boot that redefines a group is exactly the
        // case where a stale chain would be a silent behaviour change.
        $this->outerPipelineCache = [];
    }

    protected string $baseNamespace;
    protected string $defaultController = "IndexController";
    protected string $defaultAction = "indexAction";

    /**
     * `ReflectionMethod` per "class::action", resolved once.
     *
     * {@see resolveActionArguments()} used to construct one per request. That
     * constructor costs 97 ns, more than the whole argument loop it feeds when
     * the action takes no parameters (which is the common case — a controller
     * action receives route parameters or nothing).
     *
     * @var array<string, \ReflectionMethod>
     */
    private array $actionReflection = [];

    /**
     * The `ResolvedRoute` for each distinct route identity, reused across
     * requests.
     *
     * The value is immutable by construction (`ResolvedRoute` is all readonly),
     * so one instance can be handed to `AppContext::setRoute()` for every
     * request that matches the same route. Constructing it cost 194 ns and
     * setting it another 100 ns of the 1.69 µs dispatch, and nothing ever
     * mutated it.
     *
     * Static routes are keyed on the three names alone and are therefore
     * bounded by the route table. Dynamic routes are keyed on their variables
     * as well, and those are attacker-controlled — `/items/{id}` for a million
     * ids would otherwise pin a million objects in a persistent worker. Above
     * {@see DYNAMIC_ROUTE_CACHE_MAX} the oldest entries are dropped, which is
     * a cache miss and not a correctness problem: the object is a pure
     * function of the key.
     *
     * @var array<string, ResolvedRoute>
     */
    private array $resolvedRoutes = [];

    /** Entries allowed in the dynamic-route half of {@see $resolvedRoutes}. */
    private const DYNAMIC_ROUTE_CACHE_MAX = 256;

    /**
     * Get the base namespace for controllers.
     *
     * @return string The base namespace for controllers.
     */
    public function getBaseNamespace(): string
    {
        return $this->baseNamespace;
    }

    /**
     * Set the base namespace for controllers. This namespace will be prefixed to all controller class names when dispatching.
     *
     * @param string $baseNamespace The base namespace for controllers (e.g. "App\\Controllers")
     * @return $this
     */
    public function setBaseNamespace(string $baseNamespace): static
    {
        $this->baseNamespace = rtrim($baseNamespace, '\\');
        return $this;
    }

    /**
     * Get the default controller name used when a route doesn't provide one.
     *
     * @return string Default controller class name (without namespace)
     */
    public function getDefaultController(): string
    {
        return $this->defaultController;
    }

    /**
     * Set the default controller name.
     *
     * @param string $defaultController Controller class name to use as default
     * @throws InvalidArgumentException If given name is empty
     */
    public function setDefaultController(string $defaultController): static
    {
        if (empty($defaultController)) {
            throw new InvalidArgumentException("Default controller cannot be empty");
        }
        $this->defaultController = $defaultController;
        return $this;
    }

    /**
     * Get the default action name used when a route doesn't provide one.
     *
     * @return string Default action method name
     */
    public function getDefaultAction(): string
    {
        return $this->defaultAction;
    }

    /**
     * Set the default action name.
     *
     * @param string $defaultAction Action method name to use as default
     * @throws InvalidArgumentException If given name is empty
     */
    public function setDefaultAction(string $defaultAction): static
    {
        if (empty($defaultAction)) {
            throw new InvalidArgumentException("Default action cannot be empty");
        }
        $this->defaultAction = $defaultAction;
        return $this;
    }

    /**
     * Dispatch a request to the appropriate controller and action based on the provided routing information. This method will determine the controller class and action method to invoke, build the middleware pipeline, and execute the controller action, returning the resulting Response.
     * @param array $routeInfo An associative array containing routing information, including 'namespace', 'controller', 'action', and any route parameters.
     * @throws ControllerNotFoundException
     * @throws InvalidControllerException
     * @throws ActionNotFoundException
     * @return Response
     */
    public function dispatch(array $routeInfo): Response
    {
        // Auto-OPTIONS: short-circuit before any controller resolution.
        // Mutates the pending response so anything queued before this point
        // (e.g. CORS headers from an outer middleware) is preserved.
        if (!empty($routeInfo['__auto_options'])) {
            $methods  = implode(', ', $routeInfo['__allowed_methods']);
            $response = $this->context->response();
            $response->setStatus(204)
                ->setBody('')
                ->setHeader('Allow', $methods)
                ->setHeader('Access-Control-Allow-Methods', $methods)
                ->setHeader('Access-Control-Allow-Headers', '*');

            return $this->context->finalizeResponse($response);
        }

        $groups   = $routeInfo['groups'] ?? [];
        $vars     = $routeInfo['vars'] ?? [];
        $override = $routeInfo['override'] ?? [];

        // Context activation, before anything else is resolved.
        //
        // This is the one point where the matched route is known and nothing has
        // been built yet, so it is where "boot only what this route needs" has to
        // happen. Placed above the namespace/controller resolution below because an
        // activator may register the very services that resolution depends on (an
        // interceptor factory resolving `cache()`), and after the auto-OPTIONS
        // return above because a synthetic OPTIONS match has no route and therefore
        // no requirements.
        //
        // A route with no `contexts` key skips this entirely -- the `?? []` costs
        // one hash lookup on the common path, and `activateContexts([])` is never
        // entered.
        if (($routeInfo['contexts'] ?? []) !== []) {
            $this->activateContexts($routeInfo['contexts']);
        }

        if (!empty($override['namespace'])) {
            $namespace = rtrim((string) $override['namespace'], '\\');
            if (empty($namespace)) {
                $namespace = $this->baseNamespace;
            } elseif (!empty($this->baseNamespace)) {
                if (!str_contains($namespace, '\\')) {
                    $namespace = $this->baseNamespace . '\\' . $namespace;
                }
            }
        } else {
            $namespace = $this->baseNamespace;
            if (!empty($vars['namespace'])) {
                if ($namespace !== '') {
                    $namespace .= '\\';
                }
                $namespace .= $this->camelize((string) $vars['namespace']);
            }
        }

        if (!empty($override['controller'])) {
            $controllerName = (string) $override['controller'];
        } elseif (!empty($vars['controller'])) {
            $controllerName = $this->camelize((string) $vars['controller']) . 'Controller';
        } else {
            $controllerName = $this->defaultController;
        }

        if (!empty($override['action'])) {
            $actionName = (string) $override['action'];
        } elseif (!empty($vars['action'])) {
            $actionName = $this->camelize((string) $vars['action'], false) . 'Action';
        } else {
            $actionName = $this->defaultAction;
        }

        $controllerClass = $namespace !== ''
            ? $namespace . '\\' . $controllerName
            : $controllerName;

        if (!class_exists($controllerClass)) {
            throw new ControllerNotFoundException("Controller {$controllerClass} not found");
        }

        // Cache route metadata, not resolved action arguments: they may contain
        // request-scoped services or closures and must be rebuilt for each dispatch.
        // Resolve them after setRoute() so dependencies can use the current route.
        $this->context->setRoute(
            $this->resolvedRoute(
                $namespace,
                $controllerClass,
                $actionName,
                $vars,
                $groups,
                $override
            )
        );

        // The outer pipeline runs before the controller exists: global and
        // group middleware only need the class NAME, which is already known
        // here. Constructing the controller, reflecting the action, and
        // resolving its arguments all happen inside the core handler below,
        // so middleware that rejects a request pays for none of it — and an
        // unknown action can no longer be distinguished from a rejected one.
        //
        // A route with no middleware at all — every benchmark endpoint and most
        // application routes — does not need a pipeline. Both inputs that decide
        // that are known here, before the controller is constructed, so the
        // check happens before any of the pipeline plumbing runs.
        if ($this->globalMiddleware === [] && $groups === []) {
            return $this->dispatchWithoutMiddleware($controllerClass, $actionName, $vars);
        }

        $key = $this->outerPipelineKey($controllerClass, $actionName, $vars, $groups);

        if ($key !== null && isset($this->outerPipelineCache[$key])) {
            $response = ($this->outerPipelineCache[$key])();
        } else {
            $pipeline = $this->buildPipeline(
                $controllerClass,
                $actionName,
                $vars,
                $groups,
                $this->context
            );

            if ($key !== null) {
                $this->outerPipelineCache[$key] = $pipeline;
            }

            $response = $pipeline();
        }

        return $this->context->finalizeResponse($response);    }

    /**
     * The whole dispatch for a route with no global, group, controller or action
     * middleware.
     *
     * This is one straight line from an already-resolved controller class name to
     * the response. It exists because dispatch is the largest framework cost in a
     * request that a route cache and a warmed boot have left alone: measured on the
     * benchmark VM under php-fpm, 33 us of a 148 us request, against 11 us for the
     * match itself.
     *
     * The saving is call count, not allocation. Each stage-1 and stage-2 helper is a
     * separate method call (`buildPipeline`, `buildActionPipeline`,
     * `getMiddlewares`, `getActionMiddlewares`, `normalizeMiddleware`), and in a
     * fresh worker none of that code is JIT-compiled, so a call is interpreted at
     * roughly a microsecond. Measured on the benchmark VM over four interleaved
     * rounds, this path cut the dispatch phase from 35.0 us to 32.8 us (p50) and its
     * floor from 21.4 us to 19.3 us -- about 2 us, every round, on all three
     * estimators. The closures removed were measured at 230 ns and are irrelevant
     * beside that, which is why this is a call-graph change and not a closure memo.
     *
     * Controller and action middleware only become visible once the controller
     * exists, so they are checked immediately after construction and the general
     * pipeline takes over when there are any — the request pays one construction
     * first, which it would have paid anyway.
     */
    private function dispatchWithoutMiddleware(string $controllerClass, string $action, array $vars): Response
    {
        $controller = $this->context->get($controllerClass);

        if (!$controller instanceof Controller) {
            throw new InvalidControllerException("{$controllerClass} is not a Controller");
        }

        if ($controller->getMiddlewares() !== [] || $controller->getActionMiddlewares($action) !== []) {
            $pipeline = $this->buildActionPipeline($controller, $action, $vars, $this->context);

            return $this->context->finalizeResponse($pipeline());
        }

        $response = $this->invokeController(
            $controller,
            $action,
            $this->resolveActionArguments($controller, $action, $vars, $this->context)
        );

        return $this->context->finalizeResponse($response);
    }

    protected function resolveActionArguments(
        object $controller,
        string $action,
        array $routeParams,
        AppContext $context
    ): array {

        $reflectionKey = $controller::class . '::' . $action;
        $ref           = $this->actionReflection[$reflectionKey] ??= $this->reflectAction($controller, $action);
        $args          = [];

        foreach ($ref->getParameters() as $index => $param) {

            $name    = $param->getName();
            $typeObj = $param->getType();

            // Extract type names (for union types)
            $types = [];

            if ($typeObj instanceof \ReflectionNamedType) {
                $types[] = $typeObj->getName();
            } elseif ($typeObj instanceof \ReflectionUnionType) {
                foreach ($typeObj->getTypes() as $t) {
                    if ($t instanceof \ReflectionNamedType) {
                        $types[] = $t->getName();
                    }
                }
            } elseif ($typeObj !== null) {
                throw new \RuntimeException(
                    "Unsupported parameter type for \${$name} for " . \get_class($controller) . "->{$action}()"
                );
            }

            // Route parameters (by name)
            if (isset($routeParams[$name])) {
                $value = $routeParams[$name];

                // Variadic wildcard support
                if ($param->isVariadic()) {
                    $array = (array) $value;
                    foreach ($array as $value) {
                        $args[] = $value;
                    }
                    continue;
                }

                // Type conversion for simple built-in types
                if (!empty($types)) {
                    $value = $this->castValueToType($value, $types);
                }

                $args[] = $value;
                continue;
            }

            // DI auto-resolve by type hint
            if (!empty($types)) {
                foreach ($types as $t) {

                    // If type is registered in AppContext, use it
                    if ($context->has($t)) {
                        $service = $context->getOrNull($t);
                        if ($service !== null) {
                            $args[] = $service;
                            continue 2; // next parameter
                        }

                        continue;
                    }

                    // If type is a class → Auto-Wiring
                    if (class_exists($t)) {
                        $args[] = $context->get($t);
                        continue 2;
                    }

                }
            }

            // Variadic parameter → empty array
            if ($param->isVariadic()) {
                continue;
            }

            // Default value from signature
            if ($param->isDefaultValueAvailable()) {
                $args[] = $param->getDefaultValue();
                continue;
            }

            // Nullable parameter → null
            if ($param->allowsNull()) {
                $args[] = null;
                continue;
            }

            // Not resolved → Exception
            throw new \RuntimeException("Cannot resolve parameter \${$name} for action {$action}()");
        }

        return $args;
    }

    /**
     * Reflect one controller action, translating a missing action into the
     * dispatcher's own exception.
     */
    private function reflectAction(object $controller, string $action): \ReflectionMethod
    {
        try {
            return new \ReflectionMethod($controller, $action);
        } catch (\ReflectionException $e) {
            throw new ActionNotFoundException("Action " . \get_class($controller) . "->{$action} not found", previous: $e);
        }
    }

    /**
     * The `ResolvedRoute` for a matched route, shared by every request that
     * matches it.
     *
     * A route's identity is everything the object carries except the request
     * it served: namespace, controller class, action, route variables and
     * groups. Route variables are the only part that can differ between two
     * requests that matched the same pattern (`/items/{id}` for two ids), so
     * they lead the key and the rest follows as a constant.
     *
     * The action's ARGUMENTS are deliberately not part of it. They are the list
     * handed to the invocation, so they contain whatever the container injected
     * — services, and services hold closures, which `serialize()` refuses. Using
     * them as part of the key was a fatal error on any route whose action took a
     * service; using them as part of the VALUE would be worse and quieter, since
     * a request-scoped service reset between requests would be replaced by the
     * previous request's instance on the next cache hit. The arguments are
     * rebuilt per request instead, and the resolved route carries only the
     * route's own identity.
     *
     * A static route has no route variables, and therefore no way for the
     * remaining fields to differ between two requests — the key is a pure
     * function of the three names — so it is keyed on those alone. That is the
     * hot path, and it must not pay for a serialise: doing so costs more than the
     * 194 ns object construction this replaces. A dynamic route pays
     * `serialize()`, which is still cheaper than rebuilding the object whenever
     * the same variables recur.
     */
    private function resolvedRoute(
        string $namespace,
        string $controllerClass,
        string $actionName,
        array $vars,
        array $groups,
        array $override
    ): ResolvedRoute {
        if ($vars === [] && $groups === []) {
            $key = $namespace . "\0" . $controllerClass . "\0" . $actionName;

            return $this->resolvedRoutes[$key] ??= new ResolvedRoute(
                $namespace,
                $controllerClass,
                $actionName,
                [],
                $vars,
                $groups,
                $override
            );
        }

        $key = "\0v\0" . serialize([$vars, $namespace, $controllerClass, $actionName, $groups, $override]);

        if (!isset($this->resolvedRoutes[$key]) && count($this->resolvedRoutes) >= self::DYNAMIC_ROUTE_CACHE_MAX) {
            // Drop half, so a steady stream of distinct ids amortises the
            // eviction instead of paying for it on every request.
            $this->resolvedRoutes = array_slice($this->resolvedRoutes, intdiv(count($this->resolvedRoutes), 2), null, true);
        }

        return $this->resolvedRoutes[$key] ??= new ResolvedRoute(
            $namespace,
            $controllerClass,
            $actionName,
            [],
            $vars,
            $groups,
            $override
        );
    }

    protected function castValueToType(mixed $value, array $types): mixed
    {
        foreach ($types as $t) {

            switch ($t) {
                case 'int':
                    if (\ctype_digit((string) $value)) {
                        return (int) $value;
                    }
                    break;

                case 'float':
                    if (\is_numeric((string) $value)) {
                        return (float) $value;
                    }
                    break;

                case 'bool':
                    // true/false/1/0/yes/no/on/off
                    $filtered = \filter_var((string) $value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE);
                    if ($filtered !== null) {
                        return $filtered;
                    }
                    break;

                case 'string':
                    return (string) $value;

                case 'array':
                    if (\is_array($value)) {
                        return $value;
                    }
                    break;

                case 'mixed':
                    return $value;
            }
        }

        return $value;
    }

    protected function camelize(string $string, bool $beginUpper = true): string
    {
        $string = str_replace(['-', '_', '.'], ' ', $string);

        $result = '';
        foreach (explode(' ', $string) as $part) {
            if ($part === '') {
                continue;
            }

            if (!$beginUpper && $result === '') {
                $result .= strtolower($part);
                continue;
            }

            $result .= strtoupper($part[0]) . strtolower(substr($part, 1));
        }

        return $result;
    }

    /**
     * Build the outer middleware pipeline for a route.
     *
     * Only global middleware and route-group middleware run here, because only
     * they can be resolved without the controller: this method is given the
     * controller class NAME, not an instance. Controller- and action-level
     * middleware are applied later by {@see buildActionPipeline()}, from the
     * core handler, once the controller has been constructed.
     *
     * The outer chain therefore wraps the inner one, which keeps the documented
     * order intact: global, then groups, then controller, then action.
     *
     * @param string     $controllerClass Fully qualified controller class name.
     * @param string     $action          Action method name to invoke.
     * @param array      $vars            Route variables, resolved later by the core handler.
     * @param ?array     $groups          Middleware groups to apply to the pipeline.
     * @param AppContext $context         The application context passed to middleware.
     * @return callable A callable that executes the outer pipeline and, if not
     *                  short-circuited, constructs the controller and invokes the action.
     */
    protected function buildPipeline(string $controllerClass, string $action, array $vars, ?array $groups, AppContext $context): callable
    {
        /** @var MiddlewareInterface[] $middleware */
        $middleware = [];

        // 1) Global Middleware
        foreach ($this->globalMiddleware as $mw) {
            $middleware[] = $this->normalizeMiddleware($mw);
        }

        // 2) Middleware from Route Groups
        if (!empty($groups)) {
            foreach ($groups as $groupName) {
                if (!empty($this->middlewareGroups[$groupName])) {
                    foreach ($this->middlewareGroups[$groupName] as $mw) {
                        $middleware[] = $this->normalizeMiddleware($mw);
                    }
                }
            }
        }

        // Core-Handler: construct the controller only now that everything the
        // outer pipeline guards has been allowed through.
        $core = function () use ($controllerClass, $action, $vars): Response {
            $controller = $this->context->get($controllerClass);

            if (!$controller instanceof Controller) {
                throw new InvalidControllerException("{$controllerClass} is not a Controller");
            }

            return $this->buildActionPipeline($controller, $action, $vars, $this->context)();
        };

        // No middleware is the common case, and building a chain of zero links
        // only to call it once is pure overhead: the pipeline is rebuilt on every
        // request, so a route without middleware was paying for the closures
        // that exist to wrap it. Return the core handler directly.
        if ($middleware === []) {
            return $core;
        }

        // Run the pipeline efficiently
        $next  = $core;
        $count = count($middleware);

        for ($i = $count - 1; $i >= 0; $i--) {
            /** @var MiddlewareInterface $mw */
            $mw   = $middleware[$i];
            $next = fn() => $mw->process($context, $next);
        }

        return $next;
    }

    /**
     * Build the inner middleware pipeline: controller-wide, then action-level.
     *
     * Runs after the controller exists, so declarations are read from the
     * instance ({@see Controller::getMiddlewares()}), which keeps normal PHP
     * property resolution: a subclass that redeclares `$middlewares` replaces
     * the parent's list rather than appending to it.
     *
     * The action's arguments are resolved in the innermost closure, immediately
     * before invocation, so a middleware that rejects the request also avoids
     * the reflection and container work that resolution would do.
     *
     * @param Controller $controller The controller instance to invoke.
     * @param string     $action     The action method name to invoke.
     * @param array      $vars       Route variables used to resolve arguments.
     * @param AppContext $context    The application context passed to middleware.
     * @return callable A callable that runs controller and action middleware
     *                  around the controller action.
     */
    protected function buildActionPipeline(Controller $controller, string $action, array $vars, AppContext $context): callable
    {
        /** @var MiddlewareInterface[] $middleware */
        $middleware = [];

        foreach ($controller->getMiddlewares() as $mw) {
            $middleware[] = $this->normalizeMiddleware($mw);
        }

        foreach ($controller->getActionMiddlewares($action) as $mw) {
            $middleware[] = $this->normalizeMiddleware($mw);
        }

        $core = fn(): Response => $this->invokeController(
            $controller,
            $action,
            $this->resolveActionArguments($controller, $action, $vars, $context)
        );

        if ($middleware === []) {
            return $core;
        }

        $next  = $core;
        $count = count($middleware);

        for ($i = $count - 1; $i >= 0; $i--) {
            /** @var MiddlewareInterface $mw */
            $mw   = $middleware[$i];
            $next = fn() => $mw->process($context, $next);
        }

        return $next;
    }

    private function normalizeMiddleware($mw): MiddlewareInterface
    {
        if ($mw instanceof MiddlewareInterface) {
            return $mw;
        }

        /** @var MiddlewareInterface $instance */

        if ($mw instanceof \Closure) {
            $instance = $mw();
        } else {
            if (\is_array($mw)) {
                $className = $mw[0] ?? null;
                $args      = $mw[1] ?? [];
            } else {
                $className = $mw;
                $args      = [];
            }
            if (!is_string($className)) {
                throw new InvalidArgumentException("Middleware class name must be a string");
            }
            if (!class_exists($className)) {
                throw new InvalidArgumentException("Middleware class {$className} does not exist");
            }
            $instance = new $className(...$args);
        }

        if (!$instance instanceof MiddlewareInterface) {
            throw new \RuntimeException("Factory did not return MiddlewareInterface");
        }

        return $instance;
    }

    /**
     * Fold a controller action's return value into the pending response.
     *
     * A returned `Response` is the response the client gets — that is the
     * handler's contract. Everything else is sugar layered onto the response
     * the context has been carrying all along, so headers, cookies and status
     * that middleware set before the action ran survive the mapping.
     */
    protected function invokeController(Controller $controller, string $action, array $params): Response
    {
        $result = $controller->$action(...$params);

        if ($result instanceof Response) {
            return $result;
        }

        // `null` means 204 only when no pending response was assembled —
        // nothing, middleware or the action, put one in the context. Whenever
        // one exists, its status, headers, cookies and body all survive as-is
        // (middleware may legitimately set a non-default status on a null-returning action).
        $response = $this->context->resolved(Response::class);
        if (!$response instanceof Response) {
            if ($result === null) {
                $response = new Response(204);
            } else {
                $response = new Response();
                $response->fillWith($result);
            }
            $this->context->setResponse($response);
        } else {
            if ($result !== null) {
                $response->fillWith($result);
            }
        }
        return $response;
    }

}
