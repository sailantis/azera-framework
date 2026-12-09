<?php

namespace Azera\Db;

use Azera\AppContext;
use Azera\Orm\Model;
use Azera\Db\Event\DatabaseOperationFailed;
use Azera\Db\Event\QueryExecuted;
use Azera\Db\Event\ReconnectAborted;
use Azera\Db\Event\ReconnectAttempt;
use Azera\Db\Event\Reconnected;
use Azera\Db\Event\ReconnectFailed;
use Azera\Db\Event\StatementPrepared;
use Azera\Db\Event\TransactionCommitted;
use Azera\Db\Event\TransactionRolledBack;
use Azera\Db\Event\TransactionStarted;
use Azera\Db\Exceptions\TransactionLostException;
use PDO;
use PDOException;
use PDOStatement;
use Psr\EventDispatcher\EventDispatcherInterface;
use RuntimeException;

/**
 * Manage a PDO connection and execute database operations.
 */
class Database
{
    protected string $connectString;

    protected string $user;

    protected string $driverName;

    protected string $pass;

    protected array $options;

    protected ?PDO $pdo = null;

    protected ?PDOStatement $statement = null;

    protected int $transactionLevel = 0;

    protected string $quoteChar = '"';

    protected bool|array $autoReconnect = false;

    /** @var EventDispatcherInterface|null Cached event dispatcher (resolved lazily). */
    protected ?EventDispatcherInterface $eventDispatcher = null;

    /** @var int|null Cached default fetch mode (resolved once per connection). */
    protected ?int $defaultFetchMode = null;

    /**
     * Idle statements keyed by SQL. A borrowed statement is removed from the
     * pool so active result sets never share a cursor. Result-producing
     * statements return only when their ResultSet is destroyed, not when its
     * cursor is closed; statements without result columns return immediately.
     *
     * @var array<string, PDOStatement>
     */
    protected array $idleStatements = [];

    /**
     * Maximum number of pooled statements per connection. The pool is cleared
     * when this limit is reached.
     */
    protected int $statementCacheLimit = 64;

    /**
     * Whether to reuse prepared statements. Disabled by default; see
     * {@see Database::useStatementCache()} before enabling.
     */
    protected bool $statementCacheEnabled = false;

    /**
     * Create a database connection with the given DSN, credentials, and options.
     * @param string $dsn
     * @param string $user
     * @param string $pass
     * @param array $options
     * @throws Exception
     */
    public function __construct(
        string $dsn,
        string $user = "",
        string $pass = "",
        array $options = []
    ) {
        $this->connectString = $dsn;
        $this->user          = $user;
        $this->pass          = $pass;

        $this->options = $options + [
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_OBJ,
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            ];

        // Read the driver name from the DSN.
        $driver = strstr($dsn, ':', true);
        if ($driver === false) {
            throw new Exception("Invalid DSN string: $dsn");
        }
        $this->driverName = strtolower($driver);

        if ($this->driverName === 'mysql') {
            // Use backticks for MySQL to avoid an extra query for ANSI mode.
            $this->quoteChar = '`';
        }

        $this->connect();
    }

    /**
     * Establish a PDO connection using the current configuration.
     * @throws Exception
     */
    public function connect()
    {
        $this->pdo = new PDO(
            $this->connectString,
            $this->user,
            $this->pass,
            $this->options
        );
        $this->transactionLevel = 0;
        // Prepared statements belong to their connection; discard them when
        // replacing the connection.
        $this->flushStatementCache();
    }

    /**
     * Return the event dispatcher, resolving and caching it on first use.
     * A no-op dispatcher is used when none is registered.
     */
    public function events(): EventDispatcherInterface
    {
        return $this->eventDispatcher ??= AppContext::instance()->events();
    }

    /**
     * Configure automatic reconnection.
     *
     * @param bool $enabled Whether reconnection is enabled
     * @param int $maxAttempts Maximum attempts; 0 means unlimited
     * @param float $retryDelay Initial delay in seconds
     * @param float $backoffMultiplier Exponential backoff multiplier
     * @param float $maxRetryDelay Maximum delay in seconds
     * @param bool $jitter Whether retry delays include random jitter
     * @param callable|null $onReconnect Callback receiving the attempt number and this instance
     * @return $this
     */
    public function setAutoReconnect(
        bool $enabled = true,
        int $maxAttempts = 0,
        float $retryDelay = 1.0,
        float $backoffMultiplier = 2.0,
        float $maxRetryDelay = 30.0,
        bool $jitter = true,
        ?callable $onReconnect = null
    ): static {
        $this->autoReconnect = [
            'enabled'           => $enabled,
            'maxAttempts'       => $maxAttempts > 0 ? $maxAttempts : null,
            'retryDelay'        => $retryDelay,
            'backoffMultiplier' => $backoffMultiplier,
            'maxRetryDelay'     => $maxRetryDelay,
            'jitter'            => $jitter,
            'onReconnect'       => $onReconnect,
        ];
        return $this;
    }

    /**
     * Return the auto-reconnect configuration.
     * @return bool|array
     */
    public function getAutoReconnect(): bool|array
    {
        return $this->autoReconnect;
    }

    /**
     * Execute SQL with optional parameters.
     *
     * Returns the PDO statement when the query has result columns, or true
     * when it does not.
     * @param string $statement SQL statement to execute
     * @param array|null $params Optional parameters for prepared statements
     * @return bool|PDOStatement
     * @throws Exception
     */
    public function query(string $statement, ?array $params = null): bool|PDOStatement
    {
        $start = microtime(true);
        while (true) {
            try {
                if (!empty($params)) {
                    $stmt = $this->takeIdleStatement($statement);
                    if ($stmt === null) {
                        $stmt = $this->pdo->prepare($statement);
                    }
                    $stmt->execute($params);
                } else {
                    $stmt = $this->takeIdleStatement($statement);
                    if ($stmt === null) {
                        $stmt = $this->pdo->query($statement);
                    } elseif ($stmt->execute() === false) {
                        throw new PDOException('statement could not be re-executed from the pool');
                    }
                }
                if ($stmt === false) {
                    $info = $this->pdo->errorInfo();
                    $ex   = new PDOException($info[2] ?? 'Unknown error');
                    $ex->errorInfo = $info;
                    throw $ex;
                }
                $this->statement = $stmt;
                if ($stmt->columnCount() > 0) {
                    return $stmt;
                }
                $this->releaseStatement($statement, $stmt);
                return true;
            } catch (PDOException $exception) {
                $this->processPdoException($exception, 'query', $statement, $params);
            } finally {
                $this->events()->dispatch(new QueryExecuted(
                    $this,
                    $statement,
                    $params,
                    (microtime(true) - $start) * 1000.0
                ));
            }
        }
    }

    /**
     * Enable or disable reuse of prepared statements between calls.
     *
     * This feature is experimental and disabled by default. Statement-level
     * gains have been measured, but endpoint-level results are within benchmark
     * noise. The statement pool is covered by tests, including the read paths
     * used by `selectRow()` and `selectAll()`.
     *
     * Statement-level measurements (2026-12-08):
     *
     * ```
     * driver               prepare-each    prepared-once   win
     * sqlite               36.80 µs        30.30 µs        +6.50 µs  (+18%)
     * mysql, emulate on    53.20           52.00           +1.20 µs  (+2%)
     * mysql, emulate off   98.00           45.50           +52.50 µs (+54%)
     * pgsql                128.00          39.30           +88.70 µs (+69%)
     * ```
     *
     * Endpoint measurements:
     *
     * ```
     * GET /items       -19.2 µs   (noise; flips sign between runs)
     * GET /items/1      +3.8 µs   (noise)
     * GET /api/items    -0.6 µs   (noise)
     * GET /items-qb/1  +13.1 µs   (noise)
     * ```
     *
     * Results vary by driver; the endpoint measurements are within noise.
     * Measure against the target workload before enabling the cache.
     *
     * @param bool $enabled Whether to reuse statements.
     * @param int  $limit   Maximum idle statements held per connection.
     * @return $this
     */
    public function useStatementCache(bool $enabled = true, int $limit = 64): static
    {
        $this->statementCacheEnabled = $enabled;
        $this->statementCacheLimit   = max(1, $limit);
        if (!$enabled) {
            $this->flushStatementCache();
        }

        return $this;
    }

    /**
     * Whether statement reuse is enabled.
     */
    public function usesStatementCache(): bool
    {
        return $this->statementCacheEnabled;
    }

    /**
     * Remove and return an idle statement for this SQL, if available.
     *
     * Callers must bind parameters on each execution because PDO statements
     * retain values from their previous execution.
     */
    protected function takeIdleStatement(string $statement): ?PDOStatement
    {
        if (!$this->statementCacheEnabled) {
            return null;
        }

        $stmt = $this->idleStatements[$statement] ?? null;
        if ($stmt === null) {
            return null;
        }

        unset($this->idleStatements[$statement]);

        return $stmt;
    }

    /**
     * Return an exhausted statement to the pool.
     *
     * The cursor is closed before reuse; in SQLite WAL mode, an open cursor
     * can retain a read snapshot and block writers. Releasing is best-effort:
     * occupied slots are left unchanged, and statements that cannot be reset
     * are discarded.
     */
    public function releaseStatement(string $statement, PDOStatement $stmt): void
    {
        try {
            $stmt->closeCursor();
        } catch (\Throwable) {
            // Discard statements that cannot be reset.
            return;
        }

        if (!$this->statementCacheEnabled) {
            return;
        }

        if (count($this->idleStatements) >= $this->statementCacheLimit) {
            $this->flushStatementCache();
        }

        if (isset($this->idleStatements[$statement])) {
            return;
        }

        $this->idleStatements[$statement] = $stmt;
    }

    /**
     * Clear the statement pool.
     *
     * Called when the connection is replaced because prepared statements
     * belong to their original connection.
     */
    public function flushStatementCache(): void
    {
        $this->idleStatements = [];
    }

    /**
     * Prepare SQL and return a wrapper for the PDO statement.
     *
     * @param string $statement SQL statement to prepare
     * @return Statement
     * @throws \Exception
     */
    public function prepare(string $statement): Statement
    {
        while (true) {
            try {
                $stmt = $this->pdo->prepare($statement);
                if ($stmt === false) {
                    $info = $this->pdo->errorInfo();
                    $ex   = new PDOException($info[2] ?? 'Unknown error');
                    $ex->errorInfo = $info;
                    throw $ex;
                }
                return new Statement($this, $stmt, $statement);
            } catch (PDOException $exception) {
                $this->processPdoException($exception, 'prepare', $statement);
            } finally {
                $this->events()->dispatch(new StatementPrepared($this, $statement));
            }
        }
    }

    /**
     * @param PDOException $exception
     * @param string $operation Failed database operation
     * @param string|null $sql Failed SQL statement, if known
     * @param array|null $params Bound parameters, if known
     * @throws Exception
     */
    public function processPdoException(PDOException $exception, string $operation, ?string $sql = null, ?array $params = null)
    {
        $this->events()->dispatch(new DatabaseOperationFailed($this, $exception, $operation, $sql, $params));
        $inTransaction = !empty($this->transactionLevel);
        // Connection-level errors may not include driver error information.
        $driverCode = $exception->errorInfo[1] ?? $exception->getCode();
        switch ($driverCode) {
            case 1213:

            case '40P01':

            case 40001:
                // Deadlock or timeout caused an automatic rollback.
                if ($inTransaction) {
                    throw new TransactionLostException(
                        "Deadlock found when trying to get lock; try restarting transaction",
                        40001,
                        $exception
                    );
                }
                // Retry the failed statement.
                return;
            case 2006:

            case 2013:

            case 8001:
            case 8004:
            case 8006:
                // PostgreSQL connection exceptions.
                $this->handleReconnect($exception);
                // Retry the failed statement after reconnecting.
                return;
        }
        throw $exception;
    }

    protected function handleReconnect(?\Exception $exception = null)
    {
        // Normalize the reconnect configuration.
        $config = is_array($this->autoReconnect)
            ? $this->autoReconnect
            : ['enabled' => $this->autoReconnect];

        // Return if reconnection is disabled.
        if (!($config['enabled'] ?? false)) {
            return;
        }

        // Apply defaults for unspecified retry options.
        $maxAttempts       = $config['maxAttempts'] ?? null; // null = unlimited
        $retryDelay        = $config['retryDelay'] ?? 1.0;
        $backoffMultiplier = $config['backoffMultiplier'] ?? 2.0;
        $maxRetryDelay     = $config['maxRetryDelay'] ?? 30.0;
        $useJitter         = $config['jitter'] ?? true;
        $reconnectCallback = $config['onReconnect'] ?? null;

        $attempt      = 1;
        $currentDelay = $retryDelay;

        while ($maxAttempts === null || $attempt <= $maxAttempts) {
            $this->events()->dispatch(
                new ReconnectAttempt($this, $attempt, $currentDelay, $exception)
            );

            // Delay between attempts, with optional jitter.
            if ($attempt > 1) {
                // Start the first attempt immediately.
                $sleepTime = $currentDelay;
                if ($useJitter) {
                    // Vary the delay by up to 25% to spread concurrent retries.
                    $jitterRange = $sleepTime * 0.25;
                    $sleepTime += (mt_rand() / mt_getrandmax() * $jitterRange * 2) - $jitterRange;
                }

                if ($sleepTime >= 1) {
                    sleep((int) $sleepTime);
                    $remaining = $sleepTime - (int) $sleepTime;
                    if ($remaining > 0) {
                        usleep((int) ($remaining * 1000000));
                    }
                } else {
                    usleep((int) ($sleepTime * 1000000));
                }
            }

            try {
                $this->connect();

                // Invoke the callback after a successful connection.
                if ($reconnectCallback !== null) {
                    try {
                        ($reconnectCallback)($attempt, $this);
                    } catch (\Exception $callbackEx) {
                        $this->events()->dispatch(
                            new ReconnectFailed($this, $callbackEx, $attempt)
                        );
                    }
                }

                $this->events()->dispatch(
                    new Reconnected($this, $attempt)
                );

                // Retry the failed statement.
                return;

            } catch (\Exception $reconnectEx) {
                $this->events()->dispatch(
                    new ReconnectFailed($this, $reconnectEx, $attempt)
                );

                // Increase the delay for the next attempt.
                $currentDelay = min($currentDelay * $backoffMultiplier, $maxRetryDelay);
                $attempt++;
            }
        }

        // No attempts remain.
        $this->events()->dispatch(
            new ReconnectAborted($this, $attempt)
        );
    }

    /**
     * Fetch one row using the specified PDO fetch mode.
     *
     * Throws when $query produces no result columns: a write statement has no
     * row to fetch, and returning `true` for it made the failure show up later
     * as a bogus row or a TypeError in the caller. Use {@see Database::query()}
     * for writes.
     *
     * @param string $query
     * @param array|null $params
     * @param int $fetchMode
     * @return mixed
     * @throws Exception When the statement produces no result columns.
     */
    public function selectRow(string $query, ?array $params = null, int $fetchMode = PDO::FETCH_DEFAULT): mixed
    {
        $sth = $this->query($query, $params);

        if (!$sth instanceof PDOStatement) {
            throw $this->noResultColumns($query);
        }

        $result = $sth->fetch($fetchMode);

        $this->releaseStatement($query, $sth);

        return $result;
    }

    /**
     * Fetch all rows using the specified PDO fetch mode.
     *
     * Throws when $query produces no result columns: a write statement has no
     * rows to fetch, and returning `true` for it made `count()` on the result a
     * TypeError. Use {@see Database::query()} for writes.
     *
     * @param string $query
     * @param array|null $params
     * @param int $fetchMode
     * @return array
     * @throws Exception When the statement produces no result columns.
     */
    public function selectAll(string $query, ?array $params = null, int $fetchMode = PDO::FETCH_DEFAULT): array
    {
        $sth = $this->query($query, $params);

        if (!$sth instanceof PDOStatement) {
            throw $this->noResultColumns($query);
        }

        $result = $sth->fetchAll($fetchMode);

        $this->releaseStatement($query, $sth);

        return $result;
    }

    /**
     * Build the error raised when a read helper is handed a statement that
     * produces no result columns.
     */
    protected function noResultColumns(string $query): Exception
    {
        return new Exception(
            "Statement produces no result columns, there is nothing to fetch: $query. Use query() to execute a write statement."
        );
    }

    /**
     * Return the affected-row count for the last statement.
     * @return int Number of affected rows, or 0 if no statement has been executed.
     */
    public function rowCount(): int
    {
        return $this->statement?->rowCount() ?? 0;
    }

    /**
     * Return the driver's default fetch mode, cached after the first lookup.
     */
    public function getDefaultFetchMode(): int
    {
        // Use the framework default when no PDO connection is available.
        return $this->defaultFetchMode ??= $this->pdo !== null
            ? $this->pdo->getAttribute(PDO::ATTR_DEFAULT_FETCH_MODE)
            : PDO::FETCH_OBJ;
    }

    /**
     * Whether a transaction or nested savepoint is active.
     */
    public function inTransaction(): bool
    {
        return !empty($this->transactionLevel);
    }
    public function lastInsertId(?string $table = null, ?string $field = null): string|bool
    {
        if (!empty($table) && !empty($field) && $this->driverName === 'pgsql') {
            if ($table instanceof Model) {
                $schema = $table->schema();
                $table  = $table->source();
                if (!empty($schema)) {
                    $table = "$schema.$table";
                }
            }
            $stmt = $this->pdo->prepare(
                "SELECT currval(pg_catalog.pg_get_serial_sequence(:table, :field))"
            );
            if ($stmt === false) {
                $info = $this->pdo->errorInfo();
                $ex   = new PDOException($info[2] ?? 'Unknown error');
                $ex->errorInfo = $info;
                throw $ex;
            }
            $stmt->execute(
                [
                    ':table' => $table,
                    ':field' => $field
                ]
            );
            return $stmt->fetchColumn();
        }
        return $this->pdo->lastInsertId();
    }

    /**
     * Begin a transaction or, when nested, create a savepoint.
     *
     * @param bool $nesting Whether to create a savepoint for a nested transaction
     * @return bool|int Driver result, or false when nesting is disabled
     * @throws RuntimeException If the transaction cannot be started
     */
    public function begin(bool $nesting = true): bool|int
    {
        // Do not change the level when nesting is disabled.
        if ($this->transactionLevel > 0 && !$nesting) {
            return false;
        }

        $this->transactionLevel++;
        $level = $this->transactionLevel;

        try {
            if ($level === 1) {
                $result = $this->pdo->beginTransaction();
            } else {
                switch ($this->driverName) {
                    case 'mysql':
                    case 'pgsql':
                    case 'sqlite':
                        $result = $this->pdo->exec("SAVEPOINT trans$level");
                        break;
                    default:
                        $result = $this->pdo->beginTransaction();
                }
            }
            if ($result === false) {
                $info = $this->pdo->errorInfo();
                $ex   = new PDOException($info[2] ?? 'Unknown error');
                $ex->errorInfo = $info;
                throw $ex;
            }
            return $result;
        } catch (PDOException $exception) {
            // Restore the level because the driver did not start a transaction.
            $this->transactionLevel = $level - 1;
            $this->processPdoException($exception, 'beginTransaction');
            throw $exception;
        } finally {
            $this->events()->dispatch(
                new TransactionStarted($this, $nesting, $this->transactionLevel)
            );
        }
    }

    /**
     * Commit the transaction or release the current savepoint.
     *
     * @param bool $nesting Whether nested transaction levels use savepoints
     * @return bool|int Driver result, or false when nested handling is disabled
     * @throws RuntimeException If no transaction is active
     */
    public function commit(bool $nesting = true): bool|int
    {
        if ($this->transactionLevel === 0) {
            throw new RuntimeException(
                "There is no active transaction"
            );
        }

        // This level has no savepoint to release.
        if ($this->transactionLevel > 1 && !$nesting) {
            return false;
        }

        $level = $this->transactionLevel;

        try {
            if ($level === 1) {
                $result = $this->pdo->commit();
            } else {
                switch ($this->driverName) {
                    case 'mysql':
                    case 'pgsql':
                    case 'sqlite':
                        $result = $this->pdo->exec("RELEASE SAVEPOINT trans$level");
                        break;
                    default:
                        $result = $this->pdo->commit();
                }
            }
            if ($result === false) {
                $info = $this->pdo->errorInfo();
                $ex   = new PDOException($info[2] ?? 'Unknown error');
                $ex->errorInfo = $info;
                throw $ex;
            }
            // Decrement only after the driver accepts the commit.
            $this->transactionLevel = $level - 1;
            return $result;
        } catch (PDOException $exception) {
            $this->reconcileTransactionLevel();
            $this->processPdoException($exception, 'commit');
            throw $exception;
        } finally {
            $this->events()->dispatch(
                new TransactionCommitted($this, $nesting, $this->transactionLevel)
            );
        }
    }

    /**
     * Roll back the transaction or to the current savepoint.
     *
     * @param bool $nesting Whether nested transaction levels use savepoints
     * @return bool|int Driver result, or false when nested handling is disabled
     * @throws \Exception
     */
    public function rollback(bool $nesting = true): bool|int
    {
        if ($this->transactionLevel === 0) {
            throw new RuntimeException(
                "There is no active transaction"
            );
        }

        if ($this->transactionLevel > 1 && !$nesting) {
            return false;
        }

        $level = $this->transactionLevel;

        try {
            if ($level === 1) {
                $result = $this->pdo->rollBack();
            } else {
                switch ($this->driverName) {
                    case 'mysql':
                    case 'pgsql':
                    case 'sqlite':
                        $result = $this->pdo->exec("ROLLBACK TO SAVEPOINT trans$level");
                        break;
                    default:
                        $result = $this->pdo->rollBack();
                }
            }
            if ($result === false) {
                $info = $this->pdo->errorInfo();
                $ex   = new PDOException($info[2] ?? 'Unknown error');
                $ex->errorInfo = $info;
                throw $ex;
            }
            $this->transactionLevel = $level - 1;
            return $result;
        } catch (PDOException $exception) {
            $this->reconcileTransactionLevel();
            $this->processPdoException($exception, 'rollback');
            throw $exception;
        } finally {
            $this->events()->dispatch(
                new TransactionRolledBack($this, $nesting, $this->transactionLevel)
            );
        }
    }

    /**
     * Reconcile the nesting counter with the connection after a failed
     * commit or rollback.
     *
     * Drivers differ on whether a failed operation leaves the transaction
     * open. Reset the counter when PDO reports no active transaction; otherwise
     * preserve the level so the caller can roll it back.
     */
    private function reconcileTransactionLevel(): void
    {
        if (!isset($this->pdo)) {
            return;
        }
        try {
            if (!$this->pdo->inTransaction()) {
                $this->transactionLevel = 0;
            }
        } catch (PDOException) {
            $this->transactionLevel = 0;
        }
    }

    /**
     * Quote a string value for SQL.
     * @param ?string $str
     * @return bool|string Quoted value, or false if PDO cannot quote it
     */
    public function quote(?string $str): bool|string
    {
        if ($str === null) {
            return 'NULL';
        } else {
            return $this->pdo->quote($str);
        }
    }

    /**
     * Quote and join identifier parts using the driver's quote character.
     *
     * Null parts are skipped and `*` is left unquoted.
     *
     * @param string|null ...$args Identifier parts, such as schema, table, or column
     * @return string Quoted identifier
     */
    public function quoteIdentifier(?string ...$args): string
    {
        $quoted = '';
        $sep    = '';
        foreach ($args as $arg) {
            if ($arg === null) {
                continue;
            }
            $quoted .= $sep;
            if ($arg === '*') {
                $quoted .= '*';
            } else {
                $quoted .= $this->quoteChar;
                $quoted .= str_replace(
                    $this->quoteChar,
                    $this->quoteChar . $this->quoteChar,
                    $arg
                );
                $quoted .= $this->quoteChar;
            }
            $sep = '.';
        }
        return $quoted;
    }

    /**
     * Return the underlying PDO connection.
     */
    public function getInternalConnection(): ?PDO
    {
        return $this->pdo;
    }

    /**
     * Create a query builder using this connection.
     */
    public function builder(): Query
    {
        return new Query($this);
    }

    /**
     * Whether this server supports RETURNING on INSERT, UPDATE, and DELETE.
     *
     * Supported versions are PostgreSQL, MySQL 8.0.27+, MariaDB 10.5.0+, and
     * SQLite 3.35+.
     *
     * @return bool
     */
    public function supportsReturning(): bool
    {
        static $supportsReturning = null;
        if ($supportsReturning === null) {
            switch ($this->driverName) {
                case 'pgsql':
                    $supportsReturning = true;
                    break;
                case 'mysql':
                    // MariaDB uses PDO's MySQL driver and needs a separate
                    // version check.
                    $version = (string) $this->pdo->getAttribute(PDO::ATTR_SERVER_VERSION);
                    if (stripos($version, 'mariadb') !== false) {
                        $supportsReturning = version_compare($version, '10.5.0', '>=');
                    } else {
                        $supportsReturning = version_compare($version, '8.0.27', '>=');
                    }
                    break;
                case 'sqlite':
                    $version           = $this->pdo->getAttribute(PDO::ATTR_SERVER_VERSION);
                    $supportsReturning = version_compare((string) $version, '3.35.0', '>=');
                    break;
                default:
                    $supportsReturning = false;
            }
        }
        return $supportsReturning;
    }

    /**
     * Return the lowercase driver name parsed from the DSN.
     */
    public function getDriver(): string
    {
        return $this->driverName;
    }
}
