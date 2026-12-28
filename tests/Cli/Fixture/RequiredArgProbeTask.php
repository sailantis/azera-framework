<?php

namespace Azera\Tests\Cli\Fixture;

use Azera\Cli\Task;

/**
 * Fixture for {@see \Azera\Tests\Cli\ConsoleConstructionTest}: a constructor that
 * requires an argument the console cannot supply.
 */
class RequiredArgProbeTask extends Task
{
    public function __construct(string $required)
    {
    }

    public function runAction(): void
    {
    }
}
