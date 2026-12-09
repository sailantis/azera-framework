<?php

namespace Azera\Cli\Console;

use ReflectionClass;
use Azera\Cli\Task;

/**
 * Task autodiscovery: PSR-4 resolution, composer.json walking, and
 * filesystem scanning for task classes.
 */
trait TaskDiscovery
{
    /**
     * Whether {@see self::autodiscover()} also walks every PSR-4 root in
     * composer.json, instead of only the registered namespaces.
     *
     * Off by default: the walk has to load every `*Task.php` it finds to learn
     * whether it declares a task, so it runs include-time code for files that
     * are not tasks at all. See {@see self::setScanPsr4Roots()}.
     */
    protected bool $scanPsr4Roots = false;

    /** @var array<string,string>|null PSR-4 map (namespace prefix => absolute directory), cached per instance. */
    protected ?array $psr4Map = null;

    /** @var bool Whether findComposerRoot() has already resolved for this instance. */
    protected bool $composerRootResolved = false;

    /** @var string|null Result of findComposerRoot() for this instance. */
    protected ?string $resolvedComposerRoot = null;

    /**
     * Register a namespace to search for tasks. Namespaces are resolved to directories via PSR-4 rules.
     * By default, "App\\Tasks" is registered. The framework's own built-in tasks are pre-registered
     * directly without any filesystem scan.
     */
    public function addNamespace(string $ns): void
    {
        $ns = trim($ns, '\\');
        if (!in_array($ns, $this->namespaces, true)) {
            $this->namespaces[] = $ns;
        }
    }

    /**
     * Register a directory path to search for task classes. This is in addition to any namespaces registered via addNamespace().
     * You can set $registerAutoload to true to automatically register a simple PSR-4 autoloader for this path.
     */
    public function addTaskPath(string $path, bool $registerAutoload = false): void
    {
        $path = rtrim($path, DIRECTORY_SEPARATOR);
        if (!in_array($path, $this->taskPaths, true)) {
            $this->taskPaths[] = $path;
            if ($registerAutoload) {
                $this->registerSimpleAutoload($path);
            }
        }
    }

    /**
     * Explicitly set the composer/project root directory used for PSR-4
     * resolution and task autodiscovery. When set, this takes precedence
     * over the walk-up heuristic in findComposerRoot().
     *
     * Pass the project root directory (the folder containing composer.json)
     * so that task discovery scans the project's own autoload paths instead
     * of the framework's.
     *
     * @param string|null $dir Absolute path to the project root, or null to
     *                         fall back to automatic detection.
     */
    public function setComposerRoot(?string $dir): void
    {
        $this->composerRoot = $dir;

        // The PSR-4 map and the resolved root belong to the root that produced
        // them, so pointing discovery at a different project has to discard
        // both. Without this, a second Console in the same process silently
        // keeps scanning the first project.
        $this->psr4Map               = null;
        $this->composerRootResolved = false;
        $this->resolvedComposerRoot = null;
    }

    /**
     * Also scan every PSR-4 root in composer.json during autodiscovery.
     *
     * Namespaces are the explicit contract: `App\Tasks` is registered by
     * default and {@see self::addNamespace()} covers anything else. A
     * whole-root walk finds the same files a registered namespace already
     * finds, but casts a much wider net — it matches any `*Task.php` in any
     * PSR-4 directory, including ones that are not tasks.
     *
     * Discovering whether a file declares a task requires loading it, so this
     * walk runs include-time side effects for every matching file, and a
     * syntactically valid but unrelated `*Task.php` will be executed without
     * ever being registered. Enable it only for projects whose tasks live
     * outside any declared namespace, and prefer `addNamespace()` instead.
     *
     * @param bool $enabled Whether {@see self::autodiscover()} walks all roots.
     */
    public function setScanPsr4Roots(bool $enabled = true): void
    {
        $this->scanPsr4Roots = $enabled;
    }

    /** Whether autodiscovery walks every PSR-4 root, not just registered namespaces. */
    public function scansPsr4Roots(): bool
    {
        return $this->scanPsr4Roots;
    }

    /** Autodiscover tasks in all registered namespaces and paths */
    public function autodiscover(): void
    {
        foreach ($this->namespaces as $ns) {
            $this->discoverNamespaceViaComposer($ns);
        }

        if ($this->scanPsr4Roots) {
            $this->discoverComposerNamespaces();
        }

        foreach ($this->taskPaths as $path) {
            $this->discoverPath($path);
        }
    }

    protected function discoverNamespaceViaComposer(string $ns): void
    {
        $path = $this->resolvePsr4Path($ns);
        if ($path !== null) {
            $this->discoverPath($path);
        }
    }

    protected function discoverComposerNamespaces(): void
    {
        foreach ($this->readComposerPsr4() as $dir) {
            // Recursively find every *Task.php under this PSR-4 root. The walk
            // only registers classes the autoloader already knows ($requireFile
            // = false): it guessed these files from a filename suffix, so it
            // must not be the one to load them.
            foreach ($this->scanDirectory($dir, 'Task.php') as $file) {
                $this->registerTaskFile($file, false);
            }
        }
    }

    /**
     * Return the full PSR-4 map from the nearest composer.json.
     * Result is cached for the lifetime of this Console instance and
     * invalidated by {@see self::setComposerRoot()}.
     *
     * @return array<string,string> namespace prefix => absolute directory
     */
    public function readComposerPsr4(): array
    {
        if ($this->psr4Map !== null) {
            return $this->psr4Map;
        }
        $composerDir = $this->findComposerRoot();
        if ($composerDir === null) {
            return $this->psr4Map = [];
        }
        $json   = json_decode(file_get_contents($composerDir . '/composer.json'), true);
        $raw    = $json['autoload']['psr-4'] ?? [];
        $result = [];
        foreach ($raw as $ns => $dir) {
            $result[$ns] = rtrim($composerDir . DIRECTORY_SEPARATOR . ltrim($dir, '/\\'), DIRECTORY_SEPARATOR);
        }
        return $this->psr4Map = $result;
    }

    protected function getMainScriptDirectory(): string
    {
        static $dir = null;
        if ($dir === null) {
            $dir = dirname(get_included_files()[0]);
        }
        return $dir;
    }

    /**
     * Walk up the directory tree from this file until composer.json is found.
     * Falls back to the current working directory.
     */
    public function findComposerRoot(): ?string
    {
        if ($this->composerRootResolved) {
            return $this->resolvedComposerRoot;
        }

        // An explicitly provided project root always wins. This lets a bin
        // script that already located the project (e.g. by walking up from
        // CWD) point discovery at the project's composer.json instead of the
        // framework's own.
        if ($this->composerRoot !== null && is_file($this->composerRoot . '/composer.json')) {
            return $this->rememberComposerRoot($this->composerRoot);
        }

        // Walk up from the currently executing script, which is the most likely location for composer.json in a typical project.
        $dir = $this->getMainScriptDirectory();

        while (true) {
            if (is_file($dir . '/composer.json')) {
                return $this->rememberComposerRoot($dir);
            }
            $parent = dirname($dir);
            if ($parent === $dir) {
                break;
            }
            $dir = $parent;
        }

        return $this->rememberComposerRoot(null);
    }

    /** Cache the resolved composer root for this instance and return it. */
    private function rememberComposerRoot(?string $dir): ?string
    {
        $this->composerRootResolved = true;

        return $this->resolvedComposerRoot = $dir;
    }

    /**
     * Resolve a PHP namespace to an absolute directory using the PSR-4 map.
     * Falls back to guessing a path relative to the current working directory.
     *
     * Example: "App\\Models" => "/project/src/Models"
     */
    public function resolvePsr4Path(string $namespace): ?string
    {
        $map        = $this->readComposerPsr4();
        $nsClean    = rtrim($namespace, '\\');
        $bestPrefix = null;
        $bestDir    = null;
        foreach ($map as $prefix => $dir) {
            $prefixClean = rtrim($prefix, '\\');
            if ($nsClean === $prefixClean || str_starts_with($nsClean . '\\', $prefixClean . '\\')) {
                if ($bestPrefix === null || strlen($prefixClean) > strlen($bestPrefix)) {
                    $bestPrefix = $prefixClean;
                    $bestDir    = $dir;
                }
            }
        }
        if ($bestPrefix !== null) {
            $suffix = ltrim(substr($nsClean, strlen($bestPrefix)), '\\');
            $path   = $suffix
                ? $bestDir . DIRECTORY_SEPARATOR . str_replace('\\', DIRECTORY_SEPARATOR, $suffix)
                : $bestDir;
            return is_dir($path) ? $path : null;
        }
        // Fallback: guess a path relative to the current script directory
        $guess = $this->getMainScriptDirectory() . DIRECTORY_SEPARATOR . str_replace('\\', DIRECTORY_SEPARATOR, $nsClean);
        return is_dir($guess) ? $guess : null;
    }

    /**
     * Recursively scan $dir and return sorted absolute paths to files whose
     * name ends with $suffix (default ".php").
     *
     * @return string[]
     */
    public function scanDirectory(string $dir, string $suffix = '.php'): array
    {
        if (!is_dir($dir)) {
            return [];
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)
        );
        $files = [];
        foreach ($iterator as $file) {
            /** @var \SplFileInfo $file */
            if ($file->isFile() && str_ends_with($file->getFilename(), $suffix)) {
                $files[] = $file->getRealPath();
            }
        }
        sort($files);
        return $files;
    }

    /**
     * Extract the fully-qualified class name from a PHP source file by
     * parsing its namespace declaration and the file's base name.
     */
    public function extractClassFromFile(string $file): ?string
    {
        $content = file_get_contents($file);
        if (!$content) {
            return null;
        }
        $base = basename($file, '.php');
        if (preg_match('/^\s*namespace\s+([^;]+);/m', $content, $m)) {
            return trim($m[1]) . '\\' . $base;
        }
        return null;
    }

    /**
     * Detect the PHP namespace declared in any .php file directly inside $dir.
     * Returns an empty string if none is found.
     */
    public function detectNamespace(string $dir): string
    {
        foreach (glob(rtrim($dir, '/\\') . '/*.php') ?: [] as $file) {
            $code = @file_get_contents($file);
            if ($code && preg_match('/^namespace\s+([\w\\\\]+)\s*;/m', $code, $m)) {
                return $m[1];
            }
        }
        return '';
    }

    protected function discoverPath(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }

        foreach (glob($path . DIRECTORY_SEPARATOR . '*Task.php') ?: [] as $file) {
            $this->registerTaskFile($file);
        }
    }

    /**
     * Parse the namespace and class name directly from file content, then
     * register the task if it is a valid, instantiable Task subclass. This
     * avoids any path/namespace guessing.
     *
     * @param string $file        The PHP file to inspect.
     * @param bool   $requireFile Whether to load $file when its class is not
     *                            loadable. True for namespaces and directories
     *                            the caller registered explicitly; false for
     *                            files found by a filename-based guess.
     */
    protected function registerTaskFile(string $file, bool $requireFile = true): void
    {
        $class = $this->extractClassFromFile($file);
        if (!$class) {
            return;
        }
        if ($requireFile && !class_exists($class)) {
            require_once $file;
        }
        if (!class_exists($class) || !is_subclass_of($class, Task::class)) {
            return;
        }

        // A file ending in *Task.php is not necessarily a task: `BaseTask` is
        // abstract and `Task.php` itself matches the suffix. Registering one
        // of those makes it dispatchable and then fatals on
        // `new $class()` with "Cannot instantiate abstract class".
        $ref = new ReflectionClass($class);
        if (!$ref->isInstantiable()) {
            return;
        }

        $taskName = $this->taskNameFromClass($class);
        $this->tasks[$taskName] = $class;
    }

    protected function taskNameFromClass(string $class): string
    {
        $short = (new ReflectionClass($class))->getShortName();
        $short = preg_replace('/Task$/', '', $short);
        $parts = preg_split('/(?=[A-Z])/', $short, -1, PREG_SPLIT_NO_EMPTY);
        $parts = array_map(fn($p) => strtolower($p), $parts);
        return implode('-', $parts) ?: strtolower($short);
    }

    protected function registerSimpleAutoload(string $path): void
    {
        spl_autoload_register(
            function ($class) use ($path) {
                $parts = explode('\\', $class);
                $file  = $path . DIRECTORY_SEPARATOR . end($parts) . '.php';
                if (is_file($file)) {
                    require_once $file;
                }
            }
        );
    }
}