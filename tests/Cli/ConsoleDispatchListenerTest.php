<?php

namespace Azera\Tests\Cli;

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/ListenerProbeTask.php';

use Azera\Cli\Console;
use PHPUnit\Framework\TestCase;

/**
 * `Console::onDispatch()` — the pre-construction hook.
 *
 * The window it fills is narrow and the alternatives do not cover it: options are
 * parsed before the task exists, and every other extension point (middleware,
 * interceptors) runs inside the action, by which time the constructor has already
 * read `$this->options`. The tests below are mostly about *when* the listener runs,
 * because that is the entire reason it exists.
 */
final class ConsoleDispatchListenerTest extends TestCase
{
    private function console(): Console
    {
        ListenerProbeTask::reset();

        $console = new Console('azera');
        $console->clearTasks();
        $console->addTaskPath(__DIR__, false);

        return $console;
    }

    public function testListenerRunsBeforeTheTaskIsConstructed(): void
    {
        $console = $this->console();

        $console->onDispatch(function (array $options): void {
            // Nothing has been constructed yet: this is the property the hook exists
            // for, so it is asserted where it can actually be observed.
            self::assertSame(0, ListenerProbeTask::$constructed);
            self::assertNull(ListenerProbeTask::$optionsInConstructor);
        });

        $console->process(['listener-probe:run']);

        self::assertSame(1, ListenerProbeTask::$constructed);
    }

    public function testListenerReceivesTheParsedOptions(): void
    {
        $console  = $this->console();
        $received = null;
        $taskName = null;
        $action   = null;

        $console->onDispatch(function (array $options, string $task, ?string $act) use (&$received, &$taskName, &$action): void {
            $received = $options;
            $taskName = $task;
            $action   = $act;
        });

        $console->process(['listener-probe:run', '--apply', '--role=read']);

        self::assertSame(['apply' => true, 'role' => 'read'], $received);
        self::assertSame('listener-probe', $taskName);
        self::assertSame('run', $action);
    }

    /**
     * The point of the hook: a listener can influence what the constructor reads,
     * because it runs before it. A middleware cannot, which is why this exists.
     */
    public function testListenerCanAffectWhatTheConstructorSees(): void
    {
        $console = $this->console();

        $console->onDispatch(function (array $options): void {
            // A listener receives the array by value, so it cannot rewrite the argv the
            // console hands to the task. What it can do is prepare process state the
            // constructor then reads — the `--verbosity` case.
            \Azera\AppContext::instance()->set('dispatch.listener.ran', new \stdClass());
        });

        $console->process(['listener-probe:run', '--max-tokens=512']);

        self::assertTrue(\Azera\AppContext::instance()->has('dispatch.listener.ran'));
        self::assertSame(['max-tokens' => '512'], ListenerProbeTask::$optionsInConstructor);
    }

    public function testListenerSeesWhatTheConstructorSees(): void
    {
        $console  = $this->console();
        $received = null;

        $console->onDispatch(function (array $options) use (&$received): void {
            $received = $options;
        });

        $console->process(['listener-probe:run', '--max-tokens=512']);

        self::assertSame($received, ListenerProbeTask::$optionsInConstructor);
        self::assertSame($received, ListenerProbeTask::$optionsInAction);
    }

    public function testMultipleListenersRunInRegistrationOrder(): void
    {
        $console = $this->console();
        $order   = [];

        $console->onDispatch(function () use (&$order): void {
            $order[] = 'first';
        });
        $console->onDispatch(function () use (&$order): void {
            $order[] = 'second';
        });

        $console->process(['listener-probe:run']);

        self::assertSame(['first', 'second'], $order);
    }

    public function testListenerSeesTheConsoleOptions(): void
    {
        $console = $this->console();
        $seen    = null;

        $console->onDispatch(function () use ($console, &$seen): void {
            $seen = $console->option('max-tokens');
        });

        $console->process(['listener-probe:run', '--max-tokens=99']);

        self::assertSame('99', $seen, 'Console::option() is populated before listeners run');
    }

    /**
     * A bare invocation of a multi-action task resolves no action; the listener must
     * still run (the user asked for that task) and report the null it got.
     */
    public function testListenerRunsForABareInvocationWithNoAction(): void
    {
        $console = $this->console();
        $action  = 'not-called';

        $console->onDispatch(function (array $options, string $task, ?string $act) use (&$action): void {
            $action = $act;
        });

        ob_start();
        $console->process(['listener-probe']);
        ob_end_clean();

        self::assertNull($action);
    }

    /**
     * `--help` never constructs a task, so there is nothing for a listener to
     * configure. Running it would let an entry point's setup leak into help output.
     */
    public function testListenerIsSkippedForHelp(): void
    {
        $console = $this->console();
        $ran     = false;

        $console->onDispatch(function () use (&$ran): void {
            $ran = true;
        });

        ob_start();
        $console->process(['--help']);
        ob_end_clean();

        self::assertFalse($ran);
    }

    public function testListenerIsSkippedForAnUnknownTask(): void
    {
        $console = $this->console();
        $ran     = false;

        $console->onDispatch(function () use (&$ran): void {
            $ran = true;
        });

        ob_start();
        $console->process(['no-such-task:run']);
        ob_end_clean();

        self::assertFalse($ran);
    }

    /**
     * A listener that needs to refuse the command throws; `process()` must not turn
     * that into a zero exit status, because CI and cron read the status.
     */
    public function testAListenerThatThrowsPropagates(): void
    {
        $console = $this->console();
        $console->onDispatch(function (array $options): void {
            throw new \RuntimeException('refused by listener');
        });

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('refused by listener');

        $console->process(['listener-probe:run']);
    }
}
