<?php

namespace Azera\Tests\Cli;

use Azera\AppContext;
use Azera\Cli\Console;
use Azera\Core\ViewEngine;
use Azera\Tests\Cli\Fixture\FakeWarmupEngine;
use Azera\Tests\Cli\Fixture\FakeWarmupLoader;
use PHPUnit\Framework\TestCase;

/**
 * `views:compile` is a deploy step, so its contract is the **exit code** plus what
 * it leaves on disk. `views:list` only reports what a compile would cover.
 *
 * Two kinds of test here:
 *  - in-process, for behaviour that returns or mutates state (which action ran,
 *    whether a compile was attempted, the cache path chosen);
 *  - subprocess, for the JSON stream, because `--json` writes to the real STDOUT
 *    (so it can be piped) and an output buffer cannot capture that.
 *
 * The compilation itself lives in clarity-engine and is tested there; pinning it
 * again here would duplicate that suite against a moving dependency.
 */
final class ViewsTaskTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = \sys_get_temp_dir() . \DIRECTORY_SEPARATOR . 'azera_views_task_' . \getmypid() . '_' . \uniqid();
        \mkdir($this->dir, 0777, true);
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->dir);
        AppContext::setInstance(new AppContext());
    }

    /**
     * Dispatch a command with output buffered internally.
     *
     * The console writes to the real streams, so each dispatch is wrapped in its
     * own buffer and discarded — the tests assert on state (exit code, cache path,
     * whether warmup ran), never on text, except where a list needs to prove it
     * listed something.
     *
     * @param list<string> $argv
     */
    private function dispatch(Console $console, array $argv): string
    {
        \ob_start();
        try {
            $console->process($argv);
        } finally {
            $output = (string) \ob_get_clean();
        }

        return $output;
    }

    private function consoleFor(array $templates, bool $failing = false, ?FakeWarmupEngine &$engine = null): Console
    {
        $engine  = new FakeWarmupEngine($this->dir . '/cache', new FakeWarmupLoader($templates), $failing);
        AppContext::setInstance($this->contextWith($engine));

        return new Console('azera');
    }

    private function contextWith(ViewEngine $engine): AppContext
    {
        $context = new AppContext();
        $context->setView($engine);

        return $context;
    }

    public function testCompileRunsTheEngineWarmupAndExitsZero(): void
    {
        $console = $this->consoleFor(['home' => 'a'], false, $engine);

        $this->dispatch($console, ['views:compile']);

        self::assertTrue($engine->warmed, 'the task must drive the engine warmup API');
        self::assertSame(0, $console->getExitCode());
    }

    public function testAFailedCompileSetsExitOne(): void
    {
        $console = $this->consoleFor(['home' => 'a', 'broken' => 'b'], true);

        $this->dispatch($console, ['views:compile']);

        self::assertSame(1, $console->getExitCode(), 'a failed compile must fail the deploy');
    }

    public function testPathOptionOverridesTheCacheDirectory(): void
    {
        $custom  = $this->dir . '/custom';
        $console = $this->consoleFor(['home' => 'a'], false, $engine);

        $this->dispatch($console, ['views:compile', '--path=' . $custom]);

        self::assertSame($custom, $engine->getCachePath());
        self::assertSame(0, $console->getExitCode());
    }

    /**
     * A view engine that cannot warm must say so and exit non-zero, not fatal:
     * `views:compile` is reachable in any project, including one that swapped in a
     * different engine.
     */
    public function testAnEngineWithoutWarmupIsReportedNotFatal(): void
    {
        AppContext::setInstance($this->contextWith($this->engineWithoutWarmup()));

        $console = new Console('azera');
        $this->dispatch($console, ['views:compile']);

        self::assertSame(1, $console->getExitCode());
    }

    /**
     * `ViewEngine::setCachePath()` throws on an engine without caching; --path must
     * turn that into an error message and exit 1 rather than a stack trace.
     */
    public function testPathOnAnEngineWithoutCachingIsReportedNotFatal(): void
    {
        AppContext::setInstance($this->contextWith($this->engineWithoutWarmup()));

        $console = new Console('azera');
        $this->dispatch($console, ['views:compile', '--path=' . $this->dir . '/custom']);

        self::assertSame(1, $console->getExitCode());
    }

    // =========================================================================
    //  views:list
    // =========================================================================

    public function testListDoesNotCompile(): void
    {
        $console = $this->consoleFor(['home' => 'a'], false, $engine);

        $this->dispatch($console, ['views:list']);

        self::assertFalse($engine->warmed, 'views:list must not compile');
        self::assertSame(0, $console->getExitCode());
    }

    public function testListPrintsEveryEnumeratedTemplate(): void
    {
        $console = $this->consoleFor(['home' => 'a', 'about' => 'b'], false, $engine);

        $output = $this->dispatch($console, ['views:list']);

        self::assertStringContainsString('home', $output);
        self::assertStringContainsString('about', $output);
        self::assertSame(0, $console->getExitCode());
    }

    /**
     * Listing reads the loader, so it works on an engine that cannot compile.
     */
    public function testListWorksWithoutTheWarmupApi(): void
    {
        $engine = new class(new FakeWarmupLoader(['home' => 'a'])) extends ViewEngine {
            public function __construct(private FakeWarmupLoader $loader)
            {
                parent::__construct();
            }
            public function render(string $view, array $vars = []): string { return ''; }
            public function renderPartial(string $view, array $vars = []): string { return ''; }
            public function renderLayout(string $layout, string $content, array $vars = []): string { return ''; }
            public function getExtension(): string { return '.html'; }
            public function getLoader(): FakeWarmupLoader { return $this->loader; }
        };

        AppContext::setInstance($this->contextWith($engine));

        $console = new Console('azera');
        $this->dispatch($console, ['views:list']);

        self::assertSame(0, $console->getExitCode());
    }

    public function testListOnAnEngineWithoutALoaderIsReportedNotFatal(): void
    {
        AppContext::setInstance($this->contextWith($this->engineWithoutWarmup()));

        $console = new Console('azera');
        $this->dispatch($console, ['views:list']);

        self::assertSame(1, $console->getExitCode());
    }

    /**
     * An older clarity-engine ships a loader without listTemplates(); reporting that
     * beats a fatal "undefined method" from an inspection command.
     *
     * The stub deliberately does not implement TemplateLoader, because that interface
     * itself declares listTemplates() in current releases — binding the test to
     * whichever version is installed would defeat its purpose. The engine stub can
     * return it because ViewEngine has no getLoader() to narrow.
     */
    public function testListOnALoaderThatCannotEnumerateIsReportedNotFatal(): void
    {
        $loader = new class {
            public function load(string $name): ?object { return null; }
            public function getSubLoaders(): array { return []; }
        };

        $engine = new class($loader) extends ViewEngine {
            public function __construct(private object $loader)
            {
                parent::__construct();
            }
            public function render(string $view, array $vars = []): string { return ''; }
            public function renderPartial(string $view, array $vars = []): string { return ''; }
            public function renderLayout(string $layout, string $content, array $vars = []): string { return ''; }
            public function getExtension(): string { return '.html'; }
            public function getLoader(): object { return $this->loader; }
        };

        AppContext::setInstance($this->contextWith($engine));

        $console = new Console('azera');
        $this->dispatch($console, ['views:list']);

        self::assertSame(1, $console->getExitCode());
    }

    /**
     * `--path` redirects the compile cache only. Accepting it on the list action
     * would suggest it lists that directory, which it does not.
     */
    public function testPathIsRefusedByTheListAction(): void
    {
        $console = $this->consoleFor(['home' => 'a'], false, $engine);

        $this->dispatch($console, ['views:list', '--path=' . $this->dir . '/custom']);

        self::assertSame(1, $console->getExitCode());
    }

    private function engineWithoutWarmup(): ViewEngine
    {
        return new class extends ViewEngine {
            public function render(string $view, array $vars = []): string { return ''; }
            public function renderPartial(string $view, array $vars = []): string { return ''; }
            public function renderLayout(string $layout, string $content, array $vars = []): string { return ''; }
            public function getExtension(): string { return '.html'; }
        };
    }

    // =========================================================================
    //  Subprocess: the JSON stream and the real exit status
    // =========================================================================

    public function testJsonOutputIsParseableAndExitsZero(): void
    {
        [$code, $stdout] = $this->runFixture('ok', ['views:compile', '--json']);

        $decoded = \json_decode($stdout, true);

        self::assertIsArray($decoded, 'JSON output must be parseable: ' . $stdout);
        self::assertTrue($decoded['ok']);
        self::assertSame(['about', 'home'], $this->sortedKeys($decoded['written']));
        self::assertSame(0, $code);
    }

    public function testJsonOutputOfAFailureExitsOneAndCarriesTheMessage(): void
    {
        [$code, $stdout] = $this->runFixture('failing', ['views:compile', '--json']);

        $decoded = \json_decode($stdout, true);

        self::assertIsArray($decoded, 'JSON output must be parseable: ' . $stdout);
        self::assertFalse($decoded['ok']);
        self::assertArrayHasKey('broken', $decoded['failed']);
        self::assertSame(1, $code, 'the process exit status must fail the deploy');
    }

    public function testListJsonListsWithoutCompiling(): void
    {
        [$code, $stdout] = $this->runFixture('ok', ['views:list', '--json']);

        $decoded = \json_decode($stdout, true);

        self::assertIsArray($decoded, 'JSON output must be parseable: ' . $stdout);
        self::assertSame(['about', 'home'], $decoded['templates']);
        self::assertSame(0, $code);
    }

    /**
     * @param list<string> $args
     * @return array{0:int, 1:string} [exit status, stdout]
     */
    private function runFixture(string $mode, array $args): array
    {
        $runner = __DIR__ . '/Fixture/run-views-task.php';

        $command = \escapeshellarg(PHP_BINARY)
            . ' -d xdebug.mode=off '
            . \escapeshellarg($runner) . ' '
            . \escapeshellarg($mode) . ' '
            . \implode(' ', \array_map('escapeshellarg', $args));

        $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $process     = \proc_open($command, $descriptors, $pipes);

        self::assertIsResource($process, 'could not start the fixture runner');

        $stdout = (string) \stream_get_contents($pipes[1]);
        \fclose($pipes[1]);
        \fclose($pipes[2]);
        $code = \proc_close($process);

        return [$code, $stdout];
    }

    /** @return list<string> */
    private function sortedKeys(array $map): array
    {
        $keys = \array_keys($map);
        \sort($keys);

        return $keys;
    }

    private function removeTree(string $dir): void
    {
        if (!\is_dir($dir)) {
            return;
        }
        foreach (\scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . \DIRECTORY_SEPARATOR . $entry;
            \is_dir($path) ? $this->removeTree($path) : @\unlink($path);
        }
        @\rmdir($dir);
    }
}
