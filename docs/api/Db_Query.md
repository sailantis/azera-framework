# Class: Query

**Full name:** [Azera\Db\Query](../../src/Db/Query.php)

Build and execute SELECT, INSERT, UPDATE, and DELETE queries.

**Example**

```php
// SELECT (raw/literal table)
$users = Query::raw()->table('users')->where('active', 1)->select();
$user = Query::raw()->table('users')->where('id', 5)->first();

// SELECT (model — resolves table, connection, and enables hydration)
$users = User::query()->where('status', 'active')->select();

// INSERT
Query::raw()->table('users')->insert(['name' => 'John', 'email' => 'john@example.com']);

// UPSERT with ON CONFLICT/ON DUPLICATE KEY UPDATE
Query::raw()->table('users')->upsert(['id' => 1, 'name' => 'John', 'email' => 'john@example.com']);

// UPDATE
Query::raw()->table('users')->where('id', 5)->update(['name' => 'Jane']);

// DELETE
Query::raw()->table('users')->where('id', 5)->delete();

// EXISTS / COUNT
$exists = Query::raw()->table('users')->where('email', 'test@example.com')->exists();
$count = Query::raw()->table('users')->where('active', 1)->count();
```

## Public methods

### __construct() · <small>[🗎](../../src/Db/Query.php#L188)</small>

`public function __construct(Azera\Db\Database|null $db = null): mixed`

Create a query, optionally using the given database connection.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$db` | [Database](Db_Database.md)\|null | `null` |  |

**Return value**

- Type: `mixed`


---

### new() · <small>[🗎](../../src/Db/Query.php#L196)</small>

`public static function new(Azera\Db\Database|null $db = null): static`

Create a query using the default table resolver.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$db` | [Database](Db_Database.md)\|null | `null` |  |

**Return value**

- Type: `static`


---

### raw() · <small>[🗎](../../src/Db/Query.php#L204)</small>

`public static function raw(Azera\Db\Database|null $db = null): static`

Create a query that treats table names as literal and skips model mapping.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$db` | [Database](Db_Database.md)\|null | `null` |  |

**Return value**

- Type: `static`


---

### modelFor() · <small>[🗎](../../src/Db/Query.php#L218)</small>

`public static function modelFor(string $modelClass, Azera\Db\Database|null $db = null): Azera\Db\Query`

Create a model-backed query, optionally with an explicit connection.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$modelClass` | string | - |  |
| `$db` | [Database](Db_Database.md)\|null | `null` |  |

**Return value**

- Type: [Query](Db_Query.md)


---

### using() · <small>[🗎](../../src/Db/Query.php#L228)</small>

`public function using(Azera\Db\Resolver\TableResolver $resolver): static`

Set the table resolver for this query.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$resolver` | [TableResolver](Db_Resolver_TableResolver.md) | - |  |

**Return value**

- Type: `static`


---

### table() · <small>[🗎](../../src/Db/Query.php#L321)</small>

`public function table(string $name, string|null $alias = null): static`

Set the query table and resolve it through the current [`TableResolver`](Db_Resolver_TableResolver.md).

The name may include an alias as `"table" AS "alias"` or `"table alias"`.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$name` | string | - | Logical table or model name |
| `$alias` | string\|null | `null` | Optional table alias |

**Return value**

- Type: `static`

**Throws**

- Exception


---

### from() · <small>[🗎](../../src/Db/Query.php#L355)</small>

`public function from(Azera\Db\Query|string $source, string|null $alias = null): static`

Set the source to a subquery or table expression.

Query sources are wrapped in parentheses; an optional alias may be
supplied for a subquery.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$source` | [Query](Db_Query.md)\|string | - | Subquery or raw table expression |
| `$alias` | string\|null | `null` | Optional alias for the subquery |

**Return value**

- Type: `static`

**Throws**

- Exception


---

### columns() · <small>[🗎](../../src/Db/Query.php#L396)</small>

`public function columns(array|string|null $columns): static`

Set the columns for a SELECT query.

Accepts a comma-separated string or an array. In model mode, column
names are checked against metadata; use [`Sql::raw()`](Db_Sql.md#raw) for
expressions.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$columns` | array\|string\|null | - |  |

**Return value**

- Type: `static`


---

### limit() · <small>[🗎](../../src/Db/Query.php#L464)</small>

`public function limit(int $limit, int|null $offset = null): static`

Set the row limit and optional offset.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$limit` | int | - | Number of rows to limit |
| `$offset` | int\|null | `null` | Optional offset for the limit |

**Return value**

- Type: `static`


---

### offset() · <small>[🗎](../../src/Db/Query.php#L478)</small>

`public function offset(int $offset): static`

Set the SELECT offset.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$offset` | int | - | Number of rows to offset |

**Return value**

- Type: `static`


---

### values() · <small>[🗎](../../src/Db/Query.php#L491)</small>

`public function values(object|array $values, bool $escape = true): static`

Add values for an INSERT or UPDATE from an array or an object's
public properties.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$values` | object\|array | - |  |
| `$escape` | bool | `true` |  |

**Return value**

- Type: `static`


---

### bulkValues() · <small>[🗎](../../src/Db/Query.php#L515)</small>

`public function bulkValues(array $valuesList = [], bool $escape = true): static`

Set rows for a bulk INSERT. Each row maps columns to values.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$valuesList` | array | `[]` |  |
| `$escape` | bool | `true` |  |

**Return value**

- Type: `static`


---

### hasValues() · <small>[🗎](../../src/Db/Query.php#L535)</small>

`public function hasValues(): bool`

Check whether the query has values.

**Return value**

- Type: `bool`


---

### set() · <small>[🗎](../../src/Db/Query.php#L547)</small>

`public function set(array|string $column, mixed $value = null, bool $escape = true): static`

Set one or more values for an INSERT or UPDATE.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$column` | array\|string | - |  |
| `$value` | mixed | `null` |  |
| `$escape` | bool | `true` |  |

**Return value**

- Type: `static`


---

### innerJoin() · <small>[🗎](../../src/Db/Query.php#L591)</small>

`public function innerJoin(Azera\Db\Query|string $model, Azera\Db\Condition|string|null $alias = null, Azera\Db\Condition|string|null $conditions = null): static`

Add an INNER JOIN.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$model` | [Query](Db_Query.md)\|string | - |  |
| `$alias` | [Condition](Db_Condition.md)\|string\|null | `null` |  |
| `$conditions` | [Condition](Db_Condition.md)\|string\|null | `null` |  |

**Return value**

- Type: `static`

**Throws**

- Exception


---

### leftJoin() · <small>[🗎](../../src/Db/Query.php#L604)</small>

`public function leftJoin(Azera\Db\Query|string $model, Azera\Db\Condition|string|null $alias = null, Azera\Db\Condition|string|null $conditions = null): static`

Add a LEFT JOIN.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$model` | [Query](Db_Query.md)\|string | - |  |
| `$alias` | [Condition](Db_Condition.md)\|string\|null | `null` |  |
| `$conditions` | [Condition](Db_Condition.md)\|string\|null | `null` |  |

**Return value**

- Type: `static`

**Throws**

- Exception


---

### rightJoin() · <small>[🗎](../../src/Db/Query.php#L617)</small>

`public function rightJoin(Azera\Db\Query|string $model, Azera\Db\Condition|string|null $alias = null, Azera\Db\Condition|string|null $conditions = null): static`

Add a RIGHT JOIN.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$model` | [Query](Db_Query.md)\|string | - |  |
| `$alias` | [Condition](Db_Condition.md)\|string\|null | `null` |  |
| `$conditions` | [Condition](Db_Condition.md)\|string\|null | `null` |  |

**Return value**

- Type: `static`

**Throws**

- Exception


---

### crossJoin() · <small>[🗎](../../src/Db/Query.php#L630)</small>

`public function crossJoin(Azera\Db\Query|string $model, Azera\Db\Condition|string|null $alias = null, Azera\Db\Condition|string|null $conditions = null): static`

Add a CROSS JOIN.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$model` | [Query](Db_Query.md)\|string | - |  |
| `$alias` | [Condition](Db_Condition.md)\|string\|null | `null` |  |
| `$conditions` | [Condition](Db_Condition.md)\|string\|null | `null` |  |

**Return value**

- Type: `static`

**Throws**

- Exception


---

### join() · <small>[🗎](../../src/Db/Query.php#L644)</small>

`public function join(Azera\Db\Query|string $model, Azera\Db\Condition|string|null $alias = null, Azera\Db\Condition|string|null $conditions = null, string|null $type = null): static`

Add a JOIN clause.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$model` | [Query](Db_Query.md)\|string | - |  |
| `$alias` | [Condition](Db_Condition.md)\|string\|null | `null` |  |
| `$conditions` | [Condition](Db_Condition.md)\|string\|null | `null` |  |
| `$type` | string\|null | `null` |  |

**Return value**

- Type: `static`

**Throws**

- Exception


---

### orderBy() · <small>[🗎](../../src/Db/Query.php#L712)</small>

`public function orderBy(array|string $orderBy): static`

Set the ORDER BY clause.

Model-backed terms are checked against metadata. Use [`Sql::raw()`](Db_Sql.md#raw)
for an explicit SQL expression.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$orderBy` | array\|string | - |  |

**Return value**

- Type: `static`


---

### bind() · <small>[🗎](../../src/Db/Query.php#L735)</small>

`public function bind(object|array $bindParams): static`

Set named parameters for the prepared statement.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$bindParams` | object\|array | - |  |

**Return value**

- Type: `static`


---

### returnSql() · <small>[🗎](../../src/Db/Query.php#L749)</small>

`public function returnSql(bool $returnSql = true): static`

Set whether to return SQL instead of executing the query.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$returnSql` | bool | `true` |  |

**Return value**

- Type: `static`


---

### distinct() · <small>[🗎](../../src/Db/Query.php#L764)</small>

`public function distinct(bool $distinct): static`

Set whether SELECT uses DISTINCT.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$distinct` | bool | - |  |

**Return value**

- Type: `static`


---

### injectBeforeColumns() · <small>[🗎](../../src/Db/Query.php#L775)</small>

`public function injectBeforeColumns(string $inject): static`

Set SQL to insert before the SELECT column list.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$inject` | string | - |  |

**Return value**

- Type: `static`


---

### groupBy() · <small>[🗎](../../src/Db/Query.php#L790)</small>

`public function groupBy(array|string $groupBy): static`

Set the GROUP BY clause.

Model-backed fields are checked against metadata. Use [`Sql::raw()`](Db_Sql.md#raw)
for an explicit SQL expression.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$groupBy` | array\|string | - |  |

**Return value**

- Type: `static`


---

### forUpdate() · <small>[🗎](../../src/Db/Query.php#L814)</small>

`public function forUpdate(bool $forUpdate): static`

Set whether to add a FOR UPDATE clause.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$forUpdate` | bool | - |  |

**Return value**

- Type: `static`


---

### sharedLock() · <small>[🗎](../../src/Db/Query.php#L825)</small>

`public function sharedLock(bool $sharedLock): static`

Set whether to add a shared-lock clause.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$sharedLock` | bool | - |  |

**Return value**

- Type: `static`


---

### replace() · <small>[🗎](../../src/Db/Query.php#L840)</small>

`public function replace(bool $replace = true): static`

Set whether to use REPLACE INTO (MySQL or SQLite).

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$replace` | bool | `true` |  |

**Return value**

- Type: `static`


---

### ignore() · <small>[🗎](../../src/Db/Query.php#L851)</small>

`public function ignore(bool $ignore = true): static`

Set whether to ignore insert conflicts.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$ignore` | bool | `true` |  |

**Return value**

- Type: `static`


---

### updateValues() · <small>[🗎](../../src/Db/Query.php#L870)</small>

`public function updateValues(array $updateValues, bool $escape = true): static`

Set assignments for the upsert conflict action.

A list uses values from the attempted insert (`EXCLUDED` or `VALUES`);
an associative array supplies explicit assignments. If omitted, the
assignments are derived from the insert columns, excluding the conflict
target. On SQLite, explicitly updating the primary key uses a
delete-and-insert conflict path.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$updateValues` | array | - |  |
| `$escape` | bool | `true` |  |

**Return value**

- Type: `static`


---

### conflict() · <small>[🗎](../../src/Db/Query.php#L903)</small>

`public function conflict(array|string|null $target): static`

Set the column conflict target for PostgreSQL or SQLite.

Accepts an array or a comma-separated string of column names. A
partial-index predicate can be set with `conflictWhere()`.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$target` | array\|string\|null | - | Column names |

**Return value**

- Type: `static`


---

### conflictConstraint() · <small>[🗎](../../src/Db/Query.php#L938)</small>

`public function conflictConstraint(string|null $constraint): static`

Set the constraint name for PostgreSQL's ON CONFLICT clause.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$constraint` | string\|null | - |  |

**Return value**

- Type: `static`


---

### conflictWhere() · <small>[🗎](../../src/Db/Query.php#L963)</small>

`public function conflictWhere(string $predicate): static`

Set the partial-index predicate for the ON CONFLICT clause.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$predicate` | string | - |  |

**Return value**

- Type: `static`


---

### returning() · <small>[🗎](../../src/Db/Query.php#L980)</small>

`public function returning(array|string|null $columns): static`

Set the columns returned by a write query.

Support depends on the database driver.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$columns` | array\|string\|null | - |  |

**Return value**

- Type: `static`

**Throws**

- Exception


---

### with() · <small>[🗎](../../src/Db/Query.php#L1002)</small>

`public function with(string $relation): static`

Eager-load a relation declared by an ORM attribute.

BelongsTo and HasOne relations use LEFT JOINs; HasMany relations are
loaded in a second query by parent IDs.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$relation` | string | - |  |

**Return value**

- Type: `static`


---

### toSql() · <small>[🗎](../../src/Db/Query.php#L1019)</small>

`public function toSql(): string`

Compile and return the SQL without executing the query.

**Return value**

- Type: `string`

**Throws**

- Exception


---

### select() · <small>[🗎](../../src/Db/Query.php#L1033)</small>

`public function select(array|string|null $columns = null): Azera\Db\ResultSet|Azera\Orm\JoinedResultSet|string`

Execute the SELECT query, or return its SQL when returnSql is enabled.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$columns` | array\|string\|null | `null` | Columns to select, or null to ignore parameter. Can be either a comma-separated string or an array of column names. |

**Return value**

- Type: [ResultSet](Db_ResultSet.md)|[JoinedResultSet](Orm_JoinedResultSet.md)|`string`
- Description: ResultSet normally, JoinedResultSet on the eager-load path, string when returnSql is true

**Throws**

- Exception


---

### entities() · <small>[🗎](../../src/Db/Query.php#L1128)</small>

`public function entities(): array`

Execute the SELECT and hydrate rows into identity-mapped entities.

Requires a model-backed query. Explicit columns are honored; SQL
errors are raised for unknown columns.

**Return value**

- Type: `array`

**Throws**

- Exception|\LogicException


---

### firstEntity() · <small>[🗎](../../src/Db/Query.php#L1160)</small>

`public function firstEntity(): object|null`

Return the first matching entity, or null.

Applies LIMIT 1 and clears the offset on the cloned query.

**Return value**

- Type: `object`|`null`

**Throws**

- Exception|\LogicException


---

### fresh() · <small>[🗎](../../src/Db/Query.php#L1182)</small>

`public function fresh(bool $fresh = true): static`

Set whether hydration terminals refresh identity-map entries.

When enabled, entities() and firstEntity() refresh existing objects
with current row data. Pending writes remain unchanged. For primary-key
lookups, use {@see \Azera\Orm\EntityManager::find($class, $id, fresh: true)}
or Model::find($id, fresh: true).

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$fresh` | bool | `true` |  |

**Return value**

- Type: `static`


---

### first() · <small>[🗎](../../src/Db/Query.php#L1387)</small>

`public function first(): Azera\Orm\Model|string|null`

Execute the SELECT and return its first entity, or null.

Returns the SQL string instead when returnSql is enabled. Eager-loaded
queries return the first root entity with its relations.

**Return value**

- Type: [Model](Orm_Model.md)|`string`|`null`
- Description: First entity, or SQL string, or null if no results

**Throws**

- Exception


---

### insert() · <small>[🗎](../../src/Db/Query.php#L1407)</small>

`public function insert(array|null $data = null): Azera\Db\ResultSet|array|string|bool`

Execute an INSERT or UPSERT, or return the SQL when requested.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$data` | array\|null | `null` | Data to insert |

**Return value**

- Type: [ResultSet](Db_ResultSet.md)|`array`|`string`|`bool`
- Description: Insert ID, true on success, or SQL string, or result of returning clause

**Throws**

- Exception


---

### upsert() · <small>[🗎](../../src/Db/Query.php#L1418)</small>

`public function upsert(array|null $data = null): Azera\Db\ResultSet|array|string|bool`

Execute an UPSERT, or return the SQL when requested.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$data` | array\|null | `null` | Data to insert |

**Return value**

- Type: [ResultSet](Db_ResultSet.md)|`array`|`string`|`bool`
- Description: Insert ID, true on success, or SQL string, or result of returning clause

**Throws**

- Exception


---

### update() · <small>[🗎](../../src/Db/Query.php#L1457)</small>

`public function update(array|null $data = null): Azera\Db\ResultSet|array|string|int`

Execute an UPDATE, or return the SQL when requested.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$data` | array\|null | `null` | Data to update |

**Return value**

- Type: [ResultSet](Db_ResultSet.md)|`array`|`string`|`int`
- Description: Number of affected rows or SQL string, or row of returning clause

**Throws**

- Exception


---

### delete() · <small>[🗎](../../src/Db/Query.php#L1487)</small>

`public function delete(): Azera\Db\ResultSet|array|string|int`

Execute a DELETE.

**Return value**

- Type: [ResultSet](Db_ResultSet.md)|`array`|`string`|`int`
- Description: Number of affected rows, SQL string, or result of returning clause

**Throws**

- Exception


---

### truncate() · <small>[🗎](../../src/Db/Query.php#L1512)</small>

`public function truncate(): string|int`

Execute a TRUNCATE, or return the SQL when requested.

**Return value**

- Type: `string`|`int`
- Description: Number of affected rows or SQL string

**Throws**

- Exception


---

### exists() · <small>[🗎](../../src/Db/Query.php#L1533)</small>

`public function exists(): string|bool`

Check whether any rows match the query.

**Return value**

- Type: `string`|`bool`

**Throws**

- Exception


---

### count() · <small>[🗎](../../src/Db/Query.php#L1560)</small>

`public function count(): string|int`

Count rows matching the query.

**Return value**

- Type: `string`|`int`
- Description: Number of matching rows or SQL string

**Throws**

- Exception


---

### getBindings() · <small>[🗎](../../src/Db/Query.php#L2386)</small>

`public function getBindings(): array`

Return bound and subquery parameters.

**Return value**

- Type: `array`


---

### paginate() · <small>[🗎](../../src/Db/Query.php#L2398)</small>

`public function paginate(int $page = 1, int $pageSize = 30, bool $reverse = false): Azera\Db\Paginator`

Create a paginator for this query.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$page` | int | `1` | Page number (1-based) |
| `$pageSize` | int | `30` | Number of items per page |
| `$reverse` | bool | `false` | Whether to reverse the order of results (for efficient deep pagination) |

**Return value**

- Type: [Paginator](Db_Paginator.md)


---

### getRowCount() · <small>[🗎](../../src/Db/Query.php#L2438)</small>

`public function getRowCount(): int`

Return the row count reported for the last statement.

**Return value**

- Type: `int`



---

[Back to the Index ⤴](README.md)
