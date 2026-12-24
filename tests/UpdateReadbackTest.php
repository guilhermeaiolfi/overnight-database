<?php

declare(strict_types=1);

namespace Tests\ON\Database;

use InvalidArgumentException;
use ON\Database\ConnectionInterface;
use ON\Database\Database;
use ON\Database\DatabaseFamily;
use ON\Database\Exception\ReadbackConditionException;
use ON\Database\Exception\UnsafeWriteException;
use ON\Database\Exception\UnsupportedOperationException;
use ON\Database\Query\Condition\ConditionList;
use ON\Database\Query\Expr;
use ON\Database\Query\Write\PersistenceCommand;
use ON\Database\Sql\Dialect\MySqlDialect;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class UpdateReadbackTest extends TestCase
{
	public function testOrdinaryWritesDoNotInspectTransactionStateOrStartReadback(): void
	{
		$connection = $this->createMock(ConnectionInterface::class);
		$connection->method('tablePrefix')->willReturn('');
		$connection->expects(self::never())->method('transaction');
		$connection->expects(self::never())->method('isInTransaction');
		$connection->expects(self::never())->method('fetchOne');
		$connection->expects(self::never())->method('fetchAll');
		$connection->expects(self::exactly(2))->method('execute')
			->with('UPDATE `notes` SET `score` = ? WHERE `id` = ?', [2, 7])->willReturn(1);
		$db = new Database($connection, new MySqlDialect());
		$table = $db->table('notes');
		$update = $table->update(['score' => 2])->where($table->id->eq(7));
		self::assertNull($update->execute()->matchedRows);
		self::assertNull($db->execute($update->toCommand())->matchedRows);
		$this->expectException(UnsupportedOperationException::class);
		$update->returning('id')->toSql();
	}

	public function testNativeUpdateUsesActualKeysAndReadsStoredValuesAfterTriggers(): void
	{
		$db = Database::sqliteMemory('app_');
		$db->sql('CREATE TABLE app_notes (a TEXT, b INTEGER, title TEXT, PRIMARY KEY(a, b))');
		$db->sql("INSERT INTO app_notes VALUES ('x',1,'old'), ('y',2,'old'), ('x',2,'other'), ('y',1,'old')");
		$db->sql("CREATE TRIGGER skip_one BEFORE UPDATE ON app_notes WHEN OLD.a='y' AND OLD.b=1 BEGIN SELECT RAISE(IGNORE); END");
		$db->sql("CREATE TRIGGER normalize AFTER UPDATE ON app_notes WHEN NEW.title='new' BEGIN
			UPDATE app_notes SET title=upper(NEW.title) WHERE a=NEW.a AND b=NEW.b;
		END");
		$table = $db->table('main.notes');
		$update = $table->update(['title' => 'new'])->where($table->title->eq('old'))->returning('title', 'b')->toCommand();
		$request = $update->readBackBy('a', 'b');
		$result = $db->execute($request);
		self::assertSame(2, $result->matchedRows);
		self::assertSame(2, $result->affectedRows);
		self::assertEqualsCanonicalizing([['title' => 'NEW', 'b' => 1], ['title' => 'NEW', 'b' => 2]], $result->rows);
		self::assertSame(['title', 'b'], $update->returning);
		self::assertSame(0, $db->execute($request)->matchedRows);
		self::assertSame(['NEW', 'other', 'old', 'NEW'], array_column($db->fetchAll('SELECT title FROM app_notes ORDER BY a,b'), 'title'));
	}

	public function testMultipleReadBatchesAndWildcardProjection(): void
	{
		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE notes (id INTEGER PRIMARY KEY, score INTEGER)');
		$db->sql('WITH RECURSIVE n(i) AS (VALUES(0) UNION ALL SELECT i+1 FROM n WHERE i<1000)
			INSERT INTO notes SELECT i, 0 FROM n');
		$result = $db->execute(PersistenceCommand::update('notes', ['score' => 5], all: true, returning: ['*'])->readBackBy('id'));
		self::assertSame(1001, $result->matchedRows);
		self::assertCount(1001, $result->rows);
		self::assertContains(['id' => 0, 'score' => 5], $result->rows);
	}

	public function testReadbackChecksOnlyThePostconditionAndRollsBackTheEntireWrite(): void
	{
		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE notes (id INTEGER PRIMARY KEY, score INTEGER, owner INTEGER)');
		$db->sql('INSERT INTO notes VALUES (1, 0, 7), (2, 0, 7)');
		$table = $db->table('notes');
		$command = $table->update(['score' => 1])->where($table->score->eq(0))->returning('score')->toCommand();
		$guard = new ConditionList();
		$guard->add($table->owner->eq(7));
		$request = $command->readBackBy('id')->requiring($guard);
		$guard->clear();
		$db->transaction(static function () use ($db, $request): void {
			$db->sql('UPDATE notes SET owner=8 WHERE id=2');
			try {
				$db->execute($request);
				self::fail('One invisible key must abort the write.');
			} catch (ReadbackConditionException) {
				self::assertSame([0, 0], array_column($db->fetchAll('SELECT score FROM notes'), 'score'));
			}
			$db->sql('UPDATE notes SET owner=7 WHERE id=2');
			self::assertSame([['score' => 1], ['score' => 1]], $db->execute($request)->rows);
		});
	}

	public function testReadbackEvaluatesTheGuardOnceAfterWritingAndSkipsEmptyMatches(): void
	{
		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE notes (id INTEGER PRIMARY KEY, score INTEGER)');
		$db->sql('WITH RECURSIVE n(i) AS (VALUES(1) UNION ALL SELECT i+1 FROM n WHERE i<901)
			INSERT INTO notes SELECT i, 0 FROM n');
		$table = $db->table('notes');
		$calls = 0;
		$request = $table->update(['score' => 1])->where($table->score->eq(0))->returning('id')->toCommand()
			->readBackBy('id')->requiring(static function () use ($db, $table, &$calls): ConditionList {
				++$calls;
				self::assertSame(['n' => 901], $db->fetchOne('SELECT COUNT(*) AS n FROM notes WHERE score=1'));
				$guard = new ConditionList();
				$guard->add($table->score->eq(1));

				return $guard;
			});
		self::assertCount(901, $db->execute($request)->rows);
		self::assertSame(0, $db->execute($request)->matchedRows);
		self::assertSame(1, $calls);
	}

	public function testMissingKeyRollsBackOnlyTheInnerWrite(): void
	{
		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE notes (id INTEGER PRIMARY KEY, score INTEGER)');
		$db->sql('CREATE TRIGGER discard AFTER UPDATE ON notes WHEN NEW.id=2 BEGIN DELETE FROM notes WHERE id=2; END');
		$db->transaction(static function () use ($db): void {
			$db->sql('INSERT INTO notes VALUES (1, 0), (2, 0)');
			try {
				$guard = new ConditionList();
				$guard->add(Expr::column('score')->eq(1));
				$db->execute(PersistenceCommand::update('notes', ['score' => 1], all: true, returning: ['id'])->readBackBy('id')->requiring($guard));
				self::fail('A missing identity must abort the UPDATE.');
			} catch (UnsafeWriteException) {
				self::assertTrue($db->connection()->isInTransaction());
			}
		});
		self::assertSame([0, 0], array_column($db->fetchAll('SELECT score FROM notes'), 'score'));
	}

	#[TestWith([DatabaseFamily::MySQL])]
	#[TestWith([DatabaseFamily::MariaDB])]
	public function testLocksAndRestrictsTheOriginalGuardEvenOnNoOp(DatabaseFamily $family): void
	{
		$connection = $this->lockingConnection();
		$connection->expects(self::exactly(2))->method('fetchAll')->willReturnCallback(
			static function (string $sql, array $params): array {
				self::assertStringEndsWith('FOR UPDATE', $sql);
				if (str_contains($sql, 'ORDER BY')) {
					self::assertStringContainsString('WHERE `app_notes`.`status` = ? OR `app_notes`.`status` = ?', $sql);
					self::assertSame(['draft', 'new'], array_slice($params, 0, 2));

					return [['id' => 2], ['id' => 7]];
				}
				self::assertSame('SELECT `app_notes`.`title`, `app_notes`.`id` FROM `audit`.`app_notes` WHERE `app_notes`.`id` IN (?, ?) FOR UPDATE', $sql);
				self::assertSame([2, 7], $params);

				return [['title' => 'same', 'id' => 7], ['title' => 'same', 'id' => 2]];
			},
		);
		$connection->expects(self::once())->method('execute')
			->with('UPDATE `audit`.`app_notes` SET `title` = ? WHERE (`status` = ? OR `status` = ?) AND `id` IN (?, ?)', ['same', 'draft', 'new', 2, 7])
			->willReturn(0);
		$db = new Database($connection, new MySqlDialect($family, updateReturning: true));
		$table = $db->table('audit.notes');
		$command = $table->update(['title' => 'same'])
			->where(Expr::or($table->status->eq('draft'), $table->status->eq('new')), tags: 'policy')
			->returning('title')->toCommand();
		$result = $db->execute($command->readBackBy('id'));
		self::assertSame(0, $result->affectedRows);
		self::assertSame(2, $result->matchedRows);
		self::assertSame([['title' => 'same'], ['title' => 'same']], $result->rows);
		self::assertCount(1, $command->conditions);
		self::assertTrue($command->conditions->hasTag('policy'));
	}

	public function testEmptySelectionStopsAfterLockingRead(): void
	{
		$connection = $this->lockingConnection();
		$connection->expects(self::once())->method('fetchAll')->willReturn([]);
		$connection->expects(self::never())->method('execute');
		$db = new Database($connection, new MySqlDialect());
		$result = $db->execute(PersistenceCommand::update('notes', ['score' => 1], all: true, returning: ['id'])->readBackBy('id'));
		self::assertSame(0, $result->matchedRows);
		self::assertSame([], $result->rows);
	}

	public function testOversizedMariaDbGuardAbortsBeforeAnyUpdate(): void
	{
		$connection = $this->lockingConnection();
		$connection->expects(self::once())->method('fetchAll')->willReturn(array_map(static fn (int $id) => ['id' => $id], range(1, 65535)));
		$connection->expects(self::never())->method('execute');
		$db = new Database($connection, new MySqlDialect(DatabaseFamily::MariaDB));
		$this->expectException(UnsupportedOperationException::class);
		$db->execute(PersistenceCommand::update('notes', ['score' => 1], all: true, returning: ['id'])->readBackBy('id'));
	}

	public function testRejectsDifferentSetOfSameSize(): void
	{
		$connection = $this->lockingConnection();
		$connection->expects(self::exactly(2))->method('fetchAll')->willReturn([['id' => 2]], [['id' => 3]]);
		$connection->expects(self::once())->method('execute')->willReturn(1);
		$db = new Database($connection, new MySqlDialect());
		$this->expectException(UnsafeWriteException::class);
		$db->execute(PersistenceCommand::update('notes', ['score' => 1], all: true, returning: ['id'])->readBackBy('id'));
	}

	public function testInvalidKeysAreRejectedBeforeWriting(): void
	{
		$connection = $this->lockingConnection();
		$connection->expects(self::exactly(2))->method('fetchAll')->willReturn([['id' => null]], [['id' => 2], ['id' => 2]]);
		$connection->expects(self::never())->method('execute');
		$db = new Database($connection, new MySqlDialect());
		$command = PersistenceCommand::update('notes', ['score' => 1], all: true, returning: ['id']);
		foreach (['null', 'duplicate'] as $case) {
			try {
				$db->execute($command->readBackBy('id'));
				self::fail("Expected rejection of a $case key.");
			} catch (UnsafeWriteException $e) {
				self::assertStringContainsString('key', $e->getMessage());
			}
		}
	}

	public function testInvalidRequestsAndNonRepeatableFiltersNeverReachSql(): void
	{
		$connection = $this->lockingConnection();
		$connection->expects(self::never())->method('fetchAll');
		$connection->expects(self::never())->method('execute');
		$db = new Database($connection, new MySqlDialect());
		$table = $db->table('notes');
		$command = $table->update(['score' => 1])->returning('id')->toCommand();
		$raw = $table->update(['score' => 1])->where(Expr::rawCondition('RAND() > 0.5'))->returning('score')->toCommand();
		$subquery = $table->update(['score' => 1])->where($table->id->in($table->select('id')))->returning('id')->toCommand();
		foreach ([
			[$command, [], InvalidArgumentException::class],
			[$command, ['id', 'ID'], InvalidArgumentException::class],
			[$command, ['*'], InvalidArgumentException::class],
			[$command, ['id'], UnsafeWriteException::class],
			[$command, ['SCORE'], UnsafeWriteException::class],
			[PersistenceCommand::delete('notes', returning: ['id']), ['id'], InvalidArgumentException::class],
			[PersistenceCommand::update('notes', ['score' => 1]), ['id'], InvalidArgumentException::class],
			[$raw, ['id'], UnsupportedOperationException::class],
			[$subquery, ['id'], UnsupportedOperationException::class],
		] as [$input, $key, $expected]) {
			try {
				$db->execute($input->readBackBy(...$key));
				self::fail('Expected rejection.');
			} catch (InvalidArgumentException|UnsafeWriteException|UnsupportedOperationException $e) {
				self::assertInstanceOf($expected, $e);
			}
		}
	}

	private function lockingConnection(): ConnectionInterface&MockObject
	{
		$connection = $this->createMock(ConnectionInterface::class);
		$connection->method('tablePrefix')->willReturn('app_');
		$connection->method('isInTransaction')->willReturn(true);
		$connection->method('transaction')->willReturnCallback(static fn (callable $run) => $run());

		return $connection;
	}
}
