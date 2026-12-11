<?php
namespace Azera\Tests\Mvc;

require_once __DIR__ . '/../../vendor/autoload.php';

use Azera\AppContext;
use Azera\Core\Controller;
use Azera\Core\Dispatcher;
use Azera\Core\MiddlewareInterface;
use Azera\Http\Response;
use PHPUnit\Framework\TestCase;

// --- Fixtures (top-level declarations) ---

/**
 * Appends its tag to the response, so a test can tell which middleware ran.
 */
class PCacheTaggingMiddleware implements MiddlewareInterface
{
    public function __construct(private readonly string $tag)
    {
    }

    public function process(AppContext $context, callable $next): ?Response
    {
        $response = $next();
        if ($response instanceof Response) {
            $response->write($this->tag);
        }

        return $response;
    }
}

class PCacheActionController extends Controller
{
    public function actAction()
    {
        return 'core';
    }
}

class PCacheOtherActionController extends Controller
{
    public function actAction()
    {
        return 'other';
    }
}

class PCacheDynamicController extends Controller
{
    public function showAction()
    {
        return 'show';
    }
}

class DispatcherPipelineCacheTest extends TestCase
{
    protected function setUp(): void
    {
        AppContext::setInstance(new AppContext());
    }

    private function body(Response $response): string
    {
        $property = new \ReflectionProperty($response, 'body');

        return $property->getValue($response);
    }

    private function dispatcher(): Dispatcher
    {
        $dispatcher = new Dispatcher();
        $dispatcher->setBaseNamespace('\\Azera\\Tests\\Mvc');

        return $dispatcher;
    }

    /**
     * The route shape Router::parseHandler() produces, plus optional route vars.
     *
     * @return array<string, mixed>
     */
    private function route(string $controllerClass, string $action, array $groups = [], array $vars = []): array
    {
        $separator = strrpos($controllerClass, '\\');
        $namespace = $separator === false ? '' : substr($controllerClass, 0, $separator);

        return [
            'vars'     => $vars,
            'override' => [
                'namespace'  => $namespace,
                'controller' => $separator === false ? $controllerClass : substr($controllerClass, $separator + 1),
                'action'     => $action,
            ],
            'groups'   => $groups,
        ];
    }

    private function cachedKeys(Dispatcher $dispatcher): array
    {
        $property = new \ReflectionProperty($dispatcher, 'outerPipelineCache');

        return array_keys($property->getValue($dispatcher));
    }

    public function testAStaticRouteIsCachedAndStillRunsItsMiddleware(): void
    {
        $dispatcher = $this->dispatcher();
        $dispatcher->addMiddleware(new PCacheTaggingMiddleware('-G'));

        $route = $this->route(PCacheActionController::class, 'actAction');

        // Three dispatches through the same route: the chain is built once, and the
        // middleware still runs on every request.
        for ($i = 0; $i < 3; $i++) {
            $this->assertSame('core-G', $this->body($dispatcher->dispatch($route)));
        }

        $this->assertCount(1, $this->cachedKeys($dispatcher), 'one chain, reused for the same route');
    }

    public function testEachRouteGetsItsOwnChain(): void
    {
        $dispatcher = $this->dispatcher();
        $dispatcher->addMiddleware(new PCacheTaggingMiddleware('-G'));

        $dispatcher->dispatch($this->route(PCacheActionController::class, 'actAction'));
        $dispatcher->dispatch($this->route(PCacheOtherActionController::class, 'actAction'));

        $this->assertCount(2, $this->cachedKeys($dispatcher), 'the key must include the controller class');
    }

    public function testGroupMembershipIsPartOfTheKey(): void
    {
        $dispatcher = $this->dispatcher();
        $dispatcher->defineMiddlewareGroup('tag', [[PCacheTaggingMiddleware::class, ['-group']]]);

        $bare    = $this->route(PCacheActionController::class, 'actAction');
        $grouped = $this->route(PCacheActionController::class, 'actAction', ['tag']);

        // Same controller and action, different groups: these must not share a chain,
        // or the grouped route would lose its middleware.
        $this->assertSame('core', $this->body($dispatcher->dispatch($bare)));
        $this->assertSame('core-group', $this->body($dispatcher->dispatch($grouped)));
        $this->assertSame('core', $this->body($dispatcher->dispatch($bare)));
    }

    public function testRedefiningAGroupInvalidatesBuiltChains(): void
    {
        $dispatcher = $this->dispatcher();
        $dispatcher->defineMiddlewareGroup('tag', [[PCacheTaggingMiddleware::class, ['-one']]]);
        $route = $this->route(PCacheActionController::class, 'actAction', ['tag']);

        $this->assertSame('core-one', $this->body($dispatcher->dispatch($route)));

        // A chain cached before this point holds the OLD group list. Reusing it would
        // be a silent behaviour change, which is the one failure a chain cache must
        // not have.
        $dispatcher->defineMiddlewareGroup('tag', [[PCacheTaggingMiddleware::class, ['-two']]]);

        $this->assertSame('core-two', $this->body($dispatcher->dispatch($route)));
    }

    public function testAddingGlobalMiddlewareInvalidatesBuiltChains(): void
    {
        $dispatcher = $this->dispatcher();
        $route = $this->route(PCacheActionController::class, 'actAction');

        $this->assertSame('core', $this->body($dispatcher->dispatch($route)));

        // Registered at boot in a real app, but a cache keyed on the route alone
        // would keep serving the chain that predates it.
        $dispatcher->addMiddleware(new PCacheTaggingMiddleware('-late'));

        $this->assertSame('core-late', $this->body($dispatcher->dispatch($route)));
    }

    public function testDynamicRoutesAreNotCached(): void
    {
        $dispatcher = $this->dispatcher();
        $dispatcher->addMiddleware(new PCacheTaggingMiddleware('-G'));

        foreach ([['id' => '1'], ['id' => '2'], ['id' => '3']] as $vars) {
            $response = $dispatcher->dispatch(
                $this->route(PCacheDynamicController::class, 'showAction', [], $vars)
            );
            $this->assertSame('show-G', $this->body($response));
        }

        // A per-URL cache in a long-lived worker is an unbounded map. The vars are
        // captured by the core handler, so the variable route must keep building.
        $this->assertSame([], $this->cachedKeys($dispatcher), 'a route with vars must not be cached');
    }
}
