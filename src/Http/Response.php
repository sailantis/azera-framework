<?php
namespace Azera\Http;

/**
 * Represents an HTTP response.
 *
 * Build a response by chaining setters and finish by calling {@see send()},
 * or use one of the static factory methods ({@see json()}, {@see html()},
 * {@see redirect()}, etc.) for common cases.
 *
 * A response can have a cookie jar ({@see cookies()}).
 * Cookies queued on the jar are emitted as `Set-Cookie` header lines when the
 * header list is read.
 */
class Response
{
    /**
     * Create a new Response.
     *
     * @param int $status HTTP status code.
     * @param array<string, string|list<string>> $headers Header values by field
     *        name. A string is one value; a list is a repeated field such as
     *        several `Set-Cookie` lines.
     * @param string $body Response body.
     * @param Cookies|null $cookies Cookie jar bound to this response. Defaults to a
     *        fresh jar with no request behind it; the framework passes one seeded
     *        from the current request so `set()` re-sends nothing by accident.
     */
    public function __construct(
        protected int $status = 200,
        array $headers = [],
        protected string $body = '',
        protected ?Cookies $cookies = null
    ) {
        // Two shapes are accepted. A list of complete `Name: value` lines — the form
        // older releases used — has to be split, which is the one case that cannot be
        // cheap. A name => value map is normalised to "every field is a list" and
        // nothing more: see below.
        if ($headers !== [] && isset($headers[0])) {
            $this->headers = [];
            // A local map, not {@see $headerIndex}: the index is built from
            // {@see $headers}, which does not exist yet while this loop runs.
            $seen = [];
            foreach ($headers as $line) {
                [$name, $value] = self::parseHeaderLine((string) $line);
                $lower = strtolower($name);
                $key   = $seen[$lower] ?? null;
                if ($key === null) {
                    $seen[$lower]         = $name;
                    $this->headers[$name] = [$value];
                } else {
                    $this->headers[$key][] = $value;
                }
            }
        } else {
            // A name => value map is normalised to "every field is a list", which is
            // what {@see getHeaders()} documents and what the PSR-7 adapters unroll.
            // `(array)` is the cheapest way to say that: it returns an array value
            // unchanged and wraps a string in one.
            //
            // What is NOT done here is the two things that made this the most
            // expensive statement in a routed request: `strtolower()` per field, and
            // building {@see $headerIndex}. The index is only needed by a setter or a
            // name lookup, and a response that is built and read never performs one,
            // so it is built on first use instead.
            foreach ($headers as $name => $values) {
                $this->headers[$name] = (array) $values;
            }
        }

        if (self::$strict) {
            self::validateHeaderMap($this->headers);
        }

        $this->cookies = $cookies;
    }

    /**
     * The spelling this response stores for a field, or `null` when it has none.
     *
     * The lookup side of {@see $headerIndex}, and the only place that reads it, so
     * the index is built at most once per response.
     */
    private function indexedName(string $lower): ?string
    {
        return ($this->headerIndex ??= $this->buildIndex())[$lower] ?? null;
    }

    /**
     * Record that `$lower` is stored under `$name`, building the index if needed.
     *
     * Every write to {@see $headers} that introduces a name goes through here, so
     * a lazily built index cannot miss a field added after it was built.
     */
    private function indexName(string $lower, string $name): void
    {
        if ($this->headerIndex === null) {
            $this->headerIndex = $this->buildIndex();
        }

        $this->headerIndex[$lower] = $name;
    }

    /**
     * Build {@see $headerIndex} from {@see $headers}.
     *
     * @return array<string, string>
     */
    private function buildIndex(): array
    {
        $index = [];
        foreach ($this->headers as $name => $values) {
            $index[strtolower((string) $name)] = (string) $name;
        }

        return $index;
    }

    /**
     * The cookie jar bound to this response.
     *
     * Cookies queued here are emitted as `Set-Cookie` lines whenever this
     * response's headers are read (send, PSR-7 conversion), and travel with the
     * response when it is handed off. Queuing a cookie is the only way to make
     * one reach the client; reading a cookie never produces a header.
     */
    public function cookies(): ?Cookies
    {
        return $this->cookies;
    }

    /**
     * Set the cookie jar for this response.
     *
     * @param Cookies $cookies The cookie jar to set.
     * @return static
     */
    public function setCookies(Cookies $cookies): static
    {
        $this->cookies = $cookies;
        return $this;
    }

    /**
     * Header values by field name, e.g. `'Content-Type' => ['application/json']`.
     *
     * Every name maps to a list even when the field was set once: a repeated
     * field (two `Set-Cookie` lines) is the case that must not be lost, and a
     * uniform shape keeps readers from branching on the value type.
     *
     * @var array<string, list<string>>
     */
    protected array $headers = [];

    /**
     * Lowercase field name to the spelling stored in {@see $headers}.
     *
     * HTTP field names are case-insensitive, so `X-Trace` and `x-trace` are one
     * field. Keeping the first spelling preserves what the application wrote
     * while still matching any casing on lookup.
     *
     * **Built on first lookup, not on construction.** The common response is built
     * once from a map and then read, and building this eagerly made every such
     * response pay a `strtolower()` and a hash insert per header for an index that
     * nothing read: measured at ~140 ns of a ~4.9 us request, the largest single
     * cost the v0.5.0 header rework added. `null` means "not built yet", and it is
     * built from {@see $headers} the first time a name is looked up, so it stays
     * correct even if {@see $headers} was written by a subclass in between.
     *
     * @var array<string, string>|null
     */
    protected ?array $headerIndex = null;

    /**
     * Field names already accepted by {@see validateName()}.
     *
     * The token check is a pure function of the name and the same names recur on
     * every request, so the result is cached. Values are never cached: they carry
     * the request's data.
     *
     * @var array<string, true>
     */
    protected static array $validNames = [];

    /**
     * Whether header names and values are checked as they are set.
     *
     * OFF BY DEFAULT, and the default is the point. This is a development
     * assertion about the APPLICATION's code, not a security control: PHP's
     * `header()` already refuses a value containing CR or LF, and the PSR-7
     * adapters (RoadRunner, Volucer) reject one at construction. What is left
     * for this check to catch is a malformed header written by the application
     * itself — `'Location: ' . $url` where `$url` came from a request, a field
     * name with a space in it — and the value of catching that early is a
     * message naming the field instead of a silently dropped header.
     *
     * Because that is a debugging aid rather than a guarantee, it is paid for
     * only where it is wanted. When off, the cost is one static read per header;
     * when on, 6 headers cost ~2.5 us per request (~0.4% of a PHP-FPM request,
     * ~1.3% of a resident-worker one).
     *
     * PROCESS-WIDE, so set it once at boot from the application's own debug
     * switch — never per request. A resident worker keeps this value for every
     * request it serves after the one that changed it. No env lookup happens
     * here: reading the environment inside a header setter would add a global
     * read to the hot path and make the behaviour SAPI-dependent and hard to
     * test. The entry script knows its own debug flag and states it once.
     */
    protected static bool $strict = false;

    /**
     * Whether `send()` delegates a file body to the web server instead of
     * streaming it itself (nginx `X-Sendfile`, Apache `X-Sendfile`).
     *
     * Process-wide, like {@see $strict}, and opt-in: the header is only honoured
     * by a server configured to honour it, and an unconfigured one would answer
     * with an empty body while the application believes it sent the file. Set it
     * once at boot from the deployment's own configuration.
     */
    protected static bool $xSendfile = false;

    /**
     * Absolute path of a file body, or `null` when the body is {@see $body}.
     *
     * Only {@see setFileToSend()} sets this; {@see getBody()} and {@see send()}
     * are the two places that read it, so every transport keeps working without
     * knowing the difference.
     */
    protected ?string $file = null;

    /** Client-facing name for a file body; `null` uses the file's basename. */
    protected ?string $fileDownloadName = null;

    /** Whether a file body is served as an attachment or inline (`Content-Disposition`). */
    protected bool $fileAttachment = true;

    /**
     * Enable or disable header validation, or read the current setting.
     *
     * Enable it in development so a malformed header fails loudly and names the
     * field; leave it off elsewhere. See {@see self::$strict} for why the
     * default is off and what the check does and does not protect.
     *
     * @param bool|null $on `true`/`false` to set, `null` (default) to read.
     * @return bool The setting in effect after the call.
     */
    public static function strict(?bool $on = null): bool
    {
        if ($on !== null) {
            self::$strict = $on;
        }

        return self::$strict;
    }

    /**
     * Enable or disable `X-Sendfile` delegation for file bodies, or read it.
     *
     * With it on, `send()` emits `X-Sendfile: <path>` for a response built by
     * {@see setFileToSend()} and sends no body, leaving the transfer to the web
     * server. That is the cheap path for large downloads: PHP returns after
     * reading the file's size instead of streaming every byte. Persistent
     * workers ignore it — there is no web server to delegate to — and stream
     * the file themselves.
     *
     * @param bool|null $on `true`/`false` to set, `null` (default) to read.
     * @return bool The setting in effect after the call.
     */
    public static function xSendfile(?bool $on = null): bool
    {
        if ($on !== null) {
            self::$xSendfile = $on;
        }

        return self::$xSendfile;
    }

    /**
     * Set the HTTP status code.
     *
     * @param int $code HTTP status code (e.g. 200, 404).
     * @return $this
     */
    public function setStatus(int $code): static
    {
        $this->status = $code;
        return $this;
    }

    /**
     * Get the HTTP status code.
     *
     * @return int
     */
    public function getStatus(): int
    {
        return $this->status;
    }

    /**
     * Get the response body.
     *
     * For a response built by {@see setFileToSend()} this reads the file and
     * returns its bytes, so a transport that only knows how to send a string (the
     * RoadRunner and Volucer workers) still transmits it. A caller that wants the
     * efficient path should use `send()` under PHP-FPM or check {@see getFile()}
     * and stream it itself.
     *
     * @throws \RuntimeException When the file has disappeared since it was set.
     */
    public function getBody(): string
    {
        if ($this->file === null) {
            return $this->body;
        }

        $contents = @file_get_contents($this->file);

        if ($contents === false) {
            throw new \RuntimeException("Cannot read response file: {$this->file}");
        }

        return $contents;
    }

    /**
     * Replace the response body.
     *
     * Drops any file body set with {@see setFileToSend()} — the two are mutually
     * exclusive representations of the same slot. Pair with {@see setHeader()} /
     * {@see setStatus()} when a handler wants to rewrite a response wholesale
     * instead of returning a new one.
     *
     * @param string $body The body to send.
     * @return $this
     */
    public function setBody(string $body): static
    {
        $this->body = $body;
        $this->file = null;

        return $this;
    }

    /**
     * Fold a handler's return value into this response.
     *
     * Accepts what a controller action may return when it does not build a
     * {@see Response} itself: a string or Stringable (a full HTML body),
     * an array or JsonSerializable (JSON body), an int (status code), or null
     * (nothing changes). The status is left alone unless the value carries one,
     * so a handler that only writes a body does not reset a status its
     * middleware already chose.
     *
     * @param mixed $value The value to fold in.
     * @return $this
     */
    public function fillWith(mixed $value): static
    {
        if ($value === null) {
            return $this;
        }

        if (\is_array($value) || $value instanceof \JsonSerializable) {
            if ($this->indexedName('content-type') === null) {
                $this->headers['Content-Type'] = ['application/json'];
                $this->indexName('content-type', 'Content-Type');
            }
            $this->body = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            return $this;
        }

        if (\is_int($value)) {
            $this->status = $value;
            return $this;
        }

        if (\is_string($value) || $value instanceof \Stringable) {
            if ($this->indexedName('content-type') === null) {
                $this->headers['Content-Type'] = ['text/html; charset=utf-8'];
                $this->indexName('content-type', 'Content-Type');
            }
            $this->body = (string) $value;
            return $this;
        }

        throw new \UnexpectedValueException(
            'Unsupported controller action return type: ' . \get_debug_type($value)
        );
    }

    /**
     * Set a header field, replacing every value already stored for that name.
     *
     * A complete line (`"Content-Type: application/json"`) may be passed instead of
     * a name and value; a field name can never contain a colon, so the two forms
     * cannot be confused. Use {@see addHeader()} to append a second value to a
     * repeated field such as `Set-Cookie` instead of replacing it.
     *
     * @param string      $name  Header field name, or a complete `Name: value` line.
     * @param string|null $value Header value; omit when passing a complete line.
     * @return $this
     * @throws \InvalidArgumentException When the line has no colon.
     */
    public function setHeader(string $name, ?string $value = null): static
    {
        if ($value === null) {
            [$name, $value] = self::parseHeaderLine($name);
        } elseif (self::$strict) {
            self::validateName($name);
            self::validateValues($name, [$value]);
        }

        $lower = strtolower($name);
        $key   = $this->indexedName($lower);

        if ($key === null) {
            $this->headers[$name] = [$value];
            $this->indexName($lower, $name);
            return $this;
        }

        $this->headers[$key] = [$value];
        return $this;
    }

    /**
     * Set several header fields, each with {@see setHeader()} semantics.
     *
     * Accepts a list of complete lines (`['X-Trace: abc']`) or a name => value map
     * (`['X-Trace' => 'abc']`). A list of values replaces the field and keeps every
     * one, as PSR-7's `withHeader()` does; {@see addHeaders()} appends instead.
     *
     * @param array<int|string, string|list<string>> $headers Fields to set.
     * @return $this
     * @throws \InvalidArgumentException When a line has no colon.
     */
    public function setHeaders(array $headers): static
    {
        if (isset($headers[0])) {
            foreach ($headers as $line) {
                $this->setHeader((string) $line);
            }

            return $this;
        }

        foreach ($headers as $name => $values) {
            $values = (array) $values;
            if (self::$strict) {
                self::validateName($name);
                self::validateValues($name, $values);
            }
            $lower = strtolower($name);
            $key   = $this->indexedName($lower);

            if ($key === null) {
                $key = $name;
            }

            $this->headers[$key] = $values;
            $this->indexName($lower, $key);
        }

        return $this;
    }

    /**
     * Append values to a header field without replacing the ones already set.
     *
     * This is what {@see addCookie()} uses when the caller appends a raw
     * `Set-Cookie` line, because a second one must not overwrite the first.
     *
     * @param string      $name  Header field name, or a complete `Name: value` line.
     * @param string|null $value Header value; omit when passing a complete line.
     * @return $this
     * @throws \InvalidArgumentException When the line has no colon.
     */
    public function addHeader(string $name, ?string $value = null): static
    {
        if ($value === null) {
            [$name, $value] = self::parseHeaderLine($name);
        } elseif (self::$strict) {
            self::validateName($name);
            self::validateValues($name, [$value]);
        }

        $lower = strtolower($name);
        $key   = $this->indexedName($lower);

        if ($key === null) {
            $this->headers[$name] = [$value];
            $this->indexName($lower, $name);
            return $this;
        }

        $this->headers[$key][] = $value;
        return $this;
    }

    /**
     * Append several header fields, each with {@see addHeader()} semantics.
     *
     * @param array<int|string, string|list<string>> $headers Fields to append.
     * @return $this
     */
    public function addHeaders(array $headers): static
    {
        if (isset($headers[0])) {
            foreach ($headers as $line) {
                $this->addHeader($line);
            }
        } else {
            foreach ($headers as $key => $value) {
                foreach ((array) $value as $item) {
                    $this->addHeader($key, (string) $item);
                }
            }
        }
        return $this;
    }

    /**
     * Append a cookie to this response.
     *
     * The cookie is queued on this response's jar; it is emitted as a
     * `Set-Cookie` header line when the header list is read, so however the
     * response is sent, exactly one line per cookie goes out.
     *
     * @return $this
     */
    public function addCookie(Cookie $cookie): static
    {
        ($this->cookies ??= new Cookies())->add($cookie);
        return $this;
    }

    /**
     * The pending `Set-Cookie` lines from the jar, in insertion order.
     *
     * @return list<string>
     */
    private function pendingCookieLines(): array
    {
        if ($this->cookies === null) {
            return [];
        }

        $lines = [];

        foreach ($this->cookies->pending() as $cookie) {
            $lines[] = $cookie->toHeader();
        }

        return $lines;
    }

    /**
     * Get the value of every header field, keyed by field name.
     *
     * Each name maps to a list of values, in the order they were added, so a
     * repeated field such as `Set-Cookie` keeps every one. This is the shape
     * PSR-7's `getHeaders()` uses. Use {@see getHeader()} for a single value and
     * {@see getHeaderLines()} for the wire format.
     *
     * Queued cookies are included as `Set-Cookie` values.
     *
     * @return array<string, list<string>>
     */
    public function getHeaders(): array
    {
        $lines = $this->pendingCookieLines();

        if ($lines === []) {
            return $this->headers;
        }

        $headers = $this->headers;
        $name    = $this->indexedName('set-cookie');
        if ($name !== null) {
            $headers[$name] = [...(array) $headers[$name], ...$lines];
        } else {
            $headers['Set-Cookie'] = $lines;
        }

        return $headers;
    }

    /**
     * Get every value of one header field, or an empty list when it is absent.
     *
     * Queued cookies are included for `Set-Cookie`.
     *
     * @param string $name Header field name (matched case-insensitively).
     * @return list<string>
     */
    public function getHeaderValues(string $name): array
    {
        $key    = strtolower($name);
        $name   = $this->indexedName($key);
        $values = $name === null ? [] : (array) $this->headers[$name];

        if ($key === 'set-cookie') {
            $values = [...$values, ...$this->pendingCookieLines()];
        }

        return $values;
    }

    /**
     * Get the first value of the given header field.
     *
     * A header present with an empty value returns `''`; an absent header returns
     * `$default` (`null` unless given). Queued cookies are included for
     * `Set-Cookie`.
     *
     * @param string      $name    Header field name (matched case-insensitively).
     * @param string|null $default Value to return when the header is absent.
     */
    public function getHeader(string $name, ?string $default = null): ?string
    {
        $values = $this->getHeaderValues($name);

        return $values === [] ? $default : $values[0];
    }

    /**
     * Get all headers in wire format, e.g. `['Content-Type: application/json']`.
     *
     * A repeated field appears once per value. This is what `header()` and the
     * worker adapters write; nothing in this class depends on it. Queued
     * cookies are included as `Set-Cookie` lines.
     *
     * @return list<string>
     */
    public function getHeaderLines(): array
    {
        $lines = [];

        foreach ($this->getHeaders() as $name => $values) {
            foreach ($values as $value) {
                $lines[] = "{$name}: {$value}";
            }
        }

        return $lines;
    }

    /**
     * Append text to the response body.
     *
     * @param string $text Content to append.
     * @return $this
     */
    public function write(string $text): static
    {
        $this->body .= $text;
        return $this;
    }

    // --- Conditional GET (validators) ----------------------------------------

    /**
     * Set the `ETag` validator.
     *
     * The value is a quoted string per RFC 9110. Pass an unquoted value (a hash,
     * a revision, a version) and it is quoted for you; a value that is already
     * quoted is kept as-is, and the weak form (`W/"..."`) is preserved.
     *
     * Pair this with {@see isNotModified()} for the actual 304 decision.
     *
     * @param string $etag Strong or weak entity tag.
     * @return $this
     */
    public function setEtag(string $etag): static
    {
        return $this->setHeader('ETag', self::quoteEtag($etag));
    }

    /**
     * Set the `Last-Modified` validator.
     *
     * Truncated to whole seconds: the header has second resolution, so a value
     * with microseconds would never compare equal to what the client sends back
     * in `If-Modified-Since`.
     *
     * @param \DateTimeInterface|int $lastModified Timestamp or date object.
     * @return $this
     */
    public function setLastModified(\DateTimeInterface | int $lastModified): static
    {
        return $this->setHeader(
            'Last-Modified',
            self::httpDate($lastModified instanceof \DateTimeInterface ? $lastModified->getTimestamp() : $lastModified)
        );
    }

    /**
     * Set the `Expires` header.
     *
     * @param \DateTimeInterface|int $expires Timestamp or date object.
     * @return $this
     */
    public function setExpires(\DateTimeInterface | int $expires): static
    {
        return $this->setHeader(
            'Expires',
            self::httpDate($expires instanceof \DateTimeInterface ? $expires->getTimestamp() : $expires)
        );
    }

    /**
     * Mark the response cacheable for a number of seconds.
     *
     * Sets both `Cache-Control: max-age=N` and `Expires`, because an HTTP/1.0
     * cache only understands the latter while an HTTP/1.1 one ignores it in
     * favour of the former. `Cache-Control` wins where both are present, which is
     * what makes the pair safe.
     *
     * `$shared` adds `public` (a shared cache such as a CDN may store it); without
     * it the response is `private`, which keeps a personalised page out of a CDN
     * and in the browser. `$immutable` marks the body as never changing under that
     * URL — correct for a fingerprinted asset, wrong for anything else.
     *
     * @param int  $seconds   Freshness lifetime in seconds (0 = must revalidate).
     * @param bool $shared    Whether a shared cache may store the response.
     * @param bool $immutable Whether the body never changes under this URL.
     * @return $this
     */
    public function setCache(int $seconds, bool $shared = false, bool $immutable = false): static
    {
        $seconds = max(0, $seconds);
        $parts   = [$shared ? 'public' : 'private', 'max-age=' . $seconds];

        if ($immutable) {
            $parts[] = 'immutable';
        }

        $this->setHeader('Cache-Control', implode(', ', $parts));

        return $this->setExpires(time() + $seconds);
    }

    /**
     * Mark the response as non-storable.
     *
     * `no-store` is the directive a sensitive page needs: it forbids writing the
     * response to any cache, which `no-cache` does not (that one allows storing,
     * only requiring revalidation). Also emits the two headers an HTTP/1.0 cache
     * understands.
     *
     * @return $this
     */
    public function setNoCache(): static
    {
        $this->setHeader('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
        $this->setHeader('Pragma', 'no-cache');

        return $this->setExpires(0);
    }

    /**
     * Whether the request's validators match this response's, i.e. answer 304.
     *
     * `If-None-Match` is checked first and, when present, wins outright: RFC 9110
     * says a server that receives both validators MUST use the entity tag and
     * ignore `If-Modified-Since` — otherwise a cache holding a stale ETag but a
     * fresh date could be served a body it does not need. `*` matches any existing
     * representation.
     *
     * Comparison is weak for this direction: `W/"x"` and `"x"` are the same
     * representation, so weakening both sides is correct.
     *
     * Only GET and HEAD are eligible, and only when this response carries at least
     * one validator (an unconditional 304 would be a lie).
     */
    public function isNotModified(Request $request): bool
    {
        $method = strtoupper($request->method());
        if ($method !== 'GET' && $method !== 'HEAD') {
            return false;
        }

        $etag = $this->getHeader('ETag');

        $inm = $request->header('If-None-Match');
        if (is_string($inm) && $inm !== '') {
            if ($etag === null || $etag === '') {
                return false;
            }

            foreach (self::parseEtagList($inm) as $candidate) {
                if ($candidate === '*' || self::weakenEtag($candidate) === self::weakenEtag($etag)) {
                    return true;
                }
            }

            return false;
        }

        $ims          = $request->header('If-Modified-Since');
        $lastModified = $this->getHeader('Last-Modified');
        if (!is_string($ims) || $ims === '' || $lastModified === null || $lastModified === '') {
            return false;
        }

        $since = strtotime($ims);
        $mtime = strtotime($lastModified);

        if ($since === false || $mtime === false) {
            return false;
        }

        // Second resolution only: a Last-Modified carrying a fractional second is
        // "not modified" for a client that sent the truncated date.
        return $mtime <= $since;
    }

    /**
     * Turn this into a `304 Not Modified` when the request's validators match.
     *
     * The one-call form of the conditional-GET dance:
     *
     * ```php
     * $response = Response::html($rendered)
     *     ->setEtag($revision)
     *     ->setLastModified($mtime)
     *     ->setCache(3600, shared: true);
     *
     * return $response->notModifiedIfMatches($request);
     * ```
     *
     * On a match the status becomes 304 and the body is dropped, while the
     * validators and `Cache-Control` stay — a cache needs them to refresh its own
     * copy. Per RFC 9110 the remaining representation headers (such as
     * `Content-Type`) are dropped, because a 304 has no body for them to describe.
     */
    public function notModifiedIfMatches(Request $request): static
    {
        if (!$this->isNotModified($request)) {
            return $this;
        }

        $this->status = 304;
        $this->body   = '';
        $this->file   = null;

        foreach (array_keys($this->headers) as $name) {
            $lower = strtolower($name);
            if ($lower === 'etag' || $lower === 'last-modified' || $lower === 'cache-control' || $lower === 'expires') {
                continue;
            }

            unset($this->headers[$name]);
        }

        // Some entries were just removed, so an index built before this point lists
        // names that are no longer stored. Discarding it is cheaper than pruning.
        if ($this->headerIndex !== null) {
            $this->headerIndex = $this->buildIndex();
        }

        return $this;
    }

    /**
     * Replace the body with the given file and describe it as a download.
     *
     * The file is not read here. `getBody()` streams it into the response string
     * (which is what the RoadRunner and Volucer workers send), and `send()`
     * streams it directly under PHP-FPM — or delegates to the web server when
     * {@see xSendfile()} is on.
     *
     * `Content-Type`, `Content-Length` and `Content-Disposition` are filled in from
     * the file itself; `Last-Modified` is set to its mtime so the download also
     * participates in conditional GET, and `ETag` is derived from size + mtime
     * unless one is already set.
     *
     * @param string      $path           Absolute path to an existing, readable file.
     * @param string|null $downloadName   Name the client should save it as (default: basename).
     * @param bool        $attachment     `true` downloads, `false` renders inline.
     * @return $this
     * @throws \InvalidArgumentException When the path is not a readable file.
     */
    public function setFileToSend(string $path, ?string $downloadName = null, bool $attachment = true): static
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new \InvalidArgumentException("File to send is not a readable file: {$path}");
        }

        $this->file             = $path;
        $this->fileDownloadName = $downloadName;
        $this->fileAttachment   = $attachment;
        $this->body             = '';

        $size  = filesize($path);
        $mtime = filemtime($path);

        $this->setHeader('Content-Type', self::fileMediaType($path));
        $this->setHeader('Content-Length', (string) (int) $size);
        $this->setHeader('Content-Disposition', self::disposition($downloadName ?? basename($path), $attachment));

        if ($mtime !== false) {
            $this->setLastModified($mtime);

            if ($this->getHeader('ETag') === null) {
                $this->setEtag(dechex((int) $size) . '-' . dechex($mtime));
            }
        }

        return $this;
    }

    /** The path of a file body, or `null` when the body is a string. */
    public function getFile(): ?string
    {
        return $this->file;
    }

    /**
     * Send the response: emit the status code, headers, and body.
     *
     * A file body is delegated to the web server when {@see xSendfile()} is on
     * (one `X-Sendfile` header, no body) and streamed otherwise, so a large
     * download never becomes a PHP string in the second case and never costs
     * PHP a copy in the first.
     */
    public function send(): void
    {
        $delegate = $this->file !== null && self::$xSendfile;

        if (!headers_sent()) {
            http_response_code($this->status);

            foreach ($this->getHeaders() as $name => $values) {
                foreach ($values as $index => $value) {
                    // The first value of a field replaces whatever the SAPI
                    // set; later ones must not, or a second `Set-Cookie` is
                    // dropped.
                    header("{$name}: {$value}", $index === 0);
                }
            }

            if ($delegate) {
                header('X-Sendfile: ' . $this->file);
            }
        }

        if ($delegate) {
            return;
        }

        if ($this->file !== null) {
            // readfile() streams in chunks; a resident worker never reaches
            // this branch (it takes getBody()), so only a SAPI pays for it,
            // and even then no full copy of the file is held in memory.
            if (@readfile($this->file) === false) {
                throw new \RuntimeException("Cannot read response file: {$this->file}");
            }

            return;
        }

        echo $this->body;
    }

    // --- Header value helpers ------------------------------------------------

    /** A `DateTime`-style timestamp as an RFC 9110 IMF-fixdate, always GMT. */
    private static function httpDate(int $timestamp): string
    {
        return gmdate('D, d M Y H:i:s', $timestamp) . ' GMT';
    }

    /**
     * Quote an entity tag per RFC 9110.
     *
     * An already-quoted value is passed through untouched, so a caller can hand in
     * a weak tag (`W/"abc"`) without it being re-quoted into garbage.
     */
    private static function quoteEtag(string $etag): string
    {
        $etag = trim($etag);

        if ($etag === '') {
            return '""';
        }

        if (preg_match('/^(W\/)?"[^"]*"$/D', $etag) === 1) {
            return $etag;
        }

        return '"' . str_replace('"', '', $etag) . '"';
    }

    /**
     * Strip the weak marker and surrounding quotes from an entity tag.
     *
     * `If-None-Match` uses weak comparison: `W/"x"` and `"x"` denote the same
     * representation for this direction, so both sides are normalised before they
     * are compared.
     */
    private static function weakenEtag(string $etag): string
    {
        $etag = trim($etag);

        if (str_starts_with($etag, 'W/')) {
            $etag = substr($etag, 2);
        }

        return trim($etag, '"');
    }

    /**
     * Split an `If-None-Match` field into its tags.
     *
     * The grammar allows a comma-separated list and `*`; a tag itself cannot
     * legally contain a comma, so a plain split is exact here.
     *
     * @return list<string>
     */
    private static function parseEtagList(string $header): array
    {
        $tags = [];

        foreach (explode(',', $header) as $tag) {
            $tag = trim($tag);

            if ($tag !== '') {
                $tags[] = $tag;
            }
        }

        return $tags;
    }

    /**
     * `Content-Disposition` for a file body.
     *
     * Both the plain `filename=` and the RFC 5987 `filename*=` forms are emitted
     * when the name has non-ASCII characters: older clients read the former, and
     * the latter is what the grammar requires for anything outside ASCII.
     */
    private static function disposition(string $name, bool $attachment): string
    {
        $type = $attachment ? 'attachment' : 'inline';

        // Strip CR/LF/quote so a crafted name cannot inject a header or break the
        // quoting. Non-ASCII runs collapse to one placeholder per run: replacing
        // per byte would turn "ä" (two UTF-8 bytes) into two underscores. The path
        // never reaches this method — only its basename does.
        $ascii = preg_replace('/[^\x20-\x7E]+|["\\\\]/u', '_', $name);

        if ($ascii === null) {
            // Invalid UTF-8: the /u pattern cannot match at all, so fall back to a
            // byte-wise pass that at least keeps the header well-formed.
            $ascii = preg_replace('/[^\x20-\x7E]|["\\\\]/', '_', $name) ?? 'download';
        }

        if ($ascii === $name) {
            return "{$type}; filename=\"{$ascii}\"";
        }

        return "{$type}; filename=\"{$ascii}\"; filename*=UTF-8''" . rawurlencode($name);
    }

    /**
     * Media type from the file extension.
     *
     * A small fixed map rather than `finfo`, because the decision is "what will
     * the browser do with this download" and the extension is what it acts on; a
     * sniffed type for a `.zip` is no more correct than the extension. Anything
     * unknown falls back to `application/octet-stream`, which forces a download.
     */
    private static function fileMediaType(string $path): string
    {
        $map = [
            'css'  => 'text/css; charset=utf-8',
            'csv'  => 'text/csv; charset=utf-8',
            'gif'  => 'image/gif',
            'htm'  => 'text/html; charset=utf-8',
            'html' => 'text/html; charset=utf-8',
            'ico'  => 'image/x-icon',
            'jpeg' => 'image/jpeg',
            'jpg'  => 'image/jpeg',
            'js'   => 'text/javascript; charset=utf-8',
            'json' => 'application/json',
            'md'   => 'text/markdown; charset=utf-8',
            'pdf'  => 'application/pdf',
            'png'  => 'image/png',
            'svg'  => 'image/svg+xml',
            'tar'  => 'application/x-tar',
            'txt'  => 'text/plain; charset=utf-8',
            'webp' => 'image/webp',
            'xml'  => 'application/xml; charset=utf-8',
            'zip'  => 'application/zip',
        ];

        return $map[strtolower(pathinfo($path, PATHINFO_EXTENSION))] ?? 'application/octet-stream';
    }

    /**
     * Split a complete `Name: value` line into its name and trimmed value.
     *
     * This is the path a header built by concatenation takes —
     * `new Response(headers: ['ETag: ' . $etag])` — so it is validated under the
     * same switch as the name/value setters. Validating only the two-argument
     * form would leave the style most code actually writes unchecked.
     *
     * @return array{0: string, 1: string}
     * @throws \InvalidArgumentException When the line has no colon, or (in
     *         strict mode) when its name or value is not a valid field.
     */
    private static function parseHeaderLine(string $line): array
    {
        $name = strstr($line, ':', true);
        if ($name === false) {
            throw new \InvalidArgumentException("Header line must contain a colon: {$line}");
        }

        $value = ltrim(substr($line, strlen($name) + 1));

        if (self::$strict) {
            self::validateName($name);
            self::validateValues($name, [$value]);
        }

        return [$name, $value];
    }

    /**
     * Validate a field name, reusing an earlier verdict for the same name.
     *
     * A name is a pure function of itself and the same names recur on every
     * request, so the token check is memoised. Values are never memoised: they
     * carry the request's data.
     *
     * @throws \InvalidArgumentException When the name is not an RFC 9110 token.
     */
    private static function validateName(string &$name): void
    {
        if (isset(self::$validNames[$name])) {
            return;
        }

        // RFC 9110 field-name is a non-empty token; a colon or whitespace in a
        // name would let the name and value run together into a second field.
        if ($name === '' || strcspn($name, "()<>@,;:\\\"/[]?={} \t\r\n\x00") !== strlen($name)) {
            throw new \InvalidArgumentException("Invalid header name: {$name}");
        }

        self::$validNames[$name] = true;
    }

    /**
     * Reject a value that would end its field and start another one.
     *
     * @param string       $name   Field name, for the message.
     * @param list<string> $values The values to check.
     * @throws \InvalidArgumentException When a value contains CR, LF or NUL.
     */
    private static function validateValues(string $name, array $values): void
    {
        foreach ($values as $value) {
            if (strpbrk($value, "\r\n\x00") !== false) {
                throw new \InvalidArgumentException("Invalid header value for {$name}: {$value}");
            }
        }
    }

    /**
     * Validate a whole map, once per distinct name.
     *
     * @param array<string, list<string>> $headers Fields to check.
     * @throws \InvalidArgumentException When a name or a value is not valid.
     */
    private static function validateHeaderMap(array $headers): void
    {
        foreach ($headers as $name => $values) {
            self::validateName($name);
            self::validateValues($name, $values);
        }
    }

    /**
     * Create a JSON response.
     *
     * @param mixed $data   Data to JSON-encode.
     * @param int   $status HTTP status code (default 200).
     * @return static
     */
    public static function json(mixed $data, int $status = 200): static
    {
        return new static(
            status: $status,
            headers: ['Content-Type' => 'application/json'],
            body: json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
        );
    }

    /**
     * Create a plain-text response.
     *
     * @param string $text   Response body.
     * @param int    $status HTTP status code (default 200).
     * @return static
     */
    public static function text(string $text, int $status = 200): static
    {
        return new static(
            status: $status,
            headers: ['Content-Type' => 'text/plain; charset=utf-8'],
            body: $text
        );
    }

    /**
     * Create an HTML response.
     *
     * @param string $html   HTML content.
     * @param int    $status HTTP status code (default 200).
     * @return static
     */
    public static function html(string $html, int $status = 200): static
    {
        return new static(
            status: $status,
            headers: ['Content-Type' => 'text/html; charset=utf-8'],
            body: $html
        );
    }

    /**
     * Create a redirect response.
     *
     * @param string $url    URL to redirect to.
     * @param int    $status HTTP redirect status code (default 302).
     * @return static
     */
    public static function redirect(string $url, int $status = 302): static
    {
        return new static(
            status: $status,
            headers: ['Location' => $url],
            body: ''
        );
    }

    /**
     * Create a response with only a status code and an empty body.
     *
     * @param int $status HTTP status code.
     * @return static
     */
    public static function status(int $status): static
    {
        return new static(status: $status);
    }

}
