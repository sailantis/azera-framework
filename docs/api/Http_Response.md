# Class: Response

**Full name:** [Azera\Http\Response](../../src/Http/Response.php)

Represents an HTTP response.

Build a response by chaining setters and finish by calling `send()`,
or use one of the static factory methods (`json()`, `html()`,
`redirect()`, etc.) for common cases.

A response can have a cookie jar (`cookies()`).
Cookies queued on the jar are emitted as `Set-Cookie` header lines when the
header list is read.

## Public methods

### __construct() · <small>[🗎](../../src/Http/Response.php#L29)</small>

`public function __construct(int $status = 200, array $headers = [], string $body = '', Azera\Http\Cookies|null $cookies = null): mixed`

Create a new Response.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$status` | int | `200` | HTTP status code. |
| `$headers` | array | `[]` | Header values by field<br>name. A string is one value; a list is a repeated field such as<br>several `Set-Cookie` lines. |
| `$body` | string | `''` | Response body. |
| `$cookies` | [Cookies](Http_Cookies.md)\|null | `null` | Cookie jar bound to this response. Defaults to a<br>fresh jar with no request behind it; the framework passes one seeded<br>from the current request so `set()` re-sends nothing by accident. |

**Return value**

- Type: `mixed`


---

### cookies() · <small>[🗎](../../src/Http/Response.php#L73)</small>

`public function cookies(): Azera\Http\Cookies|null`

The cookie jar bound to this response.

Cookies queued here are emitted as `Set-Cookie` lines whenever this
response's headers are read (send, PSR-7 conversion), and travel with the
response when it is handed off. Queuing a cookie is the only way to make
one reach the client; reading a cookie never produces a header.

**Return value**

- Type: [Cookies](Http_Cookies.md)|`null`


---

### setCookies() · <small>[🗎](../../src/Http/Response.php#L84)</small>

`public function setCookies(Azera\Http\Cookies $cookies): static`

Set the cookie jar for this response.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$cookies` | [Cookies](Http_Cookies.md) | - | The cookie jar to set. |

**Return value**

- Type: `static`


---

### strict() · <small>[🗎](../../src/Http/Response.php#L185)</small>

`public static function strict(bool|null $on = null): bool`

Enable or disable header validation, or read the current setting.

Enable it in development so a malformed header fails loudly and names the
field; leave it off elsewhere. See {@see \self::$strict} for why the
default is off and what the check does and does not protect.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$on` | bool\|null | `null` | `true`/`false` to set, `null` (default) to read. |

**Return value**

- Type: `bool`
- Description: The setting in effect after the call.


---

### xSendfile() · <small>[🗎](../../src/Http/Response.php#L207)</small>

`public static function xSendfile(bool|null $on = null): bool`

Enable or disable `X-Sendfile` delegation for file bodies, or read it.

With it on, `send()` emits `X-Sendfile: <path>` for a response built by
`setFileToSend()` and sends no body, leaving the transfer to the web
server. That is the cheap path for large downloads: PHP returns after
reading the file's size instead of streaming every byte. Persistent
workers ignore it — there is no web server to delegate to — and stream
the file themselves.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$on` | bool\|null | `null` | `true`/`false` to set, `null` (default) to read. |

**Return value**

- Type: `bool`
- Description: The setting in effect after the call.


---

### setStatus() · <small>[🗎](../../src/Http/Response.php#L233)</small>

`public function setStatus(int $code, string|null $body = null): static`

Set the HTTP status code, and optionally the body that goes with it.

The one-call form for a status that carries its own message, e.g.
`->setStatus(404, 'Not Found')`. Passing `$body` is exactly
`setBody()`, so it drops a file body the same way; omitting it
(`null`) leaves the body untouched, which keeps a handler that only
overrides a status from discarding the body its middleware wrote.

Only `''` expresses "no body". A status that must not carry one (204,
304, 1xx) still needs `->setStatus(204, '')`: the empty string is a
body, `null` is the absence of the argument.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$code` | int | - | HTTP status code (e.g. 200, 404). |
| `$body` | string\|null | `null` | Body to send with it; `null` keeps the current one. |

**Return value**

- Type: `static`


---

### getStatus() · <small>[🗎](../../src/Http/Response.php#L249)</small>

`public function getStatus(): int`

Get the HTTP status code.

**Return value**

- Type: `int`


---

### getBody() · <small>[🗎](../../src/Http/Response.php#L265)</small>

`public function getBody(): string`

Get the response body.

For a response built by `setFileToSend()` this reads the file and
returns its bytes, so a transport that only knows how to send a string (the
RoadRunner and Volucer workers) still transmits it. A caller that wants the
efficient path should use `send()` under PHP-FPM or check `getFile()`
and stream it itself.

**Return value**

- Type: `string`

**Throws**

- RuntimeException  When the file has disappeared since it was set.


---

### setBody() · <small>[🗎](../../src/Http/Response.php#L291)</small>

`public function setBody(string $body): static`

Replace the response body.

Drops any file body set with `setFileToSend()` — the two are mutually
exclusive representations of the same slot. Pair with `setHeader()` /
`setStatus()` when a handler wants to rewrite a response wholesale
instead of returning a new one.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$body` | string | - | The body to send. |

**Return value**

- Type: `static`


---

### fillWith() · <small>[🗎](../../src/Http/Response.php#L312)</small>

`public function fillWith(mixed $value): static`

Fold a handler's return value into this response.

Accepts what a controller action may return when it does not build a
[`Response`](Http_Response.md) itself: a string or Stringable (a full HTML body),
an array or JsonSerializable (JSON body), an int (status code), or null
(nothing changes). The status is left alone unless the value carries one,
so a handler that only writes a body does not reset a status its
middleware already chose.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$value` | mixed | - | The value to fold in. |

**Return value**

- Type: `static`


---

### setHeader() · <small>[🗎](../../src/Http/Response.php#L359)</small>

`public function setHeader(string $name, string|null $value = null): static`

Set a header field, replacing every value already stored for that name.

A complete line (`"Content-Type: application/json"`) may be passed instead of
a name and value; a field name can never contain a colon, so the two forms
cannot be confused. Use `addHeader()` to append a second value to a
repeated field such as `Set-Cookie` instead of replacing it.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$name` | string | - | Header field name, or a complete `Name: value` line. |
| `$value` | string\|null | `null` | Header value; omit when passing a complete line. |

**Return value**

- Type: `static`

**Throws**

- [InvalidArgumentException](Cache_InvalidArgumentException.md)  When the line has no colon.


---

### setHeaders() · <small>[🗎](../../src/Http/Response.php#L392)</small>

`public function setHeaders(array $headers): static`

Set several header fields, each with `setHeader()` semantics.

Accepts a list of complete lines (`['X-Trace: abc']`) or a name => value map
(`['X-Trace' => 'abc']`). A list of values replaces the field and keeps every
one, as PSR-7's `withHeader()` does; `addHeaders()` appends instead.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$headers` | array | - | Fields to set. |

**Return value**

- Type: `static`

**Throws**

- [InvalidArgumentException](Cache_InvalidArgumentException.md)  When a line has no colon.


---

### addHeader() · <small>[🗎](../../src/Http/Response.php#L433)</small>

`public function addHeader(string $name, string|null $value = null): static`

Append values to a header field without replacing the ones already set.

This is what `addCookie()` uses when the caller appends a raw
`Set-Cookie` line, because a second one must not overwrite the first.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$name` | string | - | Header field name, or a complete `Name: value` line. |
| `$value` | string\|null | `null` | Header value; omit when passing a complete line. |

**Return value**

- Type: `static`

**Throws**

- [InvalidArgumentException](Cache_InvalidArgumentException.md)  When the line has no colon.


---

### addHeaders() · <small>[🗎](../../src/Http/Response.php#L461)</small>

`public function addHeaders(array $headers): static`

Append several header fields, each with `addHeader()` semantics.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$headers` | array | - | Fields to append. |

**Return value**

- Type: `static`


---

### addCookie() · <small>[🗎](../../src/Http/Response.php#L486)</small>

`public function addCookie(Azera\Http\Cookie $cookie): static`

Append a cookie to this response.

The cookie is queued on this response's jar; it is emitted as a
`Set-Cookie` header line when the header list is read, so however the
response is sent, exactly one line per cookie goes out.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$cookie` | [Cookie](Http_Cookie.md) | - |  |

**Return value**

- Type: `static`


---

### getHeaders() · <small>[🗎](../../src/Http/Response.php#L524)</small>

`public function getHeaders(): array`

Get the value of every header field, keyed by field name.

Each name maps to a list of values, in the order they were added, so a
repeated field such as `Set-Cookie` keeps every one. This is the shape
PSR-7's `getHeaders()` uses. Use `getHeader()` for a single value and
`getHeaderLines()` for the wire format.

Queued cookies are included as `Set-Cookie` values.

**Return value**

- Type: `array`


---

### getHeaderValues() · <small>[🗎](../../src/Http/Response.php#L551)</small>

`public function getHeaderValues(string $name): array`

Get every value of one header field, or an empty list when it is absent.

Queued cookies are included for `Set-Cookie`.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$name` | string | - | Header field name (matched case-insensitively). |

**Return value**

- Type: `array`


---

### getHeader() · <small>[🗎](../../src/Http/Response.php#L574)</small>

`public function getHeader(string $name, string|null $default = null): string|null`

Get the first value of the given header field.

A header present with an empty value returns `''`; an absent header returns
`$default` (`null` unless given). Queued cookies are included for
`Set-Cookie`.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$name` | string | - | Header field name (matched case-insensitively). |
| `$default` | string\|null | `null` | Value to return when the header is absent. |

**Return value**

- Type: `string`|`null`


---

### getHeaderLines() · <small>[🗎](../../src/Http/Response.php#L590)</small>

`public function getHeaderLines(): array`

Get all headers in wire format, e.g. `['Content-Type: application/json']`.

A repeated field appears once per value. This is what `header()` and the
worker adapters write; nothing in this class depends on it. Queued
cookies are included as `Set-Cookie` lines.

**Return value**

- Type: `array`


---

### write() · <small>[🗎](../../src/Http/Response.php#L609)</small>

`public function write(string $text): static`

Append text to the response body.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$text` | string | - | Content to append. |

**Return value**

- Type: `static`


---

### setEtag() · <small>[🗎](../../src/Http/Response.php#L629)</small>

`public function setEtag(string $etag): static`

Set the `ETag` validator.

The value is a quoted string per RFC 9110. Pass an unquoted value (a hash,
a revision, a version) and it is quoted for you; a value that is already
quoted is kept as-is, and the weak form (`W/"..."`) is preserved.

Pair this with `isNotModified()` for the actual 304 decision.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$etag` | string | - | Strong or weak entity tag. |

**Return value**

- Type: `static`


---

### setLastModified() · <small>[🗎](../../src/Http/Response.php#L644)</small>

`public function setLastModified(DateTimeInterface|int $lastModified): static`

Set the `Last-Modified` validator.

Truncated to whole seconds: the header has second resolution, so a value
with microseconds would never compare equal to what the client sends back
in `If-Modified-Since`.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$lastModified` | DateTimeInterface\|int | - | Timestamp or date object. |

**Return value**

- Type: `static`


---

### setExpires() · <small>[🗎](../../src/Http/Response.php#L658)</small>

`public function setExpires(DateTimeInterface|int $expires): static`

Set the `Expires` header.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$expires` | DateTimeInterface\|int | - | Timestamp or date object. |

**Return value**

- Type: `static`


---

### setCache() · <small>[🗎](../../src/Http/Response.php#L684)</small>

`public function setCache(int $seconds, bool $shared = false, bool $immutable = false): static`

Mark the response cacheable for a number of seconds.

Sets both `Cache-Control: max-age=N` and `Expires`, because an HTTP/1.0
cache only understands the latter while an HTTP/1.1 one ignores it in
favour of the former. `Cache-Control` wins where both are present, which is
what makes the pair safe.

`$shared` adds `public` (a shared cache such as a CDN may store it); without
it the response is `private`, which keeps a personalised page out of a CDN
and in the browser. `$immutable` marks the body as never changing under that
URL — correct for a fingerprinted asset, wrong for anything else.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$seconds` | int | - | Freshness lifetime in seconds (0 = must revalidate). |
| `$shared` | bool | `false` | Whether a shared cache may store the response. |
| `$immutable` | bool | `false` | Whether the body never changes under this URL. |

**Return value**

- Type: `static`


---

### setNoCache() · <small>[🗎](../../src/Http/Response.php#L708)</small>

`public function setNoCache(): static`

Mark the response as non-storable.

`no-store` is the directive a sensitive page needs: it forbids writing the
response to any cache, which `no-cache` does not (that one allows storing,
only requiring revalidation). Also emits the two headers an HTTP/1.0 cache
understands.

**Return value**

- Type: `static`


---

### isNotModified() · <small>[🗎](../../src/Http/Response.php#L731)</small>

`public function isNotModified(Azera\Http\Request $request): bool`

Whether the request's validators match this response's, i.e. answer 304.

`If-None-Match` is checked first and, when present, wins outright: RFC 9110
says a server that receives both validators MUST use the entity tag and
ignore `If-Modified-Since` — otherwise a cache holding a stale ETag but a
fresh date could be served a body it does not need. `*` matches any existing
representation.

Comparison is weak for this direction: `W/"x"` and `"x"` are the same
representation, so weakening both sides is correct.

Only GET and HEAD are eligible, and only when this response carries at least
one validator (an unconditional 304 would be a lie).

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$request` | [Request](Http_Request.md) | - |  |

**Return value**

- Type: `bool`


---

### notModifiedIfMatches() · <small>[🗎](../../src/Http/Response.php#L792)</small>

`public function notModifiedIfMatches(Azera\Http\Request $request): static`

Turn this into a `304 Not Modified` when the request's validators match.

The one-call form of the conditional-GET dance:

```php
$response = Response::html($rendered)
    ->setEtag($revision)
    ->setLastModified($mtime)
    ->setCache(3600, shared: true);

return $response->notModifiedIfMatches($request);
```

On a match the status becomes 304 and the body is dropped, while the
validators and `Cache-Control` stay — a cache needs them to refresh its own
copy. Per RFC 9110 the remaining representation headers (such as
`Content-Type`) are dropped, because a 304 has no body for them to describe.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$request` | [Request](Http_Request.md) | - |  |

**Return value**

- Type: `static`


---

### setFileToSend() · <small>[🗎](../../src/Http/Response.php#L833)</small>

`public function setFileToSend(string $path, string|null $downloadName = null, bool $attachment = true): static`

Replace the body with the given file and describe it as a download.

The file is not read here. `getBody()` streams it into the response string
(which is what the RoadRunner and Volucer workers send), and `send()`
streams it directly under PHP-FPM — or delegates to the web server when
`xSendfile()` is on.

`Content-Type`, `Content-Length` and `Content-Disposition` are filled in from
the file itself; `Last-Modified` is set to its mtime so the download also
participates in conditional GET, and `ETag` is derived from size + mtime
unless one is already set.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$path` | string | - | Absolute path to an existing, readable file. |
| `$downloadName` | string\|null | `null` | Name the client should save it as (default: basename). |
| `$attachment` | bool | `true` | `true` downloads, `false` renders inline. |

**Return value**

- Type: `static`

**Throws**

- [InvalidArgumentException](Cache_InvalidArgumentException.md)  When the path is not a readable file.


---

### getFile() · <small>[🗎](../../src/Http/Response.php#L863)</small>

`public function getFile(): string|null`

The path of a file body, or `null` when the body is a string.

**Return value**

- Type: `string`|`null`


---

### send() · <small>[🗎](../../src/Http/Response.php#L876)</small>

`public function send(): void`

Send the response: emit the status code, headers, and body.

A file body is delegated to the web server when `xSendfile()` is on
(one `X-Sendfile` header, no body) and streamed otherwise, so a large
download never becomes a PHP string in the second case and never costs
PHP a copy in the first.

**Return value**

- Type: `void`


---

### json() · <small>[🗎](../../src/Http/Response.php#L1140)</small>

`public static function json(mixed $data, int $status = 200): static`

Create a JSON response.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$data` | mixed | - | Data to JSON-encode. |
| `$status` | int | `200` | HTTP status code (default 200). |

**Return value**

- Type: `static`


---

### text() · <small>[🗎](../../src/Http/Response.php#L1156)</small>

`public static function text(string $text, int $status = 200): static`

Create a plain-text response.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$text` | string | - | Response body. |
| `$status` | int | `200` | HTTP status code (default 200). |

**Return value**

- Type: `static`


---

### html() · <small>[🗎](../../src/Http/Response.php#L1172)</small>

`public static function html(string $html, int $status = 200): static`

Create an HTML response.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$html` | string | - | HTML content. |
| `$status` | int | `200` | HTTP status code (default 200). |

**Return value**

- Type: `static`


---

### redirect() · <small>[🗎](../../src/Http/Response.php#L1188)</small>

`public static function redirect(string $url, int $status = 302): static`

Create a redirect response.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$url` | string | - | URL to redirect to. |
| `$status` | int | `302` | HTTP redirect status code (default 302). |

**Return value**

- Type: `static`


---

### status() · <small>[🗎](../../src/Http/Response.php#L1204)</small>

`public static function status(int $status, string $body = ''): static`

Create a response with a status code and an optional body.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$status` | int | - | HTTP status code. |
| `$body` | string | `''` | Response body (default empty). |

**Return value**

- Type: `static`



---

[Back to the Index ⤴](README.md)
