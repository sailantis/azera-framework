# Class: Database

**Full name:** [Azera\Db\Database](../../src/Db/Database.php)

Manage a PDO connection and execute database operations.

## Public methods

### __construct() · <small>[🗎](../../src/Db/Database.php#L85)</small>

`public function __construct(string $dsn, string $user = '', string $pass = '', array $options = []): mixed`

Create a database connection with the given DSN, credentials, and options.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$dsn` | string | - |  |
| `$user` | string | `''` |  |
| `$pass` | string | `''` |  |
| `$options` | array | `[]` |  |

**Return value**

- Type: `mixed`

**Throws**

- Exception


---

### connect() · <small>[🗎](../../src/Db/Database.php#L119)</small>

`public function connect(): mixed`

Establish a PDO connection using the current configuration.

**Return value**

- Type: `mixed`

**Throws**

- Exception


---

### events() · <small>[🗎](../../src/Db/Database.php#L137)</small>

`public function events(): Psr\EventDispatcher\EventDispatcherInterface`

Return the event dispatcher, resolving and caching it on first use.

A no-op dispatcher is used when none is registered.

**Return value**

- Type: `Psr\EventDispatcher\EventDispatcherInterface`


---

### setAutoReconnect() · <small>[🗎](../../src/Db/Database.php#L154)</small>

`public function setAutoReconnect(bool $enabled = true, int $maxAttempts = 0, float $retryDelay = 1, float $backoffMultiplier = 2, float $maxRetryDelay = 30, bool $jitter = true, callable|null $onReconnect = null): static`

Configure automatic reconnection.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$enabled` | bool | `true` | Whether reconnection is enabled |
| `$maxAttempts` | int | `0` | Maximum attempts; 0 means unlimited |
| `$retryDelay` | float | `1` | Initial delay in seconds |
| `$backoffMultiplier` | float | `2` | Exponential backoff multiplier |
| `$maxRetryDelay` | float | `30` | Maximum delay in seconds |
| `$jitter` | bool | `true` | Whether retry delays include random jitter |
| `$onReconnect` | callable\|null | `null` | Callback receiving the attempt number and this instance |

**Return value**

- Type: `static`


---

### getAutoReconnect() · <small>[🗎](../../src/Db/Database.php#L179)</small>

`public function getAutoReconnect(): array|bool`

Return the auto-reconnect configuration.

**Return value**

- Type: `array`|`bool`


---

### query() · <small>[🗎](../../src/Db/Database.php#L194)</small>

`public function query(string $statement, array|null $params = null): PDOStatement|bool`

Execute SQL with optional parameters.

Returns the PDO statement when the query has result columns, or true
when it does not.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$statement` | string | - | SQL statement to execute |
| `$params` | array\|null | `null` | Optional parameters for prepared statements |

**Return value**

- Type: `PDOStatement`|`bool`

**Throws**

- Exception


---

### useStatementCache() · <small>[🗎](../../src/Db/Database.php#L272)</small>

`public function useStatementCache(bool $enabled = true, int $limit = 64): static`

Enable or disable reuse of prepared statements between calls.

This feature is experimental and disabled by default. Statement-level
gains have been measured, but endpoint-level results are within benchmark
noise. The statement pool is covered by tests, including the read paths
used by `selectRow()` and `selectAll()`.

Statement-level measurements (2026-12-08):

```
driver               prepare-each    prepared-once   win
sqlite               36.80 µs        30.30 µs        +6.50 µs  (+18%)
mysql, emulate on    53.20           52.00           +1.20 µs  (+2%)
mysql, emulate off   98.00           45.50           +52.50 µs (+54%)
pgsql                128.00          39.30           +88.70 µs (+69%)
```

Endpoint measurements:

```
GET /items       -19.2 µs   (noise; flips sign between runs)
GET /items/1      +3.8 µs   (noise)
GET /api/items    -0.6 µs   (noise)
GET /items-qb/1  +13.1 µs   (noise)
```

Results vary by driver; the endpoint measurements are within noise.
Measure against the target workload before enabling the cache.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$enabled` | bool | `true` | Whether to reuse statements. |
| `$limit` | int | `64` | Maximum idle statements held per connection. |

**Return value**

- Type: `static`


---

### usesStatementCache() · <small>[🗎](../../src/Db/Database.php#L286)</small>

`public function usesStatementCache(): bool`

Whether statement reuse is enabled.

**Return value**

- Type: `bool`


---

### releaseStatement() · <small>[🗎](../../src/Db/Database.php#L321)</small>

`public function releaseStatement(string $statement, PDOStatement $stmt): void`

Return an exhausted statement to the pool.

The cursor is closed before reuse; in SQLite WAL mode, an open cursor
can retain a read snapshot and block writers. Releasing is best-effort:
occupied slots are left unchanged, and statements that cannot be reset
are discarded.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$statement` | string | - |  |
| `$stmt` | PDOStatement | - |  |

**Return value**

- Type: `void`


---

### flushStatementCache() · <small>[🗎](../../src/Db/Database.php#L351)</small>

`public function flushStatementCache(): void`

Clear the statement pool.

Called when the connection is replaced because prepared statements
belong to their original connection.

**Return value**

- Type: `void`


---

### prepare() · <small>[🗎](../../src/Db/Database.php#L363)</small>

`public function prepare(string $statement): Azera\Db\Statement`

Prepare SQL and return a wrapper for the PDO statement.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$statement` | string | - | SQL statement to prepare |

**Return value**

- Type: [Statement](Db_Statement.md)

**Throws**

- Exception


---

### processPdoException() · <small>[🗎](../../src/Db/Database.php#L390)</small>

`public function processPdoException(PDOException $exception, string $operation, string|null $sql = null, array|null $params = null): mixed`

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$exception` | PDOException | - |  |
| `$operation` | string | - | Failed database operation |
| `$sql` | string\|null | `null` | Failed SQL statement, if known |
| `$params` | array\|null | `null` | Bound parameters, if known |

**Return value**

- Type: `mixed`

**Throws**

- Exception


---

### selectRow() · <small>[🗎](../../src/Db/Database.php#L528)</small>

`public function selectRow(string $query, array|null $params = null, int $fetchMode = 0): mixed`

Fetch one row using the specified PDO fetch mode.

Throws when $query produces no result columns: a write statement has no
row to fetch, and returning `true` for it made the failure show up later
as a bogus row or a TypeError in the caller. Use [`Database::query()`](Db_Database.md#query)
for writes.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$query` | string | - |  |
| `$params` | array\|null | `null` |  |
| `$fetchMode` | int | `0` |  |

**Return value**

- Type: `mixed`

**Throws**

- Exception  When the statement produces no result columns.


---

### selectAll() · <small>[🗎](../../src/Db/Database.php#L556)</small>

`public function selectAll(string $query, array|null $params = null, int $fetchMode = 0): array`

Fetch all rows using the specified PDO fetch mode.

Throws when $query produces no result columns: a write statement has no
rows to fetch, and returning `true` for it made `count()` on the result a
TypeError. Use [`Database::query()`](Db_Database.md#query) for writes.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$query` | string | - |  |
| `$params` | array\|null | `null` |  |
| `$fetchMode` | int | `0` |  |

**Return value**

- Type: `array`

**Throws**

- Exception  When the statement produces no result columns.


---

### rowCount() · <small>[🗎](../../src/Db/Database.php#L575)</small>

`public function rowCount(): int`

Return the affected-row count for the last statement.

**Return value**

- Type: `int`
- Description: Number of affected rows, or 0 if no statement has been executed.


---

### getDefaultFetchMode() · <small>[🗎](../../src/Db/Database.php#L583)</small>

`public function getDefaultFetchMode(): int`

Return the driver's default fetch mode, cached after the first lookup.

**Return value**

- Type: `int`


---

### inTransaction() · <small>[🗎](../../src/Db/Database.php#L594)</small>

`public function inTransaction(): bool`

Whether a transaction or nested savepoint is active.

**Return value**

- Type: `bool`


---

### lastInsertId() · <small>[🗎](../../src/Db/Database.php#L598)</small>

`public function lastInsertId(string|null $table = null, string|null $field = null): string|bool`

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$table` | string\|null | `null` |  |
| `$field` | string\|null | `null` |  |

**Return value**

- Type: `string`|`bool`


---

### begin() · <small>[🗎](../../src/Db/Database.php#L635)</small>

`public function begin(bool $nesting = true): int|bool`

Begin a transaction or, when nested, create a savepoint.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$nesting` | bool | `true` | Whether to create a savepoint for a nested transaction |

**Return value**

- Type: `int`|`bool`
- Description: Driver result, or false when nesting is disabled

**Throws**

- RuntimeException  If the transaction cannot be started


---

### commit() · <small>[🗎](../../src/Db/Database.php#L685)</small>

`public function commit(bool $nesting = true): int|bool`

Commit the transaction or release the current savepoint.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$nesting` | bool | `true` | Whether nested transaction levels use savepoints |

**Return value**

- Type: `int`|`bool`
- Description: Driver result, or false when nested handling is disabled

**Throws**

- RuntimeException  If no transaction is active


---

### rollback() · <small>[🗎](../../src/Db/Database.php#L741)</small>

`public function rollback(bool $nesting = true): int|bool`

Roll back the transaction or to the current savepoint.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$nesting` | bool | `true` | Whether nested transaction levels use savepoints |

**Return value**

- Type: `int`|`bool`
- Description: Driver result, or false when nested handling is disabled

**Throws**

- Exception


---

### quote() · <small>[🗎](../../src/Db/Database.php#L815)</small>

`public function quote(string|null $str): string|bool`

Quote a string value for SQL.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$str` | string\|null | - |  |

**Return value**

- Type: `string`|`bool`
- Description: Quoted value, or false if PDO cannot quote it


---

### quoteIdentifier() · <small>[🗎](../../src/Db/Database.php#L832)</small>

`public function quoteIdentifier(string|null ...$args): string`

Quote and join identifier parts using the driver's quote character.

Null parts are skipped and `*` is left unquoted.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$args` | string\|null | - | Identifier parts, such as schema, table, or column |

**Return value**

- Type: `string`
- Description: Quoted identifier


---

### getInternalConnection() · <small>[🗎](../../src/Db/Database.php#L860)</small>

`public function getInternalConnection(): PDO|null`

Return the underlying PDO connection.

**Return value**

- Type: `PDO`|`null`


---

### builder() · <small>[🗎](../../src/Db/Database.php#L868)</small>

`public function builder(): Azera\Db\Query`

Create a query builder using this connection.

**Return value**

- Type: [Query](Db_Query.md)


---

### supportsReturning() · <small>[🗎](../../src/Db/Database.php#L881)</small>

`public function supportsReturning(): bool`

Whether this server supports RETURNING on INSERT, UPDATE, and DELETE.

Supported versions are PostgreSQL, MySQL 8.0.27+, MariaDB 10.5.0+, and
SQLite 3.35+.

**Return value**

- Type: `bool`


---

### getDriver() · <small>[🗎](../../src/Db/Database.php#L913)</small>

`public function getDriver(): string`

Return the lowercase driver name parsed from the DSN.

**Return value**

- Type: `string`



---

[Back to the Index ⤴](README.md)
