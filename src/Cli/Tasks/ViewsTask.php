<?php

namespace Azera\Cli\Tasks;

use Azera\Cli\Task;
use Azera\Core\Engines\ClarityEngine;
use Azera\Core\ViewEngine;

/**
 * Prepare the template cache and inspect which templates the loader finds.
 *
 * Usage:
 *   views:compile   Compile every template the view loader enumerates
 *   views:list      List every template the view loader enumerates
 *
 * Compile during deployment to move template compilation out of the first
 * request after a release.
 *
 * The view engine's loader supplies the template list, including partials used
 * only by includes. Compilation does not render templates, so runtime variables
 * are not required.
 *
 * Compilation attempts every template and reports all failures. It exits with
 * code 1 if any fail. Existing cache files remain available for rollback.
 *
 * Listing reports which templates compilation would cover without compiling
 * them. It reads the loader, not the cache, so it does not accept --path.
 *
 * Options:
 *   --json             Machine-readable output, for CI
 *   --path=<dir>       Compile into a different cache directory (compile only)
 *
 * Examples:
 *   views:compile
 *   views:compile --json > views-compile.json
 *   views:compile --path=writable/clarity
 *   views:list
 *   views:list --json
 */
class ViewsTask extends Task
{
    /**
     * Compile every template the view loader enumerates.
     */
    public function compileAction(): void
    {
        /** @var ClarityEngine $engine */
        $engine = $this->context()->view();

        if (!$this->applyCachePath($engine)) {
            return;
        }

        // The task drives the engine's warmup API rather than assembling a compiler
        // itself, so the compile runs under the application's real policy, debug
        // mode and loader. An engine without that API (a view engine that is not
        // Clarity) cannot be warmed, and saying so is better than a fatal error.
        if (!method_exists($engine, 'warmCache') || !method_exists($engine, 'getLoader')) {
            $this->error(
                'The active view engine (' . get_class($engine) . ') does not support template warmup.'
            );
            $this->setExitCode(1);
            return;
        }

        $started = microtime(true);
        $result  = $engine->warmCache();
        $elapsed = (microtime(true) - $started) * 1000;

        if ($this->option('json')) {
            $this->emitJson($engine, $result, $elapsed);
        } else {
            $this->emitText($engine, $result, $elapsed);
        }

        if (!$result->ok()) {
            $this->setExitCode(1);
        }
    }

    /**
     * List every template the view loader enumerates.
     */
    public function listAction(): void
    {
        // --path only redirects the compile cache. Accepting it here would look like
        // "list the templates in that directory", which this action does not do.
        if ($this->option('path') !== null) {
            $this->error('views:list takes no --path; it reads the view loader, not the cache.');
            $this->setExitCode(1);
            return;
        }

        /** @var ClarityEngine $engine */
        $engine = $this->context()->view();

        // Listing needs the loader only: no cache path and no compiler.
        if (!method_exists($engine, 'getLoader')) {
            $this->error(
                'The active view engine (' . get_class($engine) . ') does not enumerate templates.'
            );
            $this->setExitCode(1);
            return;
        }

        // An older clarity-engine has a loader without listTemplates(). Saying so is
        // better than a fatal "call to undefined method" from a reporting command.
        $loader = $engine->getLoader();
        if (!method_exists($loader, 'listTemplates')) {
            $this->error(
                'The template loader (' . get_class($loader) . ') cannot enumerate templates; upgrade sailantis/clarity-engine.'
            );
            $this->setExitCode(1);
            return;
        }

        $names = [];
        foreach ($loader->listTemplates() as $name) {
            $names[] = $name;
        }
        sort($names);

        if ($this->option('json')) {
            $this->stdoutln((string) json_encode(['templates' => $names, 'count' => count($names)], JSON_PRETTY_PRINT));
            return;
        }

        if ($names === []) {
            $this->warn('The view loader enumerates no templates.');
            return;
        }

        foreach ($names as $name) {
            $this->line($name);
        }

        $this->line('');
        $this->muted(count($names) . ' template(s)');
    }

    // -------------------------------------------------------------------------
    //  Options
    // -------------------------------------------------------------------------

    /**
     * Redirect compilation to the directory given by --path.
     *
     * @return bool False when --path was given without a usable value; the error
     *              has already been reported and the action must not continue.
     */
    private function applyCachePath(ViewEngine $engine): bool
    {
        $path = $this->option('path');

        if ($path === null) {
            return true;
        }

        if (!is_string($path) || $path === '') {
            $this->error('--path expects a directory.');
            $this->setExitCode(1);
            return false;
        }

        try {
            $engine->setCachePath($path);
        } catch (\LogicException $e) {
            $this->error($e->getMessage());
            $this->setExitCode(1);
            return false;
        }

        return true;
    }

    // -------------------------------------------------------------------------
    //  Output
    // -------------------------------------------------------------------------

    private function emitText(ViewEngine $engine, $result, float $elapsed): void
    {
        $this->line($this->style('Template Compilation', 'bold', 'bgreen'));
        $this->line('');
        $this->writeln('  views     ' . $this->style((string) $engine->getViewPath(), 'cyan'));
        $this->writeln('  cache     ' . $this->style((string) $engine->getCachePath(), 'cyan'));
        $this->writeln('  extension ' . $this->style((string) $engine->getExtension(), 'cyan'));
        $this->line('');

        foreach ($result->written as $name => $bytes) {
            $this->line('  ' . $this->style('compiled', 'green') . '  ' . $name . $this->bytes($bytes));
        }

        if ($result->unchanged !== []) {
            $this->muted('  ' . count($result->unchanged) . ' unchanged');
        }

        if ($result->failed !== []) {
            $this->line('');
            foreach ($result->failed as $name => $error) {
                $this->stderrln(
                    '  ' . $this->style('failed', 'white', 'bg:#c0392b') . '  ' . $name . ': ' . $error->getMessage()
                );
            }
            $this->line('');
            $this->error('Template compilation failed: ' . $result->summary());
            return;
        }

        $this->line('');
        $this->success(sprintf('Templates compiled: %s in %.0f ms', $result->summary(), $elapsed));
    }

    private function emitJson(ViewEngine $engine, $result, float $elapsed): void
    {
        $failures = [];
        foreach ($result->failed as $name => $error) {
            $failures[$name] = $error->getMessage();
        }

        $this->stdoutln((string) json_encode([
            'views'       => $engine->getViewPath(),
            'cachePath'   => $engine->getCachePath(),
            'extension'   => $engine->getExtension(),
            'duration_ms' => round($elapsed, 3),
            'ok'          => $result->ok(),
            'written'     => $result->written,
            'unchanged'   => $result->unchanged,
            'failed'      => $failures,
            'summary'     => $result->summary(),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }

    private function bytes(int $bytes): string
    {
        return ' (' . $bytes . ' bytes)';
    }
}
