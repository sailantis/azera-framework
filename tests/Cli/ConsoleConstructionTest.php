<?php

namespace Azera\Tests\Cli;

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/ConstructionProbeTask.php';
require_once __DIR__ . '/RewriteProbeTask.php';

use Azera\Cli\Console;
use PHPUnit\Framework\TestCase;

/**
 * What a task constructor can already see.
 *
 * `Console::dispatch()` parses argv before it constructs the task, so the options
 * exist while the constructor runs — they were simply assigned afterwards, which made
 * every `$this->options[...] ?? $default` in a constructor read the default. These
 * tests pin the constructor-time contract, not the parsing rules.
 */
final class ConsoleConstructionTest extends TestCase
{
    private function console(): Console
    {
        ConstructionProbeTask::reset();

        $console = new Console('azera');
        $console->clearTasks();
        $console->addTaskPath(__DIR__, false);

        return $console;
    }

    public function testConstructorSeesOptions(): void
    {
        $this->console()->process(['construction-probe:run', '--max-tokens=999', '--model-setup=large']);

        self::assertSame(
            ['max-tokens' => '999', 'model-setup' => 'large'],
            ConstructionProbeTask::$optionsInConstructor,
        );
    }

    public function testConstructorSeesItsConsole(): void
    {
        $console = $this->console();
        $console->process(['construction-probe:run', '--max-tokens=999']);

        self::assertNotNull(ConstructionProbeTask::$consoleInConstructor, 'console is set before the constructor runs');
        self::assertSame($console, ConstructionProbeTask::$consoleInConstructor);
        self::assertSame('999', ConstructionProbeTask::$optionViaConsoleInConstructor);
    }

    public function testOptionHelperWorksInConstructor(): void
    {
        $this->console()->process(['construction-probe:run', '--max-tokens=42']);

        self::assertSame('42', ConstructionProbeTask::$tokenMaxLen);
        self::assertSame('default-setup', ConstructionProbeTask::$modelSetup, 'absent option falls back');
    }

    /**
     * The constructor still runs exactly once, through `parent::__construct()`.
     */
    public function testConstructorRunsOnce(): void
    {
        $this->console()->process(['construction-probe:run']);

        self::assertSame(1, ConstructionProbeTask::$constructorCalls);
    }

    /**
     * The properties survive to the action: the console assigns them before the
     * constructor, and the action still sees the same values.
     */
    public function testActionStillGetsTheParsedOptions(): void
    {        $this->console()->process(['construction-probe:run', '--max-tokens=7']);

        self::assertSame(['max-tokens' => '7'], ConstructionProbeTask::$optionsInAction);
        self::assertSame(['max-tokens' => '7'], ConstructionProbeTask::$optionsInConstructor);
    }

    public function testConsoleExposesTheParsedOptions(): void
    {
        $console = $this->console();
        $console->process(['construction-probe:run', '--max-tokens=5', '--apply']);

        self::assertSame('5', $console->option('max-tokens'));
        self::assertTrue($console->option('apply'));
        self::assertSame('fallback', $console->option('missing', 'fallback'));
        self::assertSame(['max-tokens' => '5', 'apply' => true], $console->options());
    }

    /**
     * The constructor's assignment does not survive: the console is the authority on
     * what argv said, so a task cannot rewrite its own options after parsing.
     */
    public function testConstructorCannotRewriteTheParsedOptions(): void
    {
        $this->console()->process(['rewrite-probe:run', '--max-tokens=7']);

        self::assertSame(['max-tokens' => '7'], RewriteProbeTask::$optionsInAction);
    }

    /**
     * Pre-populating the properties must not widen what the console will construct.
     *
     * Discovery already refuses a class that is not instantiable, so a task hiding its
     * constructor never becomes dispatchable — which is stronger than failing later,
     * and is the property that must survive any change to how tasks are constructed.
     */
    public function testNonPublicConstructorIsNotMadeDispatchable(): void
    {
        $console = $this->console();
        $console->clearTasks();
        $console->addTaskPath(__DIR__ . '/Fixture', false);

        $this->expectOutputString('');

        // The message goes to STDERR; the assertion that matters is that no task
        // was registered under the name, which is what keeps it undispatched.
        $console->process(['private-ctor-probe:run']);

        $registered = (new \ReflectionProperty(Console::class, 'tasks'))->getValue($console);
        self::assertArrayNotHasKey('private-ctor-probe', $registered);
    }

    /**
     * A constructor with required parameters cannot be satisfied by the console, with
     * or without the reflection path, and must keep saying so.
     */
    public function testConstructorWithRequiredParametersStillFails(): void
    {
        $console = $this->console();
        $console->clearTasks();
        $console->addTaskPath(__DIR__ . '/Fixture', false);

        $this->expectException(\ArgumentCountError::class);

        $console->process(['required-arg-probe:run']);
    }}
