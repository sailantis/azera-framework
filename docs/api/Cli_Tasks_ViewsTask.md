# Class: ViewsTask

**Full name:** [Azera\Cli\Tasks\ViewsTask](../../src/Cli/Tasks/ViewsTask.php)

Prepare the template cache and inspect which templates the loader finds.

Usage:
  views:compile   Compile every template the view loader enumerates
  views:list      List every template the view loader enumerates

Compile during deployment to move template compilation out of the first
request after a release.

The view engine's loader supplies the template list, including partials used
only by includes. Compilation does not render templates, so runtime variables
are not required.

Compilation attempts every template and reports all failures. It exits with
code 1 if any fail. Existing cache files remain available for rollback.

Listing reports which templates compilation would cover without compiling
them. It reads the loader, not the cache, so it does not accept --path.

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

### compileAction() · <small>[🗎](../../src/Cli/Tasks/ViewsTask.php#L45)</small>

`public function compileAction(): void`

Compile every template the view loader enumerates.

**Return value**

- Type: `void`


---

### listAction() · <small>[🗎](../../src/Cli/Tasks/ViewsTask.php#L84)</small>

`public function listAction(): void`

List every template the view loader enumerates.

**Return value**

- Type: `void`



---

[Back to the Index ⤴](README.md)
