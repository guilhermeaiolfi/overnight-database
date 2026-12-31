<?php

declare(strict_types=1);

namespace Tests\ON\Database;

use ON\Database\ConnectionInterface;
use ON\Database\Database;
use ON\Database\DatabaseFamily;
use ON\Database\Exception\UnsupportedOperationException;
use ON\Database\Pdo\PdoConnection;
use ON\Database\Query\Expr;
use ON\Database\Query\Expression\FunctionExpr;
use ON\Database\Query\Write\PersistenceCommand;
use ON\Database\Query\Write\WriteReadback;
use ON\Database\Sql\Dialect\Capability;
use ON\Database\Sql\Dialect\DialectFactory;
use ON\Database\Sql\Dialect\DialectInterface;
use ON\Database\Sql\Dialect\MySqlDialect;
use ON\Database\Sql\Dialect\PostgresDialect;
use ON\Database\Sql\Dialect\SqliteDialect;
use ON\Database\Sql\Dialect\SqlServerDialect;
use ON\Database\Sql\SqlExpressionCompiler;
use ON\Database\Sql\SqlWriteCompiler;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/** Physical contracts from overnight-data tests/Database/Sql/DialectTest.php, 251502cc (MIT). */
final class DialectContractTest extends TestCase
{
	/** @return iterable<string, array{string, bool}> */
	public static function mariaDbVersions(): iterable
	{
		yield 'older version' => ['5.5.5-10.4.33-MariaDB', false];
		yield 'first supporting version' => ['5.5.5-10.5.0-MariaDB', true];
		yield 'distribution version string' => ['10.11.6-MariaDB-0+deb12u1', true];
	}

	#[DataProvider('mariaDbVersions')]
	public function testMariaDbVersionDeterminesInsertReturning(string $version, bool $expected): void
	{
		$pdo = $this->createStub(PDO::class);
		$pdo->method('getAttribute')->willReturnMap([
			[PDO::ATTR_DRIVER_NAME, 'mysql'],
			[PDO::ATTR_SERVER_VERSION, $version],
		]);
		$connection = new PdoConnection($pdo);
		self::assertSame(DatabaseFamily::MariaDB, $connection->family());
		self::assertSame($expected, DialectFactory::forConnection($connection)->supports(Capability::InsertReturning));
		self::assertSame(!$expected, Database::fromPdo($pdo, insertReturning: !$expected)->dialect()->supports(Capability::InsertReturning));
	}

	#[TestWith([DatabaseFamily::PostgreSQL, false])]
	#[TestWith([DatabaseFamily::Sqlite, false])]
	#[TestWith([DatabaseFamily::MySQL, true])]
	#[TestWith([DatabaseFamily::MariaDB, true])]
	public function testVerificationReadsUseTheWriteSnapshot(DatabaseFamily $family, bool $lock): void
	{
		$connection = $this->createMock(ConnectionInterface::class);
		$connection->method('family')->willReturn($family);
		$connection->method('isInTransaction')->willReturn(true);
		$connection->expects(self::once())->method('fetchAll')->with(
			self::callback(static fn (string $sql): bool => str_ends_with($sql, ' FOR UPDATE') === $lock),
		)->willReturn([['id' => 7]]);
		$db = new Database($connection);
		$readback = $db->dialect()->getWriteReadback();
		self::assertSame([['id' => 7]], $readback->fetch($db->table('items')->select('id')));
	}

	public function testLockingSupportIsIndependentOfWriteVerification(): void
	{
		$postgres = new PostgresDialect();
		$mysql = new MySqlDialect();
		self::assertTrue($postgres->supports(Capability::SelectForUpdate));
		self::assertTrue($mysql->supports(Capability::SelectForUpdate));
		self::assertSame(WriteReadback::Standard, $postgres->getWriteReadback());
		self::assertSame(WriteReadback::Locked, $mysql->getWriteReadback());
	}

	public function testExplicitDisableReturningOnSqlite(): void
	{
		$db = Database::fromPdo(new PDO('sqlite::memory:'), insertReturning: false);
		$db->sql('CREATE TABLE notes (id INTEGER PRIMARY KEY)');
		$command = PersistenceCommand::insertDefaults('notes', ['id']);
		self::assertSame([['id' => 1]], $db->execute($command)->rows);
		$this->expectException(UnsupportedOperationException::class);
		$db->writeExecutor()->compile($command);
	}

	public function testSqlServerBindsNestedParametersInPlaceholderOrder(): void
	{
		$db = new Database(Database::sqliteMemory('prefix_')->connection(), new SqlServerDialect());
		$t = $db->table('app.notes', 'q1');
		$query = $t->select('id')->where($t->id->gt(10))->orderBy('id')
			->asSource('wrapped')->select(Expr::literal('note')->as('label'))
			->where(Expr::column('id')->lt(20))->limit(0);
		$sql = $query->toSql();
		self::assertSame(
			'SELECT TOP (?) ? AS [label] FROM (SELECT [q1].[id] FROM [app].[prefix_notes] AS [q1]'
				. ' WHERE [q1].[id] > ? ORDER BY [q1].[id] ASC OFFSET ? ROWS) AS [wrapped] WHERE [wrapped].[id] < ?',
			$sql->sql(),
		);
		self::assertSame([0, 'note', 10, 0, 20], $sql->parameters());
	}

	/** @return iterable<string, array{DialectInterface, string, string, string, string, string, string, string, list<int>}> */
	public static function dialects(): iterable
	{
		yield 'SQLite' => [
			new SqliteDialect(),
			'"a.""b`c]"', '"app"."on_users"',
			'INSERT INTO "app"."on_users" DEFAULT VALUES RETURNING "id"',
			'INSERT INTO "app"."on_users" ("name") VALUES (?) RETURNING "id"',
			'(? || ?)', 'LIMIT -1 OFFSET ?', 'LIMIT ? OFFSET ?', [5, 8],
		];
		yield 'PostgreSQL' => [
			new PostgresDialect(),
			'"a.""b`c]"', '"app"."on_users"',
			'INSERT INTO "app"."on_users" DEFAULT VALUES RETURNING "id"',
			'INSERT INTO "app"."on_users" ("name") VALUES (?) RETURNING "id"',
			'(? || ?)', 'OFFSET ?', 'LIMIT ? OFFSET ?', [5, 8],
		];
		yield 'MySQL' => [
			new MySqlDialect(),
			'`a."b``c]`', '`app`.`on_users`',
			'INSERT INTO `app`.`on_users` () VALUES ()',
			'INSERT INTO `app`.`on_users` (`name`) VALUES (?)',
			'CONCAT(?, ?)', 'LIMIT 18446744073709551615 OFFSET ?', 'LIMIT ? OFFSET ?', [5, 8],
		];
		yield 'MariaDB' => [
			new MySqlDialect(DatabaseFamily::MariaDB, true),
			'`a."b``c]`', '`app`.`on_users`',
			'INSERT INTO `app`.`on_users` () VALUES () RETURNING `id`',
			'INSERT INTO `app`.`on_users` (`name`) VALUES (?) RETURNING `id`',
			'CONCAT(?, ?)', 'LIMIT 18446744073709551615 OFFSET ?', 'LIMIT ? OFFSET ?', [5, 8],
		];
		yield 'SQL Server' => [
			new SqlServerDialect(),
			'[a."b`c]]]', '[app].[on_users]',
			'INSERT INTO [app].[on_users] OUTPUT INSERTED.[id] DEFAULT VALUES',
			'INSERT INTO [app].[on_users] ([name]) OUTPUT INSERTED.[id] VALUES (?)',
			'CONCAT(?, ?)', 'ORDER BY (SELECT NULL) OFFSET ? ROWS', 'OFFSET ? ROWS FETCH NEXT ? ROWS ONLY', [8, 5],
		];
	}

	/**
	 * @param non-empty-string $offsetOnly
	 * @param non-empty-string $pagination
	 * @param list<int> $params
	 */
	#[DataProvider('dialects')]
	public function testDml(
		DialectInterface $dialect,
		string $alias,
		string $table,
		string $emptyInsert,
		string $insert,
		string $concat,
		string $offsetOnly,
		string $pagination,
		array $params,
	): void {
		$db = new Database(Database::sqliteMemory('on_')->connection(), $dialect);
		$t = $db->table('app.users');
		self::assertSame($alias, $dialect->quoteIdentifier('a."b`c]'));
		self::assertSame('SELECT * FROM ' . $table, $t->select()->toSql()->sql());
		$returning = $dialect->supports(Capability::InsertReturning) ? ['id'] : [];
		$writes = new SqlWriteCompiler($dialect, 'on_');
		self::assertSame($emptyInsert, $writes->compile(PersistenceCommand::insertDefaults('app.users', $returning))->sql());
		self::assertSame($insert, $writes->compile(PersistenceCommand::insert('app.users', ['name' => 'Ada'], $returning))->sql());
		$expr = new FunctionExpr('CONCAT', [Expr::literal('a'), Expr::literal('b')]);
		self::assertSame($concat, (new SqlExpressionCompiler($dialect))->compileExpression($expr)->sql());

		$offset = $t->select()->offset(8)->toSql();
		self::assertStringEndsWith($offsetOnly, $offset->sql());
		self::assertSame([8], $offset->parameters());
		$page = $t->select()->orderBy('id')->limit(5)->offset(8)->toSql();
		self::assertStringEndsWith($pagination, $page->sql());
		self::assertSame($params, $page->parameters());
	}

	/** @return iterable<string, array{DialectInterface, string, string, string, string, string, string}> */
	public static function temporalDialects(): iterable
	{
		yield 'SQLite' => [
			new SqliteDialect(),
			'"q0"."created_at"',
			'date("q0"."created_at")',
			'CAST(strftime(\'%Y\', "q0"."created_at") AS INTEGER)',
			'CAST(strftime(\'%m\', "q0"."created_at") AS INTEGER)',
			'CAST(strftime(\'%d\', "q0"."created_at") AS INTEGER)',
			'CAST(strftime(\'%H\', "q0"."created_at") AS INTEGER)',
		];
		yield 'PostgreSQL' => [
			new PostgresDialect(),
			'"q0"."created_at"',
			'CAST("q0"."created_at" AS DATE)',
			'CAST(EXTRACT(YEAR FROM "q0"."created_at") AS INTEGER)',
			'CAST(EXTRACT(MONTH FROM "q0"."created_at") AS INTEGER)',
			'CAST(EXTRACT(DAY FROM "q0"."created_at") AS INTEGER)',
			'CAST(EXTRACT(HOUR FROM "q0"."created_at") AS INTEGER)',
		];
		yield 'MySQL' => [
			new MySqlDialect(),
			'`q0`.`created_at`',
			'DATE(`q0`.`created_at`)',
			'YEAR(`q0`.`created_at`)',
			'MONTH(`q0`.`created_at`)',
			'DAY(`q0`.`created_at`)',
			'HOUR(`q0`.`created_at`)',
		];
		yield 'SQL Server' => [
			new SqlServerDialect(),
			'[q0].[created_at]',
			'CAST([q0].[created_at] AS DATE)',
			'DATEPART(YEAR, [q0].[created_at])',
			'DATEPART(MONTH, [q0].[created_at])',
			'DATEPART(DAY, [q0].[created_at])',
			'DATEPART(HOUR, [q0].[created_at])',
		];
	}

	#[DataProvider('temporalDialects')]
	public function testTemporalFunctions(DialectInterface $dialect, string $column, string ...$expected): void
	{
		$compiler = new SqlExpressionCompiler($dialect);
		$field = Expr::column('created_at', 'q0');
		self::assertSame($column, $compiler->compileExpression($field)->sql());
		foreach (['DATE', 'YEAR', 'MONTH', 'DAY', 'HOUR'] as $index => $name) {
			self::assertSame($expected[$index], $compiler->compileExpression(new FunctionExpr($name, [$field]))->sql());
		}
	}
}
