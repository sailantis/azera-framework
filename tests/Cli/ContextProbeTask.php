<?php

namespace Azera\Tests\Cli;

use Azera\Cli\Task;
use Psr\SimpleCache\CacheInterface;

/**
 * Fixture task for ConsoleContextTest.
 *
 * Records what the container looked like from inside a task, so the test can
 * assert on the wiring rather than on the Console's own bookkeeping.
 *
 * @internal
 */
class ContextProbeTask extends Task
{
    /** @var array{ran: bool, active: list<string>, cache: class-string|null} */
    public static array $saw = ['ran' => false, 'active' => [], 'cache' => null];

    public static function reset(): void
    {
        self::$saw = ['ran' => false, 'active' => [], 'cache' => null];
    }

    public function runAction(): void
    {
        $ctx = $this->context();

        $cache = $ctx->tryGet(CacheInterface::class);

        self::$saw = [
            'ran'    => true,
            'active' => $ctx->dispatcher()->activeContexts(),
            'cache'  => $cache === null ? null : $cache::class,
        ];
    }
}
