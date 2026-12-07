<?php

namespace Azera\Tests\Mvc;

use Azera\AppContext;
use Azera\Core\Controller;
use Azera\Core\Dispatcher;
use Azera\Core\Router;
use Azera\Http\Response;
use PHPUnit\Framework\TestCase;

/**
 * Context groups: per-route wiring that activates only when a route needs it.
 *
 * The contract has two halves that must not drift:
 *
 *  - the ROUTER records which groups a route requires, as data, so the
 *    requirement survives the route cache and a resident worker;
 *  - the DISPATCHER runs each activator at most once per request, before the
 *    controller is resolved.
 *
 * The tests below are deliberately paired with the failure they prevent: an
 * activator that never runs (missing wiring), one that runs twice (double
 * registration), and one that runs for a route that did not ask for it (the
 * whole point of the feature).
 */
class CTContextProbe
{
    /** @var list<string> Activators in the order they ran. */
    public static array $ran = [];

    public static function reset(): void
    {
        self::$ran = [];
    }
}

class CTProbeController extends Controller
{
    public function plain()
    {
        return Response::text('plain');
    }
}

final class DispatcherContextTest extends TestCase
{
    private AppContext $ctx;
    private Router $router;
    private Dispatcher $dispatcher;

    protected function setUp(): void
    {
        CTContextProbe::reset();

        $this->ctx        = new AppContext();
        $this->router     = new Router();
        $this->dispatcher = new Dispatcher($this->ctx);
        $this->dispatcher->setBaseNamespace('Azera\Tests\Mvc');

        $this->router->controller(CTProbeController::class, function (Router $r): void {
            $r->get('/plain', '::plain');

            $r->context('alpha', function (Router $r): void {
                $r->get('/alpha', '::plain');
            });

            $r->context('beta', function (Router $r): void {
                $r->get('/beta', '::plain');
            });

            // Two groups on one route: both must run, once each.
            $r->context('alpha', function (Router $r): void {
                $r->context('beta', function (Router $r): void {
                    $r->get('/both', '::plain');
                });
            });
        });
    }

    private function defineGroups(): void
    {
        // One registration, one place. The router records which routes need a group;
        // only the dispatcher holds the activator and runs it.
        $this->dispatcher->defineContextGroup('alpha', function (AppContext $ctx): void {
            CTContextProbe::$ran[] = 'alpha';
        });
        $this->dispatcher->defineContextGroup('beta', function (AppContext $ctx): void {
            CTContextProbe::$ran[] = 'beta';
        });
    }

    private function dispatch(string $uri): string
    {
        $route = $this->router->match($uri, 'GET');
        $this->assertNotNull($route, "expected {$uri} to match");

        return $this->dispatcher->dispatch($route)->getBody();
    }

    public function testARouteWithoutContextsActivatesNothing(): void
    {
        $this->defineGroups();

        $this->assertSame('plain', $this->dispatch('/plain'));
        $this->assertSame([], CTContextProbe::$ran, 'a route that asks for no wiring pays for no wiring');
        $this->assertSame([], $this->dispatcher->activeContexts());
    }

    public function testOnlyTheMatchedRoutesContextsActivate(): void
    {
        $this->defineGroups();

        $this->dispatch('/alpha');

        $this->assertSame(['alpha'], CTContextProbe::$ran, 'beta belongs to another route');
        $this->assertSame(['alpha'], $this->dispatcher->activeContexts());
    }

    public function testEveryRequiredGroupActivatesInDeclarationOrder(): void
    {
        $this->defineGroups();

        $this->dispatch('/both');

        $this->assertSame(['alpha', 'beta'], CTContextProbe::$ran);
    }

    public function testAnActivatorRunsAtMostOncePerRequest(): void
    {
        $this->defineGroups();

        $this->dispatch('/both');
        $this->dispatch('/alpha');

        $this->assertSame(
            ['alpha', 'beta'],
            CTContextProbe::$ran,
            'the second dispatch requires alpha again and must not re-run its activator',
        );
    }

    public function testActivateAllContextsRunsEveryDeclaredGroup(): void
    {
        $this->defineGroups();

        $this->dispatcher->activateAllContexts();

        $this->assertSame(['alpha', 'beta'], CTContextProbe::$ran);
    }

    public function testAnUndeclaredContextNameIsIgnoredNotThrown(): void
    {
        // The route table still names `alpha`, but nothing defines it. A stale
        // table must not turn into a 500 on every request that matches it.
        $this->assertSame('plain', $this->dispatch('/alpha'));
        $this->assertSame([], $this->dispatcher->activeContexts());
    }

    public function testContextsAreRecordedOnTheRouteAsData(): void
    {
        $route = $this->router->match('/both', 'GET');

        $this->assertSame(['alpha', 'beta'], $route['contexts']);
    }

    public function testARepeatedContextGroupIsRecordedOnce(): void
    {
        $router = new Router();
        $router->controller(CTProbeController::class, function (Router $r): void {
            $r->context('alpha', function (Router $r): void {
                $r->context('alpha', function (Router $r): void {
                    $r->get('/dup', '::plain');
                });
            });
        });

        $this->assertSame(['alpha'], $router->match('/dup', 'GET')['contexts']);
    }

    public function testContextsSurviveAnExportImportRoundTrip(): void
    {
        $state = $this->router->exportState();

        $restored = new Router();
        $restored->restoreState($state);

        $this->assertSame(['alpha', 'beta'], $restored->match('/both', 'GET')['contexts']);
        $this->assertSame([], $restored->match('/plain', 'GET')['contexts']);
    }

    public function testTheContextStackIsRestoredAfterAScopedGroup(): void
    {
        $router = new Router();
        $router->controller(CTProbeController::class, function (Router $r): void {
            $r->context('alpha', function (Router $r): void {
                $r->get('/inside', '::plain');
            });

            // Registered after the scoped group closed: must carry no contexts.
            $r->get('/after', '::plain');
        });

        $this->assertSame(['alpha'], $router->match('/inside', 'GET')['contexts']);
        $this->assertSame([], $router->match('/after', 'GET')['contexts']);
    }

    public function testAnUnscopedContextAppliesToFollowingRoutes(): void
    {
        $router = new Router();
        $router->controller(CTProbeController::class, function (Router $r): void {
            $r->context('alpha');
            $r->get('/sticky', '::plain');
        });

        $this->assertSame(['alpha'], $router->match('/sticky', 'GET')['contexts']);
    }

    public function testCachedRefusesToStartInsideAContextGroup(): void
    {
        $router = new Router();

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageMatches('/context/');

        $router->context('alpha', function (Router $r): void {
            $r->cached(__FILE__, function (Router $r): void {
                $r->get('/x', '::plain');
            });
        });
    }

    public function testAThrowingActivatorIsNotLeftMarkedActive(): void
    {
        // A resident worker catches a per-request failure and keeps serving. If the
        // re-entry flag survived the throw, the context would be skipped for the rest
        // of the process's life -- a permanent, silent wiring failure.
        $attempts = 0;

        $this->dispatcher->defineContextGroup('flaky', function (AppContext $ctx) use (&$attempts): void {
            $attempts++;

            throw new \RuntimeException('activator failed');
        });

        try {
            $this->dispatcher->activateContexts(['flaky']);
            self::fail('the activator exception must propagate');
        } catch (\RuntimeException) {
            // expected
        }

        self::assertSame([], $this->dispatcher->activeContexts(), 'a failed activation must not stay marked active');

        try {
            $this->dispatcher->activateContexts(['flaky']);
        } catch (\RuntimeException) {
            // expected again
        }

        self::assertSame(2, $attempts, 'the second attempt must run the activator, not skip it');
    }

    public function testARestoredTableMissingAKeyFallsBackToTheCheckedLoop(): void
    {
        // The fast path is selected by key COUNT plus a presence check. A table of the
        // right size with one key removed must not enter it and read an undefined
        // index -- that is the case the checked loop exists for.
        $route  = $this->router->match('/both', 'GET');
        self::assertSame(['alpha', 'beta'], $route['contexts']);

        $state = $this->router->exportState();
        self::assertCount(11, $state, 'exportState() without the envelope');

        // Right count (11), but `namedRoutes` is gone and __cache is present, so the
        // size test alone would have admitted it.
        unset($state['namedRoutes']);
        $state['__cache'] = ['version' => 3, 'compiled' => time(), 'files' => []];

        $restored = new Router();
        $restored->restoreState($state);   // must not emit an "Undefined array key" warning or throw

        // The present keys are still applied: this is the checked loop doing its job,
        // not the fast path reading an index that is not there.
        self::assertSame(['alpha', 'beta'], $restored->match('/both', 'GET')['contexts']);
        self::assertSame([], $restored->exportState()['namedRoutes'], 'the missing key fell back to its default');
    }
}
