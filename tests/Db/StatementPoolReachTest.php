<?php

declare(strict_types=1);

namespace Azera\Tests\Db;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../vendor/autoload.php';

/**
 * Every read path that materialises its result must offer the statement back to
 * the pool, and must do it in the one safe order.
 *
 * BACKGROUND. The pool only fills from `Database::releaseStatement()`. Before
 * this, that was reachable only from `ResultSet::__destruct()`, so
 * `selectRow()`/`selectAll()` — the ORM's actual read path (`PdoStore::findByPk`)
 * and every COUNT — consumed their statement and threw it away. Measured across
 * the benchmark endpoints with the cache ON: `/items` and `/items-qb` filled the
 * pool (they return a `ResultSet`), while `/items/1`, `/api/items` and
 * `/api/items/1` left it empty. The repeats the cache exists for were the ones
 * it could not see.
 *
 * The fix routes both methods through `fetchAndRelease()`, which enforces
 *
 *     drain  ->  closeCursor()  ->  release
 *
 * These tests pin that order and the two properties that make pooling safe:
 * a taken statement has no open cursor, and a FAILED drain is never pooled.
 */
final class StatementPoolReachTest extends TestCase
{
    private string $file;

    protected function setUp(): void
    {
        $this->file = sys_get_temp_dir() . '/azera-poolreach-' . bin2hex(random_bytes(6)) . '.sqlite';
    }

    protected function tearDown(): void
    {
        foreach (['', '-wal', '-shm'] as $suffix) {
            @unlink($this->file . $suffix);
        }
    }

    private function db(): \Azera\Db\Database
    {
        $db = new \Azera\Db\Database('sqlite:' . $this->file);
        $db->query('CREATE TABLE items (id INTEGER PRIMARY KEY, title TEXT NOT NULL)');
        $db->query("INSERT INTO items (id, title) VALUES (1, 'one'), (2, 'two')");

        return $db;
    }

    /** @return array<string,\PDOStatement> */
    private function pool(\Azera\Db\Database $db): array
    {
        return (new \ReflectionProperty(\Azera\Db\Database::class, 'idleStatements'))->getValue($db);
    }

    /**
     * The reason this change exists: the documented single-row read now pools.
     */
    public function testSelectRowFillsThePool(): void
    {
        $db = $this->db();
        $db->useStatementCache();

        $row = $db->selectRow('SELECT * FROM items WHERE id = ?', [1], \PDO::FETCH_ASSOC);

        $this->assertIsArray($row);
        $this->assertSame('one', $row['title']);
        self::assertCount(1, $this->pool($db), 'selectRow() must offer its statement back');
    }

    /**
     * selectAll() is the API list path and pools the same way.
     */
    public function testSelectAllFillsThePool(): void
    {
        $db = $this->db();
        $db->useStatementCache();

        $rows = $db->selectAll('SELECT * FROM items', null, \PDO::FETCH_ASSOC);

        $this->assertCount(2, $rows);
        self::assertCount(1, $this->pool($db), 'selectAll() must offer its statement back');
    }

    /**
     * Repeated identical reads reuse the pooled statement and stay correct.
     *
     * Correctness matters more than speed here: a pooled statement keeps the
     * previous execution's bound values, so a take that forgot to re-bind would
     * silently answer with the OLD parameters. Alternating the id proves the
     * re-bind happens.
     */
    public function testRepeatedReadsReuseOnePooledStatementAndStayCorrect(): void
    {
        $db = $this->db();
        $db->useStatementCache();

        for ($i = 0; $i < 20; $i++) {
            $id  = ($i % 2) + 1;
            $row = $db->selectRow('SELECT id, title FROM items WHERE id = ?', [$id], \PDO::FETCH_ASSOC);

            $this->assertSame($id, $row['id'], 'the pooled statement must re-bind its parameters');
            $this->assertSame($id === 1 ? 'one' : 'two', $row['title']);
        }

        self::assertCount(
            1,
            $this->pool($db),
            'twenty identical reads should hold ONE slot, not grow the pool',
        );
    }

    /**
     * A taken statement must not carry an open cursor.
     *
     * This is what makes pooling safe on SQLite: an open cursor pins a read
     * snapshot on the connection and blocks writers.
     */
    public function testATakenStatementHasNoOpenCursor(): void
    {
        $db = $this->db();
        $db->useStatementCache();

        $db->selectAll('SELECT * FROM items', null, \PDO::FETCH_ASSOC);

        // Re-executing a statement whose cursor was left open throws on SQLite;
        // an explicit query on the same connection is the observable check.
        $db->query('UPDATE items SET title = ? WHERE id = ?', ['one!', 1]);

        $row = $db->selectRow('SELECT title FROM items WHERE id = ?', [1], \PDO::FETCH_ASSOC);
        $this->assertSame('one!', $row['title'], 'a writer must not be blocked by a pooled statement');
    }

    /**
     * A drain that throws must NOT pool the half-consumed statement.
     *
     * A `finally`-based release would do the opposite and hand the next taker a
     * cursor already partway through its result.
     */
    public function testAFailedDrainIsNotPooled(): void
    {
        $db = $this->db();
        $db->useStatementCache();

        // FETCH_CLASS with no class name makes PDO throw *after* the statement
        // has executed and while it is being drained. That is the interesting
        // moment: the statement exists and is half-consumed.
        try {
            $db->selectRow('SELECT * FROM items WHERE id = ?', [1], \PDO::FETCH_CLASS);
            $this->fail('expected the drain to throw');
        } catch (\PDOException) {
            // expected
        }

        self::assertSame(
            [],
            $this->pool($db),
            'a statement whose drain threw must be dropped, never pooled: a finally-based '
            . 'release would hand the next taker a cursor already partway through its result'
        );
    }

    /**
     * With the pool off, nothing is retained — the default stays a no-op.
     */
    public function testWithThePoolOffNothingIsRetained(): void
    {
        $db = $this->db();

        $db->selectRow('SELECT * FROM items WHERE id = ?', [1], \PDO::FETCH_ASSOC);
        $db->selectAll('SELECT * FROM items', null, \PDO::FETCH_ASSOC);

        self::assertSame([], $this->pool($db));
        $this->assertFalse($db->usesStatementCache());
    }

    /**
     * The write path still reports its row count after the read path changed:
     * `query()` assigns `$this->statement`, and `rowCount()` reads it.
     */
    public function testWritesStillReportTheirRowCount(): void
    {
        $db = $this->db();
        $db->useStatementCache();

        $db->query('UPDATE items SET title = ? WHERE id = ?', ['changed', 1]);

        $this->assertSame(1, (int) $db->rowCount());
    }

    /**
     * A read helper handed a statement with no result columns must say so.
     *
     * `selectAll()` used to return the literal `true` in that case, so
     * `count($db->selectAll('DELETE ...'))` died with a TypeError far from the
     * mistake. `selectRow()` returned the same `true`, which read as a row.
     */
    public function testSelectAllRejectsAStatementWithoutResultColumns(): void
    {
        $db = $this->db();

        $this->expectException(\Azera\Db\Exception::class);
        $this->expectExceptionMessage('no result columns');

        $db->selectAll('DELETE FROM items WHERE id = ?', [99]);
    }

    /** Same contract for the single-row helper. */
    public function testSelectRowRejectsAStatementWithoutResultColumns(): void
    {
        $db = $this->db();

        $this->expectException(\Azera\Db\Exception::class);
        $this->expectExceptionMessage('no result columns');

        $db->selectRow('UPDATE items SET title = ? WHERE id = ?', ['x', 1]);
    }

    /** The declaration narrowed to `array`, which is what every override already says. */
    public function testSelectAllDeclaresAnArrayReturnType(): void
    {
        $return = (new \ReflectionMethod(\Azera\Db\Database::class, 'selectAll'))->getReturnType();

        $this->assertInstanceOf(\ReflectionNamedType::class, $return);
        $this->assertSame('array', (string) $return);
        $this->assertFalse($return->allowsNull());
    }
}
