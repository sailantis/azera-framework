<?php

namespace Azera\Tests\Cli\Fixture;

use Azera\Cli\Task;

/**
 * Fixture for {@see \Azera\Tests\Cli\ConsoleConstructionTest}: a task whose
 * constructor is not public. The console must not become able to dispatch it.
 */
class PrivateCtorProbeTask extends Task
{
    private function __construct()
    {
    }

    public function runAction(): void
    {
    }
}
