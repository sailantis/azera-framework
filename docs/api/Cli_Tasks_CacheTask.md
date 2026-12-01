# Class: CacheTask

**Full name:** [Azera\Cli\Tasks\CacheTask](../../src/Cli/Tasks/CacheTask.php)

Clear or inspect framework caches.

Usage:
  cache:clear                   Clear all known caches
  cache:prune                   Delete superseded generated files
  cache:status                  Show cache file information

Three caches are managed here:

 - the bootstrap discovery cache (`vendor/azera-bootstrap.php`);
 - the Clarity compiled template cache (`sys_get_temp_dir()/clarity`);
 - the AOP proxy cache (`sys_get_temp_dir()/azera_aop`, or whatever
   `AppContext::setAopCacheDir()` selected).

The AOP proxy generator writes CONTENT-ADDRESSED files: a changed proxy lands
at a new digest path instead of rewriting the old one. That is deliberate —
rewriting a cached file and invalidating it discards the `op_array` every
worker shares, and OPcache books that as `wasted_shared_memory` (~1.7 KB per
invalidation, measured). The cost of the design is that superseded digests
accumulate, which is what `cache:prune` exists to reclaim.

Clarity does not need either half of that: it keeps one file per template and
overwrites it in place, comparing bytes first so an unchanged recompile does
not invalidate anything.

Options:
  --only=<target>    Only act on one cache: "bootstrap", "clarity" or "aop"
  --path=<dir>       Custom cache directory for the selected target
  --older-than=<s>   Skip files modified more recently than <s> seconds

Examples:
  cache:clear
  cache:clear --only=bootstrap
  cache:clear --only=clarity --path=/tmp/my-cache
  cache:clear --only=aop
  cache:prune --older-than=3600
  cache:status

## Public Properties

- `public` [Console](Cli_Console.md) `$console` · <small>[🗎](../../src/Cli/Tasks/CacheTask.php)</small>
- `public` array `$options` · <small>[🗎](../../src/Cli/Tasks/CacheTask.php)</small>

## Public methods

### clearAction() · <small>[🗎](../../src/Cli/Tasks/CacheTask.php#L54)</small>

`public function clearAction(): void`

Clear all known caches.

**Return value**

- Type: `void`


---

### statusAction() · <small>[🗎](../../src/Cli/Tasks/CacheTask.php#L94)</small>

`public function statusAction(): void`

Show information about existing cache files.

**Return value**

- Type: `void`


---

### pruneAction() · <small>[🗎](../../src/Cli/Tasks/CacheTask.php#L203)</small>

`public function pruneAction(): void`

Delete superseded generated files.

Only the AOP proxy cache accumulates them: a proxy is regenerated on every
generator or advice change, and rewriting a cached file discards the
`op_array` every worker shares. Clarity does not need this — it keeps one
file per template and overwrites it in place.

**Return value**

- Type: `void`



---

[Back to the Index ⤴](README.md)
