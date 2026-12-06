<?php

namespace Azera\Tests\Cli\Fixture;

use Clarity\Template\TemplateLoader;
use Clarity\Template\TemplateSource;

/**
 * In-memory loader for the `views:compile` tests.
 *
 * Implements `listTemplates()` alongside the existing interface contract, matching
 * the method clarity-engine now declares.
 */
final class FakeWarmupLoader implements TemplateLoader
{    /** @param array<string,string> $templates */
    public function __construct(private array $templates = [])
    {
    }

    public function load(string $name): ?TemplateSource
    {
        if (!isset($this->templates[$name])) {
            return null;
        }

        $code = $this->templates[$name];

        return new TemplateSource(revision: \hash('xxh3', $code), codeLoader: static fn(): string => $code);
    }

    public function getSubLoaders(): array
    {
        return [];
    }

    /** @return iterable<string> */
    public function listTemplates(): iterable
    {
        return \array_keys($this->templates);
    }
}
