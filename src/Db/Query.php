<?php

namespace Azera\Db;

use Azera\AppContext;
use Azera\Orm\Metadata;
use Azera\Orm\Model;
use Azera\Db\Resolver\LiteralResolver;
use Azera\Db\Resolver\ModelResolver;
use Azera\Db\Resolver\TableResolver;
use LogicException;
use PDOStatement;

/**
 * Build and execute SELECT, INSERT, UPDATE, and DELETE queries.
 *
 * @template T of Model
 * @method static Query<T> new(?Database $db = null)
 *
 * The typed return annotations on first() and entities() are defined on
 * those methods below.
 *
 * @example
 * // SELECT (raw/literal table)
 * $users = Query::raw()->table('users')->where('active', 1)->select();
 * $user = Query::raw()->table('users')->where('id', 5)->first();
 *
 * // SELECT (model — resolves table, connection, and enables hydration)
 * $users = User::query()->where('status', 'active')->select();
 *
 * // INSERT
 * Query::raw()->table('users')->insert(['name' => 'John', 'email' => 'john@example.com']);
 *
 * // UPSERT with ON CONFLICT/ON DUPLICATE KEY UPDATE
 * Query::raw()->table('users')->upsert(['id' => 1, 'name' => 'John', 'email' => 'john@example.com']);
 *
 * // UPDATE
 * Query::raw()->table('users')->where('id', 5)->update(['name' => 'Jane']);
 *
 * // DELETE
 * Query::raw()->table('users')->where('id', 5)->delete();
 *
 * // EXISTS / COUNT
 * $exists = Query::raw()->table('users')->where('email', 'test@example.com')->exists();
 * $count = Query::raw()->table('users')->where('active', 1)->count();
 */
class Query extends Condition
{
    /* -------------------------------------------------------------
     *  RESOLVER
     * ------------------------------------------------------------- */

    /**
     * Resolver for this query; resolved lazily from AppContext when unset.
     */
    protected ?TableResolver $resolver = null;

    /**
     * Resolved descriptor for the primary table, set by {@see table()}.
     *
     * @var array{source: string, schema: ?string, read: ?string, write: ?string, modelClass: ?class-string, idFields: ?array}|null
     */
    protected ?array $resolvedSource = null;

    /**
     * Model class behind each SQL table qualifier, keyed by alias.
     *
     * Populated by {@see table()}, {@see from()} and {@see join()} for the
     * primary source and every join, so a qualified field is validated
     * against the metadata of the source it names. A `null` value marks a
     * qualifier with no model metadata (subquery, literal table, mapping
     * entry); an absent key marks a qualifier that was not registered yet.
     *
     * @var array<string, ?class-string>
     */
    protected array $qualifierModels = [];

    /**
     * @var array<string, string> Qualified fields whose qualifier was unknown
     *      when they were set, awaiting a later join() and re-checked at
     *      compile time.
     */
    protected array $deferredFields = [];

    /**
     * Select-list aliases declared on this query, keyed by alias name.
     *
     * Collected from string terms (`title AS name`) and Sql nodes
     * (`Sql::raw(...)->as('n')`) in {@see columns()}, so ORDER BY and
     * GROUP BY accept an alias the query itself declared.
     *
     * @var array<string, true>
     */
    protected array $columnAliases = [];

    /* -------------------------------------------------------------
     *  INSTANCE PROPERTIES
     * ------------------------------------------------------------- */

    protected array $manualBindings = [];

    protected int $limit = 0;

    protected int $offset = 0;

    protected int $rowCount;

    protected bool $isReadQuery = true;

    protected bool $forceSelect = false;

    protected ?array $columns = null;

    protected array $joins = [];

    protected array $orderBy;

    protected array $values;

    protected ?string $table = null;

    protected bool $returnSql = false;

    /** @var array<string, Database> Per-role connection cache (see getDb()). */
    protected array $roleDbs = [];

    /* -------------------------------------------------------------
     *  SELECT-SPECIFIC PROPERTIES
     * ------------------------------------------------------------- */

    protected array $groupBy;

    protected bool $forUpdate;

    protected bool $sharedLock;

    protected bool $distinct;

    protected string $preColumnInjection;

    /* -------------------------------------------------------------
     *  INSERT-SPECIFIC PROPERTIES
     * ------------------------------------------------------------- */

    protected bool $replaceInto = false;

    protected bool $ignore = false;

    protected array $updateValues = [];

    protected bool $updateValuesIsList = false;

    /**
     * Whether ORM hydration terminals refresh identity-map hits from the
     * current rows. Pending writes remain unchanged.
     */
    protected bool $freshRead = false;

    /**
     * The columns that form the conflict target for an upsert.
     */
    protected ?array $conflictColumns = null;

    /**
     * The name of the unique constraint for an upsert conflict target.
     */
    protected ?string $conflictConstraint = null;

    /**
     * The partial-index predicate for an upsert conflict target.
     */
    protected ?string $conflictWhere = null;

    /**
     * The columns or expressions to return after an INSERT/UPDATE operation.
     */
    protected array|string|null $returning = null;

    /* -------------------------------------------------------------
     *  CONSTRUCTOR & FACTORY
     * ------------------------------------------------------------- */

    /**
     * Create a query, optionally using the given database connection.
     *
     * @param Database|null $db
     */
    public function __construct(?Database $db = null)
    {
        parent::__construct($db);
    }

    /**
     * Create a query using the default table resolver.
     */
    public static function new(?Database $db = null): static
    {
        return new static($db);
    }

    /**
     * Create a query that treats table names as literal and skips model mapping.
     */
    public static function raw(?Database $db = null): static
    {
        return (new static($db))
            ->using(AppContext::instance()->get(LiteralResolver::class));
    }

    /**
     * Create a model-backed query, optionally with an explicit connection.
     *
     * @template TModel of Model
     * @param class-string<TModel> $modelClass
     * @param Database|null $db
     * @return self<TModel>
     */
    public static function modelFor(string $modelClass, ?Database $db = null): self
    {
        return (new static($db))
            ->using(AppContext::instance()->get(ModelResolver::class))
            ->table($modelClass);
    }

    /**
     * Set the table resolver for this query.
     */
    public function using(TableResolver $resolver): static
    {
        $this->resolver = $resolver;
        return $this;
    }

    /**
     * Resolve a logical name to a source descriptor.
     *
     * @return array{source: string, schema: ?string, read: ?string, write: ?string, modelClass: ?class-string, idFields: ?array}
     */
    protected function resolve(string $name): array
    {
        if ($this->resolver === null) {
            $this->resolver = AppContext::instance()->get(TableResolver::class);
        }

        $resolved = $this->resolver->resolve($name);
        $this->assertSqlSource($resolved);

        return $resolved;
    }

    /**
     * Require a SQL-backed source.
     *
     * This builder compiles SQL through {@see Database}; models routed to
     * another store should be queried through the EntityManager or facade.
     *
     * @param array{modelClass: ?class-string} $resolved
     */
    protected function assertSqlSource(array $resolved): void
    {
        $class = $resolved['modelClass'] ?? null;
        if ($class === null || Metadata::isCompiling($class)) {
            return;
        }

        $store = Metadata::for($class)['store'] ?? 'sql';
        if ($store === 'sql') {
            return;
        }

        throw new \LogicException(
            "Query builds SQL, but {$class} is routed to the '{$store}' store. "
                . 'Use the EntityManager instead: '
                . '$em->find(' . $class . '::class, $id), $em->findBy(' . $class . '::class, $where), '
                . '$em->persist(...)->flush(). The ' . $class . ' facade offers find()/findOrFail()/'
                . 'findOne()/findAll() for the same reads.'
        );
    }

    /**
     * Get the connection from the explicit setting, resolved source role,
     * or AppContext default, in that order.
     * @return Database
     * @throws Exception
     */
    protected function getDb(): Database
    {
        if ($this->db !== null) {
            return $this->db;
        }

        // Cache by role because this query can switch between read and write
        // operations.
        if ($this->resolvedSource !== null) {
            $role = $this->isReadQuery
                ? ($this->resolvedSource['read'] ?? null)
                : ($this->resolvedSource['write'] ?? null);
            if ($role !== null) {
                return $this->roleDbs[$role] ??= AppContext::instance()->dbManager()->getOrDefault($role);
            }
        }

        $role = $this->isReadQuery ? 'read' : 'write';
        return $this->roleDbs[$role] ??= AppContext::instance()->dbManager()->getOrDefault($role);
    }

    /* -------------------------------------------------------------
     *  TABLE SETUP
     * ------------------------------------------------------------- */

    /**
     * Set the query table and resolve it through the current {@see TableResolver}.
     *
     * The name may include an alias as `"table" AS "alias"` or `"table alias"`.
     *
     * @param string $name Logical table or model name
     * @param string|null $alias Optional table alias
     * @return static
     * @throws Exception
     */
    public function table(string $name, ?string $alias = null): static
    {
        // Extract an inline alias when no alias argument was supplied.
        $name = preg_replace('/\s+/', ' ', trim($name));
        if ($alias === null && strcspn($name, "()'") === strlen($name)) {
            if ($offset = strripos($name, ' AS ')) {
                $alias = substr($name, $offset + 4);
                $name  = substr($name, 0, $offset);
            } elseif ($offset = strrpos($name, ' ')) {
                $alias = substr($name, $offset + 1);
                $name  = substr($name, 0, $offset);
            }
        }

        $resolved = $this->resolve($name);
        $this->resolvedSource = $resolved;
        $this->table          = $this->getFullTableName($name, $alias);
        $this->forceSelect    = false;
        $this->registerQualifier($alias, $resolved);
        $this->registerQualifier($resolved['source'], $resolved);
        $this->registerQualifier($name, $resolved);
        return $this;
    }

    /**
     * Set the source to a subquery or table expression.
     *
     * Query sources are wrapped in parentheses; an optional alias may be
     * supplied for a subquery.
     * @param string|Query $source Subquery or raw table expression
     * @param string|null $alias Optional alias for the subquery
     * @return $this
     * @throws Exception
     */
    public function from(string|Query $source, ?string $alias = null): static
    {
        if ($source instanceof Query) {
            $this->resolvedSource   = null;
            $this->subQueryBindings = $source->getBindings() + $this->subQueryBindings;
            $this->forceSelect      = true; // Subqueries use SELECT mode.
            $sql = '(' . $source->toSql() . ')';
            if ($alias) {
                $sql .= ' AS ' . $this->quoteIdentifier($alias);
            }
            // A subquery exposes columns we cannot check against metadata.
            $this->registerQualifier($alias, null);
        } else {
            $resolved = $this->resolve($source);
            $this->resolvedSource = $resolved;
            $this->forceSelect    = false;
            $sql = $this->getFullTableName($source, $alias);
            $this->registerQualifier($alias, $resolved);
            $this->registerQualifier($resolved['source'], $resolved);
            $this->registerQualifier($source, $resolved);
        }

        $this->table = $sql;

        return $this;
    }

    /* -------------------------------------------------------------
     *  FLUENT METHODS (SHARED)
     * ------------------------------------------------------------- */

    /**
     * Set the columns for a SELECT query.
     *
     * Accepts a comma-separated string or an array. In model mode, column
     * names are checked against metadata; use {@see Sql::raw()} for
     * expressions.
     *
     * @param string|array|null $columns
     * @return $this
     */
    public function columns(string|array|null $columns): static
    {
        if (!empty($columns)) {
            $list = \is_array($columns)
                ? $columns
                : explode(',', $columns);

            foreach ($list as $column) {
                // Sql nodes represent explicit SQL expressions.
                if ($column instanceof Sql) {
                    if (($alias = $column->getAlias()) !== null) {
                        $this->columnAliases[$alias] = true;
                    }
                    continue;
                }

                $this->registerColumnAlias((string) $column);
                $this->validateColumnTerm((string) $column);
            }

            $this->columns = $list;
        } else {
            $this->columns = null;
        }
        return $this;
    }

    /**
     * Remember a select-list alias declared via `<term> AS <alias>` so a
     * later ORDER BY / GROUP BY may refer to it.
     */
    protected function registerColumnAlias(string $column): void
    {
        $term = trim($column);
        if (preg_match('/^(.+?)\s+AS\s+(\S+)$/i', $term, $m)) {
            $this->columnAliases[trim($m[2], '"`')] = true;
        }
    }

    /**
     * Validate a model-backed column term: a field, qualified field, or
     * field with an alias.
     */
    protected function validateColumnTerm(string $column): void
    {
        if ($this->modelFields() === null) {
            return;
        }

        $term = trim($column);
        if ($term === '' || $term === '*') {
            return;
        }

        // Remove a trailing alias.
        if (preg_match('/^(.+?)\s+AS\s+\S+$/i', $term, $m)) {
            $term = trim($m[1]);
        }

        $this->validateField($term);
    }

    /**
     * Set the row limit and optional offset.
     * @param int $limit Number of rows to limit
     * @param int|null $offset Optional offset for the limit
     * @return $this
     */
    public function limit(int $limit, ?int $offset = null): static
    {
        $this->limit = $limit;
        if ($offset !== null) {
            $this->offset = $offset;
        }
        return $this;
    }

    /**
     * Set the SELECT offset.
     * @param int $offset Number of rows to offset
     * @return $this
     */
    public function offset(int $offset): static
    {
        $this->offset = $offset;
        return $this;
    }

    /**
     * Add values for an INSERT or UPDATE from an array or an object's
     * public properties.
     * @param array|object $values
     * @param bool $escape
     * @return $this
     */
    public function values(array|object $values, bool $escape = true): static
    {
        $values = \is_object($values)
            ? \get_object_vars($values)
            : $values;

        if ($escape) {
            foreach ($values as $index => $value) {
                // Serialize SQL expressions when the query is compiled.
                if (!($value instanceof Sql)) {
                    $values[$index] = $this->escapeValue($value);
                }
            }
        }
        $this->values[] = $values;
        return $this;
    }

    /**
     * Set rows for a bulk INSERT. Each row maps columns to values.
     * @param array $valuesList
     * @param bool $escape
     * @return $this
     */
    public function bulkValues(array $valuesList = [], bool $escape = true): static
    {
        if ($escape) {
            foreach ($valuesList as $index => $values) {
                foreach ($values as $key => $value) {
                    // Serialize SQL expressions when the query is compiled.
                    if (!($value instanceof Sql)) {
                        $valuesList[$index][$key] = $this->escapeValue($value);
                    }
                }
            }
        }
        $this->values = array_values($valuesList);
        return $this;
    }

    /**
     * Check whether the query has values.
     * @return bool
     */
    public function hasValues(): bool
    {
        return !empty($this->values[0]);
    }

    /**
     * Set one or more values for an INSERT or UPDATE.
     * @param string|array $column
     * @param mixed $value
     * @param bool $escape
     * @return $this
     */
    public function set(string|array $column, mixed $value = null, bool $escape = true): static
    {
        if (!isset($this->values[0])) {
            $this->values[] = [];
        }
        $index = count($this->values) - 1;
        if (\is_array($column)) {
            foreach ($column as $sKey => $value) {
                if ($escape && !($value instanceof Sql)) {
                    $value = $this->escapeValue($value);
                }
                $this->values[$index][$sKey] = $value;
            }
        } else {
            if ($escape && !($value instanceof Sql)) {
                $value = $this->escapeValue($value);
            }
            $this->values[$index][$column] = $value;
        }
        return $this;
    }

    /**
     * Validate the field in an explicit three-argument where() condition.
     */
    protected function validateConditionField(string $condition): string
    {
        // Remove a trailing operator before validating the left-hand field.
        $candidate = trim($condition);
        if (preg_match('/^(.*?)\s*(?:=|!=|<>|<|<=|>|>=)\s*$/', $candidate, $m)) {
            $candidate = trim($m[1]);
        }
        $this->validateField($candidate);
        return $condition;
    }

    /**
     * Add an INNER JOIN.
     * @param string|Query $model
     * @param string|Condition|null $alias
     * @param string|Condition|null $conditions
     * @return $this
     * @throws Exception
     */
    public function innerJoin(string|Query $model, string|Condition|null $alias = null, string|Condition|null $conditions = null): static
    {
        return $this->join($model, $alias, $conditions, 'INNER');
    }

    /**
     * Add a LEFT JOIN.
     * @param string|Query $model
     * @param string|Condition|null $alias
     * @param string|Condition|null $conditions
     * @return $this
     * @throws Exception
     */
    public function leftJoin(string|Query $model, string|Condition|null $alias = null, string|Condition|null $conditions = null): static
    {
        return $this->join($model, $alias, $conditions, 'LEFT');
    }

    /**
     * Add a RIGHT JOIN.
     * @param string|Query $model
     * @param string|Condition|null $alias
     * @param string|Condition|null $conditions
     * @return $this
     * @throws Exception
     */
    public function rightJoin(string|Query $model, string|Condition|null $alias = null, string|Condition|null $conditions = null): static
    {
        return $this->join($model, $alias, $conditions, 'RIGHT');
    }

    /**
     * Add a CROSS JOIN.
     * @param string|Query $model
     * @param string|Condition|null $alias
     * @param string|Condition|null $conditions
     * @return $this
     * @throws Exception
     */
    public function crossJoin(string|Query $model, string|Condition|null $alias = null, string|Condition|null $conditions = null): static
    {
        return $this->join($model, $alias, $conditions, 'CROSS');
    }

    /**
     * Add a JOIN clause.
     * @param string|Query $model
     * @param string|Condition|null $alias
     * @param string|Condition|null $conditions
     * @param string|null $type
     * @return $this
     * @throws Exception
     */
    public function join(string|Query $model, string|Condition|null $alias = null, string|Condition|null $conditions = null, ?string $type = null): static
    {
        $isSubquery = $model instanceof Query;

        if ($model instanceof Query) {
            $this->subQueryBindings = $model->getBindings() + $this->subQueryBindings;
            $model = '(' . $model->toSql() . ')';
            $pos   = false;
        } else {
            $pos = strrpos($model, ' ');
        }
        if ($pos !== false) {
            // Interpret the second argument as conditions when omitted.
            if ($conditions === null && $alias !== null) {
                $conditions = $alias;
                $alias      = null;
            }

            if ($alias === null) {
                $alias = substr($model, $pos + 1);
                $model = substr($model, 0, $pos);
            }

        } elseif ($alias instanceof Condition) {
            $conditions = $alias;
            $alias      = null;

        } elseif (
            \is_string($alias) &&
                preg_match('/[=<>!]| LIKE | IN | IS | BETWEEN /i', $alias)
        ) {
            $conditions = $alias;
            $alias      = null;

        } else {
            if ($conditions === null) {
                $conditions = '';
            }
        }

        // Register the table and its model: join conditions resolve the alias,
        // and qualified fields validate against the joined model's metadata.
        $joinAlias = \is_string($alias) ? $alias : null;
        $table = $this->getFullTableName($model, $joinAlias);
        $this->registerJoinQualifier($isSubquery, $model, $joinAlias);

        if (!isset($this->joins)) {
            $this->joins = [];
        }

        $this->joins[] = [
            'table'      => $table,
            'conditions' => $conditions,
            'type'       => $type,
        ];

        return $this;
    }

    /**
     * Set the ORDER BY clause.
     *
     * Model-backed terms are checked against metadata. Use {@see Sql::raw()}
     * for an explicit SQL expression.
     *
     * @param array|string $orderBy
     * @return $this
     */
    public function orderBy(array|string $orderBy): static
    {
        $this->orderBy = \is_string($orderBy)
            ? explode(',', $orderBy)
            : $orderBy;

        // Validate each model-backed ordering field.
        if ($this->modelFields() !== null) {
            foreach ($this->orderBy as $term) {
                if ($term instanceof Sql) {
                    continue;
                }
                $this->validateField((string) $term, true);
            }
        }
        return $this;
    }

    /**
     * Set named parameters for the prepared statement.
     * @param array|object $bindParams
     * @return $this
     */
    public function bind(array|object $bindParams): static
    {
        $this->manualBindings = \is_object($bindParams)
            ? \get_object_vars($bindParams)
            : $bindParams;

        return $this;
    }

    /**
     * Set whether to return SQL instead of executing the query.
     * @param bool $returnSql
     * @return $this
     */
    public function returnSql(bool $returnSql = true): static
    {
        $this->returnSql = $returnSql;
        return $this;
    }

    /* -------------------------------------------------------------
     *  SELECT-SPECIFIC METHODS
     * ------------------------------------------------------------- */

    /**
     * Set whether SELECT uses DISTINCT.
     * @param bool $distinct
     * @return $this
     */
    public function distinct(bool $distinct): static
    {
        $this->distinct = $distinct;
        return $this;
    }

    /**
     * Set SQL to insert before the SELECT column list.
     * @param string $inject
     * @return $this
     */
    public function injectBeforeColumns(string $inject): static
    {
        $this->preColumnInjection = $inject;
        return $this;
    }

    /**
     * Set the GROUP BY clause.
     *
     * Model-backed fields are checked against metadata. Use {@see Sql::raw()}
     * for an explicit SQL expression.
     *
     * @param array|string $groupBy
     * @return $this
     */
    public function groupBy(array|string $groupBy): static
    {
        $list = \is_string($groupBy)
            ? explode(',', $groupBy)
            : $groupBy;

        if ($this->modelFields() !== null) {
            foreach ($list as $term) {
                if ($term instanceof Sql) {
                    continue;
                }
                $this->validateField((string) $term, true);
            }
        }

        $this->groupBy = $list;
        return $this;
    }

    /**
     * Set whether to add a FOR UPDATE clause.
     * @param bool $forUpdate
     * @return $this
     */
    public function forUpdate(bool $forUpdate): static
    {
        $this->forUpdate = $forUpdate;
        return $this;
    }

    /**
     * Set whether to add a shared-lock clause.
     * @param bool $sharedLock
     * @return $this
     */
    public function sharedLock(bool $sharedLock): static
    {
        $this->sharedLock = $sharedLock;
        return $this;
    }

    /* -------------------------------------------------------------
     *  INSERT-SPECIFIC METHODS
     * ------------------------------------------------------------- */

    /**
     * Set whether to use REPLACE INTO (MySQL or SQLite).
     * @param bool $replace
     * @return $this
     */
    public function replace(bool $replace = true): static
    {
        $this->replaceInto = $replace;
        return $this;
    }

    /**
     * Set whether to ignore insert conflicts.
     * @param bool $ignore
     * @return $this
     */
    public function ignore(bool $ignore = true): static
    {
        $this->ignore = $ignore;
        return $this;
    }

    /**
     * Set assignments for the upsert conflict action.
     *
     * A list uses values from the attempted insert (`EXCLUDED` or `VALUES`);
     * an associative array supplies explicit assignments. If omitted, the
     * assignments are derived from the insert columns, excluding the conflict
     * target. On SQLite, explicitly updating the primary key uses a
     * delete-and-insert conflict path.
     *
     * @param array $updateValues
     * @param bool $escape
     * @return $this
     */
    public function updateValues(array $updateValues, bool $escape = true): static
    {
        // A list selects values from the attempted insert.
        if (isset($updateValues[0])) {
            // Treat list items as column names.
            $this->updateValues       = $updateValues;
            $this->updateValuesIsList = true;
            return $this;
        }

        // An associative array supplies explicit values.
        if ($escape) {
            foreach ($updateValues as $column => $value) {
                if (!($value instanceof Sql)) {
                    $updateValues[$column] = $this->escapeValue($value);
                }
            }
        }

        $this->updateValues       = $updateValues;
        $this->updateValuesIsList = false;
        return $this;
    }

    /**
     * Set the column conflict target for PostgreSQL or SQLite.
     *
     * Accepts an array or a comma-separated string of column names. A
     * partial-index predicate can be set with {@see conflictWhere()}.
     *
     * @param array|string|null $target Column names
     * @return $this
     */
    public function conflict(array|string|null $target): static
    {
        if (!empty($target)) {
            $target = \is_array($target)
                ? $target
                : explode(',', $target);

            foreach ($target as $column) {
                // Sql nodes are explicit, developer-authored expressions.
                if ($column instanceof Sql) {
                    continue;
                }
                $this->validateColumnTerm((string) $column);
            }
        }

        if (empty($target)) {
            $this->conflictColumns = null;
            return $this;
        }

        if ($this->conflictConstraint !== null) {
            throw new \LogicException('Cannot set conflict columns when a conflict constraint is already set');
        }

        $this->conflictColumns = $target;
        return $this;
    }

    /**
     * Set the constraint name for PostgreSQL's ON CONFLICT clause.
     *
     * @param ?string $constraint
     * @return $this
     */
    public function conflictConstraint(?string $constraint): static
    {
        if (empty($constraint)) {
            $this->conflictConstraint = null;
            return $this;
        }

        if ($this->conflictColumns !== null) {
            throw new \LogicException('Cannot set a conflict constraint when conflict columns are already set');
        }

        if ($this->conflictWhere !== null) {
            throw new \LogicException('Cannot set a conflict constraint when a conflict WHERE clause is already set');
        }

        $this->conflictConstraint = $constraint;
        return $this;
    }

    /**
     * Set the partial-index predicate for the ON CONFLICT clause.
     *
     * @param string $predicate
     * @return $this
     */
    public function conflictWhere(string $predicate): static
    {
        if ($this->conflictConstraint !== null) {
            throw new \LogicException('Conflict constraint does not allow setting a conflict WHERE clause');
        }
        $this->conflictWhere = $predicate;
        return $this;
    }

    /**
     * Set the columns returned by a write query.
     *
     * Support depends on the database driver.
     * @param array|string|null $columns
     * @return $this
     * @throws Exception
     */
    public function returning(array|string|null $columns): static
    {
        if (!empty($columns)) {
            $this->returning = is_array($columns)
                ? $columns
                : explode(',', $columns);
        } else {
            $this->returning = null;
        }
        return $this;
    }

    /* -------------------------------------------------------------
     *  END OPERATIONS
     * ------------------------------------------------------------- */

    /**
     * Eager-load a relation declared by an ORM attribute.
     *
     * BelongsTo and HasOne relations use LEFT JOINs; HasMany relations are
     * loaded in a second query by parent IDs.
     */
    public function with(string $relation): static
    {
        $this->eagerLoad[] = $relation;
        return $this;
    }

    /**
     * Relation names added through with().
     * @var list<string>
     */
    protected array $eagerLoad = [];

    /**
     * Compile and return the SQL without executing the query.
     * @return string
     * @throws Exception
     */
    public function toSql(): string
    {
        $this->isReadQuery = true;
        $db    = $this->getDb();
        $query = $this->compileSelect($db);
        return $this->prepareQueryForReturn($query);
    }

    /**
     * Execute the SELECT query, or return its SQL when returnSql is enabled.
     * @param array|string|null $columns Columns to select, or null to ignore parameter. Can be either a comma-separated string or an array of column names.
     * @return ResultSet|JoinedResultSet|string  ResultSet normally, JoinedResultSet on the eager-load path, string when returnSql is true
     * @throws Exception
     */
    public function select(array|string|null $columns = null): ResultSet|\Azera\Orm\JoinedResultSet|string
    {
        $this->isReadQuery = true;
        $db = $this->getDb();

        if ($columns !== null) {
            $this->columns($columns);
        }

        // Eager loading joins to-one relations and splits aliased columns
        // into the root and related entities.
        if ($this->eagerLoad !== [] && $this->resolvedSource['modelClass'] ?? false) {
            return $this->selectWithEagerLoad($db);
        }

        $query = $this->compileSelect($db);
        if ($this->returnSql) {
            return $this->prepareQueryForReturn($query);
        }
        $result = $this->executeQuery($db, $query);
        if (!($result instanceof ResultSet)) {
            throw new Exception('SELECT query did not return a ResultSet');
        }

        return $result;
    }

    /**
     * Execute the eager-load query and return joined rows for hydration.
     */
    protected function selectWithEagerLoad(?Database $db): object
    {
        $modelClass = $this->resolvedSource['modelClass'];
        $plan       = \Azera\Orm\HydrationMap::build($modelClass, $this->eagerLoad);

        // Select aliased columns and add a LEFT JOIN for each to-one relation.
        $selects = [];
        $joins   = [];

        foreach ($plan['entries'] as $entry) {
            // fields: field => [generated alias, raw column name].
            foreach ($entry['fields'] as [$colAlias, $colName]) {
                $selects[] = $db->quoteIdentifier($entry['alias']) . '.'
                    . $db->quoteIdentifier($colName)
                    . ' AS ' . $db->quoteIdentifier($colAlias);
            }

            if ($entry['joinOn'] !== null) {
                $joinedMeta = \Azera\Orm\Metadata::for($entry['class']);
                $joins[] = 'LEFT JOIN ' . $db->quoteIdentifier(
                        $joinedMeta['schema'] ?? null,
                        $joinedMeta['source']
                    ) . ' ' . $db->quoteIdentifier($entry['alias'])
                    . ' ON ' . $db->quoteIdentifier(explode('.', $entry['joinOn']['left'])[0])
                    . '.' . $db->quoteIdentifier(explode('.', $entry['joinOn']['left'])[1])
                    . ' = ' . $db->quoteIdentifier(explode('.', $entry['joinOn']['right'])[0])
                    . '.' . $db->quoteIdentifier(explode('.', $entry['joinOn']['right'])[1]);
            }
        }

        // Reuse the SELECT compiler for query clauses, then restore the
        // original columns and table.
        $savedColumns = $this->columns;
        $savedTable   = $this->table;
        try {
            $this->columns = [\Azera\Db\Sql::raw(implode(', ', $selects))];
            $rootMeta = \Azera\Orm\Metadata::for($this->resolvedSource['modelClass']);
            $this->table = $db->quoteIdentifier($rootMeta['schema'] ?? null, $rootMeta['source'])
                . ' ' . $db->quoteIdentifier($plan['entries'][0]['alias'])
                . implode(' ', $joins);
            $sql = $this->compileSelect($db);
        } finally {
            $this->columns = $savedColumns;
            $this->table   = $savedTable;
        }

        // Fetch raw rows directly; database events still fire.
        $rows = $db->selectAll(
            $sql,
            $this->getBindings(),
            \PDO::FETCH_ASSOC
        );

        return new \Azera\Orm\JoinedResultSet($rows, $plan, $db);
    }

    /**
     * Execute the SELECT and hydrate rows into identity-mapped entities.
     *
     * Requires a model-backed query. Explicit columns are honored; SQL
     * errors are raised for unknown columns.
     *
     * @return list<T>
     * @throws Exception|\LogicException
     */
    public function entities(): array
    {
        $this->isReadQuery = true;
        $modelClass = $this->resolvedSource['modelClass'] ?? null;
        if ($modelClass === null) {
            throw new \LogicException(
                'entities() requires a model-backed query — use Model::query() or a class name in table()'
            );
        }

        $db = $this->getDb();

        // Eager-loaded relations use joined queries; other reads compile
        // normally.
        if ($this->eagerLoad !== []) {
            return iterator_to_array($this->selectWithEagerLoad($db));
        }

        $query = $this->compileSelect($db);
        $rows  = $db->selectAll($query, $this->getBindings(), \PDO::FETCH_ASSOC);

        return $this->hydrateRows($rows, $modelClass, $this->freshRead);
    }

    /**
     * Return the first matching entity, or null.
     *
     * Applies LIMIT 1 and clears the offset on the cloned query.
     *
     * @return T|null
     * @throws Exception|\LogicException
     */
    public function firstEntity(): ?object
    {
        $q = clone $this;
        $q->limit(1);
        $q->offset = 0;

        foreach ($q->entities() as $entity) {
            return $entity;
        }
        return null;
    }

    /**
     * Set whether hydration terminals refresh identity-map entries.
     *
     * When enabled, entities() and firstEntity() refresh existing objects
     * with current row data. Pending writes remain unchanged. For primary-key
     * lookups, use {@see \Azera\Orm\EntityManager::find($class, $id, fresh: true)}
     * or Model::find($id, fresh: true).
     *
     * @return static
     */
    public function fresh(bool $fresh = true): static
    {
        $this->freshRead = $fresh;
        return $this;
    }

    /**
     * Hydrate rows into entities using the model's FastHydrator.
     *
     * @param list<array<string,mixed>> $rows
     * @return list<object>
     */
    protected function hydrateRows(array $rows, string $modelClass, bool $fresh = false): array
    {
        $hydrator = \Azera\Orm\FastHydrator::for($modelClass);
        $heap     = \Azera\AppContext::instance()->heap();
        $out      = [];
        foreach ($rows as $row) {
            [$entity] = $hydrator->hydrate($heap, $row, $fresh);
            if ($entity !== null) {
                $out[] = $entity;
            }
        }
        return $out;
    }

    /**
     * Register the model behind a SQL table qualifier (alias or table name).
     *
     * @param string|null $qualifier Alias or table name used in SQL
     * @param array|null  $resolved  Resolver descriptor, or null when the
     *                               source exposes no model metadata
     */
    protected function registerQualifier(?string $qualifier, ?array $resolved): void
    {
        if (empty($qualifier)) {
            return;
        }

        $this->qualifierModels[$qualifier] = $resolved['modelClass'] ?? null;
    }

    /**
     * Register a joined source so fields qualified by its alias validate
     * against that source's model. A subquery exposes no metadata.
     *
     * @param bool        $isSubquery Whether the joined source is a Query
     * @param string      $model      Logical model name (post alias-stripping)
     * @param string|null $alias      Join alias
     */
    protected function registerJoinQualifier(bool $isSubquery, string $model, ?string $alias): void
    {
        if ($isSubquery) {
            $this->registerQualifier($alias, null);
            return;
        }

        $resolved = $this->resolve($model);
        $this->registerQualifier($alias, $resolved);
        $this->registerQualifier($resolved['source'], $resolved);
        $this->registerQualifier($model, $resolved);
    }

    /**
     * Return the metadata fields a qualified name must resolve against, or
     * null when the qualifier carries no metadata (subquery, literal table,
     * mapping entry) or is not registered yet.
     *
     * @param string $qualifier Table alias or name
     * @param string $field     The field term, re-checked once joined
     * @return array<string, mixed>|null
     */
    protected function qualifierFields(string $qualifier, string $field): ?array
    {
        if (!array_key_exists($qualifier, $this->qualifierModels)) {
            // The join may come after columns()/orderBy(); re-check once
            // every source is known.
            $this->deferredFields[$field] = $field;
            return null;
        }

        $modelClass = $this->qualifierModels[$qualifier];
        if ($modelClass === null || Metadata::isCompiling($modelClass)) {
            return null;
        }

        return Metadata::for($modelClass)['columns'];
    }

    /**
     * Re-validate fields whose table qualifier was unknown when they were
     * set. Called before compiling a statement.
     */
    protected function validateDeferredFields(): void
    {
        foreach ($this->deferredFields as $field) {
            $this->validateField($field);
        }
        $this->deferredFields = [];
    }

    /**
     * Return the resolved model's metadata fields, or null for a raw query.
     * The result is cached for this query.
     *
     * @return array<string, mixed>|null field name => column meta
     */
    protected function modelFields(): ?array
    {
        $modelClass = $this->resolvedSource['modelClass'] ?? null;
        if ($modelClass === null) {
            return null;
        }
        return $this->modelFields ??= \Azera\Orm\Metadata::for($modelClass)['columns'];
    }

    /** @var array<string, mixed>|null Cached model metadata fields. */
    protected ?array $modelFields = null;

    /**
     * Validate a model-backed field against metadata.
     *
     * A bare field is checked against the query's own model. A qualified
     * field is checked against the model behind its table qualifier, so
     * joined columns validate against the joined model. Optional ORDER BY
     * directions are accepted.
     *
     * When `$allowAliases` is set (ORDER BY / GROUP BY), a bare term that
     * matches an alias declared in this query's SELECT list is accepted.
     *
     * Raw-table queries are not checked because they have no model metadata.
     */
    protected function validateField(string $field, bool $allowAliases = false): string
    {
        $fields = $this->modelFields();
        if ($fields === null) {
            return $field;
        }

        $term = trim($field);

        // Remove an optional ORDER BY direction.
        if (preg_match('/^(.+?)\s+(ASC|DESC)$/i', $term, $m)) {
            $term = trim($m[1]);
        }

        // Validate the table qualifier and field of a qualified name.
        if (($pos = strpos($term, '.')) !== false) {
            $qualifier = trim(substr($term, 0, $pos));
            $term      = trim(substr($term, $pos + 1));

            // Accept only bare SQL identifiers on both sides; the right side
            // may also be `*` (a table-qualified star selects every column).
            if (
                !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $qualifier)
                || ($term !== '*' && !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $term))
            ) {
                throw new \InvalidArgumentException(
                    "Invalid field expression '{$field}' on {$this->resolvedSource['modelClass']}. Use Sql::raw() or Sql::expr() for complex expressions."
                );
            }

            $qualifiedFields = $this->qualifierFields($qualifier, $field);
            if ($term === '*') {
                // The qualifier is still checked/deferred, but a star names
                // no field to look up in the joined model's metadata.
                return $field;
            }
            if ($qualifiedFields !== null && !isset($qualifiedFields[$term])) {
                $sourceModel = $this->qualifierModels[$qualifier];
                throw new \InvalidArgumentException(
                    "Unknown field '{$term}' on {$sourceModel} (alias '{$qualifier}')"
                );
            }
            return $field;
        }

        // Accept only bare SQL identifiers.
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $term)) {
            throw new \InvalidArgumentException(
                "Invalid field expression '{$field}' on {$this->resolvedSource['modelClass']}. Use Sql::raw() or Sql::expr() for complex expressions."
            );
        }

        if ($allowAliases && isset($this->columnAliases[$term])) {
            return $field;
        }

        if (!isset($fields[$term])) {
            throw new \InvalidArgumentException(
                "Unknown field '{$term}' on {$this->resolvedSource['modelClass']}"
            );
        }
        return $field;
    }

    /**
     * Execute the SELECT and return its first entity, or null.
     *
     * Returns the SQL string instead when returnSql is enabled. Eager-loaded
     * queries return the first root entity with its relations.
     *
     * @return T|null|string First entity, or SQL string, or null if no results
     * @throws Exception
     */
    public function first(): Model|null|string
    {
        $result = $this->select();
        if ($this->returnSql) {
            return $result;
        }
        if ($result instanceof ResultSet) {
            return $this->firstEntity();
        }
        // Eager-load path returns a JoinedResultSet — first() on it yields
        // the first root entity (with relations attached).
        return $result->first();
    }

    /**
     * Execute an INSERT or UPSERT, or return the SQL when requested.
     * @param array|null $data Data to insert
     * @return bool|string|array|ResultSet Insert ID, true on success, or SQL string, or result of returning clause
     * @throws Exception
     */
    public function insert(?array $data = null): bool|string|array|ResultSet
    {
        return $this->runInsert($data, !empty($this->updateValues));
    }

    /**
     * Execute an UPSERT, or return the SQL when requested.
     * @param array|null $data Data to insert
     * @return bool|string|array|ResultSet Insert ID, true on success, or SQL string, or result of returning clause
     * @throws Exception
     */
    public function upsert(?array $data = null): bool|string|array|ResultSet
    {
        return $this->runInsert($data, true);
    }

    protected function runInsert(?array $data, bool $upsert): bool|string|array|ResultSet
    {
        $this->isReadQuery = false;
        $db = $this->getDb();

        // Add the supplied row values.
        if (!empty($data)) {
            $this->values($data);
        }

        $query = $this->compileInsert($db, $upsert);

        if ($this->returnSql) {
            return $this->prepareQueryForReturn($query);
        }

        $result = $this->executeQuery($db, $query);

        // Return the result set when the query has a RETURNING clause.
        if ($result instanceof ResultSet) {
            return $result;
        }

        // Otherwise return the generated ID when available.
        $lastId = $db->lastInsertId();
        return $lastId ?: true;
    }

    /**
     * Execute an UPDATE, or return the SQL when requested.
     * @param ?array $data Data to update
     * @return int|string|array|ResultSet Number of affected rows or SQL string, or row of returning clause
     * @throws Exception
     */
    public function update(?array $data = null): int|string|array|ResultSet
    {
        $this->isReadQuery = false;
        $db = $this->getDb();

        // Add the supplied update values.
        if (!empty($data)) {
            $this->values($data);
        }

        $query = $this->compileUpdate($db);

        if ($this->returnSql) {
            return $this->prepareQueryForReturn($query);
        }

        $result = $this->executeQuery($db, $query);

        if ($result instanceof ResultSet) {
            return $result;
        }

        return $this->rowCount;
    }

    /**
     * Execute a DELETE.
     * @return int|string|array|ResultSet Number of affected rows, SQL string, or result of returning clause
     * @throws Exception
     */
    public function delete(): int|string|array|ResultSet
    {
        $this->isReadQuery = false;
        $db = $this->getDb();

        $query = $this->compileDelete($db);

        if ($this->returnSql) {
            return $this->prepareQueryForReturn($query);
        }

        $result = $this->executeQuery($db, $query);

        if ($result instanceof ResultSet) {
            return $result;
        }

        return $this->rowCount;
    }

    /**
     * Execute a TRUNCATE, or return the SQL when requested.
     * @return int|string Number of affected rows or SQL string
     * @throws Exception
     */
    public function truncate(): int|string
    {
        $this->isReadQuery = false;
        $db = $this->getDb();

        $query = $this->compileTruncate($db);

        if ($this->returnSql) {
            return $this->prepareQueryForReturn($query);
        }

        $this->executeQuery($db, $query);

        return $this->rowCount;
    }

    /**
     * Check whether any rows match the query.
     * @return bool|string
     * @throws Exception
     */
    public function exists(): bool|string
    {
        $this->isReadQuery = true;
        $db = $this->getDb();

        $query = $this->compileExists($db);

        if ($this->returnSql) {
            return $this->prepareQueryForReturn($query);
        }

        $result = $this->executeQuery($db, $query);

        if (empty($result)) {
            return false;
        }

        $exists = $result->fetchColumn();

        return !empty($exists);
    }

    /**
     * Count rows matching the query.
     * @return int|string Number of matching rows or SQL string
     * @throws Exception
     */
    public function count(): int|string
    {
        $this->isReadQuery = true;
        $db = $this->getDb();

        $query = $this->compileCount($db);

        if ($this->returnSql) {
            return $this->prepareQueryForReturn($query);
        }

        $result = $this->executeQuery($db, $query);

        if (empty($result)) {
            return 0;
        }

        // Retrieve all count values and sum them up
        $total = 0;
        foreach ($result->fetchAllColumn() as $count) {
            $total += (int) $count;
        }

        return $total;
    }

    /* -------------------------------------------------------------
     *  SQL COMPILATION
     * ------------------------------------------------------------- */

    /**
     * Compile a SELECT statement.
     * @return string
     * @throws LogicException
     */
    protected function compileSelect(Database $db): string
    {
        if (empty($this->table)) {
            throw new LogicException('No table set for SELECT query');
        }

        $this->validateDeferredFields();

        $statement = 'SELECT ';
        if (!empty($this->distinct)) {
            $statement .= ' DISTINCT ';
        }
        if (!empty($this->preColumnInjection)) {
            $statement .= ' ';
            $statement .= $this->preColumnInjection;
            $statement .= ' ';
        }
        if (!empty($this->columns)) {
            $statement .= implode(', ', $this->protectColumns($db, $this->columns));
        } else {
            $statement .= '*';
        }
        $statement .= ' FROM ';
        $statement .= $this->table;

        if (isset($this->joins)) {
            foreach ($this->joins as $join) {
                if (!empty($join['type'])) {
                    $statement .= ' ';
                    $statement .= $join['type'];
                }
                $statement .= ' JOIN ';
                $statement .= $join['table'];
                if (!empty($join['conditions'])) {
                    $statement .= ' ON (';
                    $statement .= $this->compileCondition($join['conditions']);
                    $statement .= ')';
                }
            }
        }
        if (!empty($this->condition)) {
            $statement .= ' WHERE ';
            $statement .= $this->resolveDeferredModels($this->condition);
        }
        if (!empty($this->groupBy)) {
            $sep = '';
            $statement .= ' GROUP BY ';
            foreach ($this->groupBy as $column) {
                $statement .= $sep;
                $statement .= $this->protectIdentifier($column);
                $sep = ',';
            }
        }
        if (!empty($this->orderBy)) {
            $sep = '';
            $statement .= ' ORDER BY ';
            foreach ($this->orderBy as $column) {
                $statement .= $sep;
                $statement .= $this->protectIdentifier($column);
                $sep = ',';
            }
        }
        if (!empty($this->limit)) {
            $statement .= ' LIMIT ' . $this->limit;
            if (!empty($this->offset)) {
                $statement .= ' OFFSET ';
                $statement .= $this->offset;
            }
        }
        if (!empty($this->forUpdate)) {
            $statement .= ' FOR UPDATE';
        } elseif (!empty($this->sharedLock)) {
            switch ($db->getDriver()) {
                case 'mysql':
                    $statement .= ' IN SHARED MODE';
                    break;
                case 'pgsql':
                    $statement .= ' FOR SHARE';
                    break;
                default:
                    throw new LogicException("Shared locks not supported for this driver");
            }
        }
        return $statement;
    }

    /**
     * Compile an INSERT statement.
     * @param Database $db
     * @param bool $upsert Whether to compile as an UPSERT with ON CONFLICT/ON DUPLICATE KEY UPDATE clause
     * @return string
     * @throws LogicException
     */
    protected function compileInsert(Database $db, bool $upsert = false): string
    {
        if (empty($this->table)) {
            throw new LogicException('No table set for INSERT query');
        }

        // Derive columns from the supplied values or bindings.
        if (empty($this->values)) {
            if (empty($this->manualBindings)) {
                throw new LogicException('No values or bind parameters set');
            }
            $columns = !empty($this->columns)
                ? $this->columns
                : array_keys($this->manualBindings);
        } else {
            $columns = array_keys($this->values[0]);
            if (empty($columns)) {
                throw new LogicException('No columns found in values');
            }
        }

        $driver = $db->getDriver();

        // Choose the INSERT variant supported by the driver.
        if ($this->replaceInto) {
            switch ($driver) {
                case 'mysql':
                    $statement = 'REPLACE INTO ';
                    break;
                case 'sqlite':
                    $statement = 'INSERT OR REPLACE INTO ';
                    break;
                default:
                    throw new LogicException("Replace is not implemented for this driver");
            }
        } elseif ($this->ignore) {
            switch ($driver) {
                case 'mysql':
                    $statement = 'INSERT IGNORE INTO ';
                    break;
                case 'sqlite':
                    $statement = 'INSERT OR IGNORE INTO ';
                    break;
                case 'pgsql':
                    $statement      = 'INSERT INTO ';
                    $conflictClause = ' ON CONFLICT';
                    // PostgreSQL requires the partial-index predicate to
                    // identify the conflict target.
                    if ($this->conflictColumns || $this->conflictConstraint) {
                        $conflictClause .= ' ' . $this->compileConflictTarget($db);
                    }
                    $conflictClause .= ' DO NOTHING ';
                    break;
                default:
                    throw new LogicException("INSERT IGNORE is not implemented for this driver");
            }
        } else {
            $statement = 'INSERT INTO ';
        }

        // Add the target table and columns.
        $statement .= $this->table;
        $statement .= ' (';
        $statement .= implode(',', $this->protectColumns($db, $columns));
        $statement .= ') VALUES ';

        // Use named parameters when provided; otherwise serialize row values.
        if (!empty($this->manualBindings)) {
            $statement .= '(:';
            $statement .= implode(',:', $columns);
            $statement .= ')';
        } else {
            $rowSep = '';
            foreach ($this->values as $values) {
                $statement .= $rowSep;
                $rowSep = ',';
                $statement .= '(';
                $valSep = '';
                foreach ($values as $value) {
                    $statement .= $valSep;
                    $valSep = ',';
                    if ($value instanceof Sql) {
                        $statement .= $this->serializeScalar($value);
                    } else {
                        $statement .= $value;
                    }
                }
                $statement .= ')';
            }
        }

        // Add the upsert conflict action when requested.
        if ($upsert) {
            switch ($driver) {
                case 'mysql':
                    $statement .= ' ON DUPLICATE KEY UPDATE ';
                    break;
                case 'sqlite':
                    // SQLite accepts an optional conflict target. Include the
                    // predicate when targeting a partial index.
                    $target = $this->compileConflictTarget($db, required: false);
                    $statement .= ' ON CONFLICT' . ($target === '' ? '' : ' ' . $target) . ' DO UPDATE SET ';
                    break;
                case 'pgsql':
                    $statement .= ' ON CONFLICT ' . $this->compileConflictTarget($db) . ' DO UPDATE SET ';
                    break;
                default:
                    throw new LogicException("Upsert not implemented for this driver");
            }
            $valSep = '';
            if (!empty($this->updateValues)) {
                if ($this->updateValuesIsList) {
                    switch ($driver) {
                        case 'mysql':
                            $prefix = 'VALUES(';
                            $suffix = ')';
                            break;
                        case 'pgsql':
                        case 'sqlite':
                            $prefix = 'EXCLUDED.';
                            $suffix = '';
                            break;
                        default:
                            throw new LogicException("List-style update values not supported for this driver");
                    }
                    foreach ($this->updateValues as $column) {
                        $statement .= $valSep;
                        $statement .= $this->protectIdentifier($column);
                        $statement .= '=';
                        $statement .= $prefix;
                        $statement .= $this->protectIdentifier($column);
                        $statement .= $suffix;
                        $valSep = ',';
                    }
                } else {
                    foreach ($this->updateValues as $column => $value) {
                        $statement .= $valSep;
                        $statement .= $this->protectIdentifier($column);
                        $statement .= '=';
                        if ($value instanceof Sql) {
                            $statement .= $this->serializeScalar($value);
                        } else {
                            $statement .= $value;
                        }
                        $valSep = ',';
                    }
                }
            } elseif (!empty($this->manualBindings)) {
                // Derive assignments from named bindings, excluding key
                // columns to avoid reassigning the conflict identity.
                $targetColumns = $this->upsertTargetColumns();

                foreach ($columns as $column) {
                    if (in_array($column, $targetColumns, true)) {
                        continue; // Do not reassign the conflict key.
                    }
                    $statement .= $valSep;
                    $statement .= $this->protectIdentifier($column);
                    $statement .= '=';
                    if ($driver === 'mysql') {
                        $statement .= 'VALUES(';
                        $statement .= $this->protectIdentifier($column);
                        $statement .= ')';
                    } else {
                        $statement .= 'EXCLUDED.';
                        $statement .= $this->protectIdentifier($column);
                    }
                    $valSep = ',';
                }

                if ($valSep === '') {
                    throw new LogicException(
                        'UPSERT has no columns to update: every INSERT column is part of the conflict target. '
                            . 'Provide explicit updateValues() for the columns to write on conflict.'
                    );
                }
            } else {
                // Derive assignments from inserted columns, excluding the
                // conflict target. Use incoming-value references so SQLite
                // can apply the conflict action as an in-place update.
                // Resolve the target from conflict(), model ID fields, or
                // the first inserted column for raw queries.
                $targetColumns = $this->upsertTargetColumns();

                if (count($this->values) > 1) {
                    throw new LogicException('Upsert with multiple value sets is not supported without explicit update values');
                }

                foreach ($columns as $column) {
                    if (in_array($column, $targetColumns, true)) {
                        continue; // Do not reassign the conflict key.
                    }
                    $statement .= $valSep;
                    $statement .= $this->protectIdentifier($column);
                    $statement .= '=';
                    if ($driver === 'mysql') {
                        $statement .= 'VALUES(';
                        $statement .= $this->protectIdentifier($column);
                        $statement .= ')';
                    } else {
                        $statement .= 'EXCLUDED.';
                        $statement .= $this->protectIdentifier($column);
                    }
                    $valSep = ',';
                }

                if ($valSep === '') {
                    throw new LogicException(
                        'UPSERT has no columns to update: every INSERT column is part of the conflict target. '
                            . 'Provide explicit updateValues() for the columns to write on conflict.'
                    );
                }
            }
        } elseif (!empty($conflictClause)) {
            $statement .= $conflictClause;
        }

        // Add the RETURNING clause.
        if (!empty($this->returning)) {
            $statement .= ' RETURNING ';
            $statement .= implode(', ', $this->protectColumns($db, $this->returning));
        }

        return $statement;
    }

    /**
     * Resolve the columns used by the derived upsert assignments.
     *
     * A named constraint does not expose its columns, so no target columns
     * are excluded in that case.
     *
     * @return list<string> Column names forming the conflict target
     */
    private function upsertTargetColumns(): array
    {
        if ($this->conflictConstraint !== null) {
            return [];
        }

        if ($this->conflictColumns !== null) {
            return $this->conflictColumns;
        }

        $idFields = $this->resolvedSource['idFields'] ?? null;
        if (!empty($idFields)) {
            return $idFields;
        }

        $columns = array_keys($this->values[0] ?? []);
        return $columns === [] ? [] : [$columns[0]];
    }

    /**
     * Compile the target portion of an ON CONFLICT clause.
     *
     * The predicate is processed by the condition-string identifier
     * protection helper before it is added to the target.
     *
     * @param bool $required Whether a target is mandatory for the driver
     * @throws LogicException When a required target is missing
     */
    private function compileConflictTarget(Database $db, bool $required = true): string
    {
        if ($this->conflictConstraint !== null) {
            return 'ON CONSTRAINT ' . $this->protectIdentifier($this->conflictConstraint);
        }
        if ($this->conflictColumns !== null) {
            $columns = implode(',',
                $this->protectColumns($db, $this->conflictColumns)
            );

            if ($this->conflictWhere === null) {
                return "({$columns})";
            }
            return "({$columns}) WHERE " . $this->protectConditionString($this->conflictWhere);
        }

        $columns = $this->upsertTargetColumns();

        if ($columns === []) {
            if (!$required) {
                return '';
            }

            throw new LogicException(
                'PostgreSQL requires a conflict target for UPSERT, and none could be resolved from conflict() '
                    . 'or the source\'s ID fields.'
            );
        }

        // Derived targets contain columns only; no predicate is available.
        return '(' . implode(',', $this->protectColumns($db, $columns)) . ')';
    }

    /**
     * Compile an UPDATE statement.
     * @return string
     * @throws LogicException
     */
    protected function compileUpdate(Database $db): string
    {
        if (empty($this->table)) {
            throw new LogicException('No table set for UPDATE query');
        }

        $statement = 'UPDATE ';
        $statement .= $this->table;

        if (!empty($this->joins)) {
            foreach ($this->joins as $join) {
                if (!empty($join['type'])) {
                    $statement .= ' ';
                    $statement .= $join['type'];
                }
                $statement .= ' JOIN ';
                $statement .= $join['table'];
                $statement .= ' ON (';
                $statement .= $this->compileCondition($join['conditions']);
                $statement .= ')';
            }
        }

        $statement .= ' SET ';
        if (!empty($this->values[0])) {
            $sep = '';
            foreach ($this->values[0] as $column => $value) {
                $statement .= $sep;
                $statement .= $this->protectIdentifier($column, self::PI_COLUMN);
                $statement .= '=';
                if ($value instanceof Sql) {
                    $statement .= $this->serializeScalar($value);
                } else {
                    $statement .= $value;
                }
                $sep = ',';
            }
        } elseif (!empty($this->columns)) {
            $sep = '';
            foreach ($this->columns as $column) {
                $pos = strpos($column, '=');
                if ($pos > 0) {
                    $value  = ltrim(substr($column, $pos + 1));
                    $column = rtrim(substr($column, 0, $pos));
                } else {
                    $value = ":$column";
                }
                $statement .= $sep;
                $statement .= $this->protectIdentifier($column, self::PI_COLUMN);
                $statement .= '=';
                $statement .= $value;
                $sep = ',';
            }
        } elseif (!empty($this->manualBindings)) {
            foreach ($this->manualBindings as $column => $_) {
                $statement .= $sep;
                $statement .= $this->protectIdentifier($column, self::PI_COLUMN);
                $statement .= '=:';
                $statement .= $column;
                $sep = ',';
            }
        } else {
            throw new LogicException('No columns set for UPDATE');
        }

        if (!empty($this->condition)) {
            $statement .= ' WHERE ';
            $statement .= $this->resolveDeferredModels($this->condition);
        }
        if (!empty($this->orderBy)) {
            $sep = '';
            $statement .= ' ORDER BY ';
            foreach ($this->orderBy as $column) {
                $statement .= $sep;
                $statement .= $this->protectIdentifier($column);
                $sep = ',';
            }
        }
        if (!empty($this->limit)) {
            $statement .= ' LIMIT ' . $this->limit;
        }

        // Add the RETURNING clause.
        if (!empty($this->returning)) {
            $statement .= ' RETURNING ';
            $statement .= implode(', ', $this->protectColumns($db, $this->returning));
        }

        return $statement;
    }

    /**
     * Compile a TRUNCATE statement.
     * @return string
     * @throws LogicException
     */
    protected function compileTruncate(Database $db): string
    {
        if (empty($this->table)) {
            throw new LogicException('No table set for TRUNCATE query');
        }

        switch ($db->getDriver()) {
            case 'mysql':
                return 'TRUNCATE ' . $this->table;
            case 'pgsql':
                return 'TRUNCATE ' . $this->table . ' RESTART IDENTITY';
            default:
                throw new LogicException('TRUNCATE not supported for this database driver');
        }
    }

    /**
     * Compile a DELETE statement.
     * @return string
     * @throws LogicException
     */
    protected function compileDelete(Database $db): string
    {
        if (empty($this->table)) {
            throw new LogicException('No table set for DELETE query');
        }

        $statement = 'DELETE FROM ' . $this->table;

        if (!empty($this->joins)) {
            foreach ($this->joins as $join) {
                if (!empty($join['type'])) {
                    $statement .= ' ';
                    $statement .= $join['type'];
                }
                $statement .= ' JOIN ';
                $statement .= $join['table'];
                $statement .= ' ON (';
                $statement .= $this->compileCondition($join['conditions']);
                $statement .= ')';
            }
        }

        if (!empty($this->condition)) {
            $statement .= ' WHERE ';
            $statement .= $this->resolveDeferredModels($this->condition);
        }
        if (!empty($this->orderBy)) {
            $sep = '';
            $statement .= ' ORDER BY ';
            foreach ($this->orderBy as $column) {
                $statement .= $sep;
                $statement .= $this->protectIdentifier($column);
                $sep = ',';
            }
        }

        if (!empty($this->limit)) {
            $statement .= ' LIMIT ' . $this->limit;
        }

        // Add the RETURNING clause.
        if (!empty($this->returning)) {
            $statement .= ' RETURNING ';
            $statement .= implode(', ', $this->protectColumns($db, $this->returning));
        }

        return $statement;
    }

    /**
     * Compile an EXISTS query.
     * @param Database $db
     * @return string
     * @throws LogicException
     */
    protected function compileExists(Database $db): string
    {
        // Select a constant and stop at the first match. Build only the
        // clauses needed to preserve the query's matching semantics; ORDER BY
        // and locking clauses are not needed for this existence check.
        if (empty($this->table)) {
            throw new LogicException('No table set for exists() query');
        }

        $this->validateDeferredFields();

        $statement = 'SELECT 1 FROM ' . $this->table;

        if (isset($this->joins)) {
            foreach ($this->joins as $join) {
                if (!empty($join['type'])) {
                    $statement .= ' ' . $join['type'];
                }
                $statement .= ' JOIN ' . $join['table'];
                if (!empty($join['conditions'])) {
                    $statement .= ' ON (' . $this->compileCondition($join['conditions']) . ')';
                }
            }
        }

        if (!empty($this->condition)) {
            $statement .= ' WHERE ' . $this->resolveDeferredModels($this->condition);
        }

        // Preserve grouping because exists() on a grouped query checks whether
        // any group is produced.
        if (!empty($this->groupBy)) {
            $sep = '';
            $statement .= ' GROUP BY ';
            foreach ($this->groupBy as $column) {
                $statement .= $sep . $this->protectIdentifier($column);
                $sep = ',';
            }
        }

        return $statement . ' LIMIT 1';
    }

    /**
     * Compile a COUNT statement.
     * @param Database $db
     * @return string
     * @throws LogicException
     */
    protected function compileCount(Database $db): string
    {
        if (empty($this->table)) {
            throw new LogicException('No table set for COUNT query');
        }

        $this->validateDeferredFields();

        $statement = 'SELECT COUNT(*) as __a_count__ FROM ';
        $statement .= $this->table;

        if (isset($this->joins)) {
            foreach ($this->joins as $join) {
                if (!empty($join['type'])) {
                    $statement .= ' ';
                    $statement .= $join['type'];
                }
                $statement .= ' JOIN ';
                $statement .= $join['table'];
                $statement .= ' ON (';
                $statement .= $this->compileCondition($join['conditions']);
                $statement .= ')';
            }
        }
        if (!empty($this->condition)) {
            $statement .= ' WHERE ';
            $statement .= $this->resolveDeferredModels($this->condition);
        }

        return $statement;
    }

    /* -------------------------------------------------------------
     *  INFRASTRUCTURE METHODS
     * ------------------------------------------------------------- */

    protected function prepareQueryForReturn(string $query)
    {
        // Get this query's bound parameters.
        $bindParams = $this->getBindings();

        // Substitute parameters for a debug-friendly SQL string.
        foreach ($bindParams as $key => $value) {
            $placeholder = ':' . $key;
            if (is_string($value)) {
                $replacement = $this->escapeValue($value);
            } elseif (is_scalar($value) || $value === null) {
                $replacement = $this->serializeScalar($value);
            } else {
                // Show the value type when it cannot be serialized as a scalar.
                $replacement = '[[' . gettype($value) . ']]';
            }
            $query = str_replace($placeholder, $replacement, $query);
        }

        return $query;
    }

    /**
     * Resolve the table immediately when possible.
     * @param string $model
     * @return string
     * @throws Exception
     */
    protected function resolveTableNameOrDefer(string $model): string
    {
        try {
            return $this->getFullTableName($model, null);
        } catch (\Throwable $e) {}
        // Treat unresolved names as literal table identifiers.
        return $this->quoteIdentifier($model);
    }

    /**
     * Resolve and quote a table name, including its schema and alias.
     * @param string $modelName
     * @param string|null $alias
     * @return string
     * @throws Exception
     */
    protected function getFullTableName(string $modelName, ?string $alias): string
    {
        $resolved = $this->resolve($modelName);
        $table    = $this->quoteIdentifier($resolved['source']);
        $schema   = $resolved['schema'];

        if (!empty($alias)) {
            $escapedAlias = $this->quoteIdentifier($alias);
            $this->tableCache[$alias] = $escapedAlias;
        } else {
            $this->tableCache[$modelName] = $table;
        }

        if (!empty($schema)) {
            $table = $this->quoteIdentifier($schema) . '.' . $table;
        }

        if (isset($escapedAlias)) {
            $table .= ' AS ' . $escapedAlias;
        }
        return $table;
    }

    /**
     * Compile a condition or condition string.
     * @param string|Condition $condition
     * @return string
     * @throws Exception
     */
    protected function compileCondition(string|Condition $condition): string
    {
        if ($condition instanceof Condition) {
            // Resolve model references using this query's resolver.
            $condition->injectModelResolver(function ($model) {
                return $this->getTableName($model);
            });
            // Include parameters generated by the condition.
            $this->subQueryBindings = $condition->getBindings() + $this->subQueryBindings;
            return $condition->toSql();
        }

        // Protect identifiers in the condition string.
        return $this->protectConditionString($condition);
    }

    /**
     * Quote or compile the query's selected columns.
     * @return array
     * @throws Exception
     */
    protected function protectColumns(Database $db, ?array $columns = null): array
    {
        $columnsToProtect = $columns;

        $protected = [];

        foreach ($columnsToProtect as $index => $column) {

            if (is_string($column)) {
                $protected[$index] = $this->protectIdentifier(
                    $column,
                    self::PI_COLUMN
                );
                continue;
            }

            if ($column instanceof Condition) {

                // Resolve model references using this query's resolver.
                $column->injectModelResolver(
                    fn($model) => $this->getTableName($model)
                );

                $protected[$index] = '(' . $column->toSql() . ')';
                continue;
            }

            if ($column instanceof Sql) {
                $protected[$index] = $column->toSql(
                    $db->getDriver(),
                    fn($v) => $this->serializeScalar($v),
                    fn($identifier) => $this->protectIdentifier($identifier, self::PI_COLUMN)
                );
                continue;
            }

            throw new LogicException(
                "Unsupported column type: " . get_debug_type($column)
            );
        }

        return $protected;
    }

    /**
     * Return bound and subquery parameters.
     */
    public function getBindings(): array
    {
        return $this->manualBindings + $this->subQueryBindings;
    }

    /**
     * Create a paginator for this query.
     * @param int $page Page number (1-based)
     * @param int $pageSize Number of items per page
     * @param bool $reverse Whether to reverse the order of results (for efficient deep pagination)
     * @return Paginator<T>
     */
    public function paginate(
        int $page = 1,
        int $pageSize = 30,
        bool $reverse = false
    ): Paginator {
        return new Paginator($this, $page, $pageSize, $reverse);
    }

    /**
     * Execute the statement with this query's bound parameters.
     * @return ResultSet|bool
     * @throws Exception
     */
    protected function executeQuery(Database $db, string $query): bool|ResultSet
    {
        $bindParams = $this->getBindings();

        $result = $db->query($query, $bindParams);

        $this->rowCount = $db->rowCount();

        // Reads and writes with RETURNING produce a statement; other writes
        // return a boolean.
        if (!$result instanceof PDOStatement) {
            return $result;
        }

        return new ResultSet(
            $db,
            $result,
            $query,
            $bindParams,
            $this->isReadQuery
        );
    }

    /**
     * Return the row count reported for the last statement.
     * @return int
     */
    public function getRowCount(): int
    {
        return $this->rowCount;
    }
}
