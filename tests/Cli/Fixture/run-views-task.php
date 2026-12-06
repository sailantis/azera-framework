<?php

declare(strict_types=1);

/**
 * Runner used by ViewsTaskTest.
 *
 * `--json` writes to the real STDOUT stream (it must, so it can be piped), which an
 * in-process output buffer cannot capture. Running the console in a subprocess
 * observes exactly what a deploy script sees: stdout, stderr and the process exit
 * status.
 *
 * Usage: php run-views-task.php <failing|ok> [console args...]
 */

require __DIR__ . '/../../../vendor/autoload.php';

use Azera\AppContext;
use Azera\Cli\Console;
use Azera\Tests\Cli\Fixture\FakeWarmupEngine;
use Azera\Tests\Cli\Fixture\FakeWarmupLoader;

$mode = $argv[1] ?? 'ok';
$args = \array_slice($argv, 2);

$templates = $mode === 'failing'
    ? ['home' => 'a', 'broken' => 'b']
    : ['home' => 'a', 'about' => 'b'];

$cacheDir = \sys_get_temp_dir() . \DIRECTORY_SEPARATOR . 'azera_views_task_sub_' . \getmypid();

$engine  = new FakeWarmupEngine($cacheDir, new FakeWarmupLoader($templates), failing: $mode === 'failing');
$context = new AppContext();
$context->setView($engine);
AppContext::setInstance($context);

$console = new Console('azera');
$console->process($args);

exit($console->getExitCode());
