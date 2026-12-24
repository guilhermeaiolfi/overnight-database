<?php

declare(strict_types=1);

namespace Tests\ON\Database;

use ON\Database\ConnectionInterface;
use ON\Database\Database;
use ON\Database\DatabaseFamily;
use ON\Database\Exception\QueryExecutionException;
use ON\Database\Exception\UnsafeWriteException;
use ON\Database\Exception\UnsupportedOperationException;
use ON\Database\Query\Condition\ConditionList;
use ON\Database\Query\Expr;
use ON\Database\Query\Write\PersistenceCommand;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DeleteByKeyTest extends TestCase
{
	public function testSqliteReturnsOnlyDeletedRowAndKeepsTaggedGuardAndCompositeKey(): void
	{
		$db = Database::sqliteMemory('app_');
		$db->sql('CREATE TABLE app_notes (tenant INTEGER, slug TEXT, state TEXT, PRIMARY KEY (tenant, slug))');
		$db->sql("INSERT INTO app_notes VALUES (1, '001', 'open'), (1, '1', 'open'), (2, '001', 'open'), (1, '002', 'closed')");
		$guard = new ConditionList();
		$guard->add(Expr::rawCondition('state = ? OR tenant = ?', ['open', 2]), 'scope:delete');
		$delete = PersistenceCommand::delete('main.notes', $guard, returning: ['slug', 'state']);
		$result = $db->executeDeleteByKey($delete, ['tenant' => 1, 'slug' => '001']);
		self::assertSame(1, $result->affectedRows);
		self::assertSame(1, $result->matchedRows);
		self::assertSame([['slug' => '001', 'state' => 'open']], $result->rows);
		self::assertSame($guard->getItems(), $delete->conditions->getItems());

		$miss = $db->executeDeleteByKey($delete, ['tenant' => 1, 'slug' => '002']);
		self::assertSame(0, $miss->affectedRows);
		self::assertSame(0, $miss->matchedRows);
		self::assertSame([], $miss->rows);
		self::assertSame([['slug' => '1'], ['slug' => '002'], ['slug' => '001']], $db->fetchAll('SELECT slug FROM app_notes ORDER BY tenant, state DESC'));
	}

	public function testSqliteAmbiguousDeleteRollsBack(): void
	{
		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE notes (id INTEGER, title TEXT)');
		$db->sql("INSERT INTO notes VALUES (7, 'first'), (7, 'second')");
		try {
			$db->executeDeleteByKey(PersistenceCommand::delete('notes', returning: ['*']), ['id' => 7]);
			self::fail('Expected an ambiguous key to be rejected.');
		} catch (UnsafeWriteException $failure) {
			self::assertStringContainsString('more than one row', $failure->getMessage());
		}
		self::assertSame([['title' => 'first'], ['title' => 'second']], $db->fetchAll('SELECT title FROM notes'));
	}

	public function testSqliteUnknownKeyColumnCannotBecomeAStringLiteral(): void
	{
		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE notes (id INTEGER PRIMARY KEY)');
		$db->sql('INSERT INTO notes VALUES (7)');
		try {
			$db->executeDeleteByKey(PersistenceCommand::delete('notes', returning: ['*']), ['unknown' => 'unknown']);
			self::fail('Expected the unknown key column to be rejected.');
		} catch (QueryExecutionException $failure) {
			self::assertStringContainsString('no such column', $failure->getMessage());
		}
		self::assertSame([['id' => 7]], $db->fetchAll('SELECT id FROM notes'));
	}

	#[DataProvider('affectedCounts')]
	public function testMySqlReadsAndDeletesWithTheSameGuardAndDiscardsRowsIfTheDeleteMisses(int $affected): void
	{
		$connection = $this->createMock(ConnectionInterface::class);
		$connection->method('family')->willReturn(DatabaseFamily::MySQL);
		$connection->method('isInTransaction')->willReturn(true);
		$connection->method('tablePrefix')->willReturn('app_');
		$connection->expects(self::once())->method('transaction')->willReturnCallback(static fn (callable $write): mixed => $write());
		$connection->expects(self::once())->method('fetchAll')
			->with('SELECT `app_notes`.`title` FROM `audit`.`app_notes` WHERE (`app_notes`.`state` = ?) AND `app_notes`.`id` = ? LIMIT ? FOR UPDATE', ['open', 42, 2])
			->willReturn([['title' => 'draft']]);
		$connection->expects(self::once())->method('execute')
			->with('DELETE FROM `audit`.`app_notes` WHERE (`state` = ?) AND `id` = ?', ['open', 42])->willReturn($affected);
		$db = new Database($connection);
		$guard = new ConditionList();
		$guard->add($db->table('audit.notes')->field('state')->eq('open'));
		$result = $db->executeDeleteByKey(PersistenceCommand::delete('audit.notes', $guard, returning: ['title']), ['id' => 42]);
		self::assertSame($affected, $result->affectedRows);
		self::assertSame($affected, $result->matchedRows);
		self::assertSame($affected === 1 ? [['title' => 'draft']] : [], $result->rows);
	}

	/** @return iterable<array{int}> */
	public static function affectedCounts(): iterable
	{
		yield [0];
		yield [1];
	}

	public function testMySqlRejectsAmbiguousKeyBeforeDeleting(): void
	{
		$connection = $this->createMock(ConnectionInterface::class);
		$connection->method('family')->willReturn(DatabaseFamily::MySQL);
		$connection->method('isInTransaction')->willReturn(true);
		$connection->method('transaction')->willReturnCallback(static fn (callable $write): mixed => $write());
		$connection->expects(self::never())->method('execute');
		$connection->expects(self::once())->method('fetchAll')->willReturn([['title' => 'first'], ['title' => 'second']]);

		$this->expectException(UnsafeWriteException::class);
		(new Database($connection))->executeDeleteByKey(PersistenceCommand::delete('notes', returning: ['title']), ['id' => 42]);
	}

	public function testMySqlRejectsNonRepeatableFiltersBeforeAnyStatement(): void
	{
		$connection = $this->createMock(ConnectionInterface::class);
		$connection->method('family')->willReturn(DatabaseFamily::MySQL);
		$connection->expects(self::never())->method('execute');
		$connection->expects(self::never())->method('fetchAll');
		$guard = new ConditionList();
		$guard->add(Expr::rawCondition('RAND() < 0.5'));

		$this->expectException(UnsupportedOperationException::class);
		$this->expectExceptionMessage('DELETE by key requires repeatable filters');
		(new Database($connection))->executeDeleteByKey(PersistenceCommand::delete('notes', $guard, returning: ['title']), ['id' => 42]);
	}
}
