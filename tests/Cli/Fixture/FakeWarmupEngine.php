<?php

namespace Azera\Tests\Cli\Fixture;

use Azera\Core\ViewEngine;
use Clarity\Template\TemplateLoader;

/**
 * Stub view engine that records what `views:compile` asked it to do.
 *
 * `warmCache()` is declared here rather than inherited because the clarity-engine
 * installed in this repo's vendor directory predates it; the test is about the
 * framework's option handling, output and exit code, not about compiling.
 */
final class FakeWarmupEngine extends ViewEngine
{
    public bool $warmed = false;

    public function __construct(
        private string $cacheDir,
        private TemplateLoader $loader,
        private bool $failing = false,
    ) {
        parent::__construct();
        $this->extension = '.clarity.html';
    }

    public function render(string $view, array $vars = []): string
    {
        return '';
    }

    public function renderPartial(string $view, array $vars = []): string
    {
        return '';
    }

    public function renderLayout(string $layout, string $content, array $vars = []): string
    {
        return '';
    }

    public function setCachePath(string $path): static
    {
        $this->cacheDir = $path;

        return $this;
    }

    public function getCachePath(): string
    {
        return $this->cacheDir;
    }

    public function flushCache(): static
    {
        return $this;
    }

    public function getViewPath(): string
    {
        return '/stub/views';
    }

    public function getExtension(): string
    {
        return '.clarity.html';
    }

    public function getLoader(): TemplateLoader
    {
        return $this->loader;
    }

    public function warmCache(?iterable $names = null): FakeWarmupResult
    {
        $this->warmed = true;

        if ($this->failing) {
            return new FakeWarmupResult([], [], ['broken' => new \RuntimeException('template is broken')]);
        }

        $written = [];
        foreach ($names ?? $this->loader->listTemplates() as $name) {
            $written[$name] = 100;
        }

        return new FakeWarmupResult($written);
    }
}
