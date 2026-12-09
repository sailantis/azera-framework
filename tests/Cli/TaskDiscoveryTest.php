<?php

namespace Azera\Tests\Cli;

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/DiscoveryFixtureTask.php';

use Azera\Cli\Console;
use PHPUnit\Framework\TestCase;

/**
 * What autodiscovery registers, and what it refuses to load.
 *
 * Three properties are pinned here, each of which failed before:
 *
 *   1. A `*Task.php` file is not automatically a task. `BaseTask` is abstract
 *      and matched the filename suffix, so it was registered and `new $class()`
 *      then fataled with "Cannot instantiate abstract class".
 *
 *   2. Discovery never loads a file it merely guessed at. Seeing whether a file
 *      declares a task requires loading it, so the whole-root PSR-4 walk runs
 *      include-time code for files that are not tasks. That walk is now opt-in,
 *      and when enabled it registers only classes the autoloader already knows.
 *
 *   3. The composer cache belongs to the Console, not to the process. A second
 *      Console in the same process used to keep scanning the first project.
 *
 * The abstract and non-task fixtures live in this directory, so the "registers"
 * cases and the "does not register" cases share one discovery run.
 */
final class TaskDiscoveryTest extends TestCase
{
    private static string $tmpDir = '';

    public static function setUpBeforeClass(): void
    {
        self::$tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR
            . 'azera-discovery-' . bin2hex(random_bytes(6));
        mkdir(self::$tmpDir, 0777, true);
        mkdir(self::$tmpDir . '/app', 0777, true);

        // A second project whose PSR-4 root is elsewhere entirely, used to prove
        // the two consoles do not share a cache.
        mkdir(self::$tmpDir . '/other/app', 0777, true);

        $write = static function (string $path, string $composerNs): void {
            file_put_contents(
                $path . '/composer.json',
                json_encode(['autoload' => ['psr-4' => [$composerNs => 'app/']]], JSON_PRETTY_PRINT)
            );
        };
        $write(self::$tmpDir, 'Probe\\');
        $write(self::$tmpDir . '/other', 'Other\\');

        // A namespaced *Task.php that is not a Task. Loading it is the observable
        // side effect this suite uses to detect an unwanted require.
        $sideEffect = self::$tmpDir . '/app/SideEffectTask.php';
        file_put_contents($sideEffect, <<<'PHP'
<?php
namespace Probe;

file_put_contents(__DIR__ . '/../loaded.marker', 'loaded');

class SideEffectTask
{
}
PHP
        );
    }

    public static function tearDownAfterClass(): void
    {
        foreach (glob(self::$tmpDir . '/app/loaded.marker') ?: [] as $marker) {
            @unlink($marker);
        }
        @unlink(self::$tmpDir . '/app/loaded.marker');
        @unlink(self::$tmpDir . '/loaded.marker');
        self::removeTree(self::$tmpDir);
    }

    private static function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $entry;
            is_dir($path) ? self::removeTree($path) : @unlink($path);
        }
        @rmdir($dir);
    }

    /** A console pointed at the probe project and at this directory's fixtures. */
    private function console(): Console
    {
        $console = new Console('azera');
        $console->setComposerRoot(self::$tmpDir);
        // Fixture tasks live here; the namespaced non-task files do not.
        $console->addTaskPath(__DIR__, false);

        return $console;
    }

    private function markerPath(): string
    {
        return self::$tmpDir . '/app/loaded.marker';
    }

    /** @return array<string,string> task name => class */
    private function tasks(Console $console): array
    {
        return (new \ReflectionProperty(Console::class, 'tasks'))->getValue($console);
    }

    /** The reason this change exists: an abstract task subclass is not dispatchable. */
    public function testAnAbstractTaskSubclassIsNotRegistered(): void
    {
        $console = $this->console();
        ob_start();
        $console->process(['help']);
        ob_end_clean();
        $tasks = $this->tasks($console);

        self::assertArrayHasKey('discovery-fixture', $tasks, 'a concrete task must still register');
        self::assertArrayNotHasKey('abstract-fixture', $tasks, 'an abstract Task subclass must not be registered');
    }

    /**
     * Dispatching an abstract task must not fatal.
     *
     * Before the fix the class was registered, so `new $class()` threw
     * "Cannot instantiate abstract class". A missing task is reported on
     * stderr instead, which is the same outcome as any unknown name.
     */
    public function testDispatchingAnAbstractTaskDoesNotFatal(): void
    {
        $this->expectNotToPerformAssertions();

        $this->console()->process(['abstract-fixture']);
    }

    /** Namespaces are the contract, so the whole-root walk is off by default. */
    public function testThePsr4RootWalkIsOffByDefault(): void
    {
        $console = new Console('azera');

        self::assertFalse($console->scansPsr4Roots());
    }

    /**
     * The opted-in walk must not fetch a guessed file itself.
     *
     * `$requireFile = false` stops discovery from calling `require_once` on a
     * filename match. It cannot stop an autoloader the project already
     * registered, though: `class_exists()` consults the autoloader, so a class
     * that IS reachable by PSR-4 gets loaded either way. That residue is the
     * reason the walk is opt-in.
     */
    public function testTheOptedInWalkDoesNotFetchAFileNoAutoloaderCanReach(): void
    {
        @unlink($this->markerPath());
        $sideEffect = realpath(self::$tmpDir . '/app/SideEffectTask.php');
        self::assertIsString($sideEffect, 'fixture file must exist');

        $console = new Console('azera');
        $console->setComposerRoot(self::$tmpDir);
        $console->setScanPsr4Roots();
        ob_start();
        $console->process(['help']);
        ob_end_clean();

        self::assertFileDoesNotExist(
            $this->markerPath(),
            'discovery must not require a file it found by filename alone'
        );
        self::assertNotContains(
            $sideEffect,
            array_map('realpath', get_included_files()),
            'the file must not be in the include graph at all'
        );
        self::assertArrayNotHasKey(
            'side-effect',
            $this->tasks($console),
            'a namespaced *Task.php that declares no task must not register'
        );
    }

    /**
     * Known limitation, pinned so nobody re-claims the stronger property.
     *
     * With a project autoloader in place, `class_exists()` loads a matching file
     * even when discovery never calls `require_once`. Deciding whether a file
     * declares a task without executing it needs source parsing, which discovery
     * does not do; the opt-in flag is what keeps this off the default path.
     */
    public function testTheOptedInWalkStillLoadsThroughAProjectAutoloader(): void
    {
        @unlink($this->markerPath());
        $sideEffect = realpath(self::$tmpDir . '/app/SideEffectTask.php');
        self::assertIsString($sideEffect);

        $autoload = static function (string $class) use ($sideEffect): void {
            if ($class === 'Probe\\SideEffectTask') {
                require $sideEffect;
            }
        };
        spl_autoload_register($autoload);

        try {
            $console = new Console('azera');
            $console->setComposerRoot(self::$tmpDir);
            $console->setScanPsr4Roots();
            ob_start();
            $console->process(['help']);
            ob_end_clean();
        } finally {
            spl_autoload_unregister($autoload);
        }

        self::assertArrayNotHasKey(
            'side-effect',
            $this->tasks($console),
            'loaded through the autoloader, but still not a Task'
        );
    }

    /** The composer cache is per instance: a second console must resolve its own root. */
    public function testASecondConsoleResolvesItsOwnComposerRoot(): void
    {
        $first = new Console('azera');
        $first->setComposerRoot(self::$tmpDir);
        self::assertArrayHasKey('Probe\\', $first->readComposerPsr4());

        $second = new Console('azera');
        $second->setComposerRoot(self::$tmpDir . '/other');

        $map = array_values($second->readComposerPsr4());
        self::assertCount(1, $map);
        $normalize = static fn(string $path): string
            => rtrim(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $path), DIRECTORY_SEPARATOR);
        self::assertSame(
            $normalize(self::$tmpDir . '/other/app'),
            $normalize($map[0]),
            'the second console must read its own composer.json, not the first console\'s'
        );
        self::assertSame(self::$tmpDir . '/other', $second->findComposerRoot());
    }

    /** Re-pointing an existing console must discard the map it already read. */
    public function testSetComposerRootInvalidatesTheCachedMap(): void
    {
        $console = new Console('azera');
        $console->setComposerRoot(self::$tmpDir);
        self::assertArrayHasKey('Probe\\', $console->readComposerPsr4());

        $console->setComposerRoot(self::$tmpDir . '/other');

        self::assertArrayNotHasKey('Probe\\', $console->readComposerPsr4());
        self::assertArrayHasKey('Other\\', $console->readComposerPsr4());
    }
}
