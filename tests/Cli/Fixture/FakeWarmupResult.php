<?php

namespace Azera\Tests\Cli\Fixture;

/**
 * Warmup result double.
 *
 * `views:compile` only reads `written`, `unchanged`, `failed`, `ok()` and
 * `summary()`, so the stub engine returns this rather than a real Clarity result —
 * it keeps the framework test independent of the clarity-engine version installed
 * in this repo's vendor directory.
 */
final class FakeWarmupResult
{
    /**
     * @param array<string,int>        $written
     * @param array<string,int>        $unchanged
     * @param array<string,\Throwable> $failed
     */
    public function __construct(
        public readonly array $written = [],
        public readonly array $unchanged = [],
        public readonly array $failed = [],
    ) {
    }

    public function ok(): bool
    {
        return $this->failed === [];
    }

    public function summary(): string
    {
        $parts = [];
        if ($this->written !== []) {
            $parts[] = \count($this->written) . ' written';
        }
        if ($this->unchanged !== []) {
            $parts[] = \count($this->unchanged) . ' unchanged';
        }
        if ($this->failed !== []) {
            $parts[] = \count($this->failed) . ' failed';
        }

        return $parts === [] ? 'no templates' : \implode(', ', $parts);
    }
}
