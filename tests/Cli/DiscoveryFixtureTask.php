<?php

namespace Azera\Tests\Cli;

use Azera\Cli\Task;

/**
 * Concrete task fixture for TaskDiscoveryTest.
 *
 * AbstractFixtureTask and SideEffectTask in this directory are deliberately not
 * tasks: one is abstract, the other is a namespaced *Task.php that declares no
 * Task subclass. Discovery must handle both without registering them.
 */
class DiscoveryFixtureTask extends Task
{
    public function runAction(): void
    {
        // Nothing to do: discovery is what this fixture is for.
    }
}
