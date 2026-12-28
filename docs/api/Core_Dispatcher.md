# Class: Dispatcher

**Full name:** [Azera\Core\Dispatcher](../../src/Core/Dispatcher.php)

Dispatcher is responsible for handling the execution of controller actions based on the current routing information. It builds a middleware pipeline, and invokes the action, returning a Response object. It supports global and group-based middleware, as well as controller and action-specific middleware.

The pipeline is assembled in two stages. Global and group middleware run from
`buildPipeline()`, which needs only the controller's class name, so the
controller is not constructed until that stage allows the request through.
Controller and action middleware run from `buildActionPipeline()`, after
construction but before the action is reflected.

## Public methods

### __construct() · <small>[🗎](../../src/Core/Dispatcher.php#L33)</small>

`public function __construct(Azera\AppContext|null $context = null): mixed`

Create a new Dispatcher and bind it to an [`AppContext`](AppContext.md).

Defaults to the current singleton, which keeps existing call sites
unchanged; pass one explicitly to run against a non-singleton context
(tests, workers, multi-tenant hosts).

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$context` | [AppContext](AppContext.md)\|null | `null` |  |

**Return value**

- Type: `mixed`


---

### addMiddleware() · <small>[🗎](../../src/Core/Dispatcher.php#L49)</small>

`public function addMiddleware(Azera\Core\MiddlewareInterface $mw): void`

Register a middleware that runs on every dispatched request.

Global middleware is prepended to the pipeline before any group,
controller, or action middleware.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$mw` | [MiddlewareInterface](Core_MiddlewareInterface.md) | - | Middleware instance to add. |

**Return value**

- Type: `void`


---

### defineContextGroup() · <small>[🗎](../../src/Core/Dispatcher.php#L128)</small>

`public function defineContextGroup(string $name, callable $activator): void`

Define a named context group.

The activator receives the [`AppContext`](AppContext.md) and runs at most once per
request, before the controller is resolved, and only when the matched route
requires it — a route requires one with `$router->context('name', ...)`.

This is the ONLY place an activator is registered. The router records which
groups a route needs as data; it deliberately holds no activator map, because
a second registration point would be a second thing to forget, and the
requirement has to be serialisable for [`Router::exportState()`](Core_Router.md#exportstate).

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$name` | string | - | Unique group name (e.g. "aop"). |
| `$activator` | callable | - | Receives the context to wire. |

**Return value**

- Type: `void`


---

### activateContexts() · <small>[🗎](../../src/Core/Dispatcher.php#L142)</small>

`public function activateContexts(array $names): void`

Run the activators for a route's context list.

Unknown names are skipped rather than thrown: a route table is data and may
legitimately name a context the application stopped wiring. Failing here
would turn a stale table into a 500 on every request that matched it.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$names` | array | - | Context group names required by the route. |

**Return value**

- Type: `void`


---

### activateAllContexts() · <small>[🗎](../../src/Core/Dispatcher.php#L187)</small>

`public function activateAllContexts(): void`

Run every declared activator.

For a CLI task, which never matches a route and therefore has no single
route to derive requirements from. [`Console`](Cli_Console.md) calls this before
constructing a task unless `--context=...` narrowed the set.

NOT for a resident worker. A worker's `Dispatcher` outlives its requests, so
activating everything here would charge every subsequent request — including
routes that asked for nothing — for wiring it never uses, which is the exact
cost per-route contexts exist to remove. A worker needs no equivalent: the
lazy path activates each group on the first request that requires it and then
keeps it, which is the behaviour a long-lived process wants.

Under php-fpm this is likewise never the right call.

**Return value**

- Type: `void`


---

### activeContexts() · <small>[🗎](../../src/Core/Dispatcher.php#L197)</small>

`public function activeContexts(): array`

The context groups currently active in this process.

**Return value**

- Type: `array`


---

### declaredContextGroups() · <small>[🗎](../../src/Core/Dispatcher.php#L207)</small>

`public function declaredContextGroups(): array`

The declared context groups: name => activator.

**Return value**

- Type: `array`


---

### defineMiddlewareGroup() · <small>[🗎](../../src/Core/Dispatcher.php#L222)</small>

`public function defineMiddlewareGroup(string $name, array $middleware): void`

Define a named middleware group that can be referenced from route definitions.

Groups are applied after global middleware and before controller/action
middleware. If several middleware groups are active for a route, they are
applied in the order they are listed on the route.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$name` | string | - | Unique group name (e.g. "auth", "admin"). |
| `$middleware` | array | - | Array of middleware definitions accepted by the pipeline normalizer. |

**Return value**

- Type: `void`


---

### getBaseNamespace() · <small>[🗎](../../src/Core/Dispatcher.php#L279)</small>

`public function getBaseNamespace(): string`

Get the base namespace for controllers.

**Return value**

- Type: `string`
- Description: The base namespace for controllers.


---

### setBaseNamespace() · <small>[🗎](../../src/Core/Dispatcher.php#L290)</small>

`public function setBaseNamespace(string $baseNamespace): static`

Set the base namespace for controllers. This namespace will be prefixed to all controller class names when dispatching.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$baseNamespace` | string | - | The base namespace for controllers (e.g. "App\\Controllers") |

**Return value**

- Type: `static`


---

### getDefaultController() · <small>[🗎](../../src/Core/Dispatcher.php#L301)</small>

`public function getDefaultController(): string`

Get the default controller name used when a route doesn't provide one.

**Return value**

- Type: `string`
- Description: Default controller class name (without namespace)


---

### setDefaultController() · <small>[🗎](../../src/Core/Dispatcher.php#L312)</small>

`public function setDefaultController(string $defaultController): static`

Set the default controller name.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$defaultController` | string | - | Controller class name to use as default |

**Return value**

- Type: `static`

**Throws**

- [InvalidArgumentException](Cache_InvalidArgumentException.md)  If given name is empty


---

### getDefaultAction() · <small>[🗎](../../src/Core/Dispatcher.php#L326)</small>

`public function getDefaultAction(): string`

Get the default action name used when a route doesn't provide one.

**Return value**

- Type: `string`
- Description: Default action method name


---

### setDefaultAction() · <small>[🗎](../../src/Core/Dispatcher.php#L337)</small>

`public function setDefaultAction(string $defaultAction): static`

Set the default action name.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$defaultAction` | string | - | Action method name to use as default |

**Return value**

- Type: `static`

**Throws**

- [InvalidArgumentException](Cache_InvalidArgumentException.md)  If given name is empty


---

### dispatch() · <small>[🗎](../../src/Core/Dispatcher.php#L354)</small>

`public function dispatch(array $routeInfo): Azera\Http\Response`

Dispatch a request to the appropriate controller and action based on the provided routing information. This method will determine the controller class and action method to invoke, build the middleware pipeline, and execute the controller action, returning the resulting Response.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$routeInfo` | array | - | An associative array containing routing information, including 'namespace', 'controller', 'action', and any route parameters. |

**Return value**

- Type: [Response](Http_Response.md)

**Throws**

- [ControllerNotFoundException](Core_Exceptions_ControllerNotFoundException.md)
- [InvalidControllerException](Core_Exceptions_InvalidControllerException.md)
- [ActionNotFoundException](Core_Exceptions_ActionNotFoundException.md)



---

[Back to the Index ⤴](README.md)
