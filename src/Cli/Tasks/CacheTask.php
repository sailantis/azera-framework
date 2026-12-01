<?php

namespace Azera\Cli\Tasks;

use Azera\AppContext;
use Azera\Cli\Task;

/**
 * Clear or report framework caches.
 *
 * Usage:
 *   cache:clear                   Clear all known caches
 *   cache:status                  Show cache file information
 *
 * Managed caches:
 *
 *  - the bootstrap discovery cache (`vendor/azera-bootstrap.php`);
 *  - the Clarity compiled template cache (`sys_get_temp_dir()/clarity`);
 *  - the AOP proxy cache (`sys_get_temp_dir()/azera_aop`, or whatever
 *    `AppContext::setAopCacheDir()` selected).
 *
 * Compiled caches keep one file per template or proxied class and replace it in place.
 * They do not accumulate files, so `cache:clear` is only needed to reset an untrusted
 * cache.
 *
 * AOP proxy headers let warm loads skip generation. Files are rewritten only when their
 * emitted body changes. Invalidating a file discards its shared OPcache `op_array`
 * (about 1.7 KB of `wasted_shared_memory` per invalidation in measurements), so the
 * stable path limits this cost to actual changes.
 *
 * Options:
 *   --only=<target>    Only act on one cache: "bootstrap", "clarity" or "aop"
 *   --path=<dir>       Custom cache directory for the selected target
 *
 * Examples:
 *   cache:clear
 *   cache:clear --only=bootstrap
 *   cache:clear --only=clarity --path=/tmp/my-cache
 *   cache:clear --only=aop
 *   cache:status
 */
class CacheTask extends Task
{
    private const BOOTSTRAP_CACHE_NAME = 'azera-bootstrap.php';

    /**
     * Clear the selected caches.
     */
    public function clearAction(): void
    {
        $projectRoot = $this->console->findComposerRoot();
        $only        = $this->option('only');
        $cleared     = ['bootstrap' => 0, 'clarity' => 0, 'aop' => 0];

        if ($only === null || $only === 'bootstrap') {
            $cleared['bootstrap'] = $this->clearBootstrapCache($projectRoot);
        }

        if ($only === null || $only === 'clarity') {
            $cleared['clarity'] = $this->clearClarityCache();
        }

        if ($only === null || $only === 'aop') {
            $cleared['aop'] = $this->clearAopCache();
        }

        $total = array_sum($cleared);
        if ($total === 0) {
            $this->muted('No cache files found to clear.');
            return;
        }

        $parts = [];
        if ($cleared['bootstrap'] > 0) {
            $parts[] = $cleared['bootstrap'] . ' bootstrap';
        }
        if ($cleared['clarity'] > 0) {
            $parts[] = $cleared['clarity'] . ' template';
        }
        if ($cleared['aop'] > 0) {
            $parts[] = $cleared['aop'] . ' AOP proxy';
        }
        $this->success('Cleared ' . implode(' + ', $parts) . ' cache file(s).');
    }

    /**
     * Report existing cache files.
     */
    public function statusAction(): void
    {
        $projectRoot = $this->console->findComposerRoot();

        $this->line($this->style('Cache Status', 'bold', 'bgreen'));
        $this->line('');

        // Bootstrap cache
        $this->printBootstrapStatus($projectRoot);

        // Clarity template cache
        $this->printClarityStatus();

        // AOP proxy cache
        $this->printAopStatus();
    }

    // -------------------------------------------------------------------------
    //  Bootstrap cache
    // -------------------------------------------------------------------------

    private function clearBootstrapCache(?string $projectRoot): int
    {
        if ($projectRoot === null) {
            $this->muted('No project root found — skipping bootstrap cache.');
            return 0;
        }

        $cacheFile = $projectRoot . '/vendor/' . self::BOOTSTRAP_CACHE_NAME;
        if (!is_file($cacheFile)) {
            return 0;
        }

        unlink($cacheFile);
        $this->muted("Deleted {$cacheFile}");
        return 1;
    }

    private function printBootstrapStatus(?string $projectRoot): void
    {
        $label = $this->style('bootstrap', 'cyan');
        if ($projectRoot === null) {
            $this->writeln("  {$label}  " . $this->style('project root not found', 'yellow'));
            return;
        }

        $cacheFile = $projectRoot . '/vendor/' . self::BOOTSTRAP_CACHE_NAME;
        if (!is_file($cacheFile)) {
            $this->writeln("  {$label}  " . $this->style('not found (will regenerate on next boot)', 'gray'));
            return;
        }

        $size = filesize($cacheFile);
        $time = date('Y-m-d H:i:s', filemtime($cacheFile));
        $this->writeln("  {$label}  {$size} bytes, modified {$time}");
    }

    // -------------------------------------------------------------------------
    //  Clarity template cache
    // -------------------------------------------------------------------------

    private function getClarityCachePath(): string
    {
        $custom = $this->option('path');
        if ($custom !== null && is_dir($custom)) {
            return rtrim($custom, '/\\');
        }
        try {
            return AppContext::instance()->view()->getCachePath();
        } catch (\Throwable) {
            return '';
        }
    }

    private function clearClarityCache(): int
    {
        $dir = $this->getClarityCachePath();
        if (!is_dir($dir)) {
            return 0;
        }

        $count    = 0;
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            /** @var \SplFileInfo $file */
            if ($file->isFile() && str_ends_with($file->getFilename(), '.php')) {
                unlink($file->getRealPath());
                $count++;
            }
        }

        if ($count > 0) {
            $this->muted("Deleted {$count} compiled template file(s) from {$dir}");
        }

        return $count;
    }

    // -------------------------------------------------------------------------
    //  AOP proxy cache
    // -------------------------------------------------------------------------

    /**
     * Return the AOP proxy cache directory, or null when unavailable.
     *
     * Use the shared context's configured path so the CLI targets the application's
     * cache, including a custom `setAopCacheDir()` path.
     */
    private function getAopCacheDir(): ?string
    {
        $custom = $this->option('path');

        if ($custom !== null) {
            return is_dir($custom) ? rtrim($custom, '/\\') : null;
        }

        try {
            return AppContext::instance()->aopCacheDir();
        } catch (\Throwable) {
            // If the context cannot provide the path, use the documented default.
            $default = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'azera_aop';

            return is_dir($default) ? $default : null;
        }
    }

    /**
     * Delete generated proxies and leftover metadata from the cache directory.
     *
     * This is a full reset, not incremental cleanup. Use it for an untrusted or
     * outdated cache; proxies regenerate on their next instantiation.
     */
    private function clearAopCache(): int
    {
        $dir = $this->getAopCacheDir();

        if ($dir === null || !is_dir($dir)) {
            return 0;
        }

        $count = 0;

        foreach (glob($dir . DIRECTORY_SEPARATOR . 'Proxy_*.php') ?: [] as $file) {
            // Invalidate before unlinking so OPcache can release the shared bytecode.
            if (function_exists('opcache_invalidate')) {
                @opcache_invalidate($file, true);
            }

            if (@unlink($file)) {
                $count++;
            }
        }

        // Remove pointer files, manifests, and temporary files left by earlier layouts.
        foreach (glob($dir . DIRECTORY_SEPARATOR . '{Proxy_*.ptr,manifest_*,azera_aop_*}', GLOB_BRACE) ?: [] as $tmp) {
            @unlink($tmp);
        }

        if ($count > 0) {
            $this->muted("Deleted {$count} generated proxy file(s) from {$dir}");
        }

        return $count;
    }

    /**
     * Report proxy file count and total size; one file represents one proxied class.
     */
    private function printAopStatus(): void
    {
        $label = $this->style('aop', 'cyan');
        $dir   = $this->getAopCacheDir();

        if ($dir === null) {
            $this->writeln("  {$label}  " . $this->style('eval() — no proxy files are written', 'gray'));
            return;
        }

        if (!is_dir($dir)) {
            $this->writeln("  {$label}  " . $this->style('cache directory not found', 'gray'));
            return;
        }

        $files = glob($dir . DIRECTORY_SEPARATOR . 'Proxy_*.php') ?: [];
        $bytes = 0;

        foreach ($files as $file) {
            $bytes += (int) @filesize($file);
        }

        if ($files === []) {
            $this->writeln("  {$label}  " . $this->style('empty', 'gray'));
            return;
        }

        $sizeStr = $bytes > 1024 * 1024
            ? round($bytes / 1024 / 1024, 1) . ' MB'
            : ($bytes > 1024 ? round($bytes / 1024, 1) . ' KB' : $bytes . ' bytes');

        $this->writeln("  {$label}  " . count($files) . " proxy file(s), {$sizeStr}, in {$dir}");

        $legacy = $this->countLegacyProxies($files);

        if ($legacy > 0) {
            $this->writeln("  {$label}  " . $this->style(
                "{$legacy} written by an earlier release — `cache:clear --only=aop` removes them",
                'yellow',
            ));
        }
    }

    /**
     * Count proxy files this generator cannot read.
     *
     * These legacy files should be removed with `cache:clear --only=aop`.
     *
     * @param list<string> $files
     */
    private function countLegacyProxies(array $files): int
    {
        if (!class_exists(\Azera\Aop\ProxyFactory::class)) {
            return 0;
        }

        $legacy = 0;

        foreach ($files as $file) {
            if (!\Azera\Aop\ProxyFactory::isCurrentProxyFile($file)) {
                $legacy++;
            }
        }

        return $legacy;
    }

    private function printClarityStatus(): void
    {
        $dir   = $this->getClarityCachePath();
        $label = $this->style('clarity', 'cyan');

        if (!is_dir($dir)) {
            $this->writeln("  {$label}  " . $this->style('cache directory not found', 'gray'));
            return;
        }

        $count = 0;
        $bytes = 0;

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            /** @var \SplFileInfo $file */
            if (!$file->isFile() || !str_ends_with($file->getFilename(), '.php')) {
                continue;
            }

            $count++;
            $bytes += $file->getSize();
        }

        if ($count === 0) {
            $this->writeln("  {$label}  " . $this->style('empty', 'gray'));
            return;
        }

        $sizeStr = $bytes > 1024 * 1024
            ? round($bytes / 1024 / 1024, 1) . ' MB'
            : ($bytes > 1024 ? round($bytes / 1024, 1) . ' KB' : $bytes . ' bytes');

        // One cache file represents one template.
        $this->writeln("  {$label}  {$count} compiled template(s), {$sizeStr}");
    }
}