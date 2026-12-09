<?php

namespace Azera\Tests\Cli;

use Azera\Cli\Task;

/**
 * Abstract task fixture for TaskDiscoveryTest.
 *
 * The filename ends in "Task.php" and the class extends Task, so filename-based
 * discovery used to register it and then fatal on `new $class()`. A concrete
 * subclass exists in this directory so that the abstract class is not the only
 * match.
 */
abstract class AbstractFixtureTask extends Task
{
    abstract public function runAction(): void;
}
