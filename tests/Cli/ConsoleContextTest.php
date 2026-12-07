<?php

namespace Azera\Tests\Cli;

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/ContextProbeTask.php';

use Azera\AppContext;
use Azera\Cli\Console;
use Azera\Core\Dispatcher;
use Azera\Core\Router;
use PHPUnit\Framework\TestCase;
use Psr\SimpleCache\CacheInterface;

/**
 * `--context` on the command line.
 *
 * A console never matches a route, so the per-route activation a web request relies
 * on never runs. Without a console-side equivalent a task sees an unwired container,
 * and only part of that failure is loud:
 *
 *   - `LoggerInterface` → `NullLogger`, `CacheInterface` → `NullCache` (silent);
 *   - `DatabaseManager::getOrDefault()` → "No Database configured";
 *   - `ViewEngine::render()` → "Template not found", blaming the template for a
 *     missing `setViewPath()`.
 *
 * These tests pin the three behaviours that keep it from happening quietly: the
 * default is everything, a selection is honoured, and a bad selection is an error.
 */
final class ConsoleContextTest extends TestCase
{
    private function consoleWithGroups(): Console
    {
        ContextProbeTask::reset();

        // Fresh context per test: AppContext is a singleton, so a definition
        // registered by one test would otherwise be visible to the next and make
        // "not activated" indistinguishable from "activated by the previous test".
        AppContext::reset();
        $ctx = AppContext::instance();

        // A fresh Dispatcher per test, so `activeContexts` starts empty and one test
        // cannot leak activation into the next. It is bound on the context because
        // `Task::context()` and the activation path both read it from there.
        $dispatcher = new Dispatcher($ctx);
        $ctx->set(Dispatcher::class, $dispatcher);
        $ctx->set(Router::class, new Router());

        $dispatcher->defineContextGroup('cache', static function (AppContext $c): void {
            $c->setLazy(CacheInterface::class, static fn(): CacheInterface => new \Azera\Cache\ArrayCache());
        });
        $dispatcher->defineContextGroup('second', static function (AppContext $c): void {
            $c->setLazy('ctx.second', static fn(): object => new \stdClass());
        });

        $console = new Console('azera');
        $console->addTaskPath(__DIR__, false);

        return $console;
    }

    public function testNoFlagActivatesEveryGroup(): void
    {
        $console = $this->consoleWithGroups();
        $console->process(['context-probe:run']);

        self::assertSame(['cache', 'second'], ContextProbeTask::$saw['active'], 'the default is everything, not nothing');
        self::assertSame(['cache', 'second'], $console->activatedContexts());
        self::assertSame(
            \Azera\Cache\ArrayCache::class,
            ContextProbeTask::$saw['cache'],
            'a task must see the real cache, not NullCache',
        );
    }

    public function testASelectionActivatesOnlyThoseGroups(): void
    {
        $console = $this->consoleWithGroups();
        $console->process(['context-probe:run', '--context=cache']);

        self::assertSame(['cache'], ContextProbeTask::$saw['active']);
        self::assertSame(\Azera\Cache\ArrayCache::class, ContextProbeTask::$saw['cache']);
    }

    public function testNotSelectingCacheLeavesTheNullImplementation(): void
    {
        // The point of narrowing, and the reason the default must be "everything":
        // a task that did not ask for the cache gets the documented null object.
        $console = $this->consoleWithGroups();
        $console->process(['context-probe:run', '--context=second']);

        self::assertSame(['second'], ContextProbeTask::$saw['active']);
        self::assertSame(\Azera\Cache\NullCache::class, ContextProbeTask::$saw['cache']);
    }

    public function testAnUnknownGroupIsAnErrorNotASilentSkip(): void
    {
        $console = $this->consoleWithGroups();
        $console->process(['context-probe:run', '--context=nope']);

        self::assertSame([], $console->activatedContexts(), 'an unknown name must activate nothing');
        self::assertFalse(ContextProbeTask::$saw['ran'], 'and the command must stop before the task runs');
        self::assertSame(1, $console->getExitCode(), 'a refused command must not exit 0');
    }

    public function testAContextFlagWithoutAValueIsRejected(): void
    {
        $console = $this->consoleWithGroups();
        $console->process(['context-probe:run', '--context']);

        self::assertSame([], $console->activatedContexts());
        self::assertFalse(ContextProbeTask::$saw['ran'], 'a valueless --context must not be read as "all"');
        self::assertSame(1, $console->getExitCode(), 'a refused command must not exit 0');
    }

    public function testWhitespaceAndEmptyEntriesAreTolerated(): void
    {
        $console = $this->consoleWithGroups();
        $console->process(['context-probe:run', '--context= cache , ']);

        self::assertSame(['cache'], ContextProbeTask::$saw['active']);
    }
}
