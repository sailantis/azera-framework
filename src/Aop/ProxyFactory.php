<?php

namespace Azera\Aop;

use ReflectionClass;
use ReflectionMethod;

/**
 * Builds proxies that run advised methods through interceptor pipelines.
 *
 * A proxy extends the target and is the service instance. Overridden methods
 * delegate to `parent::method()`; unadvised methods remain inherited.
 *
 * `buildProxyClass()` memoizes by namespace and target class before reflection,
 * then checks for a loaded class before file I/O. Disk caching keeps one file per
 * class whose metadata header lets a warm load skip generation.
 * Deterministic class names allow OPcache reuse (see `loadCachedProxyClass()`).
 *
 * With no interceptors registered, no proxy is built. An unadvised class
 * costs one attribute check; an advised class with no advised methods costs one
 * reflection scan and returns the raw target.
 */
class ProxyFactory
{
    /**
     * Increment when generated code or cache layout changes.
     *
     * The version is folded into the class name and recorded in each file's header,
     * so a bump declares new classes and makes every existing file read as stale.
     *
     * v2: deterministic class names.
     * v3: direct interceptor calls, reference-preserving arguments, no per-call chain
     *     building or reflection.
     * v4: one Invocation through a precomposed, per-method memoized Pipeline.
     * v5: runtime-managed terminal closures for clone/serialization safety; per-factory
     *     interceptor namespaces.
     * v6: advice arguments embedded in source, so changes produce a new digest.
     * v7: pre-reflection memoization and source signatures, with per-class pointers
     *     naming content-addressed bodies.
     * v8: one file per class holding its metadata header, replacing the pointer plus
     *     body pair; an unchanged proxy is never rewritten.
     */
    private const GENERATOR_VERSION = 8;

    /**
     * Opens the metadata comment on the line after `<?php`.
     *
     * `json_encode()` escapes `/`, so the record can never contain the `*\/`
     * sequence that would close the comment early.
     */
    private const HEADER_PREFIX = '/*azera-aop:';

    /**
     * Bytes read to reach the metadata header before requiring a proxy file.
     *
     * The header holds class names and the interceptor key, so the window must
     * cover a large advice set; an unterminated header simply reads as absent.
     */
    private const HEADER_READ_BYTES = 4096;

    /** @var array<class-string<Advice>, InterceptorInterface> */
    private array $interceptors = [];

    /**
     * Interceptor namespace embedded in generated proxies.
     *
     * Derived from the cache directory for stable, factory-specific lookup.
     */
    private ?string $namespace = null;

    /** @var array<string, class-string|null> Keyed by `<namespace>\0<class>` â€” never by body digest. */
    private array $proxyClassCache = [];

    /** @var array<string, class-string> In-process registry: `<namespace>\0<class>` => loaded proxy class */
    private static array $loadedProxies = [];

    /** Cache directory for file-based proxy generation. Null = use eval(). */
    private ?string $cacheDir = null;

    /**
     * Register the interceptor for one advice class, replacing any previous one.
     *
     * The resolved map is published to {@see AopRuntime} so generated proxies can
     * resolve their precomposed chains without holding a factory reference.
     */
    public function register(string $adviceClass, InterceptorInterface $interceptor): void
    {
        $this->interceptors[$adviceClass] = $interceptor;

        // Advice changes affect generated bodies, so clear the pre-reflection memo.
        // AppContext replaces the factory too; direct users need this reset.
        $this->proxyClassCache = [];

        AopRuntime::setInterceptor($this->namespace(), $adviceClass, $interceptor);
    }

    /**
     * The namespace a factory publishing from `$dir` will use.
     *
     * Static and single-sourced: the namespace is baked into generated source and
     * keys the proxy files, so a caller reasoning about a directory it has no
     * factory for (a maintenance command) must derive exactly the same string.
     * Normalisation lives here, not in each caller.
     *
     * @param string|null $dir Cache directory, or null for `eval()`.
     */
    public static function namespaceFor(?string $dir): string
    {
        return 'factory:' . ($dir !== null ? rtrim($dir, '/\\') : 'eval');
    }

    /**
     * The namespace this factory publishes under.
     *
     * Lazily derived so `register()` before `setCacheDir()` still lands somewhere
     * sane, and so `setCacheDir()` can move a factory to its final namespace.
     * `AppContext::proxyFactory()` sets the directory first, then registers.
     */
    public function namespace(): string
    {
        return $this->namespace ??= self::namespaceFor($this->cacheDir);
    }

    /**
     * Set the cache directory for file-based proxy generation.
     *
     * When set, proxy classes are written to disk as PHP files and `require`d,
     * allowing OPcache to cache them. When null (default), `eval()` is used.
     *
     * @param string|null $dir Cache directory, or null to use eval().
     */
    public function setCacheDir(?string $dir): void
    {
        $this->cacheDir = $dir !== null ? rtrim($dir, '/\\') : null;

        // The namespace is embedded in source, so update it and reset the memo.
        $this->namespace = self::namespaceFor($this->cacheDir);
        $this->proxyClassCache = [];

        if ($this->interceptors !== []) {
            AopRuntime::setInterceptors($this->namespace, $this->interceptors);
        }
    }

    public function getCacheDir(): ?string
    {
        return $this->cacheDir;
    }

    public function hasInterceptors(): bool
    {
        return $this->interceptors !== [];
    }

    /**
     * Return the proxy file path, or null when disk caching is disabled.
     *
     * The path depends on the namespace and target class only, so tooling can
     * locate or warm the exact cache file without generating anything.
     */
    public function proxyPath(ReflectionClass $ref): ?string
    {
        return $this->cacheDir === null ? null : $this->proxyFileFor($this->cacheDir, $ref->getName());
    }

    /**
     * Build a proxy class, or return null if no methods need interception.
     *
     * Disk-backed proxies are required from file for OPcache; eval mode creates
     * an anonymous class.
     *
     * @return class-string|null
     */
    public function buildProxyClass(ReflectionClass $ref): ?string
    {
        $className = $ref->getName();

        // Check the per-factory memo before reflection or generation. PHP does not
        // refresh attributes for loaded classes; register() and setCacheDir() clear
        // this cache when advice or namespace changes, so (namespace, class) suffices.
        // The process-wide registry below uses a separate key.
        $cacheKey = $this->namespace() . "\0" . $className;

        if (array_key_exists($cacheKey, $this->proxyClassCache)) {
            return $this->proxyClassCache[$cacheKey];
        }

        // Reuse a proxy already loaded in this process without reflection or I/O.
        $registryKey = $this->registryKey($className);

        if (isset(self::$loadedProxies[$registryKey])) {
            return $this->proxyClassCache[$cacheKey] = self::$loadedProxies[$registryKey];
        }

        if ($this->cacheDir !== null) {
            $proxyClass = $this->loadCachedProxyClass($ref);
        } else {
            $advisedMethods = $this->collectAdvisedMethods($ref);

            if ($advisedMethods === []) {
                return $this->proxyClassCache[$cacheKey] = null;
            }

            // Without a cache directory, create an anonymous proxy with eval().
            $evalCode   = $this->buildEvalCode($className, $this->generateProxyCode($ref, $advisedMethods));
            $instance   = eval($evalCode);
            $proxyClass = get_class($instance);
        }

        if ($proxyClass === null) {
            return $this->proxyClassCache[$cacheKey] = null;
        }

        self::$loadedProxies[$registryKey] = $proxyClass;

        return $this->proxyClassCache[$cacheKey] = $proxyClass;
    }

    /**
     * Load the cached proxy when its header matches the source and advice map.
     *
     * Each class has one `Proxy_<key>.php` file, keyed by namespace and class. Its
     * first lines carry a metadata header: generator version, target class, proxy
     * class, advice map, and source `mtime:size`. Missing or foreign headers trigger
     * generation.
     *
     * A matching signature and advice map skip generation. The signature is a hint:
     * source edits preserving both mtime and size may reuse the previous body. The
     * cache directory is the trust boundary (`0700`, checked by
     * {@see self::assertSafeCacheDir()}).
     *
     * @param ReflectionClass<object> $ref
     * @return class-string|null
     */
    private function loadCachedProxyClass(ReflectionClass $ref): ?string
    {
        $className = $ref->getName();
        $dir       = $this->cacheDir;
        \assert($dir !== null);

        $file      = $this->proxyFileFor($dir, $className);
        $signature = $this->sourceSignature($ref);

        // Reuse the file when its header still describes the current source and
        // interceptor map. Without a signature there is no evidence the file
        // matches the metadata this metadata scan would emit.
        if ($signature !== null) {
            $header = self::readHeader($file);

            if ($header !== null
                && $header['class'] === $className
                && $header['map'] === $this->interceptorKey()
                && $header['sig'] === $signature
                && str_starts_with($header['proxy'], 'AzeraAopProxy_'
                    . str_replace('\\', '_', $className) . '_')
            ) {
                clearstatcache(true, $file);

                // Avoid requiring a class already declared in this process.
                if (class_exists($header['proxy'], false)) {
                    return $header['proxy'];
                }

                /** @var class-string $loaded */
                $loaded = require $file;

                if ($loaded === $header['proxy']) {
                    return $loaded;
                }
            }
        }

        $advisedMethods = $this->collectAdvisedMethods($ref);

        if ($advisedMethods === []) {
            return null;
        }

        $methodsCode = $this->generateProxyCode($ref, $advisedMethods);

        return $this->emitProxyClass($ref, $methodsCode, $signature);
    }

    /**
     * Publish and load a proxy from its generated method body.
     *
     * @param ReflectionClass<object> $ref
     * @return class-string
     */
    private function emitProxyClass(ReflectionClass $ref, string $methodsCode, ?string $signature): string
    {
        $className = $ref->getName();
        $dir       = $this->cacheDir;
        \assert($dir !== null);

        $digest         = $this->proxyDigest($className, $methodsCode);
        $proxyClassName = $this->proxyClassNameFor($className, $digest);
        $cacheFile      = $this->proxyFileFor($dir, $className);

        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new \RuntimeException("Unable to create AOP proxy cache directory: {$dir}");
        }

        $this->assertSafeCacheDir($dir);

        clearstatcache(true, $cacheFile);

        $current  = is_file($cacheFile) ? self::readHeader($cacheFile) : null;
        $sameBody = $current !== null && $current['proxy'] === $proxyClassName;

        // Rewrite only when the bytes would differ. A matching class name proves the
        // body below the header is already current, so a header-only change must keep
        // the file's mtime: OPcache revalidates on mtime, and recompiling identical
        // bytecode is exactly the waste this layout exists to avoid.
        if (!$sameBody
            || $current['sig'] !== $signature
            || $current['map'] !== $this->interceptorKey()
        ) {
            $this->writeProxyFile(
                $cacheFile,
                $dir,
                $this->buildFileCode($proxyClassName, $className, $methodsCode, $signature),
                invalidate: !$sameBody,
                keepMtime: $sameBody ? @filemtime($cacheFile) : null,
            );
        }

        // Another factory may already have declared this identical proxy.
        if (class_exists($proxyClassName, false)) {
            return $proxyClassName;
        }

        // The digest in the class name identifies the expected body; avoid rereading
        // the file to verify it.
        /** @var class-string $loaded */
        $loaded = require $cacheFile;

        if ($loaded !== $proxyClassName) {
            // Replace a mismatched body and invalidate its possibly planted OPcache entry.
            $this->writeProxyFile(
                $cacheFile,
                $dir,
                $this->buildFileCode($proxyClassName, $className, $methodsCode, $signature),
                invalidate: true,
            );

            /** @var class-string $loaded */
            $loaded = require $cacheFile;
        }

        return $loaded;
    }

    /**
     * Return the source `mtime:size` signature, or null if it is incomplete.
     *
     * This hint skips generation but is not a cache key. Classes without a source
     * file or with methods from multiple files (such as traits) have no usable signature.
     */
    private function sourceSignature(ReflectionClass $ref): ?string
    {
        $file = $ref->getFileName();

        if ($file === false || $file === '') {
            return null;
        }

        // Trait methods may come from a file this class signature does not cover.
        foreach ($ref->getMethods(ReflectionMethod::IS_PUBLIC | ReflectionMethod::IS_PROTECTED) as $method) {
            if ($method->getFileName() !== $file) {
                return null;
            }
        }

        clearstatcache(true, $file);

        $mtime = @filemtime($file);
        $size  = @filesize($file);

        if ($mtime === false || $size === false) {
            return null;
        }

        return $mtime . ':' . $size;
    }

    /**
     * Return the proxy file for a target class.
     *
     * Keyed by namespace and class only, so a generator or advice change reuses the
     * same path; its header then reads as a mismatch and the file is replaced.
     */
    private function proxyFileFor(string $dir, string $className): string
    {
        $key = hash('xxh3', $this->namespace() . "\0" . $className);

        return $dir . DIRECTORY_SEPARATOR . "Proxy_{$key}.php";
    }

    /**
     * Read a proxy file's metadata header, or return null when there is none.
     *
     * Only the first {@see HEADER_READ_BYTES} are read: the header precedes the
     * class, so a proxy never has to be loaded to decide whether it is current.
     *
     * @return array{proxy: class-string, class: string, map: string, sig: string|null}|null
     */
    private static function readHeader(string $file): ?array
    {
        clearstatcache(true, $file);

        $raw = @file_get_contents($file, false, null, 0, self::HEADER_READ_BYTES);

        if (!is_string($raw) || !str_starts_with($raw, '<?php')) {
            return null;
        }

        $start = strpos($raw, self::HEADER_PREFIX);

        if ($start === false) {
            return null;
        }

        $start += strlen(self::HEADER_PREFIX);
        $end    = strpos($raw, '*/', $start);

        if ($end === false) {
            return null;
        }

        $data = @json_decode(substr($raw, $start, $end - $start), true);

        if (!is_array($data)
            || ($data['v'] ?? null) !== self::GENERATOR_VERSION
            || !is_string($data['proxy'] ?? null)
            || $data['proxy'] === ''
            || !is_string($data['class'] ?? null)
            || $data['class'] === ''
        ) {
            return null;
        }

        $sig = $data['sig'] ?? null;
        $map = $data['map'] ?? null;

        return [
            'proxy' => $data['proxy'],
            'class' => $data['class'],
            'map'   => is_string($map) ? $map : '',
            'sig'   => is_string($sig) ? $sig : null,
        ];
    }

    /**
     * Build the metadata header written above a proxy class.
     *
     * Kept out of the class body and out of the digest: it changes whenever the
     * source signature does, which must not mint a new class name.
     */
    private function buildHeader(string $proxyClass, string $className, ?string $signature): string
    {
        return self::HEADER_PREFIX . (string) json_encode([
            'v'     => self::GENERATOR_VERSION,
            'proxy' => $proxyClass,
            'class' => $className,
            'map'   => $this->interceptorKey(),
            'sig'   => $signature,
        ]) . '*/';
    }

    /**
     * Atomically write a proxy and backdate it for immediate OPcache caching.
     *
     * The path is stable per class, so invalidate only when the declared class
     * (and therefore the body) changes. A rewrite that leaves the body alone keeps
     * the previous mtime so OPcache does not discard a still-valid op_array.
     *
     * @param int|null $keepMtime Timestamp to restore after writing, or null for a new body.
     */
    private function writeProxyFile(
        string $cacheFile,
        string $dir,
        string $contents,
        bool $invalidate = false,
        ?int $keepMtime = null,
    ): void {
        if ($invalidate && function_exists('opcache_invalidate')) {
            // Invalidate before replacing the bytes at this path.
            @opcache_invalidate($cacheFile, true);
        }

        $tmp = @tempnam($dir, 'azera_aop_');

        if ($tmp === false) {
            throw new \RuntimeException("Unable to create a temporary file in {$dir}");
        }

        if (@file_put_contents($tmp, $contents, LOCK_EX) === false) {
            @unlink($tmp);
            throw new \RuntimeException("Unable to write AOP proxy file: {$cacheFile}");
        }

        @chmod($tmp, 0600);

        if (!@rename($tmp, $cacheFile)) {
            @unlink($tmp);
            throw new \RuntimeException("Unable to move AOP proxy file into place: {$cacheFile}");
        }

        clearstatcache(true, $cacheFile);

        if ($keepMtime !== null) {
            @touch($cacheFile, $keepMtime);
            clearstatcache(true, $cacheFile);

            return;
        }

        $this->backdateForOpcache($cacheFile);
    }

    /**
     * Return whether a proxy file carries a header this generator can read.
     *
     * A file without one was written by an earlier layout and will be replaced in
     * place the next time its class is proxied; nothing reads it. Exposed so
     * `cache:status` counts those leftovers from a cold CLI, without reimplementing
     * the header format or needing a class list.
     *
     * @internal
     */
    public static function isCurrentProxyFile(string $path): bool
    {
        return self::readHeader($path) !== null;
    }

    /**
     * Return a stable identity for the registered advice classes.
     *
     * Sorting makes the key independent of registration order; generated method
     * bodies preserve advice declaration order.
     */
    private function interceptorKey(): string
    {
        $advice = array_keys($this->interceptors);
        sort($advice);

        return implode(',', $advice);
    }

    /**
     * Return the process-wide key, including the advice map.
     *
     * Different maps can generate proxies with different advised methods.
     */
    private function registryKey(string $className): string
    {
        return $this->namespace() . "\0" . $className . "\0" . $this->interceptorKey();
    }

    /**
     * Hash the generator version, target class, and emitted method body.
     */
    private function proxyDigest(string $className, string $methodsCode): string
    {
        return hash('xxh3', self::GENERATOR_VERSION . "\0" . $className . "\0" . $methodsCode);
    }

    /**
     * Derive the declared class name so the loader can check it without reading the file.
     */
    private function proxyClassNameFor(string $className, string $digest): string
    {
        return 'AzeraAopProxy_' . str_replace('\\', '_', $className) . '_' . $digest;
    }

    /**
     * Backdate new files past OPcache's protection window for immediate caching.
     */
    private function backdateForOpcache(string $file): void
    {
        $window = @ini_get('opcache.file_update_protection');

        // OPcache is unavailable; no backdating is needed.
        if ($window === false) {
            return;
        }

        @touch($file, time() - max(0, (int) $window) - 1);
        clearstatcache(true, $file);
    }

    /**
     * Reject cache directories writable by other users.
     *
     * @todo Move this to a security review task
     */
    private function assertSafeCacheDir(string $dir): void
    {
        if (\DIRECTORY_SEPARATOR === '\\') {
            // POSIX mode bits are unavailable on Windows; tempnam provides the control.
            return;
        }

        $perms = @fileperms($dir);
        if ($perms === false) {
            throw new \RuntimeException("Unable to stat AOP proxy cache directory: {$dir}");
        }

        if (($perms & 0x0022) !== 0) {
            throw new \RuntimeException(
                "AOP proxy cache directory is group/world writable, refusing to load executable code from it: {$dir}"
            );
        }
    }

    /**
     * Collect advised public and protected methods reachable from the target class.
     *
     * Inherited methods are included: `Advised` is inherited by the engine, so a
     * subclass of an advised class must keep the advice. Overrides delegate via
     * `parent::`, which reaches the original declaration.
     *
     * Advice arguments are read at build time and embedded in generated source.
     *
     * @return array<string, array{method: ReflectionMethod, advices: array<class-string<Advice>, array<string, mixed>>}>
     */
    private function collectAdvisedMethods(ReflectionClass $ref): array
    {
        $advised = [];

        foreach ($ref->getMethods(ReflectionMethod::IS_PUBLIC | ReflectionMethod::IS_PROTECTED) as $method) {
            if ($method->isConstructor() || $method->isDestructor()) {
                continue;
            }
            if ($method->isStatic()) {
                continue;
            }
            // Inherited methods are included: `Advised` is inherited by the engine,
            // so a subclass of an advised class must keep the advice. `getMethods()`
            // returns each method once, under its most-derived declaration, so an
            // override that drops the attribute is correctly left unadvised.

            /** @var array<class-string<Advice>, array<string, mixed>> $matchingAdvices */
            $matchingAdvices = [];

            foreach ($method->getAttributes() as $attr) {
                $attrClass = $attr->getName();

                if (!is_subclass_of($attrClass, Advice::class) && $attrClass !== Advice::class) {
                    continue;
                }

                if (isset($this->interceptors[$attrClass])) {
                    $matchingAdvices[$attrClass] = $this->adviceArguments(
                        $attr,
                        $attrClass,
                        $ref->getName(),
                        $method->getName(),
                    );
                }
            }

            if ($matchingAdvices !== []) {
                if ($method->isFinal() && $ref->isFinal()) {
                    // Report this before the generated proxy fails to load.
                    throw new \RuntimeException(
                        "Cannot apply AOP advice to {$ref->getName()}::{$method->getName()}:"
                        . ' the class and the method are both final, so no proxy can override it.'
                    );
                }
                if ($method->isFinal()) {
                    // Report the attributed final method before proxy generation.
                    throw new \RuntimeException(
                        "Cannot apply AOP advice to {$ref->getName()}::{$method->getName()}:"
                        . ' the method is final and cannot be overridden by a proxy.'
                        . ' Remove `final`, or call the logic directly instead of via an advice attribute.'
                    );
                }

                $advised[$method->getName()] = [
                    'method'  => $method,
                    'advices' => $matchingAdvices,
                ];
            }
        }

        if ($advised !== [] && $ref->isFinal()) {
            throw new \RuntimeException(
                "Cannot apply AOP advice to {$ref->getName()}: the class is final, so no proxy"
                . ' can extend it. Remove `final`, or call the logic directly instead of via an advice attribute.'
            );
        }

        return $advised;
    }

    /**
     * Read and validate advice arguments for generated source.
     *
     * Preserve named and positional forms. Values must round-trip as stable PHP
     * literals because they affect the proxy digest; reject objects whose
     * `var_export()` output may require an unavailable `__set_state()`.
     *
     * @param \ReflectionAttribute<object> $attribute The advice attribute.
     * @param class-string<Advice>         $adviceClass The advice class it instantiates.
     * @param string                       $class  Target class, for error messages.
     * @param string                       $method Target method, for error messages.
     * @return array<string|int, mixed> Constructor arguments, ready to spread.
     */
    private function adviceArguments(
        \ReflectionAttribute $attribute,
        string $adviceClass,
        string $class,
        string $method,
    ): array {
        $arguments = $attribute->getArguments();

        foreach ($arguments as $name => $value) {
            if (self::isExportable($value)) {
                continue;
            }

            throw new \RuntimeException(sprintf(
                'Cannot bake the arguments of advice [%s] on %s::%s() into a proxy: $%s holds %s, which '
                . 'cannot be expressed as a stable PHP literal in the generated proxy. Attribute arguments '
                . 'must be scalars, arrays, enum cases, class constants or null.',
                $adviceClass,
                $class,
                $method,
                (string) $name,
                get_debug_type($value),
            ));
        }

        return $arguments;
    }

    /**
     * Return whether a value is a stable PHP literal supported by the proxy.
     *
     * Scalars, null, enums, and arrays of supported values are accepted; other
     * objects are rejected.
     */
    private static function isExportable(mixed $value): bool
    {
        if ($value === null || is_scalar($value) || $value instanceof \UnitEnum) {
            return true;
        }

        if (is_array($value)) {
            foreach ($value as $item) {
                if (!self::isExportable($item)) {
                    return false;
                }
            }

            return true;
        }

        return false;
    }

    /**
     * Generate method overrides for eval or file-based proxies.
     *
     * Embedded advice arguments make attribute changes alter the body digest.
     */
    private function generateProxyCode(ReflectionClass $ref, array $advisedMethods): string
    {
        $methods = [];
        foreach ($advisedMethods as $info) {
            $methods[] = $this->generateMethodOverride($info['method'], $info['advices']);
        }

        return implode("\n\n", $methods);
    }

    /** Build the source for an anonymous eval-based proxy. */
    private function buildEvalCode(string $parentClass, string $methodsCode): string
    {
        return "return new class extends \\{$parentClass} {\n{$methodsCode}\n};";
    }

    /**
     * Build a file-ready PHP source string for a named proxy class.
     *
     * The metadata header goes above the class and is excluded from the digest, so
     * a source-signature change updates the file without minting a new class name.
     *
     * @param string $proxyClassName  The named class to declare.
     * @param string $parentClass     The target class to extend.
     * @param string $methodsCode     Generated method overrides.
     * @param string|null $signature  Source `mtime:size`, or null when unavailable.
     * @return string Complete PHP file contents (with <?php).
     */
    private function buildFileCode(
        string $proxyClassName,
        string $parentClass,
        string $methodsCode,
        ?string $signature = null,
    ): string {
        // Prefix the fully qualified parent name for global namespace resolution.
        return "<?php\n"
            . $this->buildHeader($proxyClassName, $parentClass, $signature) . "\n"
            . "class {$proxyClassName} extends \\{$parentClass}\n"
            . "{\n{$methodsCode}\n}\n"
            . "return '{$proxyClassName}';\n";
    }

    /**
     * Generate an advised override that uses the memoized per-method plan.
     *
     * Create the parent-call terminal per invocation and declare no proxy
     * properties, preserving clone, serialization, and property-collision safety.
     * Preserve argument references; invoke void pipelines without `return`.
     */
    private function generateMethodOverride(ReflectionMethod $method, array $advices): string
    {
        $methodName    = $method->getName();
        $targetClass   = $method->getDeclaringClass()->getName();
        $params        = $this->generateParameterList($method);
        $argsArray     = $this->generateArgsArray($method);
        $returnType    = $this->generateReturnType($method);
        $isVoid        = $this->isVoidMethod($method);
        $namespace     = var_export($this->namespace(), true);
        $adviceMap     = $this->generateAdviceMap($advices);
        $parameterList = $this->generateParameterNameList($method);

        $handle = "        \$__plan = \\Azera\\Aop\\AopRuntime::plan(\n"
            . "            namespace: {$namespace},\n"
            . "            class: " . var_export($targetClass, true) . ",\n"
            . "            method: " . var_export($methodName, true) . ",\n"
            . "            advice: {$adviceMap},\n"
            . "            parameterNames: {$parameterList},\n"
            . "        );\n"
            . "        \$__invocation = new \\Azera\\Aop\\Invocation(\n"
            . "            target: \$this,\n"
            . "            method: " . var_export($methodName, true) . ",\n"
            . "            identity: " . var_export($targetClass . '::' . $methodName, true) . ",\n"
            . "            args: {$argsArray},\n"
            . "            advice: \$__plan->advice,\n"
            . "            parameterNames: \$__plan->parameterNames,\n"
            . "        );\n"
            . "        \$__invocation->attributes[\\Azera\\Aop\\Pipeline::ATTR_CALLABLE] = fn(&...\$__a) => parent::{$methodName}(...\$__a);\n";

        $body = $isVoid
            ? $handle . "        \$__plan->pipeline->handle(\$__invocation);"
            : $handle . "        return \$__plan->pipeline->handle(\$__invocation);";

        return <<<PHP
    public function {$methodName}({$params}){$returnType}
    {
{$body}
    }
PHP;
    }

    /**
     * Emit advice classes and arguments in declaration order.
     *
     * Order determines pipeline nesting (the first advice is outermost).
     *
     * @param array<class-string<Advice>, array<string|int, mixed>> $advices
     */
    private function generateAdviceMap(array $advices): string
    {
        $entries = [];

        foreach ($advices as $adviceClass => $arguments) {
            $entries[] = var_export($adviceClass, true) . ' => ' . $this->exportArguments($arguments);
        }

        return '[' . implode(', ', $entries) . ']';
    }

    /**
     * Render constructor arguments, preserving named keys and positional order.
     *
     * @param array<string|int, mixed> $arguments
     */
    private function exportArguments(array $arguments): string
    {
        $parts = [];

        foreach ($arguments as $name => $value) {
            $parts[] = is_int($name)
                ? $this->exportValue($value)
                : var_export((string) $name, true) . ' => ' . $this->exportValue($value);
        }

        return '[' . implode(', ', $parts) . ']';
    }

    /**
     * Render a stable, single-line PHP literal.
     *
     * Compose arrays directly and use `var_export()` for scalar escaping; do not
     * normalize its output, which could alter whitespace inside strings.
     * Values must pass {@see self::isExportable()}.
     */
    private function exportValue(mixed $value): string
    {
        if (is_array($value)) {
            if (array_is_list($value)) {
                return '[' . implode(', ', array_map($this->exportValue(...), $value)) . ']';
            }

            $parts = [];

            foreach ($value as $key => $item) {
                $parts[] = (is_int($key) ? (string) $key : var_export((string) $key, true))
                    . ' => ' . $this->exportValue($item);
            }

            return '[' . implode(', ', $parts) . ']';
        }

        // var_export() emits scalars, null, and enum cases as stable literals.
        return var_export($value, true);
    }

    /** Return declared parameter names for cache-key placeholders. */
    private function generateParameterNameList(ReflectionMethod $method): string
    {
        $names = [];

        foreach ($method->getParameters() as $parameter) {
            $names[] = var_export($parameter->getName(), true);
        }

        return '[' . implode(', ', $names) . ']';
    }

    private function isVoidMethod(ReflectionMethod $method): bool
    {
        $type = $method->getReturnType();
        return $type instanceof \ReflectionNamedType && $type->getName() === 'void';
    }

    private function generateParameterList(ReflectionMethod $method): string
    {
        $params = [];
        foreach ($method->getParameters() as $param) {
            $parts = [];

            $type = $param->getType();
            if ($type !== null) {
                $parts[] = $this->renderType($type);
            }
            if ($param->isPassedByReference()) {
                $parts[] = '&';
            }
            if ($param->isVariadic()) {
                $parts[] = '...';
            }
            $parts[] = '$' . $param->getName();

            if ($param->isDefaultValueAvailable()) {
                $parts[] = '= ' . var_export($param->getDefaultValue(), true);
            } elseif ($param->allowsNull() && $type instanceof \ReflectionNamedType && !$type->isBuiltin()) {
                $parts[] = '= null';
            }

            $params[] = implode(' ', $parts);
        }
        return implode(', ', $params);
    }

    private function generateArgsArray(ReflectionMethod $method): string
    {
        $args = [];
        foreach ($method->getParameters() as $param) {
            $name = $param->getName();
            if ($param->isVariadic()) {
                // Spreading the variadic preserves references for the terminal call.
                $args[] = '...$' . $name;
            } elseif ($param->isPassedByReference()) {
                // Preserve the reference so mutations reach the caller.
                $args[] = '&$' . $name;
            } else {
                $args[] = '$' . $name;
            }
        }
        return '[' . implode(', ', $args) . ']';
    }

    private function generateReturnType(ReflectionMethod $method): string
    {
        $type = $method->getReturnType();
        if ($type === null) {
            return '';
        }
        return ': ' . $this->renderType($type);
    }

    private function renderType(\ReflectionType $type): string
    {
        if ($type instanceof \ReflectionNamedType) {
            $name = $type->getName();
            if ($type->allowsNull() && $name !== 'mixed' && $name !== 'null') {
                return '?' . $name;
            }
            return $name;
        }
        if ($type instanceof \ReflectionUnionType) {
            return implode('|', array_map($this->renderType(...), $type->getTypes()));
        }
        if ($type instanceof \ReflectionIntersectionType) {
            return implode('&', array_map($this->renderType(...), $type->getTypes()));
        }
        return '';
    }

    /** Return the interceptor registered for an advice class. */
    public function getInterceptor(string $adviceClass): InterceptorInterface
    {
        return $this->interceptors[$adviceClass];
    }
}
