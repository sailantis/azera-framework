<?php

namespace Azera\Tests;

require_once __DIR__ . '/../vendor/autoload.php';

use Azera\AppContext;
use Azera\Log\NullLogger;
use Psr\Log\LoggerInterface;
use Azera\Event\NullEventDispatcher;
use Psr\EventDispatcher\EventDispatcherInterface;
use Azera\Event\EventDispatcher;
use Azera\Cache\NullCache;
use Azera\Cache\ArrayCache;
use Psr\SimpleCache\CacheInterface;
use Azera\Queue\QueueInterface;
use Azera\Queue\SyncQueue;
use Azera\Config\Config;
use PHPUnit\Framework\TestCase;

class ScopeProbeController extends \Azera\Core\Controller
{
    public int $requestCounter = 0;
}

class AppContextAccessorsTest extends TestCase
{
    protected function setUp(): void
    {
        // Reset the singleton for each test
        AppContext::setInstance(new AppContext());
    }

    public function testLoggerReturnsNullLoggerByDefault(): void
    {
        $ctx = AppContext::instance();
        $this->assertInstanceOf(NullLogger::class, $ctx->logger());
    }

    public function testLoggerReturnsRegisteredLogger(): void
    {
        $ctx    = AppContext::instance();
        $logger = new class implements LoggerInterface
        {
            public function emergency(string|\Stringable $m, array $c = []): void {}
            public function alert(string|\Stringable $m, array $c = []): void {}
            public function critical(string|\Stringable $m, array $c = []): void {}
            public function error(string|\Stringable $m, array $c = []): void {}
            public function warning(string|\Stringable $m, array $c = []): void {}
            public function notice(string|\Stringable $m, array $c = []): void {}
            public function info(string|\Stringable $m, array $c = []): void {}
            public function debug(string|\Stringable $m, array $c = []): void {}
            public function log($l, string|\Stringable $m, array $c = []): void {}
        };

        $ctx->set(LoggerInterface::class, $logger);
        $this->assertSame($logger, $ctx->logger());
    }

    public function testLoggerIsCached(): void
    {
        $ctx = AppContext::instance();
        $this->assertSame($ctx->logger(), $ctx->logger());
    }

    public function testEventsReturnsNullDispatcherByDefault(): void
    {
        $ctx = AppContext::instance();
        $this->assertInstanceOf(NullEventDispatcher::class, $ctx->events());
    }

    public function testEventsReturnsRegisteredDispatcher(): void
    {
        $ctx        = AppContext::instance();
        $dispatcher = new EventDispatcher();

        $ctx->set(EventDispatcherInterface::class, $dispatcher);
        $this->assertSame($dispatcher, $ctx->events());
    }

    public function testEventsIsCached(): void
    {
        $ctx = AppContext::instance();
        $this->assertSame($ctx->events(), $ctx->events());
    }

    public function testCacheReturnsNullCacheByDefault(): void
    {
        $ctx = AppContext::instance();
        $this->assertInstanceOf(NullCache::class, $ctx->cache());
    }

    public function testCacheReturnsRegisteredCache(): void
    {
        $ctx   = AppContext::instance();
        $cache = new ArrayCache();

        $ctx->set(CacheInterface::class, $cache);
        $this->assertSame($cache, $ctx->cache());
    }

    public function testCacheIsCached(): void
    {
        $ctx = AppContext::instance();
        $this->assertSame($ctx->cache(), $ctx->cache());
    }

    public function testQueueThrowsWhenNotRegistered(): void
    {
        $ctx = AppContext::instance();
        $this->expectException(\LogicException::class);
        $ctx->queue();
    }

    public function testQueueReturnsRegisteredQueue(): void
    {
        $ctx   = AppContext::instance();
        $queue = new SyncQueue();

        $ctx->set(QueueInterface::class, $queue);
        $this->assertSame($queue, $ctx->queue());
    }

    public function testQueueIsCached(): void
    {
        $ctx   = AppContext::instance();
        $queue = new SyncQueue();
        $ctx->set(QueueInterface::class, $queue);

        $this->assertSame($ctx->queue(), $ctx->queue());
    }

    public function testConfigReturnsConfigByDefault(): void
    {
        $ctx = AppContext::instance();
        $this->assertInstanceOf(Config::class, $ctx->config());
    }

    public function testConfigReturnsRegisteredConfig(): void
    {
        $ctx    = AppContext::instance();
        $config = new Config(['app' => ['name' => 'test']]);

        $ctx->set(Config::class, $config);
        $this->assertSame($config, $ctx->config());
        $this->assertSame('test', $ctx->config()->get('app.name'));
    }

    public function testConfigIsCached(): void
    {
        $ctx = AppContext::instance();
        $this->assertSame($ctx->config(), $ctx->config());
    }

    public function testClearRequestScopeResetsBuiltInRequestScopedState(): void
    {
        $ctx = AppContext::instance();

        // Prime per-request services so they exist.
        $requestBefore = $ctx->request();
        $cookiesBefore = $ctx->cookies();
        $ctx->setRoute(new \Azera\Core\ResolvedRoute('App', 'Index', 'index', [], [], [], []));

        $ctx->clearRequestScope();

        // Built-in request-scoped accessors lazily create fresh instances.
        $this->assertNotSame($requestBefore, $ctx->request());
        $this->assertNotSame($cookiesBefore, $ctx->cookies());
        $this->assertNull($ctx->route());
    }

    public function testClearRequestScopeFlushesRequestScopedServices(): void
    {
        $ctx = AppContext::instance();
        $svc = new class implements \Azera\Lifecycle\RequestScoped
        {
            public int $resets = 0;

            public function resetState(): void
            {
                $this->resets++;
            }
        };

        $ctx->set($svc::class, $svc);

        $ctx->clearRequestScope();

        $this->assertSame(1, $svc->resets);
    }

    public function testClearRequestScopeKeepsPersistentInfrastructure(): void
    {
        $ctx = AppContext::instance();

        $db     = $ctx->dbManager();
        $router = $ctx->router();
        $logger = $ctx->logger();

        $ctx->clearRequestScope();

        // Persistent infrastructure is untouched.
        $this->assertSame($db, $ctx->dbManager());
        $this->assertSame($router, $ctx->router());
        $this->assertSame($logger, $ctx->logger());
    }

    public function testClearRequestScopeWipesHeapAndEntityManager(): void
    {
        $ctx = AppContext::instance();

        // Prime the heap with a tracked entity (simulates a request that
        // loaded/flushed ORM entities).
        $em     = $ctx->entityManager();
        $heap   = $ctx->heap();
        $entity = new \stdClass();
        $heap->attach($entity, new \Azera\Orm\Node(
            \Azera\Tests\Orm\Fixtures\Article::class,
            ['id' => 1],
            ['id' => 1],
            \Azera\Orm\Node::MANAGED,
        ));

        $this->assertSame(1, $heap->count());

        $ctx->clearRequestScope();

        // Identity state is wiped in place — the same heap/EM instances stay
        // registered (persistent-worker contract: handles survive, state dies).
        $this->assertSame(0, $heap->count());
        $this->assertSame([], $heap->all());
        $this->assertSame($em, $ctx->entityManager());
        $this->assertSame($heap, $ctx->heap());
    }

    public function testClearRequestScopeDropsCachedControllers(): void
    {
        $ctx        = AppContext::instance();
        $controller = $ctx->get(ScopeProbeController::class);

        $this->assertSame($controller, $ctx->get(ScopeProbeController::class));

        $ctx->clearRequestScope();

        $this->assertNotSame($controller, $ctx->get(ScopeProbeController::class));
    }

    public function testClearRequestScopeClearsViewVariablesWithoutResolvingTheViewFactory(): void
    {
        $ctx    = AppContext::instance();
        $built  = 0;
        $engine = null;

        $ctx->setLazy(
            \Azera\Core\ViewEngine::class,
            static function () use (&$built, &$engine): \Azera\Core\ViewEngine {
                $built++;
                return $engine = new class extends \Azera\Core\ViewEngine {
                    public function render(string $view, array $vars = []): string { return ''; }
                    public function renderPartial(string $view, array $vars = []): string { return ''; }
                    public function renderLayout(string $layout, string $content, array $vars = []): string { return ''; }
                    public function peekVars(): array { return $this->vars; }
                };
            }
        );

        $ctx->clearRequestScope();

        $this->assertSame(0, $built, 'clearRequestScope must not resolve the lazy view factory');

        $view = $ctx->view();
        $view->setVar('page', 'stale');

        $ctx->clearRequestScope();

        $this->assertSame(1, $built);
        $this->assertSame($view, $ctx->view());
        $this->assertSame([], $engine->peekVars());
    }

    /**
     * `setLazy()` holds a factory, not an instance, and resolves it once.
     *
     * Boot runs once per request under FPM, so the point of the method is that
     * nothing is constructed until the service is actually used. It must still
     * memoise, or a route that resolves the same service twice would get two.
     */
    public function testSetLazyDefersConstructionUntilFirstUse(): void
    {
        $ctx     = AppContext::instance();
        $built   = 0;
        $factory = static function () use (&$built): object {
            $built++;

            return new \stdClass();
        };

        $ctx->setLazy('lazy.service', $factory);

        $this->assertSame(0, $built, 'registering must not invoke the factory');

        $first = $ctx->get('lazy.service');

        $this->assertSame(1, $built);
        $this->assertSame($first, $ctx->get('lazy.service'), 'resolution is memoised');
        $this->assertSame(1, $built);
    }

    /**
     * One closure registered under two ids yields one instance.
     *
     * This is how an application shares a service under its concrete class and
     * its interface without eagerly constructing it.
     */
    public function testSetLazySharesOneInstanceAcrossIds(): void
    {
        $ctx     = AppContext::instance();
        $factory = static function (): object {
            static $instance = null;

            return $instance ??= new \stdClass();
        };

        $ctx->setLazy('shared.one', $factory);
        $ctx->setLazy('shared.two', $factory);

        $this->assertSame($ctx->get('shared.one'), $ctx->get('shared.two'));
    }

    /**
     * `setLazy()` replaces an already-resolved instance, so it cannot silently
     * keep serving the object registered earlier.
     */
    public function testSetLazyReplacesAResolvedInstance(): void
    {
        $ctx = AppContext::instance();
        $ctx->set('replace.me', $original = new \stdClass());

        $this->assertSame($original, $ctx->get('replace.me'));

        $ctx->setLazy('replace.me', static fn(): object => $replacement = new \stdClass());

        $resolved = $ctx->get('replace.me');

        $this->assertNotSame($original, $resolved);
    }
}