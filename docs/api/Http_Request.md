# Class: Request

**Full name:** [Azera\Http\Request](../../src/Http/Request.php)

A simple HTTP request handler that abstracts away PHP's superglobals and provides convenient methods to access request data.

It also handles method overrides, proxy headers, content negotiation, and file uploads in a consistent way.

## Public methods

### __construct() · <small>[🗎](../../src/Http/Request.php#L36)</small>

`public function __construct(array|null $server = null, array|null $get = null, array|null $post = null, array|null $files = null, bool $trustProxyHeaders = false, array|null $cookies = null): mixed`

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$server` | array\|null | `null` |  |
| `$get` | array\|null | `null` |  |
| `$post` | array\|null | `null` |  |
| `$files` | array\|null | `null` |  |
| `$trustProxyHeaders` | bool | `false` |  |
| `$cookies` | array\|null | `null` |  |

**Return value**

- Type: `mixed`


---

### body() · <small>[🗎](../../src/Http/Request.php#L57)</small>

`public function body(): string`

Get the raw request body
Caches the body since php://input can only be read once

**Return value**

- Type: `string`


---

### setRawBody() · <small>[🗎](../../src/Http/Request.php#L79)</small>

`public function setRawBody(string $body): static`

Set the raw request body.

Exists for application-server workers (RoadRunner, Volucer), where the
request does not arrive through the SAPI and `php://input` is not the
body. In a worker, stdin carries the server's own protocol frames, so
letting `body()` fall back to `php://input` would consume protocol
bytes and desynchronise the stream permanently. A worker adapter injects
the body it was handed, and `body()` then never reads the pipe.

Set it even when the body is empty. `body()` only falls back when the
value is null, so an empty string is what stops the read — a bodyless
GET in a worker is exactly the case that must not touch `php://input`.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$body` | string | - |  |

**Return value**

- Type: `static`


---

### jsonBody() · <small>[🗎](../../src/Http/Request.php#L92)</small>

`public function jsonBody(bool $assoc = true): mixed`

Get and parse JSON request body

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$assoc` | bool | `true` | When true, returns associative arrays. When false, returns objects |

**Return value**

- Type: `mixed`
- Description: Returns the parsed JSON data, or null on error

**Throws**

- RuntimeException  if the JSON body cannot be parsed


---

### query() · <small>[🗎](../../src/Http/Request.php#L112)</small>

`public function query(string|null $name = null, mixed $default = null): mixed`

Get a query parameter from the request

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$name` | string\|null | `null` |  |
| `$default` | mixed | `null` |  |

**Return value**

- Type: `mixed`


---

### setQuery() · <small>[🗎](../../src/Http/Request.php#L125)</small>

`public function setQuery(string $name, string $value): static`

Set a query parameter for the request.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$name` | string | - |  |
| `$value` | string | - |  |

**Return value**

- Type: `static`


---

### post() · <small>[🗎](../../src/Http/Request.php#L138)</small>

`public function post(string|null $name = null, mixed $default = null): mixed`

Get a POST parameter from the request

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$name` | string\|null | `null` |  |
| `$default` | mixed | `null` |  |

**Return value**

- Type: `mixed`


---

### setPost() · <small>[🗎](../../src/Http/Request.php#L151)</small>

`public function setPost(string $name, string $value): static`

Set a POST parameter for the request.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$name` | string | - |  |
| `$value` | string | - |  |

**Return value**

- Type: `static`


---

### input() · <small>[🗎](../../src/Http/Request.php#L164)</small>

`public function input(string|null $name = null, mixed $default = null): mixed`

Get an input parameter from the request (POST takes precedence over GET)

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$name` | string\|null | `null` |  |
| `$default` | mixed | `null` |  |

**Return value**

- Type: `mixed`


---

### cookies() · <small>[🗎](../../src/Http/Request.php#L178)</small>

`public function cookies(): array`

Get the cookies the client sent.

**Return value**

- Type: `array`


---

### cookie() · <small>[🗎](../../src/Http/Request.php#L191)</small>

`public function cookie(string $name, mixed $default = null): mixed`

Get a cookie value from the request

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$name` | string | - |  |
| `$default` | mixed | `null` |  |

**Return value**

- Type: `mixed`


---

### setCookie() · <small>[🗎](../../src/Http/Request.php#L202)</small>

`public function setCookie(string $name, string $value): static`

Set a cookie for the request.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$name` | string | - |  |
| `$value` | string | - |  |

**Return value**

- Type: `static`


---

### server() · <small>[🗎](../../src/Http/Request.php#L222)</small>

`public function server(string|null $name = null, mixed $default = null): mixed`

Get a server variable from the request

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$name` | string\|null | `null` |  |
| `$default` | mixed | `null` |  |

**Return value**

- Type: `mixed`


---

### setServer() · <small>[🗎](../../src/Http/Request.php#L236)</small>

`public function setServer(string $name, string $value): static`

Set a server variable for the request.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$name` | string | - |  |
| `$value` | string | - |  |

**Return value**

- Type: `static`


---

### header() · <small>[🗎](../../src/Http/Request.php#L243)</small>

`public function header(string $name, mixed $default = null): mixed`

Get a request header value (case-insensitive).

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$name` | string | - |  |
| `$default` | mixed | `null` |  |

**Return value**

- Type: `mixed`


---

### hasInput() · <small>[🗎](../../src/Http/Request.php#L270)</small>

`public function hasInput(string $name): bool`

Check if a query parameter exists.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$name` | string | - |  |

**Return value**

- Type: `bool`


---

### hasQuery() · <small>[🗎](../../src/Http/Request.php#L281)</small>

`public function hasQuery(string $name): bool`

Check if a query parameter exists.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$name` | string | - |  |

**Return value**

- Type: `bool`


---

### hasPost() · <small>[🗎](../../src/Http/Request.php#L291)</small>

`public function hasPost(string $name): bool`

Check if a POST parameter exists.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$name` | string | - |  |

**Return value**

- Type: `bool`


---

### hasCookie() · <small>[🗎](../../src/Http/Request.php#L301)</small>

`public function hasCookie(string $name): bool`

Check if a cookie exists.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$name` | string | - |  |

**Return value**

- Type: `bool`


---

### hasServer() · <small>[🗎](../../src/Http/Request.php#L311)</small>

`public function hasServer(string $name): bool`

Check if a server variable exists.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$name` | string | - |  |

**Return value**

- Type: `bool`


---

### method() · <small>[🗎](../../src/Http/Request.php#L320)</small>

`public function method(): string`

Get the HTTP method of the request, accounting for method overrides in POST requests

**Return value**

- Type: `string`


---

### isPost() · <small>[🗎](../../src/Http/Request.php#L342)</small>

`public function isPost(): bool`

Checks whether the request method is POST

**Return value**

- Type: `bool`


---

### scheme() · <small>[🗎](../../src/Http/Request.php#L351)</small>

`public function scheme(): string`

Get the request scheme (http or https)

**Return value**

- Type: `string`


---

### isSecure() · <small>[🗎](../../src/Http/Request.php#L367)</small>

`public function isSecure(): bool`

Checks whether request has been made using HTTPS

**Return value**

- Type: `bool`


---

### host() · <small>[🗎](../../src/Http/Request.php#L376)</small>

`public function host(): string`

Get the host name of the request, accounting for proxy headers and Host header

**Return value**

- Type: `string`


---

### port() · <small>[🗎](../../src/Http/Request.php#L394)</small>

`public function port(): int`

Get the port number of the request, accounting for proxy headers and Host header

**Return value**

- Type: `int`


---

### uri() · <small>[🗎](../../src/Http/Request.php#L417)</small>

`public function uri(): string`

Get the full URI of the request

**Return value**

- Type: `string`


---

### path() · <small>[🗎](../../src/Http/Request.php#L426)</small>

`public function path(): string`

Get the path component of the request URI (without query string)

**Return value**

- Type: `string`


---

### clientIp() · <small>[🗎](../../src/Http/Request.php#L437)</small>

`public function clientIp(bool $trustForwarded = false): string|false`

Get the client IP address, accounting for proxy headers if trusted

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$trustForwarded` | bool | `false` |  |

**Return value**

- Type: `string`|`false`


---

### acceptableContent() · <small>[🗎](../../src/Http/Request.php#L520)</small>

`public function acceptableContent(bool $sort = false): array`

Get the list of acceptable content types from the Accept header, with quality factors

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$sort` | bool | `false` | Whether to sort by quality (highest first) |

**Return value**

- Type: `array`
- Description: An array of ['accept' => string, 'quality' => float, ...] entries


---

### bestAccept() · <small>[🗎](../../src/Http/Request.php#L529)</small>

`public function bestAccept(): string`

Get the best acceptable content type from the Accept header

**Return value**

- Type: `string`


---

### languages() · <small>[🗎](../../src/Http/Request.php#L539)</small>

`public function languages(bool $sort = false): array`

Get the list of acceptable languages from the Accept-Language header, with quality factors

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$sort` | bool | `false` | Whether to sort by quality (highest first) |

**Return value**

- Type: `array`
- Description: An array of ['language' => string, 'quality' => float, ...] entries


---

### bestLanguage() · <small>[🗎](../../src/Http/Request.php#L548)</small>

`public function bestLanguage(): string`

Get the best acceptable language from the Accept-Language header

**Return value**

- Type: `string`


---

### encodings() · <small>[🗎](../../src/Http/Request.php#L558)</small>

`public function encodings(bool $sort = false): array`

Get the list of acceptable encodings from the Accept-Encoding header, with quality factors

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$sort` | bool | `false` | Whether to sort by quality (highest first) |

**Return value**

- Type: `array`
- Description: An array of ['encoding' => string, 'quality' => float, ...] entries


---

### bestEncoding() · <small>[🗎](../../src/Http/Request.php#L567)</small>

`public function bestEncoding(): string`

Get the best acceptable encoding from the Accept-Encoding header

**Return value**

- Type: `string`


---

### charsets() · <small>[🗎](../../src/Http/Request.php#L577)</small>

`public function charsets(bool $sort = false): array`

Get the list of acceptable charsets from the Accept-Charset header, with quality factors

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$sort` | bool | `false` | Whether to sort by quality (highest first) |

**Return value**

- Type: `array`
- Description: An array of ['charset' => string, 'quality' => float, ...] entries


---

### bestCharset() · <small>[🗎](../../src/Http/Request.php#L586)</small>

`public function bestCharset(): string`

Get the best acceptable charset from the Accept-Charset header

**Return value**

- Type: `string`


---

### isJson() · <small>[🗎](../../src/Http/Request.php#L632)</small>

`public function isJson(): bool`

Checks whether the request expects a JSON response based on Content-Type or Accept headers

**Return value**

- Type: `bool`


---

### isAjax() · <small>[🗎](../../src/Http/Request.php#L649)</small>

`public function isAjax(): bool`

Checks whether the request is an AJAX request based on X-Requested-With header or if it expects JSON

**Return value**

- Type: `bool`


---

### basicAuth() · <small>[🗎](../../src/Http/Request.php#L661)</small>

`public function basicAuth(): array|null`

Get Basic Auth credentials from the request, accounting for different server configurations

**Return value**

- Type: `array`|`null`
- Description: Returns ['username' => string, 'password' => string] or null if not present


---

### authorization() · <small>[🗎](../../src/Http/Request.php#L695)</small>

`public function authorization(): array|null`

Get any HTTP auth scheme from the request

**Return value**

- Type: `array`|`null`
- Description: Returns ['scheme' => string, 'token' => string] or null if not present


---

### userAgent() · <small>[🗎](../../src/Http/Request.php#L720)</small>

`public function userAgent(): string`

Get the User-Agent string from the request headers

**Return value**

- Type: `string`


---

### contentType() · <small>[🗎](../../src/Http/Request.php#L729)</small>

`public function contentType(): string`

Get the Content-Type header from the request

**Return value**

- Type: `string`


---

### file() · <small>[🗎](../../src/Http/Request.php#L782)</small>

`public function file(string $key): Azera\Http\UploadedFile|null`

Get the first uploaded file for a given field name, or null if not present

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$key` | string | - |  |

**Return value**

- Type: [UploadedFile](Http_UploadedFile.md)|`null`


---

### files() · <small>[🗎](../../src/Http/Request.php#L800)</small>

`public function files(string $key): array`

Get all uploaded files for a given field name, or an empty array if not present

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$key` | string | - |  |

**Return value**

- Type: `array`



---

[Back to the Index ⤴](README.md)
