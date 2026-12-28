<?php

namespace Azera\Tests\Cli;

use Azera\Cli\Console;
use Azera\Cli\Task;

/**
 * Fixture for {@see ConsoleDispatchListenerTest}: records what its constructor sees,
 * so a listener's effect on construction is observable.
 */
class ListenerProbeTask extends Task
{
    public static ?array $optionsInConstructor = null;
    public static ?array $optionsInAction = null;
    public static int $constructed = 0;

    public function __construct()
    {
        self::$constructed++;
        self::$optionsInConstructor = $this->options;
    }

    public function runAction(): void
    {
        self::$optionsInAction = $this->options;
    }

    public function otherAction(): void
    {
    }

    public static function reset(): void
    {
        self::$optionsInConstructor = null;
        self::$optionsInAction      = null;
        self::$constructed          = 0;
    }
}
