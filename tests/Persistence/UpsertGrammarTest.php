<?php

declare(strict_types=1);

namespace Tests\Unit\Database\Persistence;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Plugins\Database\Infrastructure\Drivers\MySQLConfiguration;
use Plugins\Database\Infrastructure\Drivers\PostgreSQLConfiguration;
use Plugins\Database\Infrastructure\Drivers\SQLiteConfiguration;
use Plugins\Database\Infrastructure\Drivers\SqlServerConfiguration;
use Plugins\Database\Infrastructure\Persistence\MultiDriverDatabaseAdapter;

/**
 * `upsert()` has to compile to something each driver actually accepts.
 *
 * The port exists so a repository never hand-writes `ON DUPLICATE KEY` or
 * `ON CONFLICT` — which only holds if the adapter covers every driver the
 * configuration will accept. It did not: SQL Server fell through to the
 * PostgreSQL branch and emitted `ON CONFLICT`, which SQL Server has never
 * supported. Nothing caught it, because no test compiled an upsert for a
 * driver other than SQLite.
 *
 * These assertions are on the SQL TEXT. Compiling needs no connection, which
 * is what lets SQL Server be covered at all on a machine with no pdo_sqlsrv
 * and no server — and the text is where the bug was.
 */
#[CoversClass(MultiDriverDatabaseAdapter::class)]
final class UpsertGrammarTest extends TestCase
{
    /** @param string[] $conflict */
    private function compile(
        MultiDriverDatabaseAdapter $db,
        array $columns,
        array $conflict,
        ?array $update = null,
    ): string {
        $method = new \ReflectionMethod($db, 'compileUpsert');

        return $method->invoke($db, 'devices', $columns, $conflict, $update);
    }

    private function sqlServer(): MultiDriverDatabaseAdapter
    {
        return new MultiDriverDatabaseAdapter(new SqlServerConfiguration(database: 'app'));
    }

    public function test_sql_server_compiles_a_merge_and_never_on_conflict(): void
    {
        $sql = $this->compile($this->sqlServer(), ['id', 'user_id'], ['id'], ['user_id']);

        self::assertStringContainsString('MERGE INTO', $sql);
        self::assertStringNotContainsString('ON CONFLICT', $sql);
        self::assertStringNotContainsString('ON DUPLICATE KEY', $sql);
    }

    /**
     * Without HOLDLOCK, MERGE reads and inserts as two steps, so two sessions
     * upserting the same key can both decide "not matched" and the second one
     * fails on the unique index. This is the documented fix, not a nicety.
     */
    public function test_the_sql_server_merge_takes_the_lock_that_makes_it_atomic(): void
    {
        $sql = $this->compile($this->sqlServer(), ['id', 'user_id'], ['id'], ['user_id']);

        self::assertStringContainsString('WITH (HOLDLOCK)', $sql);
    }

    /** MERGE is the one statement SQL Server refuses to parse without a terminator. */
    public function test_the_sql_server_merge_is_terminated(): void
    {
        $sql = $this->compile($this->sqlServer(), ['id', 'user_id'], ['id'], ['user_id']);

        self::assertStringEndsWith(';', $sql);
    }

    /**
     * Every placeholder appears exactly ONCE. A repeated named placeholder is
     * "Invalid parameter number" under native prepares — the UPDATE and the
     * INSERT both read the value back off the source alias instead.
     */
    public function test_each_placeholder_appears_once_in_the_sql_server_merge(): void
    {
        $sql = $this->compile($this->sqlServer(), ['id', 'user_id', 'platform'], ['id'], ['user_id', 'platform']);

        foreach (['id', 'user_id', 'platform'] as $column) {
            self::assertSame(
                1,
                preg_match_all('/:' . $column . '\b/', $sql),
                sprintf(':%s must appear exactly once', $column),
            );
        }
    }

    /** Insert-if-absent: no WHEN MATCHED arm at all, which MERGE allows. */
    public function test_an_empty_update_set_compiles_to_insert_if_absent_on_sql_server(): void
    {
        $sql = $this->compile($this->sqlServer(), ['id', 'user_id'], ['id'], []);

        self::assertStringNotContainsString('WHEN MATCHED', $sql);
        self::assertStringContainsString('WHEN NOT MATCHED THEN INSERT', $sql);
    }

    /** A MERGE with nothing to match on would overwrite an arbitrary row. */
    public function test_sql_server_refuses_an_upsert_with_no_conflict_column(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->compile($this->sqlServer(), ['id', 'user_id'], [], null);
    }

    public function test_the_other_three_drivers_keep_their_own_grammar(): void
    {
        $mysql = $this->compile(
            new MultiDriverDatabaseAdapter(new MySQLConfiguration(database: 'app')),
            ['id', 'user_id'],
            ['id'],
            ['user_id'],
        );
        $pgsql = $this->compile(
            new MultiDriverDatabaseAdapter(new PostgreSQLConfiguration(database: 'app')),
            ['id', 'user_id'],
            ['id'],
            ['user_id'],
        );
        $sqlite = $this->compile(
            new MultiDriverDatabaseAdapter(new SQLiteConfiguration(':memory:')),
            ['id', 'user_id'],
            ['id'],
            ['user_id'],
        );

        self::assertStringContainsString('ON DUPLICATE KEY UPDATE', $mysql);
        self::assertStringContainsString('ON CONFLICT ("id") DO UPDATE SET', $pgsql);
        self::assertStringContainsString('ON CONFLICT ("id") DO UPDATE SET', $sqlite);

        foreach ([$mysql, $pgsql, $sqlite] as $sql) {
            self::assertStringNotContainsString('MERGE INTO', $sql);
        }
    }
}
