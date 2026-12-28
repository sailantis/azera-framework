<?php

namespace Azera\Cli;

use Azera\Cli\Console\OutputRendering;
use Azera\Cli\Console\HelpRendering;
use Azera\Cli\Console\TaskDiscovery;
use Azera\Core\MiddlewareInterface;
use ReflectionClass;

/**
 * Main Console class for registering and dispatching CLI tasks.
 *
 * Tasks are PHP classes that extend the base Task class and define public methods
 * ending with "Action". These methods can be invoked as CLI commands.
 *
 * The Console class supports automatic discovery of task classes in specified
 * namespaces and directories, as well as a built-in help system that extracts
 * descriptions from doc comments.
 */
class Console
{
    use OutputRendering;
    use TaskDiscovery;
    use HelpRendering;

    protected array $namespaces = ['App\\Tasks'];
    protected array $taskPaths = [];

    /**
     * Exit status the last dispatched task asked for.
     *
     * Kept here so `bin/azera` can return it to the shell without every task
     * having to call `exit()` itself (which would skip destructors and make the
     * console untestable in-process).
     */
    protected int $exitCode = 0;

    /** The exit status the last dispatched task asked for. */
    public function getExitCode(): int
    {
        return $this->exitCode;
    }
    protected array $tasks = [
        'about'   => \Azera\Cli\Tasks\AboutTask::class,
        'cache'   => \Azera\Cli\Tasks\CacheTask::class,
        'db'      => \Azera\Cli\Tasks\DbTask::class,
        'make'    => \Azera\Cli\Tasks\MakeTask::class,
        'migrate' => \Azera\Cli\Tasks\MigrateTask::class,
        'model'   => \Azera\Cli\Tasks\ModelTask::class,
        'routes'  => \Azera\Cli\Tasks\RoutesTask::class,
        'serve'   => \Azera\Cli\Tasks\ServeTask::class,
        'test'    => \Azera\Cli\Tasks\TestTask::class,
        'views'   => \Azera\Cli\Tasks\ViewsTask::class,
    ]; // taskName => class

    protected string $scriptName;
    protected bool $coerceParams = false;
    /** @var string|null Raw help text (same format as docblock Options/Notes sections) shown globally in all help output. */
    protected ?string $globalHelp = null;
    /**
     * Explicit composer/project root used for PSR-4 resolution and task
     * discovery. When set, it takes precedence over the walk-up heuristic in
     * findComposerRoot(). This lets a bin script that already located the
     * project root point the Console at it directly.
     */
    protected ?string $composerRoot = null;

    //  Color / style constants, ANSI map, and output helpers
    //  now live in the ColorRendering trait.

    /**
     * "Shrink" marker: a line containing only this Unicode glyph (↰) in a
     * docblock tells the parser to render a tight line break — a new line
     * with NO blank line before it — instead of the default behaviour
     * (single \n collapses into the previous line; a blank line renders
     * a blank line). It is the compact counterpart of a blank line.
     *
     * The marker is stored internally as the ASCII record-separator (0x1E)
     * so it survives the section-splitting in parseDocComment() and can be
     * recognised by the renderers without colliding with real text.
     */
    public const SHRINK_MARKER = "\u{21B0}"; // ↰
    protected const SHRINK_SENTINEL = "\x1E";

    /**
     * Global middleware, run for every task action across all tasks.
     * Mirrors {@see \Azera\Core\Dispatcher::$globalMiddleware}.
     */
    protected array $globalMiddleware = [];

    protected $sectionStyles = ['bmagenta', '#e998ee'];
    protected $taskStyles = ['bold', 'bgreen', '#21e194'];
    protected $actionStyles = ['bcyan', 'bold', '#2cc4eb'];
    protected $optionStyles = ['white', '#e7dbbd'];
    protected $braceStyles = ['bold', 'bgreen', '#23D18B'];
    protected $requiredArgStyles = ['bold', 'white'];
    protected $muteStyles = ['gray', '#a3a3a3'];
    protected $commentStyles = ['gray', '#bdbdbd'];

    /**
     * Console constructor.
     *
     * @param string|null $scriptName Optional custom script name for help output. Defaults to the basename of argv[0].
     */
    public function __construct(?string $scriptName = null)
    {
        $this->scriptName = $scriptName ?? basename($_SERVER['argv'][0] ?? 'console.php');
        $this->initColors();
    }

    /**
     * Set global help text that is appended to every help per-task detail
     * output. Use the same plain-text format as docblock Options sections:
     *
     *   --flag              One-line description
     *   --key=<value>       Description aligned automatically
     *
     * Pass null to clear previously set help.
     *
     * To suppress this section for a specific task, set
     * `protected bool $showGlobalHelp = false` on that task class.
     *
     * @param string|null $help The help text, or null to clear.
     */
    public function setGlobalTaskHelp(?string $help): void
    {
        $this->globalHelp = $help;
    }

    /**
     * Return the currently registered global task help text, or null if none is set.
     */
    public function getGlobalTaskHelp(): ?string
    {
        return $this->globalHelp;
    }

    /**
     * Options parsed from argv for the action being dispatched.
     *
     * Held on the console as well as on the task because the task does not exist yet
     * while argv is being parsed — and because code that runs between the two (the
     * context activation, {@see self::instantiateTask()}) is the only place a global
     * flag can still influence something. Empty until {@see self::dispatch()} runs.
     *
     * @var array<string, mixed>
     */
    protected array $options = [];

    /**
     * Every option parsed from argv for the action being dispatched.
     *
     * @return array<string, mixed>
     */
    public function options(): array
    {
        return $this->options;
    }

    /**
     * A single parsed option, with an optional default.
     *
     * @param string $key     The option name (without leading dashes).
     * @param mixed  $default Returned when the option was not given.
     */
    public function option(string $key, mixed $default = null): mixed
    {
        return $this->options[$key] ?? $default;
    }

    // -------------------------------------------------------------------------
    //  Task registry / reflection helpers
    // -------------------------------------------------------------------------

    /**
     * Returns the public dispatchable action methods on a task class.
     *
     * @return array<string,\ReflectionMethod>
     */
    protected function taskActions(string $class): array
    {
        $ref     = new ReflectionClass($class);
        $actions = [];
        foreach ($ref->getMethods(\ReflectionMethod::IS_PUBLIC) as $m) {
            $name = $m->getName();
            if (!str_ends_with($name, 'Action')) {
                continue;
            }
            $actions[$name] = $m;
        }
        return $actions;
    }

    /**
     * Return the single action method name for a task with exactly one
     * public dispatchable action, or null when the task has 0 or 2+ actions.
     *
     * @param string $class Fully-qualified task class name.
     * @return string|null The method name (e.g. "runAction") or null.
     */
    public function singleActionMethod(string $class): ?string
    {
        $actions = $this->taskActions($class);
        return count($actions) === 1 ? array_key_first($actions) : null;
    }

    /** Remove all registered tasks. Useful if you don't want to expose system tasks. */
    public function clearTasks(): void
    {
        $this->tasks = [];
    }

    /**
     * Register a global middleware that runs for every task action.
     *
     * Accepts a {@see \Azera\Core\MiddlewareInterface} instance, a class
     * string, an array [class, args], or a closure factory.
     *
     * @param mixed $middleware
     */
    public function addMiddleware($middleware): void
    {
        $this->globalMiddleware[] = $middleware;
    }

    /**
     * Listeners run once per dispatch, after argv is parsed and before the task is
     * constructed.
     *
     * @var list<callable>
     */
    protected array $dispatchListeners = [];

    /**
     * Register a callback that runs on every dispatch, after the command line has been
     * parsed and **before the task is constructed**.
     *
     * This is the only point at which the options exist but the task does not, which
     * makes it the only place that can act on a global flag before a task constructor
     * reads it. A middleware cannot: it runs inside the action pipeline, so the task
     * has already been constructed (and may already have read `$this->options`).
     *
     * ```php
     * $console->onDispatch(function (array $options, string $task, ?string $action): void {
     *     if (!empty($options['silent'])) {
     *         // …quiet the output sink before anything writes
     *     }
     * });
     * ```
     *
     * The callback receives the parsed options — the same array the task will get as
     * `$this->options` — plus the resolved task and action names, both as typed on the
     * command line (`sync-all`, not `syncAllAction`).
     *
     * A listener is skipped for `--help` and for a task that does not exist: neither
     * reaches a task, so there is nothing to configure. It runs before the action name
     * is validated, so a listener sees an unknown action exactly as the user typed it.
     *
     * Listeners run in registration order and are not called to return anything. A
     * listener that needs to refuse the command should throw; the exception propagates
     * out of `process()` the way an error from dispatch always has, rather than being
     * swallowed into a zero exit status.
     *
     * @param callable(array<string, mixed>, string, string|null): void $listener
     */
    public function onDispatch(callable $listener): void
    {
        $this->dispatchListeners[] = $listener;
    }

    /**
     * Run every registered dispatch listener.
     *
     * @param array<string, mixed> $options
     */
    protected function runDispatchListeners(array $options, string $taskName, ?string $actionName): void
    {
        foreach ($this->dispatchListeners as $listener) {
            $listener($options, $taskName, $actionName);
        }
    }

    // -------------------------------------------------------------------------
    //  Public API
    // -------------------------------------------------------------------------

    /**
     * Check whether automatic parameter type coercion is enabled.
     *
     * When enabled, string arguments that look like integers, floats, booleans,
     * or NULL are converted to the corresponding PHP scalar before being passed
     * to the action method.
     *
     * @return bool True if parameter coercion is enabled.
     */
    public function shouldCoerceParams(): bool
    {
        return $this->coerceParams;
    }

    /**
     * Enable or disable automatic parameter type coercion.
     *
     * @param bool $coerceParams True to enable coercion, false to pass all arguments as strings.
     */
    public function setCoerceParams(bool $coerceParams): void
    {
        $this->coerceParams = $coerceParams;
    }

    /**
     * The context groups this command line activated.
     *
     * @var list<string>
     */
    protected array $activatedContexts = [];

    /**
     * Apply a `--context` selection and validate it against what exists in the
     * container.
     *
     * `get()` auto-wires any class name, so a task whose dependencies were never
     * registered still constructs — with null implementations inside — which is
     * exactly the silent failure this feature exists to prevent. Naming a group
     * that is not declared is therefore an error; naming one that wires nothing is
     * the application's business and is not second-guessed here.
     *
     * @param string|null $selection Comma-separated names, or null for all.
     *
     * @return list<string> The groups activated.
     * @throws \InvalidArgumentException When a requested group is not declared.
     */
    protected function activateContextsForCommand(?string $selection): array
    {
        $dispatcher = \Azera\AppContext::instance()->dispatcher();

        if ($selection === null) {
            $dispatcher->activateAllContexts();

            return $this->activatedContexts = $dispatcher->activeContexts();
        }

        $names = array_values(array_filter(
            array_map('trim', explode(',', $selection)),
            static fn(string $n): bool => $n !== '',
        ));

        $declared = array_keys($dispatcher->declaredContextGroups());

        foreach ($names as $name) {
            if (!\in_array($name, $declared, true)) {
                throw new \InvalidArgumentException(sprintf(
                    'Unknown context group "%s". Declared: %s. '
                        . 'Omit --context to activate all of them.',
                    $name,
                    $declared === [] ? '(none)' : implode(', ', $declared),
                ));
            }
        }

        $dispatcher->activateContexts($names);

        return $this->activatedContexts = $dispatcher->activeContexts();
    }

    /**
     * The context groups this command line activated, in activation order.
     *
     * @return list<string>
     */
    public function activatedContexts(): array
    {
        return $this->activatedContexts;
    }

    /**

    /**
     * Primary entry point. Accepts the full argv slice (without the script
     * name) and handles global flags before positional dispatch.
     *
     * Recognised forms:
     *   azera                              → overview help
     *   azera --help | -h                  → overview help
     *   azera help                         → overview help
     *   azera help <task>                  → help for <task>
     *   azera <task>                       → default action
     *   azera <task> --help | -h           → help for <task>
     *   azera <task> <action>              → dispatch action
     *   azera <task> <action> [args...]    → dispatch action with options
     *   azera [args...] <task> [args...]   → global opts are peeled off
     *                                              before positional parsing
     *
     * Tokens that look like flags (start with '-' or '--') and appear before
     * the first non-flag token are stripped from the positional stream and
     * stored in $globalOptions; tasks can read them via
     * $this->options('global.<name>') or via the merged $task->options array.
     *
     * @param string[] $argv Raw argv slice (argv[1..] from PHP's $argv).
     */
    public function process(array $argv): void
    {
        $this->autodiscover();

        // 1) Strip leading flag-only tokens. Stop as soon as we hit a
        //    non-flag token, which is always the task name (if any).
        $leadingFlags = [];
        $i            = 0;
        while ($i < count($argv)) {
            $tok = $argv[$i];
            if ($tok === '' || $tok[0] !== '-') {
                break;
            }
            // Reject the bare "-" stdin convention as a task name.
            if ($tok === '-') {
                break;
            }
            $leadingFlags[] = $tok;
            $i++;
        }
        $rest = array_slice($argv, $i);

        // 2) --help / -h anywhere in the remaining argv wins.
        //    The non-flag token immediately before --help (if any) names the
        //    help target. Otherwise show the overview.
        $helpIndex = null;
        foreach ($rest as $j => $t) {
            if ($t === '--help' || $t === '-h') {
                $helpIndex = $j;
                break;
            }
        }
        if ($helpIndex !== null) {
            $target = $rest[$helpIndex - 1] ?? null;
            if ($target !== null && $target !== '' && $target[0] !== '-') {
                // Strip the :verb suffix — help is per-task, not per-action
                $taskKey = strtolower(explode(':', $target, 2)[0]);
                $this->helpTask($taskKey);
            } else {
                $this->helpOverview();
            }
            return;
        }

        // 3) process "help" word
        $task = $rest[0] ?? null;
        if ($task === 'help') {
            $target = $rest[1] ?? null;
            if ($target) {
                // Strip the :verb suffix — help is per-task, not per-action
                $taskKey = strtolower(explode(':', $target, 2)[0]);
                $this->helpTask($taskKey);
            } else {
                $this->helpOverview();
            }
            return;
        }

        // 4) Empty after stripping flags + help = overview.
        if ($task === null || $task === '') {
            $this->helpOverview();
            return;
        }

        // 5) Parse the command token. It may be "domain:verb" (colon
        //    layout) or a bare "domain" (resolved to its single action or
        //    shown as task help in dispatch()).
        if (str_contains($task, ':')) {
            [$taskName, $action] = explode(':', $task, 2);
            $rest = array_slice($rest, 1);
        } elseif (!empty($rest[1]) && $rest[1][0] !== '-') {
            // Legacy two-word layout: "domain verb"
            $taskName = $task;
            $action   = $rest[1];
            $rest     = array_slice($rest, 2);
        } else {
            $taskName = $task;
            $action   = null;
            $rest     = array_slice($rest, 1);
        }

        if (!empty($leadingFlags)) {
            // Merge leading flags into the task's options array. This allows
            // tasks to read them via $this->options('global.<name>') or via
            // the merged $task->options array.
            $rest = array_merge($leadingFlags, $rest);
        }

        // 6) Normal positional dispatch. Options that belonged to the task
        //    (e.g. `azera model:sync-all --apply`) are still split by
        //    dispatch()'s call to splitArgs().
        $this->dispatch($taskName, $action, $rest);
    }

    protected function dispatch(string $taskName, ?string $actionName, array $params): void
    {
        // normalize task name
        $taskKey = strtolower($taskName);

        if (!isset($this->tasks[$taskKey])) {
            $this->stderr("Task '{$taskName}' not found. Run '{$this->scriptName} help' for available tasks.\n");
            return;
        }

        $class = $this->tasks[$taskKey];
        if (!class_exists($class)) {
            $this->stderr("Task class '{$class}' not loadable.\n");
            return;
        }

        // Parse options first, because neither the dispatch listeners nor --context
        // may run before the options exist: the listeners receive them, and context
        // activation must precede construction so the constructor, `$middlewares` and
        // `$interceptors` can all resolve services — a console never matched a route,
        // so nothing has activated that wiring yet.
        [$params, $options] = $this->splitArgs($params);

        // Hold the options on the console: from here on they are readable without a
        // task, which is what makes them reachable from a dispatch listener and what
        // lets instantiateTask() hand them to a constructor.
        $this->options = $options;

        // Dispatch listeners: the options exist, the task does not. This is the only
        // window in which a global flag can still influence the task's construction,
        // so it is where `--verbosity`-style setup belongs when it is not process
        // setup the entry point can do outright.
        $this->runDispatchListeners($options, $taskName, $actionName);

        // Context groups.
        //
        // `--context=aop,db2` narrows the set; omitting it activates every declared
        // group, which is the console equivalent of booting the full container (and
        // what Laravel and Symfony consoles do). Activating nothing would be the
        // worst default: `LoggerInterface` would quietly resolve to `NullLogger` and
        // a task that audits or exports would produce nothing and exit 0.
        $selection = $options['context'] ?? null;

        if ($selection === true) {
            // `--context` with no value is a typo for `--context=...`; reading it as
            // "all" would hide the mistake.
            $this->stderrln('--context needs a value: --context=aop,db2. Omit it to activate every group.');
            $this->exitCode = 1;

            return;
        }

        try {
            $this->activateContextsForCommand(\is_string($selection) ? $selection : null);
        } catch (\InvalidArgumentException $error) {
            $this->stderrln($error->getMessage());
            // A refused command must be visible to CI and cron. Exiting 0 on a bad
            // flag is the same class of silence this feature exists to remove.
            $this->exitCode = 1;

            return;
        }

        // Context activation is the last step before construction: it may resolve
        // services the constructor, `$middlewares` and `$interceptors` use, so it has
        // to happen first — but after the listeners, which are about options.
        $task = $this->instantiateTask($class);
        if ($task === null) {
            $this->stderrln("Task class '{$class}' is not a valid Task.");
            return;
        }

        // Resolve the action method. A task with exactly one public
        // dispatchable action is a "single-action task": bare invocation
        // (azera <task>) runs that action, and any non-action token is
        // treated as its first positional parameter. For multi-action
        // tasks, bare invocation shows task help and an unrecognised
        // action name errors out — preventing typos from being swallowed.
        $singleMethod       = $this->singleActionMethod($class);
        $isSingleActionTask = $singleMethod !== null;
        $method             = $this->actionToMethod($actionName);

        if (!$method || !\method_exists($task, $method)) {
            if ($isSingleActionTask) {
                $method = $singleMethod;
                if ($actionName !== null && $actionName !== '') {
                    // treat the provided token as the first positional parameter
                    array_unshift($params, $actionName);
                }
            } else {
                if (!empty($actionName)) {
                    $message = "Action '" . ($actionName ?? '') . "' not found on task '{$taskName}'. Showing task help.";
                } else {
                    $message = "No action specified for task '{$taskName}'. Showing task help.";
                }
                $this->stderrln($this->style($message, ...self::STYLE_MUTED));
                $this->helpTask($taskKey);
                return;
            }
        }

        // The task was constructed by instantiateTask(), which handed it these
        // options and this console *before* running its constructor. Assigning
        // them again is deliberate: a constructor is free to replace either
        // property, and the parsed argv and the dispatching console are the
        // dispatching console's to decide, not the task's.
        $task->options = $options;
        $task->console = $this;

        // Core handler: invoke the action method.
        $core = fn() => $task->$method(...$params);

        // Wrap the action method with AOP interceptors (innermost), composed
        // as a plain closure chain — no proxy class generation.
        $interceptors = $this->normalizeInterceptors($task->getInterceptors());
        $action       = empty($interceptors)
            ? $core
            : fn() => (new \Azera\Aop\Pipeline($interceptors))->call($core);

        // Compose middleware: [global] → [task] → [action] → [interceptors] → core.
        /** @var MiddlewareInterface[] $middleware */
        $middleware = [];
        foreach ($this->globalMiddleware as $mw) {
            $middleware[] = $this->normalizeMiddleware($mw);
        }
        foreach ($task->getMiddlewares() as $mw) {
            $middleware[] = $this->normalizeMiddleware($mw);
        }
        foreach ($task->getActionMiddlewares($method) as $mw) {
            $middleware[] = $this->normalizeMiddleware($mw);
        }

        $next  = $action;
        $count = count($middleware);

        for ($i = $count - 1; $i >= 0; $i--) {
            $mw   = $middleware[$i];
            $next = fn() => $mw->process(\Azera\AppContext::instance(), $next);
        }

        $next();

        // Collect the task's verdict. Dispatch stays void: the caller reads the
        // status from getExitCode() and decides whether to exit.
        $this->exitCode = $task->getExitCode();
    }

    /**
     * Construct a task with its options (`$this->options`, `$this->option()`) and
     * its console (`$this->console`, `$this->console->option()`) already populated.
     *
     * A task constructor is ordinary application code: it reads `$this->options` to
     * pick a model setup, a retry count or a debug flag, and it resolves services.
     * Leaving the property empty until after construction made every such read a
     * silent no-op — `??` fell through to the default with no error — which is how
     * `--model-setup=large` could parse correctly and still not take effect.
     *
     * `new $class()` cannot pass the options: most task constructors take no
     * parameters, and a task is free to declare none at all. So the object is made
     * without its constructor, the two properties are assigned, and only then is the
     * constructor run. The result is what a caller would get from
     * `new X()` on an object whose properties happen to be set already, which is the
     * only ordering that satisfies both "the constructor sees the options" and
     * "the constructor signature stays `__construct()`".
     *
     * Constraints this preserves, each of which `new $class()` also enforces:
     *
     *   - abstract classes still fail (`newInstanceWithoutConstructor()` refuses them);
     *   - a constructor with required parameters still throws `ArgumentCountError`;
     *   - the constructor still runs exactly once, and a subclass
     *     `parent::__construct()` call reaches the parent one normally;
     *   - declared property defaults, `option()` and the middleware/interceptor
     *     accessors all work before any assignment, because the fresh instance has
     *     those defaults applied.
     *
     * Non-`Task` classes are not constructed at all: the console has no business
     * pre-populating properties on something it cannot dispatch, and the caller
     * reports the class name it already has.
     *
     * @param class-string $class A class already known to exist.
     * @return Task|null The constructed task, or null when the class is not a {@see Task}.
     */
    protected function instantiateTask(string $class): ?Task
    {
        // `Task` itself is not a subclass of itself, but it must still reach the
        // reflection path so that instantiating it fails as loudly as `new Task()`
        // always has ("Cannot instantiate abstract class") instead of being
        // downgraded to a message.
        if ($class !== Task::class && !is_subclass_of($class, Task::class)) {
            return null;
        }

        $ref = new \ReflectionClass($class);
        if ($ref->isAbstract()) {
            $this->stderrln("Cannot instantiate abstract class {$class}");
            return null;
        }

        $constructor = $ref->getConstructor();

        /** @var Task $task */
        $task           = $ref->newInstanceWithoutConstructor();
        $task->options  = $this->options;
        $task->console  = $this;

        if ($constructor !== null) {
            $constructor->invoke($task);
        }

        return $task;
    }

    /**
     * Normalize a middleware entry into a {@see MiddlewareInterface} instance.
     * Accepts an instance, a class string, an array [class, args], or a
     * closure factory.
     *
     * @param mixed $mw
     */
    protected function normalizeMiddleware($mw): MiddlewareInterface
    {
        if ($mw instanceof MiddlewareInterface) {
            return $mw;
        }

        /** @var MiddlewareInterface $instance */

        if ($mw instanceof \Closure) {
            $instance = $mw();
        } else {
            if (\is_array($mw)) {
                $className = $mw[0] ?? null;
                $args      = $mw[1] ?? [];
            } else {
                $className = $mw;
                $args      = [];
            }
            if (!is_string($className)) {
                throw new \InvalidArgumentException("Middleware class name must be a string");
            }
            if (!class_exists($className)) {
                throw new \InvalidArgumentException("Middleware class {$className} does not exist");
            }
            $instance = new $className(...$args);
        }

        if (!$instance instanceof MiddlewareInterface) {
            throw new \RuntimeException("Factory did not return MiddlewareInterface");
        }

        return $instance;
    }

    /**
     * Normalize interceptor entries into {@see \Azera\Aop\InterceptorInterface}
     * instances. Accepts an instance, a class string, or an array [class, args].
     *
     * @param array $interceptors
     * @return \Azera\Aop\InterceptorInterface[]
     */
    protected function normalizeInterceptors(array $interceptors): array
    {
        $normalized = [];
        foreach ($interceptors as $itc) {
            if ($itc instanceof \Azera\Aop\InterceptorInterface) {
                $normalized[] = $itc;
                continue;
            }
            if (\is_array($itc)) {
                $className = $itc[0] ?? null;
                $args      = $itc[1] ?? [];
            } else {
                $className = $itc;
                $args      = [];
            }
            if (!is_string($className)) {
                throw new \InvalidArgumentException("Interceptor class name must be a string");
            }
            if (!class_exists($className)) {
                throw new \InvalidArgumentException("Interceptor class {$className} does not exist");
            }
            $instance = new $className(...$args);
            if (!$instance instanceof \Azera\Aop\InterceptorInterface) {
                throw new \RuntimeException("Interceptor {$className} must implement InterceptorInterface");
            }
            $normalized[] = $instance;
        }
        return $normalized;
    }

    /**
     * Convert an action token (dashed, colon, or snake) to the matching
     * camelCase `*Action` method name.
     */
    protected function actionToMethod(?string $action): ?string
    {
        if (!$action) {
            return null;
        }

        // convert dashed or colon or snake to camelCase then append Action
        $action = str_replace(':', '-', $action);
        $action = str_replace('_', '-', $action);
        $parts  = explode('-', $action);
        $camel  = array_shift($parts);
        foreach ($parts as $p) {
            $camel .= ucfirst($p);
        }
        return $camel . 'Action';
    }

    /**
     * Split a raw argv slice into positional parameters and named options.
     *
     * Recognised forms:
     *   --foo              → ['foo' => true]
     *   --foo=bar          → ['foo' => 'bar']
     *   --foo bar          → ['foo' => 'bar']  (next token consumed as value)
     *   --no-foo           → ['foo' => false]
     *   -f                 → ['f' => true]
     *   -f=bar             → ['f' => 'bar']
     *   -f bar             → ['f' => 'bar']
     *
     * Values are coerced via coerceParam() when coercion is enabled.
     *
     * @return array{0:array<int,string>,1:array<string,mixed>}
     */
    protected function splitArgs(array $args): array
    {
        $options = [];
        $params  = [];

        for ($i = 0; $i < count($args); $i++) {
            $arg = $args[$i];

            // long option: --foo or --foo=bar
            if (str_starts_with($arg, '--')) {
                $opt = substr($arg, 2);
                if (str_contains($opt, '=')) {
                    [$key, $value] = explode('=', $opt, 2);
                    $options[$key] = $this->coerceParam($value);
                } else {
                    // next argument is value or it's a flag
                    $next = $args[$i + 1] ?? null;
                    if ($next !== null && !str_starts_with($next, '-')) {
                        $options[$opt] = $this->coerceParam($next);
                        $i++;
                    } elseif (str_starts_with($opt, 'no-')) {
                        $options[substr($opt, 3)] = false;
                    } else {
                        $options[$opt] = true;
                    }
                }
                continue;
            }

            // short option: -f or -f=bar
            if (str_starts_with($arg, '-')) {
                $opt = substr($arg, 1);
                if (str_contains($opt, '=')) {
                    [$key, $value] = explode('=', $opt, 2);
                    $options[$key] = $this->coerceParam($value);
                } else {
                    $next = $args[$i + 1] ?? null;
                    if ($next !== null && !str_starts_with($next, '-')) {
                        $options[$opt] = $this->coerceParam($next);
                        $i++;
                    } else {
                        $options[$opt] = true;
                    }
                }
                continue;
            }

            // normal argument
            $params[] = $arg;
        }

        return [$params, $options];
    }

    /**
     * Coerce a string parameter to int, float, bool, or null if it looks like one of those.
     * Otherwise return the original string. Empty string is returned as-is.
     * @param string $param The parameter string to coerce.
     * @return int|float|bool|null|string The coerced value, or original string if no coercion applied.
     */
    public function coerceParam(string $param): int|float|bool|null|string
    {
        static $boolMap = [
            'true'  => true,
            'on'    => true,
            'false' => false,
            'off'   => false,
            'null'  => null,
        ];

        if (!$this->coerceParams) {
            return $param;
        }

        if ($param === '') {
            return '';
        }

        $lower = strtolower($param);

        // boolean/null
        if (isset($boolMap[$lower])) {
            return $boolMap[$lower];
        }

        if ($param[0] === '0') {
            // leading zero means string (to preserve things like "0123")
            return $param;
        }

        // integer
        if (preg_match('/^-?\d+$/', $param)) {
            return (int) $param;
        }

        // float
        if (preg_match('/^-?\d+(\.\d+|[eE][+-]?\d+)?$/', $param)) {
            return (float) $param;
        }

        return $param;
    }
}