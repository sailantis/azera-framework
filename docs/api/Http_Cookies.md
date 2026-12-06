# Class: Cookies

**Full name:** [Azera\Http\Cookies](../../src/Http/Cookies.php)

Cookie jar that manages a collection of [`Cookie`](Http_Cookie.md) instances for the current request.

## Public methods

### __construct() · <small>[🗎](../../src/Http/Cookies.php#L16)</small>

`public function __construct(Azera\Http\Request|null $request = null): mixed`

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$request` | [Request](Http_Request.md)\|null | `null` | The request whose cookies this jar reads. |

**Return value**

- Type: `mixed`


---

### get() · <small>[🗎](../../src/Http/Cookies.php#L35)</small>

`public function get(string $name, mixed $default = null): mixed`

Read a cookie value from this jar or the incoming request.

A cookie obtained through `cookie()` uses its configured value and
encryption settings. Otherwise, the request value is returned unchanged.
Configure encrypted cookies before calling this method; the jar cannot infer
which cookie names require encryption:

    $cookies->cookie('auth')->encrypted()->key($key);
    $value = $cookies->get('auth');

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$name` | string | - | Cookie name. |
| `$default` | mixed | `null` | Default value when the cookie is absent. |

**Return value**

- Type: `mixed`


---

### cookie() · <small>[🗎](../../src/Http/Cookies.php#L54)</small>

`public function cookie(string $name): Azera\Http\Cookie`

Get (or lazily create) a [`Cookie`](Http_Cookie.md) instance for the given name.

Use this when you need to configure encryption, path, etc. before reading or
sending the cookie. The cookie is loaded with the incoming value, so
[`Cookie::value()`](Http_Cookie.md#value) decrypts it as usual.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$name` | string | - | Cookie name. |

**Return value**

- Type: [Cookie](Http_Cookie.md)


---

### set() · <small>[🗎](../../src/Http/Cookies.php#L75)</small>

`public function set(string $name, mixed $value, int $expires = 0, string $path = '/', string $domain = '', bool $secure = false, bool $httpOnly = true, string $sameSite = ''): Azera\Http\Cookie`

Create and register a new [`Cookie`](Http_Cookie.md) with the given parameters.

The cookie is written with the intent to be sent, so it is queued in the
jar and emitted on the response.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$name` | string | - | Cookie name. |
| `$value` | mixed | - | Cookie value. |
| `$expires` | int | `0` | Expiration timestamp (0 = session cookie). |
| `$path` | string | `'/'` | URL path scope. |
| `$domain` | string | `''` | Domain scope. |
| `$secure` | bool | `false` | Send over HTTPS only. |
| `$httpOnly` | bool | `true` | Inaccessible to JavaScript. |
| `$sameSite` | string | `''` | `SameSite` attribute: 'Lax', 'Strict' or 'None'. |

**Return value**

- Type: [Cookie](Http_Cookie.md)
- Description: The newly created Cookie instance for further configuration.


---

### add() · <small>[🗎](../../src/Http/Cookies.php#L107)</small>

`public function add(Azera\Http\Cookie $cookie): Azera\Http\Cookie`

Add a cookie to the jar.

The cookie is stored as-is; serialization happens when the response reads
its headers, so a broken cookie does not fail here. Build the cookie with
[`Cookie::fromRequest()`](Http_Cookie.md#fromrequest) to keep it read-only — a jar entry does not
make it emit.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$cookie` | [Cookie](Http_Cookie.md) | - | The cookie to queue. |

**Return value**

- Type: [Cookie](Http_Cookie.md)


---

### merge() · <small>[🗎](../../src/Http/Cookies.php#L119)</small>

`public function merge(Azera\Http\Cookies $source, bool $overwrite = false): void`

Merge cookies from another jar into this one.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$source` | [Cookies](Http_Cookies.md) | - | The source jar to merge from. |
| `$overwrite` | bool | `false` | Whether to overwrite existing cookies in this jar. |

**Return value**

- Type: `void`


---

### delete() · <small>[🗎](../../src/Http/Cookies.php#L136)</small>

`public function delete(string $name): void`

Delete a cookie by making the response carry a past-expiry `Set-Cookie`.

Works for a cookie that was never registered, and does not depend on
`setcookie()` — a worker is not a SAPI, so `setcookie()` does nothing there.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$name` | string | - | Cookie name. |

**Return value**

- Type: `void`


---

### clear() · <small>[🗎](../../src/Http/Cookies.php#L153)</small>

`public function clear(): void`

Drop every queued cookie so this response carries none.

The counterpart to read-time emission: writing a cookie and then deciding
the response should not carry it (a 304, an error path) needs an off
switch.

Reading is unaffected — the incoming values live on the [`Request`](Http_Request.md), not in
this jar — so `clear()` only stops *emission*.

**Return value**

- Type: `void`


---

### applyTo() · <small>[🗎](../../src/Http/Cookies.php#L169)</small>

`public function applyTo(Azera\Http\Response $response): Azera\Http\Response`

Queue the jar's pending cookies onto another response.

The jar is copied into the response's jar; the source jar is NOT emptied.
Only cookies that were written (directly, or by an attribute change) are
queued. New code should use `$response->cookies()` or `$response->addCookie()`
directly instead of moving cookies between jars.

**Deprecated**: Since 0.8 the jar normally belongs to the response it emits on;
prefer `$response->cookies()` or `$response->addCookie()`.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$response` | [Response](Http_Response.md) | - |  |

**Return value**

- Type: [Response](Http_Response.md)


---

### pending() · <small>[🗎](../../src/Http/Cookies.php#L182)</small>

`public function pending(): array`

Get all cookies as an array.

**Return value**

- Type: `array`



---

[Back to the Index ⤴](README.md)
