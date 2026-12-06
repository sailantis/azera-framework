# Class: ViewsTask

**Full name:** [Azera\Cli\Tasks\ViewsTask](../../src/Cli/Tasks/ViewsTask.php)

Warm the template cache before the first request, and inspect what it covers.

Usage:
  views:compile   Compile every template the view loader enumerates
  views:list      List every template the view loader enumerates

A cold request pays for template compilation. Running views:compile during
deployment moves that cost out of the request path, so the first request after
a release finds a cache that is already current.

The template list comes from the view engine's loader, not from a hand-written
list, so partials that are only ever included are compiled as well. Compilation
never renders, so a template that requires variables causes no problem.

Failures do not stop the run: every template is attempted, all failures are
reported, and the exit code is 1 so a deploy script can abort. An existing cache
file is never deleted, so a failed deploy can be rolled back by not promoting it.

Listing compiles nothing; it is the answer to "what would a compile cover?",
for example after adding a view directory. It reads the loader, not the cache,
so it takes no --path.

Options:
  --json             Machine-readable output, for CI
  --path=<dir>       Compile into a different cache directory (compile only)

Examples:
  views:compile
  views:compile --json > views-compile.json
  views:compile --path=writable/clarity
  views:list
  views:list --json

## Public Properties

- `public` [Console](Cli_Console.md) `$console` · <small>[🗎](../../src/Cli/Tasks/ViewsTask.php)</small>
- `public` array `$options` · <small>[🗎](../../src/Cli/Tasks/ViewsTask.php)</small>

## Public methods

### compileAction() · <small>[🗎](../../src/Cli/Tasks/ViewsTask.php#L47)</small>

`public function compileAction(): void`

Compile every template the view loader enumerates.

**Return value**

- Type: `void`


---

### listAction() · <small>[🗎](../../src/Cli/Tasks/ViewsTask.php#L94)</small>

`public function listAction(): void`

List every template the view loader enumerates, compiling nothing.

**Return value**

- Type: `void`



---

[Back to the Index ⤴](README.md)
