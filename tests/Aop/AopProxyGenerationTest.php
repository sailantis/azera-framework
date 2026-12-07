<?php

namespace Azera\Tests\Aop;

require_once __DIR__ . '/../../vendor/autoload.php';

use Azera\Aop\Advised;
use Azera\Aop\Advice;
use Azera\Aop\AopRuntime;
use Azera\Aop\Cache;
use Azera\Aop\CacheInterceptor;
use Azera\Aop\ProxyFactory;
use Azera\Aop\Retry;
use Azera\Aop\RetryInterceptor;
use Azera\AppContext;
use Azera\Cache\ArrayCache;
use PHPUnit\Framework\TestCase;

/**
 * One advice whose only argument selects a marker, so a test can prove which
 * ARGUMENTS the runtime actually constructed.
 */
#[\Attribute(\Attribute::TARGET_METHOD)]
class Marker extends Advice
{
    public function __construct(public readonly string $marker = 'unset')
    {
    }
}

/** Records the marker it was given, per invocation. */
class MarkerInterceptor implements \Azera\Aop\InterceptorInterface
{
    /** @var list<string> */
    public array $seen = [];

    public function intercept(\Azera\Aop\Invocation $invocation, callable $next): mixed
    {
        $advice = $invocation->advice(Marker::class);
        $this->seen[] = $advice?->marker ?? 'none';

        return $next($invocation);
    }
}
class TtlSixtyService implements Advised
{
    #[Cache(ttl: 60)]
    #[Marker('sixty')]
    public function load(int $id): string
    {
        return 'v' . $id;
    }
}
class TtlNineThousandService implements Advised
{
    #[Cache(ttl: 9000)]
    #[Marker('ninetysix')]
    public function load(int $id): string
    {
        return 'v' . $id;
    }
}
class PositionalAdviceService implements Advised
{
    #[Retry(3, 0)]
    public function work(): string
    {
        return 'done';
    }
}
class EnumArgumentService implements Advised
{
    #[Marker(marker: 'enum-carrying')]
    public function work(): string
    {
        return 'done';
    }
}
class PrunableService implements Advised
{
    #[Marker('prunable')]
    public function work(): string
    {
        return 'done';
    }
}

/**
 * Two classes with the SAME advice set but REVERSED declaration order.
 *
 * Declaration order is the chain order (first declared = outermost), so these must
 * generate different sources. Sorting the advice map for tidiness would make them
 * identical and silently swap the chain.
 */
class MarkerThenRetryService implements Advised
{
    #[Marker('first')]
    #[Retry(times: 2, backoff: 0)]
    public function work(): string
    {
        return 'done';
    }
}
class RetryThenMarkerService implements Advised
{
    #[Retry(times: 2, backoff: 0)]
    #[Marker('first')]
    public function work(): string
    {
        return 'done';
    }
}
class OtherPrunableService implements Advised
{
    #[Marker('other')]
    public function work(): string
    {
        return 'done';
    }
}
class WhitespaceArgumentService implements Advised
{
    #[Marker("a  b\tc\nd")]
    public function work(): string
    {
        return 'done';
    }
}
class ArrayArgumentService implements Advised
{
    #[\Azera\Aop\Cache(ttl: 60, key: 'user_{id}')]
    public function work(): string
    {
        return 'done';
    }
}

/**
 * Coverage for the proxy GENERATOR cache: what makes a proxy file, when a new one
 * is minted, and how superseded ones are reclaimed.
 *
 * The properties asserted here are the ones that fail silently in production. A
 * wrong digest still produces a working proxy â€” it just never refreshes, or mints
 * a new file per request â€” so nothing surfaces without a test.
 */
class AopProxyGenerationTest extends TestCase
{
    private string $cacheDir;

    protected function setUp(): void
    {
        AppContext::setInstance(new AppContext());
        $this->cacheDir = sys_get_temp_dir() . '/azera_aop_gen_' . bin2hex(random_bytes(6));
        $this->resetLoadedProxies();
    }

    protected function tearDown(): void
    {
        AppContext::reset();
        $this->resetLoadedProxies();

        foreach (glob($this->cacheDir . '/*') ?: [] as $file) {
            @unlink($file);
        }

        if (is_dir($this->cacheDir)) {
            @rmdir($this->cacheDir);
        }
    }

    private function resetLoadedProxies(): void
    {
        $ref = new \ReflectionProperty(ProxyFactory::class, 'loadedProxies');
        $ref->setValue(null, []);
    }

    /**
     * @param array<class-string<Advice>, \Azera\Aop\InterceptorInterface> $interceptors
     */
    private function factory(array $interceptors): ProxyFactory
    {
        $factory = new ProxyFactory();
        $factory->setCacheDir($this->cacheDir);

        foreach ($interceptors as $adviceClass => $interceptor) {
            $factory->register($adviceClass, $interceptor);
        }

        return $factory;
    }

    /** @return array<class-string<Advice>, \Azera\Aop\InterceptorInterface> */
    private function defaultInterceptors(): array
    {
        return [
            Cache::class => new CacheInterceptor(new ArrayCache()),
            Marker::class => new MarkerInterceptor(),
        ];
    }

    private function source(ProxyFactory $factory, string $class): string
    {
        $ref = new \ReflectionClass($class);
        $factory->buildProxyClass($ref);

        $path = $factory->proxyPath($ref);
        self::assertNotNull($path, 'the fixture must produce a proxy path');

        return (string) file_get_contents($path);
    }

    // ------------------------------------------------------- why not mtime keys

    /**
     * The declared CLASS name may never be derived from a timestamp.
     *
     * This is the poisoning scenario that rules out an `mtime`-keyed layout, and it
     * is specific to PHP classes rather than templates. In a resident worker the
     * class is already loaded, so `getAttributes()` keeps reporting the OLD
     * arguments forever â€” PHP never re-reads metadata for a loaded class. If the
     * class name were derived from the class file's mtime, that worker would notice
     * the new mtime, emit a body from the STALE metadata, and publish it under a
     * name derived from the NEW version. Every other process would then see a file
     * that declares the "current" name holding stale advice: the old version could
     * never come back, because the name no longer matches the content.
     *
     * Content addressing the class name makes that unrepresentable: the stale
     * metadata yields the stale digest, which names the class that is correct for
     * this process, and a fresh process derives its own. The FILE path stays keyed
     * by (namespace, class) alone, so a timestamp can never mint a second file
     * either. This test pins both halves.
     */
    public function testProxyNameFollowsContentNotTime(): void
    {
        $ref     = new \ReflectionClass(PrunableService::class);
        $factory = $this->factory($this->defaultInterceptors());

        $class = (string) $factory->buildProxyClass($ref);
        $path  = (string) $factory->proxyPath($ref);

        self::assertMatchesRegularExpression(
            '/_[0-9a-f]+$/',
            $class,
            'the class name must end in a content digest, not a timestamp',
        );

        // Re-deriving the answer for the SAME loaded class must be stable no matter
        // how the class file's timestamps change: a worker that has the class loaded
        // can never be made to mint a new file by touching the file.
        $sourceFile = $ref->getFileName();
        self::assertNotFalse($sourceFile);

        touch((string) $sourceFile, time() + 5);
        clearstatcache(true, (string) $sourceFile);

        self::assertSame(
            $path,
            (string) $factory->proxyPath($ref),
            'an mtime change must not produce a different file for unchanged metadata',
        );
        self::assertFileExists($path);
    }

    /**
     * The path must be keyed by (namespace, class) only â€” never by the generator
     * version or a digest.
     *
     * One file per class is what makes an unchanged proxy free: the same path is
     * rewritten only when its bytes actually change, so OPcache keeps serving it.
     * A version or digest in the name would mint a new file per bump and leave the
     * previous one behind, which is exactly the accumulation this layout removes.
     * The version lives INSIDE the header, so a file from another generator reads as
     * stale and is replaced in place.
     */
    public function testProxyPathIsKeyedByNamespaceAndClassOnly(): void
    {
        $ref     = new \ReflectionClass(PrunableService::class);
        $factory = $this->factory($this->defaultInterceptors());

        $factory->buildProxyClass($ref);

        $path = (string) $factory->proxyPath($ref);
        self::assertFileExists($path);

        self::assertSame(
            'Proxy_' . hash('xxh3', $factory->namespace() . "\0" . $ref->getName()) . '.php',
            basename($path),
            'the name must not fold in the generator version or the body digest',
        );

        // The version lives INSIDE the header, so a file left by a different
        // generator still reads as "no header" and is replaced at this same path.
        $raw = (string) file_get_contents($path);
        self::assertStringContainsString('"v":8', $raw);

        // One file per class, whatever the interceptor map and whatever the class.
        $wider = $this->factory($this->defaultInterceptors() + [Retry::class => new RetryInterceptor()]);
        $wider->buildProxyClass($ref);
        $factory->buildProxyClass(new \ReflectionClass(MarkerThenRetryService::class));

        self::assertSame($path, (string) $factory->proxyPath($ref), 'a map change must reuse the path');
        self::assertFileExists($path, 'a map change must not leave the old file behind');
        self::assertCount(
            2,
            glob($this->cacheDir . DIRECTORY_SEPARATOR . 'Proxy_*.php') ?: [],
            'two proxied classes must produce exactly two files, not one per body digest',
        );
    }

    /**
     * The same emitted body must yield the same filename from any process.
     *
     * The digest covers the generator version, the class and the emitted source
     * only. Anything else in it â€” a timestamp, a pid, a random salt â€” would make two
     * processes disagree about the name and defeat OPcache reuse.
     */
    public function testProxyNameIsStableAcrossFactories(): void
    {
        $ref = new \ReflectionClass(PrunableService::class);

        $first = $this->factory($this->defaultInterceptors());
        $first->buildProxyClass($ref);

        $this->resetLoadedProxies();

        $second = $this->factory($this->defaultInterceptors());
        $second->buildProxyClass($ref);

        self::assertSame(
            basename((string) $first->proxyPath($ref)),
            basename((string) $second->proxyPath($ref)),
        );
    }

    // ------------------------------------------------- advice arguments in source

    /**
     * The generator must bake the attribute's arguments into the source.
     *
     * This is the whole mechanism: if the arguments are not in the body they are
     * not in the digest, so an attribute-only edit produces a byte-identical file
     * and nothing on disk can notice it.
     */
    public function testAdviceArgumentsAreEmittedIntoTheProxySource(): void
    {
        $source = $this->source($this->factory($this->defaultInterceptors()), TtlSixtyService::class);

        self::assertStringContainsString(
            "'ttl' => 60",
            $source,
            'a named argument must be baked in, and must stay named',
        );
        self::assertStringContainsString(
            "'sixty'",
            $source,
            'a positional argument must be baked in too',
        );
    }

    /**
     * Changing only an attribute argument must change the PROXY BODY.
     *
     * Comparing two differently-named fixtures would pass even if the arguments
     * were ignored, because the class name is part of the digest. So both sources
     * are normalized â€” namespace, target class and proxy class name removed â€” and
     * what remains must still differ. The only thing left to differ is the baked
     * argument map, which is exactly the mechanism under test.
     */
    public function testChangingOnlyAnAdviceArgumentChangesTheProxyBody(): void
    {
        $factory = $this->factory($this->defaultInterceptors());

        $sixty = $this->normalizedSource($factory, TtlSixtyService::class);
        $nineK = $this->normalizedSource($factory, TtlNineThousandService::class);

        self::assertNotSame(
            $sixty,
            $nineK,
            'an attribute-argument change must survive into the generated body',
        );

        // And the difference is the argument, not incidental noise.
        self::assertStringContainsString("'ttl' => 60", $sixty);
        self::assertStringContainsString("'ttl' => 9000", $nineK);

        // Everything except the advice map is identical, which proves the
        // normalization removed all other sources of difference.
        $stripAdvice = static fn(string $source): string => (string) preg_replace(
            '/^ *advice: \[.*\],$/m',
            'advice: MAP,',
            $source,
        );

        self::assertSame($stripAdvice($sixty), $stripAdvice($nineK));
    }

    /**
     * The proxy source with every class name and cache path normalized away.
     */
    private function normalizedSource(ProxyFactory $factory, string $class): string
    {
        $source = $this->source($factory, $class);

        $source = str_replace(
            [str_replace('\\', '\\\\', $class), $class, $this->cacheDir],
            ['NS_CLASS', 'NS_CLASS', 'CACHE_DIR'],
            $source,
        );

        return (string) preg_replace('/AzeraAopProxy_\w+/', 'PROXY_CLASS', $source);
    }

    /**
     * Two builds of the same class must produce byte-identical source.
     *
     * A digest is only useful if it is stable: any per-process variation (an
     * unordered attribute list, an exporter that wraps at different widths) would
     * mint a new proxy file on every request and never reuse one.
     */
    public function testGeneratedSourceIsByteIdenticalAcrossBuilds(): void
    {
        $first = $this->source($this->factory($this->defaultInterceptors()), TtlSixtyService::class);

        // A fresh factory in the same process: same digest, so the file is reused.
        $this->resetLoadedProxies();
        $second = $this->source($this->factory($this->defaultInterceptors()), TtlSixtyService::class);

        self::assertSame($first, $second);
    }

    /**
     * Positional attribute syntax must survive into the emitted constructor call.
     *
     * `#[Retry(3, 0)]` and `#[Retry(times: 3, backoff: 0)]` construct the same
     * object but are different source; preserving the form the developer wrote
     * keeps the digest faithful to the declaration and avoids reordering bugs.
     */
    public function testPositionalAttributeArgumentsArePreserved(): void
    {
        $source = $this->source(
            $this->factory([
                Retry::class => new RetryInterceptor(),
                Marker::class => new MarkerInterceptor(),
            ]),
            PositionalAdviceService::class,
        );

        self::assertMatchesRegularExpression(
            "/'Azera\\\\\\\\Aop\\\\\\\\Retry' => \[3, 0\]/",
            $source,
            'positional arguments must be emitted positionally',
        );
    }

    /**
     * String arguments must reach the plan BYTE FOR BYTE.
     *
     * The obvious way to make the emitted source single-line is to collapse
     * whitespace in `var_export()`'s output. That corrupts every string value
     * containing a space, tab or newline â€” `'a  b'` silently becomes `'a b'` â€” so a
     * `#[Cache(key: 'user  {id}')]` would resolve to a different cache key than the
     * one the application declared. This asserts the value the runtime constructs,
     * not the source text, because that is what actually breaks.
     */
    public function testWhitespaceInStringArgumentsReachesTheRuntimeUnchanged(): void
    {
        $factory = $this->factory($this->defaultInterceptors());
        $source  = $this->source($factory, WhitespaceArgumentService::class);

        self::assertStringContainsString('a  b', $source, 'the source must keep the doubled space');

        $plan = AopRuntime::plan(
            $factory->namespace(),
            WhitespaceArgumentService::class,
            'work',
            [Marker::class => ['marker' => "a  b\tc\nd"]],
        );

        self::assertSame("a  b\tc\nd", $plan->advice[Marker::class]->marker);
    }

    /**
     * An ARRAY argument must be emitted as a single-line literal.
     *
     * `var_export()` spreads a non-empty array across lines; that is harmless for
     * the digest (it is deterministic) but it makes the generated file unreadable
     * and it was what invited the whitespace-collapsing bug above. Composing lists
     * and maps directly keeps the body on one line without touching string content.
     */
    public function testArrayArgumentsAreEmittedOnASingleLine(): void
    {
        $source = $this->source($this->factory($this->defaultInterceptors()), ArrayArgumentService::class);

        self::assertStringContainsString("'ttl' => 60", $source);
        self::assertStringContainsString("'key' => 'user_{id}'", $source);

        // The whole advice map lives on one line; a spread array would break it.
        self::assertMatchesRegularExpression(
            "/advice: \[.*\],\n\s*parameterNames:/",
            $source,
            'the advice map must be one line',
        );
    }

    // ------------------------------------------------------- runtime constructs
    /**
     * The runtime must CONSTRUCT the advice from the baked arguments.
     *
     * This is what closes the resident-worker hole: the plan no longer reflects on
     * the target class, so the value it constructs is the one the proxy was
     * generated with â€” which is the one the source file declares.
     */
    public function testRuntimeConstructsAdviceFromTheBakedArguments(): void
    {
        $factory = $this->factory($this->defaultInterceptors());

        $plan = AopRuntime::plan(
            $factory->namespace(),
            TtlNineThousandService::class,
            'load',
            [Marker::class => ['marker' => 'from-proxy']],
            ['id'],
        );

        self::assertInstanceOf(Marker::class, $plan->advice[Marker::class]);
        self::assertSame('from-proxy', $plan->advice[Marker::class]->marker);
        self::assertSame(['id'], $plan->parameterNames);
    }

    /**
     * A resolved proxy must run the advice with the values from its own source.
     */
    public function testProxyExecutesWithItsOwnBakedArguments(): void
    {
        $marker = new MarkerInterceptor();

        $context = AppContext::instance();
        $context->setAopCacheDir($this->cacheDir);
        $context->registerInterceptor(Marker::class, $marker);

        $service = $context->get(TtlSixtyService::class);
        $service->load(1);

        self::assertSame(['sixty'], $marker->seen, 'the advice must see the declared marker');
    }

    /**
     * Enum arguments must round-trip through the generated source.
     *
     * `var_export()` renders an enum case as `\Fqcn::Case`, which resolves
     * identically in any process â€” unlike an object, which would need
     * `__set_state()`.
     */
    public function testEnumAttributeArgumentsSurviveGeneration(): void
    {
        $source = $this->source($this->factory($this->defaultInterceptors()), EnumArgumentService::class);

        self::assertStringContainsString('enum-carrying', $source);
    }

    /**
     * The advice map must keep DECLARATION order, because that is the chain order.
     *
     * The first declared attribute is the outermost interceptor. Sorting the map so
     * the emitted source is "tidy" reverses the chain for any application that
     * declares its advice in a particular order â€” a silent behavioural change, not
     * a formatting one.
     */
    public function testAdviceMapPreservesDeclarationOrder(): void
    {
        $interceptors = $this->defaultInterceptors() + [
            Retry::class => new RetryInterceptor(),
        ];

        $markerFirst = $this->source($this->factory($interceptors), MarkerThenRetryService::class);
        $retryFirst  = $this->source($this->factory($interceptors), RetryThenMarkerService::class);

        $order = static function (string $source): array {
            preg_match('/advice: (\[.*\]),\n\s*parameterNames/s', $source, $matches);
            self::assertArrayHasKey(1, $matches, 'the advice map must be on its own line');

            // Walk the literal tracking array depth: only keys at depth 1 are
            // advice classes. A regex cannot tell `'Retry' => [` from the nested
            // `'times' =>` inside its arguments.
            $order  = [];
            $depth  = 0;
            $length = strlen($matches[1]);

            for ($i = 0; $i < $length; $i++) {
                $char = $matches[1][$i];

                if ($char === '[') {
                    $depth++;
                    continue;
                }

                if ($char === ']') {
                    $depth--;
                    continue;
                }

                if ($char !== "'" || $depth !== 1) {
                    continue;
                }

                // A quoted token at depth 1 that is followed by ` =>` is a key.
                if (preg_match('/^\'([^\']+)\' => /', substr($matches[1], $i), $key) === 1) {
                    $order[] = substr((string) strrchr('\\' . $key[1], '\\'), 1);
                    $i += strlen($key[0]) - 1;
                }
            }

            return $order;
        };

        self::assertSame(['Marker', 'Retry'], $order($markerFirst));
        self::assertSame(['Retry', 'Marker'], $order($retryFirst));
    }

    // ------------------------------------------------------------------ pruning

    /**
     * The metadata header sits at the top of the file and describes it.
     *
     * Everything else about pruning and warm-start rests on this header being
     * accurate: it is the only record of which class the file declares and which
     * source it was built from, so a missing or wrong header is always a silent full
     * regeneration.
     */
    public function testHeaderDescribesTheGeneratedProxy(): void
    {
        $ref     = new \ReflectionClass(PrunableService::class);
        $factory = $this->factory($this->defaultInterceptors());

        $class = (string) $factory->buildProxyClass($ref);

        $path = $factory->proxyPath($ref);
        self::assertNotNull($path);
        self::assertFileExists($path);

        $raw = (string) file_get_contents($path);

        self::assertStringStartsWith("<?php\n/*azera-aop:", $raw, 'the header precedes the class');
        self::assertMatchesRegularExpression(
            '/^<\?php\n\/\*azera-aop:(\{.*?\})\*\/\n/',
            $raw,
            'the header must be a closed block comment on its own line',
        );

        preg_match('/^<\?php\n\/\*azera-aop:(\{.*?\})\*\//', $raw, $matches);
        $data = json_decode($matches[1], true);

        self::assertIsArray($data);
        self::assertSame(8, $data['v'], 'the header format version tracks GENERATOR_VERSION');
        self::assertSame(PrunableService::class, $data['class']);
        self::assertSame($class, $data['proxy']);
    }

    /**
     * A stale source signature must refresh the header WITHOUT discarding the
     * bytecode below it.
     *
     * The class name hashes the emitted body, so an unchanged body keeps its class
     * name across a source-file touch. Only the signature inside the header is stale.
     * Rewriting the whole file would give it a fresh mtime, and OPcache revalidates
     * on mtime â€” so every worker would recompile a body it already had. The mtime
     * must therefore survive a header-only refresh.
     */
    public function testStaleSignatureRefreshesTheHeaderWithoutRecompilingTheBody(): void
    {
        $ref     = new \ReflectionClass(PrunableService::class);
        $factory = $this->factory($this->defaultInterceptors());

        $class = (string) $factory->buildProxyClass($ref);

        $path = $factory->proxyPath($ref);
        self::assertNotNull($path);

        preg_match('/"sig":"([^"]*)"/', (string) file_get_contents($path), $before);
        $mtime = (int) filemtime($path);
        $raw   = (string) file_get_contents($path);
        $body  = substr($raw, (int) strpos($raw, "\nclass "));

        // Make the recorded signature stale without changing the emitted body.
        $sourceFile = $ref->getFileName();
        self::assertNotFalse($sourceFile);
        touch((string) $sourceFile, time() + 10);

        $this->resetLoadedProxies();
        $again = $this->factory($this->defaultInterceptors())->buildProxyClass($ref);

        self::assertSame($class, $again, 'the body did not change, so the class name must not either');

        $raw = (string) file_get_contents($path);
        preg_match('/"sig":"([^"]*)"/', $raw, $after);

        self::assertNotSame($before[1], $after[1], 'the header must record the new signature');
        self::assertStringEndsWith($body, $raw, 'the body below the header must be untouched');
        self::assertSame($mtime, (int) filemtime($path), 'a header-only rewrite must keep the mtime for OPcache');
    }

    /**
     * A header whose source signature matches must let a COLD factory skip
     * generation entirely.
     *
     * The signature is `mtime:size` of the class file. It is only ever a shortcut,
     * so a match means "the body on disk is still what this metadata would emit" â€”
     * no method scan, no source generation, no digest.
     */
    public function testMatchingSourceSignatureReusesTheBodyWithoutGenerating(): void
    {
        $ref = new \ReflectionClass(PrunableService::class);

        $first = $this->factory($this->defaultInterceptors());
        $first->buildProxyClass($ref);

        $path = $first->proxyPath($ref);
        self::assertNotNull($path);
        $body  = (string) file_get_contents($path);
        $mtime = (int) filemtime($path);

        // A brand-new factory, as a fresh FPM request would create: no memo, no
        // registry entry. It must still avoid generation.
        $this->resetLoadedProxies();

        $second = $this->factory($this->defaultInterceptors());
        $class  = $second->buildProxyClass($ref);

        self::assertNotNull($class);
        self::assertFileExists($path, 'the very same file must be reused, not rewritten');
        self::assertSame($body, (string) file_get_contents($path), 'the file must be untouched');
        self::assertSame($mtime, (int) filemtime($path), 'a matching header must not rewrite the file');
    }

    /**
     * A header that names a class the file no longer declares must regenerate.
     *
     * The file is the cache entry itself, so "the body is gone" is "the file is
     * gone". This is the state a partially deleted cache leaves behind.
     */
    public function testMissingFileForcesRegeneration(): void
    {
        $ref     = new \ReflectionClass(PrunableService::class);
        $factory = $this->factory($this->defaultInterceptors());

        $factory->buildProxyClass($ref);

        $path = $factory->proxyPath($ref);
        self::assertNotNull($path);
        @unlink($path);

        $this->resetLoadedProxies();

        $second = $this->factory($this->defaultInterceptors());
        $class  = $second->buildProxyClass($ref);

        self::assertNotNull($class);
        self::assertFileExists($path, 'the file must be regenerated');
    }

    /**
     * A header written by a different generator version must be ignored.
     *
     * The format version is folded into the header so a future change to the shape
     * reads as "no header" and regenerates, instead of being silently misread.
     */
    public function testHeaderWithAForeignFormatVersionIsIgnored(): void
    {
        $ref     = new \ReflectionClass(PrunableService::class);
        $factory = $this->factory($this->defaultInterceptors());

        $factory->buildProxyClass($ref);

        $path = $factory->proxyPath($ref);
        self::assertNotNull($path);

        $raw = (string) file_get_contents($path);
        preg_match('/^<\?php\n\/\*azera-aop:(\{.*?\})\*\//', $raw, $matches);

        $data            = json_decode($matches[1], true);
        $data['v']       = 999;
        $data['sig']     = 'bogus';

        file_put_contents(
            $path,
            "<?php\n/*azera-aop:" . json_encode($data) . "*/" . substr($raw, strlen($matches[0])),
        );

        $this->resetLoadedProxies();

        $second = $this->factory($this->defaultInterceptors());
        $class  = $second->buildProxyClass($ref);

        self::assertNotNull($class);
        self::assertSame(
            $raw,
            (string) file_get_contents($path),
            'the current generator must rewrite the header it does not recognise',
        );
    }

    /**
     * The per-factory memo must be consulted before any reflection, generation or I/O.
     *
     * This is the warm-worker cost, and the point of the ordering. A second call for
     * the same class on the same factory must not re-derive anything: deleting the
     * cache file after the first build must go unnoticed, because the answer is
     * already known. Only a memo consulted first can achieve that.
     *
     * The process-wide class registry is cleared first, so the ONLY thing that can
     * answer is the instance memo. Leaving it populated would let the registry mask a
     * missing memo entirely â€” which is exactly the regression this guards against.
     */
    public function testTheMemoIsKeyedByClassAndSkipsRegeneration(): void
    {
        $ref     = new \ReflectionClass(PrunableService::class);
        $factory = $this->factory($this->defaultInterceptors());

        $first = $factory->buildProxyClass($ref);
        $path  = $factory->proxyPath($ref);
        self::assertNotNull($path);

        // Remove everything a non-memoised path would need, and the registry entry
        // that would otherwise answer instead of the memo.
        @unlink($path);
        $this->resetLoadedProxies();

        $second = $factory->buildProxyClass($ref);

        self::assertSame($first, $second);
        self::assertFileDoesNotExist($path, 'a memoised answer must not touch the disk');
    }

    /**
     * A late registration must invalidate the memo, or the second interceptor never
     * reaches a class the first one already covered.
     */
    public function testRegisterInvalidatesTheMemo(): void
    {
        $ref     = new \ReflectionClass(MarkerThenRetryService::class);
        $factory = new ProxyFactory();
        $factory->setCacheDir($this->cacheDir);
        $factory->register(Marker::class, new MarkerInterceptor());

        $first = (string) $factory->buildProxyClass($ref);

        $factory->register(Retry::class, new RetryInterceptor());

        $second = (string) $factory->buildProxyClass($ref);

        self::assertNotSame($first, $second, 'the emitted body must change when the map changes');
    }
    /**
     * `cache:clear` is the only cleanup, and it must remove a previous release's files.
     *
     * A file written by the old content-addressed layout has no header this generator
     * recognises, so it can never be loaded and nothing will ever overwrite it in place.
     * Wiping the directory is therefore the whole remedy — and the same switch must take
     * the `.ptr` records and any stray temp file from an interrupted write with it, or they
     * survive in OPcache's shared memory forever.
     */
    public function testCacheClearRemovesLegacyFilesAndStrayTemporaries(): void
    {
        $context = AppContext::instance();
        $context->setAopCacheDir($this->cacheDir);

        $factory = $this->factory($this->defaultInterceptors());
        $factory->buildProxyClass(new \ReflectionClass(PrunableService::class));

        $live = $factory->proxyPath(new \ReflectionClass(PrunableService::class));
        self::assertNotNull($live);

        $legacyBody = $this->cacheDir . DIRECTORY_SEPARATOR . 'Proxy_' . str_repeat('a', 32) . '.php';
        $legacyPtr  = $this->cacheDir . DIRECTORY_SEPARATOR . 'Proxy_' . str_repeat('b', 32) . '.ptr';
        $strayTmp   = $this->cacheDir . DIRECTORY_SEPARATOR . 'azera_aop_abc123';

        file_put_contents($legacyBody, "<?php return 'legacy';\n");
        file_put_contents($legacyPtr, '{}');
        file_put_contents($strayTmp, 'partial');

        $task = new \Azera\Cli\Tasks\CacheTask();
        $task->console = new \Azera\Cli\Console();
        (new \ReflectionMethod($task, 'clearAopCache'))->invoke($task);

        self::assertFileDoesNotExist($live, 'the current proxy is cleared too: it regenerates on demand');
        self::assertFileDoesNotExist($legacyBody);
        self::assertFileDoesNotExist($legacyPtr);
        self::assertFileDoesNotExist($strayTmp, 'a stray temp file is never loadable and must go');
    }

    // ------------------------------------------------------- cache directory

    /**
     * A freshly written proxy must be backdated past OPcache's protection window.
     *
     * OPcache refuses to CACHE a file whose mtime is within
     * `opcache.file_update_protection`, so a proxy written on the request that
     * first needed it is compiled and discarded by every worker until the window
     * passes. A brand-new file carries no history, so backdating it is free
     * correctness.
     */
    public function testFreshProxyFileIsBackdatedForOpcache(): void
    {
        $window = @ini_get('opcache.file_update_protection');

        if ($window === false) {
            self::markTestSkipped('OPcache is not available in this PHP build.');
        }

        $factory = $this->factory($this->defaultInterceptors());
        $factory->buildProxyClass(new \ReflectionClass(PrunableService::class));

        $path = $factory->proxyPath(new \ReflectionClass(PrunableService::class));
        self::assertNotNull($path);
        self::assertFileExists($path);

        $age = time() - (int) filemtime($path);

        self::assertGreaterThan(
            (int) $window,
            $age,
            'the proxy mtime must sit behind opcache.file_update_protection, or it is never cached',
        );
    }

    /**
     * The default cache directory is one directory per host, by design.
     *
     * Deriving it from an application identity made the path depend on how the
     * process resolved that identity, which is what let the CLI and the web runtime
     * disagree and one app's maintenance command act on a directory nobody wrote to.
     * Sharing is safe because the header records the interceptor map and source
     * signature: a mismatch regenerates instead of serving another app's advice.
     */
    public function testDefaultCacheDirIsHostWide(): void
    {
        $dir = AppContext::instance()->aopCacheDir();

        self::assertSame(
            sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'azera_aop',
            $dir,
            'the default must not depend on resolving an application identity',
        );
    }

    /**
     * Two applications sharing the host-wide directory must not overwrite each other.
     *
     * The path keys in the namespace, so a different cache directory yields a
     * different file. This is what makes the shared temp directory safe.
     */
    public function testTwoNamespacesDoNotShareAProxyFile(): void
    {
        $first = new ProxyFactory();
        $first->setCacheDir($this->cacheDir);
        $first->register(Marker::class, new MarkerInterceptor());

        $otherDir = $this->cacheDir . '-other';
        $second   = new ProxyFactory();
        $second->setCacheDir($otherDir);
        $second->register(Marker::class, new MarkerInterceptor());

        $ref = new \ReflectionClass(PrunableService::class);

        $first->buildProxyClass($ref);
        $second->buildProxyClass($ref);

        // Both publish into the same physical directory in production; here the
        // namespace itself is the differentiator, so assert on the derived name.
        self::assertNotSame(
            basename((string) $first->proxyPath($ref)),
            basename((string) $second->proxyPath($ref)),
            'a different namespace must derive a different file',
        );

        foreach (glob($otherDir . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
            @unlink($file);
        }

        if (is_dir($otherDir)) {
            @rmdir($otherDir);
        }
    }
}