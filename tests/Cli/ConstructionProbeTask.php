<?php

namespace Azera\Tests\Cli;

use Azera\Cli\Console;
use Azera\Cli\Task;

/**
 * Fixture for {@see ConsoleConstructionTest}.
 *
 * Its constructor reads `$this->options` and `$this->console` the way a real task
 * does — `GemmaTask::__construct()` in a project that migrated off a static options
 * bag — so the test fails if the console assigns either property after construction.
 */
class ConstructionProbeTask extends Task
{
    public static ?array $optionsInConstructor = null;
    public static ?Console $consoleInConstructor = null;
    public static mixed $optionViaConsoleInConstructor = null;
    public static ?array $optionsInAction = null;
    public static int $constructorCalls = 0;

    public static mixed $tokenMaxLen = 0;
    public static string $modelSetup = '';

    public function __construct()
    {
        self::$constructorCalls++;
        self::$optionsInConstructor          = $this->options;
        self::$consoleInConstructor          = $this->console;
        self::$optionViaConsoleInConstructor = $this->console->option('max-tokens');

        // The shape a real task uses: `??` hides a missing option completely, so a
        // property assigned after construction turns this into a silent default.
        self::$tokenMaxLen = $this->option('max-tokens', 128);
        self::$modelSetup  = $this->option('model-setup', 'default-setup');
    }

    public function runAction(): void
    {
        self::$optionsInAction = $this->options;
    }

    public static function reset(): void
    {
        self::$optionsInConstructor          = null;
        self::$consoleInConstructor          = null;
        self::$optionViaConsoleInConstructor = null;
        self::$optionsInAction               = null;
        self::$constructorCalls              = 0;
        self::$tokenMaxLen                   = 0;
        self::$modelSetup                    = '';
    }
}
