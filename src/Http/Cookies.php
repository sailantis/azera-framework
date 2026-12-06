<?php

namespace Azera\Http;

/**
 * Cookie jar that manages a collection of {@see Cookie} instances for the current request.
 */
class Cookies
{
    /** @var array<string, Cookie> */
    protected array $cookies = [];

    /**
     * @param Request|null $request The request whose cookies this jar reads.
     */
    public function __construct(
        protected ?Request $request = null
    ) {}

    /**
     * Read a cookie value from this jar or the incoming request.
     *
     * A cookie obtained through {@see cookie()} uses its configured value and
     * encryption settings. Otherwise, the request value is returned unchanged.
     * Configure encrypted cookies before calling this method; the jar cannot infer
     * which cookie names require encryption:
     *
     *     $cookies->cookie('auth')->encrypted()->key($key);
     *     $value = $cookies->get('auth');
     *
     * @param string $name    Cookie name.
     * @param mixed  $default Default value when the cookie is absent.
     * @return mixed
     */
    public function get(string $name, mixed $default = null): mixed
    {
        if (isset($this->cookies[$name])) {
            return $this->cookies[$name]->value($default);
        }

        return $this->request?->cookie($name, $default) ?? $default;
    }

    /**
     * Get (or lazily create) a {@see Cookie} instance for the given name.
     *
     * Use this when you need to configure encryption, path, etc. before reading or
     * sending the cookie. The cookie is loaded with the incoming value, so
     * {@see Cookie::value()} decrypts it as usual.
     *
     * @param string $name Cookie name.
     * @return Cookie
     */
    public function cookie(string $name): Cookie
    {
        return $this->cookies[$name] ??= $this->newRequestCookie($name);
    }

    /**
     * Create and register a new {@see Cookie} with the given parameters.
     *
     * The cookie is written with the intent to be sent, so it is queued in the
     * jar and emitted on the response.
     *
     * @param string $name     Cookie name.
     * @param mixed  $value    Cookie value.
     * @param int    $expires  Expiration timestamp (0 = session cookie).
     * @param string $path     URL path scope.
     * @param string $domain   Domain scope.
     * @param bool   $secure   Send over HTTPS only.
     * @param bool   $httpOnly Inaccessible to JavaScript.
     * @param string $sameSite `SameSite` attribute: 'Lax', 'Strict' or 'None'.
     * @return Cookie The newly created Cookie instance for further configuration.
     */
    public function set(
        string $name,
        mixed $value,
        int $expires = 0,
        string $path = '/',
        string $domain = '',
        bool $secure = false,
        bool $httpOnly = true,
        string $sameSite = ''
    ): Cookie {
        return $this->cookies[$name] = Cookie::create(
            $name,
            $value,
            $expires,
            $path,
            $domain,
            $secure,
            $httpOnly,
            $sameSite
        );
    }

    /**
     * Add a cookie to the jar.
     *
     * The cookie is stored as-is; serialization happens when the response reads
     * its headers, so a broken cookie does not fail here. Build the cookie with
     * {@see Cookie::fromRequest()} to keep it read-only — a jar entry does not
     * make it emit.
     *
     * @param Cookie $cookie The cookie to queue.
     */
    public function add(Cookie $cookie): Cookie
    {
        $this->cookies[$cookie->name()] = $cookie;
        return $cookie;
    }

    /**
     * Merge cookies from another jar into this one.
     *
     * @param Cookies $source The source jar to merge from.
     * @param bool    $overwrite Whether to overwrite existing cookies in this jar.
     */
    public function merge(Cookies $source, bool $overwrite = false): void
    {
        if ($source === $this) {
            return;
        }
        foreach ($source->cookies as $name => $cookie) {
            if ($overwrite || ($this->cookies[$name] ?? null) === null) {
                $this->cookies[$name] = $cookie;
            }
        }
    }

    /**
     * Delete a cookie by making the response carry a past-expiry `Set-Cookie`.
     *
     * Works for a cookie that was never registered, and does not depend on
     * `setcookie()` — a worker is not a SAPI, so `setcookie()` does nothing there.
     *
     * @param string $name Cookie name.
     */
    public function delete(string $name): void
    {
        $cookie = $this->cookies[$name] ?? $this->newRequestCookie($name);

        $this->cookies[$name] = $cookie->delete();
    }

    /**
     * Drop every queued cookie so this response carries none.
     *
     * The counterpart to read-time emission: writing a cookie and then deciding
     * the response should not carry it (a 304, an error path) needs an off
     * switch.
     *
     * Reading is unaffected — the incoming values live on the {@see Request}, not in
     * this jar — so `clear()` only stops *emission*.
     */
    public function clear(): void
    {
        $this->cookies = [];
    }

    /**
     * Queue the jar's pending cookies onto another response.
     *
     * The jar is copied into the response's jar; the source jar is NOT emptied.
     * Only cookies that were written (directly, or by an attribute change) are
     * queued. New code should use `$response->cookies()` or `$response->addCookie()`
     * directly instead of moving cookies between jars.
     *
     * @deprecated Since 0.8 the jar normally belongs to the response it emits on;
     *             prefer `$response->cookies()` or `$response->addCookie()`.
     */
    public function applyTo(Response $response): Response
    {
        foreach ($this->cookies as $cookie) {
            $response->addCookie($cookie);
        }
        return $response;
    }

    /**
     * Get all cookies as an array.
     *
     * @return list<Cookie>
     */
    public function pending(): array
    {
        $pending = [];
        foreach ($this->cookies as $cookie) {
            if ($cookie->isPending()) {
                $pending[] = $cookie;
            }
        }
        return $pending;
    }

    /**
     * Build a cookie already loaded with the value the client sent.
     *
     * Read-intent by construction, so it never emits on its own; it starts
     * clean and becomes pending only when the application writes to it.
     */
    private function newRequestCookie(
        string $name,
        int $expires = 0,
        string $path = '/',
        string $domain = '',
        bool $secure = false,
        bool $httpOnly = true,
        string $sameSite = ''
    ): Cookie {
        return Cookie::fromRequest(
            $name,
            $this->request?->cookie($name),
            $expires,
            $path,
            $domain,
            $secure,
            $httpOnly,
            $sameSite
        );
    }

}
