<?php

namespace Azera\Tests\Cli;

use Azera\Cli\Task;

/**
 * Fixture for {@see ConsoleConstructionTest}: a constructor that replaces both
 * properties it was handed. The console reassigns them afterwards, so the action
 * must still see the parsed argv and the real console.
 */
class RewriteProbeTask extends Task
{
    public static ?array $optionsInAction = null;

    public function __construct()
    {
        $this->options = ['max-tokens' => 'tampered'];
    }

    public function runAction(): void
    {
        self::$optionsInAction = $this->options;
    }
}
