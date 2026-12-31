<?php

declare(strict_types=1);

namespace Tests\ON\Database;

use InvalidArgumentException;
use ON\Database\ConnectionInterface;
use ON\Database\Database;
use ON\Database\DatabaseFamily;
use ON\Database\Exception\QueryExecutionException;
use ON\Database\Exception\UnsafeWriteException;
use ON\Database\Exception\UnsupportedOperationException;
use ON\Database\Query\Condition\ConditionList;
use ON\Database\Query\Condition\ExistsCondition;
use ON\Database\Query\Expr;
use ON\Database\Query\Write\PersistenceCommand;
use ON\Database\Sql\Dialect\MySqlDialect;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class UpdateByKeyTest extends TestCase
{
	public function testSqliteUnknownKeyCannotMatchAsAStringLiteral(): void
	{
		$db = Database::sqliteMemory('app_');
		$db->sql('CREATE TABLE app_notes (id INTEGER PRIMARY KEY, title TEXT)');
		$db->sql("INSERT INTO app_notes VALUES (1, 'Draft')");
		$update = PersistenceCommand::update('main.notes', ['title' => 'Changed']);
		try {
			$db->transaction(static fn () => $db->executeUpdateByKey($update, ['absent' => 'absent']));
			self::fail('An unknown key column must not match a row.');
		} catch (QueryExecutionException) {
			self::assertSame(['title' => 'Draft'], $db->fetchOne('SELECT title FROM app_notes'));
		}
	}

	public function testSqliteReadsFinalStateAndKeepsKeyAndTaggedGuardOnUpdate(): void
	{
		$db = Database::sqliteMemory('app_');
		$db->sql('CREATE TABLE app_notes (tenant INTEGER, id INTEGER, state TEXT, display TEXT, PRIMARY KEY (tenant, id))');
		$db->sql("INSERT INTO app_notes VALUES (1, 2, 'open', ''), (2, 2, 'open', ''), (1, 3, 'open', '')");
		$db->sql("CREATE TRIGGER note_display AFTER UPDATE OF state ON app_notes BEGIN
			UPDATE app_notes SET display = 'trigger:' || new.state WHERE tenant = new.tenant AND id = new.id;
		END");

		$table = $db->table('notes');
		$guard = new ConditionList();
		$guard->add(Expr::rawCondition('state = ? OR id = ?', ['open', 3]), 'scope:write', ['owner' => 'orm']);
		$post = new ConditionList();
		$post->add($table->field('display')->eq('trigger:done'), 'scope:read');
		$command = PersistenceCommand::update('notes', ['state' => 'done'], $guard, returning: ['*']);
		$key = ['tenant' => 1, 'id' => 2];

		$result = $db->transaction(static fn () => $db->executeUpdateByKey($command, $key, $post));
		self::assertSame(1, $result->matchedRows);
		self::assertSame(1, $result->affectedRows);
		self::assertSame([['tenant' => 1, 'id' => 2, 'state' => 'done', 'display' => 'trigger:done']], $result->rows);
		self::assertSame($guard->getItems(), $command->conditions->getItems());
		self::assertSame(['owner' => 'orm'], $command->conditions->getItems()[0]->getMeta());
		self::assertCount(1, $post);
		self::assertTrue($post->hasTag('scope:read'));
		self::assertSame([['state' => 'open'], ['state' => 'open']], $table->select('state')->where($table->field('state')->eq('open'))->fetchAll());

		$miss = $db->transaction(static fn () => $db->executeUpdateByKey($command, $key, $post));
		self::assertSame(0, $miss->matchedRows);
		self::assertSame(0, $miss->affectedRows);
		self::assertSame([], $miss->rows);
	}

	public function testSqliteDoesNotExposeRowWhenPostFilterFailsOrTriggerRemovesKey(): void
	{
		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE notes (id INTEGER PRIMARY KEY, value TEXT)');
		$db->sql("INSERT INTO notes VALUES (1, 'start'), (2, 'visible')");
		$db->sql("CREATE TRIGGER discard_note AFTER UPDATE ON notes WHEN new.value = 'discard' BEGIN
			DELETE FROM notes WHERE id = new.id;
		END");

		$post = new ConditionList();
		$post->add(Expr::rawCondition('value = ? OR id = ?', ['visible', 2]));
		$update = PersistenceCommand::update('notes', ['value' => 'hidden'], returning: ['value']);
		$hidden = $db->transaction(static fn () => $db->executeUpdateByKey($update, ['id' => 1], $post));
		self::assertSame(1, $hidden->matchedRows);
		self::assertSame(1, $hidden->affectedRows);
		self::assertSame([], $hidden->rows);
		self::assertSame(['value' => 'hidden'], $db->fetchOne('SELECT value FROM notes WHERE id = 1'));

		$delete = PersistenceCommand::update('notes', ['value' => 'discard'], returning: ['value']);
		$missing = $db->transaction(static fn () => $db->executeUpdateByKey($delete, ['id' => 1]));
		self::assertSame(1, $missing->matchedRows);
		self::assertSame(1, $missing->affectedRows);
		self::assertSame([], $missing->rows);
		self::assertNull($db->fetchOne('SELECT id FROM notes WHERE id = 1'));
	}

	#[DataProvider('statementPlans')]
	public function testStatementPlan(DatabaseFamily $family, string $tableSql, string $idSql, string $valueSql): void
	{
		$mysql = $family->is(DatabaseFamily::MySQL, DatabaseFamily::MariaDB);
		$connection = $this->createMock(ConnectionInterface::class);
		$connection->method('family')->willReturn($family);
		$connection->method('tablePrefix')->willReturn('app_');
		$connection->method('isInTransaction')->willReturn(true);
		$connection->expects(self::never())->method('fetchOne');
		$statements = [];
		$connection->expects(self::once())->method('execute')->willReturnCallback(
			static function (string $sql, array $params) use (&$statements, $mysql): int {
				$statements[] = [$sql, $params];

				return $mysql ? 0 : 1;
			},
		);
		$connection->expects(self::exactly($mysql ? 2 : 1))->method('fetchAll')->willReturnCallback(
			static function (string $sql, array $params) use (&$statements, $idSql): array {
				$statements[] = [$sql, $params];

				return str_starts_with($sql, "SELECT $idSql FROM") ? [['id' => 2]] : [['state' => 'done']];
			},
		);

		$dialect = $family === DatabaseFamily::MariaDB ? new MySqlDialect($family, updateReturning: true) : null;
		$db = new Database($connection, $dialect);
		$guard = new ConditionList();
		$guard->add($db->table('audit.notes')->field('state')->eq('open'), tags: 'scope:write');
		$post = new ConditionList();
		$post->add(Expr::column('state')->eq('done'), tags: 'scope:read');
		$command = PersistenceCommand::update('audit.notes', ['state' => 'done'], $guard, returning: ['state']);
		$result = $db->executeUpdateByKey($command, ['id' => 2], $post);

		$expected = [];
		if ($mysql) {
			$expected[] = ["SELECT $idSql FROM $tableSql WHERE ($valueSql = ?) AND $idSql = ? LIMIT ? FOR UPDATE", ['open', 2, 2]];
		}
		$id = $family === DatabaseFamily::Sqlite ? $idSql : substr($idSql, strrpos($idSql, '.') + 1);
		$value = substr($valueSql, strrpos($valueSql, '.') + 1);
		$expected[] = ["UPDATE $tableSql SET $value = ? WHERE ($value = ?) AND $id = ?", ['done', 'open', 2]];
		$limit = $family === DatabaseFamily::SqlServer ? '' : ' LIMIT ?';
		$lock = $mysql ? ' FOR UPDATE' : '';
		$expected[] = ["SELECT $valueSql FROM $tableSql WHERE ($valueSql = ?) AND $idSql = ?$limit$lock", $limit === '' ? ['done', 2] : ['done', 2, 2]];
		self::assertSame($expected, $statements);
		self::assertSame([['state' => 'done']], $result->rows);
		self::assertSame(1, $result->matchedRows);
		self::assertSame($mysql ? 0 : 1, $result->affectedRows);
	}

	/** @return iterable<array{DatabaseFamily, string, string, string}> */
	public static function statementPlans(): iterable
	{
		yield [DatabaseFamily::Sqlite, '"audit"."app_notes"', '"app_notes"."id"', '"app_notes"."state"'];
		yield [DatabaseFamily::PostgreSQL, '"audit"."app_notes"', '"app_notes"."id"', '"app_notes"."state"'];
		yield [DatabaseFamily::SqlServer, '[audit].[app_notes]', '[app_notes].[id]', '[app_notes].[state]'];
		yield [DatabaseFamily::MySQL, '`audit`.`app_notes`', '`app_notes`.`id`', '`app_notes`.`state`'];
		yield [DatabaseFamily::MariaDB, '`audit`.`app_notes`', '`app_notes`.`id`', '`app_notes`.`state`'];
	}

	public function testEmptyProjectionExecutesOnlyUpdateOnDirectDialect(): void
	{
		$connection = $this->createMock(ConnectionInterface::class);
		$connection->method('family')->willReturn(DatabaseFamily::Sqlite);
		$connection->method('isInTransaction')->willReturn(true);
		$connection->expects(self::never())->method('fetchAll');
		$connection->expects(self::once())->method('execute')->with('UPDATE "notes" SET "state" = ? WHERE "notes"."id" = ?', ['done', 2])->willReturn(1);
		$result = (new Database($connection))->executeUpdateByKey(PersistenceCommand::update('notes', ['state' => 'done'], all: true), ['id' => 2]);
		self::assertSame(1, $result->matchedRows);
		self::assertSame([], $result->rows);
	}

	public function testPostConditionsRequireReturningColumnsBeforeWriting(): void
	{
		$connection = $this->createMock(ConnectionInterface::class);
		$connection->method('family')->willReturn(DatabaseFamily::Sqlite);
		$connection->method('isInTransaction')->willReturn(true);
		$connection->expects(self::never())->method('execute');
		$connection->expects(self::never())->method('fetchAll');
		$post = new ConditionList();
		$post->add(Expr::column('state')->eq('done'));
		$this->expectException(InvalidArgumentException::class);
		(new Database($connection))->executeUpdateByKey(PersistenceCommand::update('notes', ['state' => 'done']), ['id' => 2], $post);
	}

	public function testMySqlNoMatchStopsAtLockingRead(): void
	{
		$connection = $this->createMock(ConnectionInterface::class);
		$connection->method('family')->willReturn(DatabaseFamily::MySQL);
		$connection->method('isInTransaction')->willReturn(true);
		$connection->expects(self::once())->method('fetchAll')->willReturn([]);
		$connection->expects(self::never())->method('execute');
		$result = (new Database($connection))->executeUpdateByKey(PersistenceCommand::update('notes', ['state' => 'done'], returning: ['*']), ['id' => 2]);
		self::assertSame(0, $result->matchedRows);
		self::assertSame(0, $result->affectedRows);
		self::assertSame([], $result->rows);
	}

	public function testMySqlRejectsAmbiguousKeyBeforeWriting(): void
	{
		$connection = $this->createMock(ConnectionInterface::class);
		$connection->method('family')->willReturn(DatabaseFamily::MySQL);
		$connection->method('isInTransaction')->willReturn(true);
		$connection->expects(self::once())->method('fetchAll')->willReturn([['id' => 2], ['id' => 2]]);
		$connection->expects(self::never())->method('execute');
		$this->expectException(UnsafeWriteException::class);
		(new Database($connection))->executeUpdateByKey(PersistenceCommand::update('notes', ['state' => 'done']), ['id' => 2]);
	}

	public function testSqliteRejectsAmbiguousKeyAndCallerTransactionRollsBack(): void
	{
		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE notes (id INTEGER, state TEXT)');
		$db->sql("INSERT INTO notes VALUES (2, 'open'), (2, 'open')");
		try {
			$db->transaction(static fn () => $db->executeUpdateByKey(PersistenceCommand::update('notes', ['state' => 'done']), ['id' => 2]));
			self::fail('Expected rejection of an ambiguous key.');
		} catch (UnsafeWriteException $e) {
			self::assertStringContainsString('more than one row', $e->getMessage());
		}
		self::assertSame([['state' => 'open'], ['state' => 'open']], $db->fetchAll('SELECT state FROM notes'));
	}

	public function testMySqlRejectsVolatileAndExternalFiltersBeforeExecutingSql(): void
	{
		$connection = $this->createMock(ConnectionInterface::class);
		$connection->method('family')->willReturn(DatabaseFamily::MySQL);
		$connection->method('isInTransaction')->willReturn(true);
		$connection->expects(self::never())->method('fetchAll');
		$connection->expects(self::never())->method('execute');
		$db = new Database($connection);
		foreach ([
			Expr::rawCondition('RAND() < 0.5'),
			Expr::column('state')->eq(Expr::raw('NOW()')),
			Expr::column('state', 'other')->eq('open'),
			new ExistsCondition($db->table('other')->select('id')),
			Expr::column('state')->in($db->table('other')->select('state')),
		] as $condition) {
			$guard = new ConditionList();
			$guard->add(Expr::not(Expr::and($condition)));
			try {
				$db->executeUpdateByKey(PersistenceCommand::update('notes', ['state' => 'done'], $guard), ['id' => 2]);
				self::fail('Expected rejection of an unsafe filter.');
			} catch (UnsupportedOperationException $e) {
				self::assertStringContainsString('repeatable filters', $e->getMessage());
			}
		}
	}

	public function testRejectsKeyAssignmentAndInvalidOperationOrKey(): void
	{
		$db = Database::sqliteMemory();
		$db->transaction(static function () use ($db): void {
			foreach ([
				[PersistenceCommand::delete('notes'), ['id' => 2]],
				[PersistenceCommand::update('notes', ['state' => 'done']), []],
			] as [$command, $key]) {
				try {
					$db->executeUpdateByKey($command, $key);
					self::fail('Expected rejection of invalid input.');
				} catch (InvalidArgumentException $e) {
					self::assertStringContainsString('non-empty key', $e->getMessage());
				}
			}
		});
		$this->expectException(UnsafeWriteException::class);
		$db->transaction(static fn () => $db->executeUpdateByKey(PersistenceCommand::update('notes', ['ID' => 3]), ['id' => 2]));
	}

	public function testRequiresActiveTransaction(): void
	{
		$db = Database::sqliteMemory();
		$this->expectException(UnsupportedOperationException::class);
		$db->executeUpdateByKey(PersistenceCommand::update('notes', ['state' => 'done']), ['id' => 2]);
	}
}
