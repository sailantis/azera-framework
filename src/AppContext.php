<?php
namespace Azera;

use Azera\Aop\Advice;
use Azera\Aop\Advised;
use Azera\Aop\AopRuntime;
use Azera\Aop\InterceptorInterface;
use Azera\Aop\ProxyFactory;
use Azera\Cache\NullCache;
use Azera\Config\Config;
use Azera\Core\Controller;
use Azera\Core\Dispatcher;
use Azera\Core\Engines\ClarityEngine;
use Azera\Core\ErrorHandlerInterface;
use Azera\Core\Kernel;
use Azera\Core\NotFoundHandlerInterface;
use Azera\Core\PlainErrorHandler;
use Azera\Core\PlainNotFoundHandler;
use Azera\Core\ResolvedRoute;
use Azera\Core\Router;
use Azera\Core\ViewEngine;
use Azera\Db\DatabaseManager;
use Azera\Db\Resolver\ModelResolver;
use Azera\Db\Resolver\TableResolver;
use Azera\Event\NullEventDispatcher;
use Azera\Http\Cookies;
use Azera\Http\Flash;
use Azera\Http\Request;
use Azera\Http\Response;
use Azera\Http\Session;
use Azera\Lifecycle\RequestScoped;
use Azera\Localization\Intl;
use Azera\Localization\Translator;
use Azera\Log\NullLogger;
use Azera\Orm\EntityManager;
use Azera\Orm\Heap;
use Azera\Orm\Storage\Stores;
use Azera\Queue\QueueInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Psr\SimpleCache\CacheInterface;
use RuntimeException;

/**
 * Application context and dependency injection container.
 *
 * This class is a singleton that manages the application's services, including
 * request-scoped services, critical services, and the service container.
 */
class AppContext
{
    /**
     * Factories that do not read this context, built once per PROCESS.
     *
     * A factory that never touches $this is the same closure in every context, so
     * each new AppContext() was building and later discarding an identical set. The
     * benchmark runs one context per boot, in a worker that serves one request and
     * never recycles, so "per process" and "per request" are the same here -- and
     * under a persistent worker it is strictly better.
     *
     * The constructor is all interpreted (every benchmark pool runs with
     * opcache.jit off) and it lands in boot, which is the largest phase of a
     * request. Measured on the bench VM under real FPM: container construction in
     * steady state 2.31 us -> 1.13 us. 16 of the 23 factories are context-free and
     * are now built once, leaving 7 bound ones per instance.
     *
     * @var array<string, callable>|null
     */
    private static ?array $sharedDefinitions = null;

    public function __construct()
    {
        self::$sharedDefinitions ??= [
            CacheInterface::class           => static fn() => new NullCache(),
            Config::class                   => static fn() => new Config(),
            DatabaseManager::class          => static fn() => new DatabaseManager(),
            Dispatcher::class               => static fn() => new Dispatcher(),
            ErrorHandlerInterface::class    => static fn() => new PlainErrorHandler(),
            EventDispatcherInterface::class => static fn() => new NullEventDispatcher(),
            Heap::class                     => static fn() => new Heap(),
            Request::class                  => static fn() => new Request(),
            LoggerInterface::class          => static fn() => new NullLogger(),
            NotFoundHandlerInterface::class => static fn() => new PlainNotFoundHandler(),
            Router::class                   => static fn() => new Router(),
            // Opt-in per request: resolves to null until setSession() binds one.
            Session::class       => static fn() => null,
            Stores::class        => static fn() => new Stores(),
            TableResolver::class => static fn() => new ModelResolver(),
            ViewEngine::class    => static fn() => new ClarityEngine(),
            // No catalogue until configure() is called: keys echo back, so
            // controllers and validators can translate before translations exist.
            Translator::class => static fn() => new Translator(),
        ];

        // Only these read $this, so only these have to be built per context.
        $this->defaultDefinitions = $this->serviceDefinitions = [
            AppContext::class    => fn() => $this,
            Cookies::class       => fn() => new Cookies($this->request()),
            Response::class      => fn() => new Response(200, [], '', $this->cookies()),
            EntityManager::class => fn() => new EntityManager($this->heap()),
            Flash::class         => fn() =>
                (new Flash())->useSessionResolver(fn(): ?Session => $this->session()),
            Kernel::class => fn() => new Kernel($this),
            // Formatting shares the translator's locale stack, so a locale scope
            // moves numbers, dates and messages together. Resolved after the
            // translator, which is why the factory takes the instance rather
            // than building its own LocaleService.
            Intl::class => fn() => (new Intl())->useTranslator($this->translator()),
        ] + self::$sharedDefinitions;
    }

    /**
     * Definitions the context started with. {@see unset()} restores these, so
     * removing an override brings the built-in default back instead of leaving
     * the id unregistered.
     *
     * @var array<string, mixed>
     */
    protected array $defaultDefinitions;

    protected array $serviceDefinitions;

    protected array $serviceInstances = [];

    /** @var array<class-string<Advice>, \Azera\Aop\InterceptorInterface|callable> Map of advice class => interceptor (or lazy factory returning one) */
    protected array $interceptors = [];

    protected ?ProxyFactory $proxyFactory = null;

    // --- Singleton ---

    /** @var AppContext|null Shared singleton instance */
    private static ?AppContext $instance = null;

    /**
     * Get/create shared singleton instance
     */
    public static function instance(): static
    {
        return self::$instance ??= new static();
    }

    /**
     * Set the shared singleton instance (e.g. for testing or multi-context scenarios).
     * @param self $instance
     */
    public static function setInstance(self $instance): void
    {
        self::$instance = $instance;
    }

    /**
     * Drop the shared singleton instance.
     *
     * Call in test setUp()/tearDown() (or between multi-context scenarios) to
     * guarantee each test starts from a pristine context, instead of relying on
     * a previous test having called {@see setInstance()}. After this, the next
     * {@see instance()} call lazily builds a fresh context.
     */
    public static function reset(): void
    {
        self::$instance = null;
    }

    // --- Lazy Services ---

    /**
     * Get the Request instance, resolved through the DI container.
     *
     * @return Request The Request instance.
     */
    public function request(): Request
    {
        return $this->serviceInstances[Request::class]
            ?? $this->get(Request::class);
    }

    /**
     * Set the current Request instance.
     *
     * @param Request $request The request to set.
     * @return static
     */
    public function setRequest(Request $request): static
    {
        $this->serviceInstances[Request::class] = $request;
        return $this;
    }

    /**
     * The pending response for this request.
     *
     * Lazily created on first access, request-scoped (dropped by
     * {@see clearRequestScope()}). Anything may add headers, cookies or a body
     * to it; whichever is finally returned — or nothing at all — is what goes
     * out, see {@see finalizeResponse()}.
     *
     * Cookies set on it travel with it: the jar is part of the {@see Response}.
     *
     * The jar is shared with {@see cookies()}, so a cookie queued through
     * either lands on the same response.
     *
     * @return Response The pending response.
     */
    public function response(): Response
    {
        return $this->serviceInstances[Response::class]
            ?? $this->get(Response::class);
    }

    /**
     * Replace the pending response.
     *
     * Rarely needed — call {@see response()} and mutate instead. Useful for
     * tests and for installing a custom {@see Response} subclass. Any cookies
     * queued so far are folded onto the new response's jar, and the jar the new
     * response carries becomes the one {@see cookies()} hands out.
     *
     * @param Response $response The response to make pending.
     * @return static
     */
    public function setResponse(Response $response): static
    {
        $source = $response->cookies();
        if ($source !== null) {
            $cookies = $this->serviceInstances[Cookies::class] ?? null;
            if ($cookies !== null && $cookies !== $source) {
                $cookies->merge($source, true);
            } else {
                $this->serviceInstances[Cookies::class] = $source;
            }
        }
        $this->serviceInstances[Response::class] = $response;
        return $this;
    }

    /**
     * Finalize the response to be sent out.
     *
     * Merges any queued cookies into the response and ensures a response is returned.
     *
     * @param Response|null $response The response returned by the pipeline, if any.
     * @return Response The finalized response.
     */
    public function finalizeResponse(?Response $response): Response
    {
        $cookies = $this->serviceInstances[Cookies::class] ?? null;
        $response ??= $this->serviceInstances[Response::class] ?? null;

        if ($response !== null) {
            if ($cookies !== null) {
                $jar = $response->cookies();
                $jar === null
                    ? $response->setCookies($cookies)
                    : $jar->merge($cookies, false);
            }
        } else {
            $response = new Response(204, [], '', $cookies);
        }

        $this->serviceInstances[Response::class] = $response;
        return $response;
    }

    /**
     * Get the active view engine instance.
     *
     * Resolution is fully delegated to the DI container: the default definition
     * builds a ClarityEngine, an app may register its own factory via
     * `set(ViewEngine::class, $factory)` (deferred build, resolved on first
     * use) or an instance via {@see setView()} (e.g. test doubles). view() and
     * get(ViewEngine::class) always return the same instance — one resolution
     * path, memoized by the container.
     *
     * Boot code must NOT call this method (or get(ViewEngine::class)) — that
     * is what triggers the engine build and its class autoload cost.
     *
     * @return ViewEngine The active view engine instance.
     */
    public function view(): ViewEngine
    {
        return $this->serviceInstances[ViewEngine::class]
            ?? $this->get(ViewEngine::class);
    }

    /**
     * Replace the active view engine instance (e.g. swap in a specific engine
     * or a test double at bootstrap). Sugar over set(): the instance is bound
     * as both the container definition and the memoized instance.
     *
     * To register a deferred factory instead, use
     * `set(ViewEngine::class, $factory)` — registering a callable unsets the
     * cached instance, so the factory applies on the next resolution.
     *
     * @param ViewEngine $engine The engine to use from this point on.
     * @return static
     */
    public function setView(ViewEngine $engine): static
    {
        $this->set(ViewEngine::class, $engine);
        return $this;
    }

    /**
     * Get the application-wide translation service.
     *
     * Engine-independent: the same instance serves controllers, CLI tasks,
     * validators and templates. Configure it once in bootstrap and, for template
     * use, bind it to the active view engine:
     *
     * ```php
     * $ctx->translator()->configure([
     *     'locale' => 'de_DE',
     *     'loader' => new TranslationLoaderBridge(
     *         new \Clarity\Localization\FileTranslationLoader(__DIR__ . '/locales')
     *     ),
     * ]);
     * $ctx->translator()->bind($ctx->view());
     * ```
     *
     * The service is request-scoped: {@see clearRequestScope()} resets its locale
     * and domain scopes after every request in a resident worker.
     */
    public function translator(): Translator
    {
        return $this->serviceInstances[Translator::class]
            ?? $this->get(Translator::class);
    }

    /**
     * Get the application-wide locale-aware formatting service.
     *
     * Engine-independent, like {@see translator()}, and it shares the
     * translator's locale stack: `{% with_locale %}`, `$translator->withLocale()`
     * and `$intl->withLocale()` all move the same stack, so formatting and
     * translations cannot disagree.
     *
     * ```php
     * $ctx->intl()->configure(['timezone' => 'Europe/Berlin']);
     * $ctx->intl()->formatCurrency(1234.5, 'EUR');   // "1.234,50 €" in de_DE
     * $ctx->intl()->bind($ctx->view());              // format_* filters in templates
     * ```
     *
     * Every method has a native fallback when `ext-intl` is absent, so output
     * degrades (fewer locale conventions) but never fails.
     */
    public function intl(): Intl
    {
        return $this->serviceInstances[Intl::class]
            ?? $this->get(Intl::class);
    }

    /**
     * The cookie jar for this request.
     *
     * It is the same instance the pending response carries once one exists —
     * cookies queued here are emitted when that response is sent, and travel
     * with it if the pipeline swaps in a differently-created response. Creating
     * the jar does NOT create a pending response, so a request that only
     * queued a cookie and returned nothing still maps to the default 204.
     *
     * @return Cookies The shared jar.
     */
    public function cookies(): Cookies
    {
        return $this->serviceInstances[Cookies::class] ?? $this->get(Cookies::class);
    }

    /**
     * Get the request-scoped ORM Heap (identity map).
     *
     * One heap per request: the same DB row read twice yields the same
     * entity object, and the EntityManager diffs against the node
     * snapshot instead of scanning every constructed instance. The
     * heap is created lazily, registered in the container, and wiped by
     * {@see clearRequestScope()} via its RequestScoped hook (non-negotiable
     * in persistent workers — a leaking heap would serve stale entities
     * across requests/tenants).
     */
    public function heap(): Heap
    {
        return $this->serviceInstances[Heap::class]
            ?? $this->get(Heap::class);
    }

    /**
     * Get the request-scoped EntityManager (identity map + write pipeline).
     *
     * Shares the request's Heap with everything else — FastHydrator reads,
     * Model::save() and direct EM calls all see the same identity space.
     * persist() schedules, flush() executes in one transaction. Wiped by
     * {@see clearRequestScope()} like the heap.
     */
    public function entityManager(): EntityManager
    {
        return $this->serviceInstances[EntityManager::class]
            ?? $this->get(EntityManager::class);
    }

    /**
     * Get the DatabaseManager instance, resolved through the DI container.
     */
    public function dbManager(): DatabaseManager
    {
        return $this->serviceInstances[DatabaseManager::class]
            ?? $this->get(DatabaseManager::class);
    }

    /**
     * Get the Router instance, resolved through the DI container.
     *
     * @return Router The Router instance.
     */
    public function router(): Router
    {
        return $this->serviceInstances[Router::class]
            ?? $this->get(Router::class);
    }

    /**
     * Get the Dispatcher instance, resolved through the DI container.
     *
     * @return Dispatcher The Dispatcher instance.
     */
    public function dispatcher(): Dispatcher
    {
        return $this->serviceInstances[Dispatcher::class]
            ?? $this->get(Dispatcher::class);
    }

    /**
     * Get the HTTP front controller — request in, response out.
     *
     * The counterpart of `HttpKernel::handle()`, `Application::handle()` and
     * `Server::run()` in the frameworks that have one, and the object a transport
     * should call: it owns the 404 and 405 decisions, the error boundary and the
     * queued-cookie flush, none of which belong in each entry point separately.
     *
     * Built on demand and cached, because it holds no request state of its own —
     * it resolves the router, the dispatcher and the handlers from this context on
     * every call, so a request-scoped reset is visible to it without a rebuild.
     *
     * @return Kernel The front controller.
     */
    public function kernel(): Kernel
    {
        return $this->serviceInstances[Kernel::class] ?? $this->get(Kernel::class);
    }

    /**
     * Get the logger instance. Returns a {@see NullLogger} if no logger
     * has been registered, so calling code can safely log without
     * null-checks. Register a real logger via `set(LoggerInterface::class, ...)`.
     *
     * @return LoggerInterface
     */
    public function logger(): LoggerInterface
    {
        return $this->serviceInstances[LoggerInterface::class]
            ?? $this->get(LoggerInterface::class);
    }

    /**
     * Get the event dispatcher. Returns a {@see NullEventDispatcher} if
     * none has been registered, so `dispatch()` is always safe. Register
     * a real dispatcher via `set(EventDispatcherInterface::class, ...)`.
     *
     * @return EventDispatcherInterface
     */
    public function events(): EventDispatcherInterface
    {
        return $this->serviceInstances[EventDispatcherInterface::class]
            ?? $this->get(EventDispatcherInterface::class);
    }

    /**
     * Get the cache instance. Returns a {@see NullCache} if none has been
     * registered (always reports a miss). Register a real cache via
     * `set(CacheInterface::class, ...)`.
     *
     * @return CacheInterface
     */
    public function cache(): CacheInterface
    {
        return $this->serviceInstances[CacheInterface::class]
            ?? $this->get(CacheInterface::class);
    }

    /**
     * Get the queue instance.
     *
     * Unlike the other subsystems, the queue has no null implementation
     * because silently dropping jobs would be dangerous. If no queue is
     * registered, this throws a LogicException with an install hint.
     * Register a queue via `set(QueueInterface::class, ...)`.
     *
     * @return QueueInterface
     * @throws \LogicException If no queue is registered.
     */
    public function queue(): QueueInterface
    {
        return $this->getOrNull(QueueInterface::class)
            ?? throw new \LogicException(
                'No queue registered. Set one via '
                    . 'AppContext::set(QueueInterface::class, $queue). '
                    . 'For synchronous processing, use Azera\\Queue\\SyncQueue.'
            );
    }

    /**
     * Get the configuration service. Lazily creates a {@see Config}
     * if none has been registered.
     *
     * @return Config
     */
    public function config(): Config
    {
        return $this->serviceInstances[Config::class]
            ?? $this->get(Config::class);
    }

    /**
     * Create a pipeline for explicit interceptor composition.
     *
     * This is the no-proxy alternative to AOP attributes. It lets you
     * wrap any callable with interceptors without generating proxy
     * classes. The same interceptors that work with the proxy AOP
     * also work here.
     *
     * Example:
     * ```php
     * $result = $ctx->pipeline([new RetryInterceptor(3), new LogInterceptor($logger)])
     *     ->call(fn() => $service->chargeCard(100));
     * ```
     *
     * @param InterceptorInterface[] $interceptors
     * @return \Azera\Aop\Pipeline
     */
    public function pipeline(array $interceptors = []): \Azera\Aop\Pipeline
    {
        return new \Azera\Aop\Pipeline($interceptors);
    }

    /**
     * Register an interceptor for a specific advice type.
     *
     * Once at least one interceptor is registered, the DI container
     * will proxy classes implementing {@see Advised} that have methods
     * carrying the corresponding advice attribute. Registering an interceptor is
     * the only thing that turns AOP on; there is no separate switch.
     *
     * The interceptor may also be passed as a zero-argument factory
     * (closure/invokable) returning an InterceptorInterface. Factories are
     * resolved exactly once — when the ProxyFactory is first built — so boot
     * can register lazy wiring (e.g. an interceptor depending on dbManager())
     * without constructing anything during bootstrap.
     *
     * @param class-string<Advice>                          $adviceClass The advice attribute class.
     * @param InterceptorInterface|callable                 $interceptor The interceptor to handle it (or a factory returning one).
     * @return void
     */
    public function registerInterceptor(string $adviceClass, InterceptorInterface|callable $interceptor): void
    {
        $this->interceptors[$adviceClass] = $interceptor;
        $this->invalidateInterceptorState();
    }

    /**
     * Register several interceptors in one invalidation pass.
     *
     * {@see registerInterceptor()} has to evict resolved advised services, clear
     * the advice memo and drop the proxy factory *because* a registration can land
     * after services were already built. Doing that once per interceptor is wasted
     * work on the boot path — an application registering two interceptors scans
     * the whole instance map and clears the AOP namespace twice, and the second
     * pass can never find a new eviction.
     *
     * The invalidation runs once, after every interceptor is in the map, which
     * yields the same end state as calling `registerInterceptor()` for each in
     * order: all interceptors are visible to the single rebuild that follows.
     *
     * @param array<class-string<Advice>, InterceptorInterface|callable> $interceptors
     *        Map of advice attribute class => interceptor (or a factory returning one).
     */
    public function registerInterceptors(array $interceptors): void
    {
        if ($interceptors === []) {
            return;
        }

        foreach ($interceptors as $adviceClass => $interceptor) {
            $this->interceptors[$adviceClass] = $interceptor;
        }

        $this->invalidateInterceptorState();
    }

    /**
     * Drop everything derived from the interceptor map.
     *
     * Shared by both registration paths so they cannot drift: a resolved service
     * that is now advised must be evicted, the advice memo is stale, and any
     * already-built proxy factory (plus the process-wide plans it published) must
     * be discarded so the next advised instantiation rebuilds against the current
     * map.
     */
    private function invalidateInterceptorState(): void
    {
        // Rebuild resolved advised services so late registration takes effect.
        // Clear cached advice checks too; at boot, no services are resolved yet.
        $this->advisedCache = [];

        // The scan runs unconditionally. A guard for the "nothing registered yet"
        // case looks tempting but is unreachable: both callers add to the map before
        // invalidating, so the map is never empty here. The scan is also not a boot
        // expense — it walks only the services already RESOLVED (typically Router and
        // Dispatcher), and each check is now one `instanceof` against the Advised
        // interface, not a reflection attribute lookup. A guard whose condition is
        // always false would protect nothing while risking the eviction that late
        // registration depends on.
        foreach ($this->serviceInstances as $id => $instance) {
            if ($instance instanceof Advised) {
                unset($this->serviceInstances[$id]);
            }
        }

        // A ProxyFactory that is already built holds its own copy of the
        // interceptor map, so drop it; the next advised instantiation rebuilds it.
        //
        // Plans are dropped for the same reason a factory is: a plan captures the
        // interceptor instances that were registered when it was built, so one that
        // survived a re-registration keeps invoking the old interceptor for an
        // already-built proxy.
        //
        // This clears PLANS, not the published interceptor MAP. A proxy built against
        // an older map therefore rebuilds its plan from that older map for as long as
        // it is held -- the guarantee here is that a NEW instantiation gets the new
        // interceptors, not that an instance already in a caller's hand changes
        // behaviour mid-flight. Refreshing the map as well would be worse: it would
        // mutate the chain under a proxy that is mid-invocation.
        //
        // Plans are cleared by ACTUAL namespace, never by a guessed one. The earlier
        // `$this->proxyFactory?->namespace() ?? ProxyFactory::namespaceFor($this->aopCacheDir())`
        // was wrong whenever `setAopCacheDir()` had not run yet: the fallback named the
        // default temp directory while an existing proxy ran under the configured one,
        // so the clear missed and a stale plan survived a re-registration. Clearing
        // what exists cannot miss.
        AopRuntime::clearAllPlans();
        $this->proxyFactory = null;
    }

    /**
     * Get the ProxyFactory, lazily created and configured with
     * all registered interceptors.
     */
    protected function proxyFactory(): ProxyFactory
    {
        if ($this->proxyFactory === null) {
            $this->proxyFactory = new ProxyFactory();
            // Set the cache dir BEFORE registering: the factory derives its
            // AopRuntime namespace from it, and generated proxies bake that
            // namespace into their source.
            $this->proxyFactory->setCacheDir($this->aopCacheDir());

            $resolved = [];
            foreach ($this->interceptors as $adviceClass => $interceptor) {
                // Resolve lazy factories exactly once, at ProxyFactory build
                // time (first advised-class instantiation) — not at boot.
                // Interceptor instances are used as-is; anything else callable
                // (a Closure is an object too) is a factory.
                if (!($interceptor instanceof InterceptorInterface)) {
                    $interceptor = $interceptor();
                }
                $resolved[$adviceClass] = $interceptor;
                $this->proxyFactory->register($adviceClass, $interceptor);
            }

            // Publish even when empty so a context with no interceptors clears
            // any map/plan a previous instance left under this namespace.
            AopRuntime::setInterceptors(
                $this->proxyFactory->namespace(),
                $resolved,
            );
        }
        return $this->proxyFactory;
    }

    /**
     * Get the effective proxy cache directory.
     *
     * @return string The effective proxy cache directory.
     */
    public function aopCacheDir(): string
    {
        return $this->aopCacheDir ??= sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'azera_aop';
    }

    /**
     * Set the AOP proxy cache directory.
     *
     * Pass null to use the default temporary directory with OPcache-cached proxies.
     *
     * @param string|null $dir
     * @return void
     */
    public function setAopCacheDir(?string $dir = null): void
    {
        $this->aopCacheDir = $dir;

        if ($this->proxyFactory !== null) {
            $this->proxyFactory->setCacheDir($this->aopCacheDir());
        }
    }

    /** @var string|null AOP cache directory (stored before proxyFactory is created). */
    private ?string $aopCacheDir = null;

    /**
     * Memoised answer to {@see hasAdvisedMethods()}, keyed by class name.
     *
     * Safe only because {@see registerInterceptor()} clears it: the verdict
     * depends on the interceptor map, and a class resolved before an interceptor
     * was registered would otherwise be cached as "not advised" forever. That was
     * a real bug when this was memoised before, and correct eviction is what makes
     * memoising it now sound.
     *
     * @var array<class-string, bool>
     */
    private array $advisedCache = [];

    /**
     * Whether a class implements {@see Advised} and has at least one method whose
     * advice has a registered interceptor.
     *
     * Called once per class CONSTRUCTION whenever the interceptor map is non-empty,
     * so a typical application pays it for every auto-wired service on every boot.
     * The `is_a()` check is cheap and short-circuits classes that are not advised;
     * the `getMethods()` scan is not, which is why the verdict is memoised and
     * merely cleared by {@see registerInterceptor()}.
     */
    private function hasAdvisedMethods(\ReflectionClass $ref): bool
    {
        $class = $ref->getName();

        if (isset($this->advisedCache[$class])) {
            return $this->advisedCache[$class];
        }

        // Inheritance comes free: an interface IS inherited, unlike a class
        // attribute, so a subclass of an advised class is detected here without a
        // parent walk. `is_a()` rather than `instanceof` because this runs before
        // an instance exists.
        if (!is_a($class, Advised::class, true)) {
            return $this->advisedCache[$class] = false;
        }

        // Check if any method has a registered advice attribute.
        // Method-level attributes ARE inherited in PHP — getAttributes()
        // on an inherited method returns the declaring class's attributes.
        foreach ($ref->getMethods() as $method) {
            foreach ($method->getAttributes() as $attr) {
                $attrClass = $attr->getName();
                if (isset($this->interceptors[$attrClass])) {
                    return $this->advisedCache[$class] = true;
                }
            }
        }

        return $this->advisedCache[$class] = false;
    }

    // --- Critical Services ---

    /**
     * Get the Session instance, or null until {@see setSession()} binds one.
     */
    public function session(): ?Session
    {
        return $this->serviceInstances[Session::class]
            ?? $this->getOrNull(Session::class);
    }

    /**
     * Set the Session instance.
     *
     * @param Session $session The Session instance to set in the context.
     */
    public function setSession(Session $session): void
    {
        $this->serviceInstances[Session::class] = $session;
    }

    /**
     * Get the session-backed one-request message bag.
     *
     * The bag ages itself the first time a session is available, so its position
     * relative to `SessionMiddleware` does not matter:
     *
     * ```php
     * $this->flash()->success('Saved.');          // POST, then redirect
     * $messages = $this->flash()->consume();      // the page after the redirect
     * ```
     *
     * In a controller the accessor is {@see \Azera\Core\Controller::flash()}.
     * Without a session the bag falls back to memory, so the same calls work in a
     * CLI task or a unit test.
     */
    public function flash(): Flash
    {
        return $this->serviceInstances[Flash::class]
            ?? $this->get(Flash::class);
    }

    /**
     * Get the current resolved route information.
     */
    public function route(): ?ResolvedRoute
    {
        return $this->serviceInstances[ResolvedRoute::class] ?? null;
    }

    /**
     * Set the current resolved route information.
     *
     * @param ResolvedRoute $route The resolved route to set in the context.
     */
    public function setRoute(ResolvedRoute $route): void
    {
        $this->serviceInstances[ResolvedRoute::class] = $route;
    }

    /**
     * Clear request-scoped state for persistent application servers.
     *
     * Removes request, session, cookie, flash, and route instances, then calls
     * {@see RequestScoped::resetState()} on registered services. Instances and
     * infrastructure handles remain available; their request-specific state is reset.
     * Safe to call repeatedly.
     */
    public function clearRequestScope(): void
    {
        // Drop the request-scoped container entries so the accessors resolve
        // fresh instances on the next request. The RequestScoped loop below
        // also covers the ORM Heap and EntityManager: both implement
        // RequestScoped and live in serviceInstances like every other service.
        unset($this->serviceInstances[Request::class]);
        unset($this->serviceInstances[Session::class]);
        unset($this->serviceInstances[Cookies::class]);
        unset($this->serviceInstances[Flash::class]);
        unset($this->serviceInstances[ResolvedRoute::class]);
        unset($this->serviceInstances[Response::class]);

        // Drop any service that must be re-instantiated per request by calling
        // its resetState() hook. Services that hold persistent handles keep
        // them, but clear their per-request state.
        foreach ($this->serviceInstances as $id => $service) {
            if ($service instanceof RequestScoped) {
                $service->resetState();
            } elseif ($service instanceof Controller) {
                // Controllers hold request-specific state; remove them so a fresh instance is created next request.
                unset($this->serviceInstances[$id]);
            }
        }
    }

    // --- Service Container ---

    /**
     * Register a service instance or lazy factory in the context.
     *
     * Registered callables are treated as zero-argument factories. They are invoked on
     * first resolution and their returned object is cached for subsequent lookups.
     *
     * A null (or omitted) `$service` registers the id itself, which `get()` reads
     * as "autowire this class". To remove a registration and fall back to the
     * built-in default, use {@see unset()}.
     *
     * @param string          $id      The identifier for the service (usually the class name).
     * @param callable|object|null $service Optional service instance or zero-argument factory to register.
     */
    public function set(string $id, callable|object|null $service = null): void
    {
        if ($service === null) {
            $this->serviceDefinitions[$id] = $id;
            unset($this->serviceInstances[$id]);
            return;
        }

        $this->serviceDefinitions[$id] = $service;
        if (\is_callable($service)) {
            unset($this->serviceInstances[$id]);
        } else {
            $this->serviceInstances[$id] = $service;
        }
    }

    /**
     * Register a factory to be resolved on first use.
     *
     * Equivalent to `set($id, $factory)`, minus the type inspection that `set()`
     * must perform because it also accepts objects. On a boot path that runs once
     * per request this is the cheapest way to wire services that most requests
     * never touch: nothing is constructed, and the only cost is one array write
     * per service.
     *
     * A factory that returns null is treated as "no service": `get()` then throws
     * and `tryGet()` returns null, exactly as for a factory registered via `set()`.
     *
     * @param string   $id      The identifier for the service (usually the class name).
     * @param callable $factory Zero-argument factory, invoked once on first resolution.
     */
    public function setLazy(string $id, callable $factory): void
    {
        $this->serviceDefinitions[$id] = $factory;
        unset($this->serviceInstances[$id]);
    }

    /**
     * Remove a service registration and its cached instance.
     *
     * The counterpart of {@see set()}/{@see setLazy()}: a listener or
     * interceptor wired for a period of work can be deactivated again without
     * rebuilding the context.
     * A built-in service falls back to its default definition; any other id is
     * dropped, so `has()` is false and `get()` throws or autowires the class.
     *
     * @param string $id The identifier of the service to remove.
     */
    public function unset(string $id): void
    {
        unset($this->serviceInstances[$id]);

        if (isset($this->defaultDefinitions[$id])) {
            $this->serviceDefinitions[$id] = $this->defaultDefinitions[$id];
        } else {
            unset($this->serviceDefinitions[$id]);
        }
    }

    /**
     * Check if a service is registered in the context.
     *
     * @param string $id The identifier of the service to check.
     * @return bool True if the service is registered, false otherwise.
     */
    public function has(string $id): bool
    {
        return isset($this->serviceDefinitions[$id]);
    }

    /**
     * Get a service instance from the context.
     *
     * If the service is registered as a callable, it will be invoked lazily
     * once and the returned object will be cached. If the service is not
     * registered but the identifier is a class name, it will attempt to
     * auto-wire and instantiate it.
     *
     * @template T of object
     * @param class-string<T> $id The identifier of the service to retrieve.
     * @return T The service instance associated with the given identifier.
     * @throws RuntimeException If the service is not found and cannot be auto-wired.
     */
    public function get(string $id): object
    {
        if (isset($this->serviceDefinitions[$id])) {
            return $this->resolveRegisteredService($id, allowNull: false);
        }

        if (\class_exists($id)) {
            // The DEFINITION stays a factory, not the instance: see
            // resolveRegisteredService() for why the two maps must not be merged.
            $this->serviceDefinitions[$id] = fn() => $this->build($id);

            return $this->resolveRegisteredService($id, allowNull: false);
        }

        throw new RuntimeException("Service not found: $id");
    }

    /**
     * Try to get a service instance from the context.
     *
     * If the service is registered as a callable, it will be invoked lazily
     * once and the returned object will be cached. If the service is not
     * registered but the identifier is a class name, it will attempt to
     * auto-wire and instantiate it. Returns null if the service is not found,
     * or if a registered factory currently resolves to null.
     *
     * @template T of object
     * @param class-string<T> $id The identifier of the service to retrieve.
     * @return T|null The service instance associated with the given identifier, or null if not found.
     */
    public function tryGet(string $id): ?object
    {
        // A registered factory that currently resolves to null must stay null.
        if (isset($this->serviceDefinitions[$id])) {
            return $this->resolveRegisteredService($id, allowNull: true);
        }

        if (\class_exists($id)) {
            $this->serviceDefinitions[$id] = fn() => $this->build($id);

            return $this->resolveRegisteredService($id, allowNull: true);
        }

        return null;
    }

    /**
     * Get a registered service instance if it exists, or null if it does not.
     *
     * Registered factories are resolved lazily. This method does not attempt
     * to auto-wire or instantiate classes that have not been registered
     * explicitly.
     *
     * @template T of object
     * @param class-string<T> $id The identifier of the service to retrieve.
     * @return T|null The service instance associated with the given identifier, or null if not found.
     */
    public function getOrNull(string $id): ?object
    {
        return $this->resolveRegisteredService($id, allowNull: true);
    }

    /**
     * Get the service instance if it has already been created. Does not attempt to resolve or build the service.
     *
     * @param string $id The identifier of the service to retrieve.
     * @return ?object The service instance if it exists, or null otherwise.
     */
    public function resolved(string $id): ?object
    {
        return $this->serviceInstances[$id] ?? null;
    }

    /**
     * Resolve a service definition once and cache its instance.
     *
     * Definitions store class strings or factories; instances store resolved objects.
     * Keeping them separate lets invalidation rebuild services from their original
     * definitions. Returns null or throws when the service is missing, depending on
     * `$allowNull`.
     *
     * @param string $id The identifier of the service to resolve.
     * @param bool $allowNull Whether to allow null return if the service is not found.
     * @return object|null The resolved service instance, or null if not found and $allowNull is true.
     * @throws RuntimeException If the service is not found and $allowNull is false.
     */
    protected function resolveRegisteredService(string $id, bool $allowNull): ?object
    {
        if (isset($this->serviceInstances[$id])) {
            return $this->serviceInstances[$id];
        }

        $definition = $this->serviceDefinitions[$id] ?? null;

        if ($definition === null) {
            return null;
        }

        if (\is_callable($definition)) {
            $service = $definition();

            if ($service === null) {
                if ($allowNull) {
                    return null;
                }

                throw new RuntimeException("Service factory for $id did not return an object");
            }

            if (!\is_object($service)) {
                throw new RuntimeException("Service factory for $id did not return an object");
            }

            return $this->serviceInstances[$id] = $service;
        }

        if (\is_string($definition) && \class_exists($definition)) {
            return $this->serviceInstances[$id] = $this->build($definition);
        }

        return $this->serviceInstances[$id] = $definition;
    }

    protected function build(string $class): object
    {
        $ref = new \ReflectionClass($class);

        // AOP fast path: if no interceptors registered, instantiate directly.
        // There is no per-context switch to check here: registering an interceptor
        // is the only thing that turns proxying on, and an unregistered map means
        // no class needs a proxy.
        if ($this->interceptors === []) {
            return $this->instantiate($ref, $class);
        }

        // AOP fast path: if class does not implement Advised with matching
        // methods, instantiate directly — zero proxy overhead.
        if (!$this->hasAdvisedMethods($ref)) {
            return $this->instantiate($ref, $class);
        }

        // Build the proxy class and instantiate it directly.
        // The proxy extends the target class, so constructor DI works
        // the same way — the proxy IS the instance.
        $proxyClass = $this->proxyFactory()->buildProxyClass($ref);

        if ($proxyClass === null) {
            return $this->instantiate($ref, $class);
        }

        return $this->instantiate(new \ReflectionClass($proxyClass), $proxyClass);
    }

    /**
     * Instantiate a class, resolving constructor dependencies via DI.
     */
    private function instantiate(\ReflectionClass $ref, string $class): object
    {
        if (!$ref->getConstructor()) {
            return new $class();
        }
        return $this->instantiateWithDeps($ref, $class);
    }

    /**
     * Instantiate a class with constructor dependencies resolved via DI.
     */
    private function instantiateWithDeps(\ReflectionClass $ref, string $class): object
    {

        $args = [];

        foreach ($ref->getConstructor()->getParameters() as $param) {

            $typeObj = $param->getType();
            $types   = [];

            // Extract all possible types (Named, Union, Intersection)
            if ($typeObj instanceof \ReflectionNamedType) {
                $types[] = $typeObj->getName();
            } elseif ($typeObj instanceof \ReflectionUnionType) {
                foreach ($typeObj->getTypes() as $t) {
                    if ($t instanceof \ReflectionNamedType) {
                        $types[] = $t->getName();
                    }
                }
            } else {
                throw new RuntimeException(
                    "Unsupported parameter type for \${$param->getName()} in $class constructor"
                );
            }

            // Try to resolve via DI (AppContext)
            foreach ($types as $t) {

                // If service is registered
                if ($this->has($t)) {
                    $service = $this->getOrNull($t);
                    if ($service !== null) {
                        $args[] = $service;
                        continue 2; // next parameter
                    }

                    continue;
                }

                // If class exists -> auto-wire
                if (class_exists($t)) {
                    $args[] = $this->get($t);
                    continue 2;
                }

                // Built-in types (int, string, etc.) are not supported here
            }

            // Default value
            if ($param->isDefaultValueAvailable()) {
                $args[] = $param->getDefaultValue();
                continue;
            }

            // Nullable
            if ($param->allowsNull()) {
                $args[] = null;
                continue;
            }

            throw new Exception(
                "Cannot resolve constructor parameter \${$param->getName()} for $class"
            );
        }

        return new $class(...$args);
    }
}
