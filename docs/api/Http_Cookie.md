# Class: Cookie

**Full name:** [Azera\Http\Cookie](../../src/Http/Cookie.php)

Represents a single HTTP cookie with optional transparent encryption.

Use the static `create()` factory or construct directly. Read the value
with `value()`, which handles decryption automatically, and turn the
cookie into a header line with `toHeader()`, then add it to a
[`Response`](Http_Response.md).

## Public methods

### create() · <small>[🗎](../../src/Http/Cookie.php#L88)</small>

`public static function create(string $name, mixed $value = null, int $expires = 0, string $path = '/', string $domain = '', bool $secure = false, bool $httpOnly = true, string $sameSite = ''): static`

Create a cookie written for the client — the `Set-Cookie` the response
should emit.

A cookie built through this factory is considered intentionally written,
so it is queued for emission regardless of whether its value is ever set.
Use `fromRequest()` for a cookie you only want to read, or the
constructor for a placeholder that should not emit until written.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$name` | string | - | The name of the cookie. |
| `$value` | mixed | `null` | The value of the cookie (optional). |
| `$expires` | int | `0` | Expiration timestamp (optional). |
| `$path` | string | `'/'` | Path for which the cookie is valid (optional). |
| `$domain` | string | `''` | Domain for which the cookie is valid (optional). |
| `$secure` | bool | `false` | Whether the cookie should only be sent over HTTPS (optional). |
| `$httpOnly` | bool | `true` | Whether the cookie should be inaccessible to JavaScript (optional). |
| `$sameSite` | string | `''` | `SameSite` attribute: 'Lax', 'Strict' or 'None' (optional). |

**Return value**

- Type: `static`
- Description: A new write-intent Cookie instance.


---

### fromRequest() · <small>[🗎](../../src/Http/Cookie.php#L120)</small>

`public static function fromRequest(string $name, string|null $rawValue = null, int $expires = 0, string $path = '/', string $domain = '', bool $secure = false, bool $httpOnly = true, string $sameSite = ''): static`

Create a cookie representing a value the client sent, for reading only.

The cookie is seeded with `$rawValue` and does not queue a `Set-Cookie`
until the application writes to it (`set()`, an attribute setter, or
`delete()`), so reading a cookie never re-emits it.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$name` | string | - | The name of the cookie. |
| `$rawValue` | string\|null | `null` | The raw (still encrypted, if applicable) value from the request. |
| `$expires` | int | `0` | Expiration timestamp (informational; used on write). |
| `$path` | string | `'/'` | Path the cookie is scoped to (informational; used on write). |
| `$domain` | string | `''` | Domain the cookie is scoped to (informational; used on write). |
| `$secure` | bool | `false` | Whether the cookie is HTTPS-only (informational; used on write). |
| `$httpOnly` | bool | `true` | Whether the cookie is inaccessible to JavaScript (informational; used on write). |
| `$sameSite` | string | `''` | `SameSite` attribute (informational; used on write). |

**Return value**

- Type: `static`
- Description: A new read-intent Cookie instance.


---

### __construct() · <small>[🗎](../../src/Http/Cookie.php#L153)</small>

`public function __construct(string $name, mixed $value = null, int $expires = 0, string $path = '/', string $domain = '', bool $secure = false, bool $httpOnly = true, string $sameSite = ''): mixed`

Construct a new Cookie instance.

The constructor is the same as `create()` for a value-carrying cookie.
A cookie built with a name only starts out clean: it is emitted once you
write to it (`set()`, an attribute setter, or `delete()`), so using the
constructor to hold a request cookie cannot re-send it.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$name` | string | - | Cookie name. |
| `$value` | mixed | `null` | Initial value (null means "not loaded yet"). |
| `$expires` | int | `0` | Expiration timestamp (0 = session cookie). |
| `$path` | string | `'/'` | URL path scope. |
| `$domain` | string | `''` | Domain scope. |
| `$secure` | bool | `false` | Send over HTTPS only. |
| `$httpOnly` | bool | `true` | Inaccessible to JavaScript. |
| `$sameSite` | string | `''` | `SameSite` attribute: 'Lax', 'Strict' or 'None'. |

**Return value**

- Type: `mixed`


---

### value() · <small>[🗎](../../src/Http/Cookie.php#L194)</small>

`public function value(mixed $default = null): mixed`

Read the cookie value, lazily loading it from the raw incoming value and
decrypting if needed.

The raw value comes from `setRaw()`, which the
[`Cookies`](Http_Cookies.md) jar fills from [`Request::cookies()`](Http_Request.md#cookies).

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$default` | mixed | `null` | Value to return when the cookie is not present. |

**Return value**

- Type: `mixed`


---

### set() · <small>[🗎](../../src/Http/Cookie.php#L230)</small>

`public function set(mixed $value): static`

Set the cookie value and queue it for the response.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$value` | mixed | - | New value. |

**Return value**

- Type: `static`


---

### setRaw() · <small>[🗎](../../src/Http/Cookie.php#L250)</small>

`public function setRaw(string|null $raw): static`

Load the value the client sent, as read from [`Request::cookies()`](Http_Request.md#cookies).

Unlike `set()`, this does not queue a `Set-Cookie`. It replaces cached
state and keeps the cookie clean, so it is only re-sent after an attribute
change.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$raw` | string\|null | - | The raw (still encrypted, if applicable) cookie value. |

**Return value**

- Type: `static`


---

### isPending() · <small>[🗎](../../src/Http/Cookie.php#L268)</small>

`public function isPending(): bool`

Whether this cookie should be emitted in the response's `Set-Cookie` headers.

True for cookies created through `create()` and for any cookie that
was written to (`set()`, an attribute setter, `delete()`). Pure reads —
including encrypted ones configured via `encrypted()`/`key()` — stay false
so a cookie that was only inspected is never re-sent.

**Return value**

- Type: `bool`


---

### toHeader() · <small>[🗎](../../src/Http/Cookie.php#L288)</small>

`public function toHeader(): string`

Build the `Set-Cookie` header value for this cookie.

This is the one place that knows the header format. It works without a jar
and without a request, so an application can set the header itself:

    $response->addHeader('Set-Cookie', $cookie->toHeader());

Encrypts the value when enabled and URL-encodes it for transport. Rejects
invalid cookie names or unsafe path/domain attributes.

**Return value**

- Type: `string`

**Throws**

- [InvalidArgumentException](Cache_InvalidArgumentException.md)  When a name or attribute is invalid.


---

### delete() · <small>[🗎](../../src/Http/Cookie.php#L367)</small>

`public function delete(): static`

Delete the cookie by queueing a past-expiry `Set-Cookie` for the response.

This is the only way a cookie is deleted. There is no `setcookie()` call
anywhere: a worker is not a SAPI, and under `php-fpm` the response carries the
header anyway — doing both would send two `Set-Cookie` lines for one delete.

**Return value**

- Type: `static`


---

### encrypted() · <small>[🗎](../../src/Http/Cookie.php#L383)</small>

`public function encrypted(bool $state = true): static`

Enable or disable transparent encryption for this cookie.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$state` | bool | `true` | True to enable encryption (default), false to disable. |

**Return value**

- Type: `static`


---

### key() · <small>[🗎](../../src/Http/Cookie.php#L400)</small>

`public function key(string|null $key): static`

Set the encryption key.

Required before reading or writing an encrypted cookie. Use a random,
secret value (e.g. base64_encode(random_bytes(32))) persisted outside
the web root. There is deliberately no default: a derivable key would
make the AEAD protection meaningless.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$key` | string\|null | - | Encryption key, or null to clear it. |

**Return value**

- Type: `static`


---

### name() · <small>[🗎](../../src/Http/Cookie.php#L413)</small>

`public function name(): string`

Get the cookie name.

**Return value**

- Type: `string`
- Description: Cookie name.


---

### expires() · <small>[🗎](../../src/Http/Cookie.php#L424)</small>

`public function expires(int $timestamp): static`

Set the expiration timestamp.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$timestamp` | int | - | Unix timestamp (0 = session cookie). |

**Return value**

- Type: `static`


---

### path() · <small>[🗎](../../src/Http/Cookie.php#L437)</small>

`public function path(string $path): static`

Set the URL path scope for the cookie.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$path` | string | - | URL path (e.g. "/"). |

**Return value**

- Type: `static`


---

### domain() · <small>[🗎](../../src/Http/Cookie.php#L450)</small>

`public function domain(string $domain): static`

Set the domain scope for the cookie.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$domain` | string | - | Domain (e.g. ".example.com"). |

**Return value**

- Type: `static`


---

### secure() · <small>[🗎](../../src/Http/Cookie.php#L463)</small>

`public function secure(bool $state): static`

Restrict the cookie to HTTPS connections only.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$state` | bool | - | True to require HTTPS. |

**Return value**

- Type: `static`


---

### httpOnly() · <small>[🗎](../../src/Http/Cookie.php#L476)</small>

`public function httpOnly(bool $state): static`

Make the cookie inaccessible to JavaScript (HttpOnly flag).

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$state` | bool | - | True to set the HttpOnly flag. |

**Return value**

- Type: `static`


---

### sameSite() · <small>[🗎](../../src/Http/Cookie.php#L500)</small>

`public function sameSite(string|null $sameSite): static`

Set the `SameSite` attribute, or clear it.

`Lax` is the browser default in current releases and what you want for a
first-party session cookie; `Strict` withholds the cookie on *any*
cross-site navigation (including a link from a chat client), and `None`
requires `Secure` — a `SameSite=None` cookie without it is rejected
outright, so `toHeader()` refuses to emit that combination.

Pass `''` (or `null`) to stop emitting the attribute and fall back to the
browser's default.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$sameSite` | string\|null | - | 'Lax', 'Strict', 'None' (case-insensitive), or<br>'' / null to omit the attribute. |

**Return value**

- Type: `static`

**Throws**

- [InvalidArgumentException](Cache_InvalidArgumentException.md)  When the value is not one of the three.


---

### getSameSite() · <small>[🗎](../../src/Http/Cookie.php#L526)</small>

`public function getSameSite(): string`

The `SameSite` attribute in effect, or `''` when it is not emitted.

**Return value**

- Type: `string`


---

### __toString() · <small>[🗎](../../src/Http/Cookie.php#L536)</small>

`public function __toString(): string`

Return the cookie value as a string (useful for string-casting).

**Return value**

- Type: `string`
- Description: Cookie value, or empty string when not set.


---

### cipher() · <small>[🗎](../../src/Http/Cookie.php#L558)</small>

`public function cipher(string|null $cipher): static`

Set the cipher provider used for this cookie.

Accepts any registered provider id (see
[`SodiumCipher::ID()`](Security_Crypt_SodiumCipher.md#id) and
[`OpenSslCipher::ID()`](Security_Crypt_OpenSslCipher.md#id)), or null to let the
registry pick the best available algorithm.

Decryption never depends on this setting: a payload names the provider
that produced it, so a cookie written with ChaCha20 stays readable after
switching to AES-GCM.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$cipher` | string\|null | - | Provider id, or null for automatic selection. |

**Return value**

- Type: `static`


---

### cipherProvider() · <small>[🗎](../../src/Http/Cookie.php#L574)</small>

`public function cipherProvider(Azera\Security\Crypt\CipherProviderInterface $provider): static`

Use a specific cipher provider instance for this cookie.

For consumers that bring their own provider (KMS-backed, HSM-backed, or
an algorithm the framework does not ship). Registering it here also makes
it available for reading payloads that name it.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$provider` | [CipherProviderInterface](Security_Crypt_CipherProviderInterface.md) | - | Provider to use. |

**Return value**

- Type: `static`


---

### ciphers() · <small>[🗎](../../src/Http/Cookie.php#L591)</small>

`public function ciphers(Azera\Security\Crypt\CipherRegistry $registry): static`

Replace the registry used by this cookie.

Different cookies may need different algorithms, so the registry is owned
per cookie (and can be shared explicitly) rather than resolved globally.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$registry` | [CipherRegistry](Security_Crypt_CipherRegistry.md) | - | Registry to use. |

**Return value**

- Type: `static`


---

### registry() · <small>[🗎](../../src/Http/Cookie.php#L602)</small>

`public function registry(bool $fresh = false): Azera\Security\Crypt\CipherRegistry`

The registry used by this cookie, created on first use.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$fresh` | bool | `false` | Discard any existing registry and build a new one. |

**Return value**

- Type: [CipherRegistry](Security_Crypt_CipherRegistry.md)



---

[Back to the Index ⤴](README.md)
